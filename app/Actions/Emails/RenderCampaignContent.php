<?php

namespace App\Actions\Emails;

use App\Enums\SubscriberLanguage;
use App\Models\AudienceAttribute;
use App\Models\Email;
use App\Models\Subscriber;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

class RenderCampaignContent
{
    public const string PATTERN = '/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/';

    /**
     * Distinct campaign bodies one worker keeps derived plain text for. A
     * worker usually sends one or two campaigns at a time.
     */
    private const int DERIVED_PLAIN_TEXT_LIMIT = 16;

    /**
     * Derived plain text keyed by a hash of the HTML it came from. It is a
     * pure function of that HTML, so it is safe to share across jobs: no
     * request or recipient state goes in.
     *
     * @var array<string, string>
     */
    private static array $derivedPlainText = [];

    public function __construct(
        private readonly ConvertHtmlToText $htmlToText = new ConvertHtmlToText,
        private readonly ResolveConditionalSections $conditions = new ResolveConditionalSections,
        private readonly GuardMergedUrlScheme $urlScheme = new GuardMergedUrlScheme,
    ) {}

    /**
     * Every audience field is seeded with a blank so a subscriber with no
     * stored value gets an empty string instead of the raw {{ key }} tag.
     * Pass the audience's field keys when rendering many subscribers at once;
     * otherwise they are read from the subscriber's audience.
     *
     * @param  array<int, string>|null  $attributeKeys
     * @return array<string, mixed>
     */
    public function mergeData(Subscriber $subscriber, CarbonInterface $date, ?array $attributeKeys = null): array
    {
        $name = Str::of($subscriber->first_name.' '.$subscriber->last_name)->squish()->toString();
        $attributeKeys ??= self::attributeKeys($subscriber->audience_id);

        return [
            ...array_fill_keys($attributeKeys, ''),
            ...($subscriber->attribute_values ?? []),
            'name' => $name !== '' ? $name : $subscriber->email,
            'first_name' => $subscriber->first_name ?? '',
            'last_name' => $subscriber->last_name ?? '',
            'email' => $subscriber->email,
            'language' => $subscriber->language->value ?? '',
            'language_name' => $subscriber->language?->label() ?? '',
            'day' => $date->format('d'),
            'day_name' => $date->format('l'),
            'month' => $date->format('m'),
            'month_name' => $date->format('F'),
            'year' => $date->format('Y'),
            ResolveConditionalSections::DATA_KEY => ResolveConditionalSections::memberships($subscriber),
        ];
    }

    /**
     * The field keys configured on an audience.
     *
     * @return array<int, string>
     */
    public static function attributeKeys(?int $audienceId): array
    {
        if ($audienceId === null) {
            return [];
        }

        return AudienceAttribute::query()
            ->where('audience_id', $audienceId)
            ->get(['key'])
            ->map(fn (AudienceAttribute $attribute): string => $attribute->key)
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public function testData(string $email, CarbonInterface $date): array
    {
        return [
            'name' => __('Sample Subscriber'),
            'first_name' => __('Sample'),
            'last_name' => __('Subscriber'),
            'email' => $email,
            'language' => SubscriberLanguage::English->value,
            'language_name' => SubscriberLanguage::English->label(),
            'day' => $date->format('d'),
            'day_name' => $date->format('l'),
            'month' => $date->format('m'),
            'month_name' => $date->format('F'),
            'year' => $date->format('Y'),
        ];
    }

    /** @param array<string, mixed> $data */
    public function html(string $content, array $data): string
    {
        return $this->replace($content, $data, escape: true);
    }

    /** @param array<string, mixed> $data */
    public function text(string $content, array $data): string
    {
        return $this->replace($content, $data, escape: false);
    }

    /**
     * The text part of a send. Pass the delivery's link data so
     * {{ unsubscribe_url }} and the other link tags resolve; when the author
     * did not place the opt-out, it is appended the way the HTML footer is.
     *
     * @param  array<string, mixed>  $data
     */
    public function plainText(Email $email, array $data): string
    {
        $content = filled($email->plain_text)
            ? (string) $email->plain_text
            : $this->derivedPlainText($email->html ?? '', $data);

        $content = $this->decodeEncodedTags($content);

        if (filled($data['unsubscribe_url'] ?? null) && preg_match(BuildTrackedEmailHtml::UNSUBSCRIBE_TAG, $content) !== 1) {
            $content = rtrim($content)."\n\n".__('Unsubscribe').': {{ unsubscribe_url }}';
        }

        return $this->text($content, $data);
    }

    /**
     * The plain-text part for a campaign whose author wrote none, still
     * holding its merge tags.
     *
     * Converting a builder email takes a few milliseconds and gives the same
     * text for every recipient, so a worker converts each body once. The key
     * is a hash of the body itself, so an edited campaign never reuses stale
     * text, and merge tags are filled in afterwards.
     *
     * @param  array<string, mixed>  $data
     */
    private function derivedPlainText(string $html, array $data): string
    {
        // Personalized sections differ per recipient. They are resolved before
        // stripping tags, which would drop their markers, and never shared.
        if (str_contains($html, ResolveConditionalSections::MARKER)) {
            return $this->htmlToText->handle($this->conditions->handle($html, $data));
        }

        $key = hash('xxh128', $html);

        if (! array_key_exists($key, self::$derivedPlainText)) {
            if (count(self::$derivedPlainText) >= self::DERIVED_PLAIN_TEXT_LIMIT) {
                array_shift(self::$derivedPlainText);
            }

            self::$derivedPlainText[$key] = $this->htmlToText->handle($html);
        }

        return self::$derivedPlainText[$key];
    }

    /** @param array<string, mixed> $data */
    private function replace(string $content, array $data, bool $escape): string
    {
        $content = $this->resolveConditions($content, $data, $escape);
        $content = $this->decodeEncodedTags($content);

        // Only markup gets anchors; a text part keeps the author's link text.
        if ($escape) {
            $content = $this->hydrateMarkdownMergeLinks($content);
        }

        return (string) preg_replace_callback(self::PATTERN, function (array $matches) use ($content, $data, $escape): string {
            [$tag, $offset] = $matches[0];
            $key = $matches[1][0];

            if (! array_key_exists($key, $data)) {
                return $tag;
            }

            $value = $data[$key];
            $string = is_scalar($value) || $value === null ? (string) $value : '';

            return $escape ? e($this->urlScheme->handle($content, $offset, $string)) : $string;
        }, $content, flags: PREG_OFFSET_CAPTURE);
    }

    /**
     * EmailBuilder markdown often leaves `[Unsubscribe]({{ unsubscribe_url }})`
     * as text when marked cannot parse the merge tag as a URL. Turn those into
     * anchors before replacement so inboxes see a real link.
     */
    private function hydrateMarkdownMergeLinks(string $content): string
    {
        return (string) preg_replace_callback(
            '/\[([^\]]+)\]\((\{\{\s*[a-zA-Z_][a-zA-Z0-9_]*\s*\}\})\)/',
            fn (array $matches): string => '<a href="'.$matches[2].'">'.e($matches[1]).'</a>',
            $content,
        );
    }

    /**
     * Markdown URL encoding can turn {{ unsubscribe_url }} into
     * %7B%7B%20unsubscribe_url%20%7D%7D. Restore those before replacement.
     */
    private function decodeEncodedTags(string $content): string
    {
        return (string) preg_replace(
            '/%7B%7B(?:\s|%20)*([a-zA-Z_][a-zA-Z0-9_]*)(?:\s|%20)*%7D%7D/i',
            '{{ $1 }}',
            $content,
        );
    }

    /**
     * Drop the personalized sections this recipient does not pass. A removed
     * section leaves its surrounding blank lines behind in plain text.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveConditions(string $content, array $data, bool $escape): string
    {
        if (! str_contains($content, ResolveConditionalSections::MARKER)) {
            return $content;
        }

        $content = $this->conditions->handle($content, $data);

        return $escape ? $content : (string) preg_replace('/\n{3,}/', "\n\n", $content);
    }
}

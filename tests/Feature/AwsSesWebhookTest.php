<?php

use App\Actions\Emails\ProcessSesEvent;
use App\Actions\Emails\RecordEmailAddressHealth;
use App\Enums\AutomationTrigger;
use App\Enums\EmailAddressHealthStatus;
use App\Enums\EmailDeliveryStatus;
use App\Enums\EmailProvider;
use App\Enums\SubscriberStatus;
use App\Events\SubscriberLifecycleOccurred;
use App\Jobs\ProcessEmailProviderEvent;
use App\Models\EmailAddressHealth;
use App\Models\EmailDelivery;
use App\Models\EmailDeliveryAttempt;
use App\Models\EmailProviderEvent;
use App\Models\Subscriber;
use App\Models\TeamEmailIntegration;
use App\Models\TransactionalEmail;
use App\Models\TransactionalEmailDelivery;
use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\mock;

function sesFeedbackTopic(string $name = 'maildun-test'): string
{
    return 'arn:aws:sns:us-east-1:123456789012:'.$name;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function createSesFeedbackAttempt(
    EmailDelivery $delivery,
    string $topicArn,
    array $attributes = [],
): EmailDeliveryAttempt {
    return EmailDeliveryAttempt::factory()
        ->for($delivery, 'delivery')
        ->ses()
        ->create([
            'status' => EmailDeliveryStatus::Sent,
            'provider_message_id' => 'ses-message-'.$delivery->id,
            'sent_at' => now(),
            'ses_sns_topic_arn_hash' => hash('sha256', trim($topicArn)),
            ...$attributes,
        ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function createSesTransactionalDelivery(array $attributes = []): TransactionalEmailDelivery
{
    $email = TransactionalEmail::factory()->published()->create();

    return TransactionalEmailDelivery::factory()->create([
        'team_id' => $email->team_id,
        'transactional_email_id' => $email->id,
        'provider' => EmailProvider::AmazonSes->value,
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array{certificate: string, certificate_url: string, envelope: array<string, string>}
 */
function signedSnsNotification(string $topicArn, string $messageId, array $payload, array $envelopeOverrides = []): array
{
    $privateKey = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    if ($privateKey === false) {
        throw new RuntimeException('Unable to create an SNS test signing key.');
    }

    $keyDetails = openssl_pkey_get_details($privateKey);

    if (! is_array($keyDetails) || ! is_string($keyDetails['key'] ?? null)) {
        throw new RuntimeException('Unable to read the SNS test public key.');
    }

    $certificateUrl = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem';
    $envelope = [
        'Type' => 'Notification',
        'MessageId' => $messageId,
        'TopicArn' => $topicArn,
        'Message' => json_encode($payload, JSON_THROW_ON_ERROR),
        'Timestamp' => now()->toISOString(),
        'SignatureVersion' => '2',
        'Signature' => '',
        'SigningCertURL' => $certificateUrl,
        ...$envelopeOverrides,
    ];
    $message = new Message($envelope);
    $content = (new MessageValidator)->getStringToSign($message);
    $signed = openssl_sign($content, $signature, $privateKey, OPENSSL_ALGO_SHA256);

    if (! $signed) {
        throw new RuntimeException('Unable to sign the SNS test message.');
    }

    $envelope['Signature'] = base64_encode($signature);

    return [
        'certificate' => $keyDetails['key'],
        'certificate_url' => $certificateUrl,
        'envelope' => $envelope,
    ];
}

beforeEach(function () {
    config()->set('services.ses.sns_topic_arn', sesFeedbackTopic());
});

test('the webhook rejects a signature-valid message from an unregistered topic', function () {
    $signedMessage = signedSnsNotification(
        sesFeedbackTopic('unregistered'),
        'sns-unregistered-topic',
        ['eventType' => 'Delivery', 'mail' => ['timestamp' => now()->toISOString()]],
    );
    Http::fake([
        $signedMessage['certificate_url'] => Http::response($signedMessage['certificate']),
    ]);

    $this->postJson(route('webhooks.aws.ses'), $signedMessage['envelope'])
        ->assertForbidden();

    expect(EmailProviderEvent::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('the webhook rejects malformed SNS envelopes without a server error', function () {
    $this->call(
        method: 'POST',
        uri: route('webhooks.aws.ses'),
        server: ['CONTENT_TYPE' => 'application/json'],
        content: 'not-json',
    )->assertBadRequest();

    expect(EmailProviderEvent::query()->count())->toBe(0);
});

test('the webhook accepts a signature-valid topic registered to an SES integration', function () {
    $topicArn = sesFeedbackTopic('workspace');
    $integration = TeamEmailIntegration::factory()->ses()->create([
        'settings' => [
            'region' => 'us-east-1',
            'access_key_id' => 'AKIAIOSFODNN7EXAMPLE',
            'secret_access_key' => 'sespasswordXXXXXXXXXXXXXXXXXXXXXXXXXXXXX',
            'configuration_set' => 'workspace-events',
            'sns_topic_arn' => $topicArn,
        ],
    ]);
    $signedMessage = signedSnsNotification(
        $topicArn,
        'sns-workspace-topic',
        ['eventType' => 'Open', 'mail' => ['timestamp' => now()->toISOString()]],
    );
    Http::fake([
        $signedMessage['certificate_url'] => Http::response($signedMessage['certificate']),
    ]);

    $this->postJson(route('webhooks.aws.ses'), $signedMessage['envelope'])
        ->assertNoContent();

    expect($integration->fresh()->ses_sns_topic_arn_hash)->toBe(hash('sha256', $topicArn))
        ->and(EmailProviderEvent::query()->where('event_id', 'sns-workspace-topic')->value('ses_sns_topic_arn_hash'))
        ->toBe(hash('sha256', $topicArn));
});

test('the webhook accepts a topic retained by an immutable SES attempt after disconnect', function () {
    $topicArn = sesFeedbackTopic('disconnected-workspace');
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);
    $signedMessage = signedSnsNotification($topicArn, 'sns-disconnected-workspace', [
        'eventType' => 'Delivery',
        'mail' => [
            'messageId' => $attempt->provider_message_id,
            'timestamp' => now()->toISOString(),
            'tags' => ['attempt_uuid' => [$attempt->uuid]],
        ],
        'delivery' => ['timestamp' => now()->toISOString()],
    ]);
    Http::fake([
        $signedMessage['certificate_url'] => Http::response($signedMessage['certificate']),
    ]);

    $this->postJson(route('webhooks.aws.ses'), $signedMessage['envelope'])
        ->assertNoContent();

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Delivered);
});

test('an attempt UUID correlates delivery feedback and duplicate SNS messages are idempotent', function () {
    $topicArn = sesFeedbackTopic();
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);
    $payload = [
        'eventType' => 'Delivery',
        'mail' => [
            'messageId' => 'a-different-message-id',
            'timestamp' => now()->subSecond()->toISOString(),
            'tags' => ['attempt_uuid' => [$attempt->uuid]],
        ],
        'delivery' => ['timestamp' => now()->toISOString()],
    ];

    $processor = app(ProcessSesEvent::class);
    $processor->handle('sns-attempt-delivery', $payload, $topicArn);
    $processor->handle('sns-attempt-delivery', $payload, $topicArn);

    $event = EmailProviderEvent::query()->sole();

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($attempt->fresh()->delivered_at)->not->toBeNull()
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($event->email_delivery_attempt_id)->toBe($attempt->id)
        ->and($event->email_delivery_id)->toBe($delivery->id)
        ->and($event->ses_sns_topic_arn_hash)->toBe(hash('sha256', $topicArn))
        ->and(EmailProviderEvent::query()->count())->toBe(1);
});

test('message ID fallback is scoped to SES and the incoming topic', function () {
    $topicArn = sesFeedbackTopic('workspace-a');
    $otherTopicArn = sesFeedbackTopic('workspace-b');
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $otherDelivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn, [
        'provider_message_id' => 'shared-message-id',
    ]);
    createSesFeedbackAttempt($otherDelivery, $otherTopicArn, [
        'provider_message_id' => 'shared-message-id',
    ]);

    app(ProcessSesEvent::class)->handle('sns-message-fallback', [
        'eventType' => 'Delivery',
        'mail' => [
            'messageId' => 'shared-message-id',
            'timestamp' => now()->toISOString(),
            'tags' => [],
        ],
        'delivery' => ['timestamp' => now()->toISOString()],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($otherDelivery->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and(EmailProviderEvent::query()->sole()->email_delivery_attempt_id)->toBe($attempt->id);
});

test('an attempt cannot be correlated through another valid SES topic', function () {
    $attemptTopicArn = sesFeedbackTopic('workspace-a');
    $incomingTopicArn = sesFeedbackTopic('workspace-b');
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $attemptTopicArn, [
        'provider_message_id' => 'workspace-a-message',
    ]);

    app(ProcessSesEvent::class)->handle('sns-cross-topic', [
        'eventType' => 'Complaint',
        'mail' => [
            'messageId' => 'workspace-a-message',
            'timestamp' => now()->toISOString(),
            'tags' => ['attempt_uuid' => [$attempt->uuid]],
        ],
        'complaint' => ['timestamp' => now()->toISOString()],
    ], $incomingTopicArn);

    $event = EmailProviderEvent::query()->sole();

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($event->email_delivery_attempt_id)->toBeNull()
        ->and($event->email_delivery_id)->toBeNull();
});

test('a permanent bounce on an older attempt suppresses the subscriber without mutating the parent delivery', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $oldAttempt = createSesFeedbackAttempt($delivery, $topicArn, [
        'provider_message_id' => 'old-attempt-message',
    ]);
    $latestAttempt = createSesFeedbackAttempt($delivery, $topicArn, [
        'provider_message_id' => 'latest-attempt-message',
    ]);
    Event::fake();

    app(ProcessSesEvent::class)->handle('sns-late-old-attempt', [
        'eventType' => 'Bounce',
        'mail' => [
            'messageId' => 'old-attempt-message',
            'timestamp' => now()->toISOString(),
            'tags' => ['attempt_uuid' => [$oldAttempt->uuid]],
        ],
        'bounce' => [
            'timestamp' => now()->toISOString(),
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
        ],
    ], $topicArn);

    expect($oldAttempt->fresh()->status)->toBe(EmailDeliveryStatus::Bounced)
        ->and($latestAttempt->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed);

    Event::assertDispatched(SubscriberLifecycleOccurred::class, fn (SubscriberLifecycleOccurred $event): bool => $event->trigger === AutomationTrigger::Unsubscribed
        && $event->subscriber->is($subscriber));
});

test('a permanent bounce updates the latest attempt and unsubscribes the recipient', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);
    Event::fake();

    app(ProcessSesEvent::class)->handle('sns-permanent-bounce', [
        'eventType' => 'Bounce',
        'mail' => [
            'timestamp' => now()->toISOString(),
            'tags' => ['attempt_uuid' => [$attempt->uuid]],
        ],
        'bounce' => [
            'timestamp' => now()->toISOString(),
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
        ],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Bounced)
        ->and($attempt->fresh()->failure_reason)->toBe('General')
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Bounced)
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and($subscriber->fresh()->unsubscribed_at)->not->toBeNull();

    Event::assertDispatched(SubscriberLifecycleOccurred::class, fn (SubscriberLifecycleOccurred $event): bool => $event->trigger === AutomationTrigger::Unsubscribed
        && $event->subscriber->is($subscriber));
});

test('a transient bounce delays a sent attempt, is not retried, and keeps the recipient subscribed', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);

    app(ProcessSesEvent::class)->handle('sns-transient-bounce', [
        'eventType' => 'Bounce',
        'mail' => [
            'timestamp' => now()->toISOString(),
            'tags' => ['attempt_uuid' => [$attempt->uuid]],
        ],
        'bounce' => [
            'timestamp' => now()->toISOString(),
            'bounceType' => 'Transient',
            'bounceSubType' => 'MailboxFull',
        ],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Delayed)
        ->and($attempt->fresh()->failure_reason)->toBe('MailboxFull')
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Delayed)
        ->and($delivery->fresh()->isRetryable())->toBeFalse()
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed);
});

test('a transient bounce cannot regress an already delivered attempt', function () {
    $topicArn = sesFeedbackTopic();
    $deliveredAt = now()->subMinute();
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Delivered,
        'delivered_at' => $deliveredAt,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn, [
        'status' => EmailDeliveryStatus::Delivered,
        'delivered_at' => $deliveredAt,
    ]);

    app(ProcessSesEvent::class)->handle('sns-late-transient-bounce', [
        'eventType' => 'Bounce',
        'mail' => [
            'timestamp' => now()->toISOString(),
            'tags' => ['attempt_uuid' => [$attempt->uuid]],
        ],
        'bounce' => [
            'timestamp' => now()->toISOString(),
            'bounceType' => 'Transient',
            'bounceSubType' => 'MailboxFull',
        ],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($attempt->fresh()->delayed_at)->toBeNull()
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($delivery->fresh()->delayed_at)->toBeNull();
});

test('an SES reject marks the delivery rejected without suppressing the address', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);
    Event::fake([SubscriberLifecycleOccurred::class]);

    app(ProcessSesEvent::class)->handle('sns-reject', [
        'eventType' => 'Reject',
        'mail' => [
            'timestamp' => now()->toISOString(),
            'tags' => ['attempt_uuid' => [$attempt->uuid]],
        ],
        'reject' => ['reason' => 'Bad content'],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Rejected)
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Rejected)
        ->and($delivery->fresh()->failure_reason)->toBe('Amazon SES rejected the message: Bad content')
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed);
    expect(EmailAddressHealth::query()->where('email', $delivery->email_address)->exists())->toBeFalse();
    Event::assertNotDispatched(SubscriberLifecycleOccurred::class);
});

test('a late SES reject cannot undo a delivered message', function () {
    $topicArn = sesFeedbackTopic();
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Delivered,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn, ['status' => EmailDeliveryStatus::Delivered]);

    app(ProcessSesEvent::class)->handle('sns-late-reject', [
        'eventType' => 'Reject',
        'mail' => ['tags' => ['attempt_uuid' => [$attempt->uuid]]],
        'reject' => ['reason' => 'Bad content'],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Delivered);
});

test('a complaint updates the latest attempt and unsubscribes the recipient', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Delivered,
        'delivered_at' => now()->subMinute(),
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn, [
        'status' => EmailDeliveryStatus::Delivered,
        'delivered_at' => now()->subMinute(),
    ]);
    Event::fake();

    app(ProcessSesEvent::class)->handle('sns-complaint', [
        'eventType' => 'Complaint',
        'mail' => ['tags' => ['attempt_uuid' => [$attempt->uuid]]],
        'complaint' => ['timestamp' => now()->toISOString()],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Complained)
        ->and($attempt->fresh()->complained_at)->not->toBeNull()
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Complained)
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed);

    Event::assertDispatched(SubscriberLifecycleOccurred::class, fn (SubscriberLifecycleOccurred $event): bool => $event->trigger === AutomationTrigger::Unsubscribed
        && $event->subscriber->is($subscriber));
});

test('a complaint about a deleted campaign still suppresses the address and unsubscribes the recipient', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Delivered,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn, ['status' => EmailDeliveryStatus::Delivered]);
    $delivery->email->delete();

    app(ProcessSesEvent::class)->handle('sns-complaint-deleted-campaign', [
        'eventType' => 'Complaint',
        'mail' => ['tags' => ['attempt_uuid' => [$attempt->uuid]]],
        'complaint' => ['timestamp' => now()->toISOString()],
    ], $topicArn);

    $health = EmailAddressHealth::query()
        ->where('team_id', $delivery->email->team_id)
        ->where('email', strtolower($delivery->email_address))
        ->first();

    expect(EmailProviderEvent::query()->sole()->processed_at)->not->toBeNull()
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Complained)
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and($health?->status)->toBe(EmailAddressHealthStatus::Suppressed);
});

test('a permanent bounce in a deleted workspace still suppresses the address', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);
    $delivery->email->team->delete();

    app(ProcessSesEvent::class)->handle('sns-bounce-deleted-workspace', permanentBouncePayload($attempt), $topicArn);

    expect(EmailProviderEvent::query()->sole()->processed_at)->not->toBeNull()
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Bounced)
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and(EmailAddressHealth::query()->where('team_id', $delivery->email->team_id)->value('status'))
        ->toBe(EmailAddressHealthStatus::Suppressed);
});

test('an SES reject for a deleted campaign is applied without refreshing the campaign outcome', function () {
    $topicArn = sesFeedbackTopic();
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);
    $delivery->email->delete();

    app(ProcessSesEvent::class)->handle('sns-reject-deleted-campaign', [
        'eventType' => 'Reject',
        'mail' => ['tags' => ['attempt_uuid' => [$attempt->uuid]]],
        'reject' => ['reason' => 'Bad content'],
    ], $topicArn);

    expect(EmailProviderEvent::query()->sole()->processed_at)->not->toBeNull()
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Rejected);
});

test('a permanent bounce on a transactional delivery in a deleted workspace still suppresses the recipient', function () {
    $topicArn = sesFeedbackTopic();
    $delivery = createSesTransactionalDelivery([
        'to_address' => 'gone@example.com',
        'status' => EmailDeliveryStatus::Sent,
        'provider_message_id' => 'ses-transactional-deleted-workspace',
        'ses_sns_topic_arn_hash' => hash('sha256', $topicArn),
        'sent_at' => now(),
    ]);
    $delivery->team->delete();

    app(ProcessSesEvent::class)->handle('sns-transactional-deleted-workspace', [
        'eventType' => 'Bounce',
        'mail' => [
            'messageId' => 'ses-transactional-deleted-workspace',
            'tags' => ['transactional_delivery_uuid' => [$delivery->uuid]],
        ],
        'bounce' => ['bounceType' => 'Permanent', 'bounceSubType' => 'General'],
    ], $topicArn);

    expect($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Bounced)
        ->and(EmailAddressHealth::query()->where('team_id', $delivery->team_id)->value('status'))
        ->toBe(EmailAddressHealthStatus::Suppressed);
});

test('late delivery cannot overwrite a bounce and complaint remains terminal', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);
    $processor = app(ProcessSesEvent::class);

    $processor->handle('sns-out-of-order-bounce', [
        'eventType' => 'Bounce',
        'mail' => ['tags' => ['attempt_uuid' => [$attempt->uuid]]],
        'bounce' => [
            'timestamp' => now()->toISOString(),
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
        ],
    ], $topicArn);
    $processor->handle('sns-out-of-order-delivery', [
        'eventType' => 'Delivery',
        'mail' => ['tags' => ['attempt_uuid' => [$attempt->uuid]]],
        'delivery' => ['timestamp' => now()->addSecond()->toISOString()],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Bounced)
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Bounced);

    $processor->handle('sns-terminal-complaint', [
        'eventType' => 'Complaint',
        'mail' => ['tags' => ['attempt_uuid' => [$attempt->uuid]]],
        'complaint' => ['timestamp' => now()->addSeconds(2)->toISOString()],
    ], $topicArn);
    $processor->handle('sns-after-complaint-bounce', [
        'eventType' => 'Bounce',
        'mail' => ['tags' => ['attempt_uuid' => [$attempt->uuid]]],
        'bounce' => [
            'timestamp' => now()->addSeconds(3)->toISOString(),
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
        ],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Complained)
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Complained)
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed);
});

test('SES opens and clicks are stored without changing first party metrics', function (string $type) {
    $topicArn = sesFeedbackTopic();
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
        'opens_count' => 1,
        'clicks_count' => 2,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);

    app(ProcessSesEvent::class)->handle('sns-'.strtolower($type), [
        'eventType' => $type,
        'mail' => [
            'timestamp' => now()->toISOString(),
            'tags' => ['attempt_uuid' => [$attempt->uuid]],
        ],
    ], $topicArn);

    expect($attempt->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($delivery->fresh()->opens_count)->toBe(1)
        ->and($delivery->fresh()->clicks_count)->toBe(2)
        ->and(EmailProviderEvent::query()->where('type', $type)->exists())->toBeTrue();
})->with(['Open', 'Click']);

test('unmatched SES feedback is retained without changing another delivery', function () {
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Queued,
    ]);

    app(ProcessSesEvent::class)->handle('sns-unmatched', [
        'eventType' => 'Bounce',
        'mail' => ['timestamp' => now()->toISOString(), 'tags' => []],
        'bounce' => ['timestamp' => now()->toISOString(), 'bounceType' => 'Permanent'],
    ], sesFeedbackTopic());

    $event = EmailProviderEvent::query()->sole();

    expect($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Queued)
        ->and($event->email_delivery_id)->toBeNull()
        ->and($event->email_delivery_attempt_id)->toBeNull();
});

test('legacy delivery UUID tags are honored only for the configured platform topic', function () {
    $globalTopicArn = sesFeedbackTopic();
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $otherDelivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $smtpDelivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::Smtp,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $processor = app(ProcessSesEvent::class);

    $processor->handle('sns-legacy-custom-topic', [
        'eventType' => 'Delivery',
        'mail' => ['tags' => ['delivery_uuid' => [$otherDelivery->uuid]]],
        'delivery' => ['timestamp' => now()->toISOString()],
    ], sesFeedbackTopic('workspace'));
    $processor->handle('sns-legacy-platform-topic', [
        'eventType' => 'Delivery',
        'mail' => ['tags' => ['delivery_uuid' => [$delivery->uuid]]],
        'delivery' => ['timestamp' => now()->toISOString()],
    ], $globalTopicArn);
    $processor->handle('sns-legacy-smtp-delivery', [
        'eventType' => 'Delivery',
        'mail' => ['tags' => ['delivery_uuid' => [$smtpDelivery->uuid]]],
        'delivery' => ['timestamp' => now()->toISOString()],
    ], $globalTopicArn);

    expect($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($otherDelivery->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($smtpDelivery->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and(EmailProviderEvent::query()->where('event_id', 'sns-legacy-custom-topic')->value('email_delivery_id'))
        ->toBeNull()
        ->and(EmailProviderEvent::query()->where('event_id', 'sns-legacy-platform-topic')->value('email_delivery_id'))
        ->toBe($delivery->id)
        ->and(EmailProviderEvent::query()->where('event_id', 'sns-legacy-smtp-delivery')->value('email_delivery_id'))
        ->toBeNull();
});

test('legacy platform bounce feedback still suppresses after a newer SMTP attempt', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::Smtp,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $smtpAttempt = EmailDeliveryAttempt::factory()->for($delivery, 'delivery')->create([
        'provider' => EmailProvider::Smtp,
        'status' => EmailDeliveryStatus::Sent,
        'sent_at' => now(),
        'ses_sns_topic_arn_hash' => null,
    ]);
    Event::fake();

    app(ProcessSesEvent::class)->handle('sns-legacy-bounce-after-switch', [
        'eventType' => 'Bounce',
        'mail' => ['tags' => ['delivery_uuid' => [$delivery->uuid]]],
        'bounce' => [
            'timestamp' => now()->toISOString(),
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
        ],
    ], $topicArn);

    expect($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($smtpAttempt->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and(EmailProviderEvent::query()->sole()->email_delivery_id)->toBe($delivery->id)
        ->and(EmailProviderEvent::query()->sole()->email_delivery_attempt_id)->toBeNull();

    Event::assertDispatched(SubscriberLifecycleOccurred::class);
});

test('the webhook accepts a topic proven only by a transactional delivery', function () {
    $topicArn = sesFeedbackTopic('transactional-only');
    createSesTransactionalDelivery(['ses_sns_topic_arn_hash' => hash('sha256', $topicArn)]);
    $signedMessage = signedSnsNotification(
        $topicArn,
        'sns-transactional-topic',
        ['eventType' => 'Open', 'mail' => ['timestamp' => now()->toISOString()]],
    );
    Http::fake([
        $signedMessage['certificate_url'] => Http::response($signedMessage['certificate']),
    ]);

    $this->postJson(route('webhooks.aws.ses'), $signedMessage['envelope'])
        ->assertNoContent();

    expect(EmailProviderEvent::query()->where('event_id', 'sns-transactional-topic')->exists())->toBeTrue();
});

test('SES delivery feedback updates a transactional delivery found by its tag', function () {
    $topicArn = sesFeedbackTopic();
    $delivery = createSesTransactionalDelivery([
        'status' => EmailDeliveryStatus::Sent,
        'provider_message_id' => 'ses-transactional-message',
        'ses_sns_topic_arn_hash' => hash('sha256', $topicArn),
        'sent_at' => now(),
    ]);

    app(ProcessSesEvent::class)->handle('sns-transactional-delivery', [
        'eventType' => 'Delivery',
        'mail' => [
            'messageId' => 'ses-transactional-message',
            'timestamp' => now()->toISOString(),
            'tags' => ['transactional_delivery_uuid' => [$delivery->uuid]],
        ],
        'delivery' => ['timestamp' => now()->toISOString()],
    ], $topicArn);

    expect($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Delivered)
        ->and($delivery->fresh()->delivered_at)->not->toBeNull()
        ->and(EmailProviderEvent::query()->sole()->transactional_email_delivery_id)->toBe($delivery->id);
});

test('a permanent bounce on a transactional delivery suppresses the recipient', function () {
    $topicArn = sesFeedbackTopic();
    $delivery = createSesTransactionalDelivery([
        'to_address' => 'Gone@Example.com',
        'status' => EmailDeliveryStatus::Sent,
        'provider_message_id' => 'ses-transactional-bounce',
        'ses_sns_topic_arn_hash' => hash('sha256', $topicArn),
        'sent_at' => now(),
    ]);

    app(ProcessSesEvent::class)->handle('sns-transactional-bounce', [
        'eventType' => 'Bounce',
        'mail' => [
            'messageId' => 'ses-transactional-bounce',
            'timestamp' => now()->toISOString(),
            'tags' => ['transactional_delivery_uuid' => [$delivery->uuid]],
        ],
        'bounce' => [
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
            'timestamp' => now()->toISOString(),
        ],
    ], $topicArn);

    $health = EmailAddressHealth::query()
        ->where('team_id', $delivery->team_id)
        ->where('email', 'gone@example.com')
        ->first();

    expect($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Bounced)
        ->and($delivery->fresh()->bounced_at)->not->toBeNull()
        ->and($health?->status)->toBe(EmailAddressHealthStatus::Suppressed);
});

test('the webhook rejects a message from a registered topic whose signature does not match', function () {
    $signedMessage = signedSnsNotification(
        sesFeedbackTopic(),
        'sns-tampered',
        ['eventType' => 'Delivery', 'mail' => ['timestamp' => now()->toISOString()]],
    );
    $signedMessage['envelope']['Message'] = json_encode(['eventType' => 'Complaint', 'mail' => []]);
    Http::preventStrayRequests();
    Http::fake([
        $signedMessage['certificate_url'] => Http::response($signedMessage['certificate']),
    ]);

    $this->postJson(route('webhooks.aws.ses'), $signedMessage['envelope'])
        ->assertForbidden();

    expect(EmailProviderEvent::query()->count())->toBe(0);
});

test('the webhook confirms a signed SNS subscription for a registered topic', function () {
    $subscribeUrl = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=token';
    $signedMessage = signedSnsNotification(sesFeedbackTopic(), 'sns-subscription', [], [
        'Type' => 'SubscriptionConfirmation',
        'Message' => 'You have chosen to subscribe to the topic.',
        'SubscribeURL' => $subscribeUrl,
        'Token' => 'token',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        $signedMessage['certificate_url'] => Http::response($signedMessage['certificate']),
        'sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription*' => Http::response('<ConfirmSubscriptionResponse/>'),
    ]);

    $this->postJson(route('webhooks.aws.ses'), $signedMessage['envelope'])
        ->assertNoContent();

    Http::assertSent(fn ($request): bool => $request->url() === $subscribeUrl);
    expect(EmailProviderEvent::query()->count())->toBe(0);
});

test('the webhook refuses to follow a subscription URL outside Amazon SNS', function () {
    $signedMessage = signedSnsNotification(sesFeedbackTopic(), 'sns-subscription-elsewhere', [], [
        'Type' => 'SubscriptionConfirmation',
        'Message' => 'You have chosen to subscribe to the topic.',
        'SubscribeURL' => 'https://attacker.example.com/confirm',
        'Token' => 'token',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        $signedMessage['certificate_url'] => Http::response($signedMessage['certificate']),
    ]);

    $this->postJson(route('webhooks.aws.ses'), $signedMessage['envelope'])
        ->assertUnprocessable();

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'attacker.example.com'));
});

/**
 * A permanent bounce for the given SES attempt, as SES publishes it.
 *
 * @return array<string, mixed>
 */
function permanentBouncePayload(EmailDeliveryAttempt $attempt): array
{
    return [
        'eventType' => 'Bounce',
        'mail' => [
            'timestamp' => now()->toISOString(),
            'tags' => ['attempt_uuid' => [$attempt->uuid]],
        ],
        'bounce' => [
            'timestamp' => now()->toISOString(),
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
        ],
    ];
}

test('the webhook stores SES feedback before queueing it for processing', function () {
    Queue::fake([ProcessEmailProviderEvent::class]);
    $topicArn = sesFeedbackTopic();
    $delivery = EmailDelivery::factory()->create([
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);
    $signedMessage = signedSnsNotification($topicArn, 'sns-stored-bounce', permanentBouncePayload($attempt));
    Http::fake([
        $signedMessage['certificate_url'] => Http::response($signedMessage['certificate']),
    ]);

    $this->postJson(route('webhooks.aws.ses'), $signedMessage['envelope'])
        ->assertNoContent();

    $event = EmailProviderEvent::query()->sole();
    expect($event)
        ->event_id->toBe('sns-stored-bounce')
        ->type->toBe('Bounce')
        ->ses_sns_topic_arn_hash->toBe(hash('sha256', $topicArn))
        ->processed_at->toBeNull()
        ->last_dispatched_at->not->toBeNull();
    expect($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Sent);
    Queue::assertPushed(
        ProcessEmailProviderEvent::class,
        fn (ProcessEmailProviderEvent $job): bool => $job->eventId === $event->id
            && $job->queue === config('delivery.queues.tracking'),
    );
});

test('feedback whose processing fails stays pending and is applied by a later attempt', function () {
    $topicArn = sesFeedbackTopic();
    $subscriber = Subscriber::factory()->create();
    $delivery = EmailDelivery::factory()->create([
        'subscriber_id' => $subscriber->id,
        'provider' => EmailProvider::AmazonSes,
        'status' => EmailDeliveryStatus::Sent,
    ]);
    $attempt = createSesFeedbackAttempt($delivery, $topicArn);
    $event = app(ProcessSesEvent::class)->record('sns-retried-bounce', permanentBouncePayload($attempt), $topicArn);
    mock(RecordEmailAddressHealth::class)
        ->shouldReceive('recordPermanentBounce')
        ->once()
        ->andThrow(new RuntimeException('Deadlock detected.'));

    expect(fn () => app()->call([new ProcessEmailProviderEvent($event->id), 'handle']))
        ->toThrow(RuntimeException::class, 'Deadlock detected.');

    expect($event->fresh())
        ->processed_at->toBeNull()
        ->processing_attempts->toBe(1)
        ->last_error->toBe('Deadlock detected.');
    expect($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Sent)
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed);

    $this->app->forgetInstance(RecordEmailAddressHealth::class);
    app()->call([new ProcessEmailProviderEvent($event->id), 'handle']);

    expect($event->fresh()->processed_at)->not->toBeNull()
        ->and($event->fresh()->email_delivery_attempt_id)->toBe($attempt->id)
        ->and($delivery->fresh()->status)->toBe(EmailDeliveryStatus::Bounced)
        ->and($subscriber->fresh()->status)->toBe(SubscriberStatus::Unsubscribed);
});

test('the feedback sweep queues stored events whose job was lost or never queued', function () {
    Queue::fake([ProcessEmailProviderEvent::class]);
    $lost = EmailProviderEvent::factory()->create([
        'email_delivery_id' => null,
        'processed_at' => null,
        'last_dispatched_at' => now()->subMinutes(10),
    ]);
    $neverQueued = EmailProviderEvent::factory()->create([
        'email_delivery_id' => null,
        'processed_at' => null,
        'last_dispatched_at' => null,
    ]);
    EmailProviderEvent::factory()->create([
        'email_delivery_id' => null,
        'processed_at' => null,
        'last_dispatched_at' => now(),
    ]);
    EmailProviderEvent::factory()->create(['email_delivery_id' => null]);

    $this->artisan('emails:dispatch-provider-events')->assertSuccessful();

    Queue::assertPushed(ProcessEmailProviderEvent::class, 2);
    Queue::assertPushed(ProcessEmailProviderEvent::class, fn (ProcessEmailProviderEvent $job): bool => $job->eventId === $lost->id);
    Queue::assertPushed(ProcessEmailProviderEvent::class, fn (ProcessEmailProviderEvent $job): bool => $job->eventId === $neverQueued->id);
});

test('the feedback sweep stops re-queueing an event that keeps failing', function () {
    Queue::fake([ProcessEmailProviderEvent::class]);
    config()->set('delivery.recovery.event_max_processing_attempts', 3);
    $exhausted = EmailProviderEvent::factory()->create([
        'email_delivery_id' => null,
        'processed_at' => null,
        'processing_attempts' => 3,
        'last_error' => 'Deadlock detected.',
    ]);
    $retrying = EmailProviderEvent::factory()->create([
        'email_delivery_id' => null,
        'processed_at' => null,
        'processing_attempts' => 2,
    ]);

    $this->artisan('emails:dispatch-provider-events')->assertSuccessful();

    Queue::assertPushed(ProcessEmailProviderEvent::class, 1);
    Queue::assertPushed(ProcessEmailProviderEvent::class, fn (ProcessEmailProviderEvent $job): bool => $job->eventId === $retrying->id);
    expect($exhausted->fresh())
        ->failed_at->not->toBeNull()
        ->last_error->toBe('Deadlock detected.');

    $this->artisan('emails:dispatch-provider-events', ['--retry-failed' => true])->assertSuccessful();

    Queue::assertPushed(ProcessEmailProviderEvent::class, fn (ProcessEmailProviderEvent $job): bool => $job->eventId === $exhausted->id);
    expect($exhausted->fresh())
        ->failed_at->toBeNull()
        ->processing_attempts->toBe(0);
});

<?php

namespace App\Actions\Emails;

use App\Models\Email;
use App\Models\EmailAttachment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class DuplicateEmail
{
    /**
     * Copy a campaign's content, audience, and sender into a fresh draft. Send
     * state, schedule, test results, and the share link stay behind, so the
     * copy can be edited and sent on its own whatever the original's status.
     * Attachment files are copied too, and removed again when anything fails.
     */
    public function handle(Email $email): Email
    {
        $email->loadMissing(['team', 'attachments']);
        $copiedPaths = [];

        try {
            return DB::transaction(function () use ($email, &$copiedPaths): Email {
                $copy = $email->team->emails()->create([
                    'campaign_series_id' => $email->campaign_series_id,
                    'audience_id' => $email->audience_id,
                    'segment_id' => $email->segment_id,
                    'email_template_id' => $email->email_template_id,
                    'name' => mb_substr("{$email->name} copy", 0, 255),
                    'subject' => $email->subject,
                    'preheader' => $email->preheader,
                    'from_name' => $email->from_name,
                    'from_address' => $email->from_address,
                    'reply_to' => $email->reply_to,
                    'editor' => $email->editor,
                    'html' => $email->html,
                    'source' => $email->source,
                    'plain_text' => $email->plain_text,
                    'query_string' => $email->query_string,
                    'track_clicks' => $email->track_clicks,
                    'track_opens' => $email->track_opens,
                    'design' => $email->design,
                ]);

                $email->attachments->each(function (EmailAttachment $attachment) use ($email, $copy, &$copiedPaths): void {
                    $path = 'email-attachments/'.$email->team->uuid.'/'.$copy->uuid.'/'.basename($attachment->path);

                    abort_unless(
                        Storage::disk($attachment->disk)->copy($attachment->path, $path),
                        500,
                        __('The attachment could not be copied.'),
                    );
                    $copiedPaths[] = [$attachment->disk, $path];

                    $copy->attachments()->create([
                        'disk' => $attachment->disk,
                        'path' => $path,
                        'original_name' => $attachment->original_name,
                        'mime_type' => $attachment->mime_type,
                        'size' => $attachment->size,
                    ]);
                });

                return $copy;
            });
        } catch (Throwable $exception) {
            foreach ($copiedPaths as [$disk, $path]) {
                Storage::disk($disk)->delete($path);
            }

            throw $exception;
        }
    }
}

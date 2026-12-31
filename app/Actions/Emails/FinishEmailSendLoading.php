<?php

namespace App\Actions\Emails;

use App\Models\Email;
use Illuminate\Bus\Batch;

/**
 * The campaign batch's finally callback. The batch holds only the loader
 * pages, so it finishing means loading ended, whether it completed, failed,
 * or was cancelled by a stop. Send jobs may still be running; the send
 * closes now if they are not, or when the last of them finishes.
 *
 * Only the campaign's current batch may end its loading. A stopped batch can
 * finish after a retry has started a new one, and must not mark the retry as
 * loaded while its pages are still being queued.
 */
class FinishEmailSendLoading
{
    public function __construct(public int $emailId) {}

    public function __invoke(Batch $batch): void
    {
        $marked = Email::query()
            ->whereKey($this->emailId)
            ->where('batch_id', $batch->id)
            ->update(['recipients_loaded_at' => now()]);

        if ($marked === 0) {
            return;
        }

        app(FinalizeEmailSendIfSettled::class)->handle($this->emailId);
    }
}

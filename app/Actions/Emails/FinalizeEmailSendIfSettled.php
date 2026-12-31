<?php

namespace App\Actions\Emails;

use App\Enums\EmailDeliveryStatus;
use App\Models\Email;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Closes a campaign send once nothing in it can still change: loading has
 * ended, a send run is still open, and no delivery is waiting or mid-handoff.
 *
 * Send jobs are not part of the campaign batch, so nothing counts them down.
 * Instead every finished send job asks, as do the end of loading and a stop,
 * and whichever of them is last closes the send. Each writes its own state
 * before it asks, so the last writer always sees the others' writes.
 *
 * emails:resume remains the safety net for a send whose last job was lost.
 */
class FinalizeEmailSendIfSettled
{
    /**
     * Seconds a caller waits for another caller's check or finalization.
     * Giving up instead could leave nobody to close the send.
     */
    private const int LOCK_WAIT_SECONDS = 10;

    /**
     * @return bool Whether this call finalized the send.
     */
    public function handle(int $emailId): bool
    {
        if (! $this->isSettled($emailId)) {
            return false;
        }

        try {
            return Cache::lock('emails:finalize:'.$emailId, 120)->block(self::LOCK_WAIT_SECONDS, function () use ($emailId): bool {
                // Another caller may have closed the send while this one waited.
                if (! $this->isSettled($emailId)) {
                    return false;
                }

                (new FinalizeEmailSend($emailId))();

                return true;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    private function isSettled(int $emailId): bool
    {
        $email = Email::query()->find($emailId, ['id', 'status', 'recipients_loaded_at']);

        if (! $email instanceof Email || $email->recipients_loaded_at === null) {
            return false;
        }

        // A queued delivery of a campaign that is no longer active (stopped, or
        // failed while loading) can never be claimed, so only one already
        // handed to the transport is still in flight. FinalizeEmailSend closes
        // the queued ones.
        $inFlight = $email->status->isActive()
            ? [EmailDeliveryStatus::Queued, EmailDeliveryStatus::Sending]
            : [EmailDeliveryStatus::Sending];

        return $email->sendRuns()->whereNull('finished_at')->exists()
            && ! $email->deliveries()->whereIn('status', $inFlight)->exists();
    }
}

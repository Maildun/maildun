<?php

namespace App\Concerns;

use App\Enums\EmailSendLane;
use App\Jobs\Middleware\ThrottleEmailSend;
use DateTimeInterface;

/**
 * Holds outbound sends to the instance's configured send rate.
 *
 * Every provider enforces a quota and rejects the overflow, so without this a
 * large campaign spends real recipients on throttling errors.
 */
trait ThrottlesEmailDelivery
{
    /**
     * How long a throttled job may keep waiting for a send slot.
     */
    public const int RETRY_WINDOW_HOURS = 6;

    /**
     * Three genuine transport failures or timeouts still fail the delivery.
     * This is counted separately from attempts, so waiting for a rate-limit
     * slot never does.
     */
    public int $maxExceptions = 3;

    /**
     * Checks that can drop the job run before the throttle, so a job that would
     * send nothing never spends one of the instance's send slots.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [...$this->middlewareBeforeSendSlot(), ...$this->sendSlotMiddleware()];
    }

    /**
     * A throttled job is released back onto the queue when it finds no slot,
     * and every release consumes an attempt. Bound those by time instead, so a
     * busy queue cannot exhaust $tries and fail a recipient nothing is wrong
     * with.
     *
     * This is set whether or not a limit is configured. The queue stores the
     * window when the job is dispatched, so a job queued while the limit was
     * off, or by a web process still running older configuration, would
     * otherwise fail after three misses once a worker applies the limit.
     */
    public function retryUntil(): ?DateTimeInterface
    {
        return now()->addHours(self::RETRY_WINDOW_HOURS);
    }

    /**
     * Middleware that runs before a send slot is taken. A job overrides this
     * to skip work that can no longer send, such as a stopped campaign's.
     *
     * @return list<object>
     */
    protected function middlewareBeforeSendSlot(): array
    {
        return [];
    }

    /**
     * Which share of the send rate this job draws from. Campaign and automation
     * mail share the bulk lane; transactional and test mail override this.
     */
    protected function sendLane(): EmailSendLane
    {
        return EmailSendLane::Bulk;
    }

    /** @return list<object> */
    private function sendSlotMiddleware(): array
    {
        if (! $this->emailRateLimitIsEnabled()) {
            return [];
        }

        return [new ThrottleEmailSend($this->sendLane())];
    }

    private function emailRateLimitIsEnabled(): bool
    {
        return (int) config('delivery.rate_limit.per_second') > 0;
    }
}

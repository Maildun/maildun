<?php

namespace App\Jobs\Middleware;

use App\Enums\EmailSendLane;
use Closure;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;

/**
 * Holds outbound sends to the instance's configured send rate.
 *
 * EmailSendLane splits the rate into a transactional reserve and a bulk
 * share, each counted per second. Transactional sends take a reserved slot
 * first and fall back to an idle bulk slot, so a quiet campaign queue never
 * caps transactional mail at its reserve. Campaign and automation sends only
 * ever take bulk slots, so they cannot touch the reserve. Both shares together
 * never exceed MAIL_RATE_LIMIT_PER_SECOND.
 *
 * A job that misses a slot waits for one in-process, polling with jitter,
 * rather than being released straight away. Releasing every miss for a fixed
 * delay brought the waiting jobs back in a herd and left whole seconds of the
 * quota unused. Only a job that still finds no slot after max_wait_seconds is
 * released, after a random delay so released jobs do not return together.
 */
class ThrottleEmailSend
{
    public function __construct(public EmailSendLane $lane) {}

    /**
     * Process the queued job.
     *
     * @param  Closure(object): mixed  $next
     */
    public function handle(object $job, Closure $next): mixed
    {
        if ($this->waitForSlot()) {
            return $next($job);
        }

        if (method_exists($job, 'release')) {
            $job->release(random_int(1, max(1, (int) config('delivery.rate_limit.release_after'))));
        }

        return null;
    }

    /**
     * The wait is measured on the monotonic clock, so a wall-clock change, or
     * time frozen in a test, can neither cut it short nor make it endless.
     */
    private function waitForSlot(): bool
    {
        $deadline = hrtime(true) + max(0, (int) config('delivery.rate_limit.max_wait_seconds')) * 1_000_000_000;

        while (! $this->takeSlot()) {
            if (hrtime(true) >= $deadline) {
                return false;
            }

            Sleep::for(random_int(100, 300))->milliseconds();
        }

        return true;
    }

    private function takeSlot(): bool
    {
        if ($this->lane === EmailSendLane::Transactional
            && EmailSendLane::reservesTransactionalSlots()
            && $this->take(EmailSendLane::Transactional)) {
            return true;
        }

        return $this->take(EmailSendLane::Bulk);
    }

    /**
     * Count the hit first and check the result, so two workers racing for the
     * last slot cannot both win it. The read beforehand only saves a write
     * when the bucket is already full.
     */
    private function take(EmailSendLane $lane): bool
    {
        $perSecond = $lane->perSecond();
        $key = $lane->value;

        if ($perSecond < 1 || RateLimiter::tooManyAttempts($key, $perSecond)) {
            return false;
        }

        return RateLimiter::hit($key, 1) <= $perSecond;
    }
}

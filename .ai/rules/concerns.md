---
paths:
  - '{config/delivery.php,config/horizon.php,app/Jobs/Send*Delivery.php,app/Concerns/ThrottlesEmailDelivery.php,app/Jobs/Middleware/ThrottleEmailSend.php}'
---

# Concerns

## Delivery queues and send rate are operator-configurable
config/delivery.php owns the self-hosted knobs: MAIL_RATE_LIMIT_PER_SECOND (0 = off, SES starts at 14/s), MAIL_RATE_LIMIT_TRANSACTIONAL_SHARE (default 20%), MAIL_CAMPAIGN_QUEUE, MAIL_TRANSACTIONAL_QUEUE, MAIL_STALLED_AFTER_MINUTES. Campaign and transactional sends run on separate queues with their own Horizon supervisors so a large campaign cannot starve transactional mail, automations, or media. Bare `queue:work` must name the queues or nothing sends.

ThrottlesEmailDelivery adds the ThrottleEmailSend middleware only when per_second > 0, so the default install sends unthrottled. retryUntil() is a 6-hour window ALWAYS, limit or not: a throttled job is released when it misses a slot and every release consumes an attempt, and the queue stamps the window at dispatch, so a job queued while the limit was off (or by a web process on stale config) would otherwise fail after three releases once a worker applies the limit. $maxExceptions = 3 is what still stops three genuine transport failures — do not "simplify" that back to $tries alone.

ThrottleEmailSend waits for a slot inside the worker (jittered 100–300 ms polls, up to max_wait_seconds) and only then releases the job for a random 1..release_after seconds. A fixed release delay brought waiting jobs back in a herd and left much of the rate unused. It counts slots with the RateLimiter facade (hit first, then compare) on the default cache store, so it works on redis, database and file caches alike.

## The send rate is split into lanes that sum to the quota
Separate queues do not separate the rate: every send waits on a limiter. App\Enums\EmailSendLane splits per_second into a reserved transactional share (floor of the percentage, at least 1/s, never all of it) and the bulk rest; each lane is its own per-second bucket keyed by the lane value, and the two always sum to per_second. Transactional sends and both test-send jobs override sendLane() and may overflow into free bulk slots; campaigns and automations stay on Bulk and never take a reserved slot — automation mail is list-driven marketing whose volume scales with enrollments, so putting it in the transactional lane would recreate the starvation the split prevents. A rate of 1, or a share of 0, puts both lanes on the bulk limiter.

## Drop dead campaign jobs before they take a slot
middleware() is middlewareBeforeSendSlot() followed by the throttle, in that order. SendEmailDelivery puts SkipIfBatchCancelled and a "still claimable" check (Queued, never attempted, campaign active) there, so the leftover jobs of a stopped campaign finish without spending the shared rate. The real exactly-once guard is still claim() inside handle(); the pre-check only saves slots.

## Campaign loaders pace themselves while throttled
A delivery's retryUntil window starts when its job is queued, so a loader that queued a whole audience at once would fail every recipient past rate × 6h. PrepareEmailSendChunk and PrepareEmailRetryChunk (PacesCampaignLoading) release themselves for 30s while the campaign already has 300 seconds of the bulk rate queued and unclaimed. Rows queued longer than the stall window do not count, so lost jobs cannot hold the loader forever. A released loader stays pending in the batch, so recipients_loaded_at stays null and the send cannot close while it paces; the loader's own retryUntil (6h per page) and $maxExceptions = 3 bound it. With no rate limit nothing paces.

---
paths:
  - '{app/Console/Commands/ResumeEmailDeliveriesCommand.php,app/Actions/Emails/FinalizeEmailSend.php,routes/console.php}'
---

# Commands Actions Emails

## Stalled sends need a sweeper; never re-queue a claimed delivery
A campaign leans on queued jobs to move every delivery, and it only closes when its loader batch finishes and its last send job settles (see emails-jobs.md). A flush, eviction, or queue reset strands the campaign at Sending with no jobs left — and the report refuses to retry it, because retrying is blocked while a campaign is active. `emails:resume` (scheduled every 5 minutes, withoutOverlapping) recovers that.

The split that matters: a delivery still Queued with send_attempted_at null never reached a transport, so it is safely re-dispatched (claim() makes a racing duplicate lose). A delivery already Sending WAS handed over and may have been accepted — those are failed, never re-queued, or recipients get mailed twice. Same reasoning as FinalizeEmailSend.

emails:resume calls FinalizeEmailSend::__invoke with no Batch, which closes the send now, including a campaign whose batch record is already gone, the exact stranding case. With a Batch it only marks loading as ended, and only for the campaign's current batch_id; an older (stopped) batch finishing during a retry is ignored.

## Campaign batches live in the database, not Redis
Correction to "Stalled sends need a sweeper": job batches are stored in the job_batches table (config/queue.php batching.database), not Redis. A Redis flush or eviction loses the queued jobs rather than the batch record, which strands a campaign the same way; the claim/re-queue split and emails:resume behaviour described above still apply. routes/console.php also schedules emails:send-scheduled every minute (withoutOverlapping) to start scheduled drafts.

## Scheduled sends are claimed inside the start transaction
emails:send-scheduled calls StartEmailSend::startScheduled, which checks the draft is still due under the campaign's row lock and clears scheduled_at in the same transaction that queues it. A crash part-way leaves the draft scheduled for the next run; never claim the schedule in a separate statement first. A validation failure unschedules the draft and records schedule_error; an unexpected error records schedule_error but keeps the schedule so the next run retries.

## SES feedback has a sweeper too
routes/console.php schedules emails:dispatch-provider-events every minute (withoutOverlapping, onOneServer). It re-queues stored SES feedback (email_provider_events with processed_at null) that was never dispatched or was dispatched longer ago than MAIL_TRACKING_REDISPATCH_AFTER_MINUTES, mirroring emails:dispatch-tracking-events.

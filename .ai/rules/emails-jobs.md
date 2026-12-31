---
paths:
  - 'app/{Actions/Emails,Jobs}/**'
---

# Emails Jobs

## Hydrate campaign batches in bounded loader chunks
StartEmailSend queues one PrepareEmailSendChunk instead of materializing recipients in the HTTP request. Each loader snapshots at most 200 subscribed recipients, insert-or-ignores the unique (email_id, subscriber_id) delivery rows, pushes their SendEmailDelivery jobs with Queue::bulk outside the batch, and adds only the next loader to the campaign batch. Keep all of them on the configured campaigns queue. While a send rate is configured the loader also waits for its campaign's backlog to drain before loading the next page (see concerns.md).

A failed loader does not touch the campaign status: the deliveries it already queued must still be claimable, and ResolveCampaignOutcome reports Failed when fewer deliveries exist than recipient_count, which offers the rest through QueueRemainingRecipients.

## The campaign batch holds loaders only; delivery rows decide completion
Send jobs stay out of the batch: every batched job locks the one job_batches row when it finishes, which serialized all send workers. The batch's finally (FinishEmailSendLoading) only sets emails.recipients_loaded_at. FinalizeEmailSendIfSettled closes the send once recipients_loaded_at is set, a send run is still open, and no delivery is in flight (Queued or Sending; Sending only once the campaign is no longer active, since queued rows can no longer be claimed). Every settled send job, a send job dropped because it has nothing to claim, SendEmailDelivery::failed(), FinishEmailSendLoading, StopEmailSend and the emails:resume sweep (for stopped campaigns) ask; a cache lock plus the open-run check make it run once. FinalizeEmailSend called with a Batch is a legacy finally callback and only marks loading ended; call it without one to close a send now.

A handover the provider never confirmed is closed in the job as Failed / no_report with send_attempted_at kept, because a row left in Sending would hold the whole campaign open until the stall window passes.

## Retries re-arm in pages too
RetryEmailDeliveries re-arms only the first 200 retryable deliveries (by id, row-locked) in the request. A retry of one page has no batch (batch_id null, recipients_loaded_at set at once); a longer one puts a PrepareEmailRetryChunk in a loader batch for the rest, dispatched before the first page's jobs; each page re-checks retryableFor, so a page never re-arms a row twice. The last page corrects the run's recipient_count. The flash/status behaviour stays the same.

## Every campaign batch records itself before its jobs run
Start, retry and remaining-recipient batches pass RecordCampaignBatch as the batch's before callback, so emails.batch_id names the new batch before any job is pushed. FinishEmailSendLoading ignores a finished batch that is not the campaign's current one (a stopped batch running out its leftovers during a retry); without the before callback a fast batch could finish before batch_id was written and never end its campaign's loading.

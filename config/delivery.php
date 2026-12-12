<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Outbound Send Rate
    |--------------------------------------------------------------------------
    |
    | The maximum number of messages this instance hands to the mail transport
    | per second, across campaign, transactional and automation email. Every
    | provider enforces a quota of its own and rejects the overflow, so this
    | keeps a large campaign from burning through real recipients on
    | throttling errors.
    |
    | 0 disables the limit, which is the default so existing installs keep
    | their current behavior. A new Amazon SES account starts at 14 messages
    | per second; check your provider's quota before raising it. SMTP relays
    | vary widely, so use whatever your relay documents.
    |
    | "transactional_share" is the percentage of that rate reserved for
    | transactional mail, so a large campaign or automation cannot starve
    | receipts and password resets. It is rounded down but never below one
    | message per second; campaigns and automations share the rest, so the
    | two together never exceed the configured rate. Transactional and test
    | mail also take any bulk slot campaigns leave free; campaigns and
    | automations never take a reserved one. A rate of 1, or a share of 0,
    | leaves every send sharing one limit.
    |
    | A send that finds no free slot waits for one inside the worker for up to
    | "max_wait_seconds", then goes back on the queue for a random delay of up
    | to "release_after" seconds, so released jobs do not return together.
    |
    | While a limit is on, a campaign also loads its recipients a few minutes
    | of sending ahead rather than all at once, so every queued delivery gets
    | its turn well inside the time a throttled job may wait for a slot.
    |
    */

    'rate_limit' => [
        'per_second' => (int) env('MAIL_RATE_LIMIT_PER_SECOND', 0),
        'transactional_share' => (int) env('MAIL_RATE_LIMIT_TRANSACTIONAL_SHARE', 20),
        'max_wait_seconds' => (int) env('MAIL_RATE_LIMIT_MAX_WAIT', 10),
        'release_after' => (int) env('MAIL_RATE_LIMIT_RELEASE_AFTER', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Delivery Queues
    |--------------------------------------------------------------------------
    |
    | Tracking, campaign, and transactional work use dedicated queues so a
    | large campaign cannot delay click redirects, tracking projections,
    | transactional mail, automations, media processing, or segment syncing.
    | Scale them independently in config/horizon.php, or point them all back at
    | "default" to run a single pool.
    |
    */

    'queues' => [
        'tracking' => env('MAIL_TRACKING_QUEUE', 'tracking'),
        'campaigns' => env('MAIL_CAMPAIGN_QUEUE', 'campaigns'),
        'transactional' => env('MAIL_TRANSACTIONAL_QUEUE', 'transactional'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Amazon SES API Timeouts
    |--------------------------------------------------------------------------
    |
    | Seconds a send waits to connect to the SES API, and for the whole
    | request. Without them a stalled connection holds the worker until the
    | job's own timeout kills it, after which nobody knows whether SES took
    | the message.
    |
    */

    'ses' => [
        'connect_timeout' => (float) env('MAIL_SES_CONNECT_TIMEOUT', 5),
        'timeout' => (float) env('MAIL_SES_TIMEOUT', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Campaign Attachments
    |--------------------------------------------------------------------------
    |
    | The most a campaign's attachments may add up to, in megabytes. Amazon SES
    | caps a whole message at 40 MB after base64 encoding (about 30 MB of raw
    | files), and every queue worker holds the attachments in memory while it
    | sends, so keep this well under both. Uploads past the limit are refused
    | and a campaign over it cannot be sent.
    |
    */

    'attachments' => [
        'max_total_megabytes' => (int) env('MAIL_ATTACHMENTS_MAX_TOTAL_MB', 25),
    ],

    /*
    |--------------------------------------------------------------------------
    | Stalled Delivery Recovery
    |--------------------------------------------------------------------------
    |
    | Queued sends lean on the queue to keep them moving. Redis is not durable,
    | so a flush, eviction, or queue reset on deploy can strand a delivery with
    | no job left to run it. "emails:resume" sweeps those back onto the queue
    | once they have sat still for this many minutes and nothing is left on
    | their queue that could still run them. With a queue shared with other
    | work (for example "default"), recovery waits until that queue drains.
    |
    | A delivery already claimed for sending is never re-queued, because the
    | transport may have accepted it. Those are failed instead, so an operator
    | can retry them deliberately from the campaign report.
    |
    | Tracking events and SES feedback are stored before they are processed.
    | One still unprocessed this many minutes after its job was queued is
    | queued again by emails:dispatch-tracking-events and
    | emails:dispatch-provider-events. Each dispatch gets the job's own
    | retries; once an event has failed this many processing attempts in
    | total it is marked failed and left alone, so events that can never
    | succeed do not crowd out genuinely lost ones. Pass --retry-failed to
    | either command to try failed events again after a fix.
    |
    */

    'recovery' => [
        'stalled_after_minutes' => (int) env('MAIL_STALLED_AFTER_MINUTES', 15),
        'tracking_redispatch_after_minutes' => (int) env('MAIL_TRACKING_REDISPATCH_AFTER_MINUTES', 5),
        'event_max_processing_attempts' => (int) env('MAIL_EVENT_MAX_PROCESSING_ATTEMPTS', 25),
    ],

];

<?php

namespace App\Enums;

enum EmailDeliveryStatus: string
{
    case Queued = 'queued';
    case Sending = 'sending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Delayed = 'delayed';
    case Bounced = 'bounced';
    case Complained = 'complained';
    case Rejected = 'rejected';
    case Failed = 'failed';
    /** Never handed to the provider because the campaign was stopped. */
    case Cancelled = 'cancelled';

    /**
     * Send problems a deliberate retry may queue again. A temporary bounce
     * (Delayed) is not one: the provider already retried it for hours before
     * reporting it, so it counts toward suppressing the address instead.
     * Permanent bounces and complaints are never retried.
     *
     * @return list<self>
     */
    public static function retryable(): array
    {
        return [self::Failed, self::Rejected];
    }

    /**
     * Outcomes reports count as failed: everything retryable plus temporary
     * bounces.
     *
     * @return list<self>
     */
    public static function failedOrDelayed(): array
    {
        return [...self::retryable(), self::Delayed];
    }

    public function isRetryable(): bool
    {
        return in_array($this, self::retryable(), true);
    }
}

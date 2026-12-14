<?php

declare(strict_types=1);

namespace App\Domain\Messaging;

enum MessageState: string
{
    case Draft = 'draft';
    case Temporary = 'temporarily_failed';
    case Permanent = 'permanently_failed';
    case Queued = 'queued';
    case Assigned = 'assigned';
    case Dispatching = 'dispatching';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Unknown = 'unconfirmed';
    case Partial = 'partial';
    case DeliveryFailed = 'delivery_failed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Suppressed = 'suppressed';

    public function allows(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Draft => [self::Queued, self::Cancelled, self::Suppressed],
            self::Temporary => [self::Cancelled],
            self::Queued => [self::Assigned, self::Cancelled, self::Suppressed],
            self::Assigned => [self::Dispatching, self::Unknown, self::Cancelled, self::Suppressed],
            self::Dispatching => [self::Sent, self::Unknown, self::Partial, self::Failed, self::Temporary, self::Permanent],
            self::Sent => [self::Delivered, self::DeliveryFailed],
            self::Unknown => [self::Sent, self::Delivered, self::Partial, self::Failed, self::Temporary, self::Permanent],
            default => [],
        }, true);
    }
}

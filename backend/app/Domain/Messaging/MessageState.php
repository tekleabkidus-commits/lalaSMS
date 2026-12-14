<?php

declare(strict_types=1);

namespace App\Domain\Messaging;

enum MessageState: string
{
    case Queued = 'queued';
    case Assigned = 'assigned';
    case Dispatching = 'dispatching';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Unknown = 'unknown';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Suppressed = 'suppressed';

    public function allows(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Queued => [self::Assigned, self::Cancelled, self::Suppressed],
            self::Assigned => [self::Dispatching, self::Unknown, self::Cancelled],
            self::Dispatching => [self::Sent, self::Unknown, self::Failed],
            self::Sent => [self::Delivered],
            self::Unknown => [self::Sent, self::Delivered, self::Failed],
            default => [],
        }, true);
    }
}

<?php

namespace App\Enums;

enum DocStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function isPostable(): bool
    {
        return in_array($this, [self::Draft, self::Pending, self::Rejected], true);
    }
}

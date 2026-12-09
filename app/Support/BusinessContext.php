<?php

namespace App\Support;

/** Resolves the active business / branch from the logged-in user (never hardcoded). */
final class BusinessContext
{
    public static function businessId(): ?int
    {
        return auth()->user()?->business_id;
    }

    public static function branchId(): ?int
    {
        return auth()->user()?->branch_id;
    }

    public static function requireBusinessId(): int
    {
        return self::businessId() ?? throw new \DomainException('No business context for this request.');
    }
}

<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

/**
 * Maps Google Business Profile's review star rating — an enum string ONE..FIVE, or
 * occasionally a numeric — to an int 1..5. Anything unknown/unrated → 0 (the prior
 * behavior for genuinely-absent ratings). Fixes the (int)-cast bug that stored 0 for
 * every real (enum) review.
 */
final class GbpRating
{
    /** @var array<string,int> */
    private const ENUM = ['ONE' => 1, 'TWO' => 2, 'THREE' => 3, 'FOUR' => 4, 'FIVE' => 5];

    public static function fromGoogle(mixed $raw): int
    {
        if (is_int($raw)) {
            return $raw >= 1 && $raw <= 5 ? $raw : 0;
        }
        if (is_string($raw)) {
            $upper = strtoupper(trim($raw));
            if (isset(self::ENUM[$upper])) {
                return self::ENUM[$upper];
            }
            if (ctype_digit($upper)) {
                $n = (int) $upper;

                return $n >= 1 && $n <= 5 ? $n : 0;
            }
        }

        return 0;
    }
}

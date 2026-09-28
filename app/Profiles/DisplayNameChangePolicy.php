<?php

declare(strict_types=1);

namespace App\Profiles;

use App\Models\Profile;
use Carbon\CarbonImmutable;

/**
 * Whether a profile's display name may change now. ADR 0007.
 *
 * Creating a profile is not a change and is never asked about here. After it:
 *
 *   * one correction inside the first twenty-four hours, which does NOT spend
 *     the thirty-day allowance;
 *   * after that, one real change every thirty days.
 *
 * Only real changes are asked about. A save of the same normalized name is not
 * a change and SaveProfile answers it before reaching this class — a retry
 * must never spend an allowance.
 *
 * DERIVED, NOT STORED
 *
 * The inputs are `created_at` and `display_name_changed_at`. Whether the last
 * change was the correction is whether it happened before the correction
 * window closed; nothing records it separately.
 *
 * BOUNDARIES ARE HALF-OPEN
 *
 * The correction window is [created, created + 24h), and a change becomes
 * allowed again AT the instant returned, not after it. That is what makes the
 * returned instant honest: a member told "from 14:00" can rename at 14:00.
 */
final class DisplayNameChangePolicy
{
    public const CORRECTION_WINDOW_HOURS = 24;

    public const CHANGE_INTERVAL_DAYS = 30;

    /**
     * When the name may next change, or null when it may change now.
     */
    public static function nextChangeAt(Profile $profile, CarbonImmutable $now): ?CarbonImmutable
    {
        $lastChange = $profile->display_name_changed_at;

        if ($lastChange === null) {
            // Never changed: either the correction or the first real change,
            // and both are available.
            return null;
        }

        $correctionEnds = $profile->created_at->addHours(self::CORRECTION_WINDOW_HOURS);

        if ($lastChange->lessThan($correctionEnds)) {
            // The last change was the correction. It spends nothing beyond
            // itself, so the next change waits only for the window to close.
            return $now->lessThan($correctionEnds) ? $correctionEnds : null;
        }

        $next = $lastChange->addDays(self::CHANGE_INTERVAL_DAYS);

        return $now->lessThan($next) ? $next : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Profiles;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * A real display-name change the policy does not allow yet. ADR 0007.
 *
 * Carries the instant the change becomes allowed, so the client can say when
 * rather than only that. It carries nothing about the profile: the caller owns
 * it and already has its current name, and no previous name exists to attach.
 */
final class DisplayNameChangeRefused extends RuntimeException
{
    /** The stable wire reason. Renaming it is a breaking contract change. */
    public const REASON = 'display_name_change_too_soon';

    public function __construct(public readonly CarbonImmutable $nextChangeAt)
    {
        parent::__construct('The display name was changed too recently to change again yet.');
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * The reverse proxies whose forwarding headers this service believes.
 *
 * WHY THIS IS CONFIGURATION AND NOT A GUESS
 *
 * `$request->ip()` is the throttle key for every per-address budget. Behind a
 * reverse proxy the TCP peer is the proxy, so without trust every pilot member
 * shares one bucket and one tester's retries lock out the rest. With too much
 * trust the opposite happens: anyone can send `X-Forwarded-For` and choose
 * their own bucket, which makes the limit decorative.
 *
 * So trust is an explicit list of addresses or CIDR ranges, read from
 * `RIDEMATE_TRUSTED_PROXIES`, and nothing else:
 *
 *   - Unset or empty trusts nobody. That is today's behaviour, and it is what
 *     local development and a server without a proxy in front both need.
 *   - `*`, `**`, `REMOTE_ADDR`, `PRIVATE_SUBNETS` and a `/0` range are
 *     REFUSED. Each means "trust whoever connects", which is only safe if the
 *     network guarantees the proxy is the sole peer — a property of the host,
 *     not of this file, and one that silently stops being true the day a port
 *     is opened.
 *   - Anything that is not an IP address or a CIDR range is refused, and so is
 *     an empty entry. A typo must not quietly become "trust nobody" (every
 *     member shares a bucket) or, worse, a partial list that trusts less than
 *     the operator believes.
 *
 * Refusing is a thrown exception at boot — see AppServiceProvider — the same
 * way an unusable rate-limit budget is refused, so a malformed value stops the
 * deployment rather than the first sign-in.
 */
final class TrustedProxies
{
    public const ENV_KEY = 'RIDEMATE_TRUSTED_PROXIES';

    /**
     * The validated list from configuration.
     *
     * @return list<string>
     */
    public static function configured(): array
    {
        return self::parse(config('ridemate.proxies.trusted'));
    }

    /**
     * @return list<string>
     */
    public static function parse(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (! is_string($value)) {
            throw self::malformed('it is not a comma-separated list');
        }

        if (trim($value) === '') {
            return [];
        }

        $proxies = [];

        foreach (explode(',', $value) as $position => $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                throw self::malformed(sprintf('entry %d is empty', $position + 1));
            }

            if (! self::isAddressOrRange($entry)) {
                throw self::malformed(sprintf(
                    'entry %d ("%s") is not an IP address or a CIDR range with a non-zero prefix',
                    $position + 1,
                    $entry,
                ));
            }

            $proxies[] = $entry;
        }

        return $proxies;
    }

    private static function isAddressOrRange(string $entry): bool
    {
        if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        $parts = explode('/', $entry);

        if (count($parts) !== 2 || preg_match('/^[0-9]{1,3}$/', $parts[1]) !== 1) {
            return false;
        }

        [$address, $prefix] = [$parts[0], (int) $parts[1]];

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefix >= 1 && $prefix <= 32;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $prefix >= 1 && $prefix <= 128;
        }

        return false;
    }

    private static function malformed(string $reason): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            '%s is malformed: %s. Set it to a comma-separated list of proxy IP addresses or CIDR '
            .'ranges, or leave it unset to trust no proxy.',
            self::ENV_KEY,
            $reason,
        ));
    }
}

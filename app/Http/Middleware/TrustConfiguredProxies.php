<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\TrustedProxies;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

/**
 * Laravel's proxy trust, narrowed to exactly what `RIDEMATE_TRUSTED_PROXIES`
 * names.
 *
 * Replaces the framework's `TrustProxies` in the global stack rather than
 * configuring it, because the framework version has fallbacks this service
 * must not inherit: with no list configured it trusts EVERY peer whenever the
 * request's own Host header ends in `.on-forge.com` or `.on-vapor.com` — a
 * header the client writes — and it also consults `config('trustedproxy')`.
 * Here the validated list is the only input. See `TrustedProxies`.
 *
 * TWO HEADERS, NOT SIX
 *
 * `X-Forwarded-For` because the client address is the throttle key, and
 * `X-Forwarded-Proto` because TLS terminates at the proxy and the request has
 * to know it arrived over HTTPS. Not Host, Port or Prefix: a common proxy
 * configuration passes those through from the client untouched, which would
 * let a caller behind a TRUSTED proxy rewrite them, and nothing here needs
 * them. The parent's `handle()` resets the trusted list on every request
 * before this method runs, so nothing leaks between requests.
 */
final class TrustConfiguredProxies extends TrustProxies
{
    private const TRUSTED_HEADERS = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO;

    /** @var int */
    protected $headers = self::TRUSTED_HEADERS;

    protected function setTrustedProxyIpAddresses(Request $request): void
    {
        $proxies = TrustedProxies::configured();

        if ($proxies === []) {
            return;
        }

        $request->setTrustedProxies($proxies, self::TRUSTED_HEADERS);
    }

    /**
     * The fixed header set, never the static override `TrustProxies::withHeaders()`
     * would install.
     */
    protected function headers(): int
    {
        return self::TRUSTED_HEADERS;
    }
}

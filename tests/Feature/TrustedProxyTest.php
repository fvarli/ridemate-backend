<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use App\Support\TrustedProxies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Whose address a request is, behind a reverse proxy and without one.
 *
 * The address is the key for every per-address budget, so this is the test of
 * two opposite failures: a proxy that makes every pilot member share one
 * bucket, and a header that lets a caller pick their own. The probe routes
 * are registered here, not in the application, and pass through the real
 * global middleware stack like any API route.
 */
final class TrustedProxyTest extends TestCase
{
    private const PROXY = '10.0.0.5';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_probe/client', static fn (Request $request): JsonResponse => new JsonResponse([
            'ip' => $request->ip(),
            'secure' => $request->secure(),
            'host' => $request->getHost(),
        ]));

        Route::post('/_probe/throttled', static fn (): Response => new Response(status: 204))
            ->middleware('throttle:rm-otp-request');
    }

    protected function tearDown(): void
    {
        // Symfony keeps trusted proxies in static state; leave none behind.
        Request::setTrustedProxies([], 0);

        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{ip: string, secure: bool, host: string}
     */
    private function probe(string $peer, array $headers = [], string $url = '/_probe/client'): array
    {
        /** @var array{ip: string, secure: bool, host: string} $body */
        $body = $this->withServerVariables(['REMOTE_ADDR' => $peer])
            ->withHeaders($headers)
            ->getJson($url)
            ->assertOk()
            ->json();

        return $body;
    }

    private function trust(string $value): void
    {
        config(['ridemate.proxies.trusted' => $value]);
    }

    // --------------------------------------------------- nothing configured

    public function test_with_no_proxy_configured_forwarding_headers_cannot_choose_the_address(): void
    {
        config(['ridemate.proxies.trusted' => null]);

        $seen = $this->probe('203.0.113.10', [
            'X-Forwarded-For' => '198.51.100.1',
            'X-Forwarded-Proto' => 'https',
        ]);

        self::assertSame('203.0.113.10', $seen['ip']);
        self::assertFalse($seen['secure']);
    }

    /**
     * The framework's own middleware trusts every peer when the Host header —
     * which the client writes — ends in a hosting provider's domain. This
     * service does not inherit that.
     */
    public function test_a_hosting_provider_host_name_does_not_turn_trust_on(): void
    {
        config(['ridemate.proxies.trusted' => null]);

        $seen = $this->probe(
            '203.0.113.10',
            ['X-Forwarded-For' => '198.51.100.1'],
            'http://ridemate.on-forge.com/_probe/client',
        );

        self::assertSame('ridemate.on-forge.com', $seen['host']);
        self::assertSame('203.0.113.10', $seen['ip']);
    }

    // ------------------------------------------------------ proxy configured

    public function test_a_trusted_proxy_forwards_the_real_client_address_and_scheme(): void
    {
        $this->trust(self::PROXY);

        $seen = $this->probe(self::PROXY, [
            'X-Forwarded-For' => '198.51.100.1',
            'X-Forwarded-Proto' => 'https',
        ]);

        self::assertSame('198.51.100.1', $seen['ip']);
        self::assertTrue($seen['secure']);
    }

    public function test_clients_behind_a_trusted_range_are_told_apart(): void
    {
        $this->trust('10.0.0.0/24, 2001:db8::/32');

        $first = $this->probe('10.0.0.7', ['X-Forwarded-For' => '198.51.100.1']);
        $second = $this->probe('10.0.0.8', ['X-Forwarded-For' => '198.51.100.2']);
        $third = $this->probe('2001:db8::1', ['X-Forwarded-For' => '198.51.100.3']);

        self::assertSame('198.51.100.1', $first['ip']);
        self::assertSame('198.51.100.2', $second['ip']);
        self::assertSame('198.51.100.3', $third['ip']);
    }

    /**
     * A proxy appends the peer it saw to whatever the client sent. The
     * address is read from the right, so a value the client prepended is
     * never the one chosen.
     */
    public function test_a_client_cannot_spoof_through_a_trusted_proxy_by_prepending(): void
    {
        $this->trust(self::PROXY);

        $seen = $this->probe(self::PROXY, ['X-Forwarded-For' => '192.0.2.99, 198.51.100.7']);

        self::assertSame('198.51.100.7', $seen['ip']);
    }

    public function test_forwarding_headers_from_an_untrusted_peer_are_ignored(): void
    {
        $this->trust(self::PROXY);

        $seen = $this->probe('203.0.113.9', [
            'X-Forwarded-For' => '198.51.100.1',
            'X-Forwarded-Proto' => 'https',
        ]);

        self::assertSame('203.0.113.9', $seen['ip']);
        self::assertFalse($seen['secure']);
    }

    /**
     * Only the client address and the scheme are believed. A proxy commonly
     * passes X-Forwarded-Host through from the client untouched.
     */
    public function test_a_trusted_proxy_cannot_relay_a_forwarded_host(): void
    {
        $this->trust(self::PROXY);

        $plain = $this->probe(self::PROXY);
        $forwarded = $this->probe(self::PROXY, ['X-Forwarded-Host' => 'attacker.example']);

        self::assertSame($plain['host'], $forwarded['host']);
        self::assertNotSame('attacker.example', $forwarded['host']);
    }

    // --------------------------------------------------------- rate limiting

    public function test_the_budget_follows_the_forwarded_client_behind_a_trusted_proxy(): void
    {
        $this->trust(self::PROXY);
        $budget = (int) config('ridemate.rate_limits.otp_request_per_ip_per_hour');
        $via = fn (string $client) => $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])
            ->withHeaders(['X-Forwarded-For' => $client])
            ->postJson('/_probe/throttled');

        for ($i = 0; $i < $budget; $i++) {
            $via('198.51.100.1')->assertNoContent();
        }

        $via('198.51.100.1')->assertTooManyRequests();
        $via('198.51.100.2')->assertNoContent();
    }

    public function test_without_a_trusted_proxy_a_forged_header_does_not_buy_a_fresh_budget(): void
    {
        config(['ridemate.proxies.trusted' => null]);
        $budget = (int) config('ridemate.rate_limits.otp_request_per_ip_per_hour');

        for ($i = 0; $i < $budget; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
                ->withHeaders(['X-Forwarded-For' => "198.51.100.$i"])
                ->postJson('/_probe/throttled')
                ->assertNoContent();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.250'])
            ->postJson('/_probe/throttled')
            ->assertTooManyRequests();
    }

    // --------------------------------------------------------- configuration

    public function test_unset_or_blank_configuration_trusts_nobody(): void
    {
        self::assertSame([], TrustedProxies::parse(null));
        self::assertSame([], TrustedProxies::parse(''));
        self::assertSame([], TrustedProxies::parse('   '));
    }

    public function test_addresses_and_ranges_are_accepted_and_trimmed(): void
    {
        self::assertSame(
            ['10.0.0.5', '172.16.0.0/12', '::1', '2001:db8::/32'],
            TrustedProxies::parse(' 10.0.0.5 ,172.16.0.0/12, ::1,2001:db8::/32 '),
        );
    }

    #[DataProvider('malformed')]
    public function test_malformed_configuration_is_refused(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(TrustedProxies::ENV_KEY);

        TrustedProxies::parse($value);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformed(): array
    {
        return [
            'wildcard' => ['*'],
            'double wildcard' => ['**'],
            'the calling peer' => ['REMOTE_ADDR'],
            'every private range' => ['PRIVATE_SUBNETS'],
            'ipv4 catch-all' => ['0.0.0.0/0'],
            'ipv6 catch-all' => ['::/0'],
            'host name' => ['proxy.internal'],
            'impossible address' => ['10.0.0.256'],
            'ipv4 prefix too long' => ['10.0.0.0/33'],
            'ipv6 prefix too long' => ['2001:db8::/129'],
            'empty prefix' => ['10.0.0.0/'],
            'signed prefix' => ['10.0.0.0/+8'],
            'two prefixes' => ['10.0.0.0/8/8'],
            'empty entry' => ['10.0.0.5,,10.0.0.6'],
            'trailing comma' => ['10.0.0.5,'],
            'space separated' => ['10.0.0.5 10.0.0.6'],
            'not a string' => [true],
        ];
    }

    public function test_a_malformed_value_stops_the_application_at_boot(): void
    {
        $this->trust('10.0.0.5,*');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(TrustedProxies::ENV_KEY);

        (new AppServiceProvider($this->app))->boot();
    }
}

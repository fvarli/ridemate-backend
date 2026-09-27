<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuthSession;
use App\Otp\OtpChannel;
use App\Otp\OtpScope;
use App\Otp\OtpService;
use App\Otp\Sms\LocalEchoSmsSender;
use App\Otp\Sms\NullSmsSender;
use App\Otp\Sms\OperatorRelaySmsSender;
use App\Otp\Sms\SmsDeliveryFailed;
use App\Otp\Sms\SmsSender;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/**
 * Pilot sign-in through a human operator: where the code goes, who may turn it
 * on, and what it must never reach.
 *
 * The sender writes live passcodes and FULL phone numbers to disk, which is a
 * deliberate widening over the local echo. So the tests that carry weight are
 * the ones about the gate in front of it and the places it must not write to.
 *
 * Storage is redirected to a throwaway directory for every test, so running
 * the suite can never touch — or delete — a real operator's relay entries.
 */
final class OperatorRelaySmsSenderTest extends TestCase
{
    use CleansCommittedRows;

    /**
     * Truncation, not RefreshDatabase: `SendPasscode` refuses to run inside a
     * transaction, and the end-to-end tests go through it. See
     * PasscodeDeliveryTest.
     */
    use DatabaseTruncation;

    /** @var list<string> */
    protected array $tablesToTruncate = ['accounts', 'auth_sessions', 'auth_tokens', 'otp_challenges'];

    private const PHONE = '+905321234567';

    private const OTHER_PHONE = '+905329876543';

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().'/ridemate-relay-'.bin2hex(random_bytes(6));
        mkdir($this->storage.'/app', 0700, true);
        $this->app->useStoragePath($this->storage);

        config(['ridemate.sms.operator_relay_acknowledged' => false]);
    }

    protected function tearDown(): void
    {
        $this->truncateCommittedAuthRows();

        $this->removeTree($this->storage);

        parent::tearDown();
    }

    // ------------------------------------------------------------ resolution

    public function test_the_driver_resolves_in_testing_without_the_acknowledgement(): void
    {
        self::assertSame('testing', $this->app->environment());

        self::assertInstanceOf(OperatorRelaySmsSender::class, $this->resolve());
    }

    public function test_the_driver_resolves_in_local_without_the_acknowledgement(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'local');

        self::assertInstanceOf(OperatorRelaySmsSender::class, $this->resolve());
    }

    /**
     * CARRIES WEIGHT. The driver value alone cannot activate it on a server.
     */
    #[DataProvider('gatedEnvironments')]
    public function test_a_deployed_environment_refuses_without_the_acknowledgement(string $environment): void
    {
        $this->app->detectEnvironment(static fn (): string => $environment);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('RIDEMATE_SMS_OPERATOR_RELAY_ACKNOWLEDGED');
        $this->resolve();
    }

    /** @return array<string, array{string}> */
    public static function gatedEnvironments(): array
    {
        return [
            'production' => ['production'],
            // Not an allowlist of dangerous names: anything that is not local
            // development or the suite is treated as a real deployment.
            'staging' => ['staging'],
        ];
    }

    public function test_production_resolves_once_the_pilot_is_acknowledged(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['ridemate.sms.operator_relay_acknowledged' => true]);

        self::assertInstanceOf(OperatorRelaySmsSender::class, $this->resolve());
    }

    /**
     * Exactly `true`. `env()` turns the literal `true` into a boolean; a value
     * that merely looks affirmative is a typo, and a typo must not open this.
     */
    #[DataProvider('almostAcknowledgements')]
    public function test_only_a_literal_true_acknowledges(mixed $value): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['ridemate.sms.operator_relay_acknowledged' => $value]);

        $this->expectException(RuntimeException::class);
        $this->resolve();
    }

    /** @return array<string, array{mixed}> */
    public static function almostAcknowledgements(): array
    {
        return [
            'string true' => ['true'],
            'one' => ['1'],
            'integer one' => [1],
            'yes' => ['yes'],
            'null' => [null],
        ];
    }

    /** The acknowledgement opens this driver, not the others. */
    public function test_the_acknowledgement_does_not_open_the_local_echo(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['ridemate.sms.operator_relay_acknowledged' => true]);

        $this->expectException(RuntimeException::class);
        $this->resolve('local_echo');
    }

    public function test_null_is_still_the_refusing_default(): void
    {
        self::assertInstanceOf(NullSmsSender::class, $this->resolve('null'));
    }

    public function test_an_unknown_driver_is_still_a_configuration_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolve('operator-relay');
    }

    // -------------------------------------------------------------- delivery

    public function test_the_issued_passcode_is_written_with_the_full_number(): void
    {
        $this->resolve();

        $this->postJson('/api/v1/auth/otp', ['phone' => self::PHONE])->assertStatus(202);

        $entries = OperatorRelaySmsSender::unexpired();
        self::assertCount(1, $entries);
        self::assertSame(self::PHONE, $entries[0]['phone']);

        // The code in the sink is the code OtpService hashed: it verifies.
        self::assertTrue(app(OtpService::class)->verify(
            OtpChannel::Sms,
            self::PHONE,
            $entries[0]['code'],
            OtpScope::standalone(),
        ));
    }

    /** CARRIES WEIGHT. Several testers at once, which the local echo cannot do. */
    public function test_two_numbers_are_both_waiting_for_the_operator(): void
    {
        $this->resolve();

        $this->postJson('/api/v1/auth/otp', ['phone' => self::PHONE])->assertStatus(202);
        $this->postJson('/api/v1/auth/otp', ['phone' => self::OTHER_PHONE])->assertStatus(202);

        $phones = array_column(OperatorRelaySmsSender::unexpired(), 'phone');
        sort($phones);

        self::assertSame([self::PHONE, self::OTHER_PHONE], $phones);
    }

    /**
     * One entry per number, and it is the newest — the only one issuance
     * leaves live.
     */
    public function test_a_new_passcode_for_a_number_replaces_its_old_entry(): void
    {
        $sender = new OperatorRelaySmsSender;
        $sender->sendPasscode(self::PHONE, '111111');
        $sender->sendPasscode(self::PHONE, '222222');

        $entries = OperatorRelaySmsSender::unexpired();

        self::assertCount(1, $entries);
        self::assertSame('222222', $entries[0]['code']);
        self::assertCount(1, $this->filesIn(OperatorRelaySmsSender::directory()));
    }

    public function test_the_directory_and_entries_are_owner_only(): void
    {
        (new OperatorRelaySmsSender)->sendPasscode(self::PHONE, '482913');

        self::assertSame(0700, fileperms(OperatorRelaySmsSender::directory()) & 0777);
        self::assertSame(0600, fileperms(OperatorRelaySmsSender::entryPath(self::PHONE)) & 0777);
    }

    /** A directory loosened by hand is tightened again on the next write. */
    public function test_a_loosened_directory_is_tightened(): void
    {
        mkdir(OperatorRelaySmsSender::directory(), 0755);
        chmod(OperatorRelaySmsSender::directory(), 0755);

        (new OperatorRelaySmsSender)->sendPasscode(self::PHONE, '482913');

        self::assertSame(0700, fileperms(OperatorRelaySmsSender::directory()) & 0777);
    }

    /** A listing of the directory is not a phone book. */
    public function test_file_names_do_not_carry_the_number(): void
    {
        (new OperatorRelaySmsSender)->sendPasscode(self::PHONE, '482913');

        foreach ($this->filesIn(OperatorRelaySmsSender::directory()) as $name) {
            self::assertStringNotContainsString('5321234567', $name);
        }
    }

    /**
     * It cannot be committed: `storage/app/.gitignore` ignores everything that
     * is not private/ or public/. Asserted against the real storage path, not
     * the throwaway one these tests write to.
     */
    public function test_the_sink_sits_under_an_ignored_directory(): void
    {
        $this->app->useStoragePath(base_path('storage'));

        try {
            self::assertSame(base_path('storage/app/operator-relay'), OperatorRelaySmsSender::directory());
        } finally {
            $this->app->useStoragePath($this->storage);
        }

        $ignore = (string) file_get_contents(base_path('storage/app/.gitignore'));
        self::assertSame(['*', '!private/', '!public/', '!.gitignore'], array_values(array_filter(explode("\n", $ignore))));
    }

    /** Bounded: every write clears what can no longer be live. */
    public function test_a_write_prunes_entries_older_than_the_passcode_lifetime(): void
    {
        $sender = new OperatorRelaySmsSender;
        $sender->sendPasscode(self::OTHER_PHONE, '111111');

        $stale = time() - (int) config('ridemate.otp.ttl') - 1;
        touch(OperatorRelaySmsSender::entryPath(self::OTHER_PHONE), $stale);
        $abandoned = OperatorRelaySmsSender::directory().'/.relay-abandoned';
        file_put_contents($abandoned, 'half an entry');
        touch($abandoned, $stale);

        $sender->sendPasscode(self::PHONE, '222222');

        self::assertFileDoesNotExist(OperatorRelaySmsSender::entryPath(self::OTHER_PHONE));
        self::assertFileDoesNotExist($abandoned);
        self::assertFileExists(OperatorRelaySmsSender::entryPath(self::PHONE));
    }

    /**
     * CARRIES WEIGHT. The existing failure path, unchanged: the sender throws
     * the existing exception, and the endpoint answers the existing 500.
     */
    public function test_a_sink_that_cannot_be_written_is_the_existing_delivery_failure(): void
    {
        // A file where the directory should be: mkdir cannot succeed.
        file_put_contents(OperatorRelaySmsSender::directory(), '');

        try {
            (new OperatorRelaySmsSender)->sendPasscode(self::PHONE, '482913');
            self::fail('the write should have failed');
        } catch (SmsDeliveryFailed $e) {
            self::assertStringNotContainsString(self::PHONE, $e->getMessage());
            self::assertStringNotContainsString('482913', $e->getMessage());
        }

        $this->resolve();
        $this->postJson('/api/v1/auth/otp', ['phone' => self::PHONE])->assertStatus(500);
    }

    // -------------------------------------------------------------- security

    /**
     * CARRIES WEIGHT. The sink is the ONLY place the code and number go.
     *
     * A spy on the logger sees every call the application makes to it,
     * including the request log line and the exception reporter.
     */
    public function test_neither_code_nor_number_reaches_the_application_log(): void
    {
        $this->resolve();
        $log = Log::spy();

        $code = $this->signInThroughTheOperator(self::PHONE);

        $leaks = static fn (...$args): bool => str_contains((string) json_encode($args), $code)
            || str_contains((string) json_encode($args), '5321234567');

        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log'] as $method) {
            $log->shouldNotHaveReceived($method, $leaks);
        }

        // Non-vacuity: the logger really was in the path.
        $log->shouldHaveReceived('info')->withArgs(static fn (string $message): bool => $message === 'http_request');
    }

    /**
     * Proven against a real log FILE as well, for AuthLogHygieneTest's reason:
     * what reaches disk depends on the formatter, not only on what was passed.
     */
    public function test_neither_code_nor_number_reaches_the_log_file(): void
    {
        $this->resolve();

        $log = $this->storage.'/relay-hygiene.log';
        config([
            'logging.default' => 'relay_hygiene',
            'logging.channels.relay_hygiene' => ['driver' => 'single', 'path' => $log, 'level' => 'debug'],
        ]);

        $code = $this->signInThroughTheOperator(self::PHONE);

        $contents = (string) file_get_contents($log);
        self::assertStringContainsString('http_request', $contents);
        self::assertStringNotContainsString($code, $contents);
        self::assertStringNotContainsString('5321234567', $contents);
    }

    /** It never writes where the local echo does. */
    public function test_nothing_is_written_to_the_local_echo_file(): void
    {
        (new OperatorRelaySmsSender)->sendPasscode(self::PHONE, '482913');

        self::assertFileDoesNotExist(LocalEchoSmsSender::path());
    }

    // ------------------------------------------------------------ end to end

    /**
     * CARRIES WEIGHT. The whole pilot flow, through the real endpoints and
     * the real operator command, with nothing but the sink in between.
     */
    public function test_a_tester_signs_in_with_a_code_the_operator_relayed(): void
    {
        $this->resolve();

        $this->signInThroughTheOperator(self::PHONE);

        self::assertSame(1, AuthSession::query()->count());
    }

    // ------------------------------------------------------------ helpers

    private function resolve(string $driver = 'operator_relay'): SmsSender
    {
        config(['ridemate.sms.driver' => $driver]);
        $this->app->forgetInstance(SmsSender::class);

        return app(SmsSender::class);
    }

    /** Request, read the operator command as an operator would, verify. */
    private function signInThroughTheOperator(string $phone): string
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => $phone])->assertStatus(202);

        Artisan::call('ridemate:otp:relay');
        $output = Artisan::output();

        self::assertSame(1, preg_match('/'.preg_quote($phone, '/').'\s*\|\s*(\d{6})\s*\|/', $output, $match), $output);
        $code = $match[1] ?? '';
        self::assertNotSame('', $code);

        $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $code])
            ->assertStatus(200)
            ->assertJsonStructure(['access_token', 'refresh_token', 'token_type', 'expires_in', 'session_id']);

        return $code;
    }

    /** @return list<string> */
    private function filesIn(string $directory): array
    {
        return array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
    }

    private function removeTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
            $this->removeTree($path.'/'.$name);
        }

        rmdir($path);
    }
}

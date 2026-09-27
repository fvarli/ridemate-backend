<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Otp\Sms\OperatorRelaySmsSender;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The operator's view of the passcodes waiting to be relayed.
 *
 * What this prints is live credentials beside full phone numbers, so the tests
 * that carry weight are about what it leaves out — expired entries, anything
 * else in the directory — and about it changing nothing, including the expired
 * entries it declines to show.
 */
final class RelayPasscodesCommandTest extends TestCase
{
    private const COMMAND = 'ridemate:otp:relay';

    private const PHONE = '+905321234567';

    private const OTHER_PHONE = '+905329876543';

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        // Never the real storage directory: the suite must not read, or
        // disturb, a real operator's entries.
        $this->storage = sys_get_temp_dir().'/ridemate-relay-'.bin2hex(random_bytes(6));
        mkdir($this->storage.'/app', 0700, true);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        $directory = $this->storage.'/app/operator-relay';

        foreach (is_dir($directory) ? array_diff(scandir($directory) ?: [], ['.', '..']) : [] as $name) {
            unlink($directory.'/'.$name);
        }

        if (is_dir($directory)) {
            rmdir($directory);
        }

        rmdir($this->storage.'/app');
        rmdir($this->storage);

        parent::tearDown();
    }

    public function test_it_lists_every_waiting_number_with_its_code_and_time(): void
    {
        $sender = new OperatorRelaySmsSender;
        $sender->sendPasscode(self::PHONE, '482913');
        $sender->sendPasscode(self::OTHER_PHONE, '705126');

        [$exit, $output] = $this->relay();

        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('/\+905321234567\s*\|\s*482913\s*\|\s*\d{4}-\d{2}-\d{2}T/', $output);
        self::assertMatchesRegularExpression('/\+905329876543\s*\|\s*705126\s*\|\s*\d{4}-\d{2}-\d{2}T/', $output);
        self::assertStringContainsString('only to the invited tester', $output);
    }

    public function test_an_empty_sink_says_so(): void
    {
        [$exit, $output] = $this->relay();

        self::assertSame(0, $exit);
        self::assertStringContainsString('No unexpired relay passcodes.', $output);
    }

    /** CARRIES WEIGHT. A code past the passcode lifetime is not offered. */
    public function test_an_entry_older_than_the_passcode_lifetime_is_left_out(): void
    {
        $sender = new OperatorRelaySmsSender;
        $sender->sendPasscode(self::OTHER_PHONE, '111111');

        $this->travel((int) config('ridemate.otp.ttl') - 1)->seconds();
        $sender->sendPasscode(self::PHONE, '222222');

        // The first is now past its lifetime; the second is not.
        $this->travel(2)->seconds();

        [$exit, $output] = $this->relay();

        self::assertSame(0, $exit);
        self::assertStringContainsString('222222', $output);
        self::assertStringNotContainsString('111111', $output);
        self::assertStringNotContainsString(self::OTHER_PHONE, $output);

        $this->travel((int) config('ridemate.otp.ttl'))->seconds();

        self::assertStringContainsString('No unexpired relay passcodes.', $this->relay()[1]);
    }

    /**
     * CARRIES WEIGHT. Reading changes nothing — not even the expired entries
     * it will not show. Pruning is the sender's job, on its next write.
     */
    public function test_the_command_does_not_mutate_the_sink(): void
    {
        (new OperatorRelaySmsSender)->sendPasscode(self::PHONE, '222222');

        // An entry the command will decline to show, which it must also
        // decline to delete.
        file_put_contents(OperatorRelaySmsSender::entryPath(self::OTHER_PHONE), json_encode([
            'phone' => self::OTHER_PHONE,
            'code' => '111111',
            'issued_at' => now()->subSeconds((int) config('ridemate.otp.ttl') + 1)->toIso8601String(),
        ]));

        $before = $this->snapshot();
        clearstatcache();

        [, $output] = $this->relay();
        $this->relay();

        clearstatcache();
        self::assertSame($before, $this->snapshot());

        // Non-vacuity: the expired entry really was one it declined to show.
        self::assertStringContainsString('222222', $output);
        self::assertStringNotContainsString('111111', $output);
    }

    /** CARRIES WEIGHT. No database, and no log line. */
    public function test_the_command_queries_nothing_and_logs_nothing(): void
    {
        (new OperatorRelaySmsSender)->sendPasscode(self::PHONE, '482913');

        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
            $logged[] = $e->message;
        });

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            [$exit] = $this->relay();
        } finally {
            DB::disableQueryLog();
        }

        self::assertSame(0, $exit);
        self::assertSame([], DB::getQueryLog());
        self::assertSame([], $logged);
    }

    /**
     * CARRIES WEIGHT. Least disclosure: only well-formed relay entries, and
     * only their three fields.
     */
    public function test_nothing_but_relay_entries_is_printed(): void
    {
        (new OperatorRelaySmsSender)->sendPasscode(self::PHONE, '482913');

        $directory = OperatorRelaySmsSender::directory();
        file_put_contents($directory.'/notes.txt', 'UNRELATED-NOTE +905320000001');
        file_put_contents($directory.'/.relay-inflight', '{"phone":"+905320000002","code":"999999"');
        file_put_contents($directory.'/broken.json', '{"phone":"+905320000003"}');
        file_put_contents($directory.'/extra.json', json_encode([
            'phone' => '+905320000004',
            'code' => '777777',
            'issued_at' => 'not a time',
        ]));

        [, $output] = $this->relay();

        self::assertStringContainsString(self::PHONE, $output);

        foreach (['UNRELATED-NOTE', '+905320000001', '+905320000002', '999999', '+905320000003', '+905320000004', '777777'] as $absent) {
            self::assertStringNotContainsString($absent, $output);
        }

        // The file name is a hash of the number; it is not shown either.
        self::assertStringNotContainsString(
            basename(OperatorRelaySmsSender::entryPath(self::PHONE), '.json'),
            $output,
        );
    }

    /** @return array{int, string} */
    private function relay(): array
    {
        $exit = Artisan::call(self::COMMAND);

        return [$exit, Artisan::output()];
    }

    /** @return array<string, array{string, int, int}> */
    private function snapshot(): array
    {
        $directory = OperatorRelaySmsSender::directory();
        $state = ['.' => ['', (int) fileperms($directory), (int) filemtime($directory)]];

        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $name) {
            $path = $directory.'/'.$name;
            $state[$name] = [(string) file_get_contents($path), (int) fileperms($path), (int) filemtime($path)];
        }

        ksort($state);

        return $state;
    }
}

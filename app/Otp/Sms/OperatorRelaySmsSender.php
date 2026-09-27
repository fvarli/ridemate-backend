<?php

declare(strict_types=1);

namespace App\Otp\Sms;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use RuntimeException;
use Throwable;

/**
 * Pilot sign-in without an SMS provider: a human operator relays the code.
 *
 * WHAT THIS IS
 *
 * Temporary pilot infrastructure, not an SMS adapter. No message is sent. The
 * passcode `OtpService` already generated, hashed and committed is written to
 * a file the operator reads with `ridemate:otp:relay`, and the operator passes
 * it to the invited tester by whatever channel they already share. The
 * operator is therefore the human gate for who gets in: a number nobody
 * invited produces an entry nobody relays. There is deliberately no allowlist
 * in code — that would be a second, weaker version of the same judgement.
 *
 * Nothing about the credential changes. Same code, same lifetime, same
 * attempt ceiling, same cooldown; this is only where the code goes after
 * issuance, which is all an `SmsSender` decides.
 *
 * FAIL CLOSED OUTSIDE AN ACKNOWLEDGED PILOT
 *
 * Selecting the driver is not enough. Outside `local` and `testing` the
 * constructor also requires `ridemate.sms.operator_relay_acknowledged` to be
 * exactly `true` — a second, separately named key, so a copied `.env` line or
 * a stray driver value cannot put live passcodes on a server's disk by
 * itself. Every other environment needs it, not only `production`: a
 * `staging` box holding real numbers is the same risk under another name, and
 * an allowlist of dangerous environments is wrong the first time somebody
 * invents a new one. Checked in the constructor, for the reason
 * `LocalEchoSmsSender` gives: a misconfigured deployment fails when the
 * container resolves the sender, not at the first tester's sign-in.
 *
 * WHY NOT A LOG LINE, AND WHY NOT `LocalEchoSmsSender`
 *
 * Not a log line for Phase 8's reason: application logs are shipped,
 * aggregated and retained, and a passcode in one is a credential in a system
 * nobody thinks of as holding credentials. The sink is a directory OUTSIDE the
 * logging pipeline, and this class writes nothing to the logger.
 *
 * Not the local echo, because its single overwritten line and last-four-digits
 * redaction are the right shape for one developer and the wrong one here. The
 * operator serves several testers at once, and has to know exactly whom each
 * code belongs to, so the full E.164 number is recorded. That is the one
 * deliberate widening, and it is why the gate above exists.
 *
 * THE SINK: ONE FILE PER NUMBER, OVERWRITTEN
 *
 * Chosen over an append log because it mirrors what is actually live. Issuing
 * a passcode invalidates every unresolved predecessor for that destination, so
 * only the newest code a number was sent can ever verify — and the newest is
 * exactly what one overwritten file per number holds. An append log would keep
 * dead codes on disk for no reader, need a lock so two testers' writes cannot
 * interleave, and need rotation to stay bounded. Per-number files need none of
 * that: writes to different numbers touch different files, and a write is a
 * temp file renamed into place, so a reader never sees half an entry.
 *
 * The file name is a SHA-256 of the number rather than the number, so a
 * directory listing is not a phone book. The number is inside, beside the code
 * and the moment it was handed off, as JSON.
 *
 * BOUNDED, AND HOW EXPIRED ENTRIES GO AWAY
 *
 * At most one entry per number, and every write first deletes entries older
 * than the passcode lifetime — the write path already mutates the directory,
 * so pruning there adds no new writer. The read command never deletes: an
 * operator listing codes should not also be a cleanup job. An entry left
 * behind after the last send of the pilot is inert (its code has expired), and
 * removing the directory is always safe.
 *
 * PERMISSIONS AND VERSION CONTROL
 *
 * The directory is forced to 0700 and each file is created 0600 by `tempnam`
 * before a byte of the code is written, so there is no window in which it is
 * readable by anyone else. `storage/app/.gitignore` ignores everything that is
 * not `private/` or `public/`, so the directory cannot be committed.
 */
final class OperatorRelaySmsSender implements SmsSender
{
    private const DIRECTORY = 'operator-relay';

    /** Environments that may resolve the relay without the acknowledgement. */
    private const UNGATED_ENVIRONMENTS = ['local', 'testing'];

    public function __construct()
    {
        if (App::environment(self::UNGATED_ENVIRONMENTS)) {
            return;
        }

        if (config('ridemate.sms.operator_relay_acknowledged') !== true) {
            throw new RuntimeException(
                'Refusing to resolve OperatorRelaySmsSender: it writes live passcodes to disk for a '
                .'human operator, which outside local development must be acknowledged explicitly with '
                .'RIDEMATE_SMS_OPERATOR_RELAY_ACKNOWLEDGED=true.',
            );
        }
    }

    public function sendPasscode(string $phoneE164, string $code): void
    {
        $directory = self::directory();

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new SmsDeliveryFailed('The operator relay directory could not be created.');
        }

        // A directory created by hand, or restored from a backup, may be
        // looser than this one would have made it.
        if (! @chmod($directory, 0700)) {
            throw new SmsDeliveryFailed('The operator relay directory could not be secured.');
        }

        $this->pruneExpired($directory);

        $entry = json_encode([
            'phone' => $phoneE164,
            'code' => $code,
            'issued_at' => CarbonImmutable::now()->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        // tempnam() creates the file 0600. It also quietly falls back to the
        // system temp directory when the one it is given is unusable, and a
        // live passcode must never land there, so where it landed is checked.
        // tempnam() reports the resolved path, so the comparison is too.
        $temporary = @tempnam($directory, '.relay-');

        if ($temporary === false || dirname($temporary) !== realpath($directory)) {
            if (is_string($temporary)) {
                @unlink($temporary);
            }

            throw new SmsDeliveryFailed('The operator relay entry could not be created.');
        }

        if (@file_put_contents($temporary, $entry."\n") === false
            || ! @chmod($temporary, 0600)
            || ! @rename($temporary, self::entryPath($phoneE164))) {
            @unlink($temporary);

            throw new SmsDeliveryFailed('The operator relay entry could not be written.');
        }
    }

    /**
     * The entries whose passcodes may still be live, oldest first.
     *
     * Read-only by construction: it opens files and never writes, renames or
     * deletes one. Anything it cannot parse is skipped rather than shown, so
     * a stray file in the directory cannot put something unexpected in front
     * of the operator.
     *
     * "May" because the sink does not know about verification: an entry whose
     * code was already spent stays listed until it expires. Asking the
     * database would mean this reader selecting challenge rows it does not
     * need, to save an operator one redundant message.
     *
     * @return list<array{phone: string, code: string, issued_at: CarbonImmutable}>
     */
    public static function unexpired(): array
    {
        $files = glob(self::directory().'/*.json');

        if ($files === false) {
            return [];
        }

        $cutoff = CarbonImmutable::now()->subSeconds(self::lifetime());
        $entries = [];

        foreach ($files as $file) {
            $entry = self::read($file);

            if ($entry !== null && $entry['issued_at']->greaterThan($cutoff)) {
                $entries[] = $entry;
            }
        }

        usort($entries, static fn (array $a, array $b): int => $a['issued_at'] <=> $b['issued_at']);

        return $entries;
    }

    /** Where the entries live. Also what the tests inspect. */
    public static function directory(): string
    {
        return storage_path('app/'.self::DIRECTORY);
    }

    public static function entryPath(string $phoneE164): string
    {
        return self::directory().'/'.hash('sha256', $phoneE164).'.json';
    }

    /**
     * Deletes what can no longer be live: entries, and temp files a crashed
     * write left behind. By modification time rather than content, so an
     * unreadable file is not immortal. Best effort — a file that will not go
     * is retried on the next send, and failing a delivery over housekeeping
     * would lock a tester out for nothing.
     */
    private function pruneExpired(string $directory): void
    {
        $cutoff = CarbonImmutable::now()->getTimestamp() - self::lifetime();

        // scandir() rather than a brace glob, which musl builds do not
        // support, and which a dot-prefixed temp file would need.
        foreach (@scandir($directory) ?: [] as $name) {
            $file = $directory.'/'.$name;

            if (! is_file($file)) {
                continue;
            }

            $modified = @filemtime($file);

            if ($modified !== false && $modified <= $cutoff) {
                @unlink($file);
            }
        }
    }

    /**
     * @return array{phone: string, code: string, issued_at: CarbonImmutable}|null
     */
    private static function read(string $file): ?array
    {
        $contents = @file_get_contents($file);

        if ($contents === false) {
            return null;
        }

        $decoded = json_decode($contents, true);

        if (! is_array($decoded)
            || ! is_string($decoded['phone'] ?? null)
            || ! is_string($decoded['code'] ?? null)
            || ! is_string($decoded['issued_at'] ?? null)) {
            return null;
        }

        try {
            $issuedAt = CarbonImmutable::createFromFormat(DATE_ATOM, $decoded['issued_at']);
        } catch (Throwable) {
            return null;
        }

        if (! $issuedAt instanceof CarbonImmutable) {
            return null;
        }

        return ['phone' => $decoded['phone'], 'code' => $decoded['code'], 'issued_at' => $issuedAt];
    }

    /** The passcode lifetime, read from the one policy rather than restated. */
    private static function lifetime(): int
    {
        return (int) config('ridemate.otp.ttl');
    }
}

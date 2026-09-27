<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Otp\Sms\OperatorRelaySmsSender;
use Illuminate\Console\Command;

/**
 * The passcodes waiting for an operator to relay them, and whom each is for.
 *
 * WHY THIS EXISTS
 *
 * Pilot sign-in sends no SMS. With `RIDEMATE_SMS_DRIVER=operator_relay`, a
 * passcode is written to a private directory instead, and the operator passes
 * it to the invited tester out of band. The alternative to this command is
 * reading raw JSON files named by hash, and working out by hand which have
 * outlived the passcode lifetime. See `OperatorRelaySmsSender`.
 *
 * The operator is the gate. An entry for a number nobody invited is one the
 * operator does not relay; nothing in code decides that for them.
 *
 * READ-ONLY, INCLUDING OF EXPIRED ENTRIES
 *
 * It reads files and prints. It does not delete what has expired — the sender
 * prunes on its next write — so running it twice shows the same thing and an
 * operator never has to wonder what a listing changed. It touches no database
 * and logs nothing.
 *
 * LEAST DISCLOSURE
 *
 * Number, code, and when it was handed off. Only entries still inside the
 * passcode lifetime; nothing else in the directory, no file names, no
 * challenge ids. A listed code may already have been spent — the sink does not
 * know about verification — so a listing is a list of what may be relayed, not
 * a claim that each code still works.
 */
final class ShowRelayPasscodes extends Command
{
    protected $signature = 'ridemate:otp:relay';

    protected $description = 'Show unexpired operator-relayed pilot passcodes, with the number each is for';

    public function handle(): int
    {
        $entries = OperatorRelaySmsSender::unexpired();

        if ($entries === []) {
            $this->line('No unexpired relay passcodes.');

            return self::SUCCESS;
        }

        $this->table(
            ['Destination', 'Passcode', 'Issued at'],
            array_map(
                static fn (array $entry): array => [
                    $entry['phone'],
                    $entry['code'],
                    $entry['issued_at']->toIso8601String(),
                ],
                $entries,
            ),
        );

        $this->newLine();
        $this->line('Relay each passcode only to the invited tester who owns that number.');

        return self::SUCCESS;
    }
}

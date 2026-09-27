<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\TokenService;
use App\Models\Account;
use App\Models\AccountStatus;
use App\Models\SessionRevocationReason;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The producer that makes `suspended` a real state rather than an unreachable
 * one.
 *
 * A closed beta needs "stop this person signing in" before it opens, and it
 * needs it without an admin panel and without editing rows by hand — the thing
 * this project committed to not doing. Thirty lines of console command is the
 * honest answer at this size.
 *
 * Suspension revokes live sessions as well as setting the status. Without that
 * the member keeps a working access token until it expires, which is exactly
 * the window an operator is trying to close.
 *
 * ONE TRANSACTION, AND THE ACCOUNT ROW LOCKED FIRST
 *
 * The status and the revocation commit together or not at all, so no reader
 * ever sees a suspended account with live sessions, or live sessions revoked
 * for a suspension that did not happen.
 *
 * The lock is what makes that hold against a concurrent sign-in.
 * `AuthenticateByPhone` takes the same row lock before it opens a session, so
 * the two serialize: a sign-in that ran first has committed its session before
 * the revocation below looks for sessions, and a sign-in that runs second
 * re-reads the account as suspended and opens nothing. Without it, a sign-in
 * could read `active`, and insert its session after this revocation had
 * already run — a session suspension never revoked, which restoring the
 * account would then quietly bring back to life.
 *
 * Suspension changes the account and its sessions and nothing else. Routes stay
 * published, pending requests stay pending, accepted journeys stay accepted and
 * a trip in progress stays in progress; discovery and new seat requests read
 * the owner's status live instead.
 */
final class SuspendAccount extends Command
{
    protected $signature = 'ridemate:account:suspend {phone : The member phone number, in any format}';

    protected $description = 'Suspend an account and revoke its live sessions';

    public function handle(TokenService $tokens): int
    {
        $phone = PhoneNumber::normalize($this->argument('phone'));

        if ($phone === null) {
            $this->error('That is not a valid phone number.');

            return self::FAILURE;
        }

        $suspended = DB::transaction(function () use ($phone, $tokens): ?array {
            $account = Account::query()->where('phone_e164', $phone)->lockForUpdate()->first();

            if (! $account instanceof Account) {
                return null;
            }

            $account->status = AccountStatus::Suspended;
            $account->save();

            return [
                'account' => $account,
                'revoked' => $tokens->revokeAllFor($account, SessionRevocationReason::AccountSuspended),
            ];
        });

        if ($suspended === null) {
            $this->error('No account exists for that number.');

            return self::FAILURE;
        }

        $this->info("Suspended {$suspended['account']->id}; revoked {$suspended['revoked']} session(s).");

        return self::SUCCESS;
    }
}

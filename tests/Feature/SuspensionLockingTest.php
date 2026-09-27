<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\AuthenticateByPhone;
use App\Auth\DeviceDescription;
use App\Auth\IssuedTokenPair;
use App\Auth\TokenService;
use App\Models\AccountStatus;
use App\Models\AuthSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\Support\CreatesAccounts;
use Tests\TestCase;
use Throwable;

/**
 * Suspension is one transaction, and a sign-in cannot slip past it.
 *
 * OperatorCommandsTest proves the outcome of suspending: status set, sessions
 * revoked. It runs everything one step after another on one connection, so it
 * cannot see the two things this class is about:
 *
 *   * that the status and the revocation commit together — a failure half-way
 *     must leave the account exactly as it was;
 *   * that a sign-in racing a suspension either finishes first, and has its
 *     session revoked, or waits and is refused. It must never read the account
 *     as active and open a session the revocation has already missed, because
 *     restoring the account would then bring that session back.
 *
 * WHAT THIS PROVES, AND WHAT IT DOES NOT
 *
 * Each test holds one side open on a second connection, the way
 * RefreshLockingTest does for rotation, and shows how the other side waits.
 * Waiting alone proves little here: a session insert's foreign-key check also
 * queues behind a locked account row, so an UNLOCKED sign-in waits too — but
 * at the insert, having already read `active`, and once the suspension
 * commits it would go on to open the very session this is about. So the
 * sign-in test asserts WHICH statement waited: the locked account read, before
 * the status has been looked at. That is the regression guard for the lock.
 *
 * Nothing here interleaves two live PHP processes at arbitrary points; this
 * suite has no way to, and the lock is what reduces every interleaving to one
 * of the two orders tested below.

 * Per-request authentication is deliberately not locked. It reads the session
 * and the account on every request and refuses if either says no, so after the
 * suspension commits nothing it reads can let a request through.
 *
 * WHY THIS CLASS DOES NOT USE RefreshDatabase
 *
 * A second connection cannot see or contend with work inside a transaction
 * that is never committed. The rows are real and cleaned up explicitly, and
 * every wait is bounded by lock_timeout so a regression is a fast, specific
 * failure rather than a hang.
 */
final class SuspensionLockingTest extends TestCase
{
    use CleansCommittedRows;
    use CreatesAccounts;

    private const SECOND = 'rm_concurrent';

    private const PHONE = '+905321234567';

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate', ['--force' => true]);
        $this->truncateCommittedAuthRows();

        config(['database.connections.'.self::SECOND => config('database.connections.pgsql')]);
    }

    protected function tearDown(): void
    {
        DB::disconnect(self::SECOND);
        DB::statement('set lock_timeout = 0');
        $this->truncateCommittedAuthRows();

        parent::tearDown();
    }

    /**
     * A revocation that cannot complete takes the status change with it.
     *
     * The failure is real rather than mocked: the session row is held by
     * another transaction, so the revocation times out after the status has
     * already been written inside the same transaction.
     */
    public function test_a_failed_revocation_leaves_the_account_active(): void
    {
        $account = $this->createAccount(self::PHONE);
        $pair = app(TokenService::class)->issue($account, DeviceDescription::unknown());

        $second = DB::connection(self::SECOND);
        $second->beginTransaction();

        try {
            $second->table('auth_sessions')->where('id', $pair->sessionId)->lockForUpdate()->first();

            DB::statement("set lock_timeout = '1s'");

            // Caught broadly and then narrowed: the facade declares nothing it
            // throws, and the assertion below is what names the failure.
            $failure = null;

            try {
                Artisan::call('ridemate:account:suspend', ['phone' => self::PHONE]);
            } catch (Throwable $e) {
                $failure = $e;
            }

            self::assertInstanceOf(
                QueryException::class,
                $failure,
                'the revocation completed against a session row another transaction holds',
            );
            self::assertSame('55P03', $failure->getCode());
        } finally {
            $second->rollBack();
            DB::statement('set lock_timeout = 0');
        }

        self::assertSame(AccountStatus::Active, $account->refresh()->status);
        self::assertNull(AuthSession::query()->findOrFail($pair->sessionId)->revoked_at);
    }

    /**
     * A suspension in flight holds the account row, so a sign-in waits for it
     * rather than reading the last committed `active` — and once it commits,
     * the sign-in is refused and opens nothing.
     */
    public function test_a_sign_in_waits_for_a_suspension_in_flight_and_is_then_refused(): void
    {
        $this->createAccount(self::PHONE);

        $second = DB::connection(self::SECOND);
        $second->beginTransaction();
        // What SuspendAccount has done by the time it revokes: the account
        // row locked and marked, not yet committed.
        $second->table('accounts')->where('phone_e164', self::PHONE)->lockForUpdate()->first();
        $second->table('accounts')->where('phone_e164', self::PHONE)
            ->update(['status' => AccountStatus::Suspended->value]);

        DB::statement("set lock_timeout = '1s'");

        try {
            $this->signIn();
            self::fail('a sign-in read past a suspension that had not committed');
        } catch (QueryException $e) {
            self::assertSame('55P03', $e->getCode());
            // The wait must be on the account read itself. Waiting later, at
            // the session insert, means the status was already read as
            // `active` and the session would follow the suspension's commit.
            self::assertStringStartsWith('select', $e->getSql());
            self::assertStringContainsString('"accounts"', $e->getSql());
            self::assertStringContainsString('for update', $e->getSql());
        } finally {
            DB::statement('set lock_timeout = 0');
        }

        $second->commit();

        try {
            $this->signIn();
            self::fail('a suspended account signed in');
        } catch (AuthorizationException) {
            // Refused, as for any suspended account.
        }

        self::assertSame(0, AuthSession::query()->count());
    }

    /**
     * The other order. A sign-in in flight holds the account row, so the
     * suspension waits until its session is committed — and then revokes it,
     * which is why restoring the account does not hand it back.
     *
     * An ordering invariant rather than a guard for the lock: the session
     * insert's foreign-key lock would hold the suspension back here even
     * without it. The window only the lock closes — between the sign-in's read
     * and its insert — is the one the previous test covers.
     */
    public function test_a_suspension_waits_for_a_sign_in_in_flight_and_then_revokes_it(): void
    {
        $account = $this->createAccount(self::PHONE);

        DB::beginTransaction();

        try {
            $pair = $this->signIn();

            $second = DB::connection(self::SECOND);
            $second->statement("set lock_timeout = '1s'");

            try {
                // The lock SuspendAccount takes before anything else.
                $second->table('accounts')->where('phone_e164', self::PHONE)->lockForUpdate()->first();
                self::fail('a suspension could lock an account a sign-in was still using');
            } catch (QueryException $e) {
                self::assertSame('55P03', $e->getCode());
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        Artisan::call('ridemate:account:suspend', ['phone' => self::PHONE]);
        Artisan::call('ridemate:account:restore', ['phone' => self::PHONE]);

        self::assertSame(AccountStatus::Active, $account->refresh()->status);
        self::assertNotNull(AuthSession::query()->findOrFail($pair->sessionId)->revoked_at);
    }

    private function signIn(): IssuedTokenPair
    {
        return app(AuthenticateByPhone::class)(self::PHONE, DeviceDescription::unknown());
    }
}

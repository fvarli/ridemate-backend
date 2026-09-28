<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Profile;
use App\Profiles\DisplayName;
use App\Profiles\DisplayNameChangeRefused;
use App\Profiles\SaveProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\Support\CreatesAccounts;
use Tests\TestCase;

/**
 * Two concurrent renames: exactly one wins. ADR 0007.
 *
 * The rename policy is read and applied under the profile's row lock, so a
 * second rename cannot read the timestamp the first is about to write. Same
 * shape as SuspensionLockingTest: one rename is held in flight on a second
 * connection — row locked, name and timestamp written, not committed — and
 * the other is shown to wait on the locked read, and then, once the first
 * commits, to be refused having written nothing.
 *
 * Nothing here interleaves two live PHP processes at arbitrary points; the
 * lock is what reduces every interleaving to the order tested below.
 *
 * Not RefreshDatabase: a second connection cannot contend with work inside a
 * transaction that never commits. Every wait is bounded by lock_timeout.
 */
final class DisplayNameChangeLockingTest extends TestCase
{
    use CleansCommittedRows;
    use CreatesAccounts;

    private const SECOND = 'rm_rename_concurrent';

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
        // Profiles cascade from accounts.
        $this->truncateCommittedAuthRows();

        parent::tearDown();
    }

    /**
     * CARRIES WEIGHT.
     */
    public function test_two_concurrent_renames_leave_exactly_one_rename(): void
    {
        $created = CarbonImmutable::parse('2026-10-01T09:00:00Z');
        $this->travelTo($created);

        $account = $this->createAccount();
        (new SaveProfile)($account, DisplayName::fromInput('Ayşe Demir'));

        $this->travelTo($created->addHours(1));

        // The first rename, in flight: what SaveProfile has done by the time
        // it saves — the row locked, the correction written, not committed.
        $second = DB::connection(self::SECOND);
        $second->beginTransaction();
        $second->table('profiles')->where('account_id', $account->id)->lockForUpdate()->first();
        $second->table('profiles')->where('account_id', $account->id)->update([
            'display_name' => 'Ayşe Yılmaz',
            'display_name_changed_at' => $created->addHours(1),
        ]);

        DB::statement("set lock_timeout = '1s'");

        try {
            (new SaveProfile)($account, DisplayName::fromInput('irem Kaya'));
            self::fail('a rename read past another rename that had not committed');
        } catch (QueryException $e) {
            self::assertSame('55P03', $e->getCode());
            // The wait is on the locked read, before the policy looked at the
            // timestamp — not later, having already decided on a stale one.
            self::assertStringStartsWith('select', $e->getSql());
            self::assertStringContainsString('"profiles"', $e->getSql());
            self::assertStringContainsString('for update', $e->getSql());
        } finally {
            DB::statement('set lock_timeout = 0');
        }

        $second->commit();

        // The first rename has committed. The second, now able to read it,
        // is refused rather than applied on top.
        $refused = null;

        try {
            (new SaveProfile)($account, DisplayName::fromInput('irem Kaya'));
        } catch (DisplayNameChangeRefused $e) {
            $refused = $e;
        }

        self::assertInstanceOf(DisplayNameChangeRefused::class, $refused);

        $profile = Profile::query()->sole();
        self::assertSame('Ayşe Yılmaz', $profile->display_name);
        self::assertEquals($created->addHours(1), $profile->display_name_changed_at);
    }
}

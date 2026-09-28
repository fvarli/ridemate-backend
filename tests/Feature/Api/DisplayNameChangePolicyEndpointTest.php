<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\DeviceDescription;
use App\Auth\TokenService;
use App\Models\Account;
use App\Models\AccountStatus;
use App\Models\Profile;
use App\Support\ApiError;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use Tests\Contract\ValidatesTheContract;
use Tests\Support\CreatesAccounts;
use Tests\Support\InteractsWithAuthEndpoints;
use Tests\TestCase;

/**
 * ADR 0007 over real HTTP, with time frozen at every step.
 *
 * Creating is unrestricted. One correction inside the first 24 hours, which
 * spends nothing. After that, one real change every 30 days. The same
 * normalized name is never a change. A refusal is `409`, names the instant a
 * change becomes allowed, and leaves the profile exactly as it was.
 *
 * Every boundary is tested from both sides, one second apart, because the
 * returned instant is only honest if a change AT it succeeds.
 *
 * A fresh access token is issued at each step: the access TTL is fifteen
 * minutes and these tests travel days.
 */
final class DisplayNameChangePolicyEndpointTest extends TestCase
{
    use CreatesAccounts;
    use InteractsWithAuthEndpoints;
    use RefreshDatabase;
    use ValidatesTheContract;

    private const PATH = '/api/v1/me/profile';

    private Account $account;

    private CarbonImmutable $created;

    protected function setUp(): void
    {
        parent::setUp();

        $this->created = CarbonImmutable::parse('2026-10-01T09:00:00Z');
        $this->travelTo($this->created);
        $this->account = $this->createAccount();
    }

    /**
     * Travels to `created + $seconds` and PUTs the name there.
     *
     * @return TestResponse<JsonResponse>
     */
    private function saveAt(int $seconds, string $name): TestResponse
    {
        $this->travelTo($this->created->addSeconds($seconds));

        return $this->putJson(self::PATH, ['display_name' => $name], $this->credential());
    }

    /** @return array<string, string> */
    private function credential(): array
    {
        return $this->bearer(
            app(TokenService::class)->issue($this->account, DeviceDescription::unknown())->accessToken,
        );
    }

    private function profile(): Profile
    {
        return Profile::query()->sole();
    }

    private function hours(int $hours): int
    {
        return $hours * 3600;
    }

    private function days(int $days): int
    {
        return $days * 86400;
    }

    /** @param  TestResponse<JsonResponse>  $response */
    private function assertRefusedUntil(TestResponse $response, CarbonImmutable $next): void
    {
        $response->assertStatus(409);
        $response->assertJsonPath('error.code', ApiError::CONFLICT);
        $response->assertJsonPath('error.details.reason', 'display_name_change_too_soon');
        $response->assertJsonPath('error.details.next_change_at', $next->toIso8601ZuluString());
    }

    // --------------------------------------------------------------- create

    public function test_creating_a_profile_is_unrestricted_and_is_not_a_change(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);

        self::assertNull($this->profile()->display_name_changed_at);
    }

    // ------------------------------------------------------------ same name

    /**
     * CARRIES WEIGHT. A retry must never spend an allowance.
     */
    public function test_saving_the_same_name_answers_200_and_spends_nothing(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);

        // The trimmed form is the stored form, so padding is the same name.
        $this->saveAt($this->hours(1), '  Ayşe Demir  ')
            ->assertStatus(200)
            ->assertExactJson(['profile' => ['display_name' => 'Ayşe Demir', 'initials' => 'AD']]);

        self::assertNull($this->profile()->display_name_changed_at);

        // The correction is still there to use.
        $this->saveAt($this->hours(2), 'Ayşe Yılmaz')->assertStatus(200);
    }

    public function test_saving_the_same_name_during_a_cooldown_still_answers_200(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($this->hours(1), 'Ayşe Yılmaz')->assertStatus(200);
        $changedAt = $this->profile()->display_name_changed_at;

        $this->saveAt($this->hours(2), 'Ayşe Yılmaz')
            ->assertStatus(200)
            ->assertJsonPath('profile.display_name', 'Ayşe Yılmaz');

        self::assertEquals($changedAt, $this->profile()->display_name_changed_at);
    }

    // ----------------------------------------------------------- correction

    public function test_one_correction_is_allowed_at_one_hour(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);

        $this->saveAt($this->hours(1), 'Ayşe Yılmaz')
            ->assertStatus(200)
            ->assertExactJson(['profile' => ['display_name' => 'Ayşe Yılmaz', 'initials' => 'AY']]);

        self::assertEquals(
            $this->created->addHours(1),
            $this->profile()->display_name_changed_at,
        );
    }

    /**
     * CARRIES WEIGHT. A refused change leaves name, initials and timestamp
     * exactly as they were.
     */
    public function test_a_second_change_inside_the_correction_window_is_refused_and_changes_nothing(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($this->hours(1), 'Ayşe Yılmaz')->assertStatus(200);

        $this->assertRefusedUntil(
            $this->saveAt($this->hours(2), 'irem Kaya'),
            $this->created->addHours(24),
        );

        $profile = $this->profile();
        self::assertSame('Ayşe Yılmaz', $profile->display_name);
        self::assertSame('AY', $profile->initials());
        self::assertEquals($this->created->addHours(1), $profile->display_name_changed_at);

        $this->getJson(self::PATH, $this->credential())
            ->assertExactJson(['profile' => ['display_name' => 'Ayşe Yılmaz', 'initials' => 'AY']]);
    }

    /**
     * CARRIES WEIGHT. The window is [created, created + 24h): one second
     * before is still inside it, and at exactly 24h a change is allowed.
     */
    public function test_the_correction_window_closes_at_exactly_24_hours(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($this->hours(1), 'Ayşe Yılmaz')->assertStatus(200);

        $this->assertRefusedUntil(
            $this->saveAt($this->hours(24) - 1, 'irem Kaya'),
            $this->created->addHours(24),
        );

        $this->saveAt($this->hours(24), 'irem Kaya')->assertStatus(200);
    }

    /**
     * CARRIES WEIGHT. The correction does not spend the 30-day allowance: a
     * real change is available the moment the window closes, not 30 days
     * after the correction.
     */
    public function test_the_correction_does_not_consume_the_thirty_day_allowance(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($this->hours(1), 'Ayşe Yılmaz')->assertStatus(200);

        $this->saveAt($this->hours(25), 'irem Kaya')
            ->assertStatus(200)
            ->assertJsonPath('profile.initials', 'İK');

        // And that one WAS the real change, so the next waits 30 days from it.
        $this->assertRefusedUntil(
            $this->saveAt($this->hours(26), 'Ali Can'),
            $this->created->addHours(25)->addDays(30),
        );
    }

    /**
     * A member who never corrected may make a real change at exactly 24h, and
     * that change is not mistaken for the correction.
     */
    public function test_a_first_change_at_exactly_24_hours_is_a_real_change(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($this->hours(24), 'Ayşe Yılmaz')->assertStatus(200);

        $this->assertRefusedUntil(
            $this->saveAt($this->hours(25), 'irem Kaya'),
            $this->created->addHours(24)->addDays(30),
        );
    }

    // --------------------------------------------------------- thirty days

    /**
     * CARRIES WEIGHT. One second before 30 days is refused; exactly 30 days
     * is allowed.
     */
    public function test_the_next_real_change_is_allowed_at_exactly_thirty_days(): void
    {
        $real = $this->days(2);

        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($real, 'Ayşe Yılmaz')->assertStatus(200);

        $this->assertRefusedUntil(
            $this->saveAt($real + $this->days(30) - 1, 'irem Kaya'),
            $this->created->addSeconds($real)->addDays(30),
        );
        self::assertSame('Ayşe Yılmaz', $this->profile()->display_name);

        $this->saveAt($real + $this->days(30), 'irem Kaya')->assertStatus(200);
    }

    public function test_after_thirty_days_another_real_change_succeeds(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($this->days(2), 'Ayşe Yılmaz')->assertStatus(200);
        $this->saveAt($this->days(40), 'irem Kaya')->assertStatus(200);
        $this->saveAt($this->days(80), 'Ali Can')->assertStatus(200);

        self::assertSame('Ali Can', $this->profile()->display_name);
        self::assertEquals($this->created->addDays(80), $this->profile()->display_name_changed_at);
    }

    // ------------------------------------------------------------ the wire

    /**
     * CARRIES WEIGHT. The refusal, whole: nothing more, nothing less.
     */
    public function test_the_refusal_is_exactly_the_documented_409(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($this->hours(1), 'Ayşe Yılmaz')->assertStatus(200);

        $response = $this->saveAt($this->hours(2), 'irem Kaya');

        $response->assertStatus(409);
        $response->assertExactJson([
            'error' => [
                'code' => 'conflict',
                'message' => 'The display name was changed too recently to change again yet.',
                'details' => [
                    'reason' => 'display_name_change_too_soon',
                    'next_change_at' => '2026-10-02T09:00:00Z',
                ],
                'request_id' => $response->headers->get('X-Request-Id'),
            ],
        ]);

        $this->assertMatchesOperation($response, self::PATH, 'put');
    }

    /**
     * CARRIES WEIGHT. No previous name reaches a member-facing response —
     * not the refusal, not the rename, not the read.
     */
    public function test_no_previous_name_appears_in_any_response(): void
    {
        $this->saveAt(0, 'Eski Ad')->assertStatus(201);

        $responses = [
            $this->saveAt($this->hours(1), 'Ayşe Yılmaz'),
            $this->saveAt($this->hours(2), 'irem Kaya'),
            $this->getJson(self::PATH, $this->credential()),
            $this->getJson('/api/v1/me', $this->credential()),
        ];

        foreach ($responses as $response) {
            $body = $response->getContent();
            self::assertIsString($body);
            self::assertStringNotContainsString('Eski', $body);
            self::assertStringNotContainsString('display_name_changed_at', $body);
        }
    }

    // ------------------------------------------------- unchanged refusals

    public function test_a_missing_credential_is_still_401(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($this->hours(1), 'Ayşe Yılmaz')->assertStatus(200);

        $this->putJson(self::PATH, ['display_name' => 'irem Kaya'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', ApiError::UNAUTHENTICATED);
    }

    public function test_a_suspended_account_is_still_403(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $credential = $this->credential();

        $this->account->status = AccountStatus::Suspended;
        $this->account->save();

        $this->putJson(self::PATH, ['display_name' => 'Ayşe Yılmaz'], $credential)
            ->assertStatus(403)
            ->assertJsonPath('error.code', ApiError::FORBIDDEN);

        self::assertSame('Ayşe Demir', $this->profile()->display_name);
    }

    /**
     * Validation runs before the policy, so an invalid name during a cooldown
     * is still the field-level 422 it always was.
     */
    public function test_an_invalid_name_during_a_cooldown_is_still_422(): void
    {
        $this->saveAt(0, 'Ayşe Demir')->assertStatus(201);
        $this->saveAt($this->hours(1), 'Ayşe Yılmaz')->assertStatus(200);

        $this->saveAt($this->hours(2), '   ')
            ->assertStatus(422)
            ->assertJsonPath('error.code', ApiError::VALIDATION_FAILED);
    }
}

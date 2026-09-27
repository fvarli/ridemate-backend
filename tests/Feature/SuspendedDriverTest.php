<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Place;
use App\Models\Route;
use App\Models\SeatRequest;
use App\Models\Trip;
use App\Profiles\DisplayName;
use App\Profiles\SaveProfile;
use App\Routes\DiscoveredRoute;
use App\Routes\DiscoverRoutes;
use App\Routes\PublishRoute;
use App\Routes\Recurrence;
use App\Routes\RideRules;
use App\Routes\RouteDeparture;
use App\Routes\RouteStatus;
use App\SeatRequests\AcceptSeatRequest;
use App\SeatRequests\RequestSeat;
use App\SeatRequests\SeatRequestStatus;
use App\SeatRequests\WithdrawSeatRequest;
use App\Trips\StartTrip;
use App\Trips\TripStatus;
use Carbon\CarbonImmutable;
use Database\Seeders\PilotPlaceSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Tests\Support\CreatesAccounts;
use Tests\TestCase;

/**
 * What suspending a driver does to their journeys — and, mostly, what it does
 * not.
 *
 * Suspension is a fact about the ACCOUNT. Discovery and new seat requests read
 * it live from the route's owner, so a suspended driver's journeys vanish from
 * passengers without a single route row changing, and come back the moment the
 * account is restored. Everything already under way — a pending asking, an
 * accepted journey, a trip on the road — is left exactly as it was. Deciding
 * what should happen to those is operator work for a later slice, and a
 * suspension that quietly cancelled them would have decided it already.
 */
final class SuspendedDriverTest extends TestCase
{
    use CreatesAccounts;
    use RefreshDatabase;

    private const DRIVER_PHONE = '+905321110000';

    private const REQUEST_ID = '01991d00-0000-7000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PilotPlaceSeeder::class);
    }

    // ------------------------------------------------------------ discovery

    public function test_an_active_drivers_published_journey_is_discoverable(): void
    {
        $route = $this->route($this->driver());

        self::assertSame([$route->id], $this->discoveredBy($this->passenger()));
    }

    public function test_a_suspended_drivers_journey_is_hidden_and_stays_published(): void
    {
        $route = $this->route($this->driver());
        $passenger = $this->passenger();

        $this->suspendDriver();

        self::assertSame([], $this->discoveredBy($passenger));

        // Hidden, not withdrawn: the row says exactly what it said before.
        $route->refresh();
        self::assertSame(RouteStatus::Published, $route->status);
        self::assertNull($route->cancelled_at);
    }

    public function test_restoring_the_driver_makes_the_same_journey_discoverable_again(): void
    {
        $route = $this->route($this->driver());
        $passenger = $this->passenger();

        $this->suspendDriver();
        $this->command('ridemate:account:restore')->assertSuccessful();

        self::assertSame([$route->id], $this->discoveredBy($passenger));
    }

    // ------------------------------------------------------ new seat requests

    /**
     * Refused the way a cancelled or unknown journey is: a route discovery
     * does not show cannot be reached by knowing its id, and the answer says
     * nothing about why.
     */
    public function test_a_passenger_cannot_ask_for_a_seat_with_a_suspended_driver(): void
    {
        $route = $this->route($this->driver());
        $passenger = $this->passenger();

        $this->suspendDriver();

        try {
            app(RequestSeat::class)($passenger, self::REQUEST_ID, $route->id);
            self::fail('a seat was requested on a suspended driver\'s journey');
        } catch (ModelNotFoundException) {
            // The non-disclosing refusal.
        }

        self::assertSame(0, SeatRequest::query()->count());
    }

    // ------------------------------------------- what suspension leaves alone

    public function test_a_pending_request_stays_pending_and_can_still_be_withdrawn(): void
    {
        $route = $this->route($this->driver());
        $passenger = $this->passenger();
        app(RequestSeat::class)($passenger, self::REQUEST_ID, $route->id);

        $this->suspendDriver();

        self::assertSame(SeatRequestStatus::Pending, $this->request()->status);

        app(WithdrawSeatRequest::class)($passenger, self::REQUEST_ID);

        self::assertSame(SeatRequestStatus::Withdrawn, $this->request()->status);
    }

    public function test_an_accepted_journey_stays_accepted(): void
    {
        $driver = $this->driver();
        $route = $this->route($driver);
        app(RequestSeat::class)($this->passenger(), self::REQUEST_ID, $route->id);
        app(AcceptSeatRequest::class)($driver, self::REQUEST_ID);

        $this->suspendDriver();

        $request = $this->request();
        self::assertSame(SeatRequestStatus::Accepted, $request->status);
        self::assertNull($request->withdrawn_at);
    }

    public function test_a_trip_in_progress_stays_in_progress(): void
    {
        $driver = $this->driver();
        $route = $this->route($driver);
        app(StartTrip::class)($driver, $route->id, now: CarbonImmutable::now()->addDays(4));

        $this->suspendDriver();

        $trip = Trip::query()->sole();
        self::assertSame(TripStatus::InProgress, $trip->status);
        self::assertNull($trip->completed_at);
        self::assertNull($trip->aborted_at);
    }

    // -------------------------------------------------------------- fixtures

    private function suspendDriver(): void
    {
        $this->command('ridemate:account:suspend')->assertSuccessful();
    }

    private function command(string $command): PendingCommand
    {
        $pending = $this->artisan($command, ['phone' => self::DRIVER_PHONE]);
        self::assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    /** @return list<string> */
    private function discoveredBy(Account $searcher): array
    {
        $page = app(DiscoverRoutes::class)(
            $searcher,
            $this->place('kadikoy-iskele')->id,
            $this->place('levent-metro')->id,
        );

        return array_map(
            static fn (DiscoveredRoute $found): string => $found->route->id,
            $page->routes,
        );
    }

    private function request(): SeatRequest
    {
        return SeatRequest::query()->findOrFail(self::REQUEST_ID);
    }

    private function driver(): Account
    {
        $account = $this->createAccount(self::DRIVER_PHONE);
        (new SaveProfile)($account, DisplayName::fromInput('İrem Yılmaz'));

        return $account;
    }

    private function passenger(): Account
    {
        $account = $this->createAccount('+905322220000');
        (new SaveProfile)($account, DisplayName::fromInput('Ayşe Demir'));

        return $account;
    }

    private function place(string $slug): Place
    {
        return Place::query()->where('slug', $slug)->sole();
    }

    /** A one-off three days out, so it is upcoming now and startable on day four. */
    private function route(Account $driver): Route
    {
        $timezone = config('ridemate.pilot.timezone');
        self::assertIsString($timezone);

        return app(PublishRoute::class)(
            $driver,
            '01991c00-0000-7000-8000-000000000001',
            $this->place('kadikoy-iskele'),
            $this->place('levent-metro'),
            RouteDeparture::fromInput(
                Recurrence::Once,
                CarbonImmutable::now()->addDays(3)->format('Y-m-d'),
                '08:00',
                $timezone,
            ),
            3,
            new RideRules(noSmoking: true, musicOk: false, noPets: false, quiet: false),
        )->route;
    }
}

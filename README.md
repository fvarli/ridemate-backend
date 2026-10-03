# RideMate — Backend

The API behind RideMate, a trust-first journey-sharing product for İstanbul.

RideMate is **not** taxi or ride-hailing. A driver is already making the journey; the
product connects people whose routes are compatible and lets them share the journey's
legitimate costs. That framing is enforced in this repository rather than merely
described: a test rejects taxi and payment vocabulary in the API contract.

The Flutter client lives in a separate repository and develops against
[`openapi/openapi.yaml`](openapi/openapi.yaml), not against this code.

## Status

**Pilot readiness.** Phases 9–15, 16b and 18 are complete; see `docs/architecture.md` for
what each added.

This service boots, connects to PostgreSQL, enables PostGIS, reports liveness and
readiness, answers every error in one documented shape, carries a correlation id through
its logs, and is held to a hand-written OpenAPI contract by its own tests. It authenticates
members by phone number (Phase 9), publishes journeys (Phase 10), holds the name another
member is shown (Phase 11), answers a search for somebody else's journey (Phase 12), takes
seat requests (Phase 13), records whether a journey was made (Phase 14), holds private
reviews (Phase 15), runs weekday plans date by date (Phase 16b), and registers a member
against a proven phone number and email address (Phase 18).

Thirty-two API endpoints exist, plus `GET /health` and `GET /ready`, and nothing else does:

```
POST /api/v1/auth/otp                                         request a passcode
POST /api/v1/auth/otp/verify                                  exchange it for a session
POST /api/v1/auth/refresh                                     rotate the credential pair
POST /api/v1/auth/logout                                      end the session
POST /api/v1/registrations                                    begin a registration
POST /api/v1/registrations/otp                                send a passcode on one channel
POST /api/v1/registrations/otp/verify                         prove that channel
POST /api/v1/registrations/complete                           turn it into an account
GET  /api/v1/me                                               the caller's own account
GET  /api/v1/me/profile                                       the caller's own profile
PUT  /api/v1/me/profile                                       set the display name
GET  /api/v1/me/routes                                        the caller's published journeys
GET  /api/v1/me/journeys                                      dated journeys the caller can act on
GET  /api/v1/me/seat-requests                                 what the caller has asked for
GET  /api/v1/me/reviews                                       what others have said about them
GET  /api/v1/places                                           the endpoint catalogue
POST /api/v1/routes                                           publish a journey
GET  /api/v1/routes/discover                                  find somebody else's
POST /api/v1/routes/{id}/cancel                               withdraw one
GET  /api/v1/routes/{id}/journeys/{date}                      one dated journey of one's own
POST /api/v1/routes/{id}/journeys/{date}/trip/start           it is under way
POST /api/v1/routes/{id}/journeys/{date}/trip/complete        it was made
POST /api/v1/routes/{id}/journeys/{date}/trip/abort           it was abandoned
POST /api/v1/routes/{id}/trip/start                           the undated form of the three above
POST /api/v1/routes/{id}/trip/complete
POST /api/v1/routes/{id}/trip/abort
POST /api/v1/routes/{id}/seat-requests                        ask a driver for a seat
GET  /api/v1/routes/{id}/seat-requests                        who has asked, on your journey
POST /api/v1/seat-requests/{id}/accept                        give somebody a seat
POST /api/v1/seat-requests/{id}/decline                       say no
POST /api/v1/seat-requests/{id}/withdraw                      take back your own asking
POST /api/v1/seat-requests/{id}/review                        rate a completed journey
```

Phone sign-in and first-time phone sign-up are the same `/auth/otp` call, deliberately: a
verified number either belongs to an account or does not, and the server decides which — so
asking cannot reveal who is already a member. The `/registrations` endpoints are the separate
flow that proves an email address and a phone number before an account is created.

Thirteen tables: `accounts`, `auth_sessions`, `auth_tokens`, `otp_challenges`,
`registrations`, `profiles`, `places`, `routes`, `seat_requests`, `trips`, `reviews`, and
Laravel's `cache` and `cache_locks`. A test asserts that list exactly. **No** verification
records, consents or messages — see `docs/architecture.md` for what each absence is waiting
on.

**Production sign-in is not operational until an SMS adapter is configured.** The default
passcode sender refuses rather than discarding, so a deployment without one fails loudly
instead of appearing to work while no member receives anything.

**Pilot sign-in uses operator-relayed passcodes; no real SMS is sent.** With
`RIDEMATE_SMS_DRIVER=operator_relay` the passcode is written to a private directory under
`storage/app/operator-relay/` instead, and an operator relays it to the invited tester:

```bash
php8.4 artisan ridemate:otp:relay    # read-only: number, passcode, issued-at, unexpired only
```

This is temporary pilot infrastructure. The operator is the human gate for who gets in — there
is deliberately no allowlist or invite check in code — and the OTP policy and `/auth/*`
contract are unchanged. Outside `local` and `testing` the driver refuses to resolve unless
`RIDEMATE_SMS_OPERATOR_RELAY_ACKNOWLEDGED=true` is also set. A production SMS adapter remains a
production-readiness requirement. See `docs/architecture.md`.

## Requirements

| Tool | Version |
|---|---|
| PHP | **8.4** |
| Composer | 2.x |
| PostgreSQL | 16 |
| PostGIS | 3.x |

**Local development is native. There is no Dockerfile and no compose file**, and Docker is
not required to run or test this project. CI uses a PostGIS service container, which is
isolated infrastructure on a throwaway runner and changes nothing here.

### One-time system prerequisite

PostGIS is a separate system package and does not arrive with PostgreSQL:

```bash
sudo apt install postgresql-16-postgis-3
```

The extension itself is enabled by a migration, so a fresh database needs no manual SQL.

## Setup

```bash
composer install
cp .env.example .env
php8.4 artisan key:generate
```

Create both databases. The test suite is destructive and must never touch the development
one:

```bash
createdb ridemate
createdb ridemate_test
```

Then set `DB_PASSWORD` in `.env`. **`.env` is git-ignored and must never be committed;**
`.env.example` carries placeholders only and no real credential belongs in it.

```bash
php8.4 artisan migrate
php8.4 artisan serve
```

```bash
curl localhost:8000/health
curl localhost:8000/ready
```

## PHP 8.4

RideMate requires PHP 8.4, and `tool/check.sh` refuses to run on anything else. If the
system default `php` is older — as it is on the primary development machine — invoke the
correct binary explicitly:

```bash
php8.4 artisan …
php8.4 "$(which composer)" …
```

Nothing here changes the system PHP, and no `update-alternatives` is required.

## Quality gates

One reproducible entry point, used locally and by CI:

```bash
./tool/check.sh
```

which runs, and requires a clean result from:

```bash
php8.4 vendor/bin/pint --test          # formatting
php8.4 vendor/bin/phpstan analyse      # static analysis, level 8
php8.4 vendor/bin/phpunit              # unit, feature and contract tests
```

The OpenAPI contract tests and the vocabulary guard live inside the PHPUnit suite rather
than as separate steps, because a contract check that can be skipped is a contract check
that eventually is.

CI runs this same script rather than a copy of its steps, so the two cannot drift apart.

## The API contract

[`openapi/openapi.yaml`](openapi/openapi.yaml) is the **source of truth**. It is
hand-authored and never generated from controllers: generation would invert the
relationship, letting an implementation detail change what RideMate promises without
anyone reviewing a diff.

Synchronisation is enforced rather than trusted — contract tests run real responses
through the schemas the spec documents, so drift is a failing build. The spec describes
only what the service actually serves today.

## Documentation

| Document | Contents |
|---|---|
| [`docs/architecture.md`](docs/architecture.md) | Stack, structure, identifiers, auth architecture, module roadmap, non-scope |
| [`docs/api-conventions.md`](docs/api-conventions.md) | Versioning, naming, pagination, idempotency, errors, vocabulary boundary |
| [`docs/pilot-deployment.md`](docs/pilot-deployment.md) | Pilot HTTPS deployment: environment, trusted proxies, rate limits, migrations, seeding, operator relay, backup and disposable restore, pilot prerequisites, pre-exposure checks |
| [`docs/decisions/`](docs/decisions/) | Architecture decision records |

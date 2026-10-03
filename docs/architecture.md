# RideMate Backend — Architecture

> **Status:** Phases 9–15, 16b and 18 complete. The service boots, connects to PostgreSQL
> with PostGIS, reports liveness and readiness, has one error contract, and is governed by a
> spec-first OpenAPI document enforced by tests. **Authentication is real** (Phase 9: phone-first,
> passwordless, rotating opaque credentials), **publication is real** (Phase 10: a member
> publishes a journey, lists their own, and cancels one), **a member has a name** (Phase 11:
> `display_name` and server-derived `initials`), **discovery is real** (Phase 12: a member
> finds somebody else's published journey between two catalogue endpoints — see
> `decisions/0008-discovery-v1.md`), **asking for a seat is real** (Phase 13), **whether a
> journey was made is real** (Phase 14) and **reviews are real** (Phase 15: one rating per
> party per completed relationship, released only when both have written or the window has
> closed). **Weekday plans run date by date** (Phase 16b: seat requests, trips and reviews
> belong to one dated journey) and **a new account can be registered against a proven phone
> number and email address** (Phase 18). Pilot sign-in is operator-relayed; see
> `docs/pilot-deployment.md`.
>
> Everything else a rider would recognise — messaging, verification, Trust Score — does not
> exist here yet. Where the client still shows it, it is drawing fixtures, and this document
> says so rather than implying coverage.
>
> **Reviews are not reputation.** No average, no total, no distribution and no public profile
> rating exists on either side. A rating is private feedback to the member it is about.

## Product framing

RideMate is journey sharing and cost sharing. A driver is already making the trip; the
product connects compatible people and lets them share the journey's legitimate costs.

It is **not** taxi, ride-hailing, chauffeur or commercial passenger transport. This is a
constraint on the code, not a marketing sentence — see *Cost-sharing vocabulary* below.

## Stack

```
Laravel 13  ·  PHP 8.4  ·  PostgreSQL 16 + PostGIS 3  ·  PHPUnit  ·  GitHub Actions
```

Laravel was chosen over NestJS for this domain. The reasoning is recorded in
`docs/decisions/0001-backend-stack.md`, including one argument that has since been
withdrawn — see *Admin and operations*.

**Not installed, and each for a reason rather than an oversight:** Sanctum (RideMate mints
its own opaque credentials — see *Authentication*),
Redis (Postgres-backed queues cover the first jobs; add it when something measures a need),
Reverb (realtime is an independent track with no scheduled phase), a queue driver (no job exists), a spatial ORM package
(nothing queries geography yet, and the first thing that does will be raw PostGIS SQL), any observability SDK, any Docker file.

## Local development

Native. PHP, Composer and PostgreSQL run directly on the machine; there is no Dockerfile
and no compose file, and Docker is not required to run or test this project.

CI uses a PostGIS service container. That is not a reversal: the decision is about local
development and the repository runtime setup, and a throwaway runner container changes
neither.

## Structure

Standard Laravel, deliberately. `app/Modules/` does **not** exist.

The intent is a **modular monolith** — one deployable application with domain modules that
do not import each other, mirroring the client's test-enforced "features never import each
other" rule. But a module directory with no modules in it is a naming convention pretending
to be an architecture, and a cross-module lint rule with zero modules enforces nothing.

Ten domains now exist, expressed as namespaces rather than a module framework:
`App\Auth`, `App\Otp` (Phase 9), `App\Routes` and `App\Places` (Phase 10), `App\Profiles`
(Phase 11), `App\SeatRequests` (Phase 13), `App\Trips` (Phase 14), `App\Reviews`
(Phase 15), `App\Journeys` (Phase 16b) and `App\Registration` (Phase 18). The dependency
arrow is still one-way and shallow — each later domain reads the earlier ones, and nothing
in Phase 9 knows any of them exist. `app/Modules/` still does not, because moving working
namespaces into it would buy a directory name; it is worth revisiting when a genuine cycle
appears
rather than when a third domain does.

**No microservices, no message bus, no CQRS framework, no event sourcing, no Kubernetes.**
None has a present-tense driver at one city, one team and one client, and each is
operational surface that has to be maintained rather than a capability that arrives free.

## Identifiers

**UUIDv7, in native PostgreSQL `uuid` columns**, as the single public identifier strategy.

Time-ordered, so it indexes without the fragmentation random UUIDv4 causes; sixteen bytes
rather than a string; first-party in Laravel via `HasVersion7Uuids`; and not enumerable
the way an exposed integer key is. No dual integer-plus-UUID keys — the second key buys
nothing once v7 solves locality. ULID was the runner-up and loses only on native column
type.

**Implemented since Phase 9**, on every persisted domain identifier.

Phase 10 adds one thing to it: a route's id is **generated by the client** and sent with the
publication request, which makes the identifier double as the create-idempotency mechanism.
See *Routes* below, and `docs/decisions/0006-published-routes.md`.

A request id is *not* a domain identifier. It is a transport concern that lives for one
request and is stored against nothing; the `X-Request-Id` header keeps the two apart.

## Authentication

Phone-first, passwordless, and built in Phase 9. What follows is what the code does.

**Phone (E.164) is the identity**, and still the only one anything authenticates by.
`accounts.phone_e164` stores the canonical form and nothing else: `0532…`, `+90532…` and `905321234567` are one person, and storing what was
typed would give them three accounts, three trust histories and no way to merge them.
Normalization happens once, at the request boundary, through
`giggsey/libphonenumber-for-php-lite` — not a `+90` regular expression, which accepts
`+90 999 999 99 99` (right country code, right digit count, a range no carrier owns) and
rejects the foreign SIM of a tester this product wants.

**No password.** Possession of the number is the credential, so there is nothing to hash,
leak or reset.

**Identifiers are UUIDv7** via Laravel's `HasUuids` — which IS the v7 trait;
`HasVersion4Uuids` is the opt-down. Time-ordered, so inserts append to the index instead of
scattering across it. Native `uuid` columns, generated by the application.

**Accounts are not profiles.** `accounts` holds a credential identity and nothing shown to
another member. A row mixing credentials with public presentation forces every read to filter
columns by audience, which is how a phone number reaches a payload a stranger can see. Phase 11
added a `profiles` table behind that boundary, holding the one thing another member is shown:
a `display_name`, and the `initials` derived from it.
Renaming is limited by `decisions/0007-display-name-change-policy.md`: creation is free, one
correction within 24 hours of it, then one real change every 30 days, refused with `409` and
the instant a change becomes allowed. `profiles.display_name_changed_at` records when, never
what — no previous name is stored or returned.

### Credentials

Opaque, never JWT. Immediate revocation forces a database read on every request, at which
point JWT's one real advantage — verifying without one — is already paid for and gone.

Not Sanctum either, reversing an earlier decision recorded here. Sanctum contributes bearer
parsing, a token table, hashing and a guard; it contributes nothing to rotation, families or
reuse detection, which is the entire security-relevant part. Building on it meant two token
systems, two hashing paths and two revocation paths in exchange for roughly eighty lines.

Format is `rma_{token_id}.{secret}` and `rmr_{token_id}.{secret}`: 256 bits from
`random_bytes`, stored as SHA-256 under distinct hash domains (`rm.access.v1:` /
`rm.refresh.v1:`) so a refresh secret cannot validate as an access token even if the prefix
check were removed. SHA-256 rather than bcrypt because a lookup credential must be findable
by hash. The id is carried in the token so validation is a primary-key read rather than a
search over a 64-character column.

**`auth_sessions` is the revocation family.** One row per logical device. There is no
`family_id` column because the family already has an identity. Revoking that row kills every
access token and every refresh generation at once — one `UPDATE`, and nothing walks a chain.

**`auth_tokens` is append-only.** One row per generation. The obvious design keeps one
refresh hash on the session and overwrites it, and it cannot detect reuse: once overwritten,
a stolen previous token is indistinguishable from a random string. The one signal that a
credential was stolen is the one that gets erased. Rotation therefore inserts, and generation
N's row survives with its hash and `rotated_at` intact — so reuse of ANY retained generation
is detected, not merely the previous one.

**Retention is a security parameter.** Reuse is detectable exactly as long as the row exists:
the session's lifetime plus `token_retention_tail`.

**Strict rotation, no grace window.** A grace period was considered and rejected: after a lost
response the client does not hold the successor's secret, so a soft refusal leaves it unable
to continue either way. The window bought no recovery and cost a real blind spot. If a
committed refresh response is lost in transit, the member re-authenticates.

**Concurrent duplicate refresh is treated as theft.** The server cannot distinguish a
duplicated legitimate request from a stolen credential, and resolves the ambiguity in favour
of security: when two requests present the same generation, one rotates and the other's
replay revokes the family — including the pair just issued to the winner. `SELECT … FOR
UPDATE` on the token row makes exactly one rotation succeed; `auth_tokens` is always locked
before `auth_sessions`, which is the whole deadlock strategy. The client prevents the benign
case with single-flight refresh.

### Lifetimes

All in `config/ridemate.php`, in seconds, so a test never hard-codes a duration:

| Key | Default | Meaning |
|---|---|---|
| `ridemate.auth.access_ttl` | 900 (15 min) | how long one access token is accepted |
| `ridemate.auth.refresh_inactivity` | 2 592 000 (30 d) | how long a generation stays exchangeable |
| `ridemate.auth.session_absolute_ttl` | 7 776 000 (90 d) | the ceiling rotation cannot lift |
| `ridemate.auth.token_retention_tail` | 2 592 000 (30 d) | how long reuse stays detectable |

An access token stays valid for its own lifetime after its generation is rotated, so a
proactive refresh does not 401 requests already in flight. Revocation still bites instantly,
because it lives on the session and every validation joins it.

**Account status is `active` or `suspended`.** Two states, because two have behaviour;
`deleted`, `deactivated` and `pending` are deferred until something both produces and
consumes them. Suspension answers `forbidden` (403), never `unauthenticated` — the credential
is genuine and the account is not permitted, and a 401 would send the client round the
sign-in loop forever. Producer is `ridemate:account:suspend`; `ridemate:account:restore`
reverses it without reviving revoked sessions.

Suspending is **one transaction**: the account row is locked, its status set, and every live
session revoked (`account_suspended`), committing together or not at all. Passcode sign-in
(`AuthenticateByPhone`) takes the same account row lock before it reads the status, so a sign-in
racing a suspension either commits its session first — and the revocation then finds it — or waits
and is refused. It can never open a session the revocation missed, which restoring the account
would otherwise bring back. `SuspensionLockingTest` holds each side open on a second connection
to prove the lock and the rollback.

Suspension changes the account and its sessions and nothing else. The member's published routes
stay `published` but are hidden from discovery and refuse new seat requests, both read live from
the owner's status, so restore brings them back with no further step. Pending requests, accepted
journeys and trips in progress are left exactly as they were; operator handling for those is a
separate future slice. The discovery side is recorded in `decisions/0008-discovery-v1.md`.

### One-time passcodes

Six digits, five-minute lifetime, five attempts, sixty-second resend cooldown, five issuances
per destination per hour — all in `config/ridemate.php`, and **one policy shared by every
delivered-code channel**. A passcode is the same 10^6 credential whichever way it travels, so
SMS and email get the same numbers; `OtpService` counts them per `(channel, destination)` pair,
so the channels are isolated from one another while sharing that policy. Stored as HMAC-SHA256
keyed by `APP_KEY` and bound to the destination, so a leaked table is useless without the key
and a hash lifted from one row cannot be replayed against another.

Issuance runs in one transaction: a per-number `pg_advisory_xact_lock` keyed on 64 bits of a
domain-separated SHA-256 (not `hashtext`, whose 32 bits collide around seventy thousand
numbers), then policy, then invalidation of **every** unresolved predecessor — expired ones
included, because `now()` is not IMMUTABLE and cannot live in the partial unique index, so a
stale row would otherwise lock a member out until a pruning job ran.

Delivery happens **after** the transaction commits. A failed send keeps the row: a
delivered-but-unrecorded passcode is worse than a recorded-but-undelivered one, and the
cooldown still applies — otherwise provoking delivery failures would be a way to bypass it.

**No production SMS adapter exists.** The default driver throws rather than discarding
silently, because a sender that swallowed would produce a deployment where sign-in appears to
work and no member receives anything. `local_echo` writes to `storage/app/local-otp/latest.txt`
— outside the logging pipeline, refusing to construct anywhere but `local`, overwriting rather
than accumulating, and recording only the last four digits of the number.

**Production sign-in is not operational until an SMS adapter is configured.**

#### Pilot sign-in uses operator-relayed passcodes; no real SMS is sent

`RIDEMATE_SMS_DRIVER=operator_relay` resolves `OperatorRelaySmsSender`, which is how the
invite-only pilot signs in without an SMS provider. It is **temporary pilot infrastructure, not
an SMS adapter**: no message leaves the server. The passcode `OtpService` already generated,
hashed and committed is written to `storage/app/operator-relay/`, the operator reads it with
`php8.4 artisan ridemate:otp:relay`, and relays it out of band to the invited tester, who
enters it as usual. **The OTP policy and the `/auth/*` contract are unchanged** — same code,
lifetime, attempt ceiling, cooldown and hourly cap, same `202`, same `POST /auth/otp/verify`.
A production SMS adapter is still a production-readiness requirement; this does not retire it.

**The operator is the human gate for invited testers.** Anybody can ask for a passcode, as
before; only a number the operator recognises gets one relayed. There is intentionally no
allowlist or invite check in code in this slice — that would be a second, weaker encoding of
the same judgement, and it is a separate decision if the pilot outgrows one operator.

**It fails closed outside an acknowledged pilot.** In `local` and `testing` the driver resolves
on its own. In **every other environment** — not only `production`, since a `staging` box with
real numbers is the same risk — its constructor also requires
`RIDEMATE_SMS_OPERATOR_RELAY_ACKNOWLEDGED=true`, a second, separately named key compared
strictly against boolean `true`. A driver value alone, copied from a `.env` or left over from a
test, therefore cannot put live passcodes and full phone numbers on a deployed server's disk.
It refuses at resolution, like `LocalEchoSmsSender` and `LaravelMailEmailSender`, so a
misconfiguration fails at boot rather than at the first tester's sign-in. `null` stays the
default and an unrecognised driver still throws.

**The sink: one file per number, overwritten.** The operator serves several testers at once
and must know whom each code is for, so — unlike the local echo — the full E.164 number is
recorded, as JSON beside the code and the hand-off time. One file per number was chosen over an
append log because it mirrors what is live: issuing a passcode invalidates every unresolved
predecessor for that destination, so only the newest code a number was sent can verify, and
that is exactly what one overwritten file holds. An append log would keep dead codes on disk
for no reader, need a lock so two testers' writes cannot interleave, and need rotation to stay
bounded. Each write goes to a `tempnam` file (created `0600` before any byte of the code lands)
and is renamed into place, so a reader never sees half an entry; the directory is forced to
`0700`; file names are a SHA-256 of the number so a listing is not a phone book; and
`storage/app/.gitignore` keeps the directory out of version control. Nothing is written to the
logging pipeline.

**Bounded, and expired entries are removed by the writer, not the reader.** At most one entry
per number, and every send first deletes entries (and abandoned temp files) older than the
passcode lifetime. `ridemate:otp:relay` is strictly read-only: it lists entries younger than
`ridemate.otp.ttl` — number, code, hand-off time — and nothing else, touches no database, logs
nothing and deletes nothing, so running it twice shows the same thing. Entries left after the
pilot's last send are inert, and deleting the directory is always safe. A listed code may
already have been spent; the sink does not know about verification, and asking the database
would mean the reader selecting rows it does not need.

**Registration's SMS half goes the same way.** `SendRegistrationPasscode` injects the same
`SmsSender`, so with this driver a registration's phone passcode also lands in the relay; no
registration code changed. `SmsDeliveryFailed` remains the existing `500`: this sender fails
only when the disk does, identically for every number, so it opens no recipient oracle.

An **email delivery seam** sits beside it — `App\Otp\Email\EmailSender`, one method, no
provider concepts — with the same refusing default and the same rule that an unrecognised
driver is a configuration error rather than a silent downgrade. There is deliberately no
`local_echo` counterpart: a phone number can be truncated to its last four digits and an
address has no equivalent safe half.

**A production-capable email adapter is implemented, and is not yet activated.**
`RIDEMATE_EMAIL_DRIVER=laravel_mail` resolves `LaravelMailEmailSender`, which hands the
passcode to Laravel's own mail stack as an ordinary text message. No provider SDK and no new
dependency: the thing on the other side is SMTP, and the framework already ships the
transport, the message builder and the configuration for it.

**What stands between that and operational email delivery is not code.** A controlled delivery
smoke test has to confirm that a message actually arrives, and it has not. One was attempted
against the pilot sender with a credential configured in a local ignored environment file —
no credential is present in this repository and none ever may be — and it failed before SMTP
began: `smtp.zoho.eu:587` could not be reached from any tested local network path, so the
connection timed out at the TCP layer. **SMTP authentication was therefore never reached, and
nothing about that credential's validity was established either way.**

So the adapter is proven by its tests and by nothing else: the suite sends through Laravel's
`array` transport and opens no socket, so a green suite says the right message is produced,
not that anybody received one. **Real email delivery remains unverified.** Reaching the
endpoint from a network that can route to it is deferred pilot-readiness work, not a defect in
this slice.

**Two keys, two questions.** `ridemate.email.driver` decides WHETHER RideMate delivers email;
`config/mail.php` decides HOW, and no RideMate code reads it. That separation is what keeps
the refusing default meaningful — `MAIL_MAILER` defaults to the log, which is the last place a
live credential may go, and it can route nothing until somebody deliberately selects the
adapter. Swapping endpoint, port, transport or sender identity is a `MAIL_*` change; the
adapter names no provider and does not move.

**The configuration guard runs the other way too.** With the adapter selected, a `production`
deployment whose Laravel mailer is `log` or `array` refuses to resolve the sender at all. That
is the sharpest failure in the chain because it does not error: `log` writes the passcode to a
file and *reports success*, so delivery appears to work, nobody receives anything, and the
only evidence is an absence. Refused at RESOLUTION, so a bad deployment stops at boot rather
than at the first member's attempt — the same rule `LocalEchoSmsSender` follows. A mailer name
`config/mail.php` does not define needs no guard of RideMate's: `MailManager` already refuses
it when the adapter's `Mailer` is injected. Local and testing keep every convenience; the
suite itself runs on `array`.

**The pilot sender is designated, not yet proven.** A shared mailbox on a shared domain,
configured to deliver through Zoho Mail's EU SMTP endpoint. The region is load-bearing — the
non-EU host answers `535` for this account, which reads as a bad password and sends an
operator hunting for the wrong thing. A RideMate
sender identity, its domain and its DNS are production-hardening work this pilot has not done,
and nothing in the code depends on which mailbox it is.

#### Email OTP is an internal capability, not a feature

`SendEmailPasscode` and `VerifyEmailPasscode` issue and verify a passcode on
`OtpChannel::Email`, with the same transaction ordering, the same policy numbers and the same
per-pair isolation as SMS. **Neither is publicly reachable**: no route resolves them and no
controller calls them. The registration path does not go through them either —
`SendRegistrationPasscode` issues into a registration's own scope and deliberately does not
delegate to these, which is what keeps a registration's code out of the namespace that signs
people in.

Destinations are normalized once by `App\Support\EmailAddress`, which delegates syntax to the
framework's `email:strict` rule — `egulias/email-validator`, already in the dependency set —
rather than to a second opinion about what an address is. `strict` rather than the looser
default is load-bearing: it refuses quoted local parts, comments, bare hostnames and address
literals, which is what makes lowercasing the whole address safe. Surrounding whitespace is
trimmed, a carriage return anywhere is refused outright, and the address is lowercased in full
— case-insensitive identity is a product decision, not a standards one, since RFC 5321 makes
the local part case-sensitive and no provider treats it that way. Nothing else folds: **dots
and `+tags` stay significant**, because whether they reach one mailbox is a fact about one
provider's routing rather than a fact about email, and guessing merges two members into one
identity with no way back. No DNS or MX lookup, and no IDN/punycode conversion — an
internationalized address is stored as written and lowercased, so `exämple.com` and its
punycode form remain two destinations.

**A successful email verification proves possession at that instant and returns a bare
boolean.** It creates no account, issues no access or refresh token, and produces no artifact a
caller can keep. There is no registration state and no proof credential: what a proven address
entitles anyone to is the registration slice's question, and inventing a token here to make
this return something more satisfying would be answering it by accident.

**The oracle the provider would otherwise have created, and how it is closed.** A real SMTP
transport rejects an invalid, unroutable or suppressed recipient *synchronously*, at
submission. While no provider existed, every sender was destination-independent and a
delivery failure on `POST /api/v1/registrations/otp` was a truthful `500`. A provider ends
that: left alone, a deliverable address would get `202` and a rejected one `500`, and the
endpoint would answer "does this mailbox exist?" — and, because suppression lists are built
from past bounces, partly "has this address been used here before?".

**So once the challenge has been issued, the email response is fixed at `202`.**
`RequestRegistrationPasscodeController` catches `EmailDeliveryFailed` and answers exactly what
it answers on success, byte for byte. `202` has always meant one thing — *the request was
accepted* — and it still does: not delivered, not that the mailbox exists, not that anybody was
verified. Proof is still presenting the actual code, which nothing on that path hands out.

**Classifying the transport's rejection is deliberately NOT done.** Splitting SMTP status or
error codes into "recipient-specific" and "infrastructure" would rebuild the same oracle out
of the provider's own vocabulary, and a provider's error taxonomy is not a security boundary.

Normalization happens at the **request boundary only**. `SendRegistrationPasscode` still
throws, so every internal caller and every test still learns that delivery failed; what is
normalized is the one thing a stranger can observe. `SmsDeliveryFailed` is still a `500`,
because no SMS provider has been selected and that sender refuses every send identically —
there is no oracle to close until one arrives, and the slice that introduces it owns the same
normalization.

**A failure stays observable server-side, and says nothing about who it failed on.**
`SendRegistrationPasscode` logs `otp.delivery_failed` with the challenge id; the adapter logs
`otp.email.transport_failed` with the failing exception's CLASS. Both sit under the
`request_id` every log line already carries. Nothing records the destination, the passcode or
the transport's own response — an SMTP rejection routinely quotes the recipient back, so the
transport exception is neither logged nor chained as a `previous` (a chained cause reaches the
renderer in a debug build).

**Residual risk, written down rather than hidden: timing.** Delivery is synchronous, so a
rejected recipient may still be distinguishable by how long the request takes. Closing that
means moving delivery off the request, which is async infrastructure this pilot does not have
and will not invent for one endpoint. It is accepted for the demo/pilot and belongs to
async-delivery hardening.

Email addresses are **sensitive data**, on exactly the footing phone numbers are: an address is
the member's identity and the thing an enumeration attempt is looking for. Neither an address
nor a passcode may enter the logging pipeline, and no exception message may carry one — the
renderer puts a message in the response body in a debug build.

#### Pre-account registration state exists, and nothing public reaches it

A mature new-account registration will require **both** a verified email address and a
verified phone number. Neither proof alone entitles anyone to anything, so proof has to
accumulate somewhere before an account exists — and that somewhere is deliberately not
`accounts`. Creating the account on the first proof and marking it incomplete would put a
principal the whole application must remember not to trust inside the table that defines
what a principal is.

So `registrations` holds it: a UUIDv7 id, a nullable canonical email and phone, a nullable
verification timestamp for each, one `expires_at`, a `completed_at` and a credential hash —
plus, since the completion slice below, a nullable `account_id` recording which account the
registration produced.
The proofs are **columns rather than a child table**, for the reason `phone_verified_at` is
a column — at most two rows per registration, of two known kinds — plus one the account case
did not have: "both proven" is a `NOT NULL` pair the database can check, where "two rows
exist" is a COUNT no constraint can express. Two `CHECK`s keep the pair honest in the one
direction that is true: a verification timestamp requires its identifier, while an
identifier without one is the ordinary state between issuing a passcode and verifying it.

**There is no uniqueness across in-flight registrations, and that is the decision.** "One
active registration per address" would need a predicate mentioning `expires_at`, which
`now()` cannot provide to an index — the wall `otp_challenges` already hit — so "active"
would degrade to "not completed" and one abandoned attempt would bar an address until
something pruned it. It would also buy nothing: an unproven registration confers nothing,
and two people racing on one address is not a conflict until one of them finishes.
Ownership is decided at completion, against `accounts`, and nowhere else.

**The registration credential is `rmreg_{id}.{secret}`** — 256 bits of `random_bytes`,
stored as SHA-256 under `rm.registration.v1:`. The prefix is longer than `rma_` and `rmr_`
because the most important thing to recognise about it is that it is not one of them, and
the distinct hash domain is the real separation: neither family's digests can validate as
the other's even with every prefix check deleted. It carries the row id so resolution is a
primary-key read, it expires with the registration rather than on a clock of its own, and it
**does not rotate**. Rotation bounds a long-lived credential and detects theft; this one
lives half an hour and is presented on every step, so re-presenting it is continuation
rather than reuse — the deliberate opposite of the refresh-token rule, which would otherwise
sign a member out of a flow they were halfway through.

Malformed, unknown, wrong-secret, expired and completed all resolve to the same `null`, so a
credential somebody does not hold cannot be probed for whether it ever existed or how it
ended. A malformed one is refused **before any query**, so caller-supplied text never becomes
a bound parameter.

**THE COMPLETION INVARIANT.** A registration credential authorizes only the advancement of
its own pre-account registration. The first successful completion may create the account and
issue its initial token pair atomically; once `completed_at` is set, the credential must
never again authorize token or session issuance. If that one response is lost in transit the
member signs in through the normal flow — the same answer Phase 9 gives for a lost refresh
response, and for the same reason: a credential that can mint sessions after it has served
its purpose is an unlimited session factory held by whoever kept a copy.

#### Registration proof: one transaction, and one lock order

`SendRegistrationPasscode` binds a destination to a registration and then sends a passcode to
it; `VerifyRegistrationPasscode` takes a registration, a channel and a code, and writes the
proof. Neither is a route's own target; both are reached through the controllers of the
public API described below, which is what puts request validation, credential resolution and
error mapping in front of them.

**Verification takes no destination, and that is the whole security property.** It reads the
destination from the locked registration row, so attaching a code earned on an address you
control to a registration naming somebody else's is not something a check has to catch: there
is nowhere to put the wrong value. **Binding is write-once per channel** and happens only as
part of sending, so a registration cannot come to name an address it never requested a code
at.

**A challenge belongs to a scope, and the scope is part of its identity.** A live challenge
used to be identified by `(channel, destination)` alone, which was right while every challenge
meant one thing. Registration made it false twice over: several registrations may name one
address at once — deliberately, since nothing is unique across in-flight registrations — so a
code issued for one verified another that had merely bound the same address; and a
registration's SMS code lived in the same namespace as a sign-in, so it could be presented at
`POST /auth/otp/verify` and open an account. Ordering the writes so that no caller currently
did either was not a fix: `otp_challenges` is where the identity lives.

So `otp_challenges.registration_id` is nullable, and `App\Otp\OtpScope` is the argument every
issue and verify now names. NULL is the **standalone** namespace — the sign-in path and the
internal Email OTP capability — identified by `(channel, destination)` exactly as before, which
is why `POST /auth/otp` is unchanged. A registration's challenges are identified by
`(registration_id, channel)`; the destination is not in that key because a registration binds
one destination per channel, once, for ever. Two partial unique indexes enforce the two rules,
neither mentioning expiry, because `now()` is not IMMUTABLE — so issuance still invalidates its
predecessors unconditionally, **within its own scope only**. One registration's resend cannot
kill another's live code, and neither can touch a sign-in. The foreign key cascades on delete:
`nullOnDelete` would be a privilege escalation with a tidy name, promoting a registration's
challenge into the namespace that signs people in.

**The scope partitions identity, never the abuse budget.** The cooldown, the hourly cap and the
issuance advisory lock stay keyed on `(channel, destination)` across every scope, because what
they protect is the address — the person whose inbox or handset receives the message. Scoping
them would let an attacker mint a hundred registrations and send one number a hundred times the
passcodes, which is the attack the budget exists for. The attempt ceiling stays on the challenge
row, as it always was, and destination-wide issuance is what bounds guessing across scopes.

**Consumption and proof commit together.** A consumed challenge with no proof is a code that
can never be verified again on a registration that can therefore never complete; proof
without consumption is a code that can be spent twice. So the registration layer owns the
transaction and calls `OtpService::verifyWithin()`, the sibling of `verify()` that requires
one to be open. Both run the same private `attempt()`, so the attempt ceiling, the
constant-time comparison and the consumption exist once. Calling `verify()` from inside
another transaction would have worked by way of Laravel turning it into a savepoint — the
same guarantee reached by accident, invisible to a reader.

**Lock order is `registrations` → `otp_challenges`, and it is mandatory.** The registration
row is taken first; `verifyWithin()` then takes the challenge row. There is no inverse path,
and `otp_challenges` carries no registration column precisely so that none can exist. A test
holds the registration row on a second connection and asserts the verification blocks **and**
that the challenge is untouched while it does.

**Proof is write-once.** A channel already proven is refused before any challenge is read, so
a second verification cannot move the timestamp and a resend cannot erase or refresh it —
this is the only writer, and it declines. Every refusal is the same `false`: no challenge,
expired, exhausted, wrong code, unbound channel, already proven, registration ended.

Existing OTP behaviour is untouched — hashing, expiry, the attempt ceiling, single
consumption, invalidation, cooldown, per-`(channel, destination)` budgets, channel isolation
— and `/api/v1/auth/*` is byte-for-byte what it was.

**What the proof slice itself does, and does not.** The aggregate, the credential, and
scope-isolated issue and verify on both channels. **Nothing else.** Neither
`SendRegistrationPasscode` nor `VerifyRegistrationPasscode` creates or modifies an account,
issues a token or writes `completed_at` — acting on two proofs is `CompleteRegistration`,
below, and it is a separate transaction. That was true while none of it was reachable and is
still true now that it is. **Mature registration is not operational**, and it could not be
even if the rest existed: neither channel has a production provider.

**Registration retention policy: `LEGAL REVIEW REQUIRED`.** An abandoned registration holds
an email address and a phone number, and the table has no sweep. Indefinite retention is
**not an approved permanent policy** — it is the current absence of one. The registration's
own half-hour lifetime (`ridemate.registration.ttl`) bounds how long a row is *usable*, not
how long it is *kept*, and the two must not be confused. The cleanup that would enforce a
retention period is deferred until the period is decided rather than invented here.

#### An account can hold a proven email address, and nothing puts one there

`accounts.email` and `accounts.email_verified_at` are nullable, and both are NULL on every
row that exists. That NULL is the truth about those members — they have not proven an address
— rather than a gap in them. **Adding a column is not adding a feature**: nothing writes
either one, no lookup resolves an account by address, `AuthenticateByPhone` and
`POST /auth/otp/verify` are untouched, and `AccountPayload` still names its five fields one
by one, which is precisely why a migration cannot publish something nobody decided to publish.

`phone_e164` and `phone_verified_at` stay NOT NULL. That is true of every existing row and of
every mature registration to come; relaxing it is what a transitional email-only account would
need, and that is a rollout decision nobody has made. There is no backfill, because there is
nothing honest to fill with — an `email_verified_at` invented for a member who verified
nothing would be the one thing a verification timestamp must never be. There is no
`registration_complete` flag either, and there must not be: it would mark every member who
signed up before the second channel existed as defective.

**The CHECK is two-way here and one-way on `registrations`.** A registration binds a
destination before proving it, because that is what the passcode is sent to, so there a
timestamp implies its identifier and not the reverse. An account has no in-between state: it
never holds an address it has not proven, so the pair travels together in both directions.

Uniqueness is a partial index on `email where email is not null`. PostgreSQL would already
permit many NULLs under a plain unique index; the predicate is written anyway, because it says
the rule is about addresses rather than rows and keeps the index off every legacy account.
Case-insensitive identity falls out of the **stored** form — `App\Support\EmailAddress`
lowercases the whole address — rather than out of a functional index, which keeps one
definition of "the same address" in the application and none in the schema. No dot removal, no
`+tag` stripping, no DNS.

**What this does not make operational.** Email login, login-factor choice, an upgrade path
for existing phone-only members, an email-change flow and dual-verification enforcement do
not exist. Account creation from a registration arrived in the next slice, below, and is
internal.

#### Registration completion: one transaction, and the account it produces

`App\Registration\CompleteRegistration` takes a registration and a device description and
returns a `CompletedRegistration` — one account and the initial access/refresh pair. It is
reached through `POST /api/v1/registrations/complete`, which publishes the token pair and
nothing else; the public surface and its error vocabulary are described below.

**Completion requires all of it.** A registration that may still be advanced — not expired,
not already completed — and that carries both canonical identifiers with both proof
timestamps. Anything less is refused; there is no partial completion and no transitional
account.

**The account is the registration's, not a copy of its words.** Both canonical identifiers
and **both proof timestamps** move across unchanged. Stamping `phone_verified_at` with the
completion time would make the account assert something false about when possession was
demonstrated, and the registration expires, so nothing could later correct it. Nothing is
renormalized on the way either: the strings were canonicalized once, by
`RegistrationService::bind()`, through the value objects `accounts` is indexed on. The id is
ordinary UUIDv7 and `status` is the column default — a registration does not produce a new
kind of account.

**One transaction, and the lock order is `registrations` → `accounts` → the session.** The
registration row is taken `for update` before anything is decided, so two simultaneous
completions serialize; under READ COMMITTED the loser re-reads the row once the lock is
granted, sees the winner's `completed_at` and refuses. The account insert and the
`completed_at` write commit together, so there is never an account whose registration is
still open and never a completed registration with nothing to show for it. Token issuance
composes inside the same transaction exactly as `AuthenticateByPhone` does it, because
`TokenService::issue()` opens none of its own.

**Uniqueness is the database's.** There is no "does an account already exist?" pre-check —
one would be a race with a window between the read and the insert, and it would quietly
become the real rule while the index sat unexercised. The insert is attempted and the unique
indexes arbitrate; only once one has fired does the action read `accounts`, to name **which**
identifier collided rather than **that** one did. The insert runs in a savepoint for the
reason `SubmitReview` gives: PostgreSQL aborts a whole transaction on the first failed
statement, so without it the classification could read nothing. A test holds an uncommitted
account on a second connection and asserts the completion **blocks on the index** and then
refuses — which a pre-check would not have done.

**A collision refuses; it never adopts.** Nothing attaches the registration to the existing
account, merges two accounts or overwrites an identifier. An account already holding the
number is somebody's — very likely a member who signed up by phone before a second channel
existed — and treating their row as this registration's outcome would hand a stranger their
account for the price of one SMS. The transaction unwinds and the registration stays open.

**`registrations.account_id` is durable provenance, and it is deliberately not reconstructed
from email or phone.** The two columns answer two different questions. `completed_at` says
completion happened, and is what makes the credential non-advanceable. `account_id` says
**which exact account this registration produced**, which nothing else in the schema records.
It is not a second copy of the first and it is not derivable: matching the registration's
identifiers against `accounts` is an *inference*, sound only while a verified identifier
cannot change and is never reused. Under a designed identifier-change flow it finds nothing;
under recycling — which phone numbers genuinely are — it finds a **different** account and
answers confidently with the wrong one, which is worse than answering nothing.

The earlier decision to defer the column until identifiers became mutable was wrong for a
reason its argument never reached: **the fact is knowable only inside the completion
transaction and cannot be backfilled.** Adding it later would record provenance from that day
forward and leave every earlier completion permanently unattributable.

The column is nullable, carries a foreign key to `accounts.id` with **RESTRICT** on delete,
is unique where non-null, and is bound to `completed_at` by a two-way CHECK: both NULL or
both set, never one without the other. It is written in the same statement as `completed_at`,
on the row already locked, so a completion cannot become two writes. RESTRICT rather than
CASCADE — deleting an account must not silently delete the record of where it came from — and
rather than SET NULL, which would destroy the one fact the column exists for while leaving a
row that still claims completion. No account deletion path exists, so it refuses nothing
today and forces the question to be answered by whoever ships deletion. **It decides nothing
about registration retention**, which remains `LEGAL REVIEW REQUIRED`: a foreign key is not a
retention policy, no duration may be inferred from it, and the constraint only ever restricts
deleting an *account* — a registration row is as deletable as it ever was.

Unique because one account is the product of at most one registration. That cannot be
violated today — completion only ever INSERTs a fresh account and refuses every collision
rather than adopting an existing row — which is precisely the `credential_hash` argument: the
constraint turns "it cannot" into "it did not". `account_id` is provenance and **not** a
replay credential; the credential's permanent uselessness after completion still rests on
`completed_at` alone.

**The credential dies here.** Once `completed_at` is set the registration is no longer
advanceable, so `RegistrationService::resolve()` returns the same `null` it returns for an
unknown credential. There is no "completion replay returns a fresh session": a client that
loses the response signs in through the normal flow, which is the same answer Phase 9 gives
for a lost refresh response. Normal account access and refresh tokens remain the only
post-completion credentials.

**Refusals are typed and internal.** `RegistrationCompletionRefused` carries an
`App\Registration\RefusalReason`, which is **not** a wire vocabulary yet — nothing
serializes it. That is deliberate: `email_already_registered` and `phone_already_registered`
each answer "does an account exist for this identifier?", which is the question an
enumeration attempt asks and one the sign-in path has never been willing to answer.
Publishing them is a separate argument. Expired and already-completed collapse into one
reason, as they do in `isAdvanceable()`.

**What the completion slice itself does not make operational.** No client flow, no email
login and no dual-verification requirement anywhere near `/auth/*` — phone sign-in is
byte-for-byte what it was, and a first-time member still becomes a phone-only account
through it. Neither channel has a production provider, so mature dual-verified registration
is **not** operational, which is still true after the public API below.

#### The public registration API — four steps, and the vocabulary it refuses to publish

`POST /api/v1/registrations` opens one, `POST /api/v1/registrations/otp` binds a destination
and sends it a passcode, `POST /api/v1/registrations/otp/verify` records the proof, and
`POST /api/v1/registrations/complete` turns two proofs into one account and returns the
ordinary token pair. That is the whole surface. It exposes the S4a–S4d state machine as it
already is; the only domain change it forced was typing `RegistrationService::bind()`'s
refusals, because two of the three are different public answers and telling them apart from
an untyped `RuntimeException` would have made the wire contract a function of English prose.

**The credential travels in the body and there is no registration id in any path.** Same
argument as the refresh credential, and stronger: `rmreg_` authorises one thing, is not a
bearer credential, and cannot parse in `AuthenticateToken` at all. A path segment carrying
the row id would look like an address and be treated as an authorization by the first client
that tried. No cookie, and no `auth.token` on any of the four routes.

**Start takes no body.** The registration begins empty and a destination is named at the
moment a code is sent to it, which is what stops a registration naming an address nobody
asked for a code at — and leaves both verification orders open, since neither channel is
privileged. **Verify takes no destination**, by the signature and by the contract, so the
attack the pre-account boundary exists for cannot be expressed through HTTP either.

**The wire vocabulary is deliberately narrower than the domain's**, and
`App\Support\ExceptionRenderer` is the one place they are translated. This is the only
refusal family in the application that does not publish `$e->reason->value` verbatim:

| Internal `RefusalReason` | Public answer |
|---|---|
| `RegistrationEnded` | `401 unauthenticated`, no `details` |
| `NotFullyProven` | `409 conflict`, `details.reason: not_fully_proven` |
| `ChannelAlreadyBound` | `409 conflict`, `details.reason: channel_already_bound` |
| `EmailAlreadyRegistered` | `409 conflict`, `details.reason: account_already_exists` |
| `PhoneAlreadyRegistered` | `409 conflict`, `details.reason: account_already_exists` |

The last two collapse because each answers "does an account already exist for THIS
identifier?" — the question an enumeration attempt asks, and one the sign-in path has never
been willing to answer. Kept apart on the wire, a caller could aim a registration at an
address and a number and read back which half belongs to a member. The domain keeps the
distinction because an operator reading a refusal needs it; the caller gets the one thing
they can act on.

**The collapse reaches `message`, not only `details`.** The refusal messages say which
identifier collided in plain English, and `message` is not suppressed outside a 500 — so
returning the exception's own text would have handed back through one field exactly what the
other was collapsed to hide, in every environment. A registration refusal's message is
therefore derived from the reason that SURVIVED the mapping rather than from the exception,
so the two cannot disagree. `RegistrationEnded` gets the same sentence an unresolvable
credential gets, word for word.

**Completion replay is a `401`, never a session.** `completed_at` makes the credential stop
resolving, so the second attempt is indistinguishable from an unknown one and creates
nothing. A client that loses the response signs in normally.

**No status endpoint, and no proof timestamp anywhere.** A client knows what it has proven
because it made those requests and read their answers; `expires_at` comes back from start.
Adding a read would publish registration state nobody needs and a timestamp no client acts
on.

**A delivery failure is a plain `500`**, exactly as on `POST /api/v1/auth/otp`: the challenge
committed, the cooldown applies, and the body says nothing about the destination. That
answer is honest only while no sender distinguishes destinations, and today none does. **The
unresolved provider requirement recorded above is now carried by the adapter rather than by
the endpoint**: a real provider that rejects an invalid, unroutable or suppressed recipient
synchronously must not surface that differently from a generic failure, or this becomes a
deliverability oracle and — because suppression lists are built from past bounces — partly a
"has this address been used here before" oracle. The email slice satisfied it by fixing the
response at `202` once the challenge has been issued; the SMS slice will owe the same.

**Registration's per-IP budgets are its own**, not the sign-in ones. A throttle buckets by
its limiter name, so sharing would let a registration attempt spend a member's ability to
sign in from the same network. The budgets that actually protect a person are unchanged and
still destination-wide across every scope, so minting registrations cannot multiply what one
address or one handset receives.

**Mature registration is still not operational for real members.** The SMS sender fails closed
in production — no SMS provider has been selected — so no real member can receive a phone
passcode, and mature registration requires both. So even once email delivery is activated,
this stays true: the email half would be answered and the SMS half would not. An acknowledged
pilot running `operator_relay` is the one exception, and only for invited testers an operator
relays codes to — see *Pilot sign-in uses operator-relayed passcodes* above.

### Rate limiting

Per-IP budgets use Laravel's `throttle` middleware on the **database** cache store. Not the
file store: `FileStore::add()` locks but `FileStore::increment()` is an unlocked
read-modify-write, and `RateLimiter` relies on it for every hit after the first — so parallel
requests lose hits and more get through than the limit allows, which is precisely the
concurrency an attacker creates. `DatabaseStore::increment()` runs in a transaction with
`lockForUpdate()`. **No Redis**: nothing here measures a need for it.

The limits that actually protect a member — one live challenge per destination, the cooldown,
the attempt cap — are counted from `otp_challenges` rows instead, because those must be exact and
survive a restart. `$request->ip()` is used for the throttle key and never persisted.

**Whose address that is** is configuration, not inference. Behind an HTTP reverse proxy the
TCP peer is the proxy, so without trust every member shares one bucket. With too much trust,
anyone chooses their own bucket by sending `X-Forwarded-For`. `RIDEMATE_TRUSTED_PROXIES` names
the proxies whose `X-Forwarded-For` and `X-Forwarded-Proto` are believed, as IP addresses or
CIDR ranges. Unset trusts nobody. Wildcards, `/0` ranges and malformed entries are refused at
boot. `App\Http\Middleware\TrustConfiguredProxies` replaces the framework's `TrustProxies`
rather than configuring it, because the framework version trusts every peer whenever the
client-written Host header names certain hosting providers. `TrustedProxyTest` holds both
directions. Deployment guidance is in `docs/pilot-deployment.md`.

**Four concepts stay separate**, as they have across the whole product: onboarding is a
device-local flag on the client; authentication is a credential the server accepts;
verification is identity checking; profile is presentation. Nothing couples them.

## Routes — the first product domain

Phase 10. A member publishes a journey they are already making, sees the ones they have
published, and withdraws one. `App\Routes` owns it.

### Places are reference data, and immutable

`places` is seeded, not managed: there is no admin UI, no CRUD endpoint and **no update
path**. The seeder is a no-op when the data is identical and **throws** when a slug it
already knows arrives with different coordinates or a different location, because silently
moving a place silently moves the geography of every route already published against it.

That immutability is what makes it safe for a route to hold a plain foreign key rather than
a snapshot of the place as it was: a row that cannot change cannot make a published journey
lie.

The pilot seeds five places — Kadıköy, Vapur İskelesi; Levent, Metro İstasyonu; Maslak,
Atatürk Oto Sanayi Metro İstasyonu; Ataşehir, Palladium; and İTÜ Ayazağa, Metro İstasyonu —
each a real meeting point rather than a district centroid, because these coordinates become
inputs to corridor matching where a centroid would misrepresent where somebody actually
waits. The rows themselves live in `app/Places/PilotCatalogue.php`; they are not copied here,
where a second copy would be free to drift.

**Coordinates are server-private.** `latitude` and `longitude` are `numeric(9,6)` with range
checks, and `point` is `geography(Point, 4326)` **generated always as stored** from them, so
the spatial value cannot disagree with the columns it came from. None of the three is on the
wire: `GET /api/v1/places` projects exactly `id` and `label`, which is all a client selecting
by identity and rendering by name has ever needed.

Geography is stored now and still read by nothing. **Phase 12 re-examined this and left it
alone**: discovery matches exact endpoint ids, so it needs no spatial predicate, and the GiST
index stays deferred to the commit that adds the first one. An index with no query is a write
cost with no reader. See `decisions/0008-discovery-v1.md` for why proximity was not built.

### Ownership

A route belongs to the account that published it, taken from `AuthContext` and **never from
a request field**. `GET /api/v1/me/routes` is scoped by the query itself, so there is no
parameter that could widen it. Every route endpoint requires `auth.token`; a suspended
account is already refused inside `TokenService::authenticate()`.

### Publication identity

The route's `id` is a **client-generated UUIDv7**, supplied in the request body. It is the
create-idempotency mechanism (tier 1 in `docs/api-conventions.md`), so a retry after a
dropped connection carries the same id and cannot publish the journey twice.

In one transaction, with the row locked:

| The id | Answer |
|---|---|
| unknown | create it — **201** |
| known · same owner · same semantic intent · still published | the existing route — **200**, nothing written, not even a timestamp |
| known · different owner | **409**, saying only that the id is taken |
| known · same owner · different intent | **409** |
| known · **cancelled** | **409** — see below |

**Semantic intent** is exactly the fields the client owns: origin, destination, recurrence,
departure date, departure time, seats offered and the four ride rules. It excludes
`published_at`, `created_at`, `updated_at`, `timezone`, `status` and `departure_state` — a
retry an hour later is the same intent and must be recognised as one.

**A cancelled id is spent.** Re-publishing it is `409` even when every field matches. The
member withdrew that journey, and a retry is meant to be indistinguishable from the first
attempt having succeeded — here the first attempt succeeded and was then deliberately undone,
so bringing it back would be a resurrection dressed as a retry. No replacement id is minted
server-side either: the client owns the id, so a genuinely new journey arrives with a
genuinely new one.

### Time belongs to the server

A route is a **plan, not an instant**. A recurring journey has no single instant, so
inventing one would be fabrication.

| | One-off | Weekdays |
|---|---|---|
| `departure_date` | required | **must be absent** |
| `departure_time` | wall clock | wall clock |
| At publication | must be **future in the route's own IANA zone** | no instant to check |
| Later | becomes `past`, derived at read time | stays `upcoming` while published |

A database check constraint enforces the date's presence and absence, so the two shapes
cannot be mixed even by a direct write.

**`timezone` is server-set** from `config('ridemate.pilot.timezone')` and is never accepted
from a client — a client that named its own zone could move its own deadline. It is stored
per row anyway, so that when a second city arrives, existing rows are not silently
reinterpreted.

**`departure_state` is derived at read time. It is not a column**, there is nothing to keep
fresh, and the clock does the work. The server computes it because the rule lives in the
route's own timezone; a client re-deriving it would eventually disagree about whether a
journey can still be cancelled, and would disagree silently.

**There is no `expired` status, no scheduled job and no sweeper.** The status check
constraint permits `published` and `cancelled` and nothing else.

### Cancellation

`POST /api/v1/routes/{routeId}/cancel`. A single-target transition, so it is naturally
idempotent (tier 2): **no request body, no `expected_status`, no `Idempotency-Key`.**

The first valid cancellation performs the transition once. Retrying on an already-cancelled
route succeeds without a second mutation: `cancelled_at` keeps its original value and
`updated_at` is not bumped. Read-time fields such as `departure_state` may legitimately
differ on the later response, so **byte-identical response bodies are not an API guarantee**
— resource state is.

A past one-off is **409**: withdrawing something that already happened rewrites history
rather than changes a plan. A route that is not the caller's is **404**, the same answer as
one that does not exist, so a member cannot learn that somebody else's route exists by trying
to cancel it.

### Listing

Keyset pagination on `(created_at desc, id desc)`, resuming with a row comparison rather than
a row count. The key uses the **server's** `created_at`: ordering by the id would be tempting
since a UUIDv7 is time-ordered, but that id came from the client and nothing obliges a client
to mint them in order. The id stays in the key as the tie-break.

`limit + 1` rows are fetched, which is how the endpoint knows a next page exists without a
second query.

The cursor is `Crypt::encryptString` over a versioned tuple. **Opaque means encrypted**, not
merely encoded — a base64 of the sort key would make the word false the moment somebody
looked at one. It carries no account id, no phone and no place label, and the query it
resumes is re-authorized on every request — owner-scoped here, eligibility-filtered on the
public feed — so a cursor is a position rather than a capability.

The version tag names the **surface**, not just the format: `rm.myroutes.v1` here,
`rm.discovery.v1` for the feed below. Both order by the same tuple, so an untagged cursor
would decode cleanly on the wrong endpoint and page from a position established on the other.
A cursor from the wrong surface is refused rather than decoded.

### Discovery

`GET /api/v1/routes/discover` returns other members' published journeys between an exact
`origin_place_id` and `destination_place_id`, newest first, with the same keyset pagination.
Eligibility excludes the caller's own routes, cancelled routes, one-off routes whose departure
has passed, routes whose owner has no profile — the card names a driver, so a driver
without a name is not discoverable — and routes whose owner is suspended. The last is read live
from the account, never stored on the route: the route stays `published`, creating a seat
request on it answers `404` like any route discovery does not show, and restoring the owner makes
it discoverable again. Suspension does not cancel, decline or end anything already pending,
accepted or in progress. Pages are filled rather than filtered, so a rejected
candidate never consumes a public slot and `next_cursor: null` means eligible results are
genuinely exhausted.

The driver projection is `display_name` + `initials` and nothing else. There is no ranking:
the ordering is recency and the client's copy says so.

**Everything about why — exact endpoints rather than a radius or corridor, plans rather than
`route_occurrences`, and the list of things this endpoint deliberately does not expose — is in
`decisions/0008-discovery-v1.md`.** It is not restated here.

### Ride rules, and one that is not settled

Four booleans, stored as four columns rather than a jsonb blob. They are persisted because
the Create Route screen already collects them, and publishing while silently discarding them
would make a working control inert.

⚠️ **`rule_no_pets` carries an explicit policy-review marker.** Connecting a "no pets" rule
to real matching or eligibility may raise accessibility and non-discrimination
considerations, and **legal, accessibility and product review is required**. The column stores
what the driver selected and the API returns it; nothing enforces eligibility from it. The owner
has decided to keep it enabled for the internal pilot, so the review is an open future item
rather than a pilot blocker (`docs/pilot-deployment.md` §0).

This records a review requirement and **asserts no legal conclusion** — how any particular
law applies to this use case is not a schema author's call, and no pet policy is invented
here.

### What is not in this domain

No cost, fare or contribution field — see *Cost-sharing vocabulary*. No driver name, rating,
verification badge, trip count, trust score or vehicle on a route: RideMate does not have
them, and a plausible value beside real departure times is what makes a screen of fixtures
look like server truth. No `route_occurrences`, no corridor query, no maps vendor, no
geocoding and no polyline. **RideMate does not know the driven road** — which is exactly why
discovery matches endpoints and claims no proximity.

Seat requests and trips are their own domains rather than fields on a route: a route is a
plan a driver stated, an asking is somebody else's, and whether the journey was made is a
third fact that neither of the other two implies. See *Trips* below.

### Privacy

A route's endpoints and times describe a real person's daily commute. Coordinates never leave
the server, `/places` exposes only `id` and `label`, and a test asserts that neither route
endpoint writes a commute into a log line.

Nothing here claims encryption at rest, an audit trail, or a precise-location consent flow.
None of those was built, and documenting a control that does not exist is worse than
documenting none.

## Trips — whether a published journey was actually made

A fourth truth, independent of the route's `status`, its `departure_state` and any seat
request. A published journey can be `completed`; a cancelled one was never begun; a journey
can be under way while somebody's asking is still pending. **Nothing reconciles them**, and
no endpoint derives one from another.

### One row per route, and one state it cannot hold

`trips` carries `route_id` with a **`unique` constraint**, so a journey has at most one trip.
Three states are storable, enforced by a check constraint as well as by the enum:
`in_progress`, `completed`, `aborted`.

The fourth state a caller sees — `not_started` — **is not stored**. It is what the absence of
a row means, turned into a state on the way out by `App\Trips\TripLifecycle`. Storing it
would need a row for every published journey nobody has begun, to say nothing that absence
does not already say.

Two further check constraints make the timestamps biconditional rather than merely nullable:
`completed_at is not null` **if and only if** the status is `completed`, and the same for
`aborted_at`. `started_at` is `not null` always — a trip exists because it started. A fourth
constraint forbidding both endings at once was written, mutation-tested, found unreachable
behind the two above, and removed rather than kept as a guard nothing can trip.

### The route row is the serialization point

All three commands take `lockForUpdate` on the **route**, and on nothing else. The trip is
read inside that lock, so two devices pressing Start converge: the second waits, finds the
first's trip, and answers with it. `unique (route_id)` stays as defence, not as control flow
— a domain that caught the constraint would be using the database to decide something it
could have decided itself.

Authorization and the lock live together in `App\Trips\OwnedRoute`, shared by all three, so
the rule cannot differ between them. A route that is not the caller's raises the same
non-disclosing **404** as one that does not exist.

Nothing here locks a seat request, which would invert Phase 13's `request → route` order.
That is the only two-resource lock order in the system, and a cycle is unreachable because
nothing takes them the other way round.

### Starting

`POST /api/v1/routes/{routeId}/journeys/{serviceDate}/trip/start` — bodyless, `201` the first
time and `200` for a repeat, both carrying the same trip.
`POST /api/v1/routes/{routeId}/trip/start` is the compatibility form kept from Phase 14: it
names no day, so it addresses a one-off route's single journey and refuses a plan with
`recurring_route_unsupported` rather than guessing which day was meant. Both forms resolve the
journey through `App\Trips\CommandedJourney`, so they cannot drift.

**An existing trip is resolved before anything mutable is checked.** Start names a single
target state, so a repeat must keep succeeding however the world has moved on since;
checking route eligibility first would make a command that already succeeded begin to fail
later. Phase 16b gives that rule teeth: a journey started on Tuesday evening is still
`in_progress` at one in the morning on Wednesday, and Tuesday is over — so a replay then would
answer `service_date_passed` about the journey the driver is sitting in, if eligibility ran
first. It does not.

Only a journey with no trip reaches the eligibility checks at all — and their order is
load-bearing:

1. **availability** — a withdrawn journey is refused before the clock, so a driver is told the
   journey is gone rather than told to wait for something that will never become possible.
2. **the departure instant** for that day, read in the route's own timezone. **No grace
   window**: an early start would be the server agreeing to something that has not happened.
3. **the service date, for a plan only** — a plan's journey belongs to one calendar date in the
   route's zone, and once that date has ended there it is `service_date_passed`. Wednesday
   morning is a different journey with its own command.

A one-off route keeps Phase 14's open-ended window: once its departure is past it can be
started, with no upper bound. The asymmetry is deliberate — a one-off journey has no next
occurrence for a late start to be confused with, and narrowing it would take something away
from drivers to make two unlike things look alike.

**No passenger is required.** A driver making the journey alone is making the journey, and
requiring an accepted seat would let an empty car block a departure that is happening anyway.

### Ending

`POST /api/v1/routes/{routeId}/trip/complete` and `.../trip/abort` — bodyless, always `200`,
never `201`: nothing is created, and a repeat returns the stored ending untouched.

**Eligibility is not re-run.** Recurrence, publication state, the departure instant and who
accepted a seat were creation concerns, answered when the trip began; asking them again would
let a journey that is demonstrably under way become impossible to finish because its route
changed afterwards, and a driver stuck with a permanently running trip has no honest way out.
`RouteDeparture::instant()` is deliberately not called by either.

A terminal state is immutable. Completing something already completed is that completion
observed again; completing something **aborted** is a different claim about what happened and
is refused rather than allowed to overwrite the record.

**No reason accompanies an abort.** No taxonomy has been designed, and a free-text field would
be somewhere one member writes about another.

### What a trip does not mean, and does not touch

`in_progress` means an authorized driver pressed Start and the server accepted it. **Not**
that the driver is at the origin, that the vehicle is moving, that anybody boarded, or that
any location is known — there are no coordinates in this API. `completed` means the driver
said the journey was made: not that anywhere was reached, that anything is owed, or that
anybody may now be reviewed.

Seat requests are untouched by all three commands: Phase 13's four states are the passenger's
own history, and a journey ending is not an answer to anybody's asking. Route cancellation is
untouched too, in both directions — `app/Routes` was not modified by this domain, and no trip
state is derived from a cancelled route.

### Refusals

Seven reasons, published at `error.details.reason` with `409 conflict`. Renaming one is a
breaking change; clients map each to their own approved copy, because `message` is
developer-facing English no client displays.

| reason | means |
|---|---|
| `recurring_route_unsupported` | the route-only form cannot address a plan's journey |
| `departure_not_reached` | the scheduled time has not arrived, in the route's own timezone |
| `service_date_passed` | that day is over where the route is — Start only |
| `route_unavailable` | the journey was withdrawn |
| `trip_not_started` | there is nothing to complete or abandon |
| `already_completed` | the journey was already reported as made |
| `already_aborted` | the journey was already abandoned |

`service_date_passed` bounds Start alone. Completing or abandoning a journey that already
exists has no calendar bound, and a withdrawn plan does not block either — otherwise a
cancellation would leave a trip `in_progress` for ever with no honest way out.

Two of these strings are also seat-request reasons, deliberately: the same meaning deserves
the same wire string, which keeps a client's mapping simple. The two vocabularies stay
separate schemas so neither domain's next reason has to be argued in the other — and because
they overlap, `Error.details.reason` is `anyOf` rather than `oneOf`, which would reject
exactly the values both enums share.

There is no `trip_already_started`. It would only have described a route cancellation refused
because a trip exists, and nothing refuses that — `CancelRoute` never reads a trip. Phase 14
justified this by saying the two windows could not overlap: a one-off route is cancellable
only while its departure is upcoming, and a trip only startable once it is past. That held for
one-off routes and does not hold for plans — a weekday plan is upcoming for ever, so it can be
cancelled while Tuesday's journey is under way. The conclusion survives for a better reason:
cancelling a plan says no *future* journey will run, it does not rewrite one already
happening, and the driver on that one must still be able to finish or abandon it.

### Where the lifecycle is published

On exactly three schemas: `MyRoute` (the owner's own list), `MySeatRequestRoute` (the journey
nested in a passenger's own asking), and `TripEnvelope` (the body of the three commands).

**Not** on `Route`, which publication and cancellation answer with; not on `RouteEnvelope`;
and not on `DiscoveredRoute`. The public feed says nothing about whether a journey was made,
and a contract test asserts `MyRoute` is `Route` plus `trip` exactly, so a field added to one
and not the other fails rather than quietly leaving the owner's list behind.

### What is not in this domain

Phase 14 supported **one-off journeys only**; Phase 16b did not. A weekday plan now has a trip
per day it runs, addressed by `(route_id, service_date)` — and `route_occurrences` still does
not exist, because a journey is a VALUE rather than a row. What a plan does not have is a
lifecycle of its OWN: `MyRoute.trip` is null for every recurring route, which says the question
belongs to a date rather than to the plan. Nothing infers a lifecycle automatically: no scheduler completes a trip, no clock aborts one, and no departure passing
starts one. There is no location, GPS, map, navigation, realtime channel, polling endpoint,
push notification, chat, SOS, attendance, boarding, no-show, review eligibility, rating, trust
signal or cost anywhere in it.

## Reviews — what one member says about one completed relationship

A fifth truth, and the narrowest domain in the service. One member rates one seat request
they were party to, once, from one to five. There is no text, no tags, no reply, no
moderation state and no aggregate of any kind.

**A review is a claim, not a record of events.** It says what one member thought of a journey
the driver declared completed. It is not evidence that anybody boarded, was collected, or
travelled — nothing in this service observes that — and no response, field or name in this
domain may imply otherwise.

**Reviews are private feedback, not reputation.** No average, no count, no distribution, no
rank and no public profile rating is computed or stored anywhere, and a member's reviews are
readable only by the member they are about. That is why there is no
`GET /accounts/{id}/reviews` and no rating on `DiscoveredRoute`: a reputation surface would
need an aggregate, and this service deliberately has none to give.

### The table holds nothing it can derive

`reviews` carries five columns: `id` (client-generated UUIDv7, also the idempotency key),
`seat_request_id`, `reviewer_role`, `rating`, and timestamps. The unique constraint is
`(seat_request_id, reviewer_role)` — one review per side per relationship — with check
constraints pinning the role to `driver`/`passenger` and the rating to `1..5`.

**There is no account column, and that is the point.** Both parties are already determined by
the seat request: the passenger is `seat_requests.account_id`, the driver is
`routes.account_id` for that request's route. Storing `reviewer_account_id` and
`reviewee_account_id` beside the role would permit rows naming a party the seat request
contradicts. Leaving them out makes such a row unrepresentable rather than merely rejected in
application code — there is nowhere to write one.

**No release state is stored.** There is no `release_at` and no `counterpart_reviewed_at`,
because a review is released when the counterpart row exists or the window has closed, and
both are already knowable at read time. Storing either would force the second submission to
UPDATE the first — a lock and a transaction in a command that needs neither, and a second
copy of a fact that can drift from the first. And there is no `submitted_at`: a review is
immutable once written, so `created_at` **is** the moment it was submitted.

`SchemaAllowlistTest` asserts the forbidden columns by name, so adding one fails a test
rather than passing review.

### Submitting

`POST /api/v1/seat-requests/{requestId}/review`, with exactly two fields: `id` and `rating`.

**The role is never sent.** Which side the caller is, is derived from the relationship by
`App\Reviews\ReviewParticipants`. Letting a client say would let a passenger file a review
as the driver.

**Identity is checked before mutable eligibility**, the ordering `RequestSeat` and `StartTrip`
already use. A caller who is not a party to the request gets `404`, not a refusal — so nobody
can learn which request ids exist by trying to review them. Only once the caller is known to
be a party does the command speak about the journey's state at all.

**Idempotency is tier 1**: the client generates the review's own id, and the same id is the
same review. A first create answers `201`; an exact replay of the same `{id, rating}` answers
`200` with the review that already exists. A replay is answered even after the window has
closed — the review landed, and reporting it as refused would be telling the client something
false about work it completed. **The identity is the whole payload**, not the id alone: the
same id carrying a different rating is `id_already_used`, because it describes a different
review. No `Idempotency-Key` table is involved; see *Idempotency* in `api-conventions.md`.

**No lock is taken.** Both preconditions are terminal — an accepted seat request and a
completed trip never revert — so there is nothing for a concurrent writer to invalidate. The
only race is two submissions under the same identity, which the unique constraint decides;
the insert runs inside a savepoint so a unique violation can be classified and re-read rather
than aborting the surrounding transaction.

### Eligibility, and what it is not

A review may be submitted when all of these hold, and the server is the only judge of them:

1. the caller is a party to the seat request;
2. the seat request is `accepted`;
3. the route's trip is `completed`;
4. now is before `trips.completed_at` + 14 days.

**A cancelled route does not override a completed trip.** The two are independent truths: a
driver may withdraw a plan after marking its trip completed, and that record stands. Nothing
in this domain consults `routes.status`.

**The window is the server's arithmetic.** `App\Reviews\ReviewWindow` owns the fourteen days;
no client computes it, and none is given the deadline to compute it from.

### Refusals

Five reasons, published at `error.details.reason` with `409 conflict`. Renaming one is a
breaking change; clients map each to their own approved copy, because `message` is
developer-facing English no client displays.

| reason | means |
|---|---|
| `seat_request_not_accepted` | the caller is a party, but the asking was never accepted |
| `trip_not_completed` | the journey was not reported as made |
| `review_window_closed` | more than fourteen days have passed since it was completed |
| `already_reviewed` | this caller has already rated this relationship, under another id |
| `id_already_used` | that id exists and describes a different review |

`seat_request_not_accepted` exists because `404` would be wrong and `trip_not_completed`
would be false: a caller is a legitimate party to their own pending, declined or withdrawn
request, and is entitled to be told which fact stopped them.

There is no `self_review` — asking for a seat in your own car is already refused `own_route`,
so the pairing cannot exist. There is no `not_a_participant`: that is the non-disclosing
`404` above. `id_already_used` is spelled exactly as `App\SeatRequests\RefusalReason` spells
it, because it means the same thing on the same kind of create path; the two vocabularies
stay separate schemas, which is why `Error.details.reason` is `anyOf` rather than `oneOf`.

### Release is a read-time predicate, not a state

A review about a member becomes readable when **the counterpart review exists, or fourteen
days have passed since the trip completed**. Both halves are one SQL predicate in
`App\Reviews\ReleasedReviews`, applied inside the query.

That placement is the whole design. Filtering after the fact would let unreleased rows
consume page slots and cursor positions, so a member paging their feed could infer how many
reviews they cannot see — which is exactly what the rule withholds. Rows that are not
released are never candidates.

**Nothing sweeps.** There is no scheduler, no queued job and no `release_at` to sweep; the
window closing changes nothing in the database, it changes what the next read returns. The
same discipline as Phase 10's absent `expired` status.

### Where reviews are published

On exactly three surfaces:

* `GET /api/v1/me/reviews` — released reviews **about** the caller, newest first, cursor
  paginated on `(created_at DESC, id DESC)`. Each row carries `id`, `rating`, `submitted_at`,
  the reviewer's `display_name`, `initials` and `role`, and the journey's `origin`,
  `destination`, `departure_date` and `departure_time`. The journey is attribution — it lets a
  member tell two ratings from the same person apart — and carries **no identifier**: no seat
  request, route, trip, account or place id, and no coordinates.
* `my_review` on `MySeatRequest` (the passenger's own listing) and `RouteSeatRequest` (the
  driver's incoming listing) — `id`, `rating`, `submitted_at`, or `null`. It answers *have I
  already rated this*, and says nothing about the counterpart or about release.
* The submission response itself, the same three fields.

**Not** on the seat-request command responses, which share those payload classes but call
`envelope()` rather than `page()`; not on `Route`, `MyRoute`, `DiscoveredRoute` or
`TripEnvelope`. A contract test asserts the two listing schemas carry `my_review` exactly, so
a field added to one and not the other fails.

### What is not in this domain

No aggregate, average, count, distribution, histogram, rank or trust contribution. No public
profile review query. No text, tags, photos, reply or edit — a review is immutable, so there
is no update endpoint and no `updated_at` semantics beyond the column. No moderation, report,
appeal or hide. No notification that a review arrived or was released. A review still needs a
COMPLETED trip, and since Phase 16b that trip may belong to any date a plan runs — the review
resolves it by `(route_id, service_date)` through the seat request's own day, never by route. No attendance, boarding,
no-show or presence signal anywhere near it, and nothing here is evidence that a journey was
physically taken.

## Admin and operations

The invite-only beta is explicitly human-in-the-loop: identity review, moderation, report
triage, safety escalation and account intervention are all manual at first. That requires
an authenticated, audited internal surface — and manual operations must never mean editing
production rows or SSH-ing into a server.

**The admin surface will be a custom internal panel consuming this API. Filament is not
the plan.** Nothing for it is designed or installed in Phase 8.

This reverses part of the original stack argument, and the reversal is recorded rather than
quietly dropped: Filament's speed was one of three reasons Laravel was chosen over NestJS.
The choice still stands on the other two — Postgres-backed queues without forcing Redis,
and no TypeScript type-sharing benefit against a Dart client — plus first-class migrations
and testing and Reverb available later. But an argument that no longer applies should not
keep sitting in the justification as though it does.

A practical consequence worth noting: an API-consuming admin panel is held to the same
OpenAPI contract as the mobile client, which is a genuine benefit — the internal tool
cannot quietly depend on undocumented behaviour.

## Trust Score and matching — named, not specified

Both are backend-owned. Neither is designed here, and the client is forbidden from
computing either.

A **Trust Score** service must consider identity verification level, account age, completed
journeys, cancellation behaviour, ratings received, reports upheld, fraud signals and
device risk. It must **not** derive from verification step counts — the approved design
shows two verified steps against a score of 60, which disproves any step-derived formula —
nor define colour thresholds, nor assert points per journey. The scoring policy, the appeal
path and whether a member may see their own breakdown require separate product, legal and
safety approval.

A **matching** service must consider geographic corridor overlap, driver detour cost,
temporal overlap, seat availability, mutual blocks and verification preferences. Build the
filter, defer the ranking: the server returns an explicit order and the client renders it
verbatim, which is the contract the client already implements. Two policy-flagged
preferences stay inert until legal, safety and product review completes.

## Cost-sharing vocabulary

`fare`, `price`, `pricing`, `earnings`, `income`, `payout`, `revenue`, `charge`,
`commission` and `invoice` may not appear as identifiers in the API contract — field names,
path segments, parameter names, enum values or operation ids.

**No cost value exists anywhere in the real model.** Phase 10 considered one and decided
against a column, a request field, a response field, an OpenAPI property, a calculation
helper and a server-side default — because nothing in the product produces a figure any of
them could honestly carry. A route the server owns has no amount on it.
`cost_share_per_person` is the term reserved for that concept **if it ever becomes real**;
today it names nothing, and the client screens still showing an amount are drawing fixtures
on surfaces that make no server claim.

`tests/Contract/VocabularyTest.php` enforces this against `openapi/openapi.yaml`. It
inspects identifier positions only, so the contract can explain *why* the words are
forbidden without tripping its own rule — something a grep could not do. The guard has its
own test, which caught a real defect on the day it was written: the tokenizer split
snake_case but not camelCase, so `driverEarnings` would have passed.

This is a product and regulatory-characterisation boundary, not a style preference.
Whether driver-set cost sharing may ever become editable is a question for legal and
product review, not for a schema author.

## Roadmap — Phase 16 onward

In dependency order. Only what a phase earns is created.

**Discovery could not follow publication**, which is the correction Phase 10 forced: every
fixture field on the client's match card named a phase that had to come first. Phase 11
supplied the one that gated the rest — a driver's name — and Phase 12 then shipped the
narrowest discovery that needs nothing else. The remaining fields still name their phases: a
rating needs reviews, a verified badge needs verification, a trip count needs the trip
lifecycle, an approval rate needs seat requests, and a Trust Score needs all of them.

**Phase 15 settled one of those by refusing it.** A rating needed reviews, and reviews now
exist — but the match card's rating field stays withdrawn, because this service publishes no
aggregate for it to show. What Phase 15 unblocked is a Trust Score input, not a number on a
card.

| Phase | Scope | Unblocks |
|---|---|---|
| 11 | **Profile minimum** ✅ | a name and initials — another member can finally be named honestly |
| 12 | **Discovery** ✅ | exact-endpoint search over published plans, the first public feed with cursor pagination, and a card reduced to what the service knows. **Not** corridor matching: `route_occurrences`, the spatial query and its GiST index were re-examined and deliberately not built — see `decisions/0008-discovery-v1.md` |
| 13 | **Seat requests** ✅ | seat availability became a real quantity and approval rate got a source. Expected to need tier-3 `Idempotency-Key` and did not: every command names a single target state |
| 14 | **Trip lifecycle** ✅ | whether a journey was actually made — the fact a trip count would have to count. See *Trips* above |
| 15 | **Reviews** ✅ | a rating a member can give and read — **not** a public one. No average, total or distribution is computed, so the match card's rating field stays withdrawn. See *Reviews* above |
| 16 | **Verification** | the verified state and its badge |
| 17 | **Trust Score** | depends on 13–16; the match card is finally whole |

**Independent tracks**, deliberately unnumbered because none of them gates another: messaging,
Safety/SOS, push, a maps vendor — added when a real map or routing consumer exists, not to
store coordinates, which already works without one — the production SMS adapter, and
**corridor or proximity matching**, which is now a track rather than a phase: discovery works
without it, and it cannot be built honestly until something knows the driven road.

**The production SMS adapter is a beta blocker, not a phase.** Sign-in is not operational
until one is configured. The pilot's operator-relayed passcodes are temporary infrastructure
for invited testers and do not change that.

## The schema, and what is deliberately absent

Thirteen tables exist. Phase 9 created `accounts`, `auth_sessions`, `auth_tokens`,
`otp_challenges`, and Laravel's own `cache` and `cache_locks`; Phase 10 added `places` and
`routes`; Phase 11 added `profiles`. Phase 12 added none — discovery reads what publication
and the profile already store. Phase 13 added `seat_requests`, Phase 14 added `trips`,
one row per route, and Phase 15 added `reviews`, one row per party per relationship.
Phase 18 added `registrations`, one row per registration in progress — see
*Authentication*. `SchemaAllowlistTest` asserts that list exactly, so a fourteenth cannot
arrive without editing it — the descendant of Phase 8's "no product table exists" guard,
which was the same assertion with an empty list.

Still **not created**, each with a reason rather than an oversight:

* `users`, `personal_access_tokens` — what a framework default or a Sanctum install would
  make. Both were rejected above.
* `verifications` — an account exists only after a passcode is verified, so the table would
  hold one row per account, of one kind, in one state. That is a column: `phone_verified_at`.
  It becomes a table when a second kind exists. `registrations` is not it: that holds proof
  for an account that does not exist yet, and its rows end rather than accumulate.
* `consents` — recording acceptance of a document that does not exist would be manufacturing
  legal state.
* `devices` — session rows carry the device metadata a member would be shown; a table earns
  its place when push tokens arrive.
* `audit_events` — no ops surface reads them, and the auth tables already carry their own
  timestamps.
* `jobs`, `failed_jobs` — nothing is queued.
* `route_occurrences` — **Phase 16b got the dated consumer and still did not build the
  table.** ADR 0008 deferred it because the horizon is a property of whatever reads the rows,
  and nothing read them. Seat requests for a specific day and trips on a specific date now do,
  and `App\SeatRequests\SeatRequestHorizon` is that horizon — but a journey turned out to be a
  VALUE, `(route_id, service_date)`, not a row. Materialising one would mean writing rows
  nothing needs an id for, and keeping them in step with the plan they came from.
* `idempotency_records` — Phase 10's two commands are idempotent by their own shape, so the
  table would have no writer. See *Idempotency* in `docs/api-conventions.md`.
* `vehicles`, `participants`, `trip_locations`, `conversations`, `messages`,
  `trusted_contacts`, `safety_incidents`, `blocks`, `reports`, `notifications` — later
  phases. (`seat_requests`, `trips` and `reviews` were on this list until Phases 13, 14 and
  15 created them.)

`app/Modules` does not exist either — see *Structure*. Ten namespaced domains with a
one-way dependency arrow do not yet justify moving working code into a framework for
enforcing what is already true.

Laravel's default users, session and cache migrations were **deleted** rather than edited.
They encode an email-and-password account a phone-first product has not approved, and a
wrong table is harder to remove later than to never create. The `User` model, its factory
and `config/auth.php` went with them.

**Rate limiting arrived in Phase 9** — see *Authentication*. Phase 8 deferred it, correctly: Phase 8 exposes no route it could throttle, so
wiring a limiter would mean a cache store, a cache table and middleware with no traffic —
exactly the placeholder infrastructure this phase refuses. The policy is decided (per-IP
and per-account limits, database cache store) so Phase 9 implements it rather than invents
it.

# Pilot deployment runbook

How to put this service behind HTTPS for the invite-only pilot. It does **not** choose a host,
a provider, a domain or a certificate authority, and nothing here provisions one. It assumes a
Linux host with PHP 8.4, PostgreSQL 16 + PostGIS 3, a web server running PHP-FPM, and TLS
terminated in front of the application.

Every step has a check. Do not skip a check because the step before it printed nothing: several
of the failure modes below look like success.

## 0. What this pilot is and is not

* **Sign-in is operator-relayed.** No SMS is sent. `RIDEMATE_SMS_DRIVER=operator_relay` writes
  each passcode to a private directory, and an operator relays it to the invited tester. The
  operator is the gate for who gets in; there is no allowlist in code. See §6.
* **A production SMS adapter does not exist.** That is still a production-readiness requirement
  and this runbook does not change it.
* **Tracked separately, not addressed by this runbook:** the `rule_no_pets` ride rule, which
  needs legal, product and accessibility review before the pilot; how an operator handles a
  suspended member's pending, accepted and in-progress journeys; and the production SMS adapter.

## 1. Environment

Start from `.env.example`. `.env` is never committed and is readable only by the deploy user
and the web-server user. It must not sit under `public/`.

| Key | Pilot value | Why |
|---|---|---|
| `APP_ENV` | `production` | Several guards refuse to run anywhere else, or refuse only here. |
| `APP_DEBUG` | `false` | **Required.** `true` renders exception traces, paths and configuration to any caller. |
| `APP_KEY` | generated once: `php8.4 artisan key:generate --show`, then set by hand | Never reuse a development key. |
| `APP_URL` | `https://<the API host>` | |
| `APP_RELEASE` | the commit SHA being deployed | Reported by `/health` and every log line. |
| `LOG_CHANNEL` / `LOG_LEVEL` | `json` / `info` | One structured line per request; no bodies or headers are ever logged. |
| `DB_*` | the pilot database and its own role | Never a database another project uses. |
| `CACHE_STORE` | `database` | **Required.** The rate limiter needs an atomic increment; the file store loses hits under concurrency. |
| `RIDEMATE_SMS_DRIVER` | `operator_relay` | Pilot sign-in. The default, `null`, refuses every send. |
| `RIDEMATE_SMS_OPERATOR_RELAY_ACKNOWLEDGED` | `true`, exactly | **Required with `operator_relay`.** Outside `local`/`testing` the driver refuses to resolve without it. |
| `RIDEMATE_EMAIL_DRIVER` | leave unset (`null`) unless email delivery has been separately proven | See *Email delivery* in `docs/architecture.md`. |
| `RIDEMATE_TRUSTED_PROXIES` | see §2 | Decides whose address the rate limits count. |
| `RIDEMATE_LIMIT_*` | see §3 | |
| `RIDEMATE_PILOT_TIMEZONE` / `RIDEMATE_PHONE_REGION` | defaults (`Europe/Istanbul` / `TR`) | Set only to state them explicitly. |

Leave `RIDEMATE_ACCESS_TTL`, `RIDEMATE_REFRESH_TTL`, `RIDEMATE_SESSION_TTL` and
`RIDEMATE_TOKEN_RETENTION` at their defaults. Token retention bounds refresh-reuse detection,
which is a security property, not housekeeping.

After any change to `.env`, rebuild the configuration cache. With a cached configuration,
`.env` is not read at all:

```bash
php8.4 artisan config:cache
```

## 2. HTTPS termination and trusted proxies

TLS terminates in front of the application, at a web server or load balancer. The API is
never served over plain HTTP to the internet. Redirect port 80 to HTTPS, or close it.

The client address matters because it is the key for every per-address rate limit. Which
setting is right depends on how PHP receives the request:

**The web server hands requests straight to PHP-FPM (FastCGI), on the same host.** PHP already
sees the real client as `REMOTE_ADDR`. Leave `RIDEMATE_TRUSTED_PROXIES` **unset**. Nothing is
forwarded, so there is nothing to trust.

**An HTTP reverse proxy or load balancer sits in front of the web server that runs the
application.** PHP sees the proxy's address. Set `RIDEMATE_TRUSTED_PROXIES` to that proxy's
address, as PHP sees it connect: one IP, a comma-separated list, or a CIDR range. The proxy must:

* **append** the peer it saw to `X-Forwarded-For` (nginx: `$proxy_add_x_forwarded_for`), and
* **overwrite** `X-Forwarded-Proto` with the scheme it actually received (nginx: `$scheme`).

Only those two headers are believed. `X-Forwarded-Host`, `-Port` and `-Prefix` are ignored even
from a trusted proxy.

Refused at boot, so every artisan command and every request fails until the value is fixed:
`*`, `**`, `REMOTE_ADDR`, `PRIVATE_SUBNETS`, any `/0` range, a host name, an empty entry and
anything else that is not an IP address or a CIDR range. "Trust whoever connects" is safe only
if the network guarantees the proxy is the only peer. That is a property of the host, and it
stops being true the day someone opens a port.

**The application's own listener must not be reachable except through the proxy.** Bind it to
loopback or a private interface, or firewall it. A trusted range that also covers the public
internet lets anyone choose their own address.

## 3. Rate limits for a shared-address pilot

The budgets are per **address** per hour. Testers on one office Wi-Fi, or behind one carrier
NAT, share an address and therefore share every budget. The defaults are unchanged in code; a
pilot that expects this raises them through the environment.

The protections that matter for a member are **not** per address, and are not configurable
from the environment: one live passcode per destination, a 60-second resend cooldown, five
verification attempts, and five passcodes per destination per hour, all counted from the
database. Raising the address budgets does not weaken them.

To size the budgets, estimate **N**, the most testers expected behind a single address at once:

| Key | Default | Consumed by | For N testers on one address |
|---|---|---|---|
| `RIDEMATE_LIMIT_REFRESH` | 30 | an active app can refresh at most once per access lifetime (15 min), up to 4/hour per device | at least `4 × N`, with headroom |
| `RIDEMATE_LIMIT_OTP_REQUEST` | 20 | one per sign-in, plus resends | at least `2 × N` if everyone may sign in within the same hour |
| `RIDEMATE_LIMIT_OTP_VERIFY` | 10 | one per sign-in, plus mistyped codes | at least `2 × N` |
| `RIDEMATE_LIMIT_REGISTRATION_*` | 10–20 | the registration flow, if the pilot uses it | scale the same way |

Values below 1, and values that are not numbers, refuse to boot. Record the chosen values
alongside the deployment. They depend on the invite list, not on the code.

## 4. Deploy the code

```bash
composer install --no-dev --optimize-autoloader
php8.4 artisan config:cache
php8.4 artisan route:cache
```

The web server's document root is `public/`, and nothing above it is served. `storage/` and
`bootstrap/cache/` are writable by the web-server user and by nobody else who does not need them.

## 5. Database

The pilot database is its own database with its own role. PostGIS must be installable; the
extension itself is enabled by a migration.

```bash
php8.4 artisan migrate --force
```

`--force` is the non-interactive confirmation that `APP_ENV=production` demands. Then install
the pilot place catalogue. It is reference data, not sample content: without it no journey can
be published.

```bash
php8.4 artisan db:seed --class=PilotPlaceSeeder --force
```

The seed can be re-run safely. It inserts missing places, does nothing for identical ones, and
**throws** if a place under a known slug has different data. That error means someone edited
the catalogue, and a published route would silently move. Do not "fix" it by deleting rows.

Nothing else is seeded. There are no demo accounts and no example routes.

## 6. Operator relay

The web server writes relay entries under `storage/app/operator-relay/` as **its own OS user**
(for example `www-data`), in a `0700` directory with `0600` files. The operator therefore reads
them as that same user:

```bash
sudo -u www-data php8.4 artisan ridemate:otp:relay
```

Run it as a different user and the command cannot read the directory. **It then prints "No
unexpired relay passcodes." rather than an error**, which looks like "nobody has asked yet".
If a tester says a code was requested and the listing is empty, check the user first.

Never widen the directory's permissions to make it readable by the deploy user; the sender
resets it to `0700` on its next write regardless. The command is read-only, touches no
database and logs nothing. Relay a code only to a number that was actually invited.

## 7. Verify

```bash
curl -fsS https://<host>/health     # {"status":"ok", "environment":"production", "release":"<sha>", ...}
curl -fsS https://<host>/ready      # {"status":"ready","checks":{"database":"ok","postgis":"ok"}}
```

`/ready` answers `503` with `not_ready` if either dependency fails, and never says why. The
reason is in the log line the request wrote. `/health` never touches the database, so it can
be up while `/ready` is down. Probe `/ready` to decide whether to send traffic.

## 8. Security checks before exposing the API

Tick every one before an invite goes out.

- [ ] `APP_ENV=production` and `APP_DEBUG=false`, confirmed through the cached configuration
      (`php8.4 artisan about --only=environment`), not only by reading `.env`.
- [ ] `/health` reports `"environment":"production"`.
- [ ] An unknown path returns a JSON error with a `request_id` and **no** trace, file path or
      exception class: `curl -s https://<host>/api/v1/does-not-exist`.
- [ ] `https://<host>/.env` does not serve the file.
- [ ] Plain `http://` does not serve the API; it redirects or is closed.
- [ ] The application's listener is not reachable from outside except through the proxy
      (§2). Try it from another network.
- [ ] `RIDEMATE_TRUSTED_PROXIES` is unset, or lists only the proxy, and contains no range
      that covers public addresses.
- [ ] `CACHE_STORE=database`.
- [ ] `RIDEMATE_SMS_DRIVER=operator_relay` **and** `RIDEMATE_SMS_OPERATOR_RELAY_ACKNOWLEDGED=true`.
      A sign-in request fails with a server error at the first send if the acknowledgement is
      missing. Request a passcode for an invited number and confirm it appears in §6's listing.
- [ ] `RIDEMATE_EMAIL_DRIVER` is unset unless email delivery was proven separately.
- [ ] `storage/app/operator-relay/` is `0700` and owned by the web-server user.
- [ ] The database role cannot reach any other project's database.
- [ ] `/ready` is `200`.

## A configuration mistake

A malformed `RIDEMATE_TRUSTED_PROXIES` or rate-limit value stops the application at boot, and
that is intended. With a cached configuration it is caught earlier. `config:cache` boots the
application to build the cache, so it fails on the bad value and leaves the previous, working
cache in place. The running service keeps its old settings until `.env` is fixed and
`config:cache` succeeds. Without a cached configuration, every request fails until the value is
fixed. Re-check §7 after either.

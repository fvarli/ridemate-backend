# Pilot deployment runbook

> **Status:** prepared, not yet deployed. No production deployment has taken place; the first
> one is a separate, explicitly authorised owner action.

How to put this service behind HTTPS for the invite-only internal pilot: roughly 5–20 trusted
testers, not a public release. The pilot runs on a dedicated Linux host with nginx terminating TLS, PHP 8.4 FPM,
and PostgreSQL 16 with PostGIS 3. The shared development host can run private,
synthetic-data staging as described in §1.2.

> **Public repository.** This documents the procedure, not the host. Machine addresses, SSH
> details, credentials and backup locations are deliberately absent. Host-specific values
> appear as `<placeholder>` and are read from the server, never from Git.

Every step has a check. Do not skip a check because the step before it printed nothing: several
of the failure modes below look like success.

## 0. What this pilot is and is not

* **Sign-in is operator-relayed.** No SMS is sent. `RIDEMATE_SMS_DRIVER=operator_relay` writes
  each passcode to a private directory, and an operator relays it to the invited tester. The
  operator is the gate for who gets in; there is no allowlist in code. See §7. A number's first
  verified sign-in creates its account, so the pilot needs no separate registration step; the
  app does not use the `/registrations` endpoints.
* **A production SMS adapter does not exist.** That is still a production-readiness requirement
  and this runbook does not change it.
* **`rule_no_pets` stays enabled for the pilot.** It is existing behaviour, kept by owner
  decision: a driver may mark a route "no pets", the API stores and returns the choice, and
  nothing enforces eligibility from it. The policy-review marker in `docs/architecture.md`
  remains open as a **future** legal, accessibility and product review item. It does not block
  this deployment, and nothing here asserts a legal conclusion about it.
* **Suspension semantics are final** (see `docs/architecture.md`, *Account status*):
  * Suspending an account atomically marks it `suspended` **and** revokes its live sessions, in
    one transaction. A sign-in racing the suspension is serialised by the same account-row
    lock, so it can never open a session the revocation missed.
  * A suspended driver's published routes are **excluded from passenger discovery**, and a new
    seat request against one is refused with the same non-disclosing `404` as a route that
    does not exist. The routes stay `published` in the database, and
    `ridemate:account:restore` makes them discoverable again with no further step.
  * Suspension does **not** cancel or decline pending requests, cancel accepted requests or
    journeys, or change an in-progress trip or any trip state. A pending request stays pending
    and its passenger may still withdraw it.
  * Operator tooling for a suspended member's pending, accepted and in-progress objects is a
    **separate future slice**. It is not part of this deployment.

## 1. Deployment target

| | |
| --- | --- |
| API hostname | `https://api.ridemate.ferzendervarli.com` |
| Host | dedicated RideMate VPS, Ubuntu 24.04 LTS, at least 2 GB RAM, 25 GB SSD recommended, public IPv4 and inbound SSH/HTTP/HTTPS |
| Stack | nginx (TLS) → PHP 8.4 FPM over a local socket → Laravel → PostgreSQL 16 + PostGIS |
| Containers | none. RideMate does not use Docker in development or in production |
| DNS | Cloudflare-managed zone, managed **manually by the owner** in Cloudflare. No tooling, script or API token creates or changes its records |

On the dedicated host, run `nginx -t` and validate the PHP 8.4 FPM configuration
before reloading either service. Invoke PHP 8.4 explicitly and leave the system
alternative alone.

1. Bring up the dedicated host and its PostgreSQL/PostGIS and PHP 8.4 packages.
2. Create the PostgreSQL database, role and PostGIS extension (§5).
3. Prepare the deployment directory, environment file and storage permissions (§1.1, §4).
4. Install the dedicated PHP-FPM pool. Verify socket access is restricted to nginx
   and administrators, with no unrelated application running as nginx's worker UID.
5. Validate the RideMate HTTP vhost at the new address using the production host header.
6. Ask the owner to point the DNS-only `api.ridemate` A record to the dedicated address.
   Check a public resolver, issue the certificate, then verify HTTP redirects and HTTPS.

### Database and account foundation

Review the package transaction first, then run the foundation script from a
trusted copy of the reviewed revision in a root-owned directory:

```bash
sudo apt-get -s install --no-install-recommends postgresql-16-postgis-3
sudo env NEEDRESTART_SUSPEND=1 apt-get install --no-install-recommends postgresql-16-postgis-3
sudo bash ./ops/bootstrap-root.sh
```

Confirm the package transaction avoids shared-service upgrades or restarts and
fits the available disk. The environment flag suspends the automatic
needrestart hook for this transaction. The script creates the restricted accounts, app
directory, PostgreSQL role and database, and exact backup sudo rule. It
validates RideMate peer access and cross-database denial and lists the initial
backup archive. Before inviting users, perform the disposable restore check
in §9.3. Set `DB_HOST=/var/run/postgresql`, `DB_PORT=5432`,
`DB_DATABASE=ridemate` and `DB_USERNAME=ridemate`. Leave `DB_PASSWORD` and
`DB_URL` unset. Run PHP database and Artisan deployment operations as the
`ridemate` OS account so PostgreSQL can authenticate by peer identity.

Review the FastCGI socket boundary before web activation. If nginx and any
unrelated runtime share the same worker identity or socket access group,
granting socket access to nginx also grants access to that runtime. Verify
the denial from each sibling runtime identity before exposing RideMate. The
foundation script leaves FastCGI, nginx, TLS and SSH key provisioning for
that checkpoint.

### 1.1 Host layout to confirm at bootstrap

Confirm these targets before the first production deployment. Record server-specific values
in the operator inventory:

| Item | Target |
| --- | --- |
| Deployment directory | `<api-root>` = `/var/www/ridemate-backend` (owner decision, following the sibling convention `/var/www/<project>`), a Git checkout owned by the deployment account |
| PHP-FPM | A **dedicated pool** for RideMate: its own OS user and its own socket under the host's PHP 8.4 FPM service. Not the shared `www-data` pool (see below) |
| PostgreSQL | Server version 16.x. The `postgresql-16-postgis-3` package must be installed. It may not be, because no sibling uses PostGIS |
| nginx | A RideMate-only server block. Its document root is `<api-root>/public` and PHP goes to RideMate's pool socket |

**Why a dedicated FPM pool.** The operator relay writes live passcodes to disk, readable only by
the PHP runtime's OS user (§7). If RideMate ran as the same user as the other applications on
the host, any one of them could read RideMate's passcodes. A dedicated pool user keeps the relay
directory, `.env` and `storage/` private to RideMate.

### 1.2 Private shared-host staging

Use only synthetic phone numbers, accounts, routes and other test data. The shared
host's nginx and sibling PHP runtimes use the same OS identity. Keep the staging
listener on loopback and reach it through an authenticated SSH tunnel. Other
processes on that host can reach loopback. The tunnel is for controlled development
and device testing. Production uses the dedicated host above.

**Owner foundation.** Confirm available disk and memory, review the PostGIS package
simulation in §1, then install the package and run this from a root-owned copy of the
reviewed SHA:

```bash
sudo bash ./ops/bootstrap-root.sh staging
```

This creates OS and PostgreSQL identity `ridemate_stage`, checkout owner
`ridemate_stage-deploy`, a UTF-8 database `ridemate_stage`, and the
`/var/www/ridemate-staging` checkout directory. Its backup helper writes to
`/var/backups/ridemate_stage`. There are no changes to nginx, PHP-FPM, public DNS or
firewall policy. The PostgreSQL HBA change is restricted to the staging database and role.

**First manual deploy.** Run these from an owner shell on the host. Select a
CI-green full SHA from the canonical public backend repository. Before a repeat
deployment stop the existing foreground staging process, and require a clean
checkout (including untracked files other than ignored application files).

```bash
set -e
case "$SHA" in (*[!0-9a-f]*|'') exit 1;; esac
test "${#SHA}" -eq 40
cd /var/www/ridemate-staging
umask 027
as_deploy() { sudo -u ridemate_stage-deploy -- "$@"; }
as_stage() { sudo -u ridemate_stage -- "$@"; }
# First checkout only. Set ORIGIN to the canonical HTTPS Git URL.
test -d .git || as_deploy git clone --no-checkout "$ORIGIN" .
test "$(as_deploy git remote get-url origin)" = "$ORIGIN"
# With a first --no-checkout clone the index is empty until checkout.
first_checkout=1
if test -e .git/index; then
    test -z "$(as_deploy git status --porcelain)"
    first_checkout=0
fi
as_deploy git fetch origin main
as_deploy git merge-base --is-ancestor "$SHA" refs/remotes/origin/main
as_deploy git checkout --detach "$SHA"
as_deploy /usr/bin/php8.4 /usr/local/bin/composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader --no-scripts
if test "$first_checkout" -eq 1; then
    # Give Git read access to its tracked placeholder files. Do this before
    # the runtime creates any caches, logs or relay data.
    sudo chown -R ridemate_stage:ridemate_stage-deploy storage bootstrap/cache
    sudo chmod -R u+rwX,g+rX,o-rwx storage bootstrap/cache
fi
```

For the first deploy, create the private environment file with
`sudo install -o ridemate_stage -g ridemate_stage -m 0600 .env.example .env`,
then edit it in place. Generate the key with the Artisan
command below only on initial setup. For later deployments edit only `APP_RELEASE`
to match the new SHA. Leave `DB_PASSWORD`, `DB_URL`, `RIDEMATE_TRUSTED_PROXIES` and
`RIDEMATE_EMAIL_DRIVER` unset. Keep the existing default locality and per-number
OTP limits.

```dotenv
APP_ENV=staging
APP_DEBUG=false
APP_URL=http://127.0.0.1:18083
APP_RELEASE=<full-deployed-sha>
DB_CONNECTION=pgsql
DB_HOST=/var/run/postgresql
DB_PORT=5432
DB_DATABASE=ridemate_stage
DB_USERNAME=ridemate_stage
CACHE_STORE=database
QUEUE_CONNECTION=sync
LOG_CHANNEL=json
LOG_LEVEL=info
RIDEMATE_SMS_DRIVER=operator_relay
RIDEMATE_SMS_OPERATOR_RELAY_ACKNOWLEDGED=true
RIDEMATE_LIMIT_OTP_REQUEST=50
RIDEMATE_LIMIT_OTP_VERIFY=50
RIDEMATE_LIMIT_REFRESH=100
```

```bash
as_stage /usr/bin/php8.4 artisan optimize:clear --except=cache
as_stage /usr/bin/php8.4 artisan package:discover
# First deploy only, with a fresh .env and empty APP_KEY:
as_stage /usr/bin/php8.4 artisan key:generate --force
as_deploy sudo -n /usr/local/sbin/ridemate_stage-backup
as_stage /usr/bin/php8.4 artisan migrate --force --no-interaction
as_stage /usr/bin/php8.4 artisan db:seed --class=PilotPlaceSeeder --force --no-interaction
as_stage /usr/bin/php8.4 artisan config:cache
as_stage /usr/bin/php8.4 artisan route:cache
as_stage /usr/bin/php8.4 artisan migrate:status --no-interaction
as_stage /usr/bin/php8.4 artisan serve --host=127.0.0.1 --port=18083 --tries=1 --no-reload
```

Run the staging process in the foreground as needed and stop it when the test ends.
Keep relay output in the operator's private terminal. The Laravel development server
and its loopback listener are for staging only.

On the developer workstation, use the existing authorized SSH identity with verified
host keys. Leave the tunnel on loopback:

```bash
ssh -N -o ExitOnForwardFailure=yes -L 127.0.0.1:18083:127.0.0.1:18083 <authorized-staging-ssh-host>
curl -fsS http://127.0.0.1:18083/health
curl -fsS http://127.0.0.1:18083/ready
```

Then run the synthetic journey over the tunnel. It takes about a minute, stops on the
wrong environment or release, exits non-zero on any failure and prints no passcode or
token. `--artisan` is whatever runs Artisan on the staging host as `ridemate_stage`:

```bash
python3 tool/staging-smoke.py --release <full-sha> --artisan '<staging artisan command prefix>'
```

It covers the checks in the next paragraph up to and including suspension. The archive
and restore checks stay manual.

Confirm `staging`, the exact SHA and both dependency checks. Confirm invalid input
has an error code and request ID, and an unauthenticated `/api/v1/me` returns 401.
Use synthetic driver, passenger and unrelated-account identities for sign-in,
refresh, logout, publish, discovery, request, accept, trip start/complete and review.
Confirm the unrelated account cannot mutate the request. Suspend and restore the
driver from the private operator shell and verify session revocation and discovery.
Verify the OTP cooldown, archive readability and a restore into a distinct disposable
UTF-8 database as in §9.3. Treat the SSH staging tunnel as a single source IP for
rate limiting and run any threshold tests away from concurrent testers.

## 2. HTTPS termination and trusted proxies

nginx on the host terminates TLS for the API hostname, with the same Let's Encrypt mechanism the
sibling APIs use. Port 80 redirects to HTTPS. The API is never served over plain HTTP.

The client address matters because it is the key for every per-address rate limit.

### The configuration for this host

With the API record **DNS-only**, the request path is

```
client ──HTTPS──▶ nginx (origin, TLS) ──FastCGI, local socket──▶ PHP-FPM ──▶ Laravel
```

nginx hands requests straight to PHP-FPM, so PHP sees the real client as `REMOTE_ADDR`. No proxy
forwards anything, so there is nothing to trust:

```
# RIDEMATE_TRUSTED_PROXIES   — leave UNSET
```

This value is **derived from the topology, not assumed**. With it unset, a client-supplied
`X-Forwarded-For` is ignored entirely, so no client can choose its own rate-limit bucket.

### If the record is ever switched to proxied

That is a different topology, and it needs a deliberate decision, not a flag flip. Through
Cloudflare's edge, every request reaches nginx from a Cloudflare address. With the setting still
unset, every tester would share a handful of edge addresses and therefore the rate-limit budgets
in §3. Before proxying:

* either set `RIDEMATE_TRUSTED_PROXIES` to Cloudflare's **published** IPv4 and IPv6 ranges,
  copied from Cloudflare at that time and never a wildcard. Cloudflare appends the client to
  `X-Forwarded-For` and sets `X-Forwarded-Proto`, which are the only two headers believed;
* or have nginx restore the client address from Cloudflare ranges only (`set_real_ip_from` +
  `real_ip_header CF-Connecting-IP`) and keep the setting unset.

Then repeat the client-address check in §8.

### What the application enforces regardless

Only `X-Forwarded-For` and `X-Forwarded-Proto` are believed. `X-Forwarded-Host`, `-Port` and
`-Prefix` are ignored even from a trusted proxy.

These values are refused at boot, so every artisan command and every request fails until the value is fixed:
`*`, `**`, `REMOTE_ADDR`, `PRIVATE_SUBNETS`, any `/0` range, a host name, an empty entry and
anything else that is not an IP address or a CIDR range. "Trust whoever connects" is safe only
if the network guarantees the proxy is the only peer. That is a property of the host, and it
stops being true the day someone opens a port.

**Restrict direct socket access to the nginx worker identity.** Check the socket owner, group
and mode, and verify that unrelated runtime identities are denied. A shared worker UID cannot
provide this boundary.

## 3. Rate limits for the pilot

The budgets are per **address** per hour. Testers on one office Wi-Fi, or behind one carrier
NAT, share an address and therefore share every budget. The defaults are unchanged in code; the
pilot raises them through the environment.

**The protections that matter for a member are not per address, and stay as they are.** These
are: one live passcode per number, a 60-second resend cooldown, five verification attempts per
passcode, and five passcodes per number per hour. All of them are counted in the database and
none can be changed from the environment. Raising the address budgets does not weaken them.

### Owner-chosen pilot values

The values are an owner decision. The reasoning checks them against the worst realistic case:
the **whole pilot (up to 20 testers) on one network in the same hour**, as at a kickoff
session, where several of them sign out and back in during the smoke test.

| Key | Default | Pilot | Reasoning |
|---|---|---|---|
| `RIDEMATE_LIMIT_OTP_REQUEST` | 20 | **50** | About 2.5 passcode requests per tester per hour: a first sign-in and one resend for all 20 (40), plus about 10 sign-ins after sign-out. The default would stop a 20-person kickoff after about 7 people. |
| `RIDEMATE_LIMIT_OTP_VERIFY` | 10 | **50** | The default is the tightest limit. Ten co-located testers signing in once exhaust it, and the eleventh is locked out for an hour. 50 covers one sign-in plus one mistyped attempt each (40), with margin. Guessing is still bounded per number: 5 attempts per passcode, 5 passcodes per hour. |
| `RIDEMATE_LIMIT_REFRESH` | 30 | **100** | An active app refreshes at most once per 15-minute access lifetime, so up to 4 per device per hour: 4 × 20 = 80, plus 20 of headroom for app restarts and network retries. |
| `RIDEMATE_LIMIT_REGISTRATION_*` | 10–20 | **defaults** | The pilot app does not call `/registrations`. Leave them alone. |

The sibling APIs on this host use per-minute login budgets of the same or larger order (for
example 5 per minute per address, about 300 per hour), so these pilot values are conservative by
comparison.

Values below 1, and values that are not numbers, refuse to boot. Revisit the numbers if the
invite list grows beyond about 20, or if testers report `429` responses in a shared-network
session. The refresh headroom is the thinnest of the three, so a `429` on refresh is the first
one to expect.

## 4. Environment

Start from `.env.example`. `.env` is never committed. It is readable only by the deployment
account and RideMate's FPM pool user, and it is not under `public/`.

| Key | Pilot value | Why |
|---|---|---|
| `APP_ENV` | `production` | Several guards refuse to run anywhere else, or refuse only here. |
| `APP_DEBUG` | `false` | **Required.** `true` renders exception traces, paths and configuration to any caller. |
| `APP_KEY` | Generated once into the private host `.env` with `/usr/bin/php8.4 artisan key:generate --force` as the runtime user | Use a dedicated production key. It also keys the passcode hashes. |
| `APP_URL` | `https://api.ridemate.ferzendervarli.com` | |
| `APP_RELEASE` | the commit SHA being deployed | Reported by `/health` and every log line. |
| `LOG_CHANNEL` / `LOG_LEVEL` | `json` / `info` | One structured line per request; no bodies or headers are ever logged. |
| `DB_*` | RideMate's own database and role (§5) | Never a database another project uses. |
| `CACHE_STORE` | `database` | **Required.** The rate limiter needs an atomic increment; the file store loses hits under concurrency. |
| `QUEUE_CONNECTION` | `sync` | Nothing is queued. No worker unit exists or is needed. |
| `RIDEMATE_SMS_DRIVER` | `operator_relay` | Pilot sign-in. The default, `null`, refuses every send. |
| `RIDEMATE_SMS_OPERATOR_RELAY_ACKNOWLEDGED` | `true`, exactly | **Required with `operator_relay`.** Outside `local`/`testing` the driver refuses to resolve without it. |
| `RIDEMATE_EMAIL_DRIVER` | leave unset (`null`) | The pilot app has no email path. See *Email delivery* in `docs/architecture.md`. |
| `RIDEMATE_TRUSTED_PROXIES` | **unset** | §2. |
| `RIDEMATE_LIMIT_OTP_REQUEST` / `_OTP_VERIFY` / `_REFRESH` | `50` / `50` / `100` | §3. |
| `RIDEMATE_PILOT_TIMEZONE` / `RIDEMATE_PHONE_REGION` | defaults (`Europe/Istanbul` / `TR`) | Set only to state them explicitly. |

Leave `RIDEMATE_ACCESS_TTL`, `RIDEMATE_REFRESH_TTL`, `RIDEMATE_SESSION_TTL` and
`RIDEMATE_TOKEN_RETENTION` at their defaults. Token retention bounds refresh-reuse detection,
which is a security property, not housekeeping.

After any change to `.env`, rebuild the configuration cache. With a cached configuration,
`.env` is not read at all:

```bash
/usr/bin/php8.4 artisan config:cache
```

## 5. Database

RideMate gets **its own database and its own role** on the host's PostgreSQL. It never shares a
database or a role with another project.

The application role is least-privilege, restricted to the RideMate database:

```
LOGIN · NOSUPERUSER · NOCREATEDB · NOCREATEROLE · NOINHERIT · NOREPLICATION
```

Revoke `PUBLIC CONNECT` on the RideMate database, grant the RideMate role what it needs
explicitly, and confirm the role cannot connect to any other project's database.

**PostGIS needs a superuser exactly once.** The first migration runs
`CREATE EXTENSION IF NOT EXISTS postgis`, which a non-superuser role cannot execute. At bootstrap,
with the PostGIS package installed, an administrator creates it in the RideMate database:

```bash
sudo -u postgres psql -d <ridemate-db> -c 'CREATE EXTENSION IF NOT EXISTS postgis;'
```

From then on that migration is a no-op. The application role never needs superuser.

Migrate, then install the pilot place catalogue:

```bash
/usr/bin/php8.4 artisan migrate --force --no-interaction
/usr/bin/php8.4 artisan db:seed --class=PilotPlaceSeeder --force
```

`--force` is the non-interactive confirmation that `APP_ENV=production` demands. The place
catalogue is reference data, not sample content: without it no journey can be published. The
seed can be re-run safely. It inserts missing places, does nothing for identical ones, and
**throws** if a place under a known slug has different data. That error means someone edited
the catalogue, and a published route would silently move. Do not "fix" it by deleting rows.

Nothing else is seeded. There are no demo accounts and no example routes. Never run
`db:seed` without `--class`, and never run `migrate:fresh` against this database.

**Take a verified backup (§9) before every migration after the first.**

## 6. Deploy the code

```bash
cd <api-root>
git fetch origin
git checkout --force <full 40-character SHA>      # an exact reviewed revision, never a branch
/usr/bin/php8.4 /usr/local/bin/composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
# backup (§9), then:
/usr/bin/php8.4 artisan migrate --force --no-interaction
/usr/bin/php8.4 artisan config:cache
/usr/bin/php8.4 artisan route:cache
sudo systemctl reload php8.4-fpm
```

The web server's document root is `public/`, and nothing above it is served. `storage/` and
`bootstrap/cache/` are writable by RideMate's FPM pool user and by nobody else who does not
need them.

### Application rollback is not database restore

These are two different operations. They are never coupled, and neither is automatic.

* **Application rollback**: check out the previous SHA, rebuild the caches and reload FPM. This
  is safe only when no migration ran, or when the migrations that ran are compatible with the
  older code.
* **Database restore**: replace data from a backup. It loses everything written since the
  backup, so it is a planned, explicitly authorised operator decision (§9.4), never a reflex.

**A failed migration never triggers a restore automatically.** If a migration fails, stop. The
schema may be partly changed. A person chooses between a forward fix and a planned restore.
Never run `migrate:rollback` in production: `down()` methods are destructive, and the PostGIS
migration's `down()` is deliberately empty.

### Planned automation

Prove the exact-SHA sequence in staging and run the first pilot release manually. After the
production backup, migration, activation, health and readiness checks pass, wire that same
procedure to a dispatch-only workflow:

* manual `workflow_dispatch` taking a full commit SHA;
* a secret-free validation job checking that the SHA is on `main` and CI-green;
* a `production` GitHub Environment with required reviewers;
* concurrency that never cancels a run;
* actions pinned by commit SHA, and job timeouts;
* `known_hosts` provisioned out-of-band;
* an unprivileged deployment account with an exact-command sudoers contract;
* a root-owned, argument-free pre-migration backup helper;
* validate the expected environment and exact SHA in `/health`, then require a healthy `/ready`;
* report the latest successful step and stop on failure. Any rollback is an operator decision.

It should not adopt a pipeline that deploys automatically on every green push, cancels runs in
flight, or deploys a branch head instead of an exact SHA.

## 7. Operator relay

RideMate's PHP runtime writes relay entries under `storage/app/operator-relay/` as **its pool's
OS user**, in a `0700` directory with `0600` files. The operator therefore reads them as that
same user:

```bash
sudo -u <ridemate-pool-user> /usr/bin/php8.4 artisan ridemate:otp:relay
```

Run it as a different user and the command cannot read the directory. **It then prints "No
unexpired relay passcodes." rather than an error**, which looks like "nobody has asked yet".
If a tester says a code was requested and the listing is empty, check the user first.

Entries expire with the passcode (five minutes). Never widen the directory's permissions to make
it readable by the deployment account; the sender resets it to `0700` on its next write
regardless. The command is read-only, touches no database and logs nothing. Passcodes are never
written to the application log. Relay a code only to a number that was actually invited.

The account commands an operator needs during the pilot already exist. They run as the same
pool user:

```bash
sudo -u <ridemate-pool-user> /usr/bin/php8.4 artisan ridemate:account:suspend <phone>
sudo -u <ridemate-pool-user> /usr/bin/php8.4 artisan ridemate:account:restore <phone>
sudo -u <ridemate-pool-user> /usr/bin/php8.4 artisan ridemate:session:revoke <session-id>
```

## 8. Verify

```bash
curl -fsS https://api.ridemate.ferzendervarli.com/health   # {"status":"ok","environment":"production","release":"<sha>",...}
curl -fsS https://api.ridemate.ferzendervarli.com/ready    # {"status":"ready","checks":{"database":"ok","postgis":"ok"}}
```

`/ready` answers `503` with `not_ready` if either dependency fails, and never says why. The
reason is in the log line the request wrote. `/health` never touches the database, so it can
be up while `/ready` is down. Probe `/ready` to decide whether to send traffic.

**Client address.** The application log does not record addresses. To confirm the topology in
§2, compare nginx's access-log `$remote_addr` for a test request with the public address of the
network it came from: they must match, and must not be a Cloudflare address. Then confirm two
testers on **different** networks (for example Wi-Fi and mobile data) do not share a rate-limit
budget.

## 9. Backup and disposable-restore verification

Backups contain personal data (phone numbers, names, journeys). They are secret-bearing
artifacts: written to a root-restricted directory outside every Git checkout and outside
`<api-root>`, never copied off the host casually, never pasted into a diagnostic.

### 9.1 Take a backup

`pg_dump` runs as the `postgres` OS user, which cannot traverse a root-only directory. Let it
write to stdout and let root place the file:

```bash
BACKUP="<backup-dir>/ridemate-pre-migration-$(date -u +%Y%m%dT%H%M%SZ)-<short-sha>.dump"
sudo -u postgres pg_dump --format=custom <ridemate-db> | sudo tee "$BACKUP" >/dev/null
sudo chmod 600 "$BACKUP"
```

The name identifies the backup: database, purpose, UTC time, and the revision that was running
when it was taken. `--format=custom` can be listed and restored selectively without being
executed.

### 9.2 Prove the backup is readable

A backup that has not been listed is not a backup.

```bash
sudo test -s "$BACKUP"                                   # non-empty
sudo pg_restore --list "$BACKUP" >/dev/null && echo readable
sudo pg_restore --list "$BACKUP" | grep -E 'TABLE DATA public (accounts|routes|migrations)'
```

If any check fails, **do not migrate**. Fix the backup first.

### 9.3 Restore into a disposable database

This proves the archive restores into a working schema. It **never** touches the live database:
the target is a new database with a name that cannot be mistaken for it. Never use
`--clean` or `--create`, and never point `--dbname` at the live database.

```bash
CHECK_DB=ridemate_restore_check

sudo -u postgres createdb "$CHECK_DB"
sudo -u postgres psql -d "$CHECK_DB" -c 'CREATE EXTENSION IF NOT EXISTS postgis;'
sudo cat "$BACKUP" | sudo -u postgres pg_restore --dbname="$CHECK_DB" --no-owner --no-acl --exit-on-error
```

`pg_restore` may print a notice that `postgis` already exists; `--exit-on-error` stops on
anything real. Then compare the restored copy with the live database:

```bash
for DB in <ridemate-db> "$CHECK_DB"; do
  sudo -u postgres psql -d "$DB" -Atc "select '$DB',
    (select count(*) from migrations), (select max(batch) from migrations),
    (select count(*) from accounts), (select count(*) from routes),
    (select count(*) from places), PostGIS_Version()"
done
```

The migration count and batch must match. The data counts must match for a backup taken just
now, and may trail the live database only by writes made since the backup. PostGIS must answer.

### 9.4 Clean up

```bash
sudo -u postgres dropdb "$CHECK_DB"      # the disposable copy ONLY — re-read the name first
```

Keep the backup file itself according to the retention the operator sets for `<backup-dir>`.

### 9.5 Restoring the live database

This is not part of any deployment step and is never automatic. It is a planned operator
decision, made only when a forward fix is impossible. It discards every write since the backup,
including testers' sessions, routes and requests. Before doing it: take a fresh backup of the
current state, verify the chosen archive per §9.2–9.3, stop accepting traffic, and get explicit
owner approval. Afterwards, rebuild caches and re-run §8 and a full sign-in.

## 10. Pilot participation prerequisites

* **Privacy / KVKK notice.** Every tester must receive and acknowledge the approved pilot
  privacy/KVKK information notice **before** their number is invited or any passcode is relayed
  to them. The notice text is owner/legal content and does not live in this repository. The
  application has no in-app consent flow for the pilot. Nothing in this runbook is a statement
  of legal compliance.
* **Invitation.** The operator keeps the list of invited numbers. A passcode is relayed only to
  a number on that list whose holder has acknowledged the notice.

## 11. Security checks before exposing the API

Tick every one before an invite goes out.

- [ ] `APP_ENV=production` and `APP_DEBUG=false`, confirmed through the cached configuration
      (`/usr/bin/php8.4 artisan about --only=environment`), not only by reading `.env`.
- [ ] `/health` reports `"environment":"production"` and the deployed `release`.
- [ ] An unknown path returns a JSON error with a `request_id` and **no** trace, file path or
      exception class: `curl -s https://api.ridemate.ferzendervarli.com/api/v1/does-not-exist`.
- [ ] `https://api.ridemate.ferzendervarli.com/.env` does not serve the file.
- [ ] Plain `http://` does not serve the API; it redirects to HTTPS.
- [ ] The API DNS record is DNS-only and `RIDEMATE_TRUSTED_PROXIES` is unset (§2), or a
      deliberate proxied configuration was chosen and verified.
- [ ] The client-address check in §8 passed.
- [ ] `CACHE_STORE=database`, and the §3 rate-limit values are set.
- [ ] `RIDEMATE_SMS_DRIVER=operator_relay` **and** `RIDEMATE_SMS_OPERATOR_RELAY_ACKNOWLEDGED=true`.
      A sign-in request fails with a server error at the first send if the acknowledgement is
      missing. Request a passcode for an invited number and confirm it appears in §7's listing.
- [ ] `RIDEMATE_EMAIL_DRIVER` is unset.
- [ ] `storage/app/operator-relay/` is `0700` and owned by RideMate's pool user, and that user
      is not shared with another application.
- [ ] The RideMate database role cannot reach any other project's database.
- [ ] A backup was taken, listed and restored into a disposable database (§9).
- [ ] `/ready` is `200`.
- [ ] The privacy/KVKK notice prerequisite (§10) is in place.
- [ ] No commit on the public remote carries AI attribution trailers (release boundary).

## A configuration mistake

A malformed `RIDEMATE_TRUSTED_PROXIES` or rate-limit value stops the application at boot, and
that is intended. With a cached configuration it is caught earlier. `config:cache` boots the
application to build the cache, so it fails on the bad value and leaves the previous, working
cache in place. The running service keeps its old settings until `.env` is fixed and
`config:cache` succeeds. Without a cached configuration, every request fails until the value is
fixed. Re-check §8 after either.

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

The order below is the whole path. Each step ends in a check, and a failed check stops the
sequence. The scripts in `ops/` were rehearsed end to end on a clean Ubuntu 24.04 userland on
2026-12-22, including rollback, TLS installation with a throwaway certificate, relayed sign-in
and a disposable restore. A container is not a VPS: systemd, the provider network and a public
certificate are first proven on the real host.

1. **SSH identity.** In the provider's web console, not over SSH, read the host key:
   `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`. Connect only if the fingerprint SSH shows
   is identical. Then confirm key-only login: `sudo sshd -T | grep -E '^(passwordauthentication|permitrootlogin)'`.
2. **Inventory (read-only).** `cat /etc/os-release; nproc; free -m; df -h /; ss -tlnp`. Expect
   Ubuntu 24.04, at least 2 GB RAM and only SSH listening publicly.
3. **Packages** (below), simulated first.
4. **Reviewed scripts**, as a root-owned copy at an exact, CI-green SHA.
5. `sudo bash ops/preflight.sh host`: everything must pass.
6. `sudo bash ops/bootstrap-root.sh`: identities, database, PostGIS, backup helper.
7. `sudo bash ops/bootstrap-web.sh`: FPM pool and HTTP vhost.
8. `sudo bash ops/deploy.sh <application SHA>` (§6).
9. **Checkpoint: the HTTP vhost answers at the new address, before any DNS change.** From
   another machine:
   `curl -sS --resolve api.ridemate.ferzendervarli.com:80:<new address> http://api.ridemate.ferzendervarli.com/health`
   must report `production` and the exact SHA.
10. **DNS (owner).** Point the DNS-only `api.ridemate` A record to the new address. Remove any
    AAAA record that names another host. Wait until `dig +short api.ridemate.ferzendervarli.com @1.1.1.1`
    prints only the new address.
11. **TLS.** `sudo certbot --nginx --redirect -d api.ridemate.ferzendervarli.com`, then
    `sudo certbot renew --dry-run`.
12. `sudo bash ops/preflight.sh deployed`: must end with `0 check(s) outstanding.`
13. The disposable restore (§9.3), one relayed sign-in with the operator's own invited number
    (§7), then the security checklist (§11).

Certbot edits the installed vhost, so `bootstrap-web.sh` refuses to overwrite it afterwards.
Later vhost changes are reviewed by hand.

### Packages

Ubuntu 24.04 ships PHP 8.3 and `composer.lock` needs PHP 8.4, so PHP comes from the
`ppa:ondrej/php` archive. Everything else is stock Ubuntu.

```bash
sudo apt-get update
sudo apt-get install --no-install-recommends software-properties-common ca-certificates curl
sudo add-apt-repository ppa:ondrej/php
packages='nginx postgresql-16 postgresql-16-postgis-3
  php8.4-fpm php8.4-cli php8.4-pgsql php8.4-mbstring php8.4-xml php8.4-intl
  php8.4-bcmath php8.4-zip php8.4-curl git unzip sudo certbot python3-certbot-nginx'
sudo apt-get -s install --no-install-recommends $packages   # review: no removals
sudo apt-get install --no-install-recommends $packages

# Composer, verified against the published checksum
cd "$(mktemp -d)"
curl -fsS https://getcomposer.org/installer -o composer-setup.php
echo "$(curl -fsS https://composer.github.io/installer.sig)  composer-setup.php" | sha384sum -c -
sudo /usr/bin/php8.4 composer-setup.php --install-dir=/usr/local/bin --filename=composer

# The reviewed scripts, root-owned
sudo git clone "$ORIGIN" /root/ridemate-ops      # the canonical HTTPS Git URL
sudo git -C /root/ridemate-ops checkout --detach <reviewed ops SHA>
```

Run the `ops/` commands from a root shell in `/root/ridemate-ops`. The ops SHA and the
application SHA may differ: the scripts deploy whichever application SHA they are given.

### What the foundation scripts leave behind

`bootstrap-root.sh` creates the restricted accounts, the app directory, the PostgreSQL role and
database, and one exact sudo rule for the backup helper. It verifies peer access and
cross-database denial, and lists an initial backup. `bootstrap-web.sh` installs
`ops/fpm-pool.conf` and `ops/nginx-site.conf`, disables PHP's stock `www` pool (which runs as
nginx's own user) and removes nginx's default site. It refuses a host that already serves
another site or pool. Both can be re-run.

PostgreSQL authenticates RideMate by OS identity over the local socket, so there is no database
password. Every Artisan command runs as the `ridemate` OS user.

### 1.1 Host layout to confirm at bootstrap

Confirm these targets before the first production deployment. Record server-specific values
in the operator inventory:

| Item | Target |
| --- | --- |
| Deployment directory | `<api-root>` = `/var/www/ridemate-backend` (owner decision, following the sibling convention `/var/www/<project>`), a Git checkout owned by the deployment account |
| PHP-FPM | A **dedicated pool** for RideMate: its own OS user and its own socket under the host's PHP 8.4 FPM service. Not the shared `www-data` pool (see below) |
| PostgreSQL | Server version 16.x. The `postgresql-16-postgis-3` package must be installed |
| nginx | A RideMate-only server block (`ops/nginx-site.conf`). Every path goes to `public/index.php` through RideMate's pool socket, so nginx needs no access to the checkout. Any other `Host` gets `421` |

**Why a dedicated FPM pool.** The operator relay writes live passcodes to disk, readable only by
the PHP runtime's OS user (§7). If RideMate ran as the same user as the other applications on
the host, any one of them could read RideMate's passcodes. A dedicated pool user keeps the relay
directory, `.env` and `storage/` private to RideMate.

### 1.2 Private shared-host staging (optional)

This is a development rehearsal, **not a prerequisite for production**. The dedicated host does
not depend on it.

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

`ops/production.env.example` holds the pilot values below; `ops/deploy.sh` installs it as `.env`
on the first deploy only and generates the key in place. `.env` is never committed. It is
readable only by RideMate's runtime user (not by the deployment account), and it is not under
`public/`.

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
sudo bash ops/deploy.sh <full 40-character SHA>
```

The script stops at the first failure, names the failed step and rolls nothing back. In order:

1. **checkout**: refuses a dirty tree or a SHA that is not on `main`, then checks out that exact
   revision as `ridemate-deploy`;
2. **dependencies**: production Composer install, without package scripts;
3. **environment**: first deploy only, installs `.env` and generates `APP_KEY`; always records
   `APP_RELEASE`;
4. **backup**: the root-owned helper (§9.1);
5. **migrate**, then the idempotent place catalogue (§5);
6. **activate**: configuration and route caches as `ridemate`, FPM reload;
7. **health and readiness**: `/health` must report `production` and the exact SHA, and `/ready`
   must be `200`.

Confirm yourself that CI is green for the SHA; the script does not ask GitHub. There is no
maintenance mode: for a few seconds during a deploy the old worker code can meet the new files,
which is acceptable for a 5–20 person pilot.

### Application rollback is not database restore

These are two different operations. They are never coupled, and neither is automatic.

* **Application rollback**: run `ops/deploy.sh` with the previous SHA, which each deploy prints.
  This is safe only when no migration ran, or when the migrations that ran are compatible with the
  older code.
* **Database restore**: replace data from a backup. It loses everything written since the
  backup, so it is a planned, explicitly authorised operator decision (§9.5), never a reflex.

**A failed migration never triggers a restore automatically.** If a migration fails, stop. The
schema may be partly changed. A person chooses between a forward fix and a planned restore.
Never run `migrate:rollback` in production: `down()` methods are destructive, and the PostGIS
migration's `down()` is deliberately empty.

### Planned automation

Run the first pilot release manually. After the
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
sudo -u ridemate /usr/bin/php8.4 /var/www/ridemate-backend/artisan ridemate:otp:relay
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
sudo -u ridemate /usr/bin/php8.4 /var/www/ridemate-backend/artisan ridemate:account:suspend <phone>
sudo -u ridemate /usr/bin/php8.4 /var/www/ridemate-backend/artisan ridemate:account:restore <phone>
sudo -u ridemate /usr/bin/php8.4 /var/www/ridemate-backend/artisan ridemate:session:revoke <session-id>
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

**Not decided yet (owner):** how long backups are kept, whether one is also taken on a schedule,
and where an off-host copy lives. Today a backup exists only when a deploy or the operator takes
one, and it is lost with the host.

### 9.1 Take a backup

On the production host the root-owned helper does all of this and checks the archive:
`sudo /usr/local/sbin/ridemate-backup`. The newest file in `/var/backups/ridemate` is `$BACKUP`
below. The manual form, for reference:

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

Tick every one before an invite goes out. `sudo bash ops/preflight.sh deployed` checks most of
them without changing anything; the client address, relayed sign-in, restore, notice and commit
items stay manual.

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

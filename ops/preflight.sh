#!/usr/bin/env bash
# Check the production host. Read-only: it changes nothing and prints no secret.
#
#   sudo bash ops/preflight.sh host      # before bootstrap-root.sh
#   sudo bash ops/preflight.sh deployed  # after deploy.sh, before inviting anyone
#
# Exits non-zero when any check fails.
set -uo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C

[[ $EUID -eq 0 && $# -eq 1 && $1 =~ ^(host|deployed)$ ]] || {
    echo 'Run as root: preflight.sh host|deployed' >&2
    exit 64
}

failures=0
# check <name> <command...>: passes when the command succeeds.
check() {
    local name=$1; shift
    if "$@" >/dev/null 2>&1; then echo "PASS  $name"; else echo "FAIL  $name"; failures=$((failures + 1)); fi
}
deny() { ! "$@"; }
is() { [[ $1 == "$2" ]]; }
atleast() { [[ $1 -ge $2 ]]; }
as() { local user=$1; shift; runuser -u "$user" -- "$@"; }
sql() { as postgres psql -X -qAt -d "${2:-postgres}" -c "$1" 2>/dev/null; }

app=/var/www/ridemate-backend
host=api.ridemate.ferzendervarli.com

. /etc/os-release
mem=$(awk '/^MemTotal/ {print int($2 / 1024)}' /proc/meminfo)
free_mem=$(awk '/^MemAvailable/ {print int($2 / 1024)}' /proc/meminfo)
free_disk=$(df --output=avail -m /var | tail -1)
check "Ubuntu 24.04 (found $ID $VERSION_ID)" is "$ID $VERSION_ID" 'ubuntu 24.04'
check "2 GB RAM class (found $mem MiB)" atleast "$mem" 1800
check "512 MiB memory available (found $free_mem MiB)" atleast "$free_mem" 512
check "8 GiB free on /var (found $((free_disk)) MiB)" atleast "$free_disk" 8192

for package in nginx postgresql-16 postgresql-16-postgis-3 php8.4-fpm php8.4-cli git unzip sudo certbot python3-certbot-nginx; do
    check "package $package" dpkg-query -W -f='${db:Status-Status}' "$package"
done
modules=$(/usr/bin/php8.4 -m 2>/dev/null | tr '[:upper:]' '[:lower:]')
for extension in bcmath ctype dom fileinfo filter hash iconv intl json mbstring openssl pcre pdo_pgsql session tokenizer zip; do
    check "PHP 8.4 extension $extension" grep -qx "$extension" <<<"$modules"
done
check 'Composer 2 runs on PHP 8.4' env COMPOSER_ALLOW_SUPERUSER=1 /usr/bin/php8.4 /usr/local/bin/composer --version
check 'PostgreSQL 16 answers' is "$(sql "SELECT current_setting('server_version_num')::int / 10000")" 16
check 'PostGIS is available' is "$(sql "SELECT count(*) FROM pg_available_extensions WHERE name = 'postgis'")" 1
check 'PostgreSQL listens on loopback only' is "$(sql "SELECT current_setting('listen_addresses')")" localhost
check 'nginx configuration' nginx -t
check 'PHP-FPM configuration' php-fpm8.4 -t

if [[ $1 == deployed ]]; then
    socket=/run/php/ridemate.sock
    scheme=http port=80
    [[ ! -e /etc/letsencrypt/live/$host ]] || { scheme=https port=443; }
    get() { curl -sS --max-time 10 --resolve "$host:$port:127.0.0.1" "$@"; }
    code() { get -o /dev/null -w '%{http_code}' "$scheme://$host$1"; }
    sha=$(as ridemate-deploy git -C "$app" rev-parse HEAD 2>/dev/null)

    check 'checkout is deployer-owned, closed to others' is "$(stat -c '%U:%G:%a' "$app")" ridemate-deploy:ridemate:2750
    check '.env is private to the runtime' is "$(stat -c '%U:%a' "$app/.env")" ridemate:600
    check 'deployer cannot read .env' deny as ridemate-deploy cat "$app/.env"
    check 'nginx user cannot read the checkout' deny as www-data ls "$app"
    check 'runtime cannot change the code' deny as ridemate test -w "$app/public/index.php"
    check 'FPM socket is nginx-only' is "$(stat -c '%U:%a' $socket)" www-data:600
    check 'no pool runs as the nginx user' deny grep -rqsE '^user *= *www-data' /etc/php/8.4/fpm/pool.d --include=*.conf
    check 'an unrelated user cannot open the socket' deny as nobody test -w $socket
    check 'only one enabled site' is "$(ls /etc/nginx/sites-enabled)" ridemate

    check 'runtime reaches its database' as ridemate psql -X -w -h /var/run/postgresql -d ridemate -c 'SELECT PostGIS_Version()'
    check 'runtime cannot reach another database' deny as ridemate psql -X -w -h /var/run/postgresql -d postgres -c 'SELECT 1'
    check 'deployer cannot reach the database' deny as ridemate-deploy psql -X -w -h /var/run/postgresql -d ridemate -c 'SELECT 1'
    check 'database role is unprivileged' is "$(sql "SELECT NOT (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls) FROM pg_roles WHERE rolname = 'ridemate'")" t
    check 'backup directory is root-only' is "$(stat -c '%U:%a' /var/backups/ridemate)" root:700
    latest=$(find /var/backups/ridemate -name '*.dump' -printf '%T@ %p\n' | sort -n | tail -1 | cut -d' ' -f2-)
    check 'latest backup is readable' pg_restore --list "$latest"

    health=$(get "$scheme://$host/health")
    check "production release ${sha:0:12} is live" grep -q "\"release\":\"$sha\"" <<<"$health"
    check 'environment is production' grep -q '"environment":"production"' <<<"$health"
    check '/ready is 200' is "$(code /ready)" 200
    check 'debug is off in the cached configuration' as ridemate sh -c "cd $app && /usr/bin/php8.4 artisan about --only=environment --json | grep -q '\"debug_mode\":false'"
    check 'unauthenticated member read is 401' is "$(code /api/v1/me)" 401
    check '.env is not served' is "$(code /.env)" 404
    unknown=$(get "$scheme://$host/api/v1/does-not-exist")
    check 'errors carry a request id' grep -q request_id <<<"$unknown"
    check 'errors carry no trace or path' deny grep -qE 'trace|exception|/var/www' <<<"$unknown"
    check 'an unknown Host is refused on port 80' is "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1/)" 421
    if [[ $scheme == https ]]; then
        check 'plain HTTP redirects to HTTPS' is "$(curl -s -o /dev/null -w '%{http_code}' --resolve "$host:80:127.0.0.1" "http://$host/health")" 301
        check 'certificate is valid for 14 more days' openssl x509 -checkend 1209600 -noout -in "/etc/letsencrypt/live/$host/fullchain.pem"
        check 'certificate renewal is scheduled' systemctl is-enabled certbot.timer
    else
        echo 'TODO  TLS is not issued yet: rerun this after certbot, before any invite.'
        failures=$((failures + 1))
    fi
fi

echo "$failures check(s) outstanding."
[[ $failures -eq 0 ]]

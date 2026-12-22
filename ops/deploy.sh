#!/usr/bin/env bash
# Deploy one exact, CI-green commit of main to the dedicated production host.
#
#   sudo bash ops/deploy.sh <full 40-character SHA>
#
# Stops at the first failure and names the step. It never restores a database
# and never rolls back by itself. To roll the APPLICATION back, deploy the
# previous SHA, and only when the newer migrations suit the older code.
set -Eeuo pipefail # -E: the ERR trap must also fire inside functions
umask 027
export PATH=/usr/sbin:/usr/bin:/sbin:/bin

sha=${1-}
[[ $EUID -eq 0 && $# -eq 1 && $sha =~ ^[0-9a-f]{40}$ ]] || {
    echo 'Run as root: deploy.sh <full 40-character SHA>' >&2
    exit 64
}

here=$(cd "$(dirname "$0")" && pwd) # the reviewed, root-owned copy of ops/
app=/var/www/ridemate-backend
host=api.ridemate.ferzendervarli.com
origin=https://github.com/fvarli/ridemate-backend.git
php=/usr/bin/php8.4

step=start
trap 'echo "FAILED at step: $step. Nothing was rolled back; decide the next action by hand." >&2' ERR
begin() { step=$1; echo "==> $step"; }
as_deploy() { runuser -u ridemate-deploy -- env HOME=/home/ridemate-deploy "$@"; }
as_app() { runuser -u ridemate -- "$@"; }
artisan() { as_app "$php" artisan "$@"; }

exec 9>/run/lock/ridemate-deploy.lock
flock -n 9
cd "$app"

begin 'checkout'
first=0
if [[ ! -d .git ]]; then
    first=1
    as_deploy git clone --quiet --no-checkout "$origin" .
fi
[[ $(as_deploy git remote get-url origin) == "$origin" ]]
if [[ $first -eq 0 ]]; then
    [[ -z $(as_deploy git status --porcelain) ]]
    echo "    previous release: $(as_deploy git rev-parse HEAD)"
fi
as_deploy git fetch --quiet origin main
as_deploy git merge-base --is-ancestor "$sha" refs/remotes/origin/main
as_deploy git checkout --quiet --detach "$sha"

begin 'dependencies'
as_deploy "$php" /usr/local/bin/composer install --no-dev --prefer-dist \
    --no-interaction --no-progress --optimize-autoloader --no-scripts --quiet

begin 'environment'
if [[ ! -e .env ]]; then
    # First deploy: the runtime takes over its writable directories. Git keeps
    # read access to the tracked placeholders.
    chown -R ridemate:ridemate-deploy storage bootstrap/cache
    chmod -R u+rwX,g+rX,o-rwx storage bootstrap/cache
    install -o ridemate -g ridemate -m 0600 "$here/production.env.example" .env
fi
grep -qx 'APP_ENV=production' .env
grep -qx 'APP_DEBUG=false' .env
sed -i "s/^APP_RELEASE=.*/APP_RELEASE=$sha/" .env
[[ $(stat -c '%U:%a' .env) == ridemate:600 ]]
grep -qx "APP_RELEASE=$sha" .env
artisan optimize:clear --except=cache --quiet
artisan package:discover --quiet
grep -q '^APP_KEY=.' .env || artisan key:generate --force --quiet

begin 'backup'
as_deploy sudo -n /usr/local/sbin/ridemate-backup

begin 'migrate'
artisan migrate --force --no-interaction
artisan db:seed --class=PilotPlaceSeeder --force --no-interaction

begin 'activate'
artisan config:cache --quiet
artisan route:cache --quiet
systemctl reload php8.4-fpm

begin 'health and readiness'
scheme=http port=80
[[ ! -e /etc/letsencrypt/live/$host ]] || { scheme=https port=443; }
get() { curl -fsS --max-time 10 --retry 3 --retry-all-errors --resolve "$host:$port:127.0.0.1" "$scheme://$host$1"; }
health=$(get /health)
[[ $health == *'"environment":"production"'* && $health == *"\"release\":\"$sha\""* ]]
[[ $(get /ready) == *'"status":"ready"'* ]]
echo "Deployed $sha, verified over $scheme on this host."

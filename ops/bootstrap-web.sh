#!/usr/bin/env bash
# Install RideMate's FPM pool and HTTP vhost on the DEDICATED production host.
# Run once, after bootstrap-root.sh. Never run it on a host with other sites.
set -euo pipefail
umask 022
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
cd "$(dirname "$0")"

[[ $EUID -eq 0 && $# -eq 0 ]] || { echo 'Run as root, without arguments.' >&2; exit 1; }
id ridemate >/dev/null 2>&1 || { echo 'Run bootstrap-root.sh first.' >&2; exit 1; }

pool=/etc/php/8.4/fpm/pool.d
sites=/etc/nginx/sites-enabled
target=/etc/nginx/sites-available/ridemate

# Another site or pool means this is not the dedicated host.
for path in "$sites"/* "$pool"/*.conf; do
    case $path in
        "$sites/default" | "$sites/ridemate" | "$pool/www.conf" | "$pool/ridemate.conf" | *'*'*) ;;
        *) echo "Unexpected site or pool: $path. Refusing to continue." >&2; exit 1 ;;
    esac
done
# Certbot edits the installed vhost. Never overwrite that work.
if [[ -e $target ]] && ! cmp -s nginx-site.conf "$target"; then
    echo "$target exists and differs. Review it by hand." >&2
    exit 1
fi

install -m 0644 fpm-pool.conf "$pool/ridemate.conf"
# The stock pool runs PHP as nginx's own user, which may open our socket.
[[ ! -e $pool/www.conf ]] || mv -- "$pool/www.conf" "$pool/www.conf.disabled"
install -m 0644 nginx-site.conf "$target"
[[ ! -L $sites/default ]] || rm -- "$sites/default" # only the symlink
ln -sfn "$target" "$sites/ridemate"

php-fpm8.4 -t
nginx -t
systemctl restart php8.4-fpm
systemctl reload nginx
echo 'RideMate FPM pool and HTTP vhost installed.'

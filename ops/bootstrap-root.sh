#!/usr/bin/env bash
# Provision the RideMate accounts, PostgreSQL database and backup contract.
set -euo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
export LC_ALL=C

[[ $EUID -eq 0 && $# -le 1 ]] || { echo 'Run as root: bootstrap-root.sh [staging].' >&2; exit 1; }

case ${1-production} in
    staging)
        app=/var/www/ridemate-staging
        db=ridemate_stage
        ;;
    production)
        app=/var/www/ridemate-backend
        db=ridemate
        ;;
    *)
        echo 'Run as root: bootstrap-root.sh [staging].' >&2
        exit 1
        ;;
esac

runtime=$db # OS identity must match the PostgreSQL peer role.
deployer="$runtime-deploy"
hba=/etc/postgresql/16/main/pg_hba.conf
backup="/usr/local/sbin/$db-backup"
destination="/var/backups/$db"
sudoers="/etc/sudoers.d/$deployer"
socket_dir=/var/run/postgresql

unset PGHOST PGHOSTADDR PGDATABASE PGUSER PGPASSWORD PGPASSFILE PGOPTIONS PGSERVICE PGSERVICEFILE PGPORT

exec 9>/run/lock/ridemate-bootstrap.lock
flock -n 9
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT

pg() {
    runuser -u postgres -- psql -X -qAt -v ON_ERROR_STOP=1 -h "$socket_dir" -p 5432 "$@"
}

[[ $(pg -d postgres -c 'SHOW hba_file') == "$hba" && ! -L $hba ]]
[[ $(pg -d postgres -c 'SHOW server_version_num') -ge 160000 ]]
[[ $(pg -d postgres -c 'SHOW server_version_num') -lt 170000 ]]
[[ $(pg -d postgres -c 'SELECT count(*) FROM pg_hba_file_rules WHERE error IS NOT NULL') == 0 ]]

# Package installation is separate to let the owner review APT's proposed changes.
[[ $(pg -d postgres -c "SELECT count(*) FROM pg_available_extensions WHERE name = 'postgis'") == 1 ]] || {
    echo 'Install postgresql-16-postgis-3, then rerun.' >&2
    exit 1
}

id "$runtime" >/dev/null 2>&1 ||
    useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$runtime"
id "$deployer" >/dev/null 2>&1 ||
    useradd --create-home --user-group --groups "$runtime" --shell /bin/bash "$deployer"
[[ $(getent passwd "$runtime" | cut -d: -f7) == /usr/sbin/nologin ]]
[[ $(id -gn "$runtime") == "$runtime" && $(id -gn "$deployer") == "$deployer" ]]
[[ $(id -nG "$runtime") == "$runtime" && $(id -nG "$deployer") == "$deployer $runtime" ]]
[[ ! -L $app ]]
if [[ -e $app ]]; then
    [[ $(stat -c '%U:%G:%a' "$app") == "$deployer:$runtime:2750" ]]
else
    install -d -m 2750 -o "$deployer" -g "$runtime" "$app"
fi

# PG16 uses the first matching HBA rule. Keep the RideMate rules ahead of
# generic peer and TCP rules without changing how sibling roles reach sibling DBs.
# Retain the original production marker so existing installs can rerun.
marker='RIDEMATE MANAGED RULES'
[[ $db != ridemate_stage ]] || marker='RIDEMATE STAGING MANAGED RULES'
cat > "$work/hba-block" <<HBA
# BEGIN $marker
local $db postgres peer
local $db $db peer
local all $db reject
local $db all reject
host all $db 0.0.0.0/0 reject
host all $db ::/0 reject
host $db all 0.0.0.0/0 reject
host $db all ::/0 reject
# END $marker
HBA

sed -n "/^# BEGIN $marker\$/,/^# END $marker\$/p" "$hba" > "$work/hba-existing"
if ! cmp -s "$work/hba-block" "$work/hba-existing"; then
    if grep -q "$marker" "$hba"; then
        echo 'Existing RideMate HBA block differs. Review it before rerunning.' >&2
        exit 1
    fi
    cp -p -- "$hba" "$work/hba-original"
    cat "$work/hba-block" "$work/hba-original" > "$work/hba-candidate"
    candidate=$(mktemp /etc/postgresql/16/main/.ridemate-hba.XXXXXX)
    cat "$work/hba-candidate" > "$candidate"
    chown --reference="$hba" "$candidate"
    chmod --reference="$hba" "$candidate"
    mv -fT -- "$candidate" "$hba"
    if [[ $(pg -d postgres -c 'SELECT count(*) FROM pg_hba_file_rules WHERE error IS NOT NULL') != 0 ]] ||
        [[ $(pg -d postgres -c 'SELECT pg_reload_conf()') != t ]]; then
        cp -p -- "$work/hba-original" "$hba"
        pg -d postgres -c 'SELECT pg_reload_conf()' >/dev/null
        echo 'RideMate HBA validation or reload failed. Restored original file.' >&2
        exit 1
    fi
fi

pg -d postgres -v "db=$db" <<'SQL'
SELECT set_config('ridemate.bootstrap_db', :'db', false);
DO $$
DECLARE
    target text := current_setting('ridemate.bootstrap_db');
BEGIN
    IF EXISTS (
        SELECT FROM pg_auth_members
        WHERE roleid = to_regrole(target) OR member = to_regrole(target)
    ) THEN
        RAISE EXCEPTION 'Review existing RideMate role memberships before bootstrap';
    END IF;
    IF EXISTS (
        SELECT FROM pg_database WHERE datname = target
        AND (datdba <> 'postgres'::regrole OR pg_encoding_to_char(encoding) <> 'UTF8')
    ) THEN
        RAISE EXCEPTION 'Review existing RideMate database ownership or encoding before bootstrap';
    END IF;
END
$$;
SELECT format('CREATE ROLE %I', :'db') WHERE NOT EXISTS (
    SELECT FROM pg_roles WHERE rolname = :'db'
) \gexec
SELECT format('CREATE DATABASE %I OWNER postgres TEMPLATE template0 ENCODING %L', :'db', 'UTF8')
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = :'db') \gexec
REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT, TEMPORARY ON DATABASE :"db" TO :"db";
ALTER ROLE :"db" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS PASSWORD NULL;
SQL

pg -d "$db" -v "db=$db" <<'SQL'
CREATE EXTENSION IF NOT EXISTS postgis;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE, CREATE ON SCHEMA public TO :"db";
SQL

as_app() {
    runuser -u "$runtime" -- psql -X -w -At -h "$socket_dir" -p 5432 -U "$db" "$@"
}
[[ $(as_app -d "$db" -c 'SELECT PostGIS_Version()') == *'USE_GEOS='* ]]
if as_app -d postgres -c 'SELECT 1' >/dev/null 2>"$work/peer-denial" ||
    ! grep -q 'pg_hba.conf rejects connection' "$work/peer-denial"; then
    echo 'Could not verify the RideMate cross-database denial.' >&2
    exit 1
fi

[[ ! -L $destination && ! -L $backup && ! -L $sudoers ]]
install -d -o root -g root -m 0700 "$destination"
printf '#!/usr/bin/env bash\ndb=%q\ndest=%q\n' "$db" "$destination" > "$work/backup"
cat >> "$work/backup" <<'BACKUP'
set -euo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
export LC_ALL=C
[[ $EUID -eq 0 && $# -eq 0 ]] || exit 64
[[ ! -L $dest && $(stat -c '%u:%a' "$dest") == 0:700 ]]
temp=$(mktemp "$dest/.ridemate-XXXXXXXX")
trap 'rm -f -- "$temp"' EXIT
runuser -u postgres -- pg_dump -w -h /var/run/postgresql -p 5432 --format=custom --dbname="$db" > "$temp"
test -s "$temp"
pg_restore --list "$temp" >/dev/null
name="$db-pre-migration-$(date -u +%Y%m%dT%H%M%SZ)-${temp##*-}.dump"
mv -T -- "$temp" "$dest/$name"
printf 'Readable RideMate backup: %s\n' "$name"
BACKUP
install -o root -g root -m 0755 "$work/backup" "$backup"
printf '%s ALL=(root) NOPASSWD: %s ""\n' "$deployer" "$backup" > "$work/sudoers"
visudo -cf "$work/sudoers"
install -o root -g root -m 0440 "$work/sudoers" "$sudoers"

runuser -u "$deployer" -- sudo -n "$backup"
printf '%s peer access, cross-database denial and backup verified.\n' "$db"

#!/usr/bin/env bash
# Provision the RideMate accounts, PostgreSQL database and backup contract.
set -euo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
export LC_ALL=C

[[ $EUID -eq 0 && $# -eq 0 ]] || { echo 'Run as root without arguments.' >&2; exit 1; }

app=/var/www/ridemate-backend
db=ridemate
hba=/etc/postgresql/16/main/pg_hba.conf
backup=/usr/local/sbin/ridemate-backup
sudoers=/etc/sudoers.d/ridemate-deploy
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

id ridemate >/dev/null 2>&1 ||
    useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin ridemate
id ridemate-deploy >/dev/null 2>&1 ||
    useradd --create-home --user-group --groups ridemate --shell /bin/bash ridemate-deploy
[[ $(getent passwd ridemate | cut -d: -f7) == /usr/sbin/nologin ]]
[[ $(id -gn ridemate) == ridemate && $(id -gn ridemate-deploy) == ridemate-deploy ]]
[[ $(id -nG ridemate) == ridemate && $(id -nG ridemate-deploy) == 'ridemate-deploy ridemate' ]]
[[ ! -L $app ]]
if [[ -e $app ]]; then
    [[ $(stat -c '%U:%G:%a' "$app") == ridemate-deploy:ridemate:2750 ]]
else
    install -d -m 2750 -o ridemate-deploy -g ridemate "$app"
fi

# PG16 uses the first matching HBA rule. Keep the RideMate rules ahead of
# generic peer and TCP rules without changing how sibling roles reach sibling DBs.
cat > "$work/hba-block" <<'HBA'
# BEGIN RIDEMATE MANAGED RULES
local ridemate postgres peer
local ridemate ridemate peer
local all ridemate reject
local ridemate all reject
host all ridemate 0.0.0.0/0 reject
host all ridemate ::/0 reject
host ridemate all 0.0.0.0/0 reject
host ridemate all ::/0 reject
# END RIDEMATE MANAGED RULES
HBA

if ! head -n "$(wc -l < "$work/hba-block")" "$hba" | cmp -s "$work/hba-block" -; then
    if grep -q 'RIDEMATE MANAGED RULES' "$hba"; then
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

pg -d postgres <<'SQL'
DO $$
BEGIN
    IF EXISTS (
        SELECT FROM pg_auth_members
        WHERE roleid = to_regrole('ridemate') OR member = to_regrole('ridemate')
    ) THEN
        RAISE EXCEPTION 'Review existing RideMate role memberships before bootstrap';
    END IF;
    IF EXISTS (SELECT FROM pg_database WHERE datname = 'ridemate' AND datdba <> 'postgres'::regrole) THEN
        RAISE EXCEPTION 'Review ownership of the existing RideMate database before bootstrap';
    END IF;
END
$$;
SELECT 'CREATE ROLE ridemate' WHERE NOT EXISTS (
    SELECT FROM pg_roles WHERE rolname = 'ridemate'
) \gexec
SELECT 'CREATE DATABASE ridemate OWNER postgres' WHERE NOT EXISTS (
    SELECT FROM pg_database WHERE datname = 'ridemate'
) \gexec
REVOKE ALL ON DATABASE ridemate FROM PUBLIC;
GRANT CONNECT, TEMPORARY ON DATABASE ridemate TO ridemate;
ALTER ROLE ridemate LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS PASSWORD NULL;
SQL

pg -d "$db" <<'SQL'
CREATE EXTENSION IF NOT EXISTS postgis;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE, CREATE ON SCHEMA public TO ridemate;
SQL

as_app() {
    runuser -u ridemate -- psql -X -w -At -h "$socket_dir" -p 5432 -U ridemate "$@"
}
[[ $(as_app -d "$db" -c 'SELECT PostGIS_Version()') == *'USE_GEOS='* ]]
if as_app -d postgres -c 'SELECT 1' >/dev/null 2>"$work/peer-denial" ||
    ! grep -q 'pg_hba.conf rejects connection' "$work/peer-denial"; then
    echo 'Could not verify the RideMate cross-database denial.' >&2
    exit 1
fi

[[ ! -L /var/backups/ridemate && ! -L $backup && ! -L $sudoers ]]
install -d -o root -g root -m 0700 /var/backups/ridemate
cat > "$work/backup" <<'BACKUP'
#!/usr/bin/env bash
set -euo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
export LC_ALL=C
[[ $EUID -eq 0 && $# -eq 0 ]] || exit 64
dest=/var/backups/ridemate
[[ ! -L $dest && $(stat -c '%u:%a' "$dest") == 0:700 ]]
temp=$(mktemp "$dest/.ridemate-XXXXXXXX")
trap 'rm -f -- "$temp"' EXIT
runuser -u postgres -- pg_dump -w -h /var/run/postgresql -p 5432 --format=custom --dbname=ridemate > "$temp"
test -s "$temp"
pg_restore --list "$temp" >/dev/null
name="ridemate-pre-migration-$(date -u +%Y%m%dT%H%M%SZ)-${temp##*-}.dump"
mv -T -- "$temp" "$dest/$name"
printf 'Readable RideMate backup: %s\n' "$name"
BACKUP
install -o root -g root -m 0755 "$work/backup" "$backup"
printf '%s\n' 'ridemate-deploy ALL=(root) NOPASSWD: /usr/local/sbin/ridemate-backup ""' > "$work/sudoers"
visudo -cf "$work/sudoers"
install -o root -g root -m 0440 "$work/sudoers" "$sudoers"

runuser -u ridemate-deploy -- sudo -n "$backup"
printf '%s\n' 'RideMate database, peer access, cross-database denial and backup verified.'

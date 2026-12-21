#!/usr/bin/env bash
# Read-only cutover inventory. No config, database, service or DNS changes.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C

usage() { printf 'Usage: sudo bash %s {source [--measure]|destination}\n' "${0##*/}" >&2; exit 1; }
[[ ${EUID:-$(id -u)} = 0 ]] || usage
mode=${1:-}
machine=$(hostname -s)
case "$mode:$#:${2:-}" in
    source:1:|source:2:--measure) [[ $machine = ns365601 ]] || usage ;;
    destination:1:) [[ $machine != ns365601 ]] || usage ;;
    *) usage ;;
esac

section() { printf '\n=== %s ===\n' "$1"; }
app=/var/www/cofrac2
state=/var/lib/cofrac2-production
archive=/srv/cofrac2-document-archive

section 'Host and available space'
printf 'mode=%s hostname=%s architecture=%s\n' "$mode" "$machine" "$(uname -m)"
date -u '+%Y-%m-%dT%H:%M:%SZ'
awk -F= '/^(ID|VERSION_ID|PRETTY_NAME)=/ { print }' /etc/os-release
printf 'cpu_count=%s\n' "$(getconf _NPROCESSORS_ONLN)"
awk '/^MemTotal:/ { print }' /proc/meminfo
df -B1 --output=source,size,used,avail,target -- /
lsblk -b -o NAME,SIZE,TYPE,FSTYPE,MOUNTPOINTS
for directory in /var/www /var/lib/mysql /srv; do
    if [[ -d $directory ]]; then findmnt -n -o TARGET,FSTYPE --target "$directory" | awk -v path="$directory" '{print path, $1, $2}'; fi
done

section 'Installed software and service states'
for command in apache2 mysql mysqld mysqldump rsync php8.4 php-fpm8.4; do
    if command -v "$command" >/dev/null; then
        if [[ $command = apache2 ]]; then
            "$command" -v | sed -n '1p'
        else
            "$command" --version | sed -n '1p'
        fi
    fi
done
if command -v systemctl >/dev/null; then
    systemctl list-unit-files --no-legend --no-pager 'cofrac2-*' 'cofrac-mymar-*'
    systemctl list-units --all --no-legend --no-pager +        'cofrac2-*' 'cofrac-mymar-*' apache2.service mysql.service
fi

if [[ $mode = destination ]]; then
    section 'Destination collision checks'
    for location in "$app" "$state" "$archive"; do
        if [[ -e $location || -L $location ]]; then
            printf 'already_present=%s\n' "$location"
        else
            printf 'absent=%s\n' "$location"
        fi
    done
    exit 0
fi

section 'CRM revision, document stores and private config (metadata only)'
runuser -u cofrac2-deploy -- env GIT_OPTIONAL_LOCKS=0 git -C "$app" rev-parse --verify HEAD
volumes=()
for location in "$app/storage/app" "$archive" /srv/cofrac2-mymar-documents "$state" /etc/cofrac2 "$app/.env"; do
    if [[ ! -e $location && ! -L $location ]]; then
        printf 'absent=%s\n' "$location"
        continue
    fi
    stat -Lc '%n type=%F uid=%u gid=%g permissions=%a' -- "$location"
    if [[ -d $location ]]; then findmnt -n -o TARGET,FSTYPE --target "$location"; fi
    case "$location" in
        "$app/storage/app"|"$archive"|/srv/cofrac2-mymar-documents)
            if [[ -d $location ]]; then volumes+=("$location"); fi
            ;;
    esac
done
if [[ ${2:-} = --measure && ${#volumes[@]} -gt 0 ]]; then
    section 'Allocated document bytes (idle I/O, bounded)'
    if ! timeout 90s ionice -c3 nice -n19 du -x -s -B1 -- "${volumes[@]}"; then
        printf 'Measurement incomplete; do not infer missing volumes are empty.\n'
    fi
fi

section 'Cron entries mentioning the CRM (counts or filenames only)'
for cron_file in /etc/crontab /etc/cron.d/*; do
    if [[ -f $cron_file ]] && grep -iqE 'cofrac2|/var/www/cofrac2' "$cron_file"; then
        printf 'system_entry_file=%s\n' "$cron_file"
    fi
done
for account in root ubuntu cofrac2-app cofrac2-deploy; do
    matches=$( { crontab -u "$account" -l 2>/dev/null || true; } |
        awk '/^[[:space:]]*#/ { next } tolower($0) ~ /cofrac2|\/var\/www\/cofrac2/ { count++ } END { print count+0 }')
    printf 'user=%s matched_entries=%s\n' "$account" "$matches"
done

section 'CRM database and queue summary (no rows or credentials displayed)'
if [[ -r /etc/mysql/debian.cnf ]] && command -v mysql >/dev/null; then
    if ! timeout 10s mysql --defaults-file=/etc/mysql/debian.cnf --protocol=socket \
        --connect-timeout=3 --batch <<'SQL'
SET SESSION TRANSACTION READ ONLY;
SELECT VERSION() AS mysql_version, @@event_scheduler AS mysql_event_scheduler;
SELECT ENGINE AS table_engine, COUNT(*) AS tables,
       COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS estimated_bytes
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'cofrac2production' AND TABLE_TYPE = 'BASE TABLE'
GROUP BY ENGINE;
SELECT COUNT(*) AS enabled_crm_events FROM information_schema.EVENTS
WHERE EVENT_SCHEMA = 'cofrac2production' AND STATUS = 'ENABLED';
SELECT COUNT(*) AS queued_jobs, COALESCE(SUM(reserved_at IS NOT NULL), 0) AS reserved_jobs
FROM cofrac2production.jobs;
SQL
    then
        printf 'MySQL metadata incomplete; do not start a final export.\n'
    fi
else
    printf 'MySQL maintenance connection unavailable; audit incomplete.\n'
fi

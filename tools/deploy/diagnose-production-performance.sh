#!/usr/bin/env bash

# Read-only production evidence; no application bootstrap, HTTP request or job replay.
set +x
set -uo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
export LC_ALL=C

if [ "${EUID:-$(id -u)}" != 0 ] || [ "$(hostname -s)" != ns365601 ] || [ "$#" != 0 ]; then
    printf 'STOP : diagnostic en lecture seule, sudo sur ns365601 uniquement, sans argument.\n' >&2
    exit 1
fi

section() { printf '\n=== %s ===\n' "$1"; }

section 'HEURE ET CHARGE'
date -u '+%Y-%m-%dT%H:%M:%SZ'
uptime
free -m
df -h / /var/www/cofrac2 /var/lib/mysql
df -i /var/www/cofrac2
if command -v vmstat >/dev/null; then vmstat 1 3; fi

section 'REVISION APPLICATIVE (SANS MODIFICATION GIT)'
if [ -d /var/www/cofrac2/.git ]; then
    runuser -u cofrac2-deploy -- env HOME=/home/cofrac2-deploy GIT_OPTIONAL_LOCKS=0 \
        git -C /var/www/cofrac2 rev-parse HEAD
fi

section 'SERVICES V2'
systemctl show cofrac2-php-fpm.service cofrac2-queue.service cofrac2-reverb.service \
    -p Id -p ActiveState -p SubState -p MainPID -p NRestarts -p MemoryCurrent -p TasksCurrent

section 'PROCESSUS PHP V2'
master=$(systemctl show cofrac2-php-fpm.service -p MainPID --value)
if [[ "$master" =~ ^[0-9]+$ ]] && [ "$master" -gt 1 ]; then
    children=$(pgrep -P "$master" | paste -sd, -)
    ps -p "$master${children:+,$children}" -o pid,ppid,stat,pcpu,rss,etime,comm
fi

section 'LIMITES PHP V2 (SANS SECRETS)'
if [ -r /etc/cofrac2/php-fpm.conf ]; then
    awk '/^[[:space:]]*(pm[.]max_children|pm[.]max_requests|pm[.]process_idle_timeout|request_terminate_timeout|request_slowlog_timeout|pm[.]status_path|slowlog)[[:space:]]*=/ || /php_admin_value\[(memory_limit|max_execution_time|upload_max_filesize|post_max_size)\]/' \
        /etc/cofrac2/php-fpm.conf
fi

section 'ALERTES DE SATURATION PHP V2'
journalctl -u cofrac2-php-fpm.service --since '30 minutes ago' --no-pager -o cat \
    | awk '/server reached pm.max_children|seems busy|FPM initialization failed|unable to fork|failed to fork/ {print}' \
    | tail -n 15

section 'MYSQL : REQUETES EN COURS ET STATISTIQUES ANONYMES'
if [ ! -r /etc/mysql/debian.cnf ]; then
    printf 'Configuration de maintenance MySQL indisponible ; aucun contournement tente.\n'
else
    timeout 15 mysql --defaults-file=/etc/mysql/debian.cnf --protocol=socket \
        --connect-timeout=5 --batch <<'SQL'
SELECT NOW() AS mysql_time, VERSION() AS mysql_version;
SELECT ID, TIME AS elapsed_seconds, STATE,
       SHA2(COALESCE(INFO, ''), 256) AS statement_fingerprint,
       INFO LIKE '%dossier_operations%' AS has_operations,
       INFO LIKE '%appointments%' AS has_appointments,
       INFO LIKE '%dossier_activities%' AS has_activities,
       INFO LIKE '%legacy_records%' AS has_archive,
       INFO LIKE '%sessions%' AS has_sessions
FROM information_schema.PROCESSLIST
WHERE DB='cofrac2production' AND COMMAND <> 'Sleep'
ORDER BY TIME DESC LIMIT 15;
SHOW GLOBAL STATUS WHERE Variable_name IN
    ('Threads_running','Threads_connected','Slow_queries','Innodb_buffer_pool_reads',
     'Innodb_buffer_pool_read_requests','Innodb_row_lock_current_waits');
SELECT DIGEST, COUNT_STAR AS executions,
       ROUND(SUM_TIMER_WAIT / 1000000000, 1) AS total_ms,
       ROUND(AVG_TIMER_WAIT / 1000000000, 1) AS average_ms,
       ROUND(MAX_TIMER_WAIT / 1000000000, 1) AS maximum_ms,
       SUM_ROWS_EXAMINED AS rows_examined, SUM_ROWS_SENT AS rows_sent,
       FIRST_SEEN, LAST_SEEN,
       DIGEST_TEXT LIKE '%dossier_operations%' AS has_operations,
       DIGEST_TEXT LIKE '%appointments%' AS has_appointments,
       DIGEST_TEXT LIKE '%dossier_activities%' AS has_activities,
       DIGEST_TEXT LIKE '%legacy_records%' AS has_archive
FROM performance_schema.events_statements_summary_by_digest
WHERE SCHEMA_NAME='cofrac2production' AND DIGEST_TEXT LIKE 'SELECT %'
ORDER BY SUM_TIMER_WAIT DESC LIMIT 12;
SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, CARDINALITY
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA='cofrac2production'
  AND TABLE_NAME IN ('appointments','dossier_operations','dossiers','dossier_activities','legacy_records')
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;
SQL
    sql_status=$?
    if [ "$sql_status" != 0 ]; then
        printf 'Diagnostic MySQL incomplet (code %s) ; aucune action corrective executee.\n' "$sql_status"
    fi
fi

printf '\nLecture seule terminee : aucun service, cache, code, index ou donnee modifie.\n'
printf 'Aucun SQL brut, parametre de requete, email, mot de passe ou contenu de dossier affiche.\n'

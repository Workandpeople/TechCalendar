#!/usr/bin/env bash
# Observe existing MySQL instrumentation; never replay application queries.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C

if [[ ${EUID:-$(id -u)} != 0 || $(hostname -s) != ns365601 || $# != 0 || ! -r /etc/mysql/debian.cnf ]]; then
    printf 'STOP : sonde MySQL en lecture seule sur ns365601, sous sudo, sans argument.\n' >&2
    exit 1
fi

mysql_read() {
    timeout 8s mysql --defaults-file=/etc/mysql/debian.cnf --protocol=socket \
        --connect-timeout=3 --batch --skip-column-names
}

snapshot() {
    mysql_read <<'SQL'
SET SESSION time_zone = '+00:00';
WITH statements AS (
    SELECT DIGEST AS fingerprint, COUNT_STAR AS calls, SUM_TIMER_WAIT AS time_ps,
           MAX_TIMER_WAIT AS max_ps, SUM_LOCK_TIME AS lock_ps, FIRST_SEEN, LAST_SEEN,
           UPPER(REPLACE(DIGEST_TEXT, CHAR(96), '')) AS shape
    FROM performance_schema.events_statements_summary_by_digest
    WHERE SCHEMA_NAME = 'cofrac2production' AND COUNT_STAR > 0
), labelled AS (
    SELECT *, CASE
        WHEN shape REGEXP '^SELECT .* FROM SESSIONS WHERE (SESSIONS[.])?ID =' THEN 'sessions.read'
        WHEN shape REGEXP '^UPDATE SESSIONS SET .* WHERE (SESSIONS[.])?ID =' THEN 'sessions.update'
        WHEN shape REGEXP '^DELETE FROM SESSIONS WHERE (SESSIONS[.])?LAST_ACTIVITY <=' THEN 'sessions.gc'
        WHEN shape REGEXP '^SELECT .* FROM USERS WHERE (USERS[.])?ID =' THEN 'users.read_by_id'
        WHEN shape REGEXP '^SELECT .* FROM CACHE WHERE .* FOR UPDATE$' THEN 'cache.row_lock_read'
        WHEN shape REGEXP '^SELECT .* FROM CACHE WHERE (CACHE[.])?KEY IN ' THEN 'cache.read'
        WHEN shape REGEXP '^UPDATE CACHE SET .* WHERE (CACHE[.])?KEY =' THEN 'cache.update'
        WHEN shape REGEXP '^INSERT IGNORE INTO CACHE ' THEN 'cache.insert_ignore'
        WHEN shape REGEXP '^DELETE FROM CACHE WHERE ' THEN 'cache.delete'
    END AS operation
    FROM statements
)
SELECT 'digest', operation, fingerprint, calls, time_ps, max_ps, lock_ps,
       LAST_SEEN >= '2026-12-11 12:08:39' AND FIRST_SEEN < '2026-12-11 12:18:39'
FROM labelled
WHERE operation IS NOT NULL;
SQL
}

printf '=== MYSQL : observation passive, aucune mesure attribuee a une route ===\n'
mysql_read <<'SQL'
SELECT 'performance_schema', @@performance_schema;
SELECT 'history_long', ENABLED FROM performance_schema.setup_consumers
WHERE NAME = 'events_statements_history_long';
SQL
before=$(snapshot)
sleep 8
after=$(snapshot)

printf '\n=== MOYENNES PAR FORME SQL (MS), DEPUIS LE DEBUT DE CHAQUE DIGEST ET SUR 8 S ===\n'
printf 'operation\tappels_cumules\tmoy_ms_cumulee\tmax_ms_cumule\tappels_sur_8s\tmoy_ms_sur_8s\tlock_ms_sur_8s_moy\tdigests_recouvrant_fenetre\n'
printf '%s\nsnapshot_end\n%s\n' "$before" "$after" | awk -F '\t' '
    $1 == "snapshot_end" { current = 1; next }
    $1 != "digest" { next }
    !current { old_calls[$3] = $4; old_time[$3] = $5; old_lock[$3] = $7; next }
    {
        op = $2
        calls[op] += $4; total[op] += $5; overlap[op] += $8
        if ($6 > max[op]) max[op] = $6
        if (($3 in old_calls) && $4 >= old_calls[$3] && $5 >= old_time[$3] && $7 >= old_lock[$3]) {
            delta_calls[op] += $4 - old_calls[$3]
            delta_time[op] += $5 - old_time[$3]
            delta_lock[op] += $7 - old_lock[$3]
        }
    }
    END {
        for (op in calls) {
            n = delta_calls[op] + 0
            printf "%s\t%.0f\t%.3f\t%.3f\t%.0f\t%s\t%s\t%.0f\n", op, calls[op],
                total[op] / calls[op] / 1e9, max[op] / 1e9, n,
                n ? sprintf("%.3f", delta_time[op] / n / 1e9) : "-",
                n ? sprintf("%.3f", delta_lock[op] / n / 1e9) : "-", overlap[op]
        }
    }
' | sort
printf '\nLes digests ne sont pas limites au planning ; recouvrement ne veut pas dire latence mesuree pendant la capture.\n'

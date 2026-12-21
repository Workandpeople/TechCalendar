#!/usr/bin/env bash
set -euo pipefail
umask 077
export LC_ALL=C PATH=/usr/sbin:/usr/bin:/sbin:/bin

die() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# = 0 && $EUID = 0 && $(hostname -s) = ns365601 ]] || die 'Run only on the current production host.'
state=/var/lib/cofrac2-production
[[ $(realpath -e "$state") = "$state" && $(stat -c '%U:%a' "$state") = root:700 ]] || die 'Unexpected production state directory.'
exec 8>"$state/vps-cutover.lock"
flock -n 8 || die 'Another migration freeze is in progress.'
my=/home/ubuntu/www/MYMAR
crm=/var/www/cofrac2
[[ $(realpath -e "$my") = "$my" && $(realpath -e "$crm") = "$crm" ]] || die 'Unexpected checkout.'
[[ -z $(runuser -u cofrac2-deploy -- git -C "$crm" status --porcelain) ]] || die 'CRM checkout has local changes.'
[[ ! -e $my/storage/framework/down && ! -e $my/storage/framework/maintenance.php ]] || die 'MYMAR already has a maintenance marker.'
runuser -u www-data -- test -w "$my/storage/framework" || die 'MYMAR runtime directory is not writable by its worker.'
apache2ctl configtest
work=$(mktemp -d "$state/vps-freeze-XXXXXXXX")
printf 'FREEZE_DIR=%s\n' "$work"

names=(mymar.geniuscontrole.com.conf mymar.geniuscontrole.com-le-ssl.conf)
for name in "${names[@]}"; do
    active="/etc/apache2/sites-enabled/$name"
    source="/etc/apache2/sites-available/$name"
    [[ $(realpath -e "$active") = "$source" && ! -L $source && $(stat -c '%U:%a' "$source") = root:644 ]] || die 'Unexpected MYMAR vhost.'
    grep -Eq '^[[:space:]]*ServerName[[:space:]]+mymar\.geniuscontrole\.com[[:space:]]*$' "$source" || die 'Unexpected MYMAR hostname.'
    cp -p -- "$source" "$work/$name.before"
    awk '
        { print }
        /^[ \t]*<VirtualHost[ \t]/ {
            n++
            print "    # Cofrac VPS migration: suspend MYMAR without affecting other vhosts."
            print "    RewriteEngine On"
            print "    RewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/"
            print "    RewriteRule ^ - [R=503,END]"
            print "    ErrorDocument 503 \"MYMAR est temporairement en maintenance.\""
        }
        END {if(n!=1) exit 1}
    ' "$source" > "$work/$name.frozen"
done

crontab -l > "$work/root.cron.before"
awk '
    /^[ \t]*#/ {print;next}
    index($0, "/home/ubuntu/www/MYMAR") && /artisan[ \t]+(app:rappel-rdv|rappel:audit)([ \t]|$)/ {
        n++; print "# COFRAC_VPS_FREEZE " $0; next
    }
    {print}
    END {if(n!=2) exit 1}
' "$work/root.cron.before" > "$work/root.cron.frozen"
units=(cofrac2-booking-recalls.timer cofrac2-mymar-observation.timer cofrac2-booking-recalls.service cofrac2-mymar-observation.service
    cofrac-mymar-actions-http.service cofrac-mymar-actions-fpm.service)
systemctl show "${units[@]}" -p Id -p ActiveState -p UnitFileState > "$work/units.before"

for name in "${names[@]}"; do
    install -o root -g root -m 0644 "$work/$name.frozen" "/etc/apache2/sites-available/$name"
done
if ! apache2ctl configtest; then
    for name in "${names[@]}"; do
        install -o root -g root -m 0644 "$work/$name.before" "/etc/apache2/sites-available/$name"
    done
    die 'MYMAR maintenance vhost failed validation.'
fi
systemctl reload apache2.service
crontab -l > "$work/root.cron.live"
cmp -s "$work/root.cron.before" "$work/root.cron.live" || die 'Root crontab changed during preparation, no cron entries overwritten.'
crontab "$work/root.cron.frozen"
systemctl disable --now cofrac2-booking-recalls.timer cofrac2-mymar-observation.timer
systemctl stop cofrac2-mymar-observation.service
(
    cd "$my"
    runuser -u www-data -- env -i PATH="$PATH" php8.3 artisan down --retry=300 --no-interaction --no-ansi
)
printf 'MYMAR public access closed, targeted cron tasks suspended.\n'
bash "$crm/tools/deploy/configure-production-runtime.sh" --maintenance --reload-shared-apache
systemctl stop cofrac-mymar-actions-http.service cofrac-mymar-actions-fpm.service

for host in cofrac.geniuscontrole.com cofrac2.geniuscontrole.com mymar.geniuscontrole.com; do
    status=$(curl --noproxy '*' -sS -o /dev/null --max-time 10 --resolve "$host:443:127.0.0.1" -w '%{http_code}' "https://$host/login")
    printf 'host=%s http=%s\n' "$host" "$status"
    [[ $status = 503 ]] || die 'Unexpected response during the freeze.'
done
running=0
for unit in cofrac2-{php-fpm,queue,report-exports,reverb,booking-recalls}.service "${units[@]}"; do
    case $(systemctl show "$unit" -p ActiveState --value) in
        inactive|failed) ;;
        *) printf 'still_running=%s\n' "$unit"; running=1 ;;
    esac
done
if pgrep -f '^([^ ]+/)?php(8\.3)? .*artisan (app:rappel-rdv|rappel:audit)( |$)' >/dev/null; then
    printf 'still_running=mymar_cron\n'
    running=1
fi
[[ $running = 0 ]] || die 'Wait for ongoing jobs before taking final snapshots.'
date -u +%FT%TZ > "$work/VERIFIED-FREEZE"
printf 'Verified maintenance on all three hostnames. No DNS changes.\n'

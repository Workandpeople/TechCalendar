#!/usr/bin/env bash
set -euo pipefail
umask 077
export LC_ALL=C PATH=/usr/sbin:/usr/bin:/sbin:/bin

die() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# = 0 && $EUID = 0 && $(hostname -s) = vps-b1a25297 ]] || die 'Run only on the migration VPS.'
work=/var/lib/cofrac2-vps-migration
runtime="$work/crm-runtime"
app=/var/www/cofrac2
exec 9>"$work/crm-runtime.lock"
flock -n 9 || die 'Runtime operation already running.'
[[ -s $runtime/SMOKE-VERIFIED && -s /srv/cofrac2-data/final-crm/VERIFIED-DB-IMPORT ]] || die 'Tests or import not verified.'
cmp -s "$app/.env" "$runtime/smoke.env" || die 'Expected isolated preview environment.'
cmp -s /etc/apache2/ports.conf "$runtime/ports.private" || die 'Expected loopback-only Apache.'
for unit in cofrac2-queue.service cofrac2-report-exports.service cofrac2-booking-recalls.timer cofrac2-mymar-observation.timer; do
    [[ $(systemctl show "$unit" -p ActiveState --value) = inactive ]] || die 'A worker or timer is already running.'
done
for host in cofrac.geniuscontrole.com www.cofrac.geniuscontrole.com cofrac2.geniuscontrole.com mymar.geniuscontrole.com; do
    status=$(curl --noproxy '*' -sS -o /dev/null --max-time 10 --resolve "$host:443:46.105.110.76" -w '%{http_code}' "https://$host/login")
    [[ $status = 503 ]] || die "$host is no longer frozen on the origin."
done
cd "$app"
cli() {
    runuser -u cofrac2-app -- env -i PATH="$PATH" HOME=/var/lib/cofrac2-app php8.5 "$@"
}
publish_env() {
    local temporary
    temporary=$(mktemp "$app/.env-vps-XXXXXXXX")
    install -o root -g cofrac2-app -m 0640 "$1" "$temporary"
    mv -T -- "$temporary" "$app/.env"
    cli artisan config:cache --no-interaction --no-ansi >> "$runtime/artisan-live-db.log" 2>&1
}
published=0
complete=0
rollback() {
    if [[ $complete = 0 && $published = 1 ]]; then
        publish_env "$runtime/smoke.env" && systemctl restart cofrac2-php-fpm.service 9>&- ||
            printf 'Could not restore isolated preview. No public listener enabled.\n' >&2
    fi
}
trap rollback EXIT
published=1
publish_env "$runtime/production.env" || die 'Cannot compile final environment.'
systemctl restart cofrac2-php-fpm.service 9>&-

cli <<'PHP'
<?php
use App\Services\Mymar\MymarBookingClient;
use App\Services\Mymar\MymarBookingReaderSettings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;

try {
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $schema = DB::selectOne('SELECT DATABASE() AS db')->db;
    if ($schema !== 'cofrac2production' || config('app.debug') !== false || ! config('crm.v2_enabled')
        || DB::table('users')->where('email', 'like', 'vps-smoke-%@example.invalid')->exists()
        || DB::table('dossiers')->count() !== 19533 || DB::table('lots')->count() !== 30 || DB::table('appointments')->count() !== 20927
        || DB::table('jobs')->whereNotNull('reserved_at')->exists()) {
        exit(1);
    }
    $settings = $app->make(MymarBookingReaderSettings::class);
    $client = new MymarBookingClient($app->make(Factory::class), enabled: true, token: $settings->token());
    $client->pendingCount();
    echo "Production schema, business counts, queue and private MAR reader verified.\n";
} catch (Throwable) {
    fwrite(STDERR, "Final CRM validation failed without exposing a source error.\n");
    exit(1);
}
PHP

for host in cofrac.geniuscontrole.com www.cofrac.geniuscontrole.com cofrac2.geniuscontrole.com; do
    status=$(curl --noproxy '*' -sS -o /dev/null --max-time 10 --resolve "$host:443:127.0.0.1" -w '%{http_code}' "https://$host/login")
    printf 'host=%s local_https=%s\n' "$host" "$status"
    [[ $status = 200 ]] || die 'Login failed with the production configuration.'
done
[[ $(ss -H -ltn '( sport = :443 or sport = :80 )' | awk '$4 !~ /^127\.0\.0\.1:/ {n++} END{print n+0}') = 0 ]] || die 'Unexpected public listener.'
date -u +%FT%TZ > "$runtime/PRODUCTION-LOCAL-READY"
complete=1
printf 'Final database wired. No public listeners, workers or DNS change.\n'

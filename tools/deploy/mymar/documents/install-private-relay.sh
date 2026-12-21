#!/usr/bin/env bash
set -euo pipefail
umask 077
export LC_ALL=C PATH=/usr/sbin:/usr/bin:/sbin:/bin

die() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# = 0 && $EUID = 0 && $(hostname -s) = ns365601 ]] || die 'Run only on the MYMAR host.'
stage=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
[[ $(stat -c '%U:%a' "$stage") = root:700 ]] || die 'A private staging directory is required.'
exec 9>/run/lock/cofrac-mymar-documents-gateway.lock
flock -n 9 || die 'Another relay installation is in progress.'

account=cofrac-mymar-documents
root=/var/lib/cofrac-mymar-documents-gateway
conf=/etc/cofrac-mymar-documents-gateway
log=/var/log/cofrac-mymar-documents-gateway
http=cofrac-mymar-documents-http.service
php=cofrac-mymar-documents-fpm.service
units=( "/etc/systemd/system/$php" "/etc/systemd/system/$http" )
[[ -z $(ss -H -ltn 'sport = :19849') ]] || die 'Relay port is occupied.'
for path in "$root" "$conf" "$log" "${units[@]}"; do
    [[ ! -e $path && ! -L $path ]] || die 'A relay installation already exists.'
done
for source in /etc/cofrac2-mymar-documents/reader.json /etc/cofrac2-mymar-actions/actions.json; do
    [[ $(realpath -e "$source") = "$source" && $(stat -c '%U:%G:%a' "$source") = root:cofrac2-app:640 ]] || die 'Unexpected source configuration.'
done
uploads=$(realpath -e /home/ubuntu/www/MYMAR/public/storage/uploads)
[[ -d $uploads && $uploads =~ ^/home/ubuntu/www/MYMAR/[a-zA-Z0-9/_.-]+$ && -d /srv/cofrac2-mymar-documents/uploads ]] || die 'Unexpected uploads root.'
if ! getent passwd "$account" >/dev/null; then
    useradd --system --user-group --home-dir /nonexistent --no-create-home --shell /usr/sbin/nologin "$account"
fi
[[ $(getent passwd "$account" | cut -d: -f6-7) = '/nonexistent:/usr/sbin/nologin' && $(id -gn "$account") = "$account" ]] || die 'Unexpected service account.'
[[ $(id -Gn "$account") = "$account" ]] || die 'Relay must not inherit other service groups.'

complete=0
cleanup() {
    if [[ $complete = 0 ]]; then
        systemctl disable --now "$http" "$php" 2>/dev/null || true
        rm -f -- "${units[@]}"
        systemctl daemon-reload || true
        printf 'Relay installation failed. Private files are retained for diagnosis.\n' >&2
    fi
}
trap cleanup EXIT
install -d -o root -g "$account" -m 0750 "$root" "$root/code" "$root/private" "$root/empty" "$conf"
install -d -o root -g "$account" -m 0750 "$log"
for file in http-error.log fpm-error.log; do
    install -o root -g "$account" -m 0640 /dev/null "$log/$file"
done
install -o "$account" -g "$account" -m 0640 /dev/null "$log/worker-error.log"
for file in relay MymarDocumentSettings MymarVt2Command MymarDocumentFailure MymarDocumentPolicy MymarDocumentFiles MymarDocumentSqlAccess MymarDocumentSource; do
    php8.4 -l "$stage/$file.php" >/dev/null
    install -o root -g "$account" -m 0640 "$stage/$file.php" "$root/code/$file.php"
done
install -o root -g "$account" -m 0640 /etc/cofrac2-mymar-documents/reader.json "$root/private/reader.json"
php8.4 -f /dev/stdin -- "$stage" "$uploads" <<'PHP'
<?php
use App\Services\Mymar\MymarDocumentSettings;
use Cofrac2\Deploy\Mymar\MymarRuntimePlan;

$stage = $argv[1];
$uploads = $argv[2];
require $stage.'/MymarRuntimePlan.php';
require $stage.'/MymarDocumentSettings.php';
if (MymarDocumentSettings::validate(json_decode(file_get_contents('/etc/cofrac2-mymar-documents/reader.json'), true, 8, JSON_THROW_ON_ERROR)) === null) {
    exit(1);
}
$actions = json_decode(file_get_contents('/etc/cofrac2-mymar-actions/actions.json'), true, 16, JSON_THROW_ON_ERROR);
$ids = array_column($actions['bindings'], 'source_technician_id');
if ($ids === [] || count($ids) > 200 || count(array_unique($ids)) !== count($ids) || count($ids) !== count($actions['bindings'])
    || array_filter($ids, static fn ($value) => ! is_int($value) || $value < 1)) {
    exit(1);
}
file_put_contents($stage.'/technicians.json', json_encode($ids, JSON_THROW_ON_ERROR));
file_put_contents($stage.'/relay-token', bin2hex(random_bytes(32))."\n");
foreach (MymarRuntimePlan::files() as $name => $contents) {
    $target = str_replace('cofrac-mymar-', 'cofrac-mymar-documents-', $name);
    $output = strtr($contents, [
        'cofrac-mymar' => 'cofrac-mymar-documents',
        '19846' => '19849',
        '/code/tools/deploy/mymar/runtime/entry.php' => '/code/relay.php',
        ':/var/run/mysqld:/run/mysqld' => ':/var/run/mysqld:/run/mysqld:/srv/cofrac2-mymar-documents/uploads',
        "Timeout 7\n" => "Timeout 60\n",
        "ProxyTimeout 6\n" => "ProxyTimeout 60\n",
        "request_terminate_timeout = 7s\n" => "request_terminate_timeout = 180s\n",
    ]);
    $output = preg_replace('/^env\[MYMAR_GATEWAY_[A-Z]+\].*\n/m', '', $output);
    if ($name === 'php-fpm.conf') {
        $output .= "php_admin_flag[zlib.output_compression] = off\n";
    }
    if ($name === 'cofrac-mymar-fpm.service') {
        $output .= 'BindReadOnlyPaths='.$uploads.":/srv/cofrac2-mymar-documents/uploads\n";
    }
    file_put_contents($stage.'/'.$target, $output);
}
PHP
for file in relay-token technicians.json; do
    install -o root -g "$account" -m 0640 "$stage/$file" "$root/private/$file"
done
for file in apache.conf php-fpm.conf; do
    install -o root -g "$account" -m 0640 "$stage/$file" "$conf/$file"
done
for name in "$http" "$php"; do
    install -o root -g root -m 0644 "$stage/$name" "/etc/systemd/system/$name"
done
systemd-analyze verify "${units[@]}"
systemctl daemon-reload
systemctl start "$php" "$http" 9>&-
for (( attempt=0; attempt<12; attempt++ )); do
    if [[ $(ss -H -ltn 'sport = :19849' | awk '{print $4}') = 127.0.0.1:19849 ]]; then break; fi
    sleep 1
done
[[ $(ss -H -ltn 'sport = :19849' | awk '{print $4}') = 127.0.0.1:19849 ]] || die 'Relay did not bind only to loopback.'
[[ $(curl -sS --noproxy '*' --max-time 7 -o /dev/null -w '%{http_code}' http://127.0.0.1:19849/v1/documents/1/1) = 403 ]] || die 'Unauthenticated requests must be refused.'
[[ $(curl -sS --noproxy '*' --max-time 7 -X POST -o /dev/null -w '%{http_code}' http://127.0.0.1:19849/v1/documents/1/1) = 405 ]] || die 'POST must be refused.'
systemctl enable "$php" "$http"
complete=1
printf 'Document relay listening on source loopback; no legacy application unit changed.\n'

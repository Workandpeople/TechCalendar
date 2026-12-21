#!/usr/bin/env bash
set -euo pipefail
umask 077
export LC_ALL=C PATH=/usr/sbin:/usr/bin:/sbin:/bin

die() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# = 0 && $EUID = 0 && $(hostname -s) = vps-b1a25297 ]] || die 'Run only on the migration VPS.'
work=/var/lib/cofrac2-vps-migration
volume=/srv/cofrac2-data
root=/var/www/cofrac2
release=/var/lib/cofrac2-deploy/rehearsal-5e63c589
source="$work/source-runtime"
runtime="$work/crm-runtime"
archive=/srv/cofrac2-document-archive
[[ $(realpath -e "$work") = "$work" && $(stat -c '%U:%a' "$work") = root:700 ]] || die 'Unexpected private staging directory.'
exec 9>"$work/crm-runtime.lock"
flock -n 9 || die 'A runtime operation is already in progress.'
[[ $(findmnt -nro TARGET -T "$volume") = "$volume" && $(stat -c '%U:%a' "$volume") = root:700 ]] || die 'Data volume unavailable.'
grep -Eq '^[^ ]+ files_verified_database_imported_dns_unchanged$' "$work/final-files.state" || die 'Documents not verified.'
[[ -s $volume/final-crm/VERIFIED-DB-IMPORT && -s $source/VERIFIED && -f $release/public/build/manifest.json ]] || die 'Missing runtime prerequisites.'
[[ -z $(ss -H -ltn '( sport = :443 or sport = :80 )') ]] || die 'An HTTP listener already exists.'
for d in "$runtime" "$root" "$archive" /srv/cofrac2-runtime /etc/cofrac2 /etc/cofrac2-tls /var/lib/cofrac2-production; do
    [[ ! -e $d && ! -L $d ]] || die "Unexpected existing path: $d."
done
for unit in php-fpm queue reverb report-exports booking-recalls mymar-observation; do
    [[ ! -e /etc/systemd/system/cofrac2-$unit.service ]] || die 'An application unit already exists.'
done
[[ $(mysql --protocol=socket -NB -e 'SELECT CONCAT(@@skip_networking,":",@@event_scheduler)') = 1:OFF ]] || die 'Database must be socket-only.'
[[ $(mysql --protocol=socket -NB -e "SELECT COUNT(*) FROM mysql.user WHERE User IN ('cofrac2_vps','cofrac2_vps_smoke')") = 0 ]] || die 'Database users already exist.'

install -d -m 0700 "$runtime" /var/lib/cofrac2-production
if ! getent passwd cofrac2-app >/dev/null; then
    useradd --system --user-group --home-dir /var/lib/cofrac2-app --create-home --shell /usr/sbin/nologin cofrac2-app
fi
[[ $(id -Gn cofrac2-app) = cofrac2-app && $(id -u cofrac2-app) != 998 ]] || die 'Unexpected app account.'
chmod 0700 /var/lib/cofrac2-app

stage="$volume/precopy"
[[ $(realpath -e "$stage/app-storage") = "$stage/app-storage" && $(realpath -e "$stage/archive") = "$stage/archive" ]] || die 'Unexpected data paths.'
find "$stage/app-storage" -xdev -uid 998 -exec chown -h cofrac2-app {} +
find "$stage/app-storage" -xdev -gid 1001 -exec chgrp -h cofrac2-deploy {} +
find "$stage/app-storage" "$stage/archive" -xdev -gid 998 -exec chgrp -h cofrac2-app {} +
install -d -o cofrac2-deploy -g cofrac2-app -m 0751 "$root"
rsync -a --chown=cofrac2-deploy:cofrac2-app --chmod=Dg+rx,Fg+r --exclude=/.env --exclude=/storage/ --exclude=/bootstrap/cache/ "$release/" "$root/"
chmod 0751 "$root"
find "$root/public" -type d -exec chmod o+rx {} +
find "$root/public" -type f -exec chmod o+r {} +
[[ ! -e $root/public/hot && ! -L $root/public/hot ]] || die 'Unwanted frontend development marker.'
for file in MymarDocuments.php MymarDocumentSettings.php MymarDocumentRelay.php; do
    overlay="$work/crm-document-relay-overlay/app/Services/Mymar/$file"
    php8.5 -l "$overlay" >/dev/null
    install -o cofrac2-deploy -g cofrac2-app -m 0640 "$overlay" "$root/app/Services/Mymar/$file"
done
install -d -o cofrac2-app -g cofrac2-deploy -m 2771 "$root/storage" "$root/storage/app"
for dir in framework framework/cache framework/cache/data framework/sessions framework/views logs; do
    install -d -o cofrac2-app -g cofrac2-deploy -m 2770 "$root/storage/$dir"
done
install -d -o cofrac2-app -g cofrac2-deploy -m 2770 "$root/bootstrap/cache"
[[ ! -e $root/public/storage && ! -L $root/public/storage ]] || die 'Unexpected public storage link.'
ln -s ../storage/app/public "$root/public/storage"
install -d -o root -g cofrac2-app -m 0710 "$archive"
cp -p /etc/fstab "$runtime/fstab.before"
printf '\n# TechCalendar CRM data mounts\n%s %s none bind,nodev,nosuid,noexec,x-systemd.requires-mounts-for=%s 0 0\n%s %s none bind,ro,nodev,nosuid,noexec,x-systemd.requires-mounts-for=%s 0 0\n' \
    "$stage/app-storage" "$root/storage/app" "$volume" "$stage/archive" "$archive" "$volume" >>/etc/fstab
mount "$root/storage/app"
mount "$archive"
findmnt -nro OPTIONS "$archive" | grep -Eq '(^|,)ro(,|$)' || die 'Archive mount must be read-only.'
install -d -o root -g cofrac2-app -m 0750 /srv/cofrac2-runtime
install -o root -g cofrac2-app -m 0440 "$source/srv/cofrac2-runtime/documents.list0" /srv/cofrac2-runtime/documents.list0

for scope in cofrac2-mymar cofrac2-mymar-actions cofrac2-mymar-booking cofrac2-mymar-documents; do
    install -d -o root -g cofrac2-app -m 0750 "/etc/$scope"
    for file in "$work/mymar-client/$scope/"*; do
        [[ -f $file && ! -L $file ]] || die 'Unexpected MAR client file.'
        install -o root -g cofrac2-app -m 0640 "$file" "/etc/$scope/${file##*/}"
    done
done

openssl rand -hex 32 >"$runtime/db.production"
openssl rand -hex 32 >"$runtime/db.smoke"
{
    printf "CREATE USER 'cofrac2_vps'@'localhost' IDENTIFIED BY '%s';\n" "$(<"$runtime/db.production")"
    printf "CREATE USER 'cofrac2_vps_smoke'@'localhost' IDENTIFIED BY '%s';\n" "$(<"$runtime/db.smoke")"
    printf '%s\n' "GRANT SELECT, INSERT, UPDATE, DELETE ON cofrac2production.* TO 'cofrac2_vps'@'localhost';"
    printf '%s\n' "GRANT SELECT, INSERT, UPDATE, DELETE ON cofrac2_rehearsal.* TO 'cofrac2_vps_smoke'@'localhost';"
} | mysql --protocol=socket
php8.5 -f /dev/stdin -- "$root" "$source" "$runtime" <<'PHP'
<?php
[$root, $source, $runtime] = array_slice($argv, 1);
require $root.'/vendor/autoload.php';
$base = file_get_contents($source.'/var/www/cofrac2/.env');
$before = Dotenv\Dotenv::parse($base);
foreach (['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => 'https://cofrac.geniuscontrole.com',
    'DB_DATABASE' => 'cofrac2production', 'CRM_V2_ENABLED' => 'true', 'CRM_COLLECTED_DOCUMENTS_ROOT' => '/srv/cofrac2-document-archive/files/public/documents',
    'CRM_COLLECTED_DOCUMENTS_MANIFEST' => '/srv/cofrac2-runtime/documents.list0'] as $name => $expected) {
    if (($before[$name] ?? null) !== $expected) {
        fwrite(STDERR, 'Unexpected source environment key: '.$name.PHP_EOL);
        exit(1);
    }
}
$update = static function (string $contents, array $changes) use ($before): string {
    foreach ($changes as $name => $value) {
        $line = $name.'='.json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $pattern = '/^'.preg_quote($name, '/').'=.*$/m';
        $found = preg_match_all($pattern, $contents);
        if ($found > 1 || ($found === 0 && array_key_exists($name, $before))) exit(1);
        $contents = $found === 1 ? preg_replace_callback($pattern, fn () => $line, $contents) : rtrim($contents)."\n".$line."\n";
    }
    if (Dotenv\Dotenv::parse($contents) !== array_replace($before, $changes)) exit(1);
    return $contents;
};
$shared = ['DB_HOST' => 'localhost', 'DB_SOCKET' => '/run/mysqld/mysqld.sock', 'DB_URL' => ''];
$live = [...$shared, 'DB_USERNAME' => 'cofrac2_vps', 'DB_PASSWORD' => trim(file_get_contents($runtime.'/db.production'))];
$smoke = [...$shared, 'DB_DATABASE' => 'cofrac2_rehearsal', 'DB_USERNAME' => 'cofrac2_vps_smoke', 'DB_PASSWORD' => trim(file_get_contents($runtime.'/db.smoke')),
    'MAIL_MAILER' => 'array', 'MAIL_DELIVERY_ENABLED' => 'false', 'SMSFACTOR_ENABLED' => 'false', 'SMSFACTOR_MODE' => 'simulate',
    'CAPCEE_ENABLED' => 'false', 'BROADCAST_CONNECTION' => 'null'];
file_put_contents($runtime.'/production.env', $update($base, $live));
file_put_contents($runtime.'/smoke.env', $update($base, $smoke));
PHP
install -o root -g cofrac2-app -m 0640 "$runtime/smoke.env" "$root/.env"

install -d -o root -g root -m 0700 /etc/cofrac2 /etc/cofrac2-tls
install -o root -g root -m 0600 "$source/etc/cofrac2/php-fpm.conf" /etc/cofrac2/php-fpm.conf
install -d -o root -g root -m 0755 /var/lib/cofrac2-acme/.well-known/acme-challenge
for label in cofrac cofrac2; do
    domain="$label.geniuscontrole.com"
    if [[ $label = cofrac ]]; then origin="$source/etc/letsencrypt/live/$domain"; else origin="$source/var/lib/cofrac2-letsencrypt/live/$domain"; fi
    install -d -m 0700 "/etc/cofrac2-tls/$domain"
    install -m 0600 "$origin/fullchain.pem" "$origin/privkey.pem" "/etc/cofrac2-tls/$domain/"
    sed -e "s|/var/lib/cofrac2-letsencrypt/live/|/etc/cofrac2-tls/|g" \
        -e "s|cofrac2.geniuscontrole.com|$domain|g" \
        "$root/tools/deploy/apache-production-app.conf.example" > "$runtime/$domain.conf"
    if [[ $label = cofrac ]]; then
        sed -i '/^[[:space:]]*ServerName cofrac\.geniuscontrole\.com$/a\    ServerAlias www.cofrac.geniuscontrole.com' "$runtime/$domain.conf"
    fi
    install -m 0644 "$runtime/$domain.conf" "/etc/apache2/sites-available/$domain.conf"
done
install -m 0644 /etc/apache2/ports.conf "$runtime/ports.before"
printf 'Listen 127.0.0.1:80\nListen 127.0.0.1:443\n' > "$runtime/ports.private"
install -m 0644 "$runtime/ports.private" /etc/apache2/ports.conf
a2dissite 000-default
a2enmod ssl headers rewrite proxy proxy_fcgi proxy_http proxy_wstunnel
a2ensite cofrac.geniuscontrole.com cofrac2.geniuscontrole.com
for name in php-fpm queue report-exports reverb booking-recalls; do
    sed 's/php\(-fpm\)\?8\.4/php\18.5/g' "$root/tools/deploy/cofrac2-$name.service.example" > "$runtime/cofrac2-$name.service"
    install -m 0644 "$runtime/cofrac2-$name.service" /etc/systemd/system/
    if [[ $name = booking-recalls ]]; then
        install -m 0644 "$root/tools/deploy/cofrac2-$name.timer.example" "/etc/systemd/system/cofrac2-$name.timer"
    fi
done
for suffix in service timer; do
    sed -e 's/php8\.4/php8.5/g' -e 's/cofrac-mymar-http\.service/cofrac2-mar-link.service/g' \
        "$source/etc/systemd/system/cofrac2-mymar-observation.$suffix" > "$runtime/cofrac2-mymar-observation.$suffix"
    install -m 0644 "$runtime/cofrac2-mymar-observation.$suffix" /etc/systemd/system/
done
install -d -m 0755 /etc/systemd/system/cofrac2-php-fpm.service.d
printf '[Service]\nIPAddressDeny=any\nIPAddressAllow=127.0.0.1/32\n' > "$runtime/preview-network.conf"
install -m 0644 "$runtime/preview-network.conf" /etc/systemd/system/cofrac2-php-fpm.service.d/
systemd-analyze verify /etc/systemd/system/cofrac2-{php-fpm,queue,report-exports,reverb,booking-recalls,mymar-observation}.service
apache2ctl configtest
php-fpm8.5 --test --fpm-config /etc/cofrac2/php-fpm.conf
systemctl daemon-reload
cd "$root"
for cmd in package:discover config:cache route:cache view:cache; do
    runuser -u cofrac2-app -- env -i PATH="$PATH" HOME=/var/lib/cofrac2-app php8.5 artisan "$cmd" --no-interaction --no-ansi >> "$runtime/artisan-preview.log" 2>&1 || die "Laravel preparation failed: $cmd."
done
systemctl start cofrac2-php-fpm.service apache2.service 9>&-
for domain in cofrac.geniuscontrole.com cofrac2.geniuscontrole.com www.cofrac.geniuscontrole.com; do
    status=$(curl -sS --noproxy '*' --max-time 10 --resolve "$domain:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$domain/login")
    printf '%s private_http=%s\n' "$domain" "$status"
    [[ $status = 200 ]] || die 'Private login page failed.'
done
date -u +%FT%TZ > "$runtime/PREVIEW-READY"
printf 'Private preview ready. No public listeners, workers or DNS change.\n'

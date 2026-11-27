#!/usr/bin/env bash
set +x
set -Eeuo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
stop() { printf 'STOP : %s\n' "$1" >&2; exit 1; }
[ "${EUID:-$(id -u)}" = 0 ] && [ "$(hostname -s)" = ns365601 ] && [ "$#" = 2 ] \
  && [[ "$1" = --audit || "$1" = --apply ]] && [[ "$2" =~ ^[a-f0-9]{40}$ ]] || stop 'Mode et revision complete requis sur le serveur V2.'
APP=/var/www/cofrac2
STATE=/var/lib/cofrac2-production
PACKAGE=$(realpath "$(dirname "$0")")
[ "$(realpath "$APP")" = "$APP" ] && [ ! -L "$STATE" ] && [ "$(stat -c %u:%a "$STATE")" = 0:700 ] \
  && [ -f "$STATE/INTERNAL-SITE-OPEN.json" ] || stop 'V2 ouverte et etat prive requis.'
exec 8>"$STATE/two-lots-release.lock"
flock -n 8 || stop 'Un deploiement est en cours.'
exec 9>"$STATE/runtime-operation.lock"
flock -n 9 || stop 'Une operation runtime est en cours.'
git_app() { runuser -u cofrac2-deploy -- env HOME=/home/cofrac2-deploy GIT_OPTIONAL_LOCKS=0 git -C "$APP" "$@"; }
[ "$(git_app rev-parse HEAD)" = "$2" ] && [ -z "$(git_app status --porcelain)" ] || stop 'Revision attendue et arbre propre requis.'
php8.4 -r '$s=json_decode(file_get_contents($argv[1]),true,32,JSON_THROW_ON_ERROR);exit(($s["revision"]??null)===$argv[2]?0:1);' \
  "$STATE/RUNTIME-PREPARED.json" "$2" || stop 'Revision runtime differente.'
cd "$APP"
run_mobile() { runuser -u cofrac2-app -- env -i PATH="$PATH" HOME=/var/lib/cofrac2-app php8.4 "$APP/tools/deploy/configure-mobile-firebase.php" "$1"; }
if [ "$1" = --audit ]; then
  run_mobile --audit
  exit 0
fi
SOURCE="$PACKAGE/firebase-service-account.json"
[ -f "$SOURCE" ] && [ ! -L "$SOURCE" ] && [ "$(stat -c %a "$SOURCE")" = 600 ] || stop 'Fichier prive Firebase requis dans le paquet operateur.'
php8.4 -r '$s=json_decode(file_get_contents($argv[1]),true,16,JSON_THROW_ON_ERROR);exit(($s["project_id"]??null)==="techcalendar-f181d"&&($s["type"]??null)==="service_account"&&openssl_pkey_get_private($s["private_key"]??"")?0:1);' \
  "$SOURCE" 2>/dev/null || stop 'Fichier Firebase invalide.'
TARGET=/var/lib/cofrac2-app/firebase-service-account.json
[ ! -L "$TARGET" ] && [ "$(realpath /var/lib/cofrac2-app)" = /var/lib/cofrac2-app ] || stop 'Chemin prive indirect refuse.'
WORK=$(mktemp -d "$STATE/mobile-firebase-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXXXX")
run_mobile --snapshot > "$WORK/settings.encrypted.before.json"
[ ! -f "$TARGET" ] || cp -p "$TARGET" "$WORK/firebase.before.json"
install -o cofrac2-app -g cofrac2-app -m 0600 "$SOURCE" "$TARGET"
if [ -f "$PACKAGE/review-account.json" ] && [ ! -L "$PACKAGE/review-account.json" ]; then
  [ ! -L /var/lib/cofrac2-app/mobile-review-account.json ] || stop 'Fichier de demonstration indirect refuse.'
  install -o cofrac2-app -g cofrac2-app -m 0600 "$PACKAGE/review-account.json" /var/lib/cofrac2-app/mobile-review-account.json
fi
run_mobile --apply > "$WORK/result.json" 2> "$WORK/result.stderr" || stop "Configuration interrompue ; diagnostic prive : $WORK"
cat "$WORK/result.json"
runuser -u cofrac2-app -- env -i PATH="$PATH" HOME=/var/lib/cofrac2-app php8.4 "$APP/artisan" queue:restart --no-interaction --no-ansi
printf 'Configuration Firebase installee, redemarrage gracieux du worker demande. Aucun envoi de test.\nDiagnostic prive : %s\n' "$WORK"

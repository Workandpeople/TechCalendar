#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
stop() { printf 'STOP : %s\n' "$1" >&2; exit 1; }
[ "${EUID:-$(id -u)}" = 0 ] && [ "$(hostname -s)" = ns365601 ] && [ "$#" = 2 ] \
    && [[ "$1" = --audit || "$1" = --apply ]] && [[ "$2" =~ ^[a-f0-9]{40}$ ]] \
    || stop 'Usage : sudo bash sync-production-lot-dossiers.sh --audit|--apply REVISION sur le serveur V2.'
APP=/var/www/cofrac2
STATE=/var/lib/cofrac2-production
[ "$(realpath "$APP")" = "$APP" ] && [ ! -L "$STATE" ] && [ "$(stat -c %u:%a "$STATE")" = 0:700 ] \
    && [ -f "$STATE/INTERNAL-SITE-OPEN.json" ] || stop 'V2 ouverte et etat prive requis.'
exec 8>"$STATE/two-lots-release.lock"
flock -n 8 || stop 'Un deploiement est en cours.'
exec 9>"$STATE/runtime-operation.lock"
flock -n 9 || stop 'Une operation runtime est en cours.'
git_app() { runuser -u cofrac2-deploy -- env HOME=/home/cofrac2-deploy GIT_OPTIONAL_LOCKS=0 git -C "$APP" "$@"; }
[ "$(git_app rev-parse HEAD)" = "$2" ] && [ -z "$(git_app status --porcelain)" ] || stop 'Revision V2 propre et attendue requise.'
php8.4 -r '$r=json_decode(file_get_contents($argv[1]),true,32,JSON_THROW_ON_ERROR);if(($r["revision"]??null)!==$argv[2])exit(1);' \
    "$STATE/RUNTIME-PREPARED.json" "$2" || stop 'Revision runtime differente.'
WORK=$(mktemp -d "$STATE/lot-dossiers-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXXXX")
printf 'Diagnostic prive : %s\n' "$WORK"
mode=()
[ "$1" != --apply ] || mode=(--apply)
after=0
unresolved=0
for ((batch=1; batch<=2000; batch++)); do
    runuser -u cofrac2-app -- env -i PATH="$PATH" HOME=/var/lib/cofrac2-app \
        php8.4 "$APP/artisan" lots:sync-dossiers "${mode[@]}" --after-id="$after" --limit=500 --no-interaction --no-ansi \
        > "$WORK/batch-$batch.json" 2> "$WORK/batch-$batch.stderr" \
        || stop 'Reprise interrompue. Consulter le diagnostic prive ; ne pas recreer les lots.'
    read -r next full skipped < <(php8.4 -r '
        $r=json_decode(file_get_contents($argv[1]),true,32,JSON_THROW_ON_ERROR);
        if(!is_int($r["next_after_id"]??null)||!is_bool($r["batch_full"]??null)||!is_int($r["skipped_unresolved"]??null)
            ||($r["messages_sent"]??null)!==false||($r["external_requests"]??null)!==false)exit(1);
        echo $r["next_after_id"]." ".($r["batch_full"]?1:0)." ".$r["skipped_unresolved"]."\n";
    ' "$WORK/batch-$batch.json") || stop 'Resultat de reprise non reconnu.'
    cat "$WORK/batch-$batch.json"
    unresolved=$((unresolved + skipped))
    if [ "$full" = 0 ]; then
        printf 'Reprise terminee. Aucun RDV deplace, aucun envoi Global+, mail ou SMS.\n'
        if [ "$unresolved" -gt 0 ]; then
            printf 'ATTENTION : %s ligne(s) conservee(s) sans rapprochement automatique ; verification manuelle requise.\n' "$unresolved"
        fi
        exit 0
    fi
    [[ "$next" =~ ^[0-9]+$ ]] && [ "$next" -gt "$after" ] || stop 'Curseur non progressif.'
    after=$next
done
stop 'Limite de lots techniques atteinte ; reprendre apres verification du diagnostic.'

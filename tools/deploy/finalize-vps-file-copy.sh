#!/usr/bin/env bash
set -euo pipefail
umask 077
export LC_ALL=C PATH=/usr/sbin:/usr/bin:/sbin:/bin

work=/var/lib/cofrac2-vps-migration
volume=/srv/cofrac2-data
die() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# = 0 && $EUID = 0 && $(hostname -s) = vps-b1a25297 ]] || die 'Run only on the private migration VPS.'
[[ $(findmnt -nro TARGET -T "$volume") = "$volume" && $(stat -c '%U:%a' "$volume") = root:700 ]] || die 'Private data volume not mounted.'
[[ $(realpath -e "$work") = "$work" && $(stat -c '%U:%a' "$work") = root:700 ]] || die 'Unexpected migration directory.'
exec 9>"$work/finalize-files.lock"
flock -n 9 || die 'File finalization already running.'

mark() {
    printf '%s %s\n' "$(date -u +%FT%TZ)" "$*" > "$work/final-files.state"
}
still_frozen() {
    local host code
    for host in cofrac.geniuscontrole.com cofrac2.geniuscontrole.com mymar.geniuscontrole.com; do
        code=$(curl --noproxy '*' -sS -o /dev/null --max-time 10 --resolve "$host:443:46.105.110.76" -w '%{http_code}' "https://$host/login")
        [[ $code = 503 ]] || die "Origin site $host is no longer frozen."
    done
}

result=failed
trap 'mark "$result"' EXIT
mark waiting_for_first_copy
until grep -Eq '^[^ ]+ complete_preliminary_only$' "$work/precopy.state"; do
    systemctl is-active --quiet cofrac2-vps-precopy.service || die 'The preliminary file copy did not finish.'
    sleep 30
done
[[ -s $volume/final-crm/VERIFIED-DB-IMPORT ]] || die 'The final database import has not been verified.'
quarantine=$(mktemp -d "$volume/sync-previous-XXXXXXXX")
for scope in app-storage archive; do
    still_frozen
    mark "catching_up $scope"
    target="$volume/precopy/$scope"
    [[ $(realpath -e "$target") = "$target" && -d $target ]] || die 'Unexpected staging target.'
    transport="ssh -F /dev/null -T -i $work/key-$scope -o UserKnownHostsFile=$work/source_known_hosts -o GlobalKnownHostsFile=/dev/null -o HostKeyAlgorithms=ssh-ed25519 -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o BatchMode=yes -o ConnectTimeout=15 -o ServerAliveInterval=20 -o ServerAliveCountMax=3"
    options=(-aHAXx --numeric-ids --safe-links --timeout=90 -e "$transport")
    rsync "${options[@]}" --partial-dir=.cofrac2-rsync-partial --backup --backup-dir="$quarantine/$scope" \
        --bwlimit=16m --info=stats2,name0 ubuntu@46.105.110.76:/ "$target/" > "$work/final-$scope.log" 2>&1
    mark "verifying $scope"
    rsync "${options[@]}" --dry-run --delete --itemize-changes --out-format='%i' \
        ubuntu@46.105.110.76:/ "$target/" > "$work/verify-$scope.diff" 2> "$work/verify-$scope.log"
    differences=$(wc -l < "$work/verify-$scope.diff")
    [[ $differences = 0 ]] || die "File verification found $differences differences in $scope; nothing was deleted."
done
still_frozen
result=files_verified_database_imported_dns_unchanged

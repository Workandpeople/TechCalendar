#!/usr/bin/env bash
set -euo pipefail
umask 077
export LC_ALL=C PATH=/usr/sbin:/usr/bin:/sbin:/bin

die() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $# = 0 && $EUID = 0 ]] || die 'Run only on the two migration hosts as root.'
exec 9>/run/lock/cofrac2-mar-link.lock
flock -n 9 || die 'Another tunnel setup is in progress.'

case $(hostname -s) in
    ns365601)
        [[ $(ss -H -ltn 'sport = :19849' | awk '{print $4}') = 127.0.0.1:19849 ]] || die 'Source document relay is not private and ready.'
        sshd=/etc/ssh/sshd_config.d/60-cofrac2-mar-link.conf
        keys=/etc/ssh/cofrac2-mar-link/authorized_keys
        before=$(mktemp -d /var/lib/cofrac2-production/mar-link-extend-XXXXXXXX)
        for file in "$sshd" "$keys"; do
            [[ $(realpath -e "$file") = "$file" && $(stat -c '%U:%a' "$file") = root:644 ]] || die 'Missing original tunnel restriction.'
        done
        grep -Fqx '    PermitOpen 127.0.0.1:19846 127.0.0.1:19847 127.0.0.1:19848' "$sshd" || die 'Unexpected allowlist.'
        [[ $(wc -l < "$keys") = 1 ]] || die 'Unexpected SSH key count.'
        grep -Eq '^restrict,port-forwarding,from="51\.79\.157\.255",permitopen="127\.0\.0\.1:19846",permitopen="127\.0\.0\.1:19847",permitopen="127\.0\.0\.1:19848" ssh-ed25519 ' "$keys" || die 'Unexpected key allowlist.'
        install -m 0600 "$sshd" "$before/sshd.conf"
        install -m 0600 "$keys" "$before/keys"
        /usr/sbin/sshd -T -C user=ubuntu,host=51.79.157.255,addr=51.79.157.255 > "$before/admin"
        sed 's/127\.0\.0\.1:19848$/& 127.0.0.1:19849/' "$sshd" > "$before/sshd.new"
        sed 's/permitopen="127\.0\.0\.1:19848"/&,permitopen="127.0.0.1:19849"/' "$keys" > "$before/keys.new"
        committed=0
        rollback() {
            if [[ $committed = 0 ]]; then
                install -o root -g root -m 0644 "$before/keys" "$keys"
                install -o root -g root -m 0644 "$before/sshd.conf" "$sshd"
                /usr/sbin/sshd -t && systemctl reload ssh.service
            fi
        }
        trap rollback EXIT
        install -o root -g root -m 0644 "$before/keys.new" "$keys"
        install -o root -g root -m 0644 "$before/sshd.new" "$sshd"
        /usr/sbin/sshd -t
        /usr/sbin/sshd -T -C user=ubuntu,host=51.79.157.255,addr=51.79.157.255 > "$before/admin.new"
        cmp -s "$before/admin" "$before/admin.new" || die 'Admin SSH settings would change.'
        effective=$(/usr/sbin/sshd -T -C user=cofrac2-mar-link,host=51.79.157.255,addr=51.79.157.255)
        for line in 'maxsessions 0' 'allowtcpforwarding local' 'permitlisten none' \
            'permitopen 127.0.0.1:19846 127.0.0.1:19847 127.0.0.1:19848 127.0.0.1:19849'; do
            grep -Fqx "$line" <<< "$effective" || die 'Effective restriction mismatch.'
        done
        systemctl reload ssh.service
        systemctl is-active --quiet ssh.service
        committed=1
        printf 'Only the private document port was added to the origin SSH allowlist.\n'
        ;;
    vps-b1a25297)
        unit=cofrac2-mar-link.service
        original=/etc/systemd/system/$unit
        dir="$original.d"
        [[ ! -e $dir && ! -L $dir && $(realpath -e "$original") = "$original" && $(stat -c '%U:%a' "$original") = root:644 ]] || die 'Unexpected VPS tunnel unit.'
        systemctl is-active --quiet "$unit"
        [[ -z $(ss -H -ltn 'sport = :19849') ]] || die 'VPS document port is occupied.'
        command=$(sed -n 's/^ExecStart=//p' "$original")
        expected='-L 127.0.0.1:19848:127.0.0.1:19848 cofrac2-mar-link@46.105.110.76'
        [[ $command = '/usr/bin/ssh -F /dev/null -4NT '*"$expected" && $command != *$'\n'* && $command != *19849* ]] || die 'Unexpected VPS tunnel command.'
        install -d -o root -g root -m 0755 "$dir"
        committed=0
        rollback() {
            if [[ $committed = 0 ]]; then
                if [[ -f $dir/documents.conf ]]; then rm -- "$dir/documents.conf"; fi
                systemctl daemon-reload && systemctl restart "$unit" 9>&-
            fi
        }
        trap rollback EXIT
        printf '[Service]\nExecStart=\nExecStart=%s -L 127.0.0.1:19849:127.0.0.1:19849 cofrac2-mar-link@46.105.110.76\n' "${command% cofrac2-mar-link@46.105.110.76}" > "$dir/documents.conf"
        chmod 0644 "$dir/documents.conf"
        systemd-analyze verify "$original"
        systemctl daemon-reload
        systemctl restart "$unit" 9>&-
        for port in 19846 19847 19848 19849; do
            for (( attempt=0; attempt<12; attempt++ )); do
                if [[ $(ss -H -ltn "sport = :$port" | awk '{print $4}') = "127.0.0.1:$port" ]]; then break; fi
                sleep 1
            done
            [[ $(ss -H -ltn "sport = :$port" | awk '{print $4}') = "127.0.0.1:$port" ]] || die "Port $port did not start on loopback."
        done
        [[ $(curl -sS --noproxy '*' --max-time 7 -o /dev/null -w '%{http_code}' http://127.0.0.1:19849/v1/documents/1/1) = 403 ]] || die 'Document relay not reachable over tunnel.'
        committed=1
        printf 'All four private ports listen on VPS loopback.\n'
        ;;
    *) die 'Unexpected host.' ;;
esac

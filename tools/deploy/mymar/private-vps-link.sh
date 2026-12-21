#!/usr/bin/env bash
# Dedicated forward-only transport. No MYMAR unit, database, or gateway config is changed.
set -euo pipefail
umask 077
export LC_ALL=C PATH=/usr/sbin:/usr/bin:/sbin:/bin

account=cofrac2-mar-link
origin=46.105.110.76
vps=51.79.157.255
ports=(19846 19847 19848)
machine=$(hostname -s)
phase=${1:-}
die() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ ${EUID:-$(id -u)} = 0 ]] || die 'Run as root.'
case "$phase:$machine:$#" in
    origin:ns365601:2|vps-prepare:vps-b1a25297:1|vps-start:vps-b1a25297:1) ;;
    *) die 'Unexpected phase, host, or argument count.' ;;
esac
exec 9>/run/lock/cofrac2-mar-link.lock
flock -n 9 || die 'Another tunnel setup is in progress.'

ensure_account() {
    if ! getent passwd "$account" >/dev/null; then
        useradd --system --user-group --home-dir /nonexistent --no-create-home --shell /usr/sbin/nologin "$account"
    fi
    [[ $(getent passwd "$account" | cut -d: -f6-7) = '/nonexistent:/usr/sbin/nologin' ]] || die 'Unexpected account profile.'
    [[ $(passwd -S "$account" | awk '{print $2}') = L || $(passwd -S "$account" | awk '{print $2}') = LK ]] || die 'The tunnel account must not have a usable password.'
}

if [[ $phase = origin ]]; then
    pub=$2
    [[ $pub =~ ^ssh-ed25519\ [A-Za-z0-9+/]+={0,2}\ cofrac2-mar-link-vps-b1a25297$ ]] || die 'Unexpected public key.'
    config=/etc/ssh/sshd_config.d/60-cofrac2-mar-link.conf
    credentials=/etc/ssh/cofrac2-mar-link
    [[ ! -e $config && ! -L $config && ! -e $credentials && ! -L $credentials ]] || die 'A tunnel configuration already exists.'
    systemctl is-active --quiet ssh.service || die 'Source SSH service is not active.'
    /usr/sbin/sshd -t
    before=$(mktemp -d)
    installed=0
    reload_attempted=0
    committed=0
    cleanup() {
        if [[ $committed = 0 && $installed = 1 ]]; then
            rm -- "$config"
            if [[ $reload_attempted = 1 ]]; then
                /usr/sbin/sshd -t && systemctl reload ssh.service || printf 'Check SSH configuration in the existing admin session.\n' >&2
            fi
        fi
        rm -f -- "$before/before" "$before/after" "$before/config"
        rmdir -- "$before"
    }
    trap cleanup EXIT
    /usr/sbin/sshd -T -C "user=ubuntu,host=$vps,addr=$vps" > "$before/before"
    ensure_account
    install -d -o root -g root -m 0755 "$credentials"
    printf 'restrict,port-forwarding,from="%s",permitopen="127.0.0.1:19846",permitopen="127.0.0.1:19847",permitopen="127.0.0.1:19848" %s\n' "$vps" "$pub" > "$credentials/authorized_keys"
    chmod 0644 "$credentials/authorized_keys"
    ssh-keygen -lf "$credentials/authorized_keys"
    cat > "$before/config" <<'SSH_CONFIG'
Match User cofrac2-mar-link
    AuthenticationMethods publickey
    PubkeyAuthentication yes
    PasswordAuthentication no
    KbdInteractiveAuthentication no
    AuthorizedKeysFile /etc/ssh/cofrac2-mar-link/authorized_keys
    AllowTcpForwarding local
    PermitOpen 127.0.0.1:19846 127.0.0.1:19847 127.0.0.1:19848
    PermitListen none
    AllowStreamLocalForwarding no
    AllowAgentForwarding no
    X11Forwarding no
    PermitTTY no
    MaxSessions 0
Match all
SSH_CONFIG
    install -o root -g root -m 0644 "$before/config" "$config"
    installed=1
    /usr/sbin/sshd -t
    /usr/sbin/sshd -T -C "user=ubuntu,host=$vps,addr=$vps" > "$before/after"
    cmp -s "$before/before" "$before/after" || die 'Existing admin SSH settings changed.'
    effective=$(/usr/sbin/sshd -T -C "user=$account,host=$vps,addr=$vps")
    for requirement in 'authenticationmethods publickey' 'passwordauthentication no' 'allowtcpforwarding local' \
        'allowstreamlocalforwarding no' 'permitlisten none' 'maxsessions 0' \
        'permitopen 127.0.0.1:19846 127.0.0.1:19847 127.0.0.1:19848'; do
        grep -Fqx "$requirement" <<<"$effective" || die "Unexpected effective setting: $requirement"
    done
    reload_attempted=1
    systemctl reload ssh.service
    systemctl is-active --quiet ssh.service
    committed=1
    printf 'Origin forward-only SSH account is ready. MYMAR was not restarted.\n'
    exit 0
fi

credentials=/etc/cofrac2-mar-link
if [[ $phase = vps-prepare ]]; then
    ensure_account
    [[ ! -e $credentials && ! -L $credentials ]] || die 'VPS tunnel credentials already exist.'
    install -d -o root -g "$account" -m 0750 "$credentials"
    ssh-keygen -q -t ed25519 -N '' -C "$account-$machine" -f "$credentials/id_ed25519"
    chown "$account:$account" "$credentials/id_ed25519"
    chmod 0600 "$credentials/id_ed25519"
    printf '%s\n' '46.105.110.76 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOIoh8JEfN04BC2ryCpPoW7fFrPrl6kKieSm9nmK4Nzq' > "$credentials/known_hosts"
    chmod 0644 "$credentials/known_hosts"
    cat "$credentials/id_ed25519.pub"
    exit 0
fi

service=/etc/systemd/system/cofrac2-mar-link.service
[[ ! -e $service && ! -L $service ]] || die 'VPS tunnel service already exists.'
[[ $(stat -c '%U:%a' "$credentials/id_ed25519") = "$account:600" ]] || die 'Unexpected key ownership.'
[[ $(ssh-keygen -lf "$credentials/known_hosts" | awk '{print $2}') = 'SHA256:I+R08IG0/HZ4BOUL6IdPA//qLn7pzF+3dPlfPkW6vcw' ]] || die 'Origin host pin differs.'
for port in "${ports[@]}"; do
    [[ -z $(ss -H -ltn "sport = :$port") ]] || die "Port $port already occupied."
done
cat > "$service" <<'SYSTEMD'
[Unit]
Description=Cofrac private MYMAR transport
Wants=network-online.target
After=network-online.target
StartLimitIntervalSec=0

[Service]
User=cofrac2-mar-link
Group=cofrac2-mar-link
ExecStart=/usr/bin/ssh -F /dev/null -4NT -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=/etc/cofrac2-mar-link/known_hosts -o GlobalKnownHostsFile=/dev/null -o HostKeyAlgorithms=ssh-ed25519 -o ExitOnForwardFailure=yes -o ConnectTimeout=12 -o ServerAliveInterval=20 -o ServerAliveCountMax=3 -i /etc/cofrac2-mar-link/id_ed25519 -L 127.0.0.1:19846:127.0.0.1:19846 -L 127.0.0.1:19847:127.0.0.1:19847 -L 127.0.0.1:19848:127.0.0.1:19848 cofrac2-mar-link@46.105.110.76
Restart=always
RestartSec=10
NoNewPrivileges=yes
UMask=0077
PrivateTmp=yes
ProtectSystem=strict
ProtectHome=yes
ProtectKernelTunables=yes
ProtectControlGroups=yes
RestrictAddressFamilies=AF_UNIX AF_INET
IPAddressDeny=any
IPAddressAllow=127.0.0.0/8 46.105.110.76/32

[Install]
WantedBy=multi-user.target
SYSTEMD
chmod 0644 "$service"
systemd-analyze verify "$service"
systemctl daemon-reload
systemctl start cofrac2-mar-link.service 9>&-
for port in "${ports[@]}"; do
    for ((attempt=0; attempt<12; attempt++)); do
        if [[ $(ss -H -ltn "sport = :$port" | awk '{print $4}') = "127.0.0.1:$port" ]]; then break; fi
        sleep 1
    done
    if [[ $(ss -H -ltn "sport = :$port" | awk '{print $4}') != "127.0.0.1:$port" ]]; then
        systemctl stop cofrac2-mar-link.service
        die "Listener $port did not start on loopback."
    fi
done
systemctl enable cofrac2-mar-link.service
printf 'All three ports are reachable on VPS loopback only.\n'

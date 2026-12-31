#!/bin/sh
# XC_DM v097: SSH brute-force protection on a MAIN or load balancer, set up by
# the installers (the MAIN installer, and MAIN when it installs a node).
#
#   sh install_fail2ban.sh <address> [<address> ...]
#
# Installs fail2ban with one jail, sshd: 3 failed SSH logins from one address
# within a day = banned for good, until unbanned by hand:
#   fail2ban-client set sshd unbanip <ip>
# The addresses given (this panel's servers, the machine that ran the install)
# are never banned, nor are those an earlier run listed: a re-run adds to the
# list and never takes an address off it. Bans are kept across restarts.
# Run as root. Prints one line; exits non-zero only when fail2ban could not be
# installed.

JAIL=/etc/fail2ban/jail.d/xcdm-sshd.local
DBCONF=/etc/fail2ban/fail2ban.d/xcdm-db.local

IGNORE="127.0.0.1/8 ::1"
add_ignore() {
	case "$1" in
		"" | *[!0-9a-fA-F.:/]*) return ;;   # an address or a range, nothing else
	esac
	case " $IGNORE " in
		*" $1 "*) ;;
		*) IGNORE="$IGNORE $1" ;;
	esac
}
if [ -f "$JAIL" ]; then
	for a in $(sed -n 's/^[[:space:]]*ignoreip[[:space:]]*=//p' "$JAIL"); do
		add_ignore "$a"
	done
fi
for a in "$@"; do
	add_ignore "$a"
done

if ! command -v fail2ban-server >/dev/null 2>&1; then
	PKGS=fail2ban
	[ -d /run/systemd/system ] && PKGS="fail2ban python3-systemd"
	command -v nft >/dev/null 2>&1 || command -v iptables >/dev/null 2>&1 || PKGS="$PKGS nftables"
	if ! DEBIAN_FRONTEND=noninteractive apt-get -yq install $PKGS >/dev/null 2>&1; then
		echo "fail2ban: could not be installed (apt-get install $PKGS)"
		exit 1
	fi
fi

if command -v nft >/dev/null 2>&1; then
	BAN=nftables-multiport
	BANALL=nftables-allports
else
	BAN=iptables-multiport
	BANALL=iptables-allports
fi
if [ -d /run/systemd/system ]; then
	BACKEND="backend = systemd"
else
	BACKEND="backend = auto
logpath = /var/log/auth.log"
fi

mkdir -p /etc/fail2ban/jail.d /etc/fail2ban/fail2ban.d
[ -f "$JAIL" ] && cp -p "$JAIL" "$JAIL.bak"
cat > "$JAIL" <<EOF
# XC_DM: SSH brute-force protection, permanent bans (bin/install/install_fail2ban.sh).
# 3 failed SSH logins from one address within a day = banned for good,
# until unbanned by hand:  fail2ban-client set sshd unbanip <ip>
# The addresses in ignoreip are never banned.
[DEFAULT]
ignoreip = $IGNORE
bantime = -1
findtime = 1d
maxretry = 3
banaction = $BAN
banaction_allports = $BANALL

[sshd]
enabled = true
$BACKEND
mode = aggressive
EOF
chmod 644 "$JAIL"
printf '[DEFAULT]\ndbpurgeage = 3650d\n' > "$DBCONF"

if [ -d /run/systemd/system ]; then
	systemctl enable fail2ban >/dev/null 2>&1
	systemctl restart fail2ban >/dev/null 2>&1
else
	update-rc.d fail2ban defaults >/dev/null 2>&1
	service fail2ban restart >/dev/null 2>&1
fi
sleep 2
if fail2ban-client status sshd >/dev/null 2>&1; then
	echo "fail2ban: sshd jail on (never banned: $(echo "$IGNORE" | wc -w) addresses)"
else
	# A jail that does not start must not stay half-set: the old file comes back.
	[ -f "$JAIL.bak" ] && mv "$JAIL.bak" "$JAIL" || rm -f "$JAIL"
	systemctl restart fail2ban >/dev/null 2>&1 || service fail2ban restart >/dev/null 2>&1
	echo "fail2ban: installed, but the sshd jail did not start; see journalctl -u fail2ban"
	exit 0
fi
rm -f "$JAIL.bak"
exit 0

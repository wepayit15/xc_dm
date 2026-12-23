#!/usr/bin/python3
# XC_VM 2.7.4 self-hosted installer for Ubuntu 24.04.
# Derived from the XC_VM installer (Vateron Media, AGPL-3.0); modified to install
# entirely from the bundled payload. Only Ubuntu's own apt repositories are used.
import argparse
import io
import os
import random
import shutil
import subprocess
import sys
import tarfile
import time

if sys.version_info.major != 3:
    print("Please run with python3.")
    sys.exit(1)

BUILD_LABEL = "selfhosted-v002"
UBUNTU24_PACKAGES = [
        "iproute2",
        "net-tools",
        "dirmngr",
        "gpg-agent",
        "software-properties-common",
        "libcurl4t64",
        "wget",
        "unzip",
        "zip",
        "xz-utils",
        "cron",
        "git",
        "sysstat",
        "perl",
        "gawk",
        "socat",
        "libxml2-dev",
        "libxslt1-dev",
        "libonig5",
        "libonig-dev",
        "zlib1g-dev",
        "libssl-dev",
        "pkg-config",
        "autoconf",
        "automake",
        "alsa-utils",
        "v4l-utils",
        "e2fsprogs",
        "certbot",
        "python3-certbot",
        "ufw",
        "libssh2-1t64",
        "libssh2-1-dev",
        "mariadb-server",
        "mariadb-client",
        "mariadb-common",
        "libjpeg-dev",
        "libpng-dev",
        "libharfbuzz-dev",
        "libfribidi-dev",
        "libgeoip1t64",
        "geoip-bin",
        "libsodium23",
        "cpufrequtils",
        "mcrypt",
        "libogg0",
        "libnuma1",
        "ipset",
    ]

rMySQLCnfTemplate = """\
# XC_VM
[client]
port                            = 3306

[mysqld_safe]
nice                            = 0

[mysqld]
user                            = mysql
port                            = 3306
basedir                         = /usr
datadir                         = /var/lib/mysql
tmpdir                          = /tmp
lc-messages-dir                 = /usr/share/mysql
skip-external-locking
skip-name-resolve
bind-address                    = *

# MyISAM
key_buffer_size                 = {{KEY_BUFFER}}M
myisam_sort_buffer_size         = 4M
myisam-recover-options          = BACKUP
max_length_for_sort_data        = 4096

# Connections
max_connections                 = {{MAX_CONNECTIONS}}
back_log                        = {{BACK_LOG}}
max_connect_errors              = 1000

# Packet and cache
max_allowed_packet              = 16M
open_files_limit                = 2048
innodb_open_files               = 1024
table_open_cache                = 1024
table_definition_cache          = 1024

# Temp tables
tmp_table_size                  = {{TMP_TABLE_SIZE}}M
max_heap_table_size             = {{TMP_TABLE_SIZE}}M

# InnoDB
innodb_buffer_pool_size         = {{BUFFER_POOL_SIZE}}
innodb_buffer_pool_instances    = {{BUFFER_POOL_INSTANCES}}
innodb_read_io_threads          = 4
innodb_write_io_threads         = 4
innodb_flush_log_at_trx_commit  = 1
innodb_flush_method             = O_DIRECT
innodb_file_per_table           = 1
innodb_io_capacity              = 1000
innodb_table_locks              = 1
innodb_lock_wait_timeout        = 30

# Logging
expire_logs_days                = 7
max_binlog_size                 = 64M

# Query cache - disabled
query_cache_limit               = 0
query_cache_size                = 0
query_cache_type                = 0

performance_schema              = 0

sql_mode                        = "NO_ENGINE_SUBSTITUTION"

[mariadb]
thread_cache_size               = {{THREAD_CACHE}}
thread_handling                 = pool-of-threads
thread_pool_size                = 4
thread_pool_idle_timeout        = 20
thread_pool_max_threads         = {{THREAD_POOL_MAX_THREADS}}

[mysqldump]
quick
quote-names
max_allowed_packet              = 16M

[mysql]

[isamchk]
key_buffer_size                 = 8M"""
rConfig = """\
; XC_VM Configuration
; -----------------
; To change your username or password, modify BOTH
; below and XC_VM will read and re-encrypt them.

[XC_VM]
hostname    =   "127.0.0.1"
database    =   "xc_vm"
port        =   3306
server_id   =   1

[Encrypted]
username    =   "%s"
password    =   "%s"
"""
rSysCtl = """\
# XC_VM

net.ipv4.tcp_congestion_control = bbr
net.core.default_qdisc = fq
net.ipv4.tcp_rmem = 8192 87380 134217728
net.ipv4.udp_rmem_min = 16384
net.core.rmem_default = 262144
net.core.rmem_max = 268435456
net.ipv4.tcp_wmem = 8192 65536 134217728
net.ipv4.udp_wmem_min = 16384
net.core.wmem_default = 262144
net.core.wmem_max = 268435456
net.core.somaxconn = 1000000
net.core.netdev_max_backlog = 250000
net.core.optmem_max = 65535
net.ipv4.tcp_max_tw_buckets = 1440000
net.ipv4.tcp_max_orphans = 16384
net.ipv4.ip_local_port_range = 2000 65000
net.ipv4.tcp_no_metrics_save = 1
net.ipv4.tcp_slow_start_after_idle = 0
net.ipv4.tcp_fin_timeout = 15
net.ipv4.tcp_keepalive_time = 300
net.ipv4.tcp_keepalive_probes = 5
net.ipv4.tcp_keepalive_intvl = 15
fs.file-max=20970800
fs.nr_open=20970800
fs.aio-max-nr=20970800
net.ipv4.tcp_timestamps = 1
net.ipv4.tcp_window_scaling = 1
net.ipv4.tcp_mtu_probing = 1
net.ipv4.route.flush = 1
net.ipv6.route.flush = 1"""
rSystemd = """\
[Unit]
SourcePath=/home/xc_vm/service
Description=XC_VM Service
After=network.target
StartLimitIntervalSec=0

[Service]
Type=simple
User=root
Restart=always
RestartSec=1
LimitNOFILE=655350
TimeoutStopSec=30
KillMode=mixed
ExecStart=/bin/bash /home/xc_vm/service start
ExecStop=/bin/bash /home/xc_vm/service stop
ExecReload=/bin/bash /home/xc_vm/service restart

[Install]
WantedBy=multi-user.target"""
rConfigPath = "/home/xc_vm/config/config.ini"

class col:
    HEADER = "\033[95m"
    OKBLUE = "\033[94m"
    OKGREEN = "\033[92m"
    WARNING = "\033[93m"
    FAIL = "\033[91m"
    ENDC = "\033[0m"
    BOLD = "\033[1m"
    UNDERLINE = "\033[4m"




def run_command(cmd, shell=True, capture_output=False):
    """Run shell command with error handling"""
    try:
        if capture_output:
            result = subprocess.run(cmd, shell=shell, capture_output=True, text=True)
            return result.returncode, result.stdout, result.stderr
        else:
            result = subprocess.run(cmd, shell=shell)
            return result.returncode, None, None
    except Exception as e:
        return 1, None, str(e)


def check_root():
    if os.geteuid() != 0:
        printc("This installer must be run as root.", col.FAIL)
        sys.exit(1)


def printc(rText, rColour=col.OKBLUE, rPadding=0):
    rLeft = int(30 - (len(rText) / 2))
    rRight = 60 - rLeft - len(rText)
    print(
        "%s |--------------------------------------------------------------| %s"
        % (rColour, col.ENDC)
    )
    for i in range(rPadding):
        print(
            "%s |                                                              | %s"
            % (rColour, col.ENDC)
        )
    print("%s | %s%s%s | %s" % (rColour, " " * rLeft, rText, " " * rRight, col.ENDC))
    for i in range(rPadding):
        print(
            "%s |                                                              | %s"
            % (rColour, col.ENDC)
        )
    print(
        "%s |--------------------------------------------------------------| %s"
        % (rColour, col.ENDC)
    )
    print(" ")


def _safe_tar_members(tar, dest):
    """Filter tar members to prevent path traversal attacks (CVE-2007-4559)"""
    dest = os.path.realpath(dest)
    for member in tar.getmembers():
        member_path = os.path.realpath(os.path.join(dest, member.name))
        if not member_path.startswith(dest + os.sep) and member_path != dest:
            printc(f"Skipping unsafe tar member: {member.name}", col.WARNING)
            continue
        yield member


def secure_mariadb_installation(root_password, dist_info=None):
    """Secure MariaDB installation with root password (from bash script)"""
    printc("Securing MariaDB installation", col.OKBLUE)

    # Check if MariaDB is running
    ret, out, err = svc("is-active", "mariadb")

    if ret != 0:
        printc("Starting MariaDB service", col.OKBLUE)
        svc("start", "mariadb")
        time.sleep(5)

    # Get MariaDB version to determine syntax
    printc("Checking MariaDB version...", col.OKBLUE)
    version_cmd = "mariadb --version 2>/dev/null | head -n 1 || mysql --version 2>/dev/null | head -n 1"
    ret, out, err = run_command(version_cmd, capture_output=True)

    mariadb_version = out.strip() if out else ""
    is_mariadb_103 = (
        "10.3" in mariadb_version
        or "5.7" in mariadb_version
        or "5.6" in mariadb_version
    )

    if is_mariadb_103:
        printc("MariaDB 10.3 detected, using legacy password syntax", col.OKBLUE)
    else:
        printc("MariaDB 11.x detected, using modern password syntax", col.OKBLUE)

    # Determine authentication plugin
    printc("Checking MariaDB authentication plugin...", col.OKBLUE)
    auth_cmd = "mariadb -u root -e \"SELECT plugin FROM mysql.user WHERE User='root' AND Host='localhost';\" 2>/dev/null | tail -n +2"
    ret, out, err = run_command(auth_cmd, capture_output=True)

    auth_plugin = out.strip() if out else ""

    if ret == 0 and auth_plugin == "unix_socket":
        printc(
            "Using unix_socket authentication, converting to password...", col.OKBLUE
        )
        # Convert from unix_socket to password authentication with version-specific syntax
        if is_mariadb_103:
            # MariaDB 10.3 and older syntax
            sql_commands = [
                "FLUSH PRIVILEGES;",
                f"SET PASSWORD FOR 'root'@'localhost' = PASSWORD('{root_password}');",
                "DELETE FROM mysql.user WHERE User='';",
                "DELETE FROM mysql.user WHERE User='root' AND Host NOT IN ('localhost', '127.0.0.1', '::1');",
                "DROP DATABASE IF EXISTS test;",
                "DELETE FROM mysql.db WHERE Db='test' OR Db='test\\\\_%';",
                "FLUSH PRIVILEGES;",
            ]
        else:
            # MariaDB 10.4+ and MariaDB 11.x syntax
            sql_commands = [
                "FLUSH PRIVILEGES;",
                f"ALTER USER 'root'@'localhost' IDENTIFIED VIA mysql_native_password USING PASSWORD('{root_password}');",
                "DELETE FROM mysql.user WHERE User='';",
                "DELETE FROM mysql.user WHERE User='root' AND Host NOT IN ('localhost', '127.0.0.1', '::1');",
                "DROP DATABASE IF EXISTS test;",
                "DELETE FROM mysql.db WHERE Db='test' OR Db='test\\\\_%';",
                "FLUSH PRIVILEGES;",
            ]

        for sql in sql_commands:
            if is_mariadb_103 and "SET PASSWORD" in sql:
                # Special handling for SET PASSWORD command
                run_command(f'mariadb -u root -e "{sql}"', shell=True)
            else:
                run_command(f'mariadb -u root -e "{sql}"')

        printc("MariaDB secured with password authentication", col.OKGREEN)
    else:
        printc("Setting MariaDB root password...", col.OKBLUE)
        # Try to set password with version-specific syntax
        if is_mariadb_103:
            # MariaDB 10.3 syntax
            set_cmd = f"mariadb -u root -e \"SET PASSWORD FOR 'root'@'localhost' = PASSWORD('{root_password}');\" 2>/dev/null || true"
        else:
            # MariaDB 11.x syntax
            set_cmd = f"mariadb -u root -e \"ALTER USER 'root'@'localhost' IDENTIFIED BY '{root_password}';\" 2>/dev/null || true"
        run_command(set_cmd)

    # Create custom security configuration (like 99-custom.cnf from bash script)
    printc("Creating custom MariaDB security configuration...", col.OKBLUE)
    custom_conf = """[mysqld]
bind-address = 0.0.0.0
skip-name-resolve
local-infile = 0
symbolic-links = 0
slow_query_log = 1
slow_query_log_file = /var/log/mysql/mariadb-slow.log
long_query_time = 2
log_error = /var/log/mysql/error.log"""

    conf_dir = "/etc/mysql/mariadb.conf.d/"
    if not os.path.exists(conf_dir):
        conf_dir = "/etc/my.cnf.d/"
        if not os.path.exists(conf_dir):
            os.makedirs(conf_dir, exist_ok=True)

    custom_path = os.path.join(conf_dir, "99-custom.cnf")
    with open(custom_path, "w") as f:
        f.write(custom_conf)

    # Create log directory and set permissions
    run_command("mkdir -p /var/log/mysql && chown mysql:mysql /var/log/mysql")

    # Restart MariaDB
    svc("restart", "mariadb")
    time.sleep(3)

    # Don't create /root/mariadb_root_password.txt, only use /root/credentials.txt
    printc("MariaDB security hardening completed", col.OKGREEN)
    return root_password


def get_system_ram_mb():
    """Get total system RAM in MB"""
    try:
        with open("/proc/meminfo", "r") as f:
            for line in f:
                if line.startswith("MemTotal:"):
                    mem_kb = int(line.split()[1])
                    return mem_kb // 1024  # Convert to MB
    except Exception:
        pass
    return 1024  # Value by default if unable to determine


def generate_mysql_config(total_ram_mb):
    """Generate MySQL configuration based on total RAM (from bash script logic)"""

    # Calculate based on RAM (similar to bash script)
    buffer_pool_mb = int(total_ram_mb * 0.25)

    if total_ram_mb < 512:
        buffer_pool_mb = 64
        max_connections = 40
    elif total_ram_mb < 1024:
        if buffer_pool_mb > 128:
            buffer_pool_mb = 128
        max_connections = 80
    elif total_ram_mb < 2048:
        if buffer_pool_mb > 256:
            buffer_pool_mb = 256
        max_connections = 120
    elif total_ram_mb < 4096:
        if buffer_pool_mb > 512:
            buffer_pool_mb = 512
        max_connections = 200
    elif total_ram_mb < 8192:
        if buffer_pool_mb > 1024:
            buffer_pool_mb = 1024
        max_connections = 300
    elif total_ram_mb < 16384:
        if buffer_pool_mb > 2048:
            buffer_pool_mb = 2048
        max_connections = 450
    else:
        if buffer_pool_mb > 4096:
            buffer_pool_mb = 4096
        max_connections = 600

    # Format buffer pool size
    if buffer_pool_mb >= 1024:
        buffer_pool_size = f"{buffer_pool_mb // 1024}G"
    else:
        buffer_pool_size = f"{buffer_pool_mb}M"

    # Calculate other values
    key_buffer = min(buffer_pool_mb // 8, 32)
    tmp_table_size = min(buffer_pool_mb // 4, 64)
    back_log = min(max(max_connections // 2, 128), 1024)
    thread_cache = min(max(max_connections // 4, 32), 256)
    thread_pool_max_threads = min(max(max_connections, 256), 1024)
    buffer_pool_instances = "1" if buffer_pool_mb < 1024 else "2"

    # Generate config from template
    config = rMySQLCnfTemplate
    config = config.replace("{{KEY_BUFFER}}", str(key_buffer))
    config = config.replace("{{MAX_CONNECTIONS}}", str(max_connections))
    config = config.replace("{{BACK_LOG}}", str(back_log))
    config = config.replace("{{TMP_TABLE_SIZE}}", str(tmp_table_size))
    config = config.replace("{{BUFFER_POOL_SIZE}}", buffer_pool_size)
    config = config.replace("{{BUFFER_POOL_INSTANCES}}", buffer_pool_instances)
    config = config.replace("{{THREAD_CACHE}}", str(thread_cache))
    config = config.replace("{{THREAD_POOL_MAX_THREADS}}", str(thread_pool_max_threads))

    printc(f"RAM detected: {total_ram_mb}MB", col.OKGREEN)
    printc(
        f"Buffer pool configured: {buffer_pool_size} ({buffer_pool_mb}MB)", col.OKGREEN
    )
    printc(f"Max connections: {max_connections}", col.OKGREEN)
    printc(f"Thread pool max threads: {thread_pool_max_threads}", col.OKGREEN)

    return config


def write_secret(path, text):
    """Write a file only its owner may read: 0600 from the moment it exists
    (a file left by an earlier run is closed too)."""
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with io.open(fd, "w", encoding="utf-8") as rFile:
        rFile.write(text)
    os.chmod(path, 0o600)


def generate_random_password(length=32):
    """Generate random password (similar to bash script)"""
    chars = "23456789abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ"
    return "".join(random.choice(chars) for _ in range(length))


def generate_root_password():
    """Generate secure root password of 20 characters (SQL/shell safe)"""
    # Only use characters safe for SQL literals and shell quoting
    chars = "23456789abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ"
    return "".join(random.choice(chars) for _ in range(20))


def fix_ssh2_library_issue():
    """Fix SSH2 library issue by creating proper symlinks"""
    printc("Configuring SSH2 libraries for PHP", col.OKBLUE)

    # List of possible libssh2.so.1 locations
    libssh2_paths = [
        "/usr/lib/x86_64-linux-gnu/libssh2.so.1",
        "/usr/lib/x86_64-linux-gnu/libssh2.so.1.0.1",
        "/usr/lib/x86_64-linux-gnu/libssh2.so",
        "/usr/lib64/libssh2.so.1",
        "/usr/lib/libssh2.so.1",
        "/usr/local/lib/libssh2.so.1",
    ]

    found_lib = None
    for lib_path in libssh2_paths:
        if os.path.exists(lib_path):
            found_lib = lib_path
            printc(f"Found SSH2 library: {lib_path}", col.OKGREEN)
            break

    # If not found in static list, search dynamically (handles t64 suffix on 24.04+)
    if not found_lib:
        try:
            ret, out, err = run_command(
                "find /usr/lib -name 'libssh2.so*' -type f -o -name 'libssh2.so*' -type l 2>/dev/null | head -5",
                capture_output=True,
            )
            if ret == 0 and out and out.strip():
                found_lib = out.strip().split("\n")[0]
                printc(f"Found SSH2 library via search: {found_lib}", col.OKGREEN)
        except Exception:
            pass

    if found_lib:
        # Create symlinks in common locations
        symlink_targets = [
            "/usr/lib/libssh2.so.1",
            "/usr/local/lib/libssh2.so.1",
            "/lib/libssh2.so.1",
        ]

        for target in symlink_targets:
            if not os.path.exists(target):
                try:
                    run_command(f"ln -sf {found_lib} {target}")
                    printc(f"Created symlink: {found_lib} -> {target}", col.OKGREEN)
                except Exception:
                    printc(f"Failed to create symlink for {target}", col.WARNING)

        # Also check if we need to symlink in PHP extensions directory
        php_ext_dir = "/home/xc_vm/bin/php/lib/php/extensions/"
        if os.path.exists(php_ext_dir):
            # Find the actual extensions directory
            for dirpath, dirnames, filenames in os.walk(php_ext_dir):
                if "ssh2.so" in filenames:
                    ssh2_so_path = os.path.join(dirpath, "ssh2.so")
                    printc(f"Found PHP ssh2.so at: {ssh2_so_path}", col.OKGREEN)
                    break

        # Update dynamic linker cache
        run_command("ldconfig 2>/dev/null || true")
    else:
        printc(
            "Warning: libssh2.so.1 not found. SSH2 may not work properly.", col.WARNING
        )

    # Don't disable ssh2 extension - only create symlinks




# =====================================================================
#  Self-hosted additions
# =====================================================================

INSTALL_HOME = "/home/xc_vm"
PAYLOAD_DIR = os.path.dirname(os.path.realpath(__file__))


def has_systemd():
    return os.path.isdir("/run/systemd/system")


def svc(action, name):
    """Start/stop/restart/enable a service with systemd, or SysV init when systemd is absent."""
    if has_systemd():
        return run_command(f"systemctl {action} {name}")
    if action == "enable":
        return run_command(f"update-rc.d {name} defaults >/dev/null 2>&1 || true")
    if action == "is-active":
        return run_command(f"service {name} status >/dev/null 2>&1", capture_output=True)
    if name == "mariadb" and action in ("stop", "restart"):
        # The SysV script stops MariaDB through mysqladmin and debian.cnf, which no longer
        # logs in once root has a password: stop it by its pid file instead.
        run_command("service mariadb stop >/dev/null 2>&1; "
                    "if [ -s /run/mysqld/mysqld.pid ]; then kill $(cat /run/mysqld/mysqld.pid) 2>/dev/null; fi; "
                    "for i in $(seq 1 60); do pgrep -x mariadbd >/dev/null || break; sleep 1; done")
        if action == "stop":
            return 0, None, None
        return run_command("service mariadb start")
    return run_command(f"service {name} {action}")


def getIP():
    """Primary IPv4 address of this host, without contacting any external host."""
    ret, out, _ = run_command("hostname -I 2>/dev/null", capture_output=True)
    if ret == 0 and out:
        for ip in out.split():
            if "." in ip and not ip.startswith("127."):
                return ip
    ret, out, _ = run_command(
        "ip -4 route get 192.0.2.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i==\"src\") print $(i+1)}'",
        capture_output=True,
    )
    if ret == 0 and out.strip():
        return out.strip()
    return "127.0.0.1"


def read_list(path):
    if not os.path.exists(path):
        return []
    with open(path) as f:
        return [l.strip() for l in f if l.strip() and not l.startswith("#")]


def apt_install(packages, label):
    if not packages:
        return
    printc(f"Installing {label} ({len(packages)})", col.OKBLUE)
    ret, _, _ = run_command(
        "DEBIAN_FRONTEND=noninteractive apt-get -yq install " + " ".join(packages),
        capture_output=True,
    )
    if ret != 0:
        printc("Batch install failed, retrying one by one...", col.WARNING)
        failed = []
        for pkg in packages:
            r, _, _ = run_command(
                f"DEBIAN_FRONTEND=noninteractive apt-get -yq install {pkg}", capture_output=True
            )
            if r != 0:
                failed.append(pkg)
        if failed:
            printc("Could not install: " + " ".join(failed), col.WARNING)
        return failed
    return []


def generate_tls_certificate(server_ip):
    """Per-install self-signed certificate (upstream ships one shared key for every install)."""
    conf = f"{INSTALL_HOME}/bin/nginx/conf"
    run_command(
        f'openssl req -x509 -nodes -newkey rsa:2048 -days 3650 -sha256 '
        f'-keyout {conf}/server.key -out {conf}/server.crt '
        f'-subj "/CN={server_ip}" -addext "subjectAltName=IP:{server_ip}" >/dev/null 2>&1'
    )
    run_command(f"chmod 0600 {conf}/server.key")


def build_lb_package():
    """Build bin/install/loadbalancer.tar.gz from this installation (replaces the GitHub download)."""
    install_dir = f"{INSTALL_HOME}/bin/install"
    manifest = f"{install_dir}/lb/manifest.txt"
    if not os.path.exists(manifest):
        printc("LB manifest missing, skipping LB package", col.WARNING)
        return False
    tmp = "/tmp/xc_vm_lb_build"
    shutil.rmtree(tmp, ignore_errors=True)
    os.makedirs(tmp)
    for rel in read_list(manifest):
        src = os.path.join(INSTALL_HOME, rel)
        dst = os.path.join(tmp, rel)
        if rel.endswith("/"):
            os.makedirs(dst, exist_ok=True)
        elif os.path.isfile(src):
            os.makedirs(os.path.dirname(dst), exist_ok=True)
            shutil.copy2(src, dst)
    for name, rel in (("nginx.conf", "bin/nginx/conf/nginx.conf"), ("live.conf", "bin/nginx_rtmp/conf/live.conf")):
        src = f"{install_dir}/lb/{name}"
        if os.path.exists(src):
            os.makedirs(os.path.dirname(os.path.join(tmp, rel)), exist_ok=True)
            shutil.copy2(src, os.path.join(tmp, rel))
    # XC_DM v070: a new load balancer comes up with the fanout supervisor on (the
    # switch is this empty file; delete it on a node to turn it off there).
    os.makedirs(os.path.join(tmp, "bin/xc_fanout"), exist_ok=True)
    open(os.path.join(tmp, "bin/xc_fanout/supervise"), "w").close()
    out = f"{install_dir}/loadbalancer.tar.gz"
    run_command(f'tar -czf "{out}" -C "{tmp}" .')
    shutil.rmtree(tmp, ignore_errors=True)
    printc("Load balancer package built", col.OKGREEN)
    return True


def parse_args():
    p = argparse.ArgumentParser(description="XC_VM 2.7.4 self-hosted installer (Ubuntu 24.04)")
    p.add_argument("--yes", action="store_true", help="non-interactive, accept defaults")
    p.add_argument("--root-password", default="", help="MariaDB root password (default: generated)")
    p.add_argument("--http-port", default="", help="HTTP port (default 80)")
    p.add_argument("--https-port", default="", help="HTTPS port (default 443)")
    p.add_argument("--sysctl", choices=["yes", "no"], default="", help="overwrite /etc/sysctl.conf")
    p.add_argument("--force", action="store_true", help="install on an OS other than Ubuntu 24.04")
    return p.parse_args()


def ask(prompt, default, args):
    if args.yes or not sys.stdin.isatty():
        return default
    v = input(prompt).strip()
    return v if v else default


if __name__ == "__main__":
    args = parse_args()
    printc("XC_VM Self-Hosted Installer " + BUILD_LABEL, col.OKGREEN, 2)
    check_root()

    # ---- OS check -----------------------------------------------------
    os_id, os_ver = "", ""
    with open("/etc/os-release") as f:
        for line in f:
            if line.startswith("ID="):
                os_id = line.split("=", 1)[1].strip().strip('"')
            elif line.startswith("VERSION_ID="):
                os_ver = line.split("=", 1)[1].strip().strip('"')
    printc(f"Detected: {os_id} {os_ver}", col.OKGREEN)
    if not (os_id == "ubuntu" and os_ver == "24.04") and not args.force:
        printc("This build supports Ubuntu 24.04 only (use --force to override)", col.FAIL)
        sys.exit(1)

    archive_path = os.path.join(PAYLOAD_DIR, "xc_vm.tar.gz")
    if not os.path.exists(archive_path):
        printc("xc_vm.tar.gz missing from installer payload", col.FAIL)
        sys.exit(1)

    # ---- Questions ------------------------------------------------------
    rUsername = generate_random_password(32)
    rPassword = generate_random_password(32)
    rDatabase = "xc_vm"

    root_password = args.root_password or ask(
        "MariaDB root password (Enter = generate): ", "", args
    )
    if not root_password or (set("'\"`$;") & set(root_password)):
        if root_password:
            printc("Password contains unsafe characters, generating one", col.WARNING)
        root_password = generate_root_password()
        printc(f"Generated root password: {root_password}", col.OKGREEN)

    if os.path.exists(f"{INSTALL_HOME}/console.php"):
        if ask("XC_VM already installed. Overwrite? (Y/N): ", "Y", args).upper() != "Y":
            sys.exit(1)

    http_port = args.http_port or ask("HTTP port (default 80): ", "80", args)
    https_port = args.https_port or ask("HTTPS port (default 443): ", "443", args)
    for p in (http_port, https_port):
        if not (p.isdigit() and 1 <= int(p) <= 65535):
            printc(f"Invalid port: {p}", col.FAIL)
            sys.exit(1)
    sysctl_answer = args.sysctl or (
        "yes" if ask("Overwrite /etc/sysctl.conf with tuned values? (Y/N, default Y): ", "Y", args).upper() == "Y" else "no"
    )

    # ---- System packages (Ubuntu repositories only) ----------------------
    printc("Preparing System", col.OKBLUE)
    for rFile in ("/var/lib/dpkg/lock-frontend", "/var/cache/apt/archives/lock", "/var/lib/dpkg/lock", "/var/lib/apt/lists/lock"):
        if os.path.exists(rFile):
            try:
                os.remove(rFile)
            except Exception:
                pass
    run_command("apt-get update -y")
    run_command("systemctl stop apache2 nginx 2>/dev/null; systemctl disable apache2 nginx 2>/dev/null; true")
    run_command("DEBIAN_FRONTEND=noninteractive apt-get remove -y mysql-server >/dev/null 2>&1 || true")

    runtime = read_list(os.path.join(PAYLOAD_DIR, "runtime_packages.txt"))
    db_pkgs = [p for p in UBUNTU24_PACKAGES if p.startswith("mariadb-")]
    other = [p for p in UBUNTU24_PACKAGES if p not in db_pkgs]
    apt_install(sorted(set(other + runtime + ["openssl", "cron", "python3"])), "system packages")
    if apt_install(db_pkgs, "MariaDB"):
        printc("CRITICAL: MariaDB could not be installed", col.FAIL)
        sys.exit(1)
    svc("enable", "mariadb")
    svc("start", "cron")
    fix_ssh2_library_issue()

    # ---- User + files -----------------------------------------------------
    printc("Creating/verifying xc_vm user", col.OKBLUE)
    if run_command("getent passwd xc_vm", capture_output=True)[0] != 0:
        run_command("adduser --system --shell /bin/false --no-create-home --home /nonexistent --group --disabled-login xc_vm")
    os.makedirs(INSTALL_HOME, exist_ok=True)

    printc("Installing XC_VM files", col.OKBLUE)
    with tarfile.open(archive_path, "r:gz") as tar:
        tar.extractall(path=INSTALL_HOME + "/", members=list(_safe_tar_members(tar, INSTALL_HOME + "/")))
    if not os.path.exists(f"{INSTALL_HOME}/console.php"):
        printc("Extraction failed", col.FAIL)
        sys.exit(1)

    printc("Installing bundled PHP / nginx binaries", col.OKBLUE)
    bin_archive = f"{INSTALL_HOME}/bin/install/binaries_ubuntu_24.tar.gz"
    with tarfile.open(bin_archive, "r:gz") as tar:
        tar.extractall(path=f"{INSTALL_HOME}/bin/", members=list(_safe_tar_members(tar, f"{INSTALL_HOME}/bin/")))
    for exe in ("bin/php/bin/php", "bin/php/sbin/php-fpm", "bin/nginx/sbin/nginx", "bin/nginx_rtmp/sbin/nginx_rtmp"):
        run_command(f"chmod 0755 {INSTALL_HOME}/{exe}")
    ret, out, err = run_command(f"{INSTALL_HOME}/bin/php/bin/php -v", capture_output=True)
    if ret != 0:
        printc("Bundled PHP does not run: " + (err or "").strip()[:200], col.FAIL)
        sys.exit(1)
    build_lb_package()

    # ---- MariaDB ---------------------------------------------------------
    printc("Configuring MariaDB", col.OKBLUE)
    secure_mariadb_installation(root_password)
    total_ram_mb = get_system_ram_mb()
    with io.open("/etc/mysql/mariadb.conf.d/50-server.cnf", "w", encoding="utf-8") as f:
        f.write(generate_mysql_config(total_ram_mb))
    svc("restart", "mariadb")
    time.sleep(5)

    mdb = f'mariadb -u root -p"{root_password}"'
    run_command(f'{mdb} -e "CREATE DATABASE IF NOT EXISTS xc_vm; CREATE DATABASE IF NOT EXISTS xc_vm_migrate;"')
    run_command(f'{mdb} xc_vm < "{INSTALL_HOME}/bin/install/database.sql"')
    for host in ("localhost", "127.0.0.1"):
        for sql in (
            f"CREATE USER IF NOT EXISTS '{rUsername}'@'{host}' IDENTIFIED BY '{rPassword}';",
            f"GRANT ALL PRIVILEGES ON xc_vm.* TO '{rUsername}'@'{host}';",
            f"GRANT ALL PRIVILEGES ON xc_vm_migrate.* TO '{rUsername}'@'{host}';",
            f"GRANT ALL PRIVILEGES ON mysql.* TO '{rUsername}'@'{host}';",
            f"GRANT GRANT OPTION ON xc_vm.* TO '{rUsername}'@'{host}';",
        ):
            run_command(f'{mdb} -e "{sql}"')
    run_command(f'{mdb} -e "FLUSH PRIVILEGES;"')
    ret, out, _ = run_command(f'{mdb} -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=\'xc_vm\';"', capture_output=True)
    tables = (out or "").strip()
    if not tables.isdigit() or int(tables) < 85:
        printc(f"Database import failed (tables: {tables or 'none'})", col.FAIL)
        printc("Check: mariadb -u root -p -e 'SELECT 1'  and  /var/log/mysql/error.log", col.FAIL)
        sys.exit(1)
    printc(f"Database tables: {tables}", col.OKGREEN)

    os.makedirs(os.path.dirname(rConfigPath), exist_ok=True)
    write_secret(rConfigPath, rConfig % (rUsername, rPassword))
    # Per-install key material for stream tokens / encrypted URLs (never rotated).
    rOpensslExtraPath = f"{INSTALL_HOME}/config/openssl_extra"
    if not os.path.exists(rOpensslExtraPath):
        write_secret(rOpensslExtraPath, generate_random_password(40))

    # ---- System configuration -------------------------------------------
    printc("Configuring System", col.OKBLUE)
    with open("/etc/fstab") as f:
        fstab = f.read()
    run_command(f"mkdir -p {INSTALL_HOME}/content/streams {INSTALL_HOME}/tmp")
    if f"{INSTALL_HOME}/" not in fstab:
        with io.open("/etc/fstab", "a", encoding="utf-8") as f:
            f.write(
                f"\ntmpfs {INSTALL_HOME}/content/streams tmpfs defaults,noatime,nosuid,nodev,noexec,mode=1777,size=90% 0 0"
                f"\ntmpfs {INSTALL_HOME}/tmp tmpfs defaults,noatime,nosuid,nodev,noexec,mode=1777,size=6G 0 0\n"
            )
    run_command("mount -a >/dev/null 2>&1 || true")
    if os.path.exists("/etc/sudoers.d/xc_vm"):
        os.remove("/etc/sudoers.d/xc_vm")

    os.makedirs(f"{INSTALL_HOME}/bin/nginx/conf/ports", exist_ok=True)
    with open(f"{INSTALL_HOME}/bin/nginx/conf/ports/http.conf", "w") as f:
        f.write(f"listen {http_port};")
    with open(f"{INSTALL_HOME}/bin/nginx/conf/ports/https.conf", "w") as f:
        f.write(f"listen {https_port} ssl;")
    # rtmp on_play/on_publish callbacks must hit the chosen HTTP port
    with open(f"{INSTALL_HOME}/bin/nginx_rtmp/conf/live.conf", "w") as f:
        f.write(
            f"on_play http://127.0.0.1:{http_port}/stream/rtmp; on_publish http://127.0.0.1:{http_port}/stream/rtmp; "
            f"on_play_done http://127.0.0.1:{http_port}/stream/rtmp;"
        )
    run_command(
        f"{mdb} -e \"UPDATE xc_vm.servers SET http_broadcast_port={int(http_port)}, https_broadcast_port={int(https_port)} WHERE id=1;\""
    )

    if sysctl_answer == "yes":
        run_command("modprobe ip_conntrack 2>/dev/null || true")
        with io.open("/etc/sysctl.conf", "w", encoding="utf-8") as f:
            f.write(rSysCtl)
        run_command("sysctl -p >/dev/null 2>&1 || true")
        open(f"{INSTALL_HOME}/config/sysctl.on", "w").close()
    elif os.path.exists(f"{INSTALL_HOME}/config/sysctl.on"):
        os.remove(f"{INSTALL_HOME}/config/sysctl.on")

    for conf in ("/etc/systemd/system.conf", "/etc/systemd/user.conf"):
        if os.path.exists(conf) and "DefaultLimitNOFILE=655350" not in open(conf).read():
            with open(conf, "a") as f:
                f.write("\nDefaultLimitNOFILE=655350\n")

    if has_systemd():
        with io.open("/etc/systemd/system/xc_vm.service", "w", encoding="utf-8") as f:
            f.write(rSystemd)
        run_command("systemctl daemon-reload")
        run_command("systemctl enable xc_vm")

    server_ip = getIP()
    generate_tls_certificate(server_ip)

    # Per-install Redis/KeyDB password (upstream ships one fixed password for every install).
    # `console.php status` copies it into settings.redis_password.
    redis_conf = f"{INSTALL_HOME}/bin/redis/redis.conf"
    if os.path.exists(redis_conf):
        redis_pw = generate_random_password(64)
        with open(redis_conf) as f:
            lines = f.read().split("\n")
        lines = [f"requirepass {redis_pw}" if l.startswith("requirepass ") else l for l in lines]
        with open(redis_conf, "w") as f:
            f.write("\n".join(lines))
        run_command(f"{mdb} -e \"UPDATE xc_vm.settings SET redis_password='{redis_pw}';\"")

    # ---- Admin access code -------------------------------------------------
    printc("Generating access code", col.OKBLUE)
    rCodeDir = f"{INSTALL_HOME}/bin/nginx/conf/codes/"
    os.makedirs(rCodeDir, exist_ok=True)
    admin_code = None
    for filename in os.listdir(rCodeDir):
        if filename.endswith(".conf"):
            if filename.split(".")[0] == "setup":
                os.remove(os.path.join(rCodeDir, filename))
            elif "/home/xc_vm/admin" in open(os.path.join(rCodeDir, filename)).read():
                admin_code = filename.split(".")[0]
                break
    if not admin_code:
        admin_code = generate_random_password(8)
        run_command(
            f"{mdb} -e \"USE xc_vm; INSERT INTO access_codes(code, type, enabled, groups) VALUES('{admin_code}', 0, 1, '[1]');\""
        )
        with open(os.path.join(rCodeDir, "template")) as f:
            tpl = f.read()
        with open(os.path.join(rCodeDir, os.pardir, "nginx.conf")) as f:
            limit_zone = "panel" if "zone=panel:" in f.read() else "one"
        tpl = (tpl.replace("#WHITELIST#", "").replace("#TYPE#", "admin").replace("#CODE#", admin_code)
               .replace("#BURST#", "500").replace("#ALIAS#", "Public/Views/admin").replace("#ZONE#", limit_zone))
        with io.open(os.path.join(rCodeDir, f"{admin_code}.conf"), "w", encoding="utf-8") as f:
            f.write(tpl)
    printc(f"Access code: {admin_code}", col.OKGREEN)

    # ---- Permissions, credentials, start --------------------------------------
    printc("Finalizing installation", col.OKBLUE)
    run_command(f"chown -R xc_vm:xc_vm {INSTALL_HOME}")
    run_command(f"chmod +x {INSTALL_HOME}/service {INSTALL_HOME}/console.php {INSTALL_HOME}/bin/daemons.sh")
    for b in ("bin/nginx/sbin/nginx", "bin/nginx_rtmp/sbin/nginx_rtmp"):
        run_command(f"setcap 'cap_net_bind_service=+ep' {INSTALL_HOME}/{b} 2>/dev/null || true")
    run_command("echo 'net.ipv4.ip_unprivileged_port_start=0' > /etc/sysctl.d/50-allports-nonroot.conf; sysctl --system >/dev/null 2>&1 || true")

    with io.open("/root/credentials.txt", "w", encoding="utf-8") as f:
        f.write(f"MariaDB Root \nUsername: root\nPassword: {root_password}\n\n")
        f.write(f"XC_VM Username: {rUsername}\nXC_VM Password: {rPassword}\nDatabase: {rDatabase}\n")
        f.write(f"Admin Access Code: {admin_code}\nAdmin URL: http://{server_ip}:{http_port}/{admin_code}\n")
    os.chmod("/root/credentials.txt", 0o600)

    printc("Starting XC_VM", col.OKBLUE)
    if has_systemd():
        run_command("systemctl start xc_vm")
    else:
        run_command(f"nohup /bin/bash {INSTALL_HOME}/service start >/var/log/xc_vm.log 2>&1 &")
    time.sleep(10)
    run_command(f"{INSTALL_HOME}/bin/php/bin/php {INSTALL_HOME}/console.php status 1")
    run_command(f"chown -R xc_vm:xc_vm {INSTALL_HOME}/config/")
    run_command(f"{INSTALL_HOME}/bin/php/bin/php {INSTALL_HOME}/console.php startup >/dev/null 2>&1")
    time.sleep(3)
    if has_systemd():
        run_command("systemctl restart xc_vm")

    printc("=" * 60, col.OKGREEN)
    printc("INSTALLATION COMPLETED", col.OKGREEN, 1)
    printc(f"Continue Setup: http://{server_ip}:{http_port}/{admin_code}", col.OKBLUE)
    printc("Credentials: /root/credentials.txt (chmod 600)", col.OKGREEN)
    printc("=" * 60, col.OKGREEN)

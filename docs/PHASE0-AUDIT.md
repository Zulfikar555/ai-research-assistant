=== DATE ===
2026-12-02T18:20:51+07:00

=== OS ===
PRETTY_NAME="Ubuntu 24.04.5 LTS"
NAME="Ubuntu"
VERSION_ID="24.04"
VERSION="24.04.5 LTS (Noble Numbat)"
VERSION_CODENAME=noble
ID=ubuntu
ID_LIKE=debian
HOME_URL="https://www.ubuntu.com/"
SUPPORT_URL="https://help.ubuntu.com/"
BUG_REPORT_URL="https://bugs.launchpad.net/ubuntu/"
PRIVACY_POLICY_URL="https://www.ubuntu.com/legal/terms-and-policies/privacy-policy"
UBUNTU_CODENAME=noble

=== KERNEL/UNAME ===
Linux htch-runtime 7.0.0-44-generic #1 SMP PREEMPT_DYNAMIC Fri Nov  6 01:23:31 UTC 2026 x86_64 x86_64 x86_64 GNU/Linux

=== PID1 ===
systemd

=== ID ===
uid=0(root) gid=0(root) groups=0(root)

=== NPROC ===
4

=== UPTIME ===
 18:20:51 up 3 min,  0 user,  load average: 0.57, 0.67, 0.31

=== FREE -m ===
               total        used        free      shared  buff/cache   available
Mem:            7934        6759         171          90        1364        1174
Swap:           1023         155         868

=== SWAP ===
NAME       TYPE       SIZE   USED PRIO
/dev/loop0 partition 1024M 155.5M   -1
(swapon exit=0)

=== DF -h ===
Filesystem      Size  Used Avail Use% Mounted on
overlay         7.5G   44M  7.5G   1% /

=== DF -i ===
Filesystem     Inodes IUsed IFree IUse% Mounted on
overlay             0     0     0     - /

=== CGROUP MEM LIMIT ===

=== MEMINFO (key) ===
MemTotal:        8124612 kB
MemFree:          175072 kB
MemAvailable:    1202528 kB
Buffers:              20 kB
Cached:          1284512 kB
SwapCached:        58828 kB
SwapTotal:       1048572 kB
SwapFree:         889372 kB

=== TOP MEM PROCS ===
    PID COMMAND           RSS
   1754 hermes          328116
    706 hatch           299980
   1716 hermes          79316
   1697 python3         24668
      1 systemd         12276
     17 systemd-journal  9868
    767 hatch-execd      6484
   2496 ps               4208
   2480 bash             4032
   1715 bash             3316
   2497 head             1888

=== LISTENING SOCKETS ===
State  Recv-Q Send-Q Local Address:Port  Peer Address:PortProcess                           
LISTEN 0      0          127.0.0.1:40289      0.0.0.0:*    users:(("hermes",pid=1754,fd=21))
LISTEN 0      0          127.0.0.1:20129      0.0.0.0:*    users:(("python3",pid=1697,fd=3))

=== EXISTING PKGS ===
(none above = not installed)

=== BINARIES PRESENT ===
php          MISSING
composer     MISSING
node         v24.22.1
npm          10.9.4
mysql        MISSING
mysqld       MISSING
redis-server MISSING
nginx        MISSING
git          git version 2.43.0
curl         curl 8.5.0 (x86_64-pc-linux-gnu) libcurl/8.5.0 OpenSSL/3.0.13 zlib/1.3 brotli/1.1.0 zstd/1.5.5 libidn2/2.3.7 libpsl/0.21.2 (+libidn2/2.3.7) libssh/0.10.6/openssl/zlib nghttp2/1.59.0 librtmp/2.3 OpenLDAP/2.6.10
unzip        
=== SYSTEMD UNITS ===
(systemd unavailable or none)

=== STALE APT/COMPOSER PROCS ===
(none)

=== DPKG LOCKS ===
-rw-r----- 1 root root 0 Dec  2 18:17 /var/lib/dpkg/lock
-rw-r----- 1 root root 0 Dec  2 18:17 /var/lib/dpkg/lock-frontend

=== WORKSPACE ===
total 36
drwxrws--- 1 root nogroup    92 Dec  2 18:20 .
drwxrws--- 1 root nogroup   752 Dec  2 17:51 ..
-rw-rw---- 1 root nogroup  1856 Dec  2 18:14 DECISION-MVP.md
-rw-rw---- 1 root nogroup 22900 Dec  2 18:01 HERMES-ASSESSMENT.md
-rw-rw---- 1 root nogroup  6554 Dec  2 17:51 SPEC.md
drwxrws--- 1 root nogroup    30 Dec  2 18:20 docs

=== FIREWALL STATE (read-only) ===
ufw: not available

=== NODE/apt cache disk ===
0	/var/cache/apt

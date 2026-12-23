#!/bin/bash
# XC_DM cleanup check (read-only). Run on a server: ssh root@HOST 'bash -s' < cleancheck.sh
# Prints only stream ids and counts: never source URLs or credentials.
S=/home/xc_vm/content/streams; now=$(date +%s)
ids_of() { for p in $(pgrep -x ffmpeg); do tr '\0' '\n' < /proc/$p/cmdline 2>/dev/null | grep -o "$S/[0-9]*_" | head -1 | grep -o "[0-9]*"; done; }
FF=$(ids_of | sort -n); echo "ffmpeg $(echo $FF | wc -w), same stream twice: $(echo "$FF" | uniq -d | tr '\n' ' ')"
echo "legacy monitors: $(ps -eo args | sed -n 's/^XC_VM\[\([0-9]*\)\].*/\1/p' | sort -n | uniq -c | awk '{printf "%s%s ",$2,($1>1?"(x"$1")":"")}')"
SUP=$([ -S /home/xc_vm/bin/xc_fanout/sockets/control.sock ] && curl -s -m 5 --unix-socket /home/xc_vm/bin/xc_fanout/sockets/control.sock http://x/monitors/state | python3 -c "import json,sys;print(' '.join(sorted(json.load(sys.stdin).get('streams',{}),key=int)))" 2>/dev/null)
echo "fanout supervised $(echo $SUP | wc -w)"
echo "ffmpeg not supervised (nor legacy monitor): $(for i in $(echo "$FF" | uniq); do echo " $SUP " | grep -q " $i " || ps -eo args | grep -q "^XC_VM\[$i\]" || echo -n "$i "; done)"
echo "no process, files left: $(for id in $(ls $S | grep -o '^[0-9]*_' | sort -u | tr -d _); do pgrep -f "$S/${id}_" >/dev/null || echo -n "$id($(ls $S | grep -c "^${id}_")f) "; done)"
echo "stale stream files (>10 min, no process): $(python3 -c "
import os,re,time,collections
S='$S';g=collections.defaultdict(float)
for f in os.listdir(S):
  m=re.match(r'(\d+)_',f)
  if m:
    try: g[m.group(1)]=max(g[m.group(1)],os.stat(S+'/'+f).st_mtime)
    except OSError: pass
print(' '.join(i for i,t in sorted(g.items(),key=lambda x:int(x[0])) if time.time()-t>600) or '-')")"
echo "tmpfs used $(df -m $S | awk 'NR==2{print $3"/"$2" MB"}'), lock files $(ls $S/*.lock 2>/dev/null | wc -l)"
echo "php CLI (non-fpm, non-monitor) >1h: $(ps -eo etimes,args | awk '$2 ~ /(^|\/)php$/ && $1>3600' | wc -l), fpm workers $(pgrep -c -f 'php-fpm: pool'), zombies $(ps -eo stat | grep -c '^Z')"
echo "tmp $(du -sm /home/xc_vm/tmp | cut -f1) MB, files $(find /home/xc_vm/tmp -type f | wc -l)"
echo "RAM available $(free -m | awk '/Mem/{print $7}') MB, load $(cut -d' ' -f1-3 /proc/loadavg)"

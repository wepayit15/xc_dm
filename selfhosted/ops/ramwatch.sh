#!/bin/bash
# XC_DM read-only RAM recorder: one line every 5 minutes to /root/ramwatch.log
while :; do
  F=$(pgrep -x xc_fanout); C=/home/xc_vm/bin/xc_fanout/sockets/control.sock; S=/home/xc_vm/content/streams
  ring=$( [ -S $C ] && curl -s -m 5 --unix-socket $C http://x/memory | python3 -c "import json,sys;d=json.load(sys.stdin);print(d['ring_bytes']>>20, d['heap_in_use_bytes']>>20)" 2>/dev/null)
  echo "$(date -u +%FT%TZ) avail=$(awk '/MemAvailable/{print int($2/1024)}' /proc/meminfo) shmem=$(awk '/Shmem:/{print int($2/1024)}' /proc/meminfo) anon=$(awk '/AnonPages/{print int($2/1024)}' /proc/meminfo) fanout_rss=$( [ -n "$F" ] && echo $(( $(awk '/VmRSS/{print $2}' /proc/$F/status)/1024 ))) ring_heap=\"$ring\" ffmpeg_n=$(pgrep -c -x ffmpeg) ffmpeg_rss=$(ps -C ffmpeg -o rss= | awk '{s+=$1} END{print int(s/1024)}') ffmpeg_max=$(ps -C ffmpeg -o rss= | sort -n | tail -1 | awk '{print int($1/1024)}') php_rss=$(ps -C php -o rss= | awk '{s+=$1} END{print int(s/1024)}') streams=$(du -sm $S 2>/dev/null | cut -f1) streams_old15=$(find $S -maxdepth 1 -type f -mmin +15 -printf '%s\n' 2>/dev/null | awk '{s+=$1} END{print int(s/1048576)}') big_ts=$(find $S -maxdepth 1 -name '*.ts' -size +500M 2>/dev/null | wc -l)" >> /root/ramwatch.log
  sleep 300
done

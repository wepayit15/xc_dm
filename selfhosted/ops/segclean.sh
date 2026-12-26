#!/bin/bash
# Delete segment files older than 15 min that the channel's current playlist does not list. $1=apply to delete.
S=/home/xc_vm/content/streams; cd $S || exit 1
n=0; b=0
for f in $(find . -maxdepth 1 -name '*_*.ts' -mmin +15 -printf '%f\n'); do
  id=${f%%_*}
  if [ -f ${id}_.m3u8 ] && grep -qxF "$f" ${id}_.m3u8; then continue; fi
  sz=$(stat -c %s "$f"); n=$((n+1)); b=$((b+sz))
  [ "$1" = apply ] && rm -f "$f"
done
echo "$(hostname): ${1:-dry-run} $n files $((b/1048576)) MB; folder now $(du -sm . | cut -f1) MB"

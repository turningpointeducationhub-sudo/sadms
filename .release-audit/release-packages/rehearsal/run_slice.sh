#!/usr/bin/env bash
# usage: run_slice.sh START END   (1-based inclusive over the standalone test list)
cd /app
ls test_*.php | grep -vE 'bootstrap|router|subprocess|_case|schema|_http|concurrency|worker' | sed -n "$1,$2p" > /tmp/list.txt
pass=0; fail=0; asserts=0
while read -r f; do
  out=$(timeout 240 php "$f" 2>&1); rc=$?
  pkill -f 'php -S 127.0.0.1' >/dev/null 2>&1; sleep 0.3
  n=$(printf '%s\n' "$out" | grep -Eo '[0-9]+ passed, [0-9]+ failed' | tail -1); p=$(printf '%s' "$n" | awk '{print $1+0}'); asserts=$((asserts+p))
  if [ $rc -eq 0 ]; then pass=$((pass+1)); printf 'ok    %-52s %s\n' "$f" "$n"; else fail=$((fail+1)); printf 'FAIL  %-52s %s (exit %s)\n' "$f" "$n" "$rc"; fi
done < /tmp/list.txt
echo "---- slice $1-$2: files=$((pass+fail)) passed=$pass failed=$fail assertions=$asserts"

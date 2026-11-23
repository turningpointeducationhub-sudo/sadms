#!/usr/bin/env bash
# Sequential backend test runner.
#
#   scripts/run_backend_tests.sh                    # every standalone test, local MySQL (port 3306)
#   scripts/run_backend_tests.sh --port 3307        # same suite against another server (e.g. the MariaDB 11.8 rehearsal container)
#   scripts/run_backend_tests.sh test_delivery_reconciliation.php ...   # only these files
#
# Why this exists (found 2026-09-21): the HTTP-level suites start `php -S` servers on FIXED ports and their workers
# survive the test process. A stale server from an earlier run then answers a later run's requests — against the
# WRONG database — producing failures that look like engine or product bugs. This runner (1) runs files strictly one
# at a time (the suites share throwaway databases and must never overlap) and (2) kills stray `php -S` servers
# before, between and after files.
#
# --port rewrites the hard-coded `putenv('DB_PORT=3306')` in a TEMPORARY COPY of the tree; the repo is never edited.
set -u
cd "/Users/hiteshkulkarni/Downloads/sfa-oms/.release-audit/work/P24_today_approved_sales/tree/apps/api-php"
PORT=""
FILES=()
while [ $# -gt 0 ]; do
  case "$1" in
    --port) PORT="$2"; shift 2 ;;
    *) FILES+=("$1"); shift ;;
  esac
done

TREE="$PWD"
if [ -n "$PORT" ]; then
  TREE="$(mktemp -d)/api-php"
  rsync -a --exclude storage ./ "$TREE/"
  grep -l "putenv('DB_PORT=3306')" "$TREE"/test_*.php | xargs sed -i.bak "s/putenv('DB_PORT=3306')/putenv('DB_PORT=$PORT')/"
  find "$TREE" -name '*.bak' -delete
  echo "# running against DB port $PORT from temporary copy $TREE"
fi

if [ ${#FILES[@]} -eq 0 ]; then
  # Standalone suites only: helpers (bootstrap/router/subprocess/worker/schema) are driven by other tests.
  while IFS= read -r f; do FILES+=("$f"); done < <(cd "$TREE" && ls test_*.php | grep -vE 'bootstrap|router|subprocess|_case|schema|_http|concurrency|worker')
fi

kill_servers() { pkill -f 'php -S 127\.0\.0\.1:[0-9]+ .*test_' >/dev/null 2>&1 || true; sleep 0.3; }
kill_servers
pass=0; fail=0; assertions=0; failed=()
for f in "${FILES[@]}"; do
  out="$(cd "$TREE" && perl -e 'alarm 240; exec @ARGV' php "$f" 2>&1)"; rc=$?
  kill_servers
  n=$(printf '%s\n' "$out" | grep -Eo '[0-9]+ passed, [0-9]+ failed' | tail -1)
  p=$(printf '%s' "$n" | awk '{print $1+0}'); assertions=$((assertions + p))
  if [ $rc -eq 0 ]; then pass=$((pass+1)); printf 'ok    %-52s %s\n' "$f" "$n"
  else fail=$((fail+1)); failed+=("$f"); printf 'FAIL  %-52s %s (exit %s)\n' "$f" "$n" "$rc"
       # keep the exact failing assertion(s) — a summary alone cannot be diagnosed later (2026-09-28)
       printf '%s\n' "$out" | grep -E '^(FAIL|Fatal|PHP Fatal|Uncaught)' | head -10 | sed 's/^/      /'; fi
done
echo "----"
echo "files: $((pass+fail))  passed: $pass  failed: $fail  assertions passed: $assertions"
[ $fail -eq 0 ] || { printf 'failed files: %s\n' "${failed[*]}"; exit 1; }

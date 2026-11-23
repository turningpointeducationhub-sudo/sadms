#!/usr/bin/env bash
# P24 STEP 7 — POST-DEPLOY WEB CHECK. Run by the OWNER on their own computer:  bash 7_post_deploy_web_check.sh
#
# Small and SEQUENTIAL on purpose: one request at a time, 1 second apart — the 2026-10-05 burst of verifier requests
# hit Hostinger's DB connection limit (max_user_connections 75). Never run two copies.
# Uses the SUPER ADMIN account only (hidden prompts, never echoed or stored). Do NOT use a Sales Executive account here
# (single-device role: signing in signs them out of their phone) — check the executive card in the browser.
# READ-ONLY: creates no orders, approvals, deliveries, payments, settings or conversations.
set -u
SITE="${1:-https://sadms.shop}"; API="$SITE/api/v1"
command -v curl >/dev/null && command -v python3 >/dev/null && command -v shasum >/dev/null || { echo "needs curl, python3, shasum"; exit 2; }
pass=0; fail=0
res() { if [ "$2" = "yes" ]; then pass=$((pass+1)); printf 'PASS  %s\n' "$1"; else fail=$((fail+1)); printf 'FAIL  %s\n' "$1"; fi; sleep 1; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
json() { python3 -c "import sys,json
try: d=json.load(sys.stdin)
except Exception: sys.exit(0)
$1"; }

# --- anonymous
IDX=$(curl -s "$SITE/")
# hash the raw response (not $IDX: command substitution drops the file's trailing newline)
H=$(curl -s "$SITE/" | shasum -a 256 | cut -c1-16)
res "site index is the P24 build (77d24c99…; got ${H}…)" "$([ "$H" = 77d24c99ee5b8b1b ] && echo yes || echo no)"
res "/login 200" "$([ "$(code "$SITE/login")" = 200 ] && echo yes || echo no)"
for a in $(printf '%s' "$IDX" | grep -oE '/assets/[^"]+\.(js|css)' | sort -u); do
  res "asset $a 200" "$([ "$(code "$SITE$a")" = 200 ] && echo yes || echo no)"
done
res "dashboard summary needs sign-in (401)" "$([ "$(code "$API/dashboard/summary")" = 401 ] && echo yes || echo no)"

# --- Super Admin (read-only)
read -r -p "Super Admin e-mail or mobile: " ID </dev/tty
read -r -s -p "Super Admin password (hidden): " PW </dev/tty; echo >/dev/tty
BODY=$(ID="$ID" PW="$PW" python3 -c 'import json,os; print(json.dumps({"identifier":os.environ["ID"],"password":os.environ["PW"]}))'); unset PW
T=$(curl -s -X POST -H 'Content-Type: application/json' --data "$BODY" "$API/auth/login" | json 'print(d.get("data",{}).get("accessToken",""))'); unset BODY
[ -n "$T" ] || { echo "Super Admin sign-in failed (no details shown)"; exit 1; }
sleep 1
A=(-H "Authorization: Bearer $T")
S=$(curl -s "${A[@]}" "$API/dashboard/summary")
res "GET /dashboard/summary 200 with the P24 backend (todayApproved key present, null for admin)" "$(printf '%s' "$S" | json 'x=d.get("data",{}); print("yes" if d.get("success") and "todayApproved" in x and x["todayApproved"] is None and "today" in x else "no")')"
for p in /orders?perPage=5 /notifications /dashboard/top-performers; do res "GET $p 200" "$([ "$(code "${A[@]}" "$API$p")" = 200 ] && echo yes || echo no)"; done
unset T A
echo "----"; echo "$pass passed, $fail failed"; [ $fail -eq 0 ]

#!/usr/bin/env bash
# P22+P23 STEP 7 — POST-DEPLOY WEB CHECK. Run by the OWNER on their own computer:  bash 7_post_deploy_web_check.sh
#
# Small and SEQUENTIAL on purpose: one request at a time, 1 second apart (~20 requests in ~30 s) — the 2026-10-05
# burst of verifier requests hit Hostinger's DB connection limit (max_user_connections 75). Never run two copies.
# Uses the SUPER ADMIN account only (typed into hidden prompts, never echoed or stored). Do NOT use a Sales Executive
# or Driver account here (single-device roles: signing in signs them out of their phone) — check those in the browser.
# Creates NO orders, deliveries, payments or settings. The only write is one Help Assistant conversation (assistant
# tables only), which the script deletes again at the end. Output: check label + HTTP status + PASS/FAIL only.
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
res "site index is the combined P22+P23 build (cd58d40b…; got ${H}…)" "$([ "$H" = cd58d40b97eea253 ] && echo yes || echo no)"
res "/login 200" "$([ "$(code "$SITE/login")" = 200 ] && echo yes || echo no)"
for a in $(printf '%s' "$IDX" | grep -oE '/assets/[^"]+\.(js|css)' | sort -u); do
  res "asset $a 200" "$([ "$(code "$SITE$a")" = 200 ] && echo yes || echo no)"
done
res "Help Assistant needs sign-in (401)" "$([ "$(code "$API/assistant/bootstrap")" = 401 ] && echo yes || echo no)"

# --- Super Admin (read-only screens + one Help question)
read -r -p "Super Admin e-mail or mobile: " ID </dev/tty
read -r -s -p "Super Admin password (hidden): " PW </dev/tty; echo >/dev/tty
BODY=$(ID="$ID" PW="$PW" python3 -c 'import json,os; print(json.dumps({"identifier":os.environ["ID"],"password":os.environ["PW"]}))'); unset PW
T=$(curl -s -X POST -H 'Content-Type: application/json' --data "$BODY" "$API/auth/login" | json 'print(d.get("data",{}).get("accessToken",""))'); unset BODY
[ -n "$T" ] || { echo "Super Admin sign-in failed (no details shown)"; exit 1; }
sleep 1
A=(-H "Authorization: Bearer $T")
for p in /orders?perPage=5 /payment-settings /ca-export/sales/profile /dashboard/summary; do res "GET $p 200" "$([ "$(code "${A[@]}" "$API$p")" = 200 ] && echo yes || echo no)"; done
B=$(curl -s "${A[@]}" "$API/assistant/bootstrap?lang=en")
res "Help Assistant enabled, Admin menu has 8 buttons" "$(printf '%s' "$B" | json 'print("yes" if d["data"]["enabled"] and len(d["data"]["menu"])==8 else "no")')"
R=$(curl -s -X POST -H 'Content-Type: application/json' "${A[@]}" --data '{"action":{"intent":"upi_help","params":{}},"label":"UPI setup help","language":"en"}' "$API/assistant/ask")
res "Help 'UPI setup help' answered from live data" "$(printf '%s' "$R" | json 'm=d["data"]["message"]; print("yes" if m["live"] and m["sources"] and not m["failed"] else "no")')"
CID=$(printf '%s' "$R" | json 'print(d["data"]["conversationId"])')
res "test conversation deleted again" "$([ "$(code -X DELETE "${A[@]}" "$API/assistant/conversations/$CID")" = 204 ] && echo yes || echo no)"
unset T A
echo "----"; echo "$pass passed, $fail failed"; [ $fail -eq 0 ]

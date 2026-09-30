#!/usr/bin/env bash
# P18 post-deployment check — READ-ONLY after sign-in. Run by the owner on their own computer.
#
#   bash post_deploy_readonly_check.sh [BASE_URL]        (default https://sadms.shop/api/v1)
#
# Uses EXISTING accounts only: the Super Admin and one Driver. Credentials are typed into hidden prompts, never
# echoed, stored or written to disk; tokens stay in memory. Output = route label + HTTP status + PASS/FAIL only
# (no order numbers, names, amounts or tokens). Only GET requests are made after the two sign-ins.
#
# Side effects of signing in (normal application behaviour): one login_attempts row per sign-in, a new session for
# each account, last-login time updated. Super Admin and Driver are NOT single-device roles, so their phones stay
# signed in. Do NOT use this script with a Sales Executive or Retailer account: signing in would sign that person
# out of their own phone — do those checks in the browser (checklist in RELEASE_READINESS_P18.md).
set -u
BASE="${1:-https://sadms.shop/api/v1}"
command -v curl >/dev/null && command -v python3 >/dev/null || { echo "needs curl and python3"; exit 2; }
pass=0; fail=0
json() { python3 -c "import sys,json
try: d=json.load(sys.stdin)
except Exception: sys.exit(0)
$1" ; }
login() {  # $1 label -> prints token on stdout (captured, never displayed)
  local id pw body
  read -r -p "$1 e-mail or mobile: " id </dev/tty
  read -r -s -p "$1 password (hidden): " pw </dev/tty; echo >/dev/tty
  body=$(ID="$id" PW="$pw" python3 -c 'import json,os; print(json.dumps({"identifier":os.environ["ID"],"password":os.environ["PW"]}))')
  unset pw
  curl -s -X POST -H 'Content-Type: application/json' --data "$body" "$BASE/auth/login" | json 'print(d.get("data",{}).get("accessToken",""))'
}
code() { curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bearer $1" "$BASE$2"; }
expect() {  # label token path expected
  local c; c=$(code "$2" "$3")
  if [ "$c" = "$4" ]; then pass=$((pass+1)); printf 'PASS  %-58s %s\n' "$1" "$c"; else fail=$((fail+1)); printf 'FAIL  %-58s %s (expected %s)\n' "$1" "$c" "$4"; fi
}

ADMIN=$(login "Super Admin"); [ -n "$ADMIN" ] || { echo "Super Admin sign-in failed (no details shown)"; exit 1; }
# One invoiced order the admin can see (id kept in memory only)
OID=$(curl -s -H "Authorization: Bearer $ADMIN" "$BASE/orders?perPage=50" | json '
rows=d.get("data") or []
inv=[r for r in rows if r.get("invoiceNumber")]
print((inv or rows or [{}])[0].get("id",""))')
[ -n "$OID" ] || { echo "no order visible to the admin; cannot run the route checks"; exit 1; }

DRV=$(login "Driver"); [ -n "$DRV" ] || { echo "Driver sign-in failed (no details shown)"; exit 1; }

echo "== Driver: nine restricted routes must be refused =="
for p in "/orders" "/orders/$OID" "/orders/$OID/invoice" "/documents/orders/$OID/invoice.pdf" \
         "/documents/orders/$OID/purchase-order.pdf" "/documents/orders/$OID/challan.pdf" \
         "/orders/$OID/payments" "/reports/sales?dimension=retailer" "/reports/dimensions"; do
  label=$(printf '%s' "$p" | sed -E "s#$OID#{id}#; s#\?.*##")
  expect "driver GET $label" "$DRV" "$p" 403
done

echo "== Driver: assigned-trip workflow still available =="
expect "driver GET /auth/me" "$DRV" "/auth/me" 200
expect "driver GET /notifications" "$DRV" "/notifications" 200
expect "driver GET /driver/vehicle-plans (own trips list)" "$DRV" "/driver/vehicle-plans" 200
PID=$(curl -s -H "Authorization: Bearer $DRV" "$BASE/driver/vehicle-plans" | json '
rows=d.get("data") or []
rows=rows if isinstance(rows,list) else rows.get("items",[])
print((rows or [{}])[0].get("id",""))')
if [ -n "$PID" ]; then expect "driver GET /driver/vehicle-plans/{own plan}" "$DRV" "/driver/vehicle-plans/$PID" 200
else echo "INFO  driver has no assigned trip — own-trip detail check not applicable"; fi

echo "== Super Admin: access unchanged =="
for p in "/orders" "/orders/$OID" "/orders/$OID/payments" "/documents/orders/$OID/challan.pdf" \
         "/documents/orders/$OID/purchase-order.pdf" "/reports/sales?dimension=retailer" "/reports/dimensions" "/vehicle-plans"; do
  label=$(printf '%s' "$p" | sed -E "s#$OID#{id}#; s#\?.*##")
  expect "admin GET $label" "$ADMIN" "$p" 200
done
INV=$(curl -s -H "Authorization: Bearer $ADMIN" "$BASE/orders/$OID" | json 'print("yes" if (d.get("data") or {}).get("invoice") or (d.get("data") or {}).get("invoiceNumber") else "")')
if [ -n "$INV" ]; then expect "admin GET /documents/orders/{id}/invoice.pdf" "$ADMIN" "/documents/orders/$OID/invoice.pdf" 200
                      expect "admin GET /orders/{id}/invoice" "$ADMIN" "/orders/$OID/invoice" 200; fi

unset ADMIN DRV OID PID
echo "---- $pass passed, $fail failed  (sessions remain signed in; sign out in the app if wanted)"
[ "$fail" -eq 0 ]

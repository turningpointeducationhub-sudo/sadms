#!/usr/bin/env python3
"""Assembles the production release packages (files, patches, checksums) from the tested local tree and the production baseline.
Read-only against production (baseline = captured copy of production src). Re-runnable. Never uploads anything."""
import hashlib, os, re, shutil, subprocess, sys, difflib, json
ROOT='/Users/hiteshkulkarni/Downloads/sfa-oms'
API=ROOT+'/apps/api-php'; OUT=ROOT+'/.release-audit/release-packages'
S='/private/tmp/claude-501/-Users-hiteshkulkarni/9440d8ca-8fea-44ea-a842-c6bebf5d9d23/scratchpad'
PROD=S+'/prod_src/src'; PROD_ROUTES=S+'/routes.fresh.php'
sha=lambda b: hashlib.sha256(b).hexdigest()
rd=lambda p: open(p,'rb').read()
def w(path,data):
    os.makedirs(os.path.dirname(path),exist_ok=True); open(path,'wb' if isinstance(data,bytes) else 'w').write(data)

# ---------- cumulative routes.php ----------
r0=open(PROD_ROUTES).read()
assert sha(r0.encode())=='f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414','production routes baseline changed'
def rep(s,old,new):
    assert s.count(old)==1,f'anchor not unique/found: {old[:60]!r}'; return s.replace(old,new,1)
USE_OLD="use App\\Http\\Controllers\\CreditNoteController;\nuse App\\Http\\Controllers\\IncentiveController;\nuse App\\Http\\Controllers\\MastersController;\n"
USE_NEW="use App\\Http\\Controllers\\IncentiveController;\nuse App\\Http\\Controllers\\MastersController;\nuse App\\Http\\Controllers\\CompanyController;\nuse App\\Http\\Controllers\\CreditNoteController;\n"
COMPANY="""// Company settings — the seller identity printed on documents. SUPER_ADMIN
// only, and always the caller's own tenant (no id in the path).
$company = new CompanyController();
$router->get('/company', [$company, 'show'], ['SUPER_ADMIN']);
$router->patch('/company', [$company, 'update'], ['SUPER_ADMIN']);

"""
r1=rep(rep(r0,USE_OLD,USE_NEW),"$uploads = new UploadController();",COMPANY+"$uploads = new UploadController();")

OLD_CMT="""// (quantity-level delivered/closed/remaining + full attempt history).
// SUPER_ADMIN only, never DRIVER — matching every route immediately above.
// Entirely read-only: DeliveryReconciliationService has no write method
// and calls no OrderService/VehiclePlanService/DriverPortalService write
// path.
$router->get('/orders/{id}/delivery-reconciliation', [new DeliveryReconciliationController(), 'show'], ['SUPER_ADMIN']);

"""
NEW_CMT="""// (quantity-level delivered/closed/remaining + full attempt history +
// closure history). SUPER_ADMIN only, never DRIVER — matching every route
// immediately above. Entirely read-only: DeliveryReconciliationService's
// own show()-serving method calls no OrderService/VehiclePlanService/
// DriverPortalService write path.
$router->get('/orders/{id}/delivery-reconciliation', [new DeliveryReconciliationController(), 'show'], ['SUPER_ADMIN']);
"""
CLOSE="""// Vehicle Planning Phase 7E4 — permanent shortfall closure. SUPER_ADMIN
// only. Writes only to partial_delivery_closures and audit_logs — no
// stock/invoice/payment/vehicle-plan mutation.
$router->post('/orders/{id}/delivery-reconciliation/close-remaining', [new DeliveryReconciliationController(), 'closeRemaining'], ['SUPER_ADMIN']);
\\App\\Support\\Capabilities::enable(\\App\\Support\\Capabilities::CLOSE_REMAINING);
"""
RETURNS="""// Vehicle Planning Phase 7F2 — physical rejected-return / write-off
// confirmation. SUPER_ADMIN only. Writes delivery_rejection_returns,
// products.stock_qty (RESTOCK only), stock_movements, delivery_event_items.return_status
// (display cache), and audit_logs — no invoice/payment/vehicle-plan
// mutation, no order status change.
$router->post('/orders/{id}/delivery-reconciliation/returns', [new DeliveryReturnController(), 'receiveReturn'], ['SUPER_ADMIN']);
\\App\\Support\\Capabilities::enable(\\App\\Support\\Capabilities::RECEIVE_RETURN);
"""
RELEASE="""// Vehicle Planning Phase 7E3B — "Release Remaining for Re-planning."
$router->post('/vehicle-plans/{id}/orders/{orderId}/release-for-replan', [$vehiclePlans, 'releaseForReplan'], ['SUPER_ADMIN']);
\\App\\Support\\Capabilities::enable(\\App\\Support\\Capabilities::RELEASE_FOR_REPLAN);
"""
r4=rep(r1,OLD_CMT,NEW_CMT+CLOSE+"\n")                                   # P4: close route (+ blank line before 7G1 kept)
r5=rep(rep(r4,"use App\\Http\\Controllers\\DeliveryReconciliationController;\n","use App\\Http\\Controllers\\DeliveryReconciliationController;\nuse App\\Http\\Controllers\\DeliveryReturnController;\n"),
       CLOSE+"\n",CLOSE+RETURNS)                                          # P5: returns route (drops the blank line, as in local)
r6=rep(r5,"$router->delete('/vehicle-plans/{id}/orders/{orderId}', [$vehiclePlans, 'removeOrder'], ['SUPER_ADMIN']);\n",
       "$router->delete('/vehicle-plans/{id}/orders/{orderId}', [$vehiclePlans, 'removeOrder'], ['SUPER_ADMIN']);\n"+RELEASE)  # P6
local_routes=open(API+'/src/routes.php').read()
assert r6==local_routes, 'cumulative package routes.php != tested local routes.php'
print('routes.php: P6 cumulative == local (sha %s)'%sha(local_routes.encode())[:12])

# ---------- backend file sets ----------
def tree(base):
    m={}
    for d,_,fs in os.walk(base):
        for f in fs:
            if f.endswith('.php') and '.bak' not in f and '.orig' not in f: m[os.path.relpath(os.path.join(d,f),base)]=sha(rd(os.path.join(d,f)))
    return m
prod=tree(PROD); loc=tree(API+'/src')
P1_FILES=['Http/Controllers/CompanyController.php','Support/CompanyLogo.php','Domain/DocumentBuilder.php']   # company settings + logo/legal-name rendering
# P8 (retailer credit exposure, 2026-09-22) owns the two CONTROLLERS that read RetailerExposure — but not
# RetailerExposure.php itself, and not OrderService.php's own gate change: both of those are needed the
# moment P3 goes live (the gate must be correct before any new route makes the feature more reachable), so
# they stay P3's, exactly like the cancellation guard shipped in the same file earlier. P8 only depends on
# P3 already being live for them to exist.
P8_FILES=['Http/Controllers/RetailerController.php','Http/Controllers/DashboardController.php']
changed=sorted(k for k in loc if k in prod and loc[k]!=prod[k] and k!='routes.php' and k not in P1_FILES and k not in P8_FILES)
new=sorted(k for k in loc if k not in prod and k not in P1_FILES and k not in P8_FILES)
assert 'Http/Controllers/CompanyController.php' in loc
missing_local=sorted(k for k in prod if k not in loc)
assert not missing_local, missing_local
P3_REPLACE=changed; P3_NEW=new
print('P3 replace:',len(P3_REPLACE),' new:',len(P3_NEW)); [print('   R',x) for x in P3_REPLACE]; [print('   N',x) for x in P3_NEW]
json.dump({'replace':P3_REPLACE,'new':P3_NEW},open(OUT+'/p3_file_sets.json','w'),indent=1)

def emit_files(pkg,files,extra=None):
    """copy exact tested files into files/ mirroring the server layout (src/...), with a checksum file"""
    lines=[]
    for rel in files:
        src=API+'/src/'+rel; dst=f'{OUT}/{pkg}/files/src/{rel}'; w(dst,rd(src)); lines.append(f'{sha(rd(src))}  src/{rel}')
    for dstrel,data in (extra or {}).items():
        w(f'{OUT}/{pkg}/files/{dstrel}',data); lines.append(f'{sha(data if isinstance(data,bytes) else data.encode())}  {dstrel}')
    w(f'{OUT}/{pkg}/SHA256SUMS','\n'.join(lines)+'\n'); return lines
def diff_against_prod(pkg,rel,new_text,old_text):
    d=''.join(difflib.unified_diff(old_text.splitlines(True),new_text.splitlines(True),f'production/src/{rel}',f'package/src/{rel}'))
    if d: w(f'{OUT}/{pkg}/patches/{rel.replace("/","__")}.diff',d)
    return len(d.splitlines())

for pkg in ['P1_company_settings','P2_schema_foundation','P3_backend_convergence','P4_enable_7e4_closure','P5_enable_7f2_returns','P6_enable_replan','P7_operations','P8_retailer_exposure']:
    # Only clear what THIS script owns (files/, patches/, SHA256SUMS, MANIFEST.md). P1's frontend/ subdir is
    # produced by a separate step (dist build + `ssh` diff against live origin assets) and must survive a re-run;
    # an earlier version of this loop rmtree'd the whole package dir and silently deleted it.
    for sub in ('files','patches'):
        shutil.rmtree(f'{OUT}/{pkg}/{sub}',ignore_errors=True)
    for name in ('SHA256SUMS','MANIFEST.md'):
        p=f'{OUT}/{pkg}/{name}'
        if os.path.exists(p): os.remove(p)

# P1
emit_files('P1_company_settings',P1_FILES,{'src/routes.php':r1})
n=diff_against_prod('P1_company_settings','routes.php',r1,r0)
diff_against_prod('P1_company_settings','Domain/DocumentBuilder.php',open(f'{API}/src/Domain/DocumentBuilder.php').read(),open(f'{PROD}/Domain/DocumentBuilder.php').read())
# P2: migrations + rollbacks
mig=['2026_09_14_vehicle_plan_order_items.sql','2026_09_14_vehicle_plan_replan_release_state.sql','2026_09_17_partial_delivery_closures_composite_idempotency.sql','2026_09_18_delivery_rejection_returns.sql','2026_09_22_stock_movement_types.sql']
extra={f'database/migrations/{m}':rd(f'{API}/database/migrations/{m}') for m in mig}
extra.update({f'database/rollbacks/rollback_{m}':rd(f'{API}/database/rollbacks/rollback_{m}') for m in mig})
extra['database/rollbacks/README.md']=rd(API+'/database/rollbacks/README.md')
w(f'{OUT}/P2_schema_foundation/SHA256SUMS','\n'.join(f'{sha(v)}  {k}' for k,v in sorted(extra.items()))+'\n')
for k,v in extra.items(): w(f'{OUT}/P2_schema_foundation/files/{k}',v)
# P3
emit_files('P3_backend_convergence',P3_REPLACE+P3_NEW)
for rel in P3_REPLACE: diff_against_prod('P3_backend_convergence',rel,open(f'{API}/src/{rel}').read(),open(f'{PROD}/{rel}').read())
# P4-P6 routes only
for pkg,cur,prev in [('P4_enable_7e4_closure',r4,r1),('P5_enable_7f2_returns',r5,r4),('P6_enable_replan',r6,r5)]:
    emit_files(pkg,[],{'src/routes.php':cur}); diff_against_prod(pkg,'routes.php',cur,prev)
# P7 ops
ops={'scripts/backup_uploads.sh':rd(API+'/scripts/backup_uploads.sh'),'scripts/restore_drill.sh':rd(API+'/scripts/restore_drill.sh'),'scripts/run_backend_tests.sh':rd(API+'/scripts/run_backend_tests.sh'),
     'database/schema_migrations.sql':rd(API+'/database/schema_migrations.sql'),'database/MIGRATIONS.md':rd(API+'/database/MIGRATIONS.md')}
w(f'{OUT}/P7_operations/SHA256SUMS','\n'.join(f'{sha(v)}  {k}' for k,v in sorted(ops.items()))+'\n')
for k,v in ops.items(): w(f'{OUT}/P7_operations/files/{k}',v)
# P8 — retailer credit exposure (backend controllers only; frontend F2 is assembled separately, mirroring P1's F1)
emit_files('P8_retailer_exposure',P8_FILES)
for rel in P8_FILES: diff_against_prod('P8_retailer_exposure',rel,open(f'{API}/src/{rel}').read(),open(f'{PROD}/{rel}').read())
print('packages written under',OUT)

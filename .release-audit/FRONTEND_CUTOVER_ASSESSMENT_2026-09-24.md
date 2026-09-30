# Frontend cutover timing — compatibility assessment (2026-09-24)

Question asked: can the currently-live 7G4 frontend remain in service while `P1 → P7 → P3 → P9 → P8` deploy,
followed by one combined cutover? Proven from actual code and focused staging checks below — not assumed.

## Method

Pulled the complete, real, live production JS bundle (`ssh` + `sha256sum`/`grep` against
`~/domains/sadms.shop/public_html/assets/*.js`, read-only) and searched it directly for every new surface
each package introduces, rather than reasoning about the frontend in the abstract.

## P1 (Company Settings)

`grep -rl "\"/company\"\|company-settings" assets/*.js` on the live bundle: **zero matches.** The Company
Settings screen does not exist in the live build at all — no code path can call the new `PATCH /company`
route. Safe by absence, confirmed not assumed.

## P7 (Operations)

Cron/backup tooling only; registers no HTTP route and ships no frontend code. No surface to check.

## P9 (Document history)

Changes `DocumentBuilder.php` (PDF rendering internals — the live frontend never parses a PDF's content, only
requests/displays the binary) and adds the `CompanyController::update()` write gate (moot: P1's own guard,
once deployed, already refuses every write regardless of P9's presence, and P1's guard is confirmed the ONLY
write path to `tenants`). No JSON response shape the live frontend reads is changed by P9. Safe.

## P8 (Retailer credit exposure)

Adds `creditExposure`/`exposure` fields to `RetailerController`/`DashboardController` responses — additive
only (P8's own manifest, already tested for the reverse direction: new frontend/old backend). Checked the
current direction (old frontend/new backend) directly in the API client:
`apps/web/src/lib/api.ts` uses plain `axios` + `response.data`; a repo-wide search for `zod`/strict schema
validation found only two unrelated `JSON.parse()` call sites (`useRealtime.ts`, `podRecovery.ts`, neither
related to these controllers). No runtime schema rejects unknown fields anywhere in the frontend — additive
new keys are simply not read by old code, never a parse/validation failure. Safe, confirmed from the actual
API client code.

## P3 (Backend convergence, no new route)

P3's own manifest already documents API changes as additive-only across 36 endpoints, tested. No new
concern found specific to old-frontend compatibility **by itself** — but P3 is the point at which
capability-adjacent response fields (e.g. `activeVehiclePlanId`) start appearing, which matters for the next
section.

## P4/P5/P6 — the one real (but bounded, non-data-unsafe) finding

Searched the live bundle for the exact new route strings these three packages register
(`delivery-reconciliation/close-remaining`, `delivery-reconciliation/returns`, `release-for-replan`, taken
directly from each package's own `routes.php.diff`):

```
grep -o "delivery-reconciliation/close-remaining\|delivery-reconciliation/returns\|release-for-replan" assets/*.js
```

**Match found**: `OrderDetailPage-D7BTG_ho.js` (confirmed to be the chunk the live, currently-served
`index.html`'s own entry (`index-BOyDqvEC.js`) actually imports — not an orphaned old asset). Extracting
context around the match showed a real, functioning React Query mutation hook
(`mutationFn: s => J(\`/orders/${r}/delivery-reconciliation/close-remaining\`, s)`, with success/error
toasts wired) — not dead code.

Searched the **entire** live bundle for the current capability-registry key names
(`closeRemaining`, `receiveReturn`, `releaseForReplan` — the exact strings
`Support/Capabilities.php::all()` emits): **zero matches anywhere.** The live 7G4 build predates this
project's own capability-registry fix (the fix this codebase's own `RECOVERY_MATRIX.md` describes as
correcting exactly this class of problem: "the frontend used to infer backend support from whether a
response happened to contain a key... That inference turns on buttons whose endpoints still return 404").

Checked what the live bundle's button-visibility logic uses instead: a locally-computed flag referencing
`hasOwnProperty(raw, 'activeVehiclePlanId')`-style response-shape heuristics, not a capability signal.

Cross-checked THIS candidate's own current source (`apps/web/src/components/orders/
DeliveryReconciliationSection.tsx:205-212`) to confirm the fix is real and correctly implemented there:

```ts
supportsRelease: Object.prototype.hasOwnProperty.call(raw, 'activeVehiclePlanId')
    && (raw.capabilities === undefined || raw.capabilities.releaseForReplan === true),
```

i.e. the CURRENT source requires BOTH the data-shape signal AND (when a capability map is present) the
specific capability flag — correctly gated. The OLD, live build has only the first half of this check.

**Practical consequence, precisely stated**: once P3 deploys (adding response fields like
`activeVehiclePlanId`) but before the corresponding P4/P5/P6 route is registered, the OLD live frontend's
button for that action could appear clickable. If clicked, the request hits a route that genuinely does not
exist yet server-side → a clean 404, handled by the same generic error-toast path already tested (`onError:
async s => D.error(V(s).message)`). **No data is read, written, or corrupted** — server-side route
non-existence and RBAC are enforced independently of any frontend state, and this project's own migrations
(M1-M5) and controller code were built and verified with exactly this discipline. This is a UX rough edge
(a button that errors instead of staying hidden/disabled for a short window), not a safety gap.

## Conclusion

Every package from P1 through P8 is safe for the old frontend to remain live through, proven directly from
the live bundle's own content and the current API client's parsing behavior. P3 through P6 carry one
disclosed, bounded UX-only gap (not a data-safety gap) in the same span, because the live bundle predates the
capability-registry fix that exists specifically to prevent it. See the frontend candidate's own `MANIFEST.md`
for the resulting recommendation and the alternative (moving the single cutover earlier, to before P4) if
this window is judged unacceptable.

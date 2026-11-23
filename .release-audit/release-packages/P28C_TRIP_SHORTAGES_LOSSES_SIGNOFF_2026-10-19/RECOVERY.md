# P28c — recovery and rollback

**Rule:** once any P28c record exists (shortage, approved loss, linked recovery, damaged decision, correction, sign-off /
reopen), recovery is **recovery mode + fix forward** — never a code rollback.

| Situation | Action |
|---|---|
| Something looks wrong with stock-moving actions | `bash tools/7_reconciliation_mode.sh pause-receipts "<why>"` — refuses receipts, recoveries, return-to-stock decisions, stock-reducing corrections and sign-off; shortages, losses, dispose-only decisions, non-stock corrections and reopen still work; reads, print, Excel always work |
| Stop every trip-reconciliation write | `bash tools/7_reconciliation_mode.sh pause-all "<why>"` — refuses every P28b and P28c write (incl. Complete Plan) |
| Resume | `bash tools/7_reconciliation_mode.sh resume "<why>"` |
| A wrong entry | the app's **Correct** (reason required; refused, with the reason, when the goods went out again, the stock is already promised/used, or a later entry depends on it — nothing is changed then). Exceptional repairs: a separately reviewed procedure |
| A trip signed off too early | **Reopen** (reason required); the history keeps both |
| Code rollback | only `pause-all` + **zero** P28c records: `bash tools/9_rollback.sh <backup dir>` (P28b files + P28b1 index back; new file kept in the backup dir), then optionally `bash tools/9b_rollback_m13.sh` (the SQL refuses with any P28c row or RETURN_CORRECTION movement). Both refuse otherwise, with no override |

The P28b code-rollback script staged on the server is retired in step 8 (it would put P28a files over P28c). P28b1's
frontend rollback refuses by itself once the index changes; P28b's 9b refuses unless the P28a routes are live.

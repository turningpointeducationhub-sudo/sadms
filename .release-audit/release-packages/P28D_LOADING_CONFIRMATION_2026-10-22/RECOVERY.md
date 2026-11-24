# P28d — recovery

**Principle (unchanged since P28b): once P28d records exist, pause the risky part and fix forward. Older code is never
restored over P28d records.** P28d records = any loading check, any bypass window, any dispatch recorded as confirmed or
bypassed, any expected return recorded on confirmed loading (`P28D_RECORDS_SQL` in `tools/_p28d.sh`).

| Situation | What to do |
|---|---|
| Step 1–3 fails | Stop. Nothing of P28d is live (M14 alone is ignored by the P28c code). |
| Step 4 stops "new P28d route does not answer yet" | Gate ON, code installed: plan dispatch is refused by the database (fail-closed) until the new code answers; nothing else is affected. Retry `bash tools/4_install_backend.sh --verify-only`; if it keeps failing, `bash tools/9_rollback.sh <backup dir>` (switches the gate off first; no P28d record can exist yet). |
| Step 5/6 fails, **no P28d record yet** | `bash tools/9_rollback.sh <backup dir>` (switches the gate off first, restores the six P28c files and the previous index.html, removes the two new files, waits for the old code), then optionally `bash tools/9b_rollback_m14.sh`. Both refuse once any P28d record exists. |
| A defect blocks dispatch **after** records exist | Owner-authorised **emergency bypass** (exact rules in `design/DESIGN_P28d.md` §15): `bash tools/7_loading_bypass.sh enable --minutes <≤1440> --reason "…" --authorised-by "<owner>" --ref "<reference>" --i-have-owner-authorisation`. Dispatch is then possible only by choosing "Dispatch under emergency bypass"; those trips say "Loading not verified — emergency bypass". End it with `disable "<why>"` as soon as the fix is deployed; it lapses by itself at its expiry. Then fix forward (new package). |
| A defect in the trip view / labels only | Fix forward; nothing to pause (the labels change no stock or money). |
| P28b/P28c issue | Their own recovery mode (`P28C…/tools/7_reconciliation_mode.sh`) works unchanged; it does not pause loading checks or dispatch. |

`tools/8_retire_superseded_rollback_tools.sh --apply` (step 8) retires the staged P28c `9_rollback.sh`, which would put
P28b files over the P28d code. `--restore` puts it back.

# P28b — recovery after P28b records exist

**Rule:** once P28b has written anything (an expected return at Complete Plan, a receipt, a damaged-held record, a trip
completed under P28b), the operational recovery is **recovery mode on the P28b code, then fix forward**. Going back to
the ordinary P28a code is **not** a safe rollback and the tools refuse it: P28a does not read expected returns (pending
goods disappear from its screens), labels damaged-held goods "Written off", drops receipts of never-attempted goods from
its trip totals, and has no dispatched-order cancellation guard (cancelling would again restore stock without a count).
This was checked by running the P28a code over a database with P28b records (`evidence/rollback_P28a_code_with_P28b_records.log`).

## 1. Recovery mode (tools/7_reconciliation_mode.sh)

| Command | What stops | What keeps working |
|---|---|---|
| `pause-receipts "<why>"` | Record Receipt (trip) and Receive Rejected Return (order) — both refuse with a clear message; nothing is written | everything else |
| `pause-all "<why>"` | the above, plus Complete Plan (it writes expected returns), the legacy cancellation exception, and Close Remaining / Release for an order known only by its expected return | everything else |
| `resume "<why>"` | — | all writes again |
| `status` | — | shows go-live, mode, exception and the last five changes |

Always intact in recovery mode (tested: `test_trip_returns_p28b.php` section R, and `evidence/recovery_drill_P28b.log` on
real P28b records):
* **visibility and labels** — the trip view, order card, print and Excel show every expected return, receipt and
  damaged-held record exactly as before ("Damaged — held", "recorded at completion"), plus the pause message;
* **cancellation guard** — still refuses cancelling vehicle-dispatched orders (the P28b code stays installed);
* **duplicate-restock protections** — pending limit per source line, idempotency key + fingerprint; a retry of a receipt
  recorded before the pause still replays (200, nothing new); after resume a refused receipt sent again records once;
* **history** — no stock movement, return record, status history or audit row is changed or removed.

A pause **waits for receipts already in flight** (the control row is read with a shared lock inside every P28b write;
the tool's update needs the exclusive lock): when the tool returns, no P28b write can still commit, and every write that
starts afterwards sees the pause (tested: section R "barrier"). Every change is logged in `trip_reconciliation_control_log`.

## 2. Fix forward

1. `bash tools/7_reconciliation_mode.sh pause-receipts "<what looks wrong>"` (or `pause-all` if Complete Plan is involved).
2. Investigate with the read screens and the Excel (they keep working). Do not edit P28b rows by hand.
3. Prepare a corrective package **from the deployed P28b state** (same conventions: preflight compares live = P28b,
   backup, install, server check). If recorded rows themselves are wrong, the correction is a reviewed, owner-approved
   data fix in that package — P28b has no correction screen (that is P28c).
4. Install it, run its checks, then `bash tools/7_reconciliation_mode.sh resume "<fix reference>"`.

## 3. What the rollback tools allow

| Tool | Allowed when | Otherwise |
|---|---|---|
| `tools/9_rollback.sh` (P28b code → P28a) | writes are `ALL_PAUSED` **and** zero P28b records (counted after the pause barrier) | **refused, no override** (the earlier `ROLLBACK_AFTER_P28B_RECORDS=1` override is removed) |
| `tools/9b_rollback_m12.sh` (schema) | after 9, and the SQL itself finds zero P28b records | refused by the SQL |
| P28a's `tools/9_rollback.sh` (P28a → P27) | live `src/` is exactly the P28a state **and** M12 is absent | refused (added in the re-assembled P28a package) |
| P22_P23's, P26's (and P28a's) `tools/9_rollback.sh` in `~/release_staging` | — | they check only their own backup, never the live state, and would put older versions of P28b's files back (P22_P23: routes.php; P26: four domain services). **Step 8** retires exactly these three (listed with their sha256 in `tools/8_RETIRE_LIST.txt`): renamed in place, bytes unchanged, archived copy, note beside it, `--restore` available. P24, P25 and P27 rollback scripts restore none of P28b's files and are left alone. |

Not protected by any tool: copying files by hand from an old backup directory (`~/sadms_release_backups/*/replaced_files`).
Do not do that; tool 6 of the latest package detects such a change (whole-`src/` comparison).

**Last resort (owner decision only):** a full restore of the step-2 backup (database dump + files) brings back the exact
pre-P28b state but **loses every transaction since the backup** (orders, payments, deliveries, receipts). It is not a
scripted rollback and is not part of this package's procedure.

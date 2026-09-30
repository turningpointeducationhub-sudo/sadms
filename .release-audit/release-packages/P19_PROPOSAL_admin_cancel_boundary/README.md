# P19 — PROPOSAL ONLY · NOT APPROVED · NOT DEPLOYED · NOT MERGED

**Status (2026-09-29):** proposal for client decision (decision 4 in `HANDOVER/RELEASE_READINESS_P18.md` §7).
The application files in `files/` are **not** part of the working tree, the P18 baseline or production. Production
runs P18 (deployed 2026-09-29 13:20Z), where the Super Admin can still cancel dispatched/invoiced orders.

**What it would change:** no role (Super Admin included) may cancel an order once it is dispatched or has a tax
invoice; office cancellation of Pending/Approved/Packed orders is unchanged. 2 files, 13 changed lines on top of P18
(`P19_on_top_of_P18.diff`).

**Why it is separate:** it blocks a workflow the office uses today (157 post-dispatch cancellations in September).
The supported alternative (close remaining quantity → credit note → stock adjustment) and the cases it would make
harder are described in `HANDOVER/RELEASE_READINESS_P18.md` §2.

**Evidence (local, synthetic data):** `tests/test_p19_proposal.php` 14/14; P18 regression on the P19 tree 106/108
(the 2 expected office-cancellation checks change). Not run on the PHP 8.2 / MariaDB 11.8 rehearsal.

**Before any use:** client decision; rebase on the then-current production files; full test run; the P18 deployment
procedure (dependency order + cache pauses).

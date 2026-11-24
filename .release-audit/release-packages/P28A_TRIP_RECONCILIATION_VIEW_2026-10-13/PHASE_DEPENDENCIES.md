# P28a — dependencies on later phases (recorded 2026-10-13)

P28a is complete on its own and safe to run indefinitely without P28b–P28d. What it deliberately does NOT do, and
which later phase owns it (design: `work/P28_trip_stock_reconciliation_design/DESIGN.md`, revision 2):

| Gap left by P28a | Visible in P28a as | Owned by | Notes |
|---|---|---|---|
| Unattempted / unactioned quantity cannot be received | "Not attempted — no return record"; a calculation, not a record | **P28b** expectations at Complete Plan | No backfill for trips completed before P28b go-live (D4); boundary rules DESIGN §14.4 |
| Cancelling a vehicle-dispatched order still restores the full quantity without a receipt (unchanged since P26) | Trip view shows the order as "Order cancelled — restored by cancellation, not verified" | **P28b** cancellation guard, same release as receipts (§14.3) | Cannot ship in P28a: would strand unattempted orders until expectations exist |
| Receipt is one step (Restock / Write Off), no receiving godown or verifier field | Existing dialog, plus unit labels and the whole-unit rule | **P28b** Verify & Approve, godown, verifier | |
| Damaged goods = Write Off only | "Written off" | **P28b** DAMAGED_RECEIVED held; **P28c** dispose / restock after inspection (D1 = a) | |
| No "missing" classification, no driver explanation field | "Pending return" | **P28c** shortages (admin-recorded, D3) | |
| No reversal / correction, no recovery after a loss | — | **P28c** §14.6 | |
| No trip sign-off | Trip states: In progress / Outstanding / All quantities accounted | **P28c** sign-off | "All accounted" in P28a is a derived status, not a sign-off |
| Loading not recorded | "Planned quantities only — physical loading is not recorded" | **P28d** versioned loading confirmation (§14.1) | Never labelled "loaded" before P28d |
| Plan-detail "Current delivery progress" tile counts a partly delivered (OUT_FOR_DELIVERY) order as Pending | unchanged | later, with Complete Plan changes | Shares DeliveryProgressClassifier with Complete Plan, so not a read-only change |
| Existing Delivery Reconciliation card shows UTC times as if local (e.g. 01:28 pm for 06:58 pm IST) | unchanged on that card; the new trip screen shows IST correctly | separate small fix | Pre-existing display issue found during P28a review; not changed here |

Every later phase must start from **this** package's deployed state (P27 + P25 files + P28a's six files), never
from the raw P27 work tree (pre-P25 AuthController / RetailerController / index.php).

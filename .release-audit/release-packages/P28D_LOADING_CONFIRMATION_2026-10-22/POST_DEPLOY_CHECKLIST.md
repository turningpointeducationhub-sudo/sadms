# P28d — post-deploy checklist (owner, signed in; LOOK ONLY unless a real trip is being loaded)

Do not create test orders, test plans or test dispatches in production. A real loading check is recorded only when a real
vehicle is being loaded.

1. Any plan that was PLANNED before the deployment (listed by step 1 / in the backup's `planned_plans_at_backup.txt`):
   the plan page shows the **Loading check** card "Loading not checked"; **Dispatch Vehicle** is disabled and its tooltip
   says "Confirm loaded quantities first". Do not press anything to test.
2. A trip already out (DISPATCHED before the deployment), e.g. VP/2026-27/00018: Trip Stock Reconciliation says
   **"Loading not recorded (dispatched before loading confirmation started)"**; no loading check is shown for it.
3. When the next real vehicle is loaded: Confirm Loaded Quantities lists every planned line; entering the counted
   quantities shows "✓ matches" or "Short by …"; after recording, the card shows "Loading matched · LC-n" (or "Short ·
   LC-n" with dispatch blocked). The Dispatch dialog shows the check, who confirmed it, when, and how long ago.
   If a plan is reopened after a check, the card says "No current valid check" and "No current valid loading check.
   Confirm loaded quantities again before dispatch." with the earlier checks still in history (do not reopen to test).
4. After that real dispatch: the trip view says "Loaded: confirmed LC-n by … — every line as planned"; stock and invoice
   behave exactly as before (one deduction, one invoice).
5. Phone: the same card, the count form as one card per line, and the dispatch review.
6. Emergency bypass is OFF (`bash tools/7_loading_bypass.sh status` on the server shows "OFF").
Still pending from earlier releases: P28c phone / Excel / legacy-trip checks, genuine receipt posting and its stock
effect (only when a real return happens).

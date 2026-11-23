# P34 deployment log

- 2026-10-28: packaged and rehearsed locally (deploy → failure detection → guarded rollback → redeploy, ALL PASS;
  `evidence/rehearsal_P34.log`). **NOT DEPLOYED** — awaiting the owner's review and the exact approval wording (MANIFEST §A).
- 2026-10-28 (owner review round 1, "keep P34 local"): p34_check extended from 8 to 11 checks per company (all nine
  filters alone and with two values, combinations incl. all nine, line-based totals, all option lists, downloads with
  filters, salesperson permissions incl. another salesperson's ID) plus INFO "differences from the old report" in tool 1.
  Rehearsal re-run ALL PASS, with tamper cases (doubled revenue, wrong State filter, salesperson scope removed) each FAILing
  step 5. Handover suite: identical P33/P34 failure on its stale 61-table DB; 112/112 on both with a production-state schema.
  §A tool hashes changed accordingly. **Still NOT deployed.**
- 2026-10-28 (owner review round 2, labels + mixed units, "keep P34 local"):
  * Hindi/Marathi labels were applied exactly as given. "Taxable" → "Taxable amount". The tax card was verified to show
    the GST + cess on the eligible orders' lines, not collected payments; it is renamed "Tax amount" with no calculation
    change.
  * Group-by and measure-by phrases now have their own keys (no "तारीखनुसार"). `sr.wise` and `sr.quantityMixed` were removed.
    There are now 110 `sr.*` keys.
  * Mixed units: Measure by → Quantity no longer ranks or charts a sum across units. It needs one unit (chosen
    automatically when there is only one). A "Quantity by unit" card was added. Weight and volume still use the saved line
    values.
  * New backend hashes 78232093… / a4b1a19b…; frontend index f51443e8… (MANIFEST §A updated).
  * Backend 43/43 (PHP 8.5, PHP 8.2.33, production-state schema). vitest 1107/1107. p34_check on the preview 11/11 per
    company. Browser checks re-run. Rehearsal re-run ALL PASS. **Still NOT deployed.**
- 2026-10-28 (owner review round 3, simplified view controls, frontend only):
  * "Group by" → "Show report by"; "Measure by" → "Chart metric". Defaults stay Retailer wise + Revenue.
  * Added the help text "Filters select the sales. These controls choose how the results are displayed." The subtitle
    was aligned. Hindi and Marathi are equivalent. There are now 112 `sr.*` keys.
  * Unit is shown only for Quantity: one unit → shown read-only and used automatically; several → a selector.
  * Backend unchanged (78232093… / a4b1a19b… / d128ec86…). New frontend index cc3f0626… (MANIFEST §A updated).
  * vitest 1109/1109, tsc clean. Browser 27/27 + 31/31. Rehearsal re-run. **Still NOT deployed.**
- 2026-10-28 07:28:27Z (server clock): **DEPLOYED** to sadms.shop on the owner's exact §A approval.
  * Backup: `~/sadms_release_backups/pre_p34_20261028_072732Z`.
  * Steps 1–5 ALL PASS, and the functional check on live data passed 11/11 (preflight, install and server check).
  * Live index: cc3f0626…. Rollback: `tools/9_rollback.sh <backup> --check` first. Full record:
    `../P34_server_steps_2026-10-28.log` and `../DEPLOYMENT_LOG.md`.

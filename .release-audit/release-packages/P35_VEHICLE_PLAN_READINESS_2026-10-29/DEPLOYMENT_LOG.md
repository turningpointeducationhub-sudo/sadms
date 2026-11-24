# P35 deployment log

- 2026-10-29: the read-only production existing-data report was run over the existing SSH access, on the owner's
  authorisation for that report only. Nothing was changed. (`evidence/prod_report_p35_20261029.txt`, MANIFEST §0e.)
- 2026-10-29 (revision 1): packaged and rehearsed locally. **NOT DEPLOYED.**
- 2026-10-29 (revision 2, owner decisions round 2):
  * Wording fixes in en/hi/mr. The readiness messages now give the correction path.
  * Tests added: historical orders with the switch on; waiting-plan correction paths; wording parity.
  * The P35 test now stops its server workers.
  * New docs: the waiting-plans correction checklist and the baseline failures.
  * Rebuilt and rehearsed again (`evidence/rehearsal_P35.log`). **NOT DEPLOYED. The switch is not enabled for any
    company. No plan or order was corrected.** Awaiting the owner's exact approval wording (MANIFEST §A). Enabling the
    switch needs a separate approval (POST_DEPLOY_CHECKLIST C).
- 2026-10-29 (revision 3, isolation check):
  * Tools 1, 3 and 5 verify that SADMS's connections run at READ COMMITTED and stop otherwise.
  * Validated locally (`evidence/isolation_check_validation.log`: REPEATABLE READ server, `init_connect` override and
    code override each FAIL; READ COMMITTED passes, with and without PROCESS).
  * Rehearsed with a non-root application user on a READ COMMITTED simulated server, including both STOP cases.
  * New tool hashes in MANIFEST §A. **NOT DEPLOYED; switch OFF everywhere; no plan, order or database setting changed.**
- 2026-10-29 09:27–09:30Z: **DEPLOYED to sadms.shop** on the owner's exact MANIFEST §A approval.
  * Steps 1–5 ALL PASS; step 5 passed in full on its single run.
  * Backup: `/home/u339720665/sadms_release_backups/pre_p35_20261029_092757Z`.
  * Live: index.html 056f2734…, src/ 107 files, routes bd196252…, ledger 34.
  * The switch is OFF for every company. No plan, order or database setting was changed.
  * Details: `../DEPLOYMENT_LOG.md`, `../P35_server_steps_2026-10-29.log`.
  * POST_DEPLOY_CHECKLIST A1–A9: **pending** (owner).

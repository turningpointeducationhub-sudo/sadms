# P36 deployment log

- 2026-11-02: packaged and rehearsed locally (rehearsal_P36.log, ALL PASS). **Not deployed.** Awaiting the owner's exact
  approval (MANIFEST §A) and all-clears from the other active sessions before any ssh.
- **DEPLOYED 2026-11-02 05:49:22–05:50:41Z (server clock)** — steps 1–5 ALL PASS (step 5 run once).
  - Backup `pre_p36_20261102_054937Z`; live index 7ee514a3, routes bd196252, src 107, ledger 34.
  - Details: `../DEPLOYMENT_LOG.md` and `../P36_server_steps_2026-11-02.log`.
  - Rollback order: P36 → P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d.
  - Package `SHA256SUMS` kept unchanged (cb96fcab…). It now flags only this file, because this post-deploy record was appended.
- Pending: the owner's signed-in checks (POST_DEPLOY_CHECKLIST A) and the CA's real Tally import (C). No Tally compatibility is claimed.

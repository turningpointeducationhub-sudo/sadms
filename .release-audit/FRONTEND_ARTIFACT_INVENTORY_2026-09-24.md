# Frontend artifact inventory — 2026-09-24

Checked every package that supplies a frontend build, against the four questions asked: does the actual
`index.html` exist, do all referenced assets exist, do the files match that package's own manifest, is the
source revision/snapshot identifiable. **A hash manifest alone is not a deployable frontend package** —
applied literally below.

## Preservation done first

Before any further build could overwrite `apps/web/dist/`, the state as found (the most current locally
integrated build, from before this task's own rebuild) was archived to
`.release-audit/frontend_archives/integrated_20260924_083059Z/`: the actual `dist/` (136 files), a `source/`
snapshot (`src/`, `index.html`, `package.json`, `tsconfig*.json`, `vite.config.*`), a copy of the root
`package-lock.json`, and `BUILD_ENV.txt` (Node `v26.3.1`, npm `11.16.0`, Vite `^6.0.7`, capture timestamp).
This archive's own `dist/` was independently confirmed **byte-for-byte identical to P10's own recorded
`frontend/DIST_MANIFEST.sha256`** (full 136-file diff, zero differences) — meaning P10, uniquely among the
three packages below, had a real, physically-present, currently-buildable frontend at the moment this task
began.

## P1 — Company settings (F1)

* `index.html` (sha256 `3d6f1bc4ae6a…`, dated 2026-09-22): **does not exist** as a physical file anywhere
  found (only the hash in `frontend/DIST_MANIFEST.sha256`).
* Referenced assets (136 total, 111 claimed "new"): **do not exist** either — only hashes.
* Match against the package's own manifest: not checkable — there is nothing to check the manifest against.
* Source revision identifiable: **no.** `apps/web` is not a git repository, and no other timestamped snapshot
  of the source tree as it stood on 2026-09-22 (before P8's same-day frontend changes, per P1's own manifest
  note, and well before P9/P10) was found anywhere searched (`backups/`, `apps/backups/`, home-directory zip
  archives, the isolated `sfa-oms-wt-vps-client-report` worktree — whose own git history starts from a
  2026-09-23 baseline, already past P1).
* **Missing payload.**

## P9 — Document history

* `index.html` (sha256 `17da7a85a039…`, dated 2026-09-23 11:15): **does not exist** as a physical file.
* Assets: **do not exist** — hash manifest only, no upload list even provided (unlike P1's).
* Source revision identifiable: **no**, same reasoning as P1 — the current tree has moved on (P10's later
  work, captured up to 2026-09-23 23:34, per `INTEGRATED_SOURCE_BASELINE.md`) and no intermediate snapshot
  matching P9's own capture time (11:15) was found.
* **Missing payload.**

## P10 — VPS Client Report

* `index.html` (sha256 `961a6ab83b87…`): **exists** — confirmed byte-identical to the current integrated
  build's own `index.html` (verified directly, not assumed).
* Assets: **exist** — full 136-file diff between the current `apps/web/dist/` and P10's own
  `frontend/DIST_MANIFEST.sha256` is empty; every file matches.
* Match against its own manifest: **yes, exactly** — this is the one package whose manifest is currently a
  true, deployable description of real files.
* Source revision identifiable: **yes** — the current integrated tree at capture time, consistent with
  `INTEGRATED_SOURCE_BASELINE.md`'s own 2026-09-24 statement that P9+P10 are both merged into it.
* **Not missing — the only one of the three with a real, currently reproducible payload**, though see the
  candidate package's own note on why even this exact hash set is not expected to survive a future rebuild
  (Vite's chunk hashes are not stable across separate build invocations from identical source — verified).

## P8 — Retailer credit exposure

* No separate `frontend/` directory exists for P8 at all — by design, per its own manifest: "P8's two page
  changes ship inside P1's own single dist build." It has no independent frontend artifact to assess.

## Conclusion

Two of three frontend-supplying packages (P1, P9) have **no deployable frontend payload** — their
`DIST_MANIFEST.sha256` files are historical records of builds that no longer exist anywhere reachable, not
packages. This is why a new, real, actually-built, verified candidate was prepared —
`.release-audit/release-packages/FRONTEND_FINAL_combined_candidate_2026-09-24/` — rather than attempting to
promise reconstruction of either historical build without an authoritative source snapshot to reconstruct it
from. See that candidate's own `MANIFEST.md` for its build provenance, verification evidence, and the
resulting cutover-timing recommendation.

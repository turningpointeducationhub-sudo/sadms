# Rollback scripts (schema)

One rollback per forward migration in `../migrations/`. Every script is **guarded**: it refuses (SIGNAL 45000) rather than
destroy data — if the objects it would drop already hold rows, it stops and says so. A guarded refusal is the correct outcome
after the feature has been used; recovery then follows `docs/OPERATIONS.md` (restore into a scratch DB, reviewed scoped fix).

Rehearsed on MariaDB 11.8.9 (the production engine) against a restore of a real production backup; see
`.release-audit/release-packages/`. Run a rollback **only** after taking a fresh backup, in reverse order of the forward
migrations: `2026_09_22` -> `2026_09_18` -> `2026_09_17` -> `2026_09_14_release_state` -> `2026_09_14_order_items`.

Apply with: `mysql <db> < rollback_file.sql`

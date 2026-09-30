# Production-stack rehearsal (PHP 8.2.33 + MariaDB 11.8.9)

Local PHP/MySQL differ from production (PHP 8.2.33, MariaDB 11.8.9). This reproduces the production stack:

```bash
docker build -t sadms-php82 .                                     # PHP 8.2 + production extension set + `mysql` wrapper to the MariaDB container
docker run -d --name sadms-mariadb-rehearsal -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 -p 3307:3306 mariadb:11.8
docker network create sadms-rehearsal-net && docker network connect sadms-rehearsal-net sadms-mariadb-rehearsal
# load each test database's structure into MariaDB (mysqldump --no-data --set-gtid-purged=OFF, collation utf8mb4_unicode_ci)
# copy apps/api-php to a temp dir and rewrite putenv('DB_HOST=127.0.0.1') -> putenv('DB_HOST=sadms-mariadb-rehearsal') in test_*.php
docker run --rm --network sadms-rehearsal-net -v <tempdir>:/app sadms-php82 bash /app/run_slice.sh 1 31   # then 32 70
```
Result 2026-09-21: 61 files, 1206 assertions, 0 failures. Findings this surfaced (all harness, none product): stale `php -S` servers on fixed ports; tests that shell out to a bare `mysql -u root` (no host) silently hit the wrong server unless the wrapper is present.

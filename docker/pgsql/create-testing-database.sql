-- `testing` is the database of the Pest suites that run one process (a focused run, `composer test` merges its workers into
-- `testing_test_N`, which Laravel creates). The Responsive suite drives a real browser and runs on its own, so it has its own:
-- `RefreshDatabase` starts every run with `migrate:fresh`, which would drop the tables under any other run on the same database.
SELECT 'CREATE DATABASE testing'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'testing')\gexec
SELECT 'CREATE DATABASE testing_responsive'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'testing_responsive')\gexec

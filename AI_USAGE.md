## Tools Used
LLM for scaffolding, architecture planning, and test boilerplate.

## Where AI Helped
- **Initial environment & containerization:** Setting up `docker/php/Dockerfile` (`php:8.4-cli` with `pdo_pgsql` and `composer`), `php.ini` (`memory_limit=128M`), `composer.json`, and `phpunit.xml`.
- **Schema & CLI scaffolding:** Structuring `DatabaseConfig`, `ConnectionFactory`, `SchemaManager`, and `bin/sync create-schema` to comply with PSR-12 and `strict_types`.

## Where AI Output Was Wrong / Needed Correcting

### CONSTRAINT chk_enrolments_dates did not check ends_at == starts_at
- **How I caught it: Manual review
- **Fix:** In src/Database/SchemaManager.php, change CONSTRAINT chk_enrolments_dates CHECK (ends_at >= starts_at) to CONSTRAINT chk_enrolments_dates CHECK (ends_at > starts_at)

### Change store location of the default preview uploads to avoid permission error and keep repository tree clean
- **How I caught it: Manual review
- **Fix:** In public/index.php, change : __DIR__ . '/../storage/previews'; to : sys_get_temp_dir() . '/enrolment-sync-previews';
## Tools Used
LLM for scaffolding, architecture planning, and test boilerplate.

## Where AI Helped
- **Initial environment & containerization:** Setting up `docker/php/Dockerfile` (`php:8.4-cli` with `pdo_pgsql` and `composer`), `php.ini` (`memory_limit=128M`), `composer.json`, and `phpunit.xml`.
- **Schema & CLI scaffolding:** Structuring `DatabaseConfig`, `ConnectionFactory`, `SchemaManager`, and `bin/sync create-schema` to comply with PSR-12 and `strict_types`.

## Where AI Output Was Wrong / Needed Correcting

### CONSTRAINT chk_enrolments_dates did not check ends_at == starts_at
- **Fix:** In src/Database/SchemaManager.php, change CONSTRAINT chk_enrolments_dates CHECK (ends_at >= starts_at) to CONSTRAINT chk_enrolments_dates CHECK (ends_at > starts_at)

### Default preview uploads can cause permission issues and pollute repository working tree
- **Fix:** In public/index.php, change : __DIR__ . '/../storage/previews'; to : sys_get_temp_dir() . '/enrolment-sync-previews';

### testImports200kRowsWithinMemoryConstraint test is not isolated
- **Context:** The test only check the memory peak usage not to exceed 128M. Previous tests can already occupies some of the memory usage which results in this test does not accurately measure the memory usage of the import process.
- **Fix:** Isolate the import operation into its own process with 32M limit
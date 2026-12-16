## Tools Used
Multiple LLM from different providers are used for scaffolding, architecture planning, SQL staging queries, frontend boilerplate, test cases, README, and adversarial review.

## Where AI Helped
- **Initial environment & containerization:** Setting up `docker/php/Dockerfile` (`php:8.4-cli` with `pdo_pgsql` and `composer`), `php.ini` (`memory_limit=128M`), `composer.json`, and `phpunit.xml`.
- **Schema, CLI & import core:** Structuring `DatabaseConfig`, `ConnectionFactory`, `SchemaManager`, `bin/sync`, and PostgreSQL `TEMP TABLE` batching/classification in `ImportEngine`.
- **HTTP API, Web UI & MCP server:** Building `ApiRouter`, `PreviewStorage`, the React + TypeScript (Vite) interface in `web/`, and the token-gated stdio MCP server (`bin/mcp`).

## Where AI Output Was Wrong / Needed Correcting

### 1. `CONSTRAINT chk_enrolments_dates` allowed zero-duration enrolments (`ends_at == starts_at`)
- **How I caught it:** Manual review of the generated DDL in `SchemaManager.php` against the `ends_before_start` validation rule.
- **Fix:** Changed `CONSTRAINT chk_enrolments_dates CHECK (ends_at >= starts_at)` to `CONSTRAINT chk_enrolments_dates CHECK (ends_at > starts_at)` in `src/Database/SchemaManager.php` (matching `RowValidator`, which rejects `$endsAt <= $startsAt`).

### 2. Default preview upload path risked container permission errors and repo clutter
- **How I caught it:** Reviewing `public/index.php` and considering how Docker bind-mounts `./:/app` with non-root permissions and how `PreviewStorage` retains uploaded CSVs/rejects after `apply`.
- **Fix:** Changed the `UPLOAD_DIR` fallback in `public/index.php` from `__DIR__ . '/../storage/previews'` to `sys_get_temp_dir() . '/enrolment-sync-previews'`, keeping transient files in container temp space and matching `ApiRouterTest`.

### 3. `testImports200kRowsWithinMemoryConstraint` did not isolate process memory
- **How I caught it:** Reviewing the test and noticing `memory_get_peak_usage(true)` inside PHPUnit includes memory allocated by PHPUnit itself and earlier tests, rather than measuring the import command cleanly in isolation (and only tested `execute()`, not `--dry-run --format=json`).
- **Fix:** Rewrote the test in `tests/Import/ImportEngineTest.php` to execute `php -d memory_limit=32M bin/sync import` in separate subprocesses for both `--dry-run --format=json` and real apply, verifying 200,000 rows succeed well below the `128M` limit.

### 4. Added extra `ReasonCode` values outside the brief's allowed set
- **How I caught it:** Cross-checking `src/Import/ReasonCode.php`, `src/Import/RowValidator.php`, and the UI filter options against the exact 8 reason codes listed in the briefing (`ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`).
- **Fix:** Removed `invalid_role` and `invalid_status` from `ReasonCode` (and avoided adding `field_too_long`), mapped invalid enum and max-length failures in `RowValidator` to `ReasonCode::MissingField` while keeping the specific message in `error_detail`, updated `web/src/types.ts` and `web/src/App.tsx`, and documented the decision in `DECISIONS.md`.

### 5. Missing max-length check on `first_name` (255), `last_name` (255), `course_code` (64)
- **How I caught it:** Auditing `src/Import/RowValidator.php` against the `VARCHAR` column limits in `SchemaManager.php` and `_staging_enrolments`, noticing that only `email` (`320`) was length-checked—so an oversized name or course code in a dirty CSV would crash the batch insert in PostgreSQL instead of skipping the row.
- **Fix:** Added `mb_strlen` checks on the normalised `first_name` (`<= 255`), `last_name` (`<= 255`), and `course_code` (`<= 64`) in `src/Import/RowValidator.php` (classified as `ReasonCode::MissingField` with the field limit detail in `error_detail`).


### 6. `.env` port collision (`DB_PORT`) and unforwarded environment variables in `docker-compose.yml`
- **How I caught it:** Auditing hardcoded values and `.env` wiring across `docker-compose.yml`, `.env.example`, `public/index.php`, `web/vite.config.ts`, `web/src/api.ts`, and `README.md`. Found that `docker-compose.yml` reused `${DB_PORT:-5432}` for both `db`'s host port mapping (`"${DB_PORT:-5432}:5432"`) and `api`'s `DB_PORT` environment variable—so changing `DB_PORT` in `.env` (e.g., to avoid a host conflict) broke `api` → `db` connections because PostgreSQL inside the container still listens on `5432`. In addition, `docker-compose.yml` did not forward `CORS_ORIGIN`, `UPLOAD_DIR`, or `VITE_API_BASE_URL`, hardcoded `VITE_API_PROXY_TARGET`, and `.env.example` omitted those variables plus `WEB_PORT`.
- **Fix:** Fixed `api.environment.DB_PORT` to `5432` in `docker-compose.yml` (keeping `${DB_PORT:-5432}` for `db`'s host port mapping), forwarded `CORS_ORIGIN`, `UPLOAD_DIR`, `VITE_API_PROXY_TARGET`, and `VITE_API_BASE_URL` from `.env`, and added the missing variables (`WEB_PORT`, `CORS_ORIGIN`, `UPLOAD_DIR`, `VITE_API_PROXY_TARGET`, `VITE_API_BASE_URL`) to `.env.example`.

### 7. Missing test cases
- **How I caught it:** Auditing `tests/Import/RowValidatorTest.php` and `tests/Import/ImportEngineTest.php`. Found missing coverage for `ends_at < starts_at` (only `==` was tested), partial imports leaving absent DB rows untouched, and role updates across separate non-conflicting imports.
- **Fix:** Added tests in `tests/Import/RowValidatorTest.php` for `ends_at < starts_at`, and added tests in `tests/Import/ImportEngineTest.php` verifying absent DB rows remain untouched and `(email, course_code)` role updates succeed across imports.
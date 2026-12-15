# Enrolment Sync

CSV-to-PostgreSQL enrolment synchronisation tool sharing one PHP 8.4 import core across a CLI, HTTP API, React + TypeScript Web UI, and an optional stdio MCP server.

---

## Architecture

All interfaces delegate to one shared core (`EnrolmentSync\Import\ImportEngine`):

```text
                ┌──────────────────────────┐
                │   CLI (bin/sync)         │
                ├──────────────────────────┤
CSV Upload / ──▶│   HTTP API (public/)     │──▶ ImportEngine (src/Import/) ──▶ PostgreSQL 16
File Path       ├──────────────────────────┤      ├─ CsvReader (streaming)
                │   Web UI (web/ Vite)     │      ├─ RowValidator + FieldNormaliser
                ├──────────────────────────┤      ├─ AucklandTimeParser (NZ → UTC)
                │   MCP Server (bin/mcp)   │      └─ Temp-table staging & upsert
                └──────────────────────────┘
```

- **Import Core (`src/Import/`)**: Streaming CSV reader (`CsvReader`), field normalisation (`FieldNormaliser`), `Pacific/Auckland` → `UTC` DST-aware parser (`AucklandTimeParser`), row validation (`RowValidator`), and batched PostgreSQL temp-table classification/upsert (`ImportEngine`).
- **CLI (`bin/sync`, `src/Cli/`)**: `create-schema` and `import` (`--dry-run`, `--format=json|text`).
- **HTTP API (`public/index.php`, `src/Http/`)**: Multipart preview upload, SQL-filtered/paginated preview rows, transactional apply, `rejects.csv` download, and stored enrolments / import run history.
- **Web UI (`web/`)**: React + TypeScript (Vite) UI for uploading CSVs, filtering diffs, applying imports, inspecting stored enrolments/runs, and downloading `rejects.csv`.
- **MCP Server (`bin/mcp`, `src/Mcp/`)**: Optional stdio JSON-RPC server exposing `preview_import` and `apply_import`.

---

## Design Highlights & Invariants

### Memory & Streaming (`200k+` rows under `memory_limit=128M`)
- `CsvReader` streams rows via a PHP generator (`fgetcsv`) instead of loading the CSV into memory.
- `ImportEngine` inserts validated and invalid rows into session-scoped PostgreSQL `TEMP TABLE ... ON COMMIT DROP` tables in batches of `1,000`.
- Classification, deduplication, DB diffing, preview filtering/search, and pagination execute in PostgreSQL; CLI JSON streaming and `rejects.csv` export stream back in keyset-paginated chunks of `2,000`.

### Preview-Before-Apply Safety
- **CLI `--dry-run`** and **HTTP `preview()`** run the entire staging and classification pipeline inside a PostgreSQL transaction that always executes `ROLLBACK`, guaranteeing zero database writes.
- **HTTP `/api/imports/{id}/apply`** marks the preview session as applied and returns `409 Conflict` if applied twice.
- **MCP `apply_import`** refuses to execute unless passed an unused `approval_token` issued by `preview_import` for the exact same file path and SHA-256 content hash.

### Classification Evaluation Order & Domain Invariants
1. **Validation first (`skip`)**: `missing_field` (including invalid `role`/`status` enums or oversized fields), `invalid_email`, `bad_date`, `ends_before_start`. Invalid rows take no part in duplicate or role-conflict checks.
2. **In-file duplicates (`skip`)**: Same `(email, course_code, role)` — first occurrence wins; later rows are skipped (`stale_source` if strictly older `source_updated_at`, otherwise `duplicate_in_file`).
3. **In-file role conflicts (`conflict`)**: Same `(email, course_code)` with multiple distinct roles — every occurrence is flagged `role_conflict_in_file` and none are written.
4. **Database diff (`create` / `update` / `unchanged` / `skip`)**:
   - **Identity key**: `UNIQUE (email, course_code)` in PostgreSQL (one active role per user per course).
   - **Never regress**: If `file.source_updated_at < db.source_updated_at`, the row is skipped as `stale_source`.
   - **Idempotency**: Re-importing identical normalised rows classifies them as `unchanged` without modifying `enrolments`.
   - **Date bounds**: `CHECK (ends_at > starts_at)` rejects zero-duration or inverted ranges.
   - **Timezones**: Input timestamps have no offsets and are parsed as `Pacific/Auckland` (rejecting non-existent DST spring-forward gap times) and stored as `UTC` (`TIMESTAMPTZ`).
   - **Concurrency safety**: Applied imports acquire `pg_advisory_xact_lock(74839201)` so simultaneous CLI/HTTP/MCP runs serialize cleanly without race conditions.

See [`DECISIONS.md`](DECISIONS.md) for how intentional spec ambiguities were resolved.

---

## Configuration

All runtime settings are configured via environment variables (copy `.env.example` to `.env` to override defaults):

| Variable | Default | Description |
|---|---|---|
| `DB_HOST` | `db` | PostgreSQL hostname |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | PostgreSQL database name |
| `DB_USER` | `sync` | PostgreSQL user |
| `DB_PASSWORD` | `sync` | PostgreSQL password |
| `API_PORT` | `8000` | Host port exposed for the PHP HTTP API |
| `WEB_PORT` | `5173` | Host port exposed for the Vite Web UI |
| `CORS_ORIGIN` | `*` | `Access-Control-Allow-Origin` header value |
| `UPLOAD_DIR` | `sys_get_temp_dir()/enrolment-sync-previews` | Directory for HTTP preview CSVs, metadata, and `rejects.csv` |
| `VITE_API_PROXY_TARGET` | `http://api:8000` | Vite dev-server `/api` proxy target |
| `VITE_API_BASE_URL` | `""` (relative `/api`) | Optional explicit API base URL for production builds |

---

## Quick Start (Docker)

```bash
docker compose up -d --build
```

On startup, `docker-compose.yml` automatically:
1. Starts PostgreSQL 16 and waits for `pg_isready`.
2. Installs Composer dependencies (if `vendor/` is missing), runs `php bin/sync create-schema`, and starts the PHP API on `http://localhost:8000`.
3. Installs npm dependencies inside a named volume and starts the Vite Web UI on `http://localhost:5173`.

Check service health with `docker compose ps`.

---

## Usage

### CLI
```bash
# Create/verify PostgreSQL schema (idempotent)
docker compose exec api php bin/sync create-schema

# Dry-run JSON diff output (never writes to DB)
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json

# Apply import with text summary
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv
```

### HTTP API
- `GET /api/health` — Health check
- `POST /api/imports/preview` — Multipart `file` upload; returns `preview_id`, `summary`, `has_rejects`, and paginated `rows`
- `GET /api/imports/{preview_id}/rows?action=&reason=&q=&limit=&offset=` — Filter and paginate preview rows
- `POST /api/imports/{preview_id}/apply` — Applies previewed import in an advisory-locked transaction (`409` if already applied)
- `GET /api/imports/{preview_id}/rejects` — Downloads `rejects.csv` (original columns + `action`, `reason`, `error_detail`)
- `GET /api/enrolments?q=&limit=&offset=` — Search and paginate stored enrolments
- `GET /api/import-runs` — Lists the 20 most recent applied import runs

### Web UI
Open `http://localhost:5173` to:
1. Upload a CSV and inspect the unfiltered summary cards alongside filterable/searchable diff rows.
2. Download `rejects.csv` for skipped/conflicted rows.
3. Click **Apply Import** to commit changes and browse **Enrolments** and **Import Runs**.

### MCP Server (Optional Bonus)
Run the stdio MCP server inside the `api` container:
```bash
docker compose exec -i api php bin/mcp
```
Exposed tools:
- `preview_import` (`{ "file_path": "..." }`) — Runs a dry-run preview and issues a single-use `approval_token` bound to the file path and SHA-256 hash.
- `apply_import` (`{ "file_path": "...", "approval_token": "..." }`) — Refuses to run without a valid, unused token from `preview_import` for the exact same file.

---

## Testing & Linting

```bash
# Run PHPUnit suite (requires running db service)
docker compose exec api composer test

# Check PSR-12 coding standard across src, tests, and public
docker compose exec api composer lint

# Type-check and build the TypeScript frontend
docker compose exec web npm run typecheck && docker compose exec web npm run build
```

### Test Coverage Overview
- `tests/Config/DatabaseConfigTest.php` — Env parsing, defaults, and invalid port/missing var rejection.
- `tests/Database/SchemaManagerTest.php` — Idempotent schema creation.
- `tests/Import/AucklandTimeParserTest.php` — NZDT/NZST → UTC conversion, DST spring-forward gap rejection, DST fall-back determinism, invalid dates.
- `tests/Import/FieldNormaliserTest.php` — Email, apostrophe/hyphenated name, course code, and notes normalisation.
- `tests/Import/RowValidatorTest.php` — Missing fields, invalid emails, bad dates, and `ends_at <= starts_at` checks.
- `tests/Import/ImportEngineTest.php` — CLI `--dry-run --format=json` contract on `sample/enrolments_sample.csv`, duplicate/stale precedence, idempotency & never-regress, `rejects.csv` generation, preview filtering/pagination, and a 200,000-row subprocess import under `-d memory_limit=32M`.
- `tests/Http/ApiRouterTest.php` — End-to-end preview, row filtering, apply, `409` double-apply guard, `rejects.csv` download, enrolments search, and import runs endpoints.
- `tests/Mcp/McpServerTest.php` — Token-gating enforcement between `preview_import` and `apply_import`.

---

## Additional Documentation
- [`DECISIONS.md`](DECISIONS.md) — Spec ambiguities and design decisions.
- [`AI_USAGE.md`](AI_USAGE.md) — How AI was used and concrete corrections made.
- [`docs/CONVENTIONS.md`](docs/CONVENTIONS.md) — Code, Git, and testing conventions.
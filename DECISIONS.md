# Design Decisions & Ambiguities

## 1. Enrolment Identity Key (`email` + `course_code`)
- **Ambiguity:** The brief does not explicitly state the database uniqueness constraint—whether an enrolment is uniquely keyed by `(email, course_code)` or `(email, course_code, role)`.
- **Decision:** Enforce `UNIQUE (email, course_code)` in PostgreSQL.
- **Rationale:** The classification rules define `role_conflict_in_file` as two rows with the same `email + course` and *different roles*, which implies a person holds at most one role per course at a time. Using `(email, course_code)` enforces this invariant in the database and allows a future non-conflicting import to update a user's role in a course.

## 2. Extra `notes` Column in Sample CSV
- **Ambiguity:** The brief lists 9 CSV columns (`email` through `source_updated_at`), whereas `sample/enrolments_sample.csv` includes a 10th column `notes` (empty on most rows, populated on row 20).
- **Decision:** Include a nullable `notes TEXT NULL` column on `enrolments`, and parse CSV headers by column name so both 9-column and 10-column files are accepted without failing.
- **Rationale:** Real exports contain `notes`; mapping by header name supports both formats cleanly without breaking strict validation on the 9 required fields.

## 3. Rule 1 (File Is Source of Truth) vs. Rule 2 (Never Regress Data) — Stale File Row vs. Newer DB Row
- **Ambiguity:** Rule 1 states that after import the DB matches the file, while Rule 2 states that if a row's `source_updated_at` is older than what is stored, the stored value must be kept.
- **Decision:** Rule 2 takes precedence (`skip` with reason `stale_source` when `file.source_updated_at < db.source_updated_at`), preserving the stored DB row. When `file.source_updated_at >= db.source_updated_at`, compare normalised fields (`first_name`, `last_name`, `role`, `starts_at`, `ends_at`, `status`, `notes`): update if any differ, otherwise mark `unchanged`.
- **Rationale:** Prevents older upstream exports from regressing newer corrections already recorded in PostgreSQL while keeping re-imports idempotent.

## 4. Database Rows Absent from the Imported File
- **Ambiguity:** Rule 1 ("after import, DB matches the file") could imply deleting or suspending existing DB rows not present in the CSV, or leaving them untouched if CSVs can be partial/incremental exports.
- **Decision:**  Don't delete DB data that don't exist in the imported CSV.
- **Rationale:** Imported CSV may represent a single faculty, subset, or corrected `rejects.csv` re-upload; deleting or suspending absent rows would cause unintended data loss.

## 5. `duplicate_in_file` vs. `stale_source` Ordering
- **Ambiguity:** The specification lists the evaluation order as (2) `duplicate_in_file` ("later row with same `email+course+role` as an earlier row; first occurrence wins, later is skipped") followed by (3) `stale_source` ("same, but the later row's `source_updated_at` is older; skipped"), without specifying whether those two rules act as a strict first-match `if/elseif` pipeline or whether the more specific condition takes precedence. For example, if line 3 has `source_updated_at=2026-03-10` and line 7 (same email, course, and role) has `source_updated_at=2026-02-20`, a strict pipeline assigns `duplicate_in_file` (leaving `stale_source` unreachable for in-file duplicates, including on empty-DB dry runs), whereas specificity-first assigns `stale_source`. Both produce the same `skip` action and identical database state, but emit different `reason` strings in JSON output.
- **Decision:** Specificity wins for in-file duplicates with the same `email+course+role`: the first occurrence wins; any later duplicate with a strictly older `source_updated_at` is classified as `stale_source`, and any later duplicate with an equal or newer `source_updated_at` is classified as `duplicate_in_file` (still skipped).
- **Rationale:** Rule 3's phrasing ("same, but the later row's `source_updated_at` is older") explicitly describes a narrower subset of Rule 2. Checking `stale_source` before falling back to `duplicate_in_file` keeps both reason codes reachable and meaningful (especially during empty-DB `--dry-run` checks) while preserving first-occurrence-wins semantics.

## 6. `Pacific/Auckland` DST Gaps and Overlaps
- **Ambiguity:** Input timestamps have no UTC offsets and represent local `Pacific/Auckland` time. Spring-forward DST transitions create non-existent local times (e.g., `02:30` on transition day), and fall-back transitions create ambiguous local times that occur twice.
- **Decision:** Parse local timestamps using PHP's `DateTimeZone('Pacific/Auckland')` with `createFromFormat` + strict round-trip verification (`$parsed->format($format) === $trimmed`), rejecting non-existent spring-forward gap times as `bad_date`, resolving ambiguous fall-back times deterministically via PHP's `DateTimeZone` rules, and converting all valid instants to `UTC`.
- **Rationale:** PHP's `DateTimeImmutable` silently shifts non-existent spring-forward local times forward by an hour instead of failing. Round-trip verification prevents silent data corruption on invalid gap timestamps while relying on standard IANA `tzdata` rules for valid DST offsets and repeatable fall-back resolution.

## 7. Name, Email, and Course Code Normalisation
- **Ambiguity:** The brief requires normalising names (for display) and emails (as identity key) without specifying exact casing/whitespace rules (e.g., handling apostrophes like `O'Brien`, hyphens, internal multiple spaces, or `course_code` casing/whitespace).
 **Decision:** Trim and lowercase `email`; trim, collapse internal whitespace, and segment-title-case `first_name`/`last_name` across spaces, hyphens (`-`), and apostrophes (`'`) (e.g., `o'BRIEN` → `O'Brien`, `jean-luc` → `Jean-Luc`); strip whitespace and uppercase `course_code`; trim and lowercase `role`/`status`; trim `notes` with empty strings stored as `null`.
- **Rationale:** Data comes from multiple exporting systems with inconsistent formatting. Deterministic normalisation guarantees that `USER15@EXAMPLE.COM` and `user15@example.com` map to the same identity key, names like `O'Brien` display cleanly instead of `O'brien`, and re-importing inconsistently cased exports remains idempotent.

## 8. `ends_before_start` Boundary (`ends_at > starts_at`)
- **Ambiguity:** Whether a zero-duration enrolment (`ends_at == starts_at`) is valid or should be rejected.
- **Decision:** Enforce `CHECK (ends_at > starts_at)` in the database and reject any row where `ends_at <= starts_at` as `ends_before_start`.
- **Rationale:** Zero-duration enrolments are invalid in a course-enrolment domain; requiring `ends_at` to be strictly after `starts_at` prevents meaningless empty intervals.

## 9. Invalid `role`/`status` Enums and Oversized Field Reason Codes
- **Ambiguity:** The brief specifies a fixed set of 8 reason codes (`ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`) and does not define dedicated codes for invalid `role`/`status` values or strings exceeding column limits (`first_name`/`last_name` > 255, `course_code` > 64).
- **Decision:** Validate `role` (`student`/`teacher`/`assistant`), `status` (`active`/`suspended`), and column max lengths in `RowValidator`, rejecting failures as `action = skip` with `reason = missing_field` while reporting the exact cause (e.g., `Invalid role: ...`, `first_name exceeds maximum length of 255 characters`) in `error_detail` and `rejects.csv`.
- **Rationale:** Keeps `--dry-run --format=json` strictly compliant with the 8 specified reason codes, prevents PostgreSQL `CHECK` or `VARCHAR` errors from aborting an entire batch, and preserves clear diagnostics for users.
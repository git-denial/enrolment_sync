import { useCallback, useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import {
  applyPreview,
  fetchEnrolments,
  fetchImportRuns,
  fetchPreviewRows,
  getRejectsDownloadUrl,
  previewCsv,
} from './api';
import type {
  ApplyResponse,
  EnrolmentRecord,
  ImportRun,
  PreviewResponse,
} from './types';

type Tab = 'import' | 'enrolments' | 'runs';

const PAGE_SIZE = 50;

const ACTION_OPTIONS = ['all', 'create', 'update', 'unchanged', 'skip', 'conflict'] as const;
const REASON_OPTIONS = [
  'all',
  'ok',
  'missing_field',
  'invalid_email',
  'invalid_role',
  'invalid_status',
  'bad_date',
  'ends_before_start',
  'duplicate_in_file',
  'stale_source',
  'role_conflict_in_file',
] as const;

export function App() {
  const [activeTab, setActiveTab] = useState<Tab>('import');

  // Upload & preview state
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [applyResult, setApplyResult] = useState<ApplyResponse | null>(null);
  const [actionFilter, setActionFilter] = useState<string>('all');
  const [reasonFilter, setReasonFilter] = useState<string>('all');
  const [searchQuery, setSearchQuery] = useState<string>('');
  const [previewOffset, setPreviewOffset] = useState<number>(0);
  const [busy, setBusy] = useState<boolean>(false);
  const [error, setError] = useState<string | null>(null);

  // Stored enrolments state
  const [enrolments, setEnrolments] = useState<EnrolmentRecord[]>([]);
  const [enrolmentsTotal, setEnrolmentsTotal] = useState<number>(0);
  const [enrolmentSearch, setEnrolmentSearch] = useState<string>('');
  const [enrolmentOffset, setEnrolmentOffset] = useState<number>(0);

  // Import runs history
  const [runs, setRuns] = useState<ImportRun[]>([]);

  const loadEnrolments = useCallback(async (q: string, offset: number) => {
    setError(null);
    try {
      const data = await fetchEnrolments(q, PAGE_SIZE, offset);
      setEnrolments(data.rows);
      setEnrolmentsTotal(data.total);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load enrolments');
    }
  }, []);

  const loadRuns = useCallback(async () => {
    setError(null);
    try {
      const data = await fetchImportRuns();
      setRuns(data.runs);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load import runs');
    }
  }, []);

  useEffect(() => {
    if (activeTab === 'enrolments') {
      void loadEnrolments(enrolmentSearch, enrolmentOffset);
    } else if (activeTab === 'runs') {
      void loadRuns();
    }
  }, [activeTab, enrolmentOffset, enrolmentSearch, loadEnrolments, loadRuns]);

  const handleUploadSubmit = async (e: FormEvent) => {
    e.preventDefault();
    if (!selectedFile) {
      setError('Please choose a CSV file first.');
      return;
    }

    setBusy(true);
    setError(null);
    setApplyResult(null);
    setActionFilter('all');
    setReasonFilter('all');
    setSearchQuery('');
    setPreviewOffset(0);

    try {
      const data = await previewCsv(selectedFile, PAGE_SIZE, 0);
      setPreview(data);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Preview upload failed');
    } finally {
      setBusy(false);
    }
  };

  const refreshPreviewRows = useCallback(
    async (
      previewId: string,
      nextAction: string,
      nextReason: string,
      nextQuery: string,
      nextOffset: number,
    ) => {
      setBusy(true);
      setError(null);
      try {
        const data = await fetchPreviewRows(previewId, {
          action: nextAction,
          reason: nextReason,
          q: nextQuery,
          limit: PAGE_SIZE,
          offset: nextOffset,
        });
        setPreview(data);
      } catch (err) {
        setError(err instanceof Error ? err.message : 'Failed to filter preview rows');
      } finally {
        setBusy(false);
      }
    },
    [],
  );

  const handleApply = async () => {
    if (!preview || preview.applied) {
      return;
    }

    setBusy(true);
    setError(null);
    try {
      const res = await applyPreview(preview.preview_id);
      setApplyResult(res);
      setPreview({
        ...preview,
        applied: true,
        has_rejects: res.has_rejects,
        summary: res.summary,
      });
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to apply import');
    } finally {
      setBusy(false);
    }
  };

  const summary = applyResult?.summary ?? preview?.summary ?? null;

  return (
    <div className="container">
      <header className="header">
        <div>
          <h1>Enrolment Sync</h1>
          <p className="subtitle">
            Upload SIS CSV exports, inspect diffs, apply safely, and download rejects.
          </p>
        </div>
        <nav className="tabs">
          <button
            type="button"
            className={activeTab === 'import' ? 'tab active' : 'tab'}
            onClick={() => setActiveTab('import')}
          >
            Import &amp; Preview
          </button>
          <button
            type="button"
            className={activeTab === 'enrolments' ? 'tab active' : 'tab'}
            onClick={() => setActiveTab('enrolments')}
          >
            Enrolments
          </button>
          <button
            type="button"
            className={activeTab === 'runs' ? 'tab active' : 'tab'}
            onClick={() => setActiveTab('runs')}
          >
            Import Runs
          </button>
        </nav>
      </header>

      {error && <div className="alert error">{error}</div>}

      {activeTab === 'import' && (
        <main>
          <section className="card">
            <form className="upload-form" onSubmit={handleUploadSubmit}>
              <input
                type="file"
                accept=".csv,text/csv"
                onChange={(e) => setSelectedFile(e.target.files?.[0] ?? null)}
              />
              <button type="submit" disabled={busy || !selectedFile}>
                {busy ? 'Processing...' : 'Preview Import'}
              </button>
            </form>
          </section>

          {applyResult && (
            <div className="alert success">
              Applied <strong>{applyResult.filename}</strong>: {applyResult.summary.created}{' '}
              created, {applyResult.summary.updated} updated, {applyResult.summary.unchanged}{' '}
              unchanged, {applyResult.summary.skipped} skipped, {applyResult.summary.conflict}{' '}
              conflicts.
            </div>
          )}

          {preview && summary && (
            <section className="card">
              <div className="preview-header">
                <div>
                  <h2>Preview: {preview.filename}</h2>
                  <p className="muted">
                    Status: {preview.applied ? 'Applied' : 'Dry-run preview (not yet written)'}
                  </p>
                </div>
                <div className="actions">
                  {preview.has_rejects && (
                    <a
                      className="btn secondary"
                      href={getRejectsDownloadUrl(preview.preview_id)}
                      download="rejects.csv"
                    >
                      Download rejects.csv
                    </a>
                  )}
                  <button
                    type="button"
                    className="btn primary"
                    disabled={busy || preview.applied}
                    onClick={handleApply}
                  >
                    {preview.applied ? 'Already Applied' : 'Apply Import'}
                  </button>
                </div>
              </div>

              <div className="summary-grid">
                <div className="stat">
                  <span>Total</span>
                  <strong>{summary.total_rows}</strong>
                </div>
                <div className="stat create">
                  <span>Create</span>
                  <strong>{summary.created}</strong>
                </div>
                <div className="stat update">
                  <span>Update</span>
                  <strong>{summary.updated}</strong>
                </div>
                <div className="stat unchanged">
                  <span>Unchanged</span>
                  <strong>{summary.unchanged}</strong>
                </div>
                <div className="stat skip">
                  <span>Skip</span>
                  <strong>{summary.skipped}</strong>
                </div>
                <div className="stat conflict">
                  <span>Conflict</span>
                  <strong>{summary.conflict}</strong>
                </div>
              </div>

              <div className="filters">
                <label>
                  Action
                  <select
                    value={actionFilter}
                    onChange={(e) => {
                      const next = e.target.value;
                      setActionFilter(next);
                      setPreviewOffset(0);
                      void refreshPreviewRows(preview.preview_id, next, reasonFilter, searchQuery, 0);
                    }}
                  >
                    {ACTION_OPTIONS.map((opt) => (
                      <option key={opt} value={opt}>
                        {opt}
                      </option>
                    ))}
                  </select>
                </label>

                <label>
                  Reason
                  <select
                    value={reasonFilter}
                    onChange={(e) => {
                      const next = e.target.value;
                      setReasonFilter(next);
                      setPreviewOffset(0);
                      void refreshPreviewRows(preview.preview_id, actionFilter, next, searchQuery, 0);
                    }}
                  >
                    {REASON_OPTIONS.map((opt) => (
                      <option key={opt} value={opt}>
                        {opt}
                      </option>
                    ))}
                  </select>
                </label>

                <label className="search-label">
                  Search
                  <input
                    type="search"
                    placeholder="Email, name, or course..."
                    value={searchQuery}
                    onChange={(e) => {
                      const next = e.target.value;
                      setSearchQuery(next);
                      setPreviewOffset(0);
                      void refreshPreviewRows(
                        preview.preview_id,
                        actionFilter,
                        reasonFilter,
                        next,
                        0,
                      );
                    }}
                  />
                </label>
              </div>

              <div className="table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th>Line</th>
                      <th>Action</th>
                      <th>Reason</th>
                      <th>Email</th>
                      <th>Name</th>
                      <th>Course</th>
                      <th>Role</th>
                      <th>Status</th>
                      <th>Detail</th>
                    </tr>
                  </thead>
                  <tbody>
                    {preview.rows.length === 0 ? (
                      <tr>
                        <td colSpan={9} className="empty">
                          No rows match the current filter.
                        </td>
                      </tr>
                    ) : (
                      preview.rows.map((row) => (
                        <tr key={row.line}>
                          <td>{row.line}</td>
                          <td>
                            <span className={`badge ${row.action}`}>{row.action}</span>
                          </td>
                          <td>
                            <code>{row.reason}</code>
                          </td>
                          <td>{row.email}</td>
                          <td>
                            {[row.first_name, row.last_name].filter(Boolean).join(' ')}
                          </td>
                          <td>{row.course_code}</td>
                          <td>{row.role}</td>
                          <td>{row.status}</td>
                          <td>{row.error_detail ?? ''}</td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>

              <div className="pagination">
                <span>
                  Showing {preview.rows.length} of {preview.filtered_total} matching rows
                </span>
                <div className="page-buttons">
                  <button
                    type="button"
                    disabled={busy || previewOffset === 0}
                    onClick={() => {
                      const nextOffset = Math.max(0, previewOffset - PAGE_SIZE);
                      setPreviewOffset(nextOffset);
                      void refreshPreviewRows(
                        preview.preview_id,
                        actionFilter,
                        reasonFilter,
                        searchQuery,
                        nextOffset,
                      );
                    }}
                  >
                    Previous
                  </button>
                  <button
                    type="button"
                    disabled={busy || previewOffset + PAGE_SIZE >= preview.filtered_total}
                    onClick={() => {
                      const nextOffset = previewOffset + PAGE_SIZE;
                      setPreviewOffset(nextOffset);
                      void refreshPreviewRows(
                        preview.preview_id,
                        actionFilter,
                        reasonFilter,
                        searchQuery,
                        nextOffset,
                      );
                    }}
                  >
                    Next
                  </button>
                </div>
              </div>
            </section>
          )}
        </main>
      )}

      {activeTab === 'enrolments' && (
        <section className="card">
          <div className="preview-header">
            <h2>Stored Enrolments ({enrolmentsTotal})</h2>
            <input
              type="search"
              placeholder="Search email, name, or course..."
              value={enrolmentSearch}
              onChange={(e) => {
                setEnrolmentSearch(e.target.value);
                setEnrolmentOffset(0);
              }}
            />
          </div>
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Email</th>
                  <th>Name</th>
                  <th>Course</th>
                  <th>Role</th>
                  <th>Status</th>
                  <th>Starts (UTC)</th>
                  <th>Ends (UTC)</th>
                  <th>Source Updated (UTC)</th>
                  <th>Notes</th>
                </tr>
              </thead>
              <tbody>
                {enrolments.length === 0 ? (
                  <tr>
                    <td colSpan={9} className="empty">
                      No enrolments found.
                    </td>
                  </tr>
                ) : (
                  enrolments.map((item) => (
                    <tr key={item.id}>
                      <td>{item.email}</td>
                      <td>
                        {item.first_name} {item.last_name}
                      </td>
                      <td>{item.course_code}</td>
                      <td>{item.role}</td>
                      <td>{item.status}</td>
                      <td>{item.starts_at}</td>
                      <td>{item.ends_at}</td>
                      <td>{item.source_updated_at}</td>
                      <td>{item.notes ?? ''}</td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
          <div className="pagination">
            <span>
              Showing {enrolments.length} of {enrolmentsTotal}
            </span>
            <div className="page-buttons">
              <button
                type="button"
                disabled={enrolmentOffset === 0}
                onClick={() => setEnrolmentOffset(Math.max(0, enrolmentOffset - PAGE_SIZE))}
              >
                Previous
              </button>
              <button
                type="button"
                disabled={enrolmentOffset + PAGE_SIZE >= enrolmentsTotal}
                onClick={() => setEnrolmentOffset(enrolmentOffset + PAGE_SIZE)}
              >
                Next
              </button>
            </div>
          </div>
        </section>
      )}

      {activeTab === 'runs' && (
        <section className="card">
          <h2>Recent Import Runs</h2>
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>ID</th>
                  <th>Source</th>
                  <th>Total</th>
                  <th>Created</th>
                  <th>Updated</th>
                  <th>Unchanged</th>
                  <th>Skipped</th>
                  <th>Conflict</th>
                  <th>Imported At (UTC)</th>
                </tr>
              </thead>
              <tbody>
                {runs.length === 0 ? (
                  <tr>
                    <td colSpan={9} className="empty">
                      No import runs recorded yet.
                    </td>
                  </tr>
                ) : (
                  runs.map((run) => (
                    <tr key={run.id}>
                      <td>{run.id}</td>
                      <td>{run.source_name}</td>
                      <td>{run.total_rows}</td>
                      <td>{run.created_count}</td>
                      <td>{run.updated_count}</td>
                      <td>{run.unchanged_count}</td>
                      <td>{run.skipped_count}</td>
                      <td>{run.conflict_count}</td>
                      <td>{run.created_at}</td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </section>
      )}
    </div>
  );
}

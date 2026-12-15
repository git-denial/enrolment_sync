export type RowAction = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export type ReasonCode =
  | 'ok'
  | 'missing_field'
  | 'invalid_email'
  | 'invalid_role'
  | 'invalid_status'
  | 'bad_date'
  | 'ends_before_start'
  | 'duplicate_in_file'
  | 'stale_source'
  | 'role_conflict_in_file';

export interface ImportSummary {
  total_rows: number;
  created: number;
  updated: number;
  unchanged: number;
  skipped: number;
  conflict: number;
  dry_run: boolean;
}

export interface PreviewRow {
  line: number;
  action: RowAction;
  reason: ReasonCode;
  error_detail: string | null;
  email: string;
  first_name: string;
  last_name: string;
  course_code: string;
  role: string;
  status: string;
}

export interface PreviewResponse {
  preview_id: string;
  filename: string;
  applied: boolean;
  has_rejects: boolean;
  summary: ImportSummary;
  filtered_total: number;
  limit: number;
  offset: number;
  rows: PreviewRow[];
}

export interface ApplyResponse {
  preview_id: string;
  filename: string;
  applied: boolean;
  has_rejects: boolean;
  summary: ImportSummary;
}

export interface EnrolmentRecord {
  id: number;
  email: string;
  first_name: string;
  last_name: string;
  course_code: string;
  role: string;
  starts_at: string;
  ends_at: string;
  status: string;
  source_updated_at: string;
  notes: string | null;
  updated_at: string;
}

export interface EnrolmentsResponse {
  total: number;
  limit: number;
  offset: number;
  rows: EnrolmentRecord[];
}

export interface ImportRun {
  id: number;
  source_name: string;
  total_rows: number;
  created_count: number;
  updated_count: number;
  unchanged_count: number;
  skipped_count: number;
  conflict_count: number;
  created_at: string;
}

export interface ImportRunsResponse {
  runs: ImportRun[];
}

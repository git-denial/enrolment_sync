import type {
  ApplyResponse,
  EnrolmentsResponse,
  ImportRunsResponse,
  PreviewResponse,
} from './types';

const API_BASE = import.meta.env.VITE_API_BASE_URL ?? '';

interface ApiErrorPayload {
  error?: string;
}

async function parseJsonOrThrow<T>(response: Response): Promise<T> {
  if (!response.ok) {
    let message = `Request failed (${response.status})`;
    try {
      const data = (await response.json()) as ApiErrorPayload;
      if (typeof data.error === 'string' && data.error.length > 0) {
        message = data.error;
      }
    } catch {
      // Ignore non-JSON error body
    }
    throw new Error(message);
  }
  return (await response.json()) as T;
}

export async function previewCsv(
  file: File,
  limit = 100,
  offset = 0,
): Promise<PreviewResponse> {
  const form = new FormData();
  form.append('file', file);

  const params = new URLSearchParams({
    limit: String(limit),
    offset: String(offset),
  });

  const res = await fetch(`${API_BASE}/api/imports/preview?${params.toString()}`, {
    method: 'POST',
    body: form,
  });
  return parseJsonOrThrow<PreviewResponse>(res);
}

export async function fetchPreviewRows(
  previewId: string,
  filters: {
    action?: string;
    reason?: string;
    q?: string;
    limit?: number;
    offset?: number;
  },
): Promise<PreviewResponse> {
  const params = new URLSearchParams();
  if (filters.action && filters.action !== 'all') {
    params.set('action', filters.action);
  }
  if (filters.reason && filters.reason !== 'all') {
    params.set('reason', filters.reason);
  }
  if (filters.q && filters.q.trim() !== '') {
    params.set('q', filters.q.trim());
  }
  params.set('limit', String(filters.limit ?? 100));
  params.set('offset', String(filters.offset ?? 0));

  const res = await fetch(`${API_BASE}/api/imports/${previewId}/rows?${params.toString()}`);
  return parseJsonOrThrow<PreviewResponse>(res);
}

export async function applyPreview(previewId: string): Promise<ApplyResponse> {
  const res = await fetch(`${API_BASE}/api/imports/${previewId}/apply`, {
    method: 'POST',
  });
  return parseJsonOrThrow<ApplyResponse>(res);
}

export function getRejectsDownloadUrl(previewId: string): string {
  return `${API_BASE}/api/imports/${previewId}/rejects`;
}

export async function fetchEnrolments(
  q = '',
  limit = 50,
  offset = 0,
): Promise<EnrolmentsResponse> {
  const params = new URLSearchParams({
    limit: String(limit),
    offset: String(offset),
  });
  if (q.trim() !== '') {
    params.set('q', q.trim());
  }
  const res = await fetch(`${API_BASE}/api/enrolments?${params.toString()}`);
  return parseJsonOrThrow<EnrolmentsResponse>(res);
}

export async function fetchImportRuns(): Promise<ImportRunsResponse> {
  const res = await fetch(`${API_BASE}/api/import-runs`);
  return parseJsonOrThrow<ImportRunsResponse>(res);
}

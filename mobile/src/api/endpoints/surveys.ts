import { ApiError, authorizedFetch, bindApiClient, request, type ApiBinding } from '../client';

export interface SurveyQuestion {
  label: string;
  type: 'text' | 'rating' | 'single' | 'multiple';
  options: string[];
  required: boolean;
}

export interface SurveyAttachmentMeta {
  name: string;
  mime: string;
  size_bytes: number;
  is_image: boolean;
}

export interface SurveyEvidenceUpload {
  uri: string;
  name: string;
  type: 'image/jpeg' | 'image/png' | 'image/webp' | 'application/pdf';
}

export interface SurveyListItem {
  id: number;
  title: string;
  description: string | null;
  starts_at: string | null;
  ends_at: string | null;
  published_at: string | null;
  status: 'published' | 'closed';
  external_url?: string | null;
  require_evidence?: boolean;
  submitted: boolean;
  closed: boolean;
}

export interface SurveyForm {
  id: number;
  title: string;
  description: string | null;
  ends_at: string | null;
  external_url?: string | null;
  require_evidence?: boolean;
  questions: SurveyQuestion[];
  submitted: boolean;
  submitted_attachment?: SurveyAttachmentMeta | null;
}

export interface SurveyListing {
  data: SurveyListItem[];
  meta: { page: number; pages: number; total: number };
  counts: { all: number; available: number; submitted: number; closed: number };
  has_profile: boolean;
}

export function listing(filters: { status?: string }, binding?: ApiBinding): Promise<SurveyListing> {
  const params = new URLSearchParams({ status: filters.status ?? 'all' });
  return (binding ? bindApiClient(binding).request : request)<SurveyListing>(`api/v1/surveys?${params.toString()}`);
}

export function form(id: number, binding?: ApiBinding): Promise<{ data: SurveyForm }> {
  return (binding ? bindApiClient(binding).request : request)<{ data: SurveyForm }>(`api/v1/surveys/${id}`);
}

/** Answers are indexed by question position: string | 1-5 | option index | option indexes. */
export async function submit(
  id: number,
  answers: unknown[],
  binding?: ApiBinding,
  evidence?: SurveyEvidenceUpload | null,
): Promise<{ data: { response_id: number } }> {
  if (!evidence) {
    return (binding ? bindApiClient(binding).request : request)<{ data: { response_id: number } }>(`api/v1/surveys/${id}/submit`, {
      method: 'POST',
      body: { answers },
    });
  }

  const client = bindApiClient(binding);
  return client.run(async () => {
    const formData = new FormData();
    formData.append('answers', JSON.stringify(answers));
    formData.append('evidence_attachment', evidence as unknown as FormDataValue);
    const response = await authorizedFetch(`api/v1/surveys/${id}/submit`, { method: 'POST', body: formData }, client);
    client.assertCurrent();
    const payload = (await response.json().catch(() => null)) as
      | { data?: { response_id: number }; error?: { code: string; message: string } }
      | null;
    client.assertCurrent();
    if (!response.ok || !payload?.data) {
      throw new ApiError(response.status, payload?.error ?? { code: 'submit_failed', message: 'The survey could not be submitted.' });
    }
    return { data: payload.data };
  });
}

/** Fetches the respondent's own uploaded evidence image as a credential-free data URI for inline display. */
export async function attachmentDataUri(id: number, binding?: ApiBinding): Promise<string | null> {
  const client = bindApiClient(binding);
  return client.run(async signal => {
    const response = await authorizedFetch(`api/v1/surveys/${id}/attachment`, { method: 'GET' }, client);
    client.assertCurrent();
    if (response.status === 404) {
      return null;
    }
    if (!response.ok) {
      throw new ApiError(response.status, { code: 'attachment_unavailable', message: 'Evidence attachment could not be loaded.' });
    }
    const contentType = response.headers.get('Content-Type')?.split(';')[0].trim().toLowerCase();
    if (contentType !== 'image/jpeg' && contentType !== 'image/png' && contentType !== 'image/webp') {
      return null;
    }
    const blob = await response.blob();
    client.assertCurrent();
    return new Promise<string>((resolve, reject) => {
      const reader = new FileReader();
      const abort = () => {
        try { reader.abort(); } catch { /* Reader may have already finished. */ }
        finish(new Error('Evidence preview could not be read.'));
      };
      const finish = (error?: unknown) => {
        signal.removeEventListener('abort', abort);
        try {
          client.assertCurrent();
          if (error) { reject(error); }
          else if (typeof reader.result === 'string') { resolve(reader.result); }
          else { reject(new Error('Evidence preview could not be read.')); }
        } catch (failure) { reject(failure); }
      };
      reader.onload = () => finish();
      reader.onerror = reader.onabort = () => finish(new Error('Evidence preview could not be read.'));
      signal.addEventListener('abort', abort, { once: true });
      if (signal.aborted) { abort(); return; }
      try { reader.readAsDataURL(blob); } catch (error) { finish(error); }
    });
  });
}

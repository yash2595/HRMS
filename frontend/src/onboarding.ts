import { api, apiBlob } from './api';

export type Page<T> = { data: T[]; meta?: { current_page: number; last_page: number; total: number } };
export type DocumentItem = {
  id: number; document_type: string; verification_status: string; employment_history_id?: number | null;
  employment_evidence_period?: string | null; size_bytes?: number; uploaded_at_utc?: string;
};
export type PolicyItem = {
  id: number; policy_type: string; version: string; title?: string | null; sha256: string;
  media_type: 'pdf' | 'mp4'; original_filename?: string | null; size_bytes?: number;
  mandatory: boolean; accepted: boolean; read_completed: boolean; content_url: string;
};
export type Orientation = {
  configured: boolean; content_version: string | null; duration_seconds: number | null; max_playback_rate: number;
  position_seconds: number; verified_position_seconds: number; completed_at_utc: string | null;
  content_url: string | null; player_provider?: 'private_file' | 'youtube'; playback_session_id?: string | null;
  next_event_sequence?: number;
};
export type CandidateSnapshot = {
  status: { stage: string; review_notes: string | null };
  personal: Record<string, unknown>;
  addresses: Record<string, unknown>;
  classification: Record<string, unknown>;
  employment: Record<string, unknown>;
  education: Page<Record<string, unknown>>;
  documents: Page<DocumentItem>;
  policies: PolicyItem[];
  orientation: Orientation;
  emergencyContacts: Page<Record<string, unknown>>;
};

export type EmploymentClassification = {
  employment_category: 'fresher' | 'experienced';
  declared_experience_years?: number;
  declared_experience_months?: number;
  previous_employer_count?: number;
};

export function buildEmploymentClassification(input: Record<string, string>): EmploymentClassification {
  if (input.employment_category === 'fresher') return { employment_category: 'fresher' };
  if (input.employment_category !== 'experienced') throw new Error('Choose fresher or experienced.');
  const years = Number(input.declared_experience_years);
  const months = Number(input.declared_experience_months);
  const employers = Number(input.previous_employer_count);
  if (!Number.isInteger(years) || years < 0 || years > 100
    || !Number.isInteger(months) || months < 0 || months > 11 || (years === 0 && months === 0)
    || !Number.isInteger(employers) || employers < 1 || employers > 100) {
    throw new Error('Experienced candidates need non-zero experience and a valid previous-employer count.');
  }
  return { employment_category: 'experienced', declared_experience_years: years,
    declared_experience_months: months, previous_employer_count: employers };
}

export function onboardingDashboardAllowed(stage: string): boolean {
  return stage === 'not_required' || stage === 'approved';
}

export const onboardingSections = [
  'Reset password',
  'Policies',
  'Orientation video',
  'Personal details',
  'Addresses & contacts',
  'Education',
  'Work history',
  'Documents',
  'Review & submit',
] as const;

export function onboardingPoliciesComplete(policies: PolicyItem[]): boolean {
  return policies.length > 0 && policies.every((policy) => policy.accepted);
}

export function onboardingVideoComplete(orientation: Orientation): boolean {
  return Boolean(orientation.configured && orientation.completed_at_utc);
}

export function youtubePlayerUrl(
  contentUrl: string,
  origin = typeof window !== 'undefined' ? window.location.origin : '',
  startSeconds = 0,
): string {
  try {
    const url = new URL(contentUrl);
    if (!/^https:\/\/(www\.)?youtube(-nocookie)?\.com$/i.test(url.origin)) return contentUrl;
    url.searchParams.set('enablejsapi', '1');
    if (/^https?:\/\//i.test(origin)) {
      url.searchParams.set('origin', origin);
    } else {
      url.searchParams.delete('origin');
    }
    if (!url.searchParams.has('widgetid')) {
      url.searchParams.set('widgetid', '1');
    }
    const safeStart = Math.max(0, Math.floor(Number.isFinite(startSeconds) ? startSeconds : 0));
    if (safeStart > 0 && !url.searchParams.has('start')) {
      url.searchParams.set('start', String(safeStart));
    }
    return url.toString();
  } catch {
    return contentUrl;
  }
}

export function parseYoutubePlaybackMessage(raw: string): { playerState?: number; currentTime?: number; playbackRate?: number } | null {
  let payload: unknown;
  try {
    payload = JSON.parse(raw) as unknown;
  } catch {
    return null;
  }
  if (!payload || typeof payload !== 'object') return null;
  const message = payload as { event?: unknown; info?: unknown };
  const info = message.info;
  const infoObject = info && typeof info === 'object' ? info as Record<string, unknown> : null;
  const rawPlayerState = message.event === 'onStateChange' ? info : infoObject?.playerState;
  const playerState = typeof rawPlayerState === 'number' && Number.isFinite(rawPlayerState)
    ? rawPlayerState
    : typeof rawPlayerState === 'string' && /^-?\d+$/.test(rawPlayerState)
      ? Number(rawPlayerState)
      : undefined;
  const currentTime = typeof infoObject?.currentTime === 'number' && Number.isFinite(infoObject.currentTime)
    ? infoObject.currentTime
    : undefined;
  const playbackRate = typeof infoObject?.playbackRate === 'number' && Number.isFinite(infoObject.playbackRate)
    ? infoObject.playbackRate
    : undefined;
  if (playerState === undefined && currentTime === undefined && playbackRate === undefined) return null;
  return {
    playerState,
    currentTime,
    ...(playbackRate !== undefined ? { playbackRate } : {}),
  };
}

export function onboardingSectionUnlocked(
  index: number,
  passwordConfirmed: boolean,
  policies: PolicyItem[],
  orientation: Orientation,
): boolean {
  if (index <= 0) return true;
  if (!passwordConfirmed) return false;
  if (index === 1) return true;
  if (!onboardingPoliciesComplete(policies)) return false;
  if (index === 2) return true;
  return onboardingVideoComplete(orientation);
}

async function data<T>(path: string, init?: RequestInit): Promise<T> {
  const payload = await api<{ data: T }>(path, init);
  return payload.data;
}

export function unwrapPage<T>(payload: unknown): Page<T> {
  if (payload && typeof payload === 'object' && 'data' in payload && Array.isArray(payload.data)) {
    const meta = 'meta' in payload && payload.meta && typeof payload.meta === 'object'
      ? payload.meta as Page<T>['meta'] : undefined;
    return { data: payload.data as T[], meta };
  }
  return { data: [] };
}

export function unwrapPolicies(payload: unknown): PolicyItem[] {
  if (Array.isArray(payload)) return payload as PolicyItem[];
  if (payload && typeof payload === 'object' && 'policies' in payload && Array.isArray((payload as { policies?: unknown }).policies)) {
    return (payload as { policies: PolicyItem[] }).policies;
  }
  return [];
}

export async function loadCandidate(employeeId: number): Promise<CandidateSnapshot> {
  const defaultOrientation: Orientation = {
    configured: false,
    content_version: null,
    duration_seconds: null,
    max_playback_rate: 1,
    position_seconds: 0,
    verified_position_seconds: 0,
    completed_at_utc: null,
    content_url: null,
  };
  const [status, personal, addresses, classification, employment, educationRaw, documentsRaw, policiesRaw, orientation, contactsRaw] = await Promise.all([
    data<CandidateSnapshot['status']>('/api/v1/onboarding'),
    data<Record<string, unknown>>('/api/v1/onboarding/personal-information'),
    data<Record<string, unknown>>('/api/v1/onboarding/addresses-and-contacts'),
    data<Record<string, unknown>>('/api/v1/onboarding/employment-classification'),
    data<Record<string, unknown>>('/api/v1/onboarding/employment-history'),
    api<unknown>('/api/v1/onboarding/education-records'),
    api<unknown>('/api/v1/onboarding/documents?per_page=100'),
    data<PolicyItem[] | { policies?: PolicyItem[] }>('/api/v1/onboarding/policies'),
    data<Orientation>('/api/v1/onboarding/orientation').catch(() => defaultOrientation),
    api<unknown>(`/api/v1/employees/${employeeId}/emergency-contacts`),
  ]);
  return {
    status, personal, addresses, classification, employment,
    education: unwrapPage(educationRaw), documents: unwrapPage<DocumentItem>(documentsRaw),
    policies: unwrapPolicies(policiesRaw), orientation, emergencyContacts: unwrapPage(contactsRaw),
  };
}

export function saveJson<T>(path: string, method: 'PATCH' | 'POST' | 'PUT' | 'DELETE', body?: unknown): Promise<T> {
  const init: RequestInit = { method };
  if (body !== undefined) init.body = JSON.stringify(body);
  return api<T>(path, init);
}

export async function uploadDocument(employeeId: number, type: string, file: File, options: {
  employment_history_id?: number; employment_evidence_period?: string; expected_document_id?: number | null;
} = {}): Promise<DocumentItem> {
  const body = new FormData(); body.set('document_type', type); body.set('file', file);
  if (options.employment_history_id) body.set('employment_history_id', String(options.employment_history_id));
  if (options.employment_history_id) body.set('expected_document_id', options.expected_document_id ? String(options.expected_document_id) : '');
  if (options.employment_evidence_period) body.set('employment_evidence_period', options.employment_evidence_period);
  return data(`/api/v1/employees/${employeeId}/documents`, { method: 'POST', body });
}

export async function openDocument(employeeId: number, documentId: number): Promise<Blob> {
  return apiBlob(`/api/v1/employees/${employeeId}/documents/${documentId}/download`);
}

export async function provisionEmployee(input: Record<string, unknown>): Promise<Record<string, unknown>> {
  return data('/api/v1/employees', { method: 'POST', body: JSON.stringify(input) });
}

export async function loadReviewQueue(): Promise<Page<Record<string, unknown>>> {
  return unwrapPage(await api<unknown>('/api/v1/onboarding/review-queue?per_page=50'));
}

export async function loadReviewDetails(employeeId: number): Promise<Record<string, unknown>> {
  return data(`/api/v1/employees/${employeeId}/onboarding/review-details`);
}

export async function reviewOnboarding(employeeId: number, decision: string, notes: string): Promise<void> {
  await api(`/api/v1/employees/${employeeId}/onboarding/review`, {
    method: 'POST', body: JSON.stringify({ decision, ...(notes.trim() ? { notes: notes.trim() } : {}) }),
  });
}

export function policyContentPath(contentUrl: string): string | null {
  try {
    const url = new URL(contentUrl, window.location.origin);
    if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password || url.hash
      || !/^\/api\/v1\/onboarding\/policies\/\d+\/content$/.test(url.pathname)) return null;
    const localHost = ['localhost', '127.0.0.1', '::1'].includes(url.hostname);
    if (url.origin !== window.location.origin && !localHost) return null;
    // Fetch only the validated same-origin proxy path; never request the supplied host.
    return `${url.pathname}${url.search}`;
  } catch { return null; }
}

export { apiBlob };

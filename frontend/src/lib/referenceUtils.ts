import type { StudyReference } from './types';

/**
 * Returns true if the study reference points inside the quiz's attached PDF module
 * rather than an external web page.
 */
export function isPdfSectionReference(ref: StudyReference): boolean {
  if (ref.is_pdf_section) return true;
  const rawUrl = (ref.url || '').trim();
  return rawUrl.startsWith('#pdf-page-') || rawUrl.startsWith('#attached-pdf');
}

/**
 * Returns a validated HTTPS/HTTP external URL for safe navigation, or null if the
 * URL is missing, a fragment (#...), or contains malformed URL characters/paths.
 */
export function getSafeExternalUrl(rawUrl: string | null | undefined): string | null {
  const trimmed = (rawUrl || '').trim();
  if (!trimmed || trimmed.startsWith('#')) {
    return null;
  }

  try {
    const parsed = new URL(trimmed);
    if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
      return null;
    }
    const host = parsed.hostname.toLowerCase();
    if (!host || host === 'localhost' || host === '127.0.0.1' || host === '0.0.0.0' || !host.includes('.')) {
      return null;
    }
    // Reject obvious placeholder domains or unresolved query tokens
    if (
      host.endsWith('.example') ||
      host === 'example.com' ||
      trimmed.includes('...') ||
      /\s/.test(trimmed)
    ) {
      return null;
    }
    return parsed.toString();
  } catch {
    return null;
  }
}

export type DueDatePresetKey = 'tonight' | 'tomorrow' | 'three_days' | 'one_week';

export const DUE_DATE_PRESETS: ReadonlyArray<{ key: DueDatePresetKey; label: string }> = [
  { key: 'tonight', label: 'Tonight 11:59 PM' },
  { key: 'tomorrow', label: 'Tomorrow 5:00 PM' },
  { key: 'three_days', label: '+3 Days' },
  { key: 'one_week', label: '+7 Days' },
];

function formatDateTimeLocal(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/**
 * Computes a local YYYY-MM-DDTHH:mm deadline string for quick due-date preset pills.
 */
export function computePresetDueDateLocal(
  preset: DueDatePresetKey,
  referenceNowMs: number = Date.now(),
): string {
  const target = new Date(referenceNowMs);
  target.setSeconds(0, 0);

  if (preset === 'tonight') {
    target.setHours(23, 59, 0, 0);
    if (target.getTime() <= referenceNowMs) {
      target.setDate(target.getDate() + 1);
    }
    return formatDateTimeLocal(target);
  }

  if (preset === 'tomorrow') {
    target.setDate(target.getDate() + 1);
    target.setHours(17, 0, 0, 0);
    return formatDateTimeLocal(target);
  }

  target.setDate(target.getDate() + (preset === 'three_days' ? 3 : 7));
  target.setHours(23, 59, 0, 0);
  return formatDateTimeLocal(target);
}

/**
 * Returns the minimum selectable local datetime string (current local minute: YYYY-MM-DDTHH:mm)
 * so native date/time pickers disable all previous calendar dates.
 */
export function getMinDueDateLocalValue(now: Date = new Date()): string {
  const minDate = new Date(now.getTime());
  minDate.setSeconds(0, 0);
  return formatDateTimeLocal(minDate);
}

/**
 * Checks whether an ISO or local datetime string resolves strictly in the future.
 */
export function isDueDateInFuture(
  value: string | null | undefined,
  referenceNowMs: number = Date.now(),
): boolean {
  if (!value) return false;
  const trimmed = value.trim();
  if (!trimmed) return false;
  const parsedMs = Date.parse(trimmed);
  return Number.isFinite(parsedMs) && parsedMs > referenceNowMs;
}

/**
 * Normalizes a datetime ISO/UTC string into HTML <input type="datetime-local"> format
 * in the user's local timezone (YYYY-MM-DDTHH:mm).
 */
export function toDateTimeLocalValue(isoOrDate: string | null | undefined): string {
  if (!isoOrDate) return '';
  const date = new Date(isoOrDate);
  if (Number.isNaN(date.getTime())) return '';
  return formatDateTimeLocal(date);
}

/**
 * Converts a <input type="datetime-local"> string into an ISO 8601 string with timezone offset.
 */
export function fromDateTimeLocalValue(localValue: string): string | null {
  const trimmed = localValue.trim();
  if (!trimmed) return null;
  const date = new Date(trimmed);
  if (Number.isNaN(date.getTime())) return null;
  return date.toISOString();
}

/**
 * Formats an ISO due date string into a concise human-readable local date & time.
 */
export function formatDueDateLabel(dueAt: string | null | undefined): string | null {
  if (!dueAt) return null;
  const date = new Date(dueAt);
  if (Number.isNaN(date.getTime())) return null;
  return date.toLocaleString(undefined, {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
  });
}

/**
 * Evaluates client-side whether a quiz's due date has arrived/passed.
 */
export function isQuizPastDueClient(dueAt: string | null | undefined, serverIsClosed?: boolean): boolean {
  if (serverIsClosed) return true;
  if (!dueAt) return false;
  const ts = Date.parse(dueAt);
  if (Number.isNaN(ts)) return false;
  return Date.now() >= ts;
}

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

/**
 * Normalizes a datetime ISO/UTC string into HTML <input type="datetime-local"> format
 * in the user's local timezone (YYYY-MM-DDTHH:mm).
 */
export function toDateTimeLocalValue(isoOrDate: string | null | undefined): string {
  if (!isoOrDate) return '';
  const date = new Date(isoOrDate);
  if (Number.isNaN(date.getTime())) return '';
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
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

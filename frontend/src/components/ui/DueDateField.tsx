import { useState } from 'react';
import { Calendar } from 'lucide-react';
import {
  computePresetDueDateLocal,
  DUE_DATE_PRESETS,
  fromDateTimeLocalValue,
  getMinDueDateLocalValue,
  isDueDateInFuture,
} from '../../lib/referenceUtils';

interface DueDateFieldProps {
  id: string;
  value: string;
  onChange: (nextLocalValue: string) => void;
  helperText?: string;
  emptyHint?: string;
  pastErrorText?: string;
  allowUnchangedPast?: boolean;
  disabled?: boolean;
}

/**
 * Shared required Due Date & Time picker that locks out previous dates via `min`
 * and rejects past timestamps, with quick future deadline presets.
 */
export default function DueDateField({
  id,
  value,
  onChange,
  helperText = 'Closes automatically for students when this deadline arrives.',
  emptyHint = 'Required: choose a future closing date and time.',
  pastErrorText = 'Previous dates and past times cannot be selected. Choose a future deadline.',
  allowUnchangedPast = false,
  disabled = false,
}: DueDateFieldProps) {
  const [minLocal, setMinLocal] = useState<string>(() => getMinDueDateLocalValue());
  const [referenceNowMs, setReferenceNowMs] = useState<number>(() => Date.now());

  const isoValue = fromDateTimeLocalValue(value);
  const isPresent = Boolean(isoValue);
  const isPast = isPresent && !isDueDateInFuture(isoValue, referenceNowMs);
  const showPastError = isPast && !allowUnchangedPast;

  const refreshBounds = () => {
    const now = new Date();
    setMinLocal(getMinDueDateLocalValue(now));
    setReferenceNowMs(now.getTime());
  };

  let statusText = helperText;
  let statusColor = 'var(--neutral-400, rgba(255, 255, 255, 0.55))';
  if (!isPresent) {
    statusText = emptyHint;
    statusColor = '#fbbf24';
  } else if (showPastError) {
    statusText = pastErrorText;
    statusColor = '#fca5a5';
  } else if (isPast && allowUnchangedPast) {
    statusText = 'This quiz closed at its original deadline.';
    statusColor = '#fbbf24';
  }

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '0.45rem' }}>
      <label
        htmlFor={id}
        className="form-label"
        style={{
          margin: 0,
          display: 'inline-flex',
          alignItems: 'center',
          gap: '0.4rem',
        }}
      >
        <Calendar size={14} style={{ color: '#fbbf24' }} />
        <span>Due Date &amp; Time</span>
        <span style={{ color: '#fbbf24', fontWeight: 700 }} aria-hidden="true">*</span>
      </label>

      <input
        id={id}
        type="datetime-local"
        min={minLocal}
        value={value}
        onFocus={refreshBounds}
        onClick={refreshBounds}
        onChange={(event) => {
          refreshBounds();
          onChange(event.target.value);
        }}
        required
        aria-required="true"
        aria-invalid={showPastError}
        disabled={disabled}
        className={`form-input ${showPastError ? 'error' : ''}`}
        style={{ colorScheme: 'dark' }}
      />

      <div style={{ display: 'flex', alignItems: 'center', gap: '0.35rem', flexWrap: 'wrap' }}>
        {DUE_DATE_PRESETS.map((preset) => {
          const presetVal = computePresetDueDateLocal(preset.key, referenceNowMs);
          const active = value === presetVal;
          return (
            <button
              key={preset.key}
              type="button"
              disabled={disabled}
              onClick={() => {
                const now = new Date();
                const nowMs = now.getTime();
                setMinLocal(getMinDueDateLocalValue(now));
                setReferenceNowMs(nowMs);
                onChange(computePresetDueDateLocal(preset.key, nowMs));
              }}
              style={{
                height: '24px',
                padding: '0 0.55rem',
                fontSize: '0.72rem',
                fontWeight: 600,
                borderRadius: '4px',
                cursor: disabled ? 'not-allowed' : 'pointer',
                border: active
                  ? '1px solid rgba(245, 158, 11, 0.6)'
                  : '1px solid rgba(255, 255, 255, 0.1)',
                background: active
                  ? 'rgba(245, 158, 11, 0.16)'
                  : 'rgba(255, 255, 255, 0.03)',
                color: active ? '#fbbf24' : 'rgba(255, 255, 255, 0.68)',
              }}
            >
              {preset.label}
            </button>
          );
        })}
      </div>

      <span
        style={{
          fontSize: '0.75rem',
          color: statusColor,
          lineHeight: 1.4,
        }}
      >
        {statusText}
      </span>
    </div>
  );
}

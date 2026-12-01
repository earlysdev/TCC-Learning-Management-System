import { Calendar } from 'lucide-react';
import {
  computePresetDueDateLocal,
  DUE_DATE_PRESETS,
  fromDateTimeLocalValue,
} from '../../lib/referenceUtils';

interface DueDateFieldProps {
  id: string;
  value: string;
  onChange: (nextLocalValue: string) => void;
  helperText?: string;
  emptyHint?: string;
  warningText?: string;
  disabled?: boolean;
}

/**
 * Shared required Due Date & Time picker with quick deadline presets.
 */
export default function DueDateField({
  id,
  value,
  onChange,
  helperText = 'Closes automatically for students when this deadline arrives.',
  emptyHint = 'Required: choose a closing date and time.',
  warningText,
  disabled = false,
}: DueDateFieldProps) {
  const isValid = Boolean(fromDateTimeLocalValue(value));
  const statusText = !isValid ? emptyHint : (warningText || helperText);
  const highlightAmber = !isValid || Boolean(warningText);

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
        value={value}
        onChange={(event) => onChange(event.target.value)}
        required
        aria-required="true"
        disabled={disabled}
        className="form-input"
      />

      <div style={{ display: 'flex', alignItems: 'center', gap: '0.35rem', flexWrap: 'wrap' }}>
        {DUE_DATE_PRESETS.map((preset) => {
          const presetVal = computePresetDueDateLocal(preset.key);
          const active = value === presetVal;
          return (
            <button
              key={preset.key}
              type="button"
              disabled={disabled}
              onClick={() => onChange(computePresetDueDateLocal(preset.key))}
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
          color: highlightAmber ? '#fbbf24' : 'var(--neutral-400, rgba(255, 255, 255, 0.55))',
          lineHeight: 1.4,
        }}
      >
        {statusText}
      </span>
    </div>
  );
}

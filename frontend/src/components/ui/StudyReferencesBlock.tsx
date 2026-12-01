import React from 'react';
import { ExternalLink, FileText } from 'lucide-react';
import type { StudyReference } from '../../lib/types';
import { getSafeExternalUrl, isPdfSectionReference } from '../../lib/referenceUtils';

interface StudyReferencesBlockProps {
  references?: StudyReference[] | null;
  onOpenPdfSection?: (ref: StudyReference) => void;
  title?: string;
  compact?: boolean;
}

export const StudyReferencesBlock: React.FC<StudyReferencesBlockProps> = ({
  references,
  onOpenPdfSection,
  title = 'Study References & Learning Materials',
  compact = false,
}) => {
  const validRefs = (references || []).filter((ref) => {
    if (!ref || !ref.title) return false;
    if (isPdfSectionReference(ref)) return Boolean(onOpenPdfSection);
    return getSafeExternalUrl(ref.url) !== null;
  });

  if (validRefs.length === 0) {
    return null;
  }

  return (
    <div
      style={{
        marginTop: compact ? '1rem' : '1.25rem',
        borderTop: '1px solid rgba(255,255,255,0.08)',
        paddingTop: compact ? '1rem' : '1.25rem',
      }}
    >
      <div
        style={{
          fontSize: compact ? '0.8rem' : '0.85rem',
          color: 'var(--accent-purple-light, #fbbf24)',
          fontWeight: 700,
          marginBottom: compact ? '0.6rem' : '0.75rem',
          display: 'flex',
          alignItems: 'center',
          gap: '0.45rem',
        }}
      >
        <ExternalLink size={compact ? 13 : 15} /> {title}
      </div>

      <div style={{ display: 'flex', flexDirection: 'column', gap: compact ? '0.5rem' : '0.6rem' }}>
        {validRefs.map((ref, idx) => {
          const isPdf = isPdfSectionReference(ref);
          if (isPdf) {
            return (
              <button
                key={`${ref.title}-${idx}`}
                type="button"
                onClick={() => onOpenPdfSection?.(ref)}
                style={{
                  display: 'flex',
                  alignItems: 'flex-start',
                  justifyContent: 'space-between',
                  width: '100%',
                  textAlign: 'left',
                  gap: '0.75rem',
                  padding: compact ? '0.6rem 0.85rem' : '0.75rem 1rem',
                  borderRadius: 'var(--radius-md)',
                  background: 'rgba(245, 158, 11, 0.08)',
                  border: '1px solid rgba(245, 158, 11, 0.28)',
                  color: 'white',
                  cursor: 'pointer',
                }}
              >
                <div style={{ display: 'flex', alignItems: 'flex-start', gap: '0.7rem', flex: 1, minWidth: 0 }}>
                  <div
                    style={{
                      background: 'rgba(245, 158, 11, 0.25)',
                      color: '#fde68a',
                      padding: '0.38rem',
                      borderRadius: 'var(--radius-sm)',
                      flexShrink: 0,
                      marginTop: '0.1rem',
                    }}
                  >
                    <FileText size={14} />
                  </div>
                  <div style={{ flex: 1, minWidth: 0 }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: '0.45rem', flexWrap: 'wrap' }}>
                      <span style={{ fontWeight: 600, fontSize: compact ? '0.85rem' : '0.9rem', color: '#fde68a' }}>
                        {ref.title}
                      </span>
                      {typeof ref.page === 'number' && ref.page > 0 && (
                        <span
                          style={{
                            fontSize: '0.7rem',
                            fontWeight: 700,
                            padding: '0.1rem 0.45rem',
                            borderRadius: '999px',
                            background: 'rgba(245, 158, 11, 0.22)',
                            color: '#fbbf24',
                          }}
                        >
                          Page {ref.page}
                        </span>
                      )}
                    </div>
                    {(ref.excerpt || ref.description) && (
                      <div style={{ fontSize: compact ? '0.76rem' : '0.8rem', color: 'var(--neutral-300)', marginTop: '0.2rem', lineHeight: 1.45 }}>
                        {ref.excerpt || ref.description}
                      </div>
                    )}
                    {ref.source_name && (
                      <div style={{ fontSize: '0.72rem', color: 'var(--neutral-400)', marginTop: '0.2rem' }}>
                        Source: {ref.source_name}
                      </div>
                    )}
                  </div>
                </div>
                <span style={{ fontSize: '0.76rem', fontWeight: 700, color: '#fbbf24', textDecoration: 'underline', flexShrink: 0, alignSelf: 'center' }}>
                  View in PDF
                </span>
              </button>
            );
          }

          const safeUrl = getSafeExternalUrl(ref.url);
          if (!safeUrl) return null;

          return (
            <a
              key={`${safeUrl}-${idx}`}
              href={safeUrl}
              target="_blank"
              rel="noopener noreferrer"
              style={{
                display: 'flex',
                alignItems: 'flex-start',
                gap: '0.75rem',
                padding: compact ? '0.6rem 0.85rem' : '0.75rem 1rem',
                borderRadius: 'var(--radius-md)',
                background: 'rgba(255,255,255,0.05)',
                border: '1px solid rgba(255,255,255,0.09)',
                textDecoration: 'none',
                color: 'white',
              }}
            >
              <div style={{ background: 'var(--accent-purple, #7f121e)', padding: '0.4rem', borderRadius: 'var(--radius-sm)', flexShrink: 0, marginTop: '0.1rem' }}>
                <ExternalLink size={14} style={{ color: 'white' }} />
              </div>
              <div style={{ flex: 1, minWidth: 0 }}>
                <div style={{ fontWeight: 600, fontSize: compact ? '0.85rem' : '0.9rem', color: 'var(--accent-purple-light, #fbbf24)' }}>
                  {ref.title}
                </div>
                {ref.description && (
                  <div style={{ fontSize: compact ? '0.76rem' : '0.8rem', color: 'var(--neutral-300)', marginTop: '0.2rem', lineHeight: 1.4 }}>
                    {ref.description}
                  </div>
                )}
                {ref.source_name && (
                  <div style={{ fontSize: '0.72rem', color: 'var(--neutral-400)', marginTop: '0.2rem' }}>
                    Source: {ref.source_name}
                  </div>
                )}
              </div>
            </a>
          );
        })}
      </div>
    </div>
  );
};

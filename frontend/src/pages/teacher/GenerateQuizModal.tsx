import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
  AlertCircle,
  CheckCircle2,
  FileText,
  Layers,
  Minus,
  Plus,
  Sparkles,
  Upload,
} from 'lucide-react';
import Modal from '../../components/ui/Modal';
import type { QuestionType, QuestionTypeCounts } from '../../lib/types';
import { readPdfFile, type ParsedPdfPayload } from '../../lib/pdfUtils';

export interface GenerateQuizConfirmPayload {
  typeCounts: QuestionTypeCounts;
  totalQuestions: number;
  difficulty: 'easy' | 'medium' | 'challenging';
  replaceMode: 'replace' | 'append';
  pdfPayload?: ParsedPdfPayload | null;
}

interface GenerateQuizModalProps {
  isOpen: boolean;
  onClose: () => void;
  mode: 'create' | 'edit';
  subject: string;
  topic: string;
  pdfName?: string | null;
  pdfText?: string | null;
  hasPdfData?: boolean;
  existingQuestionCount?: number;
  initialDifficulty?: 'easy' | 'medium' | 'challenging';
  initialCounts?: QuestionTypeCounts;
  isSubmitting?: boolean;
  errorMessage?: string | null;
  onConfirm: (payload: GenerateQuizConfirmPayload) => void | Promise<void>;
}

interface TypeConfigItem {
  key: QuestionType;
  label: string;
  helper: string;
  defaultCount: number;
}

const QUESTION_TYPE_ITEMS: TypeConfigItem[] = [
  {
    key: 'multiple_choice',
    label: 'Multiple Choice',
    helper: 'Four options with one verified correct answer',
    defaultCount: 3,
  },
  {
    key: 'identification',
    label: 'Identification',
    helper: 'Short typed answer matching exact key terms',
    defaultCount: 2,
  },
  {
    key: 'true_false',
    label: 'True or False',
    helper: 'Factual statement verification',
    defaultCount: 2,
  },
  {
    key: 'multiple_answer',
    label: 'Multiple Answer',
    helper: 'Checkboxes with more than one valid option',
    defaultCount: 0,
  },
  {
    key: 'essay',
    label: 'Short Explanation / Essay',
    helper: 'Brief open-ended conceptual response',
    defaultCount: 0,
  },
];

export const GenerateQuizModal: React.FC<GenerateQuizModalProps> = ({
  isOpen,
  onClose,
  mode,
  subject,
  topic,
  pdfName,
  pdfText,
  hasPdfData = false,
  existingQuestionCount = 0,
  initialDifficulty = 'medium',
  initialCounts,
  isSubmitting = false,
  errorMessage = null,
  onConfirm,
}) => {
  const [counts, setCounts] = useState<Record<QuestionType, number>>({
    multiple_choice: 3,
    identification: 2,
    true_false: 0,
    multiple_answer: 0,
    essay: 0,
  });
  const [difficulty, setDifficulty] = useState<'easy' | 'medium' | 'challenging'>(initialDifficulty);
  const [replaceMode, setReplaceMode] = useState<'replace' | 'append'>('replace');
  const [localPdf, setLocalPdf] = useState<ParsedPdfPayload | null>(null);
  const [isReadingPdf, setIsReadingPdf] = useState(false);
  const [localError, setLocalError] = useState<string | null>(null);
  const fileInputRef = useRef<HTMLInputElement | null>(null);

  useEffect(() => {
    if (!isOpen) return;
    setCounts({
      multiple_choice: initialCounts?.multiple_choice ?? 3,
      identification: initialCounts?.identification ?? 2,
      true_false: initialCounts?.true_false ?? 0,
      multiple_answer: initialCounts?.multiple_answer ?? 0,
      essay: initialCounts?.essay ?? 0,
    });
    setDifficulty(initialDifficulty);
    setReplaceMode('replace');
    setLocalPdf(null);
    setLocalError(null);
  }, [isOpen, initialDifficulty, initialCounts]);

  const effectivePdfName = localPdf?.name || pdfName || null;
  const effectivePdfText = (localPdf?.text ?? pdfText ?? '').trim();
  const hasEffectivePdf = Boolean(effectivePdfName || effectivePdfText || hasPdfData || localPdf?.base64);

  const totalSelected = useMemo(
    () => Object.values(counts).reduce((sum, n) => sum + Math.max(0, Number(n) || 0), 0),
    [counts]
  );

  const selectedTypeSummary = useMemo(() => {
    return QUESTION_TYPE_ITEMS
      .filter((item) => (counts[item.key] || 0) > 0)
      .map((item) => `${counts[item.key]} ${item.label}`)
      .join(', ');
  }, [counts]);

  const toggleType = (key: QuestionType, fallbackDefault: number) => {
    setCounts((prev) => {
      const current = prev[key] || 0;
      if (current > 0) {
        return { ...prev, [key]: 0 };
      }
      const remaining = Math.max(1, 50 - totalSelected);
      return { ...prev, [key]: Math.min(remaining, Math.max(1, fallbackDefault)) };
    });
    setLocalError(null);
  };

  const adjustCount = (key: QuestionType, delta: number) => {
    setCounts((prev) => {
      const current = prev[key] || 0;
      const otherSum = totalSelected - current;
      const maxForKey = Math.max(0, 50 - otherSum);
      const next = Math.max(0, Math.min(maxForKey, current + delta));
      return { ...prev, [key]: next };
    });
    setLocalError(null);
  };

  const setDirectCount = (key: QuestionType, rawVal: string) => {
    const parsed = rawVal === '' ? 0 : parseInt(rawVal, 10);
    if (Number.isNaN(parsed)) return;
    setCounts((prev) => {
      const current = prev[key] || 0;
      const otherSum = totalSelected - current;
      const maxForKey = Math.max(0, 50 - otherSum);
      const next = Math.max(0, Math.min(maxForKey, parsed));
      return { ...prev, [key]: next };
    });
    setLocalError(null);
  };

  const handleFileChange = async (event: React.ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    if (!file) return;
    if (file.type !== 'application/pdf' && !file.name.toLowerCase().endsWith('.pdf')) {
      setLocalError('Please choose a valid .pdf file.');
      return;
    }
    if (file.size > 8 * 1024 * 1024) {
      setLocalError('PDF file must be 8 MB or smaller.');
      return;
    }

    setIsReadingPdf(true);
    setLocalError(null);
    try {
      const parsed = await readPdfFile(file);
      setLocalPdf(parsed);
    } catch {
      setLocalError('Unable to read the selected PDF file.');
    } finally {
      setIsReadingPdf(false);
    }
  };

  const handleSubmit = async () => {
    if (totalSelected <= 0) {
      setLocalError('Select at least 1 question across any question type.');
      return;
    }
    if (totalSelected > 50) {
      setLocalError('Maximum 50 questions can be generated at once.');
      return;
    }

    const activeCounts: QuestionTypeCounts = {};
    for (const item of QUESTION_TYPE_ITEMS) {
      const n = counts[item.key] || 0;
      if (n > 0) {
        activeCounts[item.key] = n;
      }
    }

    await onConfirm({
      typeCounts: activeCounts,
      totalQuestions: totalSelected,
      difficulty,
      replaceMode,
      pdfPayload: localPdf,
    });
  };

  return (
    <Modal
      isOpen={isOpen}
      onClose={isSubmitting ? () => {} : onClose}
      title="Generate Quiz Questions"
      subtitle="Select question types and counts before generating"
      maxWidth="620px"
      footer={
        <>
          <button
            type="button"
            className="btn btn-outline btn-sm"
            onClick={onClose}
            disabled={isSubmitting}
          >
            Cancel
          </button>
          <button
            type="button"
            className="btn btn-accent btn-sm"
            onClick={handleSubmit}
            disabled={isSubmitting || isReadingPdf || totalSelected <= 0}
          >
            <Sparkles size={15} />
            {isSubmitting
              ? 'Generating...'
              : `Generate ${totalSelected} Question${totalSelected === 1 ? '' : 's'}`}
          </button>
        </>
      }
    >
      <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
        {/* Context & Source Box */}
        <div
          style={{
            padding: '0.85rem 1rem',
            borderRadius: '0.75rem',
            border: hasEffectivePdf
              ? '1px solid rgba(52, 211, 153, 0.3)'
              : '1px solid rgba(255, 255, 255, 0.1)',
            background: hasEffectivePdf
              ? 'rgba(16, 185, 129, 0.08)'
              : 'rgba(255, 255, 255, 0.03)',
            display: 'flex',
            flexDirection: 'column',
            gap: '0.5rem',
          }}
        >
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '0.75rem', flexWrap: 'wrap' }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', fontSize: '0.84rem', fontWeight: 600, color: '#f8fafc' }}>
              {hasEffectivePdf ? (
                <>
                  <CheckCircle2 size={16} color="#34d399" />
                  <span>PDF Content Source: {effectivePdfName || 'Attached Handout'}</span>
                </>
              ) : (
                <>
                  <FileText size={16} color="#fbbf24" />
                  <span>Topic Source: {topic || 'Course Topic'}{subject ? ` (${subject})` : ''}</span>
                </>
              )}
            </div>

            <div>
              <input
                ref={fileInputRef}
                type="file"
                accept="application/pdf,.pdf"
                style={{ display: 'none' }}
                onChange={handleFileChange}
              />
              <button
                type="button"
                className="btn btn-outline btn-sm"
                style={{ height: '30px', fontSize: '0.74rem', padding: '0 0.65rem' }}
                onClick={() => fileInputRef.current?.click()}
                disabled={isReadingPdf || isSubmitting}
              >
                <Upload size={13} />
                {isReadingPdf ? 'Reading...' : hasEffectivePdf ? 'Switch PDF' : 'Attach PDF'}
              </button>
            </div>
          </div>

          <p style={{ margin: 0, fontSize: '0.78rem', color: 'rgba(241, 228, 230, 0.78)', lineHeight: 1.45 }}>
            {hasEffectivePdf
              ? effectivePdfText.length > 0
                ? `Extracted ${effectivePdfText.length.toLocaleString()} readable characters from inside the PDF. Questions will be created from facts inside this document.`
                : 'The attached PDF bytes will be decoded on the server so questions come strictly from its internal text.'
              : 'Questions will match the selected types below. Attach a lecture PDF if you want items built directly from handout content.'}
          </p>
        </div>

        {/* Multi-Type Question Selector */}
        <div>
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: '0.5rem' }}>
            <span style={{ fontSize: '0.82rem', fontWeight: 600, color: 'var(--neutral-100)' }}>
              Question Types &amp; Counts (select 1 or more)
            </span>
            <span
              style={{
                fontSize: '0.76rem',
                fontWeight: 700,
                color: totalSelected > 0 ? '#fbbf24' : '#f87171',
                background: 'rgba(245, 158, 11, 0.14)',
                border: '1px solid rgba(245, 158, 11, 0.32)',
                borderRadius: '999px',
                padding: '0.15rem 0.6rem',
              }}
            >
              Total: {totalSelected} / 50
            </span>
          </div>

          <div style={{ display: 'flex', flexDirection: 'column', gap: '0.55rem' }}>
            {QUESTION_TYPE_ITEMS.map((item) => {
              const value = counts[item.key] || 0;
              const isSelected = value > 0;
              return (
                <div
                  key={item.key}
                  style={{
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'space-between',
                    gap: '0.75rem',
                    padding: '0.65rem 0.85rem',
                    borderRadius: '0.65rem',
                    border: isSelected
                      ? '1px solid rgba(245, 158, 11, 0.45)'
                      : '1px solid rgba(255, 255, 255, 0.08)',
                    background: isSelected
                      ? 'rgba(245, 158, 11, 0.09)'
                      : 'rgba(255, 255, 255, 0.02)',
                    transition: 'border-color 150ms ease, background 150ms ease',
                  }}
                >
                  <label
                    style={{
                      display: 'flex',
                      alignItems: 'center',
                      gap: '0.65rem',
                      cursor: 'pointer',
                      flex: 1,
                      minWidth: 0,
                    }}
                  >
                    <input
                      type="checkbox"
                      checked={isSelected}
                      onChange={() => toggleType(item.key, item.defaultCount || 2)}
                      disabled={isSubmitting}
                      style={{
                        width: '16px',
                        height: '16px',
                        accentColor: '#f59e0b',
                        cursor: 'pointer',
                        flexShrink: 0,
                      }}
                    />
                    <div style={{ minWidth: 0 }}>
                      <div style={{ fontSize: '0.86rem', fontWeight: 600, color: '#ffffff' }}>
                        {item.label}
                      </div>
                      <div style={{ fontSize: '0.74rem', color: 'rgba(241, 228, 230, 0.68)' }}>
                        {item.helper}
                      </div>
                    </div>
                  </label>

                  <div style={{ display: 'flex', alignItems: 'center', gap: '0.35rem', flexShrink: 0 }}>
                    <button
                      type="button"
                      aria-label={`Decrease ${item.label} count`}
                      onClick={() => adjustCount(item.key, -1)}
                      disabled={isSubmitting || value <= 0}
                      style={{
                        width: '28px',
                        height: '28px',
                        borderRadius: '6px',
                        border: '1px solid rgba(255, 255, 255, 0.14)',
                        background: 'rgba(255, 255, 255, 0.05)',
                        color: '#f8fafc',
                        display: 'grid',
                        placeItems: 'center',
                        cursor: value <= 0 ? 'not-allowed' : 'pointer',
                        opacity: value <= 0 ? 0.45 : 1,
                      }}
                    >
                      <Minus size={13} />
                    </button>
                    <input
                      type="number"
                      min={0}
                      max={50}
                      aria-label={`${item.label} count`}
                      value={value}
                      onChange={(e) => setDirectCount(item.key, e.target.value)}
                      disabled={isSubmitting}
                      className="form-input"
                      style={{
                        width: '52px',
                        height: '28px',
                        padding: '0 0.35rem',
                        textAlign: 'center',
                        fontSize: '0.82rem',
                        fontWeight: 700,
                      }}
                    />
                    <button
                      type="button"
                      aria-label={`Increase ${item.label} count`}
                      onClick={() => adjustCount(item.key, 1)}
                      disabled={isSubmitting || totalSelected >= 50}
                      style={{
                        width: '28px',
                        height: '28px',
                        borderRadius: '6px',
                        border: '1px solid rgba(255, 255, 255, 0.14)',
                        background: 'rgba(255, 255, 255, 0.05)',
                        color: '#f8fafc',
                        display: 'grid',
                        placeItems: 'center',
                        cursor: totalSelected >= 50 ? 'not-allowed' : 'pointer',
                        opacity: totalSelected >= 50 ? 0.45 : 1,
                      }}
                    >
                      <Plus size={13} />
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
        </div>

        {/* Difficulty & Mode Options */}
        <div
          style={{
            display: 'grid',
            gridTemplateColumns: mode === 'edit' && existingQuestionCount > 0 ? '1fr 1fr' : '1fr',
            gap: '0.75rem',
          }}
        >
          <div className="form-group">
            <label className="form-label" htmlFor="gen-difficulty">Difficulty Level</label>
            <select
              id="gen-difficulty"
              className="form-select"
              value={difficulty}
              onChange={(e) => setDifficulty(e.target.value as 'easy' | 'medium' | 'challenging')}
              disabled={isSubmitting}
            >
              <option value="easy">Easy (Recall &amp; Definitions)</option>
              <option value="medium">Medium (Understanding &amp; Application)</option>
              <option value="challenging">Challenging (Analysis &amp; Scenarios)</option>
            </select>
          </div>

          {mode === 'edit' && existingQuestionCount > 0 && (
            <div className="form-group">
              <label className="form-label" htmlFor="gen-insert-mode">Existing Questions ({existingQuestionCount})</label>
              <select
                id="gen-insert-mode"
                className="form-select"
                value={replaceMode}
                onChange={(e) => setReplaceMode(e.target.value as 'replace' | 'append')}
                disabled={isSubmitting}
              >
                <option value="replace">Replace current questions</option>
                <option value="append">Append to current questions</option>
              </select>
            </div>
          )}
        </div>

        {selectedTypeSummary && (
          <div
            style={{
              display: 'flex',
              alignItems: 'center',
              gap: '0.5rem',
              fontSize: '0.78rem',
              color: '#fde68a',
              padding: '0.5rem 0.75rem',
              borderRadius: '0.5rem',
              background: 'rgba(245, 158, 11, 0.08)',
              border: '1px solid rgba(245, 158, 11, 0.2)',
            }}
          >
            <Layers size={14} />
            <span>Breakdown: {selectedTypeSummary}</span>
          </div>
        )}

        {(localError || errorMessage) && (
          <div
            style={{
              display: 'flex',
              alignItems: 'flex-start',
              gap: '0.5rem',
              padding: '0.65rem 0.85rem',
              borderRadius: '0.6rem',
              background: 'rgba(211, 47, 47, 0.16)',
              border: '1px solid rgba(248, 113, 113, 0.45)',
              color: '#fecaca',
              fontSize: '0.8rem',
              lineHeight: 1.4,
            }}
          >
            <AlertCircle size={16} style={{ flexShrink: 0, marginTop: '1px' }} />
            <span>{localError || errorMessage}</span>
          </div>
        )}
      </div>
    </Modal>
  );
};

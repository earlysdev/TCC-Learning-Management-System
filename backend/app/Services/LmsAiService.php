<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LmsAiService
{
    public function __construct(
        private readonly ?PdfTextExtractor $pdfExtractor = null,
        private readonly ?VerifiedReferenceService $referenceService = null,
    ) {}

    private function extractor(): PdfTextExtractor
    {
        return $this->pdfExtractor ?? new PdfTextExtractor();
    }

    private function refs(): VerifiedReferenceService
    {
        return $this->referenceService ?? new VerifiedReferenceService($this->extractor());
    }

    /**
     * Extract clean, human-readable text directly from inside a raw PDF binary string.
     */
    public function extractTextFromPdfBinary(string $pdfBinary): string
    {
        return $this->extractor()->extract($pdfBinary)['full_text'];
    }

    /**
     * Extract per-page structured text and embedded URLs from raw PDF binary and/or pre-extracted text.
     *
     * @return array{full_text: string, sentences: array<int, string>, pages: array<int, array{page: int, text: string, sentences: array<int, string>}>, urls: array<int, string>, page_count: int}
     */
    public function extractPdfStructured(?string $pdfBase64, ?string $fallbackText = null): array
    {
        if (is_string($pdfBase64) && trim($pdfBase64) !== '') {
            $cleanB64 = preg_replace('/^data:application\/pdf;base64,/i', '', trim($pdfBase64)) ?? '';
            $binary = $cleanB64 !== '' ? @base64_decode($cleanB64, true) : false;
            if (is_string($binary) && $binary !== '') {
                $structured = $this->extractor()->extract($binary);
                if ($structured['full_text'] !== '') {
                    return $structured;
                }
            }
        }

        $sentences = $this->extractCleanSentences((string) $fallbackText);
        if ($sentences !== []) {
            return [
                'full_text' => Str::limit(implode(' ', $sentences), 24000, ''),
                'sentences' => $sentences,
                'pages' => [[
                    'page' => 1,
                    'text' => Str::limit(implode(' ', $sentences), 6000, ''),
                    'sentences' => $sentences,
                ]],
                'urls' => [],
                'page_count' => 1,
            ];
        }

        return [
            'full_text' => '',
            'sentences' => [],
            'pages' => [],
            'urls' => [],
            'page_count' => 0,
        ];
    }

    /**
     * Filter raw text into verified, human-readable statements while rejecting binary stream noise.
     *
     * @return array<int, string>
     */
    public function extractCleanSentences(string $rawText): array
    {
        return $this->extractor()->extractCleanSentences($rawText);
    }

    public function isCleanReadableSentence(string $text): bool
    {
        return $this->extractor()->isCleanReadableStatement($text);
    }

    /**
     * Strip em-dashes and generic AI boilerplate phrasing from text.
     */
    public function sanitizeAcademicText(string $text): string
    {
        $clean = str_replace(["\u{2014}", ' — ', '—'], [', ', ': ', ', '], $text);
        $clean = str_replace("\u{2013}", '-', $clean);
        $clean = preg_replace('/\s{2,}/', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * Detect whether a quiz's existing questions contain legacy binary stream noise so they can be auto-repaired.
     *
     * @param array<int, mixed> $questions
     */
    public function hasCorruptedQuestions(array $questions): bool
    {
        if (empty($questions)) {
            return false;
        }
        foreach ($questions as $q) {
            if (! is_array($q)) {
                continue;
            }
            $prompt = (string) ($q['prompt'] ?? '');
            $firstOption = (string) ($q['options'][0] ?? '');
            if (
                str_contains($prompt, 'which statement accurately reflects the course material?')
                && ! $this->isCleanReadableSentence($firstOption)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Detect whether a multi-question quiz has every single multiple-choice correct answer stuck on Option A (index 0).
     *
     * @param array<int, mixed> $questions
     */
    public function hasAllAnswersStuckOnFirstOption(array $questions): bool
    {
        $mcCount = 0;
        foreach ($questions as $q) {
            if (! is_array($q)) {
                return false;
            }
            $type = (string) ($q['type'] ?? 'multiple_choice');
            if ($type !== 'multiple_choice') {
                continue;
            }
            $mcCount++;
            if ((int) ($q['correct_index'] ?? 0) !== 0) {
                return false;
            }
        }
        return $mcCount >= 2;
    }

    /**
     * Shuffle options for multiple-choice items while preserving exact correct_index and answer distribution.
     *
     * @param array<int, array<string, mixed>> $questions
     * @return array<int, array<string, mixed>>
     */
    public function randomizeOptionsPreservingCorrectAnswer(array $questions): array
    {
        $randomized = [];
        $usedPositions = [];

        foreach (array_values($questions) as $idx => $q) {
            if (! is_array($q) || empty($q['options']) || ! is_array($q['options'])) {
                $randomized[] = $q;
                continue;
            }

            $type = (string) ($q['type'] ?? 'multiple_choice');
            if ($type !== 'multiple_choice') {
                $randomized[] = $q;
                continue;
            }

            $options = array_values($q['options']);
            $optCount = count($options);
            if ($optCount < 2) {
                $randomized[] = $q;
                continue;
            }

            $currentCorrectIdx = isset($q['correct_index']) && is_numeric($q['correct_index'])
                ? max(0, min($optCount - 1, (int) $q['correct_index']))
                : 0;
            $realAnswerText = $options[$currentCorrectIdx];

            $distractors = [];
            foreach ($options as $i => $opt) {
                if ($i !== $currentCorrectIdx) {
                    $distractors[] = $opt;
                }
            }
            shuffle($distractors);

            $targetPos = random_int(0, $optCount - 1);
            if ($idx > 0 && isset($usedPositions[$idx - 1]) && $targetPos === $usedPositions[$idx - 1]) {
                $targetPos = ($targetPos + random_int(1, $optCount - 1)) % $optCount;
            }
            if ($idx === 1 && ($usedPositions[0] ?? -1) === 0 && $targetPos === 0) {
                $targetPos = random_int(1, $optCount - 1);
            }

            array_splice($distractors, $targetPos, 0, [$realAnswerText]);
            $newCorrectIdx = array_search($realAnswerText, $distractors, true);

            $q['options'] = array_values($distractors);
            $q['correct_index'] = $newCorrectIdx !== false ? (int) $newCorrectIdx : $targetPos;
            $q['correct_indices'] = [$q['correct_index']];
            $q['correct_answer'] = $realAnswerText;
            $usedPositions[$idx] = $q['correct_index'];
            $randomized[] = $q;
        }

        return $randomized;
    }

    /**
     * Normalize requested question type counts. Defaults cleanly to multiple_choice when omitted.
     *
     * @param array<string, mixed> $typeCounts
     * @return array<string, int>
     */
    public function normalizeTypeCounts(array $typeCounts, int $fallbackCount): array
    {
        $validTypes = ['multiple_choice', 'identification', 'true_false', 'multiple_answer', 'essay'];
        $plan = [];
        $runningTotal = 0;

        foreach ($validTypes as $type) {
            if (! isset($typeCounts[$type]) || ! is_numeric($typeCounts[$type])) {
                continue;
            }
            $n = max(0, min(50, (int) $typeCounts[$type]));
            if ($n > 0) {
                $remainingCapacity = max(0, 50 - $runningTotal);
                $clamped = min($n, $remainingCapacity);
                if ($clamped > 0) {
                    $plan[$type] = $clamped;
                    $runningTotal += $clamped;
                }
            }
        }

        if ($plan === []) {
            $plan['multiple_choice'] = max(1, min(50, $fallbackCount));
        }

        return $plan;
    }

    /**
     * Generate quiz questions across selected question types.
     * When a PDF is attached, questions are derived strictly from content inside the PDF, not the file name or title.
     *
     * @param array<string, mixed> $typeCounts
     * @return array{questions: array<int, array<string, mixed>>, source: string}
     */
    public function generateQuiz(
        string $subject,
        string $topic,
        int $count,
        string $difficulty,
        ?string $pdfText = null,
        ?string $pdfBase64 = null,
        ?string $pdfName = null,
        array $typeCounts = [],
    ): array {
        $plan = $this->normalizeTypeCounts($typeCounts, $count);
        $targetCount = array_sum($plan);

        $structuredPdf = $this->extractPdfStructured($pdfBase64, $pdfText);
        $cleanSentences = $structuredPdf['sentences'];
        $cleanPdfText = $structuredPdf['full_text'];
        $hasPdfUploaded = ! empty($pdfBase64) || trim((string) $pdfName) !== '' || $cleanPdfText !== '';

        $key = config('services.gemini.key') ?: config('services.gemini.api_key');

        if ($key) {
            $typeSpecLines = [];
            foreach ($plan as $qType => $qQty) {
                $label = match ($qType) {
                    'multiple_choice' => 'multiple_choice (4 distinct options, 1 correct_index 0..3)',
                    'identification' => 'identification (short direct answer in correct_answer, no choices)',
                    'true_false' => 'true_false (options strictly ["True","False"], correct_index 0 for True or 1 for False)',
                    'multiple_answer' => 'multiple_answer (4 options, 2-3 correct options listed in correct_indices)',
                    'essay' => 'essay (open-ended prompt with concise key grading points in correct_answer)',
                    default => $qType,
                };
                $typeSpecLines[] = "- {$qQty} x {$label}";
            }
            $typeBreakdownStr = implode("\n", $typeSpecLines);

            $prompt = $hasPdfUploaded
                ? "You are creating an assessment strictly from the attached PDF document.\n"
                    . "CRITICAL RULES:\n"
                    . "1. Base EVERY question, option, and answer STRICTLY on facts, definitions, procedures, and explanations written INSIDE the PDF content. Do NOT infer or invent questions from the PDF file name, document title, or outside knowledge.\n"
                    . "2. Do NOT include em-dashes or generic meta commentary about the PDF.\n"
                    . "3. Generate EXACTLY {$targetCount} {$difficulty} questions matching this exact type distribution:\n{$typeBreakdownStr}\n\n"
                    . ($cleanPdfText !== '' ? "Extracted PDF Content:\n" . Str::limit($cleanPdfText, 12000, '') . "\n\n" : '')
                    . 'Return strictly valid JSON matching the schema.'
                : "Create an academic {$difficulty} quiz for {$subject} covering topic: {$topic}.\n"
                    . "CRITICAL RULES:\n"
                    . "1. Use clear, concise academic phrasing. Avoid em-dashes and avoid generic filler text.\n"
                    . "2. Generate EXACTLY {$targetCount} questions matching this exact type distribution:\n{$typeBreakdownStr}\n\n"
                    . 'Return strictly valid JSON matching the schema.';

            $schema = [
                'type' => 'OBJECT',
                'properties' => [
                    'questions' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'type' => ['type' => 'STRING'],
                                'prompt' => ['type' => 'STRING'],
                                'options' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                                'correct_index' => ['type' => 'INTEGER'],
                                'correct_indices' => ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER']],
                                'correct_answer' => ['type' => 'STRING'],
                                'skill' => ['type' => 'STRING'],
                                'points' => ['type' => 'INTEGER'],
                            ],
                            'required' => ['type', 'prompt', 'skill'],
                        ],
                    ],
                ],
                'required' => ['questions'],
            ];

            $parts = [];
            if (! empty($pdfBase64)) {
                $rawBase64 = preg_replace('/^data:application\/pdf;base64,/i', '', trim($pdfBase64)) ?? '';
                if ($rawBase64 !== '' && strlen($rawBase64) <= 12_000_000) {
                    $parts[] = [
                        'inlineData' => [
                            'mimeType' => 'application/pdf',
                            'data' => $rawBase64,
                        ],
                    ];
                }
            }
            $parts[] = ['text' => $prompt];

            foreach ($this->candidateModels() as $model) {
                try {
                    $response = Http::withoutVerifying()
                        ->withHeaders(['x-goog-api-key' => $key])
                        ->timeout(35)
                        ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                            'contents' => [['parts' => $parts]],
                            'generationConfig' => [
                                'responseMimeType' => 'application/json',
                                'responseSchema' => $schema,
                                'temperature' => 0.3,
                            ],
                        ]);

                    // Some model variants reject complex responseSchema alongside inlineData PDFs; retry cleanly with JSON mime type only
                    if ($response->status() === 400) {
                        $response = Http::withoutVerifying()
                            ->withHeaders(['x-goog-api-key' => $key])
                            ->timeout(35)
                            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                                'contents' => [['parts' => $parts]],
                                'generationConfig' => [
                                    'responseMimeType' => 'application/json',
                                    'temperature' => 0.3,
                                ],
                            ]);
                    }

                    if ($response->status() === 503 || $response->status() === 429) {
                        continue;
                    }

                    $json = $response->throw()->json();
                    $raw = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
                    $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                    $questions = $this->validateMultiTypeQuestions(
                        $decoded['questions'] ?? [],
                        $plan,
                        $cleanSentences,
                        $hasPdfUploaded,
                        $topic,
                        $subject
                    );

                    return ['questions' => $questions, 'source' => $hasPdfUploaded ? 'gemini-pdf' : 'gemini'];
                } catch (\Throwable $e) {
                    Log::warning('Gemini quiz generation attempt failed', [
                        'model' => $model,
                        'has_pdf' => $hasPdfUploaded,
                        'error' => Str::limit($e->getMessage(), 200),
                    ]);
                    continue;
                }
            }
        }

        // Strict inside-PDF local generation: never falls back to filename or title when a PDF is attached
        if ($hasPdfUploaded) {
            if ($cleanSentences === []) {
                throw ValidationException::withMessages([
                    'pdf' => [
                        'Readable text could not be extracted from inside the attached PDF. Upload a searchable text-based PDF (not an image-only scan) so questions can be generated directly from its content.',
                    ],
                ]);
            }

            $pdfQuestions = $this->generateMultiTypeQuestionsFromPdfText($cleanSentences, $plan);

            return [
                'questions' => $pdfQuestions,
                'source' => 'pdf-content',
            ];
        }

        return [
            'questions' => $this->buildTopicQuestionsByPlan($topic, $subject, $plan),
            'source' => 'local-topic',
        ];
    }

    /**
     * Generate post-quiz learning recommendations grounded strictly in missed items,
     * extracted PDF passages, or verified live external references.
     *
     * @param array<int, array<string, mixed>> $questions
     * @return array{summary: string, focus_topics: array<int, string>, action_steps: array<int, string>, references: array<int, array<string, mixed>>, source: string}
     */
    public function recommend(
        string $topic,
        int $score,
        int $max,
        array $questions,
        array $answers,
        ?string $pdfText = null,
        ?string $pdfName = null,
        ?string $pdfBase64 = null,
    ): array {
        $topicSafe = trim($topic) !== '' ? trim($topic) : 'Course Assessment';
        $cleanPdfName = trim((string) $pdfName);
        $structuredPdf = $this->extractPdfStructured($pdfBase64, $pdfText);
        $cleanSentences = $structuredPdf['sentences'];
        $cleanPdfText = $structuredPdf['full_text'];
        $hasPdf = $cleanPdfName !== '' || $cleanPdfText !== '' || ! empty($pdfBase64);

        if ($max > 0 && $score >= $max) {
            return [
                'summary' => 'You answered every question correctly on this assessment. No additional review steps are needed.',
                'focus_topics' => [],
                'action_steps' => [],
                'references' => [],
                'source' => $hasPdf ? 'pdf-perfect' : 'perfect',
            ];
        }

        $missedSkills = [];
        $missedDetails = [];
        foreach (array_values($questions) as $index => $question) {
            if (! is_array($question)) {
                continue;
            }
            $studentAns = $answers[$index] ?? null;
            if (! $this->isQuestionAnsweredCorrectly($question, $studentAns)) {
                $qNum = $index + 1;
                $promptText = trim((string) ($question['prompt'] ?? ''));
                $skillLabel = trim((string) ($question['skill'] ?? ''));
                if ($skillLabel === '' || strtolower($skillLabel) === 'topic understanding') {
                    $skillLabel = "{$topicSafe} (Question #{$qNum})";
                }
                $correctConcept = $this->extractCorrectConceptText($question);
                $missedSkills[] = $skillLabel;
                $missedDetails[] = [
                    'number' => $qNum,
                    'skill' => $skillLabel,
                    'prompt' => $promptText,
                    'concept' => $correctConcept,
                ];
            }
        }

        if ($missedDetails === []) {
            return [
                'summary' => 'You answered every question correctly on this assessment. No additional review steps are needed.',
                'focus_topics' => [],
                'action_steps' => [],
                'references' => [],
                'source' => $hasPdf ? 'pdf-perfect' : 'perfect',
            ];
        }

        $focus = array_values(array_unique($missedSkills));
        $pdfLabel = $cleanPdfName !== '' ? $cleanPdfName : 'Attached Course PDF';

        $pdfReviewSteps = [];
        if ($hasPdf) {
            foreach (array_slice($missedDetails, 0, 4) as $item) {
                $conceptText = $item['concept'] !== ''
                    ? $item['concept']
                    : ($cleanSentences[$item['number'] % max(1, count($cleanSentences))] ?? "Review {$item['skill']} in the attached PDF.");
                $promptSnippet = Str::limit(rtrim($item['prompt'], '? '), 95);
                $pdfReviewSteps[] = "Question #{$item['number']} ({$promptSnippet}): {$conceptText}";
            }
            foreach ($cleanSentences as $sentence) {
                if (count($pdfReviewSteps) >= 4) {
                    break;
                }
                if (! in_array($sentence, $pdfReviewSteps, true)) {
                    $pdfReviewSteps[] = $sentence;
                }
            }
            if ($pdfReviewSteps === []) {
                $pdfReviewSteps[] = "Review the section covering " . implode(', ', array_slice($focus, 0, 3)) . " inside {$pdfLabel}.";
            }
        }

        $resolvedReferences = $hasPdf
            ? $this->refs()->buildPdfReferences($pdfLabel, $missedDetails, $structuredPdf, $cleanPdfText)
            : $this->refs()->resolveTopicReferences($topicSafe, $focus);

        $fallback = [
            'summary' => $hasPdf
                ? "You scored {$score} out of {$max}. Review the highlighted sections inside {$pdfLabel} for the " . count($missedDetails) . ' item' . (count($missedDetails) === 1 ? '' : 's') . ' you missed.'
                : "You scored {$score} out of {$max}. Reviewing " . implode(', ', array_slice($focus, 0, 3)) . ' will improve your score on this unit.',
            'focus_topics' => array_slice($focus, 0, 5),
            'action_steps' => $hasPdf
                ? array_slice($pdfReviewSteps, 0, 4)
                : array_map(
                    fn (array $m) => "Question #{$m['number']}: Review why \"{$m['concept']}\" is the correct answer.",
                    array_slice($missedDetails, 0, 4)
                ),
            'references' => $resolvedReferences,
            'source' => $hasPdf ? 'pdf-learning-ideas' : 'local',
        ];

        $key = config('services.gemini.key') ?: config('services.gemini.api_key');
        if (! $key) {
            return $fallback;
        }

        $missedSummaryLines = array_map(
            fn (array $m) => "- Question #{$m['number']}: \"{$m['prompt']}\" | Answer Key: \"{$m['concept']}\"",
            array_slice($missedDetails, 0, 8)
        );

        $prompt = $hasPdf
            ? "Provide concise, factual review guidance based STRICTLY on the attached PDF (\"{$pdfLabel}\"). Do NOT use em-dashes or vague filler.\n"
                . "Topic: {$topicSafe}. Score: {$score}/{$max}.\n"
                . "Missed Questions:\n" . implode("\n", $missedSummaryLines) . "\n\n"
                . ($cleanPdfText !== '' ? "PDF Content Excerpt:\n" . Str::limit($cleanPdfText, 7000, '') . "\n\n" : '')
                . "Return JSON with:\n"
                . "- summary (2 direct sentences referencing what inside the PDF to review)\n"
                . "- focus_topics (2-4 subtopics from the PDF)\n"
                . "- action_steps (3-4 direct factual review notes quoted or summarized from the PDF)\n"
                . "- references (empty array [])."
            : "Provide concise, practical study notes for a college student. Do NOT use em-dashes.\n"
                . "Topic: {$topicSafe}. Score: {$score}/{$max}.\n"
                . "Missed Questions:\n" . implode("\n", $missedSummaryLines) . "\n\n"
                . "Return JSON with:\n"
                . "- summary (2 direct sentences)\n"
                . "- focus_topics (array of concepts to review)\n"
                . "- action_steps (3-4 concrete review actions)\n"
                . "- references (2-3 objects with title, url, description, source_name pointing only to real verifiable https documentation URLs you are certain exist).";

        $parts = [];
        if ($hasPdf && ! empty($pdfBase64)) {
            $rawBase64 = preg_replace('/^data:application\/pdf;base64,/i', '', trim($pdfBase64)) ?? '';
            if ($rawBase64 !== '' && strlen($rawBase64) <= 12_000_000) {
                $parts[] = [
                    'inlineData' => [
                        'mimeType' => 'application/pdf',
                        'data' => $rawBase64,
                    ],
                ];
            }
        }
        $parts[] = ['text' => $prompt];

        foreach ($this->candidateModels() as $model) {
            try {
                $response = Http::withoutVerifying()->withHeaders(['x-goog-api-key' => $key])->timeout(18)->post(
                    "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
                    ['contents' => [['parts' => $parts]], 'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.3]],
                );

                if ($response->status() === 503 || $response->status() === 429) {
                    continue;
                }

                $json = $response->throw()->json();
                $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
                $data = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
                if (! is_string($data['summary'] ?? null) || ! is_array($data['focus_topics'] ?? null) || ! is_array($data['action_steps'] ?? null)) {
                    continue;
                }

                $finalReferences = $hasPdf
                    ? $resolvedReferences
                    : $this->refs()->resolveTopicReferences(
                        $topicSafe,
                        $focus,
                        is_array($data['references'] ?? null) ? $data['references'] : []
                    );

                $summaryText = $this->sanitizeAcademicText(Str::limit(strip_tags($data['summary']), 520));
                if ($hasPdf && $cleanPdfName !== '' && ! str_contains($summaryText, $cleanPdfName)) {
                    $summaryText = "From {$cleanPdfName}: {$summaryText}";
                }

                return [
                    'summary' => Str::limit($summaryText, 550),
                    'focus_topics' => array_slice(array_map(fn ($v) => $this->sanitizeAcademicText(Str::limit(strip_tags((string) $v), 100)), $data['focus_topics']), 0, 5),
                    'action_steps' => array_slice(array_map(fn ($v) => $this->sanitizeAcademicText(Str::limit(strip_tags((string) $v), 240)), $data['action_steps']), 0, 5),
                    'references' => $finalReferences,
                    'source' => $hasPdf ? 'gemini-pdf' : 'gemini',
                ];
            } catch (\Throwable) {
                continue;
            }
        }

        return $fallback;
    }

    /**
     * Synthesize actionable teacher pedagogical insights from aggregated telemetry.
     *
     * @param array<string, mixed> $telemetry
     * @return array{headline: string, executive_summary: string, recommendations: array<int, array<string, string>>, teaching_strategies: array<int, string>, source: string}
     */
    public function teacherInsights(array $telemetry, bool $refresh = false): array
    {
        $fallback = $this->buildTeacherInsightsFallback($telemetry);
        $summary = is_array($telemetry['summary'] ?? null) ? $telemetry['summary'] : [];
        if ((int) ($summary['total_attempts'] ?? 0) === 0) {
            return $fallback;
        }

        $cacheKey = 'lms_teacher_insights_' . sha1(json_encode([
            'v' => 2,
            'summary' => $summary,
            'weak' => array_slice($telemetry['weak_competencies'] ?? [], 0, 5),
            'missed' => array_slice($telemetry['missed_questions'] ?? [], 0, 5),
            'sections' => array_slice($telemetry['section_breakdown'] ?? [], 0, 6),
        ]) ?: '');

        if (! $refresh && ($cached = Cache::get($cacheKey)) && is_array($cached)) {
            return $cached;
        }

        $key = config('services.gemini.key') ?: config('services.gemini.api_key');
        if (! is_string($key) || trim($key) === '') {
            Cache::put($cacheKey, $fallback, now()->addMinutes(10));
            return $fallback;
        }

        $prompt = "You are an academic instructional coach helping a college instructor review quiz results.\n"
            . "Do NOT use em-dashes. Be concise, direct, and grounded strictly in the metrics below.\n\n"
            . 'Class Summary: ' . json_encode($summary) . "\n"
            . 'Weakest Competencies: ' . json_encode(array_slice($telemetry['weak_competencies'] ?? [], 0, 5)) . "\n"
            . 'Most Missed Questions & Misconceptions: ' . json_encode(array_slice($telemetry['missed_questions'] ?? [], 0, 5)) . "\n"
            . 'Section Performance: ' . json_encode(array_slice($telemetry['section_breakdown'] ?? [], 0, 6)) . "\n\n"
            . "Return JSON with:\n"
            . "- headline (string, max 110 chars)\n"
            . "- executive_summary (string, 2-3 sentences citing specific competencies, miss rates, or sections)\n"
            . "- recommendations (array of 3-4 objects: title, priority ('high'|'medium'|'positive'), category ('remediation'|'misconception'|'integrity'|'differentiation'), rationale, action_step, target_group)\n"
            . "- teaching_strategies (array of 3 concise next-class teaching activities).";

        foreach ($this->candidateModels() as $model) {
            try {
                $response = Http::withoutVerifying()->withHeaders(['x-goog-api-key' => $key])->timeout(18)->post(
                    "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
                    [
                        'contents' => [['parts' => [['text' => $prompt]]]],
                        'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.3],
                    ],
                );

                if ($response->status() === 503 || $response->status() === 429) {
                    continue;
                }

                $json = $response->throw()->json();
                $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
                $data = json_decode($text, true, flags: JSON_THROW_ON_ERROR);

                if (! is_string($data['headline'] ?? null) || ! is_string($data['executive_summary'] ?? null) || ! is_array($data['recommendations'] ?? null)) {
                    continue;
                }

                $allowedPriorities = ['high', 'medium', 'positive'];
                $allowedCategories = ['remediation', 'misconception', 'integrity', 'differentiation'];
                $recs = [];
                foreach (array_slice($data['recommendations'], 0, 4) as $rec) {
                    if (! is_array($rec) || empty($rec['title']) || empty($rec['action_step'])) {
                        continue;
                    }
                    $priority = strtolower((string) ($rec['priority'] ?? 'medium'));
                    $category = strtolower((string) ($rec['category'] ?? 'remediation'));
                    $recs[] = [
                        'title' => $this->sanitizeAcademicText(Str::limit(strip_tags((string) $rec['title']), 90)),
                        'priority' => in_array($priority, $allowedPriorities, true) ? $priority : 'medium',
                        'category' => in_array($category, $allowedCategories, true) ? $category : 'remediation',
                        'rationale' => $this->sanitizeAcademicText(Str::limit(strip_tags((string) ($rec['rationale'] ?? '')), 240)),
                        'action_step' => $this->sanitizeAcademicText(Str::limit(strip_tags((string) $rec['action_step']), 240)),
                        'target_group' => $this->sanitizeAcademicText(Str::limit(strip_tags((string) ($rec['target_group'] ?? 'All scoped learners')), 80)),
                    ];
                }

                if ($recs === []) {
                    continue;
                }

                $strategies = is_array($data['teaching_strategies'] ?? null)
                    ? array_values(array_filter(array_slice(array_map(
                        fn ($item) => $this->sanitizeAcademicText(Str::limit(strip_tags((string) $item), 220)),
                        $data['teaching_strategies']
                    ), 0, 4)))
                    : $fallback['teaching_strategies'];

                $result = [
                    'headline' => $this->sanitizeAcademicText(Str::limit(strip_tags($data['headline']), 120)),
                    'executive_summary' => $this->sanitizeAcademicText(Str::limit(strip_tags($data['executive_summary']), 520)),
                    'recommendations' => $recs,
                    'teaching_strategies' => $strategies !== [] ? $strategies : $fallback['teaching_strategies'],
                    'source' => 'gemini',
                ];

                Cache::put($cacheKey, $result, now()->addMinutes(10));
                return $result;
            } catch (\Throwable) {
                continue;
            }
        }

        Cache::put($cacheKey, $fallback, now()->addMinutes(10));
        return $fallback;
    }

    /**
     * @param array<string, mixed> $telemetry
     * @return array{headline: string, executive_summary: string, recommendations: array<int, array<string, string>>, teaching_strategies: array<int, string>, source: string}
     */
    private function buildTeacherInsightsFallback(array $telemetry): array
    {
        $summary = is_array($telemetry['summary'] ?? null) ? $telemetry['summary'] : [];
        $totalAttempts = (int) ($summary['total_attempts'] ?? 0);
        $avg = (float) ($summary['average_percentage'] ?? 0);
        $passRate = (float) ($summary['pass_rate'] ?? 0);
        $atRiskCount = (int) ($summary['at_risk_count'] ?? 0);
        $flaggedCount = (int) ($summary['flagged_attempts'] ?? 0);
        $handledYear = $summary['handled_year_level'] ?? null;

        if ($totalAttempts === 0) {
            $scopeNote = $handledYear ? " for your assigned {$handledYear} classes" : '';
            return [
                'headline' => 'Awaiting Student Assessment Data',
                'executive_summary' => "No completed submissions are recorded{$scopeNote} yet. Publish an assessment to review item-level miss rates, section scores, and remedial topics.",
                'recommendations' => [
                    [
                        'title' => 'Publish a Baseline Check',
                        'priority' => 'medium',
                        'category' => 'remediation',
                        'rationale' => 'A short 5-item formative check establishes baseline performance before graded exams.',
                        'action_step' => 'Create or publish a 5-question quiz covering foundational unit concepts.',
                        'target_group' => $handledYear ?: 'Assigned Year Level',
                    ],
                ],
                'teaching_strategies' => [
                    'Run a brief ungraded check at the start of class to gauge prior knowledge.',
                    'Attach a study PDF to your quiz so student review notes cite the exact handout pages.',
                    'Enable Live Monitoring during formative quizzes to check student pacing in real time.',
                ],
                'source' => 'local-heuristic',
            ];
        }

        $weakest = $telemetry['weak_competencies'][0] ?? null;
        $topMissed = $telemetry['missed_questions'][0] ?? null;
        $sections = is_array($telemetry['section_breakdown'] ?? null) ? $telemetry['section_breakdown'] : [];
        $lowestSection = $sections[0] ?? null;
        $highestSection = count($sections) > 1 ? $sections[count($sections) - 1] : null;

        $headline = $weakest
            ? "Focus Review on {$weakest['competency']} ({$weakest['miss_rate']}% miss rate)"
            : ($avg < 70
                ? "Class Average at {$avg}%: Concept Reinforcement Needed"
                : "Solid Class Mastery ({$avg}% avg): Address Remaining Gaps");

        $weakSentence = $weakest
            ? "The lowest competency is {$weakest['competency']} at {$weakest['accuracy']}% accuracy ({$weakest['missed_count']} missed responses)."
            : 'Performance varies across assessed items.';
        $sectionSentence = ($lowestSection && $highestSection && $lowestSection['section'] !== $highestSection['section'])
            ? " {$lowestSection['section']} averages {$lowestSection['average_percentage']}%, trailing {$highestSection['section']} ({$highestSection['average_percentage']}%)."
            : ($lowestSection ? " {$lowestSection['section']} currently averages {$lowestSection['average_percentage']}%." : '');
        $integritySentence = $flaggedCount > 0
            ? " {$flaggedCount} submission(s) recorded proctoring integrity alerts requiring verification."
            : '';

        $executiveSummary = "Across {$totalAttempts} submission(s) (" . ($handledYear ?: 'all handled classes') . "), composite mastery is {$avg}% with a {$passRate}% pass rate. {$weakSentence}{$sectionSentence}{$integritySentence}";

        $recommendations = [];

        if ($weakest) {
            $recommendations[] = [
                'title' => "Reteach \"{$weakest['competency']}\"",
                'priority' => ((float) $weakest['accuracy'] < 60) ? 'high' : 'medium',
                'category' => 'remediation',
                'rationale' => "Only {$weakest['accuracy']}% of responses on {$weakest['competency']} were correct ({$weakest['missed_count']} of {$weakest['questions_answered']} missed).",
                'action_step' => "Walk through a worked example on {$weakest['competency']} at the start of the next session, then run a short 5-item formative check.",
                'target_group' => $lowestSection['section'] ?? ($handledYear ?: 'All Learners'),
            ];
        }

        if ($topMissed) {
            $wrongHint = ! empty($topMissed['most_common_wrong_answer'])
                ? " Many learners selected \"{$topMissed['most_common_wrong_answer']}\"."
                : '';
            $recommendations[] = [
                'title' => "Address Top Misconception ({$topMissed['miss_rate']}% Missed)",
                'priority' => ((float) $topMissed['miss_rate'] >= 50) ? 'high' : 'medium',
                'category' => 'misconception',
                'rationale' => "Item \"" . Str::limit((string) $topMissed['prompt'], 75) . "\" had a {$topMissed['miss_rate']}% error rate.{$wrongHint}",
                'action_step' => 'Review this question together in class and explain why the common wrong answer is incorrect.',
                'target_group' => $topMissed['quiz_title'] ?? 'Quiz Takers',
            ];
        }

        if ($atRiskCount > 0) {
            $recommendations[] = [
                'title' => "Support {$atRiskCount} At-Risk Learner(s) (<60%)",
                'priority' => 'high',
                'category' => 'differentiation',
                'rationale' => "{$atRiskCount} submission(s) scored below the 60% mastery threshold and risk falling behind upcoming summative assessments.",
                'action_step' => 'Assign below-60% students a targeted practice quiz with Allow Review enabled.',
                'target_group' => "{$atRiskCount} Flagged / Below-60% Learner(s)",
            ];
        }

        if ($flaggedCount > 0) {
            $recommendations[] = [
                'title' => "Audit {$flaggedCount} Proctoring Integrity Alert(s)",
                'priority' => 'medium',
                'category' => 'integrity',
                'rationale' => 'Tab switches or focus losses occurred during quiz attempts, which may affect assessment reliability.',
                'action_step' => 'Inspect timestamps in Submission Logs and enable question shuffling for your next exam.',
                'target_group' => 'Flagged Attempts',
            ];
        } elseif ($avg >= 80) {
            $recommendations[] = [
                'title' => 'Extend Mastery with Applied Challenges',
                'priority' => 'positive',
                'category' => 'differentiation',
                'rationale' => "Strong overall average ({$avg}%) indicates readiness beyond basic recall items.",
                'action_step' => 'Include 2-3 applied scenario questions in the next assessment to challenge top performers.',
                'target_group' => $highestSection['section'] ?? 'High-Performing Cohort',
            ];
        }

        $strategies = [
            $weakest
                ? "10-Minute Micro-Reteach + 5-Item Check focused specifically on {$weakest['competency']}."
                : 'Peer Error Analysis: divide the class into pairs to compare answers on the top 2 missed items.',
            $lowestSection && $highestSection && $lowestSection['section'] !== $highestSection['section']
                ? "Targeted Scaffolding for {$lowestSection['section']} ({$lowestSection['average_percentage']}%): provide a concise reference sheet before the next lab."
                : 'Guided Walkthrough: solve one missed problem step-by-step and clarify common pitfalls.',
            'Draft a targeted Remedial Practice Quiz (Allow Review ON) so struggling learners reinforce weak skills.',
        ];

        return [
            'headline' => $this->sanitizeAcademicText(Str::limit($headline, 120)),
            'executive_summary' => $this->sanitizeAcademicText(Str::limit($executiveSummary, 520)),
            'recommendations' => array_slice($recommendations, 0, 4),
            'teaching_strategies' => array_map(fn ($s) => $this->sanitizeAcademicText($s), $strategies),
            'source' => 'local-heuristic',
        ];
    }

    /**
     * Build genuine factual multi-type questions strictly from parsed PDF sentences.
     * Supports multiple_choice, identification, true_false, multiple_answer, and essay.
     *
     * @param array<int, string> $sentences
     * @param array<string, int> $plan
     * @return array<int, array<string, mixed>>
     */
    private function generateMultiTypeQuestionsFromPdfText(array $sentences, array $plan): array
    {
        $cleanFacts = array_values(array_filter(array_map('trim', $sentences), fn (string $s) => strlen($s) >= 20));
        if ($cleanFacts === []) {
            return [];
        }

        $factsCount = count($cleanFacts);
        $cursor = 0;
        $questions = [];

        foreach ($plan as $qType => $qty) {
            for ($i = 0; $i < $qty; $i++) {
                $fact = $cleanFacts[$cursor % $factsCount];
                $cursor++;

                $questions[] = match ($qType) {
                    'identification' => $this->buildPdfIdentificationQuestion($fact, $cleanFacts, $cursor),
                    'true_false' => $this->buildPdfTrueFalseQuestion($fact, $cleanFacts, $i),
                    'multiple_answer' => $this->buildPdfMultipleAnswerQuestion($fact, $cleanFacts, $cursor),
                    'essay' => $this->buildPdfEssayQuestion($fact, $cursor),
                    default => $this->buildPdfMcqQuestion($fact, $cleanFacts, $cursor),
                };
            }
        }

        return $this->randomizeOptionsPreservingCorrectAnswer($questions);
    }

    /**
     * @param array<int, string> $allFacts
     * @return array<string, mixed>
     */
    private function buildPdfMcqQuestion(string $fact, array $allFacts, int $seed): array
    {
        $parsed = $this->extractTermAndDefinition($fact);
        $shortFact = Str::limit($fact, 165);
        $distractors = [];

        if ($parsed !== null) {
            $term = $parsed['term'];
            $definition = Str::limit($parsed['definition'], 160);
            $prompt = "Based on the attached document, what accurately describes {$term}?";
            $skill = Str::limit($term, 80);
            $correctText = $definition;

            // Gather contrasting statements from other facts inside the same PDF
            foreach ($allFacts as $candidateFact) {
                if (count($distractors) >= 3) {
                    break;
                }
                if ($candidateFact === $fact) {
                    continue;
                }
                $altParsed = $this->extractTermAndDefinition($candidateFact);
                $altText = $altParsed !== null
                    ? Str::limit($altParsed['definition'], 155)
                    : Str::limit($candidateFact, 155);
                if (strcasecmp($altText, $correctText) !== 0 && ! in_array($altText, $distractors, true)) {
                    $distractors[] = $altText;
                }
            }
        } else {
            $prompt = 'Which statement accurately reflects a fact stated in the attached PDF material?';
            $skill = 'Reading Comprehension #' . $seed;
            $correctText = $shortFact;
        }

        // Fill remaining distractor slots strictly by inverting/negating actual PDF facts
        $variantIdx = 0;
        while (count($distractors) < 3) {
            $sourceFact = $allFacts[($seed + $variantIdx) % count($allFacts)];
            $negated = $this->createFactualNegation($sourceFact, $allFacts, $seed + $variantIdx);
            $negatedLimited = Str::limit($negated, 160);
            if (
                strcasecmp($negatedLimited, $correctText) !== 0
                && ! in_array($negatedLimited, $distractors, true)
            ) {
                $distractors[] = $negatedLimited;
            }
            $variantIdx++;
            if ($variantIdx > 12) {
                $distractors[] = 'The document explicitly states the opposite is required in every scenario #' . count($distractors);
            }
        }

        $options = array_slice($distractors, 0, 3);
        array_unshift($options, $correctText);

        return [
            'type' => 'multiple_choice',
            'prompt' => $prompt,
            'skill' => $skill,
            'points' => 1,
            'options' => $options,
            'correct_index' => 0,
            'correct_indices' => [0],
            'correct_answer' => $correctText,
        ];
    }

    /**
     * @param array<int, string> $allFacts
     * @return array<string, mixed>
     */
    private function buildPdfIdentificationQuestion(string $fact, array $allFacts, int $seed): array
    {
        $parsed = $this->extractTermAndDefinition($fact);
        if ($parsed !== null) {
            $answer = trim($parsed['term'], " \t\n\r\0\x0B.:;");
            $definition = rtrim($parsed['definition'], '. ');
            $prompt = "Identify the term from the attached PDF described as: {$definition}.";
            $skill = Str::limit($answer, 80);
        } else {
            // Pick a prominent capitalized noun phrase or technical term inside the PDF sentence
            $answer = $this->extractProminentTermFromSentence($fact, $allFacts, $seed);
            $masked = str_ireplace($answer, '_____', $fact);
            $prompt = "Fill in the missing term from the attached PDF: \"{$masked}\"";
            $skill = Str::limit($answer, 80);
        }

        return [
            'type' => 'identification',
            'prompt' => $prompt,
            'skill' => $skill,
            'points' => 1,
            'options' => [$answer, $answer],
            'correct_index' => 0,
            'correct_indices' => [0],
            'correct_answer' => $answer,
        ];
    }

    /**
     * @param array<int, string> $allFacts
     * @return array<string, mixed>
     */
    private function buildPdfTrueFalseQuestion(string $fact, array $allFacts, int $itemIndex): array
    {
        $makeFalse = ($itemIndex % 2) === 1;
        $statement = $makeFalse ? $this->createFactualNegation($fact, $allFacts, $itemIndex) : $fact;
        $correctIndex = $makeFalse ? 1 : 0;

        return [
            'type' => 'true_false',
            'prompt' => 'True or False (according to the attached PDF): ' . rtrim($statement, '. ') . '.',
            'skill' => Str::limit($this->extractTermAndDefinition($fact)['term'] ?? 'PDF Verification', 80),
            'points' => 1,
            'options' => ['True', 'False'],
            'correct_index' => $correctIndex,
            'correct_indices' => [$correctIndex],
            'correct_answer' => $correctIndex === 1 ? 'False' : 'True',
        ];
    }

    /**
     * @param array<int, string> $allFacts
     * @return array<string, mixed>
     */
    private function buildPdfMultipleAnswerQuestion(string $fact, array $allFacts, int $seed): array
    {
        $trueOne = Str::limit($fact, 155);
        $trueTwo = Str::limit($allFacts[($seed + 1) % count($allFacts)], 155);
        if (strcasecmp($trueOne, $trueTwo) === 0) {
            $trueTwo = 'Accurate details must align directly with the definitions stated in the document.';
        }

        $falseOne = Str::limit($this->createFactualNegation($fact, $allFacts, $seed), 155);
        $falseTwo = Str::limit($this->createFactualNegation($allFacts[($seed + 2) % count($allFacts)], $allFacts, $seed + 1), 155);
        if (strcasecmp($falseOne, $falseTwo) === 0) {
            $falseTwo = 'None of the procedures described in the attached PDF apply under normal conditions.';
        }

        $options = [$trueOne, $trueTwo, $falseOne, $falseTwo];

        return [
            'type' => 'multiple_answer',
            'prompt' => 'Select ALL statements that are directly supported by the attached PDF material.',
            'skill' => Str::limit($this->extractTermAndDefinition($fact)['term'] ?? 'PDF Comprehension', 80),
            'points' => 1,
            'options' => $options,
            'correct_index' => 0,
            'correct_indices' => [0, 1],
            'correct_answer' => $trueOne,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPdfEssayQuestion(string $fact, int $seed): array
    {
        $parsed = $this->extractTermAndDefinition($fact);
        $focusLabel = $parsed !== null ? $parsed['term'] : 'this concept';

        return [
            'type' => 'essay',
            'prompt' => $parsed !== null
                ? "Using concepts from the attached PDF, explain {$focusLabel} and describe its significance."
                : "Explain the following key concept presented in the attached PDF (#{$seed}): \"" . Str::limit($fact, 140) . '"',
            'skill' => Str::limit($focusLabel, 80),
            'points' => 5,
            'options' => [$fact, 'Essay'],
            'correct_index' => 0,
            'correct_indices' => [0],
            'correct_answer' => $fact,
        ];
    }

    /**
     * Parse "<Subject/Term> is/are/refers to/requires/defines/means/prevents/uses <Definition>".
     *
     * @return array{term: string, definition: string}|null
     */
    private function extractTermAndDefinition(string $sentence): ?array
    {
        $patterns = [
            '/^([A-Z][A-Za-z0-9\s()\/\-]{2,65}?):\s+(.{15,})$/',
            '/^(.{3,65}?)\s+(?:is defined as|refers to|is|are|means|requires that|requires|consists of|represents)\s+(.{15,})$/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, trim($sentence), $m)) {
                $term = trim($m[1], " \t\n\r\0\x0B\"'");
                $def = trim($m[2], " \t\n\r\0\x0B");
                if (strlen($term) >= 2 && count(explode(' ', $term)) <= 8 && strlen($def) >= 12) {
                    return ['term' => $term, 'definition' => ucfirst($def)];
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $allFacts
     */
    private function extractProminentTermFromSentence(string $sentence, array $allFacts, int $seed): string
    {
        if (preg_match('/\b([A-Z][a-zA-Z0-9]{2,}(?:\s+[A-Z][a-zA-Z0-9]{2,}){0,2})\b/', $sentence, $m)) {
            $candidate = trim($m[1]);
            if (! in_array(strtolower($candidate), ['the', 'this', 'that', 'when', 'based', 'according', 'which', 'what'], true)) {
                return $candidate;
            }
        }

        $words = preg_split('/\s+/', preg_replace('/[^A-Za-z0-9\s-]/', '', $sentence) ?? '') ?: [];
        foreach ($words as $w) {
            if (strlen($w) >= 6) {
                return $w;
            }
        }

        $parsed = $this->extractTermAndDefinition($allFacts[$seed % count($allFacts)]);
        return $parsed['term'] ?? 'Key Concept';
    }

    /**
     * Create a strictly false version of an actual PDF statement for True/False or MCQ distractors.
     *
     * @param array<int, string> $allFacts
     */
    private function createFactualNegation(string $fact, array $allFacts, int $seed): string
    {
        $replacements = [
            '/\bis not\b/i' => 'is always',
            '/\bis\b/i' => 'is never',
            '/\bare not\b/i' => 'are always',
            '/\bare\b/i' => 'are never',
            '/\brequires\b/i' => 'prohibits',
            '/\brequire\b/i' => 'eliminate the need for',
            '/\bprevents\b/i' => 'introduces',
            '/\bprevent\b/i' => 'increase',
            '/\bmust\b/i' => 'should never',
            '/\ballows\b/i' => 'blocks',
            '/\benables\b/i' => 'disables',
            '/\bincreases\b/i' => 'eliminates',
            '/\breduces\b/i' => 'multiplies',
            '/\bcan\b/i' => 'cannot',
        ];

        foreach ($replacements as $regex => $replacement) {
            if (preg_match($regex, $fact)) {
                $inverted = preg_replace($regex, $replacement, $fact, 1);
                if (is_string($inverted) && $inverted !== $fact) {
                    return $inverted;
                }
            }
        }

        return 'Contrary to the PDF, ' . lcfirst(rtrim($fact, '. ')) . ' is completely unnecessary.';
    }

    /**
     * Validate Gemini response items and enforce exact requested counts & shapes across all 5 question types.
     *
     * @param array<mixed> $rawQuestions
     * @param array<string, int> $plan
     * @param array<int, string> $pdfSentences
     * @return array<int, array<string, mixed>>
     */
    private function validateMultiTypeQuestions(
        array $rawQuestions,
        array $plan,
        array $pdfSentences,
        bool $hasPdfUploaded,
        string $topic,
        string $subject
    ): array {
        if (empty($rawQuestions)) {
            throw new \UnexpectedValueException('No questions generated by AI provider.');
        }

        $buckets = [];
        foreach (array_keys($plan) as $t) {
            $buckets[$t] = [];
        }

        $validTypes = ['multiple_choice', 'identification', 'true_false', 'multiple_answer', 'essay'];
        $defaultType = array_key_first($plan) ?? 'multiple_choice';

        foreach ($rawQuestions as $question) {
            if (! is_array($question)) {
                continue;
            }
            $prompt = $this->sanitizeAcademicText(trim(strip_tags((string) ($question['prompt'] ?? ''))));
            if ($prompt === '') {
                continue;
            }

            $rawType = strtolower(trim((string) ($question['type'] ?? $defaultType)));
            $qType = in_array($rawType, $validTypes, true) ? $rawType : $defaultType;
            if (! isset($buckets[$qType])) {
                // Reassign only if the requested plan didn't ask for that type
                $qType = $defaultType;
            }

            $skill = $this->sanitizeAcademicText(trim(strip_tags((string) ($question['skill'] ?? $topic ?: 'Core Concept'))));
            $points = isset($question['points']) && is_numeric($question['points'])
                ? max(1, min(100, (int) $question['points']))
                : ($qType === 'essay' ? 5 : 1);

            if ($qType === 'true_false') {
                $rawAnswer = strtolower(trim((string) ($question['correct_answer'] ?? '')));
                $cIdx = ($rawAnswer === 'false' || ((int) ($question['correct_index'] ?? 0)) === 1) ? 1 : 0;
                $buckets[$qType][] = [
                    'type' => 'true_false',
                    'prompt' => Str::limit($prompt, 500),
                    'skill' => Str::limit($skill ?: 'Verification', 100),
                    'points' => $points,
                    'options' => ['True', 'False'],
                    'correct_index' => $cIdx,
                    'correct_indices' => [$cIdx],
                    'correct_answer' => $cIdx === 1 ? 'False' : 'True',
                ];
                continue;
            }

            if ($qType === 'identification') {
                $rawOpts = is_array($question['options'] ?? null) ? $question['options'] : [];
                $ans = $this->sanitizeAcademicText(trim(strip_tags((string) ($question['correct_answer'] ?? ($rawOpts[0] ?? '')))));
                if ($ans === '') {
                    continue;
                }
                $buckets[$qType][] = [
                    'type' => 'identification',
                    'prompt' => Str::limit($prompt, 500),
                    'skill' => Str::limit($skill ?: 'Identification', 100),
                    'points' => $points,
                    'options' => [$ans, $ans],
                    'correct_index' => 0,
                    'correct_indices' => [0],
                    'correct_answer' => $ans,
                ];
                continue;
            }

            if ($qType === 'essay') {
                $rubric = $this->sanitizeAcademicText(trim(strip_tags((string) ($question['correct_answer'] ?? ''))));
                $buckets[$qType][] = [
                    'type' => 'essay',
                    'prompt' => Str::limit($prompt, 500),
                    'skill' => Str::limit($skill ?: 'Critical Response', 100),
                    'points' => max(1, $points),
                    'options' => [$rubric ?: 'Essay Response', 'Essay'],
                    'correct_index' => 0,
                    'correct_indices' => [0],
                    'correct_answer' => $rubric,
                ];
                continue;
            }

            $rawOptions = is_array($question['options'] ?? null) ? $question['options'] : [];
            $options = [];
            foreach ($rawOptions as $opt) {
                $cleanedOpt = $this->sanitizeAcademicText(trim(strip_tags((string) $opt)));
                if ($cleanedOpt !== '' && ! in_array($cleanedOpt, $options, true)) {
                    $options[] = $cleanedOpt;
                }
            }
            while (count($options) < 4) {
                $options[] = 'Option ' . chr(65 + count($options));
            }
            $options = array_slice($options, 0, 4);

            $rawIndex = $question['correct_index'] ?? 0;
            $correctIndex = is_numeric($rawIndex) ? (int) $rawIndex : 0;
            if ($correctIndex >= 4 || $correctIndex < 0) {
                $correctIndex = 0;
            }

            $correctIndices = is_array($question['correct_indices'] ?? null) && ! empty($question['correct_indices'])
                ? array_values(array_unique(array_filter(
                    array_map('intval', $question['correct_indices']),
                    fn (int $idx) => $idx >= 0 && $idx < count($options)
                )))
                : [$correctIndex];
            if ($correctIndices === []) {
                $correctIndices = [$correctIndex];
            }
            sort($correctIndices);

            $buckets[$qType][] = [
                'type' => $qType,
                'prompt' => Str::limit($prompt, 500),
                'skill' => Str::limit($skill ?: 'Concept Check', 100),
                'points' => $points,
                'options' => $options,
                'correct_index' => $qType === 'multiple_answer' ? $correctIndices[0] : $correctIndex,
                'correct_indices' => $qType === 'multiple_answer' ? $correctIndices : [$correctIndex],
                'correct_answer' => $options[$correctIndices[0] ?? $correctIndex] ?? '',
            ];
        }

        // Top up any underfilled requested types deterministically from PDF content (or topic fallback if no PDF)
        $finalQuestions = [];
        foreach ($plan as $qType => $neededQty) {
            $collected = array_slice($buckets[$qType] ?? [], 0, $neededQty);
            $missing = $neededQty - count($collected);
            if ($missing > 0) {
                if ($hasPdfUploaded && $pdfSentences !== []) {
                    $fillers = $this->generateMultiTypeQuestionsFromPdfText($pdfSentences, [$qType => $missing]);
                } else {
                    $fillers = $this->buildTopicQuestionsByPlan($topic, $subject, [$qType => $missing]);
                }
                $collected = array_merge($collected, array_slice($fillers, 0, $missing));
            }
            $finalQuestions = array_merge($finalQuestions, $collected);
        }

        if ($finalQuestions === []) {
            throw new \UnexpectedValueException('Could not parse valid questions from AI response.');
        }

        return $this->randomizeOptionsPreservingCorrectAnswer($finalQuestions);
    }

    /**
     * Build topic-based mixed-type questions when offline and no PDF is attached.
     *
     * @param array<string, int> $plan
     * @return array<int, array<string, mixed>>
     */
    private function buildTopicQuestionsByPlan(string $topic, string $subject, array $plan): array
    {
        $totalNeeded = array_sum($plan);
        $baseMcqs = $this->sampleQuestions($topic, $subject, max(10, $totalNeeded));
        $cursor = 0;
        $out = [];

        foreach ($plan as $qType => $qty) {
            for ($i = 0; $i < $qty; $i++) {
                $base = $baseMcqs[$cursor % count($baseMcqs)];
                $cursor++;
                $correctOpt = $base['options'][$base['correct_index']] ?? ($base['options'][0] ?? '');

                if ($qType === 'true_false') {
                    $isFalse = ($i % 2) === 1;
                    $altWrong = $base['options'][($base['correct_index'] + 1) % count($base['options'])] ?? 'No validation is required.';
                    $out[] = [
                        'type' => 'true_false',
                        'prompt' => $isFalse
                            ? "True or False: Regarding {$base['skill']}, {$altWrong}"
                            : "True or False: Regarding {$base['skill']}, {$correctOpt}.",
                        'skill' => $base['skill'],
                        'points' => 1,
                        'options' => ['True', 'False'],
                        'correct_index' => $isFalse ? 1 : 0,
                        'correct_indices' => [$isFalse ? 1 : 0],
                        'correct_answer' => $isFalse ? 'False' : 'True',
                    ];
                } elseif ($qType === 'identification') {
                    $out[] = [
                        'type' => 'identification',
                        'prompt' => "Identify the concept in {$topic} associated with: " . Str::limit($correctOpt, 150),
                        'skill' => $base['skill'],
                        'points' => 1,
                        'options' => [$base['skill'], $base['skill']],
                        'correct_index' => 0,
                        'correct_indices' => [0],
                        'correct_answer' => $base['skill'],
                    ];
                } elseif ($qType === 'multiple_answer') {
                    $wrongA = $base['options'][($base['correct_index'] + 1) % count($base['options'])] ?? 'Skipping verification checks';
                    $wrongB = $base['options'][($base['correct_index'] + 2) % count($base['options'])] ?? 'Storing unencrypted plaintext credentials';
                    $out[] = [
                        'type' => 'multiple_answer',
                        'prompt' => "Select all practices that correctly apply to {$base['skill']} in {$topic}:",
                        'skill' => $base['skill'],
                        'points' => 1,
                        'options' => [
                            $correctOpt,
                            "Documenting and verifying {$base['skill']} standards consistently",
                            $wrongA,
                            $wrongB,
                        ],
                        'correct_index' => 0,
                        'correct_indices' => [0, 1],
                        'correct_answer' => $correctOpt,
                    ];
                } elseif ($qType === 'essay') {
                    $out[] = [
                        'type' => 'essay',
                        'prompt' => "Explain the role and proper application of {$base['skill']} in {$topic} ({$subject}).",
                        'skill' => $base['skill'],
                        'points' => 5,
                        'options' => [$correctOpt, 'Essay'],
                        'correct_index' => 0,
                        'correct_indices' => [0],
                        'correct_answer' => $correctOpt,
                    ];
                } else {
                    $out[] = array_merge($base, [
                        'type' => 'multiple_choice',
                        'points' => 1,
                        'correct_indices' => [$base['correct_index']],
                        'correct_answer' => $correctOpt,
                    ]);
                }
            }
        }

        return $this->randomizeOptionsPreservingCorrectAnswer($out);
    }

    /**
     * @param array<string, mixed> $question
     */
    private function isQuestionAnsweredCorrectly(array $question, mixed $rawAnswer): bool
    {
        $type = (string) ($question['type'] ?? 'multiple_choice');
        if ($type === 'identification') {
            $studentText = is_string($rawAnswer) || is_numeric($rawAnswer) ? trim((string) $rawAnswer) : '';
            if ($studentText === '') {
                return false;
            }
            $keyText = trim((string) ($question['correct_answer'] ?? ($question['options'][0] ?? '')));
            $accepted = array_values(array_filter(array_map(
                fn ($s) => strtolower(trim($s)),
                explode(',', $keyText)
            ), fn ($s) => $s !== ''));
            if ($accepted === []) {
                $accepted = [strtolower($keyText)];
            }
            return in_array(strtolower($studentText), $accepted, true);
        }

        if ($type === 'essay') {
            $studentText = is_string($rawAnswer) || is_numeric($rawAnswer) ? trim((string) $rawAnswer) : '';
            if ($studentText === '') {
                return false;
            }
            $keyText = trim((string) ($question['correct_answer'] ?? ($question['options'][0] ?? '')));
            if ($keyText === '') {
                return strlen($studentText) >= 10;
            }
            return str_contains(strtolower($studentText), strtolower($keyText)) || strlen($studentText) >= 15;
        }

        if ($type === 'multiple_answer') {
            $selected = [];
            if (is_array($rawAnswer)) {
                foreach ($rawAnswer as $idx) {
                    if (is_numeric($idx) && (int) $idx >= 0) {
                        $selected[] = (int) $idx;
                    }
                }
            }
            $selected = array_values(array_unique($selected));
            sort($selected);
            $correctIndices = is_array($question['correct_indices'] ?? null) && ! empty($question['correct_indices'])
                ? array_values(array_unique(array_map('intval', $question['correct_indices'])))
                : [(int) ($question['correct_index'] ?? 0)];
            sort($correctIndices);
            return $selected !== [] && $selected === $correctIndices;
        }

        $picked = is_numeric($rawAnswer) ? (int) $rawAnswer : -1;
        return $picked >= 0 && $picked === (int) ($question['correct_index'] ?? 0);
    }

    /**
     * @param array<string, mixed> $question
     */
    private function extractCorrectConceptText(array $question): string
    {
        $type = (string) ($question['type'] ?? 'multiple_choice');
        if ($type === 'identification' || $type === 'essay') {
            return trim((string) ($question['correct_answer'] ?? ($question['options'][0] ?? '')));
        }
        if ($type === 'multiple_answer') {
            $options = is_array($question['options'] ?? null) ? array_values($question['options']) : [];
            $indices = is_array($question['correct_indices'] ?? null) && ! empty($question['correct_indices'])
                ? array_map('intval', $question['correct_indices'])
                : [(int) ($question['correct_index'] ?? 0)];
            $parts = [];
            foreach ($indices as $i) {
                if (isset($options[$i])) {
                    $parts[] = trim((string) $options[$i]);
                }
            }
            return implode('; ', $parts);
        }
        $options = is_array($question['options'] ?? null) ? array_values($question['options']) : [];
        $correctIdx = (int) ($question['correct_index'] ?? 0);
        return trim((string) ($options[$correctIdx] ?? ($options[0] ?? '')));
    }

    /** @return array<int, string> */
    private function candidateModels(): array
    {
        $configured = (string) config('services.gemini.model', 'gemini-2.5-flash');
        $pool = [
            'gemini-2.5-flash',
            'gemini-2.0-flash',
            'gemini-2.0-flash-lite',
            'gemini-1.5-flash',
            $configured,
        ];
        return array_values(array_unique(array_filter($pool)));
    }

    /** @return array<int, array{prompt: string, options: array<int, string>, correct_index: int, skill: string}> */
    private function sampleQuestions(string $topic, string $subject = 'Information Technology', int $count = 5): array
    {
        $sets = [
            'ecosystems' => [
                ['What is an ecosystem?', ['A community of organisms interacting with each other and their environment', 'A single animal living alone', 'Only the nonliving parts of a place', 'A group of organisms of one species'], 0, 'Ecosystem structure'],
                ['Which is a producer in most ecosystems?', ['Mushroom', 'Green plant', 'Hawk', 'Earthworm'], 1, 'Food chains'],
                ['What role do decomposers play?', ['They make sunlight', 'They hunt every consumer', 'They break down dead matter and recycle nutrients', 'They stop energy transfer'], 2, 'Decomposition'],
                ['What is the main source of energy for most ecosystems?', ['The Sun', 'Soil minerals', 'Wind', 'The Moon'], 0, 'Energy flow'],
                ['If a predator population drops, what may happen first to its prey?', ['The prey population may increase', 'All plants disappear immediately', 'The prey becomes a producer', 'The ecosystem loses sunlight'], 0, 'Population relationships'],
            ],
            'photosynthesis' => [
                ['What do plants mainly take in from the air for photosynthesis?', ['Oxygen', 'Carbon dioxide', 'Nitrogen', 'Hydrogen'], 1, 'Inputs to photosynthesis'],
                ['Where does most photosynthesis happen in a plant cell?', ['Nucleus', 'Chloroplast', 'Cell wall', 'Vacuole'], 1, 'Chloroplasts'],
                ['What form of energy powers photosynthesis?', ['Sound', 'Light', 'Motion', 'Magnetism'], 1, 'Energy conversion'],
                ['Which sugar is produced during photosynthesis?', ['Glucose', 'Starch only', 'Protein', 'Cellulose only'], 0, 'Products of photosynthesis'],
                ['Which gas is released as a product of photosynthesis?', ['Carbon dioxide', 'Oxygen', 'Methane', 'Nitrogen'], 1, 'Products of photosynthesis'],
            ],
            'fractions' => [
                ['Which fraction is equivalent to 1/2?', ['2/3', '2/4', '3/5', '1/3'], 1, 'Equivalent fractions'],
                ['What is 1/4 + 2/4?', ['3/8', '3/4', '2/8', '1/2'], 1, 'Adding like denominators'],
                ['Which fraction is greatest?', ['1/5', '1/2', '1/4', '1/8'], 1, 'Comparing fractions'],
                ['What is 3/6 in simplest form?', ['1/2', '1/3', '2/3', '3/5'], 0, 'Simplifying fractions'],
                ['What is 2/3 of 12?', ['6', '8', '9', '10'], 1, 'Fraction of a quantity'],
            ],
            'secure data storage' => [
                ['What is the primary purpose of encryption at rest in secure data storage?', ['To protect stored data on disks or databases from unauthorized access if storage media is compromised', 'To increase file size for network routing', 'To bypass user authentication during queries', 'To disable automatic backups on servers'], 0, 'Encryption at Rest'],
                ['Which security principle verifies that stored data has not been altered by unauthorized users?', ['Data Integrity using cryptographic hashes, checksums, or signatures', 'Unprotected open directory sharing', 'Public read-write file permissions', 'Plaintext configuration storage'], 0, 'Data Integrity'],
                ['In secure data storage, what does the Principle of Least Privilege require?', ['Users and services receive only the minimum access permissions needed for their authorized tasks', 'Every account holds full administrator access', 'Encryption keys are exposed to client devices', 'Audit logging is disabled'], 0, 'Least Privilege'],
                ['Which strategy protects against data loss from ransomware or hardware failure?', ['Maintaining regular, isolated, encrypted backups with tested recovery procedures', 'Keeping a single unencrypted copy on a local server', 'Disabling firewall rules on the database host', 'Allowing anonymous uploads'], 0, 'Backup and Recovery'],
                ['How should encryption keys be stored in a secure storage system?', ['Managed inside a dedicated Key Management Service (KMS) or Hardware Security Module (HSM)', 'Hardcoded inside client-side scripts', 'Passed in plaintext URL query strings', 'Committed to public repository files'], 0, 'Key Management'],
            ],
        ];
        $targetCount = max(1, min(50, $count));
        $key = Str::lower(trim($topic));
        foreach ($sets as $name => $questions) {
            if (str_contains($key, $name)) {
                $mapped = array_map(fn ($q) => ['prompt' => $q[0], 'options' => $q[1], 'correct_index' => $q[2], 'skill' => $q[3]], $questions);
                $results = [];
                for ($i = 0; $i < $targetCount; $i++) {
                    $results[] = $mapped[$i % count($mapped)];
                }
                return $this->randomizeOptionsPreservingCorrectAnswer($results);
            }
        }

        $cleanTopic = trim($topic) ?: 'Core Concepts';
        $cleanSubject = trim($subject) ?: 'BSIT Course';
        $templates = [
            ["Which practice best supports reliable design when working on {$cleanTopic} in {$cleanSubject}?", ["Applying structured verification, validation, and modular design in {$cleanTopic}", "Skipping requirement analysis before coding", "Suppressing validation errors without logging", "Avoiding modular separation of concerns"], 0, "{$cleanTopic} Design"],
            ["What should be checked first before implementing a component for {$cleanTopic}?", ["Input requirements, edge cases, and expected outputs", "Visual styling before defining constraints", "Production deployment without tests", "Removing existing assertions"], 0, 'Requirement Analysis'],
            ["How should unexpected errors or invalid inputs in {$cleanTopic} be handled?", ["By validating boundaries and handling exceptions explicitly", "By ignoring error conditions silently", "By exposing raw stack traces to users", "By disabling automated checks"], 0, 'Error Handling'],
            ["Which criterion indicates an accurate implementation of {$cleanTopic} in {$cleanSubject}?", ["Passing functional and edge-case tests within expected constraints", "Increasing code length without tests", "Duplicating identical logic across modules", "Disabling input verification"], 0, 'Quality Verification'],
            ["Why are peer review and testing essential for {$cleanTopic}?", ["They detect defects early and verify behavior under real inputs", "They eliminate the need for specifications", "They replace documentation requirements", "They prevent code maintenance"], 0, 'Testing & Review'],
        ];

        $mappedTemplates = array_map(fn ($q) => ['prompt' => $q[0], 'options' => $q[1], 'correct_index' => $q[2], 'skill' => $q[3]], $templates);
        $results = [];
        for ($i = 0; $i < $targetCount; $i++) {
            $results[] = $mappedTemplates[$i % count($mappedTemplates)];
        }

        return $this->randomizeOptionsPreservingCorrectAnswer($results);
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Str;

class PdfQuestionSynthesizer
{
    /**
     * Synthesize clean, standalone exam questions directly from extracted PDF facts
     * without referencing the PDF, handout, document, or material, and without giveaway distractors.
     *
     * @param array<int, string> $sentences
     * @param array<string, int> $plan
     * @return array<int, array<string, mixed>>
     */
    public function synthesize(array $sentences, array $plan): array
    {
        $facts = $this->selectQualityFacts($sentences);
        if ($facts === []) {
            return [];
        }

        // Pre-parse subject/verb/predicate triples and candidate domain terms across all facts
        $parsedIndex = [];
        $allTerms = [];
        foreach ($facts as $idx => $fact) {
            $parsed = $this->parseFactTriple($fact);
            $parsedIndex[$idx] = $parsed;
            if ($parsed !== null) {
                $allTerms[] = $parsed['subject'];
            } else {
                $term = $this->extractConceptPhrase($fact);
                if ($term !== null) {
                    $allTerms[] = $term;
                }
            }
        }
        $uniqueTerms = array_values(array_unique(array_filter(
            $allTerms,
            fn (string $t) => strlen($t) >= 2 && strlen($t) <= 64 && ! $this->isMetaSubject($t)
        )));

        $factsCount = count($facts);
        $normalizedFacts = array_map(
            fn (string $f) => strtolower(rtrim(trim($f), '. ')),
            $facts
        );
        $cursor = 0;
        $questions = [];

        foreach ($plan as $qType => $qty) {
            for ($i = 0; $i < $qty; $i++) {
                $factIdx = $cursor % $factsCount;
                $fact = $facts[$factIdx];
                $parsed = $parsedIndex[$factIdx];
                $cursor++;

                $questions[] = match ($qType) {
                    'identification' => $this->buildIdentification($fact, $parsed, $facts, $uniqueTerms, $cursor),
                    'true_false' => $this->buildTrueFalse($fact, $parsed, $facts, $parsedIndex, $i),
                    'multiple_answer' => $this->buildMultipleAnswer($fact, $parsed, $facts, $parsedIndex, $cursor),
                    'essay' => $this->buildEssay($fact, $parsed, $cursor),
                    default => $this->buildMultipleChoice($fact, $parsed, $facts, $parsedIndex, $uniqueTerms, $normalizedFacts, $cursor),
                };
            }
        }

        return $questions;
    }

    /**
     * Remove accidental meta-references ("Based on the attached PDF...", "According to the material...")
     * from AI-generated or synthesized question text so students only see direct exam questions.
     */
    public function stripDocumentMetaReferences(string $text): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }

        $docNoun = '(?:pdf(?:\s+(?:material|materials|document|handout|file|notes|slides))?|document|material|materials|handout|module(?:\s+\d+)?|reading(?:\s+material)?|passage|text|slides?|lecture\s+notes?|file)';
        $docQual = '(?:attached|provided|uploaded|given|course|reference|accompanying|supplied)';

        // 1. Remove leading meta-phrases like "Based on the attached PDF material, " or "According to Module 09: "
        $clean = preg_replace(
            "/^(?:based\s+on|according\s+to|as\s+(?:stated|described|explained|outlined|presented|noted|mentioned|discussed|covered)\s+in|from|in|within|per|using\s+(?:concepts|information|details|facts)\s+from|referring\s+to|contrary\s+to)\s+(?:the\s+)?(?:{$docQual}\s+)?{$docNoun}\s*[,:;\-]?\s*/i",
            '',
            $clean
        ) ?? $clean;

        // 2. Remove leading declarative meta-intros like "The attached PDF states that ..."
        $clean = preg_replace(
            "/^the\s+(?:{$docQual}\s+)?{$docNoun}\s+(?:states|explains|describes|notes|mentions|indicates|shows|emphasizes|defines|specifies|highlights|outlines|suggests)\s+(?:that\s+)?/i",
            '',
            $clean
        ) ?? $clean;

        // 3. Remove parenthetical meta-tags like "(according to the attached PDF)" or "(from the material)"
        $clean = preg_replace(
            "/\s*\(\s*(?:according\s+to|based\s+on|from|in|per|as\s+(?:stated|noted|described|explained|outlined)\s+in)\s+(?:the\s+)?(?:{$docQual}\s+)?{$docNoun}\s*\)/i",
            '',
            $clean
        ) ?? $clean;

        // 4. Remove inline clauses like "stated in the attached PDF material" or "supported by the handout"
        $clean = preg_replace(
            "/\s*(?:that\s+(?:is|are)\s+)?(?:as\s+)?(?:directly\s+)?(?:stated|described|explained|presented|outlined|mentioned|found|supported|covered|discussed|highlighted)\s+(?:directly\s+)?(?:in|by|within)\s+(?:the\s+)?(?:{$docQual}\s+)?{$docNoun}\b/i",
            '',
            $clean
        ) ?? $clean;

        // 5. Remove trailing qualified phrases ("from the attached PDF", "in the PDF", "from the course material")
        //    without stripping legitimate domain nouns like "in a JSON document" or "raw material"
        $clean = preg_replace(
            "/\s+(?:from|in|within|of|by)\s+(?:the\s+)?(?:{$docQual}\s+{$docNoun}|pdf(?:\s+(?:material|materials|document|handout|file|notes|slides))?|handout|course\s+materials?|reading\s+materials?|lecture\s+notes?)\b/i",
            '',
            $clean
        ) ?? $clean;

        // Clean leftover double spaces or awkward leading/trailing punctuation
        $clean = preg_replace('/\s{2,}/', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+([?.!,;:])/', '$1', $clean) ?? $clean;
        $clean = ltrim($clean, " \t\n\r\0\x0B,:;-");

        if ($clean !== '' && preg_match('/^[a-z]/', $clean)) {
            $clean = ucfirst($clean);
        }

        return trim($clean);
    }

    /**
     * Strip redundant "True or False:" prefixes from true/false prompts since the UI renders True/False choices explicitly.
     */
    public function stripTrueFalsePrefix(string $text): string
    {
        $clean = preg_replace('/^(?:true\s*(?:or|\/)\s*false)\s*(?:\([^)]*\))?\s*[:;\-]?\s*/i', '', trim($text)) ?? trim($text);
        if ($clean !== '' && preg_match('/^[a-z]/', $clean)) {
            $clean = ucfirst($clean);
        }

        return trim($clean);
    }

    /**
     * Detect whether a skill label is generic PDF/comprehension boilerplate that should be replaced.
     */
    public function isGenericMetaSkill(string $skill): bool
    {
        $lower = strtolower(trim($skill));
        if ($lower === '') {
            return true;
        }

        return (bool) preg_match(
            '/^(?:reading\s+comprehension|pdf\s+(?:verification|comprehension|reading|material|content)|document\s+comprehension|material\s+review|concept\s+check|topic\s+understanding)(?:\s*#?\d+)?$/i',
            $lower
        );
    }

    /**
     * Detect whether generated text still carries explicit PDF/handout meta-phrasing even after scrubbing.
     */
    public function hasResidualDocumentMeta(string $text): bool
    {
        return (bool) preg_match(
            '/\b(?:attached\s+pdf|pdf\s+material|pdf\s+document|pdf\s+handout|contrary\s+to\s+the\s+(?:pdf|document|material)|according\s+to\s+the\s+(?:pdf|document|material|handout)|based\s+on\s+the\s+(?:attached|provided|uploaded)\s+(?:pdf|document|material|handout)|stated\s+in\s+the\s+(?:pdf|document|material|handout))\b/i',
            $text
        );
    }

    /**
     * Filter out cover banners, slide titles, headers, welcome lines, and TOC entries,
     * then prioritize rich definition and mechanism statements.
     *
     * @param array<int, string> $sentences
     * @return array<int, string>
     */
    private function selectQualityFacts(array $sentences): array
    {
        $ranked = [];
        $fallback = [];

        foreach ($sentences as $raw) {
            $s = $this->cleanSentenceChrome(trim($raw));
            if (strlen($s) < 20) {
                continue;
            }
            if ($this->isBannerOrMetaText($s)) {
                continue;
            }
            // Skip sentences that are already questions
            if (str_ends_with($s, '?')) {
                continue;
            }

            $score = $this->scoreFactRichness($s);
            if ($score >= 2) {
                $ranked[] = ['text' => $s, 'score' => $score];
            } else {
                $fallback[] = $s;
            }
        }

        // Preserve relative document order among equally scored items while floating richest facts first
        usort($ranked, fn (array $a, array $b) => $b['score'] <=> $a['score']);
        $ordered = array_map(fn (array $row) => $row['text'], $ranked);

        foreach ($fallback as $fb) {
            if (! in_array($fb, $ordered, true)) {
                $ordered[] = $fb;
            }
        }

        // Absolute fallback only if every extracted line was filtered as header-like
        if ($ordered === []) {
            foreach ($sentences as $raw) {
                $s = $this->cleanSentenceChrome(trim($raw));
                if (strlen($s) >= 20 && ! str_contains($s, '|')) {
                    $ordered[] = $s;
                }
            }
        }

        return array_values(array_unique($ordered));
    }

    private function cleanSentenceChrome(string $s): string
    {
        // Strip leading slide/bullet numbering like "1.2 ", "Slide 4: ", "• "
        $s = preg_replace('/^(?:slide\s+\d+\s*[:\-]\s*|\d+(?:\.\d+)*[\)\.]\s+|[\-\*•]\s+)/i', '', $s) ?? $s;
        $s = preg_replace('/\s{2,}/', ' ', $s) ?? $s;
        return trim($s);
    }

    private function isBannerOrMetaText(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return true;
        }

        // Reject pipe-separated header banners like "MODULE 09 | INFORMATION ASSURANCE"
        if (str_contains($trimmed, '|')) {
            return true;
        }

        // Reject slide cover/admin/greeting/syllabus/footer chrome
        if (preg_match('/^(?:welcome\s+to|module\s+\d+|chapter\s+\d+|lesson\s+\d+|unit\s+\d+|week\s+\d+|topic\s+\d+|part\s+\d+|table\s+of\s+contents|learning\s+(?:objectives?|outcomes?)|course\s+(?:outline|overview|syllabus|description)|at\s+the\s+end\s+of\s+this\s+(?:module|lesson|chapter|unit)|by\s+the\s+end\s+of\s+this\s+(?:module|lesson|chapter|unit)|in\s+this\s+(?:module|lesson|chapter|unit)|prepared\s+by|submitted\s+(?:by|to)|presented\s+by|instructor\s*:|professor\s*:|faculty\s*:|page\s+\d+|copyright|all\s+rights\s+reserved|thank\s+you|end\s+of\s+(?:module|lesson|slides)|references?\s*$|bibliography\s*$)/i', $trimmed)) {
            return true;
        }

        // Reject self-referential module/slide lines ("This module introduces...", "These slides cover...")
        if (preg_match('/\b(?:this\s+(?:module|lesson|handout|document|pdf|presentation|unit)|these\s+slides)\b/i', $trimmed)) {
            return true;
        }

        // Reject mostly-UPPERCASE heading banners ("MODULE 9 SECURE DATA STORAGE")
        $letters = preg_match_all('/[A-Za-z]/', $trimmed);
        $uppers = preg_match_all('/[A-Z]/', $trimmed);
        if ($letters >= 12 && ($uppers / $letters) > 0.62) {
            return true;
        }

        // Reject short title-case headings with no verb (e.g., "Core Principles of Secure Data Storage")
        $words = preg_split('/\s+/', $trimmed) ?: [];
        $wordCount = count($words);
        if ($wordCount < 5 && ! str_contains($trimmed, ':')) {
            return true;
        }

        if ($wordCount <= 10 && ! str_contains($trimmed, ':')) {
            $hasFiniteVerb = (bool) preg_match(
                '/\b(?:is|are|was|were|be|has|have|had|can|could|will|would|shall|should|may|might|must|do|does|did|protects?|encrypts?|decrypts?|verifies?|prevents?|eliminates?|removes?|enforces?|maintains?|requires?|improves?|reduces?|increases?|allows?|enables?|ensures?|organizes?|stores?|uses?|converts?|transmits?|validates?|restricts?|separates?|detects?|authenticates?|provides?|supports?|manages?|tracks?|controls?|defines?|means?|represents?|consists?|refers?)\b/i',
                $trimmed
            );
            if (! $hasFiniteVerb) {
                $connectors = ['of', 'and', 'in', 'to', 'for', 'with', 'on', 'at', 'by', 'from', 'the', 'a', 'an', 'or', 'as'];
                $contentWords = 0;
                $capitalized = 0;
                foreach ($words as $w) {
                    $alpha = preg_replace('/[^A-Za-z]/', '', $w) ?? '';
                    if ($alpha === '' || in_array(strtolower($alpha), $connectors, true)) {
                        continue;
                    }
                    $contentWords++;
                    if (ctype_upper($alpha[0])) {
                        $capitalized++;
                    }
                }
                if ($contentWords >= 2 && ($capitalized / $contentWords) >= 0.65) {
                    return true;
                }
            }
        }

        return false;
    }

    private function scoreFactRichness(string $sentence): int
    {
        $score = 0;
        if ($this->parseFactTriple($sentence) !== null) {
            $score += 4;
        }
        if (preg_match('/\b(?:is|are|refers?\s+to|means?|defines?|protects?|encrypts?|decrypts?|verifies?|prevents?|eliminates?|removes?|enforces?|maintains?|requires?|improves?|reduces?|allows?|enables?|ensures?|organizes?|stores?|uses?|converts?|transmits?|validates?|restricts?|separates?|detects?|authenticates?)\b/i', $sentence)) {
            $score += 2;
        }
        $len = strlen($sentence);
        if ($len >= 45 && $len <= 240) {
            $score += 2;
        } elseif ($len >= 28) {
            $score += 1;
        }

        return $score;
    }

    /**
     * Parse a declarative sentence into [subject, verb, predicate, is_definition].
     *
     * @return array{subject: string, verb: string, predicate: string, is_definition: bool}|null
     */
    private function parseFactTriple(string $sentence): ?array
    {
        $trimmed = trim($sentence);

        // Pattern 1: "Term: Explanation..."
        if (preg_match('/^([A-Za-z0-9][A-Za-z0-9\s()\/\-]{1,60}?):\s+(.{16,})$/', $trimmed, $m)) {
            $subj = trim($m[1], " \t\n\r\0\x0B\"'");
            $pred = trim($m[2]);
            if ($this->isValidSubjectPhrase($subj)) {
                return [
                    'subject' => $subj,
                    'verb' => 'is',
                    'predicate' => $pred,
                    'is_definition' => true,
                ];
            }
        }

        // Pattern 2: "<Subject> <lowercase definition verb> <predicate>"
        if (preg_match('/^([A-Za-z0-9][A-Za-z0-9\s()\/\-]{2,60}?)\s+(is\s+defined\s+as|refers\s+to|consists\s+of|stands\s+for|is|are|means|represents)\s+(.{14,})$/', $trimmed, $m)) {
            $subj = trim($m[1], " \t\n\r\0\x0B\"'");
            $verb = strtolower(trim($m[2]));
            $pred = trim($m[3]);
            if ($this->isValidSubjectPhrase($subj)) {
                return [
                    'subject' => $subj,
                    'verb' => $verb,
                    'predicate' => $pred,
                    'is_definition' => true,
                ];
            }
        }

        // Pattern 3: "<Subject> <lowercase action/mechanism verb> <predicate>"
        // Keep case-sensitive verb matching so capitalized nouns (e.g. "Role-Based Access Control") are never split at "Control".
        if (preg_match('/^([A-Za-z0-9][A-Za-z0-9\s()\/\-]{2,60}?)\s+(protects|protect|encrypts|encrypt|decrypts|decrypt|verifies|verify|prevents|prevent|eliminates|eliminate|removes|remove|enforces|enforce|maintains|maintain|requires|require|improves|improve|reduces|reduce|increases|increase|allows|allow|enables|enable|ensures|ensure|organizes|organize|stores|store|uses|use|restricts|restrict|detects|detect|validates|validate|authenticates|authenticate|provides|provide|supports|support|manages|manage|separates|separate|isolates|isolate|tracks|track|controls|control|monitors|monitor|secures|secure|converts|convert|transmits|transmit)\s+(.{12,})$/', $trimmed, $m)) {
            $subj = trim($m[1], " \t\n\r\0\x0B\"'");
            $verb = strtolower(trim($m[2]));
            $pred = trim($m[3]);
            if ($this->isValidSubjectPhrase($subj)) {
                return [
                    'subject' => $subj,
                    'verb' => $verb,
                    'predicate' => $pred,
                    'is_definition' => false,
                ];
            }
        }

        return null;
    }

    private function isMetaSubject(string $subject): bool
    {
        $trimmed = trim($subject);
        if ($trimmed === '' || str_contains($trimmed, '|')) {
            return true;
        }

        return (bool) preg_match(
            '/^(?:welcome\b|module\s+\d+|chapter\s+\d+|lesson\s+\d+|unit\s+\d+|week\s+\d+|topic\s+\d+|part\s+\d+|slide\s+\d+|page\s+\d+|table\s+of\s+contents|learning\s+(?:objectives?|outcomes?)|course\s+(?:outline|overview|syllabus)|this\s+(?:module|lesson|handout|document|pdf|unit)|the\s+(?:attached\s+|provided\s+)?(?:pdf|document|material|materials|handout|module|slides?)|references?|bibliography)$/i',
            $trimmed
        );
    }

    private function isValidSubjectPhrase(string $subject): bool
    {
        $words = preg_split('/\s+/', trim($subject)) ?: [];
        if (count($words) < 1 || count($words) > 7) {
            return false;
        }
        $lower = strtolower(trim($subject));
        $bannedLead = ['it', 'this', 'that', 'these', 'those', 'they', 'we', 'you', 'there', 'here', 'however', 'therefore', 'also', 'furthermore', 'in addition', 'for example', 'note'];
        if (in_array($lower, $bannedLead, true)) {
            return false;
        }
        return ! $this->isMetaSubject($subject);
    }

    private function isPluralVerb(string $verb): bool
    {
        $v = strtolower(trim($verb));
        if ($v === 'are') {
            return true;
        }
        if ($v === 'is' || str_starts_with($v, 'is ')) {
            return false;
        }

        return ! str_ends_with($v, 's');
    }

    /**
     * @param array{subject: string, verb: string, predicate: string, is_definition: bool}|null $parsed
     * @param array<int, string> $allFacts
     * @param array<int, array{subject: string, verb: string, predicate: string, is_definition: bool}|null> $parsedIndex
     * @param array<int, string> $uniqueTerms
     * @param array<int, string> $normalizedFacts
     * @return array<string, mixed>
     */
    private function buildMultipleChoice(
        string $fact,
        ?array $parsed,
        array $allFacts,
        array $parsedIndex,
        array $uniqueTerms,
        array $normalizedFacts,
        int $seed
    ): array {
        $distractors = [];

        // Variant A: Reverse Term Lookup MCQ ("Which concept removes transitive functional dependencies...?")
        if ($parsed !== null && ($seed % 2 === 0) && count($uniqueTerms) >= 4) {
            $predicateClean = rtrim($parsed['predicate'], '. ');
            $verbText = $parsed['verb'];
            $isPluralVerb = $this->isPluralVerb($verbText);
            if ($isPluralVerb) {
                $pluralStems = [
                    "Which of the following {$verbText} " . Str::limit($predicateClean, 165) . '?',
                    "Which concepts {$verbText} " . Str::limit($predicateClean, 165) . '?',
                ];
                $prompt = $pluralStems[$seed % count($pluralStems)];
            } elseif ($parsed['is_definition']) {
                $singularDefStems = [
                    "Which concept {$verbText} " . Str::limit($predicateClean, 165) . '?',
                    "Which term {$verbText} " . Str::limit($predicateClean, 165) . '?',
                ];
                $prompt = $singularDefStems[$seed % count($singularDefStems)];
            } else {
                $singularActStems = [
                    "Which mechanism {$verbText} " . Str::limit($predicateClean, 165) . '?',
                    "Which of the following {$verbText} " . Str::limit($predicateClean, 165) . '?',
                ];
                $prompt = $singularActStems[$seed % count($singularActStems)];
            }

            $correctText = $parsed['subject'];
            foreach ($uniqueTerms as $term) {
                if (count($distractors) >= 3) {
                    break;
                }
                if (strcasecmp($term, $correctText) !== 0 && ! in_array($term, $distractors, true)) {
                    $distractors[] = $term;
                }
            }

            if (count($distractors) === 3) {
                return [
                    'type' => 'multiple_choice',
                    'prompt' => $prompt,
                    'skill' => Str::limit($parsed['subject'], 80),
                    'points' => 1,
                    'options' => [$correctText, ...$distractors],
                    'correct_index' => 0,
                    'correct_indices' => [0],
                    'correct_answer' => $correctText,
                ];
            }
            $distractors = [];
        }

        // Variant B: Forward Definition / Role MCQ ("What is the primary purpose of AES-256?")
        if ($parsed !== null) {
            $subject = $parsed['subject'];
            $correctText = Str::limit(
                $parsed['is_definition']
                    ? ucfirst(rtrim($parsed['predicate'], '. ')) . '.'
                    : ucfirst($parsed['verb'] . ' ' . rtrim($parsed['predicate'], '. ')) . '.',
                165
            );

            $definitionStems = [
                "Which statement accurately defines {$subject}?",
                "What best describes {$subject}?",
                "Which option correctly characterizes {$subject}?",
            ];
            $actionStems = [
                "What is the primary purpose of {$subject}?",
                "Which statement accurately describes the role of {$subject}?",
                "Which outcome is achieved through {$subject}?",
                "Which option correctly characterizes {$subject}?",
            ];
            $stems = $parsed['is_definition'] ? $definitionStems : $actionStems;
            $prompt = $stems[$seed % count($stems)];
            $skill = Str::limit($subject, 80);

            // Pull contrasting predicates from OTHER facts inside the same source (prefer matching grammatical form first)
            $sameForm = [];
            $otherForm = [];
            foreach ($allFacts as $idx => $candidateFact) {
                if ($candidateFact === $fact) {
                    continue;
                }
                $altParsed = $parsedIndex[$idx] ?? null;
                if ($altParsed !== null && strcasecmp($altParsed['subject'], $subject) !== 0) {
                    $altText = Str::limit(
                        $altParsed['is_definition']
                            ? ucfirst(rtrim($altParsed['predicate'], '. ')) . '.'
                            : ucfirst($altParsed['verb'] . ' ' . rtrim($altParsed['predicate'], '. ')) . '.',
                        160
                    );
                    if (strcasecmp($altText, $correctText) !== 0) {
                        if ($altParsed['is_definition'] === $parsed['is_definition']) {
                            $sameForm[] = $altText;
                        } else {
                            $otherForm[] = $altText;
                        }
                    }
                }
            }
            foreach (array_merge($sameForm, $otherForm) as $altText) {
                if (count($distractors) >= 3) {
                    break;
                }
                if (! in_array($altText, $distractors, true)) {
                    $distractors[] = $altText;
                }
            }
        } else {
            // Variant C: Cloze completion MCQ or concept-focused statement MCQ (never mentioning PDF/material)
            $concept = $this->extractConceptPhrase($fact);
            if ($concept !== null && count($uniqueTerms) >= 4) {
                $masked = preg_replace('/' . preg_quote($concept, '/') . '/i', '_____', $fact, 1) ?? $fact;
                if ($masked !== $fact) {
                    $clozeDistractors = [];
                    foreach ($uniqueTerms as $term) {
                        if (count($clozeDistractors) >= 3) {
                            break;
                        }
                        if (strcasecmp($term, $concept) !== 0 && ! in_array($term, $clozeDistractors, true)) {
                            $clozeDistractors[] = $term;
                        }
                    }
                    if (count($clozeDistractors) === 3) {
                        return [
                            'type' => 'multiple_choice',
                            'prompt' => 'Which term best completes the statement: "' . Str::limit(rtrim($masked, '. '), 185) . '."?',
                            'skill' => Str::limit($concept, 80),
                            'points' => 1,
                            'options' => [$concept, ...$clozeDistractors],
                            'correct_index' => 0,
                            'correct_indices' => [0],
                            'correct_answer' => $concept,
                        ];
                    }
                }
            }

            $topicCue = $concept ?? 'Core Concept';
            $prompt = $concept !== null
                ? "Which statement about {$concept} is accurate?"
                : 'Which of the following technical statements is accurate?';
            $skill = Str::limit($topicCue, 80);
            $correctText = Str::limit(rtrim($fact, '. ') . '.', 165);
        }

        // Fill any remaining distractor slots with clean domain-level false statements (never meta or repetitive prefixes)
        $variantIdx = 0;
        while (count($distractors) < 3) {
            $sourceIdx = ($seed + $variantIdx) % count($allFacts);
            $sourceFact = $allFacts[$sourceIdx];
            $invertedRaw = rtrim($this->invertStatementNaturally($sourceFact, $parsedIndex[$sourceIdx] ?? null, $parsedIndex, $seed + $variantIdx), '. ');
            $inverted = Str::limit($invertedRaw . '.', 160);
            if (
                strcasecmp($inverted, $correctText) !== 0
                && ! in_array(strtolower($invertedRaw), $normalizedFacts, true)
                && ! in_array($inverted, $distractors, true)
            ) {
                $distractors[] = $inverted;
            }
            $variantIdx++;
            if ($variantIdx > 14) {
                $fallbacks = [
                    'Disables integrity checks and bypasses standard validation rules during processing.',
                    'Stores unverified records in plain text without access restrictions.',
                    'Eliminates recovery backups and skips error monitoring entirely.',
                ];
                $distractors[] = $fallbacks[count($distractors) % count($fallbacks)];
            }
        }

        return [
            'type' => 'multiple_choice',
            'prompt' => $prompt,
            'skill' => $skill,
            'points' => 1,
            'options' => [$correctText, ...array_slice($distractors, 0, 3)],
            'correct_index' => 0,
            'correct_indices' => [0],
            'correct_answer' => $correctText,
        ];
    }

    /**
     * @param array{subject: string, verb: string, predicate: string, is_definition: bool}|null $parsed
     * @param array<int, string> $allFacts
     * @param array<int, string> $uniqueTerms
     * @return array<string, mixed>
     */
    private function buildIdentification(
        string $fact,
        ?array $parsed,
        array $allFacts,
        array $uniqueTerms,
        int $seed
    ): array {
        if ($parsed !== null) {
            $answer = trim($parsed['subject'], " \t\n\r\0\x0B.:;");
            $predicateClean = rtrim($parsed['predicate'], '. ');
            $verb = $parsed['verb'];
            $isPluralVerb = $this->isPluralVerb($verb);

            if ($isPluralVerb && $parsed['is_definition']) {
                $stems = [
                    "Identify the concepts described as: {$predicateClean}.",
                    "What terms {$verb} {$predicateClean}?",
                ];
            } elseif ($isPluralVerb) {
                $stems = [
                    "Identify the components or practices that {$verb} {$predicateClean}.",
                    "What mechanisms {$verb} {$predicateClean}?",
                ];
            } elseif ($parsed['is_definition']) {
                $stems = [
                    "Identify the term defined as: {$predicateClean}.",
                    "What concept {$verb} {$predicateClean}?",
                ];
            } else {
                $stems = [
                    "Identify the mechanism or principle that {$verb} {$predicateClean}.",
                    "What term names the practice that {$verb} {$predicateClean}?",
                ];
            }

            $prompt = $stems[$seed % count($stems)];
            $skill = Str::limit($answer, 80);
        } else {
            $answer = $this->extractConceptPhrase($fact) ?? ($uniqueTerms[$seed % max(1, count($uniqueTerms))] ?? 'Key Term');
            $masked = preg_replace('/' . preg_quote($answer, '/') . '/i', '_____', $fact, 1) ?? $fact;
            $prompt = $masked !== $fact
                ? 'Fill in the blank with the correct term: "' . rtrim($masked, '. ') . '."'
                : 'Identify the primary concept described here: "' . Str::limit(rtrim($fact, '. '), 170) . '."';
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
     * @param array{subject: string, verb: string, predicate: string, is_definition: bool}|null $parsed
     * @param array<int, string> $allFacts
     * @param array<int, array{subject: string, verb: string, predicate: string, is_definition: bool}|null> $parsedIndex
     * @return array<string, mixed>
     */
    private function buildTrueFalse(
        string $fact,
        ?array $parsed,
        array $allFacts,
        array $parsedIndex,
        int $itemIndex
    ): array {
        $makeFalse = ($itemIndex % 2) === 1;
        $statement = $makeFalse
            ? $this->invertStatementNaturally($fact, $parsed, $parsedIndex, $itemIndex)
            : $fact;
        $correctIndex = $makeFalse ? 1 : 0;
        $skill = $parsed['subject'] ?? ($this->extractConceptPhrase($fact) ?? 'Core Concept');

        return [
            'type' => 'true_false',
            'prompt' => rtrim($statement, '. ') . '.',
            'skill' => Str::limit($skill, 80),
            'points' => 1,
            'options' => ['True', 'False'],
            'correct_index' => $correctIndex,
            'correct_indices' => [$correctIndex],
            'correct_answer' => $correctIndex === 1 ? 'False' : 'True',
        ];
    }

    /**
     * @param array{subject: string, verb: string, predicate: string, is_definition: bool}|null $parsed
     * @param array<int, string> $allFacts
     * @param array<int, array{subject: string, verb: string, predicate: string, is_definition: bool}|null> $parsedIndex
     * @return array<string, mixed>
     */
    private function buildMultipleAnswer(
        string $fact,
        ?array $parsed,
        array $allFacts,
        array $parsedIndex,
        int $seed
    ): array {
        $secondIdx = ($seed + 1) % count($allFacts);
        $thirdIdx = ($seed + 2) % count($allFacts);

        $trueOne = Str::limit(rtrim($fact, '. ') . '.', 155);
        $trueTwo = Str::limit(rtrim($allFacts[$secondIdx], '. ') . '.', 155);
        if (strcasecmp($trueOne, $trueTwo) === 0) {
            $trueTwo = 'Maintaining data accuracy and consistent verification prevents operational errors.';
        }

        $falseOne = Str::limit(
            rtrim($this->invertStatementNaturally($fact, $parsed, $parsedIndex, $seed), '. ') . '.',
            155
        );
        $falseTwo = Str::limit(
            rtrim($this->invertStatementNaturally($allFacts[$thirdIdx], $parsedIndex[$thirdIdx] ?? null, $parsedIndex, $seed + 1), '. ') . '.',
            155
        );
        if (strcasecmp($falseOne, $falseTwo) === 0) {
            $falseTwo = 'Leaving critical resources unprotected and unmonitored is recommended practice.';
        }

        $skill = $parsed['subject'] ?? ($this->extractConceptPhrase($fact) ?? 'Core Concepts');
        $maStems = $parsed !== null
            ? [
                "Select all accurate statements about {$parsed['subject']} and associated principles.",
                "Which of the following statements regarding {$parsed['subject']} and core practices are accurate?",
            ]
            : [
                'Select all statements that are technically accurate.',
                'Which of the following statements are correct?',
            ];
        $prompt = $maStems[$seed % count($maStems)];

        return [
            'type' => 'multiple_answer',
            'prompt' => $prompt,
            'skill' => Str::limit($skill, 80),
            'points' => 1,
            'options' => [$trueOne, $trueTwo, $falseOne, $falseTwo],
            'correct_index' => 0,
            'correct_indices' => [0, 1],
            'correct_answer' => $trueOne,
        ];
    }

    /**
     * @param array{subject: string, verb: string, predicate: string, is_definition: bool}|null $parsed
     * @return array<string, mixed>
     */
    private function buildEssay(string $fact, ?array $parsed, int $seed): array
    {
        $focus = $parsed['subject'] ?? ($this->extractConceptPhrase($fact) ?? null);
        if ($focus !== null) {
            $stems = [
                "Explain {$focus} and describe its practical importance.",
                "Discuss how {$focus} works and what problem it solves.",
                "Describe the role of {$focus} and provide a brief example of its use.",
            ];
            $prompt = $stems[$seed % count($stems)];
            $skill = $focus;
        } else {
            $prompt = 'Explain the technical principle behind the following statement and why it matters: "' . Str::limit(rtrim($fact, '. '), 150) . '."';
            $skill = 'Concept Explanation';
        }

        return [
            'type' => 'essay',
            'prompt' => $prompt,
            'skill' => Str::limit($skill, 80),
            'points' => 5,
            'options' => [$fact, 'Essay'],
            'correct_index' => 0,
            'correct_indices' => [0],
            'correct_answer' => $fact,
        ];
    }

    /**
     * Extract a meaningful domain term or capitalized noun phrase from a sentence.
     */
    private function extractConceptPhrase(string $sentence): ?string
    {
        $stopWords = [
            'the', 'this', 'that', 'these', 'those', 'when', 'where', 'which', 'what', 'while',
            'with', 'without', 'using', 'based', 'according', 'however', 'therefore', 'also',
            'module', 'chapter', 'lesson', 'unit', 'page', 'section', 'figure', 'table', 'pdf',
            'document', 'material', 'handout', 'welcome', 'introduction', 'overview', 'summary',
        ];

        // Prefer multi-word capitalized terms or acronyms (e.g. "Third Normal Form", "AES-256", "RBAC")
        if (preg_match_all('/\b([A-Z]{2,}(?:-[A-Z0-9]+)*|[A-Z][a-zA-Z0-9-]+(?:\s+[A-Z][a-zA-Z0-9-]+){1,2})\b/', $sentence, $matches)) {
            foreach ($matches[1] as $cand) {
                $clean = trim($cand);
                if (! in_array(strtolower($clean), $stopWords, true) && strlen($clean) >= 3) {
                    return $clean;
                }
            }
        }

        // Fallback to first substantive technical word (6+ letters)
        $words = preg_split('/\s+/', preg_replace('/[^A-Za-z0-9\s-]/', '', $sentence) ?? '') ?: [];
        foreach ($words as $w) {
            if (strlen($w) >= 6 && ! in_array(strtolower($w), $stopWords, true)) {
                return $w;
            }
        }

        return null;
    }

    /**
     * Produce a natural, plausible false statement using cross-concept subject swapping
     * or clean verb polarity inversion (never meta phrasing like "Contrary to the PDF").
     *
     * @param array{subject: string, verb: string, predicate: string, is_definition: bool}|null $parsed
     * @param array<int, array{subject: string, verb: string, predicate: string, is_definition: bool}|null> $parsedIndex
     */
    private function invertStatementNaturally(
        string $fact,
        ?array $parsed,
        array $parsedIndex,
        int $seed
    ): string {
        // Strategy 1: Cross-concept subject swap (prefer same singular/plural number for natural grammar)
        if ($parsed !== null) {
            $targetPlural = $this->isPluralVerb($parsed['verb']);
            $sameNumberSubjects = [];
            $otherSubjects = [];
            foreach ($parsedIndex as $alt) {
                if ($alt !== null && strcasecmp($alt['subject'], $parsed['subject']) !== 0) {
                    if ($this->isPluralVerb($alt['verb']) === $targetPlural) {
                        $sameNumberSubjects[] = $alt['subject'];
                    } else {
                        $otherSubjects[] = $alt['subject'];
                    }
                }
            }
            $pool = array_values(array_unique($sameNumberSubjects !== [] ? $sameNumberSubjects : $otherSubjects));
            if ($pool !== []) {
                $swapped = $pool[$seed % count($pool)];
                $verbPart = $parsed['is_definition'] && $parsed['verb'] === 'is'
                    ? 'is'
                    : $parsed['verb'];
                return "{$swapped} {$verbPart} " . rtrim($parsed['predicate'], '. ');
            }
        }

        // Strategy 2: Natural semantic verb / polarity inversion
        $replacements = [
            '/\bis not\b/i' => 'is always',
            '/\bare not\b/i' => 'are always',
            '/\bshould not\b/i' => 'must always',
            '/\bmust not\b/i' => 'must always',
            '/\bcannot\b/i' => 'always can',
            '/\bnever\b/i' => 'always',
            '/\balways\b/i' => 'never',
            '/\bprotects\b/i' => 'exposes',
            '/\bprotect\b/i' => 'expose',
            '/\bencrypts\b/i' => 'fails to encrypt',
            '/\bencrypt\b/i' => 'fail to encrypt',
            '/\bverifies\b/i' => 'ignores',
            '/\bverify\b/i' => 'ignore',
            '/\bprevents\b/i' => 'introduces',
            '/\bprevent\b/i' => 'introduce',
            '/\beliminates\b/i' => 'introduces',
            '/\beliminate\b/i' => 'introduce',
            '/\bremoves\b/i' => 'retains',
            '/\bremove\b/i' => 'retain',
            '/\benforces\b/i' => 'bypasses',
            '/\benforce\b/i' => 'bypass',
            '/\bmaintains\b/i' => 'disrupts',
            '/\bmaintain\b/i' => 'disrupt',
            '/\brequires\b/i' => 'prohibits',
            '/\brequire\b/i' => 'prohibit',
            '/\bimproves\b/i' => 'degrades',
            '/\bimprove\b/i' => 'degrade',
            '/\breduces\b/i' => 'increases',
            '/\breduce\b/i' => 'increase',
            '/\bincreases\b/i' => 'reduces',
            '/\bincrease\b/i' => 'reduce',
            '/\ballows\b/i' => 'blocks',
            '/\ballow\b/i' => 'block',
            '/\benables\b/i' => 'disables',
            '/\benable\b/i' => 'disable',
            '/\bensures\b/i' => 'prevents',
            '/\bensure\b/i' => 'prevent',
            '/\brestricts\b/i' => 'removes restrictions on',
            '/\brestrict\b/i' => 'remove restrictions on',
            '/\bisolates\b/i' => 'exposes',
            '/\bisolate\b/i' => 'expose',
            '/\btracks\b/i' => 'ignores',
            '/\btrack\b/i' => 'ignore',
            '/\bmonitors\b/i' => 'ignores',
            '/\bmonitor\b/i' => 'ignore',
            '/\bsecures\b/i' => 'exposes',
            '/\bsecure\b/i' => 'expose',
            '/\bdetects\b/i' => 'overlooks',
            '/\bdetect\b/i' => 'overlook',
            '/\bvalidates\b/i' => 'skips validating',
            '/\bvalidate\b/i' => 'skip validating',
            '/\bcontrols\b/i' => 'bypasses',
            '/\bcontrol\b/i' => 'bypass',
            '/\borganizes\b/i' => 'fragments',
            '/\bseparates\b/i' => 'merges',
            '/\bprovides\b/i' => 'removes',
            '/\buses\b/i' => 'avoids using',
            '/\bmust\b/i' => 'should never',
            '/\bcan\b/i' => 'cannot',
            '/\bis\b/i' => 'is not',
            '/\bare\b/i' => 'are not',
        ];

        foreach ($replacements as $regex => $replacement) {
            if (preg_match($regex, $fact)) {
                $inverted = preg_replace($regex, $replacement, $fact, 1);
                if (is_string($inverted) && $inverted !== $fact) {
                    return $inverted;
                }
            }
        }

        // Strategy 3: Clean subject-anchored fallback without meta-text
        $subject = $parsed['subject'] ?? ($this->extractConceptPhrase($fact) ?? 'This practice');
        return "{$subject} deliberately disables validation checks and bypasses standard safeguards";
    }
}

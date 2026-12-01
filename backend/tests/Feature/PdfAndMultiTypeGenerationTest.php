<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PdfQuestionSynthesizer;
use App\Services\PdfTextExtractor;
use App\Services\VerifiedReferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PdfAndMultiTypeGenerationTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.gemini.key', null);
        Config::set('services.gemini.api_key', null);

        $this->teacher = User::factory()->create([
            'role' => 'teacher',
            'department' => 'CIT',
            'grade' => '2nd Year',
            'status' => 'active',
        ]);
    }

    /**
     * Build a minimal valid PDF containing a FlateDecode compressed text stream
     * and an embedded clickable URI annotation.
     */
    private function buildCompressedTestPdf(): string
    {
        $contentStream = implode("\n", [
            'BT',
            '/F1 12 Tf',
            '72 720 Td',
            '(Database normalization organizes relational tables to reduce data redundancy and prevent update anomalies.) Tj',
            'T*',
            '(First Normal Form enforces atomic column values with no repeating attribute groups inside each table row.) Tj',
            'T*',
            '(Second Normal Form eliminates partial dependencies where non-key columns depend on only part of a composite primary key.) Tj',
            'T*',
            '(Third Normal Form removes transitive functional dependencies between non-key attributes and candidate keys.) Tj',
            'T*',
            '(Foreign keys maintain referential integrity constraints across related parent and child tables.) Tj',
            'T*',
            '(Indexing columns frequently filtered in WHERE clauses significantly improves SELECT query lookup performance.) Tj',
            'ET',
        ]);

        $compressed = gzcompress($contentStream);

        $objects = [
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Annots [5 0 R] >>\nendobj\n",
            "4 0 obj\n<< /Length " . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n{$compressed}\nendstream\nendobj\n",
            "5 0 obj\n<< /Type /Annot /Subtype /Link /A << /S /URI /URI (https://en.wikipedia.org/wiki/Database_normalization) >> >>\nendobj\n",
        ];

        $pdf = "%PDF-1.4\n" . implode('', $objects) . "%%EOF";
        return $pdf;
    }

    public function test_compressed_pdf_generates_exact_requested_question_type_counts_strictly_from_pdf_content(): void
    {
        $binaryPdf = $this->buildCompressedTestPdf();

        $res = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes/generate', [
            'preview_only' => true,
            'title' => 'Unrelated Quantum Computing Exam',
            'subject' => 'IT 201 • Database Management',
            'topic' => 'Unrelated Blockchain History',
            'pdf_name' => 'Wrong_Filename_Do_Not_Use.pdf',
            'pdf_base64' => base64_encode($binaryPdf),
            'type_counts' => [
                'multiple_choice' => 2,
                'identification' => 2,
                'true_false' => 1,
            ],
            'difficulty' => 'medium',
        ]);

        $res->assertStatus(200);
        $questions = $res->json('questions');
        $this->assertCount(5, $questions);

        $countsByType = [];
        foreach ($questions as $q) {
            $type = $q['type'] ?? '';
            $countsByType[$type] = ($countsByType[$type] ?? 0) + 1;
            $promptLower = strtolower((string) ($q['prompt'] ?? ''));

            // Must NOT derive prompts from filename or unrelated title
            $this->assertStringNotContainsString('wrong_filename', $promptLower);
            $this->assertStringNotContainsString('quantum computing', $promptLower);
            $this->assertStringNotContainsString('blockchain', $promptLower);
            $this->assertStringNotContainsString('—', (string) ($q['prompt'] ?? ''));
        }

        $this->assertSame(2, $countsByType['multiple_choice'] ?? 0);
        $this->assertSame(2, $countsByType['identification'] ?? 0);
        $this->assertSame(1, $countsByType['true_false'] ?? 0);

        // Verify identification items include non-empty expected answers extracted from PDF facts
        $idQuestions = array_values(array_filter($questions, fn ($q) => ($q['type'] ?? '') === 'identification'));
        foreach ($idQuestions as $iq) {
            $this->assertNotEmpty(trim((string) ($iq['correct_answer'] ?? '')));
        }
    }

    public function test_unreadable_pdf_without_gemini_returns_422_and_never_falls_back_to_filename(): void
    {
        $res = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes/generate', [
            'preview_only' => true,
            'title' => 'Filename Trap',
            'subject' => 'IT 301 • Networking',
            'topic' => 'Cloud Virtualization',
            'pdf_name' => 'Secret_Filename_Fallback_Test.pdf',
            'pdf_base64' => base64_encode("%PDF-1.4\n% unreadable binary scan only\n%%EOF"),
            'type_counts' => [
                'multiple_choice' => 3,
            ],
        ]);

        $res->assertStatus(422);
        $message = strtolower((string) $res->json('message'));
        $this->assertStringContainsString('pdf', $message);
    }

    public function test_reference_service_validates_urls_drops_broken_links_and_builds_matched_pdf_sections(): void
    {
        /** @var VerifiedReferenceService $refsService */
        $refsService = app(VerifiedReferenceService::class);
        /** @var PdfTextExtractor $extractor */
        $extractor = app(PdfTextExtractor::class);

        $this->assertNull($refsService->sanitizeExternalUrl('javascript:alert(1)'));
        $this->assertNull($refsService->sanitizeExternalUrl('#broken-fragment'));
        $this->assertNull($refsService->sanitizeExternalUrl('http://localhost/internal-admin'));
        $this->assertNull($refsService->sanitizeExternalUrl('https://lrmds.deped.gov.ph/search?filter=invalid query with spaces'));
        $this->assertSame(
            'https://en.wikipedia.org/wiki/Database_normalization',
            $refsService->sanitizeExternalUrl('https://en.wikipedia.org/wiki/Database_normalization')
        );

        Http::fake([
            'en.wikipedia.org/*' => Http::response(['query' => ['search' => [['title' => 'Database normalization']]]], 200),
            '*' => Http::response('OK', 200),
        ]);

        $extracted = $extractor->extract($this->buildCompressedTestPdf());
        $pdfRefs = $refsService->buildPdfReferences(
            'Normalization_Module.pdf',
            [
                [
                    'number' => 1,
                    'skill' => 'Third Normal Form',
                    'prompt' => 'What does Third Normal Form remove?',
                    'concept' => 'transitive functional dependencies non-key attributes',
                ],
            ],
            $extracted,
            $extracted['full_text']
        );

        $this->assertNotEmpty($pdfRefs);
        $firstSection = $pdfRefs[0];
        $this->assertTrue((bool) ($firstSection['is_pdf_section'] ?? false));
        $this->assertSame('#pdf-page-1', $firstSection['url']);
        $this->assertGreaterThanOrEqual(1, (int) ($firstSection['page'] ?? 0));
        $this->assertStringContainsString('Third Normal Form', (string) ($firstSection['excerpt'] ?? ''));

        // Also ensure topic reference resolver filters invalid AI candidate URLs cleanly
        $topicRefs = $refsService->resolveTopicReferences(
            'Database Normalization',
            ['Third Normal Form'],
            [
                ['title' => 'Bad Link', 'url' => 'http://127.0.0.1/secret', 'description' => 'Should be rejected'],
                ['title' => 'Broken', 'url' => '#bad-part', 'description' => 'Should be rejected'],
            ]
        );

        foreach ($topicRefs as $ref) {
            $url = (string) ($ref['url'] ?? '');
            $this->assertStringStartsWith('https://', $url);
            $this->assertStringNotContainsString('127.0.0.1', $url);
            $this->assertStringNotContainsString('lrmds.deped.gov.ph', $url);
        }
    }

    public function test_word_tm_td_word_joins_multi_font_cmaps_form_xobjects_and_large_binary_blobs_extract_cleanly(): void
    {
        // Simulate a real-world exported module PDF (Word / Canva / Chrome Print):
        // 1) Large 250KB embedded binary asset object before content (tests PCRE backtrack immunity)
        // 2) Multi-font subset ToUnicode CMaps sharing identical <0001><0002><0003> CID codes for different glyphs
        // 3) Horizontal word-by-word Td/Tm positioning on the same line
        // 4) Nested /Subtype /Form XObject content invoked via /Fm1 Do

        $cmap1 = implode("\n", [
            '/CIDInit /ProcSet findresource begin',
            'beginbfchar',
            '<0001> <0041>', // A
            '<0002> <0045>', // E
            '<0003> <0053>', // S
            'endbfchar',
            'end',
        ]);

        $cmap2 = implode("\n", [
            '/CIDInit /ProcSet findresource begin',
            'beginbfchar',
            '<0001> <006B>', // k
            '<0002> <0065>', // e
            '<0003> <0079>', // y
            'endbfchar',
            'end',
        ]);

        $pageContent = implode("\n", [
            'BT',
            '/F1 14 Tf',
            '1 0 0 1 72 720 Tm',
            '<000100020003> Tj', // -> "AES"
            '1 0 0 1 110 720 Tm',
            '(encryption protects stored database records with strong secret) Tj',
            '/F2 12 Tf',
            '280 0 Td',
            '<000100020003> Tj', // -> "key" (same CIDs as F1 but different glyph mapping)
            '1 0 0 1 72 690 Tm',
            '(rotation policies.) Tj',
            'ET',
            '/Fm1 Do',
        ]);

        $formContent = implode("\n", [
            'BT',
            '/F1 12 Tf',
            '72 640 Td',
            '(Hashing verifies integrity checksums across backup archives.) Tj',
            'ET',
        ]);

        $fakeImageBlob = str_repeat("\xFF\x00\xAB\xCD", 65000); // 260 KB

        $objects = [
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> /XObject << /Fm1 10 0 R >> >> /Contents 9 0 R >>\nendobj\n",
            "4 0 obj\n<< /Type /XObject /Subtype /Image /Width 100 /Height 100 /Length " . strlen($fakeImageBlob) . " >>\nstream\n{$fakeImageBlob}\nendstream\nendobj\n",
            "5 0 obj\n<< /Type /Font /Subtype /Type0 /ToUnicode 7 0 R >>\nendobj\n",
            "6 0 obj\n<< /Type /Font /Subtype /Type0 /ToUnicode 8 0 R >>\nendobj\n",
            '7 0 obj' . "\n<< /Length " . strlen(gzcompress($cmap1)) . " /Filter /FlateDecode >>\nstream\n" . gzcompress($cmap1) . "\nendstream\nendobj\n",
            '8 0 obj' . "\n<< /Length " . strlen(gzcompress($cmap2)) . " /Filter /FlateDecode >>\nstream\n" . gzcompress($cmap2) . "\nendstream\nendobj\n",
            '9 0 obj' . "\n<< /Length " . strlen(gzcompress($pageContent)) . " /Filter /FlateDecode >>\nstream\n" . gzcompress($pageContent) . "\nendstream\nendobj\n",
            '10 0 obj' . "\n<< /Type /XObject /Subtype /Form /Length " . strlen(gzcompress($formContent)) . " /Filter /FlateDecode >>\nstream\n" . gzcompress($formContent) . "\nendstream\nendobj\n",
        ];

        $binaryPdf = "%PDF-1.5\n" . implode('', $objects) . "%%EOF";

        $res = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes/generate', [
            'preview_only' => true,
            'title' => 'Wrong Module Title',
            'subject' => 'IT 305 • Information Assurance',
            'topic' => 'Wrong Topic',
            'pdf_name' => 'Module 9 Secure Data Storage.pdf',
            'pdf_base64' => base64_encode($binaryPdf),
            'type_counts' => [
                'multiple_choice' => 1,
                'identification' => 1,
                'true_false' => 1,
            ],
        ])->assertStatus(200);

        $questions = $res->json('questions');
        $this->assertCount(3, $questions);
        $combined = strtolower(json_encode($questions));
        $this->assertStringContainsString('aes', $combined);
        $this->assertStringContainsString('key', $combined);
        $this->assertStringNotContainsString('wrong module title', $combined);
    }

    public function test_regenerating_existing_quiz_with_quiz_id_hydrates_stored_pdf_bytes_even_when_pdf_text_is_sent(): void
    {
        $binaryPdf = $this->buildCompressedTestPdf();

        $created = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes', [
            'title' => 'Saved PDF Quiz',
            'subject' => 'IT 201 • Database Management',
            'topic' => 'Normalization',
            'due_at' => now()->addDays(2)->toIso8601String(),
            'pdf_name' => 'Normalization.pdf',
            'pdf_base64' => base64_encode($binaryPdf),
            'questions' => [
                ['type' => 'true_false', 'prompt' => 'First Normal Form enforces atomic values.', 'options' => ['True', 'False'], 'correct_index' => 0],
            ],
        ])->assertStatus(201);

        $quizId = $created->json('quiz.id');

        // Simulates QuizEditorModal passing pdf_text & pdf_name without pdf_base64
        $regen = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes/generate', [
            'preview_only' => true,
            'quiz_id' => $quizId,
            'subject' => 'IT 201 • Database Management',
            'topic' => 'Unrelated Override Topic',
            'pdf_name' => 'Normalization.pdf',
            'pdf_text' => 'Third Normal Form removes transitive functional dependencies.',
            'type_counts' => ['identification' => 1, 'multiple_choice' => 1],
        ])->assertStatus(200);

        $this->assertSame('Normalization.pdf', $regen->json('reference_pdf_name'));
        $this->assertCount(2, $regen->json('questions'));
        $combined = strtolower(json_encode($regen->json('questions')));
        $this->assertStringNotContainsString('unrelated override', $combined);
    }

    public function test_pdf_slide_deck_generates_standalone_questions_without_pdf_meta_text_banners_or_slop(): void
    {
        $contentStream = implode("\n", [
            'BT',
            '/F1 16 Tf',
            '72 740 Td',
            '(MODULE 09 | INFORMATION ASSURANCE AND SECURITY) Tj',
            'T*',
            '(Welcome to Module 09 on Secure Data Storage.) Tj',
            'T*',
            '(Core Principles of Secure Data Storage) Tj',
            'T*',
            '(Learning Objectives) Tj',
            'T*',
            '(At the end of this module, students should be able to explain data storage controls.) Tj',
            'T*',
            '(AES-256 encrypts sensitive database files at rest using a 256-bit symmetric key.) Tj',
            'T*',
            '(SHA-256 verifies file integrity by producing a fixed 256-bit cryptographic digest.) Tj',
            'T*',
            '(Role-Based Access Control restricts storage permissions according to assigned user roles.) Tj',
            'T*',
            '(Key Management Services isolate cryptographic keys from application servers and automate key rotation.) Tj',
            'T*',
            '(Offsite encrypted backups protect organizational records against ransomware and hardware failure.) Tj',
            'T*',
            '(Audit logging tracks every read and write operation performed on protected storage volumes.) Tj',
            'ET',
        ]);

        $compressed = gzcompress($contentStream);
        $objects = [
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /Contents 4 0 R >>\nendobj\n",
            "4 0 obj\n<< /Length " . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n{$compressed}\nendstream\nendobj\n",
        ];
        $slidePdf = "%PDF-1.4\n" . implode('', $objects) . "%%EOF";

        $res = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes/generate', [
            'preview_only' => true,
            'title' => 'Secure Data Storage Quiz',
            'subject' => 'IT 305 • Information Assurance',
            'topic' => 'Secure Data Storage',
            'pdf_name' => 'Module 9 Secure Data Storage.pdf',
            'pdf_base64' => base64_encode($slidePdf),
            'type_counts' => [
                'multiple_choice' => 3,
                'identification' => 2,
                'true_false' => 2,
                'multiple_answer' => 1,
                'essay' => 1,
            ],
            'difficulty' => 'medium',
        ])->assertStatus(200);

        $questions = $res->json('questions');
        $this->assertCount(9, $questions);

        $forbiddenSnippets = [
            'pdf',
            'attached',
            'material',
            'document',
            'handout',
            'based on',
            'according to the',
            'contrary to',
            'reading comprehension',
            'module 09',
            'welcome to',
            'learning objectives',
            'core principles of secure data storage',
        ];

        $mcqPrompts = [];
        foreach ($questions as $q) {
            $prompt = (string) ($q['prompt'] ?? '');
            $skill = (string) ($q['skill'] ?? '');
            $answer = (string) ($q['correct_answer'] ?? '');
            $options = is_array($q['options'] ?? null) ? $q['options'] : [];

            $fieldsToAudit = array_merge([$prompt, $skill, $answer], $options);
            foreach ($fieldsToAudit as $fieldText) {
                $str = (string) $fieldText;
                $lower = strtolower($str);
                $this->assertStringNotContainsString('—', $str, "Unexpected em-dash in: {$str}");
                foreach ($forbiddenSnippets as $bad) {
                    $this->assertStringNotContainsString($bad, $lower, "Found forbidden meta/banner text '{$bad}' in: {$str}");
                }
            }

            if (($q['type'] ?? '') === 'true_false') {
                $this->assertDoesNotMatchRegularExpression('/^true\s*(or|\/)\s*false/i', $prompt);
            }

            if (($q['type'] ?? '') === 'multiple_choice') {
                $mcqPrompts[] = $prompt;
                // Ensure options do not share a repetitive 20-char boilerplate prefix
                $prefixes = array_map(fn ($o) => strtolower(substr(trim((string) $o), 0, 20)), $options);
                $this->assertSame(count($options), count(array_unique($prefixes)), 'MCQ options share repetitive boilerplate prefixes: ' . implode(' | ', $options));
            }
        }

        // All 3 MCQ prompts should be distinct rather than repeating the same template
        $this->assertCount(3, array_unique($mcqPrompts));
    }

    public function test_gemini_meta_phrases_are_scrubbed_and_domain_nouns_are_preserved(): void
    {
        /** @var PdfQuestionSynthesizer $synth */
        $synth = app(PdfQuestionSynthesizer::class);

        $this->assertSame(
            'What is AES-256?',
            $synth->stripDocumentMetaReferences('Based on the attached PDF material, what is AES-256?')
        );
        $this->assertSame(
            'Hashing verifies file integrity.',
            $synth->stripTrueFalsePrefix($synth->stripDocumentMetaReferences('True or False (according to the attached PDF): Hashing verifies file integrity.'))
        );
        $this->assertSame(
            'MongoDB stores records inside a JSON document.',
            $synth->stripDocumentMetaReferences('MongoDB stores records inside a JSON document.')
        );

        // Also test full Gemini response scrubbing via Http::fake
        Config::set('services.gemini.key', 'test-fake-gemini-key');
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'questions' => [
                                    [
                                        'type' => 'multiple_choice',
                                        'prompt' => 'Based on the attached PDF material, what does AES-256 protect?',
                                        'skill' => 'Reading Comprehension #1',
                                        'options' => [
                                            'Stored database files at rest using 256-bit keys.',
                                            'Public DNS lookups only.',
                                            'Unencrypted browser bookmarks.',
                                            'Raw printer spooler margins.',
                                        ],
                                        'correct_index' => 0,
                                    ],
                                    [
                                        'type' => 'true_false',
                                        'prompt' => 'True or False (according to the attached PDF): SHA-256 generates a 256-bit cryptographic digest.',
                                        'skill' => 'PDF Verification',
                                        'options' => ['True', 'False'],
                                        'correct_index' => 0,
                                    ],
                                ],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $res = $this->actingAs($this->teacher)->postJson('/api/teacher/quizzes/generate', [
            'preview_only' => true,
            'subject' => 'IT 305 • Information Assurance',
            'topic' => 'Secure Data Storage',
            'pdf_name' => 'Module_9.pdf',
            'pdf_base64' => base64_encode($this->buildCompressedTestPdf()),
            'type_counts' => [
                'multiple_choice' => 1,
                'true_false' => 1,
            ],
        ])->assertStatus(200);

        $questions = $res->json('questions');
        $this->assertCount(2, $questions);
        $this->assertSame('What does AES-256 protect?', $questions[0]['prompt']);
        $this->assertSame('Core Concept', $questions[0]['skill']);
        $this->assertSame('SHA-256 generates a 256-bit cryptographic digest.', $questions[1]['prompt']);
        $this->assertSame('Core Concept', $questions[1]['skill']);
    }
}

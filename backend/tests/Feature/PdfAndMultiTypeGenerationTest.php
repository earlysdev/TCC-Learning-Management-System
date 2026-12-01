<?php

namespace Tests\Feature;

use App\Models\User;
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
}

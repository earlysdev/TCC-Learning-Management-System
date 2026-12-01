<?php

namespace App\Services;

use Illuminate\Support\Str;

class PdfTextExtractor
{
    /**
     * Extract structured, per-page text and embedded URLs directly from a raw PDF binary.
     * Supports compressed FlateDecode streams, PDF 1.5+ /ObjStm streams, PNG/TIFF predictors,
     * ToUnicode CMaps (bfchar + bfrange including arrays), UTF-16BE hex strings, WinAnsi literals,
     * and TJ kerning spacing. Never reads from filename or title.
     *
     * @return array{
     *   full_text: string,
     *   sentences: array<int, string>,
     *   pages: array<int, array{page: int, text: string, sentences: array<int, string>}>,
     *   urls: array<int, string>,
     *   page_count: int
     * }
     */
    public function extract(string $pdfBinary): array
    {
        if ($pdfBinary === '' || strlen($pdfBinary) < 16) {
            return $this->emptyResult();
        }

        // Reject completely non-PDF binary if no PDF header and no BT/stream markers exist
        if (! str_contains($pdfBinary, '%PDF') && ! str_contains($pdfBinary, 'stream') && ! str_contains($pdfBinary, 'BT')) {
            return $this->emptyResult();
        }

        $objects = $this->parseObjects($pdfBinary);
        $streams = $this->extractDecodedStreams($pdfBinary, $objects);
        $cmap = $this->buildCMap($streams);
        $embeddedUrls = $this->extractEmbeddedUrls($pdfBinary, $streams);

        // Expand compressed object streams (/ObjStm) if present so inner objects/page descriptors are accessible
        foreach ($streams as $objId => $streamInfo) {
            if ($streamInfo['is_objstm']) {
                $innerObjects = $this->parseObjStm($streamInfo['decoded']);
                foreach ($innerObjects as $innerId => $innerBody) {
                    if (! isset($objects[$innerId])) {
                        $objects[$innerId] = $innerBody;
                    }
                }
            }
        }

        // Re-collect URIs after ObjStm expansion
        foreach ($objects as $objBody) {
            $embeddedUrls = array_merge($embeddedUrls, $this->findUrlsInText($objBody));
        }

        $orderedPageStreams = $this->resolvePageContentObjectIds($objects, $streams);
        $pages = [];
        $allSentences = [];

        if ($orderedPageStreams !== []) {
            foreach ($orderedPageStreams as $pageIdx => $objIds) {
                $pageNum = $pageIdx + 1;
                $pageChunks = [];
                foreach ($objIds as $objId) {
                    if (! isset($streams[$objId])) {
                        continue;
                    }
                    $decoded = $streams[$objId]['decoded'];
                    $pageChunks = array_merge($pageChunks, $this->extractTextChunksFromContentStream($decoded, $cmap));
                }
                $pageTextRaw = $this->normalizeExtractedText(implode("\n", $pageChunks));
                $pageSentences = $this->extractCleanSentences($pageTextRaw);
                if ($pageSentences !== []) {
                    $pages[] = [
                        'page' => $pageNum,
                        'text' => Str::limit(implode(' ', $pageSentences), 6000, ''),
                        'sentences' => $pageSentences,
                    ];
                    $allSentences = array_merge($allSentences, $pageSentences);
                }
            }
        }

        // Fallback if page tree references weren't resolvable cleanly: scan all content streams in document order
        if ($allSentences === []) {
            $pageCounter = 1;
            foreach ($streams as $streamInfo) {
                if ($streamInfo['is_cmap'] || $streamInfo['is_objstm'] || $streamInfo['is_asset']) {
                    continue;
                }
                $chunks = $this->extractTextChunksFromContentStream($streamInfo['decoded'], $cmap);
                if ($chunks === []) {
                    continue;
                }
                $pageTextRaw = $this->normalizeExtractedText(implode("\n", $chunks));
                $pageSentences = $this->extractCleanSentences($pageTextRaw);
                if ($pageSentences !== []) {
                    $pages[] = [
                        'page' => $pageCounter++,
                        'text' => Str::limit(implode(' ', $pageSentences), 6000, ''),
                        'sentences' => $pageSentences,
                    ];
                    $allSentences = array_merge($allSentences, $pageSentences);
                }
            }
        }

        $uniqueSentences = array_values(array_unique($allSentences));
        $fullText = Str::limit(implode(' ', $uniqueSentences), 24000, '');
        $embeddedUrls = array_values(array_unique($embeddedUrls));

        return [
            'full_text' => $fullText,
            'sentences' => $uniqueSentences,
            'pages' => $pages,
            'urls' => array_slice($embeddedUrls, 0, 20),
            'page_count' => count($pages),
        ];
    }

    /**
     * Filter raw text into clean, readable sentences/facts while preserving legitimate
     * IT/academic terminology (acronyms, numbers, symbols like 3NF, TCP/IP, SQL, etc.).
     *
     * @return array<int, string>
     */
    public function extractCleanSentences(string $rawText): array
    {
        if (trim($rawText) === '') {
            return [];
        }

        // Normalize UTF-8 smart punctuation to plain ASCII equivalents without em-dashes
        $normalized = str_replace(
            ["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2013}", "\u{2014}", "\u{2022}", "\u{00A0}"],
            ["'", "'", '"', '"', '-', ', ', ' ', ' '],
            $rawText
        );
        // Replace broken wrap hyphenation ("informa-\ntion" -> "information")
        $normalized = preg_replace('/([a-zA-Z]{2,})-\r?\n([a-z]{2,})/', '$1$2', $normalized) ?? $normalized;
        $normalized = preg_replace('/[^\x20-\x7E\r\n]/', ' ', $normalized) ?? '';

        // Split by sentence terminators or explicit line breaks (bullets, headings, definitions)
        $lines = preg_split('/\r?\n+/', $normalized) ?: [];
        $candidates = [];
        foreach ($lines as $line) {
            $line = preg_replace('/\s+/', ' ', trim($line)) ?? '';
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/(?<=[.?!;])\s+(?=[A-Z0-9("\[])/', $line) ?: [$line];
            foreach ($parts as $part) {
                $trimmed = trim($part);
                if ($trimmed !== '') {
                    $candidates[] = $trimmed;
                }
            }
        }

        // Merge short consecutive lines (e.g. a heading + definition) when standalone fragment is brief
        $clean = [];
        $buffer = '';
        foreach ($candidates as $candidate) {
            $candidateClean = preg_replace('/^[\*\-o]\s+/', '', $candidate) ?? $candidate;
            $candidateClean = trim($candidateClean);
            if ($candidateClean === '') {
                continue;
            }

            if ($this->isCleanReadableStatement($candidateClean)) {
                if ($buffer !== '') {
                    $merged = trim($buffer . ': ' . $candidateClean);
                    if (strlen($merged) <= 340 && $this->isCleanReadableStatement($merged)) {
                        $clean[] = $merged;
                        $buffer = '';
                        continue;
                    }
                    $buffer = '';
                }
                $clean[] = $candidateClean;
            } elseif (
                strlen($candidateClean) >= 4
                && strlen($candidateClean) < 60
                && preg_match('/^[A-Za-z0-9\s,&():\/-]{4,}$/', $candidateClean)
                && preg_match('/[A-Za-z]{3,}/', $candidateClean)
            ) {
                $buffer = $candidateClean;
            } else {
                $buffer = '';
            }

            if (count($clean) >= 120) {
                break;
            }
        }

        return array_values(array_unique($clean));
    }

    public function isCleanReadableStatement(string $text): bool
    {
        $trimmed = trim($text);
        $len = strlen($trimmed);
        if ($len < 18 || $len > 380) {
            return false;
        }

        // Reject PDF internal object/stream syntax artifacts
        if (preg_match('/(\\\$[A-Za-z0-9_]*|\bobj\b|\bendobj\b|\bstream\b|\bendstream\b|\/FlateDecode|\/FontDescriptor|\/XObject|\/Type\s*\/|\/Length\s+\d+|beginbfchar|endbfchar|CIDInit)/i', $trimmed)) {
            return false;
        }

        // Reject high concentrations of binary escape symbols
        $badSymbols = preg_match_all('/[\\@^~`{}|]/', $trimmed);
        if ($badSymbols >= 3) {
            return false;
        }

        $alnumAndSpace = preg_match_all('/[a-zA-Z0-9\s]/', $trimmed);
        if ($alnumAndSpace < ($len * 0.72)) {
            return false;
        }

        $tokens = preg_split('/\s+/', $trimmed) ?: [];
        if (count($tokens) < 4) {
            return false;
        }

        $realWords = 0;
        $noiseTokens = 0;
        foreach ($tokens as $tok) {
            $stripped = trim($tok, ".,;:?!()[]\"'-/");
            if ($stripped === '') {
                continue;
            }

            // Allow standard technical acronyms/words (IT, 3NF, CPU, SQL, IP, OSI, DNS, HTTP, JS, PHP, HTML, CSS)
            if (preg_match('/^(?:[a-zA-Z]{2,}|[0-9]+[A-Z]{1,4}|[A-Z]{2,}[0-9]*)$/', $stripped)) {
                $realWords++;
                continue;
            }

            if (preg_match('/^[0-9]+(?:\.[0-9]+)*%?$/', $stripped)) {
                continue;
            }

            if (strlen($stripped) === 1 && ! in_array(strtolower($stripped), ['a', 'i', '1', '2', '3', '4', '5'], true)) {
                $noiseTokens++;
            } elseif (preg_match('/[A-Z][a-z]+[A-Z][a-z]+[A-Z]/', $stripped) || preg_match('/[^a-zA-Z0-9\-\_\/.]/', $stripped)) {
                $noiseTokens++;
            }
        }

        $letters = preg_match_all('/[a-zA-Z]/', $trimmed);
        $vowels = preg_match_all('/[aeiouAEIOU]/', $trimmed);
        if ($letters >= 15) {
            $vowelRatio = $vowels / $letters;
            if ($vowelRatio < 0.16 || $vowelRatio > 0.72) {
                return false;
            }
        }

        if ($realWords < 3 || $noiseTokens > max(2, (int) floor(count($tokens) * 0.25))) {
            return false;
        }

        return true;
    }

    /**
     * @return array<int|string, string>
     */
    private function parseObjects(string $pdfBinary): array
    {
        $objects = [];
        if (preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)\bendobj\b/s', $pdfBinary, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $objId = (int) $m[1];
                $objects[$objId] = $m[2];
            }
        }
        return $objects;
    }

    /**
     * @param array<int|string, string> $objects
     * @return array<int|string, array{decoded: string, dict: string, is_cmap: bool, is_objstm: bool, is_asset: bool}>
     */
    private function extractDecodedStreams(string $pdfBinary, array $objects): array
    {
        $streams = [];
        $fallbackCounter = 1;

        if ($objects !== []) {
            foreach ($objects as $objId => $body) {
                if (! preg_match('/<<([\s\S]*?)>>\s*stream(?:\r\n|\n|\r)(.*?)(?:\r\n|\n|\r)?endstream/s', $body, $m)) {
                    if (preg_match('/stream(?:\r\n|\n|\r)(.*?)(?:\r\n|\n|\r)?endstream/s', $body, $sm)) {
                        $m = ['', $body, $sm[1]];
                    } else {
                        continue;
                    }
                }
                $info = $this->decodeSingleStream($m[1], $m[2]);
                if ($info !== null) {
                    $streams[$objId] = $info;
                }
            }
        }

        if ($streams === [] && preg_match_all('/(?:<<([^>]*?(?:<<[^>]*?>>[^>]*?)*)>>)?\s*stream(?:\r\n|\n|\r)(.*?)(?:\r\n|\n|\r)?endstream/s', $pdfBinary, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $info = $this->decodeSingleStream($m[1] ?? '', $m[2]);
                if ($info !== null) {
                    $streams['s_' . $fallbackCounter++] = $info;
                }
            }
        }

        return $streams;
    }

    /**
     * @return array{decoded: string, dict: string, is_cmap: bool, is_objstm: bool, is_asset: bool}|null
     */
    private function decodeSingleStream(string $dict, string $rawStream): ?array
    {
        $isImageOrFont = (bool) preg_match('/\/Subtype\s*\/Image|\/FontFile\d*|\/Type\s*\/Metadata|\/Type\s*\/XRef/i', $dict);
        $isObjStm = (bool) preg_match('/\/Type\s*\/ObjStm\b/i', $dict);

        if ($isImageOrFont) {
            return null;
        }

        $isFlate = (bool) preg_match('/\/FlateDecode\b/i', $dict);
        $isAsciiHex = (bool) preg_match('/\/ASCIIHexDecode\b/i', $dict);
        $trimmed = $rawStream;

        if ($isAsciiHex) {
            $hexClean = preg_replace('/[^0-9A-Fa-f]/', '', $trimmed) ?? '';
            $hexBin = $hexClean !== '' ? @hex2bin($hexClean) : false;
            if (is_string($hexBin)) {
                $trimmed = $hexBin;
            }
        }

        $decoded = false;
        if ($isFlate || ! (str_contains($trimmed, 'BT') && str_contains($trimmed, 'ET'))) {
            $decoded = @gzuncompress($trimmed);
            if ($decoded === false) {
                $decoded = @gzinflate($trimmed);
            }
            if ($decoded === false && strlen($trimmed) > 2) {
                $decoded = @gzinflate(substr($trimmed, 2));
            }
            if ($decoded === false) {
                $leftTrimmed = ltrim($trimmed, "\r\n");
                $decoded = @gzuncompress($leftTrimmed);
                if ($decoded === false && strlen($leftTrimmed) > 2) {
                    $decoded = @gzinflate(substr($leftTrimmed, 2));
                }
            }
        }

        if ($decoded === false) {
            if (! $isFlate && (str_contains($trimmed, 'BT') && str_contains($trimmed, 'ET') || str_contains($trimmed, 'beginbfchar') || str_contains($trimmed, 'beginbfrange') || str_contains($trimmed, '/URI'))) {
                $decoded = $trimmed;
            } else {
                return null;
            }
        }

        if (! is_string($decoded) || $decoded === '') {
            return null;
        }

        // Handle PNG Predictor unfiltering commonly seen in PDF 1.5+ /FlateDecode streams
        if (preg_match('/\/Predictor\s+(\d+)/i', $dict, $pm) && (int) $pm[1] >= 10) {
            $cols = preg_match('/\/Columns\s+(\d+)/i', $dict, $cm) ? max(1, (int) $cm[1]) : 1;
            $decoded = $this->unfilterPngPredictor($decoded, $cols);
        }

        $isCmap = str_contains($decoded, 'beginbfchar')
            || str_contains($decoded, 'beginbfrange')
            || str_contains($decoded, '/CIDInit');

        return [
            'decoded' => $decoded,
            'dict' => $dict,
            'is_cmap' => $isCmap,
            'is_objstm' => $isObjStm,
            'is_asset' => $isImageOrFont,
        ];
    }

    private function unfilterPngPredictor(string $data, int $columns): string
    {
        $rowLen = $columns + 1;
        $total = strlen($data);
        if ($rowLen <= 1 || $total < $rowLen || ($total % $rowLen) !== 0) {
            return $data;
        }

        $out = '';
        $prevRow = array_fill(0, $columns, 0);
        for ($offset = 0; $offset < $total; $offset += $rowLen) {
            $filterType = ord($data[$offset]);
            $row = [];
            for ($i = 0; $i < $columns; $i++) {
                $rawByte = ord($data[$offset + 1 + $i]);
                $left = $i > 0 ? $row[$i - 1] : 0;
                $up = $prevRow[$i];
                $upLeft = $i > 0 ? $prevRow[$i - 1] : 0;

                $val = match ($filterType) {
                    0 => $rawByte,
                    1 => ($rawByte + $left) & 0xFF,
                    2 => ($rawByte + $up) & 0xFF,
                    3 => ($rawByte + intdiv($left + $up, 2)) & 0xFF,
                    4 => ($rawByte + $this->paethPredictor($left, $up, $upLeft)) & 0xFF,
                    default => $rawByte,
                };
                $row[$i] = $val;
                $out .= chr($val);
            }
            $prevRow = $row;
        }

        return $out;
    }

    private function paethPredictor(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);
        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }
        return $pb <= $pc ? $b : $c;
    }

    /**
     * @return array<int, string>
     */
    private function parseObjStm(string $decoded): array
    {
        $parsed = [];
        if (preg_match('/^((\d+\s+\d+\s+)+)/', ltrim($decoded), $headerMatch)) {
            $pairs = preg_split('/\s+/', trim($headerMatch[1])) ?: [];
            $contentStart = strlen($headerMatch[0]);
            $body = substr(ltrim($decoded), $contentStart);
            $count = count($pairs);
            $entries = [];
            for ($i = 0; $i + 1 < $count; $i += 2) {
                $entries[] = ['id' => (int) $pairs[$i], 'offset' => (int) $pairs[$i + 1]];
            }
            foreach ($entries as $idx => $entry) {
                $start = $entry['offset'];
                $end = isset($entries[$idx + 1]) ? $entries[$idx + 1]['offset'] : strlen($body);
                if ($end > $start && $start < strlen($body)) {
                    $parsed[$entry['id']] = substr($body, $start, $end - $start);
                }
            }
        }
        return $parsed;
    }

    /**
     * @param array<int|string, array{decoded: string, dict: string, is_cmap: bool, is_objstm: bool, is_asset: bool}> $streams
     * @return array<string, string>
     */
    private function buildCMap(array $streams): array
    {
        $cmap = [];
        foreach ($streams as $info) {
            $decoded = $info['decoded'];
            if (! $info['is_cmap']) {
                continue;
            }

            if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $decoded, $bfMatches)) {
                foreach ($bfMatches[1] as $block) {
                    if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs, PREG_SET_ORDER)) {
                        foreach ($pairs as $pair) {
                            $src = strtoupper($pair[1]);
                            $utf8 = $this->hexToUtf8($pair[2]);
                            if ($utf8 !== '') {
                                $cmap[$src] = $utf8;
                            }
                        }
                    }
                }
            }

            if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $decoded, $rangeMatches)) {
                foreach ($rangeMatches[1] as $block) {
                    // Case 1: <start> <end> <targetStart>
                    if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $ranges, PREG_SET_ORDER)) {
                        foreach ($ranges as $r) {
                            $start = hexdec($r[1]);
                            $end = hexdec($r[2]);
                            $target = hexdec($r[3]);
                            $srcWidth = strlen($r[1]);
                            $dstWidth = max(2, strlen($r[3]));
                            if ($end >= $start && ($end - $start) <= 512) {
                                for ($code = $start; $code <= $end; $code++) {
                                    $keyHex = strtoupper(str_pad(dechex((int) $code), $srcWidth, '0', STR_PAD_LEFT));
                                    $uCode = (int) $target + (int) ($code - $start);
                                    $targetHex = str_pad(dechex($uCode), $dstWidth, '0', STR_PAD_LEFT);
                                    $utf8 = $this->hexToUtf8($targetHex);
                                    if ($utf8 !== '') {
                                        $cmap[$keyHex] = $utf8;
                                    }
                                }
                            }
                        }
                    }

                    // Case 2: <start> <end> [<t1> <t2> ...]
                    if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*\[([^\]]+)\]/', $block, $arrRanges, PREG_SET_ORDER)) {
                        foreach ($arrRanges as $r) {
                            $start = (int) hexdec($r[1]);
                            $end = (int) hexdec($r[2]);
                            $srcWidth = strlen($r[1]);
                            if (preg_match_all('/<([0-9A-Fa-f]+)>/', $r[3], $targets)) {
                                foreach ($targets[1] as $offset => $dstHex) {
                                    $code = $start + $offset;
                                    if ($code > $end) {
                                        break;
                                    }
                                    $keyHex = strtoupper(str_pad(dechex($code), $srcWidth, '0', STR_PAD_LEFT));
                                    $utf8 = $this->hexToUtf8($dstHex);
                                    if ($utf8 !== '') {
                                        $cmap[$keyHex] = $utf8;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        return $cmap;
    }

    private function hexToUtf8(string $hex): string
    {
        $clean = preg_replace('/[^0-9A-Fa-f]/', '', $hex) ?? '';
        if ($clean === '') {
            return '';
        }
        if ((strlen($clean) % 2) === 1) {
            $clean = '0' . $clean;
        }
        $bin = @hex2bin($clean);
        if (! is_string($bin) || $bin === '') {
            return '';
        }
        if (strlen($clean) >= 4) {
            $converted = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }
        return $bin;
    }

    /**
     * Resolve Page objects -> ordered list of Content stream object IDs per page.
     *
     * @param array<int|string, string> $objects
     * @param array<int|string, array<string, mixed>> $streams
     * @return array<int, array<int, int>>
     */
    private function resolvePageContentObjectIds(array $objects, array $streams): array
    {
        $pageRefsOrder = [];
        foreach ($objects as $objBody) {
            if (preg_match('/\/Type\s*\/Pages\b/i', $objBody) && preg_match('/\/Kids\s*\[([^\]]+)\]/s', $objBody, $kidsMatch)) {
                if (preg_match_all('/(\d+)\s+\d+\s+R/', $kidsMatch[1], $refMatches)) {
                    foreach ($refMatches[1] as $kidId) {
                        $pageRefsOrder[] = (int) $kidId;
                    }
                }
            }
        }

        $pageObjects = [];
        foreach ($objects as $objId => $objBody) {
            if (preg_match('/\/Type\s*\/Page\b(?!s)/i', $objBody)) {
                $pageObjects[(int) $objId] = $objBody;
            }
        }

        if ($pageObjects === []) {
            return [];
        }

        $orderedPageIds = [];
        foreach ($pageRefsOrder as $kidId) {
            if (isset($pageObjects[$kidId])) {
                $orderedPageIds[] = $kidId;
            }
        }
        foreach (array_keys($pageObjects) as $pid) {
            if (! in_array($pid, $orderedPageIds, true)) {
                $orderedPageIds[] = $pid;
            }
        }

        $result = [];
        foreach ($orderedPageIds as $pid) {
            $body = $pageObjects[$pid];
            $contentIds = [];
            if (preg_match('/\/Contents\s*\[([^\]]+)\]/s', $body, $arrMatch)) {
                if (preg_match_all('/(\d+)\s+\d+\s+R/', $arrMatch[1], $refs)) {
                    $contentIds = array_map('intval', $refs[1]);
                }
            } elseif (preg_match('/\/Contents\s+(\d+)\s+\d+\s+R/', $body, $singleMatch)) {
                $contentIds = [(int) $singleMatch[1]];
            }
            $validIds = array_values(array_filter($contentIds, fn (int $cid) => isset($streams[$cid])));
            if ($validIds !== []) {
                $result[] = $validIds;
            }
        }

        return $result;
    }

    /**
     * Extract text runs from a PDF content stream (BT..ET) handling TJ kerning arrays,
     * literal strings, and CMap/UTF-16BE hex strings.
     *
     * @param array<string, string> $cmap
     * @return array<int, string>
     */
    private function extractTextChunksFromContentStream(string $stream, array $cmap): array
    {
        if (! str_contains($stream, 'BT') || ! str_contains($stream, 'ET')) {
            return [];
        }

        $lines = [];
        if (! preg_match_all('/BT\b(.*?)\bET/s', $stream, $btMatches)) {
            return [];
        }

        foreach ($btMatches[1] as $block) {
            $tokenPattern = '/(\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]+>|\[(?:[^\[\]]*)\]\s*TJ|-?\d+(?:\.\d+)?|(?:\bT[dDm]\b|T\*)|[\'"])/s';
            if (! preg_match_all($tokenPattern, $block, $tokens)) {
                continue;
            }

            $lineBuffer = '';
            foreach ($tokens[1] as $tok) {
                $trimmedTok = trim($tok);
                if ($trimmedTok === '') {
                    continue;
                }

                // Line movement / positioning operators introduce line breaks or spacing
                if ($trimmedTok === 'T*' || $trimmedTok === 'Td' || $trimmedTok === 'TD' || $trimmedTok === 'Tm' || $trimmedTok === "'" || $trimmedTok === '"') {
                    if (trim($lineBuffer) !== '') {
                        $lines[] = trim($lineBuffer);
                        $lineBuffer = '';
                    }
                    continue;
                }

                // TJ array: [(A) 10 (B) -180 (C)] TJ
                if (str_starts_with($trimmedTok, '[') && preg_match('/TJ$/', $trimmedTok)) {
                    $inner = substr($trimmedTok, 1, strrpos($trimmedTok, ']') - 1);
                    if (preg_match_all('/(\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]+>|-?\d+(?:\.\d+)?)/s', $inner, $subTokens)) {
                        foreach ($subTokens[1] as $sub) {
                            if (str_starts_with($sub, '(')) {
                                $lineBuffer .= $this->decodeLiteralString($sub);
                            } elseif (str_starts_with($sub, '<')) {
                                $lineBuffer .= $this->decodeHexString($sub, $cmap);
                            } elseif (is_numeric($sub) && (float) $sub <= -110.0) {
                                if ($lineBuffer !== '' && ! str_ends_with($lineBuffer, ' ')) {
                                    $lineBuffer .= ' ';
                                }
                            }
                        }
                    }
                    continue;
                }

                if (str_starts_with($trimmedTok, '(')) {
                    $lineBuffer .= $this->decodeLiteralString($trimmedTok);
                    continue;
                }

                if (str_starts_with($trimmedTok, '<')) {
                    $lineBuffer .= $this->decodeHexString($trimmedTok, $cmap);
                }
            }

            if (trim($lineBuffer) !== '') {
                $lines[] = trim($lineBuffer);
            }
        }

        return $lines;
    }

    private function decodeLiteralString(string $literalToken): string
    {
        $inner = substr($literalToken, 1, -1);
        if (str_starts_with($inner, "\xFE\xFF")) {
            $utf8 = @mb_convert_encoding(substr($inner, 2), 'UTF-8', 'UTF-16BE');
            if (is_string($utf8) && $utf8 !== '') {
                return $utf8;
            }
        }

        $inner = str_replace(
            ['\\n', '\\r', '\\t', '\\(', '\\)', '\\\\', "\\\r\n", "\\\n", "\\\r"],
            [' ', ' ', ' ', '(', ')', '\\', '', '', ''],
            $inner
        );
        $inner = preg_replace_callback('/\\\\([0-7]{1,3})/', fn ($m) => chr(octdec($m[1]) & 0xFF), $inner) ?? $inner;

        // Decode common WinAnsi 0x80..0x9F punctuation cleanly
        return strtr($inner, [
            "\x91" => "'",
            "\x92" => "'",
            "\x93" => '"',
            "\x94" => '"',
            "\x95" => ' ',
            "\x96" => '-',
            "\x97" => ', ',
        ]);
    }

    /**
     * @param array<string, string> $cmap
     */
    private function decodeHexString(string $hexToken, array $cmap): string
    {
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($hexToken, 1, -1)) ?? '';
        if ($hex === '') {
            return '';
        }

        $upper = strtoupper($hex);

        // Explicit UTF-16BE BOM
        if (str_starts_with($upper, 'FEFF') && strlen($upper) > 4) {
            $utf8 = $this->hexToUtf8(substr($upper, 4));
            if ($utf8 !== '') {
                return $utf8;
            }
        }

        if ($cmap !== []) {
            $out = '';
            // Determine step width (4-hex CID vs 2-hex single byte) by testing first token against CMap keys
            $step = (strlen($upper) >= 4 && isset($cmap[substr($upper, 0, 4)])) ? 4 : (isset($cmap[substr($upper, 0, 2)]) ? 2 : 0);
            if ($step === 0 && (strlen($upper) % 4) === 0) {
                for ($probe = 0; $probe < min(strlen($upper), 16); $probe += 4) {
                    if (isset($cmap[substr($upper, $probe, 4)])) {
                        $step = 4;
                        break;
                    }
                }
            }
            if ($step === 0) {
                $step = (strlen($upper) % 4) === 0 && strlen($upper) >= 4 ? 4 : 2;
            }

            for ($i = 0; $i + $step <= strlen($upper); $i += $step) {
                $tok = substr($upper, $i, $step);
                if (isset($cmap[$tok])) {
                    $out .= $cmap[$tok];
                }
            }
            if (trim($out) !== '') {
                return $out;
            }
        }

        // Direct readable UTF-16BE ASCII range (e.g. 0048 0065 006C 006C 006F -> "Hello")
        if (strlen($upper) >= 4 && (strlen($upper) % 4) === 0) {
            $nullHighCount = preg_match_all('/^00[2-7][0-9A-F]/', $upper);
            if ($nullHighCount > 0 || str_contains($upper, '0020')) {
                $ascii16 = $this->hexToUtf8($upper);
                if ($ascii16 !== '' && preg_match('/^[ -~\r\n]+$/', $ascii16)) {
                    return $ascii16;
                }
            }
        }

        // Plain 2-hex ASCII fallback only if strictly printable ASCII
        if ((strlen($upper) % 2) === 0) {
            $bin = @hex2bin($upper);
            if (is_string($bin) && preg_match('/^[A-Za-z0-9 .,;:?!()\-\/\'"]+$/', $bin)) {
                return $bin;
            }
        }

        return '';
    }

    private function normalizeExtractedText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * Extract embedded HTTP/HTTPS URLs from raw PDF /URI links and decoded streams.
     *
     * @param array<int|string, array{decoded: string, dict: string, is_cmap: bool, is_objstm: bool, is_asset: bool}> $streams
     * @return array<int, string>
     */
    private function extractEmbeddedUrls(string $pdfBinary, array $streams): array
    {
        $urls = $this->findUrlsInText($pdfBinary);
        foreach ($streams as $info) {
            if (! $info['is_cmap'] && ! $info['is_asset']) {
                $urls = array_merge($urls, $this->findUrlsInText($info['decoded']));
            }
        }
        return array_values(array_unique($urls));
    }

    /**
     * @return array<int, string>
     */
    private function findUrlsInText(string $text): array
    {
        $found = [];
        // Match PDF /URI (...) annotations first
        if (preg_match_all('/\/URI\s*\((https?:\/\/[^)\s]+)\)/i', $text, $uriMatches)) {
            foreach ($uriMatches[1] as $raw) {
                $clean = $this->sanitizeUrlCandidate($raw);
                if ($clean !== null) {
                    $found[] = $clean;
                }
            }
        }
        // Match plain HTTP/HTTPS links in extracted prose
        if (preg_match_all('/https?:\/\/[A-Za-z0-9\-._~:\/?#\[\]@!$&\'*+,;=%]+/i', $text, $urlMatches)) {
            foreach ($urlMatches[0] as $raw) {
                $clean = $this->sanitizeUrlCandidate($raw);
                if ($clean !== null) {
                    $found[] = $clean;
                }
            }
        }
        return $found;
    }

    private function sanitizeUrlCandidate(string $url): ?string
    {
        $clean = rtrim(trim($url), '.,;:!?"\')]>');
        if ($clean === '' || str_contains($clean, '...') || str_contains($clean, '..')) {
            // Only disallow '..' inside path traversal or ellipsis fragments
            if (str_contains($clean, '...') || preg_match('/\/\.\./', $clean)) {
                return null;
            }
        }

        if (! filter_var($clean, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($clean);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if (! in_array($scheme, ['http', 'https'], true) || ! str_contains($host, '.')) {
            return null;
        }
        // Exclude PDF XML namespace schemas & localhost test hosts
        if (in_array($host, ['ns.adobe.com', 'purl.org', 'www.w3.org', 'schemas.openxmlformats.org', 'localhost', '127.0.0.1'], true)) {
            return null;
        }
        return $clean;
    }

    /**
     * @return array{full_text: string, sentences: array<int, string>, pages: array<int, array{page: int, text: string, sentences: array<int, string>}>, urls: array<int, string>, page_count: int}
     */
    private function emptyResult(): array
    {
        return [
            'full_text' => '',
            'sentences' => [],
            'pages' => [],
            'urls' => [],
            'page_count' => 0,
        ];
    }
}

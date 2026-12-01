<?php

namespace App\Services;

use Illuminate\Support\Str;

class PdfTextExtractor
{
    /**
     * Extract structured, per-page text and embedded URLs directly from a raw PDF binary.
     * Supports FlateDecode, ASCII85Decode, ASCIIHexDecode, RunLengthDecode, PDF 1.5+ /ObjStm,
     * PNG/TIFF predictors, per-font ToUnicode CMaps (bfchar + bfrange + arrays), Form XObjects,
     * coordinate-aware Td/TD/Tm word assembly, TJ kerning spacing, UTF-16BE, and WinAnsi/MacRoman literals.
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

        if (! str_contains($pdfBinary, '%PDF') && ! str_contains($pdfBinary, 'stream') && ! str_contains($pdfBinary, 'BT')) {
            return $this->emptyResult();
        }

        // Fast linear scan avoids PCRE backtrack limits on large PDFs with embedded fonts/images
        $objects = $this->scanObjects($pdfBinary);
        $streams = $this->extractDecodedStreams($pdfBinary, $objects);

        // Expand compressed /ObjStm streams so page trees, font descriptors, and Form refs are visible
        foreach ($streams as $streamInfo) {
            if ($streamInfo['is_objstm']) {
                foreach ($this->parseObjStm($streamInfo['decoded']) as $innerId => $innerBody) {
                    if (! isset($objects[$innerId])) {
                        $objects[$innerId] = $innerBody;
                    }
                }
            }
        }

        $fontMapData = $this->buildFontCMaps($objects, $streams);
        $cmapsByObj = $fontMapData['by_obj'];
        $globalFallbackCmap = $fontMapData['merged'];

        $embeddedUrls = $this->extractEmbeddedUrls($pdfBinary, $objects, $streams);

        $orderedPageEntries = $this->resolvePageEntries($objects, $streams);
        $pages = [];
        $allSentences = [];

        foreach ($orderedPageEntries as $pageIdx => $entry) {
            $pageNum = $pageIdx + 1;
            $pageFontCmaps = $this->resolveFontMapForResources($entry['resources'], $objects, $cmapsByObj);
            $pageChunks = [];

            foreach ($entry['stream_ids'] as $objId) {
                if (! isset($streams[$objId])) {
                    continue;
                }
                $decoded = $streams[$objId]['decoded'];
                $streamCmaps = $pageFontCmaps;
                // Form XObjects may define their own local /Resources << /Font ... >>
                if (isset($objects[$objId])) {
                    $localCmaps = $this->resolveFontMapForResources($objects[$objId], $objects, $cmapsByObj);
                    if ($localCmaps !== []) {
                        $streamCmaps = array_merge($streamCmaps, $localCmaps);
                    }
                }
                $pageChunks = array_merge(
                    $pageChunks,
                    $this->extractTextChunksFromContentStream($decoded, $streamCmaps, $globalFallbackCmap)
                );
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

        // Fallback if page tree was compressed/unlinked: scan all non-asset content streams in order
        if ($allSentences === []) {
            $pageCounter = 1;
            foreach ($streams as $objId => $streamInfo) {
                if ($streamInfo['is_cmap'] || $streamInfo['is_objstm'] || $streamInfo['is_asset']) {
                    continue;
                }
                $localCmaps = isset($objects[$objId])
                    ? $this->resolveFontMapForResources($objects[$objId], $objects, $cmapsByObj)
                    : [];
                $chunks = $this->extractTextChunksFromContentStream($streamInfo['decoded'], $localCmaps, $globalFallbackCmap);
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
     * IT/academic terminology (acronyms, numbers, symbols like 3NF, TCP/IP, AES-256, SQL, etc.).
     *
     * @return array<int, string>
     */
    public function extractCleanSentences(string $rawText): array
    {
        if (trim($rawText) === '') {
            return [];
        }

        $normalized = str_replace(
            ["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2013}", "\u{2014}", "\u{2022}", "\u{00A0}", "\u{25CF}", "\u{25AA}"],
            ["'", "'", '"', '"', '-', ', ', ' ', ' ', ' ', ' '],
            $rawText
        );
        $normalized = preg_replace('/([a-zA-Z]{2,})-\r?\n([a-z]{2,})/', '$1$2', $normalized) ?? $normalized;
        $normalized = preg_replace('/[^\x20-\x7E\r\n]/', ' ', $normalized) ?? '';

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

        $clean = [];
        $buffer = '';
        foreach ($candidates as $candidate) {
            $candidateClean = preg_replace('/^[\*\-\+o]\s+/', '', $candidate) ?? $candidate;
            $candidateClean = trim($candidateClean);
            if ($candidateClean === '') {
                continue;
            }

            if ($this->isCleanReadableStatement($candidateClean)) {
                if ($buffer !== '') {
                    $merged = trim($buffer . ': ' . $candidateClean);
                    if (strlen($merged) <= 420 && $this->isCleanReadableStatement($merged)) {
                        $clean[] = $merged;
                        $buffer = '';
                        continue;
                    }
                    $buffer = '';
                }
                $clean[] = $candidateClean;
            } elseif (
                strlen($candidateClean) >= 4
                && strlen($candidateClean) < 80
                && preg_match('/^[A-Za-z0-9\s,&():\/.\-]+$/', $candidateClean)
                && preg_match('/[A-Za-z]{2,}/', $candidateClean)
            ) {
                $buffer = $buffer !== '' ? trim($buffer . ' ' . $candidateClean) : $candidateClean;
                if (strlen($buffer) >= 24 && $this->isCleanReadableStatement($buffer)) {
                    $clean[] = $buffer;
                    $buffer = '';
                }
            } else {
                $buffer = '';
            }

            if (count($clean) >= 140) {
                break;
            }
        }

        if ($buffer !== '' && $this->isCleanReadableStatement($buffer)) {
            $clean[] = $buffer;
        }

        return array_values(array_unique($clean));
    }

    public function isCleanReadableStatement(string $text): bool
    {
        $trimmed = trim($text);
        $len = strlen($trimmed);
        if ($len < 16 || $len > 450) {
            return false;
        }

        if (preg_match('/(\\\$[A-Za-z0-9_]*|\bobj\b|\bendobj\b|\bstream\b|\bendstream\b|\/FlateDecode|\/FontDescriptor|\/XObject|\/Type\s*\/|\/Length\s+\d+|beginbfchar|endbfchar|CIDInit)/i', $trimmed)) {
            return false;
        }

        $badSymbols = preg_match_all('/[\\@^~`{}|]/', $trimmed);
        if ($badSymbols >= 3) {
            return false;
        }

        $alnumAndSpace = preg_match_all('/[a-zA-Z0-9\s]/', $trimmed);
        if ($alnumAndSpace < ($len * 0.68)) {
            return false;
        }

        $tokens = preg_split('/\s+/', $trimmed) ?: [];
        if (count($tokens) < 3) {
            return false;
        }

        $realWords = 0;
        $noiseTokens = 0;
        foreach ($tokens as $tok) {
            $stripped = trim($tok, ".,;:?!()[]\"'-/");
            if ($stripped === '') {
                continue;
            }

            if (preg_match('/^(?:[a-zA-Z]{2,}|[0-9]+[A-Za-z]{1,4}|[A-Za-z0-9]+-[A-Za-z0-9]+)$/', $stripped)) {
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
            if ($vowelRatio < 0.14 || $vowelRatio > 0.74) {
                return false;
            }
        }

        if ($realWords < 3 || $noiseTokens > max(2, (int) floor(count($tokens) * 0.3))) {
            return false;
        }

        return true;
    }

    /**
     * Scan indirect PDF objects deterministically without PCRE backtracking limits.
     *
     * @return array<int|string, string>
     */
    private function scanObjects(string $pdfBinary): array
    {
        $objects = [];
        $len = strlen($pdfBinary);
        $pos = 0;

        while ($pos < $len) {
            $objKwPos = strpos($pdfBinary, ' obj', $pos);
            if ($objKwPos === false) {
                break;
            }

            // Ensure byte right after " obj" is delimiter/whitespace/comment/<</[
            $afterPos = $objKwPos + 4;
            if ($afterPos < $len && ! str_contains(" \t\r\n<[/(", $pdfBinary[$afterPos])) {
                $pos = $afterPos;
                continue;
            }

            // Look backwards up to 24 bytes for "<objNum> <genNum>"
            $prefixStart = max(0, $objKwPos - 24);
            $prefix = substr($pdfBinary, $prefixStart, $objKwPos - $prefixStart);
            if (! preg_match('/(?:^|[\r\n\s])(\d+)\s+\d+$/', $prefix, $idMatch)) {
                $pos = $afterPos;
                continue;
            }

            $objId = (int) $idMatch[1];

            // Jump past real stream...endstream (keyword preceded by delimiter/whitespace and followed by CR/LF)
            $searchEndFrom = $afterPos;
            $nextEndObj = strpos($pdfBinary, 'endobj', $afterPos);
            $streamProbe = $afterPos;
            while (($nextStream = strpos($pdfBinary, 'stream', $streamProbe)) !== false && ($nextEndObj === false || $nextStream < $nextEndObj)) {
                $beforeCh = $nextStream > 0 ? $pdfBinary[$nextStream - 1] : ' ';
                $afterCh = ($nextStream + 6) < $len ? $pdfBinary[$nextStream + 6] : '';
                if (str_contains(" \t\r\n>", $beforeCh) && ($afterCh === "\r" || $afterCh === "\n")) {
                    $endStreamPos = strpos($pdfBinary, 'endstream', $nextStream + 6);
                    if ($endStreamPos !== false) {
                        $searchEndFrom = $endStreamPos + 9;
                        $nextEndObj = strpos($pdfBinary, 'endobj', $searchEndFrom);
                    }
                    break;
                }
                $streamProbe = $nextStream + 6;
            }

            if ($nextEndObj === false) {
                break;
            }

            $objects[$objId] = substr($pdfBinary, $afterPos, $nextEndObj - $afterPos);
            $pos = $nextEndObj + 6;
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

        foreach ($objects as $objId => $body) {
            $pair = $this->splitObjectStreamBody($body);
            if ($pair === null) {
                continue;
            }
            $info = $this->decodeSingleStream($pair['dict'], $pair['stream']);
            if ($info !== null) {
                $streams[$objId] = $info;
            }
        }

        // Linear fallback scan directly on raw binary if object wrappers were damaged
        if ($streams === []) {
            $len = strlen($pdfBinary);
            $pos = 0;
            while ($pos < $len) {
                $streamPos = strpos($pdfBinary, 'stream', $pos);
                if ($streamPos === false) {
                    break;
                }
                // Check not "endstream"
                if ($streamPos >= 3 && substr($pdfBinary, $streamPos - 3, 9) === 'endstream') {
                    $pos = $streamPos + 6;
                    continue;
                }
                $after = $streamPos + 6;
                $eolLen = 0;
                if ($after + 1 < $len && $pdfBinary[$after] === "\r" && $pdfBinary[$after + 1] === "\n") {
                    $eolLen = 2;
                } elseif ($after < $len && ($pdfBinary[$after] === "\n" || $pdfBinary[$after] === "\r")) {
                    $eolLen = 1;
                } else {
                    $pos = $after;
                    continue;
                }
                $dataStart = $after + $eolLen;
                $endPos = strpos($pdfBinary, 'endstream', $dataStart);
                if ($endPos === false) {
                    break;
                }
                $rawSlice = $this->trimStreamTrailingEol(substr($pdfBinary, $dataStart, $endPos - $dataStart));
                $dictStart = max(0, $streamPos - 1024);
                $dictChunk = substr($pdfBinary, $dictStart, $streamPos - $dictStart);
                $dict = $this->extractTrailingDictionary($dictChunk);

                $info = $this->decodeSingleStream($dict, $rawSlice);
                if ($info !== null) {
                    $streams['s_' . $fallbackCounter++] = $info;
                }
                $pos = $endPos + 9;
            }
        }

        return $streams;
    }

    /**
     * @return array{dict: string, stream: string}|null
     */
    private function splitObjectStreamBody(string $body): ?array
    {
        $len = strlen($body);
        $offset = 0;
        while ($offset < $len) {
            $sPos = strpos($body, 'stream', $offset);
            if ($sPos === false) {
                return null;
            }
            if ($sPos >= 3 && substr($body, $sPos - 3, 9) === 'endstream') {
                $offset = $sPos + 6;
                continue;
            }
            $after = $sPos + 6;
            if ($after + 1 < $len && $body[$after] === "\r" && $body[$after + 1] === "\n") {
                $dataStart = $after + 2;
            } elseif ($after < $len && ($body[$after] === "\n" || $body[$after] === "\r")) {
                $dataStart = $after + 1;
            } else {
                $offset = $after;
                continue;
            }

            $endPos = strrpos($body, 'endstream');
            if ($endPos === false || $endPos <= $dataStart) {
                return null;
            }

            return [
                'dict' => substr($body, 0, $sPos),
                'stream' => $this->trimStreamTrailingEol(substr($body, $dataStart, $endPos - $dataStart)),
            ];
        }

        return null;
    }

    private function trimStreamTrailingEol(string $rawStream): string
    {
        if (str_ends_with($rawStream, "\r\n")) {
            return substr($rawStream, 0, -2);
        }
        if (str_ends_with($rawStream, "\n") || str_ends_with($rawStream, "\r")) {
            return substr($rawStream, 0, -1);
        }

        return $rawStream;
    }

    private function extractTrailingDictionary(string $chunk): string
    {
        $end = strrpos($chunk, '>>');
        if ($end === false) {
            return $chunk;
        }
        $depth = 0;
        for ($i = $end - 1; $i >= 0; $i--) {
            if ($chunk[$i] === '>' && ($i - 1) >= 0 && $chunk[$i - 1] === '>') {
                $depth++;
                $i--;
            } elseif ($chunk[$i] === '<' && ($i + 1) < strlen($chunk) && $chunk[$i + 1] === '<') {
                $depth--;
                if ($depth <= 0) {
                    return substr($chunk, $i, $end - $i + 2);
                }
                $i--;
            }
        }

        return $chunk;
    }

    /**
     * @return array{decoded: string, dict: string, is_cmap: bool, is_objstm: bool, is_asset: bool}|null
     */
    private function decodeSingleStream(string $dict, string $rawStream): ?array
    {
        $isImageOrFont = (bool) preg_match('/\/Subtype\s*\/Image\b|\/FontFile\d*|\/Type\s*\/Metadata\b|\/Type\s*\/XRef\b/i', $dict);
        $isObjStm = (bool) preg_match('/\/Type\s*\/ObjStm\b/i', $dict);

        if ($isImageOrFont) {
            return null;
        }

        $isFlate = (bool) preg_match('/\/FlateDecode\b|\/Fl\b/i', $dict);
        $isAsciiHex = (bool) preg_match('/\/ASCIIHexDecode\b|\/AHx\b/i', $dict);
        $isAscii85 = (bool) preg_match('/\/ASCII85Decode\b|\/A85\b/i', $dict);
        $isRunLength = (bool) preg_match('/\/RunLengthDecode\b|\/RL\b/i', $dict);
        $data = $rawStream;

        if ($isAscii85) {
            $a85 = $this->decodeAscii85($data);
            if ($a85 !== '') {
                $data = $a85;
            }
        }

        if ($isAsciiHex) {
            $hexClean = preg_replace('/[^0-9A-Fa-f]/', '', $data) ?? '';
            $hexBin = $hexClean !== '' ? @hex2bin($hexClean) : false;
            if (is_string($hexBin)) {
                $data = $hexBin;
            }
        }

        $decoded = false;
        if ($isFlate || ! (str_contains($data, 'BT') && str_contains($data, 'ET'))) {
            $decoded = $this->tryZlibInflate($data);
        }

        if ($decoded === false) {
            if (! $isFlate && (str_contains($data, 'BT') || str_contains($data, 'beginbfchar') || str_contains($data, 'beginbfrange') || str_contains($data, '/URI'))) {
                $decoded = $data;
            } else {
                return null;
            }
        }

        if (! is_string($decoded) || $decoded === '') {
            return null;
        }

        if ($isRunLength) {
            $decoded = $this->decodeRunLength($decoded);
        }

        if (preg_match('/\/Predictor\s+(\d+)/i', $dict, $pm) && (int) $pm[1] >= 10) {
            $cols = preg_match('/\/Columns\s+(\d+)/i', $dict, $cm) ? max(1, (int) $cm[1]) : 1;
            $colors = preg_match('/\/Colors\s+(\d+)/i', $dict, $clm) ? max(1, (int) $clm[1]) : 1;
            $decoded = $this->unfilterPngPredictor($decoded, $cols * $colors);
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

    private function tryZlibInflate(string $data): string|false
    {
        $candidates = [$data, ltrim($data, "\r\n"), rtrim($data, "\r\n"), trim($data, "\r\n")];
        foreach ($candidates as $cand) {
            if ($cand === '') {
                continue;
            }
            $res = @gzuncompress($cand);
            if ($res !== false) {
                return $res;
            }
            $res = @gzinflate($cand);
            if ($res !== false) {
                return $res;
            }
            if (strlen($cand) > 2) {
                $res = @gzinflate(substr($cand, 2));
                if ($res !== false) {
                    return $res;
                }
            }
        }

        return false;
    }

    private function decodeAscii85(string $input): string
    {
        $clean = preg_replace('/\s+/', '', $input) ?? '';
        $clean = preg_replace('/~>.*$/', '', $clean) ?? $clean;
        if (str_starts_with($clean, '<~')) {
            $clean = substr($clean, 2);
        }
        $out = '';
        $tuple = [];
        $len = strlen($clean);
        for ($i = 0; $i < $len; $i++) {
            $ch = $clean[$i];
            if ($ch === 'z' && $tuple === []) {
                $out .= "\0\0\0\0";
                continue;
            }
            $code = ord($ch);
            if ($code < 33 || $code > 117) {
                continue;
            }
            $tuple[] = $code - 33;
            if (count($tuple) === 5) {
                $val = ((($tuple[0] * 85 + $tuple[1]) * 85 + $tuple[2]) * 85 + $tuple[3]) * 85 + $tuple[4];
                $out .= pack('N', $val);
                $tuple = [];
            }
        }
        if ($tuple !== []) {
            $count = count($tuple);
            while (count($tuple) < 5) {
                $tuple[] = 84;
            }
            $val = ((($tuple[0] * 85 + $tuple[1]) * 85 + $tuple[2]) * 85 + $tuple[3]) * 85 + $tuple[4];
            $bytes = pack('N', $val);
            $out .= substr($bytes, 0, max(1, $count - 1));
        }

        return $out;
    }

    private function decodeRunLength(string $data): string
    {
        $out = '';
        $len = strlen($data);
        $i = 0;
        while ($i < $len) {
            $b = ord($data[$i++]);
            if ($b === 128) {
                break;
            }
            if ($b < 128) {
                $cnt = $b + 1;
                $out .= substr($data, $i, $cnt);
                $i += $cnt;
            } else {
                $cnt = 257 - $b;
                if ($i < $len) {
                    $out .= str_repeat($data[$i], $cnt);
                    $i++;
                }
            }
        }

        return $out;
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
        if (preg_match('/^((\d+\s+\d+\s*)+)/', ltrim($decoded), $headerMatch)) {
            $pairs = preg_split('/\s+/', trim($headerMatch[1])) ?: [];
            $trimmedDecoded = ltrim($decoded);
            $contentStart = strlen($headerMatch[0]);
            $body = substr($trimmedDecoded, $contentStart);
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
     * Build individual ToUnicode CMap tables keyed by stream object ID (preventing cross-font CID collisions)
     * plus a merged fallback map.
     *
     * @param array<int|string, string> $objects
     * @param array<int|string, array{decoded: string, dict: string, is_cmap: bool, is_objstm: bool, is_asset: bool}> $streams
     * @return array{by_obj: array<int|string, array<string, string>>, merged: array<string, string>}
     */
    private function buildFontCMaps(array $objects, array $streams): array
    {
        $byObj = [];
        $merged = [];

        foreach ($streams as $objId => $info) {
            if (! $info['is_cmap']) {
                continue;
            }
            $table = $this->parseSingleCMap($info['decoded']);
            if ($table !== []) {
                $byObj[$objId] = $table;
                foreach ($table as $k => $v) {
                    if (! isset($merged[$k])) {
                        $merged[$k] = $v;
                    }
                }
            }
        }

        // Also resolve Font -> Encoding Differences maps as auxiliary tables when ToUnicode is absent
        foreach ($objects as $objId => $objBody) {
            if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/i', $objBody, $tuMatch)) {
                $cmapStreamId = (int) $tuMatch[1];
                if (isset($byObj[$cmapStreamId])) {
                    $byObj['font_' . $objId] = $byObj[$cmapStreamId];
                }
            }
        }

        return ['by_obj' => $byObj, 'merged' => $merged];
    }

    /**
     * @return array<string, string>
     */
    private function parseSingleCMap(string $decoded): array
    {
        $cmap = [];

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
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $ranges, PREG_SET_ORDER)) {
                    foreach ($ranges as $r) {
                        $start = hexdec($r[1]);
                        $end = hexdec($r[2]);
                        $target = hexdec($r[3]);
                        $srcWidth = strlen($r[1]);
                        $dstWidth = max(2, strlen($r[3]));
                        if ($end >= $start && ($end - $start) <= 1024) {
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

        return $cmap;
    }

    /**
     * Map font aliases (/F1, /TT0, /C0_0) visible inside a Page/Resources/XObject block
     * directly to their own ToUnicode CMap table.
     *
     * @param array<int|string, string> $objects
     * @param array<int|string, array<string, string>> $cmapsByObj
     * @return array<string, array<string, string>>
     */
    private function resolveFontMapForResources(string $resourceContext, array $objects, array $cmapsByObj): array
    {
        $fontMap = [];
        $candidateTexts = [$resourceContext];

        // Resolve indirect /Resources N 0 R
        if (preg_match('/\/Resources\s+(\d+)\s+\d+\s+R/i', $resourceContext, $resRef)) {
            $resObjId = (int) $resRef[1];
            if (isset($objects[$resObjId])) {
                $candidateTexts[] = $objects[$resObjId];
            }
        }

        // Resolve indirect /Font N 0 R inside resource blocks
        foreach ($candidateTexts as $txt) {
            if (preg_match('/\/Font\s+(\d+)\s+\d+\s+R/i', $txt, $fontRef)) {
                $fontDictId = (int) $fontRef[1];
                if (isset($objects[$fontDictId])) {
                    $candidateTexts[] = $objects[$fontDictId];
                }
            }
        }

        foreach ($candidateTexts as $txt) {
            if (preg_match_all('/\/([A-Za-z0-9_.\-+]+)\s+(\d+)\s+\d+\s+R/', $txt, $pairs, PREG_SET_ORDER)) {
                foreach ($pairs as $p) {
                    $alias = $p[1];
                    $targetId = (int) $p[2];
                    if (isset($cmapsByObj['font_' . $targetId])) {
                        $fontMap[$alias] = $cmapsByObj['font_' . $targetId];
                    } elseif (isset($objects[$targetId]) && preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/i', $objects[$targetId], $tu)) {
                        $tuId = (int) $tu[1];
                        if (isset($cmapsByObj[$tuId])) {
                            $fontMap[$alias] = $cmapsByObj[$tuId];
                        }
                    } elseif (isset($objects[$targetId]) && preg_match('/\/Type\s*\/Font\b/i', $objects[$targetId])) {
                        $fontMap[$alias] = [];
                    }
                }
            }
        }

        return $fontMap;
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
     * Resolve ordered Page entries including direct /Contents and referenced Form XObjects (/Do).
     *
     * @param array<int|string, string> $objects
     * @param array<int|string, array<string, mixed>> $streams
     * @return array<int, array{resources: string, stream_ids: array<int, int>}>
     */
    private function resolvePageEntries(array $objects, array $streams): array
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

            // Inherit /Resources from parent /Pages node if Page omits /Resources
            $resourceContext = $body;
            if (preg_match('/\/Parent\s+(\d+)\s+\d+\s+R/i', $body, $parMatch)) {
                $parentId = (int) $parMatch[1];
                if (isset($objects[$parentId])) {
                    $resourceContext .= "\n" . $objects[$parentId];
                }
            }

            // Also include any /Subtype /Form XObjects referenced by /XObject in resources or invoked via /Alias Do
            $expandedIds = [];
            foreach ($contentIds as $cid) {
                if (isset($streams[$cid])) {
                    $expandedIds[] = $cid;
                    $decodedContent = (string) ($streams[$cid]['decoded'] ?? '');
                    if (preg_match_all('/\/([A-Za-z0-9_.\-+]+)\s+Do\b/', $decodedContent, $doMatches)) {
                        $xobjIds = $this->findXObjectStreamIds($resourceContext, $objects, $doMatches[1]);
                        foreach ($xobjIds as $xid) {
                            if (isset($streams[$xid]) && ! in_array($xid, $expandedIds, true)) {
                                $expandedIds[] = $xid;
                            }
                        }
                    }
                }
            }

            if ($expandedIds !== []) {
                $result[] = [
                    'resources' => $resourceContext,
                    'stream_ids' => $expandedIds,
                ];
            }
        }

        return $result;
    }

    /**
     * @param array<int|string, string> $objects
     * @param array<int, string> $aliases
     * @return array<int, int>
     */
    private function findXObjectStreamIds(string $resourceContext, array $objects, array $aliases): array
    {
        $searchTexts = [$resourceContext];
        if (preg_match('/\/Resources\s+(\d+)\s+\d+\s+R/i', $resourceContext, $rm) && isset($objects[(int) $rm[1]])) {
            $searchTexts[] = $objects[(int) $rm[1]];
        }
        foreach ($searchTexts as $txt) {
            if (preg_match('/\/XObject\s+(\d+)\s+\d+\s+R/i', $txt, $xm) && isset($objects[(int) $xm[1]])) {
                $searchTexts[] = $objects[(int) $xm[1]];
            }
        }

        $ids = [];
        $wanted = array_flip($aliases);
        foreach ($searchTexts as $txt) {
            if (preg_match_all('/\/([A-Za-z0-9_.\-+]+)\s+(\d+)\s+\d+\s+R/', $txt, $pairs, PREG_SET_ORDER)) {
                foreach ($pairs as $p) {
                    if (isset($wanted[$p[1]])) {
                        $targetId = (int) $p[2];
                        if (isset($objects[$targetId]) && preg_match('/\/Subtype\s*\/Form\b/i', $objects[$targetId])) {
                            $ids[] = $targetId;
                        }
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Extract text runs from a PDF content stream (BT..ET) handling per-font Tf switches,
     * coordinate-aware Td/TD/Tm word joins vs line breaks, TJ kerning arrays, literals, and CMap/UTF-16BE hex strings.
     *
     * @param array<string, array<string, string>> $fontCmaps
     * @param array<string, string> $fallbackCmap
     * @return array<int, string>
     */
    private function extractTextChunksFromContentStream(string $stream, array $fontCmaps, array $fallbackCmap): array
    {
        if (! str_contains($stream, 'BT') || ! str_contains($stream, 'ET')) {
            return [];
        }

        $lines = [];
        if (! preg_match_all('/BT\b(.*?)\bET/s', $stream, $btMatches)) {
            return [];
        }

        $currentFont = '';
        foreach ($btMatches[1] as $block) {
            $tokenPattern = '/(\/[A-Za-z0-9_.\-+]+\s+-?\d+(?:\.\d+)?\s+Tf\b|\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]+>|\[(?:[^\[\]]*)\]\s*TJ|-?\d+(?:\.\d+)?|\bT[dDm]\b|T\*|[\'"])/s';
            if (! preg_match_all($tokenPattern, $block, $tokens)) {
                continue;
            }

            $lineBuffer = '';
            $numericArgs = [];
            $lastTmY = null;
            $lastTmX = null;

            foreach ($tokens[1] as $tok) {
                $trimmedTok = trim($tok);
                if ($trimmedTok === '') {
                    continue;
                }

                // Track active font switch: e.g. /F1 12 Tf
                if (preg_match('/^\/([A-Za-z0-9_.\-+]+)\s+-?\d+(?:\.\d+)?\s+Tf\b$/', $trimmedTok, $fm)) {
                    $currentFont = $fm[1];
                    $numericArgs = [];
                    continue;
                }

                if (is_numeric($trimmedTok)) {
                    $numericArgs[] = (float) $trimmedTok;
                    continue;
                }

                // T* / ' / " always denote an explicit newline
                if ($trimmedTok === 'T*' || $trimmedTok === "'" || $trimmedTok === '"') {
                    if (trim($lineBuffer) !== '') {
                        $lines[] = trim($lineBuffer);
                        $lineBuffer = '';
                    }
                    $numericArgs = [];
                    continue;
                }

                // dx dy Td / TD: small vertical change (< 2pt) means same visual line (e.g. Word/Canva horizontal word move!)
                if ($trimmedTok === 'Td' || $trimmedTok === 'TD') {
                    $argCount = count($numericArgs);
                    $dx = $argCount >= 2 ? $numericArgs[$argCount - 2] : 0.0;
                    $dy = $argCount >= 1 ? $numericArgs[$argCount - 1] : 0.0;
                    $numericArgs = [];

                    if (abs($dy) < 2.0) {
                        if ($lineBuffer !== '' && ! str_ends_with($lineBuffer, ' ') && abs($dx) > 1.5) {
                            $lineBuffer .= ' ';
                        }
                    } elseif (trim($lineBuffer) !== '') {
                        $lines[] = trim($lineBuffer);
                        $lineBuffer = '';
                    }
                    continue;
                }

                // a b c d x y Tm: keep words on same line when y delta < 2pt
                if ($trimmedTok === 'Tm') {
                    $argCount = count($numericArgs);
                    $x = $argCount >= 2 ? $numericArgs[$argCount - 2] : 0.0;
                    $y = $argCount >= 1 ? $numericArgs[$argCount - 1] : 0.0;
                    $numericArgs = [];

                    if ($lastTmY !== null && abs($y - $lastTmY) < 2.0) {
                        if ($lineBuffer !== '' && ! str_ends_with($lineBuffer, ' ') && $lastTmX !== null && ($x - $lastTmX) > 1.5) {
                            $lineBuffer .= ' ';
                        }
                    } elseif (trim($lineBuffer) !== '') {
                        $lines[] = trim($lineBuffer);
                        $lineBuffer = '';
                    }
                    $lastTmX = $x;
                    $lastTmY = $y;
                    continue;
                }

                $numericArgs = [];
                $activeCmap = ($currentFont !== '' && isset($fontCmaps[$currentFont]))
                    ? $fontCmaps[$currentFont]
                    : $fallbackCmap;

                // TJ array: [(A) 10 (B) -180 (C)] TJ
                if (str_starts_with($trimmedTok, '[') && preg_match('/TJ$/', $trimmedTok)) {
                    $inner = substr($trimmedTok, 1, strrpos($trimmedTok, ']') - 1);
                    if (preg_match_all('/(\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]+>|-?\d+(?:\.\d+)?)/s', $inner, $subTokens)) {
                        foreach ($subTokens[1] as $sub) {
                            if (str_starts_with($sub, '(')) {
                                $lineBuffer .= $this->decodeLiteralString($sub, $activeCmap);
                            } elseif (str_starts_with($sub, '<')) {
                                $lineBuffer .= $this->decodeHexString($sub, $activeCmap);
                            } elseif (is_numeric($sub) && (float) $sub <= -85.0) {
                                if ($lineBuffer !== '' && ! str_ends_with($lineBuffer, ' ')) {
                                    $lineBuffer .= ' ';
                                }
                            }
                        }
                    }
                    continue;
                }

                if (str_starts_with($trimmedTok, '(')) {
                    $lineBuffer .= $this->decodeLiteralString($trimmedTok, $activeCmap);
                    continue;
                }

                if (str_starts_with($trimmedTok, '<')) {
                    $lineBuffer .= $this->decodeHexString($trimmedTok, $activeCmap);
                }
            }

            if (trim($lineBuffer) !== '') {
                $lines[] = trim($lineBuffer);
            }
        }

        return $lines;
    }

    /**
     * @param array<string, string> $cmap
     */
    private function decodeLiteralString(string $literalToken, array $cmap = []): string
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

        // If binary literal is Identity-H CID glyphs covered by 4-hex ToUnicode CMap
        if ($cmap !== [] && strlen($inner) >= 2 && (strlen($inner) % 2) === 0 && ! preg_match('/^[A-Za-z0-9 .,;:?!()\[\]\'"\-]+$/', $inner)) {
            $upperHex = strtoupper(bin2hex($inner));
            $mapped = '';
            $hits = 0;
            $steps = intdiv(strlen($upperHex), 4);
            for ($i = 0; $i + 4 <= strlen($upperHex); $i += 4) {
                $tok = substr($upperHex, $i, 4);
                if (isset($cmap[$tok])) {
                    $mapped .= $cmap[$tok];
                    $hits++;
                }
            }
            if ($hits > 0 && $hits >= max(1, (int) floor($steps * 0.5))) {
                return $mapped;
            }
        }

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

        if (str_starts_with($upper, 'FEFF') && strlen($upper) > 4) {
            $utf8 = $this->hexToUtf8(substr($upper, 4));
            if ($utf8 !== '') {
                return $utf8;
            }
        }

        if ($cmap !== []) {
            $out = '';
            $step = (strlen($upper) >= 4 && isset($cmap[substr($upper, 0, 4)])) ? 4 : (isset($cmap[substr($upper, 0, 2)]) ? 2 : 0);
            if ($step === 0 && (strlen($upper) % 4) === 0) {
                for ($probe = 0; $probe < min(strlen($upper), 24); $probe += 4) {
                    if (isset($cmap[substr($upper, $probe, 4)])) {
                        $step = 4;
                        break;
                    }
                }
            }
            if ($step === 0 && (strlen($upper) % 2) === 0) {
                for ($probe = 0; $probe < min(strlen($upper), 12); $probe += 2) {
                    if (isset($cmap[substr($upper, $probe, 2)])) {
                        $step = 2;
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

        if (strlen($upper) >= 4 && (strlen($upper) % 4) === 0) {
            $nullHighCount = preg_match_all('/00[2-7][0-9A-F]/', $upper);
            if ($nullHighCount > 0) {
                $ascii16 = $this->hexToUtf8($upper);
                if ($ascii16 !== '' && preg_match('/^[ -~\r\n]+$/', $ascii16)) {
                    return $ascii16;
                }
            }
        }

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
     * @param array<int|string, string> $objects
     * @param array<int|string, array{decoded: string, dict: string, is_cmap: bool, is_objstm: bool, is_asset: bool}> $streams
     * @return array<int, string>
     */
    private function extractEmbeddedUrls(string $pdfBinary, array $objects, array $streams): array
    {
        $urls = $this->findUrlsInText($pdfBinary);
        foreach ($objects as $objBody) {
            if (str_contains($objBody, 'http')) {
                $urls = array_merge($urls, $this->findUrlsInText($objBody));
            }
        }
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
        if (preg_match_all('/\/URI\s*\((https?:\/\/[^)\s]+)\)/i', $text, $uriMatches)) {
            foreach ($uriMatches[1] as $raw) {
                $clean = $this->sanitizeUrlCandidate($raw);
                if ($clean !== null) {
                    $found[] = $clean;
                }
            }
        }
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
        if ($clean === '' || str_contains($clean, '...') || preg_match('/\/\.\./', $clean)) {
            return null;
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

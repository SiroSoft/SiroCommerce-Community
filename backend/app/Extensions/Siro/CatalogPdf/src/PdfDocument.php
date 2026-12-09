<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CatalogPdf;

/**
 * Original, dependency-free PDF 1.4 writer for the catalog plugin.
 *
 * Why hand-rolled: the repo has no PDF library (no dompdf/mpdf/tcpdf in
 * composer.json) and the production image has no GD/intl/wkhtmltopdf,
 * so "HTML + external tool" is not available at runtime either. This
 * writer covers exactly what a product catalog needs:
 *
 *  - A4 pages, text with an embedded TrueType font (CIDFontType2,
 *    Identity-H, ToUnicode map so text stays searchable/copyable and
 *    Vietnamese diacritics render correctly),
 *  - filled/stroked rectangles and lines,
 *  - JPEG images embedded as-is (DCTDecode) and PNG images decoded in
 *    pure PHP (zlib inflate + unfilter, alpha kept as an SMask),
 *  - document outline (bookmarks) and info metadata.
 *
 * Coordinates are points with the origin at the TOP-left of the page
 * (y grows downward), converted to PDF space when emitting operators.
 * Glyphs the font lacks are drawn as '?' and counted, never silently
 * dropped, so the caller can report them.
 */
final class PdfDocument
{
    public const PAGE_WIDTH = 595.28;   // A4
    public const PAGE_HEIGHT = 841.89;  // A4

    /** @var array<string, TrueTypeFont> */
    private array $fonts = [];

    /** @var array<string, array<int, int>> font key => glyph id => codepoint */
    private array $usedGlyphs = [];

    /** @var list<array{ops: list<string>, images: array<string, int>}> */
    private array $pages = [];

    /** @var array<string, array{dict: string, stream: string, width: int, height: int, smask: array{dict: string, stream: string}|null}> image key => object payload */
    private array $images = [];

    /** @var list<array{title: string, page: int}> */
    private array $outline = [];

    private int $missingGlyphs = 0;

    /** Distinct embedded image streams are capped so a catalog of
     *  max-size images cannot exhaust memory/output. */
    private const MAX_TOTAL_IMAGE_BYTES = 67_108_864; // 64 MiB

    private int $imageBytes = 0;

    public function addFont(string $key, TrueTypeFont $font): void
    {
        $this->fonts[$key] = $font;
        $this->usedGlyphs[$key] = [];
    }

    public function font(string $key): TrueTypeFont
    {
        return $this->fonts[$key]
            ?? throw new \InvalidArgumentException('Unknown PDF font: ' . $key);
    }

    public function newPage(): int
    {
        $this->pages[] = ['ops' => [], 'images' => []];
        return count($this->pages) - 1;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function missingGlyphs(): int
    {
        return $this->missingGlyphs;
    }

    public function addOutline(string $title, int $page): void
    {
        $this->outline[] = ['title' => $title, 'page' => $page];
    }

    /**
     * Draw one line of text; $y is the baseline from the page top.
     * Returns the drawn width in points.
     */
    public function text(int $page, float $x, float $y, string $fontKey, float $size, string $text, string $color = '1a1a1a'): float
    {
        $font = $this->font($fontKey);
        $hex = '';
        foreach (TrueTypeFont::codepoints($text) as $codepoint) {
            $gid = $font->glyphId($codepoint);
            if (($gid === 0 || $gid > 0xFFFF) && $codepoint !== 0x20) {
                $this->missingGlyphs++;
                $codepoint = 0x3F; // '?'
                $gid = $font->glyphId($codepoint);
            }
            $this->usedGlyphs[$fontKey][$gid] = $codepoint;
            $hex .= sprintf('%04X', $gid);
        }
        if ($hex === '') {
            return 0.0;
        }
        [$r, $g, $b] = self::rgb($color);
        $this->pages[$page]['ops'][] = sprintf(
            'BT /F%s %.2F Tf %.3F %.3F %.3F rg %.2F %.2F Td <%s> Tj ET',
            $fontKey,
            $size,
            $r,
            $g,
            $b,
            $x,
            self::PAGE_HEIGHT - $y,
            $hex,
        );
        return $font->textWidth($text, $size);
    }

    public function textWidth(string $fontKey, float $size, string $text): float
    {
        return $this->font($fontKey)->textWidth($text, $size);
    }

    /**
     * Word-wrap text to a width. CJK characters may break anywhere;
     * overlong words are hard-split. Returns at most $maxLines lines,
     * ellipsizing the last one when content was cut.
     *
     * @return list<string>
     */
    public function wrap(string $fontKey, float $size, string $text, float $width, int $maxLines = 0): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return [];
        }
        /** @var list<array{string, bool}> $tokens [text, spaceBefore] */
        $tokens = [];
        foreach (explode(' ', $text) as $wordIndex => $word) {
            // Split CJK runs into single-character tokens so they can wrap;
            // only the first token of a word carries a space before it, so
            // CJK text never gains spurious spaces between characters.
            $buffer = '';
            $first = true;
            foreach (TrueTypeFont::codepoints($word) as $codepoint) {
                $char = mb_chr($codepoint, 'UTF-8');
                if (self::isCjk($codepoint)) {
                    if ($buffer !== '') {
                        $tokens[] = [$buffer, $wordIndex > 0 && $first];
                        $buffer = '';
                        $first = false;
                    }
                    $tokens[] = [$char, $wordIndex > 0 && $first];
                    $first = false;
                } else {
                    $buffer .= $char;
                }
            }
            if ($buffer !== '') {
                $tokens[] = [$buffer, $wordIndex > 0 && $first];
            }
        }

        $spaceWidth = $this->textWidth($fontKey, $size, ' ');
        $lines = [];
        $line = '';
        $lineWidth = 0.0;
        foreach ($tokens as [$token, $spaceBefore]) {
            // Once maxLines complete lines exist and more content remains,
            // the result is known: slice + ellipsize without scanning a
            // potentially huge remainder (long descriptions).
            if ($maxLines > 0 && count($lines) >= $maxLines) {
                return $this->ellipsize($fontKey, $size, $lines, $width, $maxLines);
            }
            $tokenWidth = $this->textWidth($fontKey, $size, $token);
            $joiner = $line !== '' && $spaceBefore ? ' ' : '';
            $candidateWidth = $lineWidth + ($joiner !== '' ? $spaceWidth : 0.0) + $tokenWidth;
            if ($line === '' || $candidateWidth <= $width) {
                if ($line !== '' || $tokenWidth <= $width) {
                    $line .= $joiner . $token;
                    $lineWidth = $line === $token ? $tokenWidth : $candidateWidth;
                    continue;
                }
            }
            if ($line !== '') {
                $lines[] = $line;
                $line = '';
                $lineWidth = 0.0;
                if ($maxLines > 0 && count($lines) >= $maxLines) {
                    return $this->ellipsize($fontKey, $size, $lines, $width, $maxLines);
                }
            }
            // Hard-split a token wider than the whole column.
            while ($this->textWidth($fontKey, $size, $token) > $width && mb_strlen($token, 'UTF-8') > 1) {
                $cut = $this->fitPrefix($fontKey, $size, $token, $width);
                $lines[] = $cut;
                $token = mb_substr($token, mb_strlen($cut, 'UTF-8'), null, 'UTF-8');
                if ($maxLines > 0 && count($lines) >= $maxLines) {
                    return $this->ellipsize($fontKey, $size, $lines, $width, $maxLines);
                }
            }
            $line = $token;
            $lineWidth = $this->textWidth($fontKey, $size, $token);
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        if ($maxLines > 0 && count($lines) > $maxLines) {
            return $this->ellipsize($fontKey, $size, $lines, $width, $maxLines);
        }
        return $lines;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function ellipsize(string $fontKey, float $size, array $lines, float $width, int $maxLines): array
    {
        $lines = array_slice($lines, 0, $maxLines);
        $last = $lines[$maxLines - 1] ?? '';
        while ($last !== '' && $this->textWidth($fontKey, $size, $last . '…') > $width) {
            $last = mb_substr($last, 0, -1, 'UTF-8');
        }
        $lines[$maxLines - 1] = rtrim($last) . '…';
        return array_values($lines);
    }

    private function fitPrefix(string $fontKey, float $size, string $text, float $width): string
    {
        $length = mb_strlen($text, 'UTF-8');
        $low = 1;
        $high = $length;
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($this->textWidth($fontKey, $size, mb_substr($text, 0, $mid, 'UTF-8')) <= $width) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }
        return mb_substr($text, 0, $low, 'UTF-8');
    }

    private static function isCjk(int $codepoint): bool
    {
        return ($codepoint >= 0x3040 && $codepoint <= 0x30FF)   // hiragana/katakana
            || ($codepoint >= 0x3400 && $codepoint <= 0x9FFF)   // CJK unified
            || ($codepoint >= 0xF900 && $codepoint <= 0xFAFF);  // compatibility
    }

    public function rect(int $page, float $x, float $y, float $width, float $height, ?string $fill = null, ?string $stroke = null, float $lineWidth = 0.7): void
    {
        $ops = [];
        if ($fill !== null) {
            [$r, $g, $b] = self::rgb($fill);
            $ops[] = sprintf('%.3F %.3F %.3F rg', $r, $g, $b);
        }
        if ($stroke !== null) {
            [$r, $g, $b] = self::rgb($stroke);
            $ops[] = sprintf('%.3F %.3F %.3F RG %.2F w', $r, $g, $b, $lineWidth);
        }
        $paint = $fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S');
        $ops[] = sprintf(
            '%.2F %.2F %.2F %.2F re %s',
            $x,
            self::PAGE_HEIGHT - $y - $height,
            $width,
            $height,
            $paint,
        );
        $this->pages[$page]['ops'][] = implode(' ', $ops);
    }

    public function line(int $page, float $x1, float $y1, float $x2, float $y2, string $color = 'cccccc', float $lineWidth = 0.7): void
    {
        [$r, $g, $b] = self::rgb($color);
        $this->pages[$page]['ops'][] = sprintf(
            '%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S',
            $r,
            $g,
            $b,
            $lineWidth,
            $x1,
            self::PAGE_HEIGHT - $y1,
            $x2,
            self::PAGE_HEIGHT - $y2,
        );
    }

    /**
     * Embed a JPEG/PNG byte string and draw it fitted (contain, centred)
     * into the box. Returns false when the bytes are not a supported
     * image, so the caller can draw a placeholder instead.
     */
    public function image(int $page, float $x, float $y, float $width, float $height, string $bytes): bool
    {
        $key = hash('sha256', $bytes);
        $decoded = $this->images[$key] ?? self::decodeImage($bytes);
        if ($decoded === null) {
            return false;
        }
        if (!isset($this->images[$key])) {
            $streamBytes = strlen($decoded['stream'])
                + ($decoded['smask'] !== null ? strlen($decoded['smask']['stream']) : 0);
            if ($this->imageBytes + $streamBytes > self::MAX_TOTAL_IMAGE_BYTES) {
                return false;
            }
            $this->imageBytes += $streamBytes;
            $this->images[$key] = $decoded;
        }
        $this->pages[$page]['images'][$key] = 0; // object number resolved at build
        $scale = min($width / $decoded['width'], $height / $decoded['height']);
        $drawWidth = $decoded['width'] * $scale;
        $drawHeight = $decoded['height'] * $scale;
        $drawX = $x + ($width - $drawWidth) / 2;
        $drawY = $y + ($height - $drawHeight) / 2;
        $this->pages[$page]['ops'][] = sprintf(
            'q %.2F 0 0 %.2F %.2F %.2F cm /Im%s Do Q',
            $drawWidth,
            $drawHeight,
            $drawX,
            self::PAGE_HEIGHT - $drawY - $drawHeight,
            substr($key, 0, 12),
        );
        return true;
    }

    /**
     * @return array{dict: string, stream: string, width: int, height: int, smask: array{dict: string, stream: string}|null}|null
     */
    private static function decodeImage(string $bytes): ?array
    {
        if (str_starts_with($bytes, "\xFF\xD8")) {
            return self::decodeJpeg($bytes);
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return self::decodePng($bytes);
        }
        return null;
    }

    /** @return array{dict: string, stream: string, width: int, height: int, smask: null}|null */
    private static function decodeJpeg(string $bytes): ?array
    {
        $length = strlen($bytes);
        $offset = 2;
        while ($offset + 4 <= $length) {
            if ($bytes[$offset] !== "\xFF") {
                return null;
            }
            $marker = ord($bytes[$offset + 1]);
            if ($marker === 0xD9 || $marker === 0xDA) {
                break; // EOI / SOS before any SOF: not usable
            }
            $segmentLength = (ord($bytes[$offset + 2]) << 8) | ord($bytes[$offset + 3]);
            if ($segmentLength < 2 || $offset + 2 + $segmentLength > $length) {
                return null;
            }
            if (in_array($marker, [0xC0, 0xC1, 0xC2], true)) {
                if ($segmentLength < 8) {
                    return null;
                }
                $height = (ord($bytes[$offset + 5]) << 8) | ord($bytes[$offset + 6]);
                $width = (ord($bytes[$offset + 7]) << 8) | ord($bytes[$offset + 8]);
                $components = ord($bytes[$offset + 9]);
                if ($width <= 0 || $height <= 0 || $width > 8000 || $height > 8000) {
                    return null;
                }
                $colorSpace = match ($components) {
                    1 => '/DeviceGray',
                    3 => '/DeviceRGB',
                    4 => '/DeviceCMYK',
                    default => null,
                };
                if ($colorSpace === null) {
                    return null;
                }
                $decode = $components === 4 ? ' /Decode [1 0 1 0 1 0 1 0]' : '';
                return [
                    'dict' => sprintf(
                        '/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8 /Filter /DCTDecode%s',
                        $width,
                        $height,
                        $colorSpace,
                        $decode,
                    ),
                    'stream' => $bytes,
                    'width' => $width,
                    'height' => $height,
                    'smask' => null,
                ];
            }
            $offset += 2 + $segmentLength;
        }
        return null;
    }

    /**
     * Pure-PHP PNG decode: 8-bit gray/RGB/palette/gray+alpha/RGBA and
     * palette bit depths 1/2/4/8, non-interlaced. Interlaced (Adam7),
     * 16-bit and tRNS-transparency PNGs return null (placeholder).
     *
     * @return array{dict: string, stream: string, width: int, height: int, smask: array{dict: string, stream: string}|null}|null
     */
    private static function decodePng(string $bytes): ?array
    {
        $length = strlen($bytes);
        $offset = 8;
        $width = 0;
        $height = 0;
        $bitDepth = 0;
        $colorType = -1;
        $interlace = 0;
        $palette = '';
        $idat = '';
        while ($offset + 8 <= $length) {
            $chunkLength = unpack('N', substr($bytes, $offset, 4));
            $chunkLength = is_array($chunkLength) && is_int($chunkLength[1] ?? null) ? $chunkLength[1] : -1;
            $type = substr($bytes, $offset + 4, 4);
            if ($chunkLength < 0 || $offset + 12 + $chunkLength > $length) {
                return null;
            }
            $data = substr($bytes, $offset + 8, $chunkLength);
            if ($type === 'IHDR' && $chunkLength >= 13) {
                $w = unpack('N', substr($data, 0, 4));
                $h = unpack('N', substr($data, 4, 4));
                $width = is_array($w) && is_int($w[1] ?? null) ? $w[1] : 0;
                $height = is_array($h) && is_int($h[1] ?? null) ? $h[1] : 0;
                $bitDepth = ord($data[8]);
                $colorType = ord($data[9]);
                $interlace = ord($data[12]);
            } elseif ($type === 'PLTE') {
                $palette = $data;
            } elseif ($type === 'IDAT') {
                $idat .= $data;
            } elseif ($type === 'IEND') {
                break;
            }
            $offset += 12 + $chunkLength;
        }
        if ($width <= 0 || $height <= 0 || $width > 4000 || $height > 4000
            || $height > intdiv(16_000_000, $width) || $interlace !== 0 || $idat === '') {
            return null;
        }
        $channels = match ($colorType) {
            0 => 1,
            2 => 3,
            3 => 1,
            4 => 2,
            6 => 4,
            default => 0,
        };
        if ($channels === 0 || ($colorType !== 3 && $bitDepth !== 8)
            || ($colorType === 3 && !in_array($bitDepth, [1, 2, 4, 8], true))) {
            return null;
        }
        $bitsPerPixel = $channels * $bitDepth;
        $rowBytes = intdiv($width * $bitsPerPixel + 7, 8);
        // Cap inflation at the exact expected size (+1 to detect excess):
        // a small crafted IDAT must not expand into gigabytes.
        $expectedRaw = ($rowBytes + 1) * $height;
        $raw = @gzuncompress($idat, $expectedRaw + 1);
        if ($raw === false || strlen($raw) > $expectedRaw) {
            return null;
        }
        $filterBpp = max(1, intdiv($bitsPerPixel, 8));
        if (strlen($raw) < ($rowBytes + 1) * $height) {
            return null;
        }

        $rows = [];
        $previous = str_repeat("\0", $rowBytes);
        $position = 0;
        for ($y = 0; $y < $height; $y++) {
            $filter = ord($raw[$position]);
            $row = substr($raw, $position + 1, $rowBytes);
            $position += 1 + $rowBytes;
            $out = '';
            for ($i = 0; $i < $rowBytes; $i++) {
                $left = $i >= $filterBpp ? ord($out[$i - $filterBpp]) : 0;
                $up = ord($previous[$i]);
                $upLeft = $i >= $filterBpp ? ord($previous[$i - $filterBpp]) : 0;
                $value = ord($row[$i]);
                $reconstructed = match ($filter) {
                    0 => $value,
                    1 => $value + $left,
                    2 => $value + $up,
                    3 => $value + intdiv($left + $up, 2),
                    4 => $value + self::paeth($left, $up, $upLeft),
                    default => -1,
                };
                if ($reconstructed < 0) {
                    return null;
                }
                $out .= chr($reconstructed & 0xFF);
            }
            $rows[] = $out;
            $previous = $out;
        }

        $rgb = '';
        $alpha = '';
        $hasAlpha = $colorType === 4 || $colorType === 6;
        foreach ($rows as $row) {
            for ($x = 0; $x < $width; $x++) {
                if ($colorType === 3) {
                    $index = self::paletteIndex($row, $x, $bitDepth);
                    $paletteOffset = $index * 3;
                    $rgb .= $paletteOffset + 3 <= strlen($palette)
                        ? substr($palette, $paletteOffset, 3)
                        : "\xFF\xFF\xFF";
                } elseif ($colorType === 0) {
                    $gray = $row[$x];
                    $rgb .= $gray . $gray . $gray;
                } elseif ($colorType === 2) {
                    $rgb .= substr($row, $x * 3, 3);
                } elseif ($colorType === 4) {
                    $gray = $row[$x * 2];
                    $rgb .= $gray . $gray . $gray;
                    $alpha .= $row[$x * 2 + 1];
                } else { // 6 RGBA
                    $rgb .= substr($row, $x * 4, 3);
                    $alpha .= $row[$x * 4 + 3];
                }
            }
        }

        $smask = null;
        if ($hasAlpha && strspn($alpha, "\xFF") !== strlen($alpha)) {
            $smask = [
                'dict' => sprintf(
                    '/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode',
                    $width,
                    $height,
                ),
                'stream' => (string) gzcompress($alpha, 6),
            ];
        }
        return [
            'dict' => sprintf(
                '/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode',
                $width,
                $height,
            ),
            'stream' => (string) gzcompress($rgb, 6),
            'width' => $width,
            'height' => $height,
            'smask' => $smask,
        ];
    }

    private static function paletteIndex(string $row, int $x, int $bitDepth): int
    {
        if ($bitDepth === 8) {
            return ord($row[$x]);
        }
        $perByte = intdiv(8, $bitDepth);
        $byte = ord($row[intdiv($x, $perByte)]);
        $shift = 8 - $bitDepth * (($x % $perByte) + 1);
        return ($byte >> $shift) & ((1 << $bitDepth) - 1);
    }

    private static function paeth(int $left, int $up, int $upLeft): int
    {
        $p = $left + $up - $upLeft;
        $pa = abs($p - $left);
        $pb = abs($p - $up);
        $pc = abs($p - $upLeft);
        return $pa <= $pb && $pa <= $pc ? $left : ($pb <= $pc ? $up : $upLeft);
    }

    /** @return array{float, float, float} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (preg_match('/^[0-9a-fA-F]{6}$/', $hex) !== 1) {
            $hex = '1a1a1a';
        }
        return [
            hexdec(substr($hex, 0, 2)) / 255,
            hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255,
        ];
    }

    private static function pdfString(string $text): string
    {
        // UTF-16BE with BOM so non-ASCII titles/outlines survive.
        $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
        return '<FEFF' . strtoupper(bin2hex($utf16)) . '>';
    }

    public function build(string $title, string $author = ''): string
    {
        if ($this->pages === []) {
            $this->newPage();
        }
        /** @var list<string> $objects object bodies, index+1 = object number */
        $objects = [];
        $add = static function (string $body) use (&$objects): int {
            $objects[] = $body;
            return count($objects);
        };
        $reserve = static function () use (&$objects): int {
            $objects[] = '';
            return count($objects);
        };

        $catalogId = $reserve();
        $pagesId = $reserve();
        $infoId = $reserve();

        // Fonts: FontFile2 + descriptor + CIDFont + Type0 + ToUnicode.
        $fontObjectIds = [];
        foreach ($this->fonts as $key => $font) {
            $compressed = gzcompress($font->bytes, 6);
            $fontFileId = $add(sprintf(
                "<< /Length %d /Length1 %d /Filter /FlateDecode >>\nstream\n%s\nendstream",
                strlen((string) $compressed),
                strlen($font->bytes),
                (string) $compressed,
            ));
            $scale = 1000 / $font->unitsPerEm;
            $descriptorId = $add(sprintf(
                '<< /Type /FontDescriptor /FontName /%s /Flags 32 /FontBBox [%d %d %d %d] '
                . '/ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV 80 /FontFile2 %d 0 R >>',
                preg_replace('/[^A-Za-z0-9-]/', '', $font->family) ?: 'CatalogFont',
                (int) round($font->bbox[0] * $scale),
                (int) round($font->bbox[1] * $scale),
                (int) round($font->bbox[2] * $scale),
                (int) round($font->bbox[3] * $scale),
                (int) round($font->ascender * $scale),
                (int) round($font->descender * $scale),
                (int) round($font->ascender * $scale * 0.7),
                $fontFileId,
            ));
            $widths = [];
            foreach ($this->usedGlyphs[$key] as $gid => $codepoint) {
                $widths[] = $gid . ' [' . $font->width1000($gid) . ']';
            }
            $cidFontId = $add(sprintf(
                '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s '
                . '/CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> '
                . '/FontDescriptor %d 0 R /CIDToGIDMap /Identity /DW 1000 /W [%s] >>',
                preg_replace('/[^A-Za-z0-9-]/', '', $font->family) ?: 'CatalogFont',
                $descriptorId,
                implode(' ', $widths),
            ));
            $toUnicode = $this->toUnicodeCmap($this->usedGlyphs[$key]);
            $toUnicodeCompressed = (string) gzcompress($toUnicode, 6);
            $toUnicodeId = $add(sprintf(
                "<< /Length %d /Filter /FlateDecode >>\nstream\n%s\nendstream",
                strlen($toUnicodeCompressed),
                $toUnicodeCompressed,
            ));
            $fontObjectIds[$key] = $add(sprintf(
                '<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H '
                . '/DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>',
                preg_replace('/[^A-Za-z0-9-]/', '', $font->family) ?: 'CatalogFont',
                $cidFontId,
                $toUnicodeId,
            ));
        }

        // Images (+ optional SMask each).
        $imageObjectIds = [];
        foreach ($this->images as $key => $image) {
            $smaskRef = '';
            if ($image['smask'] !== null) {
                $smaskId = $add(sprintf(
                    "<< %s /Length %d >>\nstream\n%s\nendstream",
                    $image['smask']['dict'],
                    strlen($image['smask']['stream']),
                    $image['smask']['stream'],
                ));
                $smaskRef = ' /SMask ' . $smaskId . ' 0 R';
            }
            $imageObjectIds[$key] = $add(sprintf(
                "<< %s%s /Length %d >>\nstream\n%s\nendstream",
                $image['dict'],
                $smaskRef,
                strlen($image['stream']),
                $image['stream'],
            ));
        }

        // Pages.
        $fontResources = [];
        foreach ($fontObjectIds as $key => $id) {
            $fontResources[] = '/F' . $key . ' ' . $id . ' 0 R';
        }
        $pageIds = [];
        foreach ($this->pages as $page) {
            $content = (string) gzcompress(implode("\n", $page['ops']), 6);
            $contentId = $add(sprintf(
                "<< /Length %d /Filter /FlateDecode >>\nstream\n%s\nendstream",
                strlen($content),
                $content,
            ));
            $xobjects = [];
            foreach (array_keys($page['images']) as $imageKey) {
                $xobjects[] = '/Im' . substr($imageKey, 0, 12) . ' ' . $imageObjectIds[$imageKey] . ' 0 R';
            }
            $pageIds[] = $add(sprintf(
                '<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2F %.2F] '
                . '/Resources << /Font << %s >> /XObject << %s >> >> /Contents %d 0 R >>',
                $pagesId,
                self::PAGE_WIDTH,
                self::PAGE_HEIGHT,
                implode(' ', $fontResources),
                implode(' ', $xobjects),
                $contentId,
            ));
        }

        // Outline (flat, one entry per category).
        $outlineId = 0;
        if ($this->outline !== []) {
            $outlineId = $reserve();
            $itemIds = [];
            foreach ($this->outline as $entry) {
                $itemIds[] = $reserve();
            }
            $count = count($itemIds);
            foreach ($this->outline as $index => $entry) {
                $pageId = $pageIds[min($entry['page'], count($pageIds) - 1)];
                $prev = $index > 0 ? ' /Prev ' . $itemIds[$index - 1] . ' 0 R' : '';
                $next = $index < $count - 1 ? ' /Next ' . $itemIds[$index + 1] . ' 0 R' : '';
                $objects[$itemIds[$index] - 1] = sprintf(
                    '<< /Title %s /Parent %d 0 R%s%s /Dest [%d 0 R /XYZ 0 %.2F null] >>',
                    self::pdfString($entry['title']),
                    $outlineId,
                    $prev,
                    $next,
                    $pageId,
                    self::PAGE_HEIGHT,
                );
            }
            $objects[$outlineId - 1] = sprintf(
                '<< /Type /Outlines /First %d 0 R /Last %d 0 R /Count %d >>',
                $itemIds[0],
                $itemIds[$count - 1],
                $count,
            );
        }

        $objects[$pagesId - 1] = sprintf(
            '<< /Type /Pages /Kids [%s] /Count %d >>',
            implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageIds)),
            count($pageIds),
        );
        $objects[$catalogId - 1] = '<< /Type /Catalog /Pages ' . $pagesId . ' 0 R'
            . ($outlineId > 0 ? ' /Outlines ' . $outlineId . ' 0 R /PageMode /UseOutlines' : '')
            . ' >>';
        $objects[$infoId - 1] = sprintf(
            '<< /Title %s%s /Creator (SiroCommerce catalog-pdf) /Producer (SiroCommerce catalog-pdf) /CreationDate (D:%s) >>',
            self::pdfString($title),
            $author !== '' ? ' /Author ' . self::pdfString($author) : '',
            date('YmdHis'),
        );

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $index => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $total = count($objects) + 1;
        $pdf .= "xref\n0 " . $total . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size " . $total . ' /Root ' . $catalogId . ' 0 R /Info ' . $infoId . " 0 R >>\n"
            . "startxref\n" . $xref . "\n%%EOF\n";
        return $pdf;
    }

    /** @param array<int, int> $usedGlyphs glyph id => codepoint */
    private function toUnicodeCmap(array $usedGlyphs): string
    {
        $lines = [
            '/CIDInit /ProcSet findresource begin',
            '12 dict begin',
            'begincmap',
            '/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def',
            '/CMapName /Adobe-Identity-UCS def',
            '/CMapType 2 def',
            '1 begincodespacerange',
            '<0000> <FFFF>',
            'endcodespacerange',
        ];
        $entries = [];
        foreach ($usedGlyphs as $gid => $codepoint) {
            $char = mb_chr($codepoint, 'UTF-8');
            // NB: '0' is falsy in PHP — never use ?: on a character.
            $utf16 = mb_convert_encoding($char !== '' ? $char : '?', 'UTF-16BE', 'UTF-8');
            $entries[] = sprintf('<%04X> <%s>', $gid, strtoupper(bin2hex($utf16)));
        }
        foreach (array_chunk($entries, 100) as $chunk) {
            $lines[] = count($chunk) . ' beginbfchar';
            foreach ($chunk as $entry) {
                $lines[] = $entry;
            }
            $lines[] = 'endbfchar';
        }
        $lines[] = 'endcmap';
        $lines[] = 'CMapName currentdict /CMap defineresource pop';
        $lines[] = 'end';
        $lines[] = 'end';
        return implode("\n", $lines);
    }
}

<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CatalogPdf;

/**
 * Minimal TrueType reader for PDF embedding: cmap (format 4/12), hmtx
 * advance widths and the head/hhea/maxp metrics a CIDFontType2 needs.
 *
 * The platform ships no PDF library and no GD/intl in the production
 * image, so the catalog plugin renders PDFs itself (see PdfDocument).
 * Only glyf-flavoured TrueType (.ttf) is supported; CFF/OpenType (.otf)
 * and TrueType collections (.ttc) are rejected with a clear error so a
 * merchant-supplied font fails loudly instead of producing a broken PDF.
 */
final class TrueTypeFont
{
    /** @var array<int, int> unicode codepoint => glyph id */
    private array $cmap = [];

    /** @var array<int, int> glyph id => advance width in font units */
    private array $widths = [];

    private function __construct(
        public readonly string $path,
        public readonly string $bytes,
        public readonly string $family,
        public readonly int $unitsPerEm,
        public readonly int $ascender,
        public readonly int $descender,
        /** @var array{int, int, int, int} */
        public readonly array $bbox,
        public readonly int $numGlyphs,
    ) {
    }

    /** Merchant-supplied fonts are capped; CJK faces stay well under this. */
    private const MAX_FONT_BYTES = 33_554_432; // 32 MiB

    /** A hostile cmap must not exhaust memory building the glyph map. */
    private const MAX_CMAP_ENTRIES = 400_000;

    public static function load(string $path): self
    {
        // Regular files only: a device/FIFO path (e.g. /dev/zero) would
        // otherwise be read until memory runs out.
        if (!is_file($path)) {
            throw new \InvalidArgumentException('Font file is not readable: ' . basename($path));
        }
        $size = filesize($path);
        if ($size === false || $size === 0 || $size > self::MAX_FONT_BYTES) {
            throw new \InvalidArgumentException('Font file is too large: ' . basename($path));
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false || strlen($bytes) < 12) {
            throw new \InvalidArgumentException('Font file is not readable: ' . basename($path));
        }
        $sfnt = substr($bytes, 0, 4);
        if ($sfnt === 'ttcf') {
            throw new \InvalidArgumentException('TrueType collections (.ttc) are not supported; supply a single .ttf font');
        }
        if ($sfnt === 'OTTO') {
            throw new \InvalidArgumentException('CFF/OpenType (.otf) fonts are not supported; supply a TrueType (.ttf) font');
        }
        if ($sfnt !== "\x00\x01\x00\x00" && $sfnt !== 'true') {
            throw new \InvalidArgumentException('Font file is not a TrueType font: ' . basename($path));
        }

        $tables = self::tableDirectory($bytes);
        foreach (['head', 'hhea', 'maxp', 'hmtx', 'cmap', 'glyf', 'loca'] as $required) {
            if (!isset($tables[$required])) {
                throw new \InvalidArgumentException('Font is missing the ' . $required . ' table: ' . basename($path));
            }
        }

        $head = $tables['head'];
        $unitsPerEm = self::u16($bytes, $head + 18);
        if ($unitsPerEm <= 0) {
            throw new \InvalidArgumentException('Font has an invalid unitsPerEm: ' . basename($path));
        }
        $bbox = [
            self::i16($bytes, $head + 36),
            self::i16($bytes, $head + 38),
            self::i16($bytes, $head + 40),
            self::i16($bytes, $head + 42),
        ];
        $hhea = $tables['hhea'];
        $ascender = self::i16($bytes, $hhea + 4);
        $descender = self::i16($bytes, $hhea + 6);
        $numHMetrics = self::u16($bytes, $hhea + 34);
        $numGlyphs = self::u16($bytes, $tables['maxp'] + 4);
        if ($numGlyphs <= 0 || $numHMetrics <= 0) {
            throw new \InvalidArgumentException('Font has no glyphs: ' . basename($path));
        }

        $font = new self(
            $path,
            $bytes,
            self::familyName($bytes, $tables) ?? pathinfo($path, PATHINFO_FILENAME),
            $unitsPerEm,
            $ascender,
            $descender,
            $bbox,
            $numGlyphs,
        );

        $hmtx = $tables['hmtx'];
        $lastWidth = 0;
        for ($gid = 0; $gid < $numGlyphs; $gid++) {
            if ($gid < $numHMetrics) {
                $lastWidth = self::u16($bytes, $hmtx + $gid * 4);
            }
            $font->widths[$gid] = $lastWidth;
        }
        $font->cmap = self::parseCmap($bytes, $tables['cmap'], $numGlyphs);
        if ($font->cmap === []) {
            throw new \InvalidArgumentException('Font has no usable Unicode cmap: ' . basename($path));
        }
        return $font;
    }

    /** Glyph id for a codepoint, 0 (.notdef) when the font lacks it. */
    public function glyphId(int $codepoint): int
    {
        return $this->cmap[$codepoint] ?? 0;
    }

    public function hasGlyph(int $codepoint): bool
    {
        return ($this->cmap[$codepoint] ?? 0) !== 0;
    }

    /** Advance width in thousandths of an em (PDF text space units). */
    public function width1000(int $glyphId): int
    {
        $width = $this->widths[$glyphId] ?? $this->widths[0] ?? $this->unitsPerEm;
        return (int) round($width * 1000 / $this->unitsPerEm);
    }

    /** Width of a string in points at the given font size. */
    public function textWidth(string $text, float $size): float
    {
        $total = 0;
        foreach (self::codepoints($text) as $codepoint) {
            $gid = $this->glyphId($codepoint);
            if ($gid === 0 && $codepoint !== 0x20) {
                $gid = $this->glyphId(0x3F); // '?' stands in for missing glyphs
            }
            $total += $this->width1000($gid);
        }
        return $total * $size / 1000.0;
    }

    /** @return list<int> */
    public static function codepoints(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $points = [];
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $point = mb_ord($char, 'UTF-8');
            $points[] = $point > 0 ? $point : 0xFFFD;
        }
        return $points;
    }

    /** @return array<string, int> table tag => offset */
    private static function tableDirectory(string $bytes): array
    {
        $numTables = self::u16($bytes, 4);
        $tables = [];
        for ($i = 0; $i < $numTables; $i++) {
            $record = 12 + $i * 16;
            if ($record + 16 > strlen($bytes)) {
                break;
            }
            $tag = substr($bytes, $record, 4);
            $tables[$tag] = self::u32($bytes, $record + 8);
        }
        return $tables;
    }

    /** @param array<string, int> $tables */
    private static function familyName(string $bytes, array $tables): ?string
    {
        if (!isset($tables['name'])) {
            return null;
        }
        $base = $tables['name'];
        $count = self::u16($bytes, $base + 2);
        $storage = $base + self::u16($bytes, $base + 4);
        $fallback = null;
        for ($i = 0; $i < $count; $i++) {
            $record = $base + 6 + $i * 12;
            if ($record + 12 > strlen($bytes)) {
                break;
            }
            $platform = self::u16($bytes, $record);
            $nameId = self::u16($bytes, $record + 6);
            if ($nameId !== 1 && $nameId !== 4) {
                continue;
            }
            $length = self::u16($bytes, $record + 8);
            $offset = $storage + self::u16($bytes, $record + 10);
            if ($offset + $length > strlen($bytes) || $length === 0) {
                continue;
            }
            $raw = substr($bytes, $offset, $length);
            $name = $platform === 3 || $platform === 0
                ? mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE')
                : $raw;
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            if ($nameId === 4) {
                return $name;
            }
            $fallback ??= $name;
        }
        return $fallback;
    }

    /** @return array<int, int> */
    private static function parseCmap(string $bytes, int $base, int $numGlyphs): array
    {
        $numTables = self::u16($bytes, $base + 2);
        $best = null;
        $bestScore = -1;
        for ($i = 0; $i < $numTables; $i++) {
            $record = $base + 4 + $i * 8;
            if ($record + 8 > strlen($bytes)) {
                break;
            }
            $platform = self::u16($bytes, $record);
            $encoding = self::u16($bytes, $record + 2);
            $offset = $base + self::u32($bytes, $record + 4);
            if ($offset + 2 > strlen($bytes)) {
                continue;
            }
            $format = self::u16($bytes, $offset);
            // Prefer full-Unicode format 12, then BMP format 4.
            $score = match (true) {
                $format === 12 && $platform === 3 && $encoding === 10 => 40,
                $format === 12 && $platform === 0 => 30,
                $format === 4 && $platform === 3 && $encoding === 1 => 20,
                $format === 4 && $platform === 0 => 10,
                default => -1,
            };
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = [$format, $offset];
            }
        }
        if ($best === null) {
            return [];
        }
        return $best[0] === 12
            ? self::parseCmap12($bytes, $best[1], $numGlyphs)
            : self::parseCmap4($bytes, $best[1], $numGlyphs);
    }

    /** @return array<int, int> */
    private static function parseCmap4(string $bytes, int $base, int $numGlyphs): array
    {
        $segCount = intdiv(self::u16($bytes, $base + 6), 2);
        $endCodes = $base + 14;
        $startCodes = $endCodes + 2 * $segCount + 2;
        $idDeltas = $startCodes + 2 * $segCount;
        $idRangeOffsets = $idDeltas + 2 * $segCount;
        $map = [];
        for ($seg = 0; $seg < $segCount; $seg++) {
            $end = self::u16($bytes, $endCodes + $seg * 2);
            $start = self::u16($bytes, $startCodes + $seg * 2);
            $delta = self::i16($bytes, $idDeltas + $seg * 2);
            $rangeOffsetAt = $idRangeOffsets + $seg * 2;
            $rangeOffset = self::u16($bytes, $rangeOffsetAt);
            if ($start === 0xFFFF && $end === 0xFFFF) {
                continue;
            }
            for ($code = $start; $code <= $end; $code++) {
                if ($rangeOffset === 0) {
                    $gid = ($code + $delta) & 0xFFFF;
                } else {
                    $glyphAt = $rangeOffsetAt + $rangeOffset + ($code - $start) * 2;
                    if ($glyphAt + 2 > strlen($bytes)) {
                        continue;
                    }
                    $gid = self::u16($bytes, $glyphAt);
                    if ($gid !== 0) {
                        $gid = ($gid + $delta) & 0xFFFF;
                    }
                }
                if ($gid !== 0 && $gid < $numGlyphs) {
                    $map[$code] = $gid;
                }
            }
        }
        return $map;
    }

    /** @return array<int, int> */
    private static function parseCmap12(string $bytes, int $base, int $numGlyphs): array
    {
        $groups = self::u32($bytes, $base + 12);
        $map = [];
        for ($i = 0; $i < $groups; $i++) {
            $record = $base + 16 + $i * 12;
            if ($record + 12 > strlen($bytes)) {
                break;
            }
            $start = self::u32($bytes, $record);
            $end = self::u32($bytes, $record + 4);
            $startGlyph = self::u32($bytes, $record + 8);
            // A hostile/huge font must not exhaust memory building the map.
            if ($end < $start || $end - $start > 0x2FFFF || count($map) >= self::MAX_CMAP_ENTRIES) {
                continue;
            }
            $end = min($end, $start + (self::MAX_CMAP_ENTRIES - count($map)) - 1);
            for ($code = $start; $code <= $end; $code++) {
                $gid = $startGlyph + ($code - $start);
                if ($gid !== 0 && $gid < $numGlyphs) {
                    $map[$code] = $gid;
                }
            }
        }
        return $map;
    }

    private static function u16(string $bytes, int $offset): int
    {
        if ($offset + 2 > strlen($bytes)) {
            return 0;
        }
        $value = unpack('n', substr($bytes, $offset, 2));
        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }

    private static function i16(string $bytes, int $offset): int
    {
        $value = self::u16($bytes, $offset);
        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    private static function u32(string $bytes, int $offset): int
    {
        if ($offset + 4 > strlen($bytes)) {
            return 0;
        }
        $value = unpack('N', substr($bytes, $offset, 4));
        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }
}

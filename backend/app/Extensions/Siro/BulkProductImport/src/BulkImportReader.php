<?php

declare(strict_types=1);

namespace App\Extensions\Siro\BulkProductImport;

/**
 * Spreadsheet reader for bulk product import: CSV (comma, semicolon, tab
 * or pipe delimited; UTF-8 with/without BOM, UTF-16, or legacy
 * Windows-1258) and XLSX (first worksheet, cached cell values).
 *
 * No spreadsheet library is bundled with the platform, so the XLSX side
 * is a deliberately small reader over ZipArchive + SimpleXML. Archive
 * abuse is bounded before anything is inflated: entry count, per-entry
 * and total uncompressed size, and compression ratio are all capped,
 * XML is parsed with network access disabled, and documents carrying
 * entity declarations are refused outright.
 */
final class BulkImportReader
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ROWS = 5000;
    public const MAX_COLUMNS = 50;
    public const MAX_CELL_CHARS = 10000;

    private const MAX_ZIP_ENTRIES = 100;
    private const MAX_ENTRY_BYTES = 20 * 1024 * 1024;
    private const MAX_TOTAL_UNCOMPRESSED = 50 * 1024 * 1024;
    private const MAX_COMPRESSION_RATIO = 100;
    private const MAX_SHARED_STRINGS = 100000;

    /**
     * Parse an uploaded file into a header row plus data rows.
     *
     * @return array{format: string, headers: list<string>, rows: list<array{row: int, cells: list<string>, extra_cells: int}>}
     */
    public function parse(string $filename, string $bytes): array
    {
        if ($bytes === '') {
            throw new \InvalidArgumentException('The uploaded file is empty');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('File exceeds the 2MB limit');
        }
        if (str_starts_with($bytes, "PK\x03\x04")) {
            return $this->parseXlsx($bytes);
        }
        if (str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            throw new \InvalidArgumentException('Legacy .xls files are not supported; save the file as .xlsx or .csv');
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($extension === 'xlsx' || $extension === 'zip') {
            throw new \InvalidArgumentException('The uploaded file is not a valid .xlsx workbook');
        }
        return $this->parseCsv($bytes);
    }

    /**
     * @return array{format: string, headers: list<string>, rows: list<array{row: int, cells: list<string>, extra_cells: int}>}
     */
    private function parseCsv(string $bytes): array
    {
        $text = $this->decodeText($bytes);
        if (str_contains($text, "\0")) {
            throw new \InvalidArgumentException('The uploaded file is not a readable CSV');
        }
        $delimiter = $this->detectDelimiter($text);
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open CSV source');
        }
        fwrite($stream, $text);
        rewind($stream);
        $records = [];
        while (($values = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $records[] = array_map(static fn (mixed $value): string => is_string($value) ? $value : '', $values);
            if (count($records) > self::MAX_ROWS + 1) {
                fclose($stream);
                throw new \InvalidArgumentException('File exceeds the ' . self::MAX_ROWS . ' row limit');
            }
        }
        fclose($stream);
        return $this->shape('csv', $records);
    }

    /** Decode CSV bytes to UTF-8, tolerating Excel's common encodings. */
    private function decodeText(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFF\xFE")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            // Legacy Vietnamese Excel exports are usually Windows-1258
            // (mbstring has no such encoding; iconv's CP1258 covers it
            // and plain Latin-1 text alike).
            $converted = function_exists('iconv') ? iconv('CP1258', 'UTF-8', $bytes) : false;
            if (!is_string($converted) || !mb_check_encoding($converted, 'UTF-8')) {
                $converted = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
            }
            if (!mb_check_encoding($converted, 'UTF-8')) {
                throw new \InvalidArgumentException('The uploaded file encoding could not be read; save it as UTF-8 CSV');
            }
            $bytes = $converted;
        }
        // CP1258 (and some macOS exports) yield decomposed accents;
        // compose to NFC so names/slugs compare equal across sources.
        if (class_exists(\Normalizer::class)) {
            $composed = \Normalizer::normalize($bytes, \Normalizer::FORM_C);
            if (is_string($composed)) {
                return $composed;
            }
        }
        return $bytes;
    }

    private function detectDelimiter(string $text): string
    {
        $firstLine = strtok($text, "\r\n");
        if (!is_string($firstLine)) {
            throw new \InvalidArgumentException('CSV header row is required');
        }
        $best = ',';
        $bestCount = -1;
        foreach ([',', ';', "\t", '|'] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $bestCount) {
                $bestCount = $count;
                $best = $candidate;
            }
        }
        return $best;
    }

    /**
     * @param list<list<string>> $records header record first
     * @return array{format: string, headers: list<string>, rows: list<array{row: int, cells: list<string>, extra_cells: int}>}
     */
    private function shape(string $format, array $records): array
    {
        // Drop leading/trailing fully-empty records, keep physical order.
        while ($records !== [] && $this->isEmptyRecord($records[0])) {
            array_shift($records);
        }
        while ($records !== [] && $this->isEmptyRecord($records[count($records) - 1])) {
            array_pop($records);
        }
        if ($records === []) {
            throw new \InvalidArgumentException('The file has no header row');
        }
        $headers = array_map(static fn (string $value): string => trim($value), $records[0]);
        // Trailing empty header cells (a stray delimiter) are not columns.
        while ($headers !== [] && $headers[count($headers) - 1] === '') {
            array_pop($headers);
        }
        if ($headers === []) {
            throw new \InvalidArgumentException('The file has no header row');
        }
        if (count($headers) > self::MAX_COLUMNS) {
            throw new \InvalidArgumentException('File exceeds the ' . self::MAX_COLUMNS . ' column limit');
        }
        $rows = [];
        foreach (array_slice($records, 1) as $index => $cells) {
            if ($this->isEmptyRecord($cells)) {
                continue;
            }
            $extra = max(0, count($cells) - count($headers));
            $padded = array_pad(array_slice($cells, 0, count($headers)), count($headers), '');
            $rows[] = ['row' => $index + 2, 'cells' => $padded, 'extra_cells' => $extra];
            if (count($rows) > self::MAX_ROWS) {
                throw new \InvalidArgumentException('File exceeds the ' . self::MAX_ROWS . ' row limit');
            }
        }
        return ['format' => $format, 'headers' => $headers, 'rows' => $rows];
    }

    /** @param list<string> $cells */
    private function isEmptyRecord(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim($cell) !== '') {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array{format: string, headers: list<string>, rows: list<array{row: int, cells: list<string>, extra_cells: int}>}
     */
    private function parseXlsx(string $bytes): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \InvalidArgumentException('XLSX support is unavailable on this server; upload a CSV file instead');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'bulk-import-');
        if ($tmp === false || file_put_contents($tmp, $bytes) === false) {
            throw new \RuntimeException('Unable to stage the uploaded file');
        }
        try {
            $zip = new \ZipArchive();
            if ($zip->open($tmp) !== true) {
                throw new \InvalidArgumentException('The uploaded file is not a valid .xlsx workbook');
            }
            try {
                $this->guardArchive($zip);
                $sharedStrings = $this->sharedStrings($zip);
                $sheetPath = $this->firstSheetPath($zip);
                $sheetXml = $this->entryXml($zip, $sheetPath);
                $records = $this->sheetRecords($sheetXml, $sharedStrings);
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($tmp);
        }
        return $this->shape('xlsx', $records);
    }

    /** Bound archive abuse before inflating anything (zip-bomb guard). */
    private function guardArchive(\ZipArchive $zip): void
    {
        if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
            throw new \InvalidArgumentException('The workbook contains too many parts');
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $size = $stat['size'];
            $compressed = $stat['comp_size'];
            if ($size > self::MAX_ENTRY_BYTES) {
                throw new \InvalidArgumentException('The workbook contains an oversized part');
            }
            $total += $size;
            if ($total > self::MAX_TOTAL_UNCOMPRESSED) {
                throw new \InvalidArgumentException('The workbook expands beyond the allowed size');
            }
            if ($compressed > 0 && $size > 1024 * 1024 && $size / $compressed > self::MAX_COMPRESSION_RATIO) {
                throw new \InvalidArgumentException('The workbook compression ratio is not allowed');
            }
        }
    }

    private function entryXml(\ZipArchive $zip, string $path): \SimpleXMLElement
    {
        $contents = $zip->getFromName($path);
        if (!is_string($contents) || $contents === '') {
            throw new \InvalidArgumentException('The workbook is missing a required part: ' . $path);
        }
        if (preg_match('/<!DOCTYPE[^>]*(\[|ENTITY)/i', $contents) === 1) {
            throw new \InvalidArgumentException('The workbook XML declares entities and was refused');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($contents, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_use_internal_errors($previous);
        }
        if (!$xml instanceof \SimpleXMLElement) {
            throw new \InvalidArgumentException('The workbook XML could not be read');
        }
        return $xml;
    }

    /** @return list<string> */
    private function sharedStrings(\ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }
        $xml = $this->entryXml($zip, 'xl/sharedStrings.xml');
        $strings = [];
        foreach ($xml->children() as $item) {
            if ($item->getName() !== 'si') {
                continue;
            }
            $strings[] = $this->richText($item);
            if (count($strings) > self::MAX_SHARED_STRINGS) {
                throw new \InvalidArgumentException('The workbook contains too many shared strings');
            }
        }
        return $strings;
    }

    /** Concatenate every <t> descendant (rich-text runs) of a node. */
    private function richText(\SimpleXMLElement $node): string
    {
        $text = '';
        foreach ($node->xpath('.//*[local-name()="t"]') ?: [] as $t) {
            $text .= (string) $t;
        }
        return $text;
    }

    private function firstSheetPath(\ZipArchive $zip): string
    {
        // Resolve the first declared sheet through workbook relationships
        // so a workbook whose sheet1.xml is not the first tab still reads
        // the tab the merchant sees first. Fall back to sheet1.xml.
        try {
            $workbook = $this->entryXml($zip, 'xl/workbook.xml');
            $rels = $this->entryXml($zip, 'xl/_rels/workbook.xml.rels');
            $targets = [];
            foreach ($rels->children() as $rel) {
                $attrs = $rel->attributes();
                $id = isset($attrs['Id']) ? (string) $attrs['Id'] : '';
                $target = isset($attrs['Target']) ? (string) $attrs['Target'] : '';
                if ($id !== '' && $target !== '') {
                    $targets[$id] = $target;
                }
            }
            $sheets = $workbook->xpath('//*[local-name()="sheet"]') ?: [];
            if ($sheets !== []) {
                $attrs = $sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $relId = isset($attrs['id']) ? (string) $attrs['id'] : '';
                $target = $targets[$relId] ?? '';
                if ($target !== '') {
                    $path = str_starts_with($target, '/')
                        ? ltrim($target, '/')
                        : 'xl/' . ltrim($target, '/');
                    $path = str_replace('xl/xl/', 'xl/', $path);
                    if ($zip->locateName($path) !== false) {
                        return $path;
                    }
                }
            }
        } catch (\InvalidArgumentException) {
            // Fall through to the conventional path.
        }
        if ($zip->locateName('xl/worksheets/sheet1.xml') !== false) {
            return 'xl/worksheets/sheet1.xml';
        }
        throw new \InvalidArgumentException('The workbook has no readable worksheet');
    }

    /**
     * @param list<string> $sharedStrings
     * @return list<list<string>>
     */
    private function sheetRecords(\SimpleXMLElement $sheet, array $sharedStrings): array
    {
        $records = [];
        $rowNodes = $sheet->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [];
        foreach ($rowNodes as $rowNode) {
            $cells = [];
            foreach ($rowNode->children() as $cell) {
                if ($cell->getName() !== 'c') {
                    continue;
                }
                $attrs = $cell->attributes();
                $ref = isset($attrs['r']) ? (string) $attrs['r'] : '';
                $column = $this->columnIndex($ref);
                if ($column === null) {
                    continue;
                }
                $type = isset($attrs['t']) ? (string) $attrs['t'] : 'n';
                $value = $this->cellValue($cell, $type, $sharedStrings);
                if ($column >= self::MAX_COLUMNS) {
                    if (trim($value) !== '') {
                        throw new \InvalidArgumentException(
                            'File exceeds the ' . self::MAX_COLUMNS . ' column limit'
                        );
                    }
                    continue;
                }
                $cells[$column] = $value;
            }
            if ($cells === []) {
                $records[] = [];
                continue;
            }
            $width = max(array_keys($cells)) + 1;
            $record = [];
            for ($i = 0; $i < $width; $i++) {
                $record[] = $cells[$i] ?? '';
            }
            $records[] = $record;
            if (count($records) > self::MAX_ROWS + 1) {
                throw new \InvalidArgumentException('File exceeds the ' . self::MAX_ROWS . ' row limit');
            }
        }
        return $records;
    }

    /** @param list<string> $sharedStrings */
    private function cellValue(\SimpleXMLElement $cell, string $type, array $sharedStrings): string
    {
        if ($type === 'inlineStr') {
            $inline = $cell->xpath('./*[local-name()="is"]') ?: [];
            return $inline === [] ? '' : $this->richText($inline[0]);
        }
        $valueNodes = $cell->xpath('./*[local-name()="v"]') ?: [];
        $value = $valueNodes === [] ? '' : (string) $valueNodes[0];
        if ($type === 's') {
            $index = is_numeric($value) ? (int) $value : -1;
            return $sharedStrings[$index] ?? '';
        }
        if ($type === 'b') {
            return $value === '1' ? 'true' : 'false';
        }
        if ($type === 'e') {
            return '';
        }
        if ($type === 'str') {
            return $value;
        }
        // Numeric cell: normalize spreadsheet floats ("1.299E+6", "100.0")
        // to a plain decimal string the value parsers can judge exactly.
        if ($value !== '' && is_numeric($value)) {
            $number = (float) $value;
            if (is_finite($number)) {
                $plain = rtrim(rtrim(sprintf('%.10F', $number), '0'), '.');
                return $plain === '-0' ? '0' : $plain;
            }
        }
        return $value;
    }

    private function columnIndex(string $ref): ?int
    {
        if (preg_match('/^([A-Z]+)[0-9]+$/', strtoupper($ref), $matches) !== 1) {
            return null;
        }
        $index = 0;
        foreach (str_split($matches[1]) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }
        return $index - 1;
    }

    /**
     * Build a minimal .xlsx template (inline strings, one sheet) so
     * merchants can start from a workbook without a spreadsheet library.
     *
     * @param list<list<string>> $rows
     */
    public function buildXlsx(array $rows): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('XLSX support is unavailable on this server');
        }
        $sheetRows = '';
        foreach ($rows as $rowIndex => $cells) {
            $sheetRows .= '<row r="' . ($rowIndex + 1) . '">';
            foreach ($cells as $columnIndex => $value) {
                $ref = $this->columnName($columnIndex) . ($rowIndex + 1);
                $sheetRows .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">'
                    . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
            }
            $sheetRows .= '</row>';
        }
        $parts = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Products" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '</Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<sheetData>' . $sheetRows . '</sheetData></worksheet>',
        ];
        $tmp = tempnam(sys_get_temp_dir(), 'bulk-template-');
        if ($tmp === false) {
            throw new \RuntimeException('Unable to build the XLSX template');
        }
        try {
            $zip = new \ZipArchive();
            if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Unable to build the XLSX template');
            }
            foreach ($parts as $name => $contents) {
                $zip->addFromString($name, $contents);
            }
            $zip->close();
            $bytes = file_get_contents($tmp);
            if (!is_string($bytes) || $bytes === '') {
                throw new \RuntimeException('Unable to build the XLSX template');
            }
            return $bytes;
        } finally {
            @unlink($tmp);
        }
    }

    private function columnName(int $index): string
    {
        $name = '';
        $index++;
        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $name = chr(65 + $remainder) . $name;
            $index = intdiv($index - 1, 26);
        }
        return $name;
    }
}

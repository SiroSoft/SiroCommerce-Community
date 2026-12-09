<?php

declare(strict_types=1);

namespace App\Extensions\Siro\BulkProductImport;

/**
 * Value parsing for bulk product import cells.
 *
 * Money is parsed from the merchant's human format into integer minor
 * units using the scope currency exponent (VND/JPY = 0, others = 2) and
 * the scope locale's separator convention, so "1.299.000" in a vi/VND
 * scope and "1,299.50" in an en/USD scope both land on the exact minor
 * amount instead of a float approximation. Ambiguous or malformed
 * amounts are rejected, never guessed.
 */
final class BulkImportValues
{
    /** @var list<string> */
    public const FIELDS = [
        'sku', 'name', 'slug', 'price', 'compare_at_price', 'stock',
        'description', 'category', 'brand', 'image_url', 'status',
        'tags', 'weight_g', 'attributes',
    ];

    /** @var array<string, list<string>> header aliases per target field (folded form) */
    private const ALIASES = [
        'sku' => ['sku', 'product sku', 'item sku', 'ma san pham', 'ma hang', 'ma sp', 'artikelnummer', 'artikelnr', '商品コード', '商品编号', '货号'],
        'name' => ['name', 'product name', 'title', 'ten san pham', 'ten sp', 'produktname', 'bezeichnung', '商品名', '产品名称', '名称'],
        'slug' => ['slug', 'url slug', 'duong dan', 'url'],
        'price' => ['price', 'regular price', 'unit price', 'gia', 'gia ban', 'don gia', 'preis', 'verkaufspreis', '価格', '售价', '价格'],
        'compare_at_price' => ['compare at price', 'compare price', 'compare_at_price', 'list price', 'original price', 'gia goc', 'gia niem yet', 'gia thi truong', 'vergleichspreis', 'uvp', '定価', '原价', '划线价'],
        'stock' => ['stock', 'inventory', 'quantity', 'qty', 'on hand', 'ton kho', 'so luong', 'bestand', 'lagerbestand', 'menge', '在庫', '库存', '数量'],
        'description' => ['description', 'desc', 'mo ta', 'beschreibung', '説明', '描述', '详情'],
        'category' => ['category', 'categories', 'danh muc', 'loai san pham', 'kategorie', 'カテゴリ', '分类', '类目'],
        'brand' => ['brand', 'manufacturer', 'thuong hieu', 'nha san xuat', 'marke', 'hersteller', 'ブランド', '品牌'],
        'image_url' => ['image', 'image url', 'image_url', 'images', 'photo', 'hinh anh', 'anh', 'bild', 'bild url', '画像', '图片', '图片链接'],
        'status' => ['status', 'state', 'trang thai', 'zustand', 'ステータス', '状态'],
        'tags' => ['tags', 'tag', 'nhan', 'tu khoa', 'schlagworte', 'タグ', '标签'],
        'weight_g' => ['weight_g', 'weight (g)', 'weight g', 'khoi luong (g)', 'trong luong (g)', 'gewicht (g)', '重量 (g)', '重量'],
        'attributes' => ['attributes', 'attribute', 'thuoc tinh', 'attribute (key=value)', 'eigenschaften', '属性'],
    ];

    /** Accepted status spellings => canonical status. */
    private const STATUSES = [
        'draft' => 'draft',
        'active' => 'active',
        'published' => 'active',
        'enabled' => 'active',
        'enable' => 'active',
        'live' => 'active',
        'archived' => 'archived',
        'archive' => 'archived',
        'disabled' => 'draft',
        'disable' => 'draft',
        'hidden' => 'draft',
        'inactive' => 'draft',
        '1' => 'active',
        '0' => 'draft',
        'true' => 'active',
        'false' => 'draft',
        'yes' => 'active',
        'no' => 'draft',
    ];

    public static function currencyExponent(string $currency): int
    {
        return in_array(strtoupper($currency), ['VND', 'JPY'], true) ? 0 : 2;
    }

    /**
     * Suggest a target field for a raw header cell, or null when unknown.
     * Matching folds case, accents and separators so "Tên sản phẩm",
     * "ten_san_pham" and "Product Name" all resolve.
     */
    public static function suggestField(string $header): ?string
    {
        $folded = self::fold($header);
        if ($folded === '') {
            return null;
        }
        foreach (self::ALIASES as $field => $aliases) {
            if ($folded === self::fold($field)) {
                return $field;
            }
            foreach ($aliases as $alias) {
                if ($folded === self::fold($alias)) {
                    return $field;
                }
            }
        }
        return null;
    }

    /** Fold a header for alias matching: lowercase, strip accents, unify separators. */
    public static function fold(string $value): string
    {
        $value = trim(mb_strtolower($value));
        $value = str_replace(['đ', 'Đ'], 'd', $value);
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($value, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $value = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $value;
            }
        }
        $value = preg_replace('/[_\-]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return trim($value);
    }

    /**
     * Parse a human money amount into integer minor units.
     *
     * Accepts plain digits, locale thousands grouping, a decimal part in
     * either convention when unambiguous, and an optional currency symbol
     * or code. Rejects negatives, exponents, letters and fractions finer
     * than the currency exponent (trailing zeros excepted).
     */
    public static function parseMoney(string $raw, string $currency, string $locale): int
    {
        $exponent = self::currencyExponent($currency);
        $value = trim(str_replace(["\u{00A0}", "\u{202F}", ' '], '', $raw));
        // Strip one optional currency symbol/code at either end.
        $value = preg_replace('/^(?:VND|USD|EUR|JPY|CNY|VNĐ|đ|₫|\$|€|¥)/iu', '', $value) ?? $value;
        $value = preg_replace('/(?:VND|USD|EUR|JPY|CNY|VNĐ|đ|₫|\$|€|¥)$/iu', '', $value) ?? $value;
        if ($value === '' || preg_match('/^[0-9.,]+$/', $value) !== 1) {
            throw new \InvalidArgumentException('price must be a non-negative amount');
        }
        $thousandsSep = in_array(strtolower($locale), ['vi', 'de'], true) ? '.' : ',';
        $decimalSep = $thousandsSep === '.' ? ',' : '.';

        $hasDot = str_contains($value, '.');
        $hasComma = str_contains($value, ',');
        $integerDigits = '';
        $fractionDigits = '';

        if ($hasDot && $hasComma) {
            // Both present: the last separator is the decimal point, the
            // other must form valid thousands groups. Unambiguous in
            // every locale, so accept either convention.
            $lastDot = strrpos($value, '.');
            $lastComma = strrpos($value, ',');
            $decimalPos = max($lastDot === false ? -1 : $lastDot, $lastComma === false ? -1 : $lastComma);
            $groupSep = $value[$decimalPos] === '.' ? ',' : '.';
            $integerPart = substr($value, 0, $decimalPos);
            $fractionDigits = substr($value, $decimalPos + 1);
            $integerDigits = self::ungroup($integerPart, $groupSep);
        } elseif ($hasDot || $hasComma) {
            $sep = $hasDot ? '.' : ',';
            $parts = explode($sep, $value);
            if (count($parts) > 2) {
                // Repeated separator: thousands grouping only.
                if ($sep !== $thousandsSep && !self::isGrouping($parts)) {
                    throw new \InvalidArgumentException('price has invalid digit grouping');
                }
                $integerDigits = self::ungroup($value, $sep);
            } else {
                [$intPart, $fracPart] = $parts;
                if ($intPart === '' || $fracPart === '') {
                    throw new \InvalidArgumentException('price must be a non-negative amount');
                }
                if (strlen($fracPart) === 3 && $sep === $thousandsSep
                    && strlen($intPart) <= 3 && !str_starts_with($intPart, '0')) {
                    // "1.299" (vi/de) or "1,299" (en): thousands group.
                    $integerDigits = $intPart . $fracPart;
                } else {
                    // Decimal separator (either convention: "19.99" in a
                    // vi sheet and "19,99" in an en sheet both mean the
                    // same; a 3-digit fraction here is finer than money).
                    $integerDigits = $intPart;
                    $fractionDigits = $fracPart;
                }
            }
        } else {
            $integerDigits = $value;
        }

        if ($fractionDigits !== '') {
            if (strlen($fractionDigits) > $exponent) {
                $extra = substr($fractionDigits, $exponent);
                if (trim($extra, '0') !== '') {
                    throw new \InvalidArgumentException(
                        'price has more decimal places than ' . strtoupper($currency) . ' allows'
                    );
                }
                $fractionDigits = substr($fractionDigits, 0, $exponent);
            }
        }
        $integerDigits = ltrim($integerDigits, '0');
        if (strlen($integerDigits) > 12) {
            throw new \InvalidArgumentException('price is too large');
        }
        $minor = (int) ($integerDigits === '' ? '0' : $integerDigits) * (10 ** $exponent);
        if ($exponent > 0 && $fractionDigits !== '') {
            $minor += (int) str_pad($fractionDigits, $exponent, '0');
        }
        if ($minor > 999999999999) {
            throw new \InvalidArgumentException('price is too large');
        }
        return $minor;
    }

    /** @param list<string> $parts */
    private static function isGrouping(array $parts): bool
    {
        if ($parts === [] || strlen($parts[0]) < 1 || strlen($parts[0]) > 3) {
            return false;
        }
        foreach (array_slice($parts, 1) as $part) {
            if (strlen($part) !== 3 || !ctype_digit($part)) {
                return false;
            }
        }
        return ctype_digit($parts[0]);
    }

    /** @param non-empty-string $sep */
    private static function ungroup(string $value, string $sep): string
    {
        $parts = explode($sep, $value);
        if (!self::isGrouping($parts)) {
            throw new \InvalidArgumentException('price has invalid digit grouping');
        }
        return implode('', $parts);
    }

    /**
     * Parse a non-negative integer cell (stock, weight). Accepts plain
     * digits, thousands grouping in either convention, and a trailing
     * all-zero decimal part as produced by spreadsheet numeric cells.
     */
    public static function parseCount(string $raw, string $field, int $max): int
    {
        $value = trim(str_replace(["\u{00A0}", ' '], '', $raw));
        if ($value === '' || preg_match('/^[0-9.,]+$/', $value) !== 1) {
            throw new \InvalidArgumentException($field . ' must be a non-negative integer');
        }
        if (str_contains($value, '.') || str_contains($value, ',')) {
            if (str_contains($value, '.') && str_contains($value, ',')) {
                throw new \InvalidArgumentException($field . ' must be a non-negative integer');
            }
            $sep = str_contains($value, '.') ? '.' : ',';
            $parts = explode($sep, $value);
            if (self::isGrouping($parts)) {
                // "1.000" / "1,000" is a thousands group, not 1.000 units.
                $value = implode('', $parts);
            } elseif (preg_match('/^([0-9]+)[.,]0+$/', $value, $matches) === 1) {
                // Spreadsheet numeric cell such as "100.0".
                $value = $matches[1];
            } else {
                throw new \InvalidArgumentException($field . ' must be a non-negative integer');
            }
        }
        $digits = ltrim($value, '0');
        if (strlen($digits) > 10) {
            throw new \InvalidArgumentException($field . ' is too large');
        }
        $count = (int) ($digits === '' ? '0' : $digits);
        if ($count > $max) {
            throw new \InvalidArgumentException($field . ' must be at most ' . $max);
        }
        return $count;
    }

    /** Canonical product status for a cell, or null when unrecognized. */
    public static function parseStatus(string $raw): ?string
    {
        return self::STATUSES[mb_strtolower(trim($raw))] ?? null;
    }

    /**
     * Validate an image URL cell value. The importer never fetches image
     * URLs server-side (no SSRF surface); the URL is stored for the
     * storefront browser to load. Only http(s) URLs on standard ports
     * without credentials, or root-relative paths, are accepted, and
     * literal private/loopback hosts are refused so an imported catalog
     * cannot point shoppers' browsers at internal addresses.
     */
    public static function validateImageUrl(string $raw): string
    {
        $url = trim($raw);
        if ($url === '' || mb_strlen($url) > 512) {
            throw new \InvalidArgumentException('image_url must be at most 512 characters');
        }
        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new \InvalidArgumentException('image_url contains invalid characters');
        }
        if (str_starts_with($url, '/')) {
            if (str_starts_with($url, '//') || str_contains($url, '\\')) {
                throw new \InvalidArgumentException('image_url must be an http(s) URL or a root-relative path');
            }
            return $url;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new \InvalidArgumentException('image_url must be an http(s) URL or a root-relative path');
        }
        $scheme = strtolower(is_string($parts['scheme'] ?? null) ? $parts['scheme'] : '');
        $host = strtolower(is_string($parts['host'] ?? null) ? $parts['host'] : '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \InvalidArgumentException('image_url must be an http(s) URL or a root-relative path');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('image_url must not contain credentials');
        }
        $port = $parts['port'] ?? null;
        if (is_int($port) && !in_array($port, [80, 443], true)) {
            throw new \InvalidArgumentException('image_url must use the standard http(s) port');
        }
        // Normalize the spellings browsers resolve before the checks:
        // percent-encoded host bytes, ideographic full stops and a
        // trailing root dot all reach the same address.
        $bareHost = trim($host, '[]');
        $bareHost = rtrim(str_replace(["\u{3002}", "\u{FF0E}", "\u{FF61}"], '.', rawurldecode($bareHost)), '.');
        // Fullwidth ASCII (１２７.0.0.1) is IDNA-mapped to plain ASCII.
        $bareHost = mb_convert_kana($bareHost, 'a');
        if ($bareHost === 'localhost' || str_ends_with($bareHost, '.localhost')
            || str_ends_with($bareHost, '.local') || str_ends_with($bareHost, '.internal')) {
            throw new \InvalidArgumentException('image_url must not point at a local or internal host');
        }
        if (str_contains($bareHost, ':')) {
            if (!self::isPublicIpv6($bareHost)) {
                throw new \InvalidArgumentException('image_url must not point at a private or reserved IP address');
            }
            return $url;
        }
        // Literal IPv4 in any inet_aton spelling (127.1, 0177.0.0.1,
        // 0x7f.1, 2130706433, ...) bypasses FILTER_VALIDATE_IP, so parse
        // it the way browsers do and range-check the resulting address.
        // A host made only of numeric parts that does not parse is
        // refused rather than treated as a DNS name.
        $ipv4 = self::parseInetAton($bareHost);
        if ($ipv4 === false) {
            throw new \InvalidArgumentException('image_url must not point at a private or reserved IP address');
        }
        if ($ipv4 !== null && !self::isPublicIpv4($ipv4)) {
            throw new \InvalidArgumentException('image_url must not point at a private or reserved IP address');
        }
        return $url;
    }

    /**
     * Parse a host as an inet_aton IPv4 literal: 1-4 dot-separated
     * parts, each decimal, octal (leading 0) or hex (0x). The last
     * part absorbs the remaining bytes, so "127.1" is 127.0.0.1 and a
     * single number is the whole 32-bit address.
     *
     * Returns the address as an unsigned 32-bit integer, null when the
     * host is not a numeric literal (a DNS name), or false when it is
     * numeric-shaped but out of range (browsers refuse those too).
     */
    private static function parseInetAton(string $host): int|false|null
    {
        $parts = explode('.', $host);
        if (count($parts) > 4) {
            // Browsers refuse a numeric tail with too many parts; a
            // plain DNS name may still end in a numeric label only
            // when an earlier label is non-numeric.
            return self::isNumericPart($parts[count($parts) - 1]) ? false : null;
        }
        $values = [];
        foreach ($parts as $part) {
            if ($part === '') {
                // "127..0.1": numeric-shaped with an empty label is a
                // refused literal in browsers, not a DNS name.
                foreach ($parts as $other) {
                    if ($other !== '' && !self::isNumericPart($other)) {
                        return null;
                    }
                }
                return false;
            }
            $value = self::parseNumericPart($part);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }
        $last = array_pop($values);
        foreach ($values as $value) {
            if ($value > 255) {
                return false;
            }
        }
        $tailBytes = 4 - count($values);
        if ($last >= 256 ** $tailBytes) {
            return false;
        }
        $address = $last;
        foreach ($values as $index => $value) {
            $address += $value << (8 * (3 - $index));
        }
        return $address;
    }

    /** Whether one host label is written as a number (dec/oct/hex). */
    private static function isNumericPart(string $part): bool
    {
        return self::parseNumericPart($part) !== null;
    }

    /** Numeric value of one inet_aton part, or null when not numeric. */
    private static function parseNumericPart(string $part): ?int
    {
        if (preg_match('/^0x[0-9a-f]+$/i', $part) === 1) {
            $digits = ltrim(substr($part, 2), '0');
            return strlen($digits) > 8 ? PHP_INT_MAX : (int) hexdec($part);
        }
        if (preg_match('/^[0-9]+$/', $part) !== 1) {
            return null;
        }
        if (strlen($part) > 1 && str_starts_with($part, '0')) {
            // Leading zero means octal; 8/9 make it invalid, and
            // browsers refuse the host instead of reading decimal.
            if (preg_match('/^[0-7]+$/', $part) !== 1) {
                return PHP_INT_MAX;
            }
            $digits = ltrim($part, '0');
            return strlen($digits) > 11 ? PHP_INT_MAX : (int) octdec($part);
        }
        $digits = ltrim($part, '0');
        return strlen($digits) > 10 ? PHP_INT_MAX : (int) $part;
    }

    /**
     * Public unicast IPv4 only: loopback, RFC1918, link-local, CGNAT,
     * documentation, benchmarking, multicast and reserved space are
     * all refused (FILTER_FLAG_NO_PRIV/RES_RANGE misses several).
     */
    private static function isPublicIpv4(int $address): bool
    {
        /** @var list<array{int, int}> $blocked [network, prefix length] */
        $blocked = [
            [0x00000000, 8],   // 0.0.0.0/8 "this host"
            [0x0A000000, 8],   // 10.0.0.0/8 private
            [0x64400000, 10],  // 100.64.0.0/10 CGNAT
            [0x7F000000, 8],   // 127.0.0.0/8 loopback
            [0xA9FE0000, 16],  // 169.254.0.0/16 link-local
            [0xAC100000, 12],  // 172.16.0.0/12 private
            [0xC0000000, 24],  // 192.0.0.0/24 IETF special registry
            [0xC0000200, 24],  // 192.0.2.0/24 TEST-NET-1
            [0xC0586300, 24],  // 192.88.99.0/24 6to4 relay (deprecated)
            [0xC0A80000, 16],  // 192.168.0.0/16 private
            [0xC6120000, 15],  // 198.18.0.0/15 benchmarking
            [0xC6336400, 24],  // 198.51.100.0/24 TEST-NET-2
            [0xCB007100, 24],  // 203.0.113.0/24 TEST-NET-3
            [0xE0000000, 4],   // 224.0.0.0/4 multicast
            [0xF0000000, 4],   // 240.0.0.0/4 reserved + broadcast
        ];
        foreach ($blocked as [$network, $prefix]) {
            $shift = 32 - $prefix;
            if (($address >> $shift) === ($network >> $shift)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Public unicast IPv6 only, including the IPv4 address embedded
     * in mapped/compatible/NAT64/6to4 forms (::ffff:127.0.0.1 must not
     * slip past as a "public" IPv6 literal).
     */
    private static function isPublicIpv6(string $host): bool
    {
        $packed = inet_pton($host);
        if (!is_string($packed) || strlen($packed) !== 16) {
            return false;
        }
        /** @var list<int> $bytes */
        $bytes = array_values(unpack('C16', $packed) ?: []);
        if (count($bytes) !== 16) {
            return false;
        }
        $embedded = null;
        $head = array_slice($bytes, 0, 12);
        if ($head === [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0xFF, 0xFF]
            || $head === [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]) {
            // ::ffff:a.b.c.d (mapped) and ::a.b.c.d (compatible; this
            // also covers :: and ::1, whose embedded form is 0.0.0.x).
            $embedded = ($bytes[12] << 24) | ($bytes[13] << 16) | ($bytes[14] << 8) | $bytes[15];
        } elseif (array_slice($bytes, 0, 12) === [0x00, 0x64, 0xFF, 0x9B, 0, 0, 0, 0, 0, 0, 0, 0]) {
            // 64:ff9b::/96 NAT64 well-known prefix.
            $embedded = ($bytes[12] << 24) | ($bytes[13] << 16) | ($bytes[14] << 8) | $bytes[15];
        } elseif ($bytes[0] === 0x20 && $bytes[1] === 0x02) {
            // 2002::/16 6to4 embeds the IPv4 relay address.
            $embedded = ($bytes[2] << 24) | ($bytes[3] << 16) | ($bytes[4] << 8) | $bytes[5];
        }
        if ($embedded !== null) {
            return self::isPublicIpv4($embedded);
        }
        if ($bytes[0] === 0xFF) {
            return false; // ff00::/8 multicast
        }
        if (($bytes[0] & 0xFE) === 0xFC) {
            return false; // fc00::/7 unique local
        }
        if ($bytes[0] === 0xFE && ($bytes[1] & 0xC0) === 0x80) {
            return false; // fe80::/10 link-local
        }
        if ($bytes[0] === 0x01 && array_slice($bytes, 1, 7) === [0, 0, 0, 0, 0, 0, 0]) {
            return false; // 100::/64 discard-only
        }
        if ($bytes[0] === 0x20 && $bytes[1] === 0x01 && $bytes[2] === 0x0D && $bytes[3] === 0xB8) {
            return false; // 2001:db8::/32 documentation
        }
        if ($bytes[0] === 0x20 && $bytes[1] === 0x01 && $bytes[2] === 0x00 && ($bytes[3] & 0xFE) === 0x00) {
            return false; // 2001::/23 IETF special registry (Teredo, benchmarking, ORCHID, ...)
        }
        if ($bytes[0] === 0x3F && ($bytes[1] & 0xF0) === 0xF0) {
            return false; // 3fff::/20 documentation
        }
        if ($bytes[0] === 0x5F && $bytes[1] === 0x00) {
            return false; // 5f00::/16 SRv6 SIDs
        }
        if ($bytes[0] === 0x00 && $bytes[1] === 0x64 && $bytes[2] === 0xFF && $bytes[3] === 0x9B && $bytes[4] === 0x00 && $bytes[5] === 0x01) {
            return false; // 64:ff9b:1::/48 local-use NAT64
        }
        // Loopback/unspecified are handled by the embedded check
        // above; the filter covers any remaining reserved space PHP
        // knows about.
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Parse an attributes cell: "color=Red; size=L" (semicolon or pipe
     * separated key=value pairs, at most 20).
     *
     * @return array<string, string>
     */
    public static function parseAttributes(string $raw): array
    {
        $attributes = [];
        foreach (preg_split('/[;|]/', $raw) ?: [] as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            $pos = strpos($pair, '=');
            if ($pos === false) {
                throw new \InvalidArgumentException('attributes must use key=value pairs separated by ;');
            }
            $code = mb_strtolower(trim(substr($pair, 0, $pos)));
            $value = trim(substr($pair, $pos + 1));
            if (preg_match('/^[a-z][a-z0-9_]{0,79}$/', $code) !== 1) {
                throw new \InvalidArgumentException('attribute code is invalid: ' . $code);
            }
            if ($value === '' || mb_strlen($value) > 500) {
                throw new \InvalidArgumentException('attribute value for ' . $code . ' must be 1-500 characters');
            }
            if (isset($attributes[$code])) {
                throw new \InvalidArgumentException('attribute code is duplicated: ' . $code);
            }
            $attributes[$code] = $value;
            if (count($attributes) > 20) {
                throw new \InvalidArgumentException('attributes must contain at most 20 pairs');
            }
        }
        return $attributes;
    }

    /**
     * Parse a tags cell (comma or pipe separated, at most 20 tags).
     *
     * @return list<string>
     */
    public static function parseTags(string $raw): array
    {
        $tags = [];
        foreach (preg_split('/[,|]/', $raw) ?: [] as $tag) {
            $tag = trim($tag);
            if ($tag === '') {
                continue;
            }
            if (mb_strlen($tag) > 50) {
                throw new \InvalidArgumentException('each tag must be at most 50 characters');
            }
            if (!in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
            if (count($tags) > 20) {
                throw new \InvalidArgumentException('tags must contain at most 20 values');
            }
        }
        return $tags;
    }

    /**
     * Escape one CSV cell against spreadsheet formula injection.
     * Every cell written to a downloadable report goes through here —
     * headers, SKUs, field names and messages are just as attacker-
     * controlled as the original row cells.
     */
    public static function csvCell(string $value): string
    {
        if ($value !== '' && preg_match('/^(?:\xEF\xBB\xBF)?[\s]*[=+\-@\t\r|%]/', $value) === 1) {
            return "'" . $value;
        }
        return $value;
    }
}

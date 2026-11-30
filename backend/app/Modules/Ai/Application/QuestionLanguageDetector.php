<?php

declare(strict_types=1);

namespace App\Modules\Ai\Application;

/**
 * Small, deterministic language detector for assistant questions.
 *
 * It avoids an extra model call: scripts decide CJK/Vietnamese/German, then
 * a bounded stop-word score handles Latin-script questions. Unknown or
 * unsupported text returns null so the caller can fall back to the scope
 * locale.
 */
final class QuestionLanguageDetector
{
    /** @var array<string, list<string>> */
    private const STOPWORDS = [
        'en' => ['the', 'and', 'is', 'are', 'what', 'how', 'does', 'can', 'you', 'this', 'that', 'price', 'stock', 'available', 'order', 'shipping', 'return', 'size', 'help', 'buy'],
        'vi' => ['la', 'gi', 'gia', 'giá', 'bao', 'nhiêu', 'nhieu', 'con', 'còn', 'hang', 'hàng', 'khong', 'không', 'co', 'có', 'ship', 'giao', 'doi', 'đổi', 'tra', 'trả', 'kich', 'kích', 'thuoc', 'thước', 'mau', 'màu', 'nay', 'này', 'toi', 'tôi', 'can', 'cần', 'mua', 'duoc', 'được', 'san', 'sản', 'pham', 'phẩm'],
        'de' => ['der', 'die', 'das', 'und', 'ist', 'wie', 'was', 'fur', 'für', 'mit', 'preis', 'verfugbar', 'verfügbar', 'bestand', 'grosse', 'größe', 'hilfe', 'bestellen', 'haben', 'sie'],
        'ja' => ['これ', 'この', 'いくら', '価格', '在庫', 'サイズ', '注文', '配送', '返品', 'ですか', 'ますか', 'ください'],
        'zh' => ['这个', '价格', '库存', '尺寸', '订单', '配送', '退货', '多少', '可以', '吗', '的'],
    ];

    /** @param list<string> $supported */
    public function detect(string $text, array $supported = []): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        $supported = array_values(array_filter(array_map(
            static fn (string $value): string => strtolower(trim($value)),
            $supported,
        ), static fn (string $value): bool => $value !== ''));
        if ($supported === []) {
            $supported = ['en'];
        }

        if (preg_match('/[\x{3040}-\x{30FF}]/u', $text) === 1 && in_array('ja', $supported, true)) {
            return 'ja';
        }
        if (preg_match('/\p{Han}/u', $text) === 1 && !in_array('ja', $supported, true)) {
            return in_array('zh', $supported, true) ? 'zh' : null;
        }
        if (preg_match('/[\x{3040}-\x{30FF}]/u', $text) === 1) {
            return null;
        }
        if (preg_match('/[ăâđêôơưĂÂĐÊÔƠƯ]/u', $text) === 1) {
            return in_array('vi', $supported, true) ? 'vi' : null;
        }
        if (preg_match('/[äöüßÄÖÜ]/u', $text) === 1) {
            return in_array('de', $supported, true) ? 'de' : null;
        }
        if (preg_match('/\p{Han}/u', $text) === 1) {
            if (in_array('ja', $supported, true)) {
                foreach (self::STOPWORDS['ja'] as $word) {
                    if (str_contains($text, $word)) {
                        return 'ja';
                    }
                }
            }

            return in_array('zh', $supported, true) ? 'zh' : null;
        }

        $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [];
        $scores = [];
        foreach (self::STOPWORDS as $language => $words) {
            if (!in_array($language, $supported, true)) {
                continue;
            }
            $score = 0;
            foreach ($tokens as $token) {
                if (in_array($token, $words, true)) {
                    $score++;
                }
            }
            if ($score > 0) {
                $scores[$language] = $score;
            }
        }
        if ($scores === []) {
            return null;
        }
        arsort($scores);
        $best = (string) array_key_first($scores);
        $score = (int) reset($scores);

        return $score >= 2 ? $best : null;
    }
}

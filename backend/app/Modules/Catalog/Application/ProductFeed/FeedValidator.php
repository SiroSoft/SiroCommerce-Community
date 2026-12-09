<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\ProductFeed;

/**
 * Pre-submission diagnostics: the item-level problems that get products
 * disapproved (Google) or rejected (Meta), computed from the same items
 * the feed would publish. This is NOT a live disapproval report from
 * Merchant Center / Commerce Manager — that needs the v2 APIs and a
 * merchant account; the admin surface labels it as diagnostics.
 */
final class FeedValidator
{
    /**
     * @param list<FeedItem> $items
     * @return array{
     *   issues: list<array{severity: string, code: string, item_id: string, sku: string, message: string}>,
     *   counts: array<string, int>, by_code: array<string, int>, items_with_errors: int
     * }
     */
    public function validate(array $items, string $channel): array
    {
        $issues = [];
        $byCode = [];
        $counts = ['error' => 0, 'warning' => 0, 'info' => 0];
        $itemsWithErrors = [];
        $titleLimit = $channel === 'google' ? 150 : 200;

        $add = function (string $severity, string $code, FeedItem $item, string $message) use (&$issues, &$byCode, &$counts, &$itemsWithErrors): void {
            $counts[$severity]++;
            $byCode[$code] = ($byCode[$code] ?? 0) + 1;
            if ($severity === 'error') {
                $itemsWithErrors[$item->id] = true;
            }
            if (count($issues) < 500) {
                $issues[] = [
                    'severity' => $severity,
                    'code' => $code,
                    'item_id' => $item->id,
                    'sku' => $item->sku,
                    'message' => $message,
                ];
            }
        };

        foreach ($items as $item) {
            if ($item->title === '') {
                $add('error', 'missing_title', $item, 'Title is empty.');
            } elseif (mb_strlen($item->title) > $titleLimit) {
                $add('warning', 'title_too_long', $item, 'Title exceeds ' . $titleLimit . ' characters and will be truncated.');
            }
            if ($item->description === '' || $item->description === $item->title) {
                $add('warning', 'weak_description', $item, 'Description is empty or repeats the title.');
            }
            if ($item->link === '') {
                $add('error', 'missing_link', $item, 'No product link — set the storefront base URL in feed settings.');
            } elseif (!FeedFormat::isHttpsUrl($item->link)) {
                $add('warning', 'link_not_https', $item, 'Product link is not HTTPS; channels may reject or downgrade it.');
            }
            if ($item->imageLink === '') {
                $add('error', 'missing_image', $item, 'No product image.');
            } elseif (!FeedFormat::isHttpsUrl($item->imageLink)) {
                $add('warning', 'image_not_https', $item, 'Image link is not an absolute HTTPS URL.');
            }
            if ($item->priceMinor <= 0) {
                $add('error', 'invalid_price', $item, 'Price must be greater than zero.');
            }
            if ($item->salePriceMinor !== null && $item->salePriceMinor >= $item->priceMinor) {
                $add('error', 'sale_price_not_lower', $item, 'Sale price must be lower than the regular price.');
            }
            if ($item->gtin !== '' && !FeedFormat::isValidGtin($item->gtin)) {
                $add('error', 'invalid_gtin', $item, 'GTIN fails length/check-digit validation and will be disapproved.');
            }
            if ($item->gtin === '' && $item->mpn === '') {
                $add('warning', 'missing_identifiers', $item, 'No GTIN or MPN; identifier_exists=false limits matching and free-listing eligibility.');
            } elseif ($item->gtin === '') {
                $add('info', 'missing_gtin', $item, 'No GTIN; brand + MPN are used as identifiers.');
            }
            if ($item->brand === '') {
                $add('warning', 'missing_brand', $item, 'No brand on the product and no default brand configured.');
            }
            if ($item->channelCategory === '') {
                $add('warning', 'missing_channel_category', $item, 'No channel category mapped for this product category and no default configured.');
            }
            if ($item->availability === 'out_of_stock') {
                $add('info', 'out_of_stock', $item, 'Out of stock; included in the feed as unavailable.');
            }
            if (mb_strlen($item->id) > 50) {
                $add('error', 'id_too_long', $item, 'Item id exceeds 50 characters.');
            }
        }
        ksort($byCode);
        return [
            'issues' => $issues,
            'counts' => $counts,
            'by_code' => $byCode,
            'items_with_errors' => count($itemsWithErrors),
        ];
    }
}

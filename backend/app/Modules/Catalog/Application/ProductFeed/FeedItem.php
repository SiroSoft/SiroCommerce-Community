<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\ProductFeed;

/**
 * One sellable variant normalized for product-feed channels (Google
 * Merchant Center, Meta Catalog, and future feed templates). Money stays
 * in integer minor units of $currency until a channel formatter renders
 * it; availability is canonical (in_stock|out_of_stock|preorder|backorder)
 * and each formatter maps it to its channel vocabulary.
 */
final class FeedItem
{
    /**
     * @param list<string> $additionalImageLinks
     * @param array<string, string> $attributes color/size/material/pattern/gender/age_group
     */
    public function __construct(
        public readonly string $id,
        public readonly string $itemGroupId,
        public readonly string $productId,
        public readonly string $variantId,
        public readonly string $sku,
        public readonly string $title,
        public readonly string $description,
        public readonly string $link,
        public readonly string $imageLink,
        public readonly array $additionalImageLinks,
        public readonly string $availability,
        public readonly int $quantity,
        public readonly int $priceMinor,
        public readonly ?int $salePriceMinor,
        public readonly string $currency,
        public readonly string $condition,
        public readonly string $brand,
        public readonly string $gtin,
        public readonly string $mpn,
        public readonly string $channelCategory,
        public readonly string $productType,
        public readonly array $attributes,
        public readonly int $weightG,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'item_group_id' => $this->itemGroupId,
            'product_id' => $this->productId,
            'variant_id' => $this->variantId,
            'sku' => $this->sku,
            'title' => $this->title,
            'description' => $this->description,
            'link' => $this->link,
            'image_link' => $this->imageLink,
            'additional_image_links' => $this->additionalImageLinks,
            'availability' => $this->availability,
            'quantity' => $this->quantity,
            'price_minor' => $this->priceMinor,
            'sale_price_minor' => $this->salePriceMinor,
            'currency' => $this->currency,
            'condition' => $this->condition,
            'brand' => $this->brand,
            'gtin' => $this->gtin,
            'mpn' => $this->mpn,
            'channel_category' => $this->channelCategory,
            'product_type' => $this->productType,
            'attributes' => $this->attributes,
            'weight_g' => $this->weightG,
        ];
    }
}

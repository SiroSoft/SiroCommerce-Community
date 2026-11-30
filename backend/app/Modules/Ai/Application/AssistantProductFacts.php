<?php

declare(strict_types=1);

namespace App\Modules\Ai\Application;

/**
 * Builds the bounded, non-secret product facts shared by both assistants.
 * Exact inventory is only included for staff; shoppers get availability instead.
 */
final class AssistantProductFacts
{
    private const MAX_DESCRIPTION = 1200;
    private const MAX_OPTIONS = 8;
    private const MAX_OPTION_VALUES = 20;
    private const MAX_VARIANTS = 12;

    /**
     * @param array<string, mixed> $product
     * @return array<string, mixed>
     */
    public static function fromProduct(array $product, bool $includeStock = false): array
    {
        $status = self::text($product['status'] ?? null);
        $stock = self::stock($product['stock'] ?? null);
        $allowBackorder = self::flag($product['allow_backorder'] ?? null);
        $availability = self::availability($status, $stock, $allowBackorder);
        $facts = [
            'id' => self::text($product['id'] ?? null),
            'name' => self::text($product['name'] ?? null),
            'slug' => self::text($product['slug'] ?? null),
            'status' => $status,
            'type' => self::text($product['type'] ?? $product['product_type'] ?? null),
            'is_preorder' => self::flag($product['is_preorder'] ?? null),
            'price_minor' => self::integer($product['price_minor'] ?? $product['price'] ?? null),
            'compare_at_price_minor' => self::nullableInteger($product['compare_at_price_minor'] ?? $product['compare_at_price'] ?? null),
            'currency' => self::text($product['currency'] ?? null),
            'availability' => $availability,
            'in_stock' => $availability === 'active' || $availability === 'backorder',
            'allow_backorder' => $allowBackorder,
        ];

        if ($includeStock && $stock !== null) {
            $facts['stock'] = $stock;
        }

        $description = trim(self::text($product['description'] ?? null));
        if ($description !== '') {
            $facts['description'] = mb_substr($description, 0, self::MAX_DESCRIPTION);
        }

        $options = self::options($product['options'] ?? null);
        if ($options !== []) {
            $facts['options'] = $options;
        }

        $variants = self::variants(
            $product['variant_options'] ?? null,
            $product['variants'] ?? null,
            $allowBackorder,
        );
        if ($variants !== []) {
            $facts['variants'] = $variants;
        }

        return $facts;
    }

    /** @return list<array{name: string, values: list<string>}> */
    private static function options(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $options = [];
        foreach ($raw as $option) {
            if (!is_array($option)) {
                continue;
            }
            $name = trim(self::text($option['name'] ?? null));
            $values = [];
            foreach ((array) ($option['values'] ?? []) as $value) {
                if (!is_string($value)) {
                    continue;
                }
                $value = trim($value);
                if ($value !== '' && !in_array($value, $values, true)) {
                    $values[] = mb_substr($value, 0, 120);
                }
                if (count($values) >= self::MAX_OPTION_VALUES) {
                    break;
                }
            }
            if ($name !== '' && $values !== []) {
                $options[] = ['name' => mb_substr($name, 0, 80), 'values' => $values];
            }
            if (count($options) >= self::MAX_OPTIONS) {
                break;
            }
        }

        return $options;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function variants(mixed $shaped, mixed $raw, bool $allowBackorder): array
    {
        $variants = [];
        if (is_array($shaped)) {
            foreach ($shaped as $variant) {
                if (!is_array($variant)) {
                    continue;
                }
                $options = [];
                foreach ((array) ($variant['options'] ?? []) as $name => $value) {
                    if (is_string($name) && is_string($value) && trim($name) !== '' && trim($value) !== '') {
                        $options[$name] = mb_substr(trim($value), 0, 120);
                    }
                }
                $stock = self::stock($variant['stock'] ?? null);
                $row = [
                    'options' => $options,
                    'price_minor' => self::integer($variant['price_minor'] ?? $variant['price'] ?? null),
                    'currency' => self::text($variant['currency'] ?? null),
                    'availability' => self::availability('', $stock, $allowBackorder),
                ];
                if ($options !== []) {
                    $variants[] = $row;
                }
                if (count($variants) >= self::MAX_VARIANTS) {
                    break;
                }
            }
        }
        if ($variants !== [] || !is_array($raw)) {
            return $variants;
        }

        foreach ($raw as $variant) {
            if (!is_array($variant)) {
                continue;
            }
            $stock = self::stock($variant['stock'] ?? null);
            $variants[] = [
                'price_minor' => self::integer($variant['price_minor'] ?? $variant['price'] ?? null),
                'currency' => self::text($variant['currency'] ?? null),
                'availability' => self::availability(self::text($variant['status'] ?? null), $stock, $allowBackorder),
            ];
            if (count($variants) >= self::MAX_VARIANTS) {
                break;
            }
        }

        return $variants;
    }

    private static function availability(string $status, ?int $stock, bool $allowBackorder): string
    {
        if ($stock !== null) {
            if ($stock > 0) {
                return 'active';
            }

            return $allowBackorder ? 'backorder' : 'out_of_stock';
        }
        if (in_array($status, ['active', 'out_of_stock', 'backorder'], true)) {
            return $status;
        }

        return 'unknown';
    }

    private static function stock(mixed $value): ?int
    {
        if (is_int($value)) {
            return max(0, $value);
        }
        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        return null;
    }

    private static function integer(mixed $value): int
    {
        return self::nullableInteger($value) ?? 0;
    }

    private static function nullableInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}

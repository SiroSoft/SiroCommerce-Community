<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CatalogPdf;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/TrueTypeFont.php';
require_once __DIR__ . '/src/PdfDocument.php';
require_once __DIR__ . '/src/CatalogPdfService.php';
require_once __DIR__ . '/src/CatalogPdfController.php';

/**
 * Free Siro extension: Product Catalog PDF. The admin picks a category
 * (or all), locale and currency, toggles price/SKU/short description/
 * image, and downloads a printable A4 catalog generated from live
 * scoped product data — cover page, table of contents by category,
 * PDF outline bookmarks and page-number footers.
 *
 * No PDF dependency: the repo ships no PDF library and production has
 * no GD/intl/external renderer, so the plugin writes PDF 1.4 itself
 * with an embedded TrueType font (bundled DejaVu Sans, replaceable in
 * settings — e.g. a CJK font for ja/zh catalogs). See README for the
 * exact limits (JPEG/PNG images only, remote images never fetched).
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/catalog-pdf';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => true,
        'default_max_products' => CatalogPdfService::DEFAULT_MAX_PRODUCTS,
        'hard_max_products' => CatalogPdfService::HARD_MAX_PRODUCTS,
    ];

    public static function id(): string
    {
        return self::EXTENSION_ID;
    }

    public static function compatibleCore(): string
    {
        return '^1.0';
    }

    public static function compatibleCommerce(): string
    {
        return '^0.3';
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return [
            'id' => self::id(),
            'version' => self::VERSION,
            'requires' => ['core' => self::compatibleCore(), 'commerce' => self::compatibleCommerce()],
            'capabilities' => ['catalog-pdf:read', 'catalog-pdf:manage'],
            'permissions' => ['catalog-pdf:manage'],
            'migrations' => ['migrations/20261206240001_create_ext_catalog_pdf.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Product Catalog PDF', 'section' => 'Catalog'],
                'storefront' => [],
            ],
            'admin' => [
                'label' => 'Product Catalog PDF',
                'section' => 'Catalog',
                'panels' => [
                    ['key' => 'generate', 'title' => 'Generate catalog PDF', 'type' => 'catalog-pdf', 'endpoint' => 'admin/options', 'permission' => 'catalog-pdf:manage'],
                    ['key' => 'status', 'title' => 'Catalog PDF status', 'type' => 'stats', 'endpoint' => 'admin/status', 'permission' => 'catalog-pdf:manage'],
                    ['key' => 'generations', 'title' => 'Recent generations', 'type' => 'table', 'endpoint' => 'admin/generations', 'permission' => 'catalog-pdf:manage'],
                    ['key' => 'settings', 'title' => 'Catalog PDF settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'catalog-pdf:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, int|string|bool> */
    public function config(): array
    {
        return self::CONFIG;
    }

    /** @return array<string, \App\Contracts\PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return [];
    }

    /** @return array<string, \App\Contracts\ShippingProviderInterface> */
    public function shippingProviders(): array
    {
        return [];
    }

    public function boot(): void
    {
        // No listeners: catalogs generate per admin request.
    }

    public function shutdown(): void
    {
    }
}

<?php

declare(strict_types=1);

namespace App\Extensions\Siro\BulkProductImport;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/BulkImportValues.php';
require_once __DIR__ . '/src/BulkImportReader.php';
require_once __DIR__ . '/src/BulkImportService.php';
require_once __DIR__ . '/src/BulkImportController.php';

/**
 * Free Siro extension: Bulk Product Import. Merchants upload a CSV or
 * XLSX product sheet, map its columns to catalog fields, dry-run the
 * whole file with per-row/per-column errors, then run the import as a
 * resumable batch job with progress and history. Rows upsert by SKU
 * inside the request's store/channel/locale/currency scope, so running
 * the same file twice never duplicates a product.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/bulk-product-import';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'max_file_bytes' => 2097152,
        'max_rows' => 5000,
        'batch_size' => 200,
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
            'capabilities' => ['bulk-product-import:read', 'bulk-product-import:manage'],
            'permissions' => ['bulk-product-import:manage'],
            'migrations' => ['migrations/20261207010001_create_ext_bulk_product_import.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Bulk product import', 'section' => 'Catalog'],
                'storefront' => [],
            ],
            'admin' => [
                'label' => 'Bulk product import',
                'section' => 'Catalog',
                'panels' => [
                    ['key' => 'jobs', 'title' => 'Import jobs', 'type' => 'table', 'endpoint' => 'admin/jobs', 'permission' => 'bulk-product-import:manage'],
                    ['key' => 'status', 'title' => 'Bulk import status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'bulk-product-import:manage'],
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
        // No listeners: imports run per admin request in batches.
    }

    public function shutdown(): void
    {
    }
}

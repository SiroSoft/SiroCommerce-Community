<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\FlatRateShipping\Extension as FlatRateShippingExtension;
use App\Extensions\Siro\FlatRateShipping\FlatRateSettingsService;
use App\Modules\Checkout\Application\CheckoutService;
use App\Modules\Checkout\Application\QuoteService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Repositories\CartRepository;
use App\Repositories\InventoryRepository;
use App\Support\CommerceScope;
use Siro\Core\Container;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * H1: the checkout quote honors the flat rate when SHIPPING_PROVIDER=flat.
 *
 * Before H1 the quote priced shipping through the default provider (0) no
 * matter what SHIPPING_PROVIDER said, while the PDP estimate showed the
 * flat rate — displayed price != charged price. These tests prove the real
 * quote -> place-order path, asserting on the public values the user sees
 * (order number, shipping_minor, grand_total_minor), not internal ids.
 */
final class FlatRateQuoteIntegrationTest extends TestCase
{
    private Router $router;
    /** @var array<string, array{real: string|false, env: mixed}> */
    private array $envSnapshots = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(FlatRateShippingExtension::class);
        ExtensionRegistry::reset();
        Container::setInstance(null);
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';

        (new CartRepository())->createVariant([
            'id' => 'flat-quote-variant-1',
            'product_id' => 'flat-quote-product-1',
            'sku' => 'FLAT-Q-001',
            'price_minor' => 100000,
        ]);
        (new CartRepository())->createVariant([
            'id' => 'flat-quote-variant-free',
            'product_id' => 'flat-quote-product-free',
            'sku' => 'FLAT-Q-FREE',
            'price_minor' => 600000,
        ]);
        $inventory = new InventoryRepository();
        foreach (['flat-quote-variant-1', 'flat-quote-variant-free'] as $variantId) {
            $inventory->setOnHand($variantId, 100, 'test', 'default');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envSnapshots as $key => $snapshot) {
            $snapshot['real'] === false ? putenv($key) : putenv($key . '=' . $snapshot['real']);
            if ($snapshot['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $snapshot['env'];
            }
        }
        $this->envSnapshots = [];
        ExtensionRegistry::reset();
        parent::tearDown();
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers @param array<string, mixed> $query @return array{status: int, json: mixed} */
    private function call(string $method, string $path, array $body = [], array $headers = [], array $query = []): array
    {
        $request = new Request($method, $path, $query, $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    /** @param array<string, string> $values */
    private function env(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $this->envSnapshots)) {
                $this->envSnapshots[$key] = ['real' => getenv($key), 'env' => $_ENV[$key] ?? null];
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    private function enableFlatRate(): void
    {
        $service = new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new FlatRateShippingExtension())->manifest()));
        $service->enable(FlatRateShippingExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /** @return array{string, array<string, string>} */
    private function cartWithLine(string $variantId, int $qty): array
    {
        $cart = $this->call('POST', '/api/carts', []);
        self::assertSame(201, $cart['status']);
        $cartId = (string) $cart['json']['data']['id'];
        $headers = ['X-Cart-Token' => (string) $cart['json']['data']['access_token']];
        $line = $this->call('POST', "/api/carts/{$cartId}/lines", ['variant_id' => $variantId, 'qty' => $qty], $headers);
        self::assertSame(201, $line['status']);
        return [$cartId, $headers];
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
    }

    public function testQuoteUsesFlatRateWhenFlatIsConfigured(): void
    {
        $this->enableFlatRate();
        $this->env(['SHIPPING_PROVIDER' => 'flat']);

        [$cartId, $cartHeaders] = $this->cartWithLine('flat-quote-variant-1', 1);
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], $cartHeaders);
        self::assertSame(200, $quote['status'], (string) json_encode($quote['json']));
        // Default flat 30000 on a 100000 subtotal (below the 500000 free threshold).
        self::assertSame(30000, $quote['json']['data']['shipping_minor']);
        self::assertSame(130000, $quote['json']['data']['total_minor']);
    }

    public function testCheckoutChargesExactlyTheQuotedFlatRate(): void
    {
        $this->enableFlatRate();
        $this->env(['SHIPPING_PROVIDER' => 'flat']);

        [$cartId] = $this->cartWithLine('flat-quote-variant-1', 1);
        /** @var QuoteService $quotes */
        $quotes = Container::getInstance()->make(QuoteService::class);
        $scope = ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND'];
        $quote = $quotes->quote($cartId, null, ['scope' => $scope, 'shipping_method' => 'standard']);
        self::assertSame(30000, $quote['shipping_minor']);
        self::assertSame(130000, $quote['grand_total_minor']);

        /** @var CheckoutService $checkout */
        $checkout = Container::getInstance()->make(CheckoutService::class);
        $order = $checkout->place($cartId, 'flat-quote-place-1', null, null, $scope, 'cod');
        // Public order code, and the charged shipping/total match the quote exactly.
        self::assertMatchesRegularExpression('/^SC-[0-9A-F]{10}$/', (string) ($order['number'] ?? ''));
        self::assertSame(30000, $order['shipping_minor']);
        self::assertSame(130000, $order['grand_total_minor']);
    }

    public function testCartHttpQuoteSnapshotChargesTheSameFlatRateOnPlace(): void
    {
        $this->enableFlatRate();
        $this->env(['SHIPPING_PROVIDER' => 'flat']);

        [$cartId, $cartHeaders] = $this->cartWithLine('flat-quote-variant-1', 1);
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], $cartHeaders);
        self::assertSame(200, $quote['status']);
        self::assertSame(30000, $quote['json']['data']['shipping_minor']);

        /** @var CheckoutService $checkout */
        $checkout = Container::getInstance()->make(CheckoutService::class);
        $order = $checkout->place(
            $cartId,
            'flat-cart-quote-place-1',
            null,
            null,
            ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND'],
            'cod',
        );
        self::assertSame(30000, $order['shipping_minor']);
        self::assertSame(130000, $order['grand_total_minor']);
    }

    public function testPdpEstimateAndQuoteAgreeOnFlatRate(): void
    {
        $this->enableFlatRate();
        $this->env([
            'SHIPPING_PROVIDER' => 'flat',
            'SHIPPING_DEFAULT_WEIGHT_G' => '300',
            'SHIPPING_ORIGIN_COUNTRY' => 'VN',
            'SHIPPING_ORIGIN_REGION' => 'HN',
            'SHIPPING_ORIGIN_POSTAL_CODE' => '100000',
            'SHIPPING_ETA_MIN_DAYS' => '2',
            'SHIPPING_ETA_MAX_DAYS' => '4',
        ]);

        $estimate = $this->call('POST', '/api/storefront/shipping-estimate', [
            'variant_id' => 'flat-quote-variant-1',
            'destination' => ['country' => 'VN', 'region' => 'HN', 'postal_code' => '100000'],
        ], $this->scopeHeaders());
        self::assertSame(200, $estimate['status']);
        $data = $estimate['json']['data'];
        // PR #11 behaviour intact: flat is an estimate, never a live rate.
        self::assertTrue($data['estimated']);
        self::assertSame('flat', $data['provider']);
        self::assertSame('estimated', $data['disclaimer']);
        self::assertNull($data['fallback_reason']);
        self::assertSame(30000, $data['methods'][0]['amount_minor']);

        [$cartId, $cartHeaders] = $this->cartWithLine('flat-quote-variant-1', 1);
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], $cartHeaders);
        self::assertSame(200, $quote['status']);
        self::assertSame($data['methods'][0]['amount_minor'], $quote['json']['data']['shipping_minor']);
    }

    public function testFreeThresholdAgreesBetweenEstimateAndQuote(): void
    {
        $this->enableFlatRate();
        $this->env([
            'SHIPPING_PROVIDER' => 'flat',
            'SHIPPING_DEFAULT_WEIGHT_G' => '300',
            'SHIPPING_ORIGIN_COUNTRY' => 'VN',
            'SHIPPING_ORIGIN_REGION' => 'HN',
            'SHIPPING_ORIGIN_POSTAL_CODE' => '100000',
            'SHIPPING_ETA_MIN_DAYS' => '2',
            'SHIPPING_ETA_MAX_DAYS' => '4',
        ]);

        $estimate = $this->call('POST', '/api/storefront/shipping-estimate', [
            'variant_id' => 'flat-quote-variant-free',
            'destination' => ['country' => 'VN', 'region' => 'HN', 'postal_code' => '100000'],
        ], $this->scopeHeaders());
        self::assertSame(200, $estimate['status']);
        self::assertSame('flat-free', $estimate['json']['data']['methods'][0]['code']);
        self::assertSame(0, $estimate['json']['data']['methods'][0]['amount_minor']);

        [$cartId, $cartHeaders] = $this->cartWithLine('flat-quote-variant-free', 1);
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], $cartHeaders);
        self::assertSame(200, $quote['status']);
        self::assertSame(0, $quote['json']['data']['shipping_minor']);
        self::assertSame(600000, $quote['json']['data']['total_minor']);
    }

    public function testScopedSettingsAgreeBetweenEstimateAndQuote(): void
    {
        $this->enableFlatRate();
        $this->env([
            'SHIPPING_PROVIDER' => 'flat',
            'SHIPPING_DEFAULT_WEIGHT_G' => '300',
            'SHIPPING_ORIGIN_COUNTRY' => 'VN',
            'SHIPPING_ORIGIN_REGION' => 'HN',
            'SHIPPING_ORIGIN_POSTAL_CODE' => '100000',
            'SHIPPING_ETA_MIN_DAYS' => '2',
            'SHIPPING_ETA_MAX_DAYS' => '4',
        ]);
        (new FlatRateSettingsService())->save(
            new CommerceScope('default', 'web', 'en', 'VND'),
            ['flat_minor' => 45000, 'free_over_minor' => 700000],
        );

        $estimate = $this->call('POST', '/api/storefront/shipping-estimate', [
            'variant_id' => 'flat-quote-variant-1',
            'destination' => ['country' => 'VN', 'region' => 'HN', 'postal_code' => '100000'],
        ], $this->scopeHeaders());
        self::assertSame(200, $estimate['status']);
        self::assertSame(45000, $estimate['json']['data']['methods'][0]['amount_minor']);

        [$cartId, $cartHeaders] = $this->cartWithLine('flat-quote-variant-1', 1);
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], $cartHeaders);
        self::assertSame(200, $quote['status']);
        self::assertSame(45000, $quote['json']['data']['shipping_minor']);
        self::assertSame(145000, $quote['json']['data']['total_minor']);
    }

    public function testQuoteKeepsDefaultShippingWhenFlatIsNotConfigured(): void
    {
        $this->enableFlatRate();
        $this->env(['SHIPPING_PROVIDER' => 'native']);

        [$cartId, $cartHeaders] = $this->cartWithLine('flat-quote-variant-1', 1);
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], $cartHeaders);
        self::assertSame(200, $quote['status']);
        // Prod keeps SHIPPING_PROVIDER=native: base shipping stays 0, the
        // flat extension must not leak into the quote.
        self::assertSame(0, $quote['json']['data']['shipping_minor']);
        self::assertSame(100000, $quote['json']['data']['total_minor']);
    }

    public function testQuoteFailsLoudlyWhenFlatIsConfiguredButProviderIsMissing(): void
    {
        // Flat selected but the extension not enabled: charging 0 (free
        // shipping) silently would be a money bug, so the quote must fail
        // instead of falling back.
        $this->env(['SHIPPING_PROVIDER' => 'flat']);

        [$cartId] = $this->cartWithLine('flat-quote-variant-1', 1);
        /** @var QuoteService $quotes */
        $quotes = Container::getInstance()->make(QuoteService::class);
        $scope = ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND'];
        try {
            $quotes->quote($cartId, null, ['scope' => $scope, 'shipping_method' => 'standard']);
            self::fail('Expected a RuntimeException for the missing flat provider');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not available', $exception->getMessage());
        }
    }
}

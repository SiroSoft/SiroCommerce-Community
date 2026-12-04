<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ShippingFeeRules\Extension as ShippingFeeRulesExtension;
use App\Extensions\Siro\ShippingFeeRules\ShippingFeeRuleService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Shipping\Application\ShippingFeeAdjusterRegistry;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Shipping Fee Rules (siro/shipping-fee-rules).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionShippingFeeRulesTest: find('') guard, create name/method
 * replay + insert failure, update not-found/conflict/saved-row-missing,
 * feeFor guards, normalize/intValue coercion arms, controller
 * scope-400s + 409s + update 422, and Extension::config(). Harness
 * copied from ExtensionShippingFeeRulesTest.
 */
final class ExtensionShippingFeeRulesCoverageTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        // Loads Extension.php, which requires the self-contained src/ classes.
        class_exists(ShippingFeeRulesExtension::class);
        ExtensionRegistry::reset();
        ShippingFeeAdjusterRegistry::reset();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        ShippingFeeAdjusterRegistry::reset();
        parent::tearDown();
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array{status: int, json: mixed} */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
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

    private function service(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'ship-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'ship', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web', ?string $idempotencyKey = null): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('ship-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'ship-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableShippingFeeRules(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ShippingFeeRulesExtension())->manifest()));
        $service->enable(ShippingFeeRulesExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /** @return array<string, mixed> */
    private function ruleBody(string $name = 'COD standard'): array
    {
        return [
            'name' => $name,
            'method' => 'cod',
            'min_subtotal_minor' => 0,
            'fee_minor' => 30000,
            'free_over_minor' => 500000,
            'active' => 1,
            'priority' => 100,
        ];
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): ShippingFeeRuleService
    {
        return new ShippingFeeRuleService();
    }

    /**
     * Seed a rule row directly.
     * @param array<string, mixed> $overrides
     * @return string The row id.
     */
    private function seedRow(array $overrides = []): string
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'name' => 'Seeded rule', 'method' => 'cod',
            'min_subtotal_minor' => 0, 'fee_minor' => 30000, 'free_over_minor' => 500000,
            'active' => 1, 'priority' => 100, 'idempotency_key' => null,
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides);
        Database::table('ext_shipping_fee_rules')->insert($row);
        return (string) $row['id'];
    }

    private function dropTable(string $table): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ' . $table);
    }

    private function abortTrigger(string $name, string $table, string $when): void
    {
        Database::connection()->exec(
            'CREATE TRIGGER ' . $name . ' ' . $when . ' ON ' . $table . " BEGIN SELECT RAISE(ABORT, 'cov-abort'); END;"
        );
    }

    private function deleteTrigger(string $name, string $table, string $when): void
    {
        Database::connection()->exec(
            'CREATE TRIGGER ' . $name . ' ' . $when . ' ON ' . $table . ' BEGIN DELETE FROM ' . $table . ' WHERE id = NEW.id; END;'
        );
    }

    private function dropTrigger(string $name): void
    {
        Database::connection()->exec('DROP TRIGGER IF EXISTS ' . $name);
    }

    // ------------------------------------------------------------ find / create (38, 67, 89-95)

    public function testFindEmptyIdReturnsNull(): void
    {
        $this->enableShippingFeeRules();
        self::assertNull($this->plugin()->find($this->scope(), ''));
    }

    public function testCreateNameMethodReplayReturnsExisting(): void
    {
        $this->enableShippingFeeRules();
        $first = $this->plugin()->create($this->scope(), $this->ruleBody('Cov Rule'));
        $second = $this->plugin()->create($this->scope(), $this->ruleBody('Cov Rule'));
        self::assertSame($first['id'] ?? null, $second['id'] ?? null, 'Same scope/name/method replays the canonical row');
    }

    public function testCreateInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableShippingFeeRules();
        $this->abortTrigger('cov_trg_sfr_ins', 'ext_shipping_fee_rules', 'BEFORE INSERT');
        try {
            $this->plugin()->create($this->scope(), $this->ruleBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Shipping fee rule could not be created', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_sfr_ins');
        }
    }

    // ------------------------------------------------------------ update (109, 136-137, 141)

    public function testUpdateUnknownIdThrows(): void
    {
        $this->enableShippingFeeRules();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Shipping fee rule not found');
        $this->plugin()->update($this->scope(), 'no-such-id', ['fee_minor' => 1000]);
    }

    public function testUpdateConflictThrows(): void
    {
        $this->enableShippingFeeRules();
        $a = $this->plugin()->create($this->scope(), $this->ruleBody('Alpha'));
        $this->plugin()->create($this->scope(), $this->ruleBody('Beta'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('conflicts with an existing rule');
        $this->plugin()->update($this->scope(), (string) ($a['id'] ?? ''), ['name' => 'Beta']);
    }

    public function testUpdateSavedRowMissingThrows(): void
    {
        $this->enableShippingFeeRules();
        $id = $this->seedRow();
        $this->deleteTrigger('cov_trg_sfr_upd_del', 'ext_shipping_fee_rules', 'AFTER UPDATE');
        try {
            $this->plugin()->update($this->scope(), $id, ['fee_minor' => 99999]);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Shipping fee rule could not be updated', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_sfr_upd_del');
        }
    }

    // ------------------------------------------------------------ feeFor guards (165, 168)

    public function testFeeForUnsupportedMethodThrows(): void
    {
        $this->enableShippingFeeRules();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported shipping method');
        $this->plugin()->feeFor($this->scope(), 1000, 'teleport');
    }

    public function testFeeForNegativeSubtotalThrows(): void
    {
        $this->enableShippingFeeRules();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Subtotal must be a non-negative integer');
        $this->plugin()->feeFor($this->scope(), -1, 'cod');
    }

    // ------------------------------------------------------------ normalize / intValue arms (211, 215, 242, 253, 263-264, 266-267, 269-270, 272)

    public function testCreateShortNameThrows(): void
    {
        $this->enableShippingFeeRules();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Rule name must be between 2 and 120 characters');
        $this->plugin()->create($this->scope(), $this->ruleBody('x'));
    }

    public function testCreateUnsupportedMethodThrows(): void
    {
        $this->enableShippingFeeRules();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Method must be one of: cod, standard, express');
        $this->plugin()->create($this->scope(), array_merge($this->ruleBody(), ['method' => 'teleport']));
    }

    public function testCreateNonNumericFeeThrows(): void
    {
        $this->enableShippingFeeRules();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('fee_minor must be a non-negative integer');
        // 'abc' is not an int/bool/integral-float/numeric string, so
        // intValue falls through to null and nonNegativeInt throws.
        $this->plugin()->create($this->scope(), array_merge($this->ruleBody(), ['fee_minor' => 'abc']));
    }

    public function testCreateBadPriorityThrows(): void
    {
        $this->enableShippingFeeRules();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Priority must be between 0 and 1000');
        $this->plugin()->create($this->scope(), array_merge($this->ruleBody(), ['priority' => 1001]));
    }

    public function testCreateBoolActiveCoerces(): void
    {
        $this->enableShippingFeeRules();
        $created = $this->plugin()->create($this->scope(), array_merge($this->ruleBody(), ['active' => true]));
        self::assertSame(1, $created['active'] ?? null);
    }

    public function testCreateFloatFeeCoerces(): void
    {
        $this->enableShippingFeeRules();
        $created = $this->plugin()->create($this->scope(), array_merge($this->ruleBody(), ['fee_minor' => 100.0]));
        self::assertSame(100, $created['fee_minor'] ?? null);
    }

    public function testCreateStringFeeCoerces(): void
    {
        $this->enableShippingFeeRules();
        $created = $this->plugin()->create($this->scope(), array_merge($this->ruleBody(), ['fee_minor' => '1500']));
        self::assertSame(1500, $created['fee_minor'] ?? null);
    }

    // ------------------------------------------------------------ controller scope-400s + 409s + 422 (24-25, 44-45, 53-54, 84-89, 100-101, 104-105, 122-123)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableShippingFeeRules();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $index = $this->call('GET', '/api/ext/siro/shipping-fee-rules/rules', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $index['status'], 'index without scope: ' . json_encode($index['json']));

        $store = $this->call('POST', '/api/ext/siro/shipping-fee-rules/rules', $this->ruleBody(), $noScope);
        self::assertSame(400, $store['status'], 'store without scope: ' . json_encode($store['json']));

        $update = $this->call('PUT', '/api/ext/siro/shipping-fee-rules/rules/cov-id-1', ['fee_minor' => 100], $noScope);
        self::assertSame(400, $update['status'], 'update without scope: ' . json_encode($update['json']));

        $delete = $this->call('DELETE', '/api/ext/siro/shipping-fee-rules/rules/cov-id-1', [], $noScope);
        self::assertSame(400, $delete['status'], 'destroy without scope: ' . json_encode($delete['json']));

        $overview = $this->call('GET', '/api/ext/siro/shipping-fee-rules/admin/overview', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $overview['status'], 'overview without scope: ' . json_encode($overview['json']));
    }

    public function testStoreTableFailureReturns409(): void
    {
        $this->enableShippingFeeRules();
        // Drop before any HTTP activity in this test so the table is not locked.
        $this->dropTable('ext_shipping_fee_rules');
        $admin = $this->token('admin');
        $result = $this->call('POST', '/api/ext/siro/shipping-fee-rules/rules', $this->ruleBody(), $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    public function testUpdateInvalidActiveReturns422(): void
    {
        $this->enableShippingFeeRules();
        $admin = $this->token('admin');
        $created = $this->call('POST', '/api/ext/siro/shipping-fee-rules/rules', $this->ruleBody(), $this->headers($admin['access']));
        self::assertSame(200, $created['status'], (string) json_encode($created['json']));
        $id = (string) ($created['json']['data']['id'] ?? '');
        // 'active' has no HTTP rule, so it passes validation and the
        // service rejects it — the controller maps that to 422.
        $result = $this->call('PUT', '/api/ext/siro/shipping-fee-rules/rules/' . $id, ['active' => 'maybe'], $this->headers($admin['access']));
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    public function testUpdateConflictReturns409(): void
    {
        $this->enableShippingFeeRules();
        $admin = $this->token('admin');
        $a = $this->call('POST', '/api/ext/siro/shipping-fee-rules/rules', $this->ruleBody('Alpha'), $this->headers($admin['access']));
        self::assertSame(200, $a['status'], (string) json_encode($a['json']));
        $b = $this->call('POST', '/api/ext/siro/shipping-fee-rules/rules', $this->ruleBody('Beta'), $this->headers($admin['access']));
        self::assertSame(200, $b['status'], (string) json_encode($b['json']));
        $id = (string) ($a['json']['data']['id'] ?? '');
        $result = $this->call('PUT', '/api/ext/siro/shipping-fee-rules/rules/' . $id, ['name' => 'Beta'], $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    public function testDestroyTableFailureReturns409(): void
    {
        $this->enableShippingFeeRules();
        $this->dropTable('ext_shipping_fee_rules');
        $admin = $this->token('admin');
        $result = $this->call('DELETE', '/api/ext/siro/shipping-fee-rules/rules/cov-id-1', [], $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ Extension::config() (75)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new ShippingFeeRulesExtension())->config();
        self::assertSame(['default_method' => 'standard', 'default_fee_minor' => 0, 'default_free_over_minor' => 0], $config);
    }
}

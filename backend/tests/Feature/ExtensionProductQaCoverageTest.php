<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ProductQa\Extension as ProductQaExtension;
use App\Extensions\Siro\ProductQa\ProductQaService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Product Q&A (siro/product-qa).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionProductQaTest: submit insert failure, adminList state
 * default/bad-state/product filter, adminUpdate blank-id/bad-state/
 * answer-only-approves/answered_at-keep/saved-row-missing, normalize
 * length arms, cleanAnswer arms, idempotency-key arms, plain-text
 * script arm, controller scope-400s + 409s + adminList 422 +
 * approve action, and Extension::config(). Harness copied from
 * ExtensionProductQaTest.
 */
final class ExtensionProductQaCoverageTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(ProductQaExtension::class);
        ExtensionRegistry::reset();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        parent::tearDown();
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, json: mixed}
     */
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

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'qa-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'qa', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(?string $access = null, string $store = 'default', string $channel = 'web', ?string $key = null): array
    {
        $headers = [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $key ?? ('qa-cov-' . bin2hex(random_bytes(6))),
        ];
        if ($access !== null && $access !== '') {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'qa-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableProductQa(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ProductQaExtension())->manifest()));
        $service->enable(ProductQaExtension::id());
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
    private function questionBody(string $productId = 'p-qa-1', string $name = 'Buyer One', string $question = 'Is this machine washable?'): array
    {
        return [
            'product_id' => $productId,
            'product_slug' => 'linen-camp-shirt',
            'customer_name' => $name,
            'question' => $question,
        ];
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): ProductQaService
    {
        return new ProductQaService();
    }

    /** @return array<string, mixed> */
    private function submitRow(string $productId = 'p-qa-1'): array
    {
        return $this->plugin()->submit($this->scope(), $this->questionBody($productId), 'cov-' . bin2hex(random_bytes(6)));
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

    // ------------------------------------------------------------ submit failure (86-91)

    public function testSubmitInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableProductQa();
        $this->abortTrigger('cov_trg_pqa_ins', 'ext_product_qa', 'BEFORE INSERT');
        try {
            $this->plugin()->submit($this->scope(), $this->questionBody(), 'cov-key-' . bin2hex(random_bytes(4)));
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Product question could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_pqa_ins');
        }
    }

    // ------------------------------------------------------------ adminList arms (106, 109, 120-121)

    public function testAdminListEmptyStateDefaultsToPending(): void
    {
        $this->enableProductQa();
        $this->submitRow();
        $rows = $this->plugin()->adminList($this->scope(), '');
        self::assertCount(1, $rows);
        self::assertSame('pending', $rows[0]['state'] ?? null);
    }

    public function testAdminListBadStateThrows(): void
    {
        $this->enableProductQa();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('state must be pending, approved, rejected or all');
        $this->plugin()->adminList($this->scope(), 'bogus');
    }

    public function testAdminListFiltersByProduct(): void
    {
        $this->enableProductQa();
        $this->submitRow('p-qa-1');
        $this->submitRow('p-qa-2');
        $rows = $this->plugin()->adminList($this->scope(), 'all', 'p-qa-1');
        self::assertCount(1, $rows);
        self::assertSame('p-qa-1', $rows[0]['product_id'] ?? null);
    }

    // ------------------------------------------------------------ adminUpdate arms (138, 159, 162, 169, 177, 191)

    public function testAdminUpdateBlankIdThrows(): void
    {
        $this->enableProductQa();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Question id is required');
        $this->plugin()->adminUpdate($this->scope(), '   ', ['state' => 'approved']);
    }

    public function testAdminUpdateBadStateThrows(): void
    {
        $this->enableProductQa();
        $row = $this->submitRow();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('state must be approved or rejected');
        $this->plugin()->adminUpdate($this->scope(), (string) ($row['id'] ?? ''), ['state' => 'bogus']);
    }

    public function testAdminUpdateAnswerOnlyApproves(): void
    {
        $this->enableProductQa();
        $row = $this->submitRow();
        $updated = $this->plugin()->adminUpdate($this->scope(), (string) ($row['id'] ?? ''), ['answer' => 'Yes, it is machine washable.']);
        self::assertNotNull($updated);
        self::assertSame('approved', $updated['state'] ?? null, 'Answering without a state implies approval');
        self::assertSame('Yes, it is machine washable.', $updated['answer'] ?? null);
    }

    public function testAdminUpdateKeepsExistingAnsweredAt(): void
    {
        $this->enableProductQa();
        $row = $this->submitRow();
        $id = (string) ($row['id'] ?? '');
        $first = $this->plugin()->adminUpdate($this->scope(), $id, ['state' => 'approved', 'answer' => 'First answer.']);
        self::assertNotNull($first);
        // Backdate answered_at so the keep-vs-rewrite is observable.
        Database::table('ext_product_qa')->where('id', $id)->update(['answered_at' => '2026-01-02 03:04:05']);
        $second = $this->plugin()->adminUpdate($this->scope(), $id, ['answer' => 'Second answer.']);
        self::assertNotNull($second);
        self::assertSame('2026-01-02 03:04:05', $second['answered_at'] ?? null, 'Existing answered_at is kept');
        self::assertSame('Second answer.', $second['answer'] ?? null);
    }

    public function testAdminUpdateSavedRowMissingThrows(): void
    {
        $this->enableProductQa();
        $row = $this->submitRow();
        $this->deleteTrigger('cov_trg_pqa_upd_del', 'ext_product_qa', 'AFTER UPDATE');
        try {
            $this->plugin()->adminUpdate($this->scope(), (string) ($row['id'] ?? ''), ['state' => 'approved']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Product question could not be updated', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_pqa_upd_del');
        }
    }

    // ------------------------------------------------------------ normalize / clean arms (227, 235, 242, 270, 274, 283, 286, 297)

    public function testSubmitLongSlugThrows(): void
    {
        $this->enableProductQa();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('product_slug must be at most 160 characters');
        $this->plugin()->submit($this->scope(), array_merge($this->questionBody(), ['product_slug' => str_repeat('s', 161)]));
    }

    public function testSubmitShortNameThrows(): void
    {
        $this->enableProductQa();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('customer_name must be between 2 and 80 characters');
        $this->plugin()->submit($this->scope(), array_merge($this->questionBody(), ['customer_name' => 'x']));
    }

    public function testSubmitShortQuestionThrows(): void
    {
        $this->enableProductQa();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('question must be between 5 and 1000 characters');
        $this->plugin()->submit($this->scope(), array_merge($this->questionBody(), ['question' => 'abc']));
    }

    public function testAdminUpdateEmptyAnswerThrows(): void
    {
        $this->enableProductQa();
        $row = $this->submitRow();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('answer cannot be empty');
        $this->plugin()->adminUpdate($this->scope(), (string) ($row['id'] ?? ''), ['answer' => '   ']);
    }

    public function testAdminUpdateLongAnswerThrows(): void
    {
        $this->enableProductQa();
        $row = $this->submitRow();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('answer must be at most 2000 characters');
        $this->plugin()->adminUpdate($this->scope(), (string) ($row['id'] ?? ''), ['answer' => str_repeat('a', 2001)]);
    }

    public function testSubmitEmptyIdempotencyKeyGeneratesRandomId(): void
    {
        $this->enableProductQa();
        $row = $this->plugin()->submit($this->scope(), $this->questionBody(), '');
        self::assertSame(26, strlen((string) ($row['id'] ?? '')));
    }

    public function testSubmitInvalidIdempotencyKeyThrows(): void
    {
        $this->enableProductQa();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency-Key is invalid');
        $this->plugin()->submit($this->scope(), $this->questionBody(), 'bad key!');
    }

    public function testSubmitJavascriptQuestionThrows(): void
    {
        $this->enableProductQa();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('question must not contain scripts');
        $this->plugin()->submit($this->scope(), array_merge($this->questionBody(), ['question' => 'javascript:alert(1)']));
    }

    // ------------------------------------------------------------ controller scope-400s + 409s + 422 + action (27, 52, 55-56, 68-71, 86, 97, 100-101)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableProductQa();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $public = $this->call('GET', '/api/ext/siro/product-qa/public', [], []);
        self::assertSame(400, $public['status'], 'publicList without scope: ' . json_encode($public['json']));

        $submit = $this->call('POST', '/api/ext/siro/product-qa/public', $this->questionBody(), ['Idempotency-Key' => 'qa-cov-noscope-' . bin2hex(random_bytes(6))]);
        self::assertSame(400, $submit['status'], 'submit without scope: ' . json_encode($submit['json']));

        $list = $this->call('GET', '/api/ext/siro/product-qa/admin', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $list['status'], 'adminList without scope: ' . json_encode($list['json']));

        $update = $this->call('PUT', '/api/ext/siro/product-qa/admin/cov-id-1', ['state' => 'approved'], $noScope);
        self::assertSame(400, $update['status'], 'adminUpdate without scope: ' . json_encode($update['json']));
    }

    public function testAdminListBadStateReturns422(): void
    {
        $this->enableProductQa();
        $admin = $this->token('admin');
        $result = $this->call('GET', '/api/ext/siro/product-qa/admin', [], $this->headers($admin['access']), ['state' => 'bogus']);
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    public function testSubmitTableFailureReturns409(): void
    {
        $this->enableProductQa();
        // Drop before any HTTP activity in this test so the table is not locked.
        $this->dropTable('ext_product_qa');
        $result = $this->call('POST', '/api/ext/siro/product-qa/public', $this->questionBody(), $this->headers());
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    public function testAdminUpdateApproveAction(): void
    {
        $this->enableProductQa();
        $admin = $this->token('admin');
        $created = $this->call('POST', '/api/ext/siro/product-qa/public', $this->questionBody(), $this->headers());
        self::assertSame(201, $created['status'], (string) json_encode($created['json']));
        $id = (string) ($created['json']['data']['id'] ?? '');
        $result = $this->call('PUT', '/api/ext/siro/product-qa/admin/' . $id, ['action' => 'approve'], $this->headers($admin['access']));
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        self::assertSame('approved', $result['json']['data']['state'] ?? null);
    }

    public function testAdminUpdateTableFailureReturns409(): void
    {
        $this->enableProductQa();
        $this->dropTable('ext_product_qa');
        $admin = $this->token('admin');
        $result = $this->call('PUT', '/api/ext/siro/product-qa/admin/cov-id-1', ['state' => 'approved'], $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ Extension::config() (75)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new ProductQaExtension())->config();
        self::assertSame(['max_question_length' => 1000, 'max_answer_length' => 2000], $config);
    }
}

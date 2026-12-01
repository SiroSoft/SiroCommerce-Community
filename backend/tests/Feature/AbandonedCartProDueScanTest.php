<?php

declare(strict_types=1);

namespace Tests\Feature;

use Siro\Core\Event;
use Tests\TestCase;

/**
 * Batch 1 raise-8: Abandoned Cart Pro due-scan in `commerce:scheduled`.
 * Result key `abandoned_cart_pro_steps` must be distinct from the free
 * `abandoned_carts` key and from `review_requests`, `preorders`,
 * `gift_cards` and `gdpr_requests`.
 */
final class AbandonedCartProDueScanTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $seenProDue = [];

    /** @var array<string, string|false> */
    private array $envBackup = [];

    /** @var resource|null */
    private $heldLock = null;

    protected function setUp(): void
    {
        parent::setUp();
        // The scheduler boots the app, which re-reads DB config from env;
        // point it at this test's isolated sqlite file (Batch1PlatformEventsTest pattern).
        foreach (['DB_CONNECTION', 'DB_DATABASE'] as $key) {
            $existing = $_ENV[$key] ?? getenv($key);
            $this->envBackup[$key] = is_string($existing) ? $existing : false;
        }
        $this->setEnv(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->sqlitePath()]);
        Event::flush();
        Event::on('abandoned-cart-pro.due', function (mixed $payload): void {
            if (is_array($payload)) $this->seenProDue[] = $payload;
        });
    }

    protected function tearDown(): void
    {
        if (is_resource($this->heldLock)) {
            flock($this->heldLock, LOCK_UN);
            fclose($this->heldLock);
            $this->heldLock = null;
        }
        Event::flush();
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    private function sqlitePath(): string
    {
        $test = md5($this->name() . ':' . getmypid());
        return dirname(__DIR__, 2) . '/storage/tests/' . str_replace('\\', '_', static::class) . '_' . $test . '.db';
    }

    /** @param array<string, string> $env */
    private function setEnv(array $env): void
    {
        foreach ($env as $key => $value) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    /** @return array<string, mixed> */
    private function runScheduler(string ...$args): array
    {
        $command = new \App\Console\Commands\ScheduledCommerceOperationsCommand(dirname(__DIR__, 2));
        ob_start();
        $exit = $command->run(array_merge(['commerce:scheduled'], $args));
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    public function testSchedulerEmitsProDueEventOnNormalTick(): void
    {
        $result = $this->runScheduler('--apply', '--limit=100');

        self::assertSame(1, $result['abandoned_cart_pro_steps']['emitted'] ?? null);
        self::assertSame(1, $result['abandoned_cart_pro_steps']['processed'] ?? null);
        self::assertSame(0, $result['abandoned_cart_pro_steps']['failed'] ?? null);
        self::assertTrue($result['abandoned_cart_pro_steps']['enabled'] ?? false);
        self::assertArrayHasKey('abandoned_carts', $result);
        self::assertArrayHasKey('review_requests', $result);
        self::assertArrayHasKey('preorders', $result);
        self::assertArrayHasKey('gift_cards', $result);
        self::assertArrayHasKey('gdpr_requests', $result);

        self::assertCount(1, $this->seenProDue);
        self::assertSame(100, $this->seenProDue[0]['limit'] ?? null);
        self::assertNotEmpty($this->seenProDue[0]['at'] ?? null);
    }

    public function testSchedulerEmitsProDueEventWithConfiguredLimit(): void
    {
        $result = $this->runScheduler('--apply', '--limit=25');

        self::assertSame(1, $result['abandoned_cart_pro_steps']['emitted'] ?? null);
        self::assertCount(1, $this->seenProDue);
        self::assertSame(25, $this->seenProDue[0]['limit'] ?? null);
    }

    public function testSchedulerDryRunEmitsNoProDueEvent(): void
    {
        $result = $this->runScheduler('--dry-run', '--limit=100');

        self::assertSame(0, $result['abandoned_cart_pro_steps']['emitted'] ?? null);
        self::assertSame(0, $result['abandoned_cart_pro_steps']['processed'] ?? null);
        self::assertSame([], $this->seenProDue);
    }

    public function testSchedulerReportsZeroWhenProExtensionDisabled(): void
    {
        // No listener for the Pro tick (extension disabled: boot() never
        // registers one): the scheduler must report honest 0/0, not
        // processed=1/emitted=1 for a tick nobody handled.
        Event::flush();
        $result = $this->runScheduler('--apply', '--limit=100');

        self::assertSame(0, $result['abandoned_cart_pro_steps']['emitted'] ?? null);
        self::assertSame(0, $result['abandoned_cart_pro_steps']['processed'] ?? null);
        self::assertSame(0, $result['abandoned_cart_pro_steps']['failed'] ?? null);
        self::assertFalse($result['abandoned_cart_pro_steps']['enabled'] ?? true);
        self::assertSame([], $this->seenProDue);
    }

    public function testSchedulerLockPreventsProDueEmission(): void
    {
        $dir = dirname(__DIR__, 2) . '/storage/framework';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $handle = fopen($dir . '/commerce-scheduled.lock', 'c');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'could not hold the scheduler lock for the test');
        $this->heldLock = $handle;

        $result = $this->runScheduler('--apply', '--limit=100');

        self::assertTrue($result['locked'] ?? false);
        self::assertArrayNotHasKey('abandoned_cart_pro_steps', $result);
        self::assertSame([], $this->seenProDue);
    }
}

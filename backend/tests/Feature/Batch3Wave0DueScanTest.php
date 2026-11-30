<?php

declare(strict_types=1);

namespace Tests\Feature;

use Siro\Core\Event;
use Tests\TestCase;

/**
 * Batch 3 Wave-0 W0-G5 + W0-G6: gift-card and GDPR due-scans in
 * `commerce:scheduled` (SPEC-gift-cards §6.2, SPEC-gdpr-requests §7.2).
 * Result keys `gift_cards` + `gdpr_requests` must be distinct from each
 * other and from the existing `review_requests` + `preorders` keys (X-04).
 */
final class Batch3Wave0DueScanTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $seenGiftCardsDue = [];

    /** @var list<array<string, mixed>> */
    private array $seenGdprDue = [];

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
        Event::on('gift-cards.due', function (mixed $payload): void {
            if (is_array($payload)) $this->seenGiftCardsDue[] = $payload;
        });
        Event::on('gdpr-requests.due', function (mixed $payload): void {
            if (is_array($payload)) $this->seenGdprDue[] = $payload;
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

    public function testSchedulerEmitsBothDueEventsOnNormalTick(): void
    {
        $result = $this->runScheduler('--apply', '--limit=100');

        // X-04: both new keys present and distinct from each other and
        // from the batch-2 keys `review_requests` + `preorders`.
        self::assertSame(1, $result['gift_cards']['emitted'] ?? null);
        self::assertSame(1, $result['gift_cards']['processed'] ?? null);
        self::assertSame(0, $result['gift_cards']['failed'] ?? null);
        self::assertSame(1, $result['gdpr_requests']['emitted'] ?? null);
        self::assertSame(1, $result['gdpr_requests']['processed'] ?? null);
        self::assertSame(0, $result['gdpr_requests']['failed'] ?? null);
        self::assertArrayHasKey('review_requests', $result);
        self::assertArrayHasKey('preorders', $result);

        self::assertCount(1, $this->seenGiftCardsDue);
        self::assertSame(100, $this->seenGiftCardsDue[0]['limit'] ?? null);
        self::assertNotEmpty($this->seenGiftCardsDue[0]['at'] ?? null);
        self::assertCount(1, $this->seenGdprDue);
        self::assertSame(100, $this->seenGdprDue[0]['limit'] ?? null);
        self::assertNotEmpty($this->seenGdprDue[0]['at'] ?? null);

        // All prior result entries are still present alongside the new ones.
        foreach (['orders', 'abandoned_carts', 'review_requests', 'preorders', 'carts', 'reservations', 'promotion_expired', 'promotion_pruned', 'booking_expired', 'payments', 'subscriptions', 'jobs', 'outbox', 'webhooks', 'return_labels', 'stuck', 'cms'] as $key) {
            self::assertArrayHasKey($key, $result, 'scheduler result lost entry: ' . $key);
        }
    }

    public function testSchedulerEmitsDueEventsWithConfiguredLimit(): void
    {
        $result = $this->runScheduler('--apply', '--limit=25');

        self::assertSame(1, $result['gift_cards']['emitted'] ?? null);
        self::assertSame(1, $result['gdpr_requests']['emitted'] ?? null);
        self::assertCount(1, $this->seenGiftCardsDue);
        self::assertSame(25, $this->seenGiftCardsDue[0]['limit'] ?? null);
        self::assertCount(1, $this->seenGdprDue);
        self::assertSame(25, $this->seenGdprDue[0]['limit'] ?? null);
    }

    public function testSchedulerDryRunEmitsNeitherDueEvent(): void
    {
        $result = $this->runScheduler('--dry-run', '--limit=100');

        self::assertSame(0, $result['gift_cards']['emitted'] ?? null);
        self::assertSame(0, $result['gift_cards']['processed'] ?? null);
        self::assertSame(0, $result['gdpr_requests']['emitted'] ?? null);
        self::assertSame(0, $result['gdpr_requests']['processed'] ?? null);
        self::assertSame([], $this->seenGiftCardsDue);
        self::assertSame([], $this->seenGdprDue);
    }

    public function testSchedulerLockPreventsBothDueEmissions(): void
    {
        $dir = dirname(__DIR__, 2) . '/storage/framework';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $handle = fopen($dir . '/commerce-scheduled.lock', 'c');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'could not hold the scheduler lock for the test');
        $this->heldLock = $handle;

        $result = $this->runScheduler('--apply', '--limit=100');

        self::assertTrue($result['locked'] ?? false);
        self::assertArrayNotHasKey('gift_cards', $result);
        self::assertArrayNotHasKey('gdpr_requests', $result);
        self::assertSame([], $this->seenGiftCardsDue);
        self::assertSame([], $this->seenGdprDue);
    }
}

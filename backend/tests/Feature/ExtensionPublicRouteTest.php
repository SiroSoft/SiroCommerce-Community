<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\ExtensionIdempotencyMiddleware;
use App\Middleware\OptionalAuthMiddleware;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use Tests\TestCase;

/**
 * The 'public' route token (Wave 0 follow-up, decided by the coordinator
 * 27 Nov 2026 for Email Capture Popup): a mutating extension route that
 * must serve anonymous guests carries the explicit 'public' token instead
 * of auth/cap. QIT accepts the marker, the loader mounts the route
 * without auth middleware. A mutation route with neither auth/cap nor
 * 'public' must still fail route-auth.
 */
final class ExtensionPublicRouteTest extends TestCase
{
    public function testPublicMutationRoutePassesRouteAuth(): void
    {
        $report = $this->runGateWithRoutes(<<<'PHP'
            <?php

            declare(strict_types=1);

            use App\Extensions\Siro\ContactWidget\ContactWidgetController;

            require_once __DIR__ . '/src/ContactWidgetService.php';
            require_once __DIR__ . '/src/ContactWidgetController.php';

            return [
                ['GET', 'public', [ContactWidgetController::class, 'publicData'], ['throttle:120,1']],
                ['POST', 'subscribe', [ContactWidgetController::class, 'publicData'], ['throttle:20,1', 'public']],
            ];
            PHP);
        self::assertTrue($this->checkOk($report, 'route-auth'), (string) json_encode($report));
    }

    public function testBareMutationRouteStillFailsRouteAuth(): void
    {
        $report = $this->runGateWithRoutes(<<<'PHP'
            <?php

            declare(strict_types=1);

            use App\Extensions\Siro\ContactWidget\ContactWidgetController;

            require_once __DIR__ . '/src/ContactWidgetService.php';
            require_once __DIR__ . '/src/ContactWidgetController.php';

            return [
                ['GET', 'public', [ContactWidgetController::class, 'publicData'], ['throttle:120,1']],
                ['POST', 'subscribe', [ContactWidgetController::class, 'publicData'], ['throttle:20,1']],
            ];
            PHP);
        self::assertFalse($this->checkOk($report, 'route-auth'), (string) json_encode($report));
    }

    public function testLoaderMountsPublicRouteWithoutAuth(): void
    {
        $method = new \ReflectionMethod(ExtensionRouteLoader::class, 'middleware');
        /** @var list<mixed> $publicStack */
        $publicStack = $method->invoke(null, [], ['throttle:20,1', 'public'], 'POST');
        self::assertNotContains('auth', $publicStack);
        self::assertContains('throttle:20,1', $publicStack);
        self::assertContains(ExtensionIdempotencyMiddleware::class, $publicStack);

        /** @var list<mixed> $authedStack */
        $authedStack = $method->invoke(null, [], ['auth', 'throttle:20,1'], 'POST');
        self::assertContains('auth', $authedStack);
    }

    public function testWebhookRouteSkipsClientIdempotencyMiddleware(): void
    {
        // Provider webhooks (Shopify/Square/Razorpay/Stripe/Adyen/...)
        // cannot send auth or Idempotency-Key headers, so a POST route at
        // webhook[/…] declared 'public' is exempt from
        // ExtensionIdempotencyMiddleware — with or without the explicit
        // 'webhook' token, so a provider plugin that follows the path
        // convention is never 422'd for a header it cannot send. The
        // handler must verify the provider signature and dedupe replays
        // by provider event id itself.
        $method = new \ReflectionMethod(ExtensionRouteLoader::class, 'middleware');
        foreach (['webhook', 'webhook/{provider}', 'webhook/status', 'webhook/{store_id}/{channel_id}', 'webhook/unsubscribe'] as $path) {
            /** @var list<mixed> $stack */
            $stack = $method->invoke(null, [], ['public', 'throttle:120,1'], 'POST', $path);
            self::assertNotContains('auth', $stack, $path);
            self::assertContains('throttle:120,1', $stack, $path);
            self::assertNotContains(ExtensionIdempotencyMiddleware::class, $stack, $path);
        }
        /** @var list<mixed> $declaredStack */
        $declaredStack = $method->invoke(null, [], ['public', 'webhook', 'throttle:300,1'], 'POST', 'webhook');
        self::assertNotContains(ExtensionIdempotencyMiddleware::class, $declaredStack);
    }

    public function testWebhookExemptionDoesNotOpenOtherMutations(): void
    {
        // The exemption is narrow: only POST webhook[/…] + 'public' with
        // no auth token. Everything else keeps the Idempotency-Key
        // requirement, including a 'webhook' token planted on a
        // non-webhook path.
        $method = new \ReflectionMethod(ExtensionRouteLoader::class, 'middleware');
        $cases = [
            // Ordinary public extension mutations.
            ['POST', 'public/sessions', ['public', 'throttle:20,1']],
            ['POST', 'subscribe', ['public', 'throttle:20,1']],
            ['POST', 'public/payments', ['public', 'throttle:20,1']],
            // 'webhook' token alone cannot exempt a non-webhook path.
            ['POST', 'public/sessions', ['public', 'webhook', 'throttle:20,1']],
            ['POST', 'admin/settings', ['public', 'webhook', 'throttle:20,1']],
            // Path merely containing the word is not a webhook endpoint.
            ['POST', 'admin/register-webhooks', ['cap:shopify-connector:manage', 'throttle:10,1']],
            ['POST', 'webhooks', ['public', 'throttle:20,1']],
            ['POST', 'public/webhook', ['public', 'throttle:20,1']],
            // Webhook path without 'public', or with an auth token, is a
            // client route and keeps the key.
            ['POST', 'webhook', ['throttle:120,1']],
            ['POST', 'webhook', ['public', 'auth', 'throttle:120,1']],
            ['POST', 'webhook', ['public', 'cap:payments:manage', 'throttle:120,1']],
            ['POST', 'webhook', ['public', 'optional-auth', 'throttle:120,1']],
            // Provider deliveries are POST; other verbs keep the key.
            ['PUT', 'webhook', ['public', 'throttle:120,1']],
            ['DELETE', 'webhook/{id}', ['public', 'throttle:120,1']],
        ];
        foreach ($cases as [$verb, $path, $tokens]) {
            /** @var list<mixed> $stack */
            $stack = $method->invoke(null, [], $tokens, $verb, $path);
            self::assertContains(
                ExtensionIdempotencyMiddleware::class,
                $stack,
                $verb . ' ' . $path . ' [' . implode(',', $tokens) . '] must keep Idempotency-Key',
            );
        }
    }

    public function testEveryExtensionWebhookRouteSatisfiesExemptionPreconditions(): void
    {
        // Regression scan over every bundled extension: each POST
        // webhook[/…] route must be declared 'public' + 'webhook' with
        // no auth token, i.e. exactly the shape the loader exempts. A
        // future provider plugin that forgets the declaration fails
        // here instead of 422ing real provider deliveries in prod.
        $base = $this->basePath() . '/app/Extensions/Siro';
        $found = [];
        foreach (glob($base . '/*/routes.php') ?: [] as $file) {
            foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $line) {
                if (preg_match("/\['POST',\s*'(webhook(?:\/[^']*)?)'/", $line, $match) !== 1) {
                    continue;
                }
                $found[] = basename(dirname($file)) . ' ' . $match[1];
                self::assertStringContainsString("'public'", $line, $file . ': ' . trim($line));
                self::assertStringContainsString("'webhook'", $line, $file . ': ' . trim($line));
                self::assertDoesNotMatchRegularExpression("/'(auth|optional-auth|cap:)/", $line, $file . ': ' . trim($line));
            }
        }
        // Square, Razorpay, BNPL, Wallet, Shippo, SMS, EmailMarketingSync,
        // Shopify at minimum — the scan must not silently find nothing.
        self::assertGreaterThanOrEqual(8, count($found), implode(', ', $found));
    }

    public function testOptionalAuthMutationRoutePassesRouteAuth(): void
    {
        $report = $this->runGateWithRoutes(<<<'PHP'
            <?php

            declare(strict_types=1);

            use App\Extensions\Siro\ContactWidget\ContactWidgetController;

            require_once __DIR__ . '/src/ContactWidgetService.php';
            require_once __DIR__ . '/src/ContactWidgetController.php';

            return [
                ['GET', 'public', [ContactWidgetController::class, 'publicData'], ['throttle:120,1']],
                ['POST', 'assistant', [ContactWidgetController::class, 'publicData'], ['throttle:20,1', 'optional-auth']],
            ];
            PHP);
        self::assertTrue($this->checkOk($report, 'route-auth'), (string) json_encode($report));
    }

    public function testLoaderMountsOptionalAuthForGuestsAndMembers(): void
    {
        $method = new \ReflectionMethod(ExtensionRouteLoader::class, 'middleware');
        /** @var list<mixed> $optionalStack */
        $optionalStack = $method->invoke(null, [], ['throttle:20,1', 'optional-auth'], 'POST');
        self::assertContains(OptionalAuthMiddleware::class, $optionalStack);
        self::assertNotContains('auth', $optionalStack);
        self::assertContains('throttle:20,1', $optionalStack);
        self::assertContains(ExtensionIdempotencyMiddleware::class, $optionalStack);
    }

    /**
     * Pack a temp copy of ContactWidget with routes.php replaced, run the
     * real quality gate on it, and return the full report.
     * @return array{ok: bool, checks: list<array{name: string, ok: bool, details: list<string>}>}
     */
    private function runGateWithRoutes(string $routesPhp): array
    {
        $src = $this->basePath() . '/app/Extensions/Siro/ContactWidget';
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'public-route-' . bin2hex(random_bytes(4));
        mkdir($tmp, 0777, true);
        $this->copyDir($src, $tmp);
        file_put_contents($tmp . '/routes.php', $routesPhp);
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'public-route-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($tmp, $zip);
            self::assertTrue($pack['ok'], (string) json_encode($pack));
            return (new ExtensionQualityGate($this->basePath()))->run($zip);
        } finally {
            if (is_file($zip)) {
                @unlink($zip);
            }
            $this->removeDir($tmp);
        }
    }

    /** @param array{ok: bool, checks: list<array{name: string, ok: bool, details: list<string>}>} $report */
    private function checkOk(array $report, string $name): bool
    {
        foreach ($report['checks'] as $check) {
            if (($check['name'] ?? null) === $name) {
                return (bool) ($check['ok'] ?? false);
            }
        }
        return false;
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    private function copyDir(string $src, string $dst): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $target = $dst . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
            if ($item->isDir()) {
                mkdir($target, 0777, true);
            } else {
                copy((string) $item->getPathname(), $target);
            }
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir()) {
                rmdir((string) $item->getPathname());
            } else {
                unlink((string) $item->getPathname());
            }
        }
        rmdir($dir);
    }
}

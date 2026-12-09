<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\FormBuilder\Extension as FormBuilderExtension;
use App\Extensions\Siro\FormBuilder\FormBuilderRateLimitException;
use App\Extensions\Siro\FormBuilder\FormBuilderService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Mailer;
use Siro\Core\Database;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/form-builder: merchant-defined forms with typed fields and
 * multilingual labels, publish/unpublish, public storefront contract,
 * honeypot + rate-limit spam guards, submission inbox with status
 * workflow and CSV export, honest notification-mail outcomes, auth
 * matrix, packaging and QIT-lite.
 */
final class ExtensionFormBuilderTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> */
    private array $sentMail = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(FormBuilderExtension::class);
        ExtensionRegistry::reset();
        Mailer::reset();
        $this->sentMail = [];
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        Mailer::reset();
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        parent::tearDown();
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(ExtensionRouteLoader::class))->getProperty('mounted');
        $property->setAccessible(true);
        $property->setValue(null, null);
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, json: mixed, raw: string}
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
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'raw' => $output];
    }

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'form-builder-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'form-builder', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web', string $locale = 'en'): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => $locale,
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'form-builder-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $store = 'default', string $channel = 'web', string $locale = 'en'): array
    {
        return [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => $locale,
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'form-builder-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new FormBuilderExtension())->manifest()));
        $service->enable(FormBuilderExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    private function scope(string $locale = 'en'): CommerceScope
    {
        return new CommerceScope('default', 'web', $locale, 'USD');
    }

    /**
     * @return array<string, mixed>
     */
    private function contactForm(bool $published = true): array
    {
        return [
            'slug' => 'contact',
            'title' => 'Contact us',
            'description' => 'We reply within two business days.',
            'published' => $published,
            'success_message' => 'Thanks, we got it.',
            'fields' => [
                ['key' => 'name', 'type' => 'text', 'required' => true,
                 'labels' => ['en' => 'Your name', 'vi' => 'Họ tên'], 'min_length' => 2, 'max_length' => 80],
                ['key' => 'email', 'type' => 'email', 'required' => true, 'label' => 'Email'],
                ['key' => 'phone', 'type' => 'phone', 'required' => false, 'label' => 'Phone'],
                ['key' => 'topic', 'type' => 'select', 'required' => true, 'label' => 'Topic',
                 'options' => [
                     ['value' => 'sales', 'labels' => ['en' => 'Sales', 'vi' => 'Bán hàng']],
                     ['value' => 'support', 'label' => 'Support'],
                 ]],
                ['key' => 'channel', 'type' => 'radio', 'required' => false, 'label' => 'Preferred channel',
                 'options' => ['email', 'phone']],
                ['key' => 'interests', 'type' => 'checkbox', 'required' => false, 'label' => 'Interests',
                 'options' => ['news', 'offers']],
                ['key' => 'visit_date', 'type' => 'date', 'required' => false, 'label' => 'Visit date'],
                ['key' => 'message', 'type' => 'textarea', 'required' => true, 'label' => 'Message', 'max_length' => 500],
                ['key' => 'consent', 'type' => 'checkbox', 'required' => true, 'label' => 'I agree to be contacted'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validValues(): array
    {
        return [
            'name' => 'An Nguyen',
            'email' => 'an@example.com',
            'phone' => '+84 901 234 567',
            'topic' => 'sales',
            'channel' => 'email',
            'interests' => ['news', 'offers'],
            'visit_date' => '2026-12-20',
            'message' => 'Hello there',
            'consent' => true,
        ];
    }

    public function testManifestAndMigrationDeclareScopedFormBuilder(): void
    {
        self::assertContains(FormBuilderExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new FormBuilderExtension())->manifest();
        self::assertSame('siro/form-builder', $manifest['id']);
        self::assertSame(['form-builder:read', 'form-builder:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261206230001_create_ext_form_builder.php', $manifest['migrations'][0]);
        self::assertSame(['footer'], $manifest['slots']['storefront']);
        self::assertSame('admin/forms', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/submissions', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('admin/status', $manifest['admin']['panels'][2]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/FormBuilder/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/form-builder', $package['id'] ?? null);
        self::assertSame(['footer'], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach (['ext_form_builder_forms', 'ext_form_builder_submissions'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/form-builder/admin/forms', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/form-builder/admin/forms', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/form-builder/admin/forms', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertSame([], $allowed['json']['data']['forms']);

        $public = $this->call('GET', '/api/ext/siro/form-builder/public/forms', [], $this->scopeHeaders());
        self::assertSame(200, $public['status']);
        self::assertSame([], $public['json']['data']['forms']);
    }

    public function testCreatePublishAndPublicVisibility(): void
    {
        $this->enablePlugin();
        $service = new FormBuilderService();
        $draft = $service->saveForm($this->scope(), $this->contactForm(false));
        self::assertFalse($draft['published']);
        self::assertCount(9, $draft['fields']);
        self::assertSame([], $service->publicForms($this->scope()));
        self::assertNull($service->publicForm($this->scope(), 'contact'));
        self::assertNull($service->publicForm($this->scope(), 'no-such-form'));

        $published = $service->setPublished($this->scope(), 'contact', true);
        self::assertTrue($published['published']);
        self::assertSame([['slug' => 'contact', 'title' => 'Contact us']], $service->publicForms($this->scope()));

        $public = $service->publicForm($this->scope('vi'), 'contact');
        self::assertIsArray($public);
        self::assertArrayNotHasKey('notify_email', $public);
        self::assertSame('_hp', $public['honeypot_field']);
        // Label resolution: vi where present, en fallback otherwise.
        self::assertSame('Họ tên', $public['fields'][0]['label']);
        self::assertSame('Email', $public['fields'][1]['label']);
        self::assertSame('Bán hàng', $public['fields'][3]['options'][0]['label']);
        self::assertSame('Support', $public['fields'][3]['options'][1]['label']);
        // String options become value+label.
        self::assertSame('email', $public['fields'][4]['options'][0]['value']);
        self::assertSame('email', $public['fields'][4]['options'][0]['label']);

        $service->setPublished($this->scope(), 'contact', false);
        self::assertNull($service->publicForm($this->scope(), 'contact'));
    }

    public function testFieldDefinitionValidation(): void
    {
        $this->enablePlugin();
        $service = new FormBuilderService();
        $bad = [
            'slug with spaces' => ['slug' => 'Bad Slug', 'title' => 'X', 'fields' => [['key' => 'a', 'type' => 'text', 'label' => 'A']]],
            'missing title' => ['slug' => 'x', 'fields' => [['key' => 'a', 'type' => 'text', 'label' => 'A']]],
            'no fields' => ['slug' => 'x', 'title' => 'X', 'fields' => []],
            'bad key' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => '1bad', 'type' => 'text', 'label' => 'A']]],
            'reserved key' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => '_hp', 'type' => 'text', 'label' => 'A']]],
            'bad type' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => 'a', 'type' => 'file', 'label' => 'A']]],
            'no label' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => 'a', 'type' => 'text']]],
            'bad label locale' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => 'a', 'type' => 'text', 'labels' => ['fr' => 'A']]]],
            'duplicate key' => ['slug' => 'x', 'title' => 'X', 'fields' => [
                ['key' => 'a', 'type' => 'text', 'label' => 'A'],
                ['key' => 'a', 'type' => 'text', 'label' => 'B'],
            ]],
            'select without options' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => 'a', 'type' => 'select', 'label' => 'A']]],
            'text with options' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => 'a', 'type' => 'text', 'label' => 'A', 'options' => ['y']]]],
            'duplicate option' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => 'a', 'type' => 'radio', 'label' => 'A', 'options' => ['y', 'y']]]],
            'min over max' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => 'a', 'type' => 'text', 'label' => 'A', 'min_length' => 10, 'max_length' => 5]]],
            'bad pattern' => ['slug' => 'x', 'title' => 'X', 'fields' => [['key' => 'a', 'type' => 'text', 'label' => 'A', 'pattern' => '([']]],
            'bad notify email' => ['slug' => 'x', 'title' => 'X', 'notify_email' => 'not-an-email',
                'fields' => [['key' => 'a', 'type' => 'text', 'label' => 'A']]],
            'bad rate limit' => ['slug' => 'x', 'title' => 'X', 'rate_limit_per_hour' => 5000,
                'fields' => [['key' => 'a', 'type' => 'text', 'label' => 'A']]],
        ];
        foreach ($bad as $case => $data) {
            try {
                $service->saveForm($this->scope(), $data);
                self::fail('Expected InvalidArgumentException for ' . $case);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true, $case);
            }
        }
        self::assertSame([], $service->forms($this->scope()));
    }

    public function testSubmitValidationMatrix(): void
    {
        $this->enablePlugin();
        $service = new FormBuilderService();
        $service->saveForm($this->scope(), $this->contactForm());
        $service->saveForm($this->scope(), [
            'slug' => 'code', 'title' => 'Code', 'published' => true,
            'fields' => [['key' => 'code', 'type' => 'text', 'required' => true, 'label' => 'Code', 'pattern' => '^[A-Z]{3}-[0-9]{4}$']],
        ]);

        $ok = $service->submit($this->scope(), 'contact', ['values' => $this->validValues(), '_hp' => ''], '203.0.113.1');
        self::assertTrue($ok['accepted']);
        self::assertSame('Thanks, we got it.', $ok['success_message']);
        self::assertSame('not_requested', $ok['notification_status']);

        $cases = [
            'missing required' => ['values' => array_merge($this->validValues(), ['name' => ''])],
            'too short' => ['values' => array_merge($this->validValues(), ['name' => 'A'])],
            'bad email' => ['values' => array_merge($this->validValues(), ['email' => 'nope'])],
            'bad phone' => ['values' => array_merge($this->validValues(), ['phone' => 'call me'])],
            'bad select option' => ['values' => array_merge($this->validValues(), ['topic' => 'billing'])],
            'bad radio option' => ['values' => array_merge($this->validValues(), ['channel' => 'fax'])],
            'bad checkbox option' => ['values' => array_merge($this->validValues(), ['interests' => ['spam']])],
            'bad date' => ['values' => array_merge($this->validValues(), ['visit_date' => '2026-02-30'])],
            'consent not given' => ['values' => array_merge($this->validValues(), ['consent' => false])],
            'unknown field' => ['values' => array_merge($this->validValues(), ['hacker' => 'x'])],
            'values not object' => ['values' => 'nope'],
        ];
        foreach ($cases as $case => $data) {
            try {
                $service->submit($this->scope(), 'contact', $data, '203.0.113.2');
                self::fail('Expected InvalidArgumentException for ' . $case);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true, $case);
            }
        }
        try {
            $service->submit($this->scope(), 'code', ['values' => ['code' => 'abc-123']], '203.0.113.3');
            self::fail('Expected pattern mismatch to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        $codeOk = $service->submit($this->scope(), 'code', ['values' => ['code' => 'ABC-1234']], '203.0.113.3');
        self::assertTrue($codeOk['accepted']);

        // Optional fields may be omitted entirely.
        $minimal = $service->submit($this->scope(), 'contact', ['values' => [
            'name' => 'Bo', 'email' => 'bo@example.com', 'topic' => 'support',
            'message' => 'Hi', 'consent' => true,
        ]], '203.0.113.4');
        self::assertTrue($minimal['accepted']);
        $submissions = $service->submissions($this->scope(), 'contact');
        self::assertCount(2, $submissions);
        $minimalRow = null;
        foreach ($submissions as $row) {
            if (($row['values']['name'] ?? null) === 'Bo') {
                $minimalRow = $row;
            }
        }
        self::assertIsArray($minimalRow);
        self::assertNull($minimalRow['values']['phone']);
        self::assertSame([], $minimalRow['values']['interests']);
    }

    public function testHoneypotAndRateLimit(): void
    {
        $this->enablePlugin();
        $service = new FormBuilderService();
        $form = $this->contactForm();
        $form['rate_limit_per_hour'] = 2;
        $service->saveForm($this->scope(), $form);

        $bot = $service->submit($this->scope(), 'contact', [
            'values' => $this->validValues(), '_hp' => 'http://spam.example',
        ], '198.51.100.9');
        self::assertTrue($bot['accepted']);
        self::assertSame([], $service->submissions($this->scope(), 'contact'));

        $service->submit($this->scope(), 'contact', ['values' => $this->validValues()], '198.51.100.9');
        $service->submit($this->scope(), 'contact', ['values' => $this->validValues()], '198.51.100.9');
        try {
            $service->submit($this->scope(), 'contact', ['values' => $this->validValues()], '198.51.100.9');
            self::fail('Expected rate limit to trip');
        } catch (FormBuilderRateLimitException) {
            self::assertTrue(true);
        }
        // A different IP is not limited by the first one's submissions.
        $other = $service->submit($this->scope(), 'contact', ['values' => $this->validValues()], '198.51.100.10');
        self::assertTrue($other['accepted']);
        self::assertCount(3, $service->submissions($this->scope(), 'contact'));
    }

    public function testInboxFiltersStatusAndCsvExport(): void
    {
        $this->enablePlugin();
        $service = new FormBuilderService();
        $service->saveForm($this->scope(), $this->contactForm());
        $first = $service->submit($this->scope(), 'contact', ['values' => $this->validValues()], '203.0.113.1');
        $secondValues = $this->validValues();
        $secondValues['name'] = '=HYPERLINK("http://evil.example")';
        $secondValues['email'] = 'second@example.com';
        $second = $service->submit($this->scope(), 'contact', ['values' => $secondValues], '203.0.113.2');

        self::assertCount(2, $service->submissions($this->scope()));
        self::assertCount(2, $service->submissions($this->scope(), 'contact', 'new'));
        self::assertCount(1, $service->submissions($this->scope(), null, null, 'second@example.com'));

        $read = $service->setSubmissionStatus($this->scope(), (string) $first['id'], 'read');
        self::assertSame('read', $read['status']);
        $archived = $service->setSubmissionStatus($this->scope(), (string) $second['id'], 'archived');
        self::assertSame('archived', $archived['status']);
        self::assertCount(0, $service->submissions($this->scope(), 'contact', 'new'));
        self::assertCount(1, $service->submissions($this->scope(), 'contact', 'read'));

        try {
            $service->setSubmissionStatus($this->scope(), (string) $first['id'], 'deleted');
            self::fail('Expected invalid status to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }

        $csv = $service->exportCsv($this->scope(), 'contact');
        $lines = array_values(array_filter(explode("\r\n", trim($csv))));
        self::assertCount(3, $lines);
        self::assertStringContainsString('"form_slug"', $lines[0]);
        self::assertStringContainsString('"name"', $lines[0]);
        self::assertStringContainsString('"consent"', $lines[0]);
        self::assertStringContainsString('an@example.com', $csv);
        // Formula injection is neutralized with a leading quote.
        self::assertStringContainsString('"\'=HYPERLINK', $csv);
        self::assertStringContainsString('"news; offers"', $csv);
        self::assertStringContainsString('"yes"', $csv);

        $status = $service->status($this->scope());
        self::assertSame(1, $status['forms']);
        self::assertSame(1, $status['published_forms']);
        self::assertSame(0, $status['submissions_new']);
        self::assertSame(1, $status['submissions_read']);
        self::assertSame(1, $status['submissions_archived']);
    }

    public function testNotificationMailOutcomesAreHonest(): void
    {
        $this->enablePlugin();
        $service = new FormBuilderService();
        $form = $this->contactForm();
        $form['notify_email'] = 'owner@example.com';
        $service->saveForm($this->scope(), $form);

        // No mail provider configured in this test process: nothing is
        // sent and the submission says so instead of claiming success.
        Mailer::reset();
        $unconfigured = $service->submit($this->scope(), 'contact', ['values' => $this->validValues()], '203.0.113.1');
        if (!Mailer::isConfigured()) {
            self::assertSame('not_configured', $unconfigured['notification_status']);
        }
        self::assertSame([], $this->sentMail);

        $sent = &$this->sentMail;
        Mailer::useProvider(new class($sent) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;

            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent)
            {
                $this->sent = &$sent;
            }

            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool
            {
                $this->sent[] = $mail;
                return true;
            }
        });
        $notified = $service->submit($this->scope(), 'contact', ['values' => $this->validValues()], '203.0.113.2');
        self::assertSame('sent', $notified['notification_status']);
        self::assertCount(1, $this->sentMail);
        self::assertSame('owner@example.com', $this->sentMail[0]['to']);
        self::assertStringContainsString('An Nguyen', (string) $this->sentMail[0]['body']);

        Mailer::useProvider(new class implements MailProvider {
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool
            {
                return false;
            }
        });
        $failed = $service->submit($this->scope(), 'contact', ['values' => $this->validValues()], '203.0.113.3');
        self::assertSame('failed', $failed['notification_status']);

        $rows = $service->submissions($this->scope(), 'contact');
        $byId = [];
        foreach ($rows as $row) {
            $byId[(string) $row['id']] = $row['notification_status'];
        }
        self::assertSame('sent', $byId[(string) $notified['id']]);
        self::assertSame('failed', $byId[(string) $failed['id']]);
    }

    public function testAuditHardening(): void
    {
        $this->enablePlugin();
        $service = new FormBuilderService();
        $service->saveForm($this->scope(), $this->contactForm());

        // create_only never silently overwrites an existing slug.
        $dupe = $this->contactForm();
        $dupe['create_only'] = true;
        $dupe['title'] = 'Overwrite attempt';
        try {
            $service->saveForm($this->scope(), $dupe);
            self::fail('Expected create_only slug collision to fail');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('slug already exists', $exception->getMessage());
        }
        self::assertSame('Contact us', $service->forms($this->scope())[0]['title']);

        // Unsafe patterns are rejected at save time; safe ones keep
        // full-match semantics (HTML pattern parity) and '/' works.
        foreach (['(a+)+$', '(a|aa)+', '(.*)*', '(a?)+', '(a|)+', '(a|a)+'] as $unsafe) {
            try {
                $service->saveForm($this->scope(), [
                    'slug' => 'pattern-probe', 'title' => 'Probe',
                    'fields' => [['key' => 'code', 'type' => 'text', 'label' => 'Code', 'pattern' => $unsafe]],
                ]);
                self::fail('Expected unsafe pattern to fail: ' . $unsafe);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $service->saveForm($this->scope(), [
            'slug' => 'pattern-probe', 'title' => 'Probe', 'published' => true,
            'fields' => [['key' => 'code', 'type' => 'text', 'label' => 'Code', 'pattern' => 'a/b']],
        ]);
        $ok = $service->submit($this->scope(), 'pattern-probe', ['values' => ['code' => 'a/b']], '203.0.113.9');
        self::assertTrue($ok['accepted']);
        try {
            $service->submit($this->scope(), 'pattern-probe', ['values' => ['code' => 'xa/bx']], '203.0.113.9');
            self::fail('Expected unanchored pattern value to fail full-match');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }

        // max_length 0 would make a field impossible to fill.
        try {
            $service->saveForm($this->scope(), [
                'slug' => 'zero-max', 'title' => 'Zero',
                'fields' => [['key' => 'a', 'type' => 'text', 'label' => 'A', 'max_length' => 0]],
            ]);
            self::fail('Expected max_length 0 to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }

        // Non-string honeypot values are bot hits with the real
        // acceptance shape, and store nothing.
        $before = $service->submissionsPage($this->scope(), 'contact')['total'];
        $bot = $service->submit($this->scope(), 'contact', [
            'values' => $this->validValues(), '_hp' => ['spam'],
        ], '198.51.100.20');
        self::assertTrue($bot['accepted']);
        self::assertArrayHasKey('success_message', $bot);
        self::assertArrayHasKey('notification_status', $bot);
        self::assertSame($before, $service->submissionsPage($this->scope(), 'contact')['total']);

        // Pagination reports the unpaged total; pages do not overlap.
        for ($i = 0; $i < 3; $i++) {
            $values = $this->validValues();
            $values['email'] = 'page' . $i . '@example.com';
            $service->submit($this->scope(), 'contact', ['values' => $values], '203.0.113.2' . $i);
        }
        $page1 = $service->submissionsPage($this->scope(), 'contact', null, null, 2, 0);
        $page2 = $service->submissionsPage($this->scope(), 'contact', null, null, 2, 2);
        self::assertSame(3, $page1['total']);
        self::assertCount(2, $page1['submissions']);
        self::assertCount(1, $page2['submissions']);
        self::assertNotSame($page1['submissions'][0]['id'], $page2['submissions'][0]['id']);

        // Search treats % and _ literally on every driver.
        self::assertSame(0, $service->submissionsPage($this->scope(), 'contact', null, '%')['total']);
        self::assertSame(3, $service->submissionsPage($this->scope(), 'contact', null, '@example.com')['total']);

        // Export metadata is honest and leading-space formulas escape.
        $values = $this->validValues();
        $values['name'] = ' =2+2';
        $service->submit($this->scope(), 'contact', ['values' => $values], '203.0.113.30');
        $export = $service->exportCsvWithMeta($this->scope(), 'contact');
        self::assertSame(4, $export['total']);
        self::assertSame(4, $export['exported']);
        self::assertFalse($export['truncated']);
        // The leading space is trimmed at submit; the stored formula
        // cell is still quote-escaped in the export.
        self::assertStringContainsString('"\'=2+2"', $export['csv']);
    }

    public function testScopeIsolationAndDeleteCascadesSubmissions(): void
    {
        $this->enablePlugin();
        $service = new FormBuilderService();
        $service->saveForm($this->scope(), $this->contactForm());
        $service->submit($this->scope(), 'contact', ['values' => $this->validValues()], '203.0.113.1');

        $otherScope = new CommerceScope('other-store', 'web', 'en', 'USD');
        self::assertSame([], $service->forms($otherScope));
        self::assertNull($service->publicForm($otherScope, 'contact'));
        self::assertSame([], $service->submissions($otherScope));

        $deleted = $service->deleteForm($this->scope(), 'contact');
        self::assertTrue($deleted['deleted']);
        self::assertSame(1, $deleted['submissions_deleted']);
        self::assertSame([], $service->forms($this->scope()));
        self::assertSame([], $service->submissions($this->scope()));
    }

    public function testHttpContractEndToEnd(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');

        $saved = $this->call('POST', '/api/ext/siro/form-builder/admin/forms', $this->contactForm(false), $this->headers($admin['access']));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        self::assertFalse($saved['json']['data']['published']);

        $missing = $this->call('GET', '/api/ext/siro/form-builder/public/forms/contact', [], $this->scopeHeaders());
        self::assertSame(404, $missing['status']);

        $published = $this->call('POST', '/api/ext/siro/form-builder/admin/forms/publish',
            ['slug' => 'contact', 'published' => true], $this->headers($admin['access']));
        self::assertSame(200, $published['status']);
        self::assertTrue($published['json']['data']['published']);

        $public = $this->call('GET', '/api/ext/siro/form-builder/public/forms/contact', [], $this->scopeHeaders('default', 'web', 'vi'));
        self::assertSame(200, $public['status']);
        self::assertSame('Họ tên', $public['json']['data']['fields'][0]['label']);

        $submit = $this->call('POST', '/api/ext/siro/form-builder/public/forms/contact/submit',
            ['values' => $this->validValues(), '_hp' => ''], $this->scopeHeaders());
        self::assertSame(201, $submit['status'], (string) json_encode($submit['json']));
        self::assertTrue($submit['json']['data']['accepted']);

        $invalid = $this->call('POST', '/api/ext/siro/form-builder/public/forms/contact/submit',
            ['values' => ['name' => 'An']], $this->scopeHeaders());
        self::assertSame(422, $invalid['status']);

        $unknownForm = $this->call('POST', '/api/ext/siro/form-builder/public/forms/nope/submit',
            ['values' => $this->validValues()], $this->scopeHeaders());
        self::assertSame(404, $unknownForm['status']);

        // Malformed slugs are indistinguishable from unknown ones.
        $malformed = $this->call('POST', '/api/ext/siro/form-builder/public/forms/Bad_Slug!/submit',
            ['values' => $this->validValues()], $this->scopeHeaders());
        self::assertSame(404, $malformed['status']);

        $inbox = $this->call('GET', '/api/ext/siro/form-builder/admin/submissions', [], $this->headers($admin['access']),
            ['form_slug' => 'contact', 'status' => 'new']);
        self::assertSame(200, $inbox['status']);
        self::assertCount(1, $inbox['json']['data']['submissions']);
        self::assertArrayHasKey('table', $inbox['json']['data']);
        $submissionId = $inbox['json']['data']['submissions'][0]['id'];

        $statusUpdate = $this->call('POST', '/api/ext/siro/form-builder/admin/submissions/status',
            ['id' => $submissionId, 'status' => 'read'], $this->headers($admin['access']));
        self::assertSame(200, $statusUpdate['status']);
        self::assertSame('read', $statusUpdate['json']['data']['status']);

        $export = $this->call('GET', '/api/ext/siro/form-builder/admin/submissions/export', [],
            $this->headers($admin['access']), ['form_slug' => 'contact']);
        self::assertSame(200, $export['status']);
        self::assertStringContainsString('an@example.com', $export['raw']);
        self::assertStringContainsString('"form_slug"', $export['raw']);

        $forms = $this->call('GET', '/api/ext/siro/form-builder/admin/forms', [], $this->headers($admin['access']));
        self::assertArrayHasKey('table', $forms['json']['data']);
        $status = $this->call('GET', '/api/ext/siro/form-builder/admin/status', [], $this->headers($admin['access']));
        self::assertSame(1, $status['json']['data']['published_forms']);
        self::assertArrayHasKey('table', $status['json']['data']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/FormBuilder';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'form-builder-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok']);
            $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
            self::assertTrue($report['ok'], (string) json_encode($report));
            $checks = array_column($report['checks'], 'ok', 'name');
            self::assertTrue($checks['package']);
            self::assertTrue($checks['store-scope']);
            self::assertTrue($checks['route-auth']);
            self::assertTrue($checks['secret-scan']);
            self::assertTrue($checks['php-lint']);
        } finally {
            if (is_file($zip)) {
                @unlink($zip);
            }
        }
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->call('POST', '/api/ext/siro/form-builder/admin/forms', $this->contactForm(), $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(FormBuilderExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/form-builder/admin/forms', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(FormBuilderExtension::id(), true);
        foreach (['ext_form_builder_forms', 'ext_form_builder_submissions'] as $table) {
            self::assertSame([], $this->tableNamesLike($table), $table);
        }
    }
}

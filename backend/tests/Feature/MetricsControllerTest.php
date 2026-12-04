<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\MetricsController;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/**
 * MetricsController gap coverage: the Prometheus render path over a real
 * on-disk snapshot (counters / histograms / gauges, label edge cases,
 * non-finite and mistyped values, empty / corrupt snapshot files).
 */
final class MetricsControllerTest extends TestCase
{
    private MetricsController $controller;

    private string $metricsFile;

    /** @var array<string, string|null> */
    private array $envBackup = [];

    private const ENV_KEYS = ['METRICS_TOKEN', 'APP_ENV'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new MetricsController();
        $this->metricsFile = dirname(__DIR__, 2) . '/storage/framework/metrics.json';
        // Other lane-A classes (CommerceCommands, scheduler) enable
        // Metrics persistence process-wide, so counters flushed by earlier
        // tests can leave a snapshot behind. Remove it up front so the
        // missing/empty/corrupt-file tests are order-independent.
        if (is_file($this->metricsFile)) {
            unlink($this->metricsFile);
        }
        foreach (self::ENV_KEYS as $key) {
            $value = getenv($key);
            $this->envBackup[$key] = $value === false ? null : $value;
        }
        unset($_ENV['METRICS_TOKEN']);
        putenv('METRICS_TOKEN');
    }

    protected function tearDown(): void
    {
        if (is_file($this->metricsFile)) {
            unlink($this->metricsFile);
        }
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    private function writeSnapshot(string $raw): void
    {
        $dir = dirname($this->metricsFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($this->metricsFile, $raw);
    }

    /** @param array<string, mixed> $data */
    private function writeSnapshotArray(array $data): void
    {
        $this->writeSnapshot((string) json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function body(Response $response): string
    {
        $property = new \ReflectionProperty(Response::class, 'rawContent');
        $property->setAccessible(true);
        return (string) $property->getValue($response);
    }

    private function scrape(): Response
    {
        return $this->controller->index(new Request('GET', '/metrics'));
    }

    public function testIndexWithoutSnapshotFile(): void
    {
        $response = $this->scrape();
        self::assertSame(200, $response->statusCode());
        self::assertSame('', $this->body($response));
    }

    public function testIndexEmptySnapshotFile(): void
    {
        $this->writeSnapshot('');
        $response = $this->scrape();
        self::assertSame(200, $response->statusCode());
        self::assertSame('', $this->body($response));
    }

    public function testIndexInvalidSnapshotJson(): void
    {
        $this->writeSnapshot('not json{');
        $response = $this->scrape();
        self::assertSame(200, $response->statusCode());
        self::assertSame('', $this->body($response));
    }

    public function testIndexRendersCountersAndGauges(): void
    {
        $this->writeSnapshotArray([
            'counters' => [
                'http_requests::method=GET,route=/api' => [
                    'value' => 42, 'help' => 'Total HTTP requests',
                    'labels' => ['method' => 'GET', 'route' => '/api'],
                ],
                'http_requests_total' => ['value' => 7],
                'fallback_labels::method=POST' => ['value' => 2],
                '9lives' => ['value' => 3],
                '!!!' => ['value' => 1],
                'bad_entry' => 'not-an-array',
                'empty_help::' => ['value' => 5, 'help' => ''],
                'weird_value' => ['value' => []],
                'float_value' => ['value' => 4.5],
                'label_edge' => ['value' => 1, 'labels' => ['' => 'v', '9lives' => 'x', '__secret' => 'z']],
                '' => ['value' => 1],
            ],
            'gauges' => [
                'queue_depth' => ['value' => 9],
                '!!!' => ['value' => 1],
                'bad_gauge' => 123,
            ],
        ]);
        $response = $this->scrape();
        self::assertSame(200, $response->statusCode());
        $body = $this->body($response);

        self::assertStringContainsString('# HELP siro_http_requests Total HTTP requests', $body);
        self::assertStringContainsString('# TYPE siro_http_requests counter', $body);
        self::assertStringContainsString('siro_http_requests{method="GET",route="/api"} 42', $body);
        self::assertStringContainsString('siro_http_requests_total 7', $body);
        self::assertStringContainsString('siro_fallback_labels{method="POST"} 2', $body);
        self::assertStringContainsString('siro__9lives 3', $body);
        self::assertStringContainsString('# HELP siro_empty_help SiroCommerce metric', $body);
        self::assertStringContainsString('siro_weird_value 0', $body);
        self::assertStringContainsString('siro_float_value 4.5', $body);
        // '' label name dropped, 9lives prefixed, __secret dropped.
        self::assertStringContainsString('siro_label_edge{_9lives="x"} 1', $body);
        self::assertStringNotContainsString('!!!', $body);
        self::assertStringNotContainsString('bad_entry', $body);
        self::assertStringNotContainsString('__secret', $body);
        self::assertStringContainsString('# HELP siro_queue_depth Gauge queue_depth', $body);
        self::assertStringContainsString('# TYPE siro_queue_depth gauge', $body);
        self::assertStringContainsString('siro_queue_depth 9', $body);
        self::assertStringNotContainsString('bad_gauge', $body);
    }

    public function testIndexRendersHistogramsWithEdgeValues(): void
    {
        // Raw JSON so 1e999 decodes to INF (json_encode cannot emit it).
        $this->writeSnapshot('{"counters":{"inf_value":{"value":1e999}},"histograms":{'
            . '"http_duration":{"buckets":[0.1,0.5,1],"values":{"method=GET":[1,2,3],"method=POST":"nope","method=PUT":[1e999],"method=DELETE":["3"],"method=PATCH":[true],"method=OPTIONS":[null]},"sum":{"method=GET":4.5,"method=PUT":1e999,"method=DELETE":"2.5","method=PATCH":true,"method=OPTIONS":null},"count":{"method=GET":6},"help":"Request duration"},'
            . '"!!!":{"buckets":[],"values":{},"count":{}},'
            . '"empty_series":{"buckets":[1],"values":{},"count":{}},'
            . '"bad_buckets":{"buckets":"nope","values":{"a=b":[1]},"sum":{},"count":{"a=b":1}},'
            . '"bad_values":{"buckets":[1],"values":"nope","sum":{},"count":{}}}}');
        $response = $this->scrape();
        self::assertSame(200, $response->statusCode());
        $body = $this->body($response);

        self::assertStringContainsString('siro_inf_value 0', $body);
        self::assertStringContainsString('# HELP siro_http_duration Request duration', $body);
        self::assertStringContainsString('# TYPE siro_http_duration histogram', $body);
        self::assertStringContainsString('siro_http_duration_bucket{method="GET",le="0.1"} 1', $body);
        self::assertStringContainsString('siro_http_duration_bucket{method="GET",le="0.5"} 3', $body);
        self::assertStringContainsString('siro_http_duration_bucket{method="GET",le="1"} 6', $body);
        self::assertStringContainsString('siro_http_duration_bucket{method="GET",le="+Inf"} 6', $body);
        self::assertStringContainsString('siro_http_duration_sum{method="GET"} 4.5', $body);
        self::assertStringContainsString('siro_http_duration_count{method="GET"} 6', $body);
        // Non-array per-series values fall back to empty buckets.
        self::assertStringContainsString('siro_http_duration_bucket{method="POST",le="+Inf"} 0', $body);
        // INF / string / bool / null values coerce to numbers.
        self::assertStringContainsString('siro_http_duration_count{method="PUT"} 0', $body);
        self::assertStringContainsString('siro_http_duration_count{method="DELETE"} 3', $body);
        self::assertStringContainsString('siro_http_duration_sum{method="DELETE"} 2.5', $body);
        self::assertStringContainsString('siro_http_duration_count{method="PATCH"} 1', $body);
        self::assertStringContainsString('siro_http_duration_sum{method="PATCH"} 1', $body);
        self::assertStringContainsString('siro_http_duration_count{method="OPTIONS"} 0', $body);
        // Non-array buckets still emit the +Inf / sum / count lines.
        self::assertStringContainsString('siro_bad_buckets_bucket{a="b",le="+Inf"} 1', $body);
        self::assertStringNotContainsString('empty_series', $body);
        self::assertStringNotContainsString('bad_values', $body);
    }

    public function testIndexTokenAuth(): void
    {
        $_ENV['METRICS_TOKEN'] = 'secret-token';
        putenv('METRICS_TOKEN=secret-token');

        $noToken = $this->controller->index(new Request('GET', '/metrics'));
        self::assertSame(401, $noToken->statusCode());

        $wrong = new Request('GET', '/metrics', [], ['X-Metrics-Token' => 'nope']);
        self::assertSame(403, $this->controller->index($wrong)->statusCode());

        $bearer = new Request('GET', '/metrics', [], ['Authorization' => 'Bearer secret-token']);
        self::assertSame(200, $this->controller->index($bearer)->statusCode());

        $header = new Request('GET', '/metrics', [], ['X-Metrics-Token' => 'secret-token']);
        self::assertSame(200, $this->controller->index($header)->statusCode());
    }
}

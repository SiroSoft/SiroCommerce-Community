<?php

declare(strict_types=1);

namespace Tests\Support;

use Siro\Core\Http;

/**
 * Local stub HTTP(S) server for coverage tests of HTTP transports.
 *
 * Plain HTTP on 127.0.0.1:18931 (php -S) plus TLS termination on
 * 127.0.0.1:18932 via socat (self-signed cert, CN 127.0.0.1).
 * Transports that require https:// base URLs use the TLS port; the Siro Http
 * client needs Http::verify(false) for the self-signed cert.
 *
 * NOTE: Http::disableSsrfProtection()/verify() are process-global one-way
 * switches in Siro Core. No test in this repo asserts SSRF blocking or TLS
 * verification behaviour (verified 3 Dec 2026), so flipping them here is
 * safe for the suite; the switches are only flipped by test classes that
 * actually hit this stub.
 */
final class StubServer
{
    public const HTTP_PORT = 18931;
    public const TLS_PORT = 18932;

    public static function httpBase(): string
    {
        return 'http://127.0.0.1:' . self::HTTP_PORT;
    }

    public static function tlsBase(): string
    {
        return 'https://127.0.0.1:' . self::TLS_PORT;
    }

    /** @var array<string, resource> */
    private static array $processes = [];

    private static string $captureFile = '';

    public static function captureFile(): string
    {
        if (self::$captureFile === '') {
            self::$captureFile = sys_get_temp_dir() . '/siro-stub-capture-' . getmypid() . '.jsonl';
        }
        return self::$captureFile;
    }

    public static function start(): void
    {
        if (isset(self::$processes['http'])) {
            return;
        }
        $capture = self::captureFile();
        @unlink($capture);
        $router = dirname(__DIR__) . '/Support/stub-router.php';
        $env = array_merge(getenv(), ['SIRO_STUB_CAPTURE' => $capture]);
        // Unset proxy vars for the server child (irrelevant, but keeps logs clean).
        $http = proc_open(
            ['php8.3', '-S', '127.0.0.1:' . self::HTTP_PORT, $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/tmp/siro-stub-http.log', 'w'], 2 => ['file', '/tmp/siro-stub-http.log', 'w']],
            $pipes,
            null,
            $env,
        );
        if (!is_resource($http)) {
            throw new \RuntimeException('Stub HTTP server failed to start');
        }
        self::$processes['http'] = $http;
        $pem = self::certPem();
        $tls = proc_open(
            ['socat', 'OPENSSL-LISTEN:' . self::TLS_PORT . ',cert=' . $pem . ',verify=0,fork', 'TCP:127.0.0.1:' . self::HTTP_PORT],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/tmp/siro-stub-tls.log', 'w'], 2 => ['file', '/tmp/siro-stub-tls.log', 'w']],
            $pipes,
        );
        if (!is_resource($tls)) {
            throw new \RuntimeException('Stub TLS terminator failed to start');
        }
        self::$processes['tls'] = $tls;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $body = self::probe();
            if (is_string($body) && str_contains($body, '"ok":true') && self::probeTls()) {
                return;
            }
            usleep(100000);
        }
        throw new \RuntimeException('Stub server did not become ready in 10s');
    }

    public static function stop(): void
    {
        foreach (self::$processes as $proc) {
            if (is_resource($proc)) {
                proc_terminate($proc);
                proc_close($proc);
            }
        }
        self::$processes = [];
    }

    /** @return array<int, array<string, mixed>> */
    public static function captured(): array
    {
        $file = self::captureFile();
        if (!is_file($file)) {
            return [];
        }
        $rows = [];
        foreach (explode("\n", (string) file_get_contents($file)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }
        return $rows;
    }

    public static function clearCaptured(): void
    {
        @unlink(self::captureFile());
    }

    /** @return array<string, mixed>|null */
    public static function lastCaptured(): ?array
    {
        $rows = self::captured();
        $last = end($rows);
        return is_array($last) ? $last : null;
    }

    private static function probe(): ?string
    {
        $context = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
        $body = @file_get_contents(self::httpBase() . '/__probe', false, $context);
        return is_string($body) ? $body : null;
    }

    private static function probeTls(): bool
    {
        $ch = curl_init(self::tlsBase() . '/__probe');
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT => 2,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code === 200 && is_string($body) && str_contains($body, '"ok":true');
    }

    private static function certPem(): string
    {
        $dir = sys_get_temp_dir() . '/siro-stub-tls';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $pem = $dir . '/combined.pem';
        if (!is_file($pem)) {
            $key = $dir . '/key.pem';
            $crt = $dir . '/cert.pem';
            $cmd = 'openssl req -x509 -newkey rsa:2048 -keyout ' . escapeshellarg($key)
                . ' -out ' . escapeshellarg($crt)
                . ' -days 2 -nodes -subj "/CN=127.0.0.1" -addext "subjectAltName=IP:127.0.0.1,DNS:localhost" 2>/dev/null';
            exec($cmd, $out, $code);
            if ($code !== 0 || !is_file($crt) || !is_file($key)) {
                throw new \RuntimeException('Failed to generate stub TLS cert');
            }
            file_put_contents($pem, (string) file_get_contents($crt) . (string) file_get_contents($key));
        }
        return $pem;
    }

    /** Call Http statics once per process for stub TLS. */
    public static function allowStubTls(): void
    {
        Http::disableSsrfProtection();
        Http::verify(false);
    }
}

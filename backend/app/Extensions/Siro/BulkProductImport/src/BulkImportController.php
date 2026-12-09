<?php

declare(strict_types=1);

namespace App\Extensions\Siro\BulkProductImport;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Admin HTTP layer for bulk product import. Uploads arrive as multipart
 * form data: `file` plus JSON-encoded `mapping` / `settings` fields.
 * All authorization is the route capability; this class only shapes
 * input/output.
 */
final class BulkImportController extends Controller
{
    public function __construct(private readonly BulkImportService $service = new BulkImportService())
    {
    }

    public function status(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->status($scope);
        return $this->success($status + ['table' => $this->statusTable($status)], 'Bulk import status');
    }

    public function template(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $format = strtolower($this->queryString($request, 'format') ?? 'csv');
        try {
            if ($format === 'xlsx') {
                return Response::raw(
                    $this->service->templateXlsx(),
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                )
                    ->header('Content-Disposition', 'attachment; filename="bulk-product-import-template.xlsx"')
                    ->header('Cache-Control', 'private, no-store');
            }
            if ($format !== 'csv') {
                return $this->error('format must be csv or xlsx', 422);
            }
            return Response::raw($this->service->templateCsv(), 'text/csv; charset=utf-8')
                ->header('Content-Disposition', 'attachment; filename="bulk-product-import-template.csv"')
                ->header('Cache-Control', 'private, no-store');
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 500);
        }
    }

    public function preview(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $upload = $this->upload($request);
        if ($upload instanceof Response) {
            return $upload;
        }
        try {
            return $this->success(
                $this->service->preview($scope, $upload['filename'], $upload['bytes']),
                'Import file preview',
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function validateImport(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $upload = $this->upload($request);
        if ($upload instanceof Response) {
            return $upload;
        }
        try {
            return $this->success(
                $this->service->validate(
                    $scope,
                    $upload['filename'],
                    $upload['bytes'],
                    $this->jsonField($request, 'mapping'),
                    $this->jsonField($request, 'settings'),
                ),
                'Import dry run completed',
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function createJob(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $upload = $this->upload($request);
        if ($upload instanceof Response) {
            return $upload;
        }
        try {
            $job = $this->service->createJob(
                $scope,
                $this->actor($request),
                $upload['filename'],
                $upload['bytes'],
                $this->jsonField($request, 'mapping'),
                $this->jsonField($request, 'settings'),
            );
            return $this->success($job, 'Import job created', 201);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function jobs(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $page = $this->service->jobs(
            $scope,
            $this->queryInt($request, 'limit', 50),
            $this->queryInt($request, 'offset', 0),
        );
        return $this->success($page + ['table' => $this->jobsTable($page['jobs'])], 'Import jobs');
    }

    public function job(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $job = $this->service->job($scope, $this->jobId($request));
        if ($job === null) {
            return $this->error('Import job not found', 404);
        }
        return $this->success($job, 'Import job');
    }

    public function processJob(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate(['batch_size' => 'nullable']);
        $batchSize = is_numeric($data['batch_size'] ?? null) ? (int) $data['batch_size'] : BulkImportService::BATCH_SIZE;
        try {
            return $this->success(
                $this->service->processJob($scope, $this->jobId($request), $batchSize),
                'Import batch processed',
            );
        } catch (BulkImportConflictException $exception) {
            return $this->error($exception->getMessage(), 409);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 404);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 500);
        }
    }

    public function cancelJob(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->cancelJob($scope, $this->jobId($request)), 'Import job cancelled');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 404);
        }
    }

    public function deleteJob(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->deleteJob($scope, $this->jobId($request)), 'Import job deleted');
        } catch (\InvalidArgumentException $exception) {
            $status = str_contains($exception->getMessage(), 'not found') ? 404 : 422;
            return $this->error($exception->getMessage(), $status);
        }
    }

    public function errorReport(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $csv = $this->service->errorReportCsv($scope, $this->jobId($request));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 404);
        }
        return Response::raw($csv, 'text/csv; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="bulk-import-errors-'
                . (preg_replace('/[^A-Za-z0-9._-]/', '', $this->jobId($request)) ?? '') . '.csv"')
            ->header('Cache-Control', 'private, no-store');
    }

    // -- helpers -------------------------------------------------------------------

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    /** @return array{filename: string, bytes: string}|Response */
    private function upload(Request $request): array|Response
    {
        $file = $request->file('file');
        if ($file === null || !$file->isValid()) {
            // API clients may send the sheet inline instead of multipart:
            // `content` for CSV text, `content_base64` for XLSX bytes.
            $body = $request->body();
            $filename = is_string($body['filename'] ?? null) && $body['filename'] !== ''
                ? $body['filename'] : 'import.csv';
            if (is_string($body['content_base64'] ?? null) && $body['content_base64'] !== '') {
                $decoded = base64_decode($body['content_base64'], true);
                if (!is_string($decoded) || $decoded === '') {
                    return $this->error('content_base64 is not valid base64', 422);
                }
                if (strlen($decoded) > BulkImportReader::MAX_BYTES) {
                    return $this->error('File exceeds the 2MB limit', 422);
                }
                return ['filename' => $filename, 'bytes' => $decoded];
            }
            if (is_string($body['content'] ?? null) && $body['content'] !== '') {
                if (strlen($body['content']) > BulkImportReader::MAX_BYTES) {
                    return $this->error('File exceeds the 2MB limit', 422);
                }
                return ['filename' => $filename, 'bytes' => $body['content']];
            }
            return $this->error('A CSV or XLSX file upload is required', 422);
        }
        if ($file->getSize() > BulkImportReader::MAX_BYTES) {
            return $this->error('File exceeds the 2MB limit', 422);
        }
        $bytes = file_get_contents($file->getPathname());
        if (!is_string($bytes) || $bytes === '') {
            return $this->error('Uploaded file could not be read', 422);
        }
        $filename = $file->getClientOriginalName();
        return ['filename' => $filename !== '' ? $filename : 'import.csv', 'bytes' => $bytes];
    }

    /** @return array<string, mixed> */
    private function jsonField(Request $request, string $key): array
    {
        $body = $request->body();
        $value = $body[$key] ?? null;
        if (is_array($value)) {
            /** @var array<string, mixed> $value */
            return $value;
        }
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                return $decoded;
            }
            throw new \InvalidArgumentException($key . ' must be a JSON object');
        }
        return [];
    }

    private function actor(Request $request): string
    {
        $user = $request->user();
        if (is_array($user)) {
            foreach (['email', 'name', 'id'] as $key) {
                if (is_string($user[$key] ?? null) && $user[$key] !== '') {
                    return $user[$key];
                }
            }
        }
        return 'admin';
    }

    private function jobId(Request $request): string
    {
        $id = $request->param('id', '');
        return is_string($id) ? $id : '';
    }

    private function queryInt(Request $request, string $key, int $default): int
    {
        $value = $request->query($key);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return $default;
    }

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query($key);
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param list<array<string, mixed>> $jobs
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function jobsTable(array $jobs): array
    {
        $columns = [
            ['key' => 'filename', 'label' => 'File'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'progress', 'label' => 'Progress'],
            ['key' => 'created', 'label' => 'Created'],
            ['key' => 'updated', 'label' => 'Updated'],
            ['key' => 'skipped', 'label' => 'Skipped'],
            ['key' => 'failed', 'label' => 'Failed'],
            ['key' => 'created_at', 'label' => 'Started'],
        ];
        $rows = [];
        foreach ($jobs as $job) {
            $rows[] = [
                'filename' => $this->cell($job['filename'] ?? null),
                'status' => $this->cell($job['status'] ?? null),
                'progress' => $this->cell($job['processed_rows'] ?? null) . '/' . $this->cell($job['total_rows'] ?? null),
                'created' => $this->cell($job['created_count'] ?? null),
                'updated' => $this->cell($job['updated_count'] ?? null),
                'skipped' => $this->cell($job['skipped_count'] ?? null),
                'failed' => $this->cell($job['failed_count'] ?? null),
                'created_at' => $this->cell($job['created_at'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param array<string, mixed> $status
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function statusTable(array $status): array
    {
        $columns = [
            ['key' => 'jobs_total', 'label' => 'Import jobs'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'locale', 'label' => 'Locale'],
        ];
        return [
            'columns' => $columns,
            'rows' => [[
                'jobs_total' => $this->cell($status['jobs_total'] ?? null),
                'currency' => $this->cell($status['currency'] ?? null),
                'locale' => $this->cell($status['locale'] ?? null),
            ]],
        ];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}

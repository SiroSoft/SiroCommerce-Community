<?php

declare(strict_types=1);

namespace App\Extensions\Siro\FormBuilder;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

final class FormBuilderController extends Controller
{
    public function __construct(private readonly FormBuilderService $service = new FormBuilderService())
    {
    }

    public function forms(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $forms = $this->service->forms($scope);
        return $this->success(['forms' => $forms, 'table' => $this->formsTable($forms)], 'Forms');
    }

    public function saveForm(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'slug' => 'required|string|max:80',
            'title' => 'nullable|string|max:191',
            'description' => 'nullable|string|max:2000',
            'fields' => 'nullable|array',
            'published' => 'nullable',
            'create_only' => 'nullable',
            'notify_email' => 'nullable|string|max:191',
            'success_message' => 'nullable|string|max:500',
            'rate_limit_per_hour' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->saveForm($scope, $data), 'Form saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function publishForm(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'slug' => 'required|string|max:80',
            'published' => 'required',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $slug = is_string($data['slug'] ?? null) ? $data['slug'] : '';
            $published = $this->strictBool($data['published'] ?? null);
            return $this->success(
                $this->service->setPublished($scope, $slug, $published),
                $published ? 'Form published' : 'Form unpublished',
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function deleteForm(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['slug' => 'required|string|max:80']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $slug = is_string($data['slug'] ?? null) ? $data['slug'] : '';
            return $this->success($this->service->deleteForm($scope, $slug), 'Form deleted');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function submissions(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $page = $this->service->submissionsPage(
                $scope,
                $this->queryString($request, 'form_slug'),
                $this->queryString($request, 'status'),
                $this->queryString($request, 'q'),
                $this->queryInt($request, 'limit', 200),
                $this->queryInt($request, 'offset', 0),
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(
            $page + ['table' => $this->submissionsTable($page['submissions'])],
            'Submissions',
        );
    }

    public function submissionStatus(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'id' => 'required|string|max:64',
            'status' => 'required|string|max:16',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $id = is_string($data['id'] ?? null) ? $data['id'] : '';
            $status = is_string($data['status'] ?? null) ? $data['status'] : '';
            return $this->success($this->service->setSubmissionStatus($scope, $id, $status), 'Submission updated');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function exportSubmissions(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $export = $this->service->exportCsvWithMeta(
                $scope,
                $this->queryString($request, 'form_slug'),
                $this->queryString($request, 'status'),
                $this->queryString($request, 'q'),
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return Response::raw($export['csv'], 'text/csv; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="form-submissions-' . date('Ymd-His') . '.csv"')
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Form-Builder-Export-Total', (string) $export['total'])
            ->header('X-Form-Builder-Export-Truncated', $export['truncated'] ? '1' : '0');
    }

    public function status(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->status($scope);
        return $this->success($status + ['table' => $this->statusTable($status)], 'Form builder status');
    }

    public function publicForms(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success(['forms' => $this->service->publicForms($scope)], 'Forms');
    }

    public function publicForm(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $slug = $request->param('slug', '');
        $form = $this->service->publicForm($scope, is_string($slug) ? $slug : '');
        if ($form === null) {
            return $this->error('Form not found', 404);
        }
        return $this->success($form, 'Form');
    }

    public function submit(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'values' => 'required|array',
            // Any non-empty honeypot value (string or not) is a bot hit
            // handled in the service; a type rule here would 422 and
            // reveal the trap.
            FormBuilderService::HONEYPOT_FIELD => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $slug = $request->param('slug', '');
        try {
            $result = $this->service->submit($scope, is_string($slug) ? $slug : '', $data, $request->ip());
            return $this->success($result, 'Submission received', 201);
        } catch (FormBuilderRateLimitException $exception) {
            return $this->error($exception->getMessage(), 429);
        } catch (\InvalidArgumentException $exception) {
            $message = $exception->getMessage();
            return $this->error($message, str_starts_with($message, 'form not found') ? 404 : 422);
        }
    }

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    private function strictBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false'], true)) {
                return false;
            }
        }
        throw new \InvalidArgumentException('published must be a boolean (true/false)');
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
     * @param list<array<string, mixed>> $forms
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function formsTable(array $forms): array
    {
        $columns = [
            ['key' => 'slug', 'label' => 'Slug'],
            ['key' => 'title', 'label' => 'Title'],
            ['key' => 'fields', 'label' => 'Fields'],
            ['key' => 'published', 'label' => 'Published'],
            ['key' => 'notify_email', 'label' => 'Notify email'],
        ];
        $rows = [];
        foreach ($forms as $form) {
            $fields = $form['fields'] ?? null;
            $rows[] = [
                'slug' => $this->cell($form['slug'] ?? null),
                'title' => $this->cell($form['title'] ?? null),
                'fields' => (string) (is_array($fields) ? count($fields) : 0),
                'published' => ($form['published'] ?? false) === true ? 'Published' : 'Draft',
                'notify_email' => $this->cell($form['notify_email'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $submissions
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function submissionsTable(array $submissions): array
    {
        $columns = [
            ['key' => 'form_slug', 'label' => 'Form'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'locale', 'label' => 'Locale'],
            ['key' => 'notification_status', 'label' => 'Notification'],
            ['key' => 'created_at', 'label' => 'Submitted'],
        ];
        $rows = [];
        foreach ($submissions as $submission) {
            $rows[] = [
                'form_slug' => $this->cell($submission['form_slug'] ?? null),
                'status' => $this->cell($submission['status'] ?? null),
                'locale' => $this->cell($submission['locale'] ?? null),
                'notification_status' => $this->cell($submission['notification_status'] ?? null),
                'created_at' => $this->cell($submission['created_at'] ?? null),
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
            ['key' => 'forms', 'label' => 'Forms'],
            ['key' => 'published_forms', 'label' => 'Published'],
            ['key' => 'submissions_new', 'label' => 'New'],
            ['key' => 'submissions_read', 'label' => 'Read'],
            ['key' => 'submissions_archived', 'label' => 'Archived'],
            ['key' => 'mail_configured', 'label' => 'Mail configured'],
        ];
        $row = [
            'forms' => $this->cell($status['forms'] ?? null),
            'published_forms' => $this->cell($status['published_forms'] ?? null),
            'submissions_new' => $this->cell($status['submissions_new'] ?? null),
            'submissions_read' => $this->cell($status['submissions_read'] ?? null),
            'submissions_archived' => $this->cell($status['submissions_archived'] ?? null),
            'mail_configured' => ($status['mail_configured'] ?? false) === true ? 'Yes' : 'No',
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}

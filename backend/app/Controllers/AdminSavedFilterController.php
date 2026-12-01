<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Modules\Platform\Application\AdminSavedFilterService;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * C1 per-list saved filters (first-class, per-user, per-scope, per-resource).
 * Personal presets, not shared config: any staff role that can read the
 * list may save its own filters; delete is own-only (enforced by the
 * service's user_id + scope match).
 */
final class AdminSavedFilterController extends Controller
{
    public function __construct(private readonly AdminSavedFilterService $filters) {}

    public function index(Request $request): Response
    {
        try {
            $scope = $this->scope($request);
            $user = $this->requireUser($request);
            $resource = trim($request->queryString('resource', ''));
            if ($resource === '') return $this->error('resource query parameter is required', 422);
            return $this->success($this->filters->list($scope, $user['id'], $resource), 'Saved filters');
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    public function store(Request $request): Response
    {
        try {
            $user = $this->requireUser($request);
            return $this->created($this->filters->save($this->scope($request), $user['id'], $request->validate(['name' => 'required|string', 'resource' => 'required|string', 'filters' => 'required|array', 'columns' => 'nullable|array'])), 'Saved filter created');
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    public function destroy(Request $request): Response
    {
        try {
            $user = $this->requireUser($request);
            $scope = $this->scope($request);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }
        try {
            $id = Arr::requiredParam($request, 'id');
            $this->filters->delete($id, $scope, $user['id']);
            return $this->success(['id' => $id], 'Saved filter deleted');
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 404);
        }
    }

    private function scope(Request $request): CommerceScope { try { return CommerceScope::fromRequest($request); } catch (CommerceScopeException $e) { throw new \InvalidArgumentException($e->getMessage()); } }

    /** @return array{id: int, role: string, email: string} */
    private function requireUser(Request $request): array
    {
        $user = $request->user();
        if (!is_array($user) || !is_int($user['id'] ?? null) || !is_string($user['role'] ?? null)) throw new \RuntimeException('Authenticated admin required');
        return ['id' => $user['id'], 'role' => $user['role'], 'email' => is_string($user['email'] ?? null) ? $user['email'] : 'admin'];
    }
}

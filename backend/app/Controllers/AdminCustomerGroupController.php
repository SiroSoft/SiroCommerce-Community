<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Modules\Customer\Application\CustomerGroupService;
use App\Support\Arr;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** F1 customer-group CRUD (groups are archived, never deleted). */
final class AdminCustomerGroupController extends Controller
{
    public function __construct(private readonly CustomerGroupService $groups) {}

    public function index(Request $request): Response
    {
        $state = trim($request->queryString('state', ''));
        return $this->success($this->groups->list($state === '' ? null : $state), 'Customer groups');
    }

    public function store(Request $request): Response
    {
        try {
            /** @var array<string, mixed> $data */
            $data = $request->validate(['code' => 'required|string', 'name' => 'required|string']);
            return $this->created($this->groups->create($data), 'Customer group created');
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    public function update(Request $request): Response
    {
        try {
            /** @var array<string, mixed> $data */
            $data = $request->validate(['name' => 'nullable|string', 'state' => 'nullable|string']);
            return $this->success($this->groups->update(Arr::requiredParam($request, 'id'), $data), 'Customer group updated');
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }
    }

    public function archive(Request $request): Response
    {
        try {
            return $this->success($this->groups->archive(Arr::requiredParam($request, 'id')), 'Customer group archived');
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }
    }
}

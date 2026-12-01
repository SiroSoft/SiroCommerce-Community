<?php

declare(strict_types=1);

namespace App\Modules\Customer\Contracts;

use App\Support\CommerceScope;

interface CustomerStore extends CustomerReader
{
    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(array $data): array;

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createAddress(array $data): array;

    /** @return array<int, array<string, mixed>> */
    public function addresses(string $customerId): array;

    /**
     * @param array<string, string> $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function list(CommerceScope $scope, int $page, int $perPage, array $filters = []): array;

    public function setGroupId(string $customerId, ?string $groupId): void;
}

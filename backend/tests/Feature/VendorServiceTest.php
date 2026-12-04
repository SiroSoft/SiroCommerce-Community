<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Vendor\Application\VendorService;
use App\Repositories\VendorRepository;
use Tests\TestCase;

/** Direct service-level validation paths for VendorService. */
final class VendorServiceTest extends TestCase
{
    private VendorService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new VendorService(new VendorRepository());
    }

    /** @return array<string, mixed> */
    private function createVendor(): array
    {
        return $this->service->create(['name' => 'Acme Studio', 'commission_bps' => 500]);
    }

    public function testListRejectsInvalidStatus(): void
    {
        try {
            $this->service->list('bogus', '', 1, 10);
            self::fail('Expected InvalidArgumentException for an invalid list status');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('status must be active or suspended', $e->getMessage());
        }
    }

    public function testUpdateRejectsEmptyName(): void
    {
        $vendor = $this->createVendor();
        try {
            $this->service->update((string) $vendor['id'], ['name' => '   ']);
            self::fail('Expected InvalidArgumentException for an empty vendor name');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Vendor name is required', $e->getMessage());
        }
    }

    public function testUpdateWithNewSlugPersistsSlug(): void
    {
        $vendor = $this->createVendor();
        $updated = $this->service->update((string) $vendor['id'], ['slug' => 'renamed-studio']);
        self::assertIsArray($updated);
        self::assertSame('renamed-studio', $updated['slug'] ?? null);
    }

    public function testUpdateWithNoChangesReturnsRowWithCount(): void
    {
        $vendor = $this->createVendor();
        $updated = $this->service->update((string) $vendor['id'], []);
        self::assertIsArray($updated);
        self::assertSame('Acme Studio', $updated['name'] ?? null);
        self::assertSame(0, (int) ($updated['products_count'] ?? -1));
    }

    public function testUpdateRejectsInvalidStatus(): void
    {
        $vendor = $this->createVendor();
        try {
            $this->service->update((string) $vendor['id'], ['status' => 'bogus']);
            self::fail('Expected InvalidArgumentException for an invalid update status');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('status must be active or suspended', $e->getMessage());
        }
    }

    public function testUpdateRejectsNonScalarEmail(): void
    {
        $vendor = $this->createVendor();
        try {
            $this->service->update((string) $vendor['id'], ['contact_email' => ['not' => 'a string']]);
            self::fail('Expected InvalidArgumentException for a non-scalar contact email');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('contact_email must be a valid email address', $e->getMessage());
        }
    }

    public function testUpdateRejectsInvalidEmail(): void
    {
        $vendor = $this->createVendor();
        try {
            $this->service->update((string) $vendor['id'], ['contact_email' => 'not-an-email']);
            self::fail('Expected InvalidArgumentException for an invalid contact email');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('contact_email must be a valid email address', $e->getMessage());
        }
    }

    public function testUpdateRejectsNonScalarDescription(): void
    {
        $vendor = $this->createVendor();
        try {
            $this->service->update((string) $vendor['id'], ['description' => ['not' => 'a string']]);
            self::fail('Expected InvalidArgumentException for a non-scalar description');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('description must be a string', $e->getMessage());
        }
    }

    public function testUpdateRejectsNonScalarOwnerCustomerId(): void
    {
        $vendor = $this->createVendor();
        try {
            $this->service->update((string) $vendor['id'], ['owner_customer_id' => ['not' => 'a string']]);
            self::fail('Expected InvalidArgumentException for a non-scalar owner customer id');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('owner_customer_id must be a string', $e->getMessage());
        }
    }
}

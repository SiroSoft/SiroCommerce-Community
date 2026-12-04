<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\OpenApiBreakingChanges;
use PHPUnit\Framework\TestCase;

final class ApiBreakingChangesTest extends TestCase
{
    public function testAdditiveChangesPass(): void
    {
        $baseline = $this->document();
        $current = $baseline;
        $current['paths']['/orders']['get']['responses']['202'] = ['description' => 'Accepted'];
        $current['components']['schemas']['Order']['properties']['note'] = ['type' => 'string'];

        self::assertSame([], OpenApiBreakingChanges::detect($baseline, $current));
    }

    public function testConsumerBreakingChangesAreReportedDeterministically(): void
    {
        $baseline = $this->document();
        $current = $baseline;
        unset($current['paths']['/orders']['get']['responses']['404']);
        $current['paths']['/orders']['get']['parameters'][0]['required'] = true;
        $current['components']['schemas']['Order']['required'][] = 'status';

        self::assertSame([
            'made parameter query:page required in GET /orders',
            'removed response 404 from GET /orders',
            'added required property schema Order.status',
        ], OpenApiBreakingChanges::detect($baseline, $current));
    }

    public function testRemovedPathOperationAndSchema(): void
    {
        $baseline = $this->document();
        $current = ['paths' => [], 'components' => ['schemas' => []]];
        self::assertSame(
            ['removed path /orders', 'removed schema Order'],
            OpenApiBreakingChanges::detect($baseline, $current),
        );
    }

    public function testRemovedOperation(): void
    {
        $baseline = $this->document();
        $current = $baseline;
        unset($current['paths']['/orders']['get']);
        self::assertSame(
            ['removed operation GET /orders'],
            OpenApiBreakingChanges::detect($baseline, $current),
        );
    }

    public function testNonArrayOperationsAndNonOperationMethodsAreSkipped(): void
    {
        $baseline = [
            'paths' => [
                '/orders' => 'not-an-array',
                '/items' => ['parameters' => [['name' => 'x', 'in' => 'query']], 'trace' => 'not-an-array'],
            ],
            'components' => ['schemas' => []],
        ];
        self::assertSame([], OpenApiBreakingChanges::detect($baseline, $baseline));
    }

    public function testOperationIdAndSecurityChanges(): void
    {
        $baseline = $this->document();
        $current = $baseline;
        $current['paths']['/orders']['get']['operationId'] = 'list_orders_v2';
        $current['paths']['/orders']['get']['security'] = [['bearerAuth' => []]];
        self::assertSame(
            ['changed operationId for GET /orders', 'strengthened security for GET /orders'],
            OpenApiBreakingChanges::detect($baseline, $current),
        );

        // Security that was already required is not a strengthening.
        $alreadySecured = $baseline;
        $alreadySecured['paths']['/orders']['get']['security'] = [['bearerAuth' => []]];
        $stillSecured = $alreadySecured;
        $stillSecured['paths']['/orders']['get']['security'] = [['bearerAuth' => [], 'other' => []]];
        self::assertSame([], OpenApiBreakingChanges::detect($alreadySecured, $stillSecured));
    }

    public function testRemovedParameterAndRequiredBody(): void
    {
        $baseline = $this->document();
        $baseline['paths']['/orders']['post'] = [
            'operationId' => 'create_order',
            'requestBody' => ['required' => false, 'content' => []],
            'responses' => ['201' => ['description' => 'Created']],
        ];
        $current = $baseline;
        unset($current['paths']['/orders']['get']['parameters']);
        $current['paths']['/orders']['post']['requestBody']['required'] = true;
        self::assertSame(
            ['removed parameter query:page from GET /orders', 'made request body required for POST /orders'],
            OpenApiBreakingChanges::detect($baseline, $current),
        );
    }

    public function testSchemaTypeAndPropertyChanges(): void
    {
        $baseline = $this->document();
        $current = $baseline;
        $current['components']['schemas']['Order']['type'] = 'array';
        $current['components']['schemas']['Order']['properties']['id']['type'] = 'integer';
        $current['components']['schemas']['Order']['properties']['legacy'] = ['type' => 'string'];
        $baseline['components']['schemas']['Order']['properties']['legacy'] = ['type' => 'string'];
        unset($current['components']['schemas']['Order']['properties']['legacy']);
        self::assertSame(
            [
                'changed schema Order type',
                'changed property schema Order.id type',
                'removed property schema Order.legacy',
            ],
            OpenApiBreakingChanges::detect($baseline, $current),
        );
    }

    /** @return array<string, mixed> */
    private function document(): array
    {
        return [
            'paths' => [
                '/orders' => [
                    'get' => [
                        'operationId' => 'list_orders',
                        'parameters' => [['name' => 'page', 'in' => 'query', 'required' => false]],
                        'responses' => ['200' => ['description' => 'OK'], '404' => ['description' => 'Missing']],
                    ],
                ],
            ],
            'components' => ['schemas' => [
                'Order' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]],
            ]],
        ];
    }
}

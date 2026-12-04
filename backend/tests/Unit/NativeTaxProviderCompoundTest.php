<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\TaxRule;
use App\Modules\Platform\Infrastructure\NativeTaxProvider;
use App\Support\Ids;
use Tests\TestCase;

final class NativeTaxProviderCompoundTest extends TestCase
{
    /** @param array<string, mixed> $rule */
    private function rule(array $rule): TaxRule
    {
        return TaxRule::create(array_merge([
            'id' => Ids::new(),
            'destination_country' => 'VN',
            'tax_class' => 'standard',
            'priority' => 0,
            'state' => 'active',
            'compound' => 0,
        ], $rule));
    }

    /** @return array{total_minor: int, lines: array<int, array<string, mixed>>, rules: array<int, array<string, mixed>>} */
    private function quote(int $lineTotal, bool $inclusive = false): array
    {
        /** @var array{total_minor: int, lines: array<int, array<string, mixed>>, rules: array<int, array<string, mixed>>} $result */
        $result = (new NativeTaxProvider())->calculate(
            ['currency' => 'VND', 'tax_inclusive' => $inclusive, 'context' => ['destination' => ['country' => 'VN']]],
            [['variant_id' => 'variant-tax', 'line_total_minor' => $lineTotal, 'tax_class' => 'standard']],
        );
        return $result;
    }

    public function testSingleRuleBehaviorIsUnchangedWithoutCompound(): void
    {
        $this->rule(['code' => 'vn-standard', 'rate_basis_points' => 1000, 'priority' => 1]);

        $result = $this->quote(10000);

        self::assertSame(1000, $result['total_minor']);
        self::assertSame('vn-standard', $result['rules'][0]['code']);
        self::assertSame('vn-standard', $result['lines'][0]['evidence']['code']);
        self::assertArrayNotHasKey('mode', $result['lines'][0]['evidence']);
    }

    public function testMostSpecificRuleStillWinsWhenNoRuleIsCompound(): void
    {
        $this->rule(['code' => 'country', 'rate_basis_points' => 1000, 'priority' => 99]);
        $this->rule(['code' => 'region', 'rate_basis_points' => 500, 'destination_region' => 'HCM', 'priority' => 1]);

        $result = (new NativeTaxProvider())->calculate(
            ['currency' => 'VND', 'context' => ['destination' => ['country' => 'VN', 'region' => 'HCM']]],
            [['line_total_minor' => 10000, 'tax_class' => 'standard']],
        );

        self::assertSame(500, $result['total_minor']);
        self::assertSame('region', $result['rules'][0]['code']);
    }

    public function testCompoundSumsEveryMatchingRuleInPriorityOrder(): void
    {
        $this->rule(['code' => 'priority-2', 'rate_basis_points' => 500, 'priority' => 2, 'compound' => 1]);
        $this->rule(['code' => 'priority-1', 'rate_basis_points' => 1000, 'priority' => 1, 'compound' => 1]);
        $this->rule(['code' => 'priority-3', 'rate_basis_points' => 200, 'priority' => 3]);

        $result = $this->quote(10000);

        self::assertSame(1700, $result['total_minor']);
        $evidence = $result['lines'][0]['evidence'];
        self::assertSame('compound', $evidence['mode']);
        self::assertSame(['priority-1', 'priority-2', 'priority-3'], $evidence['codes']);
        self::assertCount(3, $result['rules']);
        self::assertSame(['priority-1', 'priority-2', 'priority-3'], array_column($result['rules'], 'code'));
    }

    public function testCompoundOrderUsesRateDescendingForEqualPriority(): void
    {
        $this->rule(['code' => 'low', 'rate_basis_points' => 250, 'priority' => 4, 'compound' => 1]);
        $this->rule(['code' => 'high', 'rate_basis_points' => 750, 'priority' => 4, 'compound' => 1]);

        $result = $this->quote(10000);

        self::assertSame(['high', 'low'], $result['lines'][0]['evidence']['codes']);
    }

    public function testInclusiveCompoundAppliesMathPerRateThenSums(): void
    {
        $this->rule(['code' => 'inclusive-a', 'rate_basis_points' => 1000, 'priority' => 1, 'compound' => 1]);
        $this->rule(['code' => 'inclusive-b', 'rate_basis_points' => 1000, 'priority' => 2, 'compound' => 1]);

        $result = $this->quote(10000, true);

        self::assertSame(1818, $result['total_minor']);
        self::assertSame(1818, $result['lines'][0]['tax_minor']);
    }

    public function testCompoundTaxNeverExceedsLineTotal(): void
    {
        $this->rule(['code' => 'cap-a', 'rate_basis_points' => 8000, 'priority' => 1, 'compound' => 1]);
        $this->rule(['code' => 'cap-b', 'rate_basis_points' => 8000, 'priority' => 2, 'compound' => 1]);

        $result = $this->quote(1000);

        self::assertSame(1000, $result['total_minor']);
        self::assertSame(1000, $result['lines'][0]['tax_minor']);
    }

    public function testNoMatchingRuleIsZeroTaxOutsideProduction(): void
    {
        $result = (new NativeTaxProvider())->calculate(
            ['currency' => 'VND', 'context' => ['destination' => ['country' => 'US']]],
            [['line_total_minor' => 10000, 'tax_class' => 'standard']],
        );

        self::assertSame(0, $result['total_minor']);
        self::assertSame('no_active_matching_rule', $result['lines'][0]['evidence']['reason']);
        self::assertSame('explicit-zero-tax-no-match', $result['rules'][0]['code']);
    }

    public function testEffectiveAndExpiryWindowIsRespected(): void
    {
        $this->rule([
            'code' => 'future',
            'rate_basis_points' => 1000,
            'effective_at' => date('Y-m-d H:i:s', time() + 3600),
        ]);
        self::assertSame(0, $this->quote(10000)['total_minor']);

        TaxRule::query()->where('code', '=', 'future')->get()[0]->delete();
        $this->rule([
            'code' => 'expired',
            'rate_basis_points' => 1000,
            'expires_at' => date('Y-m-d H:i:s', time() - 3600),
        ]);
        self::assertSame(0, $this->quote(10000)['total_minor']);

        TaxRule::query()->where('code', '=', 'expired')->get()[0]->delete();
        $this->rule([
            'code' => 'current',
            'rate_basis_points' => 1000,
            'effective_at' => date('Y-m-d H:i:s', time() - 60),
            'expires_at' => date('Y-m-d H:i:s', time() + 60),
        ]);
        self::assertSame(1000, $this->quote(10000)['total_minor']);
    }

    public function testProductionStillFailsClosedWhenNoRuleMatches(): void
    {
        $previous = getenv('APP_ENV');
        putenv('APP_ENV=production');
        try {
            $this->expectException(\RuntimeException::class);
            (new NativeTaxProvider())->calculate(
                ['currency' => 'VND', 'context' => ['destination' => ['country' => 'ZZ']]],
                [['line_total_minor' => 1000, 'tax_class' => 'standard']],
            );
        } finally {
            $previous === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $previous);
        }
    }

    public function testInvalidCountryRethrowsOutsideProduction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported destination country');
        (new NativeTaxProvider())->calculate(
            ['currency' => 'VND', 'context' => ['destination' => ['country' => 'ZZ']]],
            [['line_total_minor' => 1000, 'tax_class' => 'standard']],
        );
    }

    public function testLineTotalIsRequiredAndMustBeAnInteger(): void
    {
        try {
            (new NativeTaxProvider())->calculate(
                ['currency' => 'VND', 'context' => ['destination' => ['country' => 'VN']]],
                [['tax_class' => 'standard']],
            );
            self::fail('Expected InvalidArgumentException for a missing line total');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Tax line total is required and must be an integer', $e->getMessage());
        }
        try {
            (new NativeTaxProvider())->calculate(
                ['currency' => 'VND', 'context' => ['destination' => ['country' => 'VN']]],
                [['line_total_minor' => 'abc', 'tax_class' => 'standard']],
            );
            self::fail('Expected InvalidArgumentException for a non-integer line total');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Tax line total is required and must be an integer', $e->getMessage());
        }
    }

    public function testProductionFailsClosedWithValidCountryAndNoRules(): void
    {
        $previous = getenv('APP_ENV');
        putenv('APP_ENV=production');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('No active tax rule matches the production destination');
            (new NativeTaxProvider())->calculate(
                ['currency' => 'VND', 'context' => ['destination' => ['country' => 'US']]],
                [['line_total_minor' => 1000, 'tax_class' => 'standard']],
            );
        } finally {
            $previous === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $previous);
        }
    }

    public function testLineCurrencyMustBeAString(): void
    {
        try {
            (new NativeTaxProvider())->calculate(
                ['currency' => 'VND', 'context' => ['destination' => ['country' => 'VN']]],
                [['line_total_minor' => 10000, 'tax_class' => 'standard', 'currency' => 123]],
            );
            self::fail('Expected InvalidArgumentException for a non-string line currency');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Tax line currency must be a string', $e->getMessage());
        }
    }

    public function testUnsupportedLineCurrencyIsWrapped(): void
    {
        try {
            (new NativeTaxProvider())->calculate(
                ['currency' => 'VND', 'context' => ['destination' => ['country' => 'VN']]],
                [['line_total_minor' => 10000, 'tax_class' => 'standard', 'currency' => 'XXX']],
            );
            self::fail('Expected InvalidArgumentException for an unsupported line currency');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Unsupported tax line currency', $e->getMessage());
        }
    }

    public function testLineCurrencyMismatchFails(): void
    {
        try {
            (new NativeTaxProvider())->calculate(
                ['currency' => 'VND', 'context' => ['destination' => ['country' => 'VN']]],
                [['line_total_minor' => 10000, 'tax_class' => 'standard', 'currency' => 'USD']],
            );
            self::fail('Expected InvalidArgumentException for a mismatched line currency');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Tax line currency mismatch', $e->getMessage());
        }
    }

    public function testNonMatchingRegionDimensionIsSkipped(): void
    {
        $this->rule(['code' => 'hanoi-only', 'rate_basis_points' => 1000, 'destination_region' => 'HN']);
        $result = (new NativeTaxProvider())->calculate(
            ['currency' => 'VND', 'context' => ['destination' => ['country' => 'VN', 'region' => 'HCM']]],
            [['line_total_minor' => 10000, 'tax_class' => 'standard']],
        );
        self::assertSame(0, $result['total_minor']);
        self::assertSame('no_active_matching_rule', $result['lines'][0]['evidence']['reason']);
    }

    public function testCompoundOrderUsesCodeForEqualPriorityAndRate(): void
    {
        $this->rule(['code' => 'b-code', 'rate_basis_points' => 500, 'priority' => 4, 'compound' => 1]);
        $this->rule(['code' => 'a-code', 'rate_basis_points' => 500, 'priority' => 4, 'compound' => 1]);
        $result = $this->quote(10000);
        self::assertSame(1000, $result['total_minor']);
        self::assertSame(['a-code', 'b-code'], $result['lines'][0]['evidence']['codes']);
    }

    public function testRateAbove10000Fails(): void
    {
        $this->rule(['code' => 'over', 'rate_basis_points' => 10001]);
        try {
            $this->quote(10000);
            self::fail('Expected RuntimeException for a rate above 10000 basis points');
        } catch (\RuntimeException $e) {
            self::assertSame('Tax rule rate must be between 0 and 10000 basis points', $e->getMessage());
        }
    }

    public function testMissingTaxClassFallsBackToStandard(): void
    {
        $this->rule(['code' => 'vn-standard', 'rate_basis_points' => 1000, 'priority' => 1]);
        $result = (new NativeTaxProvider())->calculate(
            ['currency' => 'VND', 'context' => ['destination' => ['country' => 'VN']]],
            [['line_total_minor' => 10000]],
        );
        self::assertSame(1000, $result['total_minor']);
        self::assertSame('vn-standard', $result['rules'][0]['code']);
    }

    public function testInclusiveSingleRuleExtractsTaxFromGross(): void
    {
        $this->rule(['code' => 'vn-inclusive', 'rate_basis_points' => 1000, 'priority' => 1]);
        $result = $this->quote(10000, true);
        self::assertSame(909, $result['total_minor']);
        self::assertSame(909, $result['lines'][0]['tax_minor']);
    }
}

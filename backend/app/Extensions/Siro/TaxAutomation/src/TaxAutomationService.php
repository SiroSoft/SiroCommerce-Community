<?php

declare(strict_types=1);

namespace App\Extensions\Siro\TaxAutomation;

use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Store/channel scoped tax automation: provider settings (Avalara / TaxJar
 * contract + fake transport, or the built-in EU VAT/OSS engine), a
 * merchant-configured rate table, calculation API and OSS threshold
 * tracking via a sales ledger.
 *
 * Honest scope:
 * - No default legal rates are shipped. The rate table starts empty; the
 *   merchant must verify and configure rates per country. A missing rate
 *   calculates tax 0 with a `rate_not_configured:CC` warning.
 * - Avalara/TaxJar run through FakeTaxTransport (`source: fake`); no
 *   provider API has been live-verified and live use needs merchant
 *   provider accounts.
 * - VAT ID validation is format-only (no VIES lookup).
 * - Credentials are never returned in full (masked `••••last4` + `*_set`).
 *
 * Core keeps its native tax rules for checkout; this plugin is the
 * automation/OSS surface and does not replace core tax calculation.
 */
final class TaxAutomationService
{
    /** @var list<string> */
    public const PROVIDERS = ['eu_vat', 'avalara', 'taxjar'];

    /** @var list<string> */
    public const TAX_CLASSES = ['standard', 'reduced', 'zero'];

    /**
     * Default OSS threshold: EUR 10,000 in minor units. This is the EU-wide
     * micro-business threshold for cross-border B2C supplies; it is a
     * merchant-configurable setting, not a hard-coded legal claim — verify
     * it for your registration.
     */
    public const DEFAULT_OSS_THRESHOLD_MINOR = 1000000;

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, provider, mode, account_id, '
        . 'api_key, api_secret, origin_country, oss_enabled, oss_threshold_minor, oss_currency, '
        . 'prices_include_tax, created_at, updated_at';

    private const RATE_COLUMNS = 'id, store_id, channel_id, country, tax_class, rate_basis_points, '
        . 'label, source_note, created_at, updated_at';

    public function __construct(
        private readonly TaxAutomationTransport $transport = new FakeTaxTransport(),
        private readonly EuVatEngine $engine = new EuVatEngine(),
    ) {
    }

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope) ?? $this->defaults($scope);
        return $this->present($row) + [
            'live_verified' => false,
            'transport' => 'fake',
            'rates_notice' => 'No default legal rates are shipped. Verify and configure rates per country before relying on calculations.',
        ];
    }

    /**
     * Idempotent partial upsert of the scoped settings row.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $base = $current ?? $this->defaults($scope);

        $clear = ($data['clear_credentials'] ?? null) === true;
        $values = [
            'enabled' => (array_key_exists('enabled', $data)
                ? $this->normalizeBool($data['enabled'], 'enabled')
                : $this->boolValue($base['enabled'] ?? null)) ? 1 : 0,
            'provider' => array_key_exists('provider', $data)
                ? $this->normalizeProvider($data['provider'])
                : $this->stringValue($base['provider'] ?? 'eu_vat'),
            'mode' => array_key_exists('mode', $data)
                ? $this->normalizeMode($data['mode'])
                : $this->stringValue($base['mode'] ?? 'sandbox'),
            'account_id' => array_key_exists('account_id', $data)
                ? $this->normalizeShortString($data['account_id'], 'account_id', 128)
                : $this->stringValue($base['account_id'] ?? ''),
            'api_key' => $clear ? '' : $this->normalizeCredential($data, 'api_key', $this->stringValue($base['api_key'] ?? '')),
            'api_secret' => $clear ? '' : $this->normalizeCredential($data, 'api_secret', $this->stringValue($base['api_secret'] ?? '')),
            'origin_country' => array_key_exists('origin_country', $data)
                ? $this->normalizeCountry($data['origin_country'], 'origin_country', true)
                : $this->stringValue($base['origin_country'] ?? ''),
            'oss_enabled' => (array_key_exists('oss_enabled', $data)
                ? $this->normalizeBool($data['oss_enabled'], 'oss_enabled')
                : $this->boolValue($base['oss_enabled'] ?? null)) ? 1 : 0,
            'oss_threshold_minor' => array_key_exists('oss_threshold_minor', $data)
                ? $this->normalizeNonNegativeInt($data['oss_threshold_minor'], 'oss_threshold_minor', 100000000000)
                : (is_numeric($base['oss_threshold_minor'] ?? null) ? (int) $base['oss_threshold_minor'] : self::DEFAULT_OSS_THRESHOLD_MINOR),
            'oss_currency' => array_key_exists('oss_currency', $data)
                ? $this->normalizeCurrency($data['oss_currency'], 'oss_currency')
                : $this->stringValue($base['oss_currency'] ?? 'EUR'),
            'prices_include_tax' => (array_key_exists('prices_include_tax', $data)
                ? $this->normalizeBool($data['prices_include_tax'], 'prices_include_tax')
                : $this->boolValue($base['prices_include_tax'] ?? null)) ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_tax_automation_settings SET enabled = ?, provider = ?, mode = ?, account_id = ?, '
                . 'api_key = ?, api_secret = ?, origin_country = ?, oss_enabled = ?, oss_threshold_minor = ?, '
                . 'oss_currency = ?, prices_include_tax = ?, updated_at = ? WHERE store_id = ? AND channel_id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Tax automation settings could not be saved');
            }
            $stmt->execute([...array_values($values), $scope->storeId, $scope->channelId]);
        } else {
            try {
                Database::table('ext_tax_automation_settings')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    ...$values,
                    'created_at' => $values['updated_at'],
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Tax automation settings could not be saved', 0, $exception);
                }
                return $this->save($scope, $data);
            }
        }
        return $this->settings($scope);
    }

    // ------------------------------------------------------------------ rates

    /** @return list<array<string, mixed>> */
    public function rates(CommerceScope $scope): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::RATE_COLUMNS . ' FROM ext_tax_automation_rates '
            . 'WHERE store_id = ? AND channel_id = ? ORDER BY country ASC, tax_class ASC'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $out[] = $this->presentRate($this->cleanRow($row));
            }
        }
        return $out;
    }

    /**
     * Upsert one configured rate (scope + country + tax class).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveRate(CommerceScope $scope, array $data): array
    {
        $country = $this->normalizeCountry($data['country'] ?? null, 'country', false);
        $taxClass = $this->normalizeTaxClass($data['tax_class'] ?? 'standard');
        $rateBp = $this->normalizeNonNegativeInt($data['rate_basis_points'] ?? null, 'rate_basis_points', 10000);
        $label = $this->normalizeShortString($data['label'] ?? '', 'label', 128);
        $sourceNote = $this->normalizeShortString($data['source_note'] ?? '', 'source_note', 255);
        $now = date('Y-m-d H:i:s');

        $existing = $this->findRate($scope, $country, $taxClass);
        if ($existing !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_tax_automation_rates SET rate_basis_points = ?, label = ?, source_note = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND country = ? AND tax_class = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Tax rate could not be saved');
            }
            $stmt->execute([$rateBp, $label, $sourceNote, $now, $scope->storeId, $scope->channelId, $country, $taxClass]);
        } else {
            Database::table('ext_tax_automation_rates')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'country' => $country,
                'tax_class' => $taxClass,
                'rate_basis_points' => $rateBp,
                'label' => $label,
                'source_note' => $sourceNote,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $saved = $this->findRate($scope, $country, $taxClass);
        if ($saved === null) {
            throw new \RuntimeException('Tax rate could not be saved');
        }
        return $this->presentRate($saved);
    }

    public function deleteRate(CommerceScope $scope, string $id): bool
    {
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_tax_automation_rates WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return false;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $id]);
        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------- calculate

    /**
     * Calculation API. Admin calls may test while disabled and may record
     * the sale into the OSS ledger (`record_sale: true`); public calls
     * never record and return `enabled: false` with tax 0 while disabled.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function calculate(CommerceScope $scope, array $input, bool $admin): array
    {
        $row = $this->findSettings($scope) ?? $this->defaults($scope);
        $enabled = $this->boolValue($row['enabled'] ?? null);
        $provider = $this->stringValue($row['provider'] ?? 'eu_vat');
        $normalized = $this->normalizeInput($scope, $row, $input);

        if (!$enabled && !$admin) {
            return [
                'enabled' => false,
                'provider' => $provider,
                'scheme' => 'disabled',
                'rate_country' => null,
                'rate_basis_points' => null,
                'amount_minor' => $normalized['amount_minor'],
                'net_minor' => $normalized['amount_minor'],
                'tax_minor' => 0,
                'gross_minor' => $normalized['amount_minor'],
                'currency' => $normalized['currency'],
                'reverse_charge' => false,
                'warnings' => ['tax_automation_disabled'],
                'source' => 'fake',
                'live_verified' => false,
            ];
        }

        $rates = $this->ratesByCountry($scope, $normalized['tax_class']);
        if ($provider === 'eu_vat') {
            $result = $this->engine->calculate([
                'origin_country' => $normalized['origin_country'],
                'destination_country' => $normalized['destination_country'],
                'amount_minor' => $normalized['amount_minor'],
                'customer_type' => $normalized['customer_type'],
                'vat_id' => $normalized['vat_id'],
                'prices_include_tax' => $normalized['prices_include_tax'],
                'oss_enabled' => $this->boolValue($row['oss_enabled'] ?? null),
                'oss_ytd_minor' => $this->ossYtd($scope, $row),
                'oss_threshold_minor' => is_numeric($row['oss_threshold_minor'] ?? null)
                    ? (int) $row['oss_threshold_minor']
                    : self::DEFAULT_OSS_THRESHOLD_MINOR,
            ], $rates);
            $result['source'] = 'eu_vat_engine';
        } else {
            $result = $this->transport->calculate($provider, $this->internalSettings($row), $normalized + [
                'oss_ytd_minor' => $this->ossYtd($scope, $row),
                'oss_threshold_minor' => is_numeric($row['oss_threshold_minor'] ?? null)
                    ? (int) $row['oss_threshold_minor']
                    : self::DEFAULT_OSS_THRESHOLD_MINOR,
            ], $rates);
        }

        $result['enabled'] = $enabled;
        $result['provider'] = $provider;
        $result['currency'] = $normalized['currency'];
        $result['tax_class'] = $normalized['tax_class'];
        $result['live_verified'] = false;

        $recorded = false;
        if ($admin && ($input['record_sale'] ?? null) === true) {
            $this->recordSale($scope, $normalized);
            $recorded = true;
            // Refresh OSS position after recording so the response is current.
            $oss = is_array($result['oss'] ?? null) ? $result['oss'] : [];
            $ytd = $this->ossYtd($scope, $row);
            $threshold = is_int($oss['threshold_minor'] ?? null) ? $oss['threshold_minor'] : self::DEFAULT_OSS_THRESHOLD_MINOR;
            $oss['ytd_minor'] = $ytd;
            $oss['remaining_minor'] = max(0, $threshold - $ytd);
            $oss['required'] = $ytd > $threshold;
            $result['oss'] = $oss;
        }
        $result['recorded'] = $recorded;
        return $result;
    }

    /**
     * OSS threshold position for the current calendar year.
     *
     * @return array<string, mixed>
     */
    public function ossStatus(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope) ?? $this->defaults($scope);
        $threshold = is_numeric($row['oss_threshold_minor'] ?? null)
            ? (int) $row['oss_threshold_minor']
            : self::DEFAULT_OSS_THRESHOLD_MINOR;
        $ytd = $this->ossYtd($scope, $row);
        $period = date('Y');
        $stmt = Database::connection()->prepare(
            'SELECT destination_country, SUM(amount_minor) AS total, COUNT(*) AS sales '
            . 'FROM ext_tax_automation_ledger WHERE store_id = ? AND channel_id = ? AND period = ? AND currency = ? '
            . 'GROUP BY destination_country ORDER BY destination_country ASC'
        );
        $byDestination = [];
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $period, $this->stringValue($row['oss_currency'] ?? 'EUR')]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $clean = $this->cleanRow($entry);
                $byDestination[] = [
                    'destination_country' => $this->stringValue($clean['destination_country'] ?? ''),
                    'amount_minor' => is_numeric($clean['total'] ?? null) ? (int) $clean['total'] : 0,
                    'sales' => is_numeric($clean['sales'] ?? null) ? (int) $clean['sales'] : 0,
                ];
            }
        }
        return [
            'oss_enabled' => $this->boolValue($row['oss_enabled'] ?? null),
            'period' => $period,
            'currency' => $this->stringValue($row['oss_currency'] ?? 'EUR'),
            'ytd_minor' => $ytd,
            'threshold_minor' => $threshold,
            'remaining_minor' => max(0, $threshold - $ytd),
            'exceeded' => $ytd > $threshold,
            'by_destination' => $byDestination,
        ];
    }

    // ---------------------------------------------------------------- ledger

    /** @param array<string, mixed> $normalized */
    private function recordSale(CommerceScope $scope, array $normalized): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('ext_tax_automation_ledger')->insert([
            'id' => Ids::new(),
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'destination_country' => $normalized['destination_country'],
            'amount_minor' => $normalized['amount_minor'],
            'currency' => $normalized['currency'],
            'period' => date('Y'),
            'kind' => 'sale',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param array<string, mixed> $row settings row */
    private function ossYtd(CommerceScope $scope, array $row): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT COALESCE(SUM(amount_minor), 0) FROM ext_tax_automation_ledger '
            . 'WHERE store_id = ? AND channel_id = ? AND period = ? AND currency = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return 0;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, date('Y'), $this->stringValue($row['oss_currency'] ?? 'EUR')]);
        $value = $stmt->fetchColumn();
        return is_numeric($value) ? (int) $value : 0;
    }

    // ----------------------------------------------------------------- input

    /**
     * @param array<string, mixed> $row settings row
     * @param array<string, mixed> $input
     * @return array{origin_country: string, destination_country: string, amount_minor: int,
     *               customer_type: string, vat_id: string, prices_include_tax: bool,
     *               tax_class: string, currency: string}
     */
    private function normalizeInput(CommerceScope $scope, array $row, array $input): array
    {
        $destination = $this->normalizeCountry($input['destination_country'] ?? null, 'destination_country', false);
        $originRaw = $input['origin_country'] ?? null;
        $origin = is_string($originRaw) && trim($originRaw) !== ''
            ? $this->normalizeCountry($originRaw, 'origin_country', false)
            : $this->stringValue($row['origin_country'] ?? '');
        if ($origin === '') {
            throw new \InvalidArgumentException('origin_country is required (or configure it in settings)');
        }
        $amount = $this->normalizeNonNegativeInt($input['amount_minor'] ?? null, 'amount_minor', 100000000000);
        $customerTypeRaw = $input['customer_type'] ?? 'b2c';
        if (!is_string($customerTypeRaw) || !in_array(strtolower(trim($customerTypeRaw)), ['b2c', 'b2b'], true)) {
            throw new \InvalidArgumentException('customer_type must be b2c or b2b');
        }
        $vatIdRaw = $input['vat_id'] ?? '';
        if (!is_string($vatIdRaw) || strlen(trim($vatIdRaw)) > 32) {
            throw new \InvalidArgumentException('vat_id must be a string of at most 32 characters');
        }
        $includeTax = array_key_exists('prices_include_tax', $input)
            ? $this->normalizeBool($input['prices_include_tax'], 'prices_include_tax')
            : $this->boolValue($row['prices_include_tax'] ?? null);
        $currencyRaw = $input['currency'] ?? null;
        $currency = is_string($currencyRaw) && trim($currencyRaw) !== ''
            ? $this->normalizeCurrency($currencyRaw, 'currency')
            : $scope->currency;
        return [
            'origin_country' => $origin,
            'destination_country' => $destination,
            'amount_minor' => $amount,
            'customer_type' => strtolower(trim($customerTypeRaw)),
            'vat_id' => trim($vatIdRaw),
            'prices_include_tax' => $includeTax,
            'tax_class' => $this->normalizeTaxClass($input['tax_class'] ?? 'standard'),
            'currency' => $currency,
        ];
    }

    /** @return array<string, int> */
    private function ratesByCountry(CommerceScope $scope, string $taxClass): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT country, rate_basis_points FROM ext_tax_automation_rates '
            . 'WHERE store_id = ? AND channel_id = ? AND tax_class = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $taxClass]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $clean = $this->cleanRow($row);
            $country = $this->stringValue($clean['country'] ?? '');
            if ($country !== '' && is_numeric($clean['rate_basis_points'] ?? null)) {
                $out[$country] = (int) $clean['rate_basis_points'];
            }
        }
        return $out;
    }

    // --------------------------------------------------------------- present

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $apiKey = $this->stringValue($row['api_key'] ?? '');
        $apiSecret = $this->stringValue($row['api_secret'] ?? '');
        return [
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'provider' => $this->stringValue($row['provider'] ?? 'eu_vat'),
            'mode' => $this->stringValue($row['mode'] ?? 'sandbox'),
            'account_id' => $this->stringValue($row['account_id'] ?? ''),
            'api_key_masked' => self::mask($apiKey),
            'api_key_set' => $apiKey !== '',
            'api_secret_masked' => self::mask($apiSecret),
            'api_secret_set' => $apiSecret !== '',
            'origin_country' => $this->stringValue($row['origin_country'] ?? ''),
            'oss_enabled' => $this->boolValue($row['oss_enabled'] ?? null),
            'oss_threshold_minor' => is_numeric($row['oss_threshold_minor'] ?? null)
                ? (int) $row['oss_threshold_minor']
                : self::DEFAULT_OSS_THRESHOLD_MINOR,
            'oss_currency' => $this->stringValue($row['oss_currency'] ?? 'EUR'),
            'prices_include_tax' => $this->boolValue($row['prices_include_tax'] ?? null),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentRate(array $row): array
    {
        return [
            'id' => $this->stringValue($row['id'] ?? ''),
            'country' => $this->stringValue($row['country'] ?? ''),
            'tax_class' => $this->stringValue($row['tax_class'] ?? 'standard'),
            'rate_basis_points' => is_numeric($row['rate_basis_points'] ?? null) ? (int) $row['rate_basis_points'] : 0,
            'label' => $this->stringValue($row['label'] ?? ''),
            'source_note' => $this->stringValue($row['source_note'] ?? ''),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    public static function mask(string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        return '••••' . (strlen($secret) > 4 ? substr($secret, -4) : '');
    }

    // ------------------------------------------------------------------ rows

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_tax_automation_settings '
            . 'WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findRate(CommerceScope $scope, string $country, string $taxClass): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::RATE_COLUMNS . ' FROM ext_tax_automation_rates '
            . 'WHERE store_id = ? AND channel_id = ? AND country = ? AND tax_class = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $country, $taxClass]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed> */
    private function defaults(CommerceScope $scope): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'provider' => 'eu_vat',
            'mode' => 'sandbox',
            'account_id' => '',
            'api_key' => '',
            'api_secret' => '',
            'origin_country' => '',
            'oss_enabled' => false,
            'oss_threshold_minor' => self::DEFAULT_OSS_THRESHOLD_MINOR,
            'oss_currency' => 'EUR',
            'prices_include_tax' => false,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function internalSettings(array $row): array
    {
        return [
            'provider' => $this->stringValue($row['provider'] ?? 'eu_vat'),
            'mode' => $this->stringValue($row['mode'] ?? 'sandbox'),
            'account_id' => $this->stringValue($row['account_id'] ?? ''),
            'api_key' => $this->stringValue($row['api_key'] ?? ''),
            'api_secret' => $this->stringValue($row['api_secret'] ?? ''),
            'origin_country' => $this->stringValue($row['origin_country'] ?? ''),
            'oss_enabled' => $this->boolValue($row['oss_enabled'] ?? null),
        ];
    }

    // ------------------------------------------------------------ validation

    private function normalizeProvider(mixed $value): string
    {
        if (!is_string($value) || !in_array(strtolower(trim($value)), self::PROVIDERS, true)) {
            throw new \InvalidArgumentException('provider must be one of: ' . implode(', ', self::PROVIDERS));
        }
        return strtolower(trim($value));
    }

    private function normalizeTaxClass(mixed $value): string
    {
        if (!is_string($value) || !in_array(strtolower(trim($value)), self::TAX_CLASSES, true)) {
            throw new \InvalidArgumentException('tax_class must be one of: ' . implode(', ', self::TAX_CLASSES));
        }
        return strtolower(trim($value));
    }

    private function normalizeMode(mixed $value): string
    {
        if (!is_string($value) || !in_array(strtolower(trim($value)), ['sandbox', 'live'], true)) {
            throw new \InvalidArgumentException('mode must be sandbox or live');
        }
        return strtolower(trim($value));
    }

    private function normalizeCountry(mixed $value, string $field, bool $allowEmpty): string
    {
        if ($value === null || $value === '') {
            if ($allowEmpty) {
                return '';
            }
            throw new \InvalidArgumentException($field . ' is required');
        }
        if (!is_string($value) || preg_match('/^[A-Za-z]{2}$/', trim($value)) !== 1) {
            throw new \InvalidArgumentException($field . ' must be a 2-letter country code');
        }
        return strtoupper(trim($value));
    }

    private function normalizeCurrency(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z]{3}$/', trim($value)) !== 1) {
            throw new \InvalidArgumentException($field . ' must be a 3-letter currency code');
        }
        return strtoupper(trim($value));
    }

    private function normalizeNonNegativeInt(mixed $value, string $field, int $max): int
    {
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < 0 || $value > $max) {
            throw new \InvalidArgumentException($field . ' must be an integer between 0 and ' . $max);
        }
        return $value;
    }

    private function normalizeShortString(mixed $value, string $field, int $max): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value) || strlen(trim($value)) > $max) {
            throw new \InvalidArgumentException($field . ' must be a string of at most ' . $max . ' characters');
        }
        return trim($value);
    }

    /** @param array<string, mixed> $data */
    private function normalizeCredential(array $data, string $field, string $current): string
    {
        if (!array_key_exists($field, $data)) {
            return $current;
        }
        $value = $data[$field];
        if ($value === null) {
            return $current;
        }
        if (!is_string($value) || strlen($value) > 512) {
            throw new \InvalidArgumentException($field . ' must be a string of at most 512 characters');
        }
        $trimmed = trim($value);
        if ($trimmed === '' || str_contains($trimmed, '•') || str_contains($trimmed, '****')) {
            return $current;
        }
        return $trimmed;
    }

    private function normalizeBool(mixed $value, string $field): bool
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
        throw new \InvalidArgumentException($field . ' must be a boolean (true/false)');
    }

    private function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    private function stringValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return '';
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>
     */
    private function cleanRow(array $row): array
    {
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }
}

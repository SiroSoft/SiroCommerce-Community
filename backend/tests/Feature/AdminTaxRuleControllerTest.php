<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminTaxRuleController;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class AdminTaxRuleControllerTest extends TestCase
{
    private AdminTaxRuleController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new AdminTaxRuleController();
    }

    /** @param array<string, mixed> $body */
    private function request(array $body, array $params = []): Request
    {
        $request = new Request('POST', '/admin/tax-rules', [], [], $body);
        if ($params !== []) {
            $request->setParams($params);
        }
        return $request;
    }

    /** @return array<string, mixed> */
    private static function data(\Siro\Core\Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);
        return $payload['data'];
    }

    public function testStoreHappyAndDuplicateCode409(): void
    {
        $ok = $this->controller->store($this->request(['code' => 'VAT-STD', 'rate_basis_points' => 1000]));
        self::assertSame(201, $ok->statusCode(), (string) json_encode($ok->payload()));
        self::assertSame('VAT-STD', self::data($ok)['code']);
        self::assertSame('standard', self::data($ok)['tax_class']);

        $dup = $this->controller->store($this->request(['code' => 'VAT-STD', 'rate_basis_points' => 500]));
        self::assertSame(409, $dup->statusCode());
        self::assertSame('Tax rule code already exists', $dup->payload()['message']);
    }

    public function testStoreAcceptsIntegerCodeViaStringValue(): void
    {
        $ok = $this->controller->store($this->request(['code' => 123, 'rate_basis_points' => 500]));
        self::assertSame(201, $ok->statusCode());
        self::assertSame('123', self::data($ok)['code']);
    }

    public function testStoreWithNullTaxClassDefaultsToStandard(): void
    {
        // Validation keeps nulls for nullable fields, so stringValue()
        // falls back to its default '' and the tax class defaults to
        // 'standard'. (An array code is rejected by validation instead,
        // so it never reaches stringValue.)
        $ok = $this->controller->store($this->request(['code' => 'VAT-NULL', 'rate_basis_points' => 500, 'tax_class' => null]));
        self::assertSame(201, $ok->statusCode(), (string) json_encode($ok->payload()));
        self::assertSame('standard', self::data($ok)['tax_class']);
    }

    public function testStoreDuplicateRaceReturns409(): void
    {
        Database::connection()->exec(
            'CREATE TRIGGER tax_rule_race BEFORE INSERT ON tax_rules BEGIN'
            . " INSERT INTO tax_rules (id, code, tax_class, rate_basis_points, priority, state, compound)"
            . " VALUES ('winner-id', NEW.code, 'standard', 0, 0, 'active', 0);"
            . " SELECT RAISE(FAIL, 'simulated race'); END",
        );

        $response = $this->controller->store($this->request(['code' => 'VAT-RACE', 'rate_basis_points' => 1000]));
        self::assertSame(409, $response->statusCode());
        self::assertSame('Tax rule code already exists', $response->payload()['message']);
    }

    public function testStoreRethrowsNonDuplicateFailure(): void
    {
        // A trigger that fails on a missing table makes create() throw a
        // non-duplicate PDOException (SQLSTATE HY000, not 23000), which
        // store() must rethrow. Note: a plain NOT NULL violation would NOT
        // rethrow — PDO reports every sqlite constraint violation as
        // SQLSTATE 23000, so isDuplicate() treats it as a duplicate.
        Database::connection()->exec(
            'CREATE TRIGGER tax_rule_insert_boom BEFORE INSERT ON tax_rules BEGIN'
            . ' INSERT INTO no_such_table (x) VALUES (1); END',
        );

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('no such table');
        $this->controller->store($this->request(['code' => 'VAT-X', 'rate_basis_points' => 1000]));
    }

    public function testUpdateBadDateAndBadCompoundReturn422(): void
    {
        $created = $this->controller->store($this->request(['code' => 'VAT-UPD', 'rate_basis_points' => 1000]));
        $id = self::data($created)['id'];

        $badDate = $this->controller->update($this->request(['effective_at' => 'not-a-date'], ['id' => $id]));
        self::assertSame(422, $badDate->statusCode());
        self::assertSame('Tax rule date is invalid', $badDate->payload()['message']);

        $badCompound = $this->controller->update($this->request(['compound' => 2], ['id' => $id]));
        self::assertSame(422, $badCompound->statusCode());
        self::assertSame('Tax rule compound must be a boolean', $badCompound->payload()['message']);
    }

    public function testUpdateCompoundIntAndDateAreAccepted(): void
    {
        $created = $this->controller->store($this->request(['code' => 'VAT-UPD2', 'rate_basis_points' => 1000]));
        $id = self::data($created)['id'];

        $ok = $this->controller->update($this->request(
            ['compound' => 1, 'effective_at' => '2026-01-01', 'expires_at' => '2027-01-01'],
            ['id' => $id],
        ));
        self::assertSame(200, $ok->statusCode(), (string) json_encode($ok->payload()));
        self::assertSame(1, (int) self::data($ok)['compound']);
        self::assertSame('2026-01-01 00:00:00', self::data($ok)['effective_at']);
    }

    public function testUpdateDuplicateRaceReturns409(): void
    {
        $created = $this->controller->store($this->request(['code' => 'VAT-A', 'rate_basis_points' => 1000]));
        $id = self::data($created)['id'];
        Database::connection()->exec(
            'CREATE TRIGGER tax_rule_update_race BEFORE UPDATE ON tax_rules BEGIN'
            . " INSERT INTO tax_rules (id, code, tax_class, rate_basis_points) VALUES ('winner-2', NEW.code, 'standard', 0);"
            . " SELECT RAISE(FAIL, 'simulated race'); END",
        );

        $response = $this->controller->update($this->request(['code' => 'VAT-B'], ['id' => $id]));
        self::assertSame(409, $response->statusCode());
        self::assertSame('Tax rule code already exists', $response->payload()['message']);
    }

    public function testUpdateRethrowsNonDuplicateFailure(): void
    {
        $created = $this->controller->store($this->request(['code' => 'VAT-C', 'rate_basis_points' => 1000]));
        $id = self::data($created)['id'];
        // A trigger that fails on a missing table makes save() throw a
        // non-duplicate PDOException, which update() must rethrow.
        Database::connection()->exec(
            'CREATE TRIGGER tax_rule_update_boom BEFORE UPDATE ON tax_rules BEGIN'
            . ' INSERT INTO no_such_table (x) VALUES (1); END',
        );

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('no such table');
        $this->controller->update($this->request(['rate_basis_points' => 500], ['id' => $id]));
    }

    public function testAuditFailureIsSwallowed(): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS commerce_audit_events');

        $ok = $this->controller->store($this->request(['code' => 'VAT-NOAUDIT', 'rate_basis_points' => 1000]));
        self::assertSame(201, $ok->statusCode());
    }

    public function testIndexFiltersAndDestroy(): void
    {
        $this->controller->store($this->request(['code' => 'VAT-IDX', 'rate_basis_points' => 1000, 'destination_country' => 'vn', 'state' => 'disabled']));
        $this->controller->store($this->request(['code' => 'VAT-IDX2', 'rate_basis_points' => 500]));

        $list = $this->controller->index(new Request('GET', '/admin/tax-rules', ['state' => 'disabled'], [], []));
        self::assertSame(200, $list->statusCode());
        self::assertCount(1, self::data($list));

        $all = $this->controller->index(new Request('GET', '/admin/tax-rules', [], [], []));
        self::assertCount(2, self::data($all));

        $id = self::data($all)[0]['id'];
        $deleted = $this->controller->destroy($this->request([], ['id' => $id]));
        self::assertSame(200, $deleted->statusCode());

        $gone = $this->controller->destroy($this->request([], ['id' => $id]));
        self::assertSame(404, $gone->statusCode());
    }

    private function recreateTaxRulesWithExtraNotNullColumn(): void
    {
        Database::connection()->exec('DROP TABLE tax_rules');
        Database::connection()->exec(
            'CREATE TABLE tax_rules (id TEXT PRIMARY KEY, code TEXT NOT NULL UNIQUE, destination_country TEXT,'
            . ' destination_region TEXT, destination_postal_code TEXT, tax_class TEXT NOT NULL,'
            . ' rate_basis_points INTEGER NOT NULL, source TEXT, evidence TEXT, priority INTEGER DEFAULT 0,'
            . " state TEXT DEFAULT 'active', compound INTEGER DEFAULT 0, effective_at TEXT, expires_at TEXT,"
            . ' created_at TEXT, extra TEXT NOT NULL)',
        );
    }
}

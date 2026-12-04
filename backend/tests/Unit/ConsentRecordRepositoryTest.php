<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Repositories\ConsentRecordRepository;
use Siro\Core\Database;
use Tests\TestCase;

final class ConsentRecordRepositoryTest extends TestCase
{
    public function testStoreCreatesThenUpdatesTheSameSessionAndVersion(): void
    {
        $repo = new ConsentRecordRepository();
        $choices = ['necessary' => true, 'analytics' => false, 'marketing' => false];

        $first = $repo->store('sess-1', 'v1', $choices, 'ip-hash', 'agent/1');
        self::assertTrue($first['created']);
        self::assertSame('sess-1', $first['record']['session_hash']);

        $updated = ['necessary' => true, 'analytics' => true, 'marketing' => true];
        $second = $repo->store('sess-1', 'v1', $updated, 'ip-hash-2', 'agent/2');
        self::assertFalse($second['created']);
        self::assertSame($first['record']['id'], $second['record']['id']);
        self::assertSame('{"necessary":true,"analytics":true,"marketing":true}', $second['record']['choices_json']);
        self::assertSame(1, (int) Database::connection()->query('SELECT COUNT(*) FROM consent_records')->fetchColumn());
    }

    public function testStoreRethrowsAConstraintFailureWithNoWinner(): void
    {
        // An extra NOT NULL column the model never fills makes every insert
        // fail with SQLITE_CONSTRAINT (code 19); with no competing row the
        // repository must rethrow the original exception.
        Database::connection()->exec('DROP TABLE consent_records');
        Database::connection()->exec(
            'CREATE TABLE consent_records (id TEXT PRIMARY KEY, session_hash TEXT NOT NULL, choices_json TEXT NOT NULL,'
            . ' policy_version TEXT NOT NULL, ip_hash TEXT, user_agent TEXT, created_at TEXT, updated_at TEXT,'
            . ' extra TEXT NOT NULL, UNIQUE(session_hash, policy_version))',
        );

        try {
            (new ConsentRecordRepository())->store('sess-1', 'v1', ['necessary' => true, 'analytics' => false, 'marketing' => false], null, null);
            self::fail('Expected store() to throw.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('NOT NULL constraint failed', $e->getMessage());
        }
    }

    public function testStoreRethrowsANonConstraintFailure(): void
    {
        // A trigger that fails on a missing table makes save() throw a
        // PDOException whose code is NOT in ['19', '23000'], so the
        // repository must rethrow it instead of treating it as a race.
        Database::connection()->exec(
            'CREATE TRIGGER consent_insert_boom BEFORE INSERT ON consent_records BEGIN'
            . ' INSERT INTO no_such_table (x) VALUES (1); END',
        );

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('no such table');
        (new ConsentRecordRepository())->store('sess-1', 'v1', ['necessary' => true, 'analytics' => false, 'marketing' => false], null, null);
    }

    public function testStoreRecoversFromAConcurrentFirstWrite(): void
    {
        // Simulate the unique-key race: a BEFORE INSERT trigger writes the
        // winning row, then fails the outer insert with RAISE(FAIL) so the
        // trigger's row survives and the repository updates it instead.
        Database::connection()->exec(
            'CREATE TRIGGER consent_race_sim BEFORE INSERT ON consent_records BEGIN'
            . " INSERT INTO consent_records (id, session_hash, choices_json, policy_version, ip_hash, user_agent, created_at, updated_at)"
            . " VALUES ('winner-id', NEW.session_hash, '{\"necessary\":true,\"analytics\":false,\"marketing\":false}', NEW.policy_version, NULL, NULL, NEW.created_at, NEW.updated_at);"
            . " SELECT RAISE(FAIL, 'simulated race'); END",
        );

        $result = (new ConsentRecordRepository())->store(
            'race-session', 'v1',
            ['necessary' => true, 'analytics' => true, 'marketing' => false],
            'ip-hash', 'agent/1',
        );

        self::assertFalse($result['created']);
        self::assertSame('winner-id', $result['record']['id']);
        self::assertSame('{"necessary":true,"analytics":true,"marketing":false}', $result['record']['choices_json']);
        self::assertSame(1, (int) Database::connection()->query('SELECT COUNT(*) FROM consent_records')->fetchColumn());
    }
}

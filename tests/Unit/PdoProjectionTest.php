<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit;

use ChamberOrchestra\ViewBundle\Serializer\JsonRowProjection;
use PHPUnit\Framework\TestCase;

final class PdoProjectionTest extends TestCase
{
    private \Pdo\Sqlite $db;
    private JsonRowProjection $projection;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite.');
        }
        $this->db = new \Pdo\Sqlite('sqlite::memory:');
        $this->db->exec("CREATE TABLE product (id INTEGER, title TEXT, scope INTEGER);
            INSERT INTO product VALUES(1,'雪 🌍 & </script>',1),(2,NULL,1),(3,'hidden',2)");
        $this->projection = new JsonRowProjection(['id' => 'int', 'title' => '?string']);
    }

    public function testParameterizedProjectionOwnsCursorAndCanBeRepeated(): void
    {
        $statement = $this->db->prepare('SELECT id, title FROM product WHERE scope = ? ORDER BY id');
        foreach ([1, 9, 1] as $scope) {
            $statement->execute([$scope]);
            \json_decode('{');
            $response = $this->projection->pdoResponse($statement);
            self::assertSame(\JSON_ERROR_SYNTAX, \json_last_error());
            self::assertSame('application/json', $response->headers->get('Content-Type'));
            $expected = 1 === $scope ? [['id' => 1, 'title' => '雪 🌍 & </script>'], ['id' => 2]] : [];
            self::assertSame(\json_encode(['data' => $expected], 15 | \JSON_THROW_ON_ERROR), $response->getContent());
            self::assertFalse($statement->fetch());
        }
    }

    public function testNonEmptyPageChecksAliasesWithoutMetadataQueries(): void
    {
        $this->db->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [NoMetadataStatement::class]);
        $stmt = $this->db->query('SELECT id, title FROM product WHERE id = 2');
        self::assertSame('{"data":[{"id":2}]}', $this->projection->pdoResponse($stmt)->getContent());

        $this->expectException(\UnexpectedValueException::class);
        $this->projection->pdoResponse($this->db->query('SELECT title, id FROM product WHERE id = 2'));
    }

    public function testNamesAreCheckedEvenWithoutRows(): void
    {
        foreach (['title, id', 'id, scope', 'id, title, scope', 'id, id', 'id'] as $select) {
            $stmt = $this->db->query("SELECT $select FROM product WHERE 0");
            try {
                $this->projection->pdoResponse($stmt);
                self::fail('Unexpected projection accepted.');
            } catch (\UnexpectedValueException) {
                self::assertFalse($stmt->fetch());
            }
        }
    }

    public function testNoReplayOnLateMismatch(): void
    {
        $seen = 0;
        $this->db->createFunction('observe', static function (int $id) use (&$seen) {
            ++$seen;

            return 2 === $id ? 'wrong' : $id;
        });
        $stmt = $this->db->query('SELECT observe(id) AS id, title FROM product WHERE scope = 1');
        try {
            $this->projection->pdoResponse($stmt);
            self::fail('Type mismatch was ignored.');
        } catch (\UnexpectedValueException) {
            self::assertSame(2, $seen);
            self::assertFalse($stmt->fetch());
        }
    }

    public function testSilentDriverErrorCannotReturnTruncatedJson(): void
    {
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
        $stmt = $this->db->query('SELECT CASE id WHEN 2 THEN abs(-9223372036854775808) ELSE id END AS id, title FROM product');
        $this->expectException(\RuntimeException::class);
        $this->projection->pdoResponse($stmt);
    }

    public function testExceptionModePreservesDriverException(): void
    {
        $stmt = $this->db->query('SELECT CASE id WHEN 2 THEN abs(-9223372036854775808) ELSE id END AS id, title FROM product');
        $this->expectException(\PDOException::class);
        $this->projection->pdoResponse($stmt);
    }

    public function testInvalidTextRaisesJsonError(): void
    {
        $stmt = $this->db->query("SELECT id, CASE id WHEN 2 THEN CAST(X'FF' AS TEXT) ELSE title END AS title FROM product");
        $this->expectException(\JsonException::class);
        $this->projection->pdoResponse($stmt);
    }

    public function testStringifiedIntegersAreRejected(): void
    {
        $this->db->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
        $this->expectException(\UnexpectedValueException::class);
        $this->projection->pdoResponse($this->db->query('SELECT id, title FROM product'));
    }

    public function testPageLimitFailsInsteadOfSilentlyTruncating(): void
    {
        $statement = $this->db->prepare('WITH RECURSIVE data(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM data WHERE i < ?) SELECT i AS id, NULL AS title FROM data');
        foreach ([20, 50, 100, 101] as $n) {
            $statement->bindValue(1, $n, \PDO::PARAM_INT);
            $statement->execute();
            if ($n <= 100) {
                $content = $this->projection->pdoResponse($statement)->getContent();
                self::assertCount($n, \json_decode($content, true, flags: \JSON_THROW_ON_ERROR)['data']);
            } else {
                try {
                    $this->projection->pdoResponse($statement);
                    self::fail('Default page limit ignored.');
                } catch (\OverflowException) {
                    self::assertFalse($statement->fetch());
                }
                $statement->execute();
                self::assertCount($n, \json_decode($this->projection->pdoResponse($statement, $n)->getContent(), true)['data']);
            }
        }
    }

    public function testLimitDoesNotDrainCursor(): void
    {
        $count = 0;
        $this->db->createFunction('seen', static function (int $id) use (&$count): int {
            ++$count;

            return $id;
        });
        $stmt = $this->db->query('SELECT seen(id) AS id, title FROM product');
        try {
            $this->projection->pdoResponse($stmt, 1);
            self::fail('Limit ignored.');
        } catch (\OverflowException) {
            self::assertSame(2, $count);
            self::assertFalse($stmt->fetch());
        }
    }

    public function testNegativeLimit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->projection->pdoResponse($this->db->query('SELECT id, title FROM product'), -1);
    }

    public function testBoundColumnsStillReceiveValues(): void
    {
        $stmt = $this->db->query('SELECT id, title FROM product WHERE scope=1 ORDER BY id');
        $last = 0;
        $stmt->bindColumn(1, $last, \PDO::PARAM_INT);
        $this->projection->pdoResponse($stmt);
        self::assertSame(2, $last);
    }

    public function testUppercaseAliasesAndNullOnlyRow(): void
    {
        $this->db->setAttribute(\PDO::ATTR_CASE, \PDO::CASE_UPPER);
        $stmt = $this->db->query("SELECT NULL AS text UNION ALL SELECT 'hi'");
        $projection = new JsonRowProjection(['TEXT' => '?string']);
        self::assertSame('{"data":[[],{"TEXT":"hi"}]}', $projection->pdoResponse($stmt)->getContent());
    }

    public function testWideSchemaDeclinesBeforeFetching(): void
    {
        $fields = [];
        $select = [];
        for ($i = 0; $i < 129; ++$i) {
            $fields['k'.$i] = 'int';
            $select[] = $i.' AS k'.$i;
        }
        $stmt = $this->db->query('SELECT '.\implode(',', $select));
        $response = new JsonRowProjection($fields)->pdoResponse($stmt);
        self::assertSame(128, \json_decode($response->getContent(), true)['data'][0]['k128']);
    }
}

final class NoMetadataStatement extends \PDOStatement
{
    public function getColumnMeta(int $column): array|false
    {
        throw new \LogicException('Unexpected metadata lookup.');
    }
}

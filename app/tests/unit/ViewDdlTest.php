<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\Model;
use app\inc\ViewDdl;
use Codeception\Test\Unit;

/**
 * Creating and replacing views from a caller's SELECT (app/inc/ViewDdl.php): the
 * statement is built here and PostgreSQL is made to refuse anything but that one
 * statement. Works in mydb.public on relations named vrj_test_*, which it drops.
 */
class ViewDdlTest extends Unit
{
    private Connection $connection;
    private ViewDdl $ddl;
    private Model $model;
    /** @var list<string> */
    private array $names = [];

    protected function _before(): void
    {
        $this->connection = new Connection(database: 'mydb');
        $this->ddl = new ViewDdl($this->connection);
        $this->model = new Model(connection: $this->connection);
    }

    protected function _after(): void
    {
        foreach (array_reverse($this->names) as $name) {
            foreach (['MATERIALIZED VIEW', 'VIEW', 'TABLE'] as $kind) {
                try {
                    $this->exec("DROP $kind IF EXISTS public.\"$name\" CASCADE");
                } catch (Throwable) {
                    // the name is another kind of relation; the next kind drops it
                }
            }
        }
    }

    private function rel(string $suffix = ''): string
    {
        return $this->names[] = 'vrj_test_' . uniqid() . $suffix;
    }

    private function exec(string $sql): void
    {
        $res = $this->model->prepare($sql);
        $this->model->execute($res);
    }

    private function one(string $sql): mixed
    {
        $res = $this->model->prepare($sql);
        $this->model->execute($res);
        return $res->fetchColumn();
    }

    private function assertThrows(string $errorCode, callable $fn, ?int $code = null): void
    {
        try {
            $fn();
            $this->fail("expected $errorCode");
        } catch (GC2Exception $e) {
            $this->assertSame($errorCode, $e->getErrorCode(), $e->getMessage());
            if ($code !== null) {
                $this->assertSame($code, $e->getCode());
            }
        }
    }

    public function testCreateSqlForAPlainView(): void
    {
        $this->assertSame('CREATE VIEW "s"."v" AS SELECT 1', ViewDdl::createSql('s', 'v', " SELECT 1 ;\n", false));
    }

    public function testCreateSqlForAMaterializedViewIsWithoutData(): void
    {
        // The newline keeps a trailing line comment in the definition from swallowing WITH NO DATA
        $this->assertSame("CREATE MATERIALIZED VIEW \"s\".\"v\" AS SELECT 1\nWITH NO DATA", ViewDdl::createSql('s', 'v', 'SELECT 1', true));
    }

    public function testReplaceSql(): void
    {
        $this->assertSame('CREATE OR REPLACE VIEW "s"."v" AS SELECT 2', ViewDdl::replaceSql('s', 'v', 'SELECT 2;'));
    }

    public function testAssertNameRefusesWhatIsNotAnIdentifier(): void
    {
        foreach (['', '1abc', 'a-b', 'a"b', 'a b', 'a.b', str_repeat('a', 64)] as $bad) {
            $this->assertThrows('INVALID_NAME', fn() => ViewDdl::assertName($bad), 400);
        }
        ViewDdl::assertName('Æble_1');
        ViewDdl::assertName(str_repeat('a', 63));
    }

    public function testCreatesAPlainAndAnUnpopulatedMaterializedView(): void
    {
        $a = $this->rel('_a');
        $b = $this->rel('_b');
        $this->ddl->create('public', [
            ['name' => $a, 'definition' => 'SELECT 1 AS a', 'materialized' => false],
            ['name' => $b, 'definition' => "SELECT a FROM public.$a", 'materialized' => true],
        ]);
        $this->assertSame('v', $this->ddl->kind('public', $a));
        $this->assertSame('m', $this->ddl->kind('public', $b));
        $this->assertNull($this->ddl->kind('public', 'vrj_test_no_such'));

        $rows = array_column($this->ddl->list('public', [$a, $b]), null, 'name');
        $this->assertCount(2, $rows);
        $this->assertFalse($rows[$a]['materialized']);
        $this->assertNull($rows[$a]['populated']);
        $this->assertStringContainsString('SELECT 1', $rows[$a]['definition']);
        $this->assertTrue($rows[$b]['materialized']);
        $this->assertFalse($rows[$b]['populated']);
    }

    public function testListLeavesTablesOutAndSortsByName(): void
    {
        $id = 'vrj_test_' . uniqid();
        [$t, $v2, $v1] = array_push($this->names, "{$id}_t", "{$id}_z", "{$id}_y") ? ["{$id}_t", "{$id}_z", "{$id}_y"] : [];
        $this->exec("CREATE TABLE public.$t (i int)");
        $this->ddl->create('public', [
            ['name' => $v2, 'definition' => 'SELECT 1 AS a', 'materialized' => false],
            ['name' => $v1, 'definition' => 'SELECT 1 AS a', 'materialized' => false],
        ]);
        $names = array_column($this->ddl->list('public', [$t, $v2, $v1]), 'name');
        $this->assertSame([$v1, $v2], $names);
        $this->assertSame('r', $this->ddl->kind('public', $t));
        $all = array_column($this->ddl->list('public'), 'name');
        $this->assertContains($v1, $all);
        $this->assertNotContains($t, $all);
    }

    public function testAStackedStatementCreatesNothing(): void
    {
        $x = $this->rel('_x');
        $this->names[] = 'vrj_test_stacked';
        $this->assertThrows('INVALID_DEFINITION', fn() => $this->ddl->create('public', [
            ['name' => $x, 'definition' => 'SELECT 1; CREATE TABLE public.vrj_test_stacked (i int)', 'materialized' => false],
        ]), 400);
        $this->assertNull($this->ddl->kind('public', $x));
        $this->assertNull($this->ddl->kind('public', 'vrj_test_stacked'));
    }

    public function testAFailureInAListCreatesNone(): void
    {
        $a = $this->rel('_a');
        $b = $this->rel('_b');
        $this->assertThrows('INVALID_DEFINITION', fn() => $this->ddl->create('public', [
            ['name' => $a, 'definition' => 'SELECT 1 AS a', 'materialized' => false],
            ['name' => $b, 'definition' => 'SELECT FROM nowhere_at_all', 'materialized' => false],
        ]));
        $this->assertNull($this->ddl->kind('public', $a));
    }

    public function testAnExistingRelationIsAConflict(): void
    {
        $a = $this->rel('_a');
        $view = [['name' => $a, 'definition' => 'SELECT 1 AS a', 'materialized' => false]];
        $this->ddl->create('public', $view);
        $this->assertThrows('RELATION_EXISTS', fn() => $this->ddl->create('public', $view), 409);
    }

    public function testAJsonbQuestionMarkOperatorSurvives(): void
    {
        $a = $this->rel('_a');
        $this->ddl->create('public', [
            ['name' => $a, 'definition' => "SELECT '{\"a\":1}'::jsonb ? 'a' AS has_a", 'materialized' => false],
        ]);
        $this->assertTrue((bool)$this->one("SELECT has_a FROM public.$a"));
    }

    public function testReplaceChangesTheDefinitionAndRefusesAnIncompatibleOne(): void
    {
        $a = $this->rel('_a');
        $this->ddl->create('public', [['name' => $a, 'definition' => 'SELECT 1 AS a', 'materialized' => false]]);
        $this->ddl->replace('public', $a, 'SELECT 2 AS a, 3 AS b');
        $this->assertSame(5, (int)$this->one("SELECT a + b FROM public.$a"));
        $this->assertThrows('INVALID_DEFINITION', fn() => $this->ddl->replace('public', $a, "SELECT 'x'::text AS a"), 400);
        $this->assertSame(5, (int)$this->one("SELECT a + b FROM public.$a"));
    }

    public function testANameThatNeedsQuotingIsCreated(): void
    {
        $a = $this->rel('_Æ');
        $this->ddl->create('public', [['name' => $a, 'definition' => 'SELECT 1 AS a', 'materialized' => false]]);
        $this->assertSame('v', $this->ddl->kind('public', $a));
    }

    /** libpq cuts a statement at a NUL byte: the WITH NO DATA behind it would be lost. */
    public function testADefinitionWithANulByteIsRefused(): void
    {
        foreach ([true, false] as $materialized) {
            try {
                ViewDdl::createSql('public', 'v', "SELECT 1 AS a\0", $materialized);
                $this->fail('expected INVALID_DEFINITION');
            } catch (\app\exceptions\GC2Exception $e) {
                $this->assertSame(400, $e->getCode());
                $this->assertSame('INVALID_DEFINITION', $e->getErrorCode());
            }
        }
        $this->expectException(\app\exceptions\GC2Exception::class);
        ViewDdl::replaceSql('public', 'v', "SELECT 1 AS a\0 -- x");
    }
}

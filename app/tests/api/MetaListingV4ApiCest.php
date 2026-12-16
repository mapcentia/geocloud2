<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use Codeception\Util\HttpCode;

/**
 * GET /api/v4/meta/{schema} for a schema of many relations.
 *
 * A listing of ten or more relations reads the catalog once per schema
 * (Model::preloadSchemas) instead of once per relation. What it answers must be what
 * the relation answers when it is asked for alone, which still reads one by one.
 */
class MetaListingV4ApiCest
{
    private $password = 'A1abcabcabc';
    private $userId;
    private $token;
    private $schema;

    private function asSuper(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('Accept', 'application/json');
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
    }

    private function relations(ApiTester $I, string $query): array
    {
        $I->sendGET('/api/v4/meta/' . $query);
        $I->seeResponseCodeIs(HttpCode::OK);
        return json_decode($I->grabResponse(), true)['relations'];
    }

    /** Key order, and the order of the children, are not part of the answer. */
    private static function canonical(array $relation): array
    {
        if (is_array($relation['_children'] ?? null)) {
            usort($relation['_children'], fn($a, $b) => json_encode($a) <=> json_encode($b));
        }
        $sort = function (array &$a) use (&$sort): void {
            if (!array_is_list($a)) {
                ksort($a);
            }
            foreach ($a as &$v) {
                if (is_array($v)) {
                    $sort($v);
                }
            }
        };
        $sort($relation);
        return $relation;
    }

    public function shouldPrepareUserAndSchema(ApiTester $I)
    {
        $ts = time();
        $this->schema = "metalisting_$ts";
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode(['name' => "metalisting $ts", 'email' => "metalisting$ts@example.com", 'password' => $this->password]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;
        $I->sendPOST('/api/v4/oauth', json_encode(['grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password, 'database' => $this->userId, 'client_id' => 'gc2-cli']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        $this->asSuper($I);
        $I->sendPOST('/api/v4/schemas', json_encode(['name' => $this->schema]));
        $I->seeResponseCodeIs(HttpCode::CREATED);

        // A lookup table, a table that refers to it, and enough others to make it a listing
        $tables = [
            [
                'name' => 'kind',
                'comment' => 'Kinds of points',
                'columns' => [['name' => 'id', 'type' => 'serial'], ['name' => 'code', 'type' => 'varchar', 'comment' => 'Short code']],
                'constraints' => [
                    ['constraint' => 'primary', 'columns' => ['id']],
                    ['constraint' => 'unique', 'columns' => ['code']],
                ],
            ],
            [
                'name' => 'poi',
                'comment' => 'Points of interest',
                'columns' => [
                    ['name' => 'gid', 'type' => 'serial'],
                    ['name' => 'name', 'type' => 'varchar'],
                    ['name' => 'kind_id', 'type' => 'integer'],
                    ['name' => 'score', 'type' => 'integer'],
                    ['name' => 'the_geom', 'type' => 'geometry(Point,4326)'],
                ],
                'constraints' => [
                    ['constraint' => 'primary', 'columns' => ['gid']],
                    ['constraint' => 'foreign', 'columns' => ['kind_id'], 'referenced_table' => $this->schema . '.kind', 'referenced_columns' => ['id']],
                    ['constraint' => 'check', 'check' => 'score > 0'],
                ],
            ],
        ];
        for ($i = 1; $i <= 9; $i++) {
            $tables[] = ['name' => "filler_$i", 'columns' => [['name' => 'gid', 'type' => 'serial'], ['name' => 'note', 'type' => 'text']]];
        }
        foreach ($tables as $table) {
            $I->sendPOST('/api/v4/schemas/' . $this->schema . '/tables', json_encode($table));
            $I->seeResponseCodeIs(HttpCode::CREATED);
        }
    }

    public function shouldListTheSchemaWithItsCatalogFacts(ApiTester $I)
    {
        $this->asSuper($I);
        $listing = $this->relations($I, $this->schema);
        $I->assertCount(11, $listing);

        $poi = $listing[$this->schema . '.poi'];
        $I->assertSame('gid', $poi['_pkey']);
        $I->assertSame('TABLE', $poi['_rel_type']);
        $I->assertSame('Points of interest', $poi['abstract']);
        $I->assertSame(['gid', 'name', 'kind_id', 'score', 'the_geom'], array_keys($poi['fields']), 'columns come in table order');
        // From the indexes, the constraints and the column defaults
        $I->assertTrue($poi['fields']['gid']['_is_unique']);
        $I->assertFalse($poi['fields']['gid']['_is_nullable']);
        $I->assertFalse($poi['fields']['name']['_is_unique']);
        $I->assertTrue($poi['fields']['name']['_is_nullable']);
        $I->assertStringContainsString('nextval', $poi['fields']['gid']['_default_value']);
        $I->assertSame('geometry(Point,4326)', $poi['fields']['the_geom']['_full_type']);
        // From the foreign key
        $I->assertSame([['rel' => $this->schema . '.kind', 'parent_column' => 'kind_id', 'child_column' => 'id']], $poi['_children']);

        $kind = $listing[$this->schema . '.kind'];
        $I->assertSame('id', $kind['_pkey']);
        $I->assertSame('Kinds of points', $kind['abstract']);
        $I->assertTrue($kind['fields']['code']['_is_unique']);
        $I->assertNull($kind['_children']);

        // No primary key: the answer is the assumed "gid", as for a relation asked for alone
        $filler = $listing[$this->schema . '.filler_1'];
        $I->assertSame('gid', $filler['_pkey']);
        $I->assertFalse($filler['fields']['gid']['_is_unique']);
        $I->assertNull($filler['abstract']);
    }

    public function shouldAnswerInAListingWhatTheRelationAnswersAlone(ApiTester $I)
    {
        $this->asSuper($I);
        $listing = $this->relations($I, $this->schema);
        foreach (['poi', 'kind', 'filler_1'] as $name) {
            $key = $this->schema . '.' . $name;
            $alone = $this->relations($I, $key);
            $I->assertSame([$key], array_keys($alone));
            $I->assertSame(self::canonical($alone[$key]), self::canonical($listing[$key]), "$name in the listing and alone");
        }
    }

    public function shouldCleanUp(ApiTester $I)
    {
        $this->asSuper($I);
        $I->sendDELETE('/api/v4/schemas/' . $this->schema);
        $I->seeResponseCodeIsSuccessful();
    }
}

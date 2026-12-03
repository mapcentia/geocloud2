<?php

use Codeception\Util\HttpCode;

/**
 * Tests app/api/v4/controllers/SearchPublic.php: search without a token.
 *
 * Who may search follows the relation's authentication level: "Write" and "None" can be
 * read by anyone and so can be searched; "Read/write" needs credentials. The index holds
 * every row, so a geofence deny or limit rule for everyone (`*`) refuses the search.
 * Building and dropping an index is not on this route.
 *
 * Needs OpenSearch/Elasticsearch, as SearchV4ApiCest does.
 */
class SearchPublicV4ApiCest
{
    private DateTime $date;
    private string $password = 'A1abcabcabc';
    private string $userId;
    private string $token;
    private string $schemaName;

    /** table => authentication level */
    private const array TABLES = ['readable' => 'Write', 'free' => 'None', 'closed' => 'Read/write'];

    public function __construct()
    {
        $this->date = new DateTime();
        $this->schemaName = 'search_public_test_' . $this->date->getTimestamp();
    }

    private function uri(string $table, ?string $database = null): string
    {
        return '/api/v4/search/database/' . ($database ?? $this->userId) . '/schemas/' . $this->schemaName . '/tables/' . $table;
    }

    private function owner(ApiTester $I): void
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->haveHttpHeader('Content-Type', 'application/json');
    }

    private function anonymous(ApiTester $I): void
    {
        $I->deleteHeader('Authorization');
        $I->haveHttpHeader('Content-Type', 'application/json');
    }

    public function shouldPrepare(ApiTester $I)
    {
        $ts = $this->date->getTimestamp();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => 'Search public test ' . $ts, 'email' => 'searchpublic' . $ts . '@example.com', 'password' => $this->password,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        $this->owner($I);
        $I->sendPOST('/api/v4/schemas', json_encode(['name' => $this->schemaName]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->stopFollowingRedirects();
        foreach (self::TABLES as $table => $level) {
            $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables', json_encode([
                'name' => $table,
                'columns' => [
                    ['name' => 'gid', 'type' => 'serial'],
                    ['name' => 'name', 'type' => 'varchar'],
                    ['name' => 'the_geom', 'type' => 'geometry(Point,4326)'],
                ],
            ]));
            $I->seeResponseCodeIs(HttpCode::CREATED);
            $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables/' . $table . '/constraints', json_encode([
                'constraint' => 'primary', 'columns' => ['gid'],
            ]));
            $I->seeResponseCodeIs(HttpCode::CREATED);
            $I->sendPATCH('/api/v4/meta', json_encode(['relations' => [
                $this->schemaName . '.' . $table => ['authentication' => $level],
            ]]));
            $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
            $I->sendPOST('/api/v4/sql', json_encode([
                'q' => 'INSERT INTO "' . $this->schemaName . '"."' . $table . '" (name, the_geom) VALUES (\'Findme\', ST_SetSRID(ST_MakePoint(9.5, 55.7), 4326))',
            ]));
            $I->seeResponseCodeIs(HttpCode::OK);
            $I->sendPUT('/api/v4/schemas/' . $this->schemaName . '/tables/' . $table . '/search');
            $I->seeResponseCodeIs(HttpCode::OK);
        }
        $I->startFollowingRedirects();
    }

    /** Same body in, same answer out as the token route: hits and aggregations. */
    public function shouldSearchReadableRelationsWithoutToken(ApiTester $I)
    {
        $body = json_encode([
            'query' => ['match' => ['properties.name' => 'Findme']],
            'aggs' => ['names' => ['terms' => ['field' => 'properties.name.keyword']]],
            '_source' => ['properties.name'],
            'size' => 5,
        ]);
        $this->owner($I);
        $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables/readable/search', $body);
        $I->seeResponseCodeIs(HttpCode::OK);
        $withToken = json_decode($I->grabResponse(), true);

        $this->anonymous($I);
        foreach (['readable', 'free'] as $table) {
            $I->sendPOST($this->uri($table), $body);
            $I->seeResponseCodeIs(HttpCode::OK);
            $data = json_decode($I->grabResponse(), true);
            $I->assertSame(1, $data['hits']['total']['value']);
            $I->assertSame('Findme', $data['hits']['hits'][0]['_source']['properties']['name']);
            $I->assertSame('Findme', $data['aggregations']['names']['buckets'][0]['key']);
        }
        $I->sendPOST($this->uri('readable'), $body);
        $I->assertSame($withToken['hits']['hits'], json_decode($I->grabResponse(), true)['hits']['hits']);
    }

    public function shouldSearchWithQueryString(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendGET($this->uri('readable') . '?q=properties.name:Findme&size=1');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->assertSame(1, json_decode($I->grabResponse(), true)['hits']['total']['value']);
    }

    public function shouldRefuseRelationThatNeedsCredentials(ApiTester $I)
    {
        $this->anonymous($I);
        $I->sendPOST($this->uri('closed'), json_encode(['query' => ['match_all' => new stdClass()]]));
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->seeResponseContainsJson(['errorCode' => 'AUTHENTICATION_REQUIRED']);
    }

    /** A token does not open the route: it is not looked at. */
    public function shouldNotLookAtAToken(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPOST($this->uri('closed'), json_encode(['query' => ['match_all' => new stdClass()]]));
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->seeResponseContainsJson(['errorCode' => 'AUTHENTICATION_REQUIRED']);
    }

    /**
     * The index cannot apply a row filter, so a limit or deny rule for everyone refuses the
     * search. A rule for a named user does not concern a caller without identity.
     */
    public function shouldRefuseWhenGeofenceRuleForEveryoneApplies(ApiTester $I)
    {
        $query = json_encode(['query' => ['match_all' => new stdClass()]]);
        $rule = fn(array $r) => json_encode($r + [
                'priority' => 1, 'service' => '*', 'request' => '*',
                'schema' => $this->schemaName, 'table' => 'readable',
            ]);

        $this->owner($I);
        $I->sendPOST('/api/v4/rules', $rule(['username' => 'somebody', 'access' => 'deny']));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $named = basename($I->grabHttpHeader('Location'));
        $this->anonymous($I);
        $I->sendPOST($this->uri('readable'), $query);
        $I->seeResponseCodeIs(HttpCode::OK);

        foreach ([['access' => 'limit', 'filter' => 'gid=1'], ['access' => 'deny']] as $r) {
            $this->owner($I);
            $I->sendPOST('/api/v4/rules', $rule(['username' => '*'] + $r));
            $I->seeResponseCodeIs(HttpCode::CREATED);
            $id = basename($I->grabHttpHeader('Location'));
            $this->anonymous($I);
            $I->sendPOST($this->uri('readable'), $query);
            $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
            $I->seeResponseContainsJson(['errorCode' => 'GEOFENCE_RULES_APPLY']);
            // The rule names one table: the other is still searchable
            $I->sendPOST($this->uri('free'), $query);
            $I->seeResponseCodeIs(HttpCode::OK);
            $this->owner($I);
            $I->sendDELETE('/api/v4/rules/' . $id);
            $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
        }
        $I->sendDELETE('/api/v4/rules/' . $named);
        $I->seeResponseCodeIs(HttpCode::NO_CONTENT);
    }

    public function shouldReturn404ForUnknownRelationIndexAndDatabase(ApiTester $I)
    {
        $query = json_encode(['query' => ['match_all' => new stdClass()]]);
        $this->anonymous($I);
        $I->sendPOST($this->uri('nosuchtable'), $query);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'TABLE_NOT_FOUND']);

        $I->sendPOST($this->uri('readable', 'no_such_db_' . $this->date->getTimestamp()), $query);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'DATABASE_NOT_FOUND']);

        // Readable, but its index is gone
        $this->owner($I);
        $I->sendDELETE('/api/v4/schemas/' . $this->schemaName . '/tables/free/search');
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->anonymous($I);
        $I->sendPOST($this->uri('free'), $query);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->seeResponseContainsJson(['errorCode' => 'INDEX_NOT_FOUND']);
    }

    /** Search only: an index cannot be built or dropped here, with or without a token. */
    public function shouldNotBuildOrDropIndex(ApiTester $I)
    {
        $this->owner($I);
        $I->sendPUT($this->uri('readable'));
        $I->seeResponseCodeIs(HttpCode::NOT_ACCEPTABLE);
        $I->sendDELETE($this->uri('readable'));
        $I->seeResponseCodeIs(HttpCode::NOT_ACCEPTABLE);
        $this->anonymous($I);
        $I->sendPOST($this->uri('readable'), json_encode(['query' => ['match_all' => new stdClass()]]));
        $I->seeResponseCodeIs(HttpCode::OK);
    }

    public function shouldAnswerPreflight(ApiTester $I)
    {
        $this->anonymous($I);
        $I->haveHttpHeader('Access-Control-Request-Method', 'POST');
        $I->sendOPTIONS($this->uri('readable'));
        $I->seeResponseCodeIsSuccessful();
        $I->deleteHeader('Access-Control-Request-Method');
    }

    public function shouldCleanUp(ApiTester $I)
    {
        $this->owner($I);
        foreach (['readable', 'closed'] as $table) {
            $I->sendDELETE('/api/v4/schemas/' . $this->schemaName . '/tables/' . $table . '/search');
            $I->seeResponseCodeIs(HttpCode::OK);
        }
    }
}

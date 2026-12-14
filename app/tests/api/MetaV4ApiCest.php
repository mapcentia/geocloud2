<?php

use Codeception\Util\HttpCode;

/**
 * Tests app/api/v4/controllers/Meta.php — specifically that the per-column
 * Elasticsearch/OpenSearch mapping config (the `elasticsearch` column of
 * settings.geometry_columns_join) is exposed and editable through the v4
 * Meta API, so it can be configured there and consumed by the Search API's
 * index rebuild.
 */
class MetaV4ApiCest
{
    private $date;
    private $userName;
    private $password;
    private $userEmail;
    private $userId;
    private $token;
    private $schemaName;

    public function __construct()
    {
        $this->date = new DateTime();
        $ts = $this->date->getTimestamp();
        $this->userName = 'Meta v4 test user ' . $ts;
        $this->password = 'A1abcabcabc';
        $this->userEmail = 'metav4test' . $ts . '@example.com';
        $this->schemaName = 'meta_v4_test_' . $ts;
    }

    public function shouldPrepareUserSchemaAndLayer(ApiTester $I)
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/v2/user', json_encode([
            'name' => $this->userName, 'email' => $this->userEmail, 'password' => $this->password,
        ]));
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->userId = json_decode($I->grabResponse())->data->screenname;

        $I->sendPOST('/api/v4/oauth', json_encode([
            'grant_type' => 'password', 'username' => $this->userId, 'password' => $this->password,
            'database' => $this->userId, 'client_id' => 'gc2-cli',
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $this->token = json_decode($I->grabResponse())->access_token;

        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->sendPOST('/api/v4/schemas', json_encode(['name' => $this->schemaName]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendPOST('/api/v4/schemas/' . $this->schemaName . '/tables', json_encode([
            'name' => 'poi',
            'columns' => [
                ['name' => 'gid', 'type' => 'serial'],
                ['name' => 'name', 'type' => 'varchar'],
                ['name' => 'the_geom', 'type' => 'geometry(Point,4326)'],
            ],
        ]));
        $I->seeResponseCodeIs(HttpCode::CREATED);
    }

    /**
     * PATCH the per-column elasticsearch mapping via Meta, then GET it back.
     */
    public function shouldRoundTripElasticsearchMapping(ApiTester $I)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $rel = $this->schemaName . '.poi';

        $es = [
            'name' => [
                'column' => 'name',
                'id' => 'name',
                'elasticsearchtype' => 'text',
                'analyzer' => 'auto_complete_analyzer',
                'search_analyzer' => 'auto_complete_search_analyzer',
            ],
            'gid' => [
                'column' => 'gid',
                'id' => 'gid',
                'elasticsearchtype' => 'integer',
            ],
        ];

        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/meta', json_encode(['relations' => [$rel => ['elasticsearch' => $es]]]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->startFollowingRedirects();

        $I->sendGET('/api/v4/meta/' . $rel);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['relations' => [$rel => ['elasticsearch' => [
            'name' => ['analyzer' => 'auto_complete_analyzer', 'elasticsearchtype' => 'text'],
            'gid' => ['elasticsearchtype' => 'integer'],
        ]]]]);
    }

    /**
     * PATCH elasticsearch: {} clears the per-column mapping; a JSON list is still rejected.
     */
    public function shouldClearElasticsearchMappingWithEmptyObject(ApiTester $I)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $rel = $this->schemaName . '.poi';

        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/meta', json_encode(['relations' => [$rel => ['elasticsearch' => ['x']]]]));
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);

        $I->sendPATCH('/api/v4/meta', '{"relations": {"' . $rel . '": {"elasticsearch": {}}}}');
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->startFollowingRedirects();

        $I->sendGET('/api/v4/meta/' . $rel);
        $I->seeResponseCodeIs(HttpCode::OK);
        $data = json_decode($I->grabResponse(), true);
        $I->assertArrayHasKey($rel, $data['relations']);
        // Every name is always in the answer; a cleared mapping is null
        $I->assertNull($data['relations'][$rel]['elasticsearch']);
    }

    /**
     * PATCH null clears title, abstract, group and tags: without it a group set by
     * mistake could never be taken off a relation again. What is not sent is left alone.
     */
    public function shouldClearDescriptiveMetadataWithNull(ApiTester $I)
    {
        $I->haveHttpHeader('Authorization', 'Bearer ' . $this->token);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $rel = $this->schemaName . '.poi';
        $read = function () use ($I, $rel): array {
            $I->sendGET('/api/v4/meta/' . $rel);
            $I->seeResponseCodeIs(HttpCode::OK);
            return json_decode($I->grabResponse(), true)['relations'][$rel];
        };

        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/meta', json_encode(['relations' => [$rel => [
            'title' => 'Points', 'abstract' => 'Points of interest', 'group' => 'Stavefejl', 'tags' => ['a', 'b'], 'sort_id' => 7,
        ]]]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->startFollowingRedirects();
        $meta = $read();
        $I->assertSame(['Points', 'Points of interest', 'Stavefejl', ['a', 'b'], 7],
            [$meta['title'], $meta['abstract'], $meta['group'], $meta['tags'], $meta['sort_id']]);

        // Only the group: the rest is not in the body and stays
        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/meta', json_encode(['relations' => [$rel => ['group' => null]]]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->startFollowingRedirects();
        $meta = $read();
        $I->assertNull($meta['group']);
        $I->assertSame(['Points', 'Points of interest', ['a', 'b'], 7], [$meta['title'], $meta['abstract'], $meta['tags'], $meta['sort_id']]);
        $I->sendGET('/api/v4/meta-values');
        $I->assertNotContains('Stavefejl', json_decode($I->grabResponse(), true)['groups']);

        $I->stopFollowingRedirects();
        $I->sendPATCH('/api/v4/meta', json_encode(['relations' => [$rel => ['title' => null, 'abstract' => null, 'tags' => null]]]));
        $I->seeResponseCodeIs(HttpCode::SEE_OTHER);
        $I->startFollowingRedirects();
        $meta = $read();
        $I->assertNull($meta['title']);
        $I->assertNull($meta['abstract']);
        $I->assertEmpty($meta['tags']);
        $I->assertSame(7, $meta['sort_id']);
        $I->sendGET('/api/v4/meta-values');
        $I->assertNotContains('a', json_decode($I->grabResponse(), true)['tags']);
    }
}

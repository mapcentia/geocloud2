<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use app\opensearch\Client;
use app\opensearch\OpenSearchException;

class OpenSearchClientTest extends \Codeception\Test\Unit
{
    /** @var array<int, array<string, mixed>> requests the client made, in order */
    private array $history = [];

    private function clientWith(array $responses): Client
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(\GuzzleHttp\Middleware::history($this->history));
        $guzzle = new GuzzleClient(['handler' => $stack, 'http_errors' => false]);
        return new Client('http://os:9200', $guzzle);
    }

    public function testIndexExistsTrueOn200(): void
    {
        $c = $this->clientWith([new Response(200)]);
        $this->assertTrue($c->indexExists('db_s_t'));
    }

    public function testIndexExistsFalseOn404(): void
    {
        $c = $this->clientWith([new Response(404)]);
        $this->assertFalse($c->indexExists('db_s_t'));
    }

    public function testCreateIndexThrowsOnError(): void
    {
        $c = $this->clientWith([new Response(400, [], json_encode(['error' => ['reason' => 'bad analyzer']]))]);
        $this->expectException(OpenSearchException::class);
        $c->createIndex('db_s_t', ['settings' => []]);
    }

    public function testSearchReturnsDecodedBody(): void
    {
        $c = $this->clientWith([new Response(200, [], json_encode(['hits' => ['total' => ['value' => 3]]]))]);
        $res = $c->search('db_s_t', '{"query":{"match_all":{}}}', true);
        $this->assertSame(3, $res['hits']['total']['value']);
    }

    /** "METHOD path" of every request made */
    private function requests(): array
    {
        return array_map(fn($t) => $t['request']->getMethod() . ' ' . $t['request']->getUri()->getPath(), $this->history);
    }

    public function testAliasTargetsListsIndicesBehindAlias(): void
    {
        $c = $this->clientWith([new Response(200, [], '{"db_s_t__b1":{"aliases":{"db_s_t":{}}}}')]);
        $this->assertSame(['db_s_t__b1'], $c->aliasTargets('db_s_t'));
        $this->assertSame(['GET /_alias/db_s_t'], $this->requests());
    }

    public function testAliasTargetsEmptyOn404(): void
    {
        $c = $this->clientWith([new Response(404, [], '{"error":"alias [db_s_t] missing","status":404}')]);
        $this->assertSame([], $c->aliasTargets('db_s_t'));
    }

    /** "Not an alias" is a 404. Anything else is "cannot say", and callers must not take it for a no. */
    public function testAliasTargetsThrowsWhenTheHostCannotSay(): void
    {
        $c = $this->clientWith([new Response(503, [], '{"error":{"reason":"cluster unavailable"}}')]);
        $this->expectException(OpenSearchException::class);
        $c->aliasTargets('db_s_t');
    }

    public function testDeleteIndexDeletesTargetsWhenNameIsAlias(): void
    {
        $c = $this->clientWith([
            new Response(200, [], '{"db_s_t__b1":{"aliases":{"db_s_t":{}}}}'),
            new Response(200, [], '{"acknowledged":true}'),
        ]);
        $c->deleteIndex('db_s_t');
        $this->assertSame(['GET /_alias/db_s_t', 'DELETE /db_s_t__b1'], $this->requests());
    }

    public function testDeleteIndexDeletesNameWhenNotAlias(): void
    {
        $c = $this->clientWith([new Response(404), new Response(200, [], '{"acknowledged":true}')]);
        $c->deleteIndex('db_s_t');
        $this->assertSame(['GET /_alias/db_s_t', 'DELETE /db_s_t'], $this->requests());
    }

    public function testUpdateAliasesPostsActions(): void
    {
        $actions = [['add' => ['index' => 'db_s_t__b2', 'alias' => 'db_s_t']]];
        $c = $this->clientWith([new Response(200, [], '{"acknowledged":true}')]);
        $c->updateAliases($actions);
        $this->assertSame(['POST /_aliases'], $this->requests());
        $this->assertSame(['actions' => $actions], json_decode((string)$this->history[0]['request']->getBody(), true));
    }

    public function testUpdateAliasesThrowsOnError(): void
    {
        $c = $this->clientWith([new Response(400, [], '{"error":{"reason":"no such index"}}')]);
        $this->expectException(OpenSearchException::class);
        $c->updateAliases([['add' => ['index' => 'nope', 'alias' => 'db_s_t']]]);
    }
}

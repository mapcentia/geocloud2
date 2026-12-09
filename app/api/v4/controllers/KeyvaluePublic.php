<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\api\v4\controllers;

use app\api\v4\AbstractApi;
use app\api\v4\AcceptableAccepts;
use app\api\v4\AcceptableMethods;
use app\api\v4\Controller;
use app\api\v4\Responses\Response;
use app\api\v4\Scope;
use app\exceptions\GC2Exception;
use app\inc\Connection;
use app\inc\DatabaseNotFound;
use app\inc\Route2;
use app\models\Keyvalue as KeyvalueModel;
use OpenApi\Attributes as OA;
use Override;
use PDOException;

/**
 * One key of the key/value store, read without a token.
 *
 * Only a public key answers, or a legacy key without an owner, which v4 treats as public.
 * A private key answers exactly as a key that does not exist, so the route does not tell
 * whether one is there. There is no list: knowing the key is what gives access, which is
 * how a shared link to a stored map state works.
 *
 * @package app\api\v4
 */
#[AcceptableMethods(['GET', 'HEAD', 'OPTIONS'])]
#[Controller(route: 'api/v4/keyvalue/database/{database}/{key}', scope: Scope::PUBLIC)]
class KeyvaluePublic extends AbstractApi
{
    public function __construct(public readonly Route2 $route, Connection $connection)
    {
        parent::__construct($connection);
        $this->resource = 'keyvalue';
    }

    /**
     * @throws GC2Exception
     */
    #[OA\Get(path: '/api/v4/keyvalue/database/{database}/{key}', operationId: 'getKeyvaluePublic', description: "Get a public key without a token, in the same shape as the token route. A key that is not public answers 404, as one that does not exist. Keys cannot be listed without a token.", summary: 'Get a public key without a token', tags: ['Keyvalue'])]
    #[OA\Parameter(name: 'database', description: 'Database name', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'mydb')]
    #[OA\Parameter(name: 'key', description: 'Key to fetch', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'my_key')]
    #[OA\Parameter(name: 'paths', description: "Project only the named JSON sub-trees of the value. Comma-separated paths, each a dot-separated segment sequence, e.g. 'user.name,active'. The result value is keyed by each path string.", in: 'query', required: false, schema: new OA\Schema(type: 'string'), example: 'user.name,active')]
    #[OA\Response(response: 200, description: 'Ok')]
    #[OA\Response(response: 404, description: 'The key does not exist or is not public (KEY_NOT_FOUND), or the database does not exist (DATABASE_NOT_FOUND)')]
    #[AcceptableAccepts(['application/json', '*/*'])]
    #[Override]
    public function get_index(): Response
    {
        $database = (string)$this->route->getParam('database');
        $this->connection = $this->connection->withDatabase($database);
        $paths = empty($_GET['paths']) || !is_string($_GET['paths']) ? null : Keyvalue::parsePaths($_GET['paths']);
        try {
            $row = new KeyvalueModel($this->connection)->getPublic((string)$this->route->getParam('key'), $paths);
        } catch (PDOException $e) {
            // The database comes from the URL: an unknown one is a missing resource (404)
            throw DatabaseNotFound::translate($e, $database);
        }
        if (empty($row)) {
            throw new GC2Exception("Not found", 404, null, "KEY_NOT_FOUND");
        }
        return $this->getResponse([Keyvalue::present($row)], single: true);
    }

    #[Override]
    public function post_index(): Response
    {
        // Read only
    }

    #[Override]
    public function put_index(): Response
    {
        // Read only
    }

    #[Override]
    public function patch_index(): Response
    {
        // Read only
    }

    #[Override]
    public function delete_index(): Response
    {
        // Read only
    }

    #[Override]
    public function validate(): void
    {
    }
}

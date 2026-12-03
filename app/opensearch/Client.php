<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\opensearch;

use app\conf\App;
use GuzzleHttp\Client as GuzzleClient;

class Client
{
    private string $host;
    private GuzzleClient $http;

    public function __construct(?string $host = null, ?GuzzleClient $http = null)
    {
        $raw = $host ?? (App::$param['esHost'] ?: 'http://127.0.0.1');
        $split = explode(':', $raw);
        $port = !empty($split[2]) ? $split[2] : '9200';
        $this->host = $split[0] . ':' . $split[1] . ':' . $port;
        $this->http = $http ?? new GuzzleClient([
            'timeout' => 60.0,
            'http_errors' => false,
            'headers' => ['Content-Type' => 'application/json'],
        ]);
    }

    public function indexExists(string $index): bool
    {
        $res = $this->http->head("$this->host/$index");
        return $res->getStatusCode() === 200;
    }

    public function createIndex(string $index, array $body): array
    {
        $res = $this->http->put("$this->host/$index", ['body' => json_encode($body)]);
        return $this->decodeOrThrow($res, "Could not create index '$index'");
    }

    /**
     * Drops what the name stands for. A name that is an alias (an index built by a
     * search job, see docs/superpowers/specs/2026-12-03-search-index-jobs-design.md)
     * cannot be deleted as an index: the indices behind it are dropped, and the alias
     * goes with them.
     */
    public function deleteIndex(string $index): void
    {
        foreach ($this->aliasTargets($index) ?: [$index] as $name) {
            $res = $this->http->delete("$this->host/$name");
            $code = $res->getStatusCode();
            if ($code !== 200 && $code !== 404) {
                $this->decodeOrThrow($res, "Could not delete index '$name'");
            }
        }
    }

    /**
     * The concrete indices an alias points at. Empty when the name is not an alias,
     * whether it is an index of its own or nothing at all.
     *
     * Only a 404 means "not an alias". Any other failure means the host cannot say, and
     * is thrown: a caller that took it for a no would add a second index to the name, or
     * drop an index that is live.
     *
     * @return list<string>
     * @throws OpenSearchException
     */
    public function aliasTargets(string $name): array
    {
        $res = $this->http->get("$this->host/_alias/$name");
        if ($res->getStatusCode() === 404) {
            return [];
        }
        if ($res->getStatusCode() !== 200) {
            $this->decodeOrThrow($res, "Could not look up alias '$name'");
        }
        $body = json_decode((string)$res->getBody(), true);
        return is_array($body) ? array_map('strval', array_keys($body)) : [];
    }

    /**
     * Applies alias actions in one atomic step: a search sees either the state before
     * or the state after, never one in between.
     *
     * @param list<array<string, array<string, string>>> $actions
     * @throws OpenSearchException
     */
    public function updateAliases(array $actions): void
    {
        $res = $this->http->post("$this->host/_aliases", ['body' => json_encode(['actions' => $actions])]);
        $this->decodeOrThrow($res, "Could not update aliases");
    }

    /**
     * Forces a near-real-time refresh so documents just bulk-indexed are immediately
     * searchable. Best-effort: errors are swallowed since this is only a convenience.
     */
    public function refresh(string $index): void
    {
        try {
            $this->http->post("$this->host/$index/_refresh");
        } catch (\Throwable) {
            // Ignore — refresh is best-effort.
        }
    }

    public function search(string $index, string $query, bool $isBody): array
    {
        $url = "$this->host/$index/_search";
        if ($isBody) {
            $res = $this->http->post($url, ['body' => $query]);
        } else {
            $res = $this->http->get($url . ($query !== '' ? "?$query" : ''));
        }
        return $this->decodeOrThrow($res, "Search failed on index '$index'");
    }

    private function decodeOrThrow(\Psr\Http\Message\ResponseInterface $res, string $context): array
    {
        $body = json_decode((string)$res->getBody(), true);
        $code = $res->getStatusCode();
        if ($code < 200 || $code >= 300) {
            throw new OpenSearchException($context, $code, is_array($body) ? $body : null);
        }
        return is_array($body) ? $body : [];
    }
}

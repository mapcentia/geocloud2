<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\inc;

/**
 * Outbound HTTP proxy for scheduler imports, switched on per source host.
 *
 * Some data providers only answer clients in their own country (geo-blocking)
 * or from an allow-listed address. A scheduler that runs elsewhere reaches
 * them through a forward proxy with an address they accept. Only the hosts
 * listed in gc2scheduler.proxy.hosts go through the proxy; every other source
 * is still fetched directly.
 *
 * Config (app/conf/App.php):
 *
 *   "gc2scheduler" => [
 *       "proxy" => [
 *           "url" => "http://user:secret@proxy.example.dk:3128",
 *           "hosts" => ["wfs.example.dk", "*.kommune.dk"],
 *       ],
 *   ]
 *
 * Host patterns, compared case-insensitively with the host of the job URL:
 *   "wfs.example.dk"  that host only
 *   "*.example.dk"    every sub-domain of example.dk, not example.dk itself
 *   "*"               every host
 */
final class SchedulerProxy
{
    /** @var string[] lower-cased host patterns */
    private readonly array $hosts;
    private readonly ?string $url;

    /**
     * @param string|null $url proxy URL as libcurl takes it, credentials included
     * @param array<int, mixed> $hosts
     */
    public function __construct(?string $url, array $hosts = [])
    {
        $url = $url !== null ? trim($url) : '';
        $clean = [];
        foreach ($hosts as $host) {
            if (is_string($host) && trim($host) !== '') {
                $clean[] = strtolower(trim($host));
            }
        }
        $this->url = $url !== '' ? $url : null;
        $this->hosts = $clean;
    }

    /**
     * @param mixed $conf App::$param['gc2scheduler']['proxy'] ?? null
     */
    public static function fromConfig(mixed $conf): self
    {
        if (!is_array($conf)) {
            return new self(null);
        }
        $url = $conf['url'] ?? null;
        $hosts = $conf['hosts'] ?? [];
        return new self(is_string($url) ? $url : null, is_array($hosts) ? $hosts : []);
    }

    /**
     * The proxy URL to use for a request to $url, or null for a direct request.
     */
    public function forUrl(string $url): ?string
    {
        if ($this->url === null || !$this->hosts) {
            return null;
        }
        $host = parse_url(trim($url), PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower(rtrim($host, '.'));
        foreach ($this->hosts as $pattern) {
            if (self::hostMatches($host, $pattern)) {
                return $this->url;
            }
        }
        return null;
    }

    public static function hostMatches(string $host, string $pattern): bool
    {
        $host = strtolower($host);
        $pattern = strtolower($pattern);
        if ($pattern === '*') {
            return true;
        }
        if (str_starts_with($pattern, '*.')) {
            $suffix = substr($pattern, 1); // ".example.dk"
            return strlen($host) > strlen($suffix) && str_ends_with($host, $suffix);
        }
        return $host === $pattern;
    }

    /**
     * The proxy URL without its credentials, safe for the run log.
     */
    public static function redact(string $proxyUrl): string
    {
        return (string)preg_replace('#^([a-z][a-z0-9+.\-]*://)?[^/@]*@#i', '$1', $proxyUrl);
    }

    /**
     * Response header lines of a GET on $url through $proxyUrl, in the shape
     * get_headers() returns them (status line first, redirects included). The
     * transfer is aborted at the first body byte. Empty array on failure.
     *
     * @return string[]
     */
    public static function headers(string $url, string $proxyUrl, int $timeout = 30): array
    {
        $lines = [];
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_PROXY, $proxyUrl);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        // The proxy's own "200 Connection established" answer to CONNECT is not
        // a header of the resource.
        curl_setopt($ch, CURLOPT_SUPPRESS_CONNECT_HEADERS, true);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, string $line) use (&$lines): int {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $lines[] = $trimmed;
            }
            return strlen($line);
        });
        // Returning 0 stops the transfer: only the headers are wanted.
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, fn($ch, string $data): int => 0);
        curl_exec($ch);
        curl_close($ch);
        return $lines;
    }
}

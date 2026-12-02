<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\api\v4\Responses;

final class GetResponse extends Response
{
    /**
     * @param array<string,string> $headers extra response headers (name => value), emitted by Route2
     */
    public function __construct(protected array|string|null $data, public readonly array $headers = [])
    {
        parent::__construct(200, $data);
    }
}
<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2025 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 *
 */

namespace app\auth\types;


enum GrantType: string
{
    /** The name RFC 8628 gives the device grant. DEVICE_CODE is the short name GC2 started with; both are accepted. */
    public const string DEVICE_CODE_URN = 'urn:ietf:params:oauth:grant-type:device_code';

    case PASSWORD = 'password';
    case  AUTHORIZATION_CODE = 'authorization_code';
    case REFRESH_TOKEN = 'refresh_token';
    case DEVICE_CODE = 'device_code';
    case TOKEN_EXCHANGE = 'urn:ietf:params:oauth:grant-type:token-exchange';
}

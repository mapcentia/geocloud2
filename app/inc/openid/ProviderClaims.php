<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\inc\openid;

use app\exceptions\GC2Exception;
use stdClass;

/**
 * Interprets the claims of a validated provider token: which databases the user may sign in to,
 * whether as owner, plus name, e-mail and properties.
 *
 * The `database` claim is a comma separated list or `*`. The `superuser` claim is a comma separated
 * list or `*` and only narrows: owner is allowed for a database only if `database` allows it too.
 */
final readonly class ProviderClaims
{
    public function __construct(public stdClass $claims)
    {
    }

    public function allows(string $database, bool $asOwner): bool
    {
        $databases = $this->list('database');
        if ($databases === null || !($databases === '*' || in_array($database, $databases, true))) {
            return false;
        }
        return !$asOwner || $this->ownerAllowedFor($database);
    }

    /**
     * @return array<int, array{database: string, owner: bool}>|null null when any database is allowed (it must be typed)
     */
    public function choices(): ?array
    {
        $databases = $this->list('database');
        if ($databases === '*') {
            return null;
        }
        $choices = [];
        foreach ($databases ?? [] as $database) {
            $choices[] = ['database' => $database, 'owner' => false];
            if ($this->ownerAllowedFor($database)) {
                $choices[] = ['database' => $database, 'owner' => true];
            }
        }
        return $choices;
    }

    /**
     * Whether the `superuser` claim names the database. Does not look at the `database` claim.
     */
    public function ownerAllowedFor(string $database): bool
    {
        $superusers = $this->list('superuser');
        return $superusers === '*' || ($superusers !== null && in_array($database, $superusers, true));
    }

    public function username(): string
    {
        $name = $this->claims->preferred_username ?? null;
        if (!is_string($name) || trim($name) === '') {
            throw new GC2Exception('The provider token has no preferred_username', 400, null, 'INVALID_PROVIDER_TOKEN');
        }
        return $name;
    }

    public function email(): ?string
    {
        $email = $this->claims->email ?? null;
        return is_string($email) && $email !== '' ? $email : null;
    }

    public function properties(): ?stdClass
    {
        $properties = $this->claims->gc2_properties ?? null;
        return $properties instanceof stdClass ? $properties : null;
    }

    /**
     * @return string[]|'*'|null the trimmed, non-empty items; '*' for the wildcard; null when the claim is not a string
     */
    private function list(string $claim): array|string|null
    {
        $value = $this->claims->$claim ?? null;
        if (!is_string($value)) {
            return null;
        }
        $items = array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), static fn(string $i) => $i !== '')));
        return in_array('*', $items, true) ? '*' : $items;
    }
}

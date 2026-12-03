<?php
/**
 * @author     Martin Høgh <mh@mapcentia.com>
 * @copyright  2013-2026 MapCentia ApS
 * @license    http://www.gnu.org/licenses/#AGPL  GNU AFFERO GENERAL PUBLIC LICENSE 3
 */

namespace app\opensearch;

/**
 * Names and alias actions for building a search index beside the live one.
 *
 * Clients search `<database>_<schema>_<table>`. A search job builds into
 * `<that name>__b<unix time>` and then moves the name over as an alias, so the
 * old index answers until the new one is complete.
 */
final class AliasSwitch
{
    public static function searchName(string $database, string $schema, string $relation): string
    {
        return $database . "_" . $schema . "_" . $relation;
    }

    /**
     * @param callable(string): bool $exists is there already an index with this name?
     */
    public static function buildIndexName(string $searchName, int $time, callable $exists): string
    {
        do {
            $name = $searchName . "__b" . $time++;
        } while ($exists($name));
        return $name;
    }

    /**
     * The actions that make the search name point at the new index, for one atomic
     * `_aliases` call.
     *
     * @param list<string> $currentAliasTargets indices the search name points at as an alias today
     * @param bool $concreteIndexHasName an index of its own carries the search name (built by PUT or v2)
     * @return list<array<string, array<string, string>>>
     */
    public static function actions(string $searchName, string $newIndex, array $currentAliasTargets, bool $concreteIndexHasName): array
    {
        $actions = [];
        if ($concreteIndexHasName) {
            $actions[] = ['remove_index' => ['index' => $searchName]];
        }
        foreach ($currentAliasTargets as $old) {
            $actions[] = ['remove' => ['index' => $old, 'alias' => $searchName]];
        }
        $actions[] = ['add' => ['index' => $newIndex, 'alias' => $searchName]];
        return $actions;
    }
}

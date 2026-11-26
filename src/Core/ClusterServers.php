<?php
declare(strict_types=1);

namespace Sernuvio\Core;

final class ClusterServers
{
    public static function validId(string $id): bool
    {
        return preg_match('/^[a-z][a-z0-9-]{0,62}$/D', $id) === 1;
    }

    /** @return array<string, string> Server ID => display name */
    public static function available(): array
    {
        $servers = [];

        foreach ((array) App::config('cluster.servers', []) as $id => $name) {
            if (is_string($id) && self::validId($id)
                && is_string($name) && trim($name) !== '') {
                $servers[$id] = trim($name);
            }
        }

        ksort($servers);

        return $servers;
    }

    /** @return list<string>|null */
    public static function selection(mixed $input): ?array
    {
        if (!is_array($input) || !array_is_list($input)) {
            return null;
        }

        $servers = self::available();
        foreach ($input as $id) {
            if (!is_string($id) || !isset($servers[$id])) {
                return null;
            }
        }

        $selected = array_values(array_unique($input));
        sort($selected, SORT_STRING);

        return $selected;
    }
}

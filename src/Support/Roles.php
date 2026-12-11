<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Role hierarchy of the admin accounts (names from `config/roles.php`).
 *
 *   admin  ⊃  chief-editor  ⊃  editor        (member stands apart)
 *
 * A check for a role passes for that role and every role above it: a route,
 * task, menu group or plugin page for `editor` is open to a chief editor too,
 * one for `chief-editor` to admins. `admin` passes every check.
 *
 * What the chief editor adds over an editor: managing the editorial accounts
 * (editors, chief editors, members — never admins), clearing the search log
 * and every kind of redirect rule. Site settings, plugin settings and tasks
 * without `roles` stay with admins.
 */
final class Roles
{
    public const ADMIN        = 'admin';
    public const CHIEF_EDITOR = 'chief-editor';
    public const EDITOR       = 'editor';
    public const MEMBER       = 'member';

    /** Role ⇒ the roles it includes directly (admin includes every role). */
    public const INCLUDES = [
        self::CHIEF_EDITOR => [self::EDITOR],
    ];

    /** Admin roles from highest to lowest — for labels (`role_<name>`). */
    public const RANKED = [self::ADMIN, self::CHIEF_EDITOR, self::EDITOR];

    /**
     * Names that pass a check for `$role`: the role itself, `admin` and every
     * role that includes it (transitively) — only names present in `$rolesMap`.
     *
     * @param array<string, int> $rolesMap
     * @return list<string>
     */
    public static function granting(string $role, array $rolesMap): array
    {
        $names = [$role];
        $added = true;
        while ($added) {
            $added = false;
            foreach (self::INCLUDES as $higher => $included) {
                if (!in_array($higher, $names, true) && array_intersect($included, $names) !== []) {
                    $names[] = $higher;
                    $added   = true;
                }
            }
        }
        $names[] = self::ADMIN;
        return array_values(array_filter(array_unique($names), fn (string $n) => isset($rolesMap[$n])));
    }

    /**
     * Bitmasks of `granting()` — for `Auth::hasAnyRole(...)`; [] for an unknown role.
     *
     * @param array<string, int> $rolesMap
     * @return list<int>
     */
    public static function grantingMasks(string $role, array $rolesMap): array
    {
        if (!isset($rolesMap[$role])) {
            return [];
        }
        return array_map(fn (string $n) => $rolesMap[$n], self::granting($role, $rolesMap));
    }

    /** Do the held role names pass a check for `$role`? */
    public static function allows(array $held, string $role, array $rolesMap): bool
    {
        return isset($rolesMap[$role]) && array_intersect($held, self::granting($role, $rolesMap)) !== [];
    }

    /**
     * The list plus every role that includes one of them (config `admin.roles`
     * = ['admin', 'editor'] lets chief editors in too).
     *
     * @param list<string> $names
     * @param array<string, int> $rolesMap
     * @return list<string>
     */
    public static function expand(array $names, array $rolesMap): array
    {
        $out = [];
        foreach ($names as $name) {
            if (!isset($rolesMap[$name])) {
                continue;
            }
            $out[] = $name;
            foreach (self::granting($name, $rolesMap) as $higher) {
                // Admins only when listed — the config decides who enters the admin.
                if ($higher !== self::ADMIN) {
                    $out[] = $higher;
                }
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Roles an account holding `$held` may give to (or take from) other users:
     * admins every role, chief editors every role except admin, others none.
     *
     * @param list<string> $held
     * @param array<string, int> $rolesMap
     * @return list<string>
     */
    public static function assignable(array $held, array $rolesMap): array
    {
        if (in_array(self::ADMIN, $held, true)) {
            return array_keys($rolesMap);
        }
        if (self::allows($held, self::CHIEF_EDITOR, $rolesMap)) {
            return array_values(array_filter(array_keys($rolesMap), fn (string $n) => $n !== self::ADMIN));
        }
        return [];
    }

    /** The highest admin role of the list, for a label; null = none (member). */
    public static function top(array $held): ?string
    {
        foreach (self::RANKED as $name) {
            if (in_array($name, $held, true)) {
                return $name;
            }
        }
        return null;
    }
}

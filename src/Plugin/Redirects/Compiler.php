<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

use Station0\Support\AtomicFile;

/**
 * Normalized rules → the compiled rule set (a plain array, written to
 * `writable/cache/redirects.php` and served from opcache):
 *
 *   rules        index ⇒ rule (+ `names` of a pattern)
 *   exact        path ⇒ index        exactCi  lower-case path ⇒ index
 *   regex        one combined (*MARK) regex for patterns + regexes, or null
 *   force*       the same three for `force` rules; hasForce
 *   byTarget     static local target ⇒ indexes        (admin: incoming rules)
 *   bySubtree    auto subtree target prefix ⇒ indexes  (admin: "via /old/…")
 *   byFrom       exact source ⇒ indexes                (admin: force / shadowed)
 *   lang         code ⇒ {exact, exactCi, regex} of the rules with `lang`
 *   langByTarget, langBySubtree   code ⇒ the same admin indexes for `lang`
 *                rules (targets are public paths in that language)
 *                (public paths; left out of every other map)
 *
 * First match wins in file order; exact rules before patterns / regexes.
 */
final class Compiler
{
    public const VERSION = 5;   // 4: rule `count` is ?bool (null = countAll); 5: each body in its own group

    /** @param list<array> $rules normalized, valid rules in file order */
    public static function compile(array $rules): array
    {
        $set = [
            'v' => self::VERSION, 'rules' => [],
            'exact' => [], 'exactCi' => [], 'regex' => null,
            'forceExact' => [], 'forceExactCi' => [], 'forceRegex' => null, 'hasForce' => false,
            'byTarget' => [], 'bySubtree' => [], 'byFrom' => [], 'lang' => [],
            'langByTarget' => [], 'langBySubtree' => [],
        ];
        $alternatives = ['' => [], 'force' => []];
        $langAlternatives = [];

        foreach (array_values($rules) as $i => $rule) {
            $rule['lang'] ??= null;
            $rule['names'] = $rule['type'] === 'pattern' ? Rules::placeholders($rule['from']) : [];
            $set['rules'][$i] = $rule;

            if ($rule['lang'] !== null) {
                $maps = &$set['lang'][$rule['lang']];
                $maps ??= ['exact' => [], 'exactCi' => [], 'regex' => null];
                if ($rule['type'] === 'exact') {
                    $map = $rule['caseless'] ? 'exactCi' : 'exact';
                    $maps[$map][$rule['caseless'] ? strtolower($rule['from']) : $rule['from']] ??= $i;
                } else {
                    $body = Rules::regexBody($rule);
                    $langAlternatives[$rule['lang']][] = ($rule['caseless'] ? '(?i:' . $body . ')' : '(?:' . $body . ')') . '(*MARK:' . $i . ')';
                }
                unset($maps);
                if (($target = Rules::staticTarget($rule)) !== null) {
                    $set['langByTarget'][$rule['lang']][$target][] = $i;
                }
                if ($rule['auto'] !== null && ($subtree = Rules::subtree($rule)) !== null) {
                    $set['langBySubtree'][$rule['lang']][$subtree[1]][] = $i;
                }
                continue;
            }
            $p = $rule['force'] ? 'force' : '';

            if ($rule['type'] === 'exact') {
                $exactKey = $p === 'force' ? 'forceExact' : 'exact';
                $map = $rule['caseless'] ? $exactKey . 'Ci' : $exactKey;
                $key = $rule['caseless'] ? strtolower($rule['from']) : $rule['from'];
                $set[$map][$key] ??= $i;
                $set['byFrom'][$rule['from']][] = $i;
            } else {
                $body = Rules::regexBody($rule);
                $alternatives[$p][] = ($rule['caseless'] ? '(?i:' . $body . ')' : '(?:' . $body . ')') . '(*MARK:' . $i . ')';
            }
            $set['hasForce'] = $set['hasForce'] || $rule['force'];

            if (($target = Rules::staticTarget($rule)) !== null) {
                $set['byTarget'][$target][] = $i;
            }
            if ($rule['auto'] !== null && ($subtree = Rules::subtree($rule)) !== null) {
                $set['bySubtree'][$subtree[1]][] = $i;
            }
        }
        foreach (['' => 'regex', 'force' => 'forceRegex'] as $p => $key) {
            if ($alternatives[$p] !== []) {
                // Branch reset: every alternative numbers its groups from 1.
                $set[$key] = Rules::delimit('^(?|' . implode('|', $alternatives[$p]) . ')$');
            }
        }
        foreach ($langAlternatives as $lang => $list) {
            $set['lang'][$lang]['regex'] = Rules::delimit('^(?|' . implode('|', $list) . ')$');
        }
        return $set;
    }

    /**
     * Only what the per-request force check needs: the force rules and their
     * maps. Kept in its own small file so a normal request never loads the
     * full rule set.
     */
    public static function forceSubset(array $set): array
    {
        $force = array_filter($set['rules'], fn (array $rule) => $rule['force']);
        return ['rules' => $force, 'exact' => [], 'exactCi' => [], 'regex' => null,
            'byTarget' => [], 'bySubtree' => [], 'byFrom' => [], 'lang' => [],
            'langByTarget' => [], 'langBySubtree' => []]
            + array_intersect_key($set, array_flip(['v', 'forceExact', 'forceExactCi', 'forceRegex', 'hasForce']));
    }

    /** The force-only file beside the compiled set: redirects.php → redirects.force.php. */
    public static function forceFile(string $file): string
    {
        return (string) preg_replace('/\.php$/', '.force.php', $file);
    }

    /**
     * Write the compiled set and its force subset as PHP files. False when
     * one could not be written: both are removed then, so an older set is
     * not used in its place — the next lookup compiles again.
     */
    public static function write(array $set, string $file): bool
    {
        // Force file first: a reader that sees the new main file also gets the matching force file.
        foreach ([self::forceFile($file) => self::forceSubset($set), $file => $set] as $path => $data) {
            $php = "<?php\n// Compiled from _redirects.yaml — do not edit; regenerated automatically.\nreturn "
                . var_export($data, true) . ";\n";
            if (!AtomicFile::tryWrite($path, $php, opcache: true)) {
                @unlink(self::forceFile($file));
                @unlink($file);
                return false;
            }
        }
        return true;
    }
}

<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

use Psr\Log\LoggerInterface;
use Station0\Bootstrap;
use Station0\Plugin\Plugins;
use Station0\Support\AtomicFile;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The rules file `site/content/_redirects.yaml` and its compiled copy.
 *
 * Every write takes a lock, rewrites the YAML (AtomicFile) and
 * recompiles, so the admin, console and auto rules never step on each other.
 * Hand edits are picked up on the next 404 (mtime check) or by
 * `console redirects:compile`.
 */
final class Store
{
    public const HEADER = "# Redirect rules — see docs/redirects.md in lexislav/station0.\n"
        . "# Rewritten by the admin and console: comments in this file are not kept.\n";

    private ?Matcher $matcher = null;
    private ?Matcher $forceMatcher = null;

    /** @var list<string>|null */
    private ?array $reservedList = null;

    /** @var list<string>|null */
    private ?array $refusedList = null;

    /**
     * @param list<string>|\Closure(): list<string> $reserved path prefixes rules
     *        may not redirect from (a closure is called on first validation)
     * @param ?\Closure(): list<string> $refused  more such prefixes, for new rules
     *        only: a stored rule from one of them still loads (forConfig())
     */
    public function __construct(
        private readonly string $file,
        private readonly string $compiled,
        private readonly array|\Closure $reserved = [],
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $refused = null,
    ) {}

    /**
     * The store of a site, from its config — e.g. in a site task:
     * Store::forConfig($task->config()).
     *
     * New rules (save(), import()) are checked like in the admin: not from
     * a site action or a path a plugin serves (`/robots.txt`) either. Rules
     * stored before that was checked here still load.
     */
    public static function forConfig(array $config, ?LoggerInterface $logger = null): self
    {
        return new self(
            $config['paths']['content'] . '/_redirects.yaml',
            $config['paths']['cache'] . '/redirects.php',
            array_values(array_filter([$config['adminPath'] ?? '/admin', '/thumb', $config['access']['loginPath'] ?? null])),
            $logger,
            // The site's container, built only when a rule is added.
            function () use ($config): array {
                $root = dirname(__DIR__, 3);
                return Plugins::systemPaths(Bootstrap::container(
                    $config, require $root . '/config/roles.php', $root, Bootstrap::plugins($config)));
            },
        );
    }

    /** Prefixes a new rule may not redirect from. @return list<string> */
    private function refused(): array
    {
        return $this->refusedList ??= array_values(array_unique(
            [...$this->reserved(), ...($this->refused !== null ? ($this->refused)() : [])]));
    }

    /** @return list<string> */
    public function reserved(): array
    {
        return $this->reservedList ??= $this->reserved instanceof \Closure ? ($this->reserved)() : $this->reserved;
    }

    public function file(): string
    {
        return $this->file;
    }

    /**
     * Rules from the YAML, normalized. Invalid ones are left out of `rules`
     * and listed in `invalid` with their errors.
     *
     * `broken` holds the parse error when the file is not valid YAML.
     *
     * @return array{rules: list<array>, invalid: list<array{raw: mixed, errors: list<string>}>, broken: ?string}
     */
    public function load(): array
    {
        $rules = [];
        $invalid = [];
        $seen = [];
        $broken = null;
        foreach ($this->readRaw($broken) as $raw) {
            try {
                $rule = Rules::normalize(is_array($raw) ? $raw : []);
                $errors = Rules::validate($rule, $this->reserved());
                if (isset($seen[$rule['id']])) {
                    $errors[] = 'Duplicate source — the earlier rule wins.';
                }
            } catch (\InvalidArgumentException $e) {
                $errors = [$e->getMessage()];
            }
            if ($errors !== []) {
                $invalid[] = ['raw' => $raw, 'errors' => $errors];
                continue;
            }
            $seen[$rule['id']] = true;
            $rules[] = $rule;
        }
        return ['rules' => $rules, 'invalid' => $invalid, 'broken' => $broken];
    }

    /**
     * The matcher for the current rules. Recompiles when the YAML is newer
     * than the compiled file (one stat — this runs on the 404 path and in
     * the admin, never on a normal page request).
     */
    public function matcher(): Matcher
    {
        if ($this->matcher !== null) {
            return $this->matcher;
        }
        $set = is_file($this->compiled) ? @include $this->compiled : null;
        if (!is_array($set) || ($set['v'] ?? null) !== Compiler::VERSION
            || (is_file($this->file) && filemtime($this->file) > filemtime($this->compiled))) {
            $set = $this->compile();
        }
        return $this->matcher = new Matcher($set);
    }

    /**
     * Force rules only, from the small force file — for the per-request
     * check, so it trusts the compiled file without a stat. A hand edit of
     * force rules applies after the next 404 or `console redirects:compile`.
     */
    public function forceMatcher(): Matcher
    {
        if ($this->forceMatcher !== null) {
            return $this->forceMatcher;
        }
        $set = @include Compiler::forceFile($this->compiled);
        if (!is_array($set) || ($set['v'] ?? null) !== Compiler::VERSION) {
            $set = Compiler::forceSubset($this->compile());
        }
        return $this->forceMatcher = new Matcher($set);
    }

    /** Recompile from the YAML; invalid rules are logged and skipped. */
    public function compile(): array
    {
        $loaded = $this->load();
        foreach ($loaded['invalid'] as $bad) {
            $this->logger?->warning(sprintf('Redirect rule skipped (%s): %s',
                json_encode($bad['raw'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), implode(' ', $bad['errors'])));
        }
        $set = Compiler::compile($loaded['rules']);
        if (!Compiler::write($set, $this->compiled)) {
            $this->logger?->warning('Redirect rules: the compiled copy ' . $this->compiled . ' cannot be written; the rules are compiled on every lookup.');
        }
        $this->matcher = $this->forceMatcher = null;
        return $set;
    }

    public function find(string $id): ?array
    {
        foreach ($this->load()['rules'] as $rule) {
            if ($rule['id'] === $id) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * Add a rule, or replace the rule $replaceId with it (same position).
     *
     * @throws \InvalidArgumentException with the validation errors, one per line
     */
    public function save(array $raw, ?string $replaceId = null): array
    {
        $rule   = Rules::normalize($raw);
        // A stored rule keeps its source when only the rest of it changes.
        $stored = $replaceId !== null && $replaceId === $rule['id'] && $this->find($replaceId) !== null;
        $errors = Rules::validate($rule, $stored ? $this->reserved() : $this->refused());
        if ($errors !== []) {
            throw new \InvalidArgumentException(implode("\n", $errors));
        }
        $this->mutate(function (array $rules) use ($rule, $replaceId): array {
            $position = null;
            foreach ($rules as $i => $existing) {
                if ($existing['id'] === $replaceId) {
                    $position = $i;
                } elseif ($existing['id'] === $rule['id']) {
                    throw new \InvalidArgumentException('A rule for this source already exists.');
                }
            }
            if ($position !== null) {
                $rules[$position] = $rule;
            } else {
                $rules[] = $rule;
            }
            if (($loop = self::loopIn($rules, $rule)) !== null) {
                throw new \InvalidArgumentException("This rule makes a redirect loop: {$loop}.");
            }
            return $rules;
        });
        return $rule;
    }

    public function remove(string $id): bool
    {
        $removed = false;
        $this->mutate(function (array $rules) use ($id, &$removed): array {
            $kept = array_values(array_filter($rules, fn (array $r) => $r['id'] !== $id));
            $removed = count($kept) !== count($rules);
            return $kept;
        });
        return $removed;
    }

    /**
     * A page moved from $old to $new (slug change or drag & drop): one
     * subtree rule `/old/{path*}` → `/new/{path}`, chains flattened, and rules
     * redirecting away from the page's new location removed (renaming back).
     *
     * With $lang: a translated slug changed — $old / $new are public paths in
     * that language, and only that language's rules are touched or added.
     */
    public function recordMove(string $old, string $new, string $note = '', ?string $lang = null): void
    {
        $old = Rules::normalizePath($old);
        $new = Rules::normalizePath($new);
        if ($old === $new || $old === '/' || $new === '/') {
            return;
        }
        $this->mutate(function (array $rules) use ($old, $new, $note, $lang): array {
            $under = fn (string $path, string $prefix): bool => $path === $prefix || str_starts_with($path, $prefix . '/');
            $out = [];
            foreach ($rules as $rule) {
                if (($rule['lang'] ?? null) !== $lang) {
                    $out[] = $rule;   // another language's rules (public paths there)
                    continue;
                }
                // The page lives at $new now: rules away from it are dead.
                if (($rule['type'] === 'exact' && $rule['from'] === $new && !$rule['force'])
                    || ($rule['auto'] !== null && (Rules::subtree($rule)[0] ?? null) === $new)) {
                    continue;
                }
                // Flatten: whatever pointed into the old location points to the new one.
                if ($rule['to'] !== null && str_starts_with($rule['to'], '/') && $under(strtok($rule['to'], '?'), $old)) {
                    $rule['to'] = $new . substr($rule['to'], strlen($old));
                }
                $subtree = Rules::subtree($rule);
                if (($rule['type'] === 'exact' && Rules::staticTarget($rule) === $rule['from'])
                    || ($subtree !== null && $subtree[0] === $subtree[1])) {
                    continue;   // became a self-redirect
                }
                $out[] = $rule;
            }
            $auto = Rules::normalize([
                'from' => $old . '/{path*}',
                'to'   => $new . '/{path}',
                'auto' => date('Y-m-d'),
                'note' => $note,
                'lang' => $lang,
            ]);
            $out = array_values(array_filter($out, fn (array $r) => $r['id'] !== $auto['id']));
            $out[] = $auto;
            return $out;
        });
    }

    /** What a page delete may do with the page's URLs (keep = nothing). */
    public const DELETE_CHOICES = ['parent', 'gone', 'keep'];

    /**
     * Rules whose local target is $path or under it (its subtree) — what a
     * delete of the page retargets. With $lang: that language's rules
     * ($path = a public path there).
     *
     * @return list<array>
     */
    public function pointingInto(string $path, ?string $lang = null): array
    {
        $path = Rules::normalizePath($path);
        return array_values(array_filter($this->load()['rules'],
            fn (array $rule) => ($rule['lang'] ?? null) === $lang && self::targetsUnder($rule, $path)));
    }

    /**
     * A page at $path was deleted with its subtree.
     *
     * - `parent`: one rule `/path/{path*}` → $parent (301) and every rule
     *   pointing into the subtree retargeted to $parent;
     * - `gone`: one rule `/path/{path*}` answering 410 and those rules made 410;
     * - `keep`: nothing.
     *
     * With $lang the paths are public paths in that language and only its
     * `lang` rules are touched or added. $addRule false: only retarget (the
     * neutral rule already covers that language's URL).
     */
    public function recordDelete(string $path, string $parent, string $choice, string $note = '', ?string $lang = null, bool $addRule = true): void
    {
        $path   = Rules::normalizePath($path);
        $parent = Rules::normalizePath($parent);
        if ($choice === 'keep' || !in_array($choice, self::DELETE_CHOICES, true) || $path === '/') {
            return;
        }
        $this->mutate(function (array $rules) use ($path, $parent, $choice, $note, $lang, $addRule): array {
            $out = [];
            foreach ($rules as $rule) {
                if (($rule['lang'] ?? null) !== $lang || !self::targetsUnder($rule, $path)) {
                    $out[] = $rule;
                    continue;
                }
                if ($choice === 'gone') {
                    $rule['status'] = 410;
                    $rule['to']     = null;
                } else {
                    // The subtree is gone too: everything lands on the parent.
                    $rule['to'] = $parent;
                    if ($rule['status'] === 410) {
                        $rule['status'] = 301;
                    }
                    if ($rule['type'] === 'exact' && $rule['from'] === $parent) {
                        continue;   // became a self-redirect
                    }
                }
                $out[] = $rule;
            }
            if ($addRule) {
                $new = Rules::normalize([
                    'from'   => $path . '/{path*}',
                    'to'     => $choice === 'parent' ? $parent : null,
                    'status' => $choice === 'parent' ? 301 : 410,
                    'auto'   => date('Y-m-d'),
                    'note'   => $note,
                    'lang'   => $lang,
                ]);
                $out = array_values(array_filter($out, fn (array $r) => $r['id'] !== $new['id']));
                $out[] = $new;
            }
            return $out;
        });
    }

    /** A local target (static, or a pattern's path) at $path or below it. */
    private static function targetsUnder(array $rule, string $path): bool
    {
        $to = $rule['to'];
        if ($to === null || !str_starts_with($to, '/') || str_starts_with($to, '//')) {
            return false;
        }
        $target = rtrim((string) strtok($to, '?'), '/');
        $target = $target === '' ? '/' : $target;
        return $target === $path || str_starts_with($target, $path . '/');
    }

    /**
     * Rows of [from, to, status] (CSV import). Each valid row is added;
     * existing sources are skipped, and so is a rule that would close a
     * redirect loop (as in save()).
     *
     * @param iterable<array> $rows
     * @return array{added: int, errors: list<string>}
     */
    public function import(iterable $rows): array
    {
        $added  = 0;
        $errors = [];
        $line   = 0;
        $this->mutate(function (array $rules) use ($rows, &$added, &$errors, &$line): array {
            $ids = array_flip(array_column($rules, 'id'));
            $new = [];   // index in $rules ⇒ CSV line
            foreach ($rows as $row) {
                $line++;
                $row = array_map('trim', array_map('strval', array_values($row)));
                if ($row === [] || $row === [''] || ($line === 1 && strtolower($row[0]) === 'from')) {
                    continue;
                }
                try {
                    $rule = Rules::normalize(['from' => $row[0], 'to' => $row[1] ?? '', 'status' => ($row[2] ?? '') !== '' ? $row[2] : 301]);
                    $problems = Rules::validate($rule, $this->refused());
                } catch (\InvalidArgumentException $e) {
                    $problems = [$e->getMessage()];
                }
                if ($problems === [] && isset($ids[$rule['id']])) {
                    $problems = ['source already has a rule'];
                }
                if ($problems !== []) {
                    $errors[$line] = "line {$line}: " . implode(' ', $problems);
                    continue;
                }
                $new[count($rules)] = $line;
                $rules[] = $rule;
                $ids[$rule['id']] = true;
            }
            foreach (self::closingLoops($rules, array_keys($new)) as $i => $loop) {
                $errors[$new[$i]] = "line {$new[$i]}: This rule makes a redirect loop: {$loop}.";
                unset($rules[$i], $new[$i]);
            }
            $added = count($new);
            ksort($errors);
            return array_values($rules);
        });
        return ['added' => $added, 'errors' => array_values($errors)];
    }

    /**
     * Which of the rules at $candidates to leave out so that none of them
     * loops, with the loop each would close. The whole set is compiled once;
     * only when something loops are the rules involved put back one by one,
     * in order, so the first rules of a loop stay and the one that closes it
     * goes.
     *
     * @param list<array> $rules
     * @param list<int> $candidates indexes in $rules
     * @return array<int, string> index ⇒ chain
     */
    private static function closingLoops(array $rules, array $candidates): array
    {
        $matcher = new Matcher(Compiler::compile($rules));
        $held = [];
        foreach ($candidates as $i) {
            if (self::chainLoop($matcher, $rules[$i]) !== null) {
                $held[$i] = $rules[$i];
            }
        }
        $loops = [];
        $kept  = array_diff_key($rules, $held);
        foreach ($held as $i => $rule) {
            $try = $kept + [$i => $rule];
            ksort($try);   // the order decides which pattern matches first
            $loop = self::loopIn(array_values($try), $rule);
            if ($loop !== null) {
                $loops[$i] = $loop;
            } else {
                $kept = $try;
            }
        }
        return $loops;
    }

    /**
     * Following the rules from $rule's source returns to an already visited
     * path within MAX_HOPS? Returns the chain, else null.
     */
    public static function loopIn(array $rules, array $rule): ?string
    {
        return self::chainLoop(new Matcher(Compiler::compile($rules)), $rule);
    }

    private static function chainLoop(Matcher $matcher, array $rule): ?string
    {
        $path    = Rules::sampleSource($rule);
        $lang    = (string) ($rule['lang'] ?? '');
        $visited = [$path => true];
        $chain   = [$path];
        for ($hop = 0; $hop < Rules::MAX_HOPS; $hop++) {
            $hit = $matcher->test((string) $path, '', $lang);
            if ($hit === null || $hit['location'] === null || !str_starts_with($hit['location'], '/')) {
                return null;
            }
            $path    = Rules::normalizePath($hit['location']);
            $chain[] = $path;
            if (isset($visited[$path])) {
                return implode(' → ', $chain);
            }
            $visited[$path] = true;
        }
        return implode(' → ', $chain) . ' …';
    }

    /** @param callable(list<array>): list<array> $change */
    private function mutate(callable $change): void
    {
        AtomicFile::locked($this->compiled . '.lock', function () use ($change): void {
            $current = $this->load();
            if ($current['broken'] !== null) {
                // Never overwrite a hand-edited file we could not read.
                throw new \RuntimeException('_redirects.yaml is not valid YAML — fix it first: ' . $current['broken']);
            }
            if ($current['invalid'] !== []) {
                // Keep hand-written rules the admin cannot parse, untouched, at the end.
                $this->logger?->warning('Redirect rules: ' . count($current['invalid']) . ' invalid rule(s) kept as written.');
            }
            $rules = $change($current['rules']);
            $yaml  = array_merge(array_map([Rules::class, 'toYaml'], $rules), array_column($current['invalid'], 'raw'));
            AtomicFile::write($this->file, self::HEADER . ($yaml === [] ? "[]\n" : Yaml::dump($yaml, 2, 2, Yaml::DUMP_COMPACT_NESTED_MAPPING)));
            $this->compile();
        });
    }

    /** @return list<mixed> */
    private function readRaw(?string &$broken = null): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        try {
            $data = Yaml::parse((string) file_get_contents($this->file));
        } catch (ParseException $e) {
            $broken = $e->getMessage();
            $this->logger?->error('Redirect rules: ' . $this->file . ' is not valid YAML: ' . $broken);
            return [];
        }
        return is_array($data) ? array_values($data) : [];
    }
}

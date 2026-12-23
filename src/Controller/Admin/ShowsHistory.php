<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Station0\Service\ContentHistory;
use Station0\Service\MediaService;
use Station0\Support\ContentVersion;
use Station0\Support\TextState;

/**
 * What the page and the collection-item controller share of the history
 * screen (`@admin/history.twig`): the list of versions, the chosen one
 * against the live text, and the checks before a restore. Uses the
 * controller's `$twig` and Responds::csrfFields().
 */
trait ShowsHistory
{
    /** Outcomes of a restore shown on the history screen (`?history=`). */
    private const HISTORY_NOTICES = ['conflict', 'gone', 'same', 'incomplete'];

    /**
     * Render the screen. $describe turns a stored version into what a
     * restore would do: `diff` (ContentDiff rows live → version), `missing`
     * (required fields left empty), `files` (referenced files that are gone).
     *
     * @param \Closure(array<string, mixed>): array{diff: list<array<string, mixed>>, missing: list<array<string, mixed>>, files: list<string>} $describe
     * @param array<string, mixed> $view title, breadcrumb, urls, language data
     */
    private function historyScreen(
        Request $request,
        Response $response,
        ContentHistory $history,
        string $contentFile,
        ?string $lang,
        ?string $liveFile,
        \Closure $describe,
        array $view,
    ): Response {
        $query    = $request->getQueryParams();
        $versions = $history->versions($contentFile, $lang ?? '');
        $wanted   = is_string($query['v'] ?? null) ? $query['v'] : ($versions[0]['id'] ?? '');
        $version  = $wanted !== '' ? $history->version($contentFile, $lang ?? '', $wanted) : null;
        $notice   = $query['history'] ?? null;

        return $this->twig->render($response, '@admin/history.twig', [
            'versions'      => $versions,
            'live'          => $liveFile !== null ? $history->live($contentFile, $lang ?? '', $liveFile) : null,
            'version'       => $version,
            'described'     => $version !== null ? $describe($version) : null,
            'keep'          => $history->keep(),
            'baseVersion'   => ContentVersion::of($liveFile),
            'historyNotice' => in_array($notice, self::HISTORY_NOTICES, true) ? $notice : ($version === null && $versions !== [] ? 'gone' : null),
            'csrf'          => $this->csrfFields($request),
        ] + $view)->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * Files a version refers to by name that are not in the entry's folder
     * any more (files have no history): image / file values and Markdown
     * links in the fields and the body. The screen shows only those the live
     * version does not name too (a file name in a code sample …).
     *
     * @param array<string, mixed> $fields
     * @return list<string>
     */
    private static function goneFiles(string $dir, array $fields, string $body): array
    {
        $known = MediaService::ALLOWED_EXT + MediaService::DOCUMENT_EXT;
        $names = [];
        $add   = static function (string $name) use (&$names, $known): void {
            if (isset($known[strtolower(pathinfo($name, PATHINFO_EXTENSION))])) {
                $names[$name] = true;
            }
        };
        array_walk_recursive($fields, static function (mixed $value) use ($add, &$body): void {
            if (!is_string($value)) {
                return;
            }
            if (preg_match('~^[^/\\\\:\s][^/\\\\:\n]*$~', $value)) {
                $add($value);
            }
            $body .= "\n" . $value;
        });
        preg_match_all('~\]\(\s*<?([^)\s>/:#?]+)~', $body, $links);
        // `src: photo.jpg` of a block, as stored.
        preg_match_all('~^[\s-]*[A-Za-z_][\w-]*:\s+["\']?([^/\\\\:"\'\n]+?)["\']?\s*$~m', $body, $values);
        foreach ([...array_map('rawurldecode', $links[1]), ...$values[1]] as $name) {
            $add($name);
        }
        return array_values(array_filter(
            array_map('strval', array_keys($names)),
            static fn (string $name): bool => !is_file($dir . '/' . $name),
        ));
    }

    /** Would restoring change nothing? Same rule as "this save changed nothing". */
    private static function sameState(array $extraA, ?string $titleA, string $bodyA, array $extraB, ?string $titleB, string $bodyB): bool
    {
        return TextState::same(['title' => $titleA] + $extraA, $bodyA, ['title' => $titleB] + $extraB, $bodyB);
    }
}

<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Http\Message\UploadedFileInterface;
use Station0\Support\Revision;
use Station0\Support\ByteSize;
use Station0\Support\Slug;
use Station0\Support\SvgSanitizer;

/**
 * Stores page-local assets next to the page's content file.
 *
 *   site/content/pages/about/page.txt
 *   site/content/pages/about/team-photo.jpg   ← asset
 *
 * Public URL: /media/{page-url-path}/{filename}.
 * Root-page assets are addressed by `/media/~/{filename}`.
 */
final class MediaService
{
    public const MAX_BYTES          = 8 * 1024 * 1024;
    public const MAX_BYTES_DOCUMENT = 32 * 1024 * 1024;

    /** Image extensions → canonical MIME (used for serving). */
    public const ALLOWED_EXT = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'svg'  => 'image/svg+xml',
    ];

    /** Image MIMEs accepted on upload → extension. */
    private const ALLOWED_MIME = [
        'image/jpeg'    => 'jpg',
        'image/png'     => 'png',
        'image/gif'     => 'gif',
        'image/webp'    => 'webp',
        'image/svg+xml' => 'svg',
    ];

    /** Document/file extensions → canonical MIME (used for serving). */
    public const DOCUMENT_EXT = [
        'pdf'  => 'application/pdf',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt'  => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt'  => 'application/vnd.oasis.opendocument.text',
        'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp'  => 'application/vnd.oasis.opendocument.presentation',
        'csv'  => 'text/csv',
        'txt'  => 'text/plain',
        'rtf'  => 'application/rtf',
        'zip'  => 'application/zip',
        'gz'   => 'application/gzip',
        'tar'  => 'application/x-tar',
        '7z'   => 'application/x-7z-compressed',
        'rar'  => 'application/vnd.rar',
        'mp3'  => 'audio/mpeg',
        'wav'  => 'audio/wav',
        'ogg'  => 'audio/ogg',
        'm4a'  => 'audio/mp4',
        'mp4'  => 'video/mp4',
        'm4v'  => 'video/mp4',
        'mov'  => 'video/quicktime',
        'webm' => 'video/webm',
        'json' => 'application/json',
        'xml'  => 'application/xml',
        'md'   => 'text/markdown',
    ];

    public const ROOT_TOKEN       = '~';
    public const COLLECTIONS_TOKEN = '_collections';

    /**
     * A collection item's content source — `item.txt`, its translations
     * (`item.en.txt`) and pending revisions (`item.pending.txt`,
     * `item.pending.en.txt`, Support\Revision), any case; never a servable
     * asset, never an upload name.
     */
    private const CONTENT_SOURCE_PATTERN = '/^item(\.[a-z0-9-]+)*\.txt$/i';

    public function __construct(
        private readonly ContentRepository $content,
        private readonly string $pagesDir,
        private readonly ?string $collectionsDir = null,
        /** Site-wide caps (`media.maxImageSize` / `media.maxSize`, UploadRules). */
        private readonly int $maxImage = self::MAX_BYTES,
        private readonly int $maxFile = self::MAX_BYTES_DOCUMENT,
        /**
         * Called with the stored path and the upload's rule after an image is
         * stored (ImageShrink::queue(), 0.51); a failure there never fails the upload.
         * @var (\Closure(string, ?array): void)|null
         */
        private readonly ?\Closure $stored = null,
    ) {}

    // ─── Upload ───

    /**
     * Store an uploaded file inside the directory of the given page.
     * Accepts both images and documents; the size cap and extension handling
     * differ between the two categories. $rule = the target field's
     * (UploadRules: kind, own max, accept), null = site-wide defaults.
     *
     * @param array{kind: string, max: ?int, accept: ?list<string>}|null $rule
     * @return array{filename: string, url: string}
     * @throws \RuntimeException
     */
    public function storeForPage(string $pageUrlPath, UploadedFileInterface $file, ?array $rule = null): array
    {
        [$tmpPath, $clientName, $mime, $ext] = $this->checkUpload($file, $rule, true);
        $targetDir = $this->resolvePageDir($pageUrlPath);
        // Images: extension forced to the detected MIME (no spoofing);
        // documents keep the client extension (the allow-list gates it).
        $name = $this->resolveFilename($targetDir, $clientName, $ext);

        $file->moveTo($targetDir . '/' . $name);
        $this->afterStore($targetDir . '/' . $name, $mime, $rule);

        return [
            'filename' => $name,
            'url'      => $this->urlFor($pageUrlPath, $name),
        ];
    }

    /** Hand a stored image to the `stored` hook (shrinking); never fails the upload. */
    private function afterStore(string $path, string $mime, ?array $rule): void
    {
        if ($this->stored === null || !isset(self::ALLOWED_MIME[$mime])) {
            return;
        }
        try {
            ($this->stored)($path, $rule);
        } catch (\Throwable) {
            // The original is stored; shrinking is an extra.
        }
    }

    /**
     * The checks every upload passes before it is stored: PHP upload error,
     * type (image by sniffed MIME, document by extension), the field's kind
     * and `accept`, size (field `max_size`, else the site-wide image /
     * document cap), `.txt` on pages, SVG sanitizing (rewrites the file).
     *
     * @param array{kind: string, max: ?int, accept: ?list<string>}|null $rule
     * @return array{0: string, 1: string, 2: string, 3: string} tmp path, client name, MIME, stored extension
     * @throws \RuntimeException
     */
    private function checkUpload(UploadedFileInterface $file, ?array $rule, bool $forPage): array
    {
        $err = $file->getError();
        if ($err !== UPLOAD_ERR_OK) {
            throw new \RuntimeException(self::uploadErrorMessage($err));
        }

        $tmpPath = $file->getStream()->getMetadata('uri');
        if (!is_string($tmpPath)) {
            throw new \RuntimeException('Cannot read uploaded file');
        }

        $clientName = (string) $file->getClientFilename();
        $mime       = $this->detectMime($tmpPath, $clientName);
        $isImage    = isset(self::ALLOWED_MIME[$mime]);

        if ($isImage) {
            $ext = self::ALLOWED_MIME[$mime];
        } elseif ($this->isAllowedDocument($clientName)) {
            $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
            // A page's content file is the `*.txt` in its directory, so a
            // `.txt` asset there could be taken for it. Collection items keep
            // `.txt` uploads: their source is always `item.txt`.
            if ($forPage && $ext === 'txt') {
                throw new \RuntimeException('Text files (.txt) cannot be attached to pages — the name is reserved for page content. Use .md or .pdf instead.');
            }
        } else {
            throw new \RuntimeException('Unsupported file type: ' . ($mime ?: 'unknown'));
        }

        if ($rule !== null) {
            if ($rule['kind'] === 'image' && !$isImage) {
                throw new \RuntimeException('Unsupported file type for this field: it takes images (JPEG, PNG, GIF, WebP, SVG)');
            }
            $accept = $rule['accept'] ?? null;
            if ($accept !== null && !in_array(UploadRules::normalizeExt($ext), $accept, true)) {
                throw new \RuntimeException('Unsupported file type for this field: .' . $ext . ' (allowed: .' . implode(', .', $accept) . ')');
            }
        }

        $own      = $rule['max'] ?? null;
        $maxBytes = $own ?? ($isImage ? $this->maxImage : $this->maxFile);
        $size     = $file->getSize();
        if ($size === null || $size > $maxBytes) {
            throw new \RuntimeException('File too large (max ' . ByteSize::format($maxBytes)
                . ($own !== null ? ' for this field' : ($isImage ? ' for images' : ' for documents')) . ')');
        }

        $this->sanitizeSvgUpload($tmpPath, $mime);
        return [$tmpPath, $clientName, $mime, $ext];
    }

    /**
     * The files stored next to a page's content file (the admin's file list):
     * no sub-directories (child pages), dot files or `*.txt` (content files and
     * their translations). Sorted by name.
     *
     * @return list<array{name: string, url: string, size: int, image: bool}>
     */
    public function filesForPage(Page $page): array
    {
        if (!$page->filePath) {
            return [];
        }
        $dir   = dirname($page->filePath);
        $files = [];
        foreach (scandir($dir) ?: [] as $name) {
            $path = $dir . '/' . $name;
            $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($name[0] === '.' || $ext === 'txt' || !is_file($path)) {
                continue;
            }
            if (!isset(self::ALLOWED_EXT[$ext]) && !isset(self::DOCUMENT_EXT[$ext])) {
                continue;
            }
            $files[] = [
                'name'  => $name,
                'url'   => $this->urlFor($page->urlPath, $name),
                'size'  => (int) filesize($path),
                'image' => isset(self::ALLOWED_EXT[$ext]),
            ];
        }
        usort($files, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $files;
    }

    /**
     * Build the public URL for a page-local asset.
     */
    public function urlFor(string $pageUrlPath, string $filename): string
    {
        return $this->buildUrl($pageUrlPath, $filename);
    }

    /**
     * Resolve a stored asset reference to a public URL.
     *
     *  - empty / contains "://" / starts with "/"  → returned unchanged
     *    (external URL or already-absolute /media path or legacy /uploads)
     *  - bare "filename.ext"                       → /media/{pageUrlPath}/filename.ext
     *
     * Use this when rendering an image-field value or rewriting markdown.
     */
    public function resolveRef(string $value, string $pageUrlPath): string
    {
        $value = trim($value);
        if ($value === '' || str_contains($value, '://') || str_starts_with($value, '/') || str_starts_with($value, '#')) {
            return $value;
        }
        return $this->urlFor($pageUrlPath, $value);
    }

    /**
     * Walk schema-described data (a block, or a page's fields) and resolve every
     * `image` / `file` value — including those nested in list items — from a
     * bare page-local filename to its public /media/... URL. With $markdown
     * (PageRenderer::richText()), `markdown` values go through it too, with
     * the field's `format:` and `tools:` (MarkdownFormat).
     *
     * @param array<string, mixed>          $data
     * @param list<array<string, mixed>>    $fields
     * @param (\Closure(mixed, string, string, list<string>|null, bool): mixed)|null $markdown
     * @return array<string, mixed>
     */
    public function resolveFieldRefs(array $data, array $fields, string $pageUrlPath, ?\Closure $markdown = null): array
    {
        foreach ($fields as $field) {
            $name = (string) ($field['name'] ?? '');
            $type = (string) ($field['type'] ?? 'text');
            if ($name === '' || !array_key_exists($name, $data)) {
                continue;
            }

            if (($type === 'image' || $type === 'file') && is_string($data[$name])) {
                $data[$name] = $this->resolveRef($data[$name], $pageUrlPath);
                continue;
            }

            if ($type === 'markdown' && $markdown !== null) {
                $data[$name] = $markdown($data[$name], $pageUrlPath,
                    \Station0\Support\MarkdownFormat::of($field), \Station0\Support\MarkdownFormat::tools($field),
                    \Station0\Support\Typography::allows($field));
                continue;
            }

            if ($type === 'list' && is_array($data[$name])) {
                $itemFields = $field['item_fields'] ?? [];
                if (!is_array($itemFields)) {
                    continue;
                }
                foreach ($data[$name] as $i => $item) {
                    if (is_array($item)) {
                        $data[$name][$i] = $this->resolveFieldRefs($item, $itemFields, $pageUrlPath, $markdown);
                    }
                }
            }
        }
        return $data;
    }

    // ─── Collection uploads ───

    /**
     * Store an uploaded file inside a collection item's directory.
     *
     * @return array{filename: string, url: string}
     * @throws \RuntimeException
     */
    public function storeForCollection(string $collectionName, string $itemSlug, UploadedFileInterface $file, ?array $rule = null): array
    {
        if ($this->collectionsDir === null) {
            throw new \RuntimeException('CollectionsDir not configured in MediaService.');
        }

        // Sanitize both segments — they arrive straight from request input and
        // must never be allowed to escape the collections tree (path traversal).
        $collectionName = $this->safeSegment($collectionName);
        $itemSlug       = $this->safeSegment($itemSlug);

        [, $clientName, $mime, $ext] = $this->checkUpload($file, $rule, false);

        $targetDir = rtrim($this->collectionsDir, '/') . '/' . $collectionName . '/' . $itemSlug;
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0775, true);
        }
        // Never take the name of the item's source or a translation of it.
        if (!isset(self::ALLOWED_MIME[$mime]) && preg_match(self::CONTENT_SOURCE_PATTERN, Slug::filename($clientName))) {
            $clientName = 'file-' . $clientName;
        }
        $name = $this->resolveFilename($targetDir, $clientName, $ext);

        // Defense in depth: ensure the (sanitized) target really sits inside the
        // collections tree before writing.
        $realTarget = realpath($targetDir);
        $baseColl   = realpath($this->collectionsDir);
        if ($realTarget === false || $baseColl === false
            || !str_starts_with($realTarget . DIRECTORY_SEPARATOR, $baseColl . DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('Resolved upload path escapes the collections directory.');
        }

        $file->moveTo($targetDir . '/' . $name);
        $this->afterStore($targetDir . '/' . $name, $mime, $rule);

        return [
            'filename' => $name,
            'url'      => $this->urlForCollection($collectionName, $itemSlug, $name),
        ];
    }

    /**
     * Build the public URL for a collection item's asset.
     * Pattern: /media/_collections/{collection}/{slug}/{filename}
     */
    public function urlForCollection(string $collection, string $slug, string $filename): string
    {
        return '/media/' . self::COLLECTIONS_TOKEN . '/' . $collection . '/' . $slug . '/' . $filename;
    }

    /**
     * Resolve a stored asset reference for a collection item to a public URL.
     * Virtual path format: _collections/{collection}/{slug}
     *
     * No caller in the core; kept for plugins — resolveRef() for items, whose
     * image fields hold bare filenames.
     */
    public function resolveCollectionRef(string $value, string $collection, string $slug): string
    {
        $value = trim($value);
        if ($value === '' || str_contains($value, '://') || str_starts_with($value, '/') || str_starts_with($value, '#')) {
            return $value;
        }
        return $this->urlForCollection($collection, $slug, $value);
    }

    // ─── Serving ───

    /**
     * Resolve a `/media/...` path to a physical file. Returns null if not found
     * or the path escapes the content tree.
     *
     * Handles two namespaces:
     *   /media/_collections/{collection}/{slug}/{file}  → collection item assets
     *   /media/~/{file}                                  → root page assets
     *   /media/{url-path}/{file}                         → page assets
     *
     * @return array{path: string, mime: string, download: bool}|null
     */
    public function resolveAsset(string $relPath): ?array
    {
        $relPath = ltrim($relPath, '/');
        if ($relPath === '' || str_contains($relPath, '..')) {
            return null;
        }

        $parts = explode('/', $relPath);
        $file  = array_pop($parts);
        if ($file === null || $file === '') {
            return null;
        }

        $ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $mime = self::ALLOWED_EXT[$ext] ?? self::DOCUMENT_EXT[$ext] ?? null;
        if ($mime === null) {
            return null;
        }

        // Collection item asset: _collections/{collection}/{slug}/{file}
        if (count($parts) >= 3 && $parts[0] === self::COLLECTIONS_TOKEN) {
            if ($this->collectionsDir === null) {
                return null;
            }
            // Never serve an item's content source file — same reasoning as the
            // page-branch guard below. Collection item files are always named
            // `item.txt` (see CollectionRepository), so this blocks disclosure of
            // raw front matter and the body of unpublished items — and of its
            // translations (`item.en.txt`, see Languages). Case-insensitive
            // file systems would serve `ITEM.TXT` too.
            if (preg_match(self::CONTENT_SOURCE_PATTERN, $file)) {
                return null;
            }
            $collection = $parts[1];
            $slug       = $parts[2];
            $dir        = rtrim($this->collectionsDir, '/') . '/' . $collection . '/' . $slug;
            $full       = $dir . '/' . $file;
            if (!is_file($full)) {
                return null;
            }
            $real = realpath($full);
            $base = realpath($this->collectionsDir);
            if ($real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
                return null;
            }
            return [
                'path'     => $real,
                'mime'     => $mime,
                'download' => self::isDownload($ext),
            ];
        }

        // Root page: /media/~/{filename}
        if (count($parts) === 1 && $parts[0] === self::ROOT_TOKEN) {
            $page = $this->content->find('/');
            $dir  = rtrim($this->pagesDir, '/');
        } else {
            $urlPath = '/' . implode('/', $parts);
            $page    = $this->content->find($urlPath);
            if ($page === null || !$page->filePath) {
                return null;
            }
            $dir = dirname($page->filePath);
        }

        $full = $dir . '/' . $file;
        if (!is_file($full)) {
            return null;
        }

        // Never serve a page's own content source file (`<template>.txt`). It is
        // not an asset — exposing it would leak raw front matter (incl. the
        // Author username) and the body of unpublished/scheduled pages, which
        // 404 on the public site but whose directory is reachable here.
        // Compared without case: on a case-insensitive file system (macOS,
        // Windows) `PAGE.TXT` opens `page.txt`, and realpath() keeps the case asked for.
        if ($page !== null && $page->filePath !== ''
            && (realpath($full) === realpath($page->filePath)
                || strcasecmp($file, basename($page->filePath)) === 0)) {
            return null;
        }
        // …nor one of its translations (`page.en.txt`, see Languages) or a
        // pending revision (`page.pending.txt`, `page.pending.en.txt`, see
        // Support\Revision) — same leak.
        if ($page !== null && $page->filePath !== ''
            && preg_match('/^' . preg_quote(basename($page->filePath, '.txt'), '/') . '(\.[a-z0-9-]+)+\.txt$/i', $file)) {
            return null;
        }
        if (Revision::isRevisionFile($file)) {
            return null;
        }

        // Ensure the resolved file actually lives inside the content tree.
        $real = realpath($full);
        $base = realpath($this->pagesDir);
        if ($real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return [
            'path'     => $real,
            'mime'     => $mime,
            'download' => self::isDownload($ext),
        ];
    }

    /**
     * Size and pixel dimensions of a stored image, for the admin image field
     * (`image_info()` in Twig, the upload JSON). `$url` = a `/media/…` URL
     * (query ignored); anything else, a missing file or a document ⇒ null.
     * SVG: size only (width / height null — no reliable intrinsic size).
     *
     * @return array{size: int, sizeLabel: string, width: ?int, height: ?int}|null
     */
    public function imageInfo(?string $url): ?array
    {
        $path = (string) parse_url((string) $url, PHP_URL_PATH);
        if (!str_starts_with($path, '/media/')) {
            return null;
        }
        $asset = $this->resolveAsset(rawurldecode(substr($path, strlen('/media/'))));
        if ($asset === null || !str_starts_with($asset['mime'], 'image/')) {
            return null;
        }
        $dims = $asset['mime'] === 'image/svg+xml' ? false : @getimagesize($asset['path']);
        $size = (int) filesize($asset['path']);
        return [
            'size'      => $size,
            'sizeLabel' => \Station0\Support\ByteSize::format($size),
            'width'     => $dims ? (int) $dims[0] : null,
            'height'    => $dims ? (int) $dims[1] : null,
        ];
    }

    // ─── Helpers ───

    /**
     * Documents are downloaded (Content-Disposition: attachment); images,
     * audio and video play inline (`<video src>`, opening the link).
     */
    private static function isDownload(string $ext): bool
    {
        if (isset(self::ALLOWED_EXT[$ext])) {
            return false;
        }
        $mime = self::DOCUMENT_EXT[$ext] ?? '';
        return !str_starts_with($mime, 'audio/') && !str_starts_with($mime, 'video/');
    }

    /**
     * Sanitize a single path segment (collection name or item slug) so it can
     * never contain a directory separator or "..". Throws on empty result.
     */
    private function safeSegment(string $value): string
    {
        $clean = Slug::sanitize($value);
        if ($clean === '') {
            throw new \RuntimeException('Invalid collection name or item slug.');
        }
        return $clean;
    }

    private function resolvePageDir(string $pageUrlPath): string
    {
        $pageUrlPath = trim($pageUrlPath);
        if ($pageUrlPath === '' || $pageUrlPath === '/' || $pageUrlPath === self::ROOT_TOKEN) {
            return rtrim($this->pagesDir, '/');
        }
        $page = $this->content->find($pageUrlPath);
        if ($page === null || !$page->filePath) {
            throw new \RuntimeException('Page not found: ' . $pageUrlPath);
        }
        return dirname($page->filePath);
    }

    private function buildUrl(string $pageUrlPath, string $filename): string
    {
        $pageUrlPath = trim($pageUrlPath);
        if ($pageUrlPath === '' || $pageUrlPath === '/' || $pageUrlPath === self::ROOT_TOKEN) {
            return '/media/' . self::ROOT_TOKEN . '/' . $filename;
        }
        return '/media' . '/' . trim($pageUrlPath, '/') . '/' . $filename;
    }

    /**
     * Slugify the client filename and resolve collisions inside $dir
     * by appending -2, -3, … to the basename.
     */
    private function resolveFilename(string $dir, string $clientName, string $defaultExt): string
    {
        $name = Slug::filename($clientName);
        if ($name === '' || pathinfo($name, PATHINFO_EXTENSION) === '') {
            $name = ($name === '' ? 'file' : $name) . '.' . $defaultExt;
        }

        // Force the extension to match the detected mime — avoids spoofed extensions.
        $base = pathinfo($name, PATHINFO_FILENAME);
        $name = $base . '.' . $defaultExt;

        $candidate = $name;
        $i = 2;
        while (file_exists($dir . '/' . $candidate)) {
            $candidate = $base . '-' . $i . '.' . $defaultExt;
            $i++;
        }
        return $candidate;
    }

    /**
     * Return true if the file is an allowed document type.
     *
     * The client extension is kept on disk, so it alone decides: an allowed
     * sniffed MIME is not enough (a `%PDF-` or plain-text file named
     * `shell.php` would otherwise be stored as `.php`). The MIME is not
     * required to match either — mime_content_type() reports Office Open XML
     * as application/zip and varies across libmagic versions (audio/x-wav…).
     */
    private function isAllowedDocument(string $clientName): bool
    {
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        return isset(self::DOCUMENT_EXT[$ext]);
    }

    private static function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE   => 'File exceeds server upload_max_filesize',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds form MAX_FILE_SIZE',
            UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded',
            UPLOAD_ERR_NO_FILE    => 'Upload field was empty (UPLOAD_ERR_NO_FILE) — check post_max_size in php.ini',
            UPLOAD_ERR_NO_TMP_DIR => 'Server has no temp directory configured',
            UPLOAD_ERR_CANT_WRITE => 'Server cannot write the uploaded file',
            UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the upload',
            default               => 'Upload failed (error ' . $code . ')',
        };
    }

    /**
     * Rewrite an uploaded SVG in place with its script, event handlers and
     * external references removed (`SvgSanitizer`). Not an SVG ⇒ no-op.
     *
     * @throws \RuntimeException when the SVG is unusable (does not parse, entities)
     */
    private function sanitizeSvgUpload(string $tmpPath, string $mime): void
    {
        if ($mime !== 'image/svg+xml') {
            return;
        }
        $clean = SvgSanitizer::sanitize((string) file_get_contents($tmpPath));
        if ($clean['removed'] !== []) {
            file_put_contents($tmpPath, $clean['svg']);
        }
    }

    private function detectMime(string $path, string $clientName): string
    {
        $mime = mime_content_type($path) ?: '';

        // SVG is misdetected as text/plain or text/html — sniff content.
        if ($mime === 'text/html' || $mime === 'text/plain' || $mime === '') {
            $head = file_get_contents($path, false, null, 0, 512) ?: '';
            if (stripos($head, '<svg') !== false && stripos($head, 'xmlns') !== false) {
                return 'image/svg+xml';
            }
        }

        // Extension fallback for SVG identified by extension even if MIME was not detected.
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED_MIME[$mime]) && $ext === 'svg') {
            return 'image/svg+xml';
        }

        // For document types mime_content_type() often returns application/octet-stream
        // or application/zip (for Office Open XML). Trust the client extension when the
        // MIME is generic and the extension is in our allow-list.
        if (
            ($mime === 'application/octet-stream' || $mime === 'application/zip' || $mime === '')
            && isset(self::DOCUMENT_EXT[$ext])
        ) {
            return self::DOCUMENT_EXT[$ext];
        }

        return $mime;
    }
}

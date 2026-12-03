<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Optimistic locking of admin edit forms.
 *
 * The edit form carries `base_version` = the version of the content file it
 * was rendered from (a short hash of its bytes; `none` = no file yet, e.g. a
 * translation not written yet). The update compares it with the file on
 * disk: a different version means someone — another editor, a site task, a
 * deploy — changed it since, and the save is refused (409) unless the editor
 * re-posts with `force_overwrite=1`. A form without `base_version` (old
 * forms, scripts) is not checked.
 */
final class ContentVersion
{
    public const NONE = 'none';

    public static function of(?string $file): string
    {
        if ($file === null || $file === '' || !is_file($file)) {
            return self::NONE;
        }
        $hash = @sha1_file($file);
        return $hash === false ? self::NONE : substr($hash, 0, 16);
    }

    /** Did $file change since the form posting $data was rendered? */
    public static function conflicts(array $data, ?string $file): bool
    {
        $base = trim((string) ($data['base_version'] ?? ''));
        if ($base === '' || !empty($data['force_overwrite'])) {
            return false;
        }
        return !hash_equals(self::of($file), $base);
    }
}

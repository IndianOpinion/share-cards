<?php

declare(strict_types=1);

namespace IndianOpinion\ShareCards;

/**
 * Notices when an attachment's file is replaced in place: same attachment,
 * same path, different bytes.
 *
 * The fingerprint holds the attached file path, which catches an edit in
 * the image editor (it writes a new file name) but not a tool that swaps
 * the bytes and keeps the name. This class keeps, per attachment, the
 * modification time and size last seen for its file and a revision number.
 * The revision starts at 0 and goes up by one each time the file at the
 * same path is seen with a different time or size.
 *
 * Only a revision above 0 goes into the fingerprint, so cards made before
 * this existed keep their URLs. It costs one `stat` per call and writes
 * post meta only the first time an attachment is seen and after a change.
 * The file's contents are never read.
 */
final class FileRevisions
{
    public const META_KEY = '_share_cards_file_revision';

    /**
     * The current revision of an attachment's file. 0 when the file has not
     * changed in place since it was first seen, or cannot be checked.
     */
    public static function of(int $attachmentId, string $path): int
    {
        if ($attachmentId <= 0 || $path === '' || str_contains($path, '://')) {
            return 0;
        }
        $stored = get_post_meta($attachmentId, self::META_KEY, true);
        $stored = is_array($stored) ? $stored : [];
        $revision = isset($stored['revision']) && is_int($stored['revision']) && $stored['revision'] > 0 ? $stored['revision'] : 0;

        clearstatcache(true, $path);
        if (!is_file($path)) {
            return $revision;
        }
        $mtime = filemtime($path);
        $size = filesize($path);
        if ($mtime === false || $size === false) {
            return $revision;
        }
        $stat = $mtime . ':' . $size;

        $knownPath = isset($stored['path']) && is_string($stored['path']) ? $stored['path'] : null;
        $knownStat = isset($stored['stat']) && is_string($stored['stat']) ? $stored['stat'] : null;
        if ($knownPath === $path && $knownStat === $stat) {
            return $revision;
        }
        if ($knownPath === $path) {
            // Same file name, different bytes: the card must get a new URL.
            $revision++;
        }
        // First sight, or a new path (already in the fingerprint): record the
        // baseline without changing the revision.
        update_post_meta($attachmentId, self::META_KEY, ['path' => $path, 'stat' => $stat, 'revision' => $revision]);
        return $revision;
    }
}

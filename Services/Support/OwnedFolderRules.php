<?php

namespace Modules\ModuleManager\Services\Support;

/**
 * Decides whether a folder under Modules/ is one that an Install or Update of
 * a saved repository can have created, and so may be deleted as a leftover.
 *
 * Only whole names are compared, never a prefix. A folder belongs to a saved
 * repository when it is:
 *   - the exact folder recorded as installed for it;
 *   - "<repo>-<full 40-character lowercase commit SHA>", which is what an
 *     Update of a branch (or a pinned tag) downloads;
 *   - "<repo>-<ref>" for the saved ref, the latest known ref or the recorded
 *     installed marker, named the way GitHub names an archive folder: slashes
 *     become dashes and the "v" of a tag like "v1.0.1" is dropped.
 * Anything else, including "<repo>-<other words>", may belong to another
 * repository and is never ours.
 */
class OwnedFolderRules
{
    private const FULL_SHA_PATTERN = '/^[0-9a-f]{40}$/';

    public static function isOurs(SavedRepo $repo, string $folder): bool
    {
        if ($repo->installedFolder !== null && $folder === $repo->installedFolder) {
            return true;
        }

        $prefix = $repo->repo . '-';
        if (strncasecmp($folder, $prefix, strlen($prefix)) !== 0) {
            return false;
        }

        $suffix = (string) substr($folder, strlen($prefix));
        if ($suffix === '') {
            return false;
        }

        if (preg_match(self::FULL_SHA_PATTERN, $suffix) === 1) {
            return true;
        }

        foreach ([$repo->ref, $repo->latestKnownRef, $repo->installedCommitSha] as $ref) {
            if ($ref !== null && in_array($suffix, self::archiveSuffixes($ref), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names GitHub may give the archive folder for a ref: as is, and
     * without a leading "v" when it is followed by a digit (tags).
     *
     * @return string[]
     */
    private static function archiveSuffixes(string $ref): array
    {
        $name = str_replace('/', '-', trim($ref, '/'));
        if ($name === '') {
            return [];
        }

        $names = [$name];
        if (preg_match('/^v\d/', $name) === 1) {
            $names[] = substr($name, 1);
        }

        return $names;
    }
}

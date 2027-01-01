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
 *   - "<owner>-<repo>-<hex commit SHA>", 7 or 40 characters, which is the
 *     folder of a zipball from the API endpoint (used with a GitHub token);
 *   - "<repo>-<ref>" for the saved ref, the latest known ref or the recorded
 *     installed marker, named the way GitHub names an archive folder: slashes
 *     become dashes and the "v" of a tag like "v1.0.1" is dropped.
 * Anything else, including "<repo>-<other words>", may belong to another
 * repository and is never ours.
 */
class OwnedFolderRules
{
    private const FULL_SHA_PATTERN = '/^[0-9a-f]{40}\z/';
    private const ZIPBALL_SHA_PATTERN = '/^(?:[0-9a-f]{7}|[0-9a-f]{40})\z/';

    public function isOurs(SavedRepo $repo, string $folder): bool
    {
        if ($repo->installedFolder !== null && $folder === $repo->installedFolder) {
            return true;
        }

        if ($this->isZipballFolder($repo, $folder)) {
            return true;
        }

        $suffix = $this->suffixAfterRepoName($repo, $folder);
        if ($suffix === null) {
            return false;
        }

        return preg_match(self::FULL_SHA_PATTERN, $suffix) === 1 || $this->matchesAKnownRef($repo, $suffix);
    }

    private function isZipballFolder(SavedRepo $repo, string $folder): bool
    {
        $prefix = $repo->owner . '-' . $repo->repo . '-';
        if (strncasecmp($folder, $prefix, strlen($prefix)) !== 0) {
            return false;
        }

        return preg_match(self::ZIPBALL_SHA_PATTERN, (string) substr($folder, strlen($prefix))) === 1;
    }

    /**
     * What follows "<repo>-" in the folder name, or null when the folder does
     * not start with it or nothing follows.
     */
    private function suffixAfterRepoName(SavedRepo $repo, string $folder): ?string
    {
        $prefix = $repo->repo . '-';
        if (strncasecmp($folder, $prefix, strlen($prefix)) !== 0) {
            return null;
        }

        $suffix = (string) substr($folder, strlen($prefix));

        return $suffix === '' ? null : $suffix;
    }

    private function matchesAKnownRef(SavedRepo $repo, string $suffix): bool
    {
        foreach ([$repo->ref, $repo->latestKnownRef, $repo->installedCommitSha] as $ref) {
            if ($ref !== null && in_array($suffix, $this->archiveSuffixes($ref), true)) {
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
    private function archiveSuffixes(string $ref): array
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

<?php

namespace Modules\ModuleManager\Services\Support;

/**
 * The saved repository an Install or Update runs for, plus the other saved
 * repositories, so ownership of an installed module can be checked before
 * anything on disk changes.
 */
class InstallContext
{
    public SavedRepo $repo;

    /** @var SavedRepo[] */
    private array $others = [];

    /**
     * @param SavedRepo[] $allRepos every saved repo, including $repo itself
     */
    public function __construct(SavedRepo $repo, array $allRepos)
    {
        $this->repo = $repo;

        foreach ($allRepos as $other) {
            if ($other->id !== $repo->id) {
                $this->others[] = $other;
            }
        }
    }

    /**
     * Another saved repository, for a different GitHub repo (compared
     * case-insensitively), that recorded installing this alias. Two saved
     * entries for the same owner/repo are not a conflict.
     */
    public function conflictingRepo(string $alias): ?SavedRepo
    {
        foreach ($this->others as $other) {
            if ($other->installedAlias === $alias && !$this->sameGithubRepo($other)) {
                return $other;
            }
        }

        return null;
    }

    private function sameGithubRepo(SavedRepo $other): bool
    {
        return strcasecmp($other->owner, $this->repo->owner) === 0
            && strcasecmp($other->repo, $this->repo->repo) === 0;
    }
}

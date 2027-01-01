<?php

namespace Modules\ModuleManager\Services;

use Modules\ModuleManager\Services\Support\SavedRepo;

/**
 * Finds saved repositories whose module alias is held by more than one folder
 * under Modules/ (two copies left behind by v1.3.x), so the settings page can
 * show every folder and offer Update.
 *
 * It only reports. Whether Update may repair the state depends on the folder
 * the new ZIP installs into, which is not known before it is downloaded, so
 * InstallPlanner decides then and refuses what it must not touch.
 */
class DuplicateFolderFinder
{
    private ModuleLocator $locator;

    public function __construct(ModuleLocator $locator)
    {
        $this->locator = $locator;
    }

    /**
     * @param SavedRepo[] $repos
     * @return array<string, string[]> every folder holding the alias, keyed by saved repo id
     */
    public function find(array $repos): array
    {
        $found = [];

        foreach ($repos as $repo) {
            if ($repo->installedAlias === null) {
                continue;
            }

            $folders = $this->locator->foldersForAlias($repo->installedAlias);
            if (count($folders) >= 2) {
                $found[$repo->id] = $folders;
            }
        }

        return $found;
    }
}

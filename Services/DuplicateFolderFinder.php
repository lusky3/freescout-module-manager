<?php

namespace Modules\ModuleManager\Services;

use Modules\ModuleManager\Services\Support\OwnedFolderRules;
use Modules\ModuleManager\Services\Support\SavedRepo;

/**
 * Finds saved repositories whose module alias is held by more than one folder
 * under Modules/ (two copies left behind by v1.3.x), so the settings page can
 * offer the Update that repairs it. The folder FreeScout expects for a module
 * (the name from its own provider) is the copy that stays and is never listed.
 * Every other folder is classified, so a foreign one is never mistaken for the
 * copy that stays. Folders an Update may remove ("ours") are
 * told apart from folders it must refuse to touch ("foreign").
 */
class DuplicateFolderFinder
{
    private ModuleLocator $locator;

    private OwnedFolderRules $rules;

    public function __construct(ModuleLocator $locator)
    {
        $this->locator = $locator;
        $this->rules = new OwnedFolderRules();
    }

    /**
     * @param SavedRepo[] $repos
     * @return array<string, array{ours: string[], foreign: string[]}> keyed by saved repo id
     */
    public function find(array $repos): array
    {
        $found = [];

        foreach ($repos as $repo) {
            $entry = $this->forRepo($repo);
            if ($entry !== null) {
                $found[$repo->id] = $entry;
            }
        }

        return $found;
    }

    /**
     * @return array{ours: string[], foreign: string[]}|null
     */
    private function forRepo(SavedRepo $repo): ?array
    {
        if ($repo->installedAlias === null) {
            return null;
        }

        $folders = $this->locator->foldersForAlias($repo->installedAlias);
        if (count($folders) < 2) {
            return null;
        }

        $entry = ['ours' => [], 'foreign' => []];
        foreach ($folders as $folder) {
            if ($this->locator->expectedFolder($this->locator->readManifest($folder)) === $folder) {
                continue;
            }
            $key = $this->rules->isOurs($repo, $folder) ? 'ours' : 'foreign';
            $entry[$key][] = $folder;
        }

        return $entry;
    }
}

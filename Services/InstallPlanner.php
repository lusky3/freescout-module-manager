<?php

namespace Modules\ModuleManager\Services;

use Modules\ModuleManager\Services\Support\InstallContext;
use Modules\ModuleManager\Services\Support\OwnedFolderRules;

/**
 * Decides, before anything on disk changes, where a module goes and what it
 * may replace. Returns ['error' => ?string, 'replace' => bool,
 * 'duplicates' => string[]].
 *
 * Ownership rules: an upload (no context) never replaces anything. A saved
 * repository may only replace a module it recorded installing itself, and
 * may only delete leftover folders of that same alias that its own installs
 * can have created (see OwnedFolderRules); any other folder is refused by
 * name. Two saved repositories for different GitHub repos that recorded the same alias are
 * refused, since neither can prove which one owns the folder.
 */
class InstallPlanner
{
    /** This module's own folder; a ZIP may never install into it. */
    private const OWN_FOLDER = 'ModuleManager';

    private string $modulesDir;

    private ModuleLocator $locator;

    private OwnedFolderRules $rules;

    public function __construct(string $modulesDir, ModuleLocator $locator)
    {
        $this->modulesDir = $modulesDir;
        $this->locator = $locator;
        $this->rules = new OwnedFolderRules();
    }

    public function plan(string $folder, string $alias, ?InstallContext $context): array
    {
        if (strcasecmp($folder, self::OWN_FOLDER) === 0) {
            return $this->refuse("A ZIP cannot be installed into the '" . self::OWN_FOLDER . "' folder.");
        }

        $existing = $this->locator->foldersForAlias($alias);
        $taken = $this->isTaken($folder);

        if ($context === null) {
            return $this->planUpload($folder, $alias, $existing, $taken);
        }

        return $this->planRepoInstall($folder, $alias, $existing, $taken, $context);
    }

    private function planUpload(string $folder, string $alias, array $existing, bool $taken): array
    {
        if ($existing !== []) {
            return $this->refuse("A module with alias '{$alias}' is already installed (folder '{$existing[0]}').");
        }

        return $taken ? $this->refuse("A module folder named '{$folder}' already exists.") : $this->proceed(false);
    }

    private function planRepoInstall(
        string $folder,
        string $alias,
        array $existing,
        bool $taken,
        InstallContext $context
    ): array {
        $error = $this->ownershipError($alias, $existing, $context);
        if ($error !== null) {
            return $this->refuse($error);
        }

        if ($existing === []) {
            return $taken ? $this->refuse($this->notThisModule($folder, $alias)) : $this->proceed(false);
        }

        $foreign = $this->firstForeign($existing, $folder, $context);
        if ($foreign !== null) {
            return $this->refuse(
                "Module '{$alias}' is also installed in the folder '{$foreign}', which this repository "
                . "did not create. Nothing was changed; remove the folder '{$foreign}' by hand and try again."
            );
        }
        $duplicates = array_values(array_diff($existing, [$folder]));

        $replace = in_array($folder, $existing, true);
        if (!$replace && $taken) {
            return $this->refuse($this->notThisModule($folder, $alias));
        }

        return $this->proceed($replace, $duplicates);
    }

    /**
     * Checks that never depend on the folder: alias mismatch, a second saved
     * repo claiming the same alias, and an installed copy this repo never
     * recorded installing.
     */
    private function ownershipError(string $alias, array $existing, InstallContext $context): ?string
    {
        $installedAlias = $context->repo->installedAlias;

        if ($installedAlias !== null && $installedAlias !== $alias) {
            return "This ZIP is module '{$alias}' but this repository installed '{$installedAlias}'; "
                . 'refusing to replace it.';
        }

        $other = $context->conflictingRepo($alias);
        if ($other !== null) {
            return "Module '{$alias}' is also recorded as installed by saved repository "
                . "{$other->owner}/{$other->repo}; refusing to touch it.";
        }

        if ($existing !== [] && $installedAlias === null) {
            return "Module '{$alias}' is already installed (folder '{$existing[0]}') "
                . 'but not through this repository; refusing to overwrite it.';
        }

        return null;
    }

    /**
     * The first other folder holding this alias that this repository cannot
     * have created, or null when every other one is ours to remove.
     */
    private function firstForeign(array $existing, string $folder, InstallContext $context): ?string
    {
        foreach ($existing as $name) {
            if ($name !== $folder && !$this->rules->isOurs($context->repo, $name)) {
                return $name;
            }
        }

        return null;
    }

    private function isTaken(string $folder): bool
    {
        $path = $this->modulesDir . '/' . $folder;

        return file_exists($path) || is_link($path);
    }

    private function notThisModule(string $folder, string $alias): string
    {
        return "A module folder named '{$folder}' already exists and does not belong to module '{$alias}'.";
    }

    private function refuse(string $error): array
    {
        return ['error' => $error, 'replace' => false, 'duplicates' => []];
    }

    private function proceed(bool $replace, array $duplicates = []): array
    {
        return ['error' => null, 'replace' => $replace, 'duplicates' => $duplicates];
    }
}

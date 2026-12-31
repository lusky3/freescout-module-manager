<?php

namespace Modules\ModuleManager\Services;

use Modules\ModuleManager\Services\Support\InstallContext;

/**
 * Decides, before anything on disk changes, where a module goes and what it
 * may replace. Returns ['error' => ?string, 'replace' => bool,
 * 'duplicates' => string[]].
 *
 * Ownership rules: an upload (no context) never replaces anything. A saved
 * repository may only replace a module it recorded installing itself, and
 * may only delete leftover "<repo>-" folders of that same alias. Two saved
 * repositories for different GitHub repos that recorded the same alias are
 * refused, since neither can prove which one owns the folder.
 */
class InstallPlanner
{
    /** This module's own folder; a ZIP may never install into it. */
    private const OWN_FOLDER = 'ModuleManager';

    private string $modulesDir;

    private ModuleLocator $locator;

    public function __construct(string $modulesDir, ModuleLocator $locator)
    {
        $this->modulesDir = $modulesDir;
        $this->locator = $locator;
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

        $duplicates = $this->duplicatesOf($existing, $folder, [
            $context->repo->repo . '-',
            // Zips from the API zipball endpoint (used with a token) are
            // named "{owner}-{repo}-{sha}".
            $context->repo->owner . '-' . $context->repo->repo . '-',
        ]);
        if ($duplicates === null) {
            return $this->refuse(
                "Module '{$alias}' is also installed in a folder this repository did not create; "
                . 'remove it manually and try again.'
            );
        }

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
     * The other folders holding this alias that may be deleted after a
     * successful install: only those named "<repo>-..." or
     * "<owner>-<repo>-...". Returns null if any
     * is not named that way, since it was not created by this repository.
     *
     * @return string[]|null
     */
    private function duplicatesOf(array $existing, string $folder, array $ownPrefixes): ?array
    {
        $duplicates = [];

        foreach ($existing as $name) {
            if ($name === $folder) {
                continue;
            }
            if (!$this->hasAnyPrefix($name, $ownPrefixes)) {
                return null;
            }
            $duplicates[] = $name;
        }

        return $duplicates;
    }

    /**
     * @param string[] $prefixes
     */
    private function hasAnyPrefix(string $name, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (strncasecmp($name, $prefix, strlen($prefix)) === 0) {
                return true;
            }
        }

        return false;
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

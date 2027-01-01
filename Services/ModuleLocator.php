<?php

namespace Modules\ModuleManager\Services;

/**
 * Finds installed modules on disk by their alias.
 *
 * FreeScout renames a module folder to the first provider's namespace
 * segment when the module is activated, so a folder name recorded at
 * install time cannot be trusted. The alias in module.json is the stable
 * identity; this class resolves it to whatever folder currently holds it.
 * Dot-prefixed folders (our staging and backup folders) are ignored, which
 * mirrors core's own `Modules/<star>/module.json` glob.
 */
class ModuleLocator
{
    /** Folder FreeScout core expects must always be a plain PHP identifier. */
    private const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*\z/';

    private string $modulesDir;

    public function __construct(string $modulesDir)
    {
        $this->modulesDir = $modulesDir;
    }

    /**
     * The folder name core will autoload this module from: the segment
     * after "Modules\" in providers[0]. Returns null when providers[0] is
     * missing, not a string, or does not yield a plain PHP identifier, since
     * the value comes from an untrusted ZIP and becomes a filesystem path.
     */
    public function expectedFolder($manifest): ?string
    {
        $provider = $this->firstProvider($manifest);
        if ($provider === null || strpos($provider, 'Modules\\') !== 0) {
            return null;
        }

        $segments = explode('\\', $provider);
        if (count($segments) < 3 || preg_match(self::IDENTIFIER_PATTERN, $segments[1]) !== 1) {
            return null;
        }

        return $segments[1];
    }

    private function firstProvider($manifest): ?string
    {
        if (!is_array($manifest) || !isset($manifest['providers']) || !is_array($manifest['providers'])) {
            return null;
        }

        $provider = reset($manifest['providers']);

        return is_string($provider) ? $provider : null;
    }

    /**
     * Every real (non dot-prefixed) folder under Modules/ whose module.json
     * carries this alias, sorted by name.
     *
     * @return string[]
     */
    public function foldersForAlias(string $alias): array
    {
        $found = [];

        foreach ($this->folderNames() as $folder) {
            if ($this->aliasOf($folder) === $alias) {
                $found[] = $folder;
            }
        }

        sort($found);

        return $found;
    }

    /**
     * The folder currently holding this alias, or null. If several hold it
     * (leftovers of older versions of this module), the one core expects
     * wins, then the first by name.
     */
    public function locate(string $alias): ?string
    {
        $folders = $this->foldersForAlias($alias);
        if ($folders === []) {
            return null;
        }

        foreach ($folders as $folder) {
            if ($this->expectedFolder($this->readManifest($folder)) === $folder) {
                return $folder;
            }
        }

        return $folders[0];
    }

    public function aliasOf(string $folder): ?string
    {
        $manifest = $this->readManifest($folder);

        return is_array($manifest) && isset($manifest['alias']) && is_string($manifest['alias'])
            ? $manifest['alias']
            : null;
    }

    public function readManifest(string $folder): ?array
    {
        if ($folder === '' || $folder[0] === '.' || strpbrk($folder, '/\\') !== false) {
            return null;
        }

        $file = $this->modulesDir . '/' . $folder . '/module.json';
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /**
     * @return string[]
     */
    private function folderNames(): array
    {
        $names = [];
        $entries = @scandir($this->modulesDir);
        if ($entries === false) {
            return $names;
        }

        foreach ($entries as $entry) {
            if ($entry === '' || $entry[0] === '.' || !is_dir($this->modulesDir . '/' . $entry)) {
                continue;
            }
            $names[] = $entry;
        }

        return $names;
    }
}

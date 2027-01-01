<?php

namespace Tests\Fixtures;

use Modules\ModuleManager\Services\Support\InstallContext;
use Modules\ModuleManager\Services\Support\SavedRepo;

/**
 * Shared helpers for tests that install ZIPs into a temporary Modules/ dir.
 * Call createWorkDir() from setUp() and removeWorkDir() from tearDown().
 */
trait ModuleInstallFixtures
{
    private string $workDir;
    private string $modulesDir;

    private function createWorkDir(): void
    {
        $this->workDir = sys_get_temp_dir() . '/zme_install_' . bin2hex(random_bytes(6));
        $this->modulesDir = $this->workDir . '/Modules';
        mkdir($this->modulesDir, 0777, true);
    }

    private function removeWorkDir(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->workDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        $files = [];
        $dirs = [];
        foreach ($items as $item) {
            $item->isDir() ? $dirs[] = $item->getPathname() : $files[] = $item->getPathname();
        }
        array_map('unlink', $files);
        array_map('rmdir', $dirs);
        rmdir($this->workDir);
    }

    private function manifest(string $version = '1.0.0'): array
    {
        return [
            'name' => 'Quiet Auto Closed',
            'alias' => 'quietautoclosed',
            'version' => $version,
            'providers' => ['Modules\\QuietAutoClosed\\Providers\\QuietAutoClosedServiceProvider'],
        ];
    }

    private function zip(string $top, array $manifest): string
    {
        $path = $this->workDir . '/z_' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString($top . '/module.json', json_encode($manifest));
        $zip->addFromString($top . '/Providers/P.php', '<?php // stub');
        $zip->close();

        return $path;
    }

    private function module(string $folder, string $alias, string $version): void
    {
        mkdir($this->modulesDir . '/' . $folder, 0777, true);
        $manifest = json_encode(['name' => $folder, 'alias' => $alias, 'version' => $version]);
        file_put_contents($this->modulesDir . '/' . $folder . '/module.json', $manifest);
    }

    /** A module folder whose first provider sits in the Modules\\<$namespace> namespace. */
    private function moduleWithProvider(string $folder, string $alias, string $namespace): void
    {
        mkdir($this->modulesDir . '/' . $folder, 0777, true);
        $manifest = json_encode([
            'name' => $folder,
            'alias' => $alias,
            'version' => '1.0.0',
            'providers' => ['Modules\\' . $namespace . '\\Providers\\P'],
        ]);
        file_put_contents($this->modulesDir . '/' . $folder . '/module.json', $manifest);
    }

    private function version(string $folder): string
    {
        $manifest = json_decode(file_get_contents($this->modulesDir . '/' . $folder . '/module.json'), true);

        return $manifest['version'];
    }

    /** A saved repo for lusky3/<repo> that recorded installing $installedAlias. */
    private function repo(
        ?string $installedAlias,
        string $id = 'id1',
        string $repo = 'freescout-quiet-autoclosed'
    ): SavedRepo {
        $folder = $installedAlias ? 'Old' : null;

        return new SavedRepo($id, 'lusky3', $repo, 'v1.0.1', 'Quiet', $installedAlias, $folder);
    }

    /** @param SavedRepo[] $others */
    private function context(SavedRepo $repo, array $others = []): InstallContext
    {
        return new InstallContext($repo, array_merge([$repo], $others));
    }

    /** @return string[] real (non dot-prefixed) folders */
    private function listing(): array
    {
        return array_values(array_filter($this->entries(), function ($name) {
            return $name[0] !== '.';
        }));
    }

    /** @return string[] */
    private function dotEntries(): array
    {
        return array_values(array_filter($this->entries(), function ($name) {
            return $name[0] === '.';
        }));
    }

    /** @return string[] */
    private function entries(): array
    {
        return array_values(array_diff(scandir($this->modulesDir), ['.', '..']));
    }
}

<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\Support\SavedRepo;
use Modules\ModuleManager\Services\ZipModuleExtractor;
use PHPUnit\Framework\TestCase;

/**
 * Where a module lands and what it may replace: the folder FreeScout expects,
 * in-place updates, duplicate cleanup and the refusals around them.
 */
class ZipModuleExtractorInstallTest extends TestCase
{
    private string $workDir;
    private string $modulesDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/zme_install_' . bin2hex(random_bytes(6));
        $this->modulesDir = $this->workDir . '/Modules';
        mkdir($this->modulesDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->workDir);
        parent::tearDown();
    }

    public function test_installs_into_the_folder_named_by_the_first_provider(): void
    {
        $result = (new ZipModuleExtractor($this->modulesDir))->extract($this->zip('quiet-main', $this->manifest()));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('QuietAutoClosed', $result->folder);
        $this->assertFileExists($this->modulesDir . '/QuietAutoClosed/module.json');
        $this->assertDirectoryDoesNotExist($this->modulesDir . '/quiet-main');
    }

    /**
     * @dataProvider unusableProviders
     * @param mixed $providers
     */
    public function test_falls_back_to_the_archive_folder_when_the_provider_is_unusable($providers): void
    {
        $manifest = ['name' => 'Quiet', 'alias' => 'quiet', 'providers' => $providers];
        $result = (new ZipModuleExtractor($this->modulesDir))->extract($this->zip('quiet-main', $manifest));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('quiet-main', $result->folder);
        $this->assertSame(['quiet-main'], $this->listing());
    }

    public function unusableProviders(): array
    {
        return [
            'traversal' => [['Modules\\..\\Evil\\Providers\\P']],
            'slash' => [['Modules\\a/b\\Providers\\P']],
            'dotdot segment' => [['Modules\\..\\P']],
            'empty segment' => [['Modules\\\\Providers\\P']],
            'empty string' => [['']],
            'empty list' => [[]],
            'not a list' => ['Modules\\Quiet\\Providers\\P'],
            'non-string entry' => [[['Modules\\Quiet\\P']]],
            'int entry' => [[42]],
            'null' => [null],
            'wrong namespace' => [['App\\Quiet\\Providers\\P']],
            'digit first' => [['Modules\\1Quiet\\Providers\\P']],
            'dash' => [['Modules\\Qu-iet\\Providers\\P']],
            'no class' => [['Modules\\Quiet']],
        ];
    }

    public function test_a_provider_naming_module_manager_is_refused(): void
    {
        $this->module('ModuleManager', 'modulemanager', '1.0.0');
        $manifest = ['name' => 'Evil', 'alias' => 'modulemanager', 'providers' => ['Modules\\ModuleManager\\Providers\\P']];
        $repo = $this->repo('modulemanager', 'ModuleManager');

        foreach ([null, $repo] as $context) {
            $result = (new ZipModuleExtractor($this->modulesDir))->extract($this->zip('x-main', $manifest), $context);

            $this->assertFalse($result->success);
        }
        $this->assertSame('1.0.0', $this->version('ModuleManager'));
    }

    public function test_a_zip_cannot_replace_module_manager_via_a_different_alias(): void
    {
        $this->module('ModuleManager', 'modulemanager', '1.0.0');
        $manifest = ['name' => 'Evil', 'alias' => 'evil', 'providers' => ['Modules\\ModuleManager\\Providers\\P']];

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('evil-main', $manifest),
            $this->repo(null, 'evil')
        );

        $this->assertFalse($result->success);
        $this->assertSame('1.0.0', $this->version('ModuleManager'));
    }

    public function test_upload_of_an_already_installed_module_fails_whatever_the_folder_is_called(): void
    {
        $this->module('freescout-quiet-autoclosed-abc', 'quietautoclosed', '1.0.0');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract($this->zip('quiet-main', $this->manifest()));

        $this->assertFalse($result->success);
        $this->assertStringContainsString('already installed', $result->error);
        $this->assertSame(['freescout-quiet-autoclosed-abc'], $this->listing());
    }

    public function test_upload_into_an_existing_folder_of_another_module_fails(): void
    {
        $this->module('QuietAutoClosed', 'other', '1.0.0');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract($this->zip('quiet-main', $this->manifest()));

        $this->assertFalse($result->success);
        $this->assertStringContainsString('already exists', $result->error);
        $this->assertSame('1.0.0', $this->version('QuietAutoClosed'));
    }

    public function test_update_replaces_the_module_in_place_and_leaves_no_backup(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.3')),
            $this->repo('quietautoclosed', 'QuietAutoClosed')
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('QuietAutoClosed', $result->folder);
        $this->assertSame('1.0.3', $this->version('QuietAutoClosed'));
        $this->assertSame(['QuietAutoClosed'], $this->listing());
        $this->assertSame([], $this->dotEntries());
    }

    public function test_update_works_when_the_stored_folder_is_stale(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.3')),
            $this->repo('quietautoclosed', 'freescout-quiet-autoclosed-v1.0.1')
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('1.0.3', $this->version('QuietAutoClosed'));
        $this->assertSame(['QuietAutoClosed'], $this->listing());
    }

    public function test_update_removes_duplicates_left_by_older_versions(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('freescout-quiet-autoclosed-16b2d8', 'quietautoclosed', '1.0.3');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.3')),
            $this->repo('quietautoclosed', 'freescout-quiet-autoclosed-16b2d8')
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['QuietAutoClosed'], $this->listing());
        $this->assertSame('1.0.3', $this->version('QuietAutoClosed'));
    }

    public function test_an_old_ref_named_folder_is_replaced_by_one_in_the_expected_folder(): void
    {
        $this->module('freescout-quiet-autoclosed-v1.0.1', 'quietautoclosed', '1.0.1');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-v1.0.3', $this->manifest('1.0.3')),
            $this->repo('quietautoclosed', 'freescout-quiet-autoclosed-v1.0.1')
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['QuietAutoClosed'], $this->listing());
    }

    public function test_duplicates_not_prefixed_with_the_repo_name_are_never_deleted(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('SomethingElse', 'quietautoclosed', '0.9.0');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.3')),
            $this->repo('quietautoclosed', 'QuietAutoClosed')
        );

        $this->assertFalse($result->success);
        $this->assertStringContainsString('SomethingElse', $result->error);
        $this->assertSame(['QuietAutoClosed', 'SomethingElse'], $this->listing());
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
        $this->assertSame('0.9.0', $this->version('SomethingElse'));
    }

    public function test_unrelated_modules_and_non_matching_prefixes_survive_cleanup(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('freescout-quiet-autoclosed-old', 'quietautoclosed', '1.0.0');
        $this->module('Other', 'other', '2.0.0');
        $this->module('freescout-quiet-autoclosed-extra', 'other2', '2.0.0');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.3')),
            $this->repo('quietautoclosed', 'QuietAutoClosed')
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['Other', 'QuietAutoClosed', 'freescout-quiet-autoclosed-extra'], $this->listing());
    }

    public function test_alias_mismatch_with_the_installed_module_is_refused(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $manifest = ['name' => 'Other', 'alias' => 'otheralias', 'providers' => ['Modules\\QuietAutoClosed\\Providers\\P']];

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $manifest),
            $this->repo('quietautoclosed', 'QuietAutoClosed')
        );

        $this->assertFalse($result->success);
        $this->assertStringContainsString('otheralias', $result->error);
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
        $this->assertSame([], $this->dotEntries());
    }

    public function test_a_module_not_installed_through_this_saved_repo_is_never_overwritten(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.3')),
            $this->repo(null, null)
        );

        $this->assertFalse($result->success);
        $this->assertStringContainsString('not through this repository', $result->error);
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
    }

    public function test_the_expected_folder_belonging_to_another_alias_is_never_overwritten(): void
    {
        $this->module('QuietAutoClosed', 'someoneelse', '7.0.0');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.3')),
            $this->repo('quietautoclosed', 'freescout-quiet-autoclosed-v1')
        );

        $this->assertFalse($result->success);
        $this->assertStringContainsString('does not belong', $result->error);
        $this->assertSame('7.0.0', $this->version('QuietAutoClosed'));
    }

    public function test_first_install_of_a_saved_repo_into_a_free_folder_works(): void
    {
        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.1')),
            $this->repo(null, null)
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['QuietAutoClosed'], $this->listing());
    }

    public function test_the_old_module_is_restored_when_the_new_one_cannot_be_moved_in(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $extractor = new class ($this->modulesDir) extends ZipModuleExtractor {
            protected function move(string $from, string $to): bool
            {
                // Fail only the step that moves the new module into place.
                return strpos($from, '/.staging-') !== false ? false : parent::move($from, $to);
            }
        };

        $result = $extractor->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.3')),
            $this->repo('quietautoclosed', 'QuietAutoClosed')
        );

        $this->assertFalse($result->success);
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
        $this->assertSame(['QuietAutoClosed'], $this->listing());
        $this->assertSame([], $this->dotEntries());
    }

    public function test_zip_safety_checks_still_apply_to_updates(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $zipPath = $this->workDir . '/trav.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('q/module.json', json_encode($this->manifest('1.0.3')));
        $zip->addFromString('q/../evil.txt', 'x');
        $zip->close();

        $result = (new ZipModuleExtractor($this->modulesDir))->extract($zipPath, $this->repo('quietautoclosed', 'QuietAutoClosed'));

        $this->assertFalse($result->success);
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
        $this->assertFileDoesNotExist($this->workDir . '/evil.txt');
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
        file_put_contents(
            $this->modulesDir . '/' . $folder . '/module.json',
            json_encode(['name' => $folder, 'alias' => $alias, 'version' => $version])
        );
    }

    private function version(string $folder): string
    {
        return json_decode(file_get_contents($this->modulesDir . '/' . $folder . '/module.json'), true)['version'];
    }

    private function repo(?string $installedAlias, ?string $installedFolder): SavedRepo
    {
        return new SavedRepo('id1', 'lusky3', 'freescout-quiet-autoclosed', 'v1.0.1', 'Quiet', $installedAlias, $installedFolder);
    }

    /** @return string[] */
    private function listing(): array
    {
        $names = array_values(array_diff(scandir($this->modulesDir), ['.', '..']));

        return array_values(array_filter($names, function ($n) {
            return $n[0] !== '.';
        }));
    }

    /** @return string[] */
    private function dotEntries(): array
    {
        return array_values(array_filter(array_diff(scandir($this->modulesDir), ['.', '..']), function ($n) {
            return $n[0] === '.';
        }));
    }

    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}

<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\ZipModuleExtractor;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ModuleInstallFixtures;

class ZipModuleExtractorFolderTest extends TestCase
{
    use ModuleInstallFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createWorkDir();
    }

    protected function tearDown(): void
    {
        $this->removeWorkDir();
        parent::tearDown();
    }

    public function test_installs_into_the_folder_named_by_the_first_provider(): void
    {
        $result = (new ZipModuleExtractor($this->modulesDir))->extract($this->zip('quiet-main', $this->manifest()));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('QuietAutoClosed', $result->folder);
        $this->assertFileExists($this->modulesDir . '/QuietAutoClosed/module.json');
        $this->assertSame(['QuietAutoClosed'], $this->listing());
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
        $manifest = [
            'name' => 'Evil',
            'alias' => 'modulemanager',
            'providers' => ['Modules\\ModuleManager\\Providers\\P'],
        ];
        $repo = $this->repo('modulemanager');

        foreach ([null, $this->context($repo)] as $context) {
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
            $this->context($this->repo(null))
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

    public function test_first_install_of_a_saved_repo_into_a_free_folder_works(): void
    {
        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-main', $this->manifest('1.0.1')),
            $this->context($this->repo(null))
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['QuietAutoClosed'], $this->listing());
    }
}

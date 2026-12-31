<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\SavedRepoStore;
use Modules\ModuleManager\Services\Support\InstallContext;
use Modules\ModuleManager\Services\Support\InstallResult;
use Modules\ModuleManager\Services\Support\SavedRepo;
use Modules\ModuleManager\Services\ZipModuleExtractor;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\FakeOptionStore;
use Tests\Fixtures\ModuleInstallFixtures;

class ZipModuleExtractorOwnershipTest extends TestCase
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

    private const TOP = 'freescout-quiet-autoclosed-main';

    private function update(?InstallContext $context): InstallResult
    {
        return (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip(self::TOP, $this->manifest('1.0.3')),
            $context
        );
    }

    public function test_alias_mismatch_with_the_installed_module_is_refused(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $manifest = [
            'name' => 'Other',
            'alias' => 'otheralias',
            'providers' => ['Modules\\QuietAutoClosed\\Providers\\P'],
        ];

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip(self::TOP, $manifest),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertFalse($result->success);
        $this->assertStringContainsString('otheralias', $result->error);
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
        $this->assertSame([], $this->dotEntries());
    }

    public function test_a_module_not_installed_through_this_saved_repo_is_never_overwritten(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');

        $result = $this->update($this->context($this->repo(null)));

        $this->assertFalse($result->success);
        $this->assertStringContainsString('not through this repository', $result->error);
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
    }

    public function test_the_expected_folder_belonging_to_another_alias_is_never_overwritten(): void
    {
        $this->module('QuietAutoClosed', 'someoneelse', '7.0.0');

        $result = $this->update($this->context($this->repo('quietautoclosed')));

        $this->assertFalse($result->success);
        $this->assertStringContainsString('does not belong', $result->error);
        $this->assertSame('7.0.0', $this->version('QuietAutoClosed'));
    }

    public function test_duplicates_not_prefixed_with_the_repo_name_are_never_deleted(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('SomethingElse', 'quietautoclosed', '0.9.0');

        $result = $this->update($this->context($this->repo('quietautoclosed')));

        $this->assertFalse($result->success);
        $this->assertSame(['QuietAutoClosed', 'SomethingElse'], $this->entries());
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
        $this->assertSame('0.9.0', $this->version('SomethingElse'));
    }

    public function test_foo_does_not_delete_the_prefix_lookalike_folder_of_foo_bar(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('foo-bar-main', 'quietautoclosed', '1.0.0');
        $foo = $this->repo('quietautoclosed', 'a', 'foo');
        $fooBar = $this->repo('quietautoclosed', 'b', 'foo-bar');

        $result = $this->update($this->context($foo, [$fooBar]));

        $this->assertFalse($result->success);
        $this->assertStringContainsString('lusky3/foo-bar', $result->error);
        $this->assertSame(['QuietAutoClosed', 'foo-bar-main'], $this->entries());
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
    }

    public function test_two_forks_with_the_same_repo_name_do_not_replace_each_other(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $mine = $this->repo('quietautoclosed', 'a');
        $fork = new SavedRepo(
            'b',
            'someoneelse',
            'freescout-quiet-autoclosed',
            'main',
            'Fork',
            'quietautoclosed',
            'QuietAutoClosed'
        );

        $result = $this->update($this->context($mine, [$fork]));

        $this->assertFalse($result->success);
        $this->assertStringContainsString('someoneelse/freescout-quiet-autoclosed', $result->error);
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
    }

    public function test_the_same_github_repo_saved_twice_is_not_a_conflict_whatever_the_case(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $first = $this->repo('quietautoclosed', 'a');
        $second = new SavedRepo(
            'b',
            'LUSKY3',
            'Freescout-Quiet-Autoclosed',
            'main',
            'Again',
            'quietautoclosed',
            'QuietAutoClosed'
        );

        $result = $this->update($this->context($first, [$second]));

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('1.0.3', $this->version('QuietAutoClosed'));
    }

    public function test_an_upload_makes_a_later_install_from_the_saved_repo_refuse(): void
    {
        $store = new SavedRepoStore(new FakeOptionStore());
        $entry = $store->add('lusky3', 'freescout-quiet-autoclosed', 'v1.0.1', 'Quiet');
        $store->markInstalled($entry->id, 'quietautoclosed', 'QuietAutoClosed');

        // The saved repo's copy was removed by hand, then a ZIP was uploaded.
        $upload = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('uploaded-main', $this->manifest('9.9.9'))
        );
        $this->assertTrue($upload->success, (string) $upload->error);
        $store->clearInstalledByAlias($upload->alias);

        $cleared = $store->find($entry->id);
        $this->assertNull($cleared->installedAlias);
        $this->assertNull($cleared->installedFolder);

        $result = $this->update($this->context($cleared, $store->all()));

        $this->assertFalse($result->success);
        $this->assertSame('9.9.9', $this->version('QuietAutoClosed'));
    }
}

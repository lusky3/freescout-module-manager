<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\Support\InstallContext;
use Modules\ModuleManager\Services\Support\InstallResult;
use Modules\ModuleManager\Services\Support\SavedRepo;
use Modules\ModuleManager\Services\ZipModuleExtractor;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ModuleInstallFixtures;

/**
 * A module whose module.json has no usable provider is installed into the
 * folder the ZIP came in; leftovers are vetted the same way.
 */
class ZipModuleExtractorNoProviderTest extends TestCase
{
    use ModuleInstallFixtures;

    private const SHA = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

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

    private function saved(): SavedRepo
    {
        return new SavedRepo('id1', 'acme', 'foo', 'main', 'Foo', 'quietautoclosed', 'Foo');
    }

    private function update(string $top): InstallResult
    {
        $repo = $this->saved();

        return (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip($top, $this->bare()),
            new InstallContext($repo, [$repo])
        );
    }

    private function bare(): array
    {
        return ['name' => 'Q', 'alias' => 'quietautoclosed', 'version' => '2.0.0'];
    }

    public function test_a_module_without_a_usable_provider_refuses_a_foreign_folder(): void
    {
        $this->module('foo-main', 'quietautoclosed', '1.0.0');
        $this->module('foo-sha-less', 'quietautoclosed', '1.0.0');

        $result = $this->update('foo-main');

        $this->assertFalse($result->success);
        $this->assertSame(['foo-main', 'foo-sha-less'], $this->listing());
    }

    public function test_a_module_without_a_usable_provider_replaces_a_folder_of_ours(): void
    {
        $this->module('foo-main', 'quietautoclosed', '1.0.0');
        $this->module('foo-' . self::SHA, 'quietautoclosed', '1.0.0');

        $result = $this->update('foo-main');

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['foo-main'], $this->listing());
        $this->assertSame('2.0.0', $this->version('foo-main'));
    }

    public function test_zipball_updates_with_new_commit_ids_leave_one_folder(): void
    {
        $repo = new SavedRepo(
            'id1',
            'acme',
            'foo',
            'main',
            'Foo',
            'quietautoclosed',
            'acme-foo-0123abc'
        );
        $this->module('acme-foo-0123abc', 'quietautoclosed', '1.0.0');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('acme-foo-4567def', $this->bare()),
            new InstallContext($repo, [$repo])
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['acme-foo-4567def'], $this->listing());
    }
}

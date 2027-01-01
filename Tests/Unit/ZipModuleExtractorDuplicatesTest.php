<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\Support\InstallContext;
use Modules\ModuleManager\Services\Support\InstallResult;
use Modules\ModuleManager\Services\Support\SavedRepo;
use Modules\ModuleManager\Services\ZipModuleExtractor;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ModuleInstallFixtures;

/**
 * Which second copies an Update may delete: only folders our own versions can
 * have created for the saved repo. Everything else is refused up front.
 */
class ZipModuleExtractorDuplicatesTest extends TestCase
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

    private function saved(string $repo = 'foo', string $ref = 'main', ?string $latest = null): SavedRepo
    {
        return new SavedRepo('id1', 'acme', $repo, $ref, 'Foo', 'quietautoclosed', 'Foo', null, $latest);
    }

    private function update(SavedRepo $repo, string $top = 'foo-main', ?array $manifest = null): InstallResult
    {
        return (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip($top, $manifest ?? $this->manifest('2.0.0')),
            new InstallContext($repo, [$repo])
        );
    }

    public function test_another_repos_folder_with_the_same_alias_is_refused_and_nothing_is_deleted(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.0');
        $this->module('foo-pro-main', 'quietautoclosed', '1.0.0');

        $result = $this->update($this->saved());

        $this->assertFalse($result->success);
        $this->assertStringContainsString("'foo-pro-main'", $result->error);
        $this->assertStringContainsString('by hand', $result->error);
        $this->assertSame(['QuietAutoClosed', 'foo-pro-main'], $this->listing());
        $this->assertSame('1.0.0', $this->version('QuietAutoClosed'));
        $this->assertSame([], $this->dotEntries());
    }

    /** @dataProvider notOurs */
    public function test_names_our_versions_cannot_have_created_are_refused(string $leftover): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.0');
        $this->module($leftover, 'quietautoclosed', '1.0.0');

        $result = $this->update($this->saved());

        $this->assertFalse($result->success);
        $this->assertStringContainsString("'{$leftover}'", $result->error);
        $this->assertSame(['QuietAutoClosed', $leftover], $this->listing());
    }

    public function notOurs(): array
    {
        return [
            '<repo>-<other words>' => ['foo-old'],
            'repo name that extends ours' => ['foo-pro-main'],
            'short sha' => ['foo-a1b2c3d'],
            '40 characters, not hex' => ['foo-' . str_repeat('g', 40)],
            'upper case sha' => ['foo-' . 'A1B2C3D4E5F60718293A4B5C6D7E8F9012345678'],
            'a different ref' => ['foo-dev'],
        ];
    }

    /** @dataProvider ours */
    public function test_names_our_versions_create_are_removed_after_the_update(SavedRepo $repo, string $leftover): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.0');
        $this->module($leftover, 'quietautoclosed', '1.0.0');

        $result = $this->update($repo);

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['QuietAutoClosed'], $this->listing());
        $this->assertSame('2.0.0', $this->version('QuietAutoClosed'));
    }

    public function ours(): array
    {
        return [
            'install of the saved branch' => [$this->saved(), 'foo-main'],
            'update by full commit sha' => [$this->saved(), 'foo-' . self::SHA],
            'saved ref with a slash' => [$this->saved('foo', 'release/2'), 'foo-release-2'],
            'tag with v, v dropped' => [$this->saved('foo', 'v1.0.1'), 'foo-1.0.1'],
            'tag with v' => [$this->saved('foo', 'v1.0.1'), 'foo-v1.0.1'],
            'tag without v' => [$this->saved('foo', '1.0.1'), 'foo-1.0.1'],
            'update to a release tag' => [$this->saved('foo', 'main', 'v1.4.0'), 'foo-1.4.0'],
            'repo name in the other case' => [$this->saved('Foo'), 'foo-main'],
            'the recorded folder' => [$this->saved(), 'Foo'],
        ];
    }

    public function test_a_repo_name_that_is_a_prefix_of_another_does_not_own_it(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.0');
        $this->module('foobar-main', 'quietautoclosed', '1.0.0');

        $result = $this->update($this->saved());

        $this->assertFalse($result->success);
        $this->assertSame(['QuietAutoClosed', 'foobar-main'], $this->listing());
    }
}

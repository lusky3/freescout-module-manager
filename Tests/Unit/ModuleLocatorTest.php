<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\ModuleLocator;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ModuleInstallFixtures;

class ModuleLocatorTest extends TestCase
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

    public function test_finds_a_module_by_alias_whatever_its_folder_is_called(): void
    {
        $this->moduleWithProvider('QuietAutoClosed', 'quiet');

        $this->assertSame('QuietAutoClosed', (new ModuleLocator($this->modulesDir))->locate('quiet'));
        $this->assertNull((new ModuleLocator($this->modulesDir))->locate('missing'));
    }

    public function test_dot_prefixed_folders_are_ignored(): void
    {
        $this->moduleWithProvider('.backup-1', 'quiet');

        $this->assertNull((new ModuleLocator($this->modulesDir))->locate('quiet'));
    }

    public function test_prefers_the_folder_core_expects_among_duplicates(): void
    {
        $this->moduleWithProvider('aaa-quiet-main', 'quiet');
        $this->moduleWithProvider('QuietAutoClosed', 'quiet');

        $locator = new ModuleLocator($this->modulesDir);

        $this->assertSame('QuietAutoClosed', $locator->locate('quiet'));
        $this->assertSame(['QuietAutoClosed', 'aaa-quiet-main'], $locator->foldersForAlias('quiet'));
    }

    public function test_ignores_folders_with_unreadable_manifests(): void
    {
        mkdir($this->modulesDir . '/Broken');
        file_put_contents($this->modulesDir . '/Broken/module.json', '{nope');
        mkdir($this->modulesDir . '/NoAlias');
        file_put_contents($this->modulesDir . '/NoAlias/module.json', '{"alias": 5}');

        $locator = new ModuleLocator($this->modulesDir);

        $this->assertNull($locator->locate('quiet'));
    }

    /**
     * @dataProvider providers
     * @param mixed $manifest
     */
    public function test_expected_folder(?string $expected, $manifest): void
    {
        $this->assertSame($expected, (new ModuleLocator($this->modulesDir))->expectedFolder($manifest));
    }

    public function providers(): array
    {
        return [
            'plain' => ['Foo', ['providers' => ['Modules\\Foo\\Providers\\FooServiceProvider']]],
            'underscore' => ['_Foo1', ['providers' => ['Modules\\_Foo1\\P']]],
            'only first is used' => ['Foo', ['providers' => ['Modules\\Foo\\P', 'Modules\\Bar\\P']]],
            'trailing newline' => [null, ['providers' => ["Modules\\Foo\n\\P"]]],
            'dotdot' => [null, ['providers' => ['Modules\\..\\P']]],
            'slash' => [null, ['providers' => ['Modules\\a/b\\P']]],
            'empty' => [null, ['providers' => ['']]],
            'non-string' => [null, ['providers' => [123]]],
            'no providers' => [null, []],
            'manifest not array' => [null, 'x'],
        ];
    }

    private function moduleWithProvider(string $folder, string $alias): void
    {
        mkdir($this->modulesDir . '/' . $folder);
        file_put_contents(
            $this->modulesDir . '/' . $folder . '/module.json',
            json_encode(['name' => $folder, 'alias' => $alias, 'providers' => ['Modules\\QuietAutoClosed\\P']])
        );
    }
}

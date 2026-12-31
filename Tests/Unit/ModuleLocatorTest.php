<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\ModuleLocator;
use PHPUnit\Framework\TestCase;

class ModuleLocatorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/ml_test_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_finds_a_module_by_alias_whatever_its_folder_is_called(): void
    {
        $this->module('QuietAutoClosed', 'quiet');

        $this->assertSame('QuietAutoClosed', (new ModuleLocator($this->dir))->locate('quiet'));
        $this->assertNull((new ModuleLocator($this->dir))->locate('missing'));
    }

    public function test_dot_prefixed_folders_are_ignored(): void
    {
        $this->module('.backup-1', 'quiet');

        $this->assertNull((new ModuleLocator($this->dir))->locate('quiet'));
    }

    public function test_prefers_the_folder_core_expects_among_duplicates(): void
    {
        $this->module('aaa-quiet-main', 'quiet');
        $this->module('QuietAutoClosed', 'quiet');

        $locator = new ModuleLocator($this->dir);

        $this->assertSame('QuietAutoClosed', $locator->locate('quiet'));
        $this->assertSame(['QuietAutoClosed', 'aaa-quiet-main'], $locator->foldersForAlias('quiet'));
    }

    public function test_ignores_folders_with_unreadable_manifests(): void
    {
        mkdir($this->dir . '/Broken');
        file_put_contents($this->dir . '/Broken/module.json', '{nope');
        mkdir($this->dir . '/NoAlias');
        file_put_contents($this->dir . '/NoAlias/module.json', '{"alias": 5}');

        $locator = new ModuleLocator($this->dir);

        $this->assertNull($locator->locate('quiet'));
    }

    /**
     * @dataProvider providers
     * @param mixed $manifest
     */
    public function test_expected_folder(?string $expected, $manifest): void
    {
        $this->assertSame($expected, (new ModuleLocator($this->dir))->expectedFolder($manifest));
    }

    public function providers(): array
    {
        return [
            'plain' => ['Foo', ['providers' => ['Modules\\Foo\\Providers\\FooServiceProvider']]],
            'underscore' => ['_Foo1', ['providers' => ['Modules\\_Foo1\\P']]],
            'only first is used' => ['Foo', ['providers' => ['Modules\\Foo\\P', 'Modules\\Bar\\P']]],
            'dotdot' => [null, ['providers' => ['Modules\\..\\P']]],
            'slash' => [null, ['providers' => ['Modules\\a/b\\P']]],
            'empty' => [null, ['providers' => ['']]],
            'non-string' => [null, ['providers' => [123]]],
            'no providers' => [null, []],
            'manifest not array' => [null, 'x'],
        ];
    }

    private function module(string $folder, string $alias): void
    {
        mkdir($this->dir . '/' . $folder);
        file_put_contents(
            $this->dir . '/' . $folder . '/module.json',
            json_encode(['name' => $folder, 'alias' => $alias, 'providers' => ['Modules\\QuietAutoClosed\\P']])
        );
    }
}

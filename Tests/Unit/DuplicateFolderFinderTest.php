<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\DuplicateFolderFinder;
use Modules\ModuleManager\Services\ModuleLocator;
use Modules\ModuleManager\Services\Support\SavedRepo;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ModuleInstallFixtures;

class DuplicateFolderFinderTest extends TestCase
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

    public function test_the_finder_reports_second_copies_and_whose_they_are(): void
    {
        $this->moduleWithProvider('QuietAutoClosed', 'quietautoclosed', 'QuietAutoClosed');
        $this->module('foo-main', 'quietautoclosed', '1.0.0');
        $this->module('foo-pro-main', 'quietautoclosed', '1.0.0');
        $this->module('Single', 'single', '1.0.0');
        $single = new SavedRepo('id2', 'acme', 'single', 'main', 'S', 'single', 'Single');
        $none = new SavedRepo('id3', 'acme', 'none', 'main', 'N');

        $found = (new DuplicateFolderFinder(new ModuleLocator($this->modulesDir)))
            ->find([new SavedRepo('id1', 'acme', 'foo', 'main', 'Foo', 'quietautoclosed', 'Foo'), $single, $none]);

        $this->assertSame(['id1' => ['ours' => ['foo-main'], 'foreign' => ['foo-pro-main']]], $found);
    }
}

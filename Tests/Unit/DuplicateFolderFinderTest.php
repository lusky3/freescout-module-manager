<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\DuplicateFolderFinder;
use Modules\ModuleManager\Services\InstallPlanner;
use Modules\ModuleManager\Services\ModuleLocator;
use Modules\ModuleManager\Services\Support\InstallContext;
use Modules\ModuleManager\Services\Support\SavedRepo;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ModuleInstallFixtures;

/**
 * The finder only reports every folder holding a saved repo's alias. The
 * settings page shows that list as-is; InstallPlanner decides what Update does.
 */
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

    private function saved(): SavedRepo
    {
        return new SavedRepo('id1', 'acme', 'foo', 'main', 'Foo', 'quiet', 'Foo');
    }

    /** @return array<string, string[]> */
    private function find(): array
    {
        return (new DuplicateFolderFinder(new ModuleLocator($this->modulesDir)))->find([$this->saved()]);
    }

    public function test_one_folder_gives_no_notice(): void
    {
        $this->moduleWithProvider('QuietAutoClosed', 'quiet', 'QuietAutoClosed');

        $this->assertSame([], $this->find());
    }

    public function test_repos_without_a_recorded_alias_or_a_second_copy_are_skipped(): void
    {
        $this->module('Single', 'single', '1.0.0');
        $this->module('A', 'dup', '1.0.0');
        $this->module('B', 'dup', '1.0.0');
        $single = new SavedRepo('id2', 'acme', 'single', 'main', 'S', 'single', 'Single');
        $none = new SavedRepo('id3', 'acme', 'none', 'main', 'N');
        $dup = new SavedRepo('id4', 'acme', 'dup', 'main', 'D', 'dup', 'A');

        $found = (new DuplicateFolderFinder(new ModuleLocator($this->modulesDir)))->find([$single, $none, $dup]);

        $this->assertSame(['id4' => ['A', 'B']], $found);
    }

    /** @return array<string, array{0: string[], 1: string}> folders, folder the new ZIP installs into */
    public function folderSets(): array
    {
        return [
            'two: own and foreign provider' => [['QuietAutoClosed', 'QuietPro'], 'QuietAutoClosed'],
            'two: commit-style name and foreign provider' => [['foo-main', 'FooPro'], 'Foo'],
            'two: different repos' => [['bar-main', 'foo-main'], 'Foo'],
            'three folders' => [['QuietAutoClosed', 'QuietPro', 'foo-main'], 'QuietAutoClosed'],
        ];
    }

    /** @return array<string, array{0: string[]}> */
    public function folderLists(): array
    {
        return array_map(function (array $set): array {
            return [$set[0]];
        }, $this->folderSets());
    }

    /**
     * @dataProvider folderLists
     * @param string[] $folders
     */
    public function test_two_or_more_folders_are_all_listed(array $folders): void
    {
        foreach ($folders as $folder) {
            $this->module($folder, 'quiet', '1.0.0');
        }
        sort($folders);

        $this->assertSame(['id1' => $folders], $this->find());
    }

    /**
     * @dataProvider folderSets
     * @param string[] $folders
     */
    public function test_the_planner_still_refuses_the_foreign_folder_by_name(array $folders, string $target): void
    {
        foreach ($folders as $folder) {
            $this->module($folder, 'quiet', '1.0.0');
        }
        $repo = $this->saved();

        $plan = (new InstallPlanner($this->modulesDir, new ModuleLocator($this->modulesDir)))
            ->plan($target, 'quiet', new InstallContext($repo, [$repo]));

        $this->assertNotNull($plan['error']);
        $this->assertMatchesRegularExpression("/folder '(QuietPro|FooPro|bar-main)'/", $plan['error']);
        $this->assertSame([], $plan['duplicates']);
        $this->assertFalse($plan['replace']);
    }
}

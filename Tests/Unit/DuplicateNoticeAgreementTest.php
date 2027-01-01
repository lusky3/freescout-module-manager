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
 * The settings page promises "Update repairs it" only when the finder finds no
 * foreign folder. That promise must match what InstallPlanner does on Update.
 */
class DuplicateNoticeAgreementTest extends TestCase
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

    /** @return array{ours: string[], foreign: string[]}|null */
    private function found(): ?array
    {
        $locator = new ModuleLocator($this->modulesDir);
        $found = (new DuplicateFolderFinder($locator))->find([$this->saved()]);

        return $found['id1'] ?? null;
    }

    /** The folder an Update would install into, as ZipModuleExtractor picks it. */
    private function plan(?string $providerFolder): array
    {
        $locator = new ModuleLocator($this->modulesDir);
        $repo = $this->saved();
        $folder = $providerFolder ?? 'foo-' . str_repeat('a', 40);

        return (new InstallPlanner($this->modulesDir, $locator))
            ->plan($folder, 'quiet', new InstallContext($repo, [$repo]));
    }

    private function assertNoticeMatchesPlan(?string $providerFolder): void
    {
        $entry = $this->found();
        $this->assertNotNull($entry);
        $plan = $this->plan($providerFolder);
        $promisesRepair = $entry['foreign'] === [];
        $this->assertSame($promisesRepair, $plan['error'] === null, (string) $plan['error']);
    }

    public function test_a_foreign_folder_the_locator_would_return_never_gets_the_repair_promise(): void
    {
        $this->moduleWithProvider('bar-main', 'quiet', 'Quiet');
        $this->moduleWithProvider('foo-main', 'quiet', 'Quiet');

        $entry = $this->found();

        $this->assertSame(['foo-main'], $entry['ours']);
        $this->assertSame(['bar-main'], $entry['foreign']);
        $this->assertNoticeMatchesPlan('Quiet');
    }

    public function test_only_the_foreign_folders_are_listed_when_our_own_copy_is_also_there(): void
    {
        $this->moduleWithProvider('Quiet', 'quiet', 'Quiet');
        $this->moduleWithProvider('foo-main', 'quiet', 'Quiet');
        $this->moduleWithProvider('foo-pro-main', 'quiet', 'Quiet');

        $entry = $this->found();

        $this->assertSame(['foo-main'], $entry['ours']);
        $this->assertSame(['foo-pro-main'], $entry['foreign']);
        $this->assertNoticeMatchesPlan('Quiet');
    }

    public function test_the_expected_folder_and_our_copy_get_the_repair_promise_and_the_plan_agrees(): void
    {
        $this->moduleWithProvider('Quiet', 'quiet', 'Quiet');
        $this->moduleWithProvider('foo-main', 'quiet', 'Quiet');

        $this->assertSame(['ours' => ['foo-main'], 'foreign' => []], $this->found());
        $this->assertNoticeMatchesPlan('Quiet');
    }

    public function test_modules_without_a_usable_provider_are_classified_by_name_only(): void
    {
        $this->module('foo-main', 'quiet', '1.0.0');
        $this->module('foo-' . str_repeat('b', 40), 'quiet', '1.0.0');

        $entry = $this->found();

        $this->assertSame(['foo-' . str_repeat('b', 40), 'foo-main'], $entry['ours']);
        $this->assertSame([], $entry['foreign']);
        $this->assertNoticeMatchesPlan(null);
    }

    public function test_a_foreign_folder_without_a_usable_provider_is_refused_by_both(): void
    {
        $this->module('foo-main', 'quiet', '1.0.0');
        $this->module('bar-main', 'quiet', '1.0.0');

        $this->assertSame(['bar-main'], $this->found()['foreign']);
        $this->assertNoticeMatchesPlan(null);
    }
}

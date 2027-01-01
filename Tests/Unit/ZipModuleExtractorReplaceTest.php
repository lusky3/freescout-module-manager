<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\ZipModuleExtractor;
use Modules\ModuleManager\Services\Support\SavedRepo;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ModuleInstallFixtures;

class ZipModuleExtractorReplaceTest extends TestCase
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

    public function test_update_replaces_the_module_in_place_and_leaves_no_backup(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip(self::TOP, $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('QuietAutoClosed', $result->folder);
        $this->assertSame([], $result->warnings);
        $this->assertSame('1.0.3', $this->version('QuietAutoClosed'));
        $this->assertSame(['QuietAutoClosed'], $this->entries());
    }

    public function test_update_works_whatever_folder_name_was_stored(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $stale = new SavedRepo(
            'id1',
            'lusky3',
            'freescout-quiet-autoclosed',
            'v1.0.1',
            'Quiet',
            'quietautoclosed',
            'freescout-quiet-autoclosed-v1.0.1'
        );

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip(self::TOP, $this->manifest('1.0.3')),
            $this->context($stale)
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('1.0.3', $this->version('QuietAutoClosed'));
        $this->assertSame(['QuietAutoClosed'], $this->entries());
    }

    public function test_update_removes_duplicates_left_by_older_versions(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('freescout-quiet-autoclosed-' . str_repeat('a', 40), 'quietautoclosed', '1.0.3');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip(self::TOP, $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['QuietAutoClosed'], $this->entries());
        $this->assertSame('1.0.3', $this->version('QuietAutoClosed'));
    }

    public function test_an_old_ref_named_folder_is_replaced_by_one_in_the_expected_folder(): void
    {
        $this->module('freescout-quiet-autoclosed-v1.0.1', 'quietautoclosed', '1.0.1');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('freescout-quiet-autoclosed-v1.0.3', $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['QuietAutoClosed'], $this->entries());
    }

    public function test_a_zipball_named_owner_repo_sha_updates_in_place_and_cleans_its_own_leftovers(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('lusky3-freescout-quiet-autoclosed-aaaaaaa', 'quietautoclosed', '1.0.2');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('lusky3-freescout-quiet-autoclosed-0123abc', $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['QuietAutoClosed'], $this->entries());
        $this->assertSame('1.0.3', $this->version('QuietAutoClosed'));
    }

    public function test_owner_prefix_cleanup_is_case_insensitive(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('Lusky3-Freescout-Quiet-Autoclosed-aaaaaaa', 'quietautoclosed', '1.0.2');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('x-0123abc', $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['QuietAutoClosed'], $this->entries());
    }

    public function test_a_folder_that_only_shares_the_owner_name_is_never_deleted(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('lusky3-something-else', 'quietautoclosed', '1.0.2');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip('lusky3-freescout-quiet-autoclosed-0123abc', $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertFalse($result->success);
        $this->assertSame(['QuietAutoClosed', 'lusky3-something-else'], $this->entries());
    }

    public function test_unrelated_modules_and_other_aliases_survive_cleanup(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('freescout-quiet-autoclosed-v1.0.1', 'quietautoclosed', '1.0.0');
        $this->module('Other', 'other', '2.0.0');
        $this->module('freescout-quiet-autoclosed-extra', 'other2', '2.0.0');

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $this->zip(self::TOP, $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame(['Other', 'QuietAutoClosed', 'freescout-quiet-autoclosed-extra'], $this->entries());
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
            $this->zip(self::TOP, $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertFalse($result->success);
        $this->assertStringContainsString('installed version was kept', $result->error);
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
        $this->assertSame(['QuietAutoClosed'], $this->entries());
    }

    public function test_the_backup_is_kept_when_the_old_module_cannot_be_restored(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $extractor = new class ($this->modulesDir) extends ZipModuleExtractor {
            protected function move(string $from, string $to): bool
            {
                // Only moving the old module aside works.
                return strpos($to, '/.backup-') !== false ? parent::move($from, $to) : false;
            }
        };

        $result = $extractor->extract(
            $this->zip(self::TOP, $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertFalse($result->success);
        $this->assertStringContainsString('.backup-', $result->error);
        $backups = $this->dotEntries();
        $this->assertCount(1, array_filter($backups, function ($n) {
            return strpos($n, '.backup-') === 0;
        }));
    }

    public function test_a_failure_removing_leftovers_does_not_fail_the_install(): void
    {
        $this->module('QuietAutoClosed', 'quietautoclosed', '1.0.1');
        $this->module('freescout-quiet-autoclosed-v1.0.1', 'quietautoclosed', '1.0.0');
        $extractor = new class ($this->modulesDir) extends ZipModuleExtractor {
            protected function removeDirectory(string $dir): void
            {
                if (strpos($dir, 'freescout-quiet-autoclosed-v1.0.1') !== false) {
                    throw new \UnexpectedValueException('unreadable');
                }
                parent::removeDirectory($dir);
            }
        };

        $result = $extractor->extract(
            $this->zip(self::TOP, $this->manifest('1.0.3')),
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertSame('1.0.3', $this->version('QuietAutoClosed'));
        $this->assertSame(["Could not remove leftover folder 'freescout-quiet-autoclosed-v1.0.1'."], $result->warnings);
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

        $result = (new ZipModuleExtractor($this->modulesDir))->extract(
            $zipPath,
            $this->context($this->repo('quietautoclosed'))
        );

        $this->assertFalse($result->success);
        $this->assertSame('1.0.1', $this->version('QuietAutoClosed'));
        $this->assertFileDoesNotExist($this->workDir . '/evil.txt');
    }
}

<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\PostInstallRunner;
use PHPUnit\Framework\TestCase;

class PostInstallRunnerTest extends TestCase
{
    public function test_inactive_modules_are_left_alone(): void
    {
        $called = false;
        $runner = new PostInstallRunner(function () {
            return false;
        }, function () use (&$called) {
            $called = true;

            return [0, ''];
        });

        $this->assertSame(['ran' => false, 'error' => null], $runner->run('quiet'));
        $this->assertFalse($called);
    }

    public function test_runs_the_install_for_an_active_module(): void
    {
        $seen = null;
        $runner = new PostInstallRunner(function () {
            return true;
        }, function ($alias) use (&$seen) {
            $seen = $alias;

            return [0, "Migrated\nThe [x] symlink has been created"];
        });

        $this->assertSame(['ran' => true, 'error' => null], $runner->run('quiet'));
        $this->assertSame('quiet', $seen);
    }

    public function test_reports_failure_from_exit_code_output_or_exception(): void
    {
        $active = function () {
            return true;
        };

        $byCode = (new PostInstallRunner($active, function () {
            return [1, ''];
        }))->run('q');
        $byOutput = (new PostInstallRunner($active, function () {
            return [0, 'Module with the specified alias not found: q'];
        }))->run('q');
        $byThrow = (new PostInstallRunner($active, function () {
            throw new \RuntimeException('boom');
        }))->run('q');

        $this->assertSame('exit code 1', $byCode['error']);
        $this->assertStringContainsString('not found', $byOutput['error']);
        $this->assertSame('boom', $byThrow['error']);
        $this->assertTrue($byThrow['ran']);
    }

    public function test_bracketed_paths_are_not_mistaken_for_failures(): void
    {
        $runner = new PostInstallRunner(function () {
            return true;
        }, function () {
            return [0, 'The [/var/www/public/modules/error] symlink has been created'];
        });

        $this->assertSame(['ran' => true, 'error' => null], $runner->run('error'));
    }

    public function test_failure_detail_keeps_the_full_output_including_brackets(): void
    {
        $runner = new PostInstallRunner(function () {
            return true;
        }, function () {
            return [0, 'Error occurred creating [/a/b] symlink'];
        });

        $this->assertSame('Error occurred creating [/a/b] symlink', $runner->run('q')['error']);
    }
}

<?php

namespace Modules\ModuleManager\Services\Support;

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The FreeScout-specific collaborators of PostInstallRunner: whether a
 * module is active, and running core's `freescout:module-install`.
 */
class LaravelPostInstall
{
    private Kernel $artisan;

    public function __construct(Kernel $artisan)
    {
        $this->artisan = $artisan;
    }

    public function isActive(string $alias): bool
    {
        // Reads the same `modules.active` flag App\Module::isActive() does
        // (core keeps it in the database, not in module.json), straight from
        // the table so a flag changed earlier in this request is seen.
        return (bool) (new \App\Module())->newQuery()->where('alias', $alias)->value('active');
    }

    /**
     * @return array{0: int, 1: string} exit code and output
     */
    public function install(string $alias): array
    {
        $output = new BufferedOutput();
        $code = $this->artisan->call('freescout:module-install', ['module_alias' => $alias], $output);

        return [(int) $code, $output->fetch()];
    }
}

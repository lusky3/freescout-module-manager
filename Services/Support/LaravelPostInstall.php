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
        return (bool) \App\Module::isActive($alias);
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

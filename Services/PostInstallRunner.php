<?php

namespace Modules\ModuleManager\Services;

/**
 * Runs FreeScout's own post-install step (migrations and the public
 * symlink, `freescout:module-install <alias>`) after an already active
 * module has been replaced, the same way core's updater does. Inactive
 * modules are left alone: they are set up when the admin activates them.
 *
 * The two collaborators are injected as callables so this stays plain PHP:
 *  - $isActive(string $alias): bool
 *  - $runInstall(string $alias): array{0: int, 1: string}  exit code and output
 */
class PostInstallRunner
{
    /** @var callable */
    private $isActive;

    /** @var callable */
    private $runInstall;

    public function __construct(callable $isActive, callable $runInstall)
    {
        $this->isActive = $isActive;
        $this->runInstall = $runInstall;
    }

    /**
     * @return array{ran: bool, error: ?string}
     */
    public function run(string $alias): array
    {
        if (!($this->isActive)($alias)) {
            return ['ran' => false, 'error' => null];
        }

        try {
            [$exitCode, $output] = ($this->runInstall)($alias);
        } catch (\Throwable $e) {
            return ['ran' => true, 'error' => $e->getMessage()];
        }

        // The command reports most failures as text with a zero exit code.
        // Bracketed text is a path (e.g. the public symlink), not a message.
        $message = preg_replace('/\[[^\]]*\]/', '', (string) $output);

        if ($exitCode !== 0 || preg_match('/\b(error|exception|not found)\b/i', (string) $message) === 1) {
            $detail = trim((string) $output);

            return ['ran' => true, 'error' => $detail !== '' ? $detail : "exit code {$exitCode}"];
        }

        return ['ran' => true, 'error' => null];
    }
}

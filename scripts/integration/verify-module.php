<?php

/**
 * Post-update integration verifier.
 *
 * Bootstraps a real FreeScout instance and asserts that the updated module:
 *  - exists in exactly one folder under Modules/
 *  - reports the expected updated version in module.json
 *  - is active in FreeScout and actually loads its provider from that folder
 *  - has a valid public/modules/<alias> symlink pointing to an existing folder
 * Optionally also verifies ModuleManager itself is active and booted.
 */

$options = getopt('', [
    'freescout-dir:',
    'alias:',
    'expected-version:',
    'old-version::',
    'name-fragment::',
    'expected-file::',
    'check-self::',
]);

$requiredKeys = ['freescout-dir', 'alias', 'expected-version'];
foreach ($requiredKeys as $key) {
    if (!isset($options[$key]) || !is_string($options[$key]) || $options[$key] === '') {
        fwrite(STDERR, "[ASSERTION FAILED] Missing required option --{$key}\n");
        exit(1);
    }
}

$freescoutDir = rtrim($options['freescout-dir'], '/');
$alias = $options['alias'];
$expectedVersion = $options['expected-version'];
$oldVersion = isset($options['old-version']) && is_string($options['old-version'])
    ? $options['old-version']
    : '';
$nameFragment = isset($options['name-fragment']) && is_string($options['name-fragment'])
    ? $options['name-fragment']
    : '';
$expectedFile = isset($options['expected-file']) && is_string($options['expected-file'])
    ? $options['expected-file']
    : '';
$checkSelf = isset($options['check-self']) && (string) $options['check-self'] === '1';

if (!is_dir($freescoutDir)) {
    fwrite(STDERR, "[ASSERTION FAILED] FreeScout directory does not exist: {$freescoutDir}\n");
    exit(1);
}

$modulesDir = $freescoutDir . '/Modules';
if (!is_dir($modulesDir)) {
    fwrite(STDERR, "[ASSERTION FAILED] Modules directory does not exist: {$modulesDir}\n");
    exit(1);
}

$entries = scandir($modulesDir);
if ($entries === false) {
    fwrite(STDERR, "[ASSERTION FAILED] Could not scan Modules directory: {$modulesDir}\n");
    exit(1);
}

$aliasFolders = [];
$fragmentFolders = [];

foreach ($entries as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }

    $fullPath = $modulesDir . '/' . $entry;
    if (!is_dir($fullPath)) {
        continue;
    }

    if ($nameFragment !== '' && stripos($entry, $nameFragment) !== false) {
        $fragmentFolders[] = $entry;
    }

    $manifestPath = $fullPath . '/module.json';
    if (!is_file($manifestPath)) {
        continue;
    }

    $rawManifest = file_get_contents($manifestPath);
    if ($rawManifest === false) {
        continue;
    }

    $manifest = json_decode($rawManifest, true);
    if (is_array($manifest) && ($manifest['alias'] ?? null) === $alias) {
        $aliasFolders[] = $entry;
    }
}

$failures = [];

if (count($aliasFolders) !== 1) {
    $listed = implode(', ', $aliasFolders);
    $failures[] = "Expected exactly 1 folder with alias '{$alias}' under Modules/, found "
        . count($aliasFolders) . " ({$listed}).";
}

if ($nameFragment !== '' && count($fragmentFolders) !== 1) {
    $listed = implode(', ', $fragmentFolders);
    $failures[] = "Expected exactly 1 folder matching '{$nameFragment}' under Modules/, found "
        . count($fragmentFolders) . " ({$listed}).";
}

$targetFolderPath = count($aliasFolders) === 1 ? $modulesDir . '/' . $aliasFolders[0] : '';
$targetFolderReal = $targetFolderPath !== '' ? realpath($targetFolderPath) : false;

if ($targetFolderReal !== false) {
    $manifestRaw = file_get_contents($targetFolderReal . '/module.json');
    $manifestData = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
    $diskVersion = is_array($manifestData) ? ($manifestData['version'] ?? null) : null;

    if ($diskVersion !== $expectedVersion) {
        $failures[] = "Expected version '{$expectedVersion}' in {$targetFolderReal}/module.json, got '"
            . (string) $diskVersion . "'.";
    }

    if ($oldVersion !== '' && $diskVersion === $oldVersion) {
        $failures[] = "module.json still has old version '{$oldVersion}'.";
    }

    if ($expectedFile !== '' && !is_file($targetFolderReal . '/' . ltrim($expectedFile, '/'))) {
        $failures[] = "Expected updated file '{$expectedFile}' missing in {$targetFolderReal}.";
    }
}

// Bootstrap FreeScout to verify runtime module discovery, active status, and PHP class loading.
chdir($freescoutDir);
require $freescoutDir . '/vendor/autoload.php';
$app = require $freescoutDir . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$loadedProviders = $app->getLoadedProviders();
$module = \Module::findByAlias($alias);

if ($module === null) {
    $failures[] = "FreeScout core \\Module::findByAlias('{$alias}') returned null.";
} else {
    $corePathReal = realpath((string) $module->getPath());
    $coreVersion = (string) $module->get('version');

    if ($targetFolderReal !== false && $corePathReal !== $targetFolderReal) {
        $failures[] = "FreeScout core path ({$corePathReal}) does not match single folder ({$targetFolderReal}).";
    }

    if ($coreVersion !== $expectedVersion) {
        $failures[] = "FreeScout core reports version '{$coreVersion}' for '{$alias}', expected '{$expectedVersion}'.";
    }

    if (!$module->active() || !$module->enabled()) {
        $failures[] = "Module '{$alias}' is not active/enabled after update.";
    }

    $providers = $module->get('providers');
    if (!is_array($providers) || empty($providers) || !is_string($providers[0])) {
        $failures[] = "Module '{$alias}' does not declare a provider class in module.json.";
    } else {
        $providerClass = $providers[0];
        if (!class_exists($providerClass)) {
            $failures[] = "Provider class '{$providerClass}' could not be autoloaded by PHP.";
        } else {
            $reflection = new \ReflectionClass($providerClass);
            $loadedFile = realpath((string) $reflection->getFileName());

            if ($loadedFile === false) {
                $failures[] = "Could not resolve file path for loaded provider '{$providerClass}'.";
            } elseif (
                $targetFolderReal !== false
                && strpos($loadedFile, $targetFolderReal . DIRECTORY_SEPARATOR) !== 0
            ) {
                $failures[] = "PHP loaded '{$providerClass}' from '{$loadedFile}', outside '{$targetFolderReal}'.";
            }

            if (!isset($loadedProviders[$providerClass])) {
                $failures[] = "Provider '{$providerClass}' was not booted by FreeScout.";
            }
        }
    }
}

$publicLink = $freescoutDir . '/public/modules/' . $alias;
if (!is_link($publicLink)) {
    $failures[] = "Expected symlink at {$publicLink}, but it is missing or not a symlink.";
} else {
    $publicTarget = realpath($publicLink);
    if ($publicTarget === false || !is_dir($publicTarget)) {
        $rawTarget = (string) readlink($publicLink);
        $failures[] = "Symlink {$publicLink} -> {$rawTarget} does not point to an existing directory.";
    } elseif (
        $targetFolderReal !== false
        && strpos($publicTarget, $targetFolderReal . DIRECTORY_SEPARATOR) !== 0
    ) {
        $failures[] = "Symlink {$publicLink} points to '{$publicTarget}', outside '{$targetFolderReal}'.";
    }
}

if ($checkSelf) {
    $selfModule = \Module::findByAlias('modulemanager');
    if ($selfModule === null) {
        $failures[] = "ModuleManager itself was not found by \\Module::findByAlias('modulemanager').";
    } else {
        if (!$selfModule->active() || !$selfModule->enabled()) {
            $failures[] = 'ModuleManager itself is not active/enabled.';
        }

        $selfPathReal = realpath((string) $selfModule->getPath());
        $selfProviders = $selfModule->get('providers');
        if (!is_array($selfProviders) || empty($selfProviders) || !is_string($selfProviders[0])) {
            $failures[] = 'ModuleManager does not declare a provider class.';
        } else {
            $selfProvider = $selfProviders[0];
            if (!isset($loadedProviders[$selfProvider])) {
                $failures[] = "ModuleManager provider '{$selfProvider}' was not booted.";
            } elseif (class_exists($selfProvider)) {
                $selfFile = realpath((string) (new \ReflectionClass($selfProvider))->getFileName());
                if (
                    $selfPathReal !== false
                    && $selfFile !== false
                    && strpos($selfFile, $selfPathReal . DIRECTORY_SEPARATOR) !== 0
                ) {
                    $failures[] = "ModuleManager provider loaded from '{$selfFile}', outside '{$selfPathReal}'.";
                }
            }
        }
    }

    $selfLink = $freescoutDir . '/public/modules/modulemanager';
    if (!is_link($selfLink) || realpath($selfLink) === false || !is_dir((string) realpath($selfLink))) {
        $failures[] = "ModuleManager public symlink {$selfLink} is missing or broken.";
    }
}

if (!empty($failures)) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "[ASSERTION FAILED] {$failure}\n");
    }
    exit(1);
}

$providerLoadedFrom = '';
if (isset($providerClass) && class_exists($providerClass)) {
    $providerLoadedFrom = (string) realpath((string) (new \ReflectionClass($providerClass))->getFileName());
}

fwrite(STDOUT, "Verified module '{$alias}':\n");
fwrite(STDOUT, "  folder: {$targetFolderReal}\n");
fwrite(STDOUT, "  version: {$expectedVersion}\n");
fwrite(STDOUT, "  active: yes\n");
fwrite(STDOUT, "  provider loaded from: {$providerLoadedFrom}\n");
fwrite(STDOUT, '  public symlink: ' . (string) realpath($publicLink) . "\n");
if ($checkSelf) {
    fwrite(STDOUT, "  modulemanager self-check: active and booted\n");
}

exit(0);

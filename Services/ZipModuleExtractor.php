<?php

namespace Modules\ModuleManager\Services;

use Modules\ModuleManager\Services\Support\InstallResult;
use Modules\ModuleManager\Services\Support\SavedRepo;

class ZipModuleExtractor
{
    /**
     * Ceiling on the total uncompressed size (bytes) of every entry in a
     * module ZIP. A small, highly-compressed archive can otherwise
     * decompress to something enormous (a "zip bomb"), exhausting disk
     * space. Set well above the controller's 50MB upload cap, since a
     * legitimate module with a vendor/ directory of dependencies can
     * reasonably uncompress to more than its compressed upload size, but
     * still low enough to catch an actual high-ratio compression bomb.
     *
     * This is enforced twice: once cheaply pre-extraction via
     * sumUncompressedSize() (which trusts the ZIP's own central-directory
     * metadata and is a fast-path rejection for the common,
     * non-adversarial case), and again authoritatively post-extraction via
     * sumExtractedSize() (which measures real bytes written to disk,
     * because central-directory metadata can be forged — see
     * sumUncompressedSize()'s docblock).
     */
    public const MAX_UNCOMPRESSED_BYTES = 500 * 1024 * 1024; // 500MB

    /**
     * Ceiling on the number of entries in a module ZIP. A legitimate module
     * (code, assets, a vendor/ directory of dependencies) reasonably has at
     * most a few thousand files. Nothing about the byte-size checks bounds
     * *how many* entries make up that byte count, so a ZIP packed with
     * millions of tiny or empty entries can pass those checks trivially
     * while still exhausting inodes, disk space (each entry costs at least
     * one filesystem block), or extraction time. Checked before extraction
     * alongside the traversal/symlink/size checks.
     */
    public const MAX_ENTRY_COUNT = 5000;

    /**
     * POSIX S_IFMT: the bit-mask that isolates the file-type bits from a
     * Unix file mode (which packs permission bits and type bits together).
     */
    private const UNIX_FILE_TYPE_MASK = 0170000;

    /**
     * POSIX S_IFLNK: the file-type value — once isolated via
     * UNIX_FILE_TYPE_MASK — that identifies a symbolic link.
     */
    private const UNIX_SYMLINK_TYPE = 0120000;

    /** This module's own folder; a ZIP may never install into it. */
    private const OWN_FOLDER = 'ModuleManager';

    private string $modulesDir;

    private ModuleLocator $locator;

    public function __construct(string $modulesDir)
    {
        $this->modulesDir = $modulesDir;
        $this->locator = new ModuleLocator($modulesDir);
    }

    /**
     * Extracts a module ZIP into Modules/<folder core expects>.
     *
     * Without $repo (a plain upload) nothing may be replaced: if the module
     * or its folder is already present the install fails. With $repo (an
     * Install or Update of a saved repository) an existing copy is replaced
     * in place, but only when this saved repo installed it, see
     * planDestination().
     */
    public function extract(string $zipPath, ?SavedRepo $repo = null): InstallResult
    {
        $zip = new \ZipArchive();

        if ($zip->open($zipPath) !== true) {
            return InstallResult::fail('Could not open ZIP archive.');
        }

        // These are populated during validation below and consumed after
        // the try/finally block (for the atomic rename), once the ZipArchive
        // handle has been closed. PHP keeps variables assigned inside a
        // try block alive in the enclosing function scope after the block
        // exits, so this is safe as long as every early return happens
        // before a variable is relied upon.
        $topFolder = null;
        $moduleInfo = null;
        $stagingDir = null;
        $destination = null;
        $plan = null;

        try {
            if ($zip->numFiles > self::MAX_ENTRY_COUNT) {
                return InstallResult::fail(
                    'ZIP archive has too many entries (over ' . self::MAX_ENTRY_COUNT . '); refusing to extract.'
                );
            }

            $topFolder = $this->findSingleTopLevelFolder($zip);
            if ($topFolder === null) {
                return InstallResult::fail('ZIP must contain exactly one top-level folder.');
            }

            $traversalEntry = $this->findPathTraversalEntry($zip);
            if ($traversalEntry !== null) {
                return InstallResult::fail("Unsafe path in ZIP entry: {$traversalEntry}");
            }

            $symlinkEntry = $this->findSymlinkEntry($zip);
            if ($symlinkEntry !== null) {
                return InstallResult::fail("Unsafe ZIP entry: '{$symlinkEntry}' is a symlink, which is not allowed.");
            }

            $totalUncompressedSize = $this->sumUncompressedSize($zip);
            if ($totalUncompressedSize > self::MAX_UNCOMPRESSED_BYTES) {
                return InstallResult::fail(
                    'ZIP archive is too large when uncompressed (over ' . self::MAX_UNCOMPRESSED_BYTES . ' bytes); refusing to extract.'
                );
            }

            $moduleInfo = $this->readModuleJson($zip, $topFolder);
            if ($moduleInfo === null) {
                return InstallResult::fail("ZIP is missing a valid {$topFolder}/module.json with 'name' and 'alias'.");
            }

            $folder = ModuleLocator::expectedFolder($moduleInfo['manifest']) ?? $topFolder;
            $plan = $this->planDestination($folder, $moduleInfo['alias'], $repo);
            if (is_string($plan)) {
                return InstallResult::fail($plan);
            }
            $destination = $this->modulesDir . '/' . $folder;

            $stagingDir = $this->modulesDir . '/.staging-' . bin2hex(random_bytes(8));
            if (!mkdir($stagingDir, 0777, true)) {
                return InstallResult::fail('Could not create a staging directory for extraction.');
            }

            $extracted = $zip->extractTo($stagingDir);

            if (!$extracted) {
                $this->removeDirectory($stagingDir);

                return InstallResult::fail('Could not extract ZIP archive.');
            }
        } finally {
            // Runs on every path out of the try block above — normal
            // fallthrough, an early return, or an uncaught exception — so
            // the ZipArchive handle is closed exactly once no matter which
            // validation step failed, without repeating close() calls at
            // each return site.
            $zip->close();
        }

        // The ZIP handle is closed from here on; everything below is pure
        // filesystem work using the values captured above.
        $stagedModuleDir = $stagingDir . '/' . $topFolder;
        if (!is_dir($stagedModuleDir)) {
            $this->removeDirectory($stagingDir);

            return InstallResult::fail('Could not extract ZIP archive.');
        }

        // Authoritative post-extraction size check. sumUncompressedSize()
        // above only rejects the common, non-adversarial case: it trusts
        // the "uncompressed size" field the ZIP itself declares in its
        // central directory, which is attacker-controlled metadata, not a
        // verified fact. A hand-crafted archive can declare a tiny size
        // there while its DEFLATE stream actually decompresses to
        // something enormous; extractTo() above writes that real, larger
        // size to disk regardless of what the header claimed. PHP's
        // ZipArchive exposes no byte-limited/streaming extraction API that
        // would let us bound this proactively mid-extraction, so the only
        // way to catch a forged-header bomb is to measure what actually
        // landed on disk afterward and delete it if it's too big. This
        // means a real bomb causes a brief disk-usage spike before cleanup
        // rather than being stopped before a single byte is written — an
        // acceptable tradeoff given there's no proactive alternative.
        $actualExtractedSize = $this->sumExtractedSize($stagingDir);
        if ($actualExtractedSize > self::MAX_UNCOMPRESSED_BYTES) {
            $this->removeDirectory($stagingDir);

            return InstallResult::fail(
                'Extracted ZIP contents are too large (over ' . self::MAX_UNCOMPRESSED_BYTES . ' bytes); refusing to install.'
            );
        }

        if ($plan['replace']) {
            // Move the old copy aside to a dot-prefixed folder (core's
            // Modules/*/module.json glob skips those), move the new one in,
            // and put the old one back if that fails. At no point on a
            // failure path is the module missing.
            $backup = $this->modulesDir . '/.backup-' . bin2hex(random_bytes(8));
            if (!$this->move($destination, $backup)) {
                $this->removeDirectory($stagingDir);

                return InstallResult::fail("Could not move the installed '{$folder}' module aside; nothing was changed.");
            }

            if (!$this->move($stagedModuleDir, $destination)) {
                $restored = $this->move($backup, $destination);
                $this->removeDirectory($stagingDir);

                return InstallResult::fail(
                    $restored
                        ? "Could not put the new '{$folder}' module in place; the installed version was kept."
                        : "Could not put the new '{$folder}' module in place and could not restore the old one; it is in '" . basename($backup) . "'."
                );
            }

            $this->removeDirectory($backup);
        } elseif (!$this->move($stagedModuleDir, $destination)) {
            // rename() fails if a same-named directory was concurrently
            // created at the destination, turning a race between two
            // simultaneous installs into a clean failure.
            $this->removeDirectory($stagingDir);

            return InstallResult::fail("A module folder named '{$folder}' already exists.");
        }

        $this->removeDirectory($stagingDir);

        // Duplicates left by earlier versions of this module (which
        // installed into "<repo>-<ref>" folders). Only folders that planDestination()
        // vetted as ours are ever removed.
        foreach ($plan['duplicates'] as $duplicate) {
            $this->removeDirectory($this->modulesDir . '/' . $duplicate);
        }

        return InstallResult::ok($moduleInfo['alias'], $moduleInfo['name'], $folder);
    }

    /**
     * Decides where the module goes and what, if anything, it replaces.
     * Returns an error message, or ['replace' => bool, 'duplicates' => string[]].
     *
     * @return string|array{replace: bool, duplicates: string[]}
     */
    private function planDestination(string $folder, string $alias, ?SavedRepo $repo)
    {
        if (strcasecmp($folder, self::OWN_FOLDER) === 0) {
            return "A ZIP cannot be installed into the '" . self::OWN_FOLDER . "' folder.";
        }

        $existing = $this->locator->foldersForAlias($alias);
        $destinationTaken = file_exists($this->modulesDir . '/' . $folder) || is_link($this->modulesDir . '/' . $folder);

        if ($repo === null) {
            if ($existing !== []) {
                return "A module with alias '{$alias}' is already installed (folder '{$existing[0]}').";
            }
            if ($destinationTaken) {
                return "A module folder named '{$folder}' already exists.";
            }

            return ['replace' => false, 'duplicates' => []];
        }

        if ($repo->installedAlias !== null && $repo->installedAlias !== $alias) {
            return "This ZIP is module '{$alias}' but this repository installed '{$repo->installedAlias}'; refusing to replace it.";
        }

        if ($existing === []) {
            if ($destinationTaken) {
                return "A module folder named '{$folder}' already exists and does not belong to module '{$alias}'.";
            }

            return ['replace' => false, 'duplicates' => []];
        }

        if ($repo->installedAlias === null) {
            return "Module '{$alias}' is already installed (folder '{$existing[0]}') but not through this repository; refusing to overwrite it.";
        }

        $ownPrefix = $repo->repo . '-';
        $duplicates = [];
        foreach ($existing as $name) {
            if ($name === $folder) {
                continue;
            }
            if (strncasecmp($name, $ownPrefix, strlen($ownPrefix)) !== 0) {
                return "Module '{$alias}' is also installed in folder '{$name}', which this repository did not create; remove it manually and try again.";
            }
            $duplicates[] = $name;
        }

        $replace = in_array($folder, $existing, true);
        if (!$replace && $destinationTaken) {
            return "A module folder named '{$folder}' already exists and does not belong to module '{$alias}'.";
        }

        return ['replace' => $replace, 'duplicates' => $duplicates];
    }

    /**
     * Single seam for moving a directory so tests can inject a failure.
     */
    protected function move(string $from, string $to): bool
    {
        return @rename($from, $to);
    }

    private function findSingleTopLevelFolder(\ZipArchive $zip): ?string
    {
        $top = null;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false || $name === '') {
                continue;
            }

            $firstSegment = explode('/', $name)[0];
            if ($firstSegment === '') {
                continue;
            }

            if ($top === null) {
                $top = $firstSegment;
            } elseif ($top !== $firstSegment) {
                return null;
            }
        }

        return $top;
    }

    private function findPathTraversalEntry(\ZipArchive $zip): ?string
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                continue;
            }

            if ($this->isUnsafePath($name)) {
                return $name;
            }
        }

        return null;
    }

    private function isUnsafePath(string $name): bool
    {
        if (strpos($name, '/') === 0 || strpos($name, "\\") !== false) {
            return true;
        }

        foreach (explode('/', $name) as $segment) {
            if ($segment === '..') {
                return true;
            }
        }

        return false;
    }

    /**
     * Detects ZIP entries that carry a Unix "symlink" file-type mode in
     * their external file attributes. ZipArchive::extractTo() extracts
     * entries by name, but a name that passes the traversal checks can
     * still be paired with symlink attributes; if that symlink were ever
     * materialized on disk (directly by extraction, or by a different
     * unzip implementation reading this same archive) and pointed outside
     * modulesDir, a later entry written "through" it could escape the
     * intended destination even though every entry NAME was safe. Reject
     * any such entry outright.
     */
    private function findSymlinkEntry(\ZipArchive $zip): ?string
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $opsys = 0;
            $attr = 0;

            if (!$zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                continue;
            }

            if ($opsys !== \ZipArchive::OPSYS_UNIX) {
                continue;
            }

            $mode = ($attr >> 16) & 0xFFFF;
            $fileType = $mode & self::UNIX_FILE_TYPE_MASK;

            if ($fileType === self::UNIX_SYMLINK_TYPE) {
                $name = $zip->getNameIndex($i);
                return $name !== false ? $name : "entry #{$i}";
            }
        }

        return null;
    }

    /**
     * Sums the uncompressed size of every entry as reported by the ZIP's
     * own metadata (statIndex), without extracting anything. This is a
     * cheap, fast-path rejection for the common, non-adversarial case —
     * but the "size" statIndex() reports comes straight from the archive's
     * own central directory headers, which are just bytes the archive's
     * creator wrote and fully controls. A hand-crafted ZIP can declare a
     * tiny size here while its actual DEFLATE stream decompresses to
     * something far larger, so this check alone must never be relied on
     * to bound disk usage. See extract()'s post-extraction
     * sumExtractedSize() call for the authoritative check against real
     * bytes written to disk.
     */
    private function sumUncompressedSize(\ZipArchive $zip): int
    {
        $total = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false || !isset($stat['size'])) {
                continue;
            }

            $total += $stat['size'];
        }

        return $total;
    }

    /**
     * Sums the real, on-disk size of every regular file under $dir by
     * walking the actual filesystem — as opposed to sumUncompressedSize(),
     * which sums numbers the ZIP claims about itself. This is the
     * authoritative check: it reflects exactly what extraction wrote,
     * regardless of what the archive's central directory said it would
     * write.
     */
    private function sumExtractedSize(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        $total = 0;

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($items as $item) {
            if ($item->isFile() && !$item->isLink()) {
                $total += $item->getSize();
            }
        }

        return $total;
    }

    private function readModuleJson(\ZipArchive $zip, string $topFolder): ?array
    {
        $contents = $zip->getFromName($topFolder . '/module.json');
        if ($contents === false) {
            return null;
        }

        $data = json_decode($contents, true);
        if (!is_array($data) || empty($data['name']) || empty($data['alias'])) {
            return null;
        }

        return [
            'name' => (string) $data['name'],
            'alias' => (string) $data['alias'],
            'manifest' => $data,
        ];
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }
}

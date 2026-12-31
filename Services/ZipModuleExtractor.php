<?php

namespace Modules\ModuleManager\Services;

use Modules\ModuleManager\Services\Support\InstallResult;
use Modules\ModuleManager\Services\Support\InstallContext;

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

    private string $modulesDir;

    private ModuleLocator $locator;

    private InstallPlanner $planner;

    public function __construct(string $modulesDir)
    {
        $this->modulesDir = $modulesDir;
        $this->locator = new ModuleLocator($modulesDir);
        $this->planner = new InstallPlanner($modulesDir, $this->locator);
    }

    /**
     * Extracts a module ZIP into Modules/<folder core expects>.
     *
     * Without $context (a plain upload) nothing may be replaced: if the
     * module or its folder is already present the install fails. With
     * $context (an Install or Update of a saved repository) an existing copy
     * is replaced in place, but only when that saved repo installed it; see
     * InstallPlanner.
     */
    public function extract(string $zipPath, ?InstallContext $context = null): InstallResult
    {
        $zip = new \ZipArchive();

        if ($zip->open($zipPath) !== true) {
            return InstallResult::fail('Could not open ZIP archive.');
        }

        try {
            $staged = $this->validateAndStage($zip, $context);
        } finally {
            // Runs on every path out of validateAndStage(), including an
            // uncaught exception, so the handle is closed exactly once.
            $zip->close();
        }

        if (is_string($staged)) {
            return InstallResult::fail($staged);
        }

        $backup = null;
        $error = $this->install($staged, $backup);
        if ($error !== null) {
            return InstallResult::fail($error);
        }

        $result = InstallResult::ok($staged['info']['alias'], $staged['info']['name'], $staged['folder']);
        $result->warnings = $this->cleanUp($staged, $backup);

        return $result;
    }

    /**
     * Runs every pre-extraction safety check, plans the destination and
     * extracts into a staging directory. Returns an error message, or the
     * data install() needs.
     *
     * @return string|array
     */
    private function validateAndStage(\ZipArchive $zip, ?InstallContext $context)
    {
        $error = $this->checkArchive($zip);
        if ($error !== null) {
            return $error;
        }

        $topFolder = $this->findSingleTopLevelFolder($zip);

        $info = $this->readModuleJson($zip, $topFolder);
        if ($info === null) {
            return "ZIP is missing a valid {$topFolder}/module.json with 'name' and 'alias'.";
        }

        $folder = $this->locator->expectedFolder($info['manifest']) ?? $topFolder;
        $plan = $this->planner->plan($folder, $info['alias'], $context);
        if ($plan['error'] !== null) {
            return $plan['error'];
        }

        $stagingDir = $this->modulesDir . '/.staging-' . bin2hex(random_bytes(8));
        if (!mkdir($stagingDir, 0777, true)) {
            return 'Could not create a staging directory for extraction.';
        }

        if (!$zip->extractTo($stagingDir)) {
            $this->removeDirectory($stagingDir);

            return 'Could not extract ZIP archive.';
        }

        return [
            'info' => $info,
            'folder' => $folder,
            'plan' => $plan,
            'stagingDir' => $stagingDir,
            'stagedModuleDir' => $stagingDir . '/' . $topFolder,
        ];
    }

    /**
     * The ZIP-level safety checks, in the order they have always run.
     */
    private function checkArchive(\ZipArchive $zip): ?string
    {
        if ($zip->numFiles > self::MAX_ENTRY_COUNT) {
            return 'ZIP archive has too many entries (over ' . self::MAX_ENTRY_COUNT . '); refusing to extract.';
        }

        if ($this->findSingleTopLevelFolder($zip) === null) {
            return 'ZIP must contain exactly one top-level folder.';
        }

        $traversalEntry = $this->findPathTraversalEntry($zip);
        if ($traversalEntry !== null) {
            return "Unsafe path in ZIP entry: {$traversalEntry}";
        }

        $symlinkEntry = $this->findSymlinkEntry($zip);
        if ($symlinkEntry !== null) {
            return "Unsafe ZIP entry: '{$symlinkEntry}' is a symlink, which is not allowed.";
        }

        if ($this->sumUncompressedSize($zip) > self::MAX_UNCOMPRESSED_BYTES) {
            return 'ZIP archive is too large when uncompressed (over ' . self::MAX_UNCOMPRESSED_BYTES
                . ' bytes); refusing to extract.';
        }

        return null;
    }

    /**
     * Post-extraction checks, then moves the staged module into place.
     * Returns an error message or null on success. Whatever happens, the
     * staging directory is gone afterwards.
     */
    private function install(array $staged, ?string &$backup): ?string
    {
        $stagingDir = $staged['stagingDir'];
        $error = $this->checkStaged($staged);

        if ($error === null) {
            $destination = $this->modulesDir . '/' . $staged['folder'];
            $error = $staged['plan']['replace']
                ? $this->replaceInPlace($staged['stagedModuleDir'], $destination, $staged['folder'], $backup)
                : $this->moveIn($staged['stagedModuleDir'], $destination, $staged['folder']);
        }

        $this->removeDirectory($stagingDir);

        return $error;
    }

    private function checkStaged(array $staged): ?string
    {
        if (!is_dir($staged['stagedModuleDir'])) {
            return 'Could not extract ZIP archive.';
        }

        // Authoritative post-extraction size check. sumUncompressedSize()
        // only rejects the common, non-adversarial case: it trusts the
        // "uncompressed size" the ZIP itself declares, which is
        // attacker-controlled. A forged header can claim a tiny size while
        // the DEFLATE stream decompresses to something enormous. ZipArchive
        // has no byte-limited extraction, so the only way to catch that is
        // to measure what actually landed on disk and delete it if too big.
        if ($this->sumExtractedSize($staged['stagingDir']) > self::MAX_UNCOMPRESSED_BYTES) {
            return 'Extracted ZIP contents are too large (over ' . self::MAX_UNCOMPRESSED_BYTES
                . ' bytes); refusing to install.';
        }

        return null;
    }

    private function moveIn(string $from, string $destination, string $folder): ?string
    {
        // rename() fails if a same-named directory was concurrently created
        // at the destination, turning a race between two simultaneous
        // installs into a clean failure.
        return $this->move($from, $destination) ? null : "A module folder named '{$folder}' already exists.";
    }

    /**
     * Moves the old copy aside to a dot-prefixed folder (core's
     * Modules/<star>/module.json glob skips those), moves the new one in and
     * puts the old one back if that fails. On every failure path the module
     * is still there. The backup is removed later by cleanUp().
     */
    private function replaceInPlace(string $from, string $destination, string $folder, ?string &$backup): ?string
    {
        $backup = $this->modulesDir . '/.backup-' . bin2hex(random_bytes(8));
        if (!$this->move($destination, $backup)) {
            $backup = null;

            return "Could not move the installed '{$folder}' module aside; nothing was changed.";
        }

        if ($this->move($from, $destination)) {
            return null;
        }

        if ($this->move($backup, $destination)) {
            $backup = null;

            return "Could not put the new '{$folder}' module in place; the installed version was kept.";
        }

        // Leave the backup alone: it is now the only copy of the old module.
        $kept = basename($backup);
        $backup = null;

        return "Could not put the new '{$folder}' module in place and could not restore the old one; "
            . "it is in '{$kept}'.";
    }

    /**
     * Best-effort removal of the old copy's backup and of vetted duplicates
     * once the new module is in place. A failure here must never fail the
     * install, so each folder that could not be removed is reported back as
     * a warning instead.
     *
     * @return string[]
     */
    private function cleanUp(array $staged, ?string $backup): array
    {
        $targets = [];
        if ($backup !== null) {
            $targets[] = $backup;
        }
        foreach ($staged['plan']['duplicates'] as $duplicate) {
            $targets[] = $this->modulesDir . '/' . $duplicate;
        }

        $warnings = [];
        foreach ($targets as $target) {
            if (!$this->tryRemove($target)) {
                $warnings[] = "Could not remove leftover folder '" . basename($target) . "'.";
            }
        }

        return $warnings;
    }

    private function tryRemove(string $dir): bool
    {
        try {
            $this->removeDirectory($dir);
        } catch (\Throwable $e) {
            return false;
        }

        return !file_exists($dir);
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

    protected function removeDirectory(string $dir): void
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

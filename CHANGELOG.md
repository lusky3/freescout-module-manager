# Changelog

All notable changes to this project are documented here. Format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versioning follows
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Optional GitHub token on the settings page (admins only) for private
  repos and a higher API rate limit. It is stored encrypted, never sent back
  to the browser, and sent only to `api.github.com`, not to the
  `codeload.github.com` download redirect. With a token, archives are
  fetched from the API zipball endpoint, and leftover `{owner}-{repo}-{SHA}`
  folders (exact name, 7 or 40 hex characters) are cleaned up on update. Clear messages cover a rejected token,
  a repo the token cannot see, a blocking organization and the rate limit.
- Real-FreeScout integration CI workflow and local test scripts covering
  install, activation, update check, and in-place update on the newest
  FreeScout release, 1.8.239 and 1.8.231. With a GitHub token in the
  environment it saves the token through the settings form and checks that
  it never appears in the page or the logs.

### Fixed

- Install and Update no longer delete another repository's module folder.
  Leftover folders holding the same alias are removed only when their whole
  name is one that this module's own Install or Update can have created for
  the saved repo (`{repo}-{ref}` as GitHub names the archive folder,
  `{repo}-{full commit SHA}`, or the recorded folder). Any other folder, such
  as `foo-pro-main` next to a saved `acme/foo`, is refused before anything on
  disk changes, and the message names it and says to remove it by hand.
- A module left in two folders by v1.3.x no longer shows "Up to date" without
  an Update button. The settings page now shows Update plus one notice,
  "More than one copy found", that lists every folder holding the module.
  Update keeps one copy and removes leftovers this repository created. If it
  cannot do that safely, it changes nothing and says why.
- A folder name or module namespace that ends in a line break is no longer
  treated as valid. Its check now matches the whole value, so such a folder
  is not deleted as a leftover and such a name in a ZIP is not used as a path.
- Updating an activated module now works. Modules are installed into the
  folder FreeScout expects (from the first provider in `module.json`)
  instead of `Modules/{repo}-{ref}`, so FreeScout no longer renames the
  folder on activation and the saved folder name no longer goes stale.
- The "Installed as" badge and the Update button are found by module alias
  on disk, so they come back for modules installed by earlier versions.
- Update and re-Install replace the module in place with a rollback if the
  swap fails, instead of creating a second folder with the same module
  name. Duplicate `{repo}-...` folders left by earlier versions are removed
  after a successful update.
- Updating an active module runs `freescout:module-install` (migrations and
  public symlink) as FreeScout's own updater does, and reports a failure
  instead of plain success.
- A ZIP can no longer overwrite a module this saved repository did not
  install, replace `Modules/ModuleManager`, or update a module under a
  different alias.

### Changed

- Re-reviewed all 27 catalog entries, added commit SHAs, and removed ten.

## [1.3.3] - 2026-09-05

### Added

- Added `lusky3/freescout-quiet-autoclosed` to the module catalog (27
  entries now): suppresses the "new conversation" notification for tickets
  an automatic Workflow has already closed.

### Changed

- Tightened prose in README.md, SECURITY.md, and the catalog's review
  notes for clarity; no functional changes.

## [1.3.2] - 2026-09-04

### Fixed

- Added a real icon for the Modules page, served from this module's own
  `Public/` directory. Without it, `module.json` had no `img` field and
  FreeScout core fell back to a generic default icon.
- Fixed the "View details" link on the Modules page and the "new version
  available" banner. Without a `detailsUrl` in `module.json`, that link
  rendered as a relative `?changelog=1` href, which just reopened the
  current page instead of going anywhere. It now points to this repo's
  GitHub Releases page.

## [1.3.1] - 2026-09-04

### Security

- Bumped `guzzlehttp/guzzle` 8.0.0 → 8.1.0, fixing two CVEs in 8.0.x: a
  noncanonical-host check bypass (CVE-2026-69246, high) and a noncanonical
  cookie-domain scope leak (CVE-2026-69245, medium).
- Bumped `squizlabs/php_codesniffer` (dev-only) 4.0.1 → 4.0.4, fixing a
  command-injection CVE in its Git/Hg/Svn blame reports (CVE-2026-67434,
  high). This project doesn't use those reports, so it wasn't exploitable
  here, but the dependency is patched regardless.

## [1.3.0] - 2026-08-14

### Added

- Per-repo update checking: every saved GitHub repo gets a "Check for
  Updates" and "Update" button, looking for a tagged release first and
  falling back to a `stable` branch or the saved ref.
- Module catalog expanded from 4 to 26 reviewed community modules.

## [1.2.0] - 2026-07-24

### Added

- Self-update via FreeScout's own native module-update mechanism —
  `module.json` declares `latestVersionUrl`/`latestVersionZipUrl`, and
  FreeScout core checks and applies updates on its own.

## [1.1.0] - 2026-07-23

### Added

- Module catalog: a curated, safety-reviewed list of community modules
  installable with one click from the settings page.
- Add a repo by pasting its GitHub URL, instead of typing owner/repo/ref by
  hand.

### Fixed

- Flaky real-network test for the GitHub download size cap.
- Several findings from a multi-agent review pass.

## [1.0.0] - 2026-07-22

### Added

- Initial release: install FreeScout modules from a GitHub repo ref or an
  uploaded ZIP, through a settings page with a saved-repo list.
- ZIP extraction hardened against Zip-Slip, path traversal, and symlink
  escapes before any file is written to disk.
- One verified example repo seeded on first run.

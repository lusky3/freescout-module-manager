# FreeScout Module Manager

Installs FreeScout modules from a GitHub repo or an uploaded ZIP. No telemetry, no phone-home license checks, no third-party backend in the middle.

## How it stays safe

This module makes network calls to GitHub, and only to GitHub, for a repo you added yourself: a GET to `api.github.com/repos/{owner}/{repo}` when you add a repo by pasting its URL, a GET to `github.com/{owner}/{repo}/archive/{ref}.zip` when you install or update it (or `api.github.com/repos/{owner}/{repo}/zipball/{ref}` if you saved a GitHub token), and, only when you click "Check for Updates" or "Update" for a saved repo, up to three more GETs to `api.github.com` to find its latest release, look for a `stable` branch, and read a commit's SHA. None of that runs automatically; it's a network call exactly when you ask for one, for the specific repo you're asking about. One more, different in kind from the rest: FreeScout's own core checks every installed module's `module.json` for update info on every visit to its Modules page, and this module declares that info (pointing at this repo's GitHub Releases) so it shows up there too. That check runs automatically, not on a click, because FreeScout core controls it, not this module's code. Nothing routes through a server this project doesn't control. Every ZIP, whether it came from GitHub or a direct upload, gets checked for path traversal and a valid `module.json` before a single file is written to disk. MIT licensed.

## Requirements

PHP 8.2+. FreeScout's own docs warn against 8.1 specifically and recommend 8.2 or newer, so that's the target here too. PHP 7.4 also works, since the code is deliberately written to that older syntax; both versions run in CI.

One gotcha that has nothing to do with this module: if you're setting up FreeScout core itself, always run `composer install --ignore-platform-reqs`. Skip the flag and composer chokes on version constraints nobody actually needs enforced. Even with the flag, core's own `composer install` still fails: an unrelated packaging bug in `rap2hpoutre/laravel-log-viewer` ships an archive missing the `src/controllers` directory its own `composer.json` points at. FreeScout ships a pre-built `vendor/` for exactly this reason, so most real installs never run `composer install` on core at all. That pre-built vendor boots fine under both 7.4 and 8.2.

## Installing it

Clone this repo into `Modules/ModuleManager` inside your FreeScout install, then run:

```bash
php artisan module:enable "FreeScout Module Manager"
```

Enable by name, not folder; that's how nwidart-modules resolves it here. Then go to Settings → Module Manager.

## Using it

Paste a GitHub URL under "Add a Repository" and the owner, repo, branch, and name get filled in automatically from GitHub's API. That's the fast path for a public repo. Prefer typing the four fields by hand instead? Use the "Or add manually" form below it, which is also the way in for anything the URL parser doesn't recognize. Private repos need a GitHub token (see below). Either way, hit Install on the saved row once it's added. Or skip GitHub entirely and upload a ZIP directly. Whichever path you take, the module lands in the folder FreeScout expects, `Modules/<Name>`, where `<Name>` is the segment after `Modules\` in the first provider of its `module.json` (for example `Modules\QuietAutoClosed\...` goes to `Modules/QuietAutoClosed`; if that is missing or not a plain PHP identifier, the ZIP's own folder name is used). You still need to enable it from FreeScout's own Modules page afterward. Install and Update of a saved repository replace an installed copy in place, but only one this saved repository installed, and an Update of an active module also runs FreeScout's module install step (migrations and the public symlink). An uploaded ZIP never replaces an installed module.

`Resources/default-repos.json` ships with one entry, `nielspeen/AiAssistant`, as an example. Look at it before installing, and look at anything else you add too. This tool checks that a ZIP is safe to extract. It doesn't check whether the code inside it is safe to run.

Every saved row also gets a Check for Updates button. It looks for a tagged release first; if the repo doesn't publish one, it falls back to a branch instead: `stable` if the repo has one, otherwise whatever branch or tag you already saved it with. Checking and updating are both a single click, both manual, and both scoped to the one row you clicked; nothing checks in the background, and updating one saved repo never touches another.

## Private repos and higher rate limits (optional GitHub token)

Without a token, only public repositories work, and GitHub allows 60 anonymous
API requests an hour, shared by everything on your server's IP address. Under
"GitHub access" on the settings page, admins can save a token to install private
repos and raise that limit. With no token, everything behaves as before.

To create a token:

1. On GitHub, go to Settings, Developer settings, Personal access tokens,
   Fine-grained tokens, Generate new token.
2. Set the resource owner to the account or organization that owns the module
   repos. An organization may need to allow fine-grained tokens first.
3. Under "Repository access", choose "Only select repositories" and pick just
   the repos you want to install.
4. Under "Repository permissions", set **Contents** to **Read-only**. Metadata
   (read-only) is added automatically. Grant nothing else.
5. Set an expiry, generate the token, and paste it into the settings page.

How the token is handled:

- It is stored encrypted with FreeScout's application key and is never sent back
  to the browser. The page only shows that one is set. Leave the field empty to
  keep the current token, or paste a new one to replace it. "Remove token"
  deletes it.
- If the application key changes, the saved token can no longer be decrypted. It
  is then ignored (requests go out anonymously) and the page says so. Save a new
  token or remove the old one.
- It is sent only to `https://api.github.com`. The download redirects to
  `codeload.github.com`, and the token is not sent there.
- With a token, archives come from GitHub's API zipball endpoint. A rejected or
  expired token, a repo the token cannot see, an organization that blocks the
  token, and rate limiting each get their own message. A rejected token is never
  retried without it.

## Module catalog

The settings page also shows a catalog of pre-checked community modules you can add with one click instead of typing a URL or filling in four fields. Each entry was briefly reviewed for obvious red flags (obfuscated code, hidden network calls, that kind of thing) before being listed. That's not the same as a full audit, and it's not an endorsement. Read the repo yourself before installing anything from it. The catalog disclaimer on the page says the same thing; it's there because it's true, not as boilerplate.

The catalog is a static file (`Resources/catalog.json`) shipped with this module, not a live lookup: adding an entry never talks to any server beyond what's already disclosed above. It's refreshed by re-running the curation workflow in `scripts/curate-catalog.workflow.js` and shipping the result through a normal reviewed PR, the same as any other change to this repo.

### Refreshing the catalog

Run the curation workflow (needs a Claude Code session with the Workflow tool and GitHub MCP access):

```
Workflow({ scriptPath: "scripts/curate-catalog.workflow.js" })
```

It returns a list of newly-found, safety-reviewed candidates. Read every one yourself before adding it.
The workflow's review is the same "brief, not a full audit" check described in the catalog's own
disclaimer, applied by an agent instead of a human, and it can be wrong. For each one you accept: fill
in `reviewed_at` with today's date, add it to `Resources/catalog.json`, and open a PR the normal way.
Never merge a catalog update without reading the diff.

## Self-updating

This module can update itself through FreeScout's own Modules page (`/modules/list`), the same way any third-party module can: `module.json` declares `latestVersionUrl` and `latestVersionZipUrl`, and FreeScout core checks and applies updates on its own; this module doesn't write any of that logic. Two things worth knowing:

- The check runs on every load of that page, automatically, with no caching on FreeScout's side. Every other network call this module makes is one you triggered with a click; this is the one exception, and it's FreeScout core's design, not a choice made here.
- FreeScout core does the actual update download and extraction itself, with no checksum or signature check and no backup of the old version first. That's true for any third-party module using this mechanism; this module can't change how core handles it.

## Development

Unit tests don't need a FreeScout instance:

```bash
composer install
vendor/bin/phpunit --coverage-text
```

For automated integration testing against a real FreeScout instance
(install, activation, update check, and in-place update over real HTTP,
no Docker or root required):

```bash
./scripts/integration/run-local.sh           # newest FreeScout release
./scripts/integration/run-local.sh 1.8.239   # last release before folder rename
./scripts/integration/run-local.sh 1.8.231   # last release with Guzzle 6
```

The script downloads a throwaway static PHP 8.2 binary and embedded
PostgreSQL under `/tmp/fs-testbed` and listens on `127.0.0.1:8099`.
Only one local testbed instance can run on that directory and port at
a time. Set `GITHUB_TOKEN` (or stay logged in with `gh auth login`) so
GitHub API calls avoid the 60/hour anonymous rate limit.

For interactive manual testing in Docker:

```bash
./scripts/setup-dev-env.sh
# then visit http://localhost:8080/install
```

There's no Feature-test suite, on purpose. `composer.json` has no Laravel or Testbench dependency, which is the whole reason the unit suite runs in a couple seconds with zero setup. What's actually worth testing at the controller level is tied to FreeScout itself: the admin check calls `Auth::user()->isAdmin()` on FreeScout's own User model, and the settings page only renders because the service provider hooks into FreeScout's `Eventy` filters. None of that exists in a generic Testbench app, so a Feature test built on one would mostly test a stand-in for FreeScout instead of FreeScout. Admin-gating and the full request flow get checked by hand against the real Docker environment above.

## Security

See `SECURITY.md` for how to report a vulnerability.

## License

MIT. See `LICENSE`.

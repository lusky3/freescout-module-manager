<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\Support\OwnedFolderRules;
use Modules\ModuleManager\Services\Support\SavedRepo;
use PHPUnit\Framework\TestCase;

class OwnedFolderRulesTest extends TestCase
{
    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    private function repo(
        string $repo = 'foo',
        string $ref = 'main',
        ?string $installedFolder = null,
        ?string $latestKnownRef = null,
        ?string $installedCommitSha = null
    ): SavedRepo {
        return new SavedRepo(
            'id1',
            'acme',
            $repo,
            $ref,
            'Foo',
            'foo',
            $installedFolder,
            $installedCommitSha,
            $latestKnownRef
        );
    }

    /** @dataProvider ownedNames */
    public function test_names_our_versions_can_create_are_ours(SavedRepo $repo, string $folder): void
    {
        $this->assertTrue((new OwnedFolderRules())->isOurs($repo, $folder), $folder);
    }

    public function ownedNames(): array
    {
        return [
            'install of a branch' => [$this->repo(), 'foo-main'],
            'repo name in other case' => [$this->repo(), 'Foo-main'],
            'update of a branch: full sha' => [$this->repo(), 'foo-' . self::SHA],
            'full sha, repo in other case' => [$this->repo('Foo'), 'foo-' . self::SHA],
            'tag with v, v dropped by GitHub' => [$this->repo('foo', 'v1.0.1'), 'foo-1.0.1'],
            'tag with v, kept' => [$this->repo('foo', 'v1.0.1'), 'foo-v1.0.1'],
            'tag without v' => [$this->repo('foo', '1.0.1'), 'foo-1.0.1'],
            'branch with slash' => [$this->repo('foo', 'feature/x'), 'foo-feature-x'],
            'update to a release tag' => [$this->repo('foo', 'main', null, 'v2.0.0'), 'foo-2.0.0'],
            'update to a release tag, v kept' => [$this->repo('foo', 'main', null, 'v2.0.0'), 'foo-v2.0.0'],
            'recorded install marker' => [$this->repo('foo', 'main', null, null, 'v1.5'), 'foo-1.5'],
            'recorded folder' => [$this->repo('foo', 'main', 'Whatever'), 'Whatever'],
            'hyphenated repo' => [$this->repo('freescout-thing', 'main'), 'freescout-thing-main'],
        ];
    }

    /** @dataProvider foreignNames */
    public function test_any_other_name_is_not_ours(SavedRepo $repo, string $folder): void
    {
        $this->assertFalse((new OwnedFolderRules())->isOurs($repo, $folder), $folder);
    }

    public function foreignNames(): array
    {
        return [
            'commit folder name with a trailing newline' => [$this->repo(), "foo-" . self::SHA . "\n"],
            'another repo that starts with ours' => [$this->repo(), 'foo-pro-main'],
            '<repo>-<other words>' => [$this->repo(), 'foo-old'],
            'repo name is a prefix of another repo' => [$this->repo('foo', 'main'), 'foobar-main'],
            'other repo, same ref, no hyphen boundary' => [$this->repo('foo', 'main'), 'foomain'],
            'short sha' => [$this->repo(), 'foo-0123456'],
            '<owner>-<repo>-<7 hex> unless recorded' => [$this->repo(), 'acme-foo-0123abc'],
            '<owner>-<repo>-<40 hex> unless recorded' => [$this->repo(), 'acme-foo-' . self::SHA],
            'sha of 39 characters' => [$this->repo(), 'foo-' . substr(self::SHA, 1)],
            'sha of 41 characters' => [$this->repo(), 'foo-' . self::SHA . '0'],
            '40 characters that are not hex' => [$this->repo(), 'foo-' . str_repeat('z', 40)],
            'upper case sha' => [$this->repo(), 'foo-' . strtoupper(self::SHA)],
            'ref in other case' => [$this->repo('foo', 'main'), 'foo-MAIN'],
            'tag of another version' => [$this->repo('foo', 'v1.0.1'), 'foo-1.0.2'],
            'v stripped from a non-version ref' => [$this->repo('foo', 'vnext'), 'foo-next'],
            'slash kept' => [$this->repo('foo', 'feature/x'), 'foo-feature/x'],
            'nothing after the prefix' => [$this->repo(), 'foo-'],
            'other repo, other name entirely' => [$this->repo(), 'Bar'],
            'no recorded folder' => [$this->repo(), 'Foo'],
            'recorded folder is compared whole' => [$this->repo('foo', 'main', 'Foo'), 'Foo2'],
        ];
    }
}

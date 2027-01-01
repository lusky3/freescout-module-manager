<?php

namespace Tests\Unit;

use Modules\ModuleManager\Services\GithubTokenStore;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\FakeOptionStore;
use Tests\Fixtures\FakeTokenCipher;

class GithubTokenStoreTest extends TestCase
{
    private const TOKEN = 'github_pat_DUMMYTOKEN1234567890';

    private function store(): GithubTokenStore
    {
        return new GithubTokenStore(new FakeOptionStore(), new FakeTokenCipher());
    }

    public function test_a_fresh_store_has_no_token(): void
    {
        $store = new GithubTokenStore(new FakeOptionStore(), new FakeTokenCipher());

        $this->assertSame(GithubTokenStore::STATUS_NONE, $store->status());
        $this->assertNull($store->get());
    }

    public function test_the_token_round_trips_and_is_not_stored_in_plain_text(): void
    {
        $options = new FakeOptionStore();
        $store = new GithubTokenStore($options, new FakeTokenCipher());

        $store->set(self::TOKEN);

        $this->assertSame(self::TOKEN, $store->get());
        $this->assertSame(GithubTokenStore::STATUS_SET, $store->status());
        $raw = (string) $options->get(GithubTokenStore::OPTION_KEY);
        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString(self::TOKEN, $raw);
    }

    public function test_clear_removes_the_token(): void
    {
        $store = new GithubTokenStore(new FakeOptionStore(), new FakeTokenCipher());
        $store->set(self::TOKEN);

        $store->clear();

        $this->assertNull($store->get());
        $this->assertSame(GithubTokenStore::STATUS_NONE, $store->status());
    }

    public function test_an_undecryptable_token_counts_as_not_set_and_is_reported(): void
    {
        $options = new FakeOptionStore();
        (new GithubTokenStore($options, new FakeTokenCipher('old-key')))->set(self::TOKEN);

        $store = new GithubTokenStore($options, new FakeTokenCipher('new-key'));

        $this->assertNull($store->get());
        $this->assertSame(GithubTokenStore::STATUS_UNREADABLE, $store->status());
    }

    public function test_an_unreadable_token_can_be_replaced_and_removed(): void
    {
        $options = new FakeOptionStore();
        (new GithubTokenStore($options, new FakeTokenCipher('old-key')))->set(self::TOKEN);
        $store = new GithubTokenStore($options, new FakeTokenCipher('new-key'));

        $store->set('ghp_replacementtoken123');
        $this->assertSame('ghp_replacementtoken123', $store->get());

        $store->clear();
        $this->assertSame(GithubTokenStore::STATUS_NONE, $store->status());
    }

    public function test_clean_trims_surrounding_whitespace(): void
    {
        $this->assertSame(self::TOKEN, $this->store()->clean("  " . self::TOKEN . "\n"));
    }

    /**
     * @dataProvider badTokens
     */
    public function test_clean_rejects_unusable_input(string $input): void
    {
        $this->assertNull($this->store()->clean($input));
    }

    public function badTokens(): array
    {
        return [
            'empty' => [''],
            'only spaces' => ['    '],
            'too short' => ['abc'],
            'too long' => [str_repeat('a', 1025)],
            'inner space' => ['ghp_abcd efghijkl'],
            'inner tab' => ["ghp_abcd\tefghijkl"],
            'inner newline' => ["ghp_abcd\nefghijkl"],
            'carriage return' => ["ghp_abcdefgh\r\nX-Evil: 1"],
            'nul byte' => ["ghp_abcdefgh\0"],
            'control char' => ["ghp_abc\x07defgh"],
            'delete char' => ["ghp_abc\x7Fdefgh"],
            'non ascii' => ["ghp_abcdéfghij"],
        ];
    }

    public function test_clean_accepts_a_377_character_actions_token(): void
    {
        $this->assertNotNull($this->store()->clean('ghs_' . str_repeat('A1b2', 93)));
    }

    public function test_clean_accepts_the_longest_allowed_token(): void
    {
        $this->assertNotNull($this->store()->clean(str_repeat('a', 1024)));
    }
}

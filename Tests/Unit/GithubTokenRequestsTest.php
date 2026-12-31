<?php

namespace Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Modules\ModuleManager\Services\Exceptions\GithubDownloadException;
use Modules\ModuleManager\Services\GithubClientFactory;
use Modules\ModuleManager\Services\GithubRepoFetcher;
use Modules\ModuleManager\Services\GithubRepoResolver;
use Modules\ModuleManager\Services\UpdateChecker;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/** Behaviour of the three GitHub services when a token is configured. */
class GithubTokenRequestsTest extends TestCase
{
    private const TOKEN = 'github_pat_DUMMYTOKEN1234567890';

    /** @var RequestInterface[] */
    private array $sent = [];

    /** @param Response[] $responses */
    private function client(array $responses, bool $withToken = true)
    {
        $mock = new MockHandler($responses);
        $recording = function (RequestInterface $request, array $options) use ($mock) {
            $this->sent[] = $request;

            return $mock($request, $options);
        };

        return (new GithubClientFactory())->make($withToken ? self::TOKEN : null, $recording);
    }

    private function assertNoToken(string $text): void
    {
        $this->assertStringNotContainsString(self::TOKEN, $text);
    }

    // --- Fetcher ---------------------------------------------------------

    public function test_authenticated_downloads_use_the_documented_zipball_endpoint(): void
    {
        $fetcher = new GithubRepoFetcher($this->client([new Response(200, [], 'zip')]), true);
        $destination = tempnam(sys_get_temp_dir(), 'gtr_');

        $fetcher->download('acme', 'private-mod', 'main', $destination);

        $this->assertSame('zip', file_get_contents($destination));
        unlink($destination);
        $this->assertSame('https://api.github.com/repos/acme/private-mod/zipball/main', (string) $this->sent[0]->getUri());
        $this->assertSame('Bearer ' . self::TOKEN, $this->sent[0]->getHeaderLine('Authorization'));
        $this->assertSame('freescout-module-manager', $this->sent[0]->getHeaderLine('User-Agent'));
    }

    public function test_the_zipball_url_keeps_slashes_in_refs_and_encodes_the_rest(): void
    {
        $fetcher = new GithubRepoFetcher($this->client([]), true);

        $this->assertSame(
            'https://api.github.com/repos/acme/mod/zipball/feature/a%20b%231',
            $fetcher->buildApiZipballUrl('acme', 'mod', 'feature/a b#1')
        );
    }

    /**
     * @dataProvider unsafeRefs
     */
    public function test_the_zipball_url_refuses_refs_that_could_change_the_path(string $ref): void
    {
        $fetcher = new GithubRepoFetcher($this->client([]), true);

        $this->expectException(GithubDownloadException::class);
        $fetcher->buildApiZipballUrl('acme', 'mod', $ref);
    }

    public function unsafeRefs(): array
    {
        return [['../../user'], ['a/../b'], ['a//b'], ['.'], ['..'], ['']];
    }

    public function test_unauthenticated_downloads_still_use_the_archive_url(): void
    {
        $fetcher = new GithubRepoFetcher($this->client([new Response(200, [], 'zip')], false));
        $destination = tempnam(sys_get_temp_dir(), 'gtr_');

        $fetcher->download('acme', 'mod', 'main', $destination);
        unlink($destination);

        $this->assertSame('https://github.com/acme/mod/archive/main.zip', (string) $this->sent[0]->getUri());
        $this->assertFalse($this->sent[0]->hasHeader('Authorization'));
    }

    /**
     * @dataProvider failureMessages
     */
    public function test_download_failures_are_explained_and_never_retried_without_the_token(
        Response $response,
        string $expected
    ): void {
        $fetcher = new GithubRepoFetcher($this->client([$response, new Response(200, [], 'zip')]), true);
        $destination = tempnam(sys_get_temp_dir(), 'gtr_');

        try {
            $fetcher->download('acme', 'private-mod', 'main', $destination);
            $this->fail('Expected a failure.');
        } catch (GithubDownloadException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
            $this->assertNoToken($e->getMessage());
        } finally {
            @unlink($destination);
        }

        $this->assertCount(1, $this->sent, 'A rejected token must not be retried anonymously.');
    }

    public function failureMessages(): array
    {
        return [
            '401' => [new Response(401), 'rejected the saved token'],
            '403 org block' => [new Response(403), 'organisation may block'],
            '403 rate limit' => [new Response(403, ['X-RateLimit-Remaining' => '0']), 'rate limit'],
            '429' => [new Response(429), 'rate limit'],
            '404' => [new Response(404), 'cannot see it'],
        ];
    }

    public function test_authenticated_downloads_keep_the_size_cap(): void
    {
        $oversized = 60 * 1024 * 1024;
        $fetcher = new GithubRepoFetcher(
            $this->client([new Response(200, ['Content-Length' => (string) $oversized], 'x')]),
            true
        );
        $destination = tempnam(sys_get_temp_dir(), 'gtr_');

        try {
            $fetcher->download('acme', 'private-mod', 'main', $destination);
            $this->fail('Expected the size cap to fire.');
        } catch (GithubDownloadException $e) {
            $this->assertStringContainsString('exceeds the', $e->getMessage());
        } finally {
            @unlink($destination);
        }
    }

    public function test_authenticated_downloads_keep_the_streaming_size_cap(): void
    {
        $handler = static function ($request, array $options) {
            ($options['progress'])(0, 80 * 1024 * 1024, 0, 0);

            return new Response(200);
        };
        $client = (new GithubClientFactory())->make(self::TOKEN, $handler);
        $destination = tempnam(sys_get_temp_dir(), 'gtr_');

        try {
            (new GithubRepoFetcher($client, true))->download('acme', 'private-mod', 'main', $destination);
            $this->fail('Expected the size cap to fire.');
        } catch (GithubDownloadException $e) {
            $this->assertStringContainsString('exceeds the', $e->getMessage());
        } finally {
            @unlink($destination);
        }
    }

    public function test_authenticated_downloads_keep_the_redirect_limit(): void
    {
        $redirect = new Response(302, ['Location' => 'https://codeload.github.com/acme/mod/zip/main']);
        $fetcher = new GithubRepoFetcher($this->client(array_fill(0, 10, $redirect)), true);
        $destination = tempnam(sys_get_temp_dir(), 'gtr_');

        try {
            $fetcher->download('acme', 'private-mod', 'main', $destination);
            $this->fail('Expected too many redirects.');
        } catch (GithubDownloadException $e) {
            $this->assertNoToken($e->getMessage());
        } finally {
            @unlink($destination);
        }

        $this->assertLessThanOrEqual(6, count($this->sent));
    }

    // --- Resolver --------------------------------------------------------

    public function test_the_resolver_sends_the_token_to_the_api(): void
    {
        $body = json_encode(['default_branch' => 'main', 'name' => 'private-mod']);
        $resolver = new GithubRepoResolver($this->client([new Response(200, [], $body)]), true);

        $resolved = $resolver->resolve('https://github.com/acme/private-mod');

        $this->assertSame('main', $resolved['ref']);
        $this->assertSame('Bearer ' . self::TOKEN, $this->sent[0]->getHeaderLine('Authorization'));
    }

    /**
     * @dataProvider failureMessages
     */
    public function test_the_resolver_explains_token_failures(Response $response, string $expected): void
    {
        $resolver = new GithubRepoResolver($this->client([$response]), true);

        try {
            $resolver->resolve('https://github.com/acme/private-mod');
            $this->fail('Expected a failure.');
        } catch (GithubDownloadException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
            $this->assertNoToken($e->getMessage());
        }
    }

    public function test_the_resolver_keeps_its_anonymous_404_message_without_a_token(): void
    {
        $resolver = new GithubRepoResolver($this->client([new Response(404)], false));

        $this->expectException(GithubDownloadException::class);
        $this->expectExceptionMessage('it may be private');
        $resolver->resolve('https://github.com/acme/private-mod');
    }

    // --- Update checker --------------------------------------------------

    public function test_the_update_checker_sends_the_token_on_every_call(): void
    {
        $checker = new UpdateChecker($this->client([
            new Response(404),
            new Response(404),
            new Response(200, [], json_encode(['sha' => 'abc123', 'html_url' => null])),
        ]), true);

        $target = $checker->findLatest('acme', 'private-mod', 'main');

        $this->assertSame('abc123', $target->ref);
        $this->assertCount(3, $this->sent);
        foreach ($this->sent as $request) {
            $this->assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        }
    }

    /**
     * @dataProvider failureMessages
     */
    public function test_the_update_checker_explains_token_failures(Response $response, string $expected): void
    {
        $checker = new UpdateChecker($this->client([$response, $response]), true);

        try {
            $checker->resolveCommit('acme', 'private-mod', 'main');
            $this->fail('Expected a failure.');
        } catch (GithubDownloadException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
            $this->assertNoToken($e->getMessage());
        }

        $this->assertCount(1, $this->sent);
    }

    public function test_a_rejected_token_on_the_release_lookup_is_reported_not_treated_as_no_release(): void
    {
        $checker = new UpdateChecker($this->client([new Response(401)]), true);

        $this->expectException(GithubDownloadException::class);
        $this->expectExceptionMessage('rejected the saved token');
        $checker->findLatest('acme', 'private-mod', 'main');
    }

    public function test_transport_errors_do_not_leak_the_token(): void
    {
        $checker = new UpdateChecker($this->client([
            new \GuzzleHttp\Exception\ConnectException('boom', new \GuzzleHttp\Psr7\Request('GET', 'https://api.github.com/x')),
        ]), true);

        try {
            $checker->findLatest('acme', 'private-mod', 'main');
            $this->fail('Expected a failure.');
        } catch (GithubDownloadException $e) {
            $this->assertNoToken($e->getMessage());
        }
    }
}

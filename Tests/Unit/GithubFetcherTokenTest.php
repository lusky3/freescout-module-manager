<?php

namespace Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Modules\ModuleManager\Services\Exceptions\GithubDownloadException;
use Modules\ModuleManager\Services\GithubRepoFetcher;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\GithubClientFactoryBuilder;
use Tests\Fixtures\GithubTokenTestSupport;

class GithubFetcherTokenTest extends TestCase
{
    use GithubTokenTestSupport;

    public function test_authenticated_downloads_use_the_documented_zipball_endpoint(): void
    {
        $fetcher = new GithubRepoFetcher($this->client([new Response(200, [], 'zip')]), true);
        $destination = 'php://memory';

        $fetcher->download('acme', 'private-mod', 'main', $destination);

        $this->assertSame(
            'https://api.github.com/repos/acme/private-mod/zipball/main',
            (string) $this->sent[0]->getUri()
        );
        $this->assertSame('Bearer ' . $this->token, $this->sent[0]->getHeaderLine('Authorization'));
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
        $destination = 'php://memory';

        $fetcher->download('acme', 'mod', 'main', $destination);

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
        $destination = 'php://memory';

        try {
            $fetcher->download('acme', 'private-mod', 'main', $destination);
            $this->fail('Expected a failure.');
        } catch (GithubDownloadException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
            $this->assertNoToken($e->getMessage());
        }

        $this->assertCount(1, $this->sent, 'A rejected token must not be retried anonymously.');
    }

    public function test_authenticated_downloads_keep_the_size_cap(): void
    {
        $oversized = 60 * 1024 * 1024;
        $fetcher = new GithubRepoFetcher(
            $this->client([new Response(200, ['Content-Length' => (string) $oversized], 'x')]),
            true
        );
        $destination = 'php://memory';

        try {
            $fetcher->download('acme', 'private-mod', 'main', $destination);
            $this->fail('Expected the size cap to fire.');
        } catch (GithubDownloadException $e) {
            $this->assertStringContainsString('exceeds the', $e->getMessage());
        }
    }

    public function test_authenticated_downloads_keep_the_streaming_size_cap(): void
    {
        $handler = function ($request, array $options) {
            $this->sent[] = $request;
            ($options['progress'])(0, 80 * 1024 * 1024, 0, 0);

            return new Response(200);
        };
        $client = (new GithubClientFactoryBuilder())->build()->make($this->token, $handler);
        $destination = 'php://memory';

        try {
            (new GithubRepoFetcher($client, true))->download('acme', 'private-mod', 'main', $destination);
            $this->fail('Expected the size cap to fire.');
        } catch (GithubDownloadException $e) {
            $this->assertStringContainsString('exceeds the', $e->getMessage());
        }
    }

    public function test_authenticated_downloads_keep_the_redirect_limit(): void
    {
        $redirect = new Response(302, ['Location' => 'https://codeload.github.com/acme/mod/zip/main']);
        $fetcher = new GithubRepoFetcher($this->client(array_fill(0, 10, $redirect)), true);
        $destination = 'php://memory';

        try {
            $fetcher->download('acme', 'private-mod', 'main', $destination);
            $this->fail('Expected too many redirects.');
        } catch (GithubDownloadException $e) {
            $this->assertNoToken($e->getMessage());
        }

        $this->assertLessThanOrEqual(6, count($this->sent));
    }

    public function test_a_temporary_download_key_in_a_connection_error_is_not_shown(): void
    {
        $url = 'https://codeload.github.com/acme/private-mod/legacy.zip/main?token=SECRETKEY123';
        $client = $this->client([new ConnectException(
            "cURL error 28: Operation timed out (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for {$url}",
            new Request('GET', $url)
        )]);
        $fetcher = new GithubRepoFetcher($client, true);

        try {
            $fetcher->download('acme', 'private-mod', 'main', 'php://memory');
            $this->fail('Expected a failure.');
        } catch (GithubDownloadException $e) {
            $this->assertStringNotContainsString('SECRETKEY123', $e->getMessage());
            $this->assertStringContainsString('codeload.github.com/acme/private-mod/legacy.zip/main', $e->getMessage());
        }
    }
}

<?php

namespace Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Modules\ModuleManager\Services\Exceptions\GithubDownloadException;
use Modules\ModuleManager\Services\GithubClientFactory;
use Modules\ModuleManager\Services\GithubRepoFetcher;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class GithubClientFactoryTest extends TestCase
{
    private const TOKEN = 'github_pat_DUMMYTOKEN1234567890';

    /** @var RequestInterface[] requests as they reached the wire */
    private array $wire = [];

    /**
     * A transport that records what would actually be sent, then follows
     * the given [url => response] script.
     */
    private function transport(array $script): callable
    {
        return function (RequestInterface $request, array $options) use ($script) {
            $this->wire[] = $request;
            $url = (string) $request->getUri();
            $response = $script[$url] ?? new Response(404);
            if (isset($options['sink']) && $response->getStatusCode() === 200) {
                file_put_contents($options['sink'], (string) $response->getBody());
            }

            return \GuzzleHttp\Promise\Create::promiseFor($response);
        };
    }

    private function download(?string $token, array $script): void
    {
        $client = (new GithubClientFactory())->make($token, $this->transport($script));
        $destination = tempnam(sys_get_temp_dir(), 'gcf_');
        try {
            (new GithubRepoFetcher($client, $token !== null))->download('acme', 'private-mod', 'main', $destination);
        } finally {
            @unlink($destination);
        }
    }

    public function test_the_token_goes_to_the_api_but_not_to_the_codeload_redirect(): void
    {
        $api = 'https://api.github.com/repos/acme/private-mod/zipball/main';
        $codeload = 'https://codeload.github.com/acme/private-mod/legacy.zip/refs/heads/main?token=signed';

        $this->download(self::TOKEN, [
            $api => new Response(302, ['Location' => $codeload]),
            $codeload => new Response(200, [], 'zip-bytes'),
        ]);

        $this->assertCount(2, $this->wire);
        $this->assertSame('api.github.com', $this->wire[0]->getUri()->getHost());
        $this->assertSame('Bearer ' . self::TOKEN, $this->wire[0]->getHeaderLine('Authorization'));
        $this->assertSame('codeload.github.com', $this->wire[1]->getUri()->getHost());
        $this->assertFalse($this->wire[1]->hasHeader('Authorization'));
        $this->assertStringNotContainsString(self::TOKEN, (string) $this->wire[1]->getUri());
    }

    public function test_the_token_is_never_sent_to_any_other_host(): void
    {
        $api = 'https://api.github.com/repos/acme/private-mod/zipball/main';
        $other = 'https://evil.example.com/steal.zip';

        $this->download(self::TOKEN, [
            $api => new Response(302, ['Location' => $other]),
            $other => new Response(200, [], 'zip-bytes'),
        ]);

        $this->assertCount(2, $this->wire);
        $this->assertFalse($this->wire[1]->hasHeader('Authorization'));
    }

    public function test_a_redirect_back_to_the_api_host_is_authenticated_again(): void
    {
        $api = 'https://api.github.com/repos/acme/private-mod/zipball/main';
        $again = 'https://api.github.com/repos/acme/private-mod/zipball/abc123';

        $this->download(self::TOKEN, [
            $api => new Response(302, ['Location' => $again]),
            $again => new Response(200, [], 'zip-bytes'),
        ]);

        $this->assertSame('Bearer ' . self::TOKEN, $this->wire[1]->getHeaderLine('Authorization'));
    }

    public function test_a_plain_http_redirect_is_refused_and_never_carries_the_token(): void
    {
        $api = 'https://api.github.com/repos/acme/private-mod/zipball/main';
        $plain = 'http://codeload.github.com/acme/private-mod/legacy.zip/main';

        try {
            $this->download(self::TOKEN, [
                $api => new Response(302, ['Location' => $plain]),
                $plain => new Response(200, [], 'zip-bytes'),
            ]);
            $this->fail('A redirect to http should be refused.');
        } catch (GithubDownloadException $e) {
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }

        foreach (array_slice($this->wire, 1) as $request) {
            $this->assertFalse($request->hasHeader('Authorization'));
        }
    }

    public function test_a_redirect_loop_is_cut_off_with_a_clear_error(): void
    {
        $api = 'https://api.github.com/repos/acme/private-mod/zipball/main';

        try {
            $this->download(self::TOKEN, [$api => new Response(302, ['Location' => $api])]);
            $this->fail('Redirect loops should fail.');
        } catch (GithubDownloadException $e) {
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }

        $this->assertLessThanOrEqual(6, count($this->wire));
    }

    public function test_without_a_token_no_request_is_authenticated(): void
    {
        $url = 'https://github.com/acme/private-mod/archive/main.zip';
        $codeload = 'https://codeload.github.com/acme/private-mod/zip/refs/heads/main';

        $this->download(null, [
            $url => new Response(302, ['Location' => $codeload]),
            $codeload => new Response(200, [], 'zip-bytes'),
        ]);

        foreach ($this->wire as $request) {
            $this->assertFalse($request->hasHeader('Authorization'));
        }
    }

    public function test_a_stray_authorization_header_is_dropped_for_non_api_hosts(): void
    {
        $client = (new GithubClientFactory())->make(self::TOKEN, $this->transport([
            'https://example.com/x' => new Response(200),
        ]));

        $client->request('GET', 'https://example.com/x', ['headers' => ['Authorization' => 'Bearer other']]);

        $this->assertFalse($this->wire[0]->hasHeader('Authorization'));
    }

    public function test_a_look_alike_host_does_not_get_the_token(): void
    {
        $client = (new GithubClientFactory())->make(self::TOKEN, $this->transport([
            'https://api.github.com.evil.example/x' => new Response(200),
            'http://api.github.com/x' => new Response(200),
        ]));

        $client->request('GET', 'https://api.github.com.evil.example/x');
        $client->request('GET', 'http://api.github.com/x', ['allow_redirects' => false]);

        $this->assertFalse($this->wire[0]->hasHeader('Authorization'));
        $this->assertFalse($this->wire[1]->hasHeader('Authorization'));
    }
}

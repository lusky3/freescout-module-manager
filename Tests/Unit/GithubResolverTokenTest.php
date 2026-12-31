<?php

namespace Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Modules\ModuleManager\Services\Exceptions\GithubDownloadException;
use Modules\ModuleManager\Services\GithubRepoResolver;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\GithubTokenTestSupport;

class GithubResolverTokenTest extends TestCase
{
    use GithubTokenTestSupport;

    public function test_the_resolver_sends_the_token_to_the_api(): void
    {
        $body = json_encode(['default_branch' => 'main', 'name' => 'private-mod']);
        $resolver = new GithubRepoResolver($this->client([new Response(200, [], $body)]), true);

        $resolved = $resolver->resolve('https://github.com/acme/private-mod');

        $this->assertSame('main', $resolved['ref']);
        $this->assertSame('Bearer ' . $this->token, $this->sent[0]->getHeaderLine('Authorization'));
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
}

<?php

namespace Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Modules\ModuleManager\Services\Exceptions\GithubDownloadException;
use Modules\ModuleManager\Services\UpdateChecker;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\GithubTokenTestSupport;

class GithubUpdateCheckerTokenTest extends TestCase
{
    use GithubTokenTestSupport;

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
            $this->assertSame('Bearer ' . $this->token, $request->getHeaderLine('Authorization'));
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
            new ConnectException('boom', new Request('GET', 'https://api.github.com/x')),
        ]), true);

        try {
            $checker->findLatest('acme', 'private-mod', 'main');
            $this->fail('Expected a failure.');
        } catch (GithubDownloadException $e) {
            $this->assertNoToken($e->getMessage());
        }
    }
}

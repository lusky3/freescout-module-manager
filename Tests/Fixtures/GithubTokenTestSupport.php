<?php

namespace Tests\Fixtures;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** Shared setup for the tests of GitHub services that run with a token. */
trait GithubTokenTestSupport
{
    private string $token = 'github_pat_DUMMYTOKEN1234567890';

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

        return (new GithubClientFactoryBuilder())->build()->make($withToken ? $this->token : null, $recording);
    }

    private function assertNoToken(string $text): void
    {
        $this->assertStringNotContainsString($this->token, $text);
    }

    public function failureMessages(): array
    {
        return [
            '401' => [new Response(401), 'rejected the saved token'],
            '403 org block' => [new Response(403), 'organisation may block'],
            '403 rate limit' => [new Response(403, ['X-RateLimit-Remaining' => '0']), 'rate limit'],
            '403 secondary limit' => [
                new Response(403, ['Retry-After' => '60', 'X-RateLimit-Remaining' => '4000']),
                'rate limit',
            ],
            '429' => [new Response(429), 'rate limit'],
            '404' => [new Response(404), 'cannot see it'],
        ];
    }
}

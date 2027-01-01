<?php

namespace Modules\ModuleManager\Services;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\RequestInterface;

/**
 * The one place the GitHub HTTP client is built. With a token, requests to
 * https://api.github.com carry it; every other request, including each
 * redirect hop (for example to codeload.github.com), has any Authorization
 * header removed.
 *
 * The check is the innermost middleware, below Guzzle's redirect
 * middleware, so it runs for every request that actually goes out rather
 * than only the first one.
 */
class GithubClientFactory
{
    public const API_HOST = 'api.github.com';

    /** @var callable(?callable): HandlerStack */
    private $stackBuilder;

    /**
     * @param callable $stackBuilder given an optional transport handler,
     *     returns Guzzle's default HandlerStack (redirects, error handling)
     *     around it. Supplied by the caller so this class has no static
     *     dependency on Guzzle's stack constructors, which also keeps it
     *     working with Guzzle 6, 7 and 8.
     */
    public function __construct(callable $stackBuilder)
    {
        $this->stackBuilder = $stackBuilder;
    }

    /**
     * @param callable|null $baseHandler transport handler; tests inject a fake
     */
    public function make(?string $token, ?callable $baseHandler = null): ClientInterface
    {
        $stack = ($this->stackBuilder)($baseHandler);

        // Pushed last, so it runs closest to the transport: below the
        // redirect middleware, and therefore for every hop.
        $stack->push(function (callable $next) use ($token) {
            return function (RequestInterface $request, array $options) use ($next, $token) {
                $request = $request->withoutHeader('Authorization');

                if ($token !== null && $token !== '' && $this->isGithubApi($request)) {
                    $request = $request->withHeader('Authorization', 'Bearer ' . $token);
                }

                return $next($request, $options);
            };
        }, 'github_token');

        return new Client(['handler' => $stack]);
    }

    private function isGithubApi(RequestInterface $request): bool
    {
        $uri = $request->getUri();

        return strtolower($uri->getScheme()) === 'https'
            && strtolower($uri->getHost()) === self::API_HOST
            && ($uri->getPort() === null || $uri->getPort() === 443);
    }
}

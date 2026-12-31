<?php

namespace Modules\ModuleManager\Services;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;

/**
 * The one place the GitHub HTTP client is built. With a token, requests to
 * https://api.github.com carry it; every other request, including each
 * redirect hop (for example to codeload.github.com), has any Authorization
 * header removed.
 *
 * The check wraps the innermost handler, below Guzzle's redirect
 * middleware, so it runs for every request that actually goes out rather
 * than only the first one.
 */
class GithubClientFactory
{
    public const API_HOST = 'api.github.com';

    /**
     * Guzzle only offers static constructors for its default handler stack
     * (redirects, error handling), so the static calls here are intended.
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     * @param callable|null $baseHandler transport handler; tests inject a fake
     */
    public function make(?string $token, ?callable $baseHandler = null): ClientInterface
    {
        $inner = $baseHandler ?? Utils::chooseHandler();

        $handler = function (RequestInterface $request, array $options) use ($inner, $token) {
            $request = $request->withoutHeader('Authorization');

            if ($token !== null && $token !== '' && $this->isGithubApi($request)) {
                $request = $request->withHeader('Authorization', 'Bearer ' . $token);
            }

            return $inner($request, $options);
        };

        return new Client(['handler' => HandlerStack::create($handler)]);
    }

    private function isGithubApi(RequestInterface $request): bool
    {
        $uri = $request->getUri();

        return strtolower($uri->getScheme()) === 'https'
            && strtolower($uri->getHost()) === self::API_HOST
            && ($uri->getPort() === null || $uri->getPort() === 443);
    }
}

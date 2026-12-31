<?php

namespace Tests\Fixtures;

use GuzzleHttp\HandlerStack;
use Modules\ModuleManager\Services\GithubClientFactory;

/** Builds the factory the way the service provider does. */
class GithubClientFactoryBuilder
{
    public function build(): GithubClientFactory
    {
        return new GithubClientFactory(function (?callable $handler) {
            return HandlerStack::create($handler);
        });
    }
}

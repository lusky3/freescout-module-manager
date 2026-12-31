<?php

namespace Modules\ModuleManager\Services\Support;

use Psr\Http\Message\ResponseInterface;

/**
 * Messages for GitHub failures seen while a token is configured. Built from
 * the status code and rate-limit headers only, never from the request, so a
 * token cannot leak into them.
 */
class GithubErrors
{
    /**
     * Null when $status is not one of the token-specific failures, so the
     * caller falls back to its own generic message.
     */
    public function forToken(int $status, ResponseInterface $response, string $subject): ?string
    {
        if ($status === 401) {
            return "GitHub rejected the saved token while handling {$subject} (HTTP 401). "
                . 'It may be wrong, revoked or expired. Save a new token or remove it under "GitHub access".';
        }

        if ($this->isRateLimited($status, $response)) {
            return "GitHub's API rate limit was hit while handling {$subject}, even with the saved token. "
                . 'Wait a bit and try again.';
        }

        if ($status === 403) {
            return "GitHub refused the saved token for {$subject} (HTTP 403). The organisation may block "
                . 'this token (fine-grained token policy or SSO authorisation), '
                . 'or the token lacks read access to Contents.';
        }

        if ($status === 404) {
            return "GitHub reports no such repository for {$subject}, or the saved token cannot see it. "
                . 'Check the name, and that the token has read-only Contents access to this repository.';
        }

        return null;
    }

    public function isRateLimited(int $status, ResponseInterface $response): bool
    {
        if ($status === 429) {
            return true;
        }

        return $status === 403 && $response->getHeaderLine('X-RateLimit-Remaining') === '0';
    }
}

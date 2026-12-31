<?php

namespace Modules\ModuleManager\Services\Support;

/**
 * Seam over Laravel's encrypter so GithubTokenStore stays unit-testable
 * without a framework.
 */
interface TokenCipherInterface
{
    public function encrypt(string $plain): string;

    /**
     * @throws \RuntimeException when the payload cannot be decrypted (for
     *     example after an APP_KEY change) or is malformed.
     */
    public function decrypt(string $payload): string;
}

<?php

namespace Modules\ModuleManager\Services\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;

class LaravelTokenCipher implements TokenCipherInterface
{
    private Encrypter $encrypter;

    public function __construct(Encrypter $encrypter)
    {
        $this->encrypter = $encrypter;
    }

    public function encrypt(string $plain): string
    {
        return $this->encrypter->encrypt($plain, false);
    }

    public function decrypt(string $payload): string
    {
        try {
            return $this->encrypter->decrypt($payload, false);
        } catch (DecryptException $e) {
            // Deliberately drops the original exception: nothing from it is
            // needed, and the message must never carry payload data.
            throw new \RuntimeException('The stored GitHub token cannot be decrypted.');
        }
    }
}

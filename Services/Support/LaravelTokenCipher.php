<?php

namespace Modules\ModuleManager\Services\Support;

use Illuminate\Contracts\Encryption\DecryptException;

class LaravelTokenCipher implements TokenCipherInterface
{
    public function encrypt(string $plain): string
    {
        return \Crypt::encryptString($plain);
    }

    public function decrypt(string $payload): string
    {
        try {
            return \Crypt::decryptString($payload);
        } catch (DecryptException $e) {
            // Deliberately drops the original exception: nothing from it is
            // needed, and the message must never carry payload data.
            throw new \RuntimeException('The stored GitHub token cannot be decrypted.');
        }
    }
}

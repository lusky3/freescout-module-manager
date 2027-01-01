<?php

namespace Tests\Fixtures;

use Modules\ModuleManager\Services\Support\TokenCipherInterface;

/** Reversible, key-dependent stand-in for Laravel's encrypter. */
class FakeTokenCipher implements TokenCipherInterface
{
    private string $key;

    public function __construct(string $key = 'key-a')
    {
        $this->key = $key;
    }

    public function encrypt(string $plain): string
    {
        return 'enc:' . $this->key . ':' . strrev(base64_encode($plain));
    }

    public function decrypt(string $payload): string
    {
        $prefix = 'enc:' . $this->key . ':';
        if (strncmp($payload, $prefix, strlen($prefix)) !== 0) {
            throw new \RuntimeException('The stored GitHub token cannot be decrypted.');
        }

        return (string) base64_decode(strrev(substr($payload, strlen($prefix))));
    }
}

<?php

namespace Modules\ModuleManager\Services;

use Modules\ModuleManager\Services\Support\OptionStoreInterface;
use Modules\ModuleManager\Services\Support\TokenCipherInterface;

/**
 * Holds the optional GitHub token, encrypted at rest. The plain token is
 * only ever returned by get(), which feeds the HTTP client; nothing else
 * (page, logs, messages) is given it. An unreadable stored value (for
 * example after an APP_KEY change) behaves as "no token" and is reported
 * through status().
 */
class GithubTokenStore
{
    public const OPTION_KEY = 'modulemanager.github_token';

    public const STATUS_NONE = 'none';

    public const STATUS_SET = 'set';

    public const STATUS_UNREADABLE = 'unreadable';

    private const MIN_LENGTH = 8;

    private const MAX_LENGTH = 255;

    private OptionStoreInterface $options;

    private TokenCipherInterface $cipher;

    public function __construct(OptionStoreInterface $options, TokenCipherInterface $cipher)
    {
        $this->options = $options;
        $this->cipher = $cipher;
    }

    /**
     * Trims $input and checks it looks like a token. Returns the cleaned
     * token, or null when it is invalid. The reason is deliberately generic
     * so nothing from the input is echoed back.
     */
    public static function clean(string $input): ?string
    {
        // Explicit list: trim()'s default also strips NUL bytes, which must
        // be rejected rather than silently dropped.
        $token = trim($input, " \t\r\n");
        $length = strlen($token);

        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            return null;
        }

        // Printable ASCII without space: rejects control characters and any
        // whitespace inside the token.
        return preg_match('/^[\x21-\x7E]+$/', $token) === 1 ? $token : null;
    }

    public function set(string $token): void
    {
        $this->options->set(self::OPTION_KEY, $this->cipher->encrypt($token));
    }

    public function clear(): void
    {
        $this->options->set(self::OPTION_KEY, '');
    }

    /**
     * The usable token, or null when none is saved or it cannot be decrypted.
     */
    public function get(): ?string
    {
        $stored = $this->stored();
        if ($stored === null) {
            return null;
        }

        try {
            $token = $this->cipher->decrypt($stored);
        } catch (\RuntimeException $e) {
            return null;
        }

        return $token !== '' ? $token : null;
    }

    public function status(): string
    {
        if ($this->stored() === null) {
            return self::STATUS_NONE;
        }

        return $this->get() === null ? self::STATUS_UNREADABLE : self::STATUS_SET;
    }

    private function stored(): ?string
    {
        $value = $this->options->get(self::OPTION_KEY, '');

        return is_string($value) && $value !== '' ? $value : null;
    }
}

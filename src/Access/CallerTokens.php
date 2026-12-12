<?php

declare(strict_types=1);

namespace App\Access;

/**
 * Identity tokens (contract/files.md in personal-hub): `<caller>.<signature>`, the signature
 * being base64url(HMAC-SHA256(SERVICE_TOKEN_SECRET, "personal-hub:" . <caller>)), no padding.
 * Checked by computing the same signature: nothing is stored.
 */
final class CallerTokens
{
    private const NAME = '/^(owner|[a-z][a-z0-9_]*)$/';

    public function __construct(private readonly string $serviceTokenSecret)
    {
        if (strlen($serviceTokenSecret) < 32) {
            throw new \InvalidArgumentException('SERVICE_TOKEN_SECRET must be at least 32 characters.');
        }
    }

    public function tokenFor(string $caller): string
    {
        return $caller . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', 'personal-hub:' . $caller, $this->serviceTokenSecret, true)), '+/', '-_'), '=');
    }

    /** The caller of an `Authorization` header's value, or null when it carries no valid token. */
    public function callerOf(?string $authorization): ?Caller
    {
        if ($authorization === null || preg_match('/^Bearer\s+(\S+)$/i', $authorization, $match) !== 1) {
            return null;
        }
        $dot = strpos($match[1], '.');
        if ($dot === false) {
            return null;
        }
        $name = substr($match[1], 0, $dot);
        if (preg_match(self::NAME, $name) !== 1 || !hash_equals($this->tokenFor($name), $match[1])) {
            return null;
        }

        return $name === Caller::OWNER ? Caller::owner() : Caller::service($name);
    }
}

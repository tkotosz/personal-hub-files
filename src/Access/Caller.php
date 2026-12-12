<?php

declare(strict_types=1);

namespace App\Access;

/** Who sent a request: the owner (through the platform) or a service, by name. */
final class Caller
{
    public const OWNER = 'owner';

    private function __construct(public readonly string $name)
    {
    }

    public static function owner(): self
    {
        return new self(self::OWNER);
    }

    public static function service(string $name): self
    {
        return new self($name);
    }

    public function isOwner(): bool
    {
        return $this->name === self::OWNER;
    }
}

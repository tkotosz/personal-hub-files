<?php

declare(strict_types=1);

namespace App\Tests\Access;

use App\Access\CallerTokens;
use PHPUnit\Framework\TestCase;

final class CallerTokensTest extends TestCase
{
    private const SECRET = '0000000000000000000000000000000000000000000000000000000000000000';

    public function testTokensAreTheOnesThePlatformScriptMakes(): void
    {
        // From personal-hub's bin/service-token with the same secret.
        $tokens = new CallerTokens(self::SECRET);
        self::assertSame('wornways.NhxtTQ8E2saaV5NGl94RA9b0LsW0pp9klYNZ5QuKceM', $tokens->tokenFor('wornways'));
        self::assertSame('owner.SDzSYTAkGtnMFhtUnj4-hw4A1-usihsBgYJ9CPvkaeo', $tokens->tokenFor('owner'));
    }

    public function testAValidTokenNamesItsCaller(): void
    {
        $tokens = new CallerTokens(self::SECRET);
        self::assertSame('wornways', $tokens->callerOf('Bearer ' . $tokens->tokenFor('wornways'))?->name);
        self::assertTrue($tokens->callerOf('Bearer ' . $tokens->tokenFor('owner'))?->isOwner());
    }

    public function testEverythingElseIsNoCaller(): void
    {
        $tokens = new CallerTokens(self::SECRET);
        $other = new CallerTokens(str_repeat('1', 64));
        foreach ([
            null, '', 'Bearer', 'Basic abc', 'Bearer wornways', 'Bearer wornways.',
            'Bearer ' . $other->tokenFor('wornways'),
            'Bearer Wornways.' . substr($tokens->tokenFor('wornways'), 9),
            'Bearer ' . str_replace('wornways', 'owner', $tokens->tokenFor('wornways')),
            'Bearer has-hyphen.' . substr($tokens->tokenFor('has-hyphen'), 11),
        ] as $header) {
            self::assertNull($tokens->callerOf($header), (string) $header);
        }
    }

    public function testAShortSecretIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CallerTokens('short');
    }
}

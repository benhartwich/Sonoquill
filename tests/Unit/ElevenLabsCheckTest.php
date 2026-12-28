<?php
declare(strict_types=1);

namespace Sonoquill\Tests\Unit;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Sonoquill\Health\Checks\ElevenLabsCheck;
use Sonoquill\Health\Result;
use Sonoquill\Support\Crypto;
use Sonoquill\Support\KeyStore;
use Sonoquill\Tests\Wp;
use Sonoquill\Tests\WpTestCase;

// The encryption key is a constant; other tests need it to be missing.
#[RunTestsInSeparateProcesses]
final class ElevenLabsCheckTest extends WpTestCase
{
    /**
     * @param array<string,mixed> $account Body of the refused account request.
     */
    private function check(array $account, int $voiceCode, string $voice = 'voice1'): Result
    {
        define(KeyStore::CONSTANT, Crypto::generateKeyBase64());
        $this->settings([
            'elevenlabs_api_key'  => KeyStore::crypto()->encrypt('sk_test'),
            'elevenlabs_voice_id' => $voice,
        ]);
        Wp::$http = static fn (string $url): array => str_contains($url, '/v1/voices/')
            ? ['response' => ['code' => $voiceCode], 'body' => '{}']
            : ['response' => ['code' => 401], 'body' => (string) json_encode($account)];

        return (new ElevenLabsCheck())->run();
    }

    public function testAKeyThatMayNotReadTheAccountIsStillFine(): void
    {
        $result = $this->check(['detail' => ['status' => 'missing_permissions']], 200);

        self::assertSame(Result::OK, $result->status);
        self::assertStringContainsString('user_read', $result->detail);
        self::assertStringEndsWith('/v1/voices/voice1', Wp::$requests[1][0]);
    }

    public function testARestrictedKeyThatCannotReadTheVoiceWarns(): void
    {
        $result = $this->check(['detail' => ['status' => 'missing_permissions']], 401);

        self::assertSame(Result::WARN, $result->status);
    }

    public function testARestrictedKeyWithoutAVoiceWarnsWithoutAskingForOne(): void
    {
        $result = $this->check(['detail' => ['status' => 'missing_permissions']], 200, '');

        self::assertSame(Result::WARN, $result->status);
        self::assertCount(1, Wp::$requests);
    }

    public function testAWrongKeyIsStillRejected(): void
    {
        $result = $this->check(['detail' => ['status' => 'invalid_api_key']], 200);

        self::assertSame(Result::FAIL, $result->status);
        self::assertCount(1, Wp::$requests);
    }

    public function testARefusalWithoutAReasonIsStillRejected(): void
    {
        self::assertSame(Result::FAIL, $this->check(['detail' => 'Unauthorized'], 200)->status);
    }
}

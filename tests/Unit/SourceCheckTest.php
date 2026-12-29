<?php
declare(strict_types=1);

namespace Sonoquill\Tests\Unit;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Sonoquill\Db\EpisodeRepository;
use Sonoquill\Db\EpisodeStatus;
use Sonoquill\Pipeline\Gate;
use Sonoquill\Pipeline\SourceCheck;
use Sonoquill\Pipeline\Suggestions;
use Sonoquill\Support\Crypto;
use Sonoquill\Support\KeyStore;
use Sonoquill\Tests\Wp;
use Sonoquill\Tests\WpTestCase;

/**
 * Errors that are already in the source: neither the number diff nor the
 * fact check can see them.
 */
#[RunTestsInSeparateProcesses]
final class SourceCheckTest extends WpTestCase
{
    private const SENTENCE = 'Mit dreißigtausend Kelvin ist Sirius B noch glühend heiß.';
    private const URL = 'https://science.nasa.gov/hubble/sirius/';

    /** @param array<string,string> $change */
    private static function finding(array $change = []): array
    {
        return $change + [
            'schwere'      => 'hoch',
            'stelle'       => self::SENTENCE,
            'wert_skript'  => '30.000 K',
            'wert_quelle'  => '25.200 K',
            'quelle_url'   => self::URL,
            'quelle_titel' => 'NASA',
            'begruendung'  => 'Hubble hat 25.200 K gemessen.',
            'vorschlag'    => 'Mit rund fünfundzwanzigtausend Kelvin ist Sirius B noch glühend heiß.',
        ];
    }

    private function sirius(): int
    {
        define(KeyStore::CONSTANT, Crypto::generateKeyBase64());
        $this->settings(['podcast_language' => 'de', 'source_check' => true, 'anthropic_api_key' => KeyStore::crypto()->encrypt('sk-test')]);

        return $this->episode([
            'status'         => EpisodeStatus::AWAITING_TEXT,
            'source_text'    => 'Sirius B hat 30 000 K.',
            'script_text'    => self::SENTENCE,
            'factcheck_json' => '[]',
        ]);
    }

    /** @param list<array<string,mixed>> $findings */
    private static function answer(array $findings, string $stop = 'end_turn'): array
    {
        return ['response' => ['code' => 200], 'body' => (string) json_encode([
            'model'       => 'claude-sonnet-5-6',
            'stop_reason' => $stop,
            'content'     => [
                ['type' => 'text', 'text' => 'Ich suche {zuerst} nach Sirius B.'],
                ['type' => 'server_tool_use', 'name' => 'web_search', 'input' => ['query' => 'Sirius B temperature']],
                ['type' => 'web_search_tool_result', 'content' => [['type' => 'web_search_result', 'url' => 'https://www.science.nasa.gov/hubble/sirius']]],
                ['type' => 'text', 'text' => (string) json_encode(['befunde' => $findings])],
            ],
            'usage' => ['input_tokens' => 10000, 'output_tokens' => 1000, 'server_tool_use' => ['web_search_requests' => 1]],
        ])];
    }

    public function testFindsWhatTheOtherChecksCannotSee(): void
    {
        $id = $this->sirius();
        self::assertFalse(Gate::evaluate($id)['blocking'], 'Script and source agree — both are wrong.');

        Wp::$http = static fn (): array => self::answer([self::finding()]);
        SourceCheck::run($id);

        $episode = EpisodeRepository::find($id);
        self::assertSame(EpisodeStatus::GATE_FAILED, $episode['status']);
        self::assertSame(self::SENTENCE, $episode['script_text'], 'Nothing is changed silently.');
        self::assertCount(1, SourceCheck::blockingKeys($episode));
        // 10,000 in at $2, 1,000 out at $10, one search at 1 cent.
        self::assertSame(4.0, SourceCheck::check(\Sonoquill\Ai\AnthropicClient::fromSettings(SourceCheck::STEP), self::SENTENCE)['cents']);
    }

    public function testAcceptingTheSuggestionSettlesBothNumbers(): void
    {
        $id = $this->sirius();
        Wp::$http = static fn (): array => self::answer([self::finding()]);
        SourceCheck::run($id);

        $findings = SourceCheck::findings(EpisodeRepository::find($id));
        $result = Suggestions::apply(self::SENTENCE, $findings, [$findings[0]['key']], 'de');
        self::assertSame(self::finding()['vorschlag'], $result['script']);
        self::assertSame(['neu:zahl:25000', 'zahl:30000'], $result['confirmed']);

        EpisodeRepository::update($id, ['script_text' => $result['script'], 'diff_acknowledged' => (string) json_encode($result['confirmed'])]);
        self::assertFalse(Gate::evaluate($id)['blocking']);
    }

    public function testKeepingTheTextNeedsAConfirmation(): void
    {
        $id = $this->sirius();
        Wp::$http = static fn (): array => self::answer([self::finding()]);
        SourceCheck::run($id);
        $keys = SourceCheck::blockingKeys(EpisodeRepository::find($id));
        self::assertSame($keys, Gate::acknowledgeableKeys($id));

        EpisodeRepository::update($id, ['diff_acknowledged' => (string) json_encode($keys)]);
        self::assertFalse(Gate::evaluate($id)['blocking']);
    }

    public function testAnInventedLinkOrPassageIsDiscarded(): void
    {
        $urls = ['science.nasa.gov/hubble/sirius' => true];

        [$kept, $dropped] = SourceCheck::accept([
            self::finding(['quelle_url' => 'https://example.com/erfunden']),
            self::finding(['quelle_url' => 'javascript:alert(1)']),
            self::finding(['stelle' => 'Dieser Satz steht nicht im Skript.']),
            self::finding(['stelle' => '']),
            'kein Befund',
            self::finding(),
        ], self::SENTENCE, $urls);

        self::assertCount(1, $kept);
        self::assertSame(4, $dropped);
    }

    public function testASuggestionWithDigitsIsNotOffered(): void
    {
        [$kept] = SourceCheck::accept([self::finding(['vorschlag' => 'Mit 25200 Kelvin.'])], self::SENTENCE, ['science.nasa.gov/hubble/sirius' => true]);

        self::assertSame('', $kept[0]['vorschlag']);
        self::assertSame([], Suggestions::apply(self::SENTENCE, $kept, [$kept[0]['key']], 'de')['applied']);
    }

    public function testAFailureIsVisibleButDoesNotBlock(): void
    {
        $id = $this->sirius();
        Wp::$http = static fn (): array => ['response' => ['code' => 400], 'body' => '{"error":{"message":"Web search is not enabled"}}'];
        SourceCheck::run($id);

        $episode = EpisodeRepository::find($id);
        self::assertStringContainsString('Web search is not enabled', SourceCheck::failure($episode));
        self::assertFalse(Gate::evaluate($id)['blocking']);
    }

    public function testAnInterruptedSearchIsContinued(): void
    {
        $id = $this->sirius();
        $calls = 0;
        Wp::$http = static function () use (&$calls): array {
            return ++$calls === 1 ? self::answer([], 'pause_turn') : self::answer([self::finding()]);
        };
        SourceCheck::run($id);

        self::assertSame(2, $calls);
        self::assertCount(1, SourceCheck::findings(EpisodeRepository::find($id)));
        $second = json_decode((string) Wp::$requests[1][1]['body'], true);
        self::assertSame('assistant', $second['messages'][1]['role']);
    }

    /** An answer from memory: right format, but no search. */
    private static function fromMemory(): array
    {
        return ['response' => ['code' => 200], 'body' => (string) json_encode([
            'model'       => 'claude-sonnet-5-6',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => '{"befunde":[]}']],
            'usage'       => ['input_tokens' => 1000, 'output_tokens' => 100],
        ])];
    }

    public function testAnAnswerFromMemoryIsSentBackOnce(): void
    {
        $id = $this->sirius();
        $calls = 0;
        Wp::$http = static function () use (&$calls): array {
            return ++$calls === 1 ? self::fromMemory() : self::answer([self::finding()]);
        };
        SourceCheck::run($id);

        self::assertSame(2, $calls);
        $episode = EpisodeRepository::find($id);
        self::assertSame('', SourceCheck::failure($episode));
        self::assertCount(1, SourceCheck::findings($episode));
        $second = json_decode((string) Wp::$requests[1][1]['body'], true);
        self::assertSame(['user', 'assistant', 'user'], array_column($second['messages'], 'role'));
        self::assertStringContainsString('nicht im Web gesucht', $second['messages'][2]['content']);
    }

    public function testWithoutAnySearchTheCheckCountsAsNotDone(): void
    {
        $id = $this->sirius();
        $calls = 0;
        Wp::$http = static function () use (&$calls): array {
            $calls++;

            return self::fromMemory();
        };
        SourceCheck::run($id);

        self::assertSame(2, $calls, 'One reminder, not an endless loop.');
        self::assertStringContainsString('did not search the web', SourceCheck::failure(EpisodeRepository::find($id)));
    }

    public function testATruncatedAnswerIsNotTakenAsNoFindings(): void
    {
        $id = $this->sirius();
        Wp::$http = static fn (): array => self::answer([], 'max_tokens');
        SourceCheck::run($id);

        self::assertNotSame('', SourceCheck::failure(EpisodeRepository::find($id)));
    }

    public function testALaterCheckDoesNotUndoAnApproval(): void
    {
        $id = $this->sirius();
        Wp::$http = static fn (): array => self::answer([self::finding()]);
        foreach ([EpisodeStatus::TEXT_APPROVED, EpisodeStatus::DONE] as $status) {
            EpisodeRepository::update($id, ['status' => $status]);
            SourceCheck::run($id);
            self::assertSame($status, EpisodeRepository::find($id)['status']);
            self::assertCount(1, SourceCheck::findings(EpisodeRepository::find($id)));
        }
    }
}

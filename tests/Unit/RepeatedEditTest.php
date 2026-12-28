<?php
declare(strict_types=1);

namespace Sonoquill\Tests\Unit;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Sonoquill\Admin\Workflow;
use Sonoquill\Ai\AnthropicClient;
use Sonoquill\Ai\AnthropicException;
use Sonoquill\Ai\BatchGate;
use Sonoquill\Ai\PendingBatch;
use Sonoquill\Db\EpisodeRepository;
use Sonoquill\Db\EpisodeStatus;
use Sonoquill\Notify\Notifier;
use Sonoquill\Pipeline\Approval;
use Sonoquill\Pipeline\Gate;
use Sonoquill\Pipeline\Redigat;
use Sonoquill\Pipeline\Scheduler;
use Sonoquill\Support\Crypto;
use Sonoquill\Support\KeyStore;
use Sonoquill\Tests\Wp;
use Sonoquill\Tests\WpTestCase;

/**
 * "Repeat editing": visible at once, one run instead of two, nothing left
 * over from the previous version, and an e-mail when it is done.
 */
#[RunTestsInSeparateProcesses]
final class RepeatedEditTest extends WpTestCase
{
    private function key(array $settings = []): void
    {
        define(KeyStore::CONSTANT, Crypto::generateKeyBase64());
        $this->settings($settings + ['podcast_language' => 'de', 'anthropic_api_key' => KeyStore::crypto()->encrypt('sk-test')]);
    }

    private function finished(array $fields = []): int
    {
        return $this->episode($fields + [
            'status'            => EpisodeStatus::GATE_FAILED,
            'auto_chain'        => 1,
            'source_text'       => 'Am 23. September.',
            'script_text'       => 'Alte Fassung.',
            'episode_title'     => 'Herbst',
            'factcheck_json'    => '[{"schwere":"hoch"}]',
            'sourcecheck_json'  => '{"befunde":[]}',
            'diff_acknowledged' => '["fakt:0","zahl:23"]',
            'text_notified_at'  => '2026-12-28 06:42:23',
        ]);
    }

    /** @return array<string,mixed> */
    private static function message(string $text, string $stop = 'end_turn'): array
    {
        return ['model' => 'claude-opus-5-6', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => $stop, 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]];
    }

    private static function http(array $body): array
    {
        return ['response' => ['code' => 200], 'body' => (string) json_encode($body)];
    }

    public function testTheStateChangesWithTheClick(): void
    {
        $id = $this->finished();
        self::assertTrue(Scheduler::queueRedigat($id));

        $episode = EpisodeRepository::find($id);
        self::assertSame(EpisodeStatus::REDIGAT_RUNNING, $episode['status']);
        $current = Workflow::current(Workflow::stations($episode));
        self::assertSame(Workflow::SKRIPT, $current['key'], 'Not "text approval" of the old version.');
        self::assertFalse(Workflow::needsHuman($episode, $current['key']));
        self::assertFalse(Approval::approveText($id, 'Jane'));
    }

    public function testALateFactCheckDoesNotEndTheRunningEdit(): void
    {
        $id = $this->finished(['status' => EpisodeStatus::REDIGAT_RUNNING]);
        Gate::evaluate($id);

        self::assertSame(EpisodeStatus::REDIGAT_RUNNING, EpisodeRepository::find($id)['status']);
    }

    public function testNothingOfThePreviousVersionRemains(): void
    {
        $this->key(['anthropic_batch' => false]);
        $id = $this->finished();
        Wp::$http = static fn (): array => self::http(self::message('Am dreiundzwanzigsten September.'));

        Redigat::run($id);

        $episode = EpisodeRepository::find($id);
        self::assertSame('Am dreiundzwanzigsten September.', $episode['script_text']);
        self::assertSame('[]', $episode['diff_acknowledged']);
        self::assertNull($episode['factcheck_json']);
        self::assertNull($episode['sourcecheck_json']);
        self::assertNull($episode['text_notified_at']);
        self::assertSame(EpisodeStatus::AWAITING_TEXT, $episode['status']);
        self::assertNotContains([Scheduler::HOOK_SOURCECHECK, [$id]], Wp::$scheduled, 'Opt-in.');
    }

    public function testADictionaryChangeDoesNotOrderASecondBatch(): void
    {
        $this->key(['anthropic_batch' => true]);
        $id = $this->finished();
        $client = AnthropicClient::fromSettings('redigat');
        $batches = 0;
        Wp::$http = static function () use (&$batches): array {
            $batches++;

            return self::http(['id' => 'msgbatch_' . $batches]);
        };
        $call = static fn (string $terms) => BatchGate::complete($client, $id, 'redigat', 'hook', 'Prompt. ' . $terms, 'Vorlage', [], 'Prompt.');

        foreach (['Sirius', 'Sirius, Prokyon'] as $terms) {
            try {
                $call($terms);
                self::fail('Should be waiting.');
            } catch (PendingBatch) {
            }
        }
        self::assertSame(1, $batches);
        self::assertTrue(BatchGate::isPending($id, 'redigat'));
        self::assertFalse(BatchGate::isPending($id, 'metadaten'));

        $this->finishBatches(self::message('Neu.'));
        self::assertSame('Neu.', $call('Sirius, Prokyon, Kapella')->text);
        self::assertSame(1, $batches);

        // Used up: repeating asks the model again.
        BatchGate::forget($id, 'redigat');
        $this->expectException(PendingBatch::class);
        try {
            $call('Sirius');
        } finally {
            self::assertSame(2, $batches);
        }
    }

    public function testAnUnusableBatchAnswerIsNotHandedOutAgain(): void
    {
        $this->key(['anthropic_batch' => true]);
        $id = $this->finished();
        $client = AnthropicClient::fromSettings('redigat');
        $batches = 0;
        Wp::$http = static function () use (&$batches): array {
            $batches++;

            return self::http(['id' => 'msgbatch_' . $batches]);
        };
        $call = static fn () => BatchGate::complete($client, $id, 'redigat', 'hook', 'Prompt', 'Vorlage');

        try {
            $call();
        } catch (PendingBatch) {
        }
        $this->finishBatches(self::message('halb', 'max_tokens'));
        try {
            $call();
            self::fail('Should fail.');
        } catch (AnthropicException) {
        }
        try {
            $call();
        } catch (PendingBatch) {
        }
        self::assertSame(2, $batches);
    }

    private function finishBatches(array $message): void
    {
        foreach (Wp::$options as $name => $state) {
            if (is_array($state) && ($state['status'] ?? '') === 'laeuft') {
                Wp::$options[$name] = ['status' => 'fertig', 'nachricht' => $message, 'fertig' => time()] + $state;
            }
        }
        Wp::$options['aaspf_batch_offen'] = [];
    }

    public function testTheMailWaitsForTheNewMetadataAndSaysWhichVersion(): void
    {
        $id = $this->finished([
            'factcheck_json'   => '[]',
            'text_notified_at' => null,
            'run_log'          => (string) json_encode([
                ['schritt' => 'redigat', 'text' => 'Sprechskript erzeugt: 100 Zeichen.'],
                ['schritt' => 'redigat', 'text' => 'Spoken script generated: 100 characters.'],
                ['schritt' => 'redigat', 'text' => 'Scheduled.'],
            ]),
        ]);

        // The title still stems from the previous version.
        Wp::$queued = [[Scheduler::HOOK_METADATA, [$id]], [Scheduler::HOOK_FACTCHECK, [$id]]];
        Notifier::maybeTextReady($id, Scheduler::HOOK_FACTCHECK);
        self::assertCount(0, Wp::$mails);

        Wp::$queued = [[Scheduler::HOOK_METADATA, [$id]]];
        Notifier::maybeTextReady($id, Scheduler::HOOK_METADATA);
        self::assertCount(1, Wp::$mails);
        self::assertStringContainsString('Version 2', Wp::$mails[0][1]);

        Notifier::maybeTextReady($id, Scheduler::HOOK_METADATA);
        self::assertCount(1, Wp::$mails, 'Once per version.');
    }
}

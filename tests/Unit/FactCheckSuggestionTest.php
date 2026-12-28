<?php
declare(strict_types=1);

namespace Sonoquill\Tests\Unit;

use Sonoquill\Ai\FactCheckPrompt;
use Sonoquill\Db\EpisodeRepository;
use Sonoquill\Db\EpisodeStatus;
use Sonoquill\Pipeline\FactCheck;
use Sonoquill\Pipeline\Gate;
use Sonoquill\Pipeline\Suggestions;
use Sonoquill\Tests\WpTestCase;

/**
 * Corrections of the fact check, accepted with one click.
 */
final class FactCheckSuggestionTest extends WpTestCase
{
    private const WRONG = 'Venus wandert durch den Krebs.';
    private const RIGHT = 'Venus wandert durch die Zwillinge.';

    private function venus(array $finding): int
    {
        $this->settings(['podcast_language' => 'de']);

        return $this->episode([
            'status'         => EpisodeStatus::GATE_FAILED,
            'source_text'    => 'Venus in den Zwillingen.',
            'script_text'    => 'Guten Abend. ' . self::WRONG,
            'factcheck_json' => (string) json_encode([$finding + ['art' => 'verändert', 'schwere' => 'hoch']]),
        ]);
    }

    public function testAcceptingSettlesTheFinding(): void
    {
        $id = $this->venus(['stelle' => self::WRONG, 'vorschlag' => self::RIGHT]);
        self::assertSame(['fakt:0'], FactCheck::blockingKeys($id));

        $episode = EpisodeRepository::find($id);
        $result = Suggestions::apply($episode['script_text'], Suggestions::forEpisode($episode), ['fakt:0'], 'de');
        self::assertSame('Guten Abend. ' . self::RIGHT, $result['script']);

        EpisodeRepository::update($id, ['script_text' => $result['script']]);
        self::assertSame([], FactCheck::blockingKeys($id));
        self::assertFalse(Gate::evaluate($id)['blocking']);
    }

    public function testANumberTheModelInventedIsStillCaught(): void
    {
        $id = $this->venus(['stelle' => self::WRONG, 'vorschlag' => 'Venus wandert siebzehn Tage durch die Zwillinge.']);
        $episode = EpisodeRepository::find($id);
        $result = Suggestions::apply($episode['script_text'], Suggestions::forEpisode($episode), ['fakt:0'], 'de');

        self::assertSame([], $result['confirmed']);
        EpisodeRepository::update($id, ['script_text' => $result['script']]);
        self::assertTrue(Gate::evaluate($id)['blocking']);
    }

    public function testFindingsWithoutAPassageMustBeConfirmed(): void
    {
        // As stored by earlier versions.
        $id = $this->venus(['vorlage' => 'Zwillinge', 'skript' => 'Krebs']);
        self::assertSame(['fakt:0'], FactCheck::blockingKeys($id));
        self::assertFalse(Suggestions::applies(Suggestions::forEpisode(EpisodeRepository::find($id))[0], 'x'));
    }

    public function testAnInexactPassageNeitherAppliesNorCountsAsSettled(): void
    {
        $clean = Suggestions::clean(['stelle' => 'Venus wandert durch Krebs.', 'vorschlag' => self::RIGHT], self::WRONG);
        self::assertSame(['', ''], [$clean['stelle'], $clean['vorschlag']]);
        self::assertFalse(FactCheck::isSettledIn($clean, self::WRONG));

        $twice = Suggestions::clean(['stelle' => self::WRONG, 'vorschlag' => self::RIGHT], self::WRONG . ' ' . self::WRONG);
        self::assertSame('', $twice['stelle']);
    }

    public function testThePromptExplainsTheFieldsEvenWithAPromptOfOnesOwn(): void
    {
        $this->settings(['podcast_language' => 'de']);
        update_option('aaspf_prompts', ['de' => ['factcheck' => 'Eigener Prompt.']]);

        self::assertStringContainsString('**vorschlag**', FactCheckPrompt::system());
        self::assertContains('stelle', FactCheckPrompt::outputConfig()['format']['schema']['properties']['befunde']['items']['required']);
    }
}

<?php
declare(strict_types=1);

namespace Sonoquill\Tests\Unit;

use Sonoquill\Db\EpisodeRepository;
use Sonoquill\Db\EpisodeStatus;
use Sonoquill\Pipeline\Approval;
use Sonoquill\Pipeline\Gate;
use Sonoquill\Tests\WpTestCase;

/**
 * A person corrects an error of the source: the new number is not in the
 * source and must be confirmable, but never by accident.
 */
final class ConfirmedNumbersTest extends WpTestCase
{
    private function corrected(array $acknowledged = []): int
    {
        $this->settings(['podcast_language' => 'de']);

        return $this->episode([
            'status'            => EpisodeStatus::GATE_FAILED,
            'source_text'       => 'Sirius B hat 30 000 K.',
            'script_text'       => 'Sirius B hat fünfundzwanzigtausend Kelvin.',
            'factcheck_json'    => '[]',
            'diff_acknowledged' => (string) json_encode($acknowledged),
        ]);
    }

    public function testBothSidesOfTheCorrectionCanBeConfirmed(): void
    {
        $id = $this->corrected();
        self::assertTrue(Gate::evaluate($id)['blocking']);
        self::assertSame(['neu:zahl:25000', 'zahl:30000'], Gate::acknowledgeableKeys($id));

        EpisodeRepository::update($id, ['diff_acknowledged' => (string) json_encode(Gate::acknowledgeableKeys($id))]);

        self::assertFalse(Gate::evaluate($id)['blocking']);
        self::assertSame(EpisodeStatus::AWAITING_TEXT, EpisodeRepository::find($id)['status']);
        self::assertTrue(Approval::approveText($id, 'Jane'));
    }

    public function testAConfirmationWithoutThePrefixIsNotEnough(): void
    {
        $id = $this->corrected(['zahl:25000', 'zahl:30000']);

        self::assertTrue(Gate::evaluate($id)['blocking']);
    }

    public function testAnotherInventedNumberStillBlocks(): void
    {
        $id = $this->corrected(['neu:zahl:25000', 'zahl:30000']);
        EpisodeRepository::update($id, ['script_text' => 'Sirius B hat fünfundzwanzigtausend Kelvin und siebzehn Monde.']);

        self::assertTrue(Gate::evaluate($id)['blocking']);
        self::assertFalse(Approval::approveText($id, 'Jane'));
    }
}

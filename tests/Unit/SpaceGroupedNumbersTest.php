<?php
declare(strict_types=1);

namespace Sonoquill\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sonoquill\Numbers\NumberDiff;
use Sonoquill\Numbers\NumberExtractor;

/**
 * "30 000 K" in the source was read as 30 and 0, so the correct
 * "dreißigtausend" counted as invented and blocked the approval.
 */
final class SpaceGroupedNumbersTest extends TestCase
{
    /** @return array<string,array{0:string,1:list<string>}> */
    public static function german(): array
    {
        return [
            'ordinary space'      => ['Sirius B hat 30 000 K.', ['zahl:30000']],
            'no-break space'      => ["rund 30\u{A0}000 Kelvin", ['zahl:30000']],
            'narrow no-break'     => ["rund 25\u{202F}200 Kelvin", ['zahl:25200']],
            'thin space'          => ["rund 9\u{2009}400 Kelvin", ['zahl:9400']],
            'four digits, zeros'  => ['etwa 2 000 Jahre', ['zahl:2000']],
            'two groups'          => ['1 392 700 Kilometer', ['zahl:1392700']],
            'negative'            => ['minus 10 000 Meter', ['zahl:-10000']],
            'decimals'            => ["25\u{A0}200,5 Kelvin", ['zahl:25200.5']],
            'end of sentence'     => ['Es sind 30 000.', ['zahl:30000']],
            // Two numbers next to each other stay two numbers.
            'aperture and length' => ['Blende 5 100 mm', ['zahl:5', 'zahl:100']],
            'year and number'     => ['Im Jahr 2026 100 Besucher', ['zahl:2026', 'zahl:100']],
            'decimal in front'    => ['f 2,8 200 mm', ['zahl:2.8', 'zahl:200']],
            'list of values'      => ['Bilder 12, 345 und 678', ['zahl:12', 'zahl:345', 'zahl:678']],
            'four digits after'   => ['30 0001', ['zahl:30', 'zahl:1']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('german')]
    public function testGerman(string $text, array $expected): void
    {
        self::assertSame($expected, array_map('strval', array_keys(NumberExtractor::counted($text, 'de'))));
    }

    public function testTimesAndDatesAreUntouched(): void
    {
        $plain = NumberExtractor::counted('Am 23. September um 20:04 Uhr', 'de');
        self::assertSame($plain, NumberExtractor::counted("Am 23.\u{A0}September um 20:04\u{A0}Uhr", 'de'));
    }

    public function testEnglish(): void
    {
        self::assertSame(['zahl:30000'], array_keys(NumberExtractor::counted("about 30\u{202F}000 K", 'en')));
        self::assertSame(['zahl:30000'], array_keys(NumberExtractor::counted('about 30 000 K', 'en')));
        self::assertSame(['zahl:25200.5'], array_keys(NumberExtractor::counted('about 25 200.5 K', 'en')));
    }

    public function testTheSpokenFormMatches(): void
    {
        $diff = NumberDiff::compare('Sirius B hat eine Oberflächentemperatur von 30 000 K.', 'Mit dreißigtausend Kelvin ist er heiß.', 'de');

        self::assertFalse($diff->isBlockingAfter([]));
        self::assertSame([], $diff->invented);
        self::assertSame([], $diff->missing);
    }
}

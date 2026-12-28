<?php
declare(strict_types=1);

namespace Sonoquill\Ai;

/**
 * Content-level verification of the spoken script against the source.
 *
 * Complements the number diff, does not replace it. The number diff is
 * deterministic and blocks hard — deliberately so, because a
 * safeguard based on a rule is preferable to one that relies on the model
 * behaving well. But it only sees numbers. Whether Venus moves through
 * Cancer instead of Gemini is something it does not notice.
 *
 * This check catches exactly that. Because it comes from a model itself,
 * it does not block on its own: serious findings must be confirmed, and
 * the decision is made by hand.
 */
final class FactCheckPrompt
{
    /**
     * The system prompt, see Prompts: edited, from the prompt directory
     * or bundled (prompts/<language>/factcheck.md).
     *
     * @throws AnthropicException
     */
    public static function system(): string
    {
        return Prompts::get('factcheck') . "\n\n" . self::fields();
    }

    /**
     * The fields that make a correction applicable with one click. Part of the
     * output format, not of the editable prompt: prompts of one's own were
     * written before these fields existed and would not explain them.
     */
    private static function fields(): string
    {
        return \Sonoquill\Settings\Options::isGerman()
            ? "Zwei weitere Felder je Befund, damit sich die Korrektur übernehmen lässt:\n\n"
                . "- **stelle**: der betroffene vollständige Satz aus dem Sprechskript, Zeichen für Zeichen abgeschrieben. "
                . "Er wird maschinell gesucht. Bei „fehlt“: der Satz, an den die fehlende Aussage am besten anschließt.\n"
                . "- **vorschlag**: der Text, der diesen Satz ersetzt. Berichtige nur den Fehler, nach der Vorlage und im Ton des Skripts, "
                . "und lass alles andere unverändert. Bei „fehlt“: derselbe Satz und danach die ergänzte Aussage. Bei „erfunden“: der Satz ohne "
                . "die erfundene Aussage. Ist der ganze Satz erfunden, nimm in „stelle“ den Satz davor mit auf und gib im Vorschlag nur diesen zurück. Zahlen in Worten, keine Ziffern. Leer, wenn sich keine sinnvolle Fassung angeben lässt."
            : "Two more fields for each finding, so that the correction can be accepted:\n\n"
                . "- **stelle** (passage): the complete sentence of the spoken script concerned, copied character by character. "
                . "It is searched for automatically. For \"fehlt\": the sentence after which the missing statement fits best.\n"
                . "- **vorschlag** (suggestion): the text that replaces this sentence, in the language of the script. Correct only the mistake, "
                . "following the source and in the tone of the script, and leave everything else unchanged. For \"fehlt\": the same sentence followed by the added "
                . "statement. For \"erfunden\": the sentence without the invented statement. If the whole sentence is invented, include the sentence before it in \"stelle\" and return only that one as the suggestion. Numbers in words, no digits. Empty if there is no sensible wording.";
    }

    public static function user(string $source, string $script): string
    {
        // German wording for German podcasts, English for every other language.
        $en = !\Sonoquill\Settings\Options::isGerman();

        return ($en ? "## Source, the fact script\n\n" : "## Vorlage, das Faktenskript\n\n") . trim($source)
            . ($en ? "\n\n---\n\n## Spoken script, to check\n\n" : "\n\n---\n\n## Sprechskript, zu prüfen\n\n") . trim($script);
    }

    /**
     * @return array<string,mixed>
     */
    public static function outputConfig(): array
    {
        return [
            'format' => [
                'type'   => 'json_schema',
                'schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'befunde' => [
                            'type'  => 'array',
                            'items' => [
                                'type'       => 'object',
                                'properties' => [
                                    'art'        => ['type' => 'string', 'enum' => ['verändert', 'fehlt', 'erfunden']],
                                    'schwere'    => ['type' => 'string', 'enum' => ['hoch', 'mittel', 'niedrig']],
                                    'vorlage'    => ['type' => 'string'],
                                    'skript'     => ['type' => 'string'],
                                    'begruendung'=> ['type' => 'string'],
                                    'stelle'     => ['type' => 'string'],
                                    'vorschlag'  => ['type' => 'string'],
                                ],
                                'required'             => ['art', 'schwere', 'vorlage', 'skript', 'begruendung', 'stelle', 'vorschlag'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'required'             => ['befunde'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }
}

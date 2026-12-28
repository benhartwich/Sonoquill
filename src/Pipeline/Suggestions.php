<?php
declare(strict_types=1);

namespace Sonoquill\Pipeline;

use Sonoquill\Numbers\DiffResult;
use Sonoquill\Numbers\NumberExtractor;
use Sonoquill\Numbers\ScriptGuard;

/**
 * Suggested wordings of the fact check and the source check, accepted with
 * one click.
 *
 * Each names a sentence of the script (`stelle`) and its replacement
 * (`vorschlag`). Only a passage that occurs exactly once can be replaced;
 * everything else stays with the person.
 */
final class Suggestions
{
    /**
     * All findings with a suggestion, from both checks, with their keys.
     *
     * @param array<string,mixed> $episode
     *
     * @return list<array<string,mixed>>
     */
    public static function forEpisode(array $episode): array
    {
        return array_merge(SourceCheck::findings($episode), FactCheck::findings($episode));
    }

    /**
     * Clears what cannot be used: a passage that is not in the script exactly
     * once, a suggestion that changes nothing or that the script check would
     * stop itself (digits).
     *
     * @param array<string,mixed> $finding
     *
     * @return array<string,mixed>
     */
    public static function clean(array $finding, string $script): array
    {
        $finding['stelle'] = trim((string) ($finding['stelle'] ?? ''));
        $finding['vorschlag'] = trim((string) ($finding['vorschlag'] ?? ''));

        if ($finding['stelle'] === '' || substr_count($script, $finding['stelle']) !== 1) {
            $finding['stelle'] = '';
            $finding['vorschlag'] = '';
        }
        if ($finding['vorschlag'] === $finding['stelle'] || ScriptGuard::isBlocking($finding['vorschlag'])) {
            $finding['vorschlag'] = '';
        }

        return $finding;
    }

    /**
     * Can this suggestion be accepted in this script?
     *
     * @param array<string,mixed> $finding
     */
    public static function applies(array $finding, string $script): bool
    {
        return (string) ($finding['stelle'] ?? '') !== ''
            && (string) ($finding['vorschlag'] ?? '') !== ''
            && substr_count($script, (string) $finding['stelle']) === 1;
    }

    /**
     * Puts the chosen suggestions into the script.
     *
     * For the source check, accepting is also the confirmation of its numbers:
     * the person has seen the old value, the new one and the source. Not so for
     * the fact check — its corrections come from the source text, so a number
     * that is not in there would be a mistake of the model. The number diff
     * has to catch it.
     *
     * @param list<array<string,mixed>> $findings
     * @param list<string>              $chosen Keys of the suggestions to accept.
     *
     * @return array{script:string,applied:list<string>,confirmed:list<string>}
     */
    public static function apply(string $script, array $findings, array $chosen, string $language): array
    {
        $applied = [];
        $confirmed = [];

        foreach ($findings as $finding) {
            $key = (string) ($finding['key'] ?? '');
            if (!in_array($key, $chosen, true) || !self::applies($finding, $script)) {
                continue;
            }

            $old = (string) $finding['stelle'];
            $new = (string) $finding['vorschlag'];
            $script = str_replace($old, $new, $script);
            $applied[] = $key;

            if (!str_starts_with($key, SourceCheck::KEY_PREFIX)) {
                continue;
            }

            $before = NumberExtractor::counted($old, $language);
            $after = NumberExtractor::counted($new, $language);
            foreach (array_keys(array_diff_key($after, $before)) as $number) {
                $confirmed[] = DiffResult::INVENTED_PREFIX . $number;
            }
            foreach (array_keys(array_diff_key($before, $after)) as $number) {
                $confirmed[] = (string) $number;
            }
        }

        return ['script' => $script, 'applied' => $applied, 'confirmed' => array_values(array_unique($confirmed))];
    }
}

<?php
declare(strict_types=1);

namespace Sonoquill\Pipeline;

use Sonoquill\Ai\AnthropicClient;
use Sonoquill\Ai\SourceCheckPrompt;
use Sonoquill\Ai\WebSearch;
use Sonoquill\Db\EpisodeRepository;
use Sonoquill\Numbers\DiffResult;
use Sonoquill\Numbers\NumberExtractor;
use Sonoquill\Numbers\ScriptGuard;
use Sonoquill\Settings\Options;

/**
 * Compares lasting facts in the spoken script with sources on the web.
 *
 * The number diff and the fact check both measure the script against the
 * source text. If the source itself is wrong, both are satisfied: in January
 * 2027 the yearbook gave Sirius B 30,000 K, the script repeated it faithfully,
 * and every check was green — although any search returns about 25,200 K.
 *
 * Nothing is changed silently. A contradiction is shown with the link and a
 * suggested wording; a person accepts it with one click or keeps the text.
 * The model cannot invent a source: the link must be one that the search
 * really returned, and the passage must be in the script word for word.
 */
final class SourceCheck
{
    /** Prefix of the keys under which contradictions are confirmed. */
    public const KEY_PREFIX = 'web:';

    public const STEP = 'quellenpruefung';

    private const MAX_SEARCHES = 6;

    public static function enabled(): bool
    {
        return Options::flag('source_check');
    }

    public static function run(int $episodeId): void
    {
        $episode = EpisodeRepository::find($episodeId);
        if ($episode === null) {
            return;
        }

        $script = trim((string) ($episode['script_text'] ?? ''));
        if ($script === '') {
            return;
        }

        try {
            $client = AnthropicClient::fromSettings(self::STEP);
            $check = self::check($client, $script);

            EpisodeRepository::addCost($episodeId, $check['cents']);

            // The text may have been edited during the search: only passages that
            // are still there count.
            $current = (string) ((EpisodeRepository::find($episodeId) ?? [])['script_text'] ?? '');
            $check['findings'] = array_values(array_filter(
                $check['findings'],
                static fn (array $f): bool => self::isOpenIn($f, $current)
            ));

            EpisodeRepository::update($episodeId, ['sourcecheck_json' => (string) wp_json_encode([
                'befunde' => $check['findings'],
                'suchen'  => $check['queries'],
                'zeit'    => current_time('mysql'),
            ])]);

            EpisodeRepository::log($episodeId, self::STEP, sprintf(
                /* translators: 1: number of contradictions, 2: number of discarded findings, 3: number of web searches, 4: estimated cost in US cents */
                __('%1$d statements contradicted by external sources, %2$d findings discarded for lack of evidence. %3$d web searches, estimated %4$s US cents.', 'sonoquill'),
                count($check['findings']),
                $check['dropped'],
                $check['searches'],
                number_format_i18n($check['cents'], 2)
            ));

            Gate::evaluate($episodeId);
        } catch (\Throwable $e) {
            // A supplementary check must not hold up the episode, but it must not
            // look as if it had found nothing either.
            EpisodeRepository::update($episodeId, ['sourcecheck_json' => (string) wp_json_encode([
                'befunde' => [],
                'fehler'  => $e->getMessage(),
                'zeit'    => current_time('mysql'),
            ])]);
            // Without the reason: a word such as "failed" in it would mark the whole
            // run as stuck (RunLog). The reason is in the script tab and in the mail.
            EpisodeRepository::log($episodeId, self::STEP, __('The text was not checked against external sources; the reason is in the Speech script tab.', 'sonoquill'));
        }

        \Sonoquill\Notify\Notifier::maybeTextReady($episodeId, Scheduler::HOOK_SOURCECHECK);
    }

    /**
     * The check itself, without an episode.
     *
     * @return array{findings:list<array<string,string>>,dropped:int,searches:int,queries:list<string>,cents:float}
     *
     * @throws \Sonoquill\Ai\AnthropicException
     */
    public static function check(AnthropicClient $client, string $script): array
    {
        /**
         * Filter: the most web searches one source check may use (about one US cent each, plus tokens).
         *
         * @param int $max Default 6.
         */
        $max = max(1, (int) apply_filters('sonoquill_source_check_searches', self::MAX_SEARCHES));

        $result = WebSearch::ask(
            $client,
            SourceCheckPrompt::system(),
            SourceCheckPrompt::user(NumberExtractor::stripBreaks($script)),
            $max,
            ['output_config' => SourceCheckPrompt::outputConfig() + ['effort' => 'medium'], 'max_tokens' => 32000]
        );

        [$findings, $dropped] = self::accept((array) ($result['data']['befunde'] ?? []), $script, $result['urls']);

        return [
            'findings' => $findings,
            'dropped'  => $dropped,
            'searches' => $result['searches'],
            'queries'  => $result['queries'],
            'cents'    => $result['cents'],
        ];
    }

    /**
     * Keeps only findings whose passage and link can be verified.
     *
     * @param array<int,mixed>   $raw
     * @param array<string,true> $urls Normalised links from the search results.
     *
     * @return array{0:list<array<string,string>>,1:int}
     */
    public static function accept(array $raw, string $script, array $urls): array
    {
        $kept = [];
        $dropped = 0;

        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $finding = [];
            foreach (['schwere', 'stelle', 'wert_skript', 'wert_quelle', 'quelle_url', 'quelle_titel', 'begruendung', 'vorschlag'] as $field) {
                $finding[$field] = trim((string) ($entry[$field] ?? ''));
            }

            if ($finding['stelle'] === ''
                || substr_count($script, $finding['stelle']) !== 1
                || preg_match('#^https?://#i', $finding['quelle_url']) !== 1
                || !isset($urls[WebSearch::normalizeUrl($finding['quelle_url'])])) {
                $dropped++;
                continue;
            }

            // A suggestion that would itself be stopped by the script check, or
            // that changes nothing, is not offered.
            if ($finding['vorschlag'] === $finding['stelle'] || ScriptGuard::isBlocking($finding['vorschlag'])) {
                $finding['vorschlag'] = '';
            }

            $finding['key'] = self::KEY_PREFIX . substr(md5($finding['stelle'] . '|' . $finding['wert_quelle']), 0, 12);
            $kept[] = $finding;
        }

        return [$kept, $dropped];
    }

    /**
     * @param array<string,mixed> $episode
     *
     * @return list<array<string,string>> All findings, including those already resolved in the text.
     */
    public static function findings(array $episode): array
    {
        $data = EpisodeRepository::decodeMap($episode['sourcecheck_json'] ?? null);

        return array_values(array_filter((array) ($data['befunde'] ?? []), 'is_array'));
    }

    /**
     * Why the check did not run through, or ''.
     *
     * @param array<string,mixed> $episode
     */
    public static function failure(array $episode): string
    {
        return (string) (EpisodeRepository::decodeMap($episode['sourcecheck_json'] ?? null)['fehler'] ?? '');
    }

    /**
     * A finding is settled as soon as its passage has been changed.
     *
     * @param array<string,string> $finding
     */
    public static function isOpenIn(array $finding, string $script): bool
    {
        return ($finding['stelle'] ?? '') !== '' && str_contains($script, $finding['stelle']);
    }

    /**
     * Keys of the serious contradictions that are still in the text.
     *
     * @param array<string,mixed> $episode
     *
     * @return list<string>
     */
    public static function blockingKeys(array $episode): array
    {
        $script = (string) ($episode['script_text'] ?? '');
        $keys = [];

        foreach (self::findings($episode) as $finding) {
            if (($finding['schwere'] ?? '') === 'hoch' && self::isOpenIn($finding, $script)) {
                $keys[] = (string) ($finding['key'] ?? '');
            }
        }

        return array_values(array_filter($keys));
    }

    /**
     * Puts the suggested wordings of the chosen findings into the script.
     *
     * Accepting a suggestion is the confirmation for its numbers: the person
     * has seen the old value, the new one and the source. So the number diff
     * does not ask about the same two numbers again.
     *
     * @param list<array<string,string>> $findings
     * @param list<string>               $chosen   Keys of the suggestions to accept.
     *
     * @return array{script:string,applied:list<string>,confirmed:list<string>}
     */
    public static function apply(string $script, array $findings, array $chosen, string $language): array
    {
        $applied = [];
        $confirmed = [];

        foreach ($findings as $finding) {
            $key = (string) ($finding['key'] ?? '');
            $old = (string) ($finding['stelle'] ?? '');
            $new = (string) ($finding['vorschlag'] ?? '');
            if (!in_array($key, $chosen, true) || $old === '' || $new === '' || substr_count($script, $old) !== 1) {
                continue;
            }

            $script = str_replace($old, $new, $script);
            $applied[] = $key;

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

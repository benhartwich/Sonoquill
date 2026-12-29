<?php
declare(strict_types=1);

namespace Sonoquill\Ai;

use Sonoquill\Settings\Options;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for the run log and e-mails; they are escaped where they are displayed.

/**
 * One question to the model with its web search switched on.
 *
 * Always a direct call, never a batch: a long search is interrupted by the
 * API with `pause_turn` and has to be continued, which in a batch would mean
 * another wait of up to an hour each time.
 */
final class WebSearch
{
    private const MAX_CONTINUATIONS = 4;

    /** Ten US dollars per thousand searches. */
    private const CENTS_PER_SEARCH = 1.0;

    /**
     * @param array<string,mixed> $options Further request fields; output_config must enforce JSON.
     *
     * @return array{data:array<string,mixed>,urls:array<string,true>,queries:list<string>,searches:int,cents:float}
     *
     * @throws AnthropicException
     */
    public static function ask(AnthropicClient $client, string $system, string $user, int $maxSearches, array $options): array
    {
        $payload = $client->payload($system, $user, $options + [
            'tools' => [[
                // The variant without dynamic filtering: with the newer one the
                // model calls the search from its own code and can use up
                // max_uses without ever seeing a result.
                'type'     => 'web_search_20250305',
                'name'     => 'web_search',
                'max_uses' => $maxSearches,
            ]],
        ]);

        $urls = [];
        $queries = [];
        $searches = 0;
        $cents = 0.0;
        $reminded = false;

        for ($round = 0; ; $round++) {
            $decoded = $client->send($payload, 600);

            $count = (int) ($decoded['usage']['server_tool_use']['web_search_requests'] ?? 0);
            $searches += $count;
            $cents += $count * self::CENTS_PER_SEARCH + Pricing::cents(
                (string) ($decoded['model'] ?? ''),
                (int) ($decoded['usage']['input_tokens'] ?? 0),
                (int) ($decoded['usage']['output_tokens'] ?? 0),
                (int) ($decoded['usage']['cache_creation_input_tokens'] ?? 0),
                (int) ($decoded['usage']['cache_read_input_tokens'] ?? 0)
            );

            foreach ((array) ($decoded['content'] ?? []) as $block) {
                if (!is_array($block)) {
                    continue;
                }
                if (($block['type'] ?? '') === 'server_tool_use' && trim((string) ($block['input']['query'] ?? '')) !== '') {
                    $queries[] = trim((string) $block['input']['query']);
                }
                // On an error, content is an object with error_code instead of a list.
                if (($block['type'] ?? '') === 'web_search_tool_result' && is_array($block['content'] ?? null) && array_is_list($block['content'])) {
                    foreach ($block['content'] as $hit) {
                        if (is_array($hit) && isset($hit['url'])) {
                            $urls[self::normalizeUrl((string) $hit['url'])] = true;
                        }
                    }
                }
            }

            $stop = (string) ($decoded['stop_reason'] ?? '');
            $content = (array) ($decoded['content'] ?? []);

            // The search is only offered to the model. If it believes it knows
            // the facts, it answers from memory; one explicit reminder follows.
            if ($stop === 'end_turn' && $searches === 0 && !$reminded && $content !== []) {
                $reminded = true;
                $payload['messages'][] = ['role' => 'assistant', 'content' => $content];
                $payload['messages'][] = ['role' => 'user', 'content' => self::reminder()];
                continue;
            }

            if ($stop !== 'pause_turn') {
                break;
            }
            if ($round >= self::MAX_CONTINUATIONS) {
                throw new AnthropicException(__('The web search did not come to an end.', 'sonoquill'));
            }

            // To continue, the answer so far goes back unchanged.
            $payload['messages'][] = ['role' => 'assistant', 'content' => $content];
        }

        if ($searches === 0) {
            throw new AnthropicException(__('The model did not search the web.', 'sonoquill'));
        }

        $data = self::lastJson($decoded);
        if ($data === null) {
            throw new AnthropicException(sprintf(
                /* translators: %s: reason why the response ended, as reported by the API */
                __('The response was not JSON (%s).', 'sonoquill'),
                (string) ($decoded['stop_reason'] ?? '')
            ));
        }

        return ['data' => $data, 'urls' => $urls, 'queries' => $queries, 'searches' => $searches, 'cents' => round($cents, 2)];
    }

    private static function reminder(): string
    {
        return Options::isGerman()
            ? 'Du hast nicht im Web gesucht. Eine Antwort aus dem Gedächtnis genügt hier nicht. Benutze jetzt die Websuche für die wichtigsten Angaben und antworte danach noch einmal vollständig im verlangten Format.'
            : 'You have not searched the web. An answer from memory is not enough here. Use the web search now for the most important statements, then answer again in full in the required format.';
    }

    /**
     * With server tools there can be text before and between the searches.
     * The enforced JSON is the last text block.
     *
     * @param array<string,mixed> $decoded
     *
     * @return array<string,mixed>|null
     */
    public static function lastJson(array $decoded): ?array
    {
        if (($decoded['stop_reason'] ?? '') !== 'end_turn') {
            return null;
        }

        foreach (array_reverse((array) ($decoded['content'] ?? [])) as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text') {
                $data = json_decode((string) ($block['text'] ?? ''), true);

                return is_array($data) ? $data : null;
            }
        }

        return null;
    }

    public static function normalizeUrl(string $url): string
    {
        $url = (string) preg_replace('/#.*$/', '', trim($url));

        return rtrim((string) preg_replace('#^https?://(www\.)?#i', '', $url), '/');
    }
}

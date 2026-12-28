<?php
declare(strict_types=1);

namespace Sonoquill\Ai;

use Sonoquill\Settings\Options;

/**
 * Prompt and output format of the check against external sources.
 */
final class SourceCheckPrompt
{
    /**
     * @throws AnthropicException
     */
    public static function system(): string
    {
        return Prompts::get('sourcecheck');
    }

    public static function user(string $script): string
    {
        return (Options::isGerman() ? "## Sprechskript, zu prüfen\n\n" : "## Spoken script, to check\n\n") . trim($script);
    }

    /**
     * @return array<string,mixed>
     */
    public static function outputConfig(): array
    {
        $fields = ['stelle', 'wert_skript', 'wert_quelle', 'quelle_url', 'quelle_titel', 'begruendung', 'vorschlag'];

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
                                'properties' => ['schwere' => ['type' => 'string', 'enum' => ['hoch', 'niedrig']]]
                                    + array_fill_keys($fields, ['type' => 'string']),
                                'required'             => array_merge(['schwere'], $fields),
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

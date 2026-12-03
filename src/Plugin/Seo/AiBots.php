<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

/**
 * AI crawler user agents, in two groups that mean different things to a
 * business (docs/seo.md):
 *
 * - TRAINING — collect pages to train models. Blocking them does not affect
 *   classic search or AI answers.
 * - SEARCH — AI search indexes and fetches a user asked for. Blocking them
 *   removes the site from AI answers and their source links.
 *
 * Vendors add agents from time to time: this list is the one place to update
 * (patch release). Sources: each vendor's crawler documentation
 * (platform.openai.com/docs/bots, support.anthropic.com "Does Anthropic crawl
 * data from the web", developers.google.com/search/docs/crawling-indexing/
 * google-common-crawlers, support.apple.com/119829, developers.facebook.com/
 * docs/sharing/webmasters/web-crawlers, commoncrawl.org/ccbot,
 * docs.perplexity.ai/guides/bots). Checked 2026-12.
 */
final class AiBots
{
    public const TRAINING = [
        'GPTBot',
        'ClaudeBot',
        'Google-Extended',
        'Applebot-Extended',
        'Meta-ExternalAgent',
        'CCBot',
        'Bytespider',
    ];

    public const SEARCH = [
        'OAI-SearchBot',
        'ChatGPT-User',
        'Claude-SearchBot',
        'Claude-User',
        'PerplexityBot',
        'Perplexity-User',
    ];

    /**
     * User agents to block: whole groups switched off, then per-agent
     * overrides (`'GPTBot' => 'allow'`, `'SomeBot' => 'block'`).
     *
     * @param array<string, string> $agents
     * @return list<string>
     */
    public static function blocked(bool $training, bool $search, array $agents = []): array
    {
        $out = [];
        if (!$training) {
            array_push($out, ...self::TRAINING);
        }
        if (!$search) {
            array_push($out, ...self::SEARCH);
        }
        foreach ($agents as $agent => $rule) {
            $agent = trim((string) $agent);
            if ($agent === '' || preg_match('/[\s:]/', $agent)) {
                continue;
            }
            $out = array_values(array_filter($out, fn (string $a) => strcasecmp($a, $agent) !== 0));
            if (strtolower((string) $rule) === 'block') {
                $out[] = $agent;
            }
        }
        return array_values(array_unique($out));
    }
}

<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

/**
 * `/robots.txt`: the admin and sign-in paths disallowed, the sitemap's
 * absolute URL, and the AI crawler policy (AiBots). With indexing off
 * (staging) or a members-only site: `Disallow: /` for everyone and no
 * `Sitemap:` line. A physical public/robots.txt is served instead of this.
 */
final class Robots
{
    /**
     * @param list<string> $disallow paths every crawler should skip (admin, sign-in …)
     */
    public function __construct(
        private readonly Resolver $seo,
        private readonly array $disallow,
        private readonly bool $closed,
    ) {}

    public function text(): string
    {
        if (!$this->seo->indexingEnabled() || $this->closed) {
            return "User-agent: *\nDisallow: /\n";
        }
        $ai  = $this->seo->option('ai');
        $out = ['User-agent: *'];
        foreach (array_unique($this->disallow) as $path) {
            $out[] = 'Disallow: ' . $path;
        }
        if ($ai['contentSignal']) {
            $out[] = sprintf(
                'Content-Signal: search=yes, ai-input=%s, ai-train=%s',
                $ai['search'] ? 'yes' : 'no',
                $ai['training'] ? 'yes' : 'no',
            );
        }
        $out[] = 'Allow: /';
        foreach ($this->seo->option('robotsLines') as $line) {
            $out[] = $line;
        }

        foreach (AiBots::blocked($ai['training'], $ai['search'], $ai['agents']) as $agent) {
            $out[] = '';
            $out[] = 'User-agent: ' . $agent;
            $out[] = 'Disallow: /';
        }
        if ($this->seo->option('sitemap')) {
            $out[] = '';
            $out[] = 'Sitemap: ' . $this->seo->absolute('/sitemap.xml');
        }
        return implode("\n", $out) . "\n";
    }

    /** `/.well-known/tdmrep.json` (TDMRep): the text-and-data-mining reservation when training is off. */
    public function tdmrep(): ?string
    {
        $ai = $this->seo->option('ai');
        if ($ai['training']) {
            return null;
        }
        $entry = ['location' => '/*', 'tdm-reservation' => 1];
        if (($policy = (string) ($ai['tdmPolicy'] ?? '')) !== '') {
            $entry['tdm-policy'] = $policy;
        }
        return json_encode([$entry], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }
}

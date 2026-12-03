<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

/**
 * The one HTTP call the SEO plugin makes (IndexNow). Tests replace the
 * container entry with a fake.
 */
interface HttpClient
{
    /**
     * POST $body to $url; returns the HTTP status code.
     *
     * @param array<string, string> $headers
     * @throws \RuntimeException when the request cannot be made (DNS, connect, timeout)
     */
    public function post(string $url, string $body, array $headers = [], float $timeout = 5.0): int;
}

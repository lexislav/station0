<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

/** HttpClient on curl when available, else a PHP stream context. */
final class StreamHttpClient implements HttpClient
{
    public function post(string $url, string $body, array $headers = [], float $timeout = 5.0): int
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => $lines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => (int) ($timeout * 1000),
                CURLOPT_TIMEOUT_MS     => (int) ($timeout * 1000),
                CURLOPT_USERAGENT      => 'Station0',
            ]);
            $ok     = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error  = curl_error($ch);
            if ($ok === false || $status === 0) {
                throw new \RuntimeException($error !== '' ? $error : 'no response');
            }
            return $status;
        }

        $context = stream_context_create(['http' => [
            'method'          => 'POST',
            'header'          => implode("\r\n", [...$lines, 'User-Agent: Station0']),
            'content'         => $body,
            'timeout'         => $timeout,
            'ignore_errors'   => true,   // read the status of 4xx / 5xx too
            'follow_location' => 0,
        ]]);
        $result = @file_get_contents($url, false, $context);
        $status = 0;
        foreach (http_get_last_response_headers() ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];   // the last one (after any 1xx)
            }
        }
        if ($result === false && $status === 0) {
            throw new \RuntimeException(error_get_last()['message'] ?? 'request failed');
        }
        return $status;
    }
}

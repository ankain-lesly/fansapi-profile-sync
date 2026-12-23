<?php

declare(strict_types=1);

namespace App\Clients;

use App\Data\UpstreamResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;

final class OnlyFansHttpProfileSource implements ProfileSource
{
    /** @var list<string> */
    private const SENSITIVE_HEADERS = [
        'authorization',
        'cookie',
        'set-cookie',
        'app-token',
        'sign',
        'x-bc',
        'x-api-key',
    ];

    public function fetch(string $accountSlug, string $handle, ?string $fixture = null): UpstreamResponse
    {
        $baseUrl = (string) config('fansapi.upstream.base_url', 'https://onlyfans.com/api2/v2');
        $connectTimeout = (int) config('fansapi.upstream.connect_timeout', 5);
        $timeout = (int) config('fansapi.upstream.timeout', 15);
        $maxBodyBytes = max(1024, (int) config('fansapi.upstream.max_body_bytes', 262_144));

        $url = rtrim($baseUrl, '/').'/users/'.rawurlencode($handle);

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => (string) config('fansapi.upstream.user_agent', 'FansAPI-ProfileSync/1.0'),
        ];

        foreach ([
            'app-token' => config('fansapi.upstream.app_token'),
            'sign' => config('fansapi.upstream.sign'),
            'time' => config('fansapi.upstream.time'),
            'x-bc' => config('fansapi.upstream.x_bc'),
        ] as $name => $value) {
            if (is_string($value) && $value !== '') {
                $headers[$name] = $value;
            }
        }

        try {
            $response = Http::withHeaders($headers)
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->withOptions(['stream' => true])
                ->get($url);
        } catch (ConnectionException $e) {
            return new UpstreamResponse(
                statusCode: 504,
                headers: [],
                rawBody: '',
                json: null,
            );
        }

        // Low-RAM streaming read capped strictly at max_body_bytes to prevent memory spikes.
        $stream = $response->toPsrResponse()->getBody();
        $rawBody = '';
        $bytesRead = 0;

        while (! $stream->eof() && $bytesRead < $maxBodyBytes) {
            $chunk = $stream->read(min(8192, $maxBodyBytes - $bytesRead));
            if ($chunk === '') {
                break;
            }
            $rawBody .= $chunk;
            $bytesRead += strlen($chunk);
        }

        $truncated = ! $stream->eof();
        $stream->close();

        $sanitizedHeaders = $this->sanitizeHeaders($response->headers());

        if ($truncated) {
            return new UpstreamResponse(
                statusCode: 413,
                headers: $sanitizedHeaders,
                rawBody: '',
                json: null,
            );
        }

        $json = null;
        if ($rawBody !== '') {
            try {
                $decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $json = $this->normalizeOnlyFansUserPayload($decoded);
                }
            } catch (JsonException) {
                $json = null;
            }
        }

        return new UpstreamResponse(
            statusCode: $response->status(),
            headers: $sanitizedHeaders,
            rawBody: $rawBody,
            json: $json,
        );
    }

    /**
     * Map OnlyFans user API fields (e.g. favoritedCount, name, about) into the canonical structure
     * without inventing missing likes values.
     *
     * @param  array<string, mixed>  $decoded
     * @return array<string, mixed>
     */
    private function normalizeOnlyFansUserPayload(array $decoded): array
    {
        if (! array_key_exists('likes', $decoded)
            && ! (isset($decoded['profile']) && is_array($decoded['profile']) && array_key_exists('likes', $decoded['profile']))
            && array_key_exists('favoritedCount', $decoded)
        ) {
            $decoded['likes'] = $decoded['favoritedCount'];
        }

        return $decoded;
    }

    /**
     * @param  array<string, array<int, string>>  $headers
     * @return array<string, string>
     */
    private function sanitizeHeaders(array $headers): array
    {
        $clean = [];

        foreach ($headers as $name => $values) {
            if (in_array(strtolower($name), self::SENSITIVE_HEADERS, true)) {
                continue;
            }

            $clean[$name] = implode(', ', $values);
        }

        return $clean;
    }
}

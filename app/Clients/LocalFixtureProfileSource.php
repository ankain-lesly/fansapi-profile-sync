<?php

declare(strict_types=1);

namespace App\Clients;

use App\Data\UpstreamResponse;
use InvalidArgumentException;
use JsonException;

final class LocalFixtureProfileSource implements ProfileSource
{
    private readonly string $fixturesPath;

    public function __construct(?string $fixturesPath = null)
    {
        $this->fixturesPath = $fixturesPath ?? base_path('tests/Fixtures/upstream');
    }

    public function fetch(string $accountSlug, string $handle, ?string $fixture = null): UpstreamResponse
    {
        $fixtureName = $fixture ?? 'old_format_valid';
        $path = $this->fixturesPath.DIRECTORY_SEPARATOR.$fixtureName.'.json';

        if (! is_file($path)) {
            throw new InvalidArgumentException("Upstream fixture not found: {$fixtureName}");
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new InvalidArgumentException("Unable to read upstream fixture: {$fixtureName}");
        }

        /** @var array{status: int, headers?: array<string, string>, body: mixed} $decoded */
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        $statusCode = (int) $decoded['status'];
        /** @var array<string, string> $headers */
        $headers = is_array($decoded['headers'] ?? null) ? $decoded['headers'] : [];
        $body = $decoded['body'] ?? '';

        if (is_array($body)) {
            $rawBody = json_encode($body, JSON_THROW_ON_ERROR);
            $json = $body;
        } else {
            $rawBody = is_string($body) ? $body : '';
            $json = null;

            if ($rawBody !== '') {
                try {
                    $parsed = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
                    $json = is_array($parsed) ? $parsed : null;
                } catch (JsonException) {
                    $json = null;
                }
            }
        }

        return new UpstreamResponse(
            statusCode: $statusCode,
            headers: $headers,
            rawBody: $rawBody,
            json: $json,
        );
    }
}

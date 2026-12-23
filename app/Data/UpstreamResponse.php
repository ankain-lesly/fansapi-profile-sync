<?php

declare(strict_types=1);

namespace App\Data;

final readonly class UpstreamResponse
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    public function __construct(
        public int $statusCode,
        public array $headers,
        public string $rawBody,
        public ?array $json,
    ) {}
}

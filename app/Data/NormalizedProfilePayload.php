<?php

declare(strict_types=1);

namespace App\Data;

final readonly class NormalizedProfilePayload
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public int $likes,
        public ?int $revision,
        public ?string $displayName = null,
        public ?string $bio = null,
        public array $metadata = [],
    ) {}
}

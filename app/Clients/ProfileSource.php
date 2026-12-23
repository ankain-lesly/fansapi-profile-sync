<?php

declare(strict_types=1);

namespace App\Clients;

use App\Data\UpstreamResponse;

interface ProfileSource
{
    public function fetch(string $accountSlug, string $handle, ?string $fixture = null): UpstreamResponse;
}

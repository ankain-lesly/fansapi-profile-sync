<?php

declare(strict_types=1);

namespace App\Actions;

use App\Clients\ProfileSource;
use App\Models\Profile;
use App\Models\SyncAttempt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

final class LegacyBrokenSyncProfileAction
{
    public function __construct(
        private readonly ProfileSource $source,
    ) {}

    public function execute(
        Profile $profile,
        ?string $fixture = null,
        ?string $jobUuid = null,
        int $attemptNumber = 1,
        ?string $enqueuedAt = null,
        int $rateLimitStallMicros = 150_000,
    ): SyncAttempt {
        $profile->loadMissing('account');
        $startedAt = now();

        $response = $this->source->fetch(
            accountSlug: $profile->account->slug,
            handle: $profile->handle,
            fixture: $fixture,
        );

        // Reproduce unisolated rate-limit worker stall delaying other accounts in legacy mode.
        if ($response->statusCode === 429 && $rateLimitStallMicros > 0) {
            usleep($rateLimitStallMicros);
        }

        // BUG 1: Reads `likes` ONLY from top-level JSON and defaults missing/error values to 0.
        $likes = (int) ($response->json['likes'] ?? 0);

        // BUG 2: Unconditionally overwrites stored profile data and marks every response successful.
        $update = [
            'likes' => $likes,
            'last_attempted_at' => $startedAt,
            'last_succeeded_at' => now(),
            'last_failed_at' => null,
            'last_error_code' => null,
            'last_error_message' => null,
        ];

        if (isset($response->json['revision']) && is_numeric($response->json['revision'])) {
            $update['revision'] = (int) $response->json['revision'];
        }

        $profile->forceFill($update)->save();

        $attempt = SyncAttempt::create([
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'mode' => 'legacy',
            'job_uuid' => $jobUuid,
            'attempt_number' => $attemptNumber,
            // BUG 3: Reports queue job completion as a successful refresh regardless of HTTP/payload validity.
            'status' => 'succeeded',
            'http_status' => $response->statusCode,
            'error_code' => null,
            'enqueued_at' => $enqueuedAt !== null ? Carbon::parse($enqueuedAt) : null,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ]);

        Log::warning('profile.refresh.legacy_completed', [
            'account' => $profile->account->slug,
            'profile' => $profile->handle,
            'job_id' => $jobUuid,
            'attempt' => $attemptNumber,
            'mode' => 'legacy',
            'http_status' => $response->statusCode,
            'stored_likes' => $profile->likes,
        ]);

        return $attempt;
    }
}

<?php

declare(strict_types=1);

namespace App\Actions;

use App\Clients\ProfileSource;
use App\Data\InvalidProfilePayloadException;
use App\Data\ProfilePayloadNormalizer;
use App\Models\Profile;
use App\Models\SyncAttempt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class SyncProfileAction
{
    public const HIGH_LIKES_THRESHOLD = 100_000;

    public const HIGH_LIKES_REFRESH_HOURS = 24;

    public const STANDARD_REFRESH_HOURS = 72;

    public function __construct(
        private readonly ProfileSource $source,
        private readonly ProfilePayloadNormalizer $normalizer,
    ) {}

    public function execute(
        Profile $profile,
        ?string $fixture = null,
        ?string $jobUuid = null,
        int $attemptNumber = 1,
        ?string $enqueuedAt = null,
        ?ProfileSource $sourceOverride = null,
        bool $clearPendingOnFailure = true,
    ): SyncAttempt {
        $profile->loadMissing('account');
        $startedAt = now();
        $source = $sourceOverride ?? $this->source;

        $response = $source->fetch(
            accountSlug: $profile->account->slug,
            handle: $profile->handle,
            fixture: $fixture,
        );

        try {
            $payload = $this->normalizer->normalize($response);
        } catch (InvalidProfilePayloadException $exception) {
            $finishedAt = now();

            $failureUpdate = [
                'last_attempted_at' => $startedAt,
                'last_failed_at' => $finishedAt,
                'last_error_code' => $exception->errorCode,
                'last_error_message' => $exception->getMessage(),
            ];

            if ($clearPendingOnFailure) {
                $failureUpdate['refresh_queued_at'] = null;
            }

            // Preserves last valid likes, revision, metadata, and last_succeeded_at untouched.
            Profile::whereKey($profile->id)->update($failureUpdate);
            $profile->refresh();

            $attempt = SyncAttempt::create([
                'account_id' => $profile->account_id,
                'profile_id' => $profile->id,
                'mode' => 'fixed',
                'job_uuid' => $jobUuid,
                'attempt_number' => $attemptNumber,
                'status' => 'failed',
                'http_status' => $exception->httpStatus,
                'error_code' => $exception->errorCode,
                'enqueued_at' => $enqueuedAt !== null ? Carbon::parse($enqueuedAt) : null,
                'started_at' => $startedAt,
                'finished_at' => $finishedAt,
            ]);

            Log::warning('profile.refresh.failed', [
                'account' => $profile->account->slug,
                'profile' => $profile->handle,
                'job_id' => $jobUuid,
                'attempt' => $attemptNumber,
                'http_status' => $exception->httpStatus,
                'error_code' => $exception->errorCode,
            ]);

            return $attempt;
        }

        $finishedAt = now();
        $outcome = DB::transaction(function () use ($profile, $payload, $startedAt, $finishedAt): string {
            $current = Profile::whereKey($profile->id)->lockForUpdate()->first();
            if ($current === null) {
                return 'missing';
            }

            if ($current->revision !== null && $payload->revision !== null && $payload->revision < $current->revision) {
                Profile::whereKey($profile->id)->update([
                    'last_attempted_at' => $startedAt,
                    'refresh_queued_at' => null,
                ]);

                return 'stale';
            }

            $refreshHours = $payload->likes > self::HIGH_LIKES_THRESHOLD
                ? self::HIGH_LIKES_REFRESH_HOURS
                : self::STANDARD_REFRESH_HOURS;

            $attributes = [
                'likes' => $payload->likes,
                'last_attempted_at' => $startedAt,
                'last_succeeded_at' => $finishedAt,
                'last_failed_at' => null,
                'last_error_code' => null,
                'last_error_message' => null,
                'refresh_queued_at' => null,
                'next_refresh_at' => $finishedAt->copy()->addHours($refreshHours),
                'updated_at' => $finishedAt,
            ];

            if ($payload->revision !== null) {
                $attributes['revision'] = $payload->revision;
            }

            if ($payload->displayName !== null) {
                $attributes['display_name'] = $payload->displayName;
            }

            if ($payload->bio !== null) {
                $attributes['bio'] = $payload->bio;
            }

            if ($payload->metadata !== []) {
                $attributes['metadata'] = json_encode($payload->metadata, JSON_THROW_ON_ERROR);
            }

            $query = Profile::whereKey($profile->id);
            if ($payload->revision !== null) {
                $query->where(static function ($q) use ($payload): void {
                    $q->whereNull('revision')->orWhere('revision', '<=', $payload->revision);
                });
            }

            $updated = $query->update($attributes);

            return $updated > 0 ? 'succeeded' : 'stale';
        });

        $profile->refresh();
        if ($outcome === 'succeeded') {
            $profile->searchable();
        }

        $attempt = SyncAttempt::create([
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'mode' => 'fixed',
            'job_uuid' => $jobUuid,
            'attempt_number' => $attemptNumber,
            'status' => $outcome,
            'http_status' => $response->statusCode,
            'error_code' => $outcome === 'stale' ? 'stale_revision' : null,
            'enqueued_at' => $enqueuedAt !== null ? Carbon::parse($enqueuedAt) : null,
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
        ]);

        Log::info('profile.refresh.'.$outcome, [
            'account' => $profile->account->slug,
            'profile' => $profile->handle,
            'job_id' => $jobUuid,
            'attempt' => $attemptNumber,
            'http_status' => $response->statusCode,
            'likes' => $profile->likes,
            'revision' => $profile->revision,
        ]);

        return $attempt;
    }
}

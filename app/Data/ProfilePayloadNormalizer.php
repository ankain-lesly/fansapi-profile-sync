<?php

declare(strict_types=1);

namespace App\Data;

final class ProfilePayloadNormalizer
{
    public function normalize(UpstreamResponse $response): NormalizedProfilePayload
    {
        if ($response->statusCode !== 200) {
            $code = match (true) {
                $response->statusCode === 429 => 'http_429',
                $response->statusCode === 504 => 'upstream_timeout',
                $response->statusCode >= 500 => 'http_5xx',
                default => 'http_'.$response->statusCode,
            };

            throw new InvalidProfilePayloadException(
                errorCode: $code,
                httpStatus: $response->statusCode,
                message: "Upstream returned HTTP {$response->statusCode}.",
            );
        }

        if (! is_array($response->json)) {
            throw new InvalidProfilePayloadException(
                errorCode: 'invalid_json',
                httpStatus: $response->statusCode,
                message: 'Upstream returned an empty or malformed JSON body.',
            );
        }

        $data = $response->json;
        $profileObject = isset($data['profile']) && is_array($data['profile']) ? $data['profile'] : null;

        [$hasLikes, $rawLikes] = $this->extractRawLikes($data, $profileObject);

        if (! $hasLikes || $rawLikes === null) {
            throw new InvalidProfilePayloadException(
                errorCode: 'missing_likes',
                httpStatus: $response->statusCode,
                message: 'Upstream response is missing required likes field.',
            );
        }

        $likes = $this->validateLikes($rawLikes, $response->statusCode);
        $revision = $this->validateRevision($data, $profileObject, $response->statusCode);

        $displayName = $this->extractString($data, $profileObject, ['display_name', 'name']);
        $bio = $this->extractString($data, $profileObject, ['bio', 'about']);

        $metadata = array_filter([
            'username' => $this->extractString($data, $profileObject, ['username']),
            'avatar' => $this->extractString($data, $profileObject, ['avatar']),
            'posts_count' => $this->extractOptionalInt($data, $profileObject, ['postsCount', 'posts_count']),
            'medias_count' => $this->extractOptionalInt($data, $profileObject, ['mediasCount', 'medias_count']),
            'subscribe_price' => $data['subscribePrice'] ?? ($profileObject['subscribePrice'] ?? null),
            'is_verified' => isset($data['isVerified']) ? (bool) $data['isVerified'] : (isset($profileObject['isVerified']) ? (bool) $profileObject['isVerified'] : null),
        ], static fn (mixed $value): bool => $value !== null);

        return new NormalizedProfilePayload(
            likes: $likes,
            revision: $revision,
            displayName: $displayName,
            bio: $bio,
            metadata: $metadata,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $profileObject
     * @return array{0: bool, 1: mixed}
     */
    private function extractRawLikes(array $data, ?array $profileObject): array
    {
        if (array_key_exists('likes', $data)) {
            return [true, $data['likes']];
        }

        if ($profileObject !== null && array_key_exists('likes', $profileObject)) {
            return [true, $profileObject['likes']];
        }

        return [false, null];
    }

    private function validateLikes(mixed $rawLikes, int $httpStatus): int
    {
        if (is_bool($rawLikes) || is_array($rawLikes) || is_object($rawLikes)) {
            throw new InvalidProfilePayloadException(
                errorCode: 'non_numeric_likes',
                httpStatus: $httpStatus,
                message: 'Likes field must be a non-negative integer.',
            );
        }

        if (is_int($rawLikes)) {
            if ($rawLikes < 0) {
                throw new InvalidProfilePayloadException(
                    errorCode: 'negative_likes',
                    httpStatus: $httpStatus,
                    message: 'Likes field cannot be negative.',
                );
            }

            return $rawLikes;
        }

        if (is_string($rawLikes)) {
            if (preg_match('/^-\d+$/', $rawLikes) === 1) {
                throw new InvalidProfilePayloadException(
                    errorCode: 'negative_likes',
                    httpStatus: $httpStatus,
                    message: 'Likes field cannot be negative.',
                );
            }

            if (preg_match('/^\d+$/', $rawLikes) === 1) {
                return (int) $rawLikes;
            }
        }

        throw new InvalidProfilePayloadException(
            errorCode: 'non_numeric_likes',
            httpStatus: $httpStatus,
            message: 'Likes field must be a non-negative integer.',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $profileObject
     */
    private function validateRevision(array $data, ?array $profileObject, int $httpStatus): ?int
    {
        $hasRevision = array_key_exists('revision', $data)
            || ($profileObject !== null && array_key_exists('revision', $profileObject));

        if (! $hasRevision) {
            return null;
        }

        $rawRevision = array_key_exists('revision', $data)
            ? $data['revision']
            : $profileObject['revision'];

        if ($rawRevision === null) {
            return null;
        }

        if (is_int($rawRevision) && $rawRevision >= 0) {
            return $rawRevision;
        }

        if (is_string($rawRevision) && preg_match('/^\d+$/', $rawRevision) === 1) {
            return (int) $rawRevision;
        }

        throw new InvalidProfilePayloadException(
            errorCode: 'invalid_revision',
            httpStatus: $httpStatus,
            message: 'Revision field must be a non-negative integer.',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $profileObject
     * @param  list<string>  $keys
     */
    private function extractString(array $data, ?array $profileObject, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && $data[$key] !== '') {
                return $data[$key];
            }
            if ($profileObject !== null && isset($profileObject[$key]) && is_string($profileObject[$key]) && $profileObject[$key] !== '') {
                return $profileObject[$key];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $profileObject
     * @param  list<string>  $keys
     */
    private function extractOptionalInt(array $data, ?array $profileObject, array $keys): ?int
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_int($data[$key])) {
                return $data[$key];
            }
            if ($profileObject !== null && isset($profileObject[$key]) && is_int($profileObject[$key])) {
                return $profileObject[$key];
            }
        }

        return null;
    }
}

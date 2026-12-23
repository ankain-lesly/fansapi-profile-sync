<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use Searchable;

    /** @var list<string> */
    protected $fillable = [
        'account_id',
        'handle',
        'display_name',
        'bio',
        'likes',
        'revision',
        'metadata',
        'next_refresh_at',
        'refresh_queued_at',
        'last_attempted_at',
        'last_succeeded_at',
        'last_failed_at',
        'last_error_code',
        'last_error_message',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'likes' => 'integer',
            'revision' => 'integer',
            'metadata' => 'array',
            'next_refresh_at' => 'datetime',
            'refresh_queued_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'last_succeeded_at' => 'datetime',
            'last_failed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return HasMany<SyncAttempt, $this>
     */
    public function syncAttempts(): HasMany
    {
        return $this->hasMany(SyncAttempt::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'handle' => $this->handle,
            'display_name' => $this->display_name,
            'likes' => $this->likes,
        ];
    }
}

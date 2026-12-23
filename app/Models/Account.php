<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'slug',
        'name',
    ];

    /**
     * @return HasMany<Profile, $this>
     */
    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class);
    }

    /**
     * @return HasMany<SyncAttempt, $this>
     */
    public function syncAttempts(): HasMany
    {
        return $this->hasMany(SyncAttempt::class);
    }
}

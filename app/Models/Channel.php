<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Channel extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'description',
        'is_active',
        'channel_head_id',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Relationship to the Channel Head (User).
     * Per channel only one head, and one user can head only one channel.
     */
    public function channelHead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'channel_head_id');
    }

    /**
     * Scope for active channels.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope to search by name or code.
     */
    public function scopeSearch($query, $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('name', 'like', "%{$search}%")
              ->orWhere('code', 'like', "%{$search}%");
        });
    }
}

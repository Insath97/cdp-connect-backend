<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RenewalOtp extends Model
{
    use HasFactory;

    protected $table = 'renewal_otps';

    protected $fillable = [
        'expired_investment_id',
        'customer_id',
        'requested_by',
        'phone',
        'otp',
        'expires_at',
        'attempts',
        'verified_at',
        'is_resent',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'attempts' => 'integer',
            'is_resent' => 'boolean',
        ];
    }

    protected $hidden = [
        'otp',
    ];

    public function expiredInvestment(): BelongsTo
    {
        return $this->belongsTo(ExpiredInvestment::class, 'expired_investment_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('verified_at')
            ->where('expires_at', '>', Carbon::now());
    }

    public function isExpired(): bool
    {
        return $this->expires_at ? $this->expires_at->isPast() : true;
    }

    public function isVerified(): bool
    {
        return !is_null($this->verified_at);
    }

    public function incrementAttempts(): void
    {
        $this->increment('attempts');
    }

    public function hasMaxAttemptsReached(int $maxAttempts = 5): bool
    {
        return $this->attempts >= $maxAttempts;
    }
}

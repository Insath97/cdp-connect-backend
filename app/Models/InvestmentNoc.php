<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class InvestmentNoc extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'investment_nocs';

    protected $fillable = [
        'investment_id',
        'expired_investment_id',
        'customer_id',
        'noc_number',
        'witness_one_name',
        'witness_one_nic',
        'witness_two_name',
        'witness_two_nic',
        'investment_amount',
        'investment_amount_in_words',
        'reservation_date',
        'expired_date',
        'maturity_amount',
        'total_amount',
        'verification_status',
        'verified_at',
        'verified_by',
        'remarks',
    ];

    protected $casts = [
        'investment_amount' => 'decimal:2',
        'maturity_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'reservation_date' => 'date',
        'expired_date' => 'date',
        'verified_at' => 'datetime',
    ];

    public function investment(): BelongsTo
    {
        return $this->belongsTo(Investment::class);
    }

    public function expiredInvestment(): BelongsTo
    {
        return $this->belongsTo(ExpiredInvestment::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}

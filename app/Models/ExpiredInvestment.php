<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExpiredInvestment extends Model
{
    use HasFactory;

    protected $fillable = [
        'investment_id',
        'customer_id',
        'branch_id',
        'investment_amount',
        'status',
        'is_renewed',
        'renewed_investment_id',
        'renewed_at',
        'renewed_by',
        'verification_status',
        'verified_at',
        'verified_by',
        'is_account_changed',
        'old_account_number',
        'new_account_number',
        'bank_name',
        'branch_name',
        'payment_method',
        'transaction_number',
        'remarks',
        'image',
        'paid_at',
        'paid_by',
    ];

    protected $casts = [
        'investment_amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'verified_at' => 'datetime',
        'renewed_at' => 'datetime',
        'is_account_changed' => 'boolean',
        'is_renewed' => 'boolean',
    ];

    public function investment()
    {
        return $this->belongsTo(Investment::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function paidBy()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function renewedInvestment()
    {
        return $this->belongsTo(Investment::class, 'renewed_investment_id');
    }

    public function renewedBy()
    {
        return $this->belongsTo(User::class, 'renewed_by');
    }

    public function verifiedBy()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function noc()
    {
        return $this->hasOne(InvestmentNoc::class, 'investment_id', 'investment_id');
    }
}

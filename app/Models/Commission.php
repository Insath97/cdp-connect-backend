<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Commission extends Model
{
    protected $fillable = [
        'investment_id',
        'user_id',
        'investment_amount',
        'commission_amount',
        'commission_percentage',
        'tier',
        'period_key',
        'status',
        'earned_amount',
        'recover_amount',
    ];

    /**
     * Generate commission records for an approved investment based on hierarchy levels.
     */
    public static function generateForInvestment(Investment $investment)
    {
        // 1. Fetch percentages from the linked InvestmentProduct
        $product = $investment->investmentProduct;

        if (! $product) {
            \Illuminate\Support\Facades\Log::warning('Commission processing skipped: Investment product not found', [
                'investment_id' => $investment->id,
            ]);

            return;
        }

        $unitHeadPct = $product->unit_head_commission_pct ?? 0;
        $parentPct = $product->parent_commission_pct ?? 0;

        $amount = (float) $investment->investment_amount;

        // Eligible Level IDs: 23=TL, 24=GL, 25=SC, 26=C
        $eligibleLevels = [23, 24, 25, 26]; // Added new levels based on LevelSeeder

        // Renewal Investment Rule: Sales agent receives renewal commission and parent receives renewal override commission (ORC) from SystemSetting
        if ($investment->is_renewal) {
            if ($investment->unit_head_id) {
                $unitHead = $investment->unitHead;
                $renewalPct = (float) SystemSetting::getSetting('renewal_commission_percentage', 0);
                $renewalCommissionAmount = ($amount * $renewalPct) / 100;

                self::create([
                    'investment_id' => $investment->id,
                    'user_id' => $investment->unit_head_id,
                    'investment_amount' => $amount,
                    'commission_amount' => round($renewalCommissionAmount, 2),
                    'commission_percentage' => $renewalPct,
                    'tier' => 'unit_head',
                    'period_key' => $investment->target_period_key,
                    'status' => 'pending',
                ]);

                // Parent Renewal Override Commission (ORC)
                $renewalOverridePct = (float) SystemSetting::getSetting('renewal_override_commission_percentage', 0);
                if ($renewalOverridePct > 0 && $unitHead && $unitHead->user_type !== 'admin' && $unitHead->parent_user_id) {
                    $parent = \App\Models\User::find($unitHead->parent_user_id);

                    if ($parent && $parent->user_type !== 'admin') {
                        $isEligibleParent = false;
                        if ($investment->investment_type === 'direct') {
                            $isEligibleParent = ($unitHead->level_id == 26) && ($parent->level_id >= 1 && $parent->level_id <= 26);
                        } else {
                            $isEligibleParent = in_array($parent->level_id, $eligibleLevels);
                        }

                        if ($isEligibleParent) {
                            self::create([
                                'investment_id' => $investment->id,
                                'user_id' => $unitHead->parent_user_id,
                                'investment_amount' => $amount,
                                'commission_amount' => round(($renewalCommissionAmount * $renewalOverridePct) / 100, 2),
                                'commission_percentage' => $renewalOverridePct,
                                'tier' => 'parent',
                                'period_key' => $investment->target_period_key,
                                'status' => 'pending',
                            ]);
                        }
                    }
                }
            }

            return;
        }

        // 2. Unit Head Commission
        if ($investment->unit_head_id) {
            $unitHead = $investment->unitHead;

            // Determine if unit head is eligible based on investment type
            $isEligibleUnitHead = false;
            if ($unitHead) {
                if ($unitHead->user_type === 'admin') {
                    $isEligibleUnitHead = true;
                } elseif ($investment->investment_type === 'direct') {
                    $isEligibleUnitHead = $unitHead->level_id >= 1 && $unitHead->level_id <= 26;
                } else {
                    $isEligibleUnitHead = in_array($unitHead->level_id, $eligibleLevels);
                }
            }

            if ($isEligibleUnitHead) {
                $unitHeadCommissionAmount = ($amount * $unitHeadPct) / 100;

                self::create([
                    'investment_id' => $investment->id,
                    'user_id' => $investment->unit_head_id,
                    'investment_amount' => $amount,
                    'commission_amount' => $unitHeadCommissionAmount,
                    'commission_percentage' => $unitHeadPct,
                    'tier' => 'unit_head',
                    'period_key' => $investment->target_period_key,
                    'status' => 'pending',
                ]);

                // 3. Parent Commission (ORC)
                // Skip if unit head is admin, as they only get direct commission
                if ($unitHead->user_type !== 'admin' && $unitHead->parent_user_id) {
                    // Fetch parent with their level
                    $parent = \App\Models\User::find($unitHead->parent_user_id);

                    // Skip if parent is admin
                    if ($parent && $parent->user_type !== 'admin') {
                        $isEligibleParent = false;
                        if ($investment->investment_type === 'direct') {
                            // Override commission is calculated ONLY when unit head level is 17 (Consultant)
                            $isEligibleParent = ($unitHead->level_id == 26) && ($parent->level_id >= 1 && $parent->level_id <= 26);
                        } else {
                            $isEligibleParent = in_array($parent->level_id, $eligibleLevels);
                        }

                        if ($isEligibleParent) {
                            self::create([
                                'investment_id' => $investment->id,
                                'user_id' => $unitHead->parent_user_id,
                                'investment_amount' => $amount,
                                'commission_amount' => ($unitHeadCommissionAmount * $parentPct) / 100,
                                'commission_percentage' => $parentPct,
                                'tier' => 'parent',
                                'period_key' => $investment->target_period_key,
                                'status' => 'pending',
                            ]);
                        }
                    }
                }
            }
        }
    }

    public function investment()
    {
        return $this->belongsTo(Investment::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}

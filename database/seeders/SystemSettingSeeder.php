<?php

namespace Database\Seeders;

use App\Models\SystemSetting;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class SystemSettingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $settings = [
            [
                'key' => 'investment_admin_notification_email',
                'value' => 'i74074521@gmail.com',
            ],
            [
                'key' => 'admin_cost',
                'value' => '0.15',
            ],
            [
                'key' => 'renewal_bonus_percentage',
                'value' => '2.00',
            ],
            [
                'key' => 'renewal_commission_percentage',
                'value' => '2.00',
            ],
            [
                'key' => 'renewal_override_commission_percentage',
                'value' => '1.00',
            ],
        ];

        foreach ($settings as $setting) {
            SystemSetting::updateOrCreate(
                ['key' => $setting['key']],
                ['value' => $setting['value']]
            );
        }
    }
}

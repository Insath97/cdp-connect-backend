<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class NocPermissionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $permissions = [
            /* NOC Management */
            ['name' => 'NOC Index', 'group_name' => 'NOC Management Permissions'],
            ['name' => 'NOC Show', 'group_name' => 'NOC Management Permissions'],
        ];

        foreach ($permissions as $permission) {
            Permission::updateOrCreate(
                [
                    'name' => $permission['name'],
                    'guard_name' => 'api',
                ],
                [
                    'group_name' => $permission['group_name'],
                ]
            );
        }

        // Assign to Super Admin role
        $role = Role::firstOrCreate(['guard_name' => 'api', 'name' => 'Super Admin']);
        $role->givePermissionTo(collect($permissions)->pluck('name')->toArray());
    }
}

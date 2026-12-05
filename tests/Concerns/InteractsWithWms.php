<?php

namespace Tests\Concerns;

use App\Models\Role;
use App\Models\User;

trait InteractsWithWms
{
    /**
     * @param  list<string>  $permissions
     * @param  list<int>  $warehouseIds
     */
    protected function userWithPermissions(array $permissions, array $warehouseIds = []): User
    {
        $role = Role::factory()->create();

        foreach ($permissions as $code) {
            $role->permissions()->create(['permission_code' => $code]);
        }

        $user = User::factory()->withRole($role)->create();
        $user->warehouses()->sync($warehouseIds);

        return $user;
    }

    protected function superAdmin(): User
    {
        return User::factory()->superAdmin()->create();
    }
}

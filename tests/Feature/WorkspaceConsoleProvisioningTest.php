<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Tests\Fixtures\WorkspaceUser;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class WorkspaceConsoleProvisioningTest extends WorkspacePackageTestCase
{
    use RefreshDatabase;

    public function test_user_admin_and_role_grants_require_the_exact_workspace(): void
    {
        config(['kinship.catalog.enabled' => true]);
        $this->artisan('kinship:seed', ['--workspace' => '1'])->assertSuccessful();
        $this->artisan('kinship:seed', ['--workspace' => '2'])->assertSuccessful();
        $user = WorkspaceUser::create(['name' => 'User', 'email' => 'user@example.test', 'workspace_id' => 1]);
        $this->artisan('kinship:admin', ['user' => $user->getKey()])->assertExitCode(Command::FAILURE);
        $this->artisan('kinship:admin', ['user' => $user->getKey(), '--workspace' => '2'])->assertExitCode(Command::FAILURE);
        $this->assertSame(0, $user->userPermissions()->count());
        $this->artisan('kinship:admin', ['user' => $user->getKey(), '--workspace' => '1'])->assertSuccessful();
        $this->assertTrue($user->hasPermission('role.index'));
        $this->artisan('kinship:grant', ['target' => 'user', 'identifier' => $user->getKey(), 'kind' => 'role', 'values' => ['manager'], '--workspace' => '1'])->assertSuccessful();
        $this->assertTrue($user->roles()->whereKey(Role::forWorkspace('1')->where('name', 'manager')->firstOrFail()->getKey())->exists());
        $this->assertFalse($user->allRoles()->whereKey(Role::forWorkspace('2')->where('name', 'manager')->firstOrFail()->getKey())->exists());
    }
}

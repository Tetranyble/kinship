<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Tests\PackageTestCase;

class OrganizationDisabledTest extends PackageTestCase
{
    use RefreshDatabase;

    public function test_organization_is_disabled_by_default_without_changing_core_schema(): void
    {
        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertTrue(Schema::hasTable('groups'));
        foreach (['units', 'unit_types', 'positions', 'memberships', 'role_assignments', 'role_inheritance', 'delegations'] as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
    }
}

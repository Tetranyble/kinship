<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

return new class extends Migration
{
    public function up(): void
    {
        $roles = (string) config('kinship.tables.roles', 'roles');
        $units = (string) config('kinship.tables.units', 'units');
        $userKey = (string) config('kinship.columns.user_foreign_key', 'user_id');
        $roleKey = (string) config('kinship.columns.role_foreign_key', 'role_id');
        $scopeKey = app(WorkspaceConfiguration::class)->roleForeignKey();

        Schema::create($this->table('role_assignments'), function (Blueprint $table) use ($roles, $units, $userKey, $roleKey, $scopeKey): void {
            $table->id();
            $table->string('workspace_id', 191);
            $table->unsignedBigInteger($userKey);
            $table->unsignedBigInteger($roleKey);
            $table->unsignedBigInteger('unit_id');
            $table->boolean('include_descendants')->default(false);
            // UTC, second precision. Inclusive start and exclusive expiry.
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', $userKey, 'unit_id', $roleKey], 'ks_ra_assignment_uq');
            $table->index(['workspace_id', 'unit_id'], 'ks_ra_unit_ix');
            $table->index(['workspace_id', $roleKey], 'ks_ra_role_ix');
            $table->foreign(['workspace_id', 'unit_id'], 'ks_ra_unit_fk')
                ->references(['workspace_id', 'id'])->on($units)->cascadeOnDelete();
            $table->foreign(['workspace_id', $roleKey], 'ks_ra_role_fk')
                ->references([$scopeKey, 'id'])->on($roles)->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('kinship.tables.role_assignments', 'role_assignments'));
    }

    private function table(string $key): string
    {
        return (string) config("kinship.tables.{$key}", $key);
    }
};

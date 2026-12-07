<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

return new class extends Migration
{
    public function up(): void
    {
        $rk = (string) config('kinship.columns.role_foreign_key', 'role_id');
        $scope = app(WorkspaceConfiguration::class)->roleForeignKey();
        Schema::create(config('kinship.tables.position_role', 'position_role'), function (Blueprint $table) use ($rk, $scope): void {
            $table->id();
            $table->string('workspace_id', 191);
            $table->unsignedBigInteger('position_id');
            $table->unsignedBigInteger($rk);
            $table->boolean('include_descendants')->default(false);
            $table->timestamps();
            $table->unique(['workspace_id', 'position_id', $rk], 'ks_pos_role_uq');
            $table->index(['workspace_id', $rk], 'ks_pos_role_role_ix');
            $table->foreign(['workspace_id', 'position_id'], 'ks_pos_role_pos_fk')->references(['workspace_id', 'id'])->on(config('kinship.tables.positions', 'positions'))->cascadeOnDelete();
            $table->foreign(['workspace_id', $rk], 'ks_pos_role_role_fk')->references([$scope, 'id'])->on(config('kinship.tables.roles', 'roles'))->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('kinship.tables.position_role', 'position_role'));
    }
};

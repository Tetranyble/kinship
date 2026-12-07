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
        $scopeKey = app(WorkspaceConfiguration::class)->roleForeignKey();

        Schema::create($this->table('role_inheritance'), function (Blueprint $table) use ($roles, $scopeKey): void {
            $table->string('workspace_id', 191);
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('inherited_role_id');
            $table->primary(['role_id', 'inherited_role_id'], 'ks_ri_pk');
            $table->index(['workspace_id', 'role_id'], 'ks_ri_role_ix');
            $table->index(['workspace_id', 'inherited_role_id'], 'ks_ri_inherited_ix');
            $table->foreign(['workspace_id', 'role_id'], 'ks_ri_role_fk')
                ->references([$scopeKey, 'id'])->on($roles)->cascadeOnDelete();
            $table->foreign(['workspace_id', 'inherited_role_id'], 'ks_ri_inherited_fk')
                ->references([$scopeKey, 'id'])->on($roles)->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('kinship.tables.role_inheritance', 'role_inheritance'));
    }

    private function table(string $key): string
    {
        return (string) config("kinship.tables.{$key}", $key);
    }
};

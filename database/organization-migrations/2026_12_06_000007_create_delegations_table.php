<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $units = (string) config('kinship.tables.units', 'units');
        $permissions = (string) config('kinship.tables.permissions', 'permissions');
        Schema::create($this->table(), function (Blueprint $table) use ($units, $permissions): void {
            $table->id();
            $table->ulid('uuid')->unique();
            $table->string('workspace_id', 191);
            $table->unsignedBigInteger('grantor_id');
            $table->unsignedBigInteger('grantee_id');
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('unit_id');
            $table->dateTime('starts_at');
            $table->dateTime('expires_at');
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'grantee_id', 'revoked_at', 'expires_at'], 'ks_d_recipient_ix');
            $table->index(['workspace_id', 'grantor_id'], 'ks_d_issuer_ix');
            $table->foreign(['workspace_id', 'unit_id'], 'ks_d_unit_fk')->references(['workspace_id', 'id'])->on($units)->cascadeOnDelete();
            $table->foreign('permission_id', 'ks_d_permission_fk')->references('id')->on($permissions)->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('kinship.tables.delegations', 'delegations');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $uk = config('kinship.columns.user_foreign_key', 'user_id');
        $pk = config('kinship.columns.permission_foreign_key', 'permission_id');
        Schema::create(config('kinship.tables.permission_restrictions', 'permission_restrictions'), function (Blueprint $table) use ($uk, $pk): void {
            $table->id();
            $table->ulid('uuid')->unique();
            $table->string('workspace_id', 191);
            $table->unsignedBigInteger($uk);
            $table->unsignedBigInteger($pk);
            $table->unsignedBigInteger('unit_id')->nullable(); // NULL = entire workspace; otherwise exact unit
            $table->dateTime('starts_at');
            $table->dateTime('expires_at')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', $uk, $pk], 'ks_restrict_user_ix');
            $table->foreign(['workspace_id', 'unit_id'], 'ks_restrict_unit_fk')->references(['workspace_id', 'id'])->on(config('kinship.tables.units', 'units'))->restrictOnDelete();
            $table->foreign($pk, 'ks_restrict_permission_fk')->references('id')->on(config('kinship.tables.permissions', 'permissions'))->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('kinship.tables.permission_restrictions', 'permission_restrictions'));
    }
};

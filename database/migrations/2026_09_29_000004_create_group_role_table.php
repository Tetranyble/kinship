<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $groups = (string) config('kinship.tables.groups', 'groups');
        $groupRole = (string) config('kinship.tables.group_role', 'group_role');
        $roles = (string) config('kinship.tables.roles', 'roles');
        $groupKey = (string) config('kinship.columns.group_foreign_key', 'group_id');
        $roleKey = (string) config('kinship.columns.role_foreign_key', 'role_id');

        Schema::create($groupRole, function (Blueprint $table) use ($groups, $roles, $groupKey, $roleKey): void {
            $table->unsignedBigInteger($groupKey);
            $table->unsignedBigInteger($roleKey);
            $table->primary([$groupKey, $roleKey]);
            $table->index($roleKey);
            $table->foreign($groupKey)->references('id')->on($groups)->cascadeOnDelete();
            $table->foreign($roleKey)->references('id')->on($roles)->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('kinship.tables.group_role', 'group_role'));
    }
};

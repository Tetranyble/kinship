<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $groups = (string) config('kinship.tables.groups', 'groups');
        $groupPermission = (string) config('kinship.tables.group_permission', 'group_permission');
        $permissions = (string) config('kinship.tables.permissions', 'permissions');
        $groupKey = (string) config('kinship.columns.group_foreign_key', 'group_id');
        $permissionKey = (string) config('kinship.columns.permission_foreign_key', 'permission_id');

        Schema::create($groupPermission, function (Blueprint $table) use ($groups, $permissions, $groupKey, $permissionKey): void {
            $table->unsignedBigInteger($groupKey);
            $table->unsignedBigInteger($permissionKey);
            $table->primary([$groupKey, $permissionKey]);
            $table->index($permissionKey);
            $table->foreign($groupKey)->references('id')->on($groups)->cascadeOnDelete();
            $table->foreign($permissionKey)->references('id')->on($permissions)->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('kinship.tables.group_permission', 'group_permission'));
    }
};

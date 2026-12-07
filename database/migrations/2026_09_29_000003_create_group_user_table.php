<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $groups = (string) config('kinship.tables.groups', 'groups');
        $groupUser = (string) config('kinship.tables.group_user', 'group_user');
        $groupKey = (string) config('kinship.columns.group_foreign_key', 'group_id');
        $userKey = (string) config('kinship.columns.user_foreign_key', 'user_id');

        Schema::create($groupUser, function (Blueprint $table) use ($groups, $groupKey, $userKey): void {
            $table->unsignedBigInteger($groupKey);
            $table->unsignedBigInteger($userKey);
            $table->primary([$groupKey, $userKey]);
            $table->index([$userKey, $groupKey]);
            $table->foreign($groupKey)->references('id')->on($groups)->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('kinship.tables.group_user', 'group_user'));
    }
};

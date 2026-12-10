<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((string) config('kinship.tables.unit_leadership', 'unit_leadership'), function (Blueprint $table): void {
            $table->unsignedBigInteger('unit_id')->primary();
            $table->string('workspace_id', 191);
            $table->unsignedBigInteger('head_position_id')->nullable();
            $table->unsignedBigInteger('acting_membership_id')->nullable();
            $table->timestamp('acting_starts_at')->nullable();
            $table->timestamp('acting_ends_at')->nullable();
            $table->timestamps();
            $table->foreign(['workspace_id', 'unit_id'], 'ks_ul_unit_fk')
                ->references(['workspace_id', 'id'])->on((string) config('kinship.tables.units', 'units'))->cascadeOnDelete();
            $table->foreign(['workspace_id', 'unit_id', 'head_position_id'], 'ks_ul_position_fk')
                ->references(['workspace_id', 'unit_id', 'id'])->on((string) config('kinship.tables.positions', 'positions'))->restrictOnDelete();
            $table->foreign(['workspace_id', 'acting_membership_id'], 'ks_ul_member_fk')
                ->references(['workspace_id', 'id'])->on((string) config('kinship.tables.memberships', 'memberships'))->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('kinship.tables.unit_leadership', 'unit_leadership'));
    }
};

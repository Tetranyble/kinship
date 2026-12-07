<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $units = $this->table('units');
        $positions = $this->table('positions');

        Schema::create($positions, function (Blueprint $table) use ($units): void {
            $table->id();
            $table->ulid('uuid')->unique();
            $table->string('workspace_id', 191);
            $table->unsignedBigInteger('unit_id');
            $table->string('name');
            $table->string('slug', 191);
            $table->text('description')->nullable();
            $table->unique(['workspace_id', 'unit_id', 'slug'], 'ks_p_slug_uq');
            $table->unique(['workspace_id', 'id'], 'ks_p_identity_uq');
            $table->unique(['workspace_id', 'unit_id', 'id'], 'ks_p_scope_uq');
            $table->foreign(['workspace_id', 'unit_id'], 'ks_p_unit_fk')
                ->references(['workspace_id', 'id'])->on($units)->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('kinship.tables.positions', 'positions'));
    }

    private function table(string $key): string
    {
        return (string) config("kinship.tables.{$key}", $key);
    }
};

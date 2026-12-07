<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $types = $this->table('unit_types');

        Schema::create($types, function (Blueprint $table): void {
            $table->id();
            $table->ulid('uuid')->unique();
            $table->string('workspace_id', 191);
            $table->string('name');
            $table->string('slug', 191);
            $table->text('description')->nullable();
            $table->unique(['workspace_id', 'slug'], 'ks_ut_slug_uq');
            $table->unique(['workspace_id', 'id'], 'ks_ut_scope_uq');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('kinship.tables.unit_types', 'unit_types'));
    }

    private function table(string $key): string
    {
        return (string) config("kinship.tables.{$key}", $key);
    }
};

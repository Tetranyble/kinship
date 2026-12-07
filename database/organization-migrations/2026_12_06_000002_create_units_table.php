<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $types = $this->table('unit_types');
        $units = $this->table('units');

        Schema::create($units, function (Blueprint $table) use ($types, $units): void {
            $table->id();
            $table->ulid('uuid')->unique();
            $table->string('workspace_id', 191);
            $table->unsignedBigInteger('unit_type_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name');
            $table->string('slug', 191);
            $table->text('description')->nullable();
            $table->unique(['workspace_id', 'slug'], 'ks_u_slug_uq');
            $table->unique(['workspace_id', 'id'], 'ks_u_scope_uq');
            $table->index(['workspace_id', 'parent_id'], 'ks_u_parent_ix');
            $table->index(['workspace_id', 'unit_type_id'], 'ks_u_type_ix');
            $table->foreign(['workspace_id', 'unit_type_id'], 'ks_u_type_fk')
                ->references(['workspace_id', 'id'])->on($types)->restrictOnDelete();
            $table->foreign(['workspace_id', 'parent_id'], 'ks_u_parent_fk')
                ->references(['workspace_id', 'id'])->on($units)->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $table = $this->table('units');
        $connection = Schema::getConnection();
        $drop = function () use ($table, $connection): void {
            // SQLite implements DROP TABLE as an implicit DELETE. A populated
            // self-referencing RESTRICT foreign key would reject that deletion.
            // Clear only the self-reference during rollback, keeping all other
            // foreign keys enforced. The enclosing transaction restores the
            // links if the drop fails (for example, an inbound dependent row).
            if ($connection->getDriverName() === 'sqlite' && Schema::hasTable($table)) {
                $connection->table($table)->whereNotNull('parent_id')->update(['parent_id' => null]);
            }
            Schema::dropIfExists($table);
        };

        if ($connection->getDriverName() === 'sqlite') {
            $connection->transaction($drop);
        } else {
            $drop();
        }
    }

    private function table(string $key): string
    {
        return (string) config("kinship.tables.{$key}", $key);
    }
};

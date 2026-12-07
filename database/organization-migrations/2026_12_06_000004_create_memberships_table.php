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
        $memberships = $this->table('memberships');
        $userKey = (string) config('kinship.columns.user_foreign_key', 'user_id');

        Schema::create($memberships, function (Blueprint $table) use ($units, $positions, $memberships, $userKey): void {
            $table->id();
            $table->ulid('uuid')->unique();
            $table->string('workspace_id', 191);
            // Match the existing Kinship user pivots; the user table is host-owned.
            $table->unsignedBigInteger($userKey);
            $table->unsignedBigInteger('unit_id');
            $table->unsignedBigInteger('position_id')->nullable();
            $table->unsignedBigInteger('reports_to_id')->nullable();
            // true = designated primary; NULL = secondary. NULL permits multiple secondary rows.
            $table->boolean('is_primary')->nullable();
            $table->string('status', 20)->default('active'); // active, suspended, ended
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable(); // exclusive end
            $table->unique(['workspace_id', 'id'], 'ks_m_scope_uq');
            $table->unique(['workspace_id', $userKey, 'is_primary'], 'ks_m_primary_uq');
            $table->index(['workspace_id', $userKey, 'status'], 'ks_m_user_ix');
            $table->index(['workspace_id', 'unit_id'], 'ks_m_unit_ix');
            $table->index(['workspace_id', 'unit_id', 'position_id'], 'ks_m_position_ix');
            $table->index(['workspace_id', 'reports_to_id'], 'ks_m_supervisor_ix');
            $table->foreign(['workspace_id', 'unit_id'], 'ks_m_unit_fk')
                ->references(['workspace_id', 'id'])->on($units)->restrictOnDelete();
            $table->foreign(['workspace_id', 'unit_id', 'position_id'], 'ks_m_position_fk')
                ->references(['workspace_id', 'unit_id', 'id'])->on($positions)->restrictOnDelete();
            $table->foreign(['workspace_id', 'reports_to_id'], 'ks_m_supervisor_fk')
                ->references(['workspace_id', 'id'])->on($memberships)->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $table = $this->table('memberships');
        $connection = Schema::getConnection();
        $drop = function () use ($table, $connection): void {
            // SQLite implements DROP TABLE as an implicit DELETE. A populated
            // self-referencing RESTRICT foreign key would reject that deletion.
            // Clear only the self-reference during rollback, keeping all other
            // foreign keys enforced. The enclosing transaction restores the
            // links if the drop fails (for example, an inbound dependent row).
            if ($connection->getDriverName() === 'sqlite' && Schema::hasTable($table)) {
                $connection->table($table)->whereNotNull('reports_to_id')->update(['reports_to_id' => null]);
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

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Audit\ActivityStorageGuard;
use Tetranyble\Kinship\Support\KinshipModels;

return new class extends Migration
{
    public function up(): void
    {
        $role = new (KinshipModels::role());
        Schema::connection($role->getConnectionName() ?? config('database.default'))->create((string) config('kinship.tables.activities', 'activities'), function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->ulid('uuid')->unique();
            $table->string('workspace_id', 191)->nullable();
            $table->string('reference', 67)->index('kinship_activity_reference_idx');
            $table->string('subject_type', 191);
            $table->string('subject_id', 191);
            $table->string('actor_type', 191)->nullable();
            $table->string('actor_id', 191)->nullable();
            $table->string('unit_id', 191)->nullable();
            $table->string('type', 100);
            $table->string('outcome', 20);
            $table->string('description', 255)->nullable();
            $table->json('changes')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('occurred_at', 6);
            $table->index(['workspace_id', 'reference', 'id'], 'kinship_audit_subject_idx');
            $table->index(['workspace_id', 'id'], 'kinship_audit_workspace_idx');
        });
        if (config('kinship.audit.protect_storage', false)) {
            ActivityStorageGuard::install($role->getConnection(), (string) config('kinship.tables.activities', 'activities'));
        }
    }

    public function down(): void
    {
        $role = new (KinshipModels::role());
        ActivityStorageGuard::remove($role->getConnection(), (string) config('kinship.tables.activities', 'activities'));
        Schema::connection($role->getConnectionName() ?? config('database.default'))->dropIfExists((string) config('kinship.tables.activities', 'activities'));
    }
};

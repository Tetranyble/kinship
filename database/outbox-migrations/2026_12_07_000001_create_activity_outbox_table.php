<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Support\KinshipModels;

return new class extends Migration
{
    public function up(): void
    {
        $role = new (KinshipModels::role());
        Schema::connection($role->getConnectionName() ?? config('database.default'))->create(config('kinship.tables.activity_outbox', 'activity_outbox'), function (Blueprint $table): void {
            $table->id();
            $table->ulid('uuid')->unique(); // Same event identifier as ActivityOccurred.
            $table->json('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at', 6);
            $table->string('lease_token', 36)->nullable();
            $table->timestamp('leased_until', 6)->nullable();
            $table->timestamp('delivered_at', 6)->nullable();
            $table->timestamp('created_at', 6);
            $table->index(['delivered_at', 'available_at', 'id'], 'ks_outbox_pending_ix');
        });
    }

    public function down(): void
    {
        $role = new (KinshipModels::role());
        Schema::connection($role->getConnectionName() ?? config('database.default'))->dropIfExists(config('kinship.tables.activity_outbox', 'activity_outbox'));
    }
};

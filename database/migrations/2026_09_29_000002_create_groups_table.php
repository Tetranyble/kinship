<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

return new class extends Migration
{
    public function up(): void
    {
        $groups = (string) config('kinship.tables.groups', 'groups');
        $workspace = app(WorkspaceConfiguration::class);
        $scopeKey = $workspace->groupForeignKey();

        Schema::create($groups, function (Blueprint $table) use ($workspace, $scopeKey): void {
            $table->id();
            $table->ulid('uuid')->unique();
            $table->string('name');
            $table->string('label')->nullable();
            $table->string('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->string($scopeKey, 191)->default($workspace->globalScopeValue)->index();
            $table->unique(['name', $scopeKey]);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((string) config('kinship.tables.groups', 'groups'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Tetranyble\Kinship\Cache\DatabaseRevision;

return new class extends Migration
{
    public function up(): void
    {
        $revision = app(DatabaseRevision::class);
        $revision->connection()->getSchemaBuilder()->create($revision->table(), function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->ulid('installation');
            $table->unsignedBigInteger('revision');
            $table->string('fingerprint', 64);
            $table->json('watched_tables');
        });
        try {
            $revision->install();
        } catch (Throwable $error) {
            // PostgreSQL rolls transactional DDL back itself; MySQL DDL may partially commit.
            if (in_array($revision->connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                try {
                    $revision->uninstall();
                    $revision->connection()->getSchemaBuilder()->dropIfExists($revision->table());
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            throw $error;
        }
    }

    public function down(): void
    {
        $revision = app(DatabaseRevision::class);
        $revision->uninstall();
        $revision->connection()->getSchemaBuilder()->dropIfExists($revision->table());
    }
};

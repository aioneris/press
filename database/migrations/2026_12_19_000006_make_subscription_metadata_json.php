<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Subscriptions are looked up by values in their metadata. MySQL and SQLite
 * read JSON from a text column; PostgreSQL only from a JSON one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE customer_subscriptions ALTER COLUMN metadata TYPE json USING nullif(metadata, '')::json");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE customer_subscriptions ALTER COLUMN metadata TYPE text USING metadata::text');
        }
    }
};

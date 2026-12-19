<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Apps: roles members can hold, records people create (applications,
 * bookings, orders) with their values, links, files and history, and the
 * access rules and statuses of each collection (content_collections.app).
 */
return new class extends Migration
{
    private const STAFF = ['view_any_record', 'create_record', 'update_record', 'delete_record'];

    private const MANAGERS = ['export_records', 'manage_app_roles'];

    public function up(): void
    {
        Schema::create('app_roles', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('name', 80);
            $table->string('description')->nullable();
            // Members may take the role themselves in their account.
            $table->boolean('joinable')->default(false);
            $table->timestamps();
            // Deleted roles keep their key, so old rules that name one never open to a new role.
            $table->softDeletes();
        });

        Schema::create('app_role_user', function (Blueprint $table) {
            $table->foreignId('app_role_id')->constrained('app_roles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->primary(['app_role_id', 'user_id']);
        });

        Schema::table('content_collections', function (Blueprint $table) {
            // Access rules, statuses and what happens when an account is deleted (App\Services\Apps\AppSettings).
            $table->json('app')->nullable();
        });

        Schema::create('app_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->constrained('content_collections')->restrictOnDelete();
            $table->foreignId('schema_id')->nullable()->constrained('collection_schemas')->nullOnDelete();
            // The member it belongs to. Null: made by a guest or staff, or the account is gone.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 40)->nullable();
            $table->string('label', 191)->nullable();
            $table->json('values');
            $table->longText('search_text')->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->timestamps();

            $table->index(['collection_id', 'user_id']);
            $table->index(['collection_id', 'status']);
            $table->index(['collection_id', 'created_at']);
            $table->index('user_id');
        });

        Schema::create('app_record_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_id')->constrained('app_records')->cascadeOnDelete();
            $table->foreignId('collection_id')->constrained('content_collections')->cascadeOnDelete();
            $table->string('field_key', 40);
            $table->string('string_value', 191)->nullable();
            $table->decimal('number_value', 24, 6)->nullable();
            $table->dateTime('date_value')->nullable();

            $table->unique(['record_id', 'field_key']);
            $table->index(['collection_id', 'field_key', 'string_value'], 'app_record_values_string_index');
            $table->index(['collection_id', 'field_key', 'number_value'], 'app_record_values_number_index');
            $table->index(['collection_id', 'field_key', 'date_value'], 'app_record_values_date_index');
        });

        // Relationship fields of records, and of the live version of entries.
        Schema::create('collection_links', function (Blueprint $table) {
            $table->id();
            $table->string('source_type', 20);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('collection_id')->constrained('content_collections')->cascadeOnDelete();
            $table->string('field_key', 40);
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->unsignedSmallInteger('position')->default(0);

            $table->unique(['source_type', 'source_id', 'field_key', 'target_id'], 'collection_links_unique');
            $table->index(['target_type', 'target_id', 'source_type'], 'collection_links_target_index');
        });

        Schema::create('app_record_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_id')->constrained('app_records')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 20);
            // Names of changed fields and status moves. Never the values themselves.
            $table->json('details')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['record_id', 'id']);
        });

        // Files on records. Kept out of the media library: only people who may open the record can open them.
        Schema::create('app_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_id')->nullable()->constrained('app_records')->nullOnDelete();
            $table->string('field_key', 40);
            $table->string('disk', 40);
            $table->string('path');
            $table->string('filename');
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size');
            $table->timestamps();
        });

        $tables = config('permission.table_names');
        $now = now();

        foreach ([...self::STAFF, ...self::MANAGERS] as $name) {
            DB::table($tables['permissions'])->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        }

        // Records hold people's own data, so only administrators start with them.
        $roleId = DB::table($tables['roles'])->where('name', 'administrator')->where('guard_name', 'web')->value('id');

        if ($roleId) {
            DB::table($tables['permissions'])->whereIn('name', [...self::STAFF, ...self::MANAGERS])->where('guard_name', 'web')->pluck('id')
                ->each(fn ($id) => DB::table($tables['role_has_permissions'])->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (['app_files', 'app_record_events', 'collection_links', 'app_record_values', 'app_records', 'app_role_user', 'app_roles'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('content_collections', fn (Blueprint $table) => $table->dropColumn('app'));

        DB::table(config('permission.table_names')['permissions'])
            ->whereIn('name', [...self::STAFF, ...self::MANAGERS])->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

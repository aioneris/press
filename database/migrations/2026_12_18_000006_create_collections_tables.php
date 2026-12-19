<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Collections: structured content such as properties or jobs. A collection
 * has versioned field definitions; its entries are versioned content like
 * pages. entry_values holds the live values lists filter and sort by.
 */
return new class extends Migration
{
    private const EDITORS = ['view_any_entry', 'create_entry', 'update_entry', 'delete_entry', 'restore_entry', 'review_entry', 'publish_entry'];

    private const MANAGERS = ['manage_collections'];

    public function up(): void
    {
        Schema::create('content_collections', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('name', 80);
            $table->string('singular', 80);
            $table->string('description')->nullable();
            // "content" is published like pages; "record" is reserved for app data (bookings, orders).
            $table->string('kind', 20)->default('content');
            $table->string('path', 120)->nullable()->unique();
            $table->json('former_paths')->nullable();
            $table->unsignedBigInteger('active_schema_id')->nullable();
            $table->foreignId('layout_section_id')->nullable()->constrained('reusable_sections')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('collection_schemas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->constrained('content_collections')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('fields');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['collection_id', 'version']);
        });

        Schema::create('entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->constrained('content_collections')->restrictOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('draft_version_id')->nullable()->constrained('content_versions')->restrictOnDelete();
            $table->foreignId('published_version_id')->nullable()->constrained('content_versions')->restrictOnDelete();
            $table->foreignId('scheduled_version_id')->nullable()->constrained('content_versions')->restrictOnDelete();
            $table->string('draft_status', 20)->default('draft');
            $table->string('draft_slug')->nullable();
            $table->string('draft_title')->nullable();
            $table->string('published_slug')->nullable();
            $table->string('published_title')->nullable();
            $table->string('published_visibility', 20)->nullable();
            // Lower-case title, summary and searchable public fields of the live version.
            $table->longText('search_text')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('first_published_at')->nullable();
            $table->timestamp('scheduled_at')->nullable()->index();
            $table->timestamp('archived_at')->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['collection_id', 'published_slug']);
            $table->index(['collection_id', 'draft_slug']);
            $table->index(['collection_id', 'first_published_at']);
            $table->index(['collection_id', 'published_title']);
        });

        Schema::create('entry_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_id')->constrained('entries')->cascadeOnDelete();
            $table->foreignId('collection_id')->constrained('content_collections')->cascadeOnDelete();
            $table->string('field_key', 40);
            $table->string('string_value', 191)->nullable();
            $table->decimal('number_value', 24, 6)->nullable();
            $table->dateTime('date_value')->nullable();

            $table->unique(['entry_id', 'field_key']);
            $table->index(['collection_id', 'field_key', 'string_value'], 'entry_values_string_index');
            $table->index(['collection_id', 'field_key', 'number_value'], 'entry_values_number_index');
            $table->index(['collection_id', 'field_key', 'date_value'], 'entry_values_date_index');
        });

        $tables = config('permission.table_names');
        $now = now();

        foreach ([...self::EDITORS, ...self::MANAGERS] as $name) {
            DB::table($tables['permissions'])->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (['administrator' => [...self::EDITORS, ...self::MANAGERS], 'editor' => self::EDITORS] as $role => $permissions) {
            $roleId = DB::table($tables['roles'])->where('name', $role)->where('guard_name', 'web')->value('id');

            if ($roleId) {
                DB::table($tables['permissions'])->whereIn('name', $permissions)->where('guard_name', 'web')->pluck('id')
                    ->each(fn ($id) => DB::table($tables['role_has_permissions'])->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]));
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_values');
        Schema::dropIfExists('entries');
        Schema::dropIfExists('collection_schemas');
        Schema::dropIfExists('content_collections');

        DB::table(config('permission.table_names')['permissions'])
            ->whereIn('name', [...self::EDITORS, ...self::MANAGERS])->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A picture from the media library and a layout for each error page.
 * Deleting the picture from the library leaves the page without one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('error_pages', function (Blueprint $table) {
            $table->foreignId('image_id')->nullable()->after('button_url')->constrained('media')->nullOnDelete();
            $table->string('style', 20)->default('centered')->after('image_id');
        });
    }

    public function down(): void
    {
        Schema::table('error_pages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('image_id');
            $table->dropColumn('style');
        });
    }
};

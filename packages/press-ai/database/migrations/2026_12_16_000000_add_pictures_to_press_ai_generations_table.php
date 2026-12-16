<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('press_ai_generations', function (Blueprint $table) {
            // Where the pictures come from: drawn, stock or generated.
            $table->string('pictures', 20)->default('drawn')->after('publish');
            $table->unsignedSmallInteger('pictures_generated')->default(0)->after('output_tokens');
            $table->string('picture_model', 120)->nullable()->after('pictures_generated');
            $table->unsignedSmallInteger('stock_photos')->default(0)->after('picture_model');
        });
    }

    public function down(): void
    {
        Schema::table('press_ai_generations', function (Blueprint $table) {
            $table->dropColumn(['pictures', 'pictures_generated', 'picture_model', 'stock_photos']);
        });
    }
};

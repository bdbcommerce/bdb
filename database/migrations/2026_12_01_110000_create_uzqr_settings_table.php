<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Settings → UzQR: the connection (the key encrypted), the text under the code, the look of the QR picture, limits. */
    public function up(): void
    {
        Schema::create('uzqr_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(true);
            $table->string('base_url')->nullable(); // empty = UZQR_BASE_URL in .env
            $table->string('inn', 14)->nullable();
            $table->text('api_key')->nullable(); // encrypted
            $table->string('fiscal_module', 14)->nullable();
            $table->string('comment', 300)->nullable(); // under the amount in the caption
            $table->boolean('icons_enabled')->default(true); // a random icon in the centre
            $table->json('builtin_icons')->nullable(); // null = all the built-in ones
            $table->unsignedTinyInteger('icon_percent')->default(20); // icon width, % of the picture
            $table->unsignedTinyInteger('scale')->default(10); // pixels per QR module
            $table->unsignedTinyInteger('margin')->default(4); // white border, modules
            $table->decimal('min_amount', 14, 2)->nullable();
            $table->decimal('max_amount', 14, 2)->nullable();
            $table->unsignedInteger('daily_limit')->nullable();
            $table->timestamps();
        });

        Schema::create('uzqr_icons', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('path'); // private disk, uzqr-icons/<random>.png
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uzqr_icons');
        Schema::dropIfExists('uzqr_settings');
    }
};

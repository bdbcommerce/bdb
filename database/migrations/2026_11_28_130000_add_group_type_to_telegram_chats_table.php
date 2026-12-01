<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What kind of group it is: client | partner | internal (ours); null = not assigned yet. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_chats', function (Blueprint $table) {
            $table->string('group_type', 20)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('telegram_chats', function (Blueprint $table) {
            $table->dropIndex(['group_type']);
            $table->dropColumn('group_type');
        });
    }
};

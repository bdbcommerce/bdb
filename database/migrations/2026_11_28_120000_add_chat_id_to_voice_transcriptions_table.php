<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The chat a transcribed voice was sent in (a group has its own ID; telegram_id stays the sender — "from"). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voice_transcriptions', function (Blueprint $table) {
            $table->string('chat_id', 32)->nullable()->index()->after('file_unique_id');
        });
        // So far every voice came from a private chat: the chat is the sender.
        DB::table('voice_transcriptions')->whereNull('chat_id')->update(['chat_id' => DB::raw('telegram_id')]);
    }

    public function down(): void
    {
        Schema::table('voice_transcriptions', function (Blueprint $table) {
            $table->dropIndex(['chat_id']);
            $table->dropColumn('chat_id');
        });
    }
};

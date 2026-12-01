<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employees (contact_type employee): `responsibilities` — the role and duties, written by an admin;
 * `ai_conclusions` — what the AI concluded from this employee's conversations with clients (never edited by hand).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_users', function (Blueprint $table) {
            $table->text('responsibilities')->nullable();
            $table->text('ai_conclusions')->nullable();
            $table->timestamp('ai_conclusions_at')->nullable();
            $table->string('ai_conclusions_basis', 255)->nullable(); // e.g. "14 conversations, 96 messages, 30 days"
        });
    }

    public function down(): void
    {
        Schema::table('telegram_users', function (Blueprint $table) {
            $table->dropColumn(['responsibilities', 'ai_conclusions', 'ai_conclusions_at', 'ai_conclusions_basis']);
        });
    }
};

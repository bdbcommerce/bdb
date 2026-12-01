<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** UzQR payment codes asked for in Telegram chats ("10000 sumga uzqr") and what became of them. */
    public function up(): void
    {
        Schema::create('uzqr_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('external_id', 20)->unique(); // ours, sent to UzQR
            $table->string('invoice_id', 25)->nullable()->index(); // UzQR's
            $table->text('qr_text')->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('status', 20)->default('pending')->index(); // pending | paid | rejected | cancelled | expired | failed
            $table->string('pay_id', 20)->nullable();
            $table->string('card_type', 5)->nullable();
            $table->string('card_no', 20)->nullable(); // masked by UzQR
            $table->string('source', 20); // premium | group | bot
            $table->string('chat_id', 32)->index();
            $table->string('connection_id')->nullable(); // Premium-account chat
            $table->string('requested_by', 32)->nullable(); // Telegram ID of the employee
            $table->string('requested_by_name')->nullable();
            $table->unsignedBigInteger('request_message_id')->nullable();
            $table->unsignedBigInteger('qr_message_id')->nullable();
            $table->string('error', 500)->nullable();
            $table->string('receipt_url', 500)->nullable();
            $table->timestamp('receipt_sent_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uzqr_invoices');
    }
};

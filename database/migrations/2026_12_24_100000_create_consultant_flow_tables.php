<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every AI reply waits for the consultant (TELEGRAM_CONSULTANT_ID): the draft is also their card in the bot chat.
        Schema::table('ai_shadow_drafts', function (Blueprint $table) {
            $table->string('kind', 12)->default('answer'); // answer | instruction | reminder
            $table->json('context')->nullable(); // {note, question, client_request_id, facts, facts_saved, reminder, phone_button, language, seen}
            $table->string('card_message_id', 32)->nullable(); // the card in the consultant's bot chat
            $table->dateTime('card_sent_at')->nullable();
            $table->dateTime('awaiting_at')->nullable(); // "Correct" was pressed: the consultant's next message is for this card
            $table->dateTime('reminded_at')->nullable();
            $table->dateTime('escalated_at')->nullable();
        });

        // What the consultant told the AI about this client (latest last), read in every later turn.
        Schema::table('telegram_users', function (Blueprint $table) {
            $table->json('consultant_notes')->nullable(); // [{at, text}]
        });

        // The client's business, collected by the AI and saved only after the consultant confirms.
        Schema::table('clients', function (Blueprint $table) {
            $table->string('vat_status', 10)->nullable(); // payer | not_payer
            $table->string('vat_number', 20)->nullable();
            $table->text('produces')->nullable();
            $table->text('buys')->nullable();
            $table->text('offer_ideas')->nullable();
        });

        // "Write to me after the 15th": agreed with the client; the message itself still goes through the consultant.
        Schema::create('client_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('due_at');
            $table->string('reason', 300)->nullable();
            $table->string('status', 10)->default('planned'); // planned | drafted | cancelled | skipped
            $table->string('created_by', 100)->default('AI');
            $table->timestamps();
            $table->index(['status', 'due_at']);
        });

        // Offers already agreed under the old flow become reminders.
        DB::table('chat_conversations')->where('sales_state', 'like', '%follow_up_at%')->orderBy('id')->each(function ($c) {
            $state = json_decode((string) $c->sales_state, true);
            $user = DB::table('telegram_users')->where('telegram_id', $c->external_id)->value('id');
            if (! is_array($state) || empty($state['follow_up_at']) || isset($state['follow_up_sent']) || ! $user) {
                return;
            }
            // The old flow dropped the follow-up when the customer wrote again after cancelling.
            $cancelled = strtotime((string) ($state['cancelled_at'] ?? ''));
            foreach ((array) json_decode((string) $c->messages, true) as $m) {
                if ($cancelled && is_array($m) && ($m['role'] ?? null) === 'user' && strtotime((string) ($m['at'] ?? '')) > $cancelled) {
                    return;
                }
            }
            DB::table('client_reminders')->where('telegram_user_id', $user)->delete(); // one per client: the newest session's
            DB::table('client_reminders')->insert(['telegram_user_id' => $user, 'chat_conversation_id' => $c->id,
                'due_at' => date('Y-m-d H:i:s', strtotime($state['follow_up_at'])), 'reason' => mb_substr((string) ($state['summary'] ?? ''), 0, 300) ?: null,
                'status' => 'planned', 'created_by' => 'AI', 'created_at' => now(), 'updated_at' => now()]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_reminders');
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn(['vat_status', 'vat_number', 'produces', 'buys', 'offer_ideas']));
        Schema::table('telegram_users', fn (Blueprint $table) => $table->dropColumn('consultant_notes'));
        Schema::table('ai_shadow_drafts', fn (Blueprint $table) => $table->dropColumn(['kind', 'context', 'card_message_id', 'card_sent_at', 'awaiting_at', 'reminded_at', 'escalated_at']));
    }
};

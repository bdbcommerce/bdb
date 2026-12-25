<?php

use App\Services\ChatAssistant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The AI assistant is called Rustam everywhere (owner, 2026-12-25): the sales employee was Malika, the website chat Belgi. */
return new class extends Migration
{
    public function up(): void
    {
        // An unused template was called Rustam too (head of sales, never writes to customers): now Sardor.
        DB::table('ai_employees')->where('name', 'Rustam')->where('kind', '!=', 'sales')->update(['name' => 'Sardor']);
        $ids = $this->employee('Malika', 'Rustam');
        // The name written out in the texts staff edited: the employee's card and prompts, the playbook and the platform rules.
        $this->replace('ai_employees', ['manner', 'say', 'avoid', 'handover'], 'Malika', 'Rustam', $ids);
        $this->replace('ai_employee_prompts', ['prompt'], 'Malika', 'Rustam', DB::table('ai_employee_prompts')->whereIn('ai_employee_id', $ids)->pluck('id')->all());
        $this->replace('sales_assistant_settings', ['prompt', 'platform_rules'], 'Malika', 'Rustam', DB::table('sales_assistant_settings')->pluck('id')->all());
        $this->mainPrompt('You are Belgi', 'You are Rustam');
    }

    /** The names only: "Rustam" in the texts may be a real person by then. */
    public function down(): void
    {
        $this->employee('Rustam', 'Malika');
        $this->mainPrompt('You are Rustam', 'You are Belgi');
    }

    /** @return list<int> */
    private function employee(string $from, string $to): array
    {
        $ids = DB::table('ai_employees')->where('name', $from)->where('kind', 'sales')->pluck('id')->all();
        DB::table('ai_employees')->whereIn('id', $ids)->update(['name' => $to]);

        return $ids;
    }

    /** The main prompt of the website chat (Admin → AI rules & info), also when staff edited the rest of it. */
    private function mainPrompt(string $from, string $to): void
    {
        $this->replace('ai_instructions', ['content'], $from, $to, DB::table('ai_instructions')->where('kind', 'prompt')->pluck('id')->all());
        rescue(fn () => ChatAssistant::forgetKnowledge(), report: false); // the prompt is cached
    }

    private function replace(string $table, array $columns, string $from, string $to, array $ids): void
    {
        foreach (DB::table($table)->whereIn('id', $ids)->get() as $row) {
            foreach ($columns as $column) {
                // Whole words, also with an Uzbek ending ("Malikaman").
                $new = preg_replace('/(?<!\p{L})'.preg_quote($from, '/').'(?=(?:man|ning|ni|ga|dan|da)?(?!\p{L}))/u', $to, (string) $row->{$column});
                if (is_string($new) && $new !== (string) $row->{$column}) {
                    DB::table($table)->where('id', $row->id)->update([$column => $new]);
                }
            }
        }
    }
};

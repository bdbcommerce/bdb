<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatConversation;
use App\Models\ChatLead;

class ChatLeadController extends Controller
{
    public function index()
    {
        $leads = ChatLead::latest()->paginate(30);

        // Sales assistant leads keep {items, city, …, conversation_id} instead of a chat: which of those conversations
        // still exist (one query for the page).
        $ids = $leads->getCollection()->map(fn (ChatLead $lead) => is_array($lead->transcript) && is_numeric($lead->transcript['conversation_id'] ?? null)
            ? (int) $lead->transcript['conversation_id'] : null)->filter(fn ($id) => $id > 0)->unique()->values();
        $conversations = $ids->isEmpty() ? [] : ChatConversation::whereIn('id', $ids)->pluck('id')->all();

        return view('admin.chat-leads.index', compact('leads', 'conversations'));
    }

    public function update(ChatLead $chatLead)
    {
        $chatLead->update(['is_handled' => ! $chatLead->is_handled]);

        return back();
    }

    public function destroy(ChatLead $chatLead)
    {
        $chatLead->delete();

        return back()->with('success', 'Lead deleted.');
    }
}

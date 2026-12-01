<?php

namespace App\Http\Controllers\Dashboard;

use App\Events\StaffChatMessageSent;
use App\Http\Controllers\Controller;
use App\Models\StaffChatMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class StaffChatController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->canUseStaffChat(), 403);

        return view('dashboard.staff-chat.index');
    }

    public function messages(Request $request)
    {
        abort_unless($request->user()->canUseStaffChat(), 403);
        $validated = $request->validate([
            'before' => 'nullable|integer|min:1|prohibits:after',
            'after' => 'nullable|integer|min:0',
        ]);
        $after = $validated['after'] ?? null;
        $messages = StaffChatMessage::query()
            ->when($validated['before'] ?? null, fn ($query, $id) => $query->where('id', '<', $id))
            ->when($after !== null, fn ($query) => $query->where('id', '>', $after)->oldest('id'), fn ($query) => $query->latest('id'))
            ->limit(51)->get();
        $page = $messages->take(50);

        return response()->json([
            'messages' => ($after === null ? $page->reverse() : $page)->values()->map->chatPayload(),
            'has_older' => $after === null && $messages->count() > 50,
            'has_newer' => $after !== null && $messages->count() > 50,
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->canUseStaffChat(), 403);
        $validated = $request->validate(['message' => 'required|string|max:2000']);
        $message = StaffChatMessage::create([
            'sender_id' => $request->user()->id,
            'sender_name' => $request->user()->name,
            'message' => $validated['message'],
        ])->chatPayload();

        try {
            broadcast(new StaffChatMessageSent($message));
        } catch (\Throwable $e) {
            Log::warning('Staff chat broadcast failed', ['message_id' => $message['id'], 'error' => $e->getMessage()]);
        }

        return response()->json(['message' => $message], 201);
    }
}

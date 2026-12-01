<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffChatMessage extends Model
{
    protected $fillable = ['sender_id', 'sender_name', 'message'];

    public function chatPayload(): array
    {
        return [
            'id' => $this->id,
            'sender_name' => $this->sender_name,
            'message' => $this->message,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}

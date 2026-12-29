<?php

namespace App\GraphQL\Mutations;

use App\Http\Controllers\AIEngineerController;
use Illuminate\Support\Str;
use Laravel\Ai\Models\Conversation;

/** Mengirim pesan tidak ada di sini: itu REST + SSE, lihat routes/api.php. */
class ConversationMutator
{
    public function start($_, array $args): Conversation
    {
        return auth('api')->user()->conversations()->create([
            'id' => (string) Str::uuid7(),
            'title' => AIEngineerController::NEW_TITLE,
        ]);
    }

    public function delete($_, array $args): bool
    {
        $conversation = auth('api')->user()->conversations()->findOrFail($args['id']);

        $conversation->messages()->delete();
        $conversation->delete();

        return true;
    }
}

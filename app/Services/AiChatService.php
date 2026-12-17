<?php

namespace App\Services;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AiChatService
{
    private const HISTORY_LIMIT = 20;

    private const SYSTEM_PROMPT = 'You are the Rackscore assistant. Help the user with hunting, fishing, trophy scoring, species, and how to use the app. Keep answers clear and practical. Never invent a score, measurement, or personal record. If you are unsure, say so.';

    /**
     * Send a user message, call gpt-4o with that chat's recent history, and store both turns.
     *
     * @return array{conversation: AiConversation, user_message: AiMessage, assistant_message: AiMessage}
     */
    public function send(User $user, string $message, ?int $conversationId = null): array
    {
        $conversation = null;
        $history = [];

        if ($conversationId) {
            $conversation = AiConversation::where('user_id', $user->id)->findOrFail($conversationId);
            $history = $conversation->messages()
                ->orderByDesc('id')
                ->limit(self::HISTORY_LIMIT)
                ->get()
                ->reverse()
                ->map(fn (AiMessage $row) => [
                    'role' => $row->role,
                    'content' => $row->content,
                ])
                ->values()
                ->all();
        }

        $name = $user->full_name ?: $user->username ?: 'Hunter';
        $reply = $this->complete(array_merge(
            [[
                'role' => 'system',
                'content' => self::SYSTEM_PROMPT . ' The user\'s name is ' . $name . '.',
            ]],
            $history,
            [[
                'role' => 'user',
                'content' => $message,
            ]],
        ));

        $title = Str::limit(Str::squish($message), 80);

        return DB::transaction(function () use ($conversation, $user, $message, $reply, $title) {
            if (!$conversation) {
                $conversation = AiConversation::create([
                    'user_id' => $user->id,
                    'title' => $title,
                ]);
            } elseif (!$conversation->title) {
                $conversation->title = $title;
                $conversation->save();
            }

            $userMessage = $conversation->messages()->create([
                'role' => 'user',
                'content' => $message,
            ]);
            $assistantMessage = $conversation->messages()->create([
                'role' => 'assistant',
                'content' => $reply,
            ]);

            return [
                'conversation' => $conversation->fresh(),
                'user_message' => $userMessage,
                'assistant_message' => $assistantMessage,
            ];
        });
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     */
    private function complete(array $messages): string
    {
        $key = config('services.openai.key');
        if (!is_string($key) || $key === '') {
            throw new Exception('OpenAI API key is not configured', 500);
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $key,
            ])->timeout(90)->post('https://api.openai.com/v1/chat/completions', [
                'model' => config('services.openai.chat_model', 'gpt-4o'),
                'messages' => $messages,
                'temperature' => 0.7,
                'max_tokens' => 1024,
            ]);
        } catch (\Throwable $e) {
            Log::error('OpenAI chat request error', ['error' => $e->getMessage()]);
            throw new Exception('Unable to get a reply from AI', 502);
        }

        if (!$response->successful()) {
            Log::error('OpenAI chat failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            throw new Exception('Unable to get a reply from AI', 502);
        }

        $content = trim((string) $response->json('choices.0.message.content'));
        if ($content === '') {
            throw new Exception('AI returned an empty reply', 502);
        }

        return $content;
    }
}

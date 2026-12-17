<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AiConversation;
use App\Models\User;
use App\Services\AiChatService;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class AiChatController extends Controller
{
    protected AiChatService $aiChat;

    public function __construct(AiChatService $aiChat)
    {
        $this->aiChat = $aiChat;
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $user = $this->user();
            $perPage = max(1, min((int) $request->query('per_page', 20), 50));
            $page = max(1, (int) $request->query('page', 1));

            $chats = AiConversation::query()
                ->where('user_id', $user->id)
                ->with('latestMessage')
                ->orderByDesc('updated_at')
                ->paginate($perPage, ['*'], 'page', $page);

            return response()->json($chats);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $user = $this->user();
            $limit = max(1, min((int) $request->query('limit', 50), 100));

            $conversation = AiConversation::where('user_id', $user->id)->findOrFail($id);
            $messages = $conversation->messages()
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->reverse()
                ->values();

            return response()->json([
                'conversation' => $conversation,
                'messages' => $messages,
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json(['error' => 'Chat not found'], 404);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'message' => 'required|string|max:4000',
                'conversation_id' => 'nullable|integer',
            ]);

            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()->first()], 422);
            }

            $message = trim((string) $request->input('message'));
            if ($message === '') {
                return response()->json(['error' => 'Message is required'], 422);
            }

            $result = $this->aiChat->send(
                $this->user(),
                $message,
                $request->filled('conversation_id') ? (int) $request->input('conversation_id') : null,
            );

            return response()->json($result, 200);
        } catch (ModelNotFoundException $e) {
            return response()->json(['error' => 'Chat not found'], 404);
        } catch (Exception $e) {
            $code = (int) $e->getCode();

            return response()->json(
                ['error' => $e->getMessage()],
                ($code >= 400 && $code < 600) ? $code : 500
            );
        }
    }

    public function destroy(int $id): JsonResponse
    {
        try {
            $user = $this->user();
            $conversation = AiConversation::where('user_id', $user->id)->findOrFail($id);
            $conversation->delete();

            return response()->json(['message' => 'Chat deleted'], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json(['error' => 'Chat not found'], 404);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}

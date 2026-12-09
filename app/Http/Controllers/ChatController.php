<?php

namespace App\Http\Controllers;

use App\Jobs\SendChatPushNotification;
use App\Models\ChatMessage;
use App\Models\Group;
use App\Services\GroupChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chat del grupo (contrato C11). Todas las acciones exigen ser miembro REAL del grupo.
 */
class ChatController extends Controller
{
    public function __construct(private GroupChatService $chat) {}

    private function notMember(): JsonResponse
    {
        return response()->json([
            'error' => 'not_member',
            'message' => __('controllers.questions.not_member'),
        ], 403);
    }

    /**
     * GET chat.messages (C11).
     */
    public function messages(Request $request, Group $group): JsonResponse
    {
        if (! $this->chat->isMember($group, $request->user())) {
            return $this->notMember();
        }

        $validated = $request->validate([
            'limit' => 'nullable|integer|min:1|max:'.GroupChatService::MAX_LIMIT,
            'before_id' => 'nullable|integer|min:1|prohibits:after_id',
            'after_id' => 'nullable|integer|min:0',
        ]);

        return response()->json($this->chat->messages(
            $group,
            $request->user(),
            (int) ($validated['limit'] ?? GroupChatService::DEFAULT_LIMIT),
            isset($validated['before_id']) ? (int) $validated['before_id'] : null,
            isset($validated['after_id']) ? (int) $validated['after_id'] : null,
        ));
    }

    public function store(Request $request, Group $group)
    {
        if (! $this->chat->isMember($group, $request->user())) {
            if ($request->expectsJson()) {
                return $this->notMember();
            }
            abort(403, __('controllers.questions.not_member'));
        }

        $request->validate([
            'message' => 'required|string|max:1000',
        ]);

        // Buscar mensaje igual en los últimos 5 segundos
        $existingMessage = ChatMessage::where('user_id', auth()->id())
            ->where('group_id', $group->id)
            ->where('message', $request->message)
            ->where('created_at', '>=', now()->subSeconds(5))
            ->first();

        if ($existingMessage) {
            $text = 'Por favor, espera antes de enviar el mismo mensaje nuevamente.';

            if ($request->wantsJson()) {
                return response()->json(['error' => 'duplicate', 'message' => $text], 429);
            }
            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => $text], 429);
            }

            return back()->with('error', $text);
        }

        $message = ChatMessage::create([
            'user_id' => auth()->id(),
            'group_id' => $group->id,
            'message' => $request->message,
        ]);

        // Marcar el mensaje como leído por el remitente
        $message->markAsRead(auth()->user());

        $this->chat->forgetCaches($group);

        // Enviar notificación push
        SendChatPushNotification::dispatch($message->id);

        $message->load('user:id,name,avatar,avatar_provider,avatar_cloudflare_id');
        $payload = $this->chat->messageToArray($message, $request->user());

        // C11: cliente JSON (Accept: application/json).
        if ($request->wantsJson()) {
            return response()->json(['message' => $payload], 201);
        }

        // Ajax antiguo de group-chat.blade.php (X-Requested-With): misma forma que antes
        // (message.message y message.user.name), pero sin serializar el modelo User completo.
        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => $payload + [
                    'message' => $message->message,
                    'group_id' => $message->group_id,
                    'user_id' => $message->user_id,
                ],
                'html' => view('partials.chat-message', ['message' => $message])->render(),
            ]);
        }

        return back()
            ->with('success', __('controllers.chat.message_sent'))
            ->withFragment('chatForm');
    }

    public function markAsRead(Request $request, Group $group): JsonResponse
    {
        if (! $this->chat->isMember($group, $request->user())) {
            return $this->notMember();
        }

        $validated = $request->validate([
            'up_to_id' => 'nullable|integer|min:1',
        ]);

        $unread = $this->chat->markAsRead(
            $group,
            $request->user(),
            isset($validated['up_to_id']) ? (int) $validated['up_to_id'] : null
        );

        $this->chat->forgetCaches($group);

        return response()->json([
            'success' => true,
            'unread_count' => $unread,
        ]);
    }

    public function getUnreadCount(Request $request, Group $group): JsonResponse
    {
        if (! $this->chat->isMember($group, $request->user())) {
            return $this->notMember();
        }

        return response()->json([
            'unread_count' => $this->chat->unreadCount($group, $request->user()),
        ]);
    }
}

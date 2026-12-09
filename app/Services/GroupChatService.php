<?php

namespace App\Services;

use App\Models\ChatMessage;
use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Contrato C11: chat del grupo en JSON. Queries fijas por peticion; del autor solo nombre y avatar.
 */
class GroupChatService
{
    public const DEFAULT_LIMIT = 30;

    public const MAX_LIMIT = 50;

    private const USER_COLUMNS = ['id', 'name', 'avatar', 'avatar_provider', 'avatar_cloudflare_id'];

    /** Miembro REAL del grupo (sin excepcion para is_admin). */
    public function isMember(Group $group, ?User $user): bool
    {
        return $user !== null
            && DB::table('group_user')->where('group_id', $group->id)->where('user_id', $user->id)->exists();
    }

    public function messages(Group $group, User $me, int $limit, ?int $beforeId, ?int $afterId): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $query = ChatMessage::query()
            ->where('group_id', $group->id)
            ->with('user:'.implode(',', self::USER_COLUMNS));

        if ($afterId !== null) {
            // Nuevos desde el ultimo que tiene el cliente, del mas antiguo al mas nuevo.
            $messages = $query->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get();
            $hasMore = false;
        } else {
            if ($beforeId !== null) {
                $query->where('id', '<', $beforeId);
            }
            $messages = $query->orderByDesc('id')->limit($limit + 1)->get();
            $hasMore = $messages->count() > $limit;
            $messages = $messages->take($limit)->reverse()->values();
        }

        return [
            'messages' => $messages->map(fn (ChatMessage $message) => $this->messageToArray($message, $me))->all(),
            'has_more' => $hasMore,
            'unread_count' => $this->unreadCount($group, $me),
            'last_read_id' => $this->lastReadId($group, $me),
            'server_time' => now()->toIso8601String(),
        ];
    }

    /** Mensajes del grupo de otros usuarios que no he visto. */
    public function unreadCount(Group $group, User $me): int
    {
        return ChatMessage::query()
            ->where('group_id', $group->id)
            ->where('user_id', '!=', $me->id)
            ->whereNotExists(function ($query) use ($me) {
                $query->selectRaw('1')
                    ->from('chat_message_user')
                    ->whereColumn('chat_message_user.chat_message_id', 'chat_messages.id')
                    ->where('chat_message_user.user_id', $me->id);
            })
            ->count();
    }

    public function lastReadId(Group $group, User $me): ?int
    {
        $id = DB::table('chat_message_user')
            ->join('chat_messages', 'chat_messages.id', '=', 'chat_message_user.chat_message_id')
            ->where('chat_messages.group_id', $group->id)
            ->where('chat_message_user.user_id', $me->id)
            ->max('chat_message_user.chat_message_id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Marca como leidos en bloque (INSERT IGNORE ... SELECT) los mensajes del grupo, todos o hasta
     * up_to_id incluido. Los ya marcados no cambian.
     */
    public function markAsRead(Group $group, User $me, ?int $upToId = null): int
    {
        $now = now()->toDateTimeString();

        $select = DB::table('chat_messages')
            ->where('group_id', $group->id)
            ->when($upToId !== null, fn ($query) => $query->where('id', '<=', $upToId))
            ->selectRaw('id, ?, 1, ?, ?, ?', [$me->id, $now, $now, $now]);

        DB::table('chat_message_user')->insertOrIgnoreUsing(
            ['chat_message_id', 'user_id', 'is_read', 'read_at', 'created_at', 'updated_at'],
            $select
        );

        return $this->unreadCount($group, $me);
    }

    public function messageToArray(ChatMessage $message, User $me): array
    {
        $author = $message->user;

        return [
            'id' => $message->id,
            'text' => $message->message,
            'created_at' => $message->created_at?->toIso8601String(),
            'user' => $author ? [
                'user_id' => $author->id,
                'name' => $author->name,
                'avatar_url' => ($author->avatar || $author->avatar_cloudflare_id) ? $author->getAvatarUrl('small') : null,
            ] : null,
            'is_mine' => (int) $message->user_id === (int) $me->id,
        ];
    }

    /** Claves de cache que dependen del chat (las que ya invalidaba el controlador). */
    public function forgetCaches(Group $group): void
    {
        foreach ([
            "group_{$group->id}_show_data",
            "group_{$group->id}_roles",
            "group_{$group->id}_social_question",
            "group.{$group->id}.chat_messages",
            "group.{$group->id}.unread_messages",
        ] as $key) {
            cache()->forget($key);
        }
    }
}

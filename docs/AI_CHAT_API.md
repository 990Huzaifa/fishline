# Fishline AI Chat API

Base path: `/api`  
Content-Type: `application/json`  
Auth: `Authorization: Bearer {token}` (Sanctum). All routes below are inside `auth:sanctum`.

Source of truth: `app/Http/Controllers/User/AiChatController.php`, `app/Services/AiChatService.php`, `routes/api.php`.

Model: OpenAI `gpt-4o` (`OPENAI_CHAT_MODEL`, default `gpt-4o`). Key: `OPENAI_API_KEY`.

---

## What gets stored

Each signed-in user has their own chats. A chat is one row in `ai_conversations`. Every turn is two rows in `ai_messages`:

| `role` | What it is |
|--------|------------|
| `user` | The message the client sent |
| `assistant` | The GPT reply |

Both rows are written only after GPT returns a reply. If OpenAI fails, nothing is saved for that turn.

The last 20 messages of that chat are sent back to GPT as context on the next message. The full history stays in the database and is returned by `GET /api/ai-chats/{id}`.

A user can only read or delete their own chats. Another user's `conversation_id` returns `404`.

---

## Shared shapes

### Conversation

```json
{
  "id": 1,
  "user_id": 20,
  "title": "Whitetail ka score kaise nikalte hain?",
  "created_at": "2026-12-17T11:00:00.000000Z",
  "updated_at": "2026-12-17T11:05:00.000000Z"
}
```

`title` is the first user message, collapsed to a single line and cut at 80 characters. Later messages do not change it.

### Message

```json
{
  "id": 2,
  "ai_conversation_id": 1,
  "role": "assistant",
  "content": "A typical whitetail score uses inside spread plus the length and mass of each point.",
  "created_at": "2026-12-17T11:00:02.000000Z",
  "updated_at": "2026-12-17T11:00:02.000000Z"
}
```

`role` is `user` or `assistant`.

### Error body

```json
{ "error": "Chat not found" }
```

Missing or invalid token (Sanctum):

```json
{ "message": "Unauthenticated." }
```

Status `401`.

---

## 1. `POST /api/ai-chats`

Send a message. Creates a new chat when `conversation_id` is omitted. Continues an existing chat when `conversation_id` is sent.

### New chat

```json
{
  "message": "Whitetail ka score kaise nikalte hain?"
}
```

### Continue a chat

```json
{
  "message": "8 point ka kya matlab hai?",
  "conversation_id": 1
}
```

| Field | Required | Rules |
|-------|----------|--------|
| `message` | yes | string, max 4000 characters, not blank after trim |
| `conversation_id` | no | integer. Must be a chat owned by the token user |

### Success — `200`

```json
{
  "conversation": {
    "id": 1,
    "user_id": 20,
    "title": "Whitetail ka score kaise nikalte hain?",
    "created_at": "2026-12-17T11:00:00.000000Z",
    "updated_at": "2026-12-17T11:00:02.000000Z"
  },
  "user_message": {
    "id": 1,
    "ai_conversation_id": 1,
    "role": "user",
    "content": "Whitetail ka score kaise nikalte hain?",
    "created_at": "2026-12-17T11:00:02.000000Z",
    "updated_at": "2026-12-17T11:00:02.000000Z"
  },
  "assistant_message": {
    "id": 2,
    "ai_conversation_id": 1,
    "role": "assistant",
    "content": "A typical whitetail score uses inside spread plus the length and mass of each point.",
    "created_at": "2026-12-17T11:00:02.000000Z",
    "updated_at": "2026-12-17T11:00:02.000000Z"
  }
}
```

Save `conversation.id` and send it as `conversation_id` on the next message in the same chat.

### Errors

| Status | Body | When |
|--------|------|------|
| `401` | `{ "message": "Unauthenticated." }` | Missing or invalid token |
| `422` | `{ "error": "The message field is required." }` | `message` missing, not a string, or longer than 4000 |
| `422` | `{ "error": "Message is required" }` | `message` is only whitespace |
| `404` | `{ "error": "Chat not found" }` | `conversation_id` does not exist, or belongs to another user |
| `500` | `{ "error": "OpenAI API key is not configured" }` | `OPENAI_API_KEY` is empty |
| `502` | `{ "error": "Unable to get a reply from AI" }` | OpenAI request failed or timed out (90s) |
| `502` | `{ "error": "AI returned an empty reply" }` | OpenAI returned no text |

---

## 2. `GET /api/ai-chats`

List the token user's chats, newest activity first.

### Query

| Param | Default | Rules |
|-------|---------|--------|
| `page` | `1` | integer, minimum 1 |
| `per_page` | `20` | integer, clamped to 1–50 |

Example: `GET /api/ai-chats?page=1&per_page=20`

### Success — `200`

Laravel paginator. Each item includes `latest_message` (the newest message in that chat, or `null` if the chat has none).

```json
{
  "current_page": 1,
  "data": [
    {
      "id": 1,
      "user_id": 20,
      "title": "Whitetail ka score kaise nikalte hain?",
      "created_at": "2026-12-17T11:00:00.000000Z",
      "updated_at": "2026-12-17T11:05:00.000000Z",
      "latest_message": {
        "id": 4,
        "ai_conversation_id": 1,
        "role": "assistant",
        "content": "An 8-point buck usually has four points on each antler, counting the tips.",
        "created_at": "2026-12-17T11:05:00.000000Z",
        "updated_at": "2026-12-17T11:05:00.000000Z"
      }
    }
  ],
  "per_page": 20,
  "total": 1,
  "last_page": 1,
  "from": 1,
  "to": 1,
  "next_page_url": null,
  "prev_page_url": null
}
```

### Errors

| Status | Body | When |
|--------|------|------|
| `401` | `{ "message": "Unauthenticated." }` | Missing or invalid token |
| `500` | `{ "error": "..." }` | Server error |

---

## 3. `GET /api/ai-chats/{id}`

One chat plus its messages, oldest first in the returned window.

### Query

| Param | Default | Rules |
|-------|---------|--------|
| `limit` | `50` | integer, clamped to 1–100 |

This returns the latest `limit` messages, ordered oldest → newest. It is not page-based.

Example: `GET /api/ai-chats/1?limit=50`

### Success — `200`

```json
{
  "conversation": {
    "id": 1,
    "user_id": 20,
    "title": "Whitetail ka score kaise nikalte hain?",
    "created_at": "2026-12-17T11:00:00.000000Z",
    "updated_at": "2026-12-17T11:05:00.000000Z"
  },
  "messages": [
    {
      "id": 1,
      "ai_conversation_id": 1,
      "role": "user",
      "content": "Whitetail ka score kaise nikalte hain?",
      "created_at": "2026-12-17T11:00:02.000000Z",
      "updated_at": "2026-12-17T11:00:02.000000Z"
    },
    {
      "id": 2,
      "ai_conversation_id": 1,
      "role": "assistant",
      "content": "A typical whitetail score uses inside spread plus the length and mass of each point.",
      "created_at": "2026-12-17T11:00:02.000000Z",
      "updated_at": "2026-12-17T11:00:02.000000Z"
    }
  ]
}
```

### Errors

| Status | Body | When |
|--------|------|------|
| `401` | `{ "message": "Unauthenticated." }` | Missing or invalid token |
| `404` | `{ "error": "Chat not found" }` | Unknown id, or another user's chat |
| `500` | `{ "error": "..." }` | Server error |

---

## 4. `DELETE /api/ai-chats/{id}`

Deletes the chat and every message in it.

### Success — `200`

```json
{
  "message": "Chat deleted"
}
```

### Errors

| Status | Body | When |
|--------|------|------|
| `401` | `{ "message": "Unauthenticated." }` | Missing or invalid token |
| `404` | `{ "error": "Chat not found" }` | Unknown id, or another user's chat |
| `500` | `{ "error": "..." }` | Server error |

---

## Client flow

1. `POST /api/ai-chats` with only `message`.
2. Keep `conversation.id` from the response.
3. Later messages in that thread include `conversation_id`.
4. Render `user_message` and `assistant_message` in that order.
5. Open an old thread with `GET /api/ai-chats/{id}`.
6. Chat list for the sidebar is `GET /api/ai-chats`.

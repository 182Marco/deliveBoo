<?php

namespace App\Http\Controllers\Api;

use App\Agent\AgentRunner;
use App\Agent\Conversations\Visibility;
use App\Agent\Guard\ScopeGate;
use App\Agent\Memory\Recall;
use App\AgentConversation;
use App\AgentMessage;
use App\Agent\Llm\LlmClient;
use App\Agent\Quota\StreamSlots;
use App\Agent\Quota\UsageMeter;
use App\Agent\Sql\Actor;
use App\Http\Controllers\Controller;
use App\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

// POST /api/assistant/chat: one answer of the AI assistant, streamed as Server-Sent Events (.claude/plans/PIANO_ASSISTENTE_AI.md, B).
// Who is asking comes ONLY from the session (never from the body); the body carries a message, the page hint and, for guests, the history
// (which is treated as untrusted text by AgentRunner). Errors before the stream are JSON with a code; the site translates the codes.
class AssistantController extends Controller
{
    public function chat(Request $request, LlmClient $llm, UsageMeter $meter): JsonResponse|StreamedResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:'.(int) config('agent.llm.max_message_chars')],
            'history' => ['sometimes', 'array', 'max:'.(int) config('agent.llm.max_history_turns')],
            'history.*.role' => ['required_with:history', 'string', 'in:user,assistant'],
            'history.*.content' => ['required_with:history', 'string', 'max:'.(int) config('agent.llm.max_message_chars')],
            'conversation_id' => ['sometimes', 'nullable', 'uuid'],
            'context.restaurant_slug' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);

        $user = $request->user();
        $actor = Actor::forUser($user);
        $subject = $meter->subject($actor, $user, $request);
        if ($denial = $meter->denial($actor, $subject)) {
            return response()->json(['error' => $denial], 429);
        }
        $slot = StreamSlots::acquire();
        if ($slot === null) {
            return response()->json(['error' => 'busy'], 429);
        }

        // a hint from the page, looked up again on the server: only the public name of a restaurant that exists
        $context = [];
        if (! empty($data['context']['restaurant_slug'])) {
            $name = Restaurant::where('slug', $data['context']['restaurant_slug'])->value('name');
            $context = $name ? ['restaurant_name' => $name] : [];
        }
        $locale = app()->getLocale();
        $history = $data['history'] ?? [];
        $message = $data['message'];
        $model = (string) config('agent.llm.model');

        // signed-in accounts (the shared demo ones too) keep their conversations: the history then comes from the database
        $conversation = null;
        $visibility = null;
        $recall = '';
        if ($user && ! $actor->isGuest()) {
            $visibility = new Visibility($user);
            if (! empty($data['conversation_id'])) {
                $conversation = AgentConversation::find($data['conversation_id']);
                if (! $conversation || $user->cannot('manage', $conversation)) {
                    StreamSlots::release($slot);
                    abort(404);
                }
                $stored = $conversation->messages()->get();
                $history = $visibility->history($stored, (int) config('agent.llm.max_history_turns'));
                $recall = Recall::block($stored, $visibility);
            } else {
                $conversation = AgentConversation::create(['user_id' => $user->id, 'title' => mb_substr($message, 0, 60), 'locale' => $locale, 'last_message_at' => now()]);
                $history = [];
            }
            AgentMessage::create(['conversation_id' => $conversation->id, 'role' => 'user', 'content' => $message, 'scope' => $actor->level, 'created_at' => now()]);
        }

        return response()->stream(function () use ($llm, $meter, $actor, $subject, $history, $message, $locale, $context, $slot, $model, $conversation, $visibility, $recall) {
            // a web request may run the whole answer; the command line (tests) has no limit and must keep none
            if (PHP_SAPI !== 'cli') {
                @set_time_limit((int) max(config('agent.llm.max_seconds'), config('agent.llm.max_seconds_admin', 0)) + 15);
            }
            $send = function (string $event, array $payload) {
                echo "event: {$event}\ndata: ".json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };
            try {
                // the first bytes leave at once: the page knows the answer is on its way before the model has said anything
                $send('ready', []);
                if ($conversation) {
                    $send('meta', ['conversation_id' => $conversation->id]);
                }
                $result = (new AgentRunner($llm, gate: config('agent.scope_gate.enabled') ? new ScopeGate($llm) : null))->run($actor, $history, $message, function (array $e) use ($send) {
                    $type = $e['type'];
                    unset($e['type']);
                    $send($type, $e);
                }, null, $locale, $context, $recall);
                $meter->record($subject, $model, $result);
                if ($conversation && ($result->text !== '' || $result->proposal || $result->findings)) {
                    AgentMessage::create([
                        'conversation_id' => $conversation->id, 'role' => 'assistant', 'content' => $result->text, 'proposal' => $result->proposal, 'findings' => $result->findings, 'trace' => $result->trace ?: null, 'recall' => $result->recall ?: null, 'scope' => $actor->level,
                        'scope_restaurants' => $actor->level === Actor::PARTNER ? $visibility->ownedNow() : null,
                        'model' => $model, 'tokens_in' => $result->usage['input'], 'tokens_out' => $result->usage['output'], 'created_at' => now(),
                    ]);
                    $conversation->forceFill(['last_message_at' => now()])->save();
                }
            } catch (\Throwable $e) {
                report($e);
                $send('error', ['code' => 'failed']);
                $send('done', []);
            } finally {
                StreamSlots::release($slot);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    // the conversations of the signed-in account, newest first (nothing for guests: 401 from auth)
    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();
        return response()->json(['conversations' => AgentConversation::where('user_id', $user->id)
            ->orderByDesc('last_message_at')->orderByDesc('created_at')->limit(50)
            ->get(['id', 'title', 'last_message_at'])
            ->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'last_message_at' => $c->last_message_at?->toIso8601String()])]);
    }

    public function conversation(Request $request, string $id): JsonResponse
    {
        $conversation = $this->owned($request, $id);

        return response()->json(['id' => $conversation->id, 'title' => $conversation->title,
            'messages' => (new Visibility($request->user()))->present($conversation->messages()->get())]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->owned($request, $id)->delete();

        return response()->json(['deleted' => true]);
    }

    // another account's conversation, a malformed id and a missing one all look the same: 404
    private function owned(Request $request, string $id): AgentConversation
    {
        $conversation = Str::isUuid($id) ? AgentConversation::find($id) : null;
        abort_unless($conversation && $request->user()->can('manage', $conversation), 404);

        return $conversation;
    }
}

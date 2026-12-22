<?php

namespace App\Agent;

use App\Agent\Answer\AnswerPolicy;
use App\Agent\Answer\AnswerReviser;
use App\Agent\Answer\LanguageDetector;
use App\Agent\Guard\ScopeGate;
use App\Agent\Trace\SqlTrace;
use App\Agent\Llm\LlmClient;
use App\Agent\Llm\LlmRequest;
use App\Agent\Llm\LlmTurn;
use App\Agent\Memory\Recall;
use App\Agent\Prompt\PromptBuilder;
use App\Agent\Sql\Actor;
use App\Agent\Tools\PartnerConcentrationTool;
use App\Agent\Tools\ProposeOrderTool;
use App\Agent\Tools\ReportFindingsTool;
use App\Agent\Tools\RunSqlTool;
use App\Agent\Tools\ScanReviewsTool;
use App\Agent\Tools\SimulateFeesTool;
use App\Agent\Moderation\ReviewScanner;

/**
 * One answer of the agent (.claude/plans/PIANO_ASSISTENTE_AI.md, B): the model asks for statements, the executor runs them for the actor, the
 * results go back, until the model answers. Everything the model may do is bounded here: rounds, statements, time, bytes, consecutive errors.
 * It never writes anywhere; what it says reaches the caller only through $emit.
 */
final class AgentRunner
{
    /** statements that already succeeded in the current run, by normalised text: asking the same thing twice costs nothing and uses no statement. */
    private array $answered = [];

    /** statements that already FAILED in the current run (normalised text => the error): repeating them cannot work, so they are not sent to the database again */
    private array $failed = [];

    /** the question, its language (null = not sure), whether the answer must be a financial recommendation, and the model: what the quality check of the final answer needs */
    private string $question = '';

    private ?string $lang = null;

    private bool $strategic = false;

    private string $model = '';

    public function __construct(private LlmClient $llm, private ?RunSqlTool $sql = null, private ?PromptBuilder $prompt = null, private ?ProposeOrderTool $propose = null, private ?ReportFindingsTool $report = null, private ?ScopeGate $gate = null, private ?ScanReviewsTool $scan = null)
    {
        $this->scan ??= new ScanReviewsTool(new ReviewScanner($llm));
        $this->report ??= new ReportFindingsTool;
        $this->propose ??= new ProposeOrderTool;
        $this->sql ??= new RunSqlTool;
        $this->prompt ??= new PromptBuilder;
    }

    /**
     * @param  list<array{role: string, content: string}>  $history  earlier turns: only role and text are used, whatever else a client sends is dropped
     * @param  callable(array<string, mixed>): void  $emit  events: text, thinking, demote, tool, usage, error, done
     */
    public function run(Actor $actor, array $history, string $message, callable $emit, ?string $conversationId = null, string $locale = 'en', array $context = [], string $recall = ''): RunResult
    {
        // every SQL statement that really runs while the answer is written is recorded centrally (SqlTrace), not reported by the model
        SqlTrace::start();
        try {
            return $this->execute($actor, $history, $message, $emit, $conversationId, $locale, $context, $recall);
        } finally {
            SqlTrace::stop();
        }
    }

    private function execute(Actor $actor, array $history, string $message, callable $emit, ?string $conversationId, string $locale, array $context, string $recall): RunResult
    {
        $cfg = config('agent.llm');
        $level = $actor->level;
        $started = microtime(true);
        $messages = [...$this->cleanHistory($history, (int) $cfg['max_history_turns'], (int) $cfg['max_message_chars']), ['role' => 'user', 'content' => mb_substr($message, 0, (int) $cfg['max_message_chars'])]];
        $this->question = $message;
        $this->lang = LanguageDetector::detect($message);
        $this->strategic = false;
        $this->model = (string) $cfg['model'];
        $system = $this->prompt->system($actor, $locale, null, ['answer_language' => $this->lang] + $context, $recall);
        $tools = [RunSqlTool::definition(), ProposeOrderTool::definition(), ...($level === Actor::ADMIN ? [ScanReviewsTool::definition(), ReportFindingsTool::definition(), SimulateFeesTool::definition(), PartnerConcentrationTool::definition()] : [])];

        $result = new RunResult;
        // questions that are not about the app stop here, with a fixed answer: the agent (and its tools) never sees them
        if ($this->gate) {
            $previous = '';
            foreach (array_reverse($messages) as $m) {
                if ($m['role'] === 'assistant') {
                    $previous = (string) $m['content'];
                    break;
                }
            }
            $verdict = $this->gate->check($message, $previous);
            $result->addUsage($verdict['usage']);
            if ($verdict['out']) {
                $result->blocked = true;
                $result->text = __('site.assistant.offTopic', [], $this->lang ?? $locale);
                $emit(['type' => 'text', 'delta' => $result->text]);

                return $this->finish($result, $emit);
            }
        }
        $maxRounds = (int) ($cfg['max_rounds'][$level] ?? 7);
        $maxCalls = (int) config("agent.sql.max_calls.{$level}", 6);
        $maxSeconds = (int) ($level === Actor::ADMIN ? ($cfg['max_seconds_admin'] ?? $cfg['max_seconds']) : $cfg['max_seconds']);
        $errors = 0;
        $toolBytes = 0;
        $this->answered = [];
        $this->failed = [];

        for ($round = 1; $round <= $maxRounds; $round++) {
            if (microtime(true) - $started > $maxSeconds) {
                return $this->stop($result, $emit, 'too_slow');
            }
            $request = new LlmRequest((string) $cfg['model'], $system, $tools, $messages, (int) $cfg['max_tokens'], (string) ($cfg['effort'][$level] ?? 'low'));
            $thought = '';
            try {
                $turn = $this->llm->turn(
                    $request,
                    fn (string $delta) => $emit(['type' => 'text', 'delta' => $delta]),
                    function (string $delta) use (&$thought, $emit) {
                        $thought .= $delta;
                        $emit(['type' => 'thinking', 'delta' => $delta]);
                    },
                );
            } catch (\Throwable $e) {
                report($e);

                return $this->stop($result, $emit, 'model_unavailable');
            }
            $result->addUsage($turn->usage);
            // what the model says before it calls a tool is its reasoning, not the answer: it goes to the visible trace and the client moves it there
            $spoken = $turn->toolCalls ? trim($turn->text) : '';
            if ($spoken !== '') {
                $thought = trim($thought) === '' ? $spoken : trim($thought)."\n\n".$spoken;
                $emit(['type' => 'demote', 'text' => $turn->text]);
            }
            if (trim($thought) !== '') {
                $result->trace[] = ['type' => 'thought', 'text' => mb_substr(trim($thought), 0, 4000)];
            }
            $result->rounds = $round;
            if (! $turn->toolCalls) {
                $result->text .= $turn->text;
            }

            if ($turn->stopReason === 'refusal') {
                return $this->stop($result, $emit, 'refused');
            }
            if ($turn->stopReason === 'max_tokens') {
                $result->truncated = true;
            }
            if (! $turn->toolCalls) {
                return $this->finish($result, $emit);
            }

            $messages[] = ['role' => 'assistant', 'content' => $turn->raw];
            $results = [];
            foreach ($turn->toolCalls as $call) {
                SqlTrace::inTool($call['name']);
                try {
                    [$content, $isError] = $this->dispatch($call, $actor, $conversationId, $result, $maxCalls, $errors, $toolBytes, (int) $cfg['max_tool_bytes'], (int) $cfg['max_consecutive_errors']);
                } finally {
                    SqlTrace::inTool(null);
                }
                // every statement that ran for this call, in the order it ran (the model's own and the ones of the server-side tools)
                foreach (SqlTrace::drain() as $entry) {
                    $step = ['type' => 'query', 'sql' => mb_substr((string) $entry['sql'], 0, 3000)] + $entry;
                    $result->trace[] = $step;
                    $emit($step);
                }
                $step = $call['name'] === RunSqlTool::NAME ? $this->sql->last : null;
                $emit(['type' => 'tool', 'name' => $call['name'], 'ok' => ! $isError]);
                if ($call['name'] === RunSqlTool::NAME && $this->sql->lastData !== null && $step !== null) {
                    $result->recall[] = Recall::compact(mb_substr((string) $step['sql'], 0, 3000), $this->sql->lastData);
                    $result->recall = Recall::cap($result->recall);
                }
                if ($call['name'] === ProposeOrderTool::NAME && ! $isError && $result->proposal) {
                    $emit(['type' => 'proposal', 'proposal' => $result->proposal]);
                }
                if ($call['name'] === ReportFindingsTool::NAME && ! $isError && $result->findings) {
                    $emit(['type' => 'findings', 'findings' => $result->findings]);
                }
                $results[] = ['type' => 'tool_result', 'tool_use_id' => $call['id'], 'content' => $content, 'is_error' => $isError];
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        return $this->stop($result, $emit, 'too_many_rounds');
    }

    /** @return array{0: string, 1: bool} */
    private function dispatch(array $call, Actor $actor, ?string $conversationId, RunResult $result, int $maxCalls, int &$errors, int &$toolBytes, int $maxBytes, int $maxErrors): array
    {
        if ($call['name'] === ProposeOrderTool::NAME) {
            [$content, $isError, $proposal] = $this->propose->execute($call['input']);
            if ($proposal !== null) {
                $result->proposal = $proposal;
            }

            return [$content, $isError];
        }
        // the moderation report exists for administrators only: for anybody else the tool is as unknown as any other name
        if ($call['name'] === ReportFindingsTool::NAME && $actor->level === Actor::ADMIN) {
            [$content, $isError, $findings] = $this->report->execute($call['input']);
            if ($findings !== null) {
                $result->findings = $findings;
            }

            return [$content, $isError];
        }
        if ($call['name'] === ScanReviewsTool::NAME && $actor->level === Actor::ADMIN) {
            [$content, $isError] = $this->scan->execute($call['input'], $actor, $conversationId);
            $result->addUsage($this->scan->usage + ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0]);

            return [$content, $isError];
        }
        if ($call['name'] === SimulateFeesTool::NAME && $actor->level === Actor::ADMIN) {
            $out = (new SimulateFeesTool)->execute($call['input'], $actor);
            $out[1] ? $result->failedData++ : $result->gotData++;
            // a fee simulation with a recommendation behind it: the final answer must be ONE recommendation in the fixed structure
            if (! $out[1] && ! str_contains($out[0], '"recommendation":null')) {
                $this->strategic = true;
            }

            return $out;
        }
        if ($call['name'] === PartnerConcentrationTool::NAME && $actor->level === Actor::ADMIN) {
            $out = (new PartnerConcentrationTool)->execute($call['input'], $actor);
            $out[1] ? $result->failedData++ : $result->gotData++;

            return $out;
        }
        if ($call['name'] !== RunSqlTool::NAME) {
            return ['Unknown tool: '.mb_substr((string) $call['name'], 0, 40).'. Unknown tool.', true];
        }
        if ($result->sqlCalls >= $maxCalls) {
            return ['You reached the limit of statements for this answer. Answer now with what you have, and say what is missing.', true];
        }
        if ($errors >= $maxErrors) {
            return ['Too many failed statements. Stop and tell the user you could not get the data.', true];
        }
        if ($toolBytes >= $maxBytes) {
            return ['You already received the maximum amount of data for this answer. Answer now with what you have.', true];
        }
        // the same statement again (also after a failure): answer from this run, no statement used, no database call
        $key = is_string($call['input']['sql'] ?? null) ? strtolower(preg_replace('/\s+/', ' ', trim($call['input']['sql'], " \t\n\r;"))) : null;
        if ($key !== null && isset($this->answered[$key])) {
            $this->sql->last = null;
            $this->sql->lastData = null;

            return ['You already ran this exact statement in this answer; the result is above. Use it, or ask something new.', true];
        }
        if ($key !== null && isset($this->failed[$key])) {
            $this->sql->last = null;
            $this->sql->lastData = null;
            $errors++;

            return ['This exact statement already failed in this answer: '.$this->failed[$key].' Do not repeat it: change the views or columns as the error says, or tell the user the data could not be read.', true];
        }
        $result->sqlCalls++;
        [$content, $isError] = $this->sql->execute($call['input'], $actor, $conversationId);
        if ($key !== null) {
            $isError ? $this->failed[$key] = mb_substr($content, 0, 1500) : $this->answered[$key] = true;
        }
        $errors = $isError ? $errors + 1 : 0;
        $isError ? $result->failedData++ : $result->gotData++;
        $toolBytes += strlen($content);

        return [$content, $isError];
    }

    /** history from a client or a store: roles user/assistant with plain text only (never tool results, never proposals) */
    private function cleanHistory(array $history, int $turns, int $chars): array
    {
        $clean = [];
        foreach ($history as $m) {
            if (! is_array($m) || ! in_array($m['role'] ?? null, ['user', 'assistant'], true) || ! is_string($m['content'] ?? null) || trim($m['content']) === '') {
                continue;
            }
            $clean[] = ['role' => $m['role'], 'content' => mb_substr($m['content'], 0, $chars)];
        }
        $clean = array_slice($clean, -$turns);
        // the conversation must start with the user
        while ($clean && $clean[0]['role'] !== 'user') {
            array_shift($clean);
        }
        // and alternate: two messages in a row from the same side are merged
        $merged = [];
        foreach ($clean as $m) {
            if ($merged && end($merged)['role'] === $m['role']) {
                $merged[count($merged) - 1]['content'] .= "\n".$m['content'];
            } else {
                $merged[] = $m;
            }
        }
        if ($merged && end($merged)['role'] === 'user') {
            // the new user message follows: fold a dangling user turn into it by dropping it from the history
            array_pop($merged);
        }

        return $merged;
    }

    private function finish(RunResult $result, callable $emit): RunResult
    {
        // the final answer is checked: length (130 tokens), language of the question and, for a fee recommendation, the fixed structure
        if (! $result->blocked && ! $result->error && trim($result->text) !== '') {
            $this->polish($result, $emit);
        }
        // the data tools failed and none ever succeeded: whatever the model wrote, the reader must know that it rests on no data
        if ($result->failedData > 0 && $result->gotData === 0 && ! $result->blocked) {
            $note = "\n\n".__('site.assistant.noData', [], $this->lang ?? app()->getLocale());
            $result->text .= $note;
            $emit(['type' => 'text', 'delta' => $note]);
            $result->incomplete = true;
        } elseif ($result->failedData > 0) {
            $result->incomplete = true;
        }
        $emit(['type' => 'usage'] + $result->usage);
        $emit(['type' => 'done']);

        return $result;
    }

    /** at most two rewrites of an answer that breaks the policy; never a cut, and an answer that cannot be fixed is left as it is */
    private function polish(RunResult $result, callable $emit): void
    {
        $strategic = $this->strategic && $result->failedData === 0;
        $problems = AnswerPolicy::problems($result->text, $this->lang, $strategic);
        $reviser = new AnswerReviser($this->llm);
        for ($i = 0; $i < 2 && $problems !== []; $i++) {
            $revised = $reviser->revise($this->question, $result->text, $problems, $this->lang, $strategic, $this->model);
            $result->addUsage($revised['usage'] + ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0]);
            if ($revised['text'] === null) {
                return;
            }
            $result->text = $revised['text'];
            $result->revisions++;
            $emit(['type' => 'replace', 'text' => $result->text]);
            $problems = AnswerPolicy::problems($result->text, $this->lang, $strategic);
        }
        $result->answerProblems = $problems;
    }

    private function stop(RunResult $result, callable $emit, string $code): RunResult
    {
        $result->error = $code;
        $emit(['type' => 'error', 'code' => $code]);
        $emit(['type' => 'usage'] + $result->usage);
        $emit(['type' => 'done']);

        return $result;
    }
}

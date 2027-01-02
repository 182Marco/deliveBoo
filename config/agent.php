<?php

// The AI assistant (.claude/plans/PIANO_ASSISTENTE_AI.md). Phase 1 = the SQL access of the agent: roles, schema `agent`,
// signed context, executor. Everything else (model, quotas) is added by the later phases.
return [
    // switch of the whole feature: routes answer 404 and the site hides the button while it is off
    'enabled' => (bool) env('AGENT_ENABLED', false),

    // HMAC key that signs the identity handed to PostgreSQL (App\Agent\Sql\ContextSigner). At least 32 characters.
    // `php artisan foodsy:agent:install` copies it into public.agent_keys, the only place the database reads it from.
    'ctx_secret' => env('AGENT_CTX_SECRET'),

    // the PostgreSQL role the agent connects as (connection `pgsql_agent`, config/database.php) and the roles that own the views
    'roles' => [
        'login' => env('DB_AGENT_USERNAME', 'foodsy_agent'),
        'public' => 'agent_pub',
        'own' => 'agent_own',
        'business' => 'agent_biz',
        'ctx' => 'agent_ctx',
    ],

    'sql' => [
        // a signed identity is valid for this long: enough for one statement, useless if it ever leaked
        'ctx_ttl_seconds' => 30,
        'max_length' => 6000,
        // rows returned to the model per statement, by level of the actor
        'max_rows' => ['guest' => 200, 'customer' => 200, 'partner' => 500, 'admin' => 500],
        // statement_timeout in milliseconds
        'timeout_ms' => ['guest' => 4000, 'customer' => 5000, 'partner' => 6000, 'admin' => 8000],
        // checks on the plan of a restaurateur's statement (App\Agent\Sql\PlanGuard): rows that may reach the per-row
        // customer_ref (~26 µs each), and orders above which a correlated subquery is refused
        'partner_guard' => ['max_customer_ref_rows' => 80000, 'max_correlated_orders' => 5000],
        // planner cost above which a statement is refused before it runs (EXPLAIN, no execution)
        'max_plan_cost' => (float) env('AGENT_MAX_PLAN_COST', 2000000),
        // seconds a result of run_sql may be reused for the same account and statement (App\Agent\Sql\ResultCache); 0 = always live
        'cache_seconds' => (int) env('AGENT_SQL_CACHE_SECONDS', 60),
        // bytes of one result handed back to the model
        'max_result_bytes' => 24000,
        // statements per turn of the conversation, by level
        'max_calls' => ['guest' => 8, 'customer' => 9, 'partner' => 12, 'admin' => 12],
    ],

    // moderation scan (App\Agent\Moderation\ReviewScanner): the SERVER reads the reviews in batches and the cheap model (bulk_model) classifies them,
    // so the agent never pages through them itself. One call of the tool stops at max_reviews or `seconds` and returns a cursor to continue.
    'moderation' => ['window_days' => 30, 'batch' => 100, 'chars' => 600, 'max_reviews' => 3000, 'seconds' => 35, 'max_tokens' => 3000],

    // question filter before the agent (App\Agent\Guard\ScopeGate): a short call to bulk_model that answers IN or OUT; OUT gets a fixed refusal
    'scope_gate' => ['enabled' => (bool) env('AGENT_SCOPE_GATE', true), 'max_tokens' => 300],

    // the model behind the agent (App\Agent\Llm). Ids are configuration, never written in the code.
    'llm' => [
        'driver' => env('AGENT_LLM_DRIVER', 'openai'),
        'api_key' => env('ANTHROPIC_API_KEY'),
        // OpenAI (AGENT_LLM_DRIVER=openai): chat completions over HTTP. openai_reasoning_effort: auto = the level's effort (low/medium), or a fixed value
        'openai_key' => env('OPENAI_API_KEY'),
        'openai_base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'openai_reasoning_effort' => env('AGENT_OPENAI_REASONING_EFFORT', 'auto'),
        'model' => env('AGENT_MODEL', 'gpt-6-luna'),
        // cheap, structured classification of big batches (the admin moderation scan)
        'bulk_model' => env('AGENT_BULK_MODEL', 'gpt-6-luna'),
        'effort' => ['guest' => 'low', 'customer' => 'low', 'partner' => 'medium', 'admin' => 'medium'],
        'max_tokens' => 4096,
        'timeout_seconds' => 60,
        // model calls (one per round of tool use) in one answer, by level, and wall-clock seconds of the whole answer
        'max_rounds' => ['guest' => 11, 'customer' => 11, 'partner' => 13, 'admin' => 13],
        'max_seconds' => 50,
        // the administrator's moderation scan reads thousands of reviews through the tool scan_reviews: it may take longer
        'max_seconds_admin' => 120,
        // consecutive failed statements after which the model is told to give up
        'max_consecutive_errors' => 3,
        // bytes of tool results handed to the model in one answer
        'max_tool_bytes' => 80000,
        // characters of one user message and turns of history accepted
        'max_message_chars' => 2000,
        'max_history_turns' => 20,
    ],

    // dollars per million tokens by model id (for the daily budget and the cost counters; an unknown model uses the dearest row so spend is never hidden)
    'pricing' => [
        'claude-sonnet-5-5' => ['input' => 2.0, 'output' => 10.0, 'cache_read' => 0.10, 'cache_write' => 2.5],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125],
        'claude-opus-5-5' => ['input' => 4.0, 'output' => 20.0, 'cache_read' => 0.20, 'cache_write' => 5.0],
        'default' => ['input' => 4.0, 'output' => 20.0, 'cache_read' => 0.20, 'cache_write' => 5.0],
    ],

    // quotas: answers per hour (rate limiter, per account or per IP) and per day (table agent_usage), by level; guests count per IP.
    // Demo accounts have public credentials: they count per IP like guests. daily_budget_usd = kill switch for the whole site (0 = no cap).
    'quota' => [
        'per_hour' => ['guest' => 10, 'customer' => 30, 'partner' => 60, 'admin' => 60],
        'per_day' => ['guest' => 30, 'customer' => 40, 'partner' => 80, 'admin' => 100],
        'daily_budget_usd' => (float) env('AGENT_DAILY_BUDGET_USD', 3),
        // answers streamed at the same time (Apache prefork: each one holds a worker for its whole length)
        'max_streams' => 6,
    ],

    // retention of what the agent writes (days); pruned by foodsy:agent:prune
    'retention' => [
        'messages' => 90,
        'query_logs' => 30,
        'query_logs_rejected' => 180,
        'usage' => 90,
    ],
];

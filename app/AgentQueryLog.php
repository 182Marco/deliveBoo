<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

// one statement of the AI agent (App\Agent\Sql\SqlExecutor): what it asked, for whom, and what came of it
#[Fillable(['request_id', 'user_id', 'level', 'conversation_id', 'sql', 'ast_hash', 'outcome', 'reject_reason', 'rows', 'ms', 'plan_cost'])]
class AgentQueryLog extends Model
{
    public $timestamps = false;
}

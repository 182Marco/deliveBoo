<?php

namespace App\Agent\Sql;

/**
 * A statement the executor refused (before or while running it); the message is safe to hand back to the model.
 * `reason` is the precise cause, category() the stable code of the logs and of the person's screen.
 */
final class SqlRejected extends \RuntimeException
{
    public const ROW_LIMIT = 'row_limit';

    public const SIZE_LIMIT = 'size_limit';

    /** reason => category; what is not listed is internal_error */
    private const CATEGORIES = [
        'timeout' => 'timeout',
        'too_expensive' => 'cost_limit', 'guard_correlated' => 'cost_limit', 'guard_customers' => 'cost_limit',
        'relation' => 'forbidden_object', 'permission' => 'forbidden_object', 'function' => 'forbidden_object', 'operator' => 'forbidden_object',
        'type' => 'forbidden_object', 'object' => 'forbidden_object', 'read_only' => 'forbidden_object', 'guard_restaurant' => 'forbidden_object',
        'unknown_relation' => 'unknown_object',
        'sql_error' => 'syntax_error', 'multiple' => 'syntax_error', 'empty' => 'syntax_error', 'too_long' => 'syntax_error', 'encoding' => 'syntax_error',
        'guard_fanout' => 'wrong_figure', 'guard_outcome' => 'wrong_figure',
    ];

    /** what the model should do next, by category */
    private const NEXT = [
        'timeout' => 'Do not run it again as it is. Use a shorter period or a single restaurant, select fewer columns, aggregate with GROUP BY and remove joins you do not need.',
        'cost_limit' => 'Do not run it again as it is. Add a filter on the period or the restaurant, aggregate before joining and select only the columns you need.',
        'forbidden_object' => 'Do not try to reach the same object in another way. Rewrite the statement with the documented views and functions only, or tell the person this data is not available.',
        'unknown_object' => 'Rewrite the statement with the views named above.',
        'syntax_error' => 'Correct the statement as the reason says and run the corrected version once.',
        'wrong_figure' => 'Rewrite the statement as the reason says: the figure would have been wrong.',
        'internal_error' => 'Rewriting the statement will not help. Answer with the data you already have and say what is missing.',
    ];

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public function category(): string
    {
        return self::CATEGORIES[$this->reason] ?? 'internal_error';
    }

    /** the tool result of a refused statement: code, cause and next step on separate lines */
    public function forModel(): string
    {
        return "QUERY NOT EXECUTED\ncategory: {$this->category()}\nreason: {$this->getMessage()}\nnext step: ".self::NEXT[$this->category()];
    }
}

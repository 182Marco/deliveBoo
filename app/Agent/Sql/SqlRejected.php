<?php

namespace App\Agent\Sql;

/** a statement the executor refused (before or while running it); the message is safe to hand back to the model */
final class SqlRejected extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}

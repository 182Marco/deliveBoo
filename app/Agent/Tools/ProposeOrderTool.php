<?php

namespace App\Agent\Tools;

use App\Agent\Proposal\ProposalResolver;

/** Structured output of the assistant: an order proposal (ids and quantities only). The server rebuilds names, prices and warnings. */
final class ProposeOrderTool
{
    public const NAME = 'propose_order';

    /** @return array{name: string, description: string, schema: array<string, mixed>} */
    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Show the person an order proposal card with the buttons "Go to the bag" and "View restaurant". Call it ONCE, at the end, only when you have verified '
                .'with run_sql that every dish is orderable and fits the allergens and diets asked. ONE restaurant per order. Use ids returned by run_sql; never invent ids. '
                .'After the call, write a short answer that summarises the choice (the card already shows names and prices).',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'restaurant_id' => ['type' => 'integer'],
                    'lines' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['plate_id' => ['type' => 'integer'], 'quantity' => ['type' => 'integer']],
                            'required' => ['plate_id', 'quantity'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'budget_eur' => ['type' => ['number', 'null']],
                    'rationale' => ['type' => 'string', 'description' => 'Why this choice, 400 characters at most.'],
                ],
                'required' => ['restaurant_id', 'lines', 'rationale'],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array{0: string, 1: bool, 2: array<string, mixed>|null} content for the model, is_error, the proposal */
    public function execute(array $input): array
    {
        ['proposal' => $proposal, 'error' => $error] = (new ProposalResolver)->resolve($input);
        if ($proposal === null) {
            return [$error ?? 'Invalid proposal.', true, null];
        }
        $note = $proposal['within_budget'] === false ? ' WARNING: the subtotal is above the budget; the person sees it.' : '';

        return ["The card was shown to the person (restaurant {$proposal['restaurant']['name']}, subtotal EUR {$proposal['subtotal']}). Now write a short answer.{$note}", false, $proposal];
    }
}

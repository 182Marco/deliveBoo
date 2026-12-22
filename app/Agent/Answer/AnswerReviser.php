<?php

namespace App\Agent\Answer;

use App\Agent\Llm\LlmClient;
use App\Agent\Llm\LlmRequest;

/**
 * Rewrites a final answer that breaks AnswerPolicy: one call without tools, from the draft only (it adds no fact and has no data access), at most two
 * attempts. The aim is a shorter, correctly structured and correctly worded version that keeps every qualification, never a truncation.
 */
final class AnswerReviser
{
    public function __construct(private LlmClient $llm) {}

    /**
     * @param  list<string>  $problems
     * @return array{text: ?string, usage: array<string, int>}
     */
    public function revise(string $question, string $draft, array $problems, ?string $questionLang, bool $strategic, string $model): array
    {
        $lang = $questionLang ?? LanguageDetector::detect($draft) ?? 'en';
        $name = LanguageDetector::NAMES[$lang] ?? 'the language of the question';
        $rules = ['You rewrite the draft answer of a business assistant. Use ONLY the facts, figures and qualifications that are in the draft: add nothing, invent nothing, call no tool.'];
        $rules[] = 'Write the whole answer in '.($questionLang ? $name : 'the same language as the question').' (database identifiers stay as they are).';
        if (in_array('too_long', $problems, true)) {
            $rules[] = 'It must be at most '.(AnswerPolicy::MAX_TOKENS - 15).' tokens (about '.(int) ((AnswerPolicy::MAX_TOKENS - 15) * 0.7).' words): keep the conclusion, the key figures and every qualification about missing data or assumptions; drop the rest. Never cut a sentence in the middle.';
        }
        if ($strategic) {
            $p = AnswerPolicy::phrases($lang);
            $rules[] = "Exact structure, three paragraphs, ONE preferred strategy and no alternatives: (1) start with \"{$p['recommend']} \" followed by the single, specific, actionable strategy; (2) the line \"{$p['why']}\" and two or three short bullets; (3) the line \"{$p['evidence']}\" and short bullets with the actual figures, saying which are recorded data, which are simulations (never call a simulated fee collected revenue) and which are assumptions or missing data. If a key piece of data is missing, say in one bullet which assumption limits the recommendation.";
        }
        $system = [['type' => 'text', 'text' => implode("\n", $rules)]];
        $messages = [['role' => 'user', 'content' => "QUESTION:\n".mb_substr($question, 0, 1500)."\n\nDRAFT ANSWER:\n".mb_substr($draft, 0, 6000)."\n\nProblems to fix: ".implode(', ', $problems).".\nReturn only the rewritten answer."]];
        try {
            $turn = $this->llm->turn(new LlmRequest($model, $system, [], $messages, 500, 'low'), fn () => null);
        } catch (\Throwable $e) {
            report($e);

            return ['text' => null, 'usage' => []];
        }
        $text = trim($turn->text);

        return ['text' => $text !== '' ? $text : null, 'usage' => $turn->usage];
    }
}

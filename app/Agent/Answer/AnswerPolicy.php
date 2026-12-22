<?php

namespace App\Agent\Answer;

/**
 * What a FINAL answer must look like (.claude/plans/PIANO_ASSISTENTE_AI.md, «Qualità della risposta»):
 *  - length: a target of 130 tokens for the text the person reads (analysis, tools, SQL and reasoning are not counted);
 *  - language: the language of the latest question;
 *  - financial recommendation: three parts, ONE strategy: «I recommend …» / «Why this best balances the competing needs:» (bullets) /
 *    «Evidence from the data:» (bullets with the figures), in the language of the question.
 * It only judges; AnswerReviser rewrites. A blind cut is never used because it could remove a qualification.
 */
final class AnswerPolicy
{
    public const MAX_TOKENS = 130;

    /** the model-free estimate: about 3.6 characters per token across the five languages (a bit pessimistic for English) */
    public static function tokens(string $text): int
    {
        $text = trim($text);

        return $text === '' ? 0 : (int) ceil(mb_strlen($text) / 3.6);
    }

    /** @return array{recommend: string, why: string, evidence: string} the three fixed phrases in a language */
    public static function phrases(string $lang): array
    {
        return [
            'recommend' => (string) __('site.assistant.finance.recommend', [], $lang),
            'why' => (string) __('site.assistant.finance.why', [], $lang),
            'evidence' => (string) __('site.assistant.finance.evidence', [], $lang),
        ];
    }

    /**
     * @return list<string> the problems of the answer (empty = it conforms): too_long, wrong_language, structure
     */
    public static function problems(string $answer, ?string $questionLang, bool $strategic): array
    {
        $problems = [];
        if (self::tokens($answer) > self::MAX_TOKENS) {
            $problems[] = 'too_long';
        }
        if ($questionLang !== null) {
            $got = LanguageDetector::detect($answer);
            if ($got !== null && $got !== $questionLang) {
                $problems[] = 'wrong_language';
            }
        }
        if ($strategic && ! self::structured($answer, $questionLang ?? LanguageDetector::detect($answer) ?? 'en')) {
            $problems[] = 'structure';
        }

        return $problems;
    }

    /** starts with the recommendation (once), then the two headings in order, and the evidence part has figures */
    public static function structured(string $answer, string $lang): bool
    {
        $p = self::phrases($lang);
        $text = trim(preg_replace('/^[\s*_#>-]+/u', '', trim($answer)) ?? '');
        $plain = str_replace(['**', '__'], '', $text);
        if (! str_starts_with(mb_strtolower($plain), mb_strtolower($p['recommend']))) {
            return false;
        }
        if (mb_substr_count(mb_strtolower($plain), mb_strtolower($p['recommend'])) !== 1) {
            return false;
        }
        $why = mb_stripos($plain, $p['why']);
        $evidence = mb_stripos($plain, $p['evidence']);
        if ($why === false || $evidence === false || $why >= $evidence) {
            return false;
        }

        return (bool) preg_match('/\d/u', mb_substr($plain, $evidence));
    }
}

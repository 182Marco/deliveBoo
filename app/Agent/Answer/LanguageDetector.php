<?php

namespace App\Agent\Answer;

/**
 * The language of a piece of text among the five of the site, from frequent function words: deterministic, no model, no network.
 * It answers only when it is sure (enough words and a clear winner); a short or ambiguous text gives null and the model is simply told
 * to answer in the language of the message. Used on each new question (never on the history) and to check the answer.
 */
final class LanguageDetector
{
    private const WORDS = [
        'en' => 'the and is are what which how of to in for with do does should we our my you i can it that this from on be have about show me most best who why when where there their your has was will would could than then not or if as at by an',
        'it' => 'il lo la le gli che di e è un una per con come quanto quali quale sono siamo nel nella della delle dei del fai fare mi ho più anche ma non se conviene considera ristoranti piccoli grandi dei degli al alla ai nei miei mie tuo tua questo questa perché dove quando chi cosa ci si ha hanno essere sulla sul tra fra',
        'de' => 'der die das und ist sind was welche wie von zu mit für ein eine nicht ich wir meine auf den dem des im bei wo kann mein zeig mir oder wenn auch nur noch aus nach über unsere unser wer wann warum wird werden haben hat sich als es zum zur',
        'fr' => 'le la les des du de et est sont quel quels quelle quelles comment pour avec une un je nous mon ma mes dans sur que qui pas plus vous combien ai au aux ce cette ces où quand pourquoi nos notre être avoir par ou mais si',
        'es' => 'el la los las de del y es son qué cuál cuáles cómo para con una un yo nosotros mi mis en por que no más muestra cuánto tengo tienen al se lo su sus dónde cuándo quién por qué esto esta estos pero o si hay ser',
    ];

    /** @var array<string, array<string, true>>|null */
    private static ?array $sets = null;

    public const NAMES = ['en' => 'English', 'it' => 'Italian', 'de' => 'German', 'fr' => 'French', 'es' => 'Spanish'];

    public static function detect(string $text): ?string
    {
        self::$sets ??= array_map(fn (string $w) => array_fill_keys(explode(' ', $w), true), self::WORDS);
        preg_match_all('/\p{L}+/u', mb_strtolower($text), $m);
        $words = $m[0];
        if (count($words) < 2) {
            return null;
        }
        $score = array_fill_keys(array_keys(self::$sets), 0);
        foreach ($words as $w) {
            foreach (self::$sets as $lang => $set) {
                if (isset($set[$w])) {
                    $score[$lang]++;
                }
            }
        }
        arsort($score);
        $best = array_key_first($score);
        $first = $score[$best];
        $second = array_values($score)[1] ?? 0;

        return $first >= 2 && $first >= $second + 2 ? $best : null;
    }
}

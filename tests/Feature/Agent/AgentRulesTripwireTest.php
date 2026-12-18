<?php

namespace Tests\Feature\Agent;

use App\Analytics\OrderMetrics;
use App\Plate;
use App\Promotion;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use PHPUnit\Framework\TestCase;

/**
 * Verification 3 (M.3), the part that keeps the parity alive: the Laravel sources of the rules that are repeated in SQL are fingerprinted.
 * When one of them changes this test fails and says which SQL twin to look at. It does not need PostgreSQL.
 *
 * What to do when it fails: (1) read the new Laravel rule, (2) change the SQL twin in App\Agent\Schema\Manifest / SchemaBuilder to match,
 * (3) run `php artisan foodsy:agent:install --skip-roles` and tests/Feature/Agent/AgentParityTest (it compares both on real data), (4) only then refresh the
 * fingerprint: `AGENT_UPDATE_FIXTURES=1 vendor/bin/phpunit --filter AgentRulesTripwireTest`.
 *
 * @group agent
 */
class AgentRulesTripwireTest extends TestCase
{
    /** rule => [source, SQL twin] */
    private static function rules(): array
    {
        return [
            'Plate::isOrderable' => [[Plate::class, 'isOrderable'], 'agent.season_ok + plates.orderable'],
            'Plate::scopeOrderable' => [[Plate::class, 'scopeOrderable'], 'agent.season_ok + plates.orderable'],
            'Plate::scopeFreeFrom' => [[Plate::class, 'scopeFreeFrom'], 'view plate_allergen_safety (free_declared)'],
            'Plate::scopeWithDiet' => [[Plate::class, 'scopeWithDiet'], 'view plate_dietary_tags (status = yes)'],
            'OpeningSchedule::isOpenAt' => [[OpeningSchedule::class, 'isOpenAt'], 'agent.open_at'],
            'OpeningSchedule::intervals' => [[OpeningSchedule::class, 'intervals'], 'agent.open_at'],
            'Promotion::scopeLiveAt' => [[Promotion::class, 'scopeLiveAt'], 'policy agent_pub on promotions'],
            'Promotion::state' => [[Promotion::class, 'state'], 'agent.promotion_state'],
        ];
    }

    private static function fingerprint(array $callable): string
    {
        $m = new \ReflectionMethod($callable[0], $callable[1]);
        $lines = array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1);
        // whitespace and comments do not change a rule
        $code = preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s', '/\s+/'], ['', '', ' '], implode('', $lines));

        return substr(hash('sha256', (string) $code), 0, 16);
    }

    private static function current(): array
    {
        $now = [];
        foreach (self::rules() as $name => [$callable]) {
            $now[$name] = self::fingerprint($callable);
        }
        $constants = (new \ReflectionClass(OrderMetrics::class))->getConstants();
        foreach (['COMPLETED', 'IN_PROGRESS', 'CANCELLED', 'FAILED', 'GROSS'] as $c) {
            $now["OrderMetrics::{$c}"] = substr(hash('sha256', (string) $constants[$c]), 0, 16);
        }
        $now['Restaurant::TIMEZONE'] = substr(hash('sha256', Restaurant::TIMEZONE), 0, 16);

        return $now;
    }

    public function test_the_rules_repeated_in_sql_have_not_changed(): void
    {
        $path = dirname(__DIR__, 2).'/fixtures/agent-rules.json';
        $now = self::current();
        if (! is_file($path) || getenv('AGENT_UPDATE_FIXTURES')) {
            file_put_contents($path, json_encode($now, JSON_PRETTY_PRINT)."\n");
        }
        $saved = json_decode((string) file_get_contents($path), true);
        $changed = array_keys(array_diff_assoc($now, $saved)) + array_keys(array_diff_assoc($saved, $now));
        $twins = array_map(fn ($name) => $name.' -> '.(self::rules()[$name][1] ?? 'OrderMetrics.* -> view biz_orders.outcome / Restaurant::TIMEZONE -> local_* columns'), array_unique($changed));
        $this->assertSame([], array_values($twins), "A Laravel rule that the AI agent repeats in SQL changed. Review its SQL twin (see this test's comment), then refresh the fingerprint.");
    }

    public function test_every_fingerprinted_rule_exists_and_has_a_twin(): void
    {
        foreach (self::rules() as $name => [$callable, $twin]) {
            $this->assertTrue(method_exists($callable[0], $callable[1]), $name);
            $this->assertNotSame('', $twin);
        }
    }
}

<?php

namespace Tests\Feature;

use App\Agent\Llm\LlmClient;
use App\Agent\Llm\LlmRequest;
use App\Agent\Llm\LlmTurn;
use Tests\TestCase;

// The paid evaluation (foodsy:agent:eval-moderation) must never reach a model from the ordinary test suite or from the wrong database.
class ModerationEvalCommandTest extends TestCase
{
    private function forbidModel(): void
    {
        $this->app->bind(LlmClient::class, fn () => new class implements LlmClient
        {
            public function turn(LlmRequest $request, callable $onText, ?callable $onThinking = null): LlmTurn
            {
                throw new \LogicException('the evaluation called the model');
            }
        });
    }

    public function testWithoutExecuteItOnlyValidatesAndNeverCallsTheModel()
    {
        $this->forbidModel();
        $this->artisan('foodsy:agent:eval-moderation')
            ->expectsOutputToContain('Dataset valid')
            ->expectsOutputToContain('Dry run: the model was not called')
            ->assertSuccessful();
    }

    public function testExecuteIsRefusedOutsideAnEvaluationDatabase()
    {
        $this->forbidModel();
        // the suite runs on in-memory SQLite or on a database that is not foodsy_eval*: it must refuse before it writes or calls anything
        $code = \Illuminate\Support\Facades\Artisan::call('foodsy:agent:eval-moderation', ['--execute' => true]);
        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/needs PostgreSQL|named foodsy_eval/', \Illuminate\Support\Facades\Artisan::output());
    }

    public function testAnUntrustworthyDatasetStopsTheRun()
    {
        $this->forbidModel();
        $path = sys_get_temp_dir().'/eval-empty-'.uniqid().'.json';
        file_put_contents($path, json_encode(['policy' => '', 'items' => []]));
        try {
            $this->artisan('foodsy:agent:eval-moderation', ['--dataset' => $path, '--execute' => true])
                ->expectsOutputToContain('The labels cannot be trusted')
                ->assertFailed();
        } finally {
            @unlink($path);
        }
    }
}

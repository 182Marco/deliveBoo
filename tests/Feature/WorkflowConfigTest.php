<?php

namespace Tests\Feature;

use Tests\TestCase;

// the GitHub workflows of the public demo (§9.8, §9.15): read as text (no YAML parser in the project).
// What matters for safety: when they run, one at a time, which environment, never a build in the cron, never a
// database dump, the lock always released by the deploy, the install only with the typed confirmation.
class WorkflowConfigTest extends TestCase
{
    private function workflow(string $name): string
    {
        $path = base_path(".github/workflows/{$name}");
        $this->assertFileExists($path);

        return file_get_contents($path);
    }

    public function testDailyCron()
    {
        $yml = $this->workflow('demo-cron.yml');
        $this->assertStringNotContainsString('schedule:', $yml, 'obsolete on Hetzner: the daily job is deploy/host/foodsy-cron.timer');
        $this->assertStringContainsString('workflow_dispatch:', $yml);
        $this->assertStringContainsString("group: foodsy-demo-cron\n  cancel-in-progress: false", $yml);
        $this->assertStringContainsString('timeout-minutes: 20', $yml);
        $this->assertStringContainsString('environment: demo-cron', $yml, 'not production: its approval would hold every daily run');
        $this->assertStringContainsString('nf-artisan.sh foodsy:cron', $yml);
        foreach (['npm run build', 'npm ci', 'docker build', 'migrate', 'demo:install'] as $never) {
            $this->assertStringNotContainsString($never, $yml, $never);
        }
    }

    public function testInstallNeedsTheTypedConfirmation()
    {
        $yml = $this->workflow('demo-install.yml');
        $this->assertStringNotContainsString('schedule:', $yml);
        $this->assertStringContainsString("if: \${{ inputs.confirm == 'install foodsy demo' }}", $yml);
        $this->assertStringContainsString('environment: production', $yml);
        $this->assertStringContainsString('group: foodsy-demo-cron', $yml, 'never together with the cron');
        $this->assertStringNotContainsString('- full', $yml, 'never the full profile on Northflank');
    }

    public function testDeployMigratesOnceUnderTheLock()
    {
        $yml = $this->workflow('deploy.yml');
        $this->assertStringNotContainsString('schedule:', $yml);
        $this->assertSame(1, preg_match_all('/run: .*\bmigrate --force/', $yml), 'migrations run exactly once');
        $acquire = strpos($yml, 'foodsy:demo:lock acquire');
        $backup = strpos($yml, 'northflank backup addon');
        $migrate = strpos($yml, 'nf-artisan.sh migrate --force');
        $release = strpos($yml, 'foodsy:demo:lock release');
        $this->assertTrue($acquire < $backup && $backup < $migrate && $migrate < $release);
        $this->assertMatchesRegularExpression('/if: always\(\)\s+run: \.github\/scripts\/nf-artisan\.sh foodsy:demo:lock release/', $yml);
    }

    public function testNoSecretsOrDataInTheWorkflows()
    {
        foreach (glob(base_path('.github/workflows/*.yml')) as $file) {
            $yml = file_get_contents($file);
            foreach (['mysqldump', 'upload-artifact', 'set -x', 'APP_DEBUG: true'] as $never) {
                $this->assertStringNotContainsString($never, $yml, basename($file).": {$never}");
            }
            // secrets only from the GitHub environment, passed through env, never inline
            $this->assertDoesNotMatchRegularExpression('/run:.*\$\{\{\s*secrets\./', $yml, basename($file));
        }
        $this->assertFileDoesNotExist(base_path('render.yaml'));
    }

    // CLI 0.16.0 exits 0 when the login fails: every workflow logs in through the script that checks the result
    public function testEveryWorkflowLogsInThroughTheCheckedScript()
    {
        foreach (['demo-cron.yml' => 'demo-cron', 'deploy.yml' => 'production', 'demo-install.yml' => 'production'] as $file => $env) {
            $yml = $this->workflow($file);
            $this->assertStringContainsString("environment: {$env}", $yml, $file);
            $this->assertMatchesRegularExpression('/run: \.github\/scripts\/nf-login\.sh\s+env:\s+NF_TOKEN: \$\{\{ secrets\.NORTHFLANK_TOKEN \}\}\s+NF_ENVIRONMENT: '.$env.'\n/', $yml, $file);
            $this->assertDoesNotMatchRegularExpression('/run: northflank login/', $yml, $file);
            // the token reaches only the login step
            $this->assertSame(1, substr_count($yml, 'secrets.NORTHFLANK_TOKEN'), $file);
        }

        $script = file_get_contents(base_path('.github/scripts/nf-login.sh'));
        $this->assertStringContainsString('set -euo pipefail', $script);
        $this->assertStringContainsString('for name in NF_TOKEN NF_PROJECT NF_SERVICE', $script);
        $this->assertStringContainsString(".current == \"foodsy\"", $script, 'checks the saved context');
        $this->assertStringNotContainsString('set -x', $script);
        $this->assertDoesNotMatchRegularExpression('/echo[^\n]*\$NF_TOKEN|echo[^\n]*\$\{NF_TOKEN/', $script, 'never prints the token');
        $this->assertTrue(is_executable(base_path('.github/scripts/nf-login.sh')));
    }

    // an empty project or service opens a prompt of the CLI (run 47115230878): the exec script stops before and never waits
    public function testTheExecScriptIsNeverInteractive()
    {
        $script = file_get_contents(base_path('.github/scripts/nf-artisan.sh'));
        $this->assertStringContainsString(': "${NF_PROJECT:?NF_PROJECT is empty}" "${NF_SERVICE:?NF_SERVICE is empty}"', $script);
        $this->assertMatchesRegularExpression('/^\s+--shell-cmd .*< \/dev\/null 2>&1\)"$/m', $script, 'stdin closed on the exec');
        $this->assertLessThan(strpos($script, 'northflank exec'), strpos($script, '${NF_PROJECT:?'), 'checked before the exec');
        $this->assertStringNotContainsString('set -x', $script);
        $this->assertStringNotContainsString('NF_TOKEN', $script, 'the exec script never sees the token');
    }
}

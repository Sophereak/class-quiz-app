<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class PrePushCheck extends Command
{
    protected $signature = 'prepush
        {--fix      : Auto-fix all fixable issues}
        {--skip-ai  : Skip AI explanations (faster, works offline)}
        {--force    : Bypass all checks and allow push}';

    protected $description = 'Run pre-push checks before pushing to Git';

    private array $issues   = [];
    private array $fixed    = [];
    private array $warnings = [];

    // ── Coloured output helpers ──────────────────────────────────────────────
    private function ok(string $msg): void   { $this->line("  <fg=green>✔</> {$msg}"); }
    private function fail(string $msg): void { $this->line("  <fg=red>✘</> {$msg}"); }
    private function warningMsg(string $msg): void { $this->line("  <fg=yellow>⚠</> {$msg}"); } // Fixed: renamed from warn to avoid conflict
    private function fixMsg(string $msg): void  { $this->line("  <fg=cyan>→</> {$msg}"); }

    // ── Entry point ──────────────────────────────────────────────────────────
    public function handle(): int
    {
        if ($this->option('force')) {
            $this->warn('--force passed. Skipping all checks.');
            return 0;
        }

        $this->newLine();
        $this->line('<fg=cyan;options=bold>┌──────────────────────────────────────┐</>');
        $this->line('<fg=cyan;options=bold>│      Laravel Pre-Push Checker  🚀    │</>');
        $this->line('<fg=cyan;options=bold>└──────────────────────────────────────┘</>');
        $this->newLine();

        $autoFix = $this->option('fix');

        $this->checkEnv($autoFix);
        $this->checkMigrations($autoFix);
        $this->checkNpm($autoFix);
        $this->checkStorage($autoFix);
        $this->checkComposer($autoFix);
        $this->checkAppConfig();
        $this->checkGitStatus();

        $this->newLine();
        $this->printSummary();

        // Nothing broken — let push through
        if (empty($this->issues)) {
            return 0;
        }

        // Offer AI diagnosis for remaining issues
        if (! $this->option('skip-ai') && $this->confirm('  Want the AI to explain these issues?', true)) {
            $this->runAiDiagnosis();
        }

        // Let the teammate decide: block or push anyway
        if ($this->confirm('  Block this push until issues are fixed?', true)) {
            $this->newLine();
            $this->line('<fg=red;options=bold>  Push blocked. Fix the issues above, then push again.</>');
            $this->line('<fg=yellow>  Need to push anyway? Use: git push --no-verify</>');
            $this->newLine();
            return 1;
        }

        $this->newLine();
        $this->warn('Pushing with unresolved issues. Proceed carefully!');
        return 0;
    }

    // ── Check: .env ──────────────────────────────────────────────────────────
    private function checkEnv(bool $autoFix): void
    {
        $this->line('<options=bold>.env configuration</>');

        $envPath     = base_path('.env');
        $examplePath = base_path('.env.example');

        if (! file_exists($envPath)) {
            $this->fail('.env file is missing');
            if ($autoFix && file_exists($examplePath)) {
                copy($examplePath, $envPath);
                $this->fixMsg('Copied .env.example → .env (fill in your secrets!)');
                $this->fixed[]  = '.env created from .env.example';
                $this->warnings[] = '.env was just created — make sure DB_PASSWORD and other secrets are filled in.';
            } else {
                $this->issues[] = '.env is missing. Run: cp .env.example .env';
            }
            $this->newLine();
            return;
        }

        $this->ok('.env exists');

        // APP_KEY
        if (empty(env('APP_KEY'))) {
            $this->fail('APP_KEY is not set');
            if ($autoFix) {
                $this->callSilent('key:generate');
                $this->fixMsg('APP_KEY generated automatically');
                $this->fixed[] = 'APP_KEY generated';
            } else {
                $this->issues[] = 'APP_KEY is empty. Run: php artisan key:generate';
            }
        } else {
            $this->ok('APP_KEY is set');
        }

        // Missing keys vs .env.example
        if (file_exists($examplePath)) {
            $missing = array_diff($this->parseEnvKeys($examplePath), $this->parseEnvKeys($envPath));
            if (! empty($missing)) {
                $this->fail('Missing keys from .env.example: ' . implode(', ', $missing));
                $this->issues[] = 'Your .env is missing these keys: ' . implode(', ', $missing)
                    . '. Copy them from .env.example and fill in the values.';
            } else {
                $this->ok('All .env.example keys are present');
            }
        }

        // Empty critical keys
        $emptyKeys = array_filter(['DB_HOST', 'DB_DATABASE', 'DB_USERNAME'], fn($k) => empty(env($k)));
        if (! empty($emptyKeys)) {
            $this->fail('Empty DB keys: ' . implode(', ', $emptyKeys));
            $this->issues[] = 'These DB keys are empty in .env: ' . implode(', ', $emptyKeys);
        } else {
            $this->ok('DB connection keys are filled in');
        }

        $this->newLine();
    }

    // ── Check: Migrations ────────────────────────────────────────────────────
    private function checkMigrations(bool $autoFix): void
    {
        $this->line('<options=bold>Database migrations</>');

        try {
            $output = shell_exec('php artisan migrate:status --no-ansi 2>&1');

            if (str_contains($output ?? '', 'Could not connect')) {
                $this->warn('Cannot connect to DB — skipping migration check');
                $this->warnings[] = 'DB connection failed. Check your .env DB credentials.';
                $this->newLine();
                return;
            }

            $pending = substr_count($output ?? '', 'Pending');

            if ($pending > 0) {
                $this->fail("{$pending} pending migration(s) not run");
                if ($autoFix) {
                    $this->fixMsg('Running php artisan migrate...');
                    $this->call('migrate', ['--force' => true]);
                    $this->fixed[] = "Ran {$pending} pending migration(s)";
                } else {
                    $this->issues[] = "{$pending} migrations not run. Run: php artisan migrate";
                }
            } else {
                $this->ok('All migrations are up to date');
            }
        } catch (\Exception $e) {
            $this->warn('Could not check migrations: ' . $e->getMessage());
        }

        $this->newLine();
    }

    // ── Check: NPM / Assets ──────────────────────────────────────────────────
    private function checkNpm(bool $autoFix): void
    {
        $this->line('<options=bold>NPM & frontend assets</>');

        if (! file_exists(base_path('package.json'))) {
            $this->warn('No package.json — skipping NPM check');
            $this->newLine();
            return;
        }

        if (! is_dir(base_path('node_modules'))) {
            $this->fail('node_modules not found');
            if ($autoFix) {
                $this->fixMsg('Running npm install...');
                shell_exec('npm install 2>&1');
                $this->fixed[] = 'npm install completed';
            } else {
                $this->issues[] = 'node_modules missing. Run: npm install';
            }
        } else {
            $this->ok('node_modules exists');
        }

        if (! is_dir(public_path('build'))) {
            $this->fail('public/build not found — assets not compiled');
            if ($autoFix) {
                $this->fixMsg('Running npm run build...');
                shell_exec('npm run build 2>&1');
                $this->fixed[] = 'npm run build completed';
            } else {
                $this->issues[] = 'Assets not built. Run: npm run build';
            }
        } else {
            // Stale check: any source file newer than build dir?
            $buildTime = filemtime(public_path('build'));
            $stale     = false;
            foreach (['resources/js', 'resources/css'] as $dir) {
                $fullPath = base_path($dir);
                if (! is_dir($fullPath)) continue;
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($fullPath));
                foreach ($files as $file) {
                    if ($file->isFile() && $file->getMTime() > $buildTime) {
                        $stale = true; break 2;
                    }
                }
            }
            if ($stale) {
                $this->warn('Assets may be stale — source files changed since last build');
                if ($autoFix) {
                    $this->fixMsg('Running npm run build...');
                    shell_exec('npm run build 2>&1');
                    $this->fixed[] = 'Assets rebuilt';
                } else {
                    $this->warnings[] = 'Assets might be stale. Run: npm run build';
                }
            } else {
                $this->ok('Assets compiled and up to date');
            }
        }

        $this->newLine();
    }

    // ── Check: Storage ───────────────────────────────────────────────────────
    private function checkStorage(bool $autoFix): void
    {
        $this->line('<options=bold>Storage & permissions</>');

        if (! file_exists(public_path('storage'))) {
            $this->fail('public/storage symlink missing');
            if ($autoFix) {
                $this->callSilent('storage:link');
                $this->fixMsg('Storage symlink created');
                $this->fixed[] = 'Storage symlink created';
            } else {
                $this->issues[] = 'Storage symlink missing. Run: php artisan storage:link';
            }
        } else {
            $this->ok('Storage symlink exists');
        }

        $dirs = [
            'storage/app'       => storage_path('app'),
            'storage/logs'      => storage_path('logs'),
            'storage/framework' => storage_path('framework'),
            'bootstrap/cache'   => base_path('bootstrap/cache'),
        ];

        foreach ($dirs as $label => $path) {
            if (! is_writable($path)) {
                $this->fail("{$label} is not writable");
                if ($autoFix) {
                    // Windows alternative for chmod
                    if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                        shell_exec("icacls {$path} /grant Everyone:F /t /q");
                    } else {
                        shell_exec("chmod -R 775 {$path}");
                    }
                    $this->fixMsg("Fixed permissions on {$label}");
                    $this->fixed[] = "Fixed permissions on {$label}";
                } else {
                    $this->issues[] = "{$label} not writable. Fix permissions on {$path}";
                }
            } else {
                $this->ok("{$label} is writable");
            }
        }

        $this->newLine();
    }

    // ── Check: Composer ──────────────────────────────────────────────────────
    private function checkComposer(bool $autoFix): void
    {
        $this->line('<options=bold>Composer</>');

        if (! is_dir(base_path('vendor'))) {
            $this->fail('vendor/ directory missing');
            if ($autoFix) {
                $this->fixMsg('Running composer install...');
                shell_exec('composer install 2>&1');
                $this->fixed[] = 'composer install completed';
            } else {
                $this->issues[] = 'vendor/ missing. Run: composer install';
            }
        } else {
            $lock = base_path('composer.lock');
            if (file_exists($lock) && filemtime(base_path('composer.json')) > filemtime($lock)) {
                $this->warn('composer.json newer than composer.lock');
                $this->warnings[] = 'Run composer update if you added packages.';
            } else {
                $this->ok('Composer dependencies look good');
            }
        }

        $this->newLine();
    }

    // ── Check: App config ────────────────────────────────────────────────────
    private function checkAppConfig(): void
    {
        $this->line('<options=bold>App config</>');

        $env = env('APP_ENV', 'local');
        $this->ok("APP_ENV = {$env}");

        if ($env === 'production' && env('APP_DEBUG', false)) {
            $this->fail('APP_DEBUG=true on production!');
            $this->issues[] = 'APP_DEBUG must be false in production — it leaks sensitive info.';
        } else {
            $this->ok('APP_DEBUG is safe');
        }

        $cached = base_path('bootstrap/cache/config.php');
        if (file_exists($cached) && filemtime(base_path('.env')) > filemtime($cached)) {
            $this->warn('Config cache may be stale after .env changes');
            $this->warnings[] = 'Run: php artisan config:cache';
        }

        $this->newLine();
    }

    // ── Check: Git status ────────────────────────────────────────────────────
    private function checkGitStatus(): void
    {
        $this->line('<options=bold>Git status</>');

        $status = trim(shell_exec('git status --short 2>&1') ?? '');
        if (empty($status)) {
            $this->ok('Working tree is clean');
        } else {
            $lines = array_filter(explode("\n", $status));
            $this->warn(count($lines) . ' uncommitted file(s):');
            foreach ($lines as $line) {
                $this->line("      <fg=yellow>{$line}</>");
            }
            $this->warnings[] = count($lines) . ' uncommitted files. Were these intentional?';
        }

        $branch = trim(shell_exec('git rev-parse --abbrev-ref HEAD 2>&1') ?? '');
        if (in_array($branch, ['main', 'master'])) {
            $this->warn("Pushing directly to '{$branch}' — consider a feature branch");
            $this->warnings[] = "Direct push to {$branch} is risky on a shared project.";
        } else {
            $this->ok("Branch: {$branch}");
        }

        $this->newLine();
    }

    // ── Summary ──────────────────────────────────────────────────────────────
    private function printSummary(): void
    {
        $this->line('<options=bold>─── Summary ────────────────────────────────</>');

        if (! empty($this->fixed)) {
            $this->line('  <fg=green>Auto-fixed:</>');
            foreach ($this->fixed as $f) {
                $this->line("    <fg=green>✔</> {$f}");
            }
            $this->newLine();
        }

        if (! empty($this->warnings)) {
            $this->line('  <fg=yellow>Warnings (non-blocking):</>');
            foreach ($this->warnings as $w) {
                $this->line("    <fg=yellow>⚠</> {$w}");
            }
            $this->newLine();
        }

        if (empty($this->issues)) {
            $this->line('  <fg=green;options=bold>All checks passed — safe to push! 🎉</>');
        } else {
            $this->line('  <fg=red;options=bold>Issues that need fixing:</>');
            foreach ($this->issues as $i => $issue) {
                $this->line('    <fg=red>' . ($i + 1) . '.</> ' . $issue);
            }
        }

        $this->newLine();
    }

    // ── AI Diagnosis ─────────────────────────────────────────────────────────
    private function runAiDiagnosis(): void
    {
        $key = env('ANTHROPIC_API_KEY');

        if (! $key) {
            $this->warn('ANTHROPIC_API_KEY not set — skipping AI explanation.');
            $this->line('  Add it to your .env to enable this feature.');
            $this->newLine();
            return;
        }

        $this->line('<fg=cyan>  Asking AI to explain the issues...</>');

        $numbered = implode("\n", array_map(
            fn($i, $v) => ($i + 1) . '. ' . $v,
            array_keys($this->issues),
            $this->issues
        ));

        $prompt = <<<PROMPT
A developer on a Laravel 11 + Tailwind CSS + MySQL project is about to push to Git.
The pre-push checker found these issues:

{$numbered}

For each issue:
1. Explain in plain English WHY it matters (1-2 sentences max)
2. Give the exact terminal command to fix it
3. Note any gotcha to watch out for

Be friendly and direct. Use the same issue numbers.
PROMPT;

        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => [
                'x-api-key: '          . $key,
                'anthropic-version: 2023-06-01',
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'model'      => 'claude-3-sonnet-20240229',
                'max_tokens' => 1000,
                'system'     => 'You are a friendly senior Laravel developer helping junior teammates understand and fix issues before pushing to Git. Keep it short and practical.',
                'messages'   => [['role' => 'user', 'content' => $prompt]],
            ]),
        ]);

        $res  = json_decode(curl_exec($ch), true);
        curl_close($ch);
        $text = $res['content'][0]['text'] ?? null;

        if (! $text) {
            $this->warn('No response from AI. Check ANTHROPIC_API_KEY.');
            return;
        }

        $this->newLine();
        $this->line('<fg=cyan;options=bold>  ┌─ AI Explanation ────────────────────────────┐</>');
        $this->newLine();
        foreach (explode("\n", $text) as $line) {
            $this->line('  ' . $line);
        }
        $this->newLine();
        $this->line('<fg=cyan;options=bold>  └─────────────────────────────────────────────┘</>');
        $this->newLine();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────
    private function parseEnvKeys(string $path): array
    {
        $keys = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '#') || ! str_contains($line, '=')) continue;
            $keys[] = explode('=', $line, 2)[0];
        }
        return $keys;
    }
}
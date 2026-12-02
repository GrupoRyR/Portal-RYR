<?php

namespace Tests\Feature\Deploy;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * deploy/despachar.sh is the only entry point of the deploy key. Each test
 * builds a throwaway fixture: a bare "origin", the "app" clone the dispatcher
 * works on, and a "work" clone that pushes new commits to origin/main. PHP and
 * the deploy script are stubs that log what they were asked to do, so nothing
 * real runs.
 */
class DispatcherTest extends TestCase
{
    /**
     * @var array{root: string, app: string, bash: string, php: string, deploy: string, noop: string, slow: string, failingComposer: string, log: string}
     */
    private array $fx;

    protected function setUp(): void
    {
        parent::setUp();

        $bash = $this->findBash();

        if ($bash === null || (new ExecutableFinder)->find('git') === null) {
            $this->markTestSkipped('The dispatcher tests need bash and git.');
        }

        $this->fx = $this->fixture($bash);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->remove($this->fx['root']);
        }

        parent::tearDown();
    }

    public function test_ping_answers_ok(): void
    {
        $process = $this->dispatch('ping');

        $this->assertSame(0, $process->getExitCode());
        $this->assertSame("ok\n", $process->getOutput());
    }

    #[DataProvider('refusedOrders')]
    public function test_refuses_anything_outside_the_closed_list_without_running_it(string $order): void
    {
        $process = $this->dispatch($order);

        $this->assertSame(64, $process->getExitCode());
        $this->assertSame('', $process->getOutput());
        $this->assertStringContainsString('order not allowed', $process->getErrorOutput());
        $this->assertSame('', $this->stubLog());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedOrders(): array
    {
        $sha = str_repeat('a', 40);

        return [
            'empty input' => [''],
            'unknown order' => ['reboot'],
            'uppercase' => ['PING'],
            'extra argument' => ['ping now'],
            'desplegar without sha' => ['desplegar'],
            'previsualizar without sha' => ['previsualizar'],
            'revertir without sha' => ['revertir'],
            'sha plus extra argument' => ["desplegar {$sha} now"],
            'estado with two arguments' => ['estado 20261130100000 20261130110000'],
            // Bases SAP orders this app does not have.
            'confirmar' => ["confirmar {$sha}"],
            'pendientes' => ['pendientes'],
            'puede-desplegar' => ['puede-desplegar'],
            'estado-cron' => ['estado-cron'],
            // Secrets are never set through the deploy key.
            'set-secret' => ['set-secret app-key'],
            'semicolon' => ['ping; id'],
            'and list' => ['ping && id'],
            'pipe' => ['estado | cat'],
            'redirect' => ['estado > out'],
            'command substitution' => ['desplegar $(id)'],
            'backticks' => ['`id`'],
            'variable' => ['desplegar $HOME'],
            'glob' => ['desplegar *'],
            'quote' => ["ping 'x'"],
            'path' => ['estado ../.env'],
            'newline' => ["ping\nid"],
            'tab' => ["ping\tnow"],
            'leading space' => [' ping'],
            'trailing space' => ['ping '],
            'double space' => ["desplegar  {$sha}"],
        ];
    }

    #[DataProvider('malformedShas')]
    public function test_refuses_a_malformed_sha(string $order): void
    {
        $process = $this->dispatch($order);

        $this->assertSame(64, $process->getExitCode());
        $this->assertStringContainsString('order not allowed', $process->getErrorOutput());
        $this->assertSame('', $this->stubLog());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedShas(): array
    {
        return [
            'too short' => ['desplegar abc123'],
            'too long' => ['desplegar '.str_repeat('a', 41)],
            'not hex' => ['desplegar '.str_repeat('g', 40)],
            'uppercase hex' => ['desplegar '.str_repeat('A', 40)],
            'branch name' => ['desplegar main'],
            'previsualizar' => ['previsualizar 123'],
            'revertir' => ['revertir '.str_repeat('a', 39)],
        ];
    }

    #[DataProvider('malformedStartMoments')]
    public function test_refuses_a_malformed_start_moment_for_estado(string $order): void
    {
        $process = $this->dispatch($order);

        $this->assertSame(64, $process->getExitCode());
        $this->assertSame('', $process->getOutput());
        $this->assertStringContainsString('order not allowed', $process->getErrorOutput());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedStartMoments(): array
    {
        return [
            'too short' => ['estado 2026113010000'],
            'too long' => ['estado 202611301000000'],
            'letters' => ['estado 2026113010000a'],
            'hyphens' => ['estado 2026-11-30-1000'],
            'word' => ['estado hoy'],
        ];
    }

    public function test_previsualizar_counts_the_migrations_a_commit_adds_without_migrating(): void
    {
        $this->repos();
        $sha = $this->push([
            'database/migrations/2026_12_01_000001_create_jobs_table.php' => "<?php\n",
            'database/migrations/2026_12_01_000002_create_items_table.php' => "<?php\n",
            'database/migrations/0001_01_01_000000_create_users_table.php' => "<?php // changed\n",
            'app/Models/Item.php' => "<?php\n",
        ]);
        $before = $this->appHead();

        $process = $this->dispatch("previsualizar {$sha}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("migrations: 2\n", $process->getOutput());
        $this->assertStringContainsString('create_jobs_table.php', $process->getOutput());
        $this->assertStringContainsString('create_items_table.php', $process->getOutput());
        $this->assertStringNotContainsString('create_users_table.php', $process->getOutput());
        $this->assertSame($before, $this->appHead());
        $this->assertSame('', $this->stubLog());
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_previsualizar_lists_a_renamed_migration_as_added(): void
    {
        // Rename detection would hide a re-timestamped migration, which migrate runs as a new one.
        $this->repos();
        $sha = $this->push(
            ['database/migrations/2026_12_01_000000_create_users_table.php' => "<?php\n"],
            'main',
            ['database/migrations/0001_01_01_000000_create_users_table.php'],
        );

        $process = $this->dispatch("previsualizar {$sha}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("2026_12_01_000000_create_users_table.php\n", $process->getOutput());
        $this->assertStringContainsString("migrations: 1\n", $process->getOutput());
    }

    public function test_previsualizar_refuses_while_a_deploy_holds_the_lock(): void
    {
        // Its fetch could break the fetch of a running deploy.
        $this->repos();
        $sha = $this->push(['README.md' => "next\n"]);
        mkdir($this->lockDir());

        $process = $this->dispatch("previsualizar {$sha}");

        $this->assertSame(75, $process->getExitCode());
        $this->assertStringContainsString('already running', $process->getErrorOutput());
        $this->assertSame('', $process->getOutput());
        $this->assertDirectoryExists($this->lockDir());
    }

    public function test_previsualizar_reports_zero_migrations(): void
    {
        $this->repos();
        $sha = $this->push(['README.md' => "next\n"]);

        $process = $this->dispatch("previsualizar {$sha}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame("migrations: 0\n", $process->getOutput());
    }

    public function test_previsualizar_refuses_an_unknown_commit(): void
    {
        $this->repos();

        $process = $this->dispatch('previsualizar '.str_repeat('0', 40));

        $this->assertSame(65, $process->getExitCode());
        $this->assertStringContainsString('unknown commit', $process->getErrorOutput());
    }

    public function test_desplegar_deploys_a_fast_forward_commit_from_origin_main(): void
    {
        $this->repos();
        $previous = $this->appHead();
        $sha = $this->push(['README.md' => "next\n"]);

        $process = $this->dispatch("desplegar {$sha}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("previous: {$previous}\n", $process->getOutput());
        $this->assertStringContainsString("deployed: {$sha}\n", $process->getOutput());
        $this->assertStringContainsString("revertir {$previous}", $process->getOutput());
        $this->assertSame($sha, $this->appHead());
        $this->assertSame($sha, $this->release('deployed'));
        $this->assertSame($previous, $this->release('previous'));
        $this->assertSame("deploy {$sha}\n", $this->stubLog());
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_desplegar_does_nothing_when_the_commit_is_already_deployed(): void
    {
        $this->repos();
        $sha = $this->push(['README.md' => "next\n"]);
        $this->assertSame(0, $this->dispatch("desplegar {$sha}")->getExitCode());
        file_put_contents($this->fx['log'], '');

        $process = $this->dispatch("desplegar {$sha}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame("already deployed: {$sha}\n", $process->getOutput());
        $this->assertSame('', $this->stubLog());
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_desplegar_runs_the_deploy_again_when_head_is_on_the_commit_but_its_deploy_never_finished(): void
    {
        // deploy.sh moves HEAD before composer and migrate, and records the release only at the end.
        $this->repos();
        $head = $this->appHead();

        $process = $this->dispatch("desplegar {$head}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringNotContainsString('already deployed', $process->getOutput());
        $this->assertStringContainsString("deployed: {$head}", $process->getOutput());
        $this->assertSame("deploy {$head}\n", $this->stubLog());
        $this->assertSame($head, $this->release('deployed'));
    }

    public function test_desplegar_refuses_a_commit_that_is_not_on_origin_main(): void
    {
        $this->repos();
        $before = $this->appHead();
        $branch = $this->push(['README.md' => "branch\n"], 'feature');
        // The object exists in the app clone, so only the main check stops it.
        $this->git($this->fx['app'], 'fetch', '--quiet', 'origin', 'feature');

        foreach ([$branch, str_repeat('0', 40)] as $sha) {
            $process = $this->dispatch("desplegar {$sha}");

            $this->assertSame(65, $process->getExitCode());
            $this->assertStringContainsString('not on origin/main', $process->getErrorOutput());
        }

        $this->assertSame($before, $this->appHead());
        $this->assertSame('', $this->stubLog());
        $this->assertNull($this->release('previous'));
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_desplegar_refuses_a_commit_that_is_not_a_fast_forward_of_head(): void
    {
        $this->repos();
        $older = $this->push(['README.md' => "older\n"]);
        $newer = $this->push(['README.md' => "newer\n"]);
        $this->git($this->fx['app'], 'pull', '--quiet', '--ff-only');

        $process = $this->dispatch("desplegar {$older}");

        $this->assertSame(65, $process->getExitCode());
        $this->assertStringContainsString('not a fast-forward', $process->getErrorOutput());
        $this->assertSame($newer, $this->appHead());
        $this->assertSame('', $this->stubLog());
    }

    public function test_desplegar_refuses_while_another_deploy_holds_the_lock(): void
    {
        $this->repos();
        $before = $this->appHead();
        $sha = $this->push(['README.md' => "next\n"]);
        mkdir($this->lockDir());

        $process = $this->dispatch("desplegar {$sha}");

        $this->assertSame(75, $process->getExitCode());
        $this->assertStringContainsString('already running', $process->getErrorOutput());
        $this->assertSame($before, $this->appHead());
        $this->assertSame('', $this->stubLog());
        // The refused run must not release a lock it does not own.
        $this->assertDirectoryExists($this->lockDir());
    }

    public function test_desplegar_takes_over_a_lock_whose_owner_process_is_gone(): void
    {
        // With a forced-command key nobody can open a shell to remove a stale lock by hand.
        $this->repos();
        $sha = $this->push(['README.md' => "next\n"]);
        $this->writeLock($this->deadPid());

        $process = $this->dispatch("desplegar {$sha}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('stale lock', $process->getErrorOutput());
        $this->assertSame($sha, $this->appHead());
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_desplegar_never_takes_over_the_lock_of_a_live_deploy_however_old(): void
    {
        $this->repos();
        $before = $this->appHead();
        $sha = $this->push(['README.md' => "next\n"]);
        $owner = $this->liveProcess();

        try {
            $this->writeLock($owner['pid']);
            touch($this->lockDir(), time() - 3 * 60 * 60);

            $process = $this->dispatch("desplegar {$sha}");
        } finally {
            $owner['process']->stop(0);
        }

        $this->assertSame(75, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('already running', $process->getErrorOutput());
        $this->assertSame($before, $this->appHead());
        $this->assertSame('', $this->stubLog());
        $this->assertSame($owner['pid'], trim((string) file_get_contents($this->lockDir().'/pid')));
    }

    public function test_desplegar_takes_over_a_lock_without_an_owner_left_more_than_five_minutes_ago(): void
    {
        // The owner writes its pid right after mkdir, so only a run killed in between leaves none.
        $this->repos();
        $sha = $this->push(['README.md' => "next\n"]);
        mkdir($this->lockDir());
        touch($this->lockDir(), time() - 31 * 60);

        $process = $this->dispatch("desplegar {$sha}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('stale lock', $process->getErrorOutput());
        $this->assertSame($sha, $this->appHead());
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_desplegar_prints_the_recorded_previous_release_on_a_retry(): void
    {
        // A deploy that died after HEAD moved: deploy.sh keeps `previous` at the real release before.
        $this->repos();
        $first = $this->appHead();
        $sha = $this->push(['README.md' => "next\n"]);
        $this->git($this->fx['app'], 'pull', '--quiet', '--ff-only');
        mkdir("{$this->fx['app']}/storage/app/deploy", 0777, true);
        file_put_contents("{$this->fx['app']}/storage/app/deploy/previous", "{$first}\n");

        $process = $this->dispatch("desplegar {$sha}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("previous: {$first}\n", $process->getOutput());
        $this->assertStringContainsString("revertir {$first}", $process->getOutput());
        $this->assertStringNotContainsString("previous: {$sha}", $process->getOutput());
        $this->assertSame($first, $this->release('previous'));
    }

    public function test_desplegar_finishes_the_deploy_when_the_client_disconnects(): void
    {
        // The client reads one byte and hangs up while deploy.sh is still running.
        $this->repos();
        $sha = $this->push(['README.md' => "next\n"]);

        $process = new Process(
            [$this->fx['bash'], '-c', 'bash deploy/despachar.sh | head -c 1 > /dev/null'],
            base_path(),
            $this->dispatchEnv("desplegar {$sha}", ['DEPLOY_SCRIPT' => $this->fx['slow']]),
        );
        $process->setTimeout(60);
        $process->run();

        $this->assertSame($sha, $this->appHead(), $process->getErrorOutput());
        $this->assertSame($sha, $this->release('deployed'));
        $this->assertStringContainsString("deploy {$sha}", $this->stubLog());
        $this->assertStringContainsString('slow stub output', (string) @file_get_contents($this->deployLog()));
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_desplegar_shows_and_keeps_the_deploy_output(): void
    {
        $this->repos();
        $sha = $this->push(['README.md' => "next\n"]);

        $process = $this->dispatch("desplegar {$sha}", ['DEPLOY_SCRIPT' => $this->fx['slow']]);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('slow stub output', $process->getOutput());
        $this->assertStringContainsString('slow stub output', (string) file_get_contents($this->deployLog()));
    }

    public function test_desplegar_fails_when_head_does_not_land_on_the_commit(): void
    {
        $this->repos();
        $before = $this->appHead();
        $sha = $this->push(['README.md' => "next\n"]);

        $process = $this->dispatch("desplegar {$sha}", ['DEPLOY_SCRIPT' => $this->fx['noop']]);

        $this->assertSame(70, $process->getExitCode());
        $this->assertStringNotContainsString('deployed:', $process->getOutput());
        $this->assertStringContainsString("expected {$sha}", $process->getErrorOutput());
        $this->assertSame($before, $this->appHead());
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_estado_reports_head_maintenance_and_todays_errors_without_reading_env_or_printing_messages(): void
    {
        $this->repos();
        $today = $this->today();
        $app = $this->fx['app'];

        file_put_contents("{$app}/.env", "APP_KEY=SENTINEL_ENV_VALUE_91c4\nDB_PASSWORD=SENTINEL_ENV_VALUE_91c4\n");
        touch("{$app}/storage/framework/down");

        $errors = [];
        foreach (range(1, 6) as $i) {
            $errors[] = "[{$today} 10:0{$i}:00] production.ERROR: private person {$i}";
        }
        // Laravel writes the exception class JSON-escaped in the context.
        $errors[] = "[{$today} 11:00:00] production.ERROR: private person 7 {\"exception\":\"[object] "
            .'(Illuminate\\\\Database\\\\QueryException(code: 42S02): SQLSTATE private person 7 at /home/app/x.php:12)';

        file_put_contents("{$app}/storage/logs/laravel.log", implode("\n", [
            '[2000-01-01 10:00:00] production.ERROR: an old failure',
            "[{$today} 09:00:00] production.WARNING: not an error",
            ...$errors,
            '[stacktrace]',
            '#0 /home/app/vendor/stack/trace.php(12): a stack trace line',
        ])."\n");

        $process = $this->dispatch('estado');
        $output = $process->getOutput();
        $lines = explode("\n", rtrim($output, "\n"));

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('head: '.$this->appHead(), $output);
        $this->assertStringContainsString('maintenance: on', $output);
        $this->assertStringContainsString('errors today: 7', $output);
        // Only the timestamp, the level and the exception class: messages can carry personal data.
        $this->assertStringNotContainsString('private person', $output);
        $this->assertStringNotContainsString('SQLSTATE', $output);
        $this->assertStringNotContainsString("[{$today} 10:02:00]", $output);
        $this->assertStringContainsString("[{$today} 10:03:00] production.ERROR (no class)\n", $output);
        $this->assertStringContainsString("[{$today} 11:00:00] production.ERROR Illuminate\\Database\\QueryException\n", $output);
        $this->assertStringNotContainsString('old failure', $output);
        $this->assertStringNotContainsString('not an error', $output);
        $this->assertStringNotContainsString('stack trace', $output);
        $this->assertStringNotContainsString('SENTINEL_ENV_VALUE_91c4', $output.$process->getErrorOutput());
        $this->assertCount(5, array_filter($lines, fn (string $line) => str_contains($line, '.ERROR')));
        $this->assertSame('', $this->stubLog());
    }

    public function test_estado_reports_maintenance_off_and_no_errors_on_a_quiet_day(): void
    {
        $this->repos();

        $process = $this->dispatch('estado');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('maintenance: off', $process->getOutput());
        $this->assertStringContainsString('errors today: 0', $process->getOutput());
        $this->assertStringContainsString("previous: none\n", $process->getOutput());
        $this->assertStringContainsString("deployed: none\n", $process->getOutput());
    }

    public function test_estado_shows_the_previous_and_deployed_release_files(): void
    {
        $this->repos();
        [$previous, $release] = $this->fakeRelease(['README.md' => "next\n"]);

        $process = $this->dispatch('estado');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("previous: {$previous}\n", $process->getOutput());
        $this->assertStringContainsString("deployed: {$release}\n", $process->getOutput());
        $this->assertStringContainsString("deploy running: no\n", $process->getOutput());
    }

    public function test_estado_says_a_deploy_is_running_without_touching_its_lock(): void
    {
        $this->repos();
        $owner = $this->liveProcess();

        try {
            $this->writeLock($owner['pid']);
            touch($this->lockDir(), time() - 3 * 60 * 60);

            $process = $this->dispatch('estado');
        } finally {
            $owner['process']->stop(0);
        }

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("deploy running: yes (pid {$owner['pid']})\n", $process->getOutput());
        $this->assertSame($owner['pid'], trim((string) file_get_contents($this->lockDir().'/pid')));
    }

    public function test_estado_reports_a_stale_lock_as_no_deploy_running_and_leaves_it(): void
    {
        $this->repos();
        $dead = $this->deadPid();
        $this->writeLock($dead);

        $process = $this->dispatch('estado');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("deploy running: no (stale lock of pid {$dead})\n", $process->getOutput());
        $this->assertSame($dead, trim((string) file_get_contents($this->lockDir().'/pid')));
    }

    public function test_estado_counts_only_the_errors_at_or_after_the_start_moment(): void
    {
        $this->repos();
        $today = $this->today();
        $since = str_replace('-', '', $today).'100000';
        $app = $this->fx['app'];

        // The daily channel's files from the start day on and the single channel's file are read.
        file_put_contents("{$app}/storage/logs/laravel-{$today}.log", implode("\n", [
            "[{$today} 09:59:59] production.ERROR: before the deploy",
            "[{$today} 10:00:00] production.ERROR: at the start",
        ])."\n");
        file_put_contents("{$app}/storage/logs/laravel-2000-01-01.log", "[2000-01-01 10:00:00] production.ERROR: old file\n");
        file_put_contents("{$app}/storage/logs/laravel.log", implode("\n", [
            "[{$today} 10:30:00] production.ERROR: after the start",
            "[{$today} 10:31:00] production.WARNING: not an error",
        ])."\n");

        $process = $this->dispatch("estado {$since}");
        $output = $process->getOutput();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("errors since {$since}: 2\n", $output);
        $this->assertStringContainsString("[{$today} 10:00:00] production.ERROR (no class)", $output);
        $this->assertStringContainsString("[{$today} 10:30:00] production.ERROR (no class)", $output);
        $this->assertStringNotContainsString('09:59:59', $output);
        $this->assertStringNotContainsString('2000-01-01', $output);
        $this->assertStringNotContainsString('the start', $output);
    }

    public function test_revertir_goes_back_to_the_previous_release_when_it_added_no_migrations(): void
    {
        $this->repos();
        [$previous] = $this->fakeRelease(['README.md' => "broken\n"]);

        $process = $this->dispatch("revertir {$previous}");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString("reverted: {$previous}\n", $process->getOutput());
        $this->assertSame($previous, $this->appHead());
        $this->assertSame($previous, $this->release('deployed'));
        $this->assertSame("revert {$previous}\n", $this->stubLog());
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_revertir_refuses_anything_but_the_recorded_previous_release(): void
    {
        $this->repos();
        $first = $this->appHead();
        $this->fakeRelease(['README.md' => "second\n"]);
        [, $release] = $this->fakeRelease(['README.md' => "third\n"]);

        foreach ([$first, $release, str_repeat('0', 40)] as $sha) {
            $process = $this->dispatch("revertir {$sha}");

            $this->assertSame(65, $process->getExitCode());
            $this->assertStringContainsString('not the previous release', $process->getErrorOutput());
        }

        $this->assertSame($release, $this->appHead());
        $this->assertSame('', $this->stubLog());
    }

    public function test_revertir_refuses_when_there_is_no_recorded_previous_release(): void
    {
        $this->repos();
        $head = $this->appHead();

        $process = $this->dispatch("revertir {$head}");

        $this->assertSame(65, $process->getExitCode());
        $this->assertStringContainsString('not the previous release', $process->getErrorOutput());
        $this->assertSame('', $this->stubLog());
    }

    public function test_revertir_refuses_when_the_running_release_never_finished_its_deploy(): void
    {
        $this->repos();
        [$previous, $release] = $this->fakeRelease(['README.md' => "half\n"]);
        file_put_contents("{$this->fx['app']}/storage/app/deploy/deployed", "{$previous}\n");

        $process = $this->dispatch("revertir {$previous}");

        $this->assertSame(65, $process->getExitCode());
        $this->assertStringContainsString('revert by hand', $process->getErrorOutput());
        $this->assertSame($release, $this->appHead());
        $this->assertSame('', $this->stubLog());
    }

    public function test_revertir_refuses_a_release_that_added_migrations(): void
    {
        $this->repos();
        [$previous, $release] = $this->fakeRelease([
            'database/migrations/2026_12_01_000001_create_items_table.php' => "<?php\n",
        ]);

        $process = $this->dispatch("revertir {$previous}");

        $this->assertSame(65, $process->getExitCode());
        $this->assertStringContainsString('migrations in the release: revert by hand', $process->getErrorOutput());
        $this->assertSame($release, $this->appHead());
        $this->assertSame('', $this->stubLog());
    }

    /**
     * @param  array<string, string>  $files
     * @param  list<string>  $delete
     */
    #[DataProvider('migrationChanges')]
    public function test_revertir_refuses_a_release_that_changed_migrations(array $files, array $delete): void
    {
        $this->repos();
        [$previous, $release] = $this->fakeRelease($files, $delete);

        $process = $this->dispatch("revertir {$previous}");

        $this->assertSame(65, $process->getExitCode(), $process->getOutput());
        $this->assertStringContainsString('migrations in the release: revert by hand', $process->getErrorOutput());
        $this->assertSame($release, $this->appHead());
        $this->assertSame('', $this->stubLog());
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}>
     */
    public static function migrationChanges(): array
    {
        $users = 'database/migrations/0001_01_01_000000_create_users_table.php';

        return [
            'renamed' => [['database/migrations/2026_12_01_000000_create_users_table.php' => "<?php\n"], [$users]],
            'modified' => [[$users => "<?php // changed\n"], []],
            'deleted' => [[], [$users]],
        ];
    }

    public function test_revertir_refuses_local_edits_to_tracked_files_before_maintenance_mode(): void
    {
        // A cPanel MultiPHP change to public/.htaccess must never be dropped by git reset --hard.
        $this->repos();
        $app = $this->fx['app'];
        $this->copyDeployScript();
        // With vendor/autoload.php, a check after `artisan down` would show up in the stub log.
        mkdir("{$app}/vendor");
        file_put_contents("{$app}/vendor/autoload.php", "<?php\n");
        [$previous, $release] = $this->fakeRelease(['README.md' => "broken\n"]);
        file_put_contents("{$app}/README.md", "edited on the server\n");

        $process = $this->dispatch("revertir {$previous}", [
            'DEPLOY_SCRIPT' => 'deploy/deploy.sh',
            'COMPOSER_BIN' => $this->fx['php'],
        ]);
        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(65, $process->getExitCode(), $output);
        $this->assertStringContainsString('local changes', $output);
        $this->assertStringContainsString('README.md', $output);
        $this->assertStringNotContainsString('edited on the server', $output);
        $this->assertSame($release, $this->appHead());
        $this->assertSame("edited on the server\n", file_get_contents("{$app}/README.md"));
        $this->assertSame($release, $this->release('deployed'));
        $this->assertSame('', $this->stubLog());
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_revertir_refuses_while_a_deploy_holds_the_lock(): void
    {
        $this->repos();
        [$previous, $release] = $this->fakeRelease(['README.md' => "broken\n"]);
        mkdir($this->lockDir());

        $process = $this->dispatch("revertir {$previous}");

        $this->assertSame(75, $process->getExitCode());
        $this->assertStringContainsString('already running', $process->getErrorOutput());
        $this->assertSame($release, $this->appHead());
        $this->assertSame('', $this->stubLog());
        $this->assertDirectoryExists($this->lockDir());
    }

    public function test_revertir_fails_when_head_does_not_land_on_the_commit(): void
    {
        $this->repos();
        [$previous, $release] = $this->fakeRelease(['README.md' => "broken\n"]);

        $process = $this->dispatch("revertir {$previous}", ['DEPLOY_SCRIPT' => $this->fx['noop']]);

        $this->assertSame(70, $process->getExitCode());
        $this->assertStringNotContainsString('reverted:', $process->getOutput());
        $this->assertStringContainsString("expected {$previous}", $process->getErrorOutput());
        $this->assertSame($release, $this->release('deployed'));
        $this->assertDirectoryDoesNotExist($this->lockDir());
    }

    public function test_the_real_deploy_script_records_the_releases_and_reverts_to_the_previous_one(): void
    {
        // The real deploy/deploy.sh, with composer and artisan stubbed.
        $this->repos();
        $app = $this->fx['app'];
        $this->copyDeployScript();
        $env = ['DEPLOY_SCRIPT' => 'deploy/deploy.sh', 'COMPOSER_BIN' => $this->fx['php']];

        $previous = $this->appHead();
        $sha = $this->push(['README.md' => "next\n"]);

        $deploy = $this->dispatch("desplegar {$sha}", $env);

        $this->assertSame(0, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        $this->assertSame($sha, $this->appHead());
        $this->assertSame($previous, $this->release('previous'));
        $this->assertSame($sha, $this->release('deployed'));
        $this->assertFileDoesNotExist("{$app}/storage/app/deploy/deployed.tmp");
        $this->assertStringContainsString('artisan migrate --force', $this->stubLog());
        $this->assertStringContainsString('install --no-dev --optimize-autoloader --no-interaction', $this->stubLog());
        // deploy.sh's own output reaches the client and stays in storage/logs/deploy.log.
        $this->assertStringContainsString('Deploy finished', $deploy->getOutput());
        $this->assertStringContainsString('Deploy finished', (string) file_get_contents($this->deployLog()));

        // A retry after a deploy that died halfway keeps the real previous release.
        unlink("{$app}/storage/app/deploy/deployed");
        $retry = $this->dispatch("desplegar {$sha}", $env);

        $this->assertSame(0, $retry->getExitCode(), $retry->getOutput().$retry->getErrorOutput());
        $this->assertSame($previous, $this->release('previous'));
        $this->assertSame($sha, $this->release('deployed'));

        $revert = $this->dispatch("revertir {$previous}", $env);

        $this->assertSame(0, $revert->getExitCode(), $revert->getOutput().$revert->getErrorOutput());
        $this->assertStringContainsString("reverted: {$previous}", $revert->getOutput());
        $this->assertSame($previous, $this->appHead());
        $this->assertSame($previous, $this->release('deployed'));
        // A revert leaves no previous release, so a second revertir cannot roll forward.
        $this->assertNull($this->release('previous'));

        $again = $this->dispatch("revertir {$sha}", $env);

        $this->assertSame(65, $again->getExitCode());
        $this->assertStringContainsString('not the previous release', $again->getErrorOutput());
        $this->assertSame($previous, $this->appHead());
    }

    public function test_a_manual_deploy_script_run_pulls_main_and_records_no_release(): void
    {
        // `bash deploy/deploy.sh` by hand, as today.
        $this->repos();
        $this->copyDeployScript();
        $sha = $this->push(['README.md' => "manual\n"]);

        $process = $this->runDeployScript();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('Pulling latest code', $process->getOutput());
        $this->assertStringContainsString('Deploy finished', $process->getOutput());
        $this->assertStringContainsString('php stub: artisan up', $process->getOutput());
        $this->assertStringContainsString('Application is back up', $process->getOutput());
        $this->assertSame($sha, $this->appHead());
        $this->assertDirectoryDoesNotExist("{$this->fx['app']}/storage/app/deploy");
        $this->assertSame(implode("\n", [
            'install --no-dev --optimize-autoloader --no-interaction',
            'artisan migrate --force',
            'artisan optimize',
            'artisan storage:link',
            'artisan up',
        ])."\n", $this->stubLog());
    }

    public function test_the_deploy_script_says_the_site_is_still_down_and_fails_when_artisan_up_fails(): void
    {
        $this->repos();
        $app = $this->fx['app'];
        $this->copyDeployScript();
        mkdir("{$app}/vendor");
        file_put_contents("{$app}/vendor/autoload.php", "<?php\n");
        // What `artisan down` leaves behind: only `artisan up` may remove it, never a fallback.
        touch("{$app}/storage/framework/down");
        $this->push(['README.md' => "manual\n"]);

        $process = $this->runDeployScript(['STUB_PHP_FAIL' => 'artisan up']);
        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertNotSame(0, $process->getExitCode(), $output);
        $this->assertStringContainsString('STILL in maintenance mode', $output);
        $this->assertStringNotContainsString('Application is back up', $output);
        $this->assertStringContainsString('php stub: artisan up', $output);
        $this->assertStringEndsWith("artisan up\n", $this->stubLog());
        $this->assertFileExists("{$app}/storage/framework/down");
    }

    public function test_the_deploy_script_says_the_site_is_still_down_when_a_failed_deploy_cannot_bring_it_up(): void
    {
        $this->repos();
        $app = $this->fx['app'];
        $this->copyDeployScript();
        mkdir("{$app}/vendor");
        file_put_contents("{$app}/vendor/autoload.php", "<?php\n");

        $process = $this->runDeployScript([
            'COMPOSER_BIN' => $this->fx['failingComposer'],
            'STUB_PHP_FAIL' => 'artisan up',
        ]);
        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertNotSame(0, $process->getExitCode(), $output);
        $this->assertStringContainsString('STILL in maintenance mode', $output);
        $this->assertStringNotContainsString('Application is back up', $output);
    }

    public function test_the_deploy_script_refuses_an_unknown_mode_before_touching_anything(): void
    {
        $this->repos();
        $this->copyDeployScript();
        $before = $this->appHead();
        $this->push(['README.md' => "manual\n"]);

        $process = $this->runDeployScript(['DEPLOY_MODE' => 'sideways']);

        $this->assertSame(64, $process->getExitCode());
        $this->assertStringContainsString('DEPLOY_MODE', $process->getErrorOutput());
        $this->assertSame($before, $this->appHead());
        $this->assertSame('', $this->stubLog());
    }

    public function test_the_deploy_script_refuses_a_revert_without_a_ref(): void
    {
        $this->repos();
        $this->copyDeployScript();

        $process = $this->runDeployScript(['DEPLOY_MODE' => 'revert']);

        $this->assertSame(64, $process->getExitCode());
        $this->assertStringContainsString('DEPLOY_REF', $process->getErrorOutput());
        $this->assertSame('', $this->stubLog());
    }

    public function test_the_deploy_script_refuses_a_ref_that_is_not_on_origin_main_and_brings_the_site_back_up(): void
    {
        $this->repos();
        $this->copyDeployScript();
        $before = $this->appHead();
        $branch = $this->push(['README.md' => "branch\n"], 'feature');

        $process = $this->runDeployScript(['DEPLOY_REF' => $branch]);

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('not on origin/main', $process->getErrorOutput());
        $this->assertSame($before, $this->appHead());
        $this->assertNull($this->release('previous'));
        $this->assertSame("artisan up\n", $this->stubLog());
    }

    public function test_the_deploy_script_brings_the_site_back_up_when_its_output_is_gone(): void
    {
        // The dispatcher ignores SIGPIPE, so a closed client turns every printf into an error.
        // composer fails a second after the reader has hung up: the EXIT trap must still run `up`.
        $this->repos();
        $app = $this->fx['app'];
        $this->copyDeployScript();
        mkdir("{$app}/vendor");
        file_put_contents("{$app}/vendor/autoload.php", "<?php\n");

        $process = new Process(
            [$this->fx['bash'], '-c', "trap '' PIPE; bash deploy/deploy.sh | head -n 3 > /dev/null"],
            $app,
            [
                ...$this->gitEnv(),
                'PHP' => $this->fx['php'],
                'COMPOSER_BIN' => $this->fx['failingComposer'],
                'STUB_LOG' => $this->fx['log'],
                'HOME' => "{$this->fx['root']}/home",
            ],
        );
        $process->setTimeout(60);
        $process->run();

        $this->assertStringContainsString('artisan down --retry=60', $this->stubLog());
        $this->assertStringEndsWith("artisan up\n", $this->stubLog(), $process->getErrorOutput());
    }

    /**
     * Runs `bash deploy/despachar.sh` the way sshd does, with the order in
     * SSH_ORIGINAL_COMMAND.
     *
     * @param  array<string, string|false>  $env  false removes the variable
     */
    private function dispatch(string $order, array $env = []): Process
    {
        $process = new Process([$this->fx['bash'], 'deploy/despachar.sh'], base_path(), $this->dispatchEnv($order, $env));
        $process->setTimeout(60);
        $process->run();

        return $process;
    }

    /**
     * @param  array<string, string|false>  $env
     * @return array<string, string|false>
     */
    private function dispatchEnv(string $order, array $env = []): array
    {
        return [
            ...$this->gitEnv(),
            'SSH_ORIGINAL_COMMAND' => $order,
            'PORTAL_RYR_APP_DIR' => $this->fx['app'],
            'PHP' => $this->fx['php'],
            'DEPLOY_SCRIPT' => $this->fx['deploy'],
            'STUB_LOG' => $this->fx['log'],
            'HOME' => "{$this->fx['root']}/home",
            ...$env,
        ];
    }

    /** A lock directory owned by <pid>, the way the dispatcher writes it. */
    private function writeLock(string $pid): void
    {
        mkdir($this->lockDir());
        file_put_contents($this->lockDir().'/pid', "{$pid}\n");
    }

    /** The pid (in bash's own numbering) of a bash that already exited. */
    private function deadPid(): string
    {
        $process = new Process([$this->fx['bash'], '-c', 'echo $$']);

        return trim($process->mustRun()->getOutput());
    }

    /**
     * A bash that stays alive until stopped, and its pid in bash's own numbering.
     *
     * @return array{process: Process, pid: string}
     */
    private function liveProcess(): array
    {
        $process = new Process([$this->fx['bash'], '-c', 'echo $$; exec sleep 60']);
        $process->setTimeout(90);
        $process->start();
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, "\n"));

        return ['process' => $process, 'pid' => trim($process->getOutput())];
    }

    private function deployLog(): string
    {
        return "{$this->fx['app']}/storage/logs/deploy.log";
    }

    /**
     * Runs the app's copy of deploy/deploy.sh directly, the way Jhon does by hand.
     *
     * @param  array<string, string>  $env
     */
    private function runDeployScript(array $env = []): Process
    {
        $process = new Process([$this->fx['bash'], 'deploy/deploy.sh'], $this->fx['app'], [
            ...$this->gitEnv(),
            'PHP' => $this->fx['php'],
            'COMPOSER_BIN' => $this->fx['php'],
            'STUB_LOG' => $this->fx['log'],
            'HOME' => "{$this->fx['root']}/home",
            ...$env,
        ]);
        $process->setTimeout(60);
        $process->run();

        return $process;
    }

    /**
     * Git for Windows' bin/bash.exe sets up the PATH (git, grep, awk…) for the
     * script; System32\bash.exe would be WSL, so it is never used.
     */
    private function findBash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return (new ExecutableFinder)->find('bash');
        }

        $execPath = new Process(['git', '--exec-path']);
        $execPath->run();

        if (! $execPath->isSuccessful()) {
            return null;
        }

        $bash = dirname(trim($execPath->getOutput()), 3).'/bin/bash.exe';

        return is_file($bash) ? $bash : null;
    }

    /**
     * Isolates every git call (the fixture's and the scripts') from the
     * machine's own git config: no signing, hooks or default branch leak in.
     *
     * @return array<string, string>
     */
    private function gitEnv(): array
    {
        return [
            'GIT_CONFIG_GLOBAL' => "{$this->fx['root']}/gitconfig",
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME' => 'Fixture',
            'GIT_AUTHOR_EMAIL' => 'fixture@example.test',
            'GIT_COMMITTER_NAME' => 'Fixture',
            'GIT_COMMITTER_EMAIL' => 'fixture@example.test',
        ];
    }

    private function git(string $cwd, string ...$args): string
    {
        $process = new Process(['git', ...$args], $cwd, $this->gitEnv());
        $process->setTimeout(60);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /**
     * Commits the given files (and deletions) in the work clone, pushes them
     * to origin and returns the new sha.
     *
     * @param  array<string, string>  $files
     * @param  list<string>  $delete
     */
    private function push(array $files, string $branch = 'main', array $delete = []): string
    {
        $work = "{$this->fx['root']}/work";

        foreach ($delete as $path) {
            unlink("{$work}/{$path}");
        }

        foreach ($files as $path => $contents) {
            if (! is_dir(dirname("{$work}/{$path}"))) {
                mkdir(dirname("{$work}/{$path}"), 0777, true);
            }

            file_put_contents("{$work}/{$path}", $contents);
        }

        $this->git($work, 'add', '--all');
        $this->git($work, 'commit', '--quiet', '--message', 'fixture '.count($files));
        $this->git($work, 'push', '--quiet', 'origin', "HEAD:{$branch}");

        return $this->git($work, 'rev-parse', 'HEAD');
    }

    /**
     * The stubs and a plain app folder: enough for the orders that never touch
     * git. Tests that need repositories call repos() first.
     *
     * @return array{root: string, app: string, bash: string, php: string, deploy: string, noop: string, slow: string, failingComposer: string, log: string}
     */
    private function fixture(string $bash): array
    {
        $root = str_replace('\\', '/', sys_get_temp_dir()).'/despachar-'.bin2hex(random_bytes(6));
        mkdir($root);
        touch("{$root}/gitconfig");
        mkdir("{$root}/app/storage", 0777, true);

        // `$PHP artisan …` and `$COMPOSER_BIN install …`: logs its arguments, and fails when
        // they are exactly STUB_PHP_FAIL.
        file_put_contents("{$root}/php-stub", <<<'BASH'
            #!/usr/bin/env bash
            printf '%s\n' "$*" >> "$STUB_LOG"
            printf 'php stub: %s\n' "$*"
            if [ -n "${STUB_PHP_FAIL:-}" ] && [ "$*" = "$STUB_PHP_FAIL" ]; then
                exit 1
            fi
            exit 0

            BASH);
        chmod("{$root}/php-stub", 0755);

        // What deploy/deploy.sh does with DEPLOY_REF and DEPLOY_MODE, without composer or artisan.
        file_put_contents("{$root}/deploy-stub", <<<'BASH'
            set -euo pipefail
            mkdir -p storage/app/deploy
            if [ "${DEPLOY_MODE:-}" = revert ]; then
                printf 'revert %s\n' "$DEPLOY_REF" >> "$STUB_LOG"
                rm -f storage/app/deploy/previous
                git reset --quiet --hard "$DEPLOY_REF"
            else
                printf 'deploy %s\n' "$DEPLOY_REF" >> "$STUB_LOG"
                if [ "$(git rev-parse HEAD)" != "$DEPLOY_REF" ]; then
                    git rev-parse HEAD > storage/app/deploy/previous
                fi
                git fetch --quiet origin
                git merge --quiet --ff-only "$DEPLOY_REF"
            fi
            git rev-parse HEAD > storage/app/deploy/deployed

            BASH);

        // A deploy (or revert) that "succeeds" without moving HEAD.
        file_put_contents("{$root}/noop-deploy-stub", <<<'BASH'
            printf '%s %s\n' "${DEPLOY_MODE:-deploy}" "$DEPLOY_REF" >> "$STUB_LOG"

            BASH);

        // The deploy stub after a second and a line of output, like a slow composer.
        file_put_contents("{$root}/slow-deploy-stub", <<<'BASH'
            sleep 1
            printf 'slow stub output\n'
            . "$(dirname "$0")/deploy-stub"

            BASH);

        // A composer that fails after a second, without output.
        file_put_contents("{$root}/failing-composer-stub", <<<'BASH'
            #!/usr/bin/env bash
            sleep 1
            exit 1

            BASH);
        chmod("{$root}/failing-composer-stub", 0755);

        return [
            'root' => $root,
            'app' => "{$root}/app",
            'bash' => $bash,
            'php' => "{$root}/php-stub",
            'deploy' => "{$root}/deploy-stub",
            'noop' => "{$root}/noop-deploy-stub",
            'slow' => "{$root}/slow-deploy-stub",
            'failingComposer' => "{$root}/failing-composer-stub",
            'log' => "{$root}/stub.log",
        ];
    }

    /**
     * Replaces the plain app folder with a clone of a bare "origin" that has
     * one commit on main, plus the "work" clone that pushes the next ones.
     */
    private function repos(): void
    {
        $root = $this->fx['root'];
        $this->remove($this->fx['app']);

        $this->git($root, 'init', '--quiet', '--bare', '--initial-branch=main', 'origin.git');
        $this->git($root, 'clone', '--quiet', "{$root}/origin.git", 'work');
        $this->git("{$root}/work", 'symbolic-ref', 'HEAD', 'refs/heads/main');
        $this->push([
            '.gitignore' => "/storage/\n/.env\n/deploy/\n",
            'README.md' => "fixture\n",
            'database/migrations/0001_01_01_000000_create_users_table.php' => "<?php\n",
        ]);
        $this->git($root, 'clone', '--quiet', "{$root}/origin.git", 'app');

        mkdir("{$this->fx['app']}/storage/framework", 0777, true);
        mkdir("{$this->fx['app']}/storage/logs", 0777, true);
    }

    /**
     * Leaves the app the way a finished dispatcher deploy does: HEAD and
     * storage/app/deploy/deployed on a new commit of origin/main,
     * storage/app/deploy/previous on the commit before. Returns [previous, release].
     *
     * @param  array<string, string>  $files
     * @param  list<string>  $delete
     * @return array{0: string, 1: string}
     */
    private function fakeRelease(array $files, array $delete = []): array
    {
        $previous = $this->appHead();
        $release = $this->push($files, 'main', $delete);
        $this->git($this->fx['app'], 'pull', '--quiet', '--ff-only');

        @mkdir("{$this->fx['app']}/storage/app/deploy", 0777, true);
        file_put_contents("{$this->fx['app']}/storage/app/deploy/previous", "{$previous}\n");
        file_put_contents("{$this->fx['app']}/storage/app/deploy/deployed", "{$release}\n");

        return [$previous, $release];
    }

    /** Copies the real deploy/deploy.sh into the app, untracked, the way it sits on the server. */
    private function copyDeployScript(): void
    {
        @mkdir("{$this->fx['app']}/deploy", 0777, true);
        copy(base_path('deploy/deploy.sh'), "{$this->fx['app']}/deploy/deploy.sh");
    }

    private function appHead(): string
    {
        return $this->git($this->fx['app'], 'rev-parse', 'HEAD');
    }

    private function stubLog(): string
    {
        return is_file($this->fx['log']) ? (string) file_get_contents($this->fx['log']) : '';
    }

    private function lockDir(): string
    {
        return "{$this->fx['app']}/storage/despachar.lock";
    }

    /** The trimmed contents of storage/app/deploy/<name>, or null when it is missing. */
    private function release(string $name): ?string
    {
        $path = "{$this->fx['app']}/storage/app/deploy/{$name}";

        return is_file($path) ? trim((string) file_get_contents($path)) : null;
    }

    /**
     * Today in Bogota, computed the way the dispatcher does. Git for Windows
     * ships no time zone data, so there the same command falls back to UTC.
     */
    private function today(): string
    {
        $date = new Process([$this->fx['bash'], '-c', 'TZ=America/Bogota date +%Y-%m-%d']);

        return trim($date->mustRun()->getOutput());
    }

    /** Git marks its objects read-only, which blocks unlink() on Windows. */
    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @chmod($path, 0666);
            unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove("{$path}/{$entry}");
            }
        }

        rmdir($path);
    }
}

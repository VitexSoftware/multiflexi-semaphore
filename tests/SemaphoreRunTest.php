<?php

declare(strict_types=1);

/**
 * This file is part of the MultiFlexi package
 *
 * https://multiflexi.eu/
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Test\MultiFlexi;

use PHPUnit\Framework\TestCase;

/**
 * Runs bin/multiflexi-semaphore-run against a mock Semaphore API.
 */
final class SemaphoreRunTest extends TestCase
{
    private const PORT = 18943;

    /** @var resource */
    private static $server;
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir().'/semaphore-mock-'.getmypid();
        mkdir(self::$dir);
        file_put_contents(self::$dir.'/router.php', <<<'PHP'
<?php
$dir = __DIR__;
$state = json_decode(file_get_contents($dir.'/state.json'), true);
$path = $_SERVER['REQUEST_URI'];
$method = $_SERVER['REQUEST_METHOD'];
file_put_contents($dir.'/requests.log', $method.' '.$path."\n", FILE_APPEND);

if ($path === '/api/project/1/tasks' && $method === 'GET') {
    echo json_encode($state['tasks']);
} elseif ($path === '/api/project/1/tasks') {
    http_response_code(201);
    echo '{"id":7}';
} elseif (str_ends_with($path, '/stop')) {
    $state['status'] = 'stopped';
    file_put_contents($dir.'/state.json', json_encode($state));
    http_response_code(204);
} elseif (str_ends_with($path, '/output')) {
    echo '[{"output":"secret playbook line"}]';
} else {
    echo json_encode(['status' => $state['status']]);
}
PHP);
        self::$server = proc_open([\PHP_BINARY, '-S', '127.0.0.1:'.self::PORT, self::$dir.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        usleep(500000);
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        array_map('unlink', glob(self::$dir.'/*'));
        rmdir(self::$dir);
    }

    public function testSuccessKeepsOutputOutOfTheLog(): void
    {
        [$exit, $out, $log] = $this->launch('success');

        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('POST /api/project/1/tasks', $log);
        $this->assertStringNotContainsString('secret', $out);
    }

    public function testOutputOnRequest(): void
    {
        [, $out] = $this->launch('success', ['SEMAPHORE_SHOW_OUTPUT' => 'true']);

        $this->assertStringContainsString('secret playbook line', $out);
    }

    public function testJinjaInEventValueIsRefused(): void
    {
        [$exit, , $log] = $this->launch('success', ['EVENT_RECORD_ID' => "{{ lookup('pipe','id') }}"]);

        $this->assertSame(4, $exit);
        $this->assertSame('', $log);
    }

    public function testJinjaOverrideHeaderIsRefused(): void
    {
        [$exit, , $log] = $this->launch('success', ['EVENT_RECORD_ID' => "#jinja2:variable_start_string:'[['\n[[ x ]]"]);

        $this->assertSame(4, $exit);
        $this->assertSame('', $log);
    }

    public function testJinjaInExtraVarsIsRefused(): void
    {
        [$exit, , $log] = $this->launch('success', ['SEMAPHORE_EXTRA_VARS' => '{"item":"{% raw %}"}']);

        $this->assertSame(4, $exit);
        $this->assertSame('', $log);
    }

    public function testUnfinishedIdenticalTaskIsNotLaunchedAgain(): void
    {
        $running = ['id' => 5, 'template_id' => 2, 'status' => 'running', 'environment' => '{"EVENT_RECORD_ID":"42"}'];
        [$exit, $out, $log] = $this->launch('success', ['EVENT_RECORD_ID' => '42'], [$running]);

        $this->assertSame(0, $exit, $out);
        $this->assertStringNotContainsString('POST', $log);
        $this->assertStringContainsString('GET /api/project/1/tasks/5', $log);
    }

    public function testDifferentVariablesLaunchNewTask(): void
    {
        $running = ['id' => 5, 'template_id' => 2, 'status' => 'running', 'environment' => '{"EVENT_RECORD_ID":"41"}'];
        [, , $log] = $this->launch('success', ['EVENT_RECORD_ID' => '42'], [$running]);

        $this->assertStringContainsString('POST /api/project/1/tasks', $log);
    }

    public function testDryRunTaskIsNotAdopted(): void
    {
        $dryRun = ['id' => 5, 'template_id' => 2, 'status' => 'running', 'dry_run' => true, 'environment' => '{"EVENT_RECORD_ID":"42"}'];
        [, , $log] = $this->launch('success', ['EVENT_RECORD_ID' => '42'], [$dryRun]);

        $this->assertStringContainsString('POST /api/project/1/tasks', $log);
    }

    public function testDryRunInParamsIsNotAdopted(): void
    {
        $dryRun = ['id' => 5, 'template_id' => 2, 'status' => 'running', 'params' => ['dry_run' => true], 'environment' => '{"EVENT_RECORD_ID":"42"}'];
        [, , $log] = $this->launch('success', ['EVENT_RECORD_ID' => '42'], [$dryRun]);

        $this->assertStringContainsString('POST /api/project/1/tasks', $log);
    }

    public function testAdoptedTaskIsNotStoppedOnTimeout(): void
    {
        $running = ['id' => 5, 'template_id' => 2, 'status' => 'running', 'environment' => '{"EVENT_RECORD_ID":"42"}'];
        [$exit, $out, $log] = $this->launch('running', ['EVENT_RECORD_ID' => '42', 'SEMAPHORE_TIMEOUT' => '10'], [$running]);

        $this->assertSame(2, $exit, $out);
        $this->assertStringNotContainsString('/stop', $log);
    }

    public function testTimeoutStopsTheTask(): void
    {
        [$exit, $out, $log] = $this->launch('running', ['SEMAPHORE_TIMEOUT' => '10']);

        $this->assertSame(2, $exit, $out);
        $this->assertStringContainsString('POST /api/project/1/tasks/7/stop', $log);
    }

    /**
     * @return array{0: int, 1: string, 2: string} exit code, output, API requests
     */
    private function launch(string $status, array $env = [], array $tasks = []): array
    {
        file_put_contents(self::$dir.'/state.json', json_encode(['status' => $status, 'tasks' => $tasks]));
        file_put_contents(self::$dir.'/requests.log', '');

        $process = proc_open(
            [\PHP_BINARY, __DIR__.'/../bin/multiflexi-semaphore-run'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            $env + [
                'SEMAPHORE_URL' => 'http://127.0.0.1:'.self::PORT,
                'SEMAPHORE_TOKEN' => 'x',
                'SEMAPHORE_PROJECT_ID' => '1',
                'SEMAPHORE_TEMPLATE_ID' => '2',
                'SEMAPHORE_POLL' => '1',
            ],
        );
        $out = stream_get_contents($pipes[1]);
        $exit = proc_close($process);

        return [$exit, $out, file_get_contents(self::$dir.'/requests.log')];
    }
}

<?php

/*
 * A second process for the tests: boots an application from PERFBASE_WORKER
 * (JSON) and runs perfbase:sync.
 */

require __DIR__ . '/../../../vendor/autoload.php';

use Perfbase\Symfony\Tests\Fixtures\BufferKernel;
use Perfbase\Symfony\Tests\Fixtures\CollectingLogger;
use Perfbase\Symfony\Tests\Fixtures\HttpSending;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;

$worker = json_decode((string) getenv('PERFBASE_WORKER'), true);
HttpSending::$apiUrl = $worker['url'];

$kernel = new BufferKernel($worker['options']);
$kernel->boot();
$application = new Application($kernel);
$application->setAutoExit(false);
$logger = $kernel->getContainer()->get('logger');
if (!$logger instanceof CollectingLogger) {
    throw new RuntimeException('The test kernel has no collecting logger');
}

// Booting takes long enough for one run to finish before the next has begun.
$gate = getenv('PERFBASE_WORKER_GATE');
if ($gate) {
    touch($gate . '-' . getmypid());
    for ($i = 0; $i < 6000 && !file_exists($gate); $i++) {
        usleep(10000);
        clearstatcache();
    }
}

$before = memory_get_usage();
$code = $application->run(new ArrayInput(['command' => 'perfbase:sync']), new StreamOutput(STDOUT));
foreach ($logger->lines as $line) {
    echo 'log: ' . $line . "\n";
}
// What sending needed on top of the booted app.
echo 'peak=' . (memory_get_peak_usage() - $before) . "\n";
exit($code);

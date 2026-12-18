
<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once __DIR__ . '/services/JobWorker.php';

if (!$pdo instanceof PDO) {
    fwrite(STDERR, "ERROR: Database connection failed.\n");
    exit(1);
}

try {
    $queueName = isset($argv[1]) ? $argv[1] : 'worker_test';

    $allowedQueues = array('worker_test');

    if (!in_array($queueName, $allowedQueues, true)) {
        fwrite(STDERR, "ERROR: Invalid queue name.\n");
        exit(1);
    }

    $queue = new JobQueue($pdo);
    if (!$queue->acquireWorkerLock()) {
        fwrite(STDOUT, "Another worker is already active for this database.\n");
        exit(0);
    }

    try {
        $worker = new JobWorker($queue);

        // Test handler only. Real generation handlers will be added later.
        $worker->registerHandler('test.echo', function ($payload, $job) {
            return array(
                'message' => isset($payload['message'])
                    ? $payload['message']
                    : 'Test job processed',
                'processed_at' => date('Y-m-d H:i:s')
            );
        });

        $maxJobs = 10;
        $processed = 0;
        $errors = 0;

        while ($processed < $maxJobs) {
            $result = $worker->processOne($queueName);

            if ($result['status'] === 'empty') {
                break;
            }

            $processed++;

            if ($result['status'] === 'error') {
                $errors++;
            }

            echo date('Y-m-d H:i:s') . ' ';
            echo json_encode(
                $result,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            echo PHP_EOL;
        }

        echo 'Queue: ' . $queueName;
        echo ' | Processed: ' . $processed;
        echo ' | Errors: ' . $errors . PHP_EOL;
        $exitCode = $errors > 0 ? 1 : 0;
    } finally {
        $queue->releaseWorkerLock();
    }

    exit($exitCode);

} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

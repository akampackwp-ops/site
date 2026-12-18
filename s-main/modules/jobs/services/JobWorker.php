
<?php

final class JobWorker
{
    private $queue;
    private $handlers;

    public function __construct(JobQueue $queue)
    {
        $this->queue = $queue;
        $this->handlers = array();
    }

    /**
     * Register a handler for a specific job type.
     */
    public function registerHandler($jobType, callable $handler)
    {
        $this->handlers[$jobType] = $handler;
    }

    /**
     * Process one job from a queue.
     */
    public function processOne($queueName)
    {
        $this->queue->recoverStale(15, $queueName);
        $job = $this->queue->claimNext($queueName);

        if (!$job) {
            return array(
                'status' => 'empty',
                'message' => 'No pending jobs.'
            );
        }

        $jobId = (int) $job['id'];
        $jobType = $job['job_type'];

        try {
            if (!isset($this->handlers[$jobType])) {
                throw new RuntimeException(
                    'No handler registered for job type: ' . $jobType
                );
            }

            $result = call_user_func(
                $this->handlers[$jobType],
                isset($job['payload']) ? $job['payload'] : array(),
                $job
            );

            if (!is_array($result)) {
                $result = array('result' => $result);
            }

            $completed = $this->queue->complete($jobId, (string)($job['lock_token'] ?? ''), $result);

            if (!$completed) {
                throw new RuntimeException(
                    'Could not mark job as completed.'
                );
            }

            return array(
                'status' => 'success',
                'job_id' => $jobId,
                'result' => $result
            );

        } catch (Throwable $e) {
            $this->queue->fail($jobId, (string)($job['lock_token'] ?? ''), $e->getMessage());

            if (strpos($e->getMessage(), 'AI_CONNECTION_UNAVAILABLE:') === 0) {
                $attempt = max(1, (int)($job['attempts'] ?? 1));
                $retryDelays = [2, 4, 8, 15];
                $retryAfterSeconds = $retryDelays[min($attempt - 1, count($retryDelays) - 1)];
                return array(
                    'status' => 'retry_scheduled',
                    'job_id' => $jobId,
                    'retry_after_seconds' => $retryAfterSeconds,
                    'message' => 'اتصال هوش مصنوعی موقتاً برقرار نیست؛ کار بدون ثبت خروجی ناقص در صف باقی ماند و دوباره تلاش می‌شود.'
                );
            }

            return array(
                'status' => 'error',
                'job_id' => $jobId,
                'message' => $e->getMessage()
            );
        }
    }
}

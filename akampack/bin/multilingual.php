<?php
declare(strict_types=1);

/*
 * Backward-compatible entry point.
 * All multilingual queue execution must pass through the canonical worker,
 * which enforces PHP requirements and a process-wide filesystem lock.
 */
require __DIR__ . '/multilingual-worker.php';

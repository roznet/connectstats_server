# Queue System

## Overview

The server uses a database-backed queue system to process tasks asynchronously. This decouples webhook reception from processing, ensuring:
- Fast webhook responses to Garmin
- Reliable task execution with retry capability
- Scalable processing across multiple workers

## Architecture

```
┌─────────────┐     ┌─────────────┐     ┌─────────────┐
│  Webhook    │────▶│   Queue     │────▶│  Processor  │
│  Receiver   │     │   Table     │     │   (cron)    │
└─────────────┘     └─────────────┘     └─────────────┘
                          │                    │
                          │                    ▼
                          │            ┌─────────────┐
                          │            │  Execute    │
                          │            │  PHP Script │
                          │            └─────────────┘
                          │                    │
                          └────────────────────┘
                                 (status update)
```

## Database Schema

### tasks Table

```sql
CREATE TABLE tasks (
    task_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    queue_id BIGINT(20) UNSIGNED DEFAULT NULL, -- Processor ID (for locking)
    task_command VARCHAR(512),     -- Command to execute (e.g., 'php runactivities.php 123')
    task_cwd VARCHAR(128),         -- Current working directory for task execution
    exec_status INT UNSIGNED,      -- Exit status of the executed command
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    started_ts DATETIME,
    finished_ts DATETIME,
    not_before_ts DATETIME         -- Delay execution until this timestamp
);
```

### queues Table

Tracks active processors for heartbeat monitoring (formerly `queue_processor`).

```sql
CREATE TABLE queues (
    queue_id BIGINT(20) AUTO_INCREMENT PRIMARY KEY,
    queue_index BIGINT(20) UNSIGNED DEFAULT NULL, -- Index of the queue process (0 to N-1)
    queue_pid BIGINT(20) UNSIGNED DEFAULT NULL,   -- OS Process ID
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    heartbeat_ts DATETIME,         -- Last time processor checked in
    status VARCHAR(16),            -- 'running', 'stop' or 'dead:*', see Worker states
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
```

## Queue Class

Location: `api/queue.php`

### Key Methods

```php
class Queue {
    // Initialize queue connection
    function __construct($config);

    // Add task to queue
    function add_task($command, $cwd, $not_before = null);

    // Run the queue processor loop for a specific queue_id
    function run(int $queue_id);

    // Finds one task, executes it, and updates its status
    // Combines logic for next_task, process_task, complete_task, fail_task
    function run_one_task(int $queue_index);
    
    // Manage queue processes (start, stop, kill, list, clean)
    function start_queues();
    function stop_queues();
    function kill_queues();
    function list_queues();
    function clean_tasks_and_queues();
}
```

### Adding Tasks

```php
$queue = new Queue($api_config);

// Immediate execution
$queue->add_task('php runactivities.php 123', '/path/to/cwd');

// Delayed execution
$queue->add_task('php runfitfiles.php 456', '/path/to/cwd', time() + 60);
```

## Task Types

| Type | Script | Purpose |
|------|--------|---------|
| activities | runactivities.php | Process activity webhook |
| fitfiles | runfitfiles.php | Process file webhook |
| callback | runcallback.php | Download FIT file |
| fitextract | runfitextract.php | Extract FIT session data |
| backfill | runbackfill.php | Send one Garmin backfill window, paced (backfill.md) |
| history | mcp_history.php | FIT history of a user who connected an AI client ([mcp-auth](mcp-auth.md)) |
| efforts | efforts_history.php --run | Best efforts of the last 12 months for the app: not per user, 20 s for the first in line ([best-efforts](best-efforts.md), "The job") |
| maintenance | maintenance.php | Database cleanup (e.g. from /api/garmin/maintenance.php) |
| notification | activity.php / push.php | Send push notifications (from /api/notifications/) |

## Task Scripts

### runactivities.php

Processes activity cache entries:

```php
include_once('../shared.php');

$process = new GarminProcess();
$process->ensure_commandline($argv);

if (isset($argv[1])) {
    $cache_id = intval($argv[1]);
    $process->process('activities', $cache_id, $required);
}
```

### runfitfiles.php

Processes FIT file cache entries:

```php
$process->process('fitfiles', $cache_id, $required);
// After processing, queues callback task for download
```

### runcallback.php

Downloads FIT file from Garmin's callback URL:

```php
$process->file_callback_one($file_id);
// After download, queues fitextract task
```

### runfitextract.php

Extracts session data from FIT file:

```php
$process->fit_extract($file_id, $data_mesgs);
// Also triggers weather query
```

## Queue Processor

Location: `api/queue/runqueue.php`

The queue processor runs as a background daemon (typically via cron). The `runqueue.php` script calls `Queue::run()`:

```php
$queue = new Queue($api_config);
$queue->run($queue_id); // Loops infinitely, processing tasks
```

### Who Starts the Workers

- **Autostart (default, old droplet):** `GarminProcess::exec()` adds the task and then, at most every 5 s, runs `queuectl.php start` in the background. The workers end up as children of the Apache process that handled the request. No cron entry is needed.
- **Dedicated owner (`'queue_autostart' => false`, Docker):** web requests only add tasks. The `worker` container runs `queuectl.php start` every `QUEUE_CHECK_INTERVAL` seconds and, on SIGTERM, runs `queuectl.php stop` and waits for the workers to exit (see `docker/worker/entrypoint.sh`).

Liveness is checked with `ps ax` against `queues.queue_pid`, so `queuectl.php` has to run in the same PID namespace (container) as the workers.

### Worker States (`queues.status`)

| Status | Set by | Meaning |
|---|---|---|
| `pending` | `start` | Row created, worker not up yet |
| `running` | the worker, `start` | Working, or waiting for the database |
| `stop` | `queuectl stop` | A live worker is asked to exit after its current task |
| `dead:stopped` | the worker | It exited because of `stop` |
| `dead:gone` | `stop`, `start` | It has no process in this container: nothing to wait for |
| `dead:timeout` | `start` | Heartbeat older than `queue_timeout`: killed if it has a process |
| `dead:killed` | `queuectl kill` | |
| `dead:concurrent` | the worker | Another worker has the same index |

- **`start` and `stop` only wait for a process that exists.** After a container is recreated, rows can still say `running` or `stop` with PIDs of the previous one. `start` restarts those queues at once. It used to wait for their heartbeat to time out, one queue after the other (2026-12-21: 5 minutes without workers).
- **A PID to kill comes from `ps`, never from `queues.queue_pid`.** `kill_queue()` is the only place that kills, and only a process that is `php runqueue.php <queue_id>` right now. The stored PID can be from a previous container and be any process in this one (supercronic, another worker). Storing the container's hostname next to it was considered: it needs a schema change and adds nothing to the `ps` check.
- **A worker exits when its row is missing or says `dead:*`.** `queuectl` run in another container can't see the workers and marks them dead. Without this they would keep taking tasks next to their replacements.

### Database Outage

A failed query throws `QueueDatabaseError`, so it isn't mistaken for "no row" (which used to be a `TypeError` that killed every worker). The worker logs `database failed` once, then reconnects every `queue_sleep` seconds, takes no task meanwhile, and logs `database back after N secs`. After 3 × `queue_timeout` (270 s) it exits and the next `queuectl start` that reaches the database replaces it.

- **A task running when the database goes away** ends normally as far as the queue goes, and the worker waits for the database to record its end. Otherwise the task stays pending for this worker (see Task Selection) and runs again with the next one. The task's own queries do fail: it is then recorded as failed and not retried, as before.
- **After an outage longer than `queue_timeout`** the heartbeats are stale until the workers reconnect. A `start` in those few seconds kills and restarts them, which can run again a task whose end wasn't recorded yet.
- **A worker that starts during an outage** doesn't wait: only the main loop does. It logs the error and exits, and the next `queuectl start` (every 60 s) replaces it.
- **SIGTERM during an outage**: `queuectl stop` exits non-zero when it can't record the stop, and the worker entrypoint asks again until it can. If the database doesn't come back, the container ends with Docker's `stop_grace_period` (120 s).

### Task Selection (`run_one_task`)

Each worker takes the tasks with `MOD(task_id, queue_count) = queue_index`, unfinished and due (`not_before_ts` empty or past), oldest `ts` first. After its first task it only looks at `task_id > last_task_id`, so a task it left half-run is not run again. When nothing newer is waiting, it also takes a due task that was never started (`started_ts IS NULL`), whatever its id: a delayed task (`not_before_ts`, e.g. the notification fallback 10 minutes after the summary) has an id below `last_task_id` by the time it is due. Without that second query, delayed tasks only ran after a worker restart (seen on prod 2026-12-10, the day the notification fallback shipped).

## Task Lifecycle

```
┌──────────┐
│ pending  │◀─────────────────────────┐
└────┬─────┘                          │
     │ run_one_task()                 │ (if failed and retry logic implemented)
     ▼                                │
┌──────────┐                          │
│ running  │──────────────────────────┤
└────┬─────┘                          │
     │                                │
     ├────────────┐                   │
     ▼            ▼                   │
┌──────────┐ ┌──────────┐            │
│completed │ │  failed  │─────────────┘
└──────────┘ └──────────┘
```

## Configuration

Queue uses a separate database (optional but recommended):

```php
$api_config = array(
    // Main database
    'database' => 'connectstats_db',

    // Queue database (can be same as main)
    'db_queue' => 'connectstats_queue',

    // Same connection credentials
    'db_host' => 'localhost',
    'db_username' => 'user',
    'db_password' => 'pass',
);
```

## Task Chaining

Tasks can queue follow-up tasks:

```
cache_activities received
         │
         ▼
runactivities.php (task 1)
         │
         │ (if FIT file available)
         ▼
runcallback.php (task 2)
         │
         ▼
runfitextract.php (task 3)
         │
         │ (if weather enabled)
         ▼
weather query (inline in fitextract)
```

## Error Handling

### Task Failure

When a task fails:
1. `exec_status` is updated in the `tasks` table.
2. Detailed error messages are typically found in the task's individual log file.

### Task Timeout

A task is stopped after `queue_task_timeout` seconds (default and maximum `queue_timeout` - 30), with its child processes, by coreutils `timeout`. It is then finished like any failed task: `exec_status` 124 (or 137 if it had to be killed), an `ERROR` line in its log, and no retry.

Why: the worker doesn't update its heartbeat while a task runs. Without the limit, a task longer than `queue_timeout` got the worker killed, but not the task's own processes: it was run a second time in parallel, then never marked finished, because a worker only looks at `task_id > last_task_id`. It stayed as the oldest pending task and made `/api/status/health` fail (2026-12-02: a FIT file with 416k records, 10 minutes in `runfitextract.php`).

Without `timeout` (macOS) there is no limit.

### Retry Logic

Manual retry:
```bash
# Re-queue a failed task (via api/queue/queuectl.php)
php queuectl.php add "php runactivities.php {cache_id}"
```

Automatic retry (not currently implemented but could be added):
```php
// Logic would be within Queue::run_one_task or the task script itself
// if ($exec_status !== 0 && $task['retry_count'] < 3) {
//     $this->add_task($task['task_command'], $task['task_cwd'], time() + 300);
// }
```

## Monitoring

### Check Queue Status

```sql
-- Pending tasks
SELECT task_command, COUNT(*)
FROM tasks WHERE finished_ts IS NULL AND started_ts IS NULL AND not_before_ts <= NOW()
GROUP BY task_command;

-- Failed tasks
SELECT task_id, task_command, started_ts, finished_ts, exec_status
FROM tasks WHERE exec_status != 0
ORDER BY finished_ts DESC LIMIT 10;

-- Long-running tasks
SELECT t.task_id, t.task_command, t.started_ts,
       TIMEDIFF(NOW(), t.started_ts) AS runtime, q.queue_pid AS processor_pid
FROM tasks t
LEFT JOIN queues q ON t.queue_id = q.queue_id
WHERE t.finished_ts IS NULL AND t.started_ts IS NOT NULL
  AND TIMEDIFF(NOW(), t.started_ts) > '00:05:00'; -- Adjust timeout as needed
```

### Queue Control Script

`api/queue/queuectl.php`:
- View queue status (`list`)
- Stop running processors gracefully (`stop`)
- Kill running processors (`kill`)
- Clean up old tasks/queues (`clean`)
- Add new tasks (`add`)
- View running processes (`ps`)

## Performance Considerations

1. **Separate database**: Prevents queue operations from blocking main API
2. **Indexing**: Index on relevant fields (`finished_ts`, `started_ts`, `not_before_ts`, `queue_id`) for efficient polling
3. **Task distribution**: Tasks are distributed among `N` queues using `MOD(task_id, N) = queue_index`.
4. **Multiple processors**: Can run multiple processor instances (`$queue_count` in config).

## Task Execution

Tasks are executed as separate PHP processes:

```php
function run_one_task($queue_index) {
    // ... (logic to find and lock task)
    $command = $task_row['task_command'];
    $cwd = $task_row['task_cwd'];

    // Execute the command
    chdir($cwd);
    exec("$command > $log_file 2>&1", $output, $status);
    // ... (update task status)
}
```

This isolation ensures:
- Memory is released between tasks
- Crashes don't affect the processor
- Logs are captured per-task (in `log/YYYYMMDD/task_{task_id}.log`)

Task scripts run verbose, so their logs hold the SQL they execute (`EXECUTE:` lines). The
logs are deleted after 15 days (`docker/worker/crontab`). Values of token columns
(`sql_helper::$secret_columns`: OAuth 1.0 token and secret, `server_token_hash`, OAuth 2.0
tokens) are printed as `'***'` by `sql_helper::redact()`, which every `sql_helper` and
`GarminProcess` log line goes through. Queries that bind values as parameters never log them.

# Demo — Queue + HTTP_Server_CLI

Enqueue background jobs from HTTP routes and process them in a separate worker process.
The request returns **instantly**; the slow work (here, "sending an email") runs later in
`bootgly project Demo/Queue-HTTP_Server_CLI queue run emails`.

```
HTTP request ──► route handler ──► Queues::dispatch(SendEmail, payload) ──► (responds now)
                                                │
                       projects/Demo/Queue-HTTP_Server_CLI/storage/queues/emails
                                                │
  bootgly project Demo/Queue-HTTP_Server_CLI queue run emails
                                                └─► SendEmail->handle()
                                                          │
                         projects/Demo/Queue-HTTP_Server_CLI/storage/queue-demo.log
```

## Files

| File | Role |
|---|---|
| `Queue-HTTP_Server_CLI.Project.php` | boots `HTTP_Server_CLI`, registers the router, configures the queue (`Queues::boot`) |
| `router/Queue.SAPI.php` | routes — `/email/:to` enqueues a job and responds immediately (or `503` JSON when enqueue fails) |
| `SendEmail.php` | the `Queues\Handler` that runs in the worker (logs proof of work) |
| `queues.php` | worker config + **handler loading** (the worker `require`s it) |

## Run it

**1. Start the server** (daemon):

```bash
bootgly project Demo/Queue-HTTP_Server_CLI start  # add -i to run in the foreground
```

**2. Enqueue jobs** over HTTP — each returns at once with a job id:

```bash
curl http://127.0.0.1:8083/email/alice@example.com
curl http://127.0.0.1:8083/email/bob@example.com
curl http://127.0.0.1:8083/queue                  # → {"queue":"emails","ready":2}
```

**3. Process them** with a project-scoped worker (it mounts the project and loads `queues.php`, isolating queue storage under `projects/Demo/Queue-HTTP_Server_CLI/storage/`):

```bash
bootgly project Demo/Queue-HTTP_Server_CLI queue run emails   # Ctrl+C to stop
tail -f projects/Demo/Queue-HTTP_Server_CLI/storage/queue-demo.log
```

**Stop the server:**

```bash
bootgly project Demo/Queue-HTTP_Server_CLI stop
```

## Notes

- **Project-local storage vs global PIDs.** Mounted projects store queue files and logs under `projects/Demo/Queue-HTTP_Server_CLI/storage/` (`queues/emails/`, `queue-demo.log`). Process tracking (`pids/`) stays global in `storage/pids/` at the kit root.
- **Why a separate process?** The HTTP route only **enqueues** (a quick local write) and replies immediately — it never blocks the event loop. The blocking part runs in `queue run`, which claims each job atomically so it is not processed twice.
- **Ordering guarantee.** Strict FIFO ordering holds only with a **single worker** (`--workers=1`, the default) and no retries/requeues. With multiple workers (`--workers=N`), jobs are claimed concurrently and completion order is not guaranteed; delayed or retried jobs also move behind later ready jobs.
- **Handler loading.** The worker process does not boot the web project, so it cannot autoload `Demo\Queue_HTTP_Server_CLI\SendEmail`. `queues.php` `require`s it — `bootgly project Demo/Queue-HTTP_Server_CLI queue run emails` resolves `queues.php` directly from the project directory.
- **Switch to Redis** for cross-host workers: set `'driver' => 'redis'` (plus `host`/`port`) in both `Queues::boot([...])` (the project) and `queues.php` (the worker).
- See the **[Queues guide](https://docs.bootgly.com/guide/queues/overview/)** for the full API.

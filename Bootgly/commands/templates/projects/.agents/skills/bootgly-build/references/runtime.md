# Runtime, isolation and operations

Shared runtime guarantees and operational defaults for any project under `projects/<Name>/`.
Use `Bootgly\ABI\Context::locate(...)` instead of hardcoding `BOOTGLY_STORAGE_DIR` so every
subsystem stays isolated to its own project.

## 1. Per-project storage layout

- Mounted projects store runtime data inside `projects/<Name>/storage/` (`logs/`, `cache/`,
  `queues/`, `schedule/`, `sessions/`, `temp/`, `files/`) by default. When `BOOTGLY_STORAGE_DIR`
  is explicitly set in the process environment, mounted projects honor it under
  `<BOOTGLY_STORAGE_DIR>/projects/<slug>/` (with the same safety checks on the chosen root).
- Add `/storage/` to the project's `.gitignore` so runtime files are never committed.
- Process tracking (`pids/`) remains global in `storage/pids/` at the kit root so `show`, `stop`,
  and process discovery stay unified across projects.
- Unmounted kit-level commands continue to use `BOOTGLY_STORAGE_DIR`.

## 2. Sessions and cookies per mounted project

- `Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session::resolve()` derives the default session cookie
  name per mounted project as `PHPSID_<hash8>` so sibling projects on the same host never overwrite
  or leak each other's session cookies.
- Override `Session::$name` explicitly only when two apps intentionally share a session cookie.
- For multi-host SQL session storage, scaffold the table with `migrate create <name> --template=sessions`
  and configure `Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler::$class` to
  `Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Database` (with a database config array
  or `Bootgly\ADI\Databases\SQL\Config`, never an `SQL` facade). The handler opens its own isolated
  lazy primary-only connection inside each worker (never pre-fork), supports optional AEAD sealing via
  `secret` or `secret_path`, and blocks the worker for one short DB round trip per call.
- Session payloads accept only scalars, `null`, and arrays (depth <= 64, nodes <= 10,000, no object/enum/resource
  or reference graphs); `Session::save()` throws `InvalidArgumentException` on invalid values. Numeric-string
  root keys (e.g. `$Session->set('123', 2)`) round-trip intact.

## 3. Startup readiness and service restarts

- `Bootgly\ACI\Process\Waiter` probes upstream dependency endpoints (TCP, Unix domain sockets, or custom boolean probes) with exponential backoff before booting a project or worker.
- Project lifecycle commands accept `--wait`, `--wait-timeout`, and `--no-wait` to control readiness
  waiting when starting services.
- Generated systemd units use `Restart=always` so crashed servers and queue/schedule workers come
  back automatically.

## 4. Sub-minute schedules

- `Bootgly\ACI\Schedule\Cron` accepts 6-field expressions (`s m h dom mon dow`) in addition to
  standard 5-field expressions (`m h dom mon dow`).
- `Bootgly\ACI\Schedule\Frequencies::Secondly` schedules second-level jobs, and time-of-day `$at`
  accepts `HH:MM:SS` precision alongside `HH:MM`.

## 5. Rate limiting

- Register `Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit` at **boot time** (before
  forking workers), never lazily inside a worker route closure.
- The default shared-memory backend coordinates workers on one host only. Configure a Redis cache
  backend when enforcing shared limits across multiple hosts.

## 6. Fail-loud queues and mail dispatch

- `Bootgly\WPI\Queues::dispatch()` and `Bootgly\WPI\Services\Mail::dispatch()` lazily create a
  default `Messenger` when unbooted, and throw `RuntimeException` when `enqueue()`/`push()` returns
  `false` or when `Bootgly\ACI\Queues\Drivers\File::prepare()` fails to create the queue directory.
- Boot the messenger during project startup so custom queue or SMTP settings are active before the
  first request, and catch `RuntimeException` in routes that should map enqueue failures to HTTP
  `503`.
- Strict queue FIFO ordering holds only with a single worker (`--workers=1`) and no retries or
  requeues; concurrent workers claim jobs atomically without guaranteeing completion order.

## 7. Multi-user directory permissions and POSIX ACLs

- Non-sticky group-writable ancestors are refused by project-storage validation because any group
  member could unlink or replace another user's entries. Set the sticky bit on shared group-writable
  ancestors: `chmod +t <dir>` (mode `1775`).
- Permissive default POSIX ACLs (`setfacl -d`) override `umask(0077)` during file creation — which
  is why Bootgly explicitly clamps sensitive newly created files to `0600`. Any default ACL placed
  on shared directories must explicitly avoid granting read or write access to unrelated users or
  groups.

# Testing guidelines

## The test framework

- **MUST** — Tests use the Bootgly test framework only: `bootgly test` never runs a PHPUnit or Pest
  test. The scaffolded `tests/example/` suite is the template.
- **SHOULD** — Every behaviour you add or change gets a test case: console commands, public model and
  service methods, controller logic.
- **RECOMMEND** — Route (HTTP) tests return a `Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test`
  (`request` / `response` / `test`) and need a suite that boots the server in test mode — copy the
  reference the platform's build skill names. If the change needs less, test the logic behind the
  route, then take the running-server step below.

## Running tests

- **MUST** — The scope follows the directory you run from: inside `projects/<Name>/` that project,
  inside `projects/` every registered project. At the kit root a headless run does nothing.
  Framework suites run from anywhere with `--bootgly`, `--console` or `--web`.
- **SHOULD** — Run as an agent — `AI_AGENT=1 php ../../bootgly test` from a project — for a JSON report.
  Any non-empty value, `0` included, means agent. Read `result` and `failures`, not only the totals.
- **SHOULD** — Target what you fix: `bootgly test <suite> <case>` (1-based), with
  `--fail-fast` while hunting, then run the full project.
- **MUST** — Track a flaky test as a defect, even when `--retry=N` passed it. `new Test(…, retry: N)`
  repeats one such case: name the issue in a comment beside it; remove both with the fix.
- **RECOMMEND** — If the project uses PHPStan, keep it clean.

## Definition of done

- **SHOULD** — Before you call a change done, from its project:
  1. `bootgly lint check --fix`, then `bootgly lint check` clean — or each deviation recorded as an exemption with its reason;
  2. `AI_AGENT=1 bootgly test` green;
  3. for a WPI project: `project <Name> show` first — if it is running, ask the user before touching it;
     otherwise start a throwaway instance on a free port (`PORT=18080 bootgly project <Name> start`),
     request what you changed, and stop only that instance — the port its start banner printed
     (`project <Name> stop 18080`).

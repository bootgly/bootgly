# Architecture principles

Bootgly serves two platforms from one core through two interfaces: **CLI** (Command Line Interface)
gives rise to the **Console** platform and **WPI** (Web Programming Interface) to the **Web**
platform — HTTP servers. A project picks its interface with
`projects create <Name> --interfaces=CLI|WPI`; the optional `Console/` and `Web/` platform packages add
opinionated extras on top.

## Consumer boundary

- **MUST** — Use the framework through its public API only. Its layers are yours to call, in any
  combination: `Bootgly\ABI` (templates, file I/O, cache), `Bootgly\ACI` (tests, logs, events),
  `Bootgly\ADI` (SQL, ORM, migrations), `Bootgly\API` (projects, configuration), `Bootgly\CLI`
  (commands, terminal UI), `Bootgly\WPI` (HTTP server, router).
- **MUST** — Never modify `Bootgly/`, `Console/` or `Web/`: they are pinned, read-only submodules.
  Never copy framework internals into a project, and never shadow a `Bootgly\`, `Console\` or `Web\`
  class (a successor in `<Name>\<Workable>\Bootgly\` does not: see *Extensibility*). All code,
  configuration and notes live under `projects/<Name>/`.
- **MUST** — A project's path in `projects/` never starts with a reserved segment: `Bootgly`, `Console`,
  `Web`, `AI`, `Data`, `Desktop`, `Embedded`, `Graphics`, `Mobile`.
- **MUST** — A project that uses a platform package needs it initialized — a fresh kit sets both up;
  otherwise pass `--platform=console|web` to `projects create`: `Console\` and `Web\` classes do not
  exist in a kit booted without them.
- **RECOMMEND** — Inside the project, dependencies flow one way: routes and commands → controllers →
  models and services. Domain code never takes `Request`, `Response` or terminal objects, so the same
  code runs from a route, a command, `schedule.php` and a test.

## One way per concern

- **MUST** — Where the kit's tooling depends on it, use the Bootgly component and nothing else: the
  test framework, the project autoloader, the HTTP server and its router, the `<Name>.Project.php` entry.
- **SHOULD** — For every other concern Bootgly covers (configuration, logging, events, validation,
  templates, databases and migrations, queues, scheduling, cache, mail), use the native component.
  Ask the user before adding a package that competes with one.
- **SHOULD** — Keep one way per concern in your own code: no aliases, no duplicate wrappers of a
  framework API.

## Dependencies

- **MUST** — Composer is per project (`projects/<Name>/composer.json` + `vendor/`) and is yours for
  domain dependencies. Never `composer require` the framework: the kit pins it as the `Bootgly/`
  submodule, and a vendored copy only misleads.
- **RECOMMEND** — Keep each third-party library behind a class of your own, so the library never
  shapes the application.

## Efficiency

- **SHOULD** — No trivial wrappers: expose stored state as a property, not through a method that only
  returns it.
- **RECOMMEND** — Expose state in this order: an asymmetric-visibility property
  (`public private(set)`), then a property hook for computed, aliased or lazy state (a get-only hook
  is plain `public`; a lazy hook storing into its property is `public private(set)`), then a method —
  only when real behaviour exists.
- **RECOMMEND** — Prefer the simplest, lowest-overhead design at equal clarity; never trade clarity,
  security or a framework contract for speed.

## Modular decomposition

- **SHOULD** — Decompose complex or large features into coherent classes instead of growing monoliths.
- **SHOULD** — Extract reusable or backend-agnostic parts to a higher-reach module under
  `projects/<Name>/` (an earlier domain layer or alphabetically earlier sibling), preserving one-way
  dependencies and alphabetical order.
- **SHOULD** — Nest entity-specific parts inside `<Entity>/<Part>.php` beside `<Entity>.php`, never
  depending back on `<Entity>` and keeping alphabetical order among siblings.
- **RECOMMEND** — Preserve efficiency: avoid unnecessary wrappers, allocations or per-item indirection
  on hot paths — keep hot-path state and dispatch direct on the orchestrator, using asymmetric
  visibility or hooks for lightweight reads.

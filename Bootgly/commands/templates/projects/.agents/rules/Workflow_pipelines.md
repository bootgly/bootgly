# Workflow pipelines

## Think before coding

- **SHOULD** — State your assumptions; when a request allows several readings (CLI or WPI? which
  database?), present them instead of picking one; say when a simpler approach exists; stop and ask when
  something is unclear.
- **SHOULD** — Ask every question (decision, clarification, confirmation, next step) through your
  harness's question tool (when available), never as prose ending a reply. **MUST** — ask it before
  applying a rule nobody wrote.
- **MUST** — Inherit exact model and effort on every new session or subsession (subagent, workflow,
  worker) unless the user asks otherwise or a tool defines a specialized default: pass `inherit`
  when supported; otherwise pass the current session's exact model+effort ID (and verify), or ask
  via the question tool if unresolvable. A session is one conversation with its own context (a
  thread, in some harnesses); a subagent belongs to the session that started it.
- **SHOULD** — Search before inventing, in order: CLI scaffolders; shipped examples in `projects/`;
  docs (Markdown at `<page>/overview.md`, e.g. https://docs.bootgly.com/guide/database-migrations/overview.md,
  https://docs.bootgly.com/llms.txt, or MCP https://docs.bootgly.com/mcp); pinned source under
  `Bootgly/` (`Console/`, `Web/`).
- **MUST** — Never guess a Bootgly signature, named argument, enum case or configuration key. The kit
  pins one release and the documentation describes the latest: when they disagree, the pinned source wins.
- **RECOMMEND** — Split multi-step work into steps you can verify one by one (config → migration →
  model → routes → tests); a step is done when its checks pass.
- **SHOULD** — Whenever a plan exists, create a tracking artifact (or a dedicated tracking file when
  the harness has no artifacts) split into Phases, keep it updated as work advances, and mark a
  Phase `✅` only after it is done and verified.

## Operating the kit

- **SHOULD** — Start your agent in the kit root, in `projects/`, or inside a booted `projects/<Name>/`
  (which carries its own `AGENTS.md` and `.agents/`). If you open a parent folder above the kit,
  reference `<kit>/AGENTS.md` from that folder's own `AGENTS.md`.
- **MUST** — The kit is a delivery vehicle: never commit, stage, push or discard anything in its own
  repository or its submodules (the project repositories under `projects/` are yours to work in).
  Read-only git (`status`, `log`, `diff`) is fine anywhere. When a `bootgly kit …` message asks for a git
  action, let the user choose.
- **MUST** — A project created from scratch is its own git repository; a `--from` copy, a shipped
  example and a `--no-git` project are not until `project <Name> boot`. Before any git write, check that
  `git rev-parse --show-toplevel` prints the project directory; anything else (the kit root, a parent
  repository, an error) — stop and ask.
- **MUST** — Update the kit only with `bootgly kit upgrade` or `kit downgrade` — never `git pull`, never
  `git submodule update --remote`.
- **MUST** — Never edit `projects/Bootgly.projects.php`, `projects/AGENTS.md`, `.agents/rules/` or the
  `bootgly-*` skills in `.agents/skills/` (at the kit root, in `projects/` or in `projects/<Name>/.agents/`)
  — `bootgly kit boot` rewrites them (the `bootgly-` prefix is reserved); never edit the kit's own
  `AGENTS.md` — a changed tracked file blocks the next `kit upgrade`.
- **MUST** — Never let a harness-specific, `*.local.md` or `*.override.md` instruction file (nor `/init`)
  shadow `AGENTS.md` in the kit root, `projects/` or a project: open any such file by instructing the
  agent to read and follow `AGENTS.md` in that directory first if it is not already in context.
- **MUST** — Run the kit's own launcher: `bootgly` when the global wrapper is installed, otherwise
  `php ../bootgly` from `projects/` and `php ../../bootgly` from `projects/<Name>/` (one more `../` per
  nested segment). In the `bootgly/bootgly.kit` image: `docker exec -w /bootgly/projects/<Name> <container> bootgly …`.
- **MUST** — Pass the same `BOOTGLY_STORAGE_DIR` to `show`/`logs`/`stop` (`sudo` drops it; use
  `env BOOTGLY_STORAGE_DIR=…`, `docker exec -e`, or systemd `Environment=`): `pids/` stays in
  `storage/pids/`, while mounted projects default to `projects/<Name>/storage/` and honor an
  explicit env `BOOTGLY_STORAGE_DIR` under `<BOOTGLY_STORAGE_DIR>/projects/<slug>/`.
- **MUST** — Never leave a defect you found only in chat or a note: fix it in the change, or record it,
  reproduced, where the project tracks its issues (ask where when it has none) — a documented caveat
  does not close it. Found a framework or host-language/runtime bug, vulnerability or missing feature
  (e.g., PHP)? Work around it in the project and draft an upstream-ready report (minimal standalone
  reproducer, runtime version, expected vs observed) for the user — never file it upstream yourself.

## Secrets and commits

- **MUST** — Never hard-code credentials: bind them to environment keys with `Config`
  (`->bind(key: 'DB_PASSWORD', default: '')`), and never commit a `configs/**/.env` file.
- **MUST** — Keep secrets out of dumps and traces: a class storing one uses the `Redactable` trait
  with `#[Secret]` on that property; a parameter carrying one (resolver closures too) takes
  `#[SensitiveParameter]`; show or log a credential-bearing URL only through `URI::redact()`.
- **RECOMMEND** — Adversarially review significant/sensitive changes before committing: ask via the
  question tool for mode (multi-agent workflow for broad/sensitive diffs, or single reviewer) and
  scope per round, model and effort once per session (default `inherit`); validate findings and loop
  until zero non-test `critical`/`high` (test-only ones get fixed without a new round). Every 5
  rounds, if `critical`/`high` stalls in one file/mechanism, pause and ask: clean refactor, surgical
  fix, or (if a host/PHP limit) workaround + upstream draft.
- **SHOULD** — Commit only when asked; an approval covers that commit only; never push unless asked.
- **RECOMMEND** — Follow the project's commit convention; with none, use Conventional Commits
  (`feat(cart): add item quantities`). Never add a `Co-Authored-By` trailer to commit messages.
- **RECOMMEND** — Document the public API of reusable classes with PHPDoc, array shapes included.

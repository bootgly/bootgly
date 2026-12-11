# Bootgly project — agent guide

This application runs inside a Bootgly Kit. Before writing, reviewing or answering questions about code
here, read the Bootgly rules kept in `.agents/rules/` (managed by `bootgly kit boot --agents` and
gitignored by this project — do not edit them; add your project-specific rules below in this file):

- `.agents/rules/Architecture_principles.md`
- `.agents/rules/Coding_styles.md`
- `.agents/rules/Extensibility.md`
- `.agents/rules/Naming_conventions.md`
- `.agents/rules/Organizational_structures.md`
- `.agents/rules/Testing_guidelines.md`
- `.agents/rules/Workflow_pipelines.md`

Step-by-step recipes — the `bootgly-*` skills — live in `.agents/skills/`.

## Running Bootgly commands

- Local kit checkout: `bootgly …` (when installed globally), otherwise `php ../../bootgly …` from
  `projects/<Name>/` (add one more `../` per nested segment).
- Docker host (`bootgly/bootgly.kit` volume mount, where the framework lives inside the container):
  `docker exec -w /bootgly/projects/<Name> <container> bootgly …`.

## Local overrides

Keep machine-local overrides in a gitignored `*.local.md` or `*.override.md` file (or a harness-specific
file), opening it by instructing the agent to read and follow `AGENTS.md` in this directory first if it
is not already in context.

@.agents/rules/Architecture_principles.md
@.agents/rules/Coding_styles.md
@.agents/rules/Extensibility.md
@.agents/rules/Naming_conventions.md
@.agents/rules/Organizational_structures.md
@.agents/rules/Testing_guidelines.md
@.agents/rules/Workflow_pipelines.md

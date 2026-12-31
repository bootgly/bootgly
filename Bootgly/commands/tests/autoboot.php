<?php

namespace Bootgly\commands;

use Bootgly\ACI\Tests\Suite;

return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      '1.1-project-execute',
      '1.2-project-option-guard',
      // ! Appended last so earlier case indexes stay stable.
      '1.3-project-metadata-guard',
      '1.4-project-transfer-guard',
      '1.5-project-refresh',
      '1.6-project-wizard-name',
      '1.7-project-platform-release',
      '1.8-project-track',
      '1.9-project-import-clone',
      '1.10-project-stock',
      '1.11-project-wizard-mode',
      '2.1-setup-wrapper',
      '2.2-setup-wrapper-root-boundary',
      '2.3-setup-privilege-delegation',
      // # logs command (backlog + file follow)
      '3.1-logs-backlog',
      '3.2-logs-follow-files',
      // # console-project registry identity (start registers, TUI adopts)
      '4.1-project-start-cli-state',
      // # logs live lane (project scope delegation + instance tiebreaker)
      '4.2-project-logs-scope',
      '4.3-logs-instances',
      // # project-scoped schedule (mount + delegate — no server started)
      '5.1-project-schedule',
      // # record instance stamp of a bare TUI (appended last — earlier indexes stay stable)
      '4.4-tui-instance-stamp',
      '6.1-projects-show',
      '6.2-projects-list',
      '6.3-projects-show-fit',
      '7.1-project-startup',
      // # kit upgrade / downgrade (fixture kits under the temp dir)
      '8.1-kit-list',
      '8.2-kit-move',
      '8.3-kit-guards',
      '8.4-kit-template',
      '8.5-kit-running',
      '8.6-kit-swap-purity',
      '8.7-kit-partial',
      '8.8-kit-boot',
      '8.9-kit-container',
      // # a refused create never bootstraps the kit (appended last — earlier
      //   indexes stay stable)
      '1.12-project-refusal-purity',
      // # project stop/restart reporting over tombstones and unverifiable state
      '9.1-project-stop-report',
      // # lint submodules (fixable vs check-only) through the launcher
      '10.1-lint-submodules',
      // # v1.0.1 hotfix: version flag, verb help, runtime identity, tips, grant, first byte
      '11.1-version-flag',
      '11.2-project-verb-help',
      '11.3-wpi-stub-runtime-user',
      '11.4-tips-launcher',
      '11.5-kit-grant-noop',
      '11.6-server-first-byte',
      // # lint in a kit: paths follow the cwd, pinned trees are never fixed
      '10.2-lint-kit-scope',
      '10.3-lint-pinned-framework',
      // # scaffolds carry no framework license and keep config secrets out
      '11.7-scaffold-attribution',
      // # the agent rules a kit lays down in projects/
      '11.8-kit-agent-rules',
      // # kit boot lays down and refreshes the agent rules; a move re-lays them
      '8.10-kit-agent-rules',
      // # list/info read signatures without running them; symlinked
      //   signatures and hostile metadata stay inert (appended last)
      '6.4-projects-list-inert',
      // # projects import screens its URL and clones without a shell into a
      //   private staging directory; kit screens its releases remote
      '1.13-project-import-url',
      '8.11-kit-remote-screen',
      '8.12-kit-stream-controls',
      '1.14-project-git-stream',
      '11.9-demo-reply-inert',
      '1.15-project-migrate-names',
      // # project stop ends the retirees of a recycling server with its workers
      '9.2-project-stop-retirees',
      // # lint check: bootgly.Lint.php paths, rules, exemptions; deprecated wrappers
      '10.4-lint-check-config',
      // # test benchmark: the report's reproduction command redacts credentials
      '12.1-test-benchmark-command-redact',
      // # lint stub: a project's suite fixtures are excluded at any depth
      '10.5-lint-stub-excludes',
      // # test: a Suite with `JIT: false` runs its cases with the JIT off, then restores it
      '12.2-test-command-suite-jit',
      // # kit: bare upgrade/downgrade keep stable kits on stable releases
      '8.13-kit-prerelease',
      // # 1.5.0: supervised queue CLI controls, ScheduleCommand on Watcher, zero ACI→WPI
      '13.1-queue-command',
      // # kit: project boot requires kit boot ready (host + Docker), physical per-project .agents/
      '8.14-kit-project-boot-guard',
      // # 1.5.0: schedule live reload (SIGUSR2/SIGHUP) and project queue CLI + resilient systemd units
      '5.2-project-schedule-reload',
      '13.2-project-queue-and-startup-units',
      // # 1.5.0: end-to-end two-project kit isolation across all 9 acceptance criteria
      '14.1-multi-project-isolation-e2e',
      // # test: the runners a run starts keep the prepend file and the trace arguments it was given
      '12.3-test-command-settings',
      // # 1.6.0: test --retry=N, a failed suite again, alone — or a case that declares it
      '12.4-test-command-retry',
      '12.5-test-command-retry-processes',
      '12.6-test-command-retry-declared',
      // # 1.6.0: test: a signal to the launcher of an agent's run ends the whole run
      '12.7-test-command-launcher',
      // # 1.6.0: test: a serial run ends what its suites left
      '12.8-test-command-leftovers',
      // # 1.6.0: Phase 9 — queue list over DB/unsupported drivers, migrate/seed fixes & --template generator
      '13.3-queue-list-and-migrate-fixes',
      // # 1.6.0: Phase 11d — lint check extra path refusal (SYN-14/CMD-38), narrowed stale scoping (SYN-13), Rules::Relaxations
      '10.6-lint-relaxations-and-guards',
      // # 1.6.0: SQL lock permission STDERR, honest seed --dry-run, and ScheduleCommand job failure logging
      '13.4-sql-lock-dryrun-and-schedule-failed',
      // # 1.6.0: ScheduleCommand logs exception class, file, and line with redaction/escaping (even on empty message)
      '5.3-schedule-error-context',
      // # 1.7.0: migrate create --template=cache CLI generator
      '13.5-migrate-cache-template',
      // # 1.7.0: project-scoped proto3 schema check & PHP codegen (`project <Name> proto`)
      '15.1-project-proto',
   ]
);

<?php

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;

use Bootgly\ACI\Tests\Suite;

return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // ! PHP 8.5's tracing JIT crashes long-running CLI suites with SIGSEGV
   //   (PHP-7 engine defect): run this suite with the JIT off until fixed
   JIT: false,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      // # Live-log tap hub (IMP-7)
      '1.1-tap-attach',
      '1.2-tap-backpressure',
      '1.3-tap-fork-hygiene',
      '1.4-server-log-command',
      // # The root ownership handoff never follows a link (store/tap)
      '1.5-store-handoff',
      '1.6-store-root-handoff',
      '1.7-store-before-records',
      '1.8-inherit-launcher-hold',
      '1.9-privilege-source-pins',
      // # The Daemon fallback sink yields to a sink registered before start() (LOGS-10)
      '1.10-fallback-yields',
      // # 1.0.x (RH-H3-residual): a worker listener refused by the selector on resume() stays Paused and retries
      '1.11-resume-listener-refusal',
      // # 1.0.x (TCP-14): stats reset restores the declared error shape
      '1.12-stats-reset-shape',
      // # 1.0.x (TCP-24): a refused refork keeps the master and its slot
      '1.13-revive-fork-refusal',
      // # 1.0.x (TCP-24): a slot that keeps dying at boot is reforked after a capped backoff
      '1.14-revive-crash-backoff',
      // # 1.0.x (TCP-29, TCP-30): the Interactive prompt never spins on a non-terminal stdin and survives TAB
      '1.15-console-prompt',
      // # 1.0.x (TCP-24): a Daemon master — STDIN closed at detach — reforks a dead worker
      '1.16-daemon-refork',
      // # 1.0.x (H-HSC-3): one worker memory budget — footprint shares, epoch and memory_limit fit
      '1.17-worker_ledger_shares_fit',
      // # 1.0.x (H-HSC-5): an array begun as a list keeps the table PHP grows and converts it to (Buffers\Table, tally)
      '1.18-buffers_table_fill',
      // # 1.1.x (SESS-4, TEST-14): a root launch prepares cache/ and sessions/ or refuses; the demoted master can signal every worker
      '1.19-root-launch-storage-signals',
      // # 1.1.x (SRV-4): the cache-tree ancestor warning checks where a trusted link leads
      '1.20-ancestor-warning-links',
      // # 1.1.x (v1.1.0 worker recycling): maxRequests/jitter/maxMemory recycle a worker as a reload drain, never a crash
      '1.21-recycle-configs',
      '1.22-recycle-draw-count',
      '1.23-recycle-connections',
      '1.24-recycle-requests',
      // # 1.1.x (v1.1.0 worker recycling): the replacement serves while the old worker drains; boot exits stay crashes
      '1.25-recycle-overlap',
      '1.26-recycle-supervision',
      // # 1.1.x (v1.1.0 worker recycling): one retiree per slot (the gate), a deadline per retiree, no unreachable maxMemory
      '1.27-recycle-bound',
      // # 1.1.x (v1.1.0 worker recycling): a recycle inside a startup barrier is no lost worker
      '1.28-recycle-barrier',
      // # 1.1.x (v1.1.0 worker recycling): a replacement forked while paused boots paused
      '1.29-recycle-paused',
      // # 1.1.x (v1.1.0 worker recycling): beacon reads survive a handler, the WS mailbox follows the slot
      '1.30-recycle-units',
      // # 1.1.x (v1.1.0 worker recycling): a replacement past its limit holds its recycle until its slot's retiree is gone
      '1.31-recycle-gate',
      // # 1.1.x (v1.1.0 worker recycling): a worker forked without its beacon pair never recycles
      '1.32-recycle-beaconless',
      // # 1.3.x: the worker tickers (watchdog, recycle gate, drain poll) ride the loop's recurring timers — one timer owner
      '1.33-worker-timer-owner',
      // # 1.3.x: a worker takes the master's signals over on a loop that dispatches signals; a loop without the capability keeps the inherited handlers; a stop survives a throwing shutdown listener
      '1.34-worker-signal-owner',
      // # 1.3.x: every server logs to the exceptions channel what it catches and survives — the registration is the transport's, not the HTTP node's
      '1.35-exceptions-reporter',
      // # 1.4.x: the TLS passphrase never reaches a debug dump nor a stack trace
      '1.36-redaction-dumps',
      '1.37-redaction-traces',
      // # 1.4.x: the wire buffers of a connection never reach a debug dump
      '1.38-redaction-buffers',
      // # 1.4.x (collectors): transport totals, refusals by reason, zero cost when off
      '1.39-collectors',
      // # 1.4.x: a second boot in one process re-arms the probes on its own loop
      '1.40-collectors-reboot',
      // # 1.4.x: a rejection that completes a deferred close never lingers on the closed socket (TCP-70)
      '1.41-reject-after-close-drain',
      // # 1.4.x: a draining close reads no further request and survives the peer half-close (TCP-72, TCP-73)
      '1.42-close-drain-reading',
      // # 1.4.x: a close after the last response lingers, on plain TCP and on TLS (TCP-75, TCP-71)
      '1.43-lingering-close',
      // # 1.4.x: a failed TLS write closes the connection at once instead of spinning until the write deadline (TCP-79)
      '1.44-dead-tls-write',
      // # 1.4.x: one listener readiness drains the accept backlog up to a budget, so a busy worker does not starve a connection burst (TCP-83)
      '1.45-accept-burst',
      // # 1.5.0: a new Buffers token is empty, Transport by default and stamped with the current ledger generation
      '1.46-buffers_construction_defaults',
      // # 1.5.0: the responses of a pipelined read leave in one write — held only while the ordered writer owes nothing, bounded in bytes and age, behind nothing and ahead of every later write, close or rejection
      '1.47-gathered-pipeline-write',
      '1.48-gather-arming',
      '1.49-gathered-interleaved-order',
      '1.50-gathered-close-intent',
      '1.51-gathered-reject',
      '1.52-gathered-short-write',
      '1.53-gathered-close-in-window',
      '1.54-gathered-bounds',
      '1.55-gathered-file-head-order',
      '1.56-gathered-empty-encode',
      '1.57-gathered-dead-connection',
      '1.58-gathered-encoder-length',
      '1.59-gathered-unwound-read',
      '1.60-gathered-doomed-write',
      // # 1.5.0 (multi-listener): several listeners under one master and one worker pool
      '1.61-multi-listener-configs',
      '1.62-multi-listener-transport',
      '1.63-multi-listener-lifecycle',
      // # 1.5.0 (OL-POLL-1): Edge-triggered epoll Drain contract, FIN+data ReadHangUp, accept backlog & TLS records
      '1.64-edge-drained-flag',
      '1.65-edge-fin-with-data',
      '1.66-edge-accept-backlog',
      '1.67-edge-tls-records',
      // # 1.5.0: a master outlives a process-state save it cannot make — reported, then saved by a later turn
      '1.68-revive-state-refusal',
      '1.69-pause-resume-state-refusal',
      // # 1.5.1 (OL-POLL-7): O(due + active + expiring) bucket-wheel sweep, 1x idle expiry, idleTimeout=0 decoders & re-entrant safety
      '1.70-sweep-bucket-wheel',
      // # 1.5.2 (Phase 2A): Connection zero-cycle refcount destruction, lazy $callbacks/$Buffers, direct flags bit ops, 1536 B bin & PATCH BC
      '1.71-connection-zero-cycle-and-lazy-storage',
      // # 1.5.5 (Phase 2B): Connection 768 B Zend MM bin (<= 43 backed slots), lazy cold Transfer split (25 properties), bitfields, WeakMap storage & PATCH BC
      '1.72-connection-cold-state-transfer-split',
      // # 1.6.0: the workers reforked in one supervision turn are saved once, after the last of them
      '1.73-revive-burst-save',
      // # 1.5.6: a reload waits only for the work in progress
      '1.74-reload-drain',
      // # 1.5.6: the pace of a reload's drain, and whom it sends away
      '1.75-reload-units',
      // # 1.5.6: over TLS, a request head inside a record that has not ended keeps its slot for 2 s, and no longer
      '1.76-reclaim-torn-records',
      // # 1.5.9: a reload takes the listeners that changed, instead of ending the server
      '1.77-reload-changed-listeners',
      // # 1.5.8: over TLS, HTTP/2 takes the records that wait behind the one read, and an empty queue proves the socket drained
      '1.78-tls-records-behind',
      // # 1.5.8: a launch over a storage it refuses says so
      '1.79-refused-storage-notice',
      // # 1.5.8: a TLS record without data, and a session that a fatal alert ended
      '1.80-tls-records-without-data',
      // # 1.5.9: over TLS, a client that leaves the session waiting for it spins no worker
      '1.81-tls-read-waits-to-write',
      // # 1.5.9: what a reload decides about each listener, piece by piece
      '1.82-reload-listener-parts',
      // # 1.5.9: over TLS, a client that ended its half gets the whole download
      '1.83-tls-half-closed-small-send-buffer',
      // # 1.6.0: a download takes a body in parts, and always returns
      '1.90-download-parts',
      // # 1.6.0: stops around and across reload, second SIGUSR2 during boot, failed state save and unwritable/long TMPDIR
      '1.91-reload-signals-and-resilience',
      // # 1.6.0: SIGTERM gracefully drains in-flight requests up to stopTimeout before fast teardown
      '1.92-graceful-stop-sigterm',
      // # 1.6.0-rc.1 (Items 26/TCP-10+132, 25/TCP-123, 24/TCP-120): exclusive bind probe on startup/reload, static TLS validation & read-only reload preflight
      '1.93-bind-exclusivity-tls-validation-preflight',
      // # 1.6.0-beta.3 (Items 41-43, 26, 47-51): preflight shutdown isolation, AutoTLS vet/seal, post-start resilience, localhost + race exclusivity, preflightTimeout + worker respawn, drain drift, script FD hygiene, error FD & PID-reuse/sys_temp_dir key sweep
      '1.94-reload-preflight-exclusivity-and-sweep',
      // # 1.6.0-beta.4 (Cluster B — Items 56, 57, 51, 59, 60, 42, 58-TCP, 48): boot-fork exit, tick-based btime-immune key sweep, symlink TMPDIR sweep, tmpfile cleanup before SIGKILL, helper bind-lock release, unseeded AutoTLS options/path preflight, symlink-flip deploy reload & mid-preflight drift retry cap
      '1.95-reload-beta4-regressions-and-autotls',
      // # 1.6.0-beta.5 (Cluster A — Items 72, 73, 70, 75, 74, 71, 76): full-release symlink storage guard + PREFLIGHT_STATE scrub, hidepid sweep fallback, bootgly symlink-deploy + WorkingDirectory CWD + Scripts::validate() realpath, AutoTLS 3072-bit @SECLEVEL=3 probe retry, external challenges preflight, spilled php://temp cleanup & cross-container flock key protection
      '1.96-reload-beta5-regressions-and-autotls',
   ]
);

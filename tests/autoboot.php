<?php

use Bootgly\ACI\Tests\Suites;


return new Suites(
   directories: [
      // ! Abstract Bootable Interface (ABI)
      // ? 1
      #'Bootgly/ABI/Configs/*', // ! Not testable (for now)
      // ? 2
      'Bootgly/ABI/Code/__Array/',
      'Bootgly/ABI/Code/__Array/Pipeline/',
      'Bootgly/ABI/Code/__String/',
      'Bootgly/ABI/Code/__String/Bytes/',
      #'Bootgly/ABI/Code/__String/Escapeable/', // ! Not testable directly (traits)
      'Bootgly/ABI/Code/__String/Path/',
      // ? 3
      #'Bootgly/ABI/Debugging/*', // ! Not testable
      // ? 3.5
      'Bootgly/ABI/Differ/',
      // ? 4
      'Bootgly/ABI/IO/FS/Dir/',
      'Bootgly/ABI/IO/FS/File/',
      'Bootgly/ABI/IO/IPC/Pipe/', // ! Testable only individually
      // ? 5
      #'Bootgly/ABI/Resources/*', // ! Registered at the end to keep suite indices stable
      // ? 6
      #'Bootgly/ABI/Templates/Directives/', // ! Not testable directly (part of Template)
      #'Bootgly/ABI/Templates/Iterator/', // ! Not testable (for now)
      #'Bootgly/ABI/Templates/Iterators/', // ! Not testable (for now)
      'Bootgly/ABI/Templates/Template/',
      'Bootgly/ABI/Templates/Template/Escaped/',

      // ! Abstract Common Interface (ACI)
      'Bootgly/ACI/Tests/',

      // ! Abstract Data Interface (ADI)
      'Bootgly/ADI/Database/',
      'Bootgly/ADI/Databases/SQL/Builder/',
      'Bootgly/ADI/Databases/SQL/Schema/',
      'Bootgly/ADI/Databases/SQL/Seed/',
      'Bootgly/ADI/Databases/SQL/Repository/',
      'Bootgly/ADI/Table/',
      'Bootgly/ADI/Validation/',
      'Bootgly/ADI/Validators/',

      // ! Application Programming Interface (API)
      'Bootgly/API/Environment/Configs/',
      'Bootgly/API/Security/',
      'Bootgly/API/Workables/Server/',

      // ! Command Line Interface (CLI)
      'Bootgly/CLI/Commands/',

      // ! Web Programming Interface (WPI)
      'Bootgly/WPI/Connections/tests/',
      // # HTTP_Client_CLI
      // Atomic
      'Bootgly/WPI/Nodes/HTTP_Client_CLI/tests/Atomic/',
      // E2E (use Bootgly's TCP_Server_CLI)
      'Bootgly/WPI/Nodes/HTTP_Client_CLI/tests/E2E/',
      // E2E SSL (use Bootgly's TCP_Server_CLI with SSL)
      'Bootgly/WPI/Nodes/HTTP_Client_CLI/tests/E2E_SSL/',
      // # HTTP_Server_CLI
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/Router/Middlewares/',
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/Response/Resources/',
      // E2E (use Bootgly's TCP_Client_CLI)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/E2E/',
      // Security
      #'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/Security/',
      // Fuzz (property-based / structure-aware fuzzing)
      #'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/Fuzz/',

      // ! Appended last so earlier suite indices stay stable. The coverage
      // ! probes in Bootgly/ACI/Tests/tests spawn `bootgly test <n>` with the
      // ! 1-BASED indices the CLI takes: 5 (…/__String/Path/), 9 (…/IPC/Pipe/)
      // ! and 15-22 (…/SQL/Schema/ through …/API/Security/). Inserting a
      // ! directory above this line renumbers them and breaks those probes.
      'Bootgly/ABI/Data/RESP/',
      'Bootgly/ABI/Resources/Cache/',
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/Request/Session/',
      'Bootgly/ABI/Events/',
      'Bootgly/ACI/Process/',
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/Request/',
      'Bootgly/ADI/Databases/SQL/',
      'Bootgly/API/Projects/Project/',
      'Bootgly/ACI/Schedule/',
      'Bootgly/ACI/Queues/',
      'Bootgly/WPI/Queues/',
      'Bootgly/ACI/Logs/',
      'Bootgly/ACI/Observability/',
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/Telemetry/',
      'Bootgly/ABI/Resources/Storage/',
      'Bootgly/API/Projects/',
      // # WS_Server_CLI (WebSocket) — handshake + frame-codec unit suites
      'Bootgly/WPI/Nodes/WS_Server_CLI/tests/',
      // E2E (live test-mode server driven by a raw WebSocket client)
      'Bootgly/WPI/Nodes/WS_Server_CLI/tests/E2E/',
      // E2E over TLS (wss://)
      'Bootgly/WPI/Nodes/WS_Server_CLI/tests/E2E_TLS/',
      // E2E handshake auth (Bearer + Basic guards, challenge, identity/claims)
      'Bootgly/WPI/Nodes/WS_Server_CLI/tests/E2E_Auth/',
      // E2E streaming (incremental UTF-8 fail-fast + outbound fragmentation)
      'Bootgly/WPI/Nodes/WS_Server_CLI/tests/E2E_Streaming/',
      // E2E handshake predicate (HandshakeRequested — Origin allowlist -> 403)
      'Bootgly/WPI/Nodes/WS_Server_CLI/tests/E2E_Handshake/',
      // # WS_Client_CLI (WebSocket client) — handshake + frame-codec unit suites
      'Bootgly/WPI/Nodes/WS_Client_CLI/tests/',
      // E2E (live test-mode WS_Server_CLI driven by the WS_Client_CLI)
      'Bootgly/WPI/Nodes/WS_Client_CLI/tests/E2E/',
      // E2E over TLS (wss://)
      'Bootgly/WPI/Nodes/WS_Client_CLI/tests/E2E_TLS/',
      // E2E adversarial (raw server sends malformed frames -> client rejects)
      'Bootgly/WPI/Nodes/WS_Client_CLI/tests/E2E_Adversarial/',
      // Security (disabled: run it locally, never in CI). Its privileged PoCs
      // drive the real code as UID 0 through a mapped user namespace, which the
      // GitHub runner refuses (`newuidmap` fails), so those cases report a
      // capability gap as a regression. The late slot is kept — re-enabling it
      // here preserves the coverage-probe indices 5, 9 and 15-22.
      #'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/Security/',
      // # HTTP/2 (RFC 9113) — protocol primitive unit suites
      'Bootgly/WPI/Modules/HTTP2/tests/',
      // E2E h2c prior-knowledge (live test-mode server driven by a raw HTTP/2 client)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/HTTP2/',
      // E2E h2 over TLS-ALPN (negotiation, fallback, curl interop)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/HTTP2_TLS/',
      // # CLI Terminal — size resolution + cursor position contract + Progress anchoring
      'Bootgly/CLI/Terminal/',
      // # Benchmark harness — case options schema + sweep expansion
      'Bootgly/ACI/Tests/Benchmark/',
      // # CLI UI Components — Textbox (validated input, options and yes/no confirm)
      'Bootgly/CLI/UI/Components/',
      // # CLI UX — Form (sequential multi-field input) + Prompt (bottom-fixed REPL)
      'Bootgly/CLI/UX/Components/',
      // # ACI/Mail — SMTP client unit suites (config, protocol codec, auth strings)
      'Bootgly/ACI/Mail/',
      // E2E (forked scripted mock SMTP server on 9994-9998; TLS certs generated at boot)
      'Bootgly/ACI/Mail/tests/E2E/',
      // # WPI/Services/Mail — web mail service (queued dispatch via the Courier handler)
      'Bootgly/WPI/Services/Mail/',
      // # ABI/Code/__String/Theme — theme system (public API, builtins, Escaped seam)
      'Bootgly/ABI/Code/__String/Theme/',
      // # ABI/Debugging — throwable rendering (CLI/HTML targets), reporter seam, debug page
      'Bootgly/ABI/Debugging/',
      // # ABI/Data/Language — i18n minimal contract (translate, catalogs, locale negotiation)
      'Bootgly/ABI/Data/Language/',
      // # WPI/Modules/HTTP/Server — SSE `text/event-stream` wire encoder
      'Bootgly/WPI/Modules/HTTP/Server/tests/',
      // # HTTP_Server_CLI unit doubles — transport-failure paths no live
      //   server spec can reach (appended last: indices stay stable)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/Unit/',
      // # HTTP_Server_CLI/ACME_Client — Auto-TLS protocol primitives
      //   (config validation, JWK/JWS/CSR/nonces — no network)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/ACME_Client/tests/',
      // E2E built-in HTTP-01 responder (port 8098; hook wins over user handler)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/ACME_Challenge/',
      // E2E Auto-TLS bootstrap + port helper + hot cert swap (ports 8099/8078, Docker-free)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/ACME_Swap/',
      // E2E full ACME issuance against Pebble (opt-in: BOOTGLY_ACME_E2E=1 + Pebble on :14000)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/ACME_E2E/',
      // # TCP_Client_CLI — bounded async dial + connection Pool unit suites
      'Bootgly/WPI/Interfaces/TCP_Client_CLI/tests/',
      // # HTTP_Client_CLI HTTP/2 — Session engine unit suites (frame-fed, socketless)
      'Bootgly/WPI/Nodes/HTTP_Client_CLI/tests/HTTP2/',
      // E2E h2c prior-knowledge (client vs live test-mode HTTP_Server_CLI on 8087)
      'Bootgly/WPI/Nodes/HTTP_Client_CLI/tests/HTTP2_E2E/',
      // E2E h2 over TLS-ALPN (negotiation, fallback, multiplex on 8088)
      'Bootgly/WPI/Nodes/HTTP_Client_CLI/tests/HTTP2_TLS/',
      // # UDP_Server_CLI — per-peer Connection lifecycle unit doubles
      'Bootgly/WPI/Interfaces/UDP_Server_CLI/tests/',
      // # CLI UI Atoms — Text (+Effects), Highlighter, Dumper, Statusbar, Figlet, Differ, Button, Scrollbar
      'Bootgly/CLI/UI/Atoms/',
      // # CLI UI Base — Frame (region canvas), Fieldset, Flyout (anchored overlay), Listbox
      'Bootgly/CLI/UI/Base/',
      // # ABI/Code/__String/Markdown — pure markdown → AST parser
      'Bootgly/ABI/Code/__String/Markdown/',
      // # ABI/Code/__String/Tokens — PHP tokenizer + Highlighter (gutter, gutterless, open-tag sniff)
      'Bootgly/ABI/Code/__String/Tokens/',
      // # ABI/Debugging/Data/Vars — Dumper engine (typed literals, reflection walk, themes)
      'Bootgly/ABI/Debugging/Data/Vars/',
      // ! Demo projects — example signature suites (kit import guide)
      'projects/Demo/CLI/',
      'projects/Demo/HTTP2-HTTP_Server_CLI/',
      'projects/Demo/HTTPS_Client_CLI/',
      'projects/Demo/HTTPS_Server_CLI/',
      'projects/Demo/HTTP_Client_CLI/',
      'projects/Demo/HTTP_Server_CLI/',
      'projects/Demo/Queue-HTTP_Server_CLI/',
      'projects/Demo/TCP_Client_CLI/',
      'projects/Demo/TCP_Server_CLI/',
      'projects/Demo/UDP_Client_CLI/',
      'projects/Demo/UDP_Server_CLI/',
      'projects/Demo/WS_Client_CLI/',
      'projects/Demo/WS_Server_CLI/',
      // # Dual-stack listener (host '[::]') — IPv4-mapped peer canonicalization
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/E2E_DualStack/',
      // # UDP client one-shot datagram writer (UDP-1)
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Interfaces/UDP_Client_CLI/tests/',
      // # API/Environment — the running build identity (version + commit)
      //   (appended last to keep every suite index above stable)
      'Bootgly/API/Environment/',
      // # commands — the installer's child-process nesting
      //   (appended last to keep every suite index above stable)
      'Bootgly/commands/',
      // # ABI/Syntax/Imports — the import analyzer behind `lint imports`
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Syntax/Imports/',
      // # ACI/Events — the SIGALRM timer wheel behind every supervisor
      //   (appended last to keep every suite index above stable)
      'Bootgly/ACI/Events/',
      // # HTTP_Server_CLI idle reaper vs parked deferred responses (port 8103)
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/E2E_Idle/',
      // # HTTP_Server_CLI deferred work: request snapshot + Session persistence (port 8104)
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/E2E_Deferred/',
      // # TCP_Server_CLI live-log tap hub (IMP-7: `bootgly logs -f`)
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Interfaces/TCP_Server_CLI/tests/',
      // # HTTP_Server_CLI Security — explicit isolated-audit opt-in only. Some
      //   cases exercise signals, process death and private SysV IPC and are not
      //   portable to ordinary CI or a host IPC namespace.
      ...(getenv('BOOTGLY_SECURITY_AUDIT') === '1'
         ? ['Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/Security/']
         : []),
      // # WPI — the platform interface root (CLI-only SAPI guard)
      //   (appended after the Security opt-in so its per-case index stays 109;
      //   with the audit env armed this suite shifts one slot)
      'Bootgly/WPI/tests/',
      // # ABI/Data/SemVer — SemVer 2.0.0 value (grammar + §11 precedence)
      'Bootgly/ABI/Data/SemVer/',
      // # ACI/VCS — git engine, tags, remotes, submodules (fixture repositories under the temp dir)
      'Bootgly/ACI/VCS/',
      // # ABI/Syntax — the analyzers behind `lint nullables|promotions|methods`
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Syntax/Nullables/',
      'Bootgly/ABI/Syntax/Promotions/',
      'Bootgly/ABI/Syntax/Methods/',
      // # ABI/Data/URI — RFC 3986 URI value + §5 reference resolution (redirect followers)
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Data/URI/',
      // # API/Platform — the contract the Console and Web platform roots implement
      //   (appended last to keep every suite index above stable)
      'Bootgly/API/Platform/',
      // # API/RPC — the JSON-RPC 2.0 dispatcher and the MCP server core
      //   (appended last to keep every suite index above stable)
      'Bootgly/API/RPC/JSON/',
      'Bootgly/API/RPC/MCP/',
      // # ABI/Clock — the injectable wall/monotonic clock and its Stopwatch
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Clock/',
      // # ADI/Casters — the scalar casting vocabulary (strict / loose modes)
      //   (appended last to keep every suite index above stable)
      'Bootgly/ADI/Casters/',
      // # MCP transports — Streamable HTTP over the router (live 2-worker server)
      //   and stdio for Console (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/Router/MCP/',
      'Bootgly/CLI/MCP/',
      // # ABI/Syntax — the lint configuration and the analyzers behind `lint check`
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Syntax/Lint/',
      'Bootgly/ABI/Syntax/Spacing/',
      'Bootgly/ABI/Syntax/Casing/',
      'Bootgly/ABI/Syntax/Sections/',
      // # 1.4.0: the system's blocking name resolver shared by every synchronous dial
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/IO/Resolver/',
      // # 1.4.0: ABI/Data/DNS — RFC 1035 message codec (hostile-input bounds, EDNS(0))
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Data/DNS/',
      // # 1.4.0: WPI/Nodes/DNS_Client_CLI — the asynchronous resolver node (fake nameserver)
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/DNS_Client_CLI/tests/',
      'Bootgly/WPI/Nodes/DNS_Client_CLI/tests/E2E/',
      // # 1.4.0: MCP client — the transport-independent core, the stdio transport and
      //   the Streamable HTTP node (appended last to keep every suite index above stable)
      'Bootgly/API/RPC/MCP_Client/tests/',
      'Bootgly/CLI/MCP/Client/tests/',
      'Bootgly/WPI/Nodes/MCP_Client_CLI/tests/',
      // # 1.4.0: the built-in metrics endpoint, live (TLS, two workers, recycling)
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/E2E_Metrics/',
      // # 1.5.0: HTTP/2-only mode (cleartext h2c-only + TLS h2-only)
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/HTTP2_Only/',
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/HTTP2_TLS_Only/',
      // # 1.5.0: Multi-listener HTTP_Server_CLI (4 mixed listeners + AutoTLS secondary)
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/E2E_MultiListener/',
      // # The `Io\Poll` event loop (PHP 8.6) against the loop contract
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Events/tests/',
      // # 1.5.0: API/Security/OAuth — OAuth 2.1 client (PKCE S256, RFC 9728/8414/7591/8707/9207, step-up)
      //   (appended last to keep every suite index above stable)
      'Bootgly/API/Security/OAuth/',
      // # 1.5.0: ABI/Context — process-scoped project isolation seam
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Context/',
      // # 1.6.0: ABI/Data/Serialized — the enums a payload names, read before it is decoded
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Data/Serialized/',
      // # 1.6.0: ACI/Locks — named non-blocking locks over files and SQL advisory sessions
      //   (appended last to keep every suite index above stable)
      'Bootgly/ACI/Locks/',
      // # 1.6.0: ABI/IO/Archives — safe streaming PKZIP reader (no ext-zip, zero disk writes)
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/IO/Archives/',
      // # 1.6.0: WPI/Modules/HTTP/Client — WHATWG SSE `text/event-stream` incremental decoder
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Modules/HTTP/Client/tests/',
      // # 1.6.0: ABI/Syntax/Relaxations — two-pass security relaxation lint rule
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Syntax/Relaxations/',
      // # 1.7.0: ABI/Data/JSON — RFC 8785 (JCS) canonical JSON + RFC 7396 Merge Patch
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Data/JSON/',
      // # 1.7.0: ABI/Data/Protobuf — pure-PHP proto3 wire codec + message model
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Data/Protobuf/',
      // # 1.7.0: API/RPC/GRPC — transport-independent gRPC protocol core
      //   (appended last to keep every suite index above stable)
      'Bootgly/API/RPC/GRPC/tests/',
      // # 1.7.0: WPI/Nodes/HTTP_Server_CLI/Router/GRPC — live gRPC over HTTP/2 server transport
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/HTTP_Server_CLI/Router/GRPC/tests/',
      // # 1.7.0: WPI/Nodes/RPC_Client_CLI — live gRPC over HTTP/2 client transport
      //   (appended last to keep every suite index above stable)
      'Bootgly/WPI/Nodes/RPC_Client_CLI/tests/',
      // # 1.7.0: ABI/Data/Protobuf/Proto — pure-PHP proto3 parser, resolver & PHP codegen
      //   (appended last to keep every suite index above stable)
      'Bootgly/ABI/Data/Protobuf/Proto/tests/',
   ]
);

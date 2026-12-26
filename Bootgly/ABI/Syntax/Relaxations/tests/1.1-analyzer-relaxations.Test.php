<?php

use Bootgly\ABI\Syntax\Analyzers\Rules;
use Bootgly\ABI\Syntax\Lint\Exemption;
use Bootgly\ABI\Syntax\Lint\Scope;
use Bootgly\ABI\Syntax\Relaxation;
use Bootgly\ABI\Syntax\Relaxations;
use Bootgly\ABI\Syntax\Relaxations\Analyzer\Index;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Relaxations: Pass 1 indexes #[Relaxation] declarations & inheritance; Pass 2 flags non-default/dynamic/unpacked args while allowing exact secure defaults, matching Exemptions and refusing silent zero-declaration runs',
   test: function () {
      // @ Marker attribute shape & reflection target
      $Default = new Relaxation;
      $Described = new Relaxation('accepts unauthenticated clients');
      $Attribute = (new ReflectionClass(Relaxation::class))->getAttributes(Attribute::class);
      $flags = $Attribute !== [] ? $Attribute[0]->newInstance()->flags : 0;
      yield assert(
         assertion: $Default->description === ''
            && $Described->description === 'accepts unauthenticated clients'
            && $flags === Attribute::TARGET_PARAMETER,
         description: 'Relaxation must be a TARGET_PARAMETER attribute with an optional description'
      );

      // @ Missing-declarations safeguard: analyze() with 0 indexed declarations refuses silently passing
      $Empty = new Relaxations;
      $Unindexed = $Empty->analyze(__DIR__ . '/fixtures/rejected.php');
      yield assert(
         assertion: $Empty->declarations === 0
            && $Unindexed->issues === []
            && $Unindexed->notice !== null
            && str_contains($Unindexed->notice, 'No #[Relaxation] declarations were indexed'),
         description: 'analyze() without Pass 1 declarations must return a notice instead of passing silently, got: '
            . json_encode([$Empty->declarations, $Unindexed->notice])
      );

      // @ Pass 1: index fixtures/declarations.php (5 on Endpoint::__construct, 2 on Endpoint::connect, 1 on Endpoint::require, 1 on Aliased, 1 on FullyQualified = 10; Demo\Other\Relaxation ignored)
      $Relaxations = new Relaxations;
      $indexed = $Relaxations->index([__DIR__ . '/fixtures/declarations.php']);
      yield assert(
         assertion: $indexed === 10 && $Relaxations->declarations === 10,
         description: 'Pass 1 must index exactly the 10 Bootgly #[Relaxation] declarations and ignore Demo\\Other\\Relaxation, got: ' . $indexed
      );

      // @ Accepted fixture: secure defaults, omitted params, first-class callables, overridden/unrelated classes, dynamic $cls
      $Accepted = $Relaxations->analyze(__DIR__ . '/fixtures/accepted.php');
      $found = [];
      foreach ($Accepted->issues as $Issue) {
         $found[] = [$Issue->line, $Issue->type, $Issue->symbol];
      }
      yield assert(
         assertion: $Accepted->notice === null && $found === [],
         description: 'The accepted fixture must report zero issues, got: ' . json_encode($found)
      );

      // @ Rejected fixture: named, positional, dynamic, aliased, FQCN, qualified, inherited, anonymous subclass, nested, unpacked, self/static/parent
      $Rejected = $Relaxations->analyze(__DIR__ . '/fixtures/rejected.php');
      $found = [];
      foreach ($Rejected->issues as $Issue) {
         $found[] = [$Issue->line, $Issue->type, $Issue->symbol];
      }
      $expected = [
         [19, 'relaxed_default', 'anonymous'],
         [20, 'relaxed_default', 'origins'],
         [21, 'relaxed_default', 'origins'],
         [22, 'relaxed_default', 'anonymous'],
         [23, 'relaxed_default', 'origins'],
         [24, 'relaxed_default', 'origins'],
         [25, 'relaxed_default', 'anonymous'],
         [26, 'relaxed_default', 'origins'],
         [27, 'relaxed_default', 'verify'],
         [28, 'relaxed_default', 'algorithm'],
         [29, 'relaxed_default', 'allowPrivate'],
         [30, 'relaxed_default', 'insecure'],
         [31, 'relaxed_default', 'depth'],
         [32, 'relaxed_default', 'anonymous'],
         [33, 'relaxed_default', 'anonymous'],
         [34, 'relaxed_default', 'anonymous'],
         [35, 'relaxed_default', 'flag'],
         [36, 'relaxed_default', 'open'],
         [37, 'relaxed_default', 'anonymous'],
         [38, 'relaxed_default', 'anonymous'],
         [39, 'relaxed_default', 'anonymous'],
         [40, 'unpacked_relaxation', 'flag'],
         [46, 'relaxed_default', 'anonymous'],
         [47, 'relaxed_default', 'insecure'],
         [48, 'relaxed_default', 'depth'],
         [55, 'relaxed_default', 'origins'],
      ];
      yield assert(
         assertion: $Rejected->notice === null && $found === $expected,
         description: 'The rejected fixture must report every unexempted relaxation with exact line, type and parameter symbol, got: ' . json_encode($found)
      );

      // @ Issue message carries both positional and named attribute descriptions and guidance (M_IDX_08)
      $firstMessage = $Rejected->issues[0]->message ?? '';
      $secondMessage = $Rejected->issues[1]->message ?? '';
      yield assert(
         assertion: str_contains($firstMessage, 'Endpoint::__construct($anonymous)')
            && str_contains($firstMessage, 'accepts unauthenticated clients')
            && str_contains($firstMessage, 'Exemption')
            && str_contains($secondMessage, 'Endpoint::__construct($origins)')
            && str_contains($secondMessage, 'allows cross-origin pages'),
         description: 'Issue messages must name the callee, parameter, positional/named description and Exemption guidance, got: '
            . json_encode([$firstMessage, $secondMessage])
      );

      // @ R1S-11: re-indexing the same file(s) never duplicates declarations or unpacked_relaxation issues
      $reindexed = $Relaxations->index([__DIR__ . '/fixtures/declarations.php', __DIR__ . '/fixtures/declarations.php']);
      $RejectedAgain = $Relaxations->analyze(__DIR__ . '/fixtures/rejected.php');
      yield assert(
         assertion: $reindexed === 10
            && $Relaxations->declarations === 10
            && count($RejectedAgain->issues) === count($expected),
         description: 'Re-indexing the same file must not duplicate declarations or issues, got: '
            . json_encode([$reindexed, $Relaxations->declarations, count($RejectedAgain->issues)])
      );

      // @ Round 1 hardening + surviving-mutant coverage:
      //   R1S-01..R1S-10, R1T-M1, M_IDX_02, M_IDX_06, M_CTX_02, M_CTX_04, M_CTX_06, M_CTX_07, M_ANZ_11
      $Edge = new Relaxations;
      $edgeCount = $Edge->index([
         __DIR__ . '/fixtures/declarations.php',
         __DIR__ . '/fixtures/edge_declarations.php',
         __DIR__ . '/fixtures/cross_file_subclass.php',
         __DIR__ . '/fixtures/trait_consumer.php',
      ]);
      // 10 from declarations.php + 8 from EdgeClient (7 ctor + 1 &connect) + 2 from HookedClient + 2 from BaseRelaxedTrait = 22
      yield assert(
         assertion: $edgeCount === 22 && $Edge->declarations === 22,
         description: 'Two-stage Pass 1 must index all 22 declarations (incl. closure/multi-attr, &connect, hooked props, traits), got: ' . $edgeCount
      );

      // @ R1S-04: late-static-bound `static::DEFAULT_ANON` is treated as dynamic (never equal to `self::DEFAULT_ANON`)
      $LsbResult = $Edge->analyze(__DIR__ . '/fixtures/edge_declarations.php');
      $lsbFound = [];
      foreach ($LsbResult->issues as $Issue) {
         $lsbFound[] = [$Issue->line, $Issue->type, $Issue->symbol];
      }
      yield assert(
         assertion: $lsbFound === [[58, 'relaxed_default', 'anonymous']],
         description: 'Late-static-bound static::DEFAULT_ANON must be flagged as dynamic (R1S-04), got: ' . json_encode($lsbFound)
      );

      // @ Edge cases fixture: every bypass/regression caught, zero false positives on secure defaults/overrides/$this->prop::
      $EdgeCalls = $Edge->analyze(__DIR__ . '/fixtures/edge_cases.php');
      $edgeFound = [];
      $anonLeak = false;
      $anonMessageOk = false;
      foreach ($EdgeCalls->issues as $Issue) {
         $edgeFound[] = [$Issue->line, $Issue->type, $Issue->symbol];
         if (str_contains($Issue->message, '__anon_')) {
            $anonLeak = true;
         }
         if ($Issue->line === 134 && str_contains($Issue->message, 'anonymous class (Endpoint::__construct)')) {
            $anonMessageOk = true;
         }
      }
      $edgeExpected = [
         [87, 'relaxed_default', 'anonymous'],
         [88, 'relaxed_default', 'anonymous'],
         [89, 'relaxed_default', 'anonymous'],
         [89, 'relaxed_default', 'verify'],
         [90, 'relaxed_default', 'policy'],
         [90, 'relaxed_default', 'driver'],
         [91, 'relaxed_default', 'proxies'],
         [91, 'relaxed_default', 'map'],
         [92, 'relaxed_default', 'cipher'],
         [93, 'relaxed_default', 'insecure'],
         [94, 'relaxed_default', 'origins'],
         [94, 'relaxed_default', 'anonymous'],
         [95, 'relaxed_default', 'anonymous'],
         [96, 'relaxed_default', 'insecure'],
         [97, 'relaxed_default', 'anonymous'],
         [98, 'relaxed_default', 'anonymous'],
         [99, 'relaxed_default', 'anonymous'],
         [105, 'relaxed_default', 'anonymous'],
         [115, 'relaxed_default', 'anonymous'],
         [116, 'relaxed_default', 'insecure'],
         [123, 'relaxed_default', 'insecure'],
         [132, 'relaxed_default', 'insecure'],
         [133, 'relaxed_default', 'depth'],
         [134, 'relaxed_default', 'anonymous'],
         [135, 'relaxed_default', 'origins'],
      ];
      yield assert(
         assertion: $EdgeCalls->notice === null
            && $edgeFound === $edgeExpected
            && $anonLeak === false
            && $anonMessageOk === true,
         description: 'Edge cases fixture must catch all R1S-01..R1S-10/mutant cases with zero false positives and no __anon_ leak, got: '
            . json_encode(['found' => $edgeFound, 'anonLeak' => $anonLeak, 'anonMessageOk' => $anonMessageOk])
      );

      // @ Stage 1b without marked traits (`$withTraits === false`): aliased & 2-level cross-file subclasses still caught
      $NoTraits = new Relaxations;
      $noTraitCount = $NoTraits->index([
         __DIR__ . '/fixtures/declarations.php',
         __DIR__ . '/fixtures/cross_file_subclass.php',
      ]);
      $NoTraitResult = $NoTraits->analyze(__DIR__ . '/fixtures/edge_cases.php');
      $noTraitLines = [];
      foreach ($NoTraitResult->issues as $Issue) {
         if ($Issue->line >= 97 && $Issue->line <= 99) {
            $noTraitLines[] = [$Issue->line, $Issue->symbol];
         }
      }
      yield assert(
         assertion: $noTraitCount === 10
            && $noTraitLines === [[97, 'anonymous'], [98, 'anonymous'], [99, 'anonymous']],
         description: 'Stage 1b without marked traits must catch direct, 2-level and aliased cross-file subclasses, got: '
            . json_encode([$noTraitCount, $noTraitLines])
      );

      // @ Round 2 hardening & mutant coverage:
      //   R2S-02..R2S-08, M_R2_12b (3-file multi-hop), M_R2_06b (::class <-> FQCN string),
      //   M_R2_10d (standalone same-file trait consumer), M_R2_12d (direct Index::scan())
      $Round2 = new Relaxations;
      $r2Count = $Round2->index([
         __DIR__ . '/fixtures/declarations.php',
         __DIR__ . '/fixtures/edge_declarations.php',
         __DIR__ . '/fixtures/r2_global_base.php',
         __DIR__ . '/fixtures/r2_global_sub.php',
         __DIR__ . '/fixtures/r2_global_grand.php',
         __DIR__ . '/fixtures/r2_safe_trait.php',
         __DIR__ . '/fixtures/r2_sub_safe_trait.php',
         __DIR__ . '/fixtures/r2_hooks.php',
      ]);
      // Note: r2_edges.php is deliberately NOT passed to Pass 1 (pins M_R2_10d standalone trait map)
      $R2Edges = $Round2->analyze(__DIR__ . '/fixtures/r2_edges.php');
      $r2Found = [];
      $r2AnonLeak = false;
      foreach ($R2Edges->issues as $Issue) {
         $r2Found[] = [$Issue->line, $Issue->type, $Issue->symbol];
         if (str_contains($Issue->message, '__anon_')) {
            $r2AnonLeak = true;
         }
      }
      $r2Expected = [
         [70, 'relaxed_default', 'anonymous'],
         [107, 'relaxed_default', 'anonymous'],
         [108, 'relaxed_default', 'insecure'],
         [109, 'relaxed_default', 'anonymous'],
         [110, 'relaxed_default', 'anonymous'],
         [111, 'relaxed_default', 'insecure'],
         [112, 'relaxed_default', 'anonymous'],
         [115, 'relaxed_default', 'anonymous'],
         [118, 'relaxed_default', 'insecure'],
         [119, 'relaxed_default', 'insecure'],
         [120, 'relaxed_default', 'anonymous'],
      ];
      yield assert(
         assertion: $r2Count === 29
            && $R2Edges->notice === null
            && $r2Found === $r2Expected
            && $r2AnonLeak === false,
         description: 'Round 2 edges fixture must pass all R2S-02..R2S-08 & mutant checks with zero FP/leak, got: '
            . json_encode(['count' => $r2Count, 'found' => $r2Found, 'anonLeak' => $r2AnonLeak])
      );

      // @ R2S-06: PHP 8.4+ hooked promoted properties with ::class, ::MATCH, ::FUNCTION + closure hook
      $R2Hooks = $Round2->analyze(__DIR__ . '/fixtures/r2_hooks.php');
      $r2HooksFound = [];
      foreach ($R2Hooks->issues as $Issue) {
         $r2HooksFound[] = [$Issue->line, $Issue->type, $Issue->symbol];
      }
      yield assert(
         assertion: $r2HooksFound === [
            [52, 'relaxed_default', 'anonymous'],
            [54, 'relaxed_default', 'anonymous'],
         ],
         description: 'Hooked promoted properties with ::class/::MATCH/::FUNCTION defaults must not false-positive (R2S-06), got: '
            . json_encode($r2HooksFound)
      );

      // @ R2S-07 + M_R2_12b: incremental order-independent index() (consumer-before-provider, 3-file multi-hop)
      $Incremental = new Relaxations;
      $cBefore = $Incremental->index([
         __DIR__ . '/fixtures/r2_global_grand.php',
         __DIR__ . '/fixtures/r2_global_sub.php',
      ]);
      $cAfter = $Incremental->index([__DIR__ . '/fixtures/r2_global_base.php']);
      $IncResult = $Incremental->analyze(__DIR__ . '/fixtures/r2_edges.php');
      $incLines = [];
      foreach ($IncResult->issues as $Issue) {
         $incLines[] = [$Issue->line, $Issue->symbol];
      }
      yield assert(
         assertion: $cBefore === 0
            && $cAfter === 2
            && $incLines === [[107, 'anonymous'], [108, 'insecure'], [109, 'anonymous']],
         description: 'Incremental index() must be order-independent (consumer-before-provider across 3 files, R2S-07/M_R2_12b), got: '
            . json_encode([$cBefore, $cAfter, $incLines])
      );

      // @ R2S-08: Stage 1c resolves cross-file unmarked override trait when $withTraits === false
      $SafeOverride = new Relaxations;
      $SafeOverride->index([
         __DIR__ . '/fixtures/declarations.php',
         __DIR__ . '/fixtures/r2_safe_trait.php',
         __DIR__ . '/fixtures/r2_sub_safe_trait.php',
      ]);
      $SafeOverrideResult = $SafeOverride->analyze(__DIR__ . '/fixtures/r2_edges.php');
      $safeOverrideLines = [];
      foreach ($SafeOverrideResult->issues as $Issue) {
         if ($Issue->line === 103 || $Issue->line === 104) {
            $safeOverrideLines[] = [$Issue->line, $Issue->symbol];
         }
      }
      yield assert(
         assertion: $safeOverrideLines === [],
         description: 'Cross-file unmarked SafeOverrideTrait must suppress inherited Endpoint marks when $withTraits === false (R2S-08), got: '
            . json_encode($safeOverrideLines)
      );

      // @ R3S-03: anonymous subclass using cross-file unmarked SafeOverrideTrait when $withTraits === false
      $SafeAnonOverride = new Relaxations;
      $SafeAnonOverride->index([
         __DIR__ . '/fixtures/declarations.php',
         __DIR__ . '/fixtures/r2_safe_trait.php',
         __DIR__ . '/fixtures/r3_anon_safe.php',
      ]);
      $SafeAnonResult = $SafeAnonOverride->analyze(__DIR__ . '/fixtures/r3_anon_safe.php');
      yield assert(
         assertion: $SafeAnonResult->issues === [],
         description: 'Cross-file unmarked SafeOverrideTrait on anonymous subclass must suppress inherited Endpoint::__construct when $withTraits === false (R3S-03), got: '
            . json_encode(array_map(static fn ($I): array => [$I->line, $I->symbol], $SafeAnonResult->issues))
      );

      // @ R3S-02 & R3S-04: semi-reserved `as`/`insteadof` trait adaptations and anonymous subclass + marked trait label
      $Round3 = new Relaxations;
      $Round3->index([
         __DIR__ . '/fixtures/declarations.php',
         __DIR__ . '/fixtures/edge_declarations.php',
         __DIR__ . '/fixtures/r3_edges.php',
      ]);
      $R3Result = $Round3->analyze(__DIR__ . '/fixtures/r3_edges.php');
      $r3Found = [];
      $r3LabelMessage = '';
      foreach ($R3Result->issues as $Issue) {
         $r3Found[] = [$Issue->line, $Issue->type, $Issue->symbol];
         if ($Issue->line === 67) {
            $r3LabelMessage = $Issue->message;
         }
      }
      yield assert(
         assertion: $r3Found === [
            [61, 'relaxed_default', 'insecure'],
            [62, 'relaxed_default', 'insecure'],
            [63, 'relaxed_default', 'insecure'],
            [64, 'relaxed_default', 'insecure'],
            [67, 'relaxed_default', 'anonymous'],
         ]
            && str_contains($r3LabelMessage, 'anonymous class (BaseRelaxedTrait::__construct)')
            && str_contains($r3LabelMessage, 'Endpoint::__construct (inherited from') === false,
         description: 'Round 3/4 edges must catch semi-reserved `as`/`insteadof`/`public`/`final` aliases without insteadof FP (R3S-02/R4S-02) and label anon+trait cleanly (R3S-04), got: '
            . json_encode(['found' => $r3Found, 'label' => $r3LabelMessage])
      );

      // @ D33 STOR-M1, STOR-M2, SC-3, SC-4, SC-5: cross-file traits (named + anonymous subclasses), parenthesized & escaped class expressions
      $D33 = new Relaxations;
      $D33->index([
         __DIR__ . '/fixtures/declarations.php',
         __DIR__ . '/fixtures/d33_traits.php',
         __DIR__ . '/fixtures/d33_edges.php',
         __DIR__ . '/fixtures/d33_escaped.php',
      ]);
      $d33TraitsFound = [];
      foreach ($D33->analyze(__DIR__ . '/fixtures/d33_traits.php')->issues as $Issue) {
         $d33TraitsFound[] = [$Issue->line, $Issue->type, $Issue->symbol];
      }
      $d33Found = [];
      foreach ($D33->analyze(__DIR__ . '/fixtures/d33_edges.php')->issues as $Issue) {
         $d33Found[] = [$Issue->line, $Issue->type, $Issue->symbol];
      }
      $d33EscapedFound = [];
      foreach ($D33->analyze(__DIR__ . '/fixtures/d33_escaped.php')->issues as $Issue) {
         $d33EscapedFound[] = [$Issue->line, $Issue->type, $Issue->symbol];
      }
      yield assert(
         assertion: $d33TraitsFound === [
            [11, 'relaxed_default', 'anonymous'],
            [11, 'relaxed_default', 'origins'],
            [19, 'relaxed_default', 'anonymous'],
            [24, 'relaxed_default', 'origins'],
            [32, 'relaxed_default', 'anonymous'],
            [37, 'relaxed_default', 'insecure'],
            [38, 'relaxed_default', 'insecure'],
            [43, 'relaxed_default', 'origins'],
         ]
            && $d33Found === [
               [33, 'relaxed_default', 'anonymous'],
               [33, 'relaxed_default', 'origins'],
               [34, 'relaxed_default', 'anonymous'],
               [35, 'relaxed_default', 'anonymous'],
               [36, 'relaxed_default', 'anonymous'],
               [37, 'relaxed_default', 'origins'],
               [38, 'relaxed_default', 'insecure'],
               [39, 'relaxed_default', 'insecure'],
               [40, 'relaxed_default', 'insecure'],
               [43, 'relaxed_default', 'insecure'],
               [44, 'relaxed_default', 'insecure'],
               [45, 'relaxed_default', 'insecure'],
               [51, 'relaxed_default', 'anonymous'],
            ]
            && $d33EscapedFound === [
               [7, 'relaxed_default', 'anonymous'],
               [8, 'relaxed_default', 'insecure'],
               [9, 'relaxed_default', 'anonymous'],
            ],
         description: 'D33 edges must catch cross-file named & anonymous trait relaxations (STOR-M1/SC-4), parenthesized/control-header calls (STOR-M2/SC-3), and escaped class strings (SC-5), got: '
            . json_encode(['traits' => $d33TraitsFound, 'edges' => $d33Found, 'escaped' => $d33EscapedFound])
      );

      // @ M_R2_12d: direct single-file Index::scan() entry point captures cross-file subclass
      $DirectIndex = new Index;
      $DirectIndex->scan(__DIR__ . '/fixtures/declarations.php');
      $DirectIndex->scan(__DIR__ . '/fixtures/cross_file_subclass.php');
      $DirectResult = (new Relaxations($DirectIndex))->analyze(__DIR__ . '/fixtures/edge_cases.php');
      $directLines = [];
      foreach ($DirectResult->issues as $Issue) {
         if ($Issue->line >= 97 && $Issue->line <= 99) {
            $directLines[] = [$Issue->line, $Issue->symbol];
         }
      }
      yield assert(
         assertion: $directLines === [[97, 'anonymous'], [98, 'anonymous'], [99, 'anonymous']],
         description: 'Direct Index::scan() must index extends subclasses across separate files (M_R2_12d), got: '
            . json_encode($directLines)
      );

      // @ Global-namespace file (no `namespace` declaration, top-level `use`, like route files)
      $Global = $Relaxations->analyze(__DIR__ . '/fixtures/global_routes.php');
      $globalIssues = [];
      foreach ($Global->issues as $Issue) {
         $globalIssues[] = [$Issue->line, $Issue->type, $Issue->symbol];
      }
      yield assert(
         assertion: $globalIssues === [[7, 'relaxed_default', 'anonymous']],
         description: 'Global-namespace route files must resolve top-level `use` imports, got: ' . json_encode($globalIssues)
      );

      // @ Multi-namespace file: imports reset per namespace block
      $Multi = $Relaxations->analyze(__DIR__ . '/fixtures/multi_namespace.php');
      $multiIssues = [];
      foreach ($Multi->issues as $Issue) {
         $multiIssues[] = [$Issue->line, $Issue->type, $Issue->symbol];
      }
      yield assert(
         assertion: $multiIssues === [[6, 'relaxed_default', 'anonymous']],
         description: 'Multi-namespace files must resolve imports per block (ScopeA flagged, ScopeB clean), got: ' . json_encode($multiIssues)
      );

      // @ Exemption compatibility: bare symbol, $symbol, Class::symbol and Class::$symbol
      $Scope = new Scope($Rejected->source);
      $TopIssue = $Rejected->issues[0];     // line 19, top-level, symbol 'anonymous'
      $ClassIssue = $Rejected->issues[22];  // line 46, inside SubEndpoint, symbol 'anonymous'
      $Bare = new Exemption(rule: Rules::Relaxations, path: 'rejected.php', reason: 'Public echo', symbol: 'anonymous');
      $Dollar = new Exemption(rule: Rules::Relaxations, path: 'rejected.php', reason: 'Public echo', symbol: '$anonymous');
      $Scoped = new Exemption(rule: Rules::Relaxations, path: 'rejected.php', reason: 'Subclass only', symbol: 'SubEndpoint::anonymous');
      $ScopedDollar = new Exemption(rule: Rules::Relaxations, path: 'rejected.php', reason: 'Subclass only', symbol: 'SubEndpoint::$anonymous');
      $Other = new Exemption(rule: Rules::Relaxations, path: 'rejected.php', reason: 'Wrong param', symbol: 'origins');
      yield assert(
         assertion: $Bare->cover($TopIssue, $Scope->find($TopIssue->line)) === true
            && $Dollar->cover($TopIssue, $Scope->find($TopIssue->line)) === true
            && $Other->cover($TopIssue, $Scope->find($TopIssue->line)) === false
            && $Scoped->cover($TopIssue, $Scope->find($TopIssue->line)) === false
            && $Scoped->cover($ClassIssue, $Scope->find($ClassIssue->line)) === true
            && $ScopedDollar->cover($ClassIssue, $Scope->find($ClassIssue->line)) === true,
         description: 'Exemption::cover() must match Relaxation issues by bare name, $name, Class::name and Class::$name'
      );
   }
);

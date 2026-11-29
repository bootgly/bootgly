<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP;


use function assert;
use function count;
use function json_decode;
use function str_contains;
use function str_repeat;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP;


/**
 * The SKILL.md frontmatter is read as a YAML subset whose every value is a
 * string — the same JSON on every host: plain, single- and double-quoted
 * scalars, `|`/`>` blocks with chomping, one level of nested mapping
 * (`metadata`), comments, CRLF and a BOM. Anything else — and every plain
 * value a YAML 1.1 or 1.2 parser reads as another type — leaves the skill out
 * and is reported, telling the author what to quote.
 */
return new Test(
   description: 'RPC\MCP\Skills: the frontmatter subset — read as written, ambiguities refused',
   test: function () {
      // !
      $Helpers = require __DIR__ . '/skills.php';
      $root = Temporaries::reserve('mcp-skills-frontmatter');
      $Skill = static fn (string $name, string $body): string => "---\nname: {$name}\n{$body}---\n# Body\n";
      $long = str_repeat('d', 1025);

      // # Read as written: [frontmatter text, the JSON object expected]
      $valid = [
         'spec-example' => [
            "description: A test skill.\nlicense: Apache-2.0\nmetadata:\n  author: example-org\n  version: \"1.0\"\n",
            ['description' => 'A test skill.', 'license' => 'Apache-2.0', 'metadata' => ['author' => 'example-org', 'version' => '1.0']]
         ],
         'folded' => [
            "description: >\n  Line one\n  line two.\n\n  Second paragraph.\n",
            ['description' => "Line one line two.\nSecond paragraph.\n"]
         ],
         'folded-strip' => [
            "description: >-\n  Folded\n  and stripped.\n\n\n",
            ['description' => 'Folded and stripped.']
         ],
         'literal-keep' => [
            "description: |+\n  Line one\n    indented\n\n",
            ['description' => "Line one\n  indented\n\n"]
         ],
         'quoted' => [
            "description: \"Use when: a # is here\" # a comment\nallowed-tools: 'Bash(git:*) Read'\ncompatibility: 'It''s fine'\n",
            ['description' => 'Use when: a # is here', 'allowed-tools' => 'Bash(git:*) Read', 'compatibility' => "It's fine"]
         ],
         'escapes' => [
            "description: \"Tab\\there \\u00e9 \\x41 \\\"q\\\" \\\\ \\U0001F600\"\n",
            ['description' => "Tab\there \u{e9} A \"q\" \\ \u{1F600}"]
         ],
         'plain-text' => [
            "# a comment line\ndescription: Plain words, with commas and a colon:inside.  # trailing comment\nversion: v1.0\nnote: '1st-class'\n",
            ['description' => 'Plain words, with commas and a colon:inside.', 'version' => 'v1.0', 'note' => '1st-class']
         ]
      ];
      // # Refused: the frontmatter text, a word the report names
      $refused = [
         'r-yes' => ["description: A skill.\nbeta: yes\n", 'quote'],
         'r-no' => ["description: A skill.\nbeta: No\n", 'quote'],
         'r-on' => ["description: A skill.\nbeta: on\n", 'quote'],
         'r-off' => ["description: A skill.\nbeta: OFF\n", 'quote'],
         'r-true' => ["description: A skill.\nbeta: true\n", 'quote'],
         'r-null' => ["description: A skill.\nbeta: null\n", 'quote'],
         'r-tilde' => ["description: A skill.\nbeta: ~\n", 'quote'],
         'r-float' => ["description: A skill.\nversion: 1.0\n", 'quote'],
         'r-int' => ["description: A skill.\nversion: 12\n", 'quote'],
         'r-hex' => ["description: A skill.\nversion: 0x1F\n", 'quote'],
         'r-date' => ["description: A skill.\nreleased: 2026-01-01\n", 'quote'],
         'r-inf' => ["description: A skill.\nlimit: .inf\n", 'quote'],
         'r-negative' => ["description: A skill.\nlimit: -3\n", 'quote'],
         'r-sexagesimal' => ["description: A skill.\nlimit: 1:20\n", 'quote'],
         'r-digit-first' => ["description: A skill.\nnote: 1st-class\n", 'quote'],
         'r-flow-sequence' => ["description: A skill.\ntools: [a, b]\n", 'indicator'],
         'r-flow-mapping' => ["description: A skill.\ntools: {a: b}\n", 'indicator'],
         'r-anchor' => ["description: &a A skill.\n", 'indicator'],
         'r-alias' => ["description: A skill.\nother: *a\n", 'indicator'],
         'r-tag' => ["description: !!str A skill.\n", 'indicator'],
         'r-sequence' => ["description: A skill.\ntools:\n  - a\n  - b\n", 'key: value'],
         'r-duplicate' => ["description: A skill.\ndescription: Again.\n", 'twice'],
         'r-deeper' => ["description: A skill.\nmetadata:\n  author:\n    name: x\n", 'one level'],
         'r-plain-colon' => ["description: Use when: something\n", 'quote'],
         'r-continued' => ["description: A skill\n  continued on a line.\n", 'indentation'],
         'r-unclosed' => ["description: \"A skill\n", 'close'],
         'r-empty' => ["description: A skill.\nlicense:\n", 'no value'],
         'r-bad-escape' => ["description: \"A \\q skill\"\n", 'escape'],
         'r-after-quote' => ["description: 'A skill' extra\n", 'after'],
         'r-long' => ["description: {$long}\n", '1024'],
         'r-no-description' => ["license: MIT\n", 'description'],
         'r-key-digits' => ["description: A skill.\nmetadata:\n  0: xx\n  1: yy\n", 'keys start'],
         'r-key-word' => ["description: A skill.\ntrue: x\n", 'keys start'],
         'r-key-number' => ["description: A skill.\n2024: x\n", 'keys start'],
         'r-past-64k' => [str_repeat("# a comment line to pad the frontmatter\n", 1700) . "description: A skill.\n", '64 KiB']
      ];

      try {
         $files = [];
         foreach ($valid as $name => [$body, $Expected]) {
            $files["{$name}/SKILL.md"] = $Skill($name, $body);
         }
         foreach ($refused as $name => [$body, $word]) {
            $files["{$name}/SKILL.md"] = $Skill($name, $body);
         }
         $files['r-mismatch/SKILL.md'] = "---\nname: other\ndescription: A skill.\n---\n";
         $files['r-no-frontmatter/SKILL.md'] = "# Just a body\n";
         $files['r-unterminated/SKILL.md'] = "---\nname: r-unterminated\ndescription: A skill.\n";
         $files['crlf-bom/SKILL.md'] = "\xEF\xBB\xBF---\r\nname: crlf-bom\r\ndescription: Windows lines.\r\n---\r\n";
         $Helpers['write']($root, $files);

         $reports = [];
         $MCP = new MCP(
            name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true,
            Extensions: [new Skills($root, Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$reports): void {
               $reports[] = $Throwable->getMessage();
            })]
         );
         $Skills = [];
         $cursor = null;
         do {
            $Result = json_decode($Helpers['call']($MCP, 'skills/list', $cursor === null ? [] : ['cursor' => $cursor]), true)['result'];
            foreach ($Result['skills'] as $Entry) {
               $Skills[$Entry['frontmatter']['name']] = $Entry['frontmatter'];
            }
            $cursor = $Result['nextCursor'] ?? null;
         }
         while ($cursor !== null);

         // @ Read as written
         foreach ($valid as $name => [$body, $Expected]) {
            yield assert(
               assertion: ($Skills[$name] ?? null) === ['name' => $name] + $Expected,
               description: "frontmatter '{$name}' is read as written"
            );
         }
         yield assert(
            assertion: ($Skills['crlf-bom'] ?? null) === ['name' => 'crlf-bom', 'description' => 'Windows lines.'],
            description: 'CRLF line breaks and a UTF-8 BOM are tolerated'
         );

         // @ Refused, each reported with what to fix
         foreach ($refused as $name => [$body, $word]) {
            $report = '';
            foreach ($reports as $message) {
               if (str_contains($message, "'{$name}'")) {
                  $report = $message;
               }
            }
            yield assert(
               assertion: isset($Skills[$name]) === false && str_contains($report, $word),
               description: "frontmatter '{$name}' leaves the skill out, reported ('{$word}')"
            );
         }
         foreach (['r-mismatch', 'r-no-frontmatter', 'r-unterminated'] as $name) {
            yield assert(
               assertion: isset($Skills[$name]) === false,
               description: "'{$name}' is left out (name not its directory, no frontmatter, unterminated)"
            );
         }
         yield assert(
            assertion: count($Skills) === count($valid) + 1,
            description: 'only the readable skills are listed'
         );
      }
      finally {
         $Helpers['remove']($root);
      }
   }
);

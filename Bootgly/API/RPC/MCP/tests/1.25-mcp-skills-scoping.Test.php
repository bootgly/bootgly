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


use function array_intersect;
use function array_map;
use function assert;
use function base64_decode;
use function base64_encode;
use function ceil;
use function count;
use function in_array;
use function json_decode;
use function rtrim;
use function sprintf;
use function str_pad;
use function strlen;
use function strtr;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP;


/**
 * The `skills/list` pages are made of the skills this call may see: a
 * denied skill is never counted, never named by a cursor and never the
 * reason for one — so no cursor, forged or given, and no page size tells a
 * caller that a hidden skill exists.
 */
return new Test(
   description: 'RPC\MCP\Skills: paging scoped by the Authorizer — cursors never name a hidden skill',
   test: function () {
      // !
      $Helpers = require __DIR__ . '/skills.php';
      $Call = $Helpers['call'];
      $root = Temporaries::reserve('mcp-skills-scoping');
      $files = [];
      for ($index = 1; $index <= 60; $index++) {
         $name = sprintf('s%02d', $index);
         $files["{$name}/SKILL.md"] = "---\nname: {$name}\ndescription: Skill {$name}.\n---\n";
      }
      $files['secret-plan/SKILL.md'] = "---\nname: secret-plan\ndescription: Hidden.\n---\n";
      $Decode = static function (string $cursor): string {
         $padded = str_pad(strtr($cursor, '-_', '+/'), (int) (4 * ceil(strlen($cursor) / 4)), '=');

         return (string) base64_decode($padded, true);
      };
      $Mark = static fn (string $name): string => rtrim(strtr(base64_encode("v1:{$name}"), '+/', '-_'), '=');
      $Names = static fn (array $Result): array => array_map(
         static fn (array $Skill): string => $Skill['frontmatter']['name'],
         $Result['skills']
      );

      try {
         $Helpers['write']($root, $files);
         $hidden = ['s49', 's50', 'secret-plan'];
         $MCP = new MCP(
            name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true,
            Extensions: [new Skills($root, Authorizer: static fn (string $name, mixed $context): bool
               => $context === 'admin' || (($context === 'guest' && in_array($name, $hidden, true) === false)
                  || ($context === 'short' && $name <= 's50')))]
         );

         // @ A guest: 61 skills, three hidden — two at the page boundary, one last
         $First = json_decode($Call($MCP, 'skills/list', [], 'guest'), true)['result'];
         $Second = json_decode($Call($MCP, 'skills/list', ['cursor' => $First['nextCursor'] ?? ''], 'guest'), true)['result'];
         $names = [...$Names($First), ...$Names($Second)];
         yield assert(
            assertion: count($First['skills']) === 50 && $Decode($First['nextCursor'] ?? '') === 'v1:s52',
            description: 'a full page counts only listed skills; its cursor names the last listed one, never a hidden one'
         );
         yield assert(
            assertion: count($Second['skills']) === 8 && isset($Second['nextCursor']) === false
               && count($names) === 58 && array_intersect($names, $hidden) === [],
            description: 'the last page ends with no cursor: the hidden skill after it is not hinted'
         );

         // @ A forged cursor just before a hidden name moves past it silently
         $Forged = json_decode($Call($MCP, 'skills/list', ['cursor' => $Mark('s48')], 'guest'), true)['result'];
         yield assert(
            assertion: $Names($Forged) === ['s51', 's52', 's53', 's54', 's55', 's56', 's57', 's58', 's59', 's60']
               && isset($Forged['nextCursor']) === false,
            description: 'a forged cursor lists only what the caller may see, and names nothing'
         );
         $Probe = json_decode($Call($MCP, 'skills/list', ['cursor' => $Mark('s60')], 'guest'), true)['result'];
         yield assert(
            assertion: $Probe['skills'] === [] && isset($Probe['nextCursor']) === false,
            description: 'a cursor after the last visible skill answers an empty page, whatever is hidden after it'
         );

         // @ A full page followed only by hidden skills: no cursor
         $Short = json_decode($Call($MCP, 'skills/list', [], 'short'), true)['result'];
         yield assert(
            assertion: count($Short['skills']) === 50 && isset($Short['nextCursor']) === false,
            description: 'a full page with only hidden skills after it carries no cursor'
         );

         // @ The admin sees every skill, in two pages
         $All = json_decode($Call($MCP, 'skills/list', [], 'admin'), true)['result'];
         $Rest = json_decode($Call($MCP, 'skills/list', ['cursor' => $All['nextCursor'] ?? ''], 'admin'), true)['result'];
         yield assert(
            assertion: count($All['skills']) === 50 && $Decode($All['nextCursor'] ?? '') === 'v1:s50'
               && count($Rest['skills']) === 11 && $Names($Rest)[10] === 'secret-plan',
            description: 'a caller allowed everything pages through all 61 skills'
         );
      }
      finally {
         $Helpers['remove']($root);
      }
   }
);

<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Validation\Schema;
use Bootgly\ADI\Validation\Schema\Pointer;


return new Test(
   description: 'It should resolve local $defs/$ref, evaluate combinators/conditionals, run two-stage $stages and extract annotations',
   test: new Assertions(Case: function (): Generator {
      // @ $defs / definitions, RFC 6901 §6 escaping (`~1`, `~0`, `~01`, `%20`, `%25`, `%2F`), Draft 2020-12 siblings beside $ref
      $refSchema = [
         '$defs' => [
            'a/b~c' => ['type' => 'string', 'minLength' => 2],
            '~1' => ['type' => 'string', 'const' => 'tilde-one'],
            'with space' => ['type' => 'integer', 'minimum' => 1],
            '100%real' => ['type' => 'string', 'minLength' => 1],
            'a%20b' => ['type' => 'integer', 'const' => 99],
            'a b' => ['type' => 'integer', 'const' => 11],
            'nested' => [
               'type' => 'object',
               'properties' => [
                  'leaf' => ['type' => 'string', 'const' => 'pct-slash'],
               ],
            ],
            'never' => false,
         ],
         'definitions' => [
            'legacy' => ['type' => 'boolean'],
         ],
         'type' => 'object',
         'properties' => [
            'slash' => ['$ref' => '#/$defs/a~1b~0c', 'maxLength' => 4],
            'tildeOne' => ['$ref' => '#/$defs/~01'],
            'spaced' => ['$ref' => '#/$defs/with%20space'],
            'pct' => ['$ref' => '#/$defs/100%25real'],
            'pctEncoded' => ['$ref' => '#/$defs/a%2520b'],
            'pctSpace' => ['$ref' => '#/$defs/a%20b'],
            'pctSlash' => ['$ref' => '#/$defs/nested%2Fproperties%2Fleaf'],
            'encodedRootSlash' => ['$ref' => '#%2F$defs%2F100%25real'],
            'flag' => ['$ref' => '#/definitions/legacy'],
            'forbidden' => ['$ref' => '#/$defs/never'],
         ],
      ];

      yield new Assertion(description: 'Local $ref resolves $defs, definitions, RFC 6901 §6 escapes (incl. %25, %2F, ~01) and Draft 2020-12 siblings')
         ->expect([
            Schema::check($refSchema, [
               'slash' => 'ok',
               'tildeOne' => 'tilde-one',
               'spaced' => 5,
               'pct' => 'yes',
               'pctEncoded' => 99,
               'pctSpace' => 11,
               'pctSlash' => 'pct-slash',
               'encodedRootSlash' => 'also-ok',
               'flag' => true,
            ]),
            Schema::check($refSchema, [
               'slash' => 'toolong',
               'spaced' => 0,
               'pctEncoded' => 11,
               'flag' => 'no',
               'forbidden' => 1,
            ]),
            Schema::check($refSchema, ['slash' => 'x']),
         ])
         ->to->be([
            [],
            [
               '$.slash: at most 4 characters',
               '$.spaced: minimum 1',
               '$.pctEncoded: must equal 99',
               '$.flag: expected boolean',
               '$.forbidden: schema does not allow any value',
            ],
            ['$.slash: at least 2 characters'],
         ])
         ->assert();

      // @ Direct Pointer::resolve guards + root '#' guarded recursive tree
      $pointerErrors = [];
      foreach (['#/$defs/missing', '#/title', '#/$defs/%FF%FE'] as $badPointer) {
         try {
            Pointer::resolve(['title' => 'doc', '$defs' => []], $badPointer);
            $pointerErrors[] = 'ok';
         }
         catch (InvalidArgumentException) {
            $pointerErrors[] = 'rejected';
         }
      }

      $rootSelfTree = [
         'type' => 'object',
         'required' => ['v'],
         'properties' => [
            'v' => ['type' => 'integer'],
            'next' => ['$ref' => '#'],
         ],
      ];

      yield new Assertion(description: 'Guarded root # recursive tree works and direct Pointer::resolve rejects missing, scalar and invalid UTF-8')
         ->expect([
            Schema::check($rootSelfTree, ['v' => 1, 'next' => ['v' => 2, 'next' => ['v' => 3]]]),
            Schema::check($rootSelfTree, ['v' => 1, 'next' => ['v' => 'bad']]),
            $pointerErrors,
         ])
         ->to->be([
            [],
            ['$.next.v: expected integer'],
            ['rejected', 'rejected', 'rejected'],
         ])
         ->assert();

      // @ Guarded recursive schema (tree via $defs)
      $treeSchema = [
         '$defs' => [
            'node' => [
               'type' => 'object',
               'required' => ['name'],
               'additionalProperties' => false,
               'properties' => [
                  'name' => ['type' => 'string'],
                  'children' => [
                     'type' => 'array',
                     'items' => ['$ref' => '#/$defs/node'],
                  ],
               ],
            ],
         ],
         '$ref' => '#/$defs/node',
      ];

      yield new Assertion(description: 'Guarded recursive $ref validates nested trees and reports deep leaf errors')
         ->expect([
            Schema::check($treeSchema, [
               'name' => 'root',
               'children' => [
                  ['name' => 'a', 'children' => [['name' => 'a1']]],
                  ['name' => 'b'],
               ],
            ]),
            Schema::check($treeSchema, [
               'name' => 'root',
               'children' => [
                  ['name' => 'a', 'children' => [['name' => 42]]],
               ],
            ]),
         ])
         ->to->be([
            [],
            ['$.children[0].children[0].name: expected string'],
         ])
         ->assert();

      // @ Composition: allOf, anyOf, oneOf, not
      yield new Assertion(description: 'allOf, anyOf, oneOf and not follow Draft 2020-12 semantics')
         ->expect([
            Schema::check(['allOf' => [['type' => 'integer', 'minimum' => 5], ['maximum' => 10]]], 7),
            Schema::check(['allOf' => [['type' => 'integer', 'minimum' => 5], ['maximum' => 10]]], 12),
            Schema::check(['anyOf' => [['type' => 'string'], ['type' => 'integer']]], 9),
            Schema::check(['anyOf' => [['type' => 'string'], ['type' => 'integer']]], false),
            Schema::check(['oneOf' => [['type' => 'integer', 'multipleOf' => 3], ['type' => 'integer', 'multipleOf' => 5]]], 9),
            Schema::check(['oneOf' => [['type' => 'integer', 'multipleOf' => 3], ['type' => 'integer', 'multipleOf' => 5]]], 15),
            Schema::check(['oneOf' => [['type' => 'integer', 'multipleOf' => 3], ['type' => 'integer', 'multipleOf' => 5]]], 7),
            Schema::check(['not' => ['type' => 'null']], 'ok'),
            Schema::check(['not' => ['type' => 'null']], null),
         ])
         ->to->be([
            [],
            ['$: maximum 10'],
            [],
            ['$: does not match any allowed schema'],
            [],
            ['$: must match exactly one schema (matched multiple)'],
            ['$: must match exactly one schema (matched 0)'],
            [],
            ['$: must not match forbidden schema'],
         ])
         ->assert();

      // @ P28: if / then / else + const
      $conditional = [
         'type' => 'object',
         'required' => ['kind'],
         'properties' => [
            'kind' => ['type' => 'string', 'enum' => ['video', 'image']],
            'duration' => ['type' => 'number', 'exclusiveMinimum' => 0],
            'width' => ['type' => 'integer', 'minimum' => 1],
         ],
         'if' => [
            'properties' => ['kind' => ['const' => 'video']],
            'required' => ['kind'],
         ],
         'then' => ['required' => ['duration']],
         'else' => ['required' => ['width']],
      ];

      yield new Assertion(description: 'if/then/else selects then or else cleanly, and then/else without if have no effect')
         ->expect([
            Schema::check($conditional, ['kind' => 'video', 'duration' => 12.5]),
            Schema::check($conditional, ['kind' => 'video']),
            Schema::check($conditional, ['kind' => 'image', 'width' => 1920]),
            Schema::check($conditional, ['kind' => 'image']),
            Schema::check(['then' => ['type' => 'integer'], 'else' => ['type' => 'boolean']], 'ignored'),
         ])
         ->to->be([
            [],
            ['$.duration: required'],
            [],
            ['$.width: required'],
            [],
         ])
         ->assert();

      // @ P28: Two-stage discriminated validation (`$stages`)
      $envelope = [
         'type' => 'object',
         'required' => ['engineId', 'coverId'],
         'properties' => [
            'engineId' => ['type' => 'string', 'minLength' => 1],
            'coverId' => ['type' => 'integer', 'minimum' => 1, 'x-ref' => 'creative'],
         ],
      ];
      $stages = [
         'engineId' => [
            'remotion' => [
               '$defs' => [
                  'fps' => ['type' => 'integer', 'enum' => [24, 30, 60]],
               ],
               'type' => 'object',
               'additionalProperties' => false,
               'required' => ['engineId', 'coverId', 'fps', 'voiceId'],
               'properties' => [
                  'engineId' => ['const' => 'remotion'],
                  'coverId' => ['type' => 'integer', 'minimum' => 1, 'x-ref' => 'creative'],
                  'fps' => ['$ref' => '#/$defs/fps'],
                  'voiceId' => ['type' => 'integer', 'minimum' => 1, 'x-ref' => 'primitive:voice'],
               ],
            ],
            'ffmpeg' => [
               'type' => 'object',
               'additionalProperties' => false,
               'required' => ['engineId', 'coverId', 'codec'],
               'properties' => [
                  'engineId' => ['const' => 'ffmpeg'],
                  'coverId' => ['type' => 'integer', 'minimum' => 1, 'x-ref' => 'creative'],
                  'codec' => ['type' => 'string', 'enum' => ['h264', 'vp9']],
               ],
            ],
         ],
      ];

      yield new Assertion(description: 'Two-stage $stages validates envelope first, then discriminator-selected schema')
         ->expect([
            Schema::check($envelope, ['engineId' => 'remotion', 'coverId' => 10, 'fps' => 30, 'voiceId' => 7], $stages),
            Schema::check($envelope, (object) ['engineId' => 'ffmpeg', 'coverId' => 10, 'codec' => 'h264'], $stages),
            Schema::check($envelope, ['engineId' => 'remotion'], $stages),
            Schema::check($envelope, ['engineId' => 'unknown', 'coverId' => 10], $stages),
            Schema::check($envelope, ['engineId' => 'remotion', 'coverId' => 10, 'fps' => 25, 'voiceId' => 7, 'extra' => 1], $stages),
         ])
         ->to->be([
            [],
            [],
            ['$.coverId: required'],
            ['$.engineId: unsupported discriminator value'],
            ['$.fps: must be one of [24,30,60]', '$.extra: unknown property'],
         ])
         ->assert();

      // @ Multi-discriminator $stages
      $multiStages = [
         'region' => [
            'br' => ['properties' => ['currency' => ['const' => 'BRL']], 'required' => ['currency']],
         ],
         'tier' => [
            'pro' => ['properties' => ['seats' => ['type' => 'integer', 'minimum' => 2]], 'required' => ['seats']],
         ],
      ];

      yield new Assertion(description: 'Multiple discriminators in $stages run every matched stage schema')
         ->expect([
            Schema::check(['type' => 'object'], ['region' => 'br', 'tier' => 'pro', 'currency' => 'BRL', 'seats' => 5], $multiStages),
            Schema::check(['type' => 'object'], ['region' => 'br', 'tier' => 'pro', 'currency' => 'USD', 'seats' => 1], $multiStages),
            Schema::check(['type' => 'object'], ['region' => 'br'], $multiStages),
         ])
         ->to->be([
            [],
            ['$.currency: must equal "BRL"', '$.seats: minimum 2'],
            ['$.currency: required', '$.tier: required'],
         ])
         ->assert();

      // @ P28: Schema::extract() across $ref, arrays, prefixItems, contains, additionalProperties, allOf, anyOf, oneOf, if/then/else and $stages
      $extractSchema = [
         '$defs' => [
            'creativeRef' => ['type' => 'integer', 'minimum' => 1, 'x-ref' => 'creative'],
         ],
         'type' => 'object',
         'properties' => [
            'engineId' => ['type' => 'string'],
            'coverId' => ['$ref' => '#/$defs/creativeRef'],
            'optionalId' => [
               'anyOf' => [
                  ['type' => 'null'],
                  ['$ref' => '#/$defs/creativeRef'],
               ],
            ],
            'clips' => [
               'type' => 'array',
               'items' => [
                  'type' => 'object',
                  'properties' => [
                     'assetId' => ['type' => 'integer', 'x-ref' => 'version:asset'],
                  ],
               ],
            ],
            'pair' => [
               'type' => 'array',
               'prefixItems' => [
                  ['type' => 'integer', 'x-ref' => 'primary'],
               ],
               'items' => ['type' => 'integer', 'x-ref' => 'secondary'],
            ],
            'featured' => [
               'type' => 'array',
               'contains' => [
                  'type' => 'object',
                  'required' => ['heroId'],
                  'properties' => [
                     'heroId' => ['type' => 'integer', 'x-ref' => 'hero'],
                  ],
               ],
            ],
            'extras' => [
               'type' => 'object',
               'additionalProperties' => ['type' => 'integer', 'x-ref' => 'dynamic'],
            ],
            'mode' => ['type' => 'string'],
            'fallbackId' => ['type' => 'integer'],
         ],
         'allOf' => [
            [
               'properties' => [
                  'allOfId' => ['type' => 'integer', 'x-ref' => 'all-of'],
               ],
            ],
         ],
         'if' => [
            'properties' => ['mode' => ['const' => 'live']],
            'required' => ['mode'],
         ],
         'then' => [
            'properties' => [
               'fallbackId' => ['type' => 'integer', 'x-ref' => 'live-fallback'],
            ],
         ],
         'else' => [
            'properties' => [
               'fallbackId' => ['type' => 'integer', 'x-ref' => 'vod-fallback'],
            ],
         ],
      ];

      $payload = [
         'engineId' => 'remotion',
         'coverId' => 10,
         'optionalId' => 20,
         'clips' => [
            ['assetId' => 101],
            ['assetId' => 102],
         ],
         'pair' => [301, 302],
         'featured' => [
            ['label' => 'skip'],
            ['heroId' => 350],
         ],
         'extras' => ['slotA' => 401],
         'mode' => 'live',
         'fallbackId' => 501,
         'allOfId' => 601,
         'voiceId' => 7,
      ];

      yield new Assertion(description: 'extract() resolves $ref, arrays, prefixItems, contains, additionalProperties, allOf, anyOf, if/then and $stages without duplicates')
         ->expect(Schema::extract($extractSchema, $payload, 'x-ref', $stages))
         ->to->be([
            ['path' => '$.coverId', 'annotation' => 'creative', 'value' => 10],
            ['path' => '$.optionalId', 'annotation' => 'creative', 'value' => 20],
            ['path' => '$.clips[0].assetId', 'annotation' => 'version:asset', 'value' => 101],
            ['path' => '$.clips[1].assetId', 'annotation' => 'version:asset', 'value' => 102],
            ['path' => '$.pair[0]', 'annotation' => 'primary', 'value' => 301],
            ['path' => '$.pair[1]', 'annotation' => 'secondary', 'value' => 302],
            ['path' => '$.featured[1].heroId', 'annotation' => 'hero', 'value' => 350],
            ['path' => '$.extras.slotA', 'annotation' => 'dynamic', 'value' => 401],
            ['path' => '$.allOfId', 'annotation' => 'all-of', 'value' => 601],
            ['path' => '$.fallbackId', 'annotation' => 'live-fallback', 'value' => 501],
            ['path' => '$.voiceId', 'annotation' => 'primitive:voice', 'value' => 7],
         ])
         ->assert();

      // @ R1-09: canonical instance-pointer deduplication prevents dotted/bracketed key collisions
      $collisionSchema = [
         'type' => 'object',
         'properties' => [
            'a.b' => ['type' => 'integer', 'x-ref' => 'creative'],
            'a' => [
               'type' => 'object',
               'properties' => [
                  'b' => ['type' => 'integer', 'x-ref' => 'creative'],
               ],
            ],
            'items[0]' => ['type' => 'integer', 'x-ref' => 'creative'],
            'items' => [
               'type' => 'array',
               'items' => ['type' => 'integer', 'x-ref' => 'creative'],
            ],
         ],
      ];

      yield new Assertion(description: 'extract() deduplicates by canonical instance pointer so dotted and bracketed sibling keys never collide')
         ->expect(Schema::extract($collisionSchema, ['a.b' => 1, 'a' => ['b' => 2], 'items[0]' => 3, 'items' => [4]], 'x-ref'))
         ->to->be([
            ['path' => '$.a.b', 'annotation' => 'creative', 'value' => 1],
            ['path' => '$.a.b', 'annotation' => 'creative', 'value' => 2],
            ['path' => '$.items[0]', 'annotation' => 'creative', 'value' => 3],
            ['path' => '$.items[0]', 'annotation' => 'creative', 'value' => 4],
         ])
         ->assert();

      // @ extract() oneOf (0, 1, 2 matches), boolean schemas, stdClass, falsy annotations, unmatched/non-object stages
      $oneOfExtract = [
         'oneOf' => [
            ['type' => 'integer', 'multipleOf' => 3, 'x-ref' => 'three'],
            ['type' => 'integer', 'multipleOf' => 5, 'x-ref' => 'five'],
         ],
      ];
      $vodPayload = (object) [
         'optionalId' => null,
         'mode' => 'vod',
         'fallbackId' => 502,
      ];

      yield new Assertion(description: 'extract() handles oneOf (0/1/2 matches), boolean schemas, else branch, stdClass, falsy annotations and unmatched stages')
         ->expect([
            Schema::extract($oneOfExtract, 7, 'x-ref'),
            Schema::extract($oneOfExtract, 9, 'x-ref'),
            Schema::extract($oneOfExtract, 15, 'x-ref'),
            Schema::extract(true, ['a' => 1], 'x-ref'),
            Schema::extract(false, ['a' => 1], 'x-ref'),
            Schema::extract($extractSchema, $vodPayload, 'x-ref', $stages),
            Schema::extract(['x-ref' => 'root'], 'scalar-not-object', 'x-ref', $stages),
            Schema::extract(
               ['properties' => ['a' => ['x-flag' => false], 'b' => ['x-flag' => null]]],
               ['a' => 1, 'b' => 2],
               'x-flag',
               path: '$root'
            ),
         ])
         ->to->be([
            [],
            [['path' => '$', 'annotation' => 'three', 'value' => 9]],
            [],
            [],
            [],
            [['path' => '$.fallbackId', 'annotation' => 'vod-fallback', 'value' => 502]],
            [['path' => '$', 'annotation' => 'root', 'value' => 'scalar-not-object']],
            [
               ['path' => '$root.a', 'annotation' => false, 'value' => 1],
               ['path' => '$root.b', 'annotation' => null, 'value' => 2],
            ],
         ])
         ->assert();

      // @ R2-04 + R3-05: extract() resolves concrete empty-[] interpretation in parity with check()
      $ifChoiceExtract = [
         'if' => ['type' => 'object'],
         'then' => ['x-ref' => 'obj-branch'],
         'else' => ['x-ref' => 'arr-branch'],
      ];
      $dualArrayWins = [
         'type' => ['object', 'array'],
         'required' => ['id'],
         'if' => ['type' => 'object'],
         'then' => ['x-ref' => 'obj-only'],
         'else' => ['x-ref' => 'arr-only'],
      ];
      $dualObjectWins = [
         'type' => ['object', 'array'],
         'minItems' => 1,
         'if' => ['type' => 'object'],
         'then' => ['x-ref' => 'obj-only'],
         'else' => ['x-ref' => 'arr-only'],
      ];
      $explicitObjectExtract = [
         'type' => 'object',
         'if' => ['minItems' => 1],
         'then' => ['x-ref' => 'obj-only'],
         'else' => ['x-ref' => 'arr-only'],
      ];
      $refObjectInvalidExtract = [
         '$defs' => [
            'obj' => [
               'type' => 'object',
               'required' => ['id'],
               'if' => ['type' => 'object'],
               'then' => ['x-ref' => 'ref-obj'],
            ],
         ],
         '$ref' => '#/$defs/obj',
      ];
      $ifNoLeakExtract = [
         'if' => ['type' => 'object', 'required' => ['id']],
         'then' => ['x-ref' => 'then-branch'],
         'else' => [
            'if' => ['type' => 'array'],
            'then' => ['x-ref' => 'else-array'],
         ],
      ];

      $EmptyObject = new stdClass;

      // # R4-03: composed multi-`type: object` allOf parity between check() and extract()
      $composedObjectExtract = [
         'allOf' => [
            ['type' => 'object'],
            ['type' => 'object', 'required' => ['id']],
            [
               'if' => ['type' => 'object'],
               'then' => ['x-ref' => 'obj-only'],
               'else' => ['x-ref' => 'arr-only'],
            ],
         ],
      ];

      // # R5-02: double-type-mismatch empty-[] tie-breaker parity between check() and extract()
      $doubleTypeIf = [
         'if' => ['type' => 'object'],
         'then' => ['type' => 'string', 'x-ref' => 'then-obj'],
         'else' => ['type' => 'integer', 'x-ref' => 'else-arr'],
      ];

      // # R4-04 + R5-03: Stage-2 integer discriminator promotes lossless integral floats in [-2^63, 2^63) and rejects out-of-range/non-finite
      $intStages = [
         'version' => [
            0 => [
               'type' => 'object',
               'required' => ['assetId'],
               'properties' => [
                  'assetId' => ['type' => 'integer', 'x-ref' => 'v0-asset'],
               ],
            ],
            1 => [
               'type' => 'object',
               'required' => ['assetId'],
               'properties' => [
                  'assetId' => ['type' => 'integer', 'x-ref' => 'v1-asset'],
               ],
            ],
            PHP_INT_MIN => [
               'type' => 'object',
               'required' => ['assetId'],
               'properties' => [
                  'assetId' => ['type' => 'integer', 'x-ref' => 'vmin-asset'],
               ],
            ],
         ],
      ];

      yield new Assertion(description: 'extract() resolves concrete empty-[] kind in exact parity with check() and promotes integral float Stage-2 discriminators')
         ->expect([
            Schema::extract($ifChoiceExtract, [], 'x-ref'),
            Schema::extract($ifChoiceExtract, $EmptyObject, 'x-ref'),
            Schema::extract($dualArrayWins, [], 'x-ref'),
            Schema::extract($dualObjectWins, [], 'x-ref'),
            Schema::extract($explicitObjectExtract, [], 'x-ref'),
            Schema::extract($explicitObjectExtract, $EmptyObject, 'x-ref'),
            Schema::extract($refObjectInvalidExtract, [], 'x-ref'),
            Schema::extract($composedObjectExtract, [], 'x-ref'),
            Schema::extract($ifNoLeakExtract, [], 'x-ref'),
            Schema::check($doubleTypeIf, []),
            Schema::extract($doubleTypeIf, [], 'x-ref'),
            Schema::check(['type' => 'object'], ['version' => 1.0, 'assetId' => 42], $intStages),
            Schema::check(['type' => 'object'], ['version' => -0.0, 'assetId' => 7], $intStages),
            Schema::check(['type' => 'object'], ['version' => (float) PHP_INT_MIN, 'assetId' => 9], $intStages),
            Schema::check(['type' => 'object'], ['version' => 1.5, 'assetId' => 42], $intStages),
            Schema::check(['type' => 'object'], ['version' => 9223372036854775808.0, 'assetId' => 42], $intStages),
            Schema::check(['type' => 'object'], ['version' => NAN, 'assetId' => 42], $intStages),
            Schema::check(['type' => 'object'], ['version' => INF, 'assetId' => 42], $intStages),
            Schema::extract(['type' => 'object'], ['version' => 1.0, 'assetId' => 42], 'x-ref', $intStages),
            Schema::extract(['type' => 'object'], ['version' => -0.0, 'assetId' => 7], 'x-ref', $intStages),
            Schema::extract(['type' => 'object'], ['version' => (float) PHP_INT_MIN, 'assetId' => 9], 'x-ref', $intStages),
            Schema::extract(['type' => 'object'], ['version' => 1.5, 'assetId' => 42], 'x-ref', $intStages),
            Schema::extract(['type' => 'object'], ['version' => 9223372036854775808.0, 'assetId' => 42], 'x-ref', $intStages),
         ])
         ->to->be([
            [['path' => '$', 'annotation' => 'arr-branch', 'value' => []]],
            [['path' => '$', 'annotation' => 'obj-branch', 'value' => $EmptyObject]],
            [['path' => '$', 'annotation' => 'arr-only', 'value' => []]],
            [['path' => '$', 'annotation' => 'obj-only', 'value' => []]],
            [['path' => '$', 'annotation' => 'obj-only', 'value' => []]],
            [['path' => '$', 'annotation' => 'obj-only', 'value' => $EmptyObject]],
            [['path' => '$', 'annotation' => 'ref-obj', 'value' => []]],
            [['path' => '$', 'annotation' => 'obj-only', 'value' => []]],
            [['path' => '$', 'annotation' => 'else-array', 'value' => []]],
            ['$: expected string'],
            [['path' => '$', 'annotation' => 'then-obj', 'value' => []]],
            [],
            [],
            [],
            ['$.version: unsupported discriminator value'],
            ['$.version: unsupported discriminator value'],
            ['$.version: unsupported discriminator value'],
            ['$.version: unsupported discriminator value'],
            [['path' => '$.assetId', 'annotation' => 'v1-asset', 'value' => 42]],
            [['path' => '$.assetId', 'annotation' => 'v0-asset', 'value' => 7]],
            [['path' => '$.assetId', 'annotation' => 'vmin-asset', 'value' => 9]],
            [],
            [],
         ])
         ->assert();
   })
);

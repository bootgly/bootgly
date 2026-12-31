<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC\Tests;


use const PHP_INT_MAX;
use function assert;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function str_contains;
use function var_dump;
use InvalidArgumentException;
use ReflectionMethod;
use SensitiveParameter;
use SensitiveParameterValue;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Timeout;


return new Test(
   description: 'gRPC Metadata (ASCII/-bin validation, multi-value, Redactable secrets) and Timeout wire codec',
   test: function () {
      // # Metadata constructor with valid multi-value & raw -bin entries + invalid shapes on __construct & import
      $Constructed = new Metadata([
         'x-a' => '1',
         'x-b' => ['2', '3'],
         'k-bin' => "\x00\xFF",
         '123' => 'numeric-key',
      ]);
      $NumericReimported = Metadata::import($Constructed->export());
      $invalidShapes = [
         ['' => 'empty-key'],
         ['x-a' => []],
         ['x-a' => [123]],
         ['x-a' => 123],
      ];
      $ctorShapesOk = true;
      $importShapesOk = true;
      foreach ($invalidShapes as $badShape) {
         try {
            new Metadata($badShape);
            $ctorShapesOk = false;
            break;
         }
         catch (InvalidArgumentException) {
            // expected
         }
         try {
            Metadata::import($badShape);
            $importShapesOk = false;
            break;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }
      yield assert(
         assertion: $Constructed->get('x-a') === '1'
            && $Constructed->list('x-b') === ['2', '3']
            && $Constructed->get('k-bin') === "\x00\xFF"
            && $Constructed->get('123') === 'numeric-key'
            && $NumericReimported->get('123') === 'numeric-key'
            && $ctorShapesOk === true
            && $importShapesOk === true,
         description: 'Metadata::__construct() accepts valid decoded maps (including numeric keys) and both __construct()/import() reject malformed shapes'
      );

      // # Metadata multi-value ASCII + binary round-trip & set() validation/replacement
      $Meta = new Metadata;
      $Meta->add('x-trace-id', 'trace-1')
         ->add('x-trace-id', 'trace-2')
         ->add('x-empty', '')
         ->add('a.b_c-1', 'hello world')
         ->add('payload-bin', "\x00\x01\x02\xFE\xFF")
         ->add('payload-bin', '')
         ->set('x-single', 'first')
         ->set('x-single', 'replaced')
         ->set('raw-bin', "\x00\x01")
         ->set('raw-bin', "\xFE\xFF");

      $setRejectsOk = true;
      foreach ([
         [':path', '/svc/Method'],
         ['grpc-timeout', '1S'],
         ['x-crlf', "bad\r\nval"],
         ['x-utf8', 'café'],
      ] as [$k, $v]) {
         try {
            (new Metadata)->set($k, $v);
            $setRejectsOk = false;
            break;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }

      $exported = $Meta->export();
      $Reimported = Metadata::import($exported);

      $expectedAll = [
         'x-trace-id' => ['trace-1', 'trace-2'],
         'x-empty' => [''],
         'a.b_c-1' => ['hello world'],
         'payload-bin' => ["\x00\x01\x02\xFE\xFF", ''],
         'x-single' => ['replaced'],
         'raw-bin' => ["\xFE\xFF"],
      ];

      yield assert(
         assertion: $Meta->count === 6
            && $Meta->empty === false
            && $Meta->get('x-trace-id') === 'trace-1'
            && $Meta->list('x-trace-id') === ['trace-1', 'trace-2']
            && $Meta->get('x-single') === 'replaced'
            && $Meta->list('raw-bin') === ["\xFE\xFF"]
            && $Meta->list('x-missing') === []
            && $Meta->get('x-missing') === null
            && $exported['x-trace-id'] === ['trace-1', 'trace-2']
            && $exported['x-single'] === 'replaced'
            && $exported['payload-bin'] === ['AAEC/v8', '']
            && $exported['raw-bin'] === '/v8'
            && $Meta->list() === $expectedAll
            && $Reimported->list() === $expectedAll
            && $setRejectsOk === true,
         description: 'Metadata preserves multi-value ASCII and raw -bin entries across set(), list(), export() and import()'
      );

      $Meta->delete('x-single');
      yield assert(
         assertion: $Meta->get('x-single') === null && $Meta->count === 5,
         description: 'Metadata::delete() removes all values for a key'
      );

      // # Key grammar, pseudo-header and reserved grpc-* enforcement
      $badKeys = [
         '',
         ':path',
         ':authority',
         'X-Upper',
         'bad key',
         'bad/key',
         "bad\r\nkey",
         'grpc-timeout',
         'grpc-status',
         'grpc-encoding',
         'grpc-status-details-bin',
      ];
      $badKeysRejected = true;
      foreach ($badKeys as $badKey) {
         try {
            (new Metadata)->add($badKey, 'val');
            $badKeysRejected = false;
            break;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }

      // Wire import rejects grpc-* by default, allows with reserved: true, always rejects :pseudo
      $wireReservedOk = false;
      try {
         Metadata::import(['grpc-encoding' => 'gzip']);
      }
      catch (InvalidArgumentException) {
         $wireReservedOk = true;
      }

      $ReservedMeta = Metadata::import(['grpc-encoding' => 'gzip', 'grpc-status-details-bin' => 'AQ=='], reserved: true);
      $pseudoRejectedEvenReserved = false;
      try {
         Metadata::import([':status' => '200'], reserved: true);
      }
      catch (InvalidArgumentException) {
         $pseudoRejectedEvenReserved = true;
      }

      yield assert(
         assertion: $badKeysRejected === true
            && $wireReservedOk === true
            && $ReservedMeta->get('grpc-encoding') === 'gzip'
            && $ReservedMeta->get('grpc-status-details-bin') === "\x01"
            && $pseudoRejectedEvenReserved === true,
         description: 'Metadata enforces lowercase [0-9a-z_.-]+ keys, forbids :pseudo-headers and reserves grpc-*'
      );

      // # ASCII value validation
      $badAsciiValues = [
         ' leading',
         'trailing ',
         ' ',
         "tab\there",
         "cr\rhere",
         "lf\nhere",
         "nul\x00here",
         "del\x7Fhere",
         'café',
      ];
      $badAsciiRejected = true;
      foreach ($badAsciiValues as $badVal) {
         try {
            (new Metadata)->add('x-val', $badVal);
            $badAsciiRejected = false;
            break;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }
      yield assert(
         assertion: $badAsciiRejected === true,
         description: 'Metadata rejects non-printable ASCII, control bytes, non-ASCII UTF-8 and leading/trailing spaces'
      );

      // # Binary (-bin) padded/unpadded/comma-joined base64 decode & strict O(1) RFC 4648 §3.5 canonical refusal
      $BinMeta = Metadata::import([
         'a-bin' => 'AQ==',
         'b-bin' => 'AQ',
         'c-bin' => 'AQI=',
         'd-bin' => 'AQI',
         'e-bin' => 'AQID, BAUG',
         'f-bin' => '',
         'g-bin' => 'Aw==',
         'h-bin' => 'AA8=',
      ]);
      $badBase64 = [
         'A',
         'AAAAA',
         'AQ=',
         'A===',
         '====',
         'AQ=A',
         'AR',
         'AR==',
         'AAB',
         'AAB=',
         'AQ!@',
         'AQ-_',
         ' AQ==',
         'AQ== ',
         'AQ,',
         ',AQ',
         'AQ,,Ag',
         "AQ\n==",
      ];
      $badBase64Rejected = true;
      foreach ($badBase64 as $badB64) {
         try {
            Metadata::import(['x-bin' => $badB64]);
            $badBase64Rejected = false;
            break;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }
      yield assert(
         assertion: $BinMeta->get('a-bin') === "\x01"
            && $BinMeta->get('b-bin') === "\x01"
            && $BinMeta->get('c-bin') === "\x01\x02"
            && $BinMeta->get('d-bin') === "\x01\x02"
            && $BinMeta->list('e-bin') === ["\x01\x02\x03", "\x04\x05\x06"]
            && $BinMeta->get('f-bin') === ''
            && $BinMeta->get('g-bin') === "\x03"
            && $BinMeta->get('h-bin') === "\x00\x0F"
            && $badBase64Rejected === true,
         description: 'Metadata::import() accepts padded/unpadded/comma-joined base64 and rejects malformed or non-canonical payloads'
      );

      // # Redactable + #[Secret] + #[SensitiveParameter] secret leak protection
      $Secrets = new Metadata;
      $Secrets->add('authorization', 'Bearer jwt-top-secret-999')
         ->add('proxy-authorization', 'Basic cHJveHk6c2VjcmV0')
         ->add('cookie', 'sid=cookie-secret-val')
         ->add('set-cookie', 'sid=set-cookie-secret')
         ->add('x-api-key', 'api-key-secret-777')
         ->add('x-auth-token', 'auth-token-secret-888')
         ->add('custom-secret', 'custom-secret-555')
         ->add('creds-bin', "binary-secret-token-\x00\xFF");

      ob_start();
      var_dump($Secrets);
      $varDump = (string) ob_get_clean();
      $printR = print_r($Secrets, true);

      $SecretStatus = new Status(Codes::Unauthenticated, 'expired', $Secrets);
      ob_start();
      var_dump($SecretStatus);
      $statusDump = (string) ob_get_clean();

      $leaked = false;
      foreach ([
         'jwt-top-secret-999',
         'cHJveHk6c2VjcmV0',
         'cookie-secret-val',
         'set-cookie-secret',
         'api-key-secret-777',
         'auth-token-secret-888',
         'custom-secret-555',
         'binary-secret-token',
      ] as $needle) {
         if (
            str_contains($varDump, $needle)
            || str_contains($printR, $needle)
            || str_contains($statusDump, $needle)
         ) {
            $leaked = true;
            break;
         }
      }

      // Check #[SensitiveParameter] on every secret-carrying frame and zero trace leaks
      $traceMasked = false;
      try {
         (new Metadata)->add('authorization', "Bearer trace-secret-leak\n");
      }
      catch (InvalidArgumentException $Error) {
         $trace = $Error->getTrace();
         $hasArgs = isset($trace[0]['args']) || isset($trace[1]['args']);
         $argsOk = $hasArgs === false
            || (
               isset($trace[0]['args'][1]) && $trace[0]['args'][1] instanceof SensitiveParameterValue
               && isset($trace[1]['args'][1]) && $trace[1]['args'][1] instanceof SensitiveParameterValue
            );
         $traceMasked = $argsOk && str_contains($Error->getTraceAsString(), 'trace-secret-leak') === false;
      }

      $sensitiveAttrsOk = true;
      foreach ([
         [Metadata::class, '__construct', 0],
         [Metadata::class, 'add', 1],
         [Metadata::class, 'set', 1],
         [Metadata::class, 'import', 0],
         [Metadata::class, 'check', 1],
         [Metadata::class, 'decode', 1],
         [Status::class, 'import', 0],
      ] as [$class, $method, $paramIndex]) {
         $Params = (new ReflectionMethod($class, $method))->getParameters();
         if ($Params[$paramIndex]->getAttributes(SensitiveParameter::class) === []) {
            $sensitiveAttrsOk = false;
            break;
         }
      }

      yield assert(
         assertion: $leaked === false
            && str_contains($varDump, '[redacted]')
            && str_contains($printR, '[redacted]')
            && str_contains($statusDump, '[redacted]')
            && $traceMasked === true
            && $sensitiveAttrsOk === true,
         description: 'Metadata redacts secrets from var_dump(), print_r(), Status dumps and every stack-trace frame'
      );

      // # Timeout::parse() valid units, boundaries and PHP_INT_MAX saturation
      yield assert(
         assertion: Timeout::parse('0n') === 0
            && Timeout::parse('0H') === 0
            && Timeout::parse('42n') === 42
            && Timeout::parse('99999999n') === 99_999_999
            && Timeout::parse('500u') === 500_000
            && Timeout::parse('250m') === 250_000_000
            && Timeout::parse('15S') === 15_000_000_000
            && Timeout::parse('2M') === 120_000_000_000
            && Timeout::parse('99999999M') === 5_999_999_940_000_000_000
            && Timeout::parse('1H') === 3_600_000_000_000
            && Timeout::parse('2562047H') === 9_223_369_200_000_000_000
            && Timeout::parse('2562048H') === PHP_INT_MAX
            && Timeout::parse('99999999H') === PHP_INT_MAX,
         description: 'Timeout::parse() decodes all 6 units in pure integer ns with exact PHP_INT_MAX saturation'
      );

      // # Timeout::parse() invalid inputs
      $badTimeouts = [
         '',
         'n',
         'H',
         '100000000n',
         '100000000H',
         '-1S',
         '+1S',
         ' 1S',
         '1S ',
         '1s',
         '1h',
         '1D',
         '1.5S',
         '12aS',
         "1S\n",
         "1S\x00",
      ];
      $badTimeoutsOk = true;
      foreach ($badTimeouts as $badT) {
         if (Timeout::parse($badT) !== null) {
            $badTimeoutsOk = false;
            break;
         }
      }
      yield assert(
         assertion: $badTimeoutsOk === true,
         description: 'Timeout::parse() returns null on >8 digits, signs, whitespace, wrong case or unknown units'
      );

      // # Timeout::format() unit transitions, ceiling rounding and round-trip invariant
      yield assert(
         assertion: Timeout::format(-100) === '0n'
            && Timeout::format(0) === '0n'
            && Timeout::format(1) === '1n'
            && Timeout::format(99_999_999) === '99999999n'
            && Timeout::format(100_000_000) === '100000u'
            && Timeout::format(100_000_001) === '100001u'
            && Timeout::format(99_999_999_000) === '99999999u'
            && Timeout::format(99_999_999_001) === '100000m'
            && Timeout::format(99_999_999_000_000) === '99999999m'
            && Timeout::format(99_999_999_000_001) === '100000S'
            && Timeout::format(99_999_999_000_000_000) === '99999999S'
            && Timeout::format(99_999_999_000_000_001) === '1666667M'
            && Timeout::format(5_999_999_940_000_000_000) === '99999999M'
            && Timeout::format(5_999_999_940_000_000_001) === '1666667H'
            && Timeout::format(PHP_INT_MAX) === '2562048H'
            && Timeout::parse(Timeout::format(PHP_INT_MAX)) === PHP_INT_MAX,
         description: 'Timeout::format() rounds up across n->u->m->S->M->H without shortening deadlines'
      );

      // Round-trip invariant: parsed(format(ns)) >= ns for all positive budgets
      $rtOk = true;
      foreach ([1, 500, 99_999_999, 100_000_001, 1_500_000_000, 99_999_999_500, 123_456_789_012_345, PHP_INT_MAX] as $ns) {
         $parsed = Timeout::parse(Timeout::format($ns));
         if ($parsed === null || $parsed < $ns) {
            $rtOk = false;
            break;
         }
      }
      yield assert(
         assertion: $rtOk === true,
         description: 'Timeout::parse(Timeout::format($ns)) >= $ns holds across all magnitudes'
      );
   }
);

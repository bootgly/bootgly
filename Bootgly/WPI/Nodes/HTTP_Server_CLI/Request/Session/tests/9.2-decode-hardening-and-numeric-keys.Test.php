<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Tests;


use function assert;
use function base64_encode;
use function bin2hex;
use function count;
use function fclose;
use function fopen;
use function hash;
use function hrtime;
use function is_array;
use function random_bytes;
use function range;
use function serialize;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_contains;
use function strlen;
use Closure;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionProperty;
use stdClass;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Runner as MigrationRunner;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Database;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


return new Test(
   description: 'Session: H-SESS-4 pre-unserialize enum/object/DAG defense and SESS-2 numeric-string root keys + write-time validation across File, Cache and Database',
   test: function () {
      $dir = Temporaries::reserve('session-hsess4-sess2');
      $sqlitePath = "{$dir}/sessions.sqlite";
      $filePath = "{$dir}/file-sessions";
      $cachePath = "{$dir}/cache-sessions";
      $migDir = "{$dir}/migrations";
      $lockFile = "{$dir}/migrations.lock";

      $previousHandler = Handler::$instance;
      $previousLifetime = Session::$lifetime;
      $previousResponse = null;
      $ResponseProp = new ReflectionProperty(HTTP_Server_CLI::class, 'Response');
      if ($ResponseProp->isInitialized()) {
         $previousResponse = $ResponseProp->getValue();
      }
      $FileRef = new ReflectionClass(File::class);
      $fileProps = [];
      foreach (['path', 'secret', 'secretPath', 'scopedPath', 'initialized'] as $name) {
         $P = $FileRef->getProperty($name);
         $fileProps[$name] = [$P, $P->getValue()];
      }

      try {
         Session::$lifetime = 600;
         $ResponseProp->setValue(null, new Response());

         $DB = new SQL(['driver' => 'sqlite', 'database' => $sqlitePath]);
         $Runner = new MigrationRunner($DB, $migDir, $lockFile);
         $Runner->create('create_sessions_table', 'sessions');
         $Runner->up();

         $Clock = new Clock(1_700_000_000);
         $DatabaseHandler = new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'clock' => $Clock,
         ]);
         $CacheHandler = new Cache([
            'driver' => 'file',
            'path' => $cachePath,
            'prefix' => 'sess2:',
            'secret_path' => "{$dir}/cache.key",
         ]);
         $FileHandler = new File(['save_path' => $filePath]);

         // # 1. H-SESS-4: E: enum token never reaches PHP autoloader (direct decode & unsealed DB row)
         $autoloaded = [];
         $Spy = static function (string $class) use (&$autoloaded): void {
            if (str_contains($class, 'SynthHSess4')) {
               $autoloaded[] = $class;
            }
         };
         spl_autoload_register($Spy, true, true);

         $Decode = Closure::bind(
            static fn (string $payload): null|array => Session::decode($payload),
            null,
            Session::class
         );

         try {
            // Exact valid PHP enum/object/serializable syntax (lengths computed dynamically)
            $enumSpec = 'SynthHSess4\\Planted:Case';
            $objSpec = 'SynthHSess4\\Gadget';
            $serSpec = 'SynthHSess4\\Serial';
            $unloadedEnum = 'a:2:{s:2:"ok";i:1;s:1:"e";E:' . strlen($enumSpec) . ":\"{$enumSpec}\";}";
            $loadedEnum = serialize(['ok' => 1, 'ev' => Events::Start]);
            $objectPayload = 'a:1:{s:1:"o";O:' . strlen($objSpec) . ":\"{$objSpec}\":0:{}}";
            $serializablePayload = 'a:1:{s:1:"c";C:' . strlen($serSpec) . ":\"{$serSpec}\":0:{}}";
            $escapedPayload = 'a:1:{S:2:"\6f\6b";i:1;}';

            // Real PHP-serialized R: reference DAG (~372 bytes -> 2^18 = 262,144 logical leaves)
            $dagNode = ['leaf'];
            for ($i = 0; $i < 18; $i++) {
               $dagNext = [&$dagNode, &$dagNode];
               unset($dagNode);
               $dagNode = $dagNext;
               unset($dagNext);
            }
            $dagPayload = serialize(['dag' => $dagNode]);

            // T-02: M-SESS-02 (R: overwritten by duplicate key), M-SESS-03 (lowercase r: value backreference),
            // and M-SESS-08 (decode-path 10,000-node bound)
            $overwrittenRef = 'a:3:{s:1:"a";s:3:"foo";s:1:"b";R:2;s:1:"a";i:1;}';
            $lowerRef = 'a:2:{s:1:"a";s:3:"foo";s:1:"b";r:2;}';
            $lowerOverwrittenRef = 'a:3:{s:1:"a";s:1:"x";s:1:"b";r:2;s:1:"a";i:1;}';
            $decodeTooManyNodes = serialize(range(0, 10_000));
            $decodeMaxNodes = serialize(range(0, 9_998));

            $directUnloaded = $Decode($unloadedEnum);
            $directLoaded = $Decode($loadedEnum);
            $directObject = $Decode($objectPayload);
            $directSerializable = $Decode($serializablePayload);
            $directEscaped = $Decode($escapedPayload);
            $directOverwrittenRef = $Decode($overwrittenRef);
            $directLowerRef = $Decode($lowerRef);
            $directLowerOverwritten = $Decode($lowerOverwrittenRef);
            $directDecodeTooMany = $Decode($decodeTooManyNodes);
            $directDecodeMaxOk = is_array($Decode($decodeMaxNodes));
            $t0 = hrtime(true);
            $directDag = $Decode($dagPayload);
            $dagMs = (hrtime(true) - $t0) / 1_000_000.0;

            // Plant E: and DAG payloads directly in unsealed bootgly_sessions DB rows
            $enumSid = bin2hex(random_bytes(16));
            $dagSid = bin2hex(random_bytes(16));
            $DB->await($DB->query(
               'INSERT INTO "bootgly_sessions" ("id", "revision", "payload", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?)',
               [hash('sha256', $enumSid), bin2hex(random_bytes(32)), base64_encode($unloadedEnum), $Clock->time + 300, $Clock->time]
            ));
            $DB->await($DB->query(
               'INSERT INTO "bootgly_sessions" ("id", "revision", "payload", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?)',
               [hash('sha256', $dagSid), bin2hex(random_bytes(32)), base64_encode($dagPayload), $Clock->time + 300, $Clock->time]
            ));

            Handler::$instance = $DatabaseHandler;
            $EnumSession = new Session($enumSid);
            $DagSession = new Session($dagSid);
            $enumLoaded = $EnumSession->loaded;
            $dagLoaded = $DagSession->loaded;
         }
         finally {
            spl_autoload_unregister($Spy);
         }

         yield assert(
            assertion: $autoloaded === []
               && $directUnloaded === null
               && $directLoaded === null
               && $directObject === null
               && $directSerializable === null
               && $directEscaped === null
               && $directOverwrittenRef === null
               && $directLowerRef === null
               && $directLowerOverwritten === null
               && $directDecodeTooMany === null
               && $directDecodeMaxOk === true
               && $directDag === null
               && $dagMs < 100.0
               && $enumLoaded === false
               && $dagLoaded === false,
            description: "H-SESS-4: E:/O:/C:/S:/R:/r: payloads and decode-path >10,000-node payloads fail closed before unserialize() with 0 autoloader calls (autoloaded="
               . count($autoloaded) . ", dagMs={$dagMs})"
         );

         // # 2. Benign strings containing literal E:/O:/C:/S:/R:/r: markers round-trip cleanly on all 3 handlers
         $mimicData = [
            'enum_text' => 'E:18:"Foo:Bar";',
            'obj_text' => 'O:8:"stdClass":0:{}',
            'ser_text' => 'C:3:"Foo":0:{}',
            'esc_text' => 'S:3:"abc";',
            'ref_text' => 'R:1; and r:2;',
         ];
         $mimicOk = true;
         foreach (['File' => $FileHandler, 'Cache' => $CacheHandler, 'Database' => $DatabaseHandler] as $H) {
            Handler::$instance = $H;
            $sid = bin2hex(random_bytes(16));
            $S1 = new Session($sid);
            $S1->put($mimicData);
            $S1->save();

            $S2 = new Session($sid);
            if ($S2->loaded !== true || $S2->list() !== $mimicData) {
               $mimicOk = false;
            }
         }

         yield assert(
            assertion: $mimicOk === true,
            description: 'H-SESS-4: benign strings containing literal E:/O:/C:/S:/R:/r: substrings round-trip intact on File, Cache and Database'
         );

         // # 3. SESS-2: numeric-string root keys round-trip without dropping session or rotating ID on File, Cache and Database
         $sess2Ok = true;
         foreach (['File' => $FileHandler, 'Cache' => $CacheHandler, 'Database' => $DatabaseHandler] as $name => $H) {
            Handler::$instance = $H;
            $sid = bin2hex(random_bytes(16));
            $S1 = new Session($sid);
            $S1->set('123', 2);
            $S1->set('0', false);
            $S1->set('user_id', 42);
            $S1->set('999', null);
            $S1->put(['456' => 'wizard-step']);
            $S1->save();

            // Simulate Request->Session strict mode on Request 2 with same cookie
            $Req = new Request();
            $Req->Header->append('Cookie', Session::resolve() . "={$sid}");
            $S2 = $Req->Session;

            $ok = $S2 instanceof Session
               && $S2->loaded === true
               && $S2->id === $sid
               && $S2->get('123') === 2
               && $S2->get('0') === false
               && $S2->get('user_id') === 42
               && $S2->get('456') === 'wizard-step'
               && $S2->has('123') === true
               && $S2->check('123') === true
               && $S2->has('999') === false
               && $S2->check('999') === true
               && $S2->list() === [123 => 2, 0 => false, 'user_id' => 42, 999 => null, 456 => 'wizard-step']
               && $S2->pull('123') === 2
               && $S2->check('123') === false;

            if ($ok === false) {
               $sess2Ok = false;
            }
         }

         yield assert(
            assertion: $sess2Ok === true,
            description: 'SESS-2: numeric-string root keys round-trip intact across requests without rotating the session ID on File, Cache and Database'
         );

         // # 4. SESS-2 write-time validation in Session::save() (objects, enums, resources, cycles, shared refs, depth 65, >10000 nodes)
         Handler::$instance = $DatabaseHandler;
         $assertSaveRefused = static function (mixed $badValue) use ($DatabaseHandler): bool {
            $sid = bin2hex(random_bytes(16));
            $Seed = new Session($sid);
            $Seed->set('good', 'kept');
            $Seed->save();

            $S = new Session($sid);
            $S->set('bad', $badValue);
            $threw = false;
            try {
               $S->save();
            }
            catch (InvalidArgumentException) {
               $threw = true;
            }
            // Original stored session remains intact and readable
            $Check = new Session($sid);

            return $threw && $Check->loaded === true && $Check->get('good') === 'kept';
         };

         $handle = fopen('php://memory', 'r');
         $cyclic = [];
         $cyclic['self'] = &$cyclic;

         $sharedVal = [1, 2];
         $sharedRef = ['a' => &$sharedVal, 'b' => &$sharedVal];

         $depth64 = 'leaf';
         for ($i = 0; $i < 63; $i++) { // root Session::$data is depth 1 -> total 64 nested arrays
            $depth64 = [$depth64];
         }
         $depth65 = [$depth64];

         $tooMany = [];
         for ($i = 0; $i < 10_001; $i++) {
            $tooMany["k{$i}"] = $i;
         }

         $refusedObj = $assertSaveRefused(new stdClass());
         $refusedEnum = $assertSaveRefused(Events::Start);
         $refusedResource = $handle !== false && $assertSaveRefused($handle);
         if ($handle !== false) {
            fclose($handle);
         }
         $refusedCycle = $assertSaveRefused($cyclic);
         $refusedSharedRef = $assertSaveRefused($sharedRef);
         $refusedDepth65 = $assertSaveRefused($depth65);
         $refusedTooMany = $assertSaveRefused($tooMany);

         // Depth 64 and normal repeated (non-reference) subarrays succeed and round-trip!
         $okSid = bin2hex(random_bytes(16));
         $S64 = new Session($okSid);
         $S64->set('d64', $depth64);
         $S64->set('dup', [$sharedVal, $sharedVal]);
         $S64->save();
         $S64Read = new Session($okSid);
         $depth64Ok = $S64Read->loaded === true
            && $S64Read->get('d64') === $depth64
            && $S64Read->get('dup') === [$sharedVal, $sharedVal];

         yield assert(
            assertion: $refusedObj
               && $refusedEnum
               && $refusedResource
               && $refusedCycle
               && $refusedSharedRef
               && $refusedDepth65
               && $refusedTooMany
               && $depth64Ok,
            description: 'SESS-2: Session::save() refuses objects, enums, resources, cyclic/shared references, depth > 64 and > 10,000 nodes while depth 64 and value-copied subarrays round-trip'
         );
      }
      finally {
         Session::$lifetime = $previousLifetime;
         Handler::$instance = $previousHandler;
         if ($previousResponse instanceof Response) {
            $ResponseProp->setValue(null, $previousResponse);
         }
         foreach ($fileProps as [$P, $val]) {
            $P->setValue(null, $val);
         }
         remove_recursively($dir);
      }
   }
);

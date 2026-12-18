<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth\Tests;


use const NAN;
use const T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG;
use const T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG;
use const T_CATCH;
use const T_CLASS;
use const T_CONST;
use const T_DOUBLE_COLON;
use const T_ELLIPSIS;
use const T_ENUM;
use const T_EXTENDS;
use const T_FUNCTION;
use const T_IMPLEMENTS;
use const T_INSTANCEOF;
use const T_INTERFACE;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAME_RELATIVE;
use const T_NAMESPACE;
use const T_NEW;
use const T_NULLSAFE_OBJECT_OPERATOR;
use const T_OBJECT_OPERATOR;
use const T_STRING;
use const T_TRAIT;
use const T_USE;
use const T_VARIABLE;
use const T_WHITESPACE;
use function array_diff;
use function array_slice;
use function assert;
use function basename;
use function count;
use function debug_zval_dump;
use function dirname;
use function explode;
use function file_get_contents;
use function implode;
use function in_array;
use function ini_get;
use function ini_set;
use function is_array;
use function ltrim;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function realpath;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcmp;
use function strlen;
use function substr;
use function token_get_all;
use function var_dump;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameterValue;
use SplFileInfo;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Authorization;
use Bootgly\API\Security\OAuth\Client;
use Bootgly\API\Security\OAuth\Endpoint;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Grant;
use Bootgly\API\Security\OAuth\Metadata\Resource;
use Bootgly\API\Security\OAuth\Metadata\Server;
use Bootgly\API\Security\OAuth\PKCE;
use Bootgly\API\Security\OAuth\Remote;
use Bootgly\API\Security\OAuth\Remote\Request;
use Bootgly\API\Security\OAuth\Remote\Response;
use Bootgly\API\Security\OAuth\Stores\Memory;


return new Test(
   description: 'OAuth secret redaction across dumps & uncapped traces (with positive control), and full layer-separation + alphabetical-dependency pins',
   test: function () {
      // @ 1. Every OAuth secret holder dumps without leaking SYNTH secrets through var_dump, print_r, debug_zval_dump and Dumper
      $Dumper = new Dumper('plain');
      $Channels = [
         'var_dump' => static function (object $Object): string {
            ob_start();
            var_dump($Object);

            return (string) ob_get_clean();
         },
         'print_r' => static fn (object $Object): string => print_r($Object, true),
         'debug_zval_dump' => static function (object $Object): string {
            ob_start();
            debug_zval_dump($Object);

            return (string) ob_get_clean();
         },
         'Dumper' => static fn (object $Object): string => $Dumper->dump($Object),
      ];

      $verifier = 'SYNTH-VERIFIER-0123456789abcdefghijklmnopqrstuvwxyz';
      $state = 'SYNTH-STATE-0123456789abcdef';
      $PKCE = new PKCE($verifier);
      $Authorization = new Authorization(
         URI: "https://as.example/authorize?state={$state}&code_challenge={$PKCE->challenge}",
         state: $state,
         verifier: $verifier,
         challenge: $PKCE->challenge,
         redirect: 'https://app.example/cb',
         resource: 'https://rs.example/mcp',
         issuer: 'https://as.example'
      );
      $Client = new Client(
         id: 'client-visible',
         secret: 'SYNTH-CLIENT-SECRET',
         authentication: 'client_secret_basic',
         registrationToken: 'SYNTH-REG-TOKEN',
         registrationURI: 'https://SYNTH-U:SYNTH-P@as.example/reg/1'
      );
      $Grant = new Grant(
         access: 'SYNTH-ACCESS-TOKEN',
         refresh: 'SYNTH-REFRESH-TOKEN',
         resource: 'https://rs.example/mcp',
         issuer: 'https://as.example',
         scopes: ['tools:read']
      );
      $Request = new Request(
         method: 'POST',
         URI: 'https://as.example/token',
         headers: [
            'Authorization' => 'Basic SYNTH-BASIC',
            'Proxy-Authorization' => 'Basic SYNTH-PROXY',
            'Cookie' => 'sid=SYNTH-REQ-COOKIE',
            'Accept' => 'application/json',
         ],
         body: 'code=SYNTH-CODE&code_verifier=SYNTH-VERIF'
      );
      $Response = new Response(
         status: 200,
         body: '{"access_token":"SYNTH-RESP-ACCESS","refresh_token":"SYNTH-RESP-REFRESH"}',
         headers: ['Content-Type' => 'application/json', 'Set-Cookie' => 'sid=SYNTH-COOKIE']
      );
      // ! Raw 0-indexed header lines from Remote::pull() MUST also stay redacted (SEC-1 / TP-2)
      $RawLineResponse = new Response(
         status: 302,
         body: 'SYNTH-RAW-BODY',
         headers: [
            'HTTP/1.1 302 Found',
            'Content-Type: application/json',
            'Set-Cookie: sid=SYNTH-RAW-COOKIE',
            'Authorization: Bearer SYNTH-RAW-AUTH',
            'Location: https://app.example/cb?code=SYNTH-LOC-CODE&state=SYNTH-LOC-STATE',
         ]
      );
      $captured = 'SYNTH-CLOSURE-SECRET';
      $Remote = new Remote(Fetcher: static fn (Request $Req): Response => new Response(200, $captured));
      $Memory = new Memory;
      $Memory->save($Grant);
      $OAuth = new OAuth(Store: $Memory, Remote: $Remote);

      $Holders = [
         'PKCE' => $PKCE,
         'Authorization' => $Authorization,
         'Client' => $Client,
         'Grant' => $Grant,
         'Remote\Request' => $Request,
         'Remote\Response' => $Response,
         'Remote\Response(raw)' => $RawLineResponse,
         'Remote' => $Remote,
         'Stores\Memory' => $Memory,
         'OAuth' => $OAuth,
      ];

      $leaks = [];
      foreach ($Holders as $label => $Holder) {
         foreach ($Channels as $channel => $Channel) {
            $output = $Channel($Holder);
            if (str_contains($output, 'SYNTH')) {
               $leaks[] = "{$label} via {$channel}";
            }
         }
      }
      $leaked = implode(', ', $leaks);
      yield assert(
         assertion: $leaks === [],
         description: "Zero SYNTH secrets leak in var_dump, print_r, debug_zval_dump or Dumper across all holders and raw-line Response headers (leaked: [{$leaked}])"
      );

      // @ 2. Response::read() works on associative, raw-line, and missing headers; plain values & Redactable::__debugInfo hold
      $Trait = new ReflectionMethod(Redactable::class, '__debugInfo');
      $foreign = [];
      $misplaced = [];
      foreach ($Holders as $Holder) {
         $Method = new ReflectionMethod($Holder, '__debugInfo');
         if ($Method->getFileName() !== $Trait->getFileName() || $Method->getStartLine() !== $Trait->getStartLine()) {
            $foreign[] = $Holder::class;
         }
         $Class = new ReflectionClass($Holder);
         foreach ($Class->getProperties() as $Property) {
            if ($Property->getAttributes(Secret::class) !== [] && ($Property->isStatic() || $Property->isVirtual())) {
               $misplaced[] = "{$Class->name}::\${$Property->name}";
            }
         }
      }
      $clientDump = print_r($Client, true);
      $grantDump = print_r($Grant, true);
      yield assert(
         assertion: $foreign === []
            && $misplaced === []
            && $Response->read('content-type') === 'application/json'
            && $Response->read('X-Missing') === null
            && $RawLineResponse->read('location') === 'https://app.example/cb?code=SYNTH-LOC-CODE&state=SYNTH-LOC-STATE'
            && $RawLineResponse->read('X-Absent') === null
            && str_contains($clientDump, 'client-visible')
            && str_contains($clientDump, 'https://as.example/reg/1')
            && str_contains($clientDump, Secret::MASK)
            && str_contains($grantDump, 'https://rs.example/mcp')
            && str_contains($grantDump, Secret::MASK)
            && $Grant->access === 'SYNTH-ACCESS-TOKEN'
            && $Grant->refresh === 'SYNTH-REFRESH-TOKEN'
            && $Client->secret === 'SYNTH-CLIENT-SECRET'
            && $Authorization->verifier === $verifier,
         description: 'Preserves live secrets, verifies Response::read(), shows plain fields & masks, and uses Redactable::__debugInfo exclusively'
      );

      // @ 3. Non-vacuous #[SensitiveParameter] trace redaction with zend.exception_ignore_args=0, uncapped strings, positive control, and SensitiveParameterValue frame checks
      $ignore = ini_get('zend.exception_ignore_args');
      $length = ini_get('zend.exception_string_param_max_len');
      $ignored = ini_set('zend.exception_ignore_args', '0');
      $capped = ini_set('zend.exception_string_param_max_len', '1000000');
      try {
         yield assert(
            assertion: $ignored !== false && $capped !== false,
            description: 'Raises exception traces to full uncapped arguments for non-vacuous redaction proof'
         );

         $Frames = static function (Throwable $Throwable): array {
            $Trace = $Throwable->getTrace();
            $last = 0;
            foreach ($Trace as $index => $Frame) {
               if (($Frame['file'] ?? '') === __FILE__) {
                  $last = $index;
               }
            }

            return array_slice($Trace, 0, $last + 1);
         };
         $Renderers = [
            'print_r' => static fn (Throwable $Throwable): string => print_r($Frames($Throwable), true),
            'getTraceAsString' => static fn (Throwable $Throwable): string => $Throwable->getTraceAsString(),
            'Dumper' => static fn (Throwable $Throwable): string => $Dumper->dump($Frames($Throwable)),
         ];

         $Server = new Server('https://as.example', 'https://as.example/auth', 'https://as.example/token', registration: 'https://as.example/register');
         $PKCEClass = PKCE::class;
         $AuthClass = Authorization::class;
         $GrantClass = Grant::class;
         $ClientClass = Client::class;
         $RequestClass = Request::class;
         $ResponseClass = Response::class;
         $ResourceClass = Resource::class;
         $MemoryClass = Memory::class;
         $OAuthClass = OAuth::class;
         $EndpointClass = Endpoint::class;

         $Cases = [
            'PKCE::__construct' => [
               static fn () => new PKCE('SYNTH-SHORT-VERIF'),
               ['SYNTH-SHORT-VERIF'],
               ["{$PKCEClass}->__construct"],
            ],
            'PKCE::derive' => [
               static fn () => PKCE::derive('SYNTH-BAD-VERIFIER'),
               ['SYNTH-BAD-VERIFIER'],
               ["{$PKCEClass}::derive"],
            ],
            'Authorization::__construct' => [
               static fn () => new Authorization(
                  URI: 'https://SYNTH-AU:SYNTH-AP@as.example/auth',
                  state: '',
                  verifier: 'SYNTH-AUTH-VERIF-0123456789abcdefghijklmnopqrstuvwxyz',
                  challenge: $PKCE->challenge,
                  redirect: 'https://SYNTH-ARU:SYNTH-ARP@app.example/cb',
                  resource: 'https://SYNTH-ARSU:SYNTH-ARSP@rs.example/mcp',
                  issuer: 'https://SYNTH-AIU:SYNTH-AIP@as.example'
               ),
               ['SYNTH-AU', 'SYNTH-AP', 'SYNTH-AUTH-VERIF', 'SYNTH-ARU', 'SYNTH-ARP', 'SYNTH-ARSU', 'SYNTH-ARSP', 'SYNTH-AIU', 'SYNTH-AIP'],
               ["{$AuthClass}->__construct"],
            ],
            'Grant::__construct' => [
               static fn () => new Grant("SYNTH-ACCESS\r\n", 'SYNTH-REF', 'https://SYNTH-GRU:SYNTH-GRP@rs.example', 'https://SYNTH-GIU:SYNTH-GIP@as.example'),
               ['SYNTH-ACCESS', 'SYNTH-REF', 'SYNTH-GRU', 'SYNTH-GRP', 'SYNTH-GIU', 'SYNTH-GIP'],
               ["{$GrantClass}->__construct"],
            ],
            'Client::__construct' => [
               static fn () => new Client('', 'SYNTH-CLIENT-SEC', registrationToken: 'SYNTH-CLIENT-REGTOK', registrationURI: 'https://SYNTH-CRU:SYNTH-CRP@as.example/reg/1'),
               ['SYNTH-CLIENT-SEC', 'SYNTH-CLIENT-REGTOK', 'SYNTH-CRU', 'SYNTH-CRP'],
               ["{$ClientClass}->__construct"],
            ],
            'Remote\Request::__construct' => [
               static fn () => new Request('POST', 'https://SYNTH-U:SYNTH-P@as.example/token', ['Authorization' => 'Bearer SYNTH-HDR'], 'secret=SYNTH-BODY'),
               ['SYNTH-U', 'SYNTH-P', 'SYNTH-HDR', 'SYNTH-BODY'],
               ["{$RequestClass}->__construct"],
            ],
            'Remote\Response::__construct' => [
               static fn () => new Response(999, 'SYNTH-RESP-BODY', ['Set-Cookie' => 'SYNTH-RESP-COOKIE']),
               ['SYNTH-RESP-BODY', 'SYNTH-RESP-COOKIE'],
               ["{$ResponseClass}->__construct"],
            ],
            'Metadata\Resource::parse' => [
               static fn () => Resource::parse(
                  ['resource' => 'https://other.example/mcp', 'authorization_servers' => ['https://as.example']],
                  'https://SYNTH-RESU:SYNTH-RESP@rs.example/mcp'
               ),
               ['SYNTH-RESU', 'SYNTH-RESP'],
               ["{$ResourceClass}::parse"],
            ],
            'Stores\Memory::load' => [
               static fn () => $Memory->load('https://SYNTH-MLU:SYNTH-MLP@rs.example/mcp'),
               ['SYNTH-MLU', 'SYNTH-MLP'],
               ["{$MemoryClass}->load", "{$EndpointClass}::normalize"],
            ],
            'Stores\Memory::forget' => [
               static fn () => $Memory->forget('https://SYNTH-MFU:SYNTH-MFP@rs.example/mcp'),
               ['SYNTH-MFU', 'SYNTH-MFP'],
               ["{$MemoryClass}->forget", "{$EndpointClass}::normalize"],
            ],
            'OAuth::authorize(credential URIs)' => [
               static fn () => $OAuth->authorize($Server, $Client, 'https://SYNTH-AZU:SYNTH-AZP@app.example/cb', 'https://SYNTH-AZRU:SYNTH-AZRP@rs.example/mcp'),
               ['SYNTH-AZU', 'SYNTH-AZP', 'SYNTH-AZRU', 'SYNTH-AZRP'],
               ["{$OAuthClass}->authorize"],
            ],
            'OAuth::register(redirects & extra)' => [
               static fn () => $OAuth->register($Server, ['http://SYNTH-REDU:SYNTH-REDP@app.example/cb'], extra: ['api_key' => 'SYNTH-REG-EXTRA']),
               ['SYNTH-REDU', 'SYNTH-REDP', 'SYNTH-REG-EXTRA'],
               ["{$OAuthClass}->register", "{$EndpointClass}::redirect"],
            ],
            'OAuth::validate(string)' => [
               static fn () => $OAuth->validate($Authorization, 'code=SYNTH-CB-CODE&state=SYNTH-WRONG-STATE'),
               ['SYNTH-CB-CODE', 'SYNTH-WRONG-STATE'],
               ["{$OAuthClass}->validate"],
            ],
            'OAuth::register(json_encode failure does not leak extra)' => [
               static fn () => $OAuth->register(
                  new Server(
                     issuer: 'https://as.example.com',
                     authorization: 'https://as.example.com/authorize',
                     token: 'https://as.example.com/token',
                     registration: 'https://as.example.com/register'
                  ),
                  ['https://app.example.com/cb'],
                  extra: ['api_key' => 'SYNTH-REG-JSON', 'bad' => NAN]
               ),
               ['SYNTH-REG-JSON'],
               ["{$OAuthClass}->register"],
            ],
            'OAuth::validate(duplicate key unpack+split)' => [
               static fn () => $OAuth->validate($Authorization, 'code=SYNTH-DUP-1&code=SYNTH-DUP-2&state=SYNTH-DUP-STATE'),
               ['SYNTH-DUP-1', 'SYNTH-DUP-2', 'SYNTH-DUP-STATE'],
               ["{$OAuthClass}->validate", "{$OAuthClass}::unpack", "{$OAuthClass}::split"],
            ],
            'OAuth::exchange(array)' => [
               static fn () => $OAuth->exchange($Server, $Client, $Authorization, ['code' => 'SYNTH-EX-CODE', 'state' => 'SYNTH-EX-STATE']),
               ['SYNTH-EX-CODE', 'SYNTH-EX-STATE'],
               ["{$OAuthClass}->exchange", "{$OAuthClass}->validate"],
            ],
            'OAuth::probe(credential URI)' => [
               static fn () => $OAuth->probe('https://SYNTH-PU:SYNTH-PP@rs.example/mcp', 'Bearer resource_metadata="https://SYNTH-CU:SYNTH-CP@rs.example/m"'),
               ['SYNTH-PU', 'SYNTH-PP', 'SYNTH-CU', 'SYNTH-CP'],
               ["{$OAuthClass}->probe", "{$EndpointClass}::validate"],
            ],
            'Endpoint::normalize(credential URI)' => [
               static fn () => Endpoint::normalize('https://SYNTH-EU:SYNTH-EP@rs.example/mcp'),
               ['SYNTH-EU', 'SYNTH-EP'],
               ["{$EndpointClass}::normalize"],
            ],
         ];

         $traceProblems = [];
         foreach ($Cases as $label => [$Action, $secrets, $ExpectedFrames]) {
            // ! Positive control: an unmarked closure MUST show the secret in every renderer
            foreach ($secrets as $secret) {
               $Control = null;
               try {
                  (static function (string $s): never {
                     throw new RuntimeException('Unmarked control.');
                  })($secret);
               }
               catch (RuntimeException $Exception) {
                  $Control = $Exception;
               }
               foreach ($Renderers as $rendererName => $Render) {
                  if ($Control === null || str_contains($Render($Control), $secret) === false) {
                     $traceProblems[] = "{$label}: control blind in {$rendererName}";
                  }
               }
            }

            // @ Real throw chain (walking entire getPrevious() chain!)
            $Thrown = null;
            try {
               $Action();
            }
            catch (Throwable $Throwable) {
               $Thrown = $Throwable;
            }
            if ($Thrown === null) {
               $traceProblems[] = "{$label}: did not throw";
               continue;
            }

            $redactedFrames = [];
            for ($Cur = $Thrown; $Cur !== null; $Cur = $Cur->getPrevious()) {
               foreach ($Cur->getTrace() as $frame) {
                  $function = ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'];
                  foreach ($frame['args'] ?? [] as $arg) {
                     if ($arg instanceof SensitiveParameterValue) {
                        $redactedFrames[] = $function;
                        break;
                     }
                  }
               }
            }
            $missingFrames = array_diff($ExpectedFrames, $redactedFrames);
            if ($missingFrames !== []) {
               $traceProblems[] = "{$label}: missing SensitiveParameterValue on [" . implode(', ', $missingFrames) . ']';
            }

            $stringified = (string) $Thrown;
            foreach ($secrets as $secret) {
               if (str_contains($stringified, $secret)) {
                  $traceProblems[] = "{$label}: leaked {$secret} in __toString";
               }
            }
            for ($Cur = $Thrown; $Cur !== null; $Cur = $Cur->getPrevious()) {
               foreach ($Renderers as $rendererName => $Render) {
                  $rendered = $Cur->getMessage() . "\n" . $Render($Cur);
                  foreach ($secrets as $secret) {
                     if (str_contains($rendered, $secret)) {
                        $traceProblems[] = "{$label}: leaked {$secret} in {$rendererName}";
                     }
                  }
               }
            }
         }

         $Failure = new Failure(
            Kinds::Network,
            "Failed https://SYNTH-USER:SYNTH-PASS@as.example/token\x1b[31m",
            error: "bad\r\nerr",
            description: "See https://SYNTH-A:SYNTH-B@as.example/err\x07"
         );
         $failureText = $Failure->getMessage() . ' ' . $Failure->error . ' ' . $Failure->description;
         $problemSummary = implode('; ', $traceProblems);
         yield assert(
            assertion: $traceProblems === []
               && str_contains($failureText, 'SYNTH') === false
               && str_contains($failureText, "\x1b") === false
               && str_contains($failureText, "\r") === false
               && str_contains($Failure->getMessage(), 'https://as.example/token'),
            description: "Non-vacuous trace redaction holds on every frame & renderer and Failure sanitizes URLs/controls (issues: [{$problemSummary}])"
         );
      }
      finally {
         if ($ignore !== false) {
            ini_set('zend.exception_ignore_args', $ignore);
         }
         if ($length !== false) {
            ini_set('zend.exception_string_param_max_len', $length);
         }
      }

      // @ 4. Full token-scan layer-separation pin (ZERO WPI/CLI refs anywhere) + recursive alphabetical & unqualified sibling dependency order pin
      $root = (string) realpath(__DIR__ . '/..');
      $files = [(string) realpath(__DIR__ . '/../../OAuth.php')];
      $Iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
      /** @var SplFileInfo $File */
      foreach ($Iterator as $File) {
         if ($File->isFile() === false || str_ends_with($File->getFilename(), '.php') === false) {
            continue;
         }
         $path = $File->getPathname();
         if (str_contains($path, '/tests/')) {
            continue;
         }
         $files[] = $path;
      }

      // ! Build map of namespace => list of sibling entity short names in that directory
      $siblingsByDir = [];
      foreach ($files as $file) {
         if (basename($file) === 'OAuth.php' && dirname($file) === dirname($root)) {
            continue;
         }
         $relative = substr($file, strlen($root) + 1);
         $dir = dirname($relative);
         $short = substr(basename($relative), 0, -4);
         $siblingsByDir[$dir][] = $short;
      }

      $layerViolations = [];
      $orderViolations = [];
      $checkOrder = static function (string $relative, array $selfSegments, array $targetSegments) use (&$orderViolations): void {
         // ? Find first diverging depth between self and target under OAuth/
         $depth = 0;
         $max = count($selfSegments) < count($targetSegments) ? count($selfSegments) : count($targetSegments);
         while ($depth < $max && $selfSegments[$depth] === $targetSegments[$depth]) {
            $depth++;
         }
         // ? Identical entity (self-reference)
         if ($depth === count($selfSegments) && $depth === count($targetSegments)) {
            return;
         }
         // ? Target is an ancestor of self (e.g. Foo/Bar referencing Foo)
         if ($depth === count($targetSegments) && count($selfSegments) > count($targetSegments)) {
            $orderViolations[] = "{$relative} references ancestor " . implode('\\', $targetSegments);

            return;
         }
         // ? Self is an ancestor of target (e.g. Metadata referencing Metadata\Resource): ALLOWED!
         if ($depth === count($selfSegments) && count($targetSegments) > count($selfSegments)) {
            return;
         }
         // ? Diverging siblings at `$depth`: target MUST precede self alphabetically
         if (strcmp($targetSegments[$depth], $selfSegments[$depth]) >= 0) {
            $orderViolations[] = "{$relative} references later sibling " . implode('\\', $targetSegments);
         }
      };

      foreach ($files as $file) {
         $source = (string) file_get_contents($file);
         $tokens = token_get_all($source);
         $count = count($tokens);

         $isRoot = basename($file) === 'OAuth.php' && dirname($file) === dirname($root);
         $relative = $isRoot ? '' : substr($file, strlen($root) + 1);
         $selfSegments = $relative === '' ? [] : explode('/', substr($relative, 0, -4));
         $selfDir = $isRoot ? '' : dirname($relative);
         $dirSiblings = $isRoot ? [] : ($siblingsByDir[$selfDir] ?? []);
         $selfShort = $isRoot ? 'OAuth' : $selfSegments[count($selfSegments) - 1];

         for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) === false) {
               continue;
            }

            // # 4a. Scan ALL qualified / fully-qualified / relative name tokens everywhere in the file (not just `use`!)
            if (in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
               // ? Skip the file's own `namespace ...;` declaration
               $prev = $i - 1;
               while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) {
                  $prev--;
               }
               if (is_array($tokens[$prev] ?? null) && $tokens[$prev][0] === T_NAMESPACE) {
                  continue;
               }

               $name = $token[0] === T_NAME_RELATIVE
                  ? substr($token[1], strlen('namespace\\'))
                  : ltrim($token[1], '\\');
               if (
                  str_starts_with($name, 'Bootgly\\WPI\\') || $name === 'Bootgly\\WPI'
                  || str_starts_with($name, 'Bootgly\\CLI\\') || $name === 'Bootgly\\CLI'
               ) {
                  $layerViolations[] = "{$file} references {$name}";
               }

               if ($isRoot === false) {
                  if ($token[0] === T_NAME_RELATIVE) {
                     $prefixSegments = array_slice($selfSegments, 0, -1);
                     $checkOrder($relative, $selfSegments, [...$prefixSegments, ...explode('\\', $name)]);
                  }
                  else if ($name === 'Bootgly\\API\\Security\\OAuth') {
                     $orderViolations[] = "{$relative} references parent OAuth";
                  }
                  else if (str_starts_with($name, 'Bootgly\\API\\Security\\OAuth\\')) {
                     $target = substr($name, strlen('Bootgly\\API\\Security\\OAuth\\'));
                     $checkOrder($relative, $selfSegments, explode('\\', $target));
                  }
                  else if ($token[0] === T_NAME_QUALIFIED && str_starts_with($name, 'Bootgly\\') === false) {
                     // ? Relative sub-namespace reference (e.g. `Remote\Request` inside `OAuth/`; never global `\Foo\Bar`)
                     $prefixSegments = array_slice($selfSegments, 0, -1);
                     $checkOrder($relative, $selfSegments, [...$prefixSegments, ...explode('\\', $name)]);
                  }
               }

               continue;
            }

            // # 4b. Scan unqualified same-namespace sibling references (`new X`, `X::`, `extends`, `implements`, `use`, `instanceof`, `catch`, typed params/props/returns)
            if ($isRoot === false && $token[0] === T_STRING && $token[1] !== $selfShort && in_array($token[1], $dirSiblings, true)) {
               $prev = $i - 1;
               while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) {
                  $prev--;
               }
               $next = $i + 1;
               while ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
                  $next++;
               }
               $prevToken = $tokens[$prev] ?? null;
               $nextToken = $tokens[$next] ?? null;
               // ? Exclude member accesses, entity/method/const declarations, and named arguments
               $excluded = (is_array($prevToken) && in_array($prevToken[0], [
                     T_OBJECT_OPERATOR,
                     T_NULLSAFE_OBJECT_OPERATOR,
                     T_DOUBLE_COLON,
                     T_CLASS,
                     T_INTERFACE,
                     T_TRAIT,
                     T_ENUM,
                     T_FUNCTION,
                     T_CONST,
                  ], true))
                  || $nextToken === ':';
               if ($excluded) {
                  continue;
               }
               $isNonCapturingCatch = false;
               if ($prevToken === '(' && $nextToken === ')') {
                  $scan = $prev - 1;
                  while ($scan >= 0 && is_array($tokens[$scan]) && $tokens[$scan][0] === T_WHITESPACE) {
                     $scan--;
                  }
                  $isNonCapturingCatch = isset($tokens[$scan]) && is_array($tokens[$scan]) && $tokens[$scan][0] === T_CATCH;
               }
               $isCommaClause = false;
               if ($prevToken === ',') {
                  $scan = $prev - 1;
                  while ($scan >= 0) {
                     if (is_array($tokens[$scan]) && in_array($tokens[$scan][0], [T_EXTENDS, T_IMPLEMENTS, T_USE], true)) {
                        $isCommaClause = true;
                        break;
                     }
                     if (is_array($tokens[$scan]) && in_array($tokens[$scan][0], [T_WHITESPACE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $scan--;
                        continue;
                     }
                     if ($tokens[$scan] === ',') {
                        $scan--;
                        continue;
                     }
                     break;
                  }
               }
               $isClassRef = (is_array($prevToken) && in_array($prevToken[0], [T_NEW, T_EXTENDS, T_IMPLEMENTS, T_USE, T_INSTANCEOF, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true))
                  || (is_array($nextToken) && in_array($nextToken[0], [T_DOUBLE_COLON, T_VARIABLE, T_ELLIPSIS, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG], true))
                  || in_array($prevToken, [':', '|', '?'], true)
                  || $nextToken === '|'
                  || $isNonCapturingCatch
                  || $isCommaClause;
               if ($isClassRef) {
                  $prefixSegments = array_slice($selfSegments, 0, -1);
                  $checkOrder($relative, $selfSegments, [...$prefixSegments, $token[1]]);
               }
            }
         }
      }

      $layerDetail = implode('; ', $layerViolations);
      $orderDetail = implode('; ', $orderViolations);
      yield assert(
         assertion: count($files) === 18 && $layerViolations === [] && $orderViolations === [],
         description: "Pins zero WPI/CLI references and recursive alphabetical/subdirectory order across all 18 OAuth files (layer: [{$layerDetail}], order: [{$orderDetail}])"
      );
   }
);

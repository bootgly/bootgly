<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Access;


/**
 * The metrics endpoint's access policy: the socket peer against `allow`
 * (loopback by default; IPv4, IPv6 and IPv4-mapped peers), the Bearer token
 * compared in constant time, a proxied request refused without the token,
 * and every policy that would let anyone scrape without a token refused at
 * construction. The token never shows in a dump or a trace.
 */
return new Test(
   description: 'Metrics access: peer ranges, token, forwarding and refused policies',
   test: function () {
      // @ The default: this host's loopback addresses, no token
      $Default = new Access;
      $Decisions = [
         'IPv4 loopback' => [$Default->authorize('127.0.0.1', '', false), true],
         'IPv4 loopback /8' => [$Default->authorize('127.255.0.9', '', false), true],
         'IPv6 loopback' => [$Default->authorize('::1', '', false), true],
         'IPv4-mapped loopback' => [$Default->authorize('::ffff:127.0.0.1', '', false), true],
         'a LAN peer' => [$Default->authorize('10.0.0.1', '', false), false],
         'a public IPv6 peer' => [$Default->authorize('2001:db8::1', '', false), false],
         'a proxied loopback request' => [$Default->authorize('127.0.0.1', '', true), false],
         'a proxied loopback request with some token' => [$Default->authorize('127.0.0.1', 'x', true), false],
         'not an address' => [$Default->authorize('localhost', '', false), false],
         'a NUL byte' => [$Default->authorize("127.0.0.1\0", '', false), false],
      ];
      foreach ($Decisions as $case => [$got, $expected]) {
         yield assert(
            assertion: $got === $expected,
            description: "default policy, {$case}: " . ($expected ? 'allowed' : 'refused')
         );
      }
      yield assert(
         assertion: $Default->allow === ['127.0.0.0/8', '::1'] && $Default->guarded === false,
         description: 'default allow is the loopback ranges, unguarded'
      );

      // @ CIDR ranges of both families
      $Ranges = new Access(allow: ['10.0.0.0/8', 'fd00::/8', ' 192.0.2.7 ', '::ffff:198.51.100.0/120']);
      $Decisions = [
         '10.2.3.4' => true,
         '11.0.0.1' => false,
         '::ffff:10.9.9.9' => true,
         'fd12::1' => true,
         'fe80::1' => false,
         '192.0.2.7' => true,
         '192.0.2.8' => false,
         '198.51.100.200' => true,
         '198.51.101.1' => false,
         '127.0.0.1' => false,
      ];
      foreach ($Decisions as $peer => $expected) {
         yield assert(
            assertion: $Ranges->authorize((string) $peer, '', false) === $expected,
            description: "ranges, {$peer}: " . ($expected ? 'allowed' : 'refused')
         );
      }

      // @ The token
      $token = str_repeat('Ab3-', 16);
      $Guarded = new Access(token: $token);
      $Decisions = [
         'right token' => [$Guarded->authorize('127.0.0.1', $token, false), true],
         'right token, proxied' => [$Guarded->authorize('127.0.0.1', $token, true), true],
         'no token' => [$Guarded->authorize('127.0.0.1', '', false), false],
         'wrong token, same length' => [$Guarded->authorize('127.0.0.1', str_repeat('Ab3_', 16), false), false],
         'the token plus a byte' => [$Guarded->authorize('127.0.0.1', "{$token}x", false), false],
         'a prefix of the token' => [$Guarded->authorize('127.0.0.1', substr($token, 0, 32), false), false],
         'right token from outside allow' => [$Guarded->authorize('10.0.0.1', $token, false), false],
      ];
      foreach ($Decisions as $case => [$got, $expected]) {
         yield assert(
            assertion: $got === $expected,
            description: "guarded policy, {$case}: " . ($expected ? 'allowed' : 'refused')
         );
      }
      yield assert(
         assertion: $Guarded->guarded === true && Access::LENGTH === 32,
         description: 'a token makes the policy guarded; the shortest token is 32 characters'
      );
      $Shortest = new Access(token: str_repeat('a', Access::LENGTH));
      yield assert(
         assertion: $Shortest->authorize('::1', str_repeat('a', Access::LENGTH), false),
         description: 'a token of exactly LENGTH characters is accepted'
      );

      // @ Refused at construction
      $Refused = [
         'empty allow' => [[], null],
         'a token one character short' => [['127.0.0.1'], str_repeat('a', Access::LENGTH - 1)],
         'a token with a space' => [['127.0.0.1'], str_repeat('a', 20) . ' ' . str_repeat('a', 20)],
         'a token with a quote' => [['127.0.0.1'], str_repeat('a', 40) . '"'],
         'a host name' => [['localhost'], null],
         'a prefix past the family' => [['10.0.0.0/33'], null],
         'a zero-padded prefix' => [['10.0.0.0/08'], null],
         'a signed prefix' => [['10.0.0.0/+8'], null],
         'a NUL byte inside' => [["10.0\0.0.1"], null],
         'every IPv4 address' => [['0.0.0.0/0'], null],
         'every IPv4 address, split' => [['0.0.0.0/1', '128.0.0.0/1'], null],
         'every IPv4 address, overlapping' => [['0.0.0.0/2', '0.0.0.0/1', '192.0.0.0/2', '128.0.0.0/2'], null],
         'every IPv4 address, as mapped IPv6' => [['::ffff:0.0.0.0/96'], null],
         'every IPv6 address' => [['::/0'], null],
         'every IPv6 address, split' => [['::/1', '8000::/1'], null],
      ];
      foreach ($Refused as $case => [$allow, $secret]) {
         $thrown = false;
         try {
            new Access(allow: $allow, token: $secret);
         }
         catch (InvalidArgumentException) {
            $thrown = true;
         }
         yield assert(
            assertion: $thrown,
            description: "refused at construction: {$case}"
         );
      }
      $Accepted = [
         'half the IPv4 space' => ['0.0.0.0/1'],
         'all but one IPv4 address' => ['0.0.0.0/1', '128.0.0.0/2', '192.0.0.0/3', '224.0.0.0/4', '240.0.0.0/5', '248.0.0.0/6', '252.0.0.0/7', '254.0.0.0/8', '255.0.0.0/9', '255.128.0.0/10', '255.192.0.0/11', '255.224.0.0/12', '255.240.0.0/13', '255.248.0.0/14', '255.252.0.0/15', '255.254.0.0/16', '255.255.0.0/17', '255.255.128.0/18', '255.255.192.0/19', '255.255.224.0/20', '255.255.240.0/21', '255.255.248.0/22', '255.255.252.0/23', '255.255.254.0/24', '255.255.255.0/25', '255.255.255.128/26', '255.255.255.192/27', '255.255.255.224/28', '255.255.255.240/29', '255.255.255.248/30', '255.255.255.252/31', '255.255.255.254/32'],
      ];
      foreach ($Accepted as $case => $allow) {
         $thrown = false;
         try {
            new Access(allow: $allow);
         }
         catch (InvalidArgumentException) {
            $thrown = true;
         }
         yield assert(
            assertion: $thrown === false,
            description: "accepted without a token: {$case}"
         );
      }
      $Open = new Access(allow: ['0.0.0.0/0', '::/0'], token: $token);
      yield assert(
         assertion: $Open->authorize('203.0.113.9', $token, false) && $Open->authorize('203.0.113.9', '', false) === false,
         description: 'every address with a token: the token decides'
      );

      // @ The credential is compared in constant time — by tokens of authorize():
      //   it calls hash_equals(), and no statement that reads the presented
      //   token compares it any other way
      $Tokens = token_get_all((string) file_get_contents(new ReflectionClass(Access::class)->getFileName()));
      $Body = [];
      $depth = 0;
      $inside = false;
      foreach ($Tokens as $index => $Token) {
         if ($inside === false) {
            if (is_array($Token) && $Token[0] === T_STRING && $Token[1] === 'authorize' && ($Tokens[$index - 2][0] ?? null) === T_FUNCTION) {
               $inside = true;
            }
            continue;
         }
         if ($Token === '{') {
            $depth++;
            if ($depth === 1) {
               continue;
            }
         }
         else if ($Token === '}') {
            $depth--;
            if ($depth === 0) {
               break;
            }
         }
         if ($depth > 0 && (is_array($Token) === false || $Token[0] !== T_WHITESPACE && $Token[0] !== T_COMMENT)) {
            $Body[] = $Token;
         }
      }
      $Statements = [[]];
      foreach ($Body as $Token) {
         if ($Token === ';' || $Token === '{' || $Token === '}') {
            $Statements[] = [];
            continue;
         }
         $Statements[count($Statements) - 1][] = $Token;
      }
      $constant = false;
      $unsafe = [];
      foreach ($Statements as $Statement) {
         $text = implode('', array_map(static fn ($Token): string => is_array($Token) ? $Token[1] : $Token, $Statement));
         $presented = false;
         foreach ($Statement as $Token) {
            if (is_array($Token) && $Token[0] === T_VARIABLE && $Token[1] === '$token') {
               $presented = true;
            }
            if (is_array($Token) && $Token[0] === T_STRING && $Token[1] === 'hash_equals') {
               $constant = true;
            }
         }
         if ($presented === false) {
            continue;
         }
         foreach ($Statement as $Token) {
            if (
               (is_array($Token) && in_array($Token[0], [T_IS_IDENTICAL, T_IS_EQUAL, T_IS_NOT_IDENTICAL, T_IS_NOT_EQUAL, T_SPACESHIP], true))
               || (is_array($Token) && $Token[0] === T_STRING && in_array(strtolower($Token[1]), ['strcmp', 'strncmp', 'strcasecmp', 'substr_compare', 'str_starts_with', 'in_array', 'array_search'], true))
               || $Token === '<' || $Token === '>'
            ) {
               $unsafe[] = $text;
               break;
            }
         }
      }
      yield assert(
         assertion: $Body !== [] && $constant && $unsafe === [],
         description: 'authorize() compares the token with hash_equals() only — unsafe: ' . json_encode($unsafe)
      );

      // @ The token stays out of dumps and traces
      ob_start();
      var_dump($Guarded);
      print_r($Guarded);
      $dump = (string) ob_get_clean();
      yield assert(
         assertion: str_contains($dump, $token) === false,
         description: 'var_dump/print_r never show the token'
      );
      $Sensitive = static fn (ReflectionMethod $Method, int $at): bool =>
         $Method->getParameters()[$at]->getAttributes(SensitiveParameter::class) !== [];
      yield assert(
         assertion: $Sensitive(new ReflectionMethod(Access::class, '__construct'), 1)
            && $Sensitive(new ReflectionMethod(Access::class, 'authorize'), 1),
         description: 'the token parameters are #[SensitiveParameter]'
      );
      $trace = '';
      try {
         new Access(allow: [], token: $token);
      }
      catch (InvalidArgumentException $Exception) {
         $trace = $Exception->getTraceAsString() . print_r($Exception->getTrace(), true);
      }
      yield assert(
         assertion: $trace !== '' && str_contains($trace, $token) === false,
         description: 'a construction failure trace never shows the token'
      );
   }
);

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
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Access;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Exposition;


/**
 * The metrics endpoint's configuration: one exact absolute path apart from
 * health, an access policy only with it, collectors implied; and the
 * dispatch match — the path with trailing slashes or a query, nothing else,
 * never while the endpoint is off.
 */
return new Test(
   description: 'Metrics configs: path validation, Access pairing, collectors, dispatch match',
   test: function () {
      $Refuse = static function (Closure $Build): bool {
         try {
            $Build();
         }
         catch (InvalidArgumentException) {
            return true;
         }
         return false;
      };

      // @ Path validation
      $Configs = new Configs(host: '127.0.0.1', port: 8080, workers: 1, metrics: '/internal/metrics');
      yield assert(
         assertion: $Configs->metrics === '/internal/metrics' && $Configs->Access === null && $Configs->collectors === true,
         description: 'a nested absolute path is accepted; Access stays null (the default policy); collectors implied'
      );
      $Off = new Configs(host: '127.0.0.1', port: 8080, workers: 1);
      yield assert(
         assertion: $Off->metrics === null && $Off->Access === null && $Off->collectors === false,
         description: 'off by default, collectors off with it'
      );
      foreach (['metrics', '/', '//metrics', '/metrics/', '/a//b', '/metrics?x=1', '/metrics#f', '/met rics', "/metrics\t", '', '/métricas'] as $path) {
         yield assert(
            assertion: $Refuse(static fn () => new Configs(host: '127.0.0.1', port: 8080, workers: 1, metrics: $path)),
            description: 'refused metrics path: ' . json_encode($path)
         );
      }
      yield assert(
         assertion: $Refuse(static fn () => new Configs(host: '127.0.0.1', port: 8080, workers: 1, health: '/probe', metrics: '/probe')),
         description: 'metrics and health cannot share a path'
      );

      // @ Access pairing
      $Access = new Access(allow: ['10.0.0.0/8'], token: str_repeat('t', 40));
      $Guarded = new Configs(host: '127.0.0.1', port: 8080, workers: 1, metrics: '/metrics', Access: $Access);
      yield assert(
         assertion: $Guarded->Access === $Access,
         description: 'Access is kept with metrics'
      );
      yield assert(
         assertion: $Refuse(static fn () => new Configs(host: '127.0.0.1', port: 8080, workers: 1, Access: $Access)),
         description: 'Access without metrics is refused'
      );

      // @ The dispatch match
      $path = Server::$metrics;
      try {
         Server::$metrics = null;
         yield assert(
            assertion: Exposition::match('/metrics') === false,
            description: 'off: nothing matches'
         );

         Server::$metrics = '/metrics';
         $Cases = [
            '/metrics' => true,
            '/metrics/' => true,
            '/metrics//' => true,
            '/metrics?' => true,
            '/metrics?name[]=x' => true,
            '/metrics/?x=1' => true,
            '/metricsx' => false,
            '/metric' => false,
            '/metrics/x' => false,
            '/metrics.json' => false,
            '/Metrics' => false,
            '/metrics#x' => false,
            '//metrics' => false,
            '' => false,
         ];
         foreach ($Cases as $URI => $expected) {
            yield assert(
               assertion: Exposition::match((string) $URI) === $expected,
               description: 'match(' . json_encode((string) $URI) . ') is ' . ($expected ? 'true' : 'false')
            );
         }
      }
      finally {
         Server::$metrics = $path;
      }

      // @ Off costs one null compare per request: every dispatch site in
      //   the encoders guards the match with `Server::$metrics !== null &&`
      foreach (['Encoder_', 'Encoder_Testing'] as $encoder) {
         $file = (string) new ReflectionClass("Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Encoders\\{$encoder}")->getFileName();
         $Code = [];
         foreach (token_get_all((string) file_get_contents($file)) as $Token) {
            if (is_array($Token) && in_array($Token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
               continue;
            }
            $Code[] = is_array($Token) ? $Token[1] : $Token;
         }
         $sites = 0;
         $guarded = 0;
         foreach ($Code as $at => $text) {
            if ($text === 'Exposition' && ($Code[$at + 1] ?? '') === '::' && ($Code[$at + 2] ?? '') === 'match') {
               $sites++;
               $guarded += array_slice($Code, $at - 6, 6) === ['Server', '::', '$metrics', '!==', 'null', '&&'] ? 1 : 0;
            }
         }
         yield assert(
            assertion: $sites === 2 && $guarded === 2,
            description: "{$encoder}: both dispatch sites check `Server::\$metrics !== null` first — {$guarded} of {$sites}"
         );
      }

      // @ A scrape publishes the live snapshot it exposes before merging it
      //   (the last published one when the write fails): a later scrape
      //   answered by another worker reads at least that
      $file = (string) new ReflectionClass(Exposition::class)->getFileName();
      $Code = [];
      foreach (token_get_all((string) file_get_contents($file)) as $Token) {
         if (is_array($Token) && in_array($Token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
         }
         $Code[] = is_array($Token) ? $Token[1] : $Token;
      }
      $gathered = -1;
      $written = -1;
      $merged = -1;
      $fallback = -1;
      foreach ($Code as $at => $text) {
         $Run = array_slice($Code, $at, 6);
         if ($Run === ['$Live', '=', '$Observability', '->', 'gather', '(']) {
            $gathered = $at;
         }
         if ($Run === ['$Census', '->', 'write', '(', '$Live', ')']) {
            $written = $at;
         }
         if ($Run === ['?', '$Live', ':', '(', '$Census', '->'] && ($Code[$at + 6] ?? '') === 'Published') {
            $fallback = $at;
         }
         if (array_slice($Run, 0, 5) === ['merge', '(', '$Exposed', ')', ';'] && ($Code[$at - 2] ?? '') === '$Census') {
            $merged = $at;
         }
      }
      yield assert(
         assertion: $gathered >= 0 && $gathered < $written && $written < $fallback && $fallback < $merged,
         description: "respond(): gather once, write it, merge it — or the last published one if the write failed — at {$gathered}/{$written}/{$fallback}/{$merged}"
      );

      // @ The root launch: root provisions `observability/` alone; the
      //   purge's demoted child makes the instance directory (before the
      //   sweep), and the master checks it after the purge
      $file = (string) new ReflectionClass(Server::class)->getFileName();
      $Code = [];
      foreach (token_get_all((string) file_get_contents($file)) as $Token) {
         if (is_array($Token) && in_array($Token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
         }
         $Code[] = is_array($Token) ? $Token[1] : $Token;
      }
      $text = implode(' ', $Code);
      $provisioned = str_contains($text, "\$this -> provision ( [ 'observability' => 0o700 ] )");
      $demoted = strpos($text, '$this -> demote ( ) ;');
      $made = strpos($text, '@ mkdir ( $Census -> directory , 0o700 )');
      $swept = $made === false ? false : strpos($text, 'Downloads :: sweep ( ) ;', $made);
      $purged = strpos($text, '$this -> purge ( ) ;');
      $checked = $purged === false ? false : strpos($text, '$this -> census ( created : true )', $purged);
      yield assert(
         assertion: $provisioned && $demoted !== false && $made !== false && $demoted < $made && $swept !== false && $checked !== false,
         description: 'root launch: provision(observability) alone; demote, then mkdir the instance dir before the sweep; census(created: true) after purge()'
      );

      // @ Every forwarding header a proxy may add makes the token mandatory
      $Expected = [
         'forwarded', 'via', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'x-real-ip',
         'x-client-ip', 'x-cluster-client-ip', 'cf-connecting-ip', 'true-client-ip', 'fastly-client-ip',
         'x-envoy-external-address',
      ];
      yield assert(
         assertion: Exposition::FORWARDING === $Expected,
         description: 'the forwarding headers are the twelve a proxy may add — got ' . json_encode(Exposition::FORWARDING)
      );
      foreach (Exposition::FORWARDING as $field) {
         yield assert(
            assertion: $field === strtolower($field),
            description: "forwarding header names are lowercase (as Request->headers keys): {$field}"
         );
      }
   }
);

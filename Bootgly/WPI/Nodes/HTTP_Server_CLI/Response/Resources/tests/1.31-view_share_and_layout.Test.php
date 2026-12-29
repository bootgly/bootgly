<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Tests\ViewShareAndLayout;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function assert;
use function bin2hex;
use function escapeshellarg;
use function file_put_contents;
use function getmypid;
use function is_array;
use function is_dir;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function shell_exec;
use function sys_get_temp_dir;
use function unlink;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\View;


return new Test(
   description: 'View::share() persists across clean() and Resources::reset(), follows $data > export() > share() precedence, and View::send() forwards layout overrides (APP-2)',
   test: function () {
      // # 1. Direct contract: defaults, fluent variadic merge, clean() & Resources::reset() survival
      $Response = new Response;
      $View = $Response->View;
      $UsesProp = new ReflectionProperty(View::class, 'uses');

      yield assert(
         assertion: $View->layout === '' && $View->shared === [],
         description: 'Fresh View starts with empty layout and empty shared array'
      );

      $Returned = $View->share(
         ['brand' => 'Initial', 'env' => 'dev'],
         ['brand' => 'Bootgly', 'year' => 2026]
      );
      $View->share(['year' => 2027]);
      $View->layout = 'layouts/main';
      $View->export(['env' => 'req-override', 'csrf' => 'tok-1']);

      yield assert(
         assertion: $Returned === $View
            && $View->shared === ['brand' => 'Bootgly', 'env' => 'dev', 'year' => 2027]
            && $UsesProp->getValue($View) === ['env' => 'req-override', 'csrf' => 'tok-1'],
         description: 'share() returns static and merges variadic + sequential arrays separately from export()'
      );

      // @ clean() drops request-scoped $uses while keeping worker-persistent $layout and $shared
      $View->clean();

      yield assert(
         assertion: $UsesProp->getValue($View) === []
            && $View->layout === 'layouts/main'
            && $View->shared === ['brand' => 'Bootgly', 'env' => 'dev', 'year' => 2027],
         description: 'View::clean() clears export() uses while preserving layout and shared'
      );

      // @ Resources::reset() cleans View without touching $layout or $shared
      $View->export(['temp' => 'request-only']);
      $Response->Resources->reset();

      yield assert(
         assertion: $UsesProp->getValue($View) === []
            && $View->layout === 'layouts/main'
            && $View->shared === ['brand' => 'Bootgly', 'env' => 'dev', 'year' => 2027],
         description: 'Resources::reset() clears export() uses while preserving View layout and shared'
      );

      // # 2. Subprocess render() + send() contract: precedence ($data > export() > share()),
      //   Route non-shadowing, reset isolation, and View::send(..., layout: ...) forwarding.
      $root = sys_get_temp_dir() . '/bootgly-view-share-' . getmypid() . '-' . bin2hex(random_bytes(4));
      mkdir("{$root}/views/layouts", 0700, true);
      mkdir("{$root}/storage", 0700, true);

      file_put_contents(
         "{$root}/views/layouts/main.template.php",
         '<main-layout>@>>$brand;|@yield content;</main-layout>'
      );
      file_put_contents(
         "{$root}/views/layouts/alt.template.php",
         '<alt-layout>@>>$brand;|@yield content;</alt-layout>'
      );
      file_put_contents(
         "{$root}/views/page.template.php",
         'brand=@>>($brand ?? "null");|env=@>>($env ?? "null");|only=@>>($only ?? "none");|route=@>>($Route instanceof \Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Route ? "ok" : "bad");'
      );

      $autoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $script = "{$root}/probe.php";
      file_put_contents($script, <<<PHP
<?php
\$_SERVER['SCRIPT_FILENAME'] = '';
define('BOOTGLY_STORAGE_BASE', '{$root}/storage');
require '{$autoboot}';

use const Bootgly\\WPI;
use Bootgly\\API\\Projects\\Project;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Router;

define('BOOTGLY_PROJECT', new Project(
   name: 'ViewShareProbe',
   boot: static function (): void {},
   exportable: false
));
\$WPI = WPI;
\$WPI->Router = new Router;

\$Response = new Response;
\$Response->View->layout = 'layouts/main';
\$Response->View->share([
   'brand' => 'Bootgly',
   'env' => 'shared',
   'Route' => 'forged-by-share',
]);

// 1) Pure share() + Route non-shadowing + default layout
\$Response->View->render('page');
\$out1 = \$Response->Body->raw;

// 2) export() overrides share(), Route still protected
\$Response->View->export(['env' => 'exported', 'only' => 'req1', 'Route' => 'forged-by-export']);
\$Response->View->render('page');
\$out2 = \$Response->Body->raw;

// 3) render() \$data overrides both export() and share() (including explicit null over shared)
\$Response->View->render('page', ['brand' => null, 'env' => 'caller', 'only' => null]);
\$out3 = \$Response->Body->raw;

// 3b) export() explicit null overrides non-null share() (kills ??= mutant)
\$Response->Resources->reset();
\$Response->View->export(['env' => null]);
\$Response->View->render('page');
\$out3b = \$Response->Body->raw;

// 4) Resources::reset() drops export() while keeping share() and layout
\$Response->Resources->reset();
\$Response->View->render('page');
\$out4 = \$Response->Body->raw;

// 5) View::send() default layout (null -> uses \$View->layout)
\$Response->sent = false;
\$Response->View->send('page');
\$sendDefault = ['body' => \$Response->Body->raw, 'sent' => \$Response->sent];

// 6) View::send(..., layout: false) -> bare fragment
\$Response->sent = false;
\$Response->View->send('page', ['env' => 'bare'], layout: false);
\$sendBareFalse = ['body' => \$Response->Body->raw, 'sent' => \$Response->sent];

// 7) View::send(..., layout: '') -> bare fragment
\$Response->sent = false;
\$Response->View->send('page', ['env' => 'empty'], layout: '');
\$sendBareEmpty = ['body' => \$Response->Body->raw, 'sent' => \$Response->sent];

// 8) View::send(..., layout: 'layouts/alt') -> explicit layout override
\$Response->sent = false;
\$Response->View->send('page', ['env' => 'alt'], layout: 'layouts/alt');
\$sendAlt = ['body' => \$Response->Body->raw, 'sent' => \$Response->sent];

// 9) View::send() with non-string view stays 403
\$Response->code(200);
\$Response->sent = false;
\$Response->View->send(null, layout: 'layouts/alt');
\$sendInvalid = ['code' => \$Response->code, 'sent' => \$Response->sent];

echo json_encode([
   'out1' => \$out1,
   'out2' => \$out2,
   'out3' => \$out3,
   'out3b' => \$out3b,
   'out4' => \$out4,
   'sendDefault' => \$sendDefault,
   'sendBareFalse' => \$sendBareFalse,
   'sendBareEmpty' => \$sendBareEmpty,
   'sendAlt' => \$sendAlt,
   'sendInvalid' => \$sendInvalid,
]);
PHP);

      $Clean = static function (string $dir): void {
         if (is_dir($dir) === false) {
            return;
         }
         $Iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
         );
         foreach ($Iterator as $Entry) {
            $Entry->isDir() ? @rmdir($Entry->getPathname()) : @unlink($Entry->getPathname());
         }
         @rmdir($dir);
      };

      try {
         $cmd = escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 ' . escapeshellarg($script);
         $raw = (string) shell_exec($cmd);
         $res = json_decode($raw, true);

         yield assert(
            assertion: is_array($res)
               && ($res['out1'] ?? null) === '<main-layout>Bootgly|brand=Bootgly|env=shared|only=none|route=ok</main-layout>'
               && ($res['out2'] ?? null) === '<main-layout>Bootgly|brand=Bootgly|env=exported|only=req1|route=ok</main-layout>'
               && ($res['out3'] ?? null) === '<main-layout>|brand=null|env=caller|only=none|route=ok</main-layout>'
               && ($res['out3b'] ?? null) === '<main-layout>Bootgly|brand=Bootgly|env=null|only=none|route=ok</main-layout>'
               && ($res['out4'] ?? null) === '<main-layout>Bootgly|brand=Bootgly|env=shared|only=none|route=ok</main-layout>',
            description: 'render() enforces $data > export() > share(), protects Route, and drops export() while keeping share() on reset: '
               . json_encode($res)
         );

         yield assert(
            assertion: is_array($res)
               && ($res['sendDefault'] ?? null) === [
                  'body' => '<main-layout>Bootgly|brand=Bootgly|env=shared|only=none|route=ok</main-layout>',
                  'sent' => true,
               ]
               && ($res['sendBareFalse'] ?? null) === [
                  'body' => 'brand=Bootgly|env=bare|only=none|route=ok',
                  'sent' => true,
               ]
               && ($res['sendBareEmpty'] ?? null) === [
                  'body' => 'brand=Bootgly|env=empty|only=none|route=ok',
                  'sent' => true,
               ]
               && ($res['sendAlt'] ?? null) === [
                  'body' => '<alt-layout>Bootgly|brand=Bootgly|env=alt|only=none|route=ok</alt-layout>',
                  'sent' => true,
               ]
               && ($res['sendInvalid'] ?? null) === ['code' => 403, 'sent' => true],
            description: 'View::send() forwards layout: null | false | "" | "layouts/alt" to render() and keeps 403 for non-string view: '
               . json_encode($res)
         );
      }
      finally {
         $Clean($root);
      }
   }
);

<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Tests\ForkViewDefaults;


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_keys;
use function assert;
use function fclose;
use function fread;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function gc_status;
use function is_resource;
use function json_encode;
use function str_contains;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ABI\Data\Language;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\View;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


final class CustomView extends View
{
   public string $tag = 'custom';
}


return new Test(
   description: 'Resources::fork() lazily inherits View::$layout and View::$shared for stock and custom factories without eager allocation, closure nesting, or refcount cycles (RSRC-27)',
   test: function () {
      $ResponseProp = new ReflectionProperty(View::class, 'Response');
      $UsesProp = new ReflectionProperty(View::class, 'uses');

      // # 1. Stock built-in: lazy inheritance, zero eager allocation, mutation isolation, export() NOT carried
      $Parent = new Response;
      $Parent->View->layout = 'layouts/main';
      $Parent->View->share(['brand' => 'Bootgly', 'env' => 'prod']);
      $Parent->View->export(['requestSecret' => 'never-fork-uses']);

      $Fork = clone $Parent;

      yield assert(
         assertion: isSet($Fork->Resources->resources['View']) === false
            && $Fork->Resources->resettable === false,
         description: 'fork() does not eagerly allocate View or arm resettable before View is accessed'
      );

      $ForkView = $Fork->View;
      $ForkView->layout = 'layouts/fork';
      $ForkView->share(['brand' => 'ForkBrand', 'onlyFork' => true]);

      yield assert(
         assertion: $ForkView !== $Parent->View
            && $ForkView::class === View::class
            && $ResponseProp->getValue($ForkView) === $Fork
            && $UsesProp->getValue($ForkView) === []
            && $Fork->Resources->resettable === true
            && $Parent->View->layout === 'layouts/main'
            && $Parent->View->shared === ['brand' => 'Bootgly', 'env' => 'prod'],
         description: 'fork() lazily constructs a fresh View bound to the fork with inherited layout/shared, empty uses, and isolated mutations'
      );

      // # 2. Stock built-in empty defaults keep exact stock built-in closure identity (fast path)
      $Plain = new Response;
      $StockDef = $Plain->Resources->definitions['View'];
      $Plain->View; // materialize with empty defaults
      $PlainFork = clone $Plain;

      // Clearing defaults on a wrapped fork and forking again restores exact stock built-in identity
      $ForkView->layout = '';
      $ForkView->shared = [];
      $ClearedFork = clone $Fork;

      yield assert(
         assertion: $PlainFork->Resources->definitions['View'] === $StockDef
            && $ClearedFork->Resources->definitions['View'] === $StockDef,
         description: 'Stock View with empty layout & shared keeps/restores exact stock built-in factory identity without wrapper closure'
      );

      // # 3. Chained forks: unmaterialized intermediate (COW) AND materialized+mutated intermediate (zero nesting)
      $Chain1 = clone $Parent; // View NOT accessed
      $Chain2 = clone $Chain1; // View NOT accessed
      $Chain3 = clone $Chain2;
      $cowSameFactory = $Chain1->Resources->definitions['View'] === $Chain2->Resources->definitions['View']
         && $Chain2->Resources->definitions['View'] === $Chain3->Resources->definitions['View'];

      $Chain3View = $Chain3->View;

      yield assert(
         assertion: $cowSameFactory
            && isSet($Chain1->Resources->resources['View']) === false
            && isSet($Chain2->Resources->resources['View']) === false
            && $Chain3View->layout === 'layouts/main'
            && $Chain3View->shared === ['brand' => 'Bootgly', 'env' => 'prod']
            && $ResponseProp->getValue($Chain3View) === $Chain3,
         description: 'Chained forks without materializing View carry the wrapped factory by COW and materialize lazily on the leaf fork'
      );

      // Materialize and mutate at each hop: verify zero closure nesting
      $Hop1 = clone $Parent;
      $Hop1->View->layout = 'layouts/hop1';
      $Hop1->View->share(['hop1' => 1]);
      $Hop2 = clone $Hop1;
      $Hop2->View->layout = 'layouts/hop2';
      $Hop2->View->share(['hop2' => 2]);
      $Hop3 = clone $Hop2;

      $hop3Vars = new ReflectionFunction($Hop3->Resources->definitions['View'])->getStaticVariables();
      $Hop3View = $Hop3->View;

      yield assert(
         assertion: array_keys($hop3Vars) === ['layout', 'shared']
            && $Hop3View->layout === 'layouts/hop2'
            && $Hop3View->shared === ['brand' => 'Bootgly', 'env' => 'prod', 'hop1' => 1, 'hop2' => 2]
            && $ResponseProp->getValue($Hop3View) === $Hop3,
         description: 'Chained mount+forks on stock View unwrap back to a direct factory with zero closure nesting: '
            . json_encode(array_keys($hop3Vars))
      );

      // # 4. Custom View factory (subclass + explicit empty layout/shared override + WeakMap unwrapping)
      $builds = 0;
      $CustomFactory = static function (object $Context) use (&$builds): CustomView {
         if ($Context instanceof Response === false) {
            throw new RuntimeException('Expected Response context.');
         }
         $builds++;
         $View = new CustomView($Context);
         $View->layout = 'layouts/factory-default';
         $View->shared = ['origin' => 'factory'];

         return $View;
      };

      $CustomParent = new Response;
      $CustomParent->Resources->define('View', $CustomFactory);
      $CustomParentView = $CustomParent->View;
      // Explicitly clear BOTH layout and shared (must override factory defaults on fork!)
      $CustomParentView->layout = '';
      $CustomParentView->shared = [];

      $CustomFork1 = clone $CustomParent;
      $buildsAfterFork1 = $builds;
      $CustomFork1View = $CustomFork1->View;
      $buildsAfterAccess1 = $builds;
      $fork1Layout = $CustomFork1View->layout;
      $fork1Shared = $CustomFork1View->shared;

      // Mutate and chain-fork again: WeakMap must unwrap to original $CustomFactory (no double wrapping!)
      $CustomFork1View->layout = 'layouts/custom-hop2';
      $CustomFork1View->share(['hop' => 2]);
      $CustomFork2 = clone $CustomFork1;
      $customVars2 = new ReflectionFunction($CustomFork2->Resources->definitions['View'])->getStaticVariables();
      $CustomFork2View = $CustomFork2->View;

      yield assert(
         assertion: $buildsAfterFork1 === 1
            && $buildsAfterAccess1 === 2
            && $builds === 3
            && $CustomFork1View instanceof CustomView
            && $CustomFork1View !== $CustomParentView
            && $fork1Layout === ''
            && $fork1Shared === []
            && $ResponseProp->getValue($CustomFork1View) === $CustomFork1
            && ($customVars2['BaseFactory'] ?? null) === $CustomFactory
            && $CustomFork2View instanceof CustomView
            && $CustomFork2View->layout === 'layouts/custom-hop2'
            && $CustomFork2View->shared === ['hop' => 2],
         description: 'Custom View factory stays lazy on fork, preserves explicit empty layout and shared overrides, and unwraps via WeakMap without double-wrapping'
      );

      // # 4b. Stock single-axis forks (layout-only / shared-only), post-fork define(), and secondary named View
      $LayoutOnlyParent = new Response;
      $LayoutOnlyParent->View->layout = 'layouts/only';
      $LayoutOnlyFork = clone $LayoutOnlyParent;

      $SharedOnlyParent = new Response;
      $SharedOnlyParent->View->share(['only' => 1]);
      $SharedOnlyFork = clone $SharedOnlyParent;

      $RedefinedFork = clone $Parent;
      $RedefinedFork->Resources->define('View', static function (object $Context): View {
         if ($Context instanceof Response === false) {
            throw new RuntimeException('Expected Response context.');
         }
         $Fresh = new View($Context);
         $Fresh->layout = 'layouts/redefined';
         $Fresh->shared = ['fresh' => true];

         return $Fresh;
      });
      $RedefinedView = $RedefinedFork->View;

      $NamedParent = new Response;
      $NamedParent->Resources->define('MailView', static function (object $Context): View {
         if ($Context instanceof Response === false) {
            throw new RuntimeException('Expected Response context.');
         }

         return new View($Context);
      });
      $NamedParent->MailView->layout = 'layouts/email';
      $NamedParent->MailView->share(['from' => 'noreply@example.com']);
      $NamedFork = clone $NamedParent;
      $namedLazyBefore = isSet($NamedFork->Resources->resources['MailView']) === false;
      $NamedForkView = $NamedFork->MailView;

      yield assert(
         assertion: $LayoutOnlyFork->View->layout === 'layouts/only'
            && $LayoutOnlyFork->View->shared === []
            && $SharedOnlyFork->View->layout === ''
            && $SharedOnlyFork->View->shared === ['only' => 1]
            && $RedefinedView->layout === 'layouts/redefined'
            && $RedefinedView->shared === ['fresh' => true]
            && $namedLazyBefore === true
            && $NamedForkView->layout === 'layouts/email'
            && $NamedForkView->shared === ['from' => 'noreply@example.com']
            && $ResponseProp->getValue($NamedForkView) === $NamedFork,
         description: 'Layout-only, shared-only, post-fork define(), and secondary named View forks all preserve exact defaults'
      );

      // # 5. fetch() after release() still cleans View (RELEASABLE[View::class]) while keeping defaults
      $ReleasedFork = clone $Parent;
      $ReleasedFork->Resources->release();
      $LateView = $ReleasedFork->View;

      yield assert(
         assertion: $LateView::class === View::class
            && $ResponseProp->isInitialized($LateView) === false
            && $LateView->layout === 'layouts/main'
            && $LateView->shared === ['brand' => 'Bootgly', 'env' => 'prod'],
         description: 'fetch() on a released forked registry cleans the wrapped View (Releasable weak edge) while preserving layout and shared'
      );

      // # 6. Real Response::defer() with configured View defaults frees by refcount (zero GC runs)
      $WPI = WPI;
      $ParkedProp = new ReflectionProperty(Response::class, 'Pool');
      $ContextsProp = new ReflectionProperty(Language::class, 'Contexts');

      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $OldAmbientReq = isSet($WPI->Request) ? $WPI->Request : null;
      $OldAmbientRes = isSet($WPI->Response) ? $WPI->Response : null;
      $OldPool = $ParkedProp->getValue();
      $OldContexts = $ContextsProp->getValue();
      $oldTimeout = Response::$deferredTimeout;
      $collectable = gc_enabled();

      $Sockets = [];
      $Select = null;

      try {
         $Peers = new class implements Connections {
            public function connect (): bool
            {
               return false;
            }
         };
         $Select = new Select($Peers);
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         $WPI->Router = new Router;
         $ParkedProp->setValue(null, []);
         Response::$deferredTimeout = 0;

         $Decode = static function (string $path): Request {
            $Connection = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
            $Connection->ip = '127.0.0.1';
            $Connection->port = 40132;
            $Connection->encrypted = false;
            $Connection->writes = 1;
            $Package = new class extends TCPPackages {
               public function __construct () {}

               public function reject (string $raw): void
               {
                  throw new RuntimeException("Rejected: {$raw}");
               }
            };
            $Package->Connection = $Connection;
            $Request = new Request;
            $Request->reset();
            $buffer = "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n";
            $Request->decode($Package, $buffer, strlen($buffer));

            return $Request;
         };

         $WPI->Request = $Decode('/ambient');
         $WPI->Response = new Response;

         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open socket pair.');
         }
         [$ServerSock, $ClientSock] = $Pair;
         stream_set_blocking($ServerSock, false);
         stream_set_blocking($ClientSock, false);
         $Sockets[] = $ServerSock;
         $Sockets[] = $ClientSock;

         $Connection = new Connection($ServerSock, '127.0.0.1', 40132);
         $WorkerResponse = new Response;
         $WorkerResponse->View->layout = 'layouts/main';
         $WorkerResponse->View->share(['brand' => 'Bootgly']);

         gc_disable();
         $runsBefore = gc_status()['runs'];

         // Non-View deferred route: View never mounted, freed by refcount
         $WorkerResponse->reset($Connection, $Decode('/defer-json'));
         $nonViewMounted = null;
         $WeakNonView = null;
         $WorkerResponse->defer(static function (Response $Deferred) use (&$nonViewMounted, &$WeakNonView): void {
            $nonViewMounted = isSet($Deferred->Resources->resources['View']);
            $WeakNonView = WeakReference::create($Deferred);
            $Deferred->JSON->send(['ok' => true]);
         });
         $WorkerResponse->reset($Connection, $Decode('/defer-view'));

         // View deferred route: inherits layout + shared, freed by refcount (both Response and View)
         $inheritedLayout = null;
         $inheritedShared = null;
         $WeakDeferred = null;
         $WeakView = null;
         $WorkerResponse->defer(static function (Response $Deferred) use (&$inheritedLayout, &$inheritedShared, &$WeakDeferred, &$WeakView): void {
            $View = $Deferred->View;
            $inheritedLayout = $View->layout;
            $inheritedShared = $View->shared;
            $WeakDeferred = WeakReference::create($Deferred);
            $WeakView = WeakReference::create($View);
            $Deferred->Plaintext->send('done');
         });
         $WorkerResponse->reset($Connection, $Decode('/next'));

         $wire = '';
         while (true) {
            $chunk = @fread($ClientSock, 65_536);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $wire .= $chunk;
         }
         $runsAfter = gc_status()['runs'];

         yield assert(
            assertion: $nonViewMounted === false
               && $WeakNonView?->get() === null
               && $inheritedLayout === 'layouts/main'
               && $inheritedShared === ['brand' => 'Bootgly']
               && $WeakDeferred?->get() === null
               && $WeakView?->get() === null
               && str_contains($wire, '{"ok":true}')
               && str_contains($wire, 'done')
               && $runsAfter === $runsBefore,
            description: 'Deferred Response with configured View defaults stays lazy on non-View routes, inherits layout/shared on View routes, and reclaims by refcounting with zero GC runs'
         );
      }
      finally {
         if ($collectable) {
            gc_enable();
         }
         if ($Select !== null) {
            try {
               $Select->destroy();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }
         $ParkedProp->setValue(null, $OldPool);
         $ContextsProp->setValue(null, $OldContexts);
         Response::$deferredTimeout = $oldTimeout;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldRouter !== null) {
            $WPI->Router = $OldRouter;
         }
         else {
            unset($WPI->Router);
         }
         if ($OldAmbientReq !== null) {
            $WPI->Request = $OldAmbientReq;
         }
         else {
            unset($WPI->Request);
         }
         if ($OldAmbientRes !== null) {
            $WPI->Response = $OldAmbientRes;
         }
         else {
            unset($WPI->Response);
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         gc_collect_cycles();
      }
   }
);

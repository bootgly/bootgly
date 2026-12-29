<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources;


use const BOOTGLY_PROJECT;
use function defined;
use function is_string;
use function preg_match;
use function str_contains;
use Closure;
use Error;
use LogicException;
use Throwable;

use const Bootgly\WPI;
use Bootgly\ABI\Code\__String\Path;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\IO\FS\File;
use Bootgly\ABI\Templates\Template;
use Bootgly\ACI\Events\Abandonment;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource\Releasable;


/**
 * Built-in view response renderer.
 */
class View extends Resource
{
   use Releasable;


   // * Config
   /**
    * Default layout wrapping every rendered view that declares no `@extends`.
    * Empty disables it; a per-render `layout:` argument overrides it.
    */
   public string $layout = '';
   /**
    * Worker-persistent variables shared with every rendered view.
    *
    * Unlike `export()` (request-scoped, dropped by `clean()` between requests),
    * `$shared` survives per-request `clean()` resets and carries across
    * `Response::defer()` forks. Precedence in `render()` is:
    * caller `$data` > per-request `export()` > worker-persistent `share()`.
    *
    * @var array<string,mixed>
    */
   public array $shared = [];

   // * Data
   protected Response $Response;
   /** @var array<string,mixed> */
   protected array $uses = [];

   // * Metadata
   // ...


   public function __construct (Response $Response)
   {
      parent::__construct(persistent: true, scoped: true);

      // * Data
      $this->Response = $Response;
      $this->uses = [];
   }

   /**
    * Drop the exported variables between requests (audit 2026-07-27 M2).
    *
    * `View` is a persistent resource, so without this the `$uses` map built by
    * one request's `export()` survives into the next request on the same
    * worker and is merged into its render — handing request A's user, tenant
    * or CSRF value to request B's template. Worker-persistent `$layout` and
    * `$shared` remain intact across resets.
    *
    * It also lets the response go (Releasable), on every clean — between
    * requests (`Resources::reset()`, the persistent response's included),
    * when it is replaced or removed (`Resources::detach()`), and when a
    * forked response's deferred job ends (`Resources::release()`): from the
    * first one on, the response is held weakly and read through that edge
    * for as long as it lives.
    */
   public function clean (): void
   {
      $this->uses = [];

      $this->release();
   }

   /**
    * Export variables to rendered views.
    *
    * @param array<string,mixed> ...$variables
    */
   public function export (array ...$variables): static
   {
      foreach ($variables as $var) {
         foreach ($var as $key => $value) {
            $this->uses[$key] = $value;
         }
      }

      return $this;
   }

   /**
    * Render one project view without sending it yet.
    *
    * @param array<string,mixed>|null $data
    * @param null|string|false $layout Layout override: null uses the configured
    *   default, false/'' renders bare, a name selects that layout.
    *
    * @throws LogicException After an accepted `Response::upgrade()`: the
    *    connection switches protocols when the response is emitted, and no
    *    body may follow the `101`.
    */
   public function render (string $view, null|array $data = null, null|Closure $callback = null, null|string|false $layout = null): Response
   {
      $Response = $this->Response ?? $this->resolve(); // @phpstan-ignore nullCoalesce.initializedProperty

      // ? A protocol switch is pending: the connection leaves HTTP when this
      //   response is emitted, and no view may follow it
      if ($Response->Protocol !== null) {
         throw new LogicException(
            'render() after upgrade(): the connection switches protocols when this response is emitted.'
         );
      }
      if ($Response->committed || $Response->opening || Exchange::fetch($Response)?->committed === true) {
         throw new LogicException(
            'render() after open(): the response head was already committed.'
         );
      }
      // ?!
      if ( !defined('BOOTGLY_PROJECT') ) {
         throw new Error('HTTP_Server_CLI must be started through a Project. BOOTGLY_PROJECT is not defined.');
      }

      // ? Normalize + whitelist the view name locally (audit F-12). `render()`
      //   is include-based, so a traversal here is RCE, not mere LFI. The
      //   downstream `File::guard()` (realpath + base containment) blocks it
      //   today, but that is one default flip away from arbitrary inclusion —
      //   keep the guard explicit at the sink, mirroring `Response::upload()`.
      //   Reject empty, null bytes, absolute paths, `..`, and any character
      //   outside `[A-Za-z0-9_/-]`; then collapse the path. Rejection precedes
      //   normalization so a traversal attempt is denied, never resolved into
      //   a different in-jail path.
      if (
         $view === ''
         || str_contains($view, "\0")
         || $view[0] === '/'
         || preg_match('#^[\w/-]+$#', $view) !== 1
      ) {
         return $Response->code(403);
      }
      $view = Path::normalize($view);

      $views = BOOTGLY_PROJECT->path . 'views/';

      $File = new File("{$views}{$view}" . Template::EXTENSION, base: $views);

      if ($File->exists === false) {
         return $Response->code(403);
      }

      // @ Set variables
      if ($data === null) {
         $data = [];
      }
      $data['Route'] = WPI->Router->Route;

      // @ Extend variables (precedence: render $data > export() > share())
      $data = $data + $this->uses + $this->shared;

      // @ Render Template (the engine buffers its own output)
      $Template = new Template($File);
      // ! Named templates (@extends, @include, @component) resolve inside the
      //   views jail, and the default layout wraps this render — both scoped
      //   here, restoring the previous base path + layout afterwards.
      $path = Template::$path;
      $default = Template::$layout;
      Template::$path = $views;
      Template::$layout = match (true) {
         $layout === false => '',
         $layout === null => $this->layout,
         default => $layout
      };
      try {
         $content = $Template->render($data);
      }
      catch (Throwable $Throwable) {
         // ? An Abandonment raised inside a view (directly or wrapped in a
         //   TemplateException by ABI\Templates\Template) unwinds the deferred
         //   job instead of producing an empty 200 or notifying Throwables.
         for ($Cause = $Throwable; $Cause !== null; $Cause = $Cause->getPrevious()) {
            if ($Cause instanceof Abandonment) {
               throw $Cause;
            }
         }

         $content = '';
         Throwables::notify($Throwable, ['origin' => 'view']);
      }
      finally {
         Template::$path = $path;
         Template::$layout = $default;
      }

      $Response->Body->raw = $content;

      // @ Set $Response properties
      $Response->source = 'content';
      $Response->type = '';

      // @ Call callback
      if ($callback !== null) {
         $callback($content, $Throwable ?? null);
      }

      return $Response;
   }

   /**
    * Render and send one project view.
    *
    * @param array<string,mixed>|null $data
    * @param null|string|false $layout Layout override: null uses the configured
    *   default, false/'' renders bare, a name selects that layout.
    */
   public function send (mixed $view = null, null|array $data = null, null|Closure $callback = null, null|string|false $layout = null): Response
   {
      if (is_string($view) === false) {
         $Response = $this->Response ?? $this->resolve(); // @phpstan-ignore nullCoalesce.initializedProperty

         return $Response->code(403)->send('');
      }

      return $this->render($view, $data, $callback, $layout)->send();
   }

   /**
    * Share worker-persistent variables with rendered views.
    *
    * Unlike `export()`, shared variables survive per-request `clean()` resets
    * and carry across `Response::defer()` forks. Later calls overwrite earlier
    * keys; per-request `export()` and render `$data` take precedence.
    *
    * @param array<string,mixed> ...$variables
    */
   public function share (array ...$variables): static
   {
      foreach ($variables as $var) {
         foreach ($var as $key => $value) {
            $this->shared[$key] = $value;
         }
      }

      return $this;
   }
}

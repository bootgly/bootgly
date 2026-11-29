<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

/**
 * The Skills specs' fixture helpers: `write` lays files under a root
 * (`['skill/SKILL.md' => '…']`), `remove` deletes a tree without following a
 * link, `call` answers one stateless request on a server and decodes it.
 */

use Bootgly\API\RPC\MCP;


return [
   'write' => static function (string $root, array $files): void {
      foreach ($files as $relative => $contents) {
         $path = "{$root}/{$relative}";
         $directory = dirname($path);
         if (is_dir($directory) === false) {
            mkdir($directory, 0o755, true);
         }
         file_put_contents($path, $contents);
      }
   },
   'remove' => static function (string $root): void {
      $Remove = static function (string $path) use (&$Remove): void {
         // ? A link, a file, a FIFO: anything but a directory
         if (is_link($path) || (file_exists($path) && is_dir($path) === false)) {
            unlink($path);

            return;
         }
         if (is_dir($path) === false) {
            return;
         }
         foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
               $Remove("{$path}/{$entry}");
            }
         }
         rmdir($path);
      };
      $Remove($root);
   },
   'call' => static function (MCP $Server, string $method, array $params = [], mixed $context = null): string {
      $params['_meta'] = [
         'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
         'io.modelcontextprotocol/clientCapabilities' => new stdClass
      ];

      return (string) $Server->handle(
         json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_UNESCAPED_SLASHES),
         $context
      );
   }
];

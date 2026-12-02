<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

// Telegram: a bot posts the announcement in a channel or group, in HTML parse
// mode (4096 characters); the link preview shows the post, or the release when
// there is no post.
//
// Environment:
//   TELEGRAM_BOT_TOKEN   token of a bot allowed to post in TELEGRAM_CHAT
//   TELEGRAM_CHAT        channel or group username, or id (default: @bootgly)


return new class implements Network
{
   // * Data
   /**
    * 4096 characters.
    */
   public private(set) int $limit = 4096;
   /**
    * TELEGRAM_CHAT, or @bootgly.
    */
   protected string $chat;


   /**
    * Reads the chat to post in.
    */
   public function __construct ()
   {
      // !
      $chat = (string) getenv('TELEGRAM_CHAT');
      $this->chat = $chat !== '' ? $chat : '@bootgly';
   }

   /**
    * @param array{tag: string, kind: string, summary: string, sections: list<array{string, list<string>}>, post: string, link: string, URL: string, upgrade: string} $content
    *
    * @return array<string,mixed>
    */
   public function compose (array $content): array
   {
      // !
      ['tag' => $tag, 'kind' => $kind, 'summary' => $summary, 'sections' => $sections, 'post' => $post, 'link' => $link, 'URL' => $URL, 'upgrade' => $upgrade] = $content;

      // @
      $lines = ["🚀 <b>Bootgly {$tag} is out</b> — a {$kind} release"];
      if ($summary !== '') {
         $lines[] = '';
         $lines[] = $this->escape($summary);
      }
      // @@
      foreach ($sections as [$title, $items]) {
         $lines[] = '';
         $lines[] = "<b>{$title}</b>";
         foreach ($items as $item) {
            $escaped = $this->escape($item);
            $lines[] = "• {$escaped}";
         }
      }
      $lines[] = '';
      $lines[] = "Upgrade: <code>{$upgrade}</code>";
      if ($post !== '') {
         $lines[] = "📝 Blog: {$link}";
      }
      $lines[] = "📦 Release notes: {$URL}";

      // :
      return [
         'chat_id' => $this->chat,
         'text' => implode("\n", $lines),
         'parse_mode' => 'HTML',
         'link_preview_options' => ['url' => $link],
      ];
   }

   /**
    * @param array<string,mixed> $payload
    */
   public function measure (array $payload): int
   {
      // !
      $text = $payload['text'] ?? '';

      // :
      return mb_strlen(is_string($text) ? $text : '');
   }

   /**
    * Checks the bot token and the chat.
    */
   public function check (): bool
   {
      // :
      return preg_match('/^\d+:[\w-]+$/D', (string) getenv('TELEGRAM_BOT_TOKEN')) === 1
         && preg_match('/^(@\w{5,32}|-?\d+)$/D', $this->chat) === 1;
   }

   /**
    * @return array{string,bool}
    */
   public function post (string $body, string $repository): array
   {
      // !
      $secret = (string) getenv('TELEGRAM_BOT_TOKEN');

      // @
      $failure = send('telegram', "https://api.telegram.org/bot{$secret}/sendMessage", ['Content-Type: application/json'], $body,
         static fn (int $status, array $answer): bool => $status === 200 && ($answer['ok'] ?? false) === true
      );

      // :
      return $failure ?? ['posted', false];
   }

   /**
    * Nothing to rotate.
    */
   public function rotate (string $repository): bool
   {
      // : A bot token does not rotate
      return true;
   }

   /**
    * Escapes Markdown-flavored text for Telegram's HTML parse mode (`code` and **bold** kept).
    *
    * Code spans are split out first: Telegram allows no entity inside `code`, so
    * a `**` in a span (a glob such as `configs/**`) is never read as bold.
    */
   private function escape (string $text): string
   {
      // !
      $pieces = preg_split('/(`[^`]+`)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
      $pieces = $pieces === false ? [$text] : $pieces;
      $escaped = '';

      // @@ Odd pieces are the code spans
      foreach ($pieces as $index => $piece) {
         if ($index % 2 === 1) {
            $code = htmlspecialchars(substr($piece, 1, -1), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $escaped .= "<code>{$code}</code>";
            continue;
         }

         $piece = htmlspecialchars($piece, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
         $escaped .= preg_replace('/\*\*([^*]+)\*\*/', '<b>$1</b>', $piece) ?? $piece;
      }

      // :
      return $escaped;
   }
};

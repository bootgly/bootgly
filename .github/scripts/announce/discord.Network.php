<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

// Discord: a webhook posts the announcement as a message (2000 characters); the
// first link unfurls into its card, like a link posted by hand, and `<…>` keeps
// the release link a link.
//
// Environment:
//   DISCORD_WEBHOOK_URL  webhook of the Discord announcements channel


return new class implements Network
{
   // * Data
   /**
    * 2000 characters.
    */
   public private(set) int $limit = 2000;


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
      $lines = ["🚀 **Bootgly {$tag} is out** — a {$kind} release"];
      if ($summary !== '') {
         $lines[] = '';
         $lines[] = $summary;
      }
      // @@
      foreach ($sections as [$title, $items]) {
         $lines[] = '';
         $lines[] = "**{$title}**";
         foreach ($items as $item) {
            $lines[] = "• {$item}";
         }
      }
      $lines[] = '';
      $lines[] = "Upgrade: `{$upgrade}`";
      $lines[] = $post !== '' ? "📝 {$link}" : "📦 {$URL}";
      if ($post !== '') {
         $lines[] = "📦 Release notes: <{$URL}>";
      }

      // :
      return [
         'content' => implode("\n", $lines),
         'allowed_mentions' => ['parse' => []],
      ];
   }

   /**
    * @param array<string,mixed> $payload
    */
   public function measure (array $payload): int
   {
      // !
      $text = $payload['content'] ?? '';

      // :
      return mb_strlen(is_string($text) ? $text : '');
   }

   /**
    * Checks the webhook URL.
    */
   public function check (): bool
   {
      // :
      return preg_match('#^https://(?:discord|discordapp)\.com/api/(?:v\d+/)?webhooks/\d+/[\w-]+$#D', (string) getenv('DISCORD_WEBHOOK_URL')) === 1;
   }

   /**
    * @return array{string,bool}
    */
   public function post (string $body, string $repository): array
   {
      // !
      $secret = (string) getenv('DISCORD_WEBHOOK_URL');

      // @
      $failure = send('discord', "{$secret}?wait=true", ['Content-Type: application/json'], $body,
         static fn (int $status, array $answer): bool => $status === 200 && isset($answer['id'])
      );

      // :
      return $failure ?? ['posted', false];
   }

   /**
    * Nothing to rotate.
    */
   public function rotate (string $repository): bool
   {
      // : A webhook does not rotate
      return true;
   }
};

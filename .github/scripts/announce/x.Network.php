<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

// X: posts the announcement as plain text, 280 weighted characters (weigh()),
// with one link — its card — and the summary only when it fits whole.
//
// X posts with an OAuth 2.0 access token traded for its refresh token, which X
// replaces on every trade: the new one is saved into the X_REFRESH_TOKEN secret
// (of environment X_ENVIRONMENT, or of the repository) at once with
// `gh secret set` and GH_SECRETS_PAT. The current token is saved back first: a
// token that cannot write the secret fails the run before X spends anything.
// rotate() only makes that trade — a monthly run keeps the token from expiring
// between releases. From the trade until the new token is saved, SIGINT and
// SIGTERM (a cancelled or timed-out job) are held off, and gh runs in a session
// of its own, out of the job's signals; a kill still loses the token.
//
// Environment:
//   X_CLIENT_ID          OAuth 2.0 client of the X app (scopes: tweet.read,
//   X_CLIENT_SECRET      tweet.write, users.read, media.write, offline.access)
//   X_REFRESH_TOKEN      its current refresh token (rotated by every run)
//   X_ENVIRONMENT        environment holding the X secrets (default: none,
//                        repository secrets)
//   GH_SECRETS_PAT       token allowed to write that secret


return new class implements Network
{
   // * Data
   /**
    * 280 weighted characters (weigh()).
    */
   public private(set) int $limit = 280;


   /**
    * @param array<string,mixed> $content
    *
    * @return array<string,mixed>
    */
   public function compose (array $content): array
   {
      if (($content['mode'] ?? 'release') === 'highlight') {
         /** @var array<string,string> $copy */
         $copy = is_array($content['copy'] ?? null) ? $content['copy'] : [];

         // :
         return ['text' => $this->flatten((string) ($copy['x'] ?? ''))];
      }

      // !
      /** @var array{tag: string, kind: string, summary: string, sections: list<array{string, list<string>}>, post: string, link: string, URL: string, upgrade: string} $content */
      ['tag' => $tag, 'kind' => $kind, 'summary' => $summary, 'post' => $post, 'link' => $link, 'URL' => $URL, 'upgrade' => $upgrade] = $content;

      // @ One link, and the summary only when it fits whole
      $head = "🚀 Bootgly {$tag} is out — a {$kind} release";
      $target = $post !== '' ? $link : $URL;
      $tail = "Upgrade: {$upgrade}\n{$target}\n\n#PHP #Bootgly";
      $x = "{$head}\n\n{$tail}";
      if ($summary !== '') {
         $flat = $this->flatten($summary);
         $long = "{$head}\n\n{$flat}\n\n{$tail}";
         $x = $this->weigh($long) <= $this->limit ? $long : $x;
      }

      // :
      return ['text' => $x];
   }

   /**
    * @param array<string,mixed> $payload
    */
   public function measure (array $payload): int
   {
      // !
      $text = $payload['text'] ?? '';

      // :
      return $this->weigh(is_string($text) ? $text : '');
   }

   /**
    * Checks that the four X secrets are set.
    */
   public function check (): bool
   {
      // :
      return (string) getenv('X_CLIENT_ID') !== ''
         && (string) getenv('X_CLIENT_SECRET') !== ''
         && (string) getenv('X_REFRESH_TOKEN') !== ''
         && (string) getenv('GH_SECRETS_PAT') !== '';
   }

   /**
    * @param null|array{path: string, filename: string, mime: string, bytes: int, sha256: string, alt: string} $media
    *
    * @return array{string,bool}
    */
   public function post (string $body, string $repository, null|array $media = null): array
   {
      // ! A bearer token traded for the refresh token, rotated on the way
      [$access, $saved] = $this->authorize($repository);
      // ? Not traded (reported)
      if ($access === null) {
         return ['not authorized', true];
      }

      // @ Upload PNG via X API v2 chunked media upload when highlight carries an image
      if ($media !== null) {
         [$mediaId, $uploadFailure] = $this->upload($access, $media);
         if ($uploadFailure !== null) {
            if ($saved === false) {
               report('error', 'x: media upload failed and the rotated refresh token was not saved — authorize the app again and set X_REFRESH_TOKEN.');
            }
            return $uploadFailure;
         }
         $payload = json_decode($body, true);
         $payload = is_array($payload) ? $payload : [];
         $payload['media'] = ['media_ids' => [$mediaId]];
         $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
      }

      // @
      $failure = send('x', 'https://api.x.com/2/tweets', ['Content-Type: application/json', "Authorization: Bearer {$access}"], $body,
         static function (int $status, array $answer): bool {
            $data = $answer['data'] ?? null;
            return $status >= 200 && $status < 300 && is_array($data) && is_string($data['id'] ?? null);
         }
      );
      // ? Not posted (reported)
      if ($failure !== null) {
         if ($saved === false) {
            report('error', 'x: post failed and the rotated refresh token was not saved — authorize the app again and set X_REFRESH_TOKEN.');
         }
         return $failure;
      }
      // ? Posted, but X's next refresh token is lost: re-running this job would only fail
      if ($saved === false) {
         report('error', 'x: posted, but its refresh token was not saved — do not re-run this job; authorize the app again and set X_REFRESH_TOKEN.');
         return ['posted, token not saved', true];
      }

      // :
      return [$media !== null ? 'posted (image)' : 'posted', false];
   }

   /**
    * Uploads a verified PNG (<= 5 MiB) via X API v2 chunked media upload:
    *   1. POST /2/media/upload/initialize (JSON) -> data.id
    *   2. POST /2/media/upload/{id}/append (multipart/form-data, segment_index=0)
    *   3. POST /2/media/upload/{id}/finalize
    *
    * @param array{path: string, filename: string, mime: string, bytes: int, sha256: string, alt: string} $media
    *
    * @return array{null|string, null|array{string,bool}}
    */
   private function upload (#[SensitiveParameter] string $access, array $media): array
   {
      $authHeader = "Authorization: Bearer {$access}";

      // @ 1. Initialize
      $initBody = json_encode([
         'media_type' => $media['mime'],
         'total_bytes' => $media['bytes'],
         'media_category' => 'tweet_image',
      ], JSON_THROW_ON_ERROR);
      [$status, $response, $error] = request('POST', 'https://api.x.com/2/media/upload/initialize', [
         'Content-Type: application/json',
         $authHeader,
      ], $initBody);
      $answer = json_decode($response, true);
      $data = is_array($answer) ? ($answer['data'] ?? null) : null;
      $mediaId = is_array($data) ? ($data['id'] ?? null) : null;
      if ($status < 200 || $status >= 300 || is_string($mediaId) === false || preg_match('/^\d+$/D', $mediaId) !== 1) {
         $hint = $status === 403 ? ' (re-authorize the X app with the media.write scope — see announce.yml)' : '';
         $reason = is_array($answer) ? ($answer['detail'] ?? $answer['title'] ?? $answer['message'] ?? '') : '';
         $reason = is_string($reason) ? $reason : '';
         report('error', "x: media upload initialize failed (HTTP {$status}) {$reason} {$error}{$hint}");
         return [null, ["media init failed (HTTP {$status})", true]];
      }

      // @ 2. Append (single <= 5 MiB segment; 204 No Content has an empty body)
      [$appendStatus, $appendResponse, $appendError] = request('POST', "https://api.x.com/2/media/upload/{$mediaId}/append", [
         $authHeader,
      ], [
         'segment_index' => '0',
         'media' => new CURLFile($media['path'], $media['mime'], $media['filename']),
      ]);
      if ($appendStatus < 200 || $appendStatus >= 300) {
         $appendAnswer = json_decode($appendResponse, true);
         $reason = is_array($appendAnswer) ? ($appendAnswer['detail'] ?? $appendAnswer['title'] ?? '') : '';
         $reason = is_string($reason) ? $reason : '';
         report('error', "x: media upload append failed (HTTP {$appendStatus}) {$reason} {$appendError}");
         return [null, ["media append failed (HTTP {$appendStatus})", true]];
      }

      // @ 3. Finalize (suppress libcurl's automatic form Content-Type on bodyless POST)
      [$finalStatus, $finalResponse, $finalError] = request('POST', "https://api.x.com/2/media/upload/{$mediaId}/finalize", [
         $authHeader,
         'Content-Type:',
      ], '');
      if ($finalStatus < 200 || $finalStatus >= 300) {
         $finalAnswer = json_decode($finalResponse, true);
         $reason = is_array($finalAnswer) ? ($finalAnswer['detail'] ?? $finalAnswer['title'] ?? '') : '';
         $reason = is_string($reason) ? $reason : '';
         report('error', "x: media upload finalize failed (HTTP {$finalStatus}) {$reason} {$finalError}");
         return [null, ["media finalize failed (HTTP {$finalStatus})", true]];
      }

      // @ 4. Accessibility alt text (best-effort: never abort posting after token rotation)
      if ($media['alt'] !== '') {
         $metaBody = json_encode([
            'id' => $mediaId,
            'metadata' => [
               'alt_text' => ['text' => mb_substr($media['alt'], 0, 1000, 'UTF-8')],
            ],
         ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
         [$metaStatus, $metaResponse, $metaError] = request('POST', 'https://api.x.com/2/media/metadata', [
            'Content-Type: application/json',
            $authHeader,
         ], $metaBody);
         if ($metaStatus < 200 || $metaStatus >= 300) {
            $metaAnswer = json_decode($metaResponse, true);
            $reason = is_array($metaAnswer) ? ($metaAnswer['detail'] ?? $metaAnswer['title'] ?? '') : '';
            $reason = is_string($reason) ? $reason : '';
            report('warning', "x: media alt text metadata failed (HTTP {$metaStatus}) {$reason} {$metaError}");
         }
      }

      // :
      return [$mediaId, null];
   }

   /**
    * Trades the refresh token and saves the new one, posting nothing.
    */
   public function rotate (string $repository): bool
   {
      // @
      [$access, $saved] = $this->authorize($repository);

      // : A refused trade or a token not saved fails
      return $access !== null && $saved;
   }

   /**
    * Saves a secret of X_ENVIRONMENT (or of the repository) with the GitHub CLI and
    * GH_SECRETS_PAT — the value goes through stdin, never the command line. Returns
    * '' once saved, or why it was not (gh's error of the last of three tries).
    */
   private function save (string $name, #[SensitiveParameter] string $value, string $repository): string
   {
      // ?
      $token = (string) getenv('GH_SECRETS_PAT');
      if ($token === '') {
         return 'GH_SECRETS_PAT is not set';
      }
      // ! gh in a session of its own: a signal to the job's process group never
      //   stops a save (gh, a Go program, stops on SIGTERM even when it is held off)
      $command = [...(is_executable('/usr/bin/setsid') ? ['/usr/bin/setsid', '-w'] : []), 'gh', 'secret', 'set', $name, '--repo', $repository];
      $environment = (string) getenv('X_ENVIRONMENT');
      if ($environment !== '') {
         array_push($command, '--env', $environment);
      }

      // @@
      $error = '';
      for ($try = 1; $try <= 3; $try++) {
         $Process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['GH_TOKEN' => $token, 'GH_PROMPT_DISABLED' => '1', 'PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')]
         );
         if (is_resource($Process) === false) {
            return 'gh could not be started';
         }
         fwrite($pipes[0], $value);
         fclose($pipes[0]);
         // ! gh never prints the value it read from stdin; a gh that hangs is
         //   stopped after 60 seconds
         stream_set_blocking($pipes[1], false);
         stream_set_blocking($pipes[2], false);
         $error = '';
         $deadline = time() + 60;
         $open = [$pipes[1], $pipes[2]];
         // @@
         while ($open !== [] && time() < $deadline) {
            $read = $open;
            $write = null;
            $except = null;
            if (stream_select($read, $write, $except, 1) === false) {
               break;
            }
            foreach ($read as $pipe) {
               $chunk = fread($pipe, 8192);
               if ($pipe === $pipes[2] && is_string($chunk)) {
                  $error .= $chunk;
               }
               if (feof($pipe)) {
                  $open = array_filter($open, static fn ($stream): bool => $stream !== $pipe);
               }
            }
         }
         if ($open !== []) {
            proc_terminate($Process, 9);
            $error = "gh did not answer in 60 seconds. {$error}";
         }
         $error = trim($error);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $code = proc_close($Process);
         $code = $open !== [] && $code === 0 ? 1 : $code;
         if ($code === 0) {
            return '';
         }
         $error = mb_substr(preg_replace('/\s+/', ' ', $error) ?? '', 0, 300);
         $error = $error !== '' ? $error : "gh exited with {$code}";
         if ($try < 3) {
            sleep(5 * $try);
         }
      }

      // :
      return $error;
   }

   /**
    * Trades X's refresh token for an access token (null when X refuses the trade)
    * and saves the refresh token X sends back in its place (false when it cannot);
    * each failure is reported.
    *
    * X accepts a refresh token once: when the new one cannot be saved, or X sends
    * none, the error says so — the app must then be authorized again and the
    * secret set by hand. The access token is still returned: this run can post.
    *
    * @return array{null|string,bool}
    */
   private function authorize (string $repository): array
   {
      // !
      $client = (string) getenv('X_CLIENT_ID');
      $secret = (string) getenv('X_CLIENT_SECRET');
      $refresh = (string) getenv('X_REFRESH_TOKEN');
      if ($client === '' || $secret === '' || $refresh === '' || (string) getenv('GH_SECRETS_PAT') === '') {
         report('error', 'x: X_CLIENT_ID, X_CLIENT_SECRET, X_REFRESH_TOKEN or GH_SECRETS_PAT is not set — the token was not traded.');
         return [null, false];
      }
      // ? The secret must be writable before X spends the token: the current one is saved back
      $failure = $this->save('X_REFRESH_TOKEN', $refresh, $repository);
      if ($failure !== '') {
         report('error', "x: X_REFRESH_TOKEN cannot be written with GH_SECRETS_PAT ({$failure}) — the token was not traded; fix the token's access and re-run.");
         return [null, false];
      }
      // ! The token is spent with the trade: a cancel or a timeout (SIGINT, then
      //   SIGTERM) waits until the new one is saved
      $hold = function_exists('pcntl_signal');
      if ($hold) {
         pcntl_signal(SIGINT, SIG_IGN);
         pcntl_signal(SIGTERM, SIG_IGN);
      }
      try {
         $credentials = base64_encode("{$client}:{$secret}");
         $form = http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $client]);

         // @
         [$status, $response, $error] = request('POST', 'https://api.x.com/2/oauth2/token', [
            "Authorization: Basic {$credentials}",
            'Content-Type: application/x-www-form-urlencoded',
         ], $form);
         $answer = json_decode($response, true);
         $answer = is_array($answer) ? $answer : [];
         $access = $answer['access_token'] ?? null;
         $rotated = $answer['refresh_token'] ?? null;
         // ? No answer, or X failing or limiting: the trade may not have happened
         if ($status === 0 || $status === 429 || $status >= 500) {
            $detail = $status === 0 ? $error : "HTTP {$status}";
            report('error', "x: the token trade did not complete ({$detail}) — re-run this job; if X then refuses the refresh token, authorize the app again (see announce.yml).");
            return [null, false];
         }
         // ? Refused: nothing was rotated
         if ($status !== 200 || is_string($access) === false || $access === '') {
            $reason = $answer['error_description'] ?? $answer['error'] ?? '';
            $reason = is_string($reason) ? $reason : '';
            report('error', "x: the refresh token was refused (HTTP {$status}) {$reason} — authorize the app again and set X_REFRESH_TOKEN (see announce.yml).");
            return [null, false];
         }
         echo "::add-mask::{$access}\n";

         // ? The old refresh token is spent: save the new one, or say it is lost
         $saved = false;
         if (is_string($rotated) === false || $rotated === '') {
            report('error', 'x: X sent no new refresh token (is offline.access among the app\'s scopes?) — authorize the app again and set X_REFRESH_TOKEN before the next run (see announce.yml).');
         }
         else {
            echo "::add-mask::{$rotated}\n";
            $failure = $this->save('X_REFRESH_TOKEN', $rotated, $repository);
            $saved = $failure === '';
            if ($saved === false) {
               report('error', "x: X rotated the refresh token, but saving it into X_REFRESH_TOKEN failed ({$failure}) — authorize the app again and set X_REFRESH_TOKEN before the next run (see announce.yml).");
            }
            else {
               echo "x: refresh token rotated and saved.\n";
            }
         }

         // :
         return [$access, $saved];
      }
      finally {
         if ($hold) {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
         }
      }
   }

   /**
    * Weighs a text the way X counts it, never lighter: a link 23 — one with a
    * scheme whose host ends in a common TLD (com, org, net, io, dev…), trailing
    * punctuation left out of it; X links only the TLDs it knows, and one it does
    * not link counts its characters, so a URL to another host, and a bare domain
    * (its TLD in any script), count at least their characters here, and a bare
    * domain glued to non-ASCII letters 23 plus their weight —, a character of the
    * Latin and common punctuation ranges 1, any other (emoji, CJK…) 2 — an emoji
    * sequence weighs more here than on X.
    */
   private function weigh (string $text): int
   {
      // ! X counts the text normalized (NFC)
      if (class_exists('Normalizer')) {
         $text = Normalizer::normalize($text) ?: $text;
      }
      $count = static function (string $text): int {
         $weight = 0;
         // @@
         foreach (mb_str_split($text) as $character) {
            $code = mb_ord($character);
            $light = $code <= 0x10FF
               || ($code >= 0x2000 && $code <= 0x200D)
               || ($code >= 0x2010 && $code <= 0x201F)
               || ($code >= 0x2032 && $code <= 0x2037);
            $weight += $light ? 1 : 2;
         }
         return $weight;
      };
      $links = 0;

      // @ Links out of the text, their weight apart
      $text = preg_replace_callback(
         // (a link ends at the first character a URL cannot hold unescaped: `…`, `—`, an emoji)
         '#https?://[a-z0-9\-._~:/?\#\[\]@!$&\'()*+,;=%]+|(?<![\w@.-])(?:[\w-]+\.)+\p{L}{2,}(?:/[a-z0-9\-._~:/?\#\[\]@!$&\'()*+,;=%]*)?#iu',
         static function (array $match) use (&$links, $count): string {
            $link = rtrim($match[0], '.,;:!?)]}\'"');
            // ! X links a URL whose host ends in a TLD it knows (a common one here);
            //   another one counts its characters, and a bare domain glued to
            //   non-ASCII letters may be linked without them
            $linked = preg_match('#^https?://([^/:?\#]*)#i', $link, $host) === 1
               && preg_match('#\.(?:com|org|net|io|dev|app|co|me|br|info|edu|gov)$#i', $host[1]) === 1;
            $glued = $count((string) preg_replace('/[\x00-\x7F]+/', '', $link));
            $links += $linked ? 23 : max($count($link), 23 + $glued);
            return substr($match[0], strlen($link));
         },
         $text
      ) ?? $text;

      // :
      return $links + $count($text);
   }

   /**
    * Flattens Markdown-flavored text to plain text for X: `code` and **bold** lose
    * their marks.
    */
   private function flatten (string $text): string
   {
      // :
      return preg_replace(['/`([^`]+)`/', '/\*\*([^*]+)\*\*/'], '$1', $text) ?? $text;
   }
};

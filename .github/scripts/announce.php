<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

// Bootgly CI — announcement of a stable release on Bootgly's social channels.
//
// Builds one short English message and posts it on every network named in
// `NETWORKS`:
//   PATCH        from the release notes: the `> Focus:` line and the bold
//                leads of `## Changes`, listed as Fixes, with the release link.
//   MINOR/MAJOR  from the release post on the blog (`POST`, its slug), once the
//                website serves it: its summary and, like the post, Features,
//                Improvements and Fixes, with the post and release links.
// A MINOR/MAJOR release event posts nothing: the publication of its blog post
// dispatches its announcement, the only one. A network that fails, whose
// secret is not set, or whose message is longer than it accepts (Telegram
// 4096, Discord 2000, X 280 weighted characters: refused, never cut) does not
// stop the next one; the run fails at the end when any did. `DRY_RUN` (any
// non-empty value) prints each payload instead of posting it, and needs no
// secret.
//
// X posts with an OAuth 2.0 access token traded for its refresh token, which X
// replaces on every trade: the new one is saved into the X_REFRESH_TOKEN secret
// (of environment X_ENVIRONMENT, or of the repository) at once with
// `gh secret set` and GH_SECRETS_PAT. The current token is saved back first: a
// token that cannot write the secret fails the run before X spends anything.
// `ROTATE` (any non-empty value) only makes that trade — a monthly run keeps the
// token from expiring between releases — and needs no TAG. From the trade until
// the new token is saved, SIGINT and SIGTERM (a cancelled or timed-out job) are
// held off, and gh runs in a session of its own, out of the job's signals; a
// kill still loses the token.
//
// Environment:
//   TAG                  release tag, `vX.Y.Z` (a pre-release is refused)
//   POST                 slug of the release post on bootgly.com/blog (MINOR/MAJOR)
//   WAIT                 seconds to wait for the website to serve POST (default: 900)
//   NETWORKS             comma-separated: telegram, discord, x
//   ROTATE               non-empty: only rotate X's refresh token
//   DRY_RUN              non-empty: print, never post
//   GITHUB_REPOSITORY    owner/name (default: bootgly/bootgly)
//   GITHUB_EVENT_NAME    set by GitHub Actions (`release` on a published release)
//   GH_TOKEN             optional GitHub token (raises the API rate limit)
//   TELEGRAM_BOT_TOKEN   token of a bot allowed to post in TELEGRAM_CHAT
//   TELEGRAM_CHAT        channel or group username, or id (default: @bootgly)
//   DISCORD_WEBHOOK_URL  webhook of the Discord announcements channel
//   X_CLIENT_ID          OAuth 2.0 client of the X app (scopes: tweet.read,
//   X_CLIENT_SECRET      tweet.write, users.read, offline.access)
//   X_REFRESH_TOKEN      its current refresh token (rotated by every run)
//   X_ENVIRONMENT        environment holding the X secrets (default: none,
//                        repository secrets)
//   GH_SECRETS_PAT       token allowed to write that secret


/**
 * Prints a GitHub Actions annotation (`error`, `warning` or `notice`).
 */
function report (string $level, string $message): void
{
   $message = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $message);

   fwrite(STDERR, "::{$level}::{$message}\n");
}

/**
 * Sends one HTTPS request; returns its status (0: no response), body and transport error.
 *
 * @param non-empty-string $method
 * @param array<int,string> $headers
 *
 * @return array{int,string,string}
 */
function request (
   string $method,
   #[SensitiveParameter] string $URL,
   #[SensitiveParameter] array $headers = [],
   #[SensitiveParameter] null|string $body = null
): array
{
   // !
   $Handle = curl_init($URL);
   if ($Handle === false) {
      return [0, '', 'curl_init() failed'];
   }
   curl_setopt_array($Handle, [
      CURLOPT_CUSTOMREQUEST => $method,
      CURLOPT_HTTPHEADER => $headers,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
      CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_TIMEOUT => 30,
   ]);
   if ($body !== null) {
      curl_setopt($Handle, CURLOPT_POSTFIELDS, $body);
   }

   // @
   $response = curl_exec($Handle);
   $status = curl_getinfo($Handle, CURLINFO_RESPONSE_CODE);

   // :
   return [
      $status,
      is_string($response) ? $response : '',
      curl_error($Handle),
   ];
}

/**
 * Cleans Markdown for line-based reading: LF line breaks, no fenced code block
 * (a `## ` inside one is not a heading), links reduced to their text outside
 * code spans.
 *
 * A fence follows CommonMark, as the website renders the post: up to 3 spaces
 * of indent, a backtick fence's info string has no backtick (` ```x``` ` is a
 * code span), and it closes on a line of the same character at least as long.
 * A fence that never closes is kept rather than swallowing the sections after
 * it. A code span is kept as is; a link, whose text may hold code spans or a
 * lone backtick but no bracket, becomes its text (atomic groups: linear on any
 * input).
 */
function clean (string $markdown): string
{
   $markdown = str_replace("\r\n", "\n", $markdown);
   $markdown = preg_replace(
      '/^ {0,3}(?:(`{3,})[^`\n]*|(~{3,})[^\n]*)\n.*?^ {0,3}(?:\1`*|\2~*)[ \t]*$/ms',
      '',
      $markdown
   ) ?? $markdown;

   // :
   return preg_replace_callback(
      '/(`[^`\n]+`)|!?\[((?>`[^`\n]+`|[^\[\]`\n]+|`)*+)\]\((?>[^()\s]+|\([^()\s]*\))*+(?:\s+"[^"\n]*")?\)/',
      static fn (array $match): string => $match[1] !== '' ? $match[1] : $match[2],
      $markdown
   ) ?? $markdown;
}

/**
 * Collects the bold leads of the top-level bullets of a Markdown section.
 *
 * A bold label (`**Removed:**`) or an upgrade note (`**Upgrading from …**`) is
 * not a change; a `**` inside a code span never ends a lead.
 *
 * @return list<string>
 */
function collect (string $section): array
{
   $leads = [];

   preg_match_all('/^- \*\*((?:`[^`]*`|[^`*]|\*(?!\*))+)\*\*/m', $section, $matches);
   // @@
   foreach ($matches[1] as $lead) {
      $lead = rtrim($lead, ' .');
      if (str_ends_with($lead, ':') || str_starts_with($lead, 'Upgrading')) {
         continue;
      }
      $leads[] = $lead;
   }

   // :
   return $leads;
}

/**
 * Splits Markdown into its `## ` sections, keyed by heading.
 *
 * @return array<string,string>
 */
function divide (string $markdown): array
{
   $sections = [];

   preg_match_all('/^## (.+?)[ \t]*\n(.*?)(?=^## |\z)/ms', $markdown, $matches, PREG_SET_ORDER);
   // @@
   foreach ($matches as $match) {
      $sections[$match[1]] ??= $match[2];
   }

   // :
   return $sections;
}

/**
 * Extracts the summary and the fixes from the notes of a PATCH release.
 *
 * @return array{string, list<array{string, list<string>}>}
 */
function parse (string $notes): array
{
   // ! GitHub stores release bodies with CRLF line breaks
   $notes = clean($notes);
   $focus = '';

   // @
   if (preg_match('/^> Focus: \*\*(.+?)\*\*[ \t]*$/m', $notes, $matches) === 1) {
      $focus = trim($matches[1]);
   }
   $fixes = collect(divide($notes)['Changes'] ?? '');

   // :
   return [$focus, $fixes !== [] ? [['🐛 Fixes', cap($fixes, 8)]] : []];
}

/**
 * Outlines a release post as the website serves it in Markdown: its summary,
 * the titles of its Features (up to 8 lines), each Improvements subsection
 * with its leads (up to 4 a subsection) and the leads of its Fixes (up to 3)
 * — past a cap, a pointer to the rest (cap()).
 *
 * @return array{string, list<array{string, list<string>}>}
 */
function outline (string $post): array
{
   // ! The served Markdown opens with the title, then the description quoted
   $post = clean($post);
   $summary = '';
   if (preg_match('/^> (.+?)[ \t]*$/m', $post, $matches) === 1) {
      $summary = $matches[1];
   }
   $parts = divide($post);
   $sections = [];

   // @ Features: one line per feature
   preg_match_all('/^### (.+?)[ \t]*$/m', $parts['Features'] ?? '', $matches);
   if ($matches[1] !== []) {
      $sections[] = ['✨ Features', cap($matches[1], 8)];
   }

   // @ Improvements: one line per area (`Performance: …`), its first leads
   $improvements = [];
   preg_match_all('/^### (.+?)[ \t]*\n(.*?)(?=^### |\z)/ms', $parts['Improvements'] ?? '', $matches, PREG_SET_ORDER);
   // @@
   foreach ($matches as $match) {
      $leads = implode(', ', cap(collect($match[2]), 4));
      $improvements[] = $leads !== '' ? "{$match[1]}: {$leads}" : $match[1];
   }
   if ($improvements !== []) {
      $sections[] = ['⚡ Improvements', $improvements];
   }

   // @ Fixes: the first ones, then a pointer to the rest
   $fixes = collect($parts['Fixes'] ?? '');
   if ($fixes !== []) {
      $sections[] = ['🐛 Fixes', cap($fixes, 3)];
   }

   // :
   return [$summary, $sections];
}

/**
 * Caps a list at `$limit` lines: past it, `$limit - 1` items and a pointer to the rest (never "1 more").
 *
 * @param list<string> $items
 *
 * @return list<string>
 */
function cap (array $items, int $limit): array
{
   // ?:
   if (count($items) <= $limit) {
      return $items;
   }

   $hidden = count($items) - ($limit - 1);
   $items = array_slice($items, 0, $limit - 1);
   $items[] = "…and {$hidden} more";

   // :
   return $items;
}

/**
 * Escapes Markdown-flavored text for Telegram's HTML parse mode (`code` and **bold** kept).
 *
 * Code spans are split out first: Telegram allows no entity inside `code`, so
 * a `**` in a span (a glob such as `configs/**`) is never read as bold.
 */
function escape (string $text): string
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


/**
 * Saves a secret of X_ENVIRONMENT (or of the repository) with the GitHub CLI and
 * GH_SECRETS_PAT — the value goes through stdin, never the command line. Returns
 * '' once saved, or why it was not (gh's error of the last of three tries).
 */
function save (string $name, #[SensitiveParameter] string $value, string $repository): string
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
function authorize (string $repository): array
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
   $failure = save('X_REFRESH_TOKEN', $refresh, $repository);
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
         $failure = save('X_REFRESH_TOKEN', $rotated, $repository);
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
function weigh (string $text): int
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
function flatten (string $text): string
{
   // :
   return preg_replace(['/`([^`]+)`/', '/\*\*([^*]+)\*\*/'], '$1', $text) ?? $text;
}

// ! Environment
$tag = (string) getenv('TAG');
$post = (string) getenv('POST');
$wait = (int) (getenv('WAIT') ?: 900);
$repository = (string) getenv('GITHUB_REPOSITORY');
$repository = $repository !== '' ? $repository : 'bootgly/bootgly';
$event = (string) getenv('GITHUB_EVENT_NAME');
$networks = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) getenv('NETWORKS'))))));
$dry = (string) getenv('DRY_RUN') !== '';
$supported = ['telegram', 'discord', 'x'];

// ? Only rotate X's refresh token
if ((string) getenv('ROTATE') !== '') {
   if (preg_match('#^[\w.-]+/[\w.-]+$#D', $repository) !== 1) {
      report('error', "GITHUB_REPOSITORY is not owner/name: '{$repository}'.");
      exit(1);
   }
   [$access, $saved] = authorize($repository);
   // ?: A refused trade or a token not saved fails the run
   exit($access !== null && $saved ? 0 : 1);
}

// ? Only a stable release is announced
if (preg_match('/^v(\d+)\.(\d+)\.(\d+)$/D', $tag, $version) !== 1) {
   report('error', "TAG must name a stable release (vX.Y.Z), got '{$tag}'.");
   exit(1);
}
if (preg_match('#^[\w.-]+/[\w.-]+$#D', $repository) !== 1) {
   report('error', "GITHUB_REPOSITORY is not owner/name: '{$repository}'.");
   exit(1);
}
$unknown = array_diff($networks, $supported);
if ($networks === [] || $unknown !== []) {
   $listed = implode(', ', $supported);
   report('error', "NETWORKS must list some of: {$listed}.");
   exit(1);
}
if ($post !== '' && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $post) !== 1) {
   report('error', "POST must be a blog post slug, got '{$post}'.");
   exit(1);
}

$kind = match (true) {
   (int) $version[3] > 0 => 'patch',
   (int) $version[2] > 0 => 'minor',
   default => 'major',
};
// ? A PATCH release has no blog post; a MINOR/MAJOR one is announced from it
if ($kind === 'patch' && $post !== '') {
   report('error', "{$tag} is a patch release: it is announced from its notes, without POST.");
   exit(1);
}
if ($kind !== 'patch' && $post === '') {
   // ?: Its post's publication announces it
   if ($event === 'release') {
      report('notice', "{$tag} is a {$kind} release: its blog post announces it. If the post was published before this release, its Announce run failed: re-run its failed jobs (past 30 days, dispatch this workflow with the tag and the post).");
      exit(0);
   }

   report('error', "{$tag} is a {$kind} release: name its blog post in POST.");
   exit(1);
}

// ---

// @ Release
$headers = [
   'Accept: application/vnd.github+json',
   'X-GitHub-Api-Version: 2022-11-28',
   'User-Agent: bootgly-announce',
];
$token = (string) getenv('GH_TOKEN');
if ($token !== '') {
   $headers[] = "Authorization: Bearer {$token}";
}
[$status, $response, $error] = request('GET', "https://api.github.com/repos/{$repository}/releases/tags/{$tag}", $headers);
$release = json_decode($response, true);
// ! A post published before its release: this run announces it once re-run
$later = $post !== '' ? ' Publish it as a stable release, then re-run the failed jobs of this run.' : '';
if ($status !== 200 || is_array($release) === false) {
   $cause = trim("HTTP {$status} {$error}");
   report('error', "Release {$tag} of {$repository} not found ({$cause}).{$later}");
   exit(1);
}
// ? The tag says stable; the release must say it too
if (($release['draft'] ?? true) !== false || ($release['prerelease'] ?? true) !== false) {
   report('error', "Release {$tag} is a draft or a pre-release: only stable releases are announced.{$later}");
   exit(1);
}
$URL = $release['html_url'] ?? null;
$URL = is_string($URL) ? $URL : "https://github.com/{$repository}/releases/tag/{$tag}";

// @ Content
if ($post === '') {
   $notes = $release['body'] ?? null;
   [$summary, $sections] = parse(is_string($notes) ? $notes : '');
   $link = $URL;
}
else {
   // ! A push to the website deploys in minutes: wait until it serves the post
   $link = "https://bootgly.com/blog/{$post}/";
   $deadline = time() + $wait;
   // @@
   while (true) {
      [$status, $markdown, $error] = request('GET', "{$link}index.md", ['User-Agent: bootgly-announce']);
      if ($status === 200 && str_starts_with($markdown, '# ')) {
         break;
      }
      if (time() >= $deadline) {
         $cause = trim("HTTP {$status} {$error}");
         report('error', "The website did not serve {$link} within {$wait} s ({$cause}). Once it serves the post (a failed deploy fixed by a later push is not dispatched again), re-run this failed job.");
         exit(1);
      }
      sleep(30);
   }
   [$summary, $sections] = outline($markdown);
   if ($sections === []) {
      report('error', "{$link} has no Features, Improvements or Fixes to announce.");
      exit(1);
   }
}
$upgrade = "bootgly kit upgrade {$tag}";

// ---

// @ Messages
// # Telegram (HTML parse mode, 4096 characters): the preview shows the post,
//   or the release when there is no post
$lines = ["🚀 <b>Bootgly {$tag} is out</b> — a {$kind} release"];
if ($summary !== '') {
   $lines[] = '';
   $lines[] = escape($summary);
}
// @@
foreach ($sections as [$title, $items]) {
   $lines[] = '';
   $lines[] = "<b>{$title}</b>";
   foreach ($items as $item) {
      $escaped = escape($item);
      $lines[] = "• {$escaped}";
   }
}
$lines[] = '';
$lines[] = "Upgrade: <code>{$upgrade}</code>";
if ($post !== '') {
   $lines[] = "📝 Blog: {$link}";
}
$lines[] = "📦 Release notes: {$URL}";
$telegram = implode("\n", $lines);

// # Discord (message content, 2000 characters): the first link unfurls into
//   its card, like a link posted by hand; `<…>` keeps the release link a link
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
$discord = implode("\n", $lines);

// # X (plain text, 280 weighted characters): one link — its card — and the
//   summary only when it fits whole
$head = "🚀 Bootgly {$tag} is out — a {$kind} release";
$target = $post !== '' ? $link : $URL;
$tail = "Upgrade: {$upgrade}\n{$target}\n\n#PHP #Bootgly";
$x = "{$head}\n\n{$tail}";
if ($summary !== '') {
   $flat = flatten($summary);
   $long = "{$head}\n\n{$flat}\n\n{$tail}";
   $x = weigh($long) <= 280 ? $long : $x;
}

// ---

// @@ Networks
$results = [];
$failed = false;
foreach ($networks as $network) {
   // ! Message and its limit, payload and endpoint
   switch ($network) {
      case 'telegram':
         $message = $telegram;
         $limit = 4096;
         $secret = (string) getenv('TELEGRAM_BOT_TOKEN');
         $chat = (string) getenv('TELEGRAM_CHAT');
         $chat = $chat !== '' ? $chat : '@bootgly';
         $payload = [
            'chat_id' => $chat,
            'text' => $message,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['url' => $link],
         ];
         $valid = preg_match('/^\d+:[\w-]+$/D', $secret) === 1
            && preg_match('/^(@\w{5,32}|-?\d+)$/D', $chat) === 1;
         $endpoint = "https://api.telegram.org/bot{$secret}/sendMessage";
         break;
      case 'x':
         $message = $x;
         $limit = 280;
         $secret = '';
         $payload = ['text' => $message];
         $valid = (string) getenv('X_CLIENT_ID') !== ''
            && (string) getenv('X_CLIENT_SECRET') !== ''
            && (string) getenv('X_REFRESH_TOKEN') !== ''
            && (string) getenv('GH_SECRETS_PAT') !== '';
         $endpoint = 'https://api.x.com/2/tweets';
         break;
      default: // discord
         $message = $discord;
         $limit = 2000;
         $secret = (string) getenv('DISCORD_WEBHOOK_URL');
         $payload = [
            'content' => $message,
            'allowed_mentions' => ['parse' => []],
         ];
         $valid = preg_match('#^https://(?:discord|discordapp)\.com/api/(?:v\d+/)?webhooks/\d+/[\w-]+$#D', $secret) === 1;
         $endpoint = "{$secret}?wait=true";
   }

   // ? Longer than this network accepts: refused rather than cut — in a dry run too
   $length = $network === 'x' ? weigh($message) : mb_strlen($message);
   if ($length > $limit) {
      report('error', "{$network}: the announcement of {$tag} has {$length} characters, more than the {$limit} it accepts — not posted.");
      $results[$network] = 'too long';
      $failed = true;
      continue;
   }
   $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

   // ? Dry run: print, never post
   if ($dry) {
      echo "::group::{$network} (dry run)\n";
      echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
      echo "::endgroup::\n";
      $results[$network] = 'dry run';
      continue;
   }
   // ? Secret missing or malformed (never printed)
   if ($valid === false) {
      report('error', "{$network}: its secret is missing or malformed — not posted.");
      $results[$network] = 'not configured';
      $failed = true;
      continue;
   }

   // ! X: a bearer token traded for the refresh token, rotated on the way
   $headers = ['Content-Type: application/json'];
   $saved = true;
   if ($network === 'x') {
      [$access, $saved] = authorize($repository);
      if ($access === null) {
         $results[$network] = 'not authorized';
         $failed = true;
         continue;
      }
      $headers[] = "Authorization: Bearer {$access}";
   }

   // @ Post
   [$status, $response, $error] = request('POST', $endpoint, $headers, $body);
   $answer = json_decode($response, true);
   $data = is_array($answer) ? ($answer['data'] ?? null) : null;
   $posted = is_array($answer) && match ($network) {
      'telegram' => $status === 200 && ($answer['ok'] ?? false) === true,
      'x' => $status >= 200 && $status < 300 && is_array($data) && is_string($data['id'] ?? null),
      default => $status === 200 && isset($answer['id']),
   };
   // ? Posted, but X's next refresh token is lost: re-running this job would only fail
   if ($posted && $saved === false) {
      report('error', "{$network}: posted, but its refresh token was not saved — do not re-run this job; authorize the app again and set X_REFRESH_TOKEN.");
      $results[$network] = 'posted, token not saved';
      $failed = true;
      continue;
   }
   if ($posted) {
      echo "{$network}: posted.\n";
      $results[$network] = 'posted';
      continue;
   }

   $reason = is_array($answer) ? ($answer['description'] ?? $answer['message'] ?? $answer['detail'] ?? $answer['title'] ?? '') : '';
   $reason = is_string($reason) ? $reason : '';
   report('error', "{$network}: not posted (HTTP {$status}) {$reason} {$error}");
   $results[$network] = "failed (HTTP {$status})";
   $failed = true;
}

// ---

// @ Summary
$file = (string) getenv('GITHUB_STEP_SUMMARY');
if ($file !== '') {
   $rows = "### Announcement of {$tag}\n\n| Network | Result |\n|---|---|\n";
   // @@
   foreach ($results as $network => $result) {
      $rows .= "| {$network} | {$result} |\n";
   }
   file_put_contents($file, $rows, FILE_APPEND);
}

// :
exit($failed ? 1 : 0);

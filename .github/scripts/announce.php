<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

// Bootgly CI — announcement of a stable release or social highlight on Bootgly's
// social channels.
//
// Builds the content of one short English message and posts it on every
// network named in `NETWORKS`:
//   PATCH        from the release notes: the `> Focus:` line and the bold
//                leads of `## Changes`, listed as Fixes, with the release link.
//   MINOR/MAJOR  from the release post on the blog (`POST`, its slug), once the
//                website serves it: its summary and, like the post, Features,
//                Improvements and Fixes, with the post and release links.
//   HIGHLIGHT    from a queued social highlight on bootgly.com/social (`HIGHLIGHT`,
//                its slug), once the website serves its verified manifest and PNG
//                card (supports both stable releases and pre-releases).
// A MINOR/MAJOR release event posts nothing: the publication of its blog post
// dispatches its announcement, the only one.
//
// Each network is a file of `announce/`, `<name>.Network.php`, that returns a
// Network: it composes its message from that content, measures it against its
// limit, checks its secrets and posts it — its file names its own environment.
// A network that fails, whose secrets are not set, or whose message is longer
// than it accepts (refused, never cut) does not stop the next one; the run
// fails at the end when any did. `DRY_RUN` (any non-empty value) prints each
// payload instead of posting it, and needs no secret. `ROTATE` (any non-empty
// value) only rotates the credentials of `x`, and needs no TAG.
//
// Environment:
//   TAG                  release tag, `vX.Y.Z` (a pre-release is refused)
//   POST                 slug of the release post on bootgly.com/blog (MINOR/MAJOR)
//   HIGHLIGHT            slug of a social highlight on bootgly.com/social (with PNG)
//   WAIT                 seconds to wait for the website to serve POST/HIGHLIGHT (default: 900)
//   NETWORKS             comma-separated names of announce/*.Network.php
//   ROTATE               non-empty: only rotate X's refresh token
//   DRY_RUN              non-empty: print, never post
//   GITHUB_REPOSITORY    owner/name (default: bootgly/bootgly)
//   GITHUB_EVENT_NAME    set by GitHub Actions (`release` on a published release)
//   GH_TOKEN             optional GitHub token (raises the API rate limit)


/**
 * A network an announcement is posted on: the file `announce/<name>.Network.php`
 * returns it.
 */
interface Network
{
   /**
    * The most a message may measure (measure()): longer, it is refused, never cut.
    */
   public int $limit { get; }

   /**
    * Composes the payload of the announcement from its content.
    *
    * @param array<string,mixed> $content
    *
    * @return array<string,mixed>
    */
   public function compose (array $content): array;

   /**
    * Measures the message of a payload the way the network counts it.
    *
    * @param array<string,mixed> $payload
    */
   public function measure (array $payload): int;

   /**
    * Checks that the network's secrets are set and well formed (never printing them).
    */
   public function check (): bool;

   /**
    * Posts a payload (its JSON body) with optional verified image media; returns
    * its result and whether it failed, every failure reported.
    *
    * @param null|array{path: string, filename: string, mime: string, bytes: int, sha256: string, alt: string} $media
    *
    * @return array{string,bool}
    */
   public function post (string $body, string $repository, null|array $media = null): array;

   /**
    * Rotates the network's credentials, every failure reported; true once done,
    * or when it has none to rotate.
    */
   public function rotate (string $repository): bool;
}

if (function_exists('report') === false) {
   /**
    * Prints a GitHub Actions annotation (`error`, `warning` or `notice`).
    */
   function report (string $level, string $message): void
   {
      $message = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $message);

      fwrite(STDERR, "::{$level}::{$message}\n");
   }
}

if (function_exists('request') === false) {
   /**
    * Sends one HTTPS request; returns its status (0: no response), body and transport error.
    *
    * @param non-empty-string $method
    * @param array<int,string> $headers
    * @param null|string|array<string,mixed> $body
    *
    * @return array{int,string,string}
    */
   function request (
      string $method,
      #[SensitiveParameter] string $URL,
      #[SensitiveParameter] array $headers = [],
      #[SensitiveParameter] null|string|array $body = null,
      int $maxBytes = 0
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
         CURLOPT_RETURNTRANSFER => $maxBytes <= 0,
         CURLOPT_FOLLOWLOCATION => false,
         CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
         CURLOPT_CONNECTTIMEOUT => 10,
         CURLOPT_TIMEOUT => 30,
      ]);
      if ($body !== null) {
         curl_setopt($Handle, CURLOPT_POSTFIELDS, $body);
      }

      // @ Stream into a bounded buffer when $maxBytes > 0 so oversized responses abort before OOM
      $buffer = '';
      $overflow = false;
      if ($maxBytes > 0) {
         curl_setopt($Handle, CURLOPT_WRITEFUNCTION, static function (CurlHandle $ch, string $chunk) use (&$buffer, &$overflow, $maxBytes): int {
            $length = strlen($chunk);
            if (strlen($buffer) + $length > $maxBytes) {
               $overflow = true;
               return 0;
            }
            $buffer .= $chunk;

            return $length;
         });
      }

      // @
      $response = curl_exec($Handle);
      if ($overflow) {
         return [0, '', "response exceeded {$maxBytes} byte limit"];
      }
      if ($response === false) {
         return [0, '', curl_error($Handle)];
      }
      $status = curl_getinfo($Handle, CURLINFO_RESPONSE_CODE);
      $content = $maxBytes > 0 ? $buffer : (is_string($response) ? $response : '');

      // :
      return [
         $status,
         $content,
         curl_error($Handle),
      ];
   }
}

/**
 * Checks public highlight text for internal tracking IDs, backlog filenames,
 * ROADMAP source markers, internal workspace paths, or credential tokens.
 */
function leak (string $text): null|string
{
   if (preg_match('/\b(?:ROADMAP|HARDENIZE|(?:BUGS|COMPLIANCE|HARDENIZE|IMPROVEMENTS|OPTIMIZATION|FEATURES|PROPOSALS|ISSUES|CONTRACTS|AGENTS|CLAUDE)(?:\.(?:fixed|applied))?\.md)\b|\bSources:(?!\w)|\.docs\/|tmp\/pocs\//i', $text, $match) === 1) {
      return "internal reference '{$match[0]}'";
   }
   if (preg_match('/\b(?:(?:H|C|OL)-[A-Z][A-Z0-9]*|TASK|BKL|FILES|TEST|STORE|QUEUE|EVENTS|CMD|WEB|RELEASE|MW|DEC|SCH|HCLI|CACHE|TCP|SRV|BEN|WS|LOG|TUI)-\d+[a-z]?\b/i', $text, $match) === 1) {
      return "internal ID '{$match[0]}'";
   }
   if (preg_match('/\b(?:ghp_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,}|gho_[A-Za-z0-9]{30,}|ghs_[A-Za-z0-9]{30,}|xox[baprs]-[A-Za-z0-9-]{10,})\b|https:\/\/(?:canary\.|ptb\.)?discord(?:app)?\.com\/api\/(?:v\d+\/)?webhooks\/\d+\/[A-Za-z0-9_-]+|-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----|\b\d{8,12}:[A-Za-z0-9_-]{30,}\b/', $text) === 1) {
      return 'secret or credential token';
   }

   // :
   return null;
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

if (function_exists('send') === false) {
   /**
    * Posts a JSON or multipart body to a network; returns null when it accepted
    * the post (`$accept`, from its status and answer), or the result of a post it
    * did not accept and its failure, reported.
    *
    * @param array<int,string> $headers
    * @param string|array<string,mixed> $body
    * @param Closure(int,array<mixed>):bool $accept
    *
    * @return null|array{string,bool}
    */
   function send (
      string $network,
      #[SensitiveParameter] string $endpoint,
      #[SensitiveParameter] array $headers,
      string|array $body,
      Closure $accept
   ): null|array
   {
      // @
      [$status, $response, $error] = request('POST', $endpoint, $headers, $body);
      $answer = json_decode($response, true);
      // ?:
      if (is_array($answer) && $accept($status, $answer)) {
         return null;
      }

      $reason = is_array($answer) ? ($answer['description'] ?? $answer['message'] ?? $answer['detail'] ?? $answer['title'] ?? '') : '';
      $reason = is_string($reason) ? $reason : '';
      report('error', "{$network}: not posted (HTTP {$status}) {$reason} {$error}");

      // :
      return ["failed (HTTP {$status})", true];
   }
}

/**
 * Loads a network from its file, `announce/<name>.Network.php`.
 */
function load (string $name): Network
{
   // @
   $Network = require __DIR__ . "/announce/{$name}.Network.php";
   // ?
   if ($Network instanceof Network === false) {
      throw new RuntimeException("announce/{$name}.Network.php does not return a Network.");
   }

   // :
   return $Network;
}

/**
 * Executes the announcement flow using the current process environment.
 */
function run (): int
{
   // ! Environment
   $tag = (string) getenv('TAG');
   $post = (string) getenv('POST');
   $highlight = (string) getenv('HIGHLIGHT');
   $waitRaw = getenv('WAIT');
   $wait = ($waitRaw === false || $waitRaw === '') ? 900 : max(0, (int) $waitRaw);
   $repository = (string) getenv('GITHUB_REPOSITORY');
   $repository = $repository !== '' ? $repository : 'bootgly/bootgly';
   $event = (string) getenv('GITHUB_EVENT_NAME');
   $networks = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) getenv('NETWORKS'))))));
   $dry = (string) getenv('DRY_RUN') !== '';
   // ! Networks: one file each in announce/, alphabetical (listed, never globbed: the path may hold `[`)
   $supported = [];
   foreach (scandir(__DIR__ . '/announce') ?: [] as $file) {
      if (str_ends_with($file, '.Network.php')) {
         $supported[] = substr($file, 0, -strlen('.Network.php'));
      }
   }

   // ? Only rotate X's refresh token
   if ((string) getenv('ROTATE') !== '') {
      if (preg_match('#^[\w.-]+/[\w.-]+$#D', $repository) !== 1) {
         report('error', "GITHUB_REPOSITORY is not owner/name: '{$repository}'.");
         return 1;
      }
      // ?: A refused trade or a token not saved fails the run
      return load('x')->rotate($repository) ? 0 : 1;
   }

   if (preg_match('#^[\w.-]+/[\w.-]+$#D', $repository) !== 1) {
      report('error', "GITHUB_REPOSITORY is not owner/name: '{$repository}'.");
      return 1;
   }
   $unknown = array_diff($networks, $supported);
   if ($networks === [] || $unknown !== []) {
      $listed = implode(', ', $supported);
      report('error', "NETWORKS must list some of: {$listed}.");
      return 1;
   }

   /** @var null|array{path: string, filename: string, mime: string, bytes: int, sha256: string, alt: string} $media */
   $media = null;
   /** @var null|list<string> $allowedNetworks */
   $allowedNetworks = null;
   $subject = $tag;
   $tempFile = null;

   try {
      if ($highlight !== '') {
         if ($tag !== '' || $post !== '') {
            report('error', 'HIGHLIGHT cannot be combined with TAG or POST.');
            return 1;
         }
         if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $highlight) !== 1) {
            report('error', "HIGHLIGHT must be a social highlight slug, got '{$highlight}'.");
            return 1;
         }
         if (($slugLeak = leak($highlight)) !== null) {
            report('error', "HIGHLIGHT slug '{$highlight}' blocked by public-text guard ({$slugLeak}).");
            return 1;
         }

         $subject = "highlight {$highlight}";
         $manifestURL = "https://bootgly.com/social/{$highlight}.json";
         $imageURL = "https://bootgly.com/social/{$highlight}.png";
         $fetchHeaders = ['User-Agent: bootgly-announce', 'Cache-Control: no-cache'];
         $deadline = microtime(true) + $wait;
         $lastCause = 'no response';

         $release = '';
         $copy = [];
         $targetNets = [];
         $alt = '';
         $png = '';
         $actualBytes = 0;
         $actualSha = '';

         // @@ Wait until bootgly.com serves BOTH the valid manifest AND exact matching PNG bytes
         while (true) {
            [$status, $rawJson, $error] = request('GET', $manifestURL, $fetchHeaders, null, 262_144);
            if ($status !== 200) {
               $lastCause = trim("manifest HTTP {$status} {$error}");
            }
            else {
               $decoded = json_decode($rawJson, true);
               $rel = is_array($decoded) ? ($decoded['release'] ?? null) : null;
               $cp = is_array($decoded) ? ($decoded['copy'] ?? null) : null;
               $imgMeta = is_array($decoded) ? ($decoded['image'] ?? null) : null;
               $nets = is_array($decoded) ? ($decoded['networks'] ?? null) : null;
               $altVal = is_array($decoded) ? ($decoded['alt'] ?? null) : null;
               $expectedSha = is_array($imgMeta) ? ($imgMeta['sha256'] ?? null) : null;
               $expectedBytes = is_array($imgMeta) ? ($imgMeta['bytes'] ?? null) : null;

               if (
                  is_array($decoded) === false
                  || ($decoded['schema'] ?? null) !== 1
                  || ($decoded['slug'] ?? null) !== $highlight
                  || is_string($rel) === false
                  || preg_match('/^v\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)\.\d+)?$/D', $rel) !== 1
                  || is_array($cp) === false
                  || is_array($imgMeta) === false
                  || is_array($nets) === false
                  || is_string($altVal) === false
                  || is_string($expectedSha) === false
                  || preg_match('/^[0-9a-f]{64}$/D', $expectedSha) !== 1
                  || is_int($expectedBytes) === false
                  || $expectedBytes < 8
                  || $expectedBytes > 5_242_880
               ) {
                  $lastCause = 'manifest failed schema or image metadata validation';
               }
               else {
                  // @ Download PNG from canonical bootgly.com origin only (never an arbitrary URL)
                  [$imgStatus, $imgBytes, $imgError] = request('GET', $imageURL, $fetchHeaders, null, 5_242_880);
                  if ($imgStatus !== 200) {
                     $lastCause = trim("PNG HTTP {$imgStatus} {$imgError}");
                  }
                  else {
                     $len = strlen($imgBytes);
                     if ($len < 8 || $len > 5_242_880 || substr($imgBytes, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                        $lastCause = 'downloaded image is not a valid PNG <= 5 MiB';
                     }
                     elseif ($len !== $expectedBytes) {
                        $lastCause = "PNG byte size mismatch (expected {$expectedBytes}, got {$len})";
                     }
                     else {
                        $sha = hash('sha256', $imgBytes);
                        if (hash_equals($expectedSha, $sha) === false) {
                           $lastCause = "PNG SHA-256 mismatch (expected {$expectedSha}, got {$sha})";
                        }
                        else {
                           $release = $rel;
                           $copy = $cp;
                           $targetNets = $nets;
                           $alt = $altVal;
                           $png = $imgBytes;
                           $actualBytes = $len;
                           $actualSha = $sha;
                           break;
                        }
                     }
                  }
               }
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
               report('error', "The website did not serve synced {$manifestURL} and {$imageURL} within {$wait} s ({$lastCause}).");
               return 1;
            }
            sleep(min(15, max(1, (int) ceil($remaining))));
         }

         /** @var list<string> $allowedNetworks */
         $allowedNetworks = array_values(array_filter($targetNets, 'is_string'));
         if ($allowedNetworks === []) {
            report('error', "Highlight manifest {$manifestURL} lists no target networks.");
            return 1;
         }
         foreach ($allowedNetworks as $targetNet) {
            if (is_string($copy[$targetNet] ?? null) === false || trim($copy[$targetNet]) === '') {
               report('error', "Highlight manifest {$manifestURL} is missing copy for '{$targetNet}'.");
               return 1;
            }
         }

         // ? Public-text internal-leak and credential guard (defense in depth beside schema.mjs)
         if (($altLeak = leak($alt)) !== null) {
            report('error', "Highlight alt text blocked by public-text guard ({$altLeak}).");
            return 1;
         }
         foreach ($copy as $copyKey => $copyText) {
            if (is_string($copyText) && ($copyLeak = leak($copyText)) !== null) {
               report('error', "Highlight copy.{$copyKey} blocked by public-text guard ({$copyLeak}).");
               return 1;
            }
         }

         $created = tempnam(sys_get_temp_dir(), 'bootgly-social-');
         if ($created === false) {
            report('error', 'Could not create temporary file for verified highlight PNG.');
            return 1;
         }
         $tempFile = $created;
         register_shutdown_function(static function () use ($created): void {
            @unlink($created);
         });
         if (file_put_contents($tempFile, $png) !== $actualBytes) {
            report('error', 'Could not write verified highlight PNG to temporary file.');
            return 1;
         }

         $media = [
            'path' => $tempFile,
            'filename' => "{$highlight}.png",
            'mime' => 'image/png',
            'bytes' => $actualBytes,
            'sha256' => $actualSha,
            'alt' => $alt,
         ];

         $content = [
            'mode' => 'highlight',
            'slug' => $highlight,
            'release' => $release,
            'copy' => $copy,
            'image' => $media,
            'tag' => $release,
            'kind' => 'highlight',
            'summary' => '',
            'sections' => [],
            'post' => '',
            'link' => 'https://bootgly.com',
            'URL' => "https://github.com/{$repository}/releases/tag/{$release}",
            'upgrade' => "bootgly kit upgrade {$release}",
         ];
      }
      else {
         // ? Only a stable release is announced
         if (preg_match('/^v(\d+)\.(\d+)\.(\d+)$/D', $tag, $version) !== 1) {
            report('error', "TAG must name a stable release (vX.Y.Z), got '{$tag}'.");
            return 1;
         }
         if ($post !== '' && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $post) !== 1) {
            report('error', "POST must be a blog post slug, got '{$post}'.");
            return 1;
         }

         $kind = match (true) {
            (int) $version[3] > 0 => 'patch',
            (int) $version[2] > 0 => 'minor',
            default => 'major',
         };
         // ? A PATCH release has no blog post; a MINOR/MAJOR one is announced from it
         if ($kind === 'patch' && $post !== '') {
            report('error', "{$tag} is a patch release: it is announced from its notes, without POST.");
            return 1;
         }
         if ($kind !== 'patch' && $post === '') {
            // ?: Its post's publication announces it
            if ($event === 'release') {
               report('notice', "{$tag} is a {$kind} release: its blog post announces it. If the post was published before this release, its Announce run failed: re-run its failed jobs (past 30 days, dispatch this workflow with the tag and the post).");
               return 0;
            }

            report('error', "{$tag} is a {$kind} release: name its blog post in POST.");
            return 1;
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
         [$status, $response, $error] = request('GET', "https://api.github.com/repos/{$repository}/releases/tags/{$tag}", $headers, null, 262_144);
         $release = json_decode($response, true);
         // ! A post published before its release: this run announces it once re-run
         $later = $post !== '' ? ' Publish it as a stable release, then re-run the failed jobs of this run.' : '';
         if ($status !== 200 || is_array($release) === false) {
            $cause = trim("HTTP {$status} {$error}");
            report('error', "Release {$tag} of {$repository} not found ({$cause}).{$later}");
            return 1;
         }
         // ? The tag says stable; the release must say it too
         if (($release['draft'] ?? true) !== false || ($release['prerelease'] ?? true) !== false) {
            report('error', "Release {$tag} is a draft or a pre-release: only stable releases are announced.{$later}");
            return 1;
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
            $deadline = microtime(true) + $wait;
            // @@
            while (true) {
               [$status, $markdown, $error] = request('GET', "{$link}index.md", ['User-Agent: bootgly-announce', 'Cache-Control: no-cache'], null, 262_144);
               if ($status === 200 && $error === '' && str_starts_with($markdown, '# ')) {
                  break;
               }
               $remaining = $deadline - microtime(true);
               if ($remaining <= 0.0) {
                  $cause = trim("HTTP {$status} {$error}");
                  report('error', "The website did not serve {$link} within {$wait} s ({$cause}). Once it serves the post (a failed deploy fixed by a later push is not dispatched again), re-run this failed job.");
                  return 1;
               }
               sleep(min(30, max(1, (int) ceil($remaining))));
            }
            [$summary, $sections] = outline($markdown);
            if ($sections === []) {
               report('error', "{$link} has no Features, Improvements or Fixes to announce.");
               return 1;
            }
         }
         $upgrade = "bootgly kit upgrade {$tag}";
         $content = [
            'mode' => 'release',
            'tag' => $tag,
            'kind' => $kind,
            'summary' => $summary,
            'sections' => $sections,
            'post' => $post,
            'link' => $link,
            'URL' => $URL,
            'upgrade' => $upgrade,
         ];
      }

      // ---

      // @@ Networks
      $results = [];
      $failed = false;
      foreach ($networks as $network) {
         // ? Highlight targeted a subset of networks: skip untargeted ones without spending tokens
         if ($allowedNetworks !== null && in_array($network, $allowedNetworks, true) === false) {
            report('notice', "{$network}: skipped ({$subject} does not target this network).");
            $results[$network] = 'skipped';
            continue;
         }

         // !
         $Network = load($network);
         $payload = $Network->compose($content);

         // ? Longer than this network accepts: refused rather than cut — in a dry run too
         $length = $Network->measure($payload);
         if ($length > $Network->limit) {
            report('error', "{$network}: the announcement of {$subject} has {$length} characters, more than the {$Network->limit} it accepts — not posted.");
            $results[$network] = 'too long';
            $failed = true;
            continue;
         }
         // (a byte that is not UTF-8, from the notes or the post, becomes U+FFFD)
         $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

         // ? Dry run: print, never post
         if ($dry) {
            echo "::group::{$network} (dry run)\n";
            echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT), "\n";
            if ($media !== null) {
               echo "media: {$media['filename']} ({$media['bytes']} bytes, sha256={$media['sha256']})\n";
            }
            echo "::endgroup::\n";
            $results[$network] = 'dry run';
            continue;
         }
         // ? Secrets missing or malformed (never printed)
         if ($Network->check() === false) {
            report('error', "{$network}: its secret is missing or malformed — not posted.");
            $results[$network] = 'not configured';
            $failed = true;
            continue;
         }

         // @ Post
         [$result, $failure] = $Network->post($body, $repository, $media);
         if ($failure === false) {
            echo "{$network}: posted.\n";
         }
         $results[$network] = $result;
         $failed = $failed || $failure;
      }

      // ---

      // @ Summary
      $file = (string) getenv('GITHUB_STEP_SUMMARY');
      if ($file !== '') {
         $rows = "### Announcement of {$subject}\n\n| Network | Result |\n|---|---|\n";
         // @@
         foreach ($results as $network => $result) {
            $rows .= "| {$network} | {$result} |\n";
         }
         file_put_contents($file, $rows, FILE_APPEND);
      }

      // :
      return $failed ? 1 : 0;
   }
   finally {
      if ($tempFile !== null) {
         @unlink($tempFile);
      }
   }
}

if (
   PHP_SAPI === 'cli'
   && is_string($_SERVER['SCRIPT_FILENAME'] ?? null)
   && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__
) {
   exit(run());
}

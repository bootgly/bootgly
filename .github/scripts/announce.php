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
// Builds the content of one short English message and posts it on every
// network named in `NETWORKS`:
//   PATCH        from the release notes: the `> Focus:` line and the bold
//                leads of `## Changes`, listed as Fixes, with the release link.
//   MINOR/MAJOR  from the release post on the blog (`POST`, its slug), once the
//                website serves it: its summary and, like the post, Features,
//                Improvements and Fixes, with the post and release links.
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
//   WAIT                 seconds to wait for the website to serve POST (default: 900)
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
    * @param array{tag: string, kind: string, summary: string, sections: list<array{string, list<string>}>, post: string, link: string, URL: string, upgrade: string} $content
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
    * Posts a payload (its JSON body); returns its result and whether it failed,
    * every failure reported.
    *
    * @return array{string,bool}
    */
   public function post (string $body, string $repository): array;

   /**
    * Rotates the network's credentials, every failure reported; true once done,
    * or when it has none to rotate.
    */
   public function rotate (string $repository): bool;
}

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
 * Posts a JSON body to a network; returns null when it accepted the post
 * (`$accept`, from its status and answer), or the result of a post it did not
 * accept and its failure, reported.
 *
 * @param array<int,string> $headers
 * @param Closure(int,array<mixed>):bool $accept
 *
 * @return null|array{string,bool}
 */
function send (
   string $network,
   #[SensitiveParameter] string $endpoint,
   #[SensitiveParameter] array $headers,
   string $body,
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

// ! Environment
$tag = (string) getenv('TAG');
$post = (string) getenv('POST');
$wait = (int) (getenv('WAIT') ?: 900);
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
      exit(1);
   }
   // ?: A refused trade or a token not saved fails the run
   exit(load('x')->rotate($repository) ? 0 : 1);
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
$content = [
   'tag' => $tag,
   'kind' => $kind,
   'summary' => $summary,
   'sections' => $sections,
   'post' => $post,
   'link' => $link,
   'URL' => $URL,
   'upgrade' => $upgrade,
];

// ---

// @@ Networks
$results = [];
$failed = false;
foreach ($networks as $network) {
   // !
   $Network = load($network);
   $payload = $Network->compose($content);

   // ? Longer than this network accepts: refused rather than cut — in a dry run too
   $length = $Network->measure($payload);
   if ($length > $Network->limit) {
      report('error', "{$network}: the announcement of {$tag} has {$length} characters, more than the {$Network->limit} it accepts — not posted.");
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
   [$result, $failure] = $Network->post($body, $repository);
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
   $rows = "### Announcement of {$tag}\n\n| Network | Result |\n|---|---|\n";
   // @@
   foreach ($results as $network => $result) {
      $rows .= "| {$network} | {$result} |\n";
   }
   file_put_contents($file, $rows, FILE_APPEND);
}

// :
exit($failed ? 1 : 0);

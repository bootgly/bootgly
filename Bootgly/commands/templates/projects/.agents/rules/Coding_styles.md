# Coding styles

## Checked by `bootgly lint check`

- **SHOULD** — Run `bootgly lint check` from the project (`--fix` rewrites what it can) and keep it
  clean: it enforces every rule `projects/bootgly.Lint.php` enables, and its report says how to fix each
  issue. A rule you must break is waived in that file with a reason (an exemption), never ignored.
- **MUST** — Every call that relaxes a `Bootgly\ABI\Syntax\Relaxation` security default (such as
  `new Upgrade(anonymous: true)` or `origins:`) carries a documented `Rules::Relaxations` exemption in
  `projects/bootgly.Lint.php` naming the parameter symbol and reason (one exemption covers one file for
  that parameter; put endpoints needing distinct reasons in separate files or classes). Pass at most one
  path argument to `bootgly lint check`.
- **SHOULD** — Global classes are imported too (`use DateTime;`): lint checks only constants and
  functions. A file without a namespace (a route set, a test, the `.Project.php`) imports nothing.
- **SHOULD** — Lint does not check the import layout: one `use` per line, never grouped
  (`use function a, b;`, `use Foo\{Bar, Baz};`); 2 blank lines after `namespace` and after the last
  `use`; 1 blank line between the global imports and the namespaced ones.

## House style

- **SHOULD** — String interpolation over concatenation: `"{$dir}{$name}.php"`, not `$dir . $name . '.php'`.
- **SHOULD** — When you comment, use the [Semantic Commenting Code](https://github.com/bootgly/semantic_commenting_code)
  markers the shipped examples use — never add a comment just to use one:
  `// ?` guard or precondition · `// !` setup · `// @` action (`// @@` loop) · `// :` return
  (`// ?:` conditional return) · `// *` property section · `// #` subsection · `// ---` separator.
- **RECOMMEND** — Lint checks that properties sit in sections; which section is your call:
  `// * Config` holds constructor inputs that are publicly readable, `// * Data` other inputs
  (protected, or with restricted writes), `// * Metadata` values derived from config, data or runtime
  state. A constructor input that is not publicly readable is Data. ORM models keep their columns
  under `// * Data`, in column order.

## File header

- **MUST** — Never add the Bootgly framework license block ("Bootgly PHP Framework … Licensed under
  MIT") to project code: the code belongs to the project. Use the project's own header, if it defines one.
  Files copied from a shipped example keep their notice.

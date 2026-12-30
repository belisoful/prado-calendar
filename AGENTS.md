# AGENTS.md

## What This Is

`belisoful/prado-calendar`: iCalendar (RFC 5545) reading, writing and publishing for PRADO.

## Commands

| Command | What it does |
| --- | --- |
| `composer lint` | Compile-check `src/` and `tests/` with `php -l` |
| `composer cs` | Check code style without writing (what CI runs) |
| `composer fix` | Apply php-cs-fixer |
| `composer stan` | PHPStan at the level in `phpstan.neon.dist` |
| `composer unittest` | The unit suite |
| `composer coverage` | Unit suite with a text and Clover report |
| `composer integration` | The Composer install test (needs a PRADO checkout, default `../prado.master`) |
| `composer fulltest` | The full check, in order |

Run one test or file with
`vendor/bin/phpunit --testsuite unit --filter <test, class, or directory>`. Never add or change
phpunit options beyond `--filter`; the options in `phpunit.xml` are the project's.

**The full check is `composer fulltest`: `php -l`, php-cs-fixer, PHPStan, PHPUnit, in that
order. All four must pass before code is ready to commit.**

## Architecture

```
src/                       module, event, calendar builder, feed and its links, import, shell action
src/Cron/                  the cron tasks for reminders and mailed answers
src/ICal/                  iCalendar text: reader, splitter, writer, component, property, value types
src/Invite/                messages to attendees, what they were told, and their answers by link or mail
src/Recurrence/            the recurrence rule, its expansion to local times, and the occurrences of an event
src/Reminder/              which reminders are due, and handing each to one process
src/Store/                 calendars and their objects, in a database or in memory
src/TimeZone/              finding zones, local time to instant, reading and writing a VTIMEZONE
tests/fixtures/            calendar files the tests read
config/classes.json        Prado3 short name => FQN, registered by extra.prado.class-map
config/errorMessages.txt   message code => text, registered by extra.prado.error-messages
tests/unit/Package/        the package standard checks, inherited by every extension
tests/integration/         installs the package into a throwaway consumer and checks the wiring
tests/test_tools/          phpunit and phpstan bootstraps, the coverage floor check, a stand-in for prado-email
agents/                    working files for coding agents
```

## Invariants

These are what the package standard checks enforce. Breaking one fails the unit suite.

- Every type in `src/` has a namespace matching its path under the single PSR-4 root, and a file
  name matching the type it declares.
- Classes, traits, and enums are prefixed `T`; interfaces are prefixed `I`; both continue in
  PascalCase.
- Every class, interface, and enum in `src/` is listed in `config/classes.json`, mapped to its
  fully qualified name. Traits are exempt: they have no short name to resolve.
- Every error code raised in `src/` has text in `config/errorMessages.txt`, and every message in
  that file is raised somewhere in `src/`. No duplicate keys.
- Extension settings live under `extra.prado`. The un-nested `extra.bootstrap` is deprecated; do
  not reintroduce it.
- The bootstrap class autoloads, is a `TModule`, and lives under the PSR-4 root.

Two more that the checks cannot see:

- Changes stay backward compatible.
- New public classes and methods carry PHPDoc with `@param`, `@return`, `@throws`, `@author`,
  and `@since` set to the next release version. Dynamic events (`dy*`) are documented with
  `@method` on the class, because no class declares them.

And ten of this package:

- Raw values and names that reach `TICalProperty` never contain control characters, so no value
  can start a content line. Only `escape()` and the checked constructors may produce them.
- Every amount that input controls has a limit. A new one gets a case in `HostileInputTest`.
- `TRecurrenceRuleExpander` knows no zones, COUNT or UNTIL. They are about instants, which is the
  work of `TRecurrenceSet`.
- A store checks no permissions and raises no events; `TCalendarModule` does both. The rules for
  writing are in `TCalendarStoreTrait`, and `CalendarStoreTestCase` runs against every store.
- The range of a stored object may be too wide, never too narrow, or queries miss events.
- Only `sendInvitations()` and `cancelInvitations()` send anything. Saving, importing and
  answering never do, and only the organizer of an event can be the one who sends.
- A mailed answer is saved only when it came to the secret address of that attendee, or when the
  organizer confirmed it. The sender of an email proves nothing.
- A reminder is stored in the transaction that moves the time its object is handled until, and is
  deleted only after its handlers are done. Nothing else may keep it from coming twice or not at all.
- Opening a reply link changes nothing, as programs that check mail open links.
- `TVTimeZoneBuilder` is checked by `VTimeZoneEvaluator`, which must share no code with it.

## Conventions

- Tabs for indentation. PascalCase classes, camelCase methods and variables,
  SCREAMING_SNAKE_CASE constants. `php-cs-fixer` settles the rest; run `composer fix` rather
  than hand-formatting.
- Properties are a getter and setter pair (`getPropertyA`/`setPropertyA`), with the setter
  coercing through `TPropertyValue`.
- Throw PRADO exceptions (`TConfigurationException`, `TInvalidDataValueException`,
  `TInvalidOperationException`) with a message code, never a literal string.
- Page templates are `.page`, control templates `.tpl`.
- A package declares its own messages and class map in `config/`. `TPluginModule` also looks for
  an `errorMessages.txt` beside the module class; this package does not use that path, because
  `extra.prado.error-messages` applies even when the module is not configured.

## PRADO framework notes

The framework is at `vendor/pradosoft/prado/`, with its own `AGENTS.md`. What matters most here:

- Everything descends from `TComponent`, which supplies dynamic properties (`__get`/`__set`),
  behaviors, and dynamic events.
- `dy*` methods are dynamic events implemented by attached behaviors, not by the calling class.
  The first parameter is filtered and returned.
- `fx*` methods are global events, registered according to `getAutoGlobalListen()`.
- Events are raised in priority order.
- Application lifecycle: `onInitComplete` → `onBeginRequest` → `onLoadState` →
  `onLoadStateComplete` → `onAuthentication` → `onAuthenticationComplete` → `onAuthorization` →
  `onAuthorizationComplete` → `onPreRunService` → `runService` → `onSaveState` →
  `onSaveStateComplete` → `onPreFlushOutput` → `flushOutput` → `onEndRequest` (or `onError`).
- `TPageService::onPreRunPage` gives a module access to the page lifecycle before it runs.
- Application configuration is XML or PHP.

## Testing

- New code ships with unit tests covering typical cases, edge cases, and error paths.
- Tests are isolated: no shared state between them.
- When working on one class or cluster, run only those tests with `--filter`.

## Safeguards -- ANTI-PATTERNS

Required without exception:

- NEVER run these `git` commands without asking first: clone, checkout, mv, restore, rm, branch,
  add, commit, merge, rebase, reset, pull, push, fetch.
- NEVER run `rm` on any path without asking first.
- NEVER remove composer `--dev` dependencies; they are required to develop the package.
- NEVER erase or overwrite files while unit testing and fixing. The file changes are the thing
  under test.
- NEVER delete a folder or file until the task it belongs to is completely finished.

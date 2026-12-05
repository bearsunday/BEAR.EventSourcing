# BEAR.EventSourcing

Captures your application's write requests as a deterministic, ordered event stream — ready for a replay engine to fold back into state, and already a readable audit trail of which write happened, when, and to which resource, for people and AI alike.

Every event is a resource operation: a `method` on a `uri`, like `POST app://self/users`. That shape keeps a future replay implementation simple — re-execute `method` on `uri` with the recorded `params` — but this package stops at producing the event stream: the re-execution itself, and the two conditions that make it safe, are the consuming application's own code (see [Recording and observation](#recording-and-observation)).

## Installation

```bash
composer require bear/event-sourcing
```

## Quick start

Flush a Semantic Logger log, extract events, and iterate them:

```php
use BEAR\EventSourcing\SemanticLogExtractor;

$log = $semanticLogger->flush(); // Koriym\SemanticLogger\LogJson
$events = (new SemanticLogExtractor())->extract($log);

foreach ($events as $event) {
    // $event->id, $event->uri, $event->method, $event->params, $event->result, $event->timestamp
    echo $event->method, ' ', $event->uri, "\n";
}
```

`SemanticLogExtractor` implements `SemanticLogExtractorInterface`, so it can be injected. Install `EventSourcingModule` and pass `RecordedMethods` only when the extraction policy differs from the default:

```php
use BEAR\EventSourcing\Module\EventSourcingModule;
use BEAR\EventSourcing\RecordedMethods;
use Override;
use Ray\Di\AbstractModule;

final class AppModule extends AbstractModule
{
    #[Override]
    protected function configure(): void
    {
        $this->install(new EventSourcingModule(
            methods: new RecordedMethods(RecordedMethods::WITH_READS),
        ));
    }
}
```

## How it works

Semantic Logger is the observation source. The package reads a flushed Semantic Logger log and derives immutable events from its public open/close tree — it adds no event-dispatch code to your domain and persists nothing on its own.

```text
Semantic Logger observations -> Events -> optional EventStore
```

## What is an event

An `Event` is a successful resource operation observed at the root of a Semantic Logger log: a boundary request, an open/close pair of type `resource_request` with no parent, or directly inside a root `link_request` (see "Requests with links"). State-changing methods qualify by default; a root `GET` qualifies only under the opt-in `WITH_READS` policy below. It carries only the facts it observed:

| Field | Source |
| --- | --- |
| `id` | derived from the observed facts (see below) |
| `uri` | request `uri` |
| `method` | request `method` (upper-cased) |
| `params` | request `params`, falling back to `query` |
| `timestamp` | request `timestamp` — absolute ISO-8601 with an explicit offset; an entry without one is not extracted |
| `result` | `close.context.body` when present |

Extraction is deterministic: it never invents facts. There is no fallback clock for a missing `timestamp`, and only root entries of type `resource_request`, and those directly in a root `link_request`, qualify — another subsystem's open/close pair that happens to carry `method` and `uri` fields is never misread as a state change, and a request nested inside another request is never extracted (see [Recording and observation](#recording-and-observation)). Extracting the same log twice yields the same events.

Recorded methods by default — `GET` is observation data, not a state change, so it is ignored:

- `POST`
- `PUT`
- `PATCH`
- `DELETE`

Include `GET` explicitly for development-time read tracing by injecting `new RecordedMethods(RecordedMethods::WITH_READS)`.

A response `code` of `400` or greater marks a failed operation, which is ignored; a string of digits such as `"404"` is read the same way. A code that is present but cannot be read as a status — a non-digit string, a float, a boolean — is treated as a failure too. A *missing* code with no `exception` alongside it is still read as no failure signal at all — the same default a close context that never set `code` (predating the field, or hand-written) relies on. A missing code *together with* an `exception`, though, is a confirmed failure: `SemanticLogInvoker` omits `code` entirely when a resource invocation throws and the exception's own `getCode()` is not itself a valid HTTP status, because the real status is decided later by the application's error handler — which the observation bridge runs ahead of — and asserting a guessed `500` there would log a status the client was never actually sent. The `exception` it records instead (see [BEAR.Resource observation bridge](#bearresource-observation-bridge-optional) below) is what the extractor reads as the failure signal in `code`'s place. Only a confirmed status below `400`, or an absent code with no exception, becomes an event.

### Event identity

`Event::$id` is a sha256 hash derived from `method`, `uri`, the timestamp normalized to UTC, and key-sorted `params` — the same operation observed at the same instant is the same event. `result` is excluded on purpose: the same domain operation produces the same event regardless of how its response body was recorded. So is `replayable` (see [Redacting sensitive params](#redacting-sensitive-params-secure-by-default)): whether a filter withheld a credential is a property of how the request was recorded, not of the operation.

Identity is what makes the store a source of truth. Re-extraction reproduces the same ids, and every store treats `append` as idempotent per id, so a retried batch never duplicates facts.

## Recording and observation

The log and the event stream answer different questions. The event stream records what can be **reproduced**: the boundary write requests (root reads only when opted in), the input a replay re-executes. The log observes what **happened**: every node — reads, failures, nested requests, `durationMs` — for transparency, debugging, and checking a replay against the original run.

Extraction therefore takes root entries only, and the requests directly in a root `link_request`, which a client made one after another (see [Requests with links](#requests-with-links)). A `POST app://self/orders` whose handler issues `PUT app://self/inventory/SKU-1` yields one event, the POST. Replaying it re-executes the handler, which issues the PUT again; had the PUT been recorded as well, replay would apply it twice. This is the same boundary MySQL statement-based replication draws when it logs a statement but not the writes its triggers perform. The nested PUT is still in the log, as observation.

The mechanism itself is one call, using only `ResourceInterface`'s public, typed surface:

```php
use BEAR\Resource\Method;
use LogicException;

if (! $event->replayable) {
    throw new LogicException('Recorded params are incomplete; this event cannot be replayed faithfully.');
}

$resource->newRequest(Method::from(strtolower($event->method)), $event->uri, $event->params)();
```

Building that call is not what this package stops short of. What it does not provide is the judgment the two conditions below require, and a replay engine that applies it — checking `replayable`, as above, is necessary but not sufficient.

Replay by re-execution rests on two conditions the package assumes but does not enforce, the way MySQL flags unsafe statements rather than refusing them:

- **Handlers are deterministic.** A replay reproduces the original run only when the handler's outcome depends solely on its recorded `params`. A clock, a random value, or an external read the handler consults on its own makes the request unsafe to replay; pass such values in as params so they are recorded.
- **A request is a transaction boundary.** All of a request's writes commit or none of them do. Without this, a handler whose nested `PUT` committed before the root request failed with a `500` leaves a state change that no event records — the root failed, so nothing was extracted.

Two natural extensions are not implemented: verifying determinism by diffing the observation tree a replay produces against the original, and appending events inside the request's own transaction (an outbox). Events are persisted only where the application asks: an explicit `appendAll`, `EventCollector`, or an installed `ProdObservationModule`.

## Redacting sensitive params (secure by default)

`params` is whatever the request carried — a login's `password`, a checkout's `csrfToken` — and it flows into both the log and, when extracted, `Event::params` and `Event::$id`. The resource bridge (`SemanticLogInvoker`) filters this by default: unbound, it constructs `SensitiveParamsFilter`, which replaces the value of every credential/transport-shaped key at every depth of `params` with `[FILTERED]` (a nested `['credentials' => ['password' => '…']]` is walked the same way a flat one is, and an object value is walked on the JSON view the log will record; past `SensitiveParamsFilter::MAX_DEPTH` levels the walk stops and the rest of the subtree is replaced whole, keys included, so the per-key guarantee below holds down to that bound). The key stays — the same convention as Rails' `filter_parameters` and Sentry's scrubber — so the log still shows that a password was sent, just not what it was. An application opts *out* of this — never in — by binding its own `#[Filtered] ParamsFilterInterface`. To add this application's own credential-shaped key to the default set, construct the default with it — `paramsFilter: new SensitiveParamsFilter(['otp'])`, or bind that instance with the qualifier — and it is matched like the built-in set and treated as a credential. Anything beyond that (narrowing the default for a `pageToken`, a different replayability verdict) is a filter of your own. Compose the default rather than replace it: a filter that only handles its own key silently switches the built-in protection off.

```php
use BEAR\EventSourcing\Filtered;
use BEAR\EventSourcing\Resource\FilteredParams;
use BEAR\EventSourcing\Resource\ParamsFilterInterface;
use BEAR\EventSourcing\Resource\SensitiveParamsFilter;
use Override;

final class AppParamsFilter implements ParamsFilterInterface
{
    private SensitiveParamsFilter $default;

    public function __construct()
    {
        // Composed, never replaced, and `otp` goes through the constructor rather than a
        // hand-rolled check: the default matches it the way it matches its own set — at every
        // depth, case and `_`/`-` ignored — where an isset() on the top level would sail past
        // ['user' => ['otp' => '123456']].
        $this->default = new SensitiveParamsFilter(['otp']);
    }

    #[Override]
    public function __invoke(array $params): FilteredParams
    {
        $filtered = ($this->default)($params);

        // What the constructor cannot express: a verdict this application reaches for the
        // request as a whole, whatever its params turned out to hold.
        $replayable = $filtered->replayable && ($params['mode'] ?? null) !== 'sandbox';

        return new FilteredParams($filtered->params, $replayable);
    }
}

$this->bind(ParamsFilterInterface::class)->annotatedWith(Filtered::class)->to(AppParamsFilter::class);
```

Bind it in the module that installs the observation wiring, or pass it as `ResourceObservationModule(paramsFilter: …)` / `DevLogModule(paramsFilter: …)` — one or the other, not both. Doing both is quiet rather than loud: the installing module's own `#[Filtered]` binding wins in either install order and the constructor argument is dropped without a word, because Ray.Di keeps the binding the installer already holds. Both recorders then agree on the binding, so the result is consistent, just not the one the discarded argument asked for. A binding made *inside* a module that `ResourceObservationModule(module: $app)` wraps loses the opposite way — the wrapping module's own bindings win, so the default overrides it.

Not every filtered key means the same thing, so the filter returns a `FilteredParams` — the params, and whether the operation is still **replayable** with them:

- **Transport** (a `csrf` substring): a CSRF token is single-use and session-bound. This presumes a replay engine that mints its own token — the recorded placeholder is not one — so withholding it changes nothing about what the recorded params are for: `SensitiveParamsFilter` filters it and leaves `replayable: true`. A map under a transport-named key is replaced whole, but a credential nested inside it still flips the flag.
- **Credential** (`passw`/`pwd`/`passphrase`/`privatekey`/`token`/`secret`/`apikey` as a substring): domain input the handler actually reads to complete the operation — a login password (`passw` so `passwd` matches too), a `deviceToken` a 2FA handler verifies, an `apiKey`. Withholding it leaves the recorded params genuinely insufficient to reproduce the operation, so `SensitiveParamsFilter` marks the result `replayable: false`. `token` alone lands here, not with `csrf`, precisely so `deviceToken`/`accessToken` are treated as domain input while `csrfToken` still matches the transport rule first and keeps its request replayable. Two costs of that substring: a CSRF field named without `csrf` — Laravel's and Symfony Form's `_token` — is treated as a credential, and a pagination cursor (`pageToken`, `nextToken`) is replaced too, so which page was requested is lost from the audit trail. An application with either field name binds its own filter.

The default deliberately does **not** match a generic `key` suffix. An application's own identifiers just as often end in `Key` for reasons that have nothing to do with secrecy: an `idempotencyKey` is exactly the domain input a replay needs to stay deterministic, and filtering it by name pattern alone would make an otherwise-safe write silently non-replayable. `apikey` is the exception — nothing non-secret is named that way. A `resetKey`/`authKey`-shaped field an application actually wants redacted is a `#[Filtered] ParamsFilterInterface` it binds itself — this package does not know an arbitrary caller's naming conventions well enough to guess safely.

`SemanticLogInvoker` records `replayable` on the `resource_request` context — it does not itself decide whether a withheld value matters, only the filter does. A filter that throws never breaks the request, the way a body store that throws never breaks it: the request runs, nothing the filter failed on is recorded (`params: []`, `replayable: false`) and an `E_USER_WARNING` naming only the exception's class is raised. The parallel stops at the log, though — a body-store failure is recorded in the close context as `exception: {class, message}`, while a filter failure leaves no trace of its own in the log: the entry is still written with its uri, method and timestamp — only `params` is empty and `replayable` false — and the warning is the only place the cause is named. `SemanticLogExtractor` extracts a `replayable: false` request like any other, so the event stream stays a complete record of what happened, and the placeholder travels into `Event::params` (and `Event::$id`, which is therefore stable across re-extraction). The flag travels with it — `Event::$replayable`, excluded from the id, and a column in the SQL store — because the log is transient and the store is what a replay engine reads. An admin login is still an event — you can see it was attempted, by whom, when — and what a replay engine does with an event it cannot re-execute faithfully (skip it, seed the credential from elsewhere, stop) is that engine's call, not this package's:

```text
resource_request uri=page://self/shopping/checkout method=POST params={"preOrderId":"O-1","csrfToken":"[FILTERED]"} replayable=true
  → resource_response code=201

resource_request uri=page://self/admin/login method=POST params={"loginId":"admin","password":"[FILTERED]"} replayable=false
  → resource_response code=200
```

Both become events; the second carries `replayable: false`.

This is a name-based guard, not a secret-value scanner: a credential shaped differently (a bare `pin` or `otp`, or a `resetKey`) is added through the constructor as above, and the transport/credential split is a default judgment call an application is free to override per key. Both of this package's recorders honour the same filter: request `params` here, and the bind values the Ray.MediaQuery adapter records (see [Ray.MediaQuery observation](#raymediaquery-observation-optional)). What it does not reach: the response body a `BodyStoreInterface` records as `body_ref` is written as-is, the `message` of an exception recorded in the close context is not filtered either, and an application's own loggers are a different boundary and need their own redaction.

## Filtering and replay

`Events` is a countable, iterable collection. Keep it small and select with PHP's standard iterators instead of adding query methods — filters stack without changing the collection:

```php
use BEAR\EventSourcing\Event;

$userEvents = new CallbackFilterIterator(
    $events->getIterator(),
    static fn (Event $event): bool => ($event->params['id'] ?? null) === 'koriym',
);

$userWrites = new CallbackFilterIterator(
    $userEvents,
    static fn (Event $event): bool => $event->method !== 'GET',
);

foreach ($userWrites as $event) {
    // replay, project, or inspect events for id=koriym
}
```

URI prefixes and timestamps work the same way:

```php
$orderEvents = new CallbackFilterIterator(
    $events->getIterator(),
    static fn (Event $event): bool => str_starts_with($event->uri, 'app://self/orders/123'),
);
```

See `examples/extract.php`, `examples/filter.php`, and `examples/store.php` for runnable end-to-end scripts.

## Storage (optional)

Persist extracted events explicitly when an application needs storage, or install `ProdObservationModule` to append them when the process ends (see [Recording events in production](#recording-events-in-production)). `EventStoreInterface` is a small persistence port (`append`, `appendAll`, `all`), not a runtime hook. Appending is idempotent per `Event::$id` in every implementation, so replaying or retrying a batch is always safe.

The SQL store and the BEAR.Resource bridge are optional features: `ray/media-query` and `bear/resource` are suggested dependencies, required only when you use them.

Use `InMemoryEventStore` for tests and development:

```php
use BEAR\EventSourcing\Store\InMemoryEventStore;

$store = new InMemoryEventStore();
$store->appendAll($events);
```

Use `MediaQueryEventStore` when the EventStore should be backed by SQL through Ray.MediaQuery. MediaQuery stays application-owned; the modules install flat, and EventSourcing modules never hide `AuraSqlModule` or `MediaQuerySqlModule`:

```php
use BEAR\EventSourcing\EventStoreInterface;
use BEAR\EventSourcing\Module\EventSourcingModule;
use BEAR\EventSourcing\Module\MediaQueryEventStoreModule;
use Override;
use Ray\AuraSqlModule\AuraSqlModule;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use Ray\MediaQuery\MediaQuerySqlModule;

final class AppModule extends AbstractModule
{
    #[Override]
    protected function configure(): void
    {
        $packageDir = __DIR__ . '/vendor/bear/event-sourcing';
        $this->install(new AuraSqlModule('sqlite:' . __DIR__ . '/events.sqlite'));
        $this->install(new MediaQuerySqlModule(
            interfaceDir: $packageDir . '/src/Query',
            sqlDir: $packageDir . '/sql/event_store',
        ));
        $this->install(new EventSourcingModule());
        $this->install(new MediaQueryEventStoreModule());
    }
}

$injector = new Injector(new AppModule());
$store = $injector->getInstance(EventStoreInterface::class);
$store->appendAll($events);
```

Forgetting `MediaQuerySqlModule` (or `AuraSqlModule`) surfaces as an explicit unbound error at injection time — never as a store that fails on first use.

Apply `sql/event_store/schema.sql` with your application's migration tool before using the SQL store; the bundled SQL uses SQLite dialect (`INSERT OR IGNORE`), so port the two statements when targeting another database. `event_id` is UNIQUE — that constraint is what makes appends idempotent. Timestamps are stored in UTC so the `recorded_at` index sorts in time order; `replayable` is stored as an integer flag. Because it is excluded from `event_id`, a re-append of an existing id is ignored whole and the stored flag is kept, like every other column: first write wins. A table created from the 0.1.0 schema lacks the column, and both `append()` and `all()` fail until it is added: `ALTER TABLE event_store ADD COLUMN replayable INTEGER NOT NULL DEFAULT 1;`. An application that copied `sql/event_store/*.sql` into its own `sqlDir` (below) must re-copy them too, and this is the migration step worth checking twice, because the two stale files fail differently. A stale `event_store_list.sql` does not select the column, and `all()` raises an `EventStoreException` naming the file — loud, and the reason the re-copy is hard to forget for long. A stale `event_store_append.sql` has no `:replayable` placeholder, and Ray.MediaQuery binds only the placeholders a file actually contains: the `INSERT` succeeds, the column takes its `DEFAULT 1`, and an event the filter marked non-replayable is stored as replayable with no error and no warning. Nothing inside this package can catch that one — `INSERT OR IGNORE`, which is what makes appends idempotent, swallows a constraint violation as readily as a duplicate id — so re-copy both files together. `MediaQueryEventStore` keeps JSON, timestamp and flag database mapping inside the adapter, not on `Event`.

A few operational notes:

- **Already using Ray.MediaQuery?** `#[SqlDir]` is a single binding, so a second `MediaQuerySqlModule` must not point at the package's SQL path — it would clobber your own. Instead, copy `sql/event_store/*.sql` into your application's `sqlDir` and add one more `MediaQuerySqlModule` with `interfaceDir` set to the package's `src/Query` and `sqlDir` set to your own directory. Both installs then bind the same `#[SqlDir]` value, so your queries and the event store coexist:

  ```php
  $this->install(new MediaQuerySqlModule(interfaceDir: $appQueryDir, sqlDir: $appSqlDir));
  $this->install(new MediaQuerySqlModule(
      interfaceDir: $packageDir . '/src/Query',
      sqlDir: $appSqlDir, // event_store_*.sql copied here
  ));
  ```
- **`appendAll` is not atomic.** It appends events one row at a time with no surrounding transaction, so a mid-way failure leaves earlier rows written. The database is application-owned, so wrap a batch in your own transaction when you need all-or-nothing — this is also markedly faster, since one commit replaces one fsync per event. Resolve the PDO from the same injector as `$store` so the transaction wraps the connection MediaQuery writes through; a separate `new PDO(...)` opens its own connection, leaving the transaction guarding nothing while every row still commits:

  ```php
  $pdo = $injector->getInstance(\Aura\Sql\ExtendedPdoInterface::class);

  $pdo->beginTransaction();
  $store->appendAll($events);
  $pdo->commit();
  ```

- **`params` must be a string-keyed map.** `append()` rejects an `Event` whose `params` has non-string keys with an `EventStoreException`, failing fast rather than storing a row that a later `all()` cannot restore.

## BEAR.Resource observation bridge (optional)

To produce Semantic Logger open/close entries from BEAR.Resource execution, decorate `InvokerInterface` — not `LoggerInterface`. `ResourceObservationModule` wraps an existing BEAR.Resource module:

```php
use BEAR\EventSourcing\Resource\ResourceObservationModule;
use BEAR\Resource\Module\ResourceClientModule;
use Ray\Di\Injector;

$injector = new Injector(new ResourceObservationModule(
    module: new ResourceClientModule(),
));
```

By default the bridge installs `NullBodyStore`, so no body is stored. Applications that need payload inspection can provide their own `BodyStoreInterface` and store the body in files, SQL, object storage, or test fixtures.

### The application owns the flush

The bridge only writes open/close entries; it never flushes or persists. Inject `SemanticLoggerInterface`, call `$logger->flush()` once per request, and extract (and optionally store) from the returned log. Two operational rules follow:

- The logger accumulates in memory until flushed. In long-running workers (Swoole, FrankenPHP, RoadRunner) it is a singleton that survives requests — flush every request, or observations bleed from one request into the next.
- `flush()` returns an empty log when nothing was recorded — for example a request that performed only `GET` reads under the default `RecordedMethods`. Extracting an empty log yields empty events, so the flush owner has no exception to handle.

`EventCollector` packages flush -> extract -> optional append into one call for the handler that owns the request boundary. In worker runtimes, call it from the runtime's own request-end event (a Swoole request close, a RoadRunner worker-loop iteration) — no process-shutdown hook is involved:

```php
use BEAR\EventSourcing\EventCollector;

$collect = new EventCollector($logger, $extractor, $store); // store is optional

$events = $collect(); // once per request, at the boundary
```

The collector is the persistence boundary: it consumes the session and returns only the events — the durable facts. A development request end that also wants the tree owns the flush directly and extracts from the same log:

```php
$log = $logger->flush();                          // the tree, for inspection
file_put_contents($logFile, json_encode($log));
$events = $extractor->extract($log);              // the facts
```

Note that the bundled `ResourceResponseContext` records `code`, `body_ref`, `exception`, and `durationMs` — it never inlines the body. Events extracted from a bridge log therefore always carry a `null` `result`; the payload lives behind the `body_ref` pointer (see below). Record your own close context with a `body` field when the event itself must carry the result.

When a resource invocation throws, `SemanticLogInvoker` still closes the observation — with `exception: {class, message}` and, unless the exception's own `getCode()` is a valid HTTP status (`400`-`599`), no `code` at all. The invoker runs ahead of the application's error handler, so it does not know the status the client will actually receive (a `ProductNotFoundException` an application maps to `404` still has `getCode() === 0` here); recording a guessed `500` would log a status nobody sent. `SemanticLogExtractor` reads a missing `code` paired with a present `exception` as a confirmed failure — exactly as it would read `code: 500` — so this close is excluded from the event stream either way; the difference is that the log no longer asserts a specific wrong status.

For local AI/debug work, use `DevLogModule`. Constructing it writes nothing to disk; the first stored body creates a uniquely named generation directory under `bodyDir` and stores response bodies as JSON files through `FileBodyStore`, keeping `GET` as well as write methods:

```php
use BEAR\EventSourcing\Resource\DevLogModule;
use BEAR\Resource\Module\ResourceClientModule;
use Ray\Di\Injector;

$injector = new Injector(new DevLogModule(
    bodyDir: __DIR__ . '/var/es/bodies',
    module: new ResourceClientModule(),
));
```

One `bodyDir` can be shared across sessions or processes: each `FileBodyStore` instance names its own generation, so their sequences never collide. After creating a generation, the store prunes sibling generations it marked itself down to `keep` (default 5, oldest first) — pass `keep:` to `DevLogModule` to change it. Anything under `bodyDir` without `FileBodyStore::MARKER` is left alone and never counted toward that cap. Retention counts generations, not live sessions: give `keep` room for the sessions you expect to overlap, or a generation can be pruned while its session is still writing. When a log writer keeps its own count beside it (`DevQueryRepositoryLogModule`'s `keep`), give both the same number, so no retained log points at a pruned body; `DevObservationModule` does this. Pruning is best effort: a generation that cannot be removed raises an `E_USER_WARNING` and is skipped, and the write still succeeds.

### Wiring inside a BEAR.Sunday context

Passing `module:` is for a standalone injector, where the bridge's wrapped module is the only provider of `InvokerInterface`. A BEAR.Sunday context module (a `dev-` prefix such as `dev-hal-app`) inherits the whole inner chain instead, so it renames the chain's own binding and decorates it in place:

```php
final class DevModule extends AbstractAppModule
{
    #[Override]
    protected function configure(): void
    {
        $bodyDir = $this->appMeta->logDir . '/events';

        $this->rename(InvokerInterface::class, 'original_invoker');
        $this->bind(InvokerInterface::class)
            ->toConstructor(SemanticLogInvoker::class, [
                'invoker' => 'original_invoker',
                'recordedMethods' => Recorded::class,
                'paramsFilter' => Filtered::class,
                'recordCaller' => SemanticLogInvoker::RECORD_CALLER,
            ])
            ->in(Scope::SINGLETON);
        $this->bind()->annotatedWith(SemanticLogInvoker::RECORD_CALLER)->toInstance(true);
        $this->bind(RecordedMethods::class)->annotatedWith(Recorded::class)
            ->toInstance(new RecordedMethods(RecordedMethods::WITH_READS));
        $this->bind(BodyStoreInterface::class)->toInstance(new FileBodyStore($bodyDir));
        $this->bind(SemanticLoggerInterface::class)->to(SemanticLogger::class)->in(Scope::SINGLETON);
        $this->install(new EventSourcingModule());
    }
}
```

Do **not** re-provide the package bindings there — `override(new DevLogModule(module: new PackageModule()))` registers the framework pointcuts a second time and every interceptor runs twice. The cache log makes the double execution visible as a `get` scope nested in itself; without a log it is invisible.

`DevLogModule`, `DevObservationModule` and the wiring above bind `SemanticLogInvoker::RECORD_CALLER` to `true`, so each `resource_request` also records `caller: {file, line, function}`, the first call site outside the installed Composer packages (the root package excepted; a symlinked path repository counts by its real path): the entry point, the method that made the request, or the template that ran an embedded one (no `function` there). A call made inside an AOP-woven method points at the declaration of the method it overrides. Unbound, as under `ResourceObservationModule` alone, nothing is recorded and no backtrace is taken. `caller` is observation only and never reaches an event.

Recording and extraction stay separate policies (`#[Recorded]` / `#[Extracted]`): the `WITH_READS` recording above does not widen the extractor's writes-only default.

A `BodyStoreInterface` records a `body_ref` in the close context:

```json
{"code": 200, "body_ref": "file:///path/to/var/es/bodies/20260922-143059-482913-a1b2c3d4/000001.json", "durationMs": 0.42}
```

`body_ref` is a reference to a stored body. It stays in the Semantic Log for inspection and is **not** extracted into `Event::$result` — the event's `result` comes from `close.context.body`. A bridge log that records only `body_ref` therefore yields an event with a `null` result; the payload lives in the externalized body, not in the event. The same domain operation produces the same event regardless of which `BodyStoreInterface` the bridge uses.

`durationMs` is the wall time of the invocation, children included. It is observation data: it stays in the close context and is never part of event identity, for the same reason `result` is excluded — the same domain operation is the same event regardless of how long it took. The log answers *which* request was slow and *where* in the tree; *why* remains the profiler's job.

### What dev observation produces

With `DevLogModule` active you read two artifacts:

**Body files** under `bodyDir`, one per recorded operation, numbered in invocation order within the generation subdirectory `FileBodyStore` created for the run:

```text
var/es/bodies/20260922-143059-482913-a1b2c3d4/000001.json   # $ro->body of the first recorded operation as JSON
var/es/bodies/20260922-143059-482913-a1b2c3d4/000002.json
```

`bodyDir` is the shared root `FileBodyStore` creates generation subdirectories under; nothing is created until the first body is stored, and each session's generation is uniquely named so multiple sessions or processes can point at the same `bodyDir` without their sequences colliding (see "For local AI/debug work" above for `keep`). Pruning removes only generations carrying the ownership marker (`FileBodyStore::MARKER`), so nothing else under `bodyDir` is touched. Files 0.2.0 wrote directly into `bodyDir` are not generations, so pruning leaves them in place until you delete them. A body file is `$ro->body` as JSON, not what the client received: the renderer is never called, and a request embedded in the body is not run but written as `{"$request": {"method": "GET", "uri": "app://self/child", "params": {...}}}` — what it returned is in the `body_ref` of that request's own node. Objects are read without calling them, except `jsonSerialize()`: an object of the application shows its private and protected properties too, an object of an installed Composer package only its public ones, and one with nothing to show or already being written is `{"$object": "Vendor\\Class"}`. Nesting past 64 levels is written as `{"$truncated": "depth"}`, and what follows the first 50,000 values of a body as `{"$truncated": "size"}`. A body that cannot be encoded as JSON is recorded as an `exception` in the close context, not written as a file.

**The Semantic Logger log**, a nested open/close tree held in memory until you call `$logger->flush()`. Render it as a readable tree — far smaller than the raw JSON, for both humans and AI. `Resource\Stree\ResourceNodeFormatter` renders each request as the command that runs it again, so a `POST app://self/orders` that internally calls `PUT app://self/inventory/SKU-1` reads as intent in, result out:

```text
resource_request post 'app://self/orders?order_id=O-1000'
├── resource_request put 'app://self/inventory/SKU-1?sku=SKU-1&quantity=1'
│   ├── media_query name=inventory_reserve params=[sku] durationMs=0.42 [event]
│   └── resource_response code=200 body_ref=file://var/es/bodies/000001.json
└── resource_response code=201 body_ref=file://var/es/bodies/000002.json
```

The request line is the intent in the form BEAR's CLI takes: paste `post 'app://self/orders?order_id=O-1000'` after `php bin/app.php` (`bin/page.php` for `page://`) to run it again. Each value is cut at 40 characters of its encoded form (`...(+N)`) unless `--full`; every parameter name stays. A request recorded `replayable: false` (one holding a withheld credential, for example) ends with `[not replayable]`. A request recorded with a `caller` shows where it was made before that, ` ← src/Resource/Page/Index.php:22`, relative to the working directory; `--full` gives the absolute path and the function. The `└──` close line is the result (`code` plus the `body_ref` pointer). Child operations nest under their parent — a resource calling a resource, and a resource embedding a non-resource operation such as a media query, recorded as a leaf event with its intent and wall time (see the Ray.MediaQuery observation below). Every node follows one rule: the intent is inline, the heavy detail sits behind a `*_ref` pointer. The resource shape keeps the tree normalized, and no timestamp noise leaks in. When debugging, follow a node's `*_ref` to its file for the full detail.

`vendor/bin/stree` renders it this way on its own once koriym/semantic-logger reads `extra.stree.formatters` (koriym/Koriym.SemanticLogger#63): this package declares the formatter there in its `composer.json`, which stree reads from Composer's `installed.json`. In process, register `ResourceNodeFormatter` for the `resource_request` and `link_request` types in the `FormatterRegistry` you give `TreeRenderer` — `examples/tree.php` builds a `DevLogModule`-style log (`body_ref` pointers) and renders it, and `examples/semantic-tree.txt` is its output. This package never writes the log to disk itself; `examples/semantic-log.json` is the raw `LogJson` of the extraction examples.

### Requests with links

`ResourceObservationModule` decorates `LinkerInterface` when the wrapped module binds one, and `DevObservationModule` decorates the linker of the modules the context module wraps. A request with links (`#link=self:goCart,self:doAdd`, or `linkSelf()`) whose method `RecordedMethods` records opens a `link_request`, and the requests made to follow the links nest in it. Under `WITH_READS`, around a module that binds a linker following the method each `#[Link]` declares, `ResourceObservationModule` records:

```text
link_request get 'page://self/index#link=self:goCart,self:doAdd'
├── resource_request get 'page://self/index'
│   └── resource_response code=200 body_ref=file://var/es/bodies/000001.json
├── resource_request get 'page://self/cart?id=1'
│   └── resource_response code=200 body_ref=file://var/es/bodies/000002.json
├── resource_request post 'page://self/cart?id=1&qty=2'
│   └── resource_response code=201 body_ref=file://var/es/bodies/000003.json
└── link_response code=201 durationMs=1.2
```

A link is recorded as `type:rel`; the query each request carried is on its own line. `link_response` closes it with the code of the resource object returned; the last request followed is its last child. When the `link_request` is a root, a client opened it and no handler did its work, so the extractor reads each request directly in it as a boundary request: each one `RecordedMethods` records is an event, the POST above included. A `link_request` that a handler opened is nested in the handler's request and stays observation, as any nested request does. The `link_request` itself is never an event. A request with links whose method is not recorded, a GET under the default, opens no `link_request`, so the log is what it would be without links: a write the links reach is a root `resource_request`. bear/resource follows every link with GET; a POST in the middle of the links runs under a linker that follows the method each `#[Link]` declares, as BEAR.DevTools' `DeclaredMethodLinker` does in a test.

### Ray.MediaQuery observation (optional)

Ray.MediaQuery exposes a logger seam (`MediaQueryLoggerInterface`) that brackets each query execution. `MediaQueryObservationModule` routes it into the semantic log as one `media_query` leaf event per executed query — the query id, its converted parameters, and wall time measured in the adapter — nested under whichever scope is open. The parameters pass through the same `#[Filtered] ParamsFilterInterface` as request params (`SensitiveParamsFilter` when unbound), so a query that binds a TOTP secret or a reset token records `[FILTERED]`; the filter's replayability verdict is dropped, since a `media_query` entry is a leaf, not an event:

```php
use BEAR\EventSourcing\Module\MediaQueryObservationModule;

$this->install(new MediaQueryObservationModule()); // before the MediaQuery modules
```

The module installs flat: only the logger binding — the adapter needs the unqualified `SemanticLoggerInterface` binding, the same instance the resource bridge and the flush owner use. It binds no `#[Filtered]` filter of its own: unbound, the adapter falls back to the default, and a binding here would collide with `ResourceObservationModule`'s (whichever installed first would win for both recorders). Boundaries to know:

- A failed query throws before the seam fires, so only successful queries are recorded. A `.sql` file may hold several statements: one event covers the whole invocation, and a failure anywhere in the batch suppresses it.
- `getCount()` runs outside the seam and stays unobserved. A paginated query (`#[Pager]`) passes through the seam only while its lazy wrapper is constructed — the event's near-zero duration is wrapper construction, and the count/page SQL that runs at iteration time is unobserved.
- Result rows are not available through the seam; the `media_query` schema reserves an optional `rows_ref` for a richer upstream logger contract.
- The observer sees every query the seam fires for, including the event store's own appends. Where they land depends on when they run: inside an open scope they nest there; after the flush (the `EventCollector` path) they open the next session as top-level events.
- The singleton adapter keeps one start marker, so overlapping queries in a coroutine runtime would corrupt durations. Observe per-request runtimes, like the rest of the observation stack.

### The log is a verifiable contract

Every context names its JSON Schema (`schemaUrl`). The canonical schema files live in `docs/schemas/` and are published at `https://bearsunday.github.io/BEAR.EventSourcing/schemas/`. Validate a flushed log offline with Semantic Logger's validator:

```php
use Koriym\SemanticLogger\SemanticLogValidator;

(new SemanticLogValidator())->validate($logFile, $projectDir . '/docs/schemas');
```

`examples/observe/observe.php` ends by validating its own run, so a contract break fails the demo.

## One tree with BEAR.QueryRepository (optional)

BEAR.QueryRepository's semantic cache log records through a `#[CacheLog]`-qualified `SemanticLoggerInterface`. Bind the same instance under both keys and the two observations become one tree: cache scopes nest inside the `resource_request` scope that caused them.

```php
use BEAR\RepositoryModule\Annotation\CacheLog;
use Koriym\SemanticLogger\SemanticLogger;
use Koriym\SemanticLogger\SemanticLoggerInterface;

$logger = new SemanticLogger();

$this->install(new DevLogModule($bodyDir, logger: $logger, module: $appModule));
$this->bind(SemanticLoggerInterface::class)->annotatedWith(CacheLog::class)->toInstance($logger);
```

Share the instance with `toInstance()`: two separate `to(...)->in(Scope::SINGLETON)` bindings would create one singleton per binding key and split the tree in two. Extraction stays safe in the merged tree — only `resource_request` entries become events, so cache scopes are never misread as state changes. `tests/UnifiedLogTest.php` proves both properties.

Under a compiled injector (a BEAR.Sunday context), do not share an instance — the compiler would serialize it and each process would get its own copy, splitting the tree again. Install `DevObservationModule` instead, passing the context module itself. It installs `DevQueryRepositoryLogModule` in the directory it is given, records every resource request into that module's `#[CacheLog]` logger, and stores response bodies under `bodies/` there; one `keep` covers both, so no retained log points at a pruned body:

```php
use BEAR\EventSourcing\Module\DevObservationModule;

$this->install(new DevObservationModule($this->appMeta->logDir . '/events', $this));
```

Drop a separate `DevQueryRepositoryLogModule` line: with both installed, the first one decides where the tree goes.

`DevObservationModule` renames, through the context module it is given, the invoker and linker of the modules that context module wraps, as BEAR.DevTools' `HaloModule` does for the renderer, and records through them: an application's own invoker or linker is recorded too. A module installed beside it in the same context module, such as `HaloModule` in `DevModule`, is not reached: observe in a context without that module.

`MediaQueryObservationModule` records through the unqualified `SemanticLoggerInterface`, which this wiring leaves unbound. To put `media_query` events in the same tree, bind the media query logger the same way instead of installing the module:

```php
use BEAR\EventSourcing\Filtered;
use BEAR\EventSourcing\MediaQuery\SemanticLogMediaQueryLogger;
use BEAR\RepositoryModule\Annotation\CacheLog;
use Ray\Di\Scope;
use Ray\MediaQuery\MediaQueryLoggerInterface;

$this->bind(MediaQueryLoggerInterface::class)
    ->toConstructor(SemanticLogMediaQueryLogger::class, ['logger' => CacheLog::class, 'paramsFilter' => Filtered::class])
    ->in(Scope::SINGLETON);
```

## Recording events in production

`ProdObservationModule` stores the write requests of a BEAR.Sunday context as events. Install it in the `prod-` context module, passing the module itself, beside a module that binds `EventStoreInterface`:

```php
use BEAR\EventSourcing\Module\MediaQueryEventStoreModule;
use BEAR\EventSourcing\Module\ProdObservationModule;

$this->install(new MediaQueryEventStoreModule()); // with AuraSqlModule and MediaQuerySqlModule, as in Storage
$this->install(new ProdObservationModule($this));
```

It records `POST`, `PUT`, `PATCH` and `DELETE` without bodies, filters sensitive params, and wraps the invoker and linker of the modules the context module wraps, as `DevObservationModule` does. It installs `ProdQueryRepositoryLogModule`, which flushes the log when the process ends; the events extracted from that log are appended to the store then.

- If nothing binds `EventStoreInterface`, the injector still builds; a flush with events to store reports the missing binding to `error_log` and stores nothing.
- A failing append is reported to `error_log` and leaves the response as it was. The flush is not retried: the events the store had not appended are lost, and with a store whose `appendAll` is not atomic, such as `MediaQueryEventStore` (see Storage), those appended before the failure stay stored.
- Long-running workers are not supported. `ProdQueryRepositoryLogModule` turns recording off only on the runtimes it detects (RoadRunner, Swoole coroutines).
- `ProdQueryRepositoryLogModule` writes its cache log to `php://stdout`. To send it elsewhere, install it with another stream in the same context module, before `ProdObservationModule`.

## Agent skill: bear-observe

`skills/bear-observe/` is a Claude Code skill that installs `DevObservationModule` in an application's `DevModule`, runs one request in the dev context, and reads the tree: the cache event vocabulary, what each `#[Cacheable]`-family declaration is supposed to look like in the log, and app-vs-library triage. Install it into a project:

```bash
mkdir -p .claude/skills && cp -r vendor/bear/event-sourcing/skills/bear-observe .claude/skills/
```

Then ask an agent 「ツリーログを見て」 ("show me the tree log"). The tree lands in `var/log/<context>/events/latest.json`; `vendor/bin/stree` renders it, and a `tree` script in the application's `composer.json` makes that `composer tree`. For the agent to reach for the skill every time rather than reading the files on its own, add one line to the application's `CLAUDE.md`: 「ツリーログを見て」と言われたら、bear-observe スキルを使う。

## Boundaries

- Semantic Logger is the observation source; EventStore is an optional destination.
- Extraction is deterministic: no fallback clock, no type guessing — the same log always yields the same events.
- Extraction records boundary requests only; a nested request is observation, never an event. A request directly in a root `link_request` is a boundary request. Under the default `RecordedMethods` a `GET` is not recorded, so a write its handler makes is a root and becomes an event; replaying it runs that write once.
- Persistence runs only where the application installs it: an explicit append, `EventCollector`, or `ProdObservationModule` at the end of the process.
- No `BEAR\Resource\LoggerInterface` decorator.
- Ray.MediaQuery and database installation stay in the application, never hidden inside EventSourcing modules.
- `bear/resource` and `ray/media-query` are suggested dependencies — the core requires only `koriym/semantic-logger` and `ray/di`.

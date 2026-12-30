<p align="center">
  <a href="https://perfbase.com">
    <img src="https://cdn.perfbase.com/img/logo-full.svg" alt="Perfbase" width="300">
  </a>
</p>

<h3 align="center">Perfbase for Symfony</h3>
<p align="center">
  Symfony integration for <a href="https://perfbase.com">Perfbase</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/perfbase/symfony"><img src="https://img.shields.io/packagist/v/perfbase/symfony" alt="Packagist Version"></a>
  <a href="https://github.com/perfbaseorg/symfony/blob/main/LICENSE.txt"><img src="https://img.shields.io/packagist/l/perfbase/symfony" alt="License"></a>
  <a href="https://github.com/perfbaseorg/symfony/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/perfbaseorg/symfony/ci.yml?branch=main" alt="CI"></a>
  <img src="https://img.shields.io/badge/php-7.4--8.6-blue" alt="PHP Version">
  <img src="https://img.shields.io/badge/symfony-5.4--8.x-blue" alt="Symfony Version">
</p>

`perfbase/symfony` is the official Symfony bundle for Perfbase.

It integrates Symfony request and console lifecycles with the Perfbase PHP SDK
and native extension so traces are captured and submitted with minimal
application code.

Current production scope:

- HTTP request profiling
- Console command profiling
- Configurable sampling
- Include and exclude filters for HTTP and console contexts
- Fail-open runtime behavior when profiling cannot start safely
- Sending at once, or buffered in the database or in files and sent in bulk

Out of scope in the current release:

- Messenger worker profiling
- Scheduler-specific instrumentation beyond normal console commands
- Symfony Web Profiler toolbar integration
- an auto-published Symfony Flex recipe

## Requirements

- PHP `7.4` to `8.6`
- Symfony `5.4` to `8.x`
- [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk) `^1.11`
- The Perfbase native PHP extension installed and enabled

## Installation

Install the bundle:

```bash
composer require perfbase/symfony
```

Install the Perfbase PHP extension if it is not already available:

```bash
curl -fsSL https://cdn.perfbase.com/install.sh | bash
```

Restart PHP-FPM, Apache, RoadRunner, Swoole, or any other long-lived PHP
runtime after installing the extension.

## Bundle Registration

If your application uses Symfony Flex and a published Perfbase recipe is
available in your environment, bundle registration can be automated.

If not, register the bundle manually in `config/bundles.php`:

```php
<?php

return [
    // ...
    Perfbase\Symfony\PerfbaseBundle::class => ['all' => true],
];
```

Then add `config/packages/perfbase.yaml`:

```yaml
perfbase:
  enabled: true
  api_key: '%env(PERFBASE_API_KEY)%'
  sample_rate: 0.1
  app_version: '%env(default::PERFBASE_APP_VERSION)%'
```

Recommended environment variables:

```dotenv
PERFBASE_API_KEY=your_api_key_here
PERFBASE_APP_VERSION=1.0.0
```

## Configuration

The bundle exposes configuration under `perfbase:`.

```yaml
perfbase:
  enabled: false
  debug: false
  log_errors: true
  api_key: ''
  api_url: 'https://ingress.perfbase.cloud'
  sample_rate: 0.1
  # Defaults to every 2xx and 5xx response. Add 404 if you want not-found traces too.
  # profile_http_status_codes: [200, 201, 202, 204, 500, 503, 404]
  timeout: 10
  proxy: null
  flags: !php/const Perfbase\SDK\FeatureFlags::DefaultFlags
  app_version: ''
  include:
    http: ['*']
    console: ['*']
  exclude:
    http: []
    console: ['messenger:consume']
  sending:
    mode: sync              # sync, database or file
    every_minutes: 1        # how often symfony/scheduler sends; 0: you schedule it
    max_megabytes: 100
    max_age_hours: 24
    database:
      connection: null      # a DBAL connection; null is the default one
      table: perfbase_traces
    file:
      path: '%kernel.project_dir%/var/perfbase'
```

### Configuration Reference

| Key | Type | Default | Purpose |
| --- | --- | --- | --- |
| `enabled` | `bool` | `false` | Enables or disables profiling globally |
| `debug` | `bool` | `false` | Re-throws profiling errors instead of failing open |
| `log_errors` | `bool` | `true` | Logs profiling errors when `debug=false` |
| `api_key` | `string` | `''` | Perfbase project API key |
| `api_url` | `string` | `https://ingress.perfbase.cloud` | Receiver base URL |
| `sample_rate` | `float` | `0.1` | Sampling rate from `0.0` to `1.0` |
| `profile_http_status_codes` | `int[]` | `200..299, 500..599` | HTTP response status codes that should be submitted |
| `timeout` | `int` | `10` | SDK submission timeout in seconds |
| `proxy` | `string|null` | `null` | Optional outbound proxy URL |
| `flags` | `int` | `FeatureFlags::DefaultFlags` | Perfbase extension feature flags |
| `app_version` | `string` | `''` | Version string attached to traces |
| `include.http` | `string[]` | `['*']` | HTTP allow-list filters |
| `exclude.http` | `string[]` | `[]` | HTTP deny-list filters |
| `include.console` | `string[]` | `['*']` | Console allow-list filters |
| `exclude.console` | `string[]` | `['messenger:consume']` | Console deny-list filters (long-running workers are excluded by default) |
| `sending.mode` | `string` | `sync` | `sync`, `database` or `file`; see [Sending](#sending) |
| `sending.every_minutes` | `int` | `1` | How often the schedule sends; `0` adds nothing to it |
| `sending.max_megabytes` | `int` | `100` | Size of the buffer; when full, new traces are dropped |
| `sending.max_age_hours` | `int` | `24` | Older traces are deleted unsent |
| `sending.database.connection` | `string|null` | `null` | Doctrine DBAL connection name, or the id of a connection service |
| `sending.database.table` | `string` | `perfbase_traces` | Name of the table |
| `sending.file.path` | `string` | `var/perfbase` | Folder of the trace files; outside the web folder |

The default flags leave out `TrackCpuTime`, `TrackMemoryAllocation` and `TrackProcessList`, the list of running programs. `TrackHost`, on by default, records a description of the server: host name, kernel, processors, memory and disks.

### Environment Variables

Every option can come from an environment variable, except
`sending.database.connection` and `profile_http_status_codes`:

```yaml
perfbase:
  enabled: '%env(bool:PERFBASE_ENABLED)%'
  api_key: '%env(PERFBASE_API_KEY)%'
  api_url: '%env(PERFBASE_API_URL)%'
  sample_rate: '%env(PERFBASE_SAMPLE_RATE)%'
  timeout: '%env(PERFBASE_TIMEOUT)%'
  sending:
    mode: '%env(PERFBASE_SENDING_MODE)%'
```

- `enabled`, `debug` and `log_errors` need `bool:`. An empty variable is `false`.
- The numbers need no processor: the bundle reads them itself. `float:` and
  `int:` work too, but Symfony refuses an empty variable with them.
- `include` and `exclude` take a variable per entry, not for a whole list.
- An empty variable gives the default of the option, except for `api_key`,
  which has none.
- A variable that may be missing needs `default::`, as in
  `'%env(default::PERFBASE_API_URL)%'`. It then counts as empty.

What a variable holds is only known at run time. If it is wrong or missing, the
bundle writes the reason to the log and the application goes on without
profiling. A wrong value under `sending` is logged too; the traces are then
sent with the default of that option or in the mode `sync`.

### Validation

Invalid fixed values fail during Symfony config processing.

The bundle validates:

- `enabled: true` requires a non-empty `api_key`
- `api_url` must be a valid URL
- `proxy` must be `null` or a valid URL
- `sample_rate` must be between `0.0` and `1.0`
- `profile_http_status_codes` entries must be valid HTTP status codes between `100` and `599`
- `timeout` must be at least `1`
- `flags` must be non-negative
- filter entries cannot be empty strings
- `sending.database.table` must be a table name

### Environment and App Version

- `environment` is derived from Symfony `kernel.environment`
- `app_version` is configured explicitly under `perfbase.app_version`

Symfony does not define a single application-version convention, so the bundle
does not infer one automatically.

## Example Production Configuration

```yaml
perfbase:
  enabled: true
  debug: false
  log_errors: true
  api_key: '%env(PERFBASE_API_KEY)%'
  api_url: 'https://ingress.perfbase.cloud'
  sample_rate: 0.2
  profile_http_status_codes: [200, 201, 202, 204, 500, 503, 404]
  timeout: 10
  flags: !php/const Perfbase\SDK\FeatureFlags::DefaultFlags
  app_version: '%env(default::PERFBASE_APP_VERSION)%'
  include:
    http:
      - 'GET /api/*'
      - 'POST /checkout'
    console:
      - 'app:*'
  exclude:
    http:
      - 'GET /health'
      - '/^GET \\/_profiler/'
    console:
      - 'messenger:consume'   # keep long-running workers excluded when overriding
      - 'cache:clear'
```

## Sending

By default a trace is sent when the request or command ends, so the request
waits for the upload (under PHP-FPM the response has left by then, but the
worker is still busy). Buffered sending only saves the trace; a command sends
what is waiting, up to 100 traces in one request.

| Mode | Choose it when | Setup |
| --- | --- | --- |
| `sync` (default) | you have little traffic, or no cron | none |
| `database` | several servers share a database | Doctrine DBAL, a table, a scheduled command |
| `file` | one server, or a few that each run their own cron | a scheduled command on **every** server |

### `database`

```bash
composer require doctrine/doctrine-bundle   # if the application has no Doctrine
```

```yaml
perfbase:
  sending:
    mode: database
```

Create the table. With Doctrine ORM and Migrations, `doctrine:migrations:diff`
writes it into a migration for you. Without them:

```bash
php bin/console perfbase:setup              # creates it
php bin/console perfbase:setup --dump-sql   # shows the SQL instead
```

A trace saved while your code has a transaction open on the same connection is
part of that transaction: if you roll it back, the trace is gone too. A
connection of its own (`sending.database.connection`) avoids that. That
connection must not have `auto_commit: false`.

### `file`

```yaml
perfbase:
  sending:
    mode: file
```

Traces are files in `var/perfbase`, readable by their owner only, and
`cache:clear` leaves them alone. Run the sending command **as the same user as
the application**, on every server. With deployments that switch release
folders, make `var/perfbase` a shared folder, or what is waiting stays behind.

### Scheduling

With `symfony/scheduler` (Symfony 6.4 or newer), the bundle has a schedule
called `perfbase`; keep a worker running for it:

```bash
composer require symfony/scheduler symfony/messenger
php bin/console messenger:consume scheduler_perfbase
```

The schedule takes no lock, so that each server sends its own files.

Without it, or with `sending.every_minutes: 0`, use cron:

```cron
* * * * * cd /path/to/your/app && php bin/console perfbase:sync --env=prod >> /dev/null 2>&1
```

### Commands

```bash
php bin/console perfbase:sync             # send what is waiting
php bin/console perfbase:sync --dry-run   # only show how much is waiting
php bin/console perfbase:show             # print the newest waiting trace, see "Show what is sent"
php bin/console perfbase:clear            # delete it unsent (asks; --force to skip)
```

These three commands are never profiled.

### Limits and failures

| What happens | Result |
| --- | --- |
| The ingest is not reachable, the key is refused, or the monthly limit is reached | everything stays and is tried again at the next run |
| The ingest refuses one trace for good (too large, damaged) | that trace is deleted and logged, the others go on |
| A run is killed halfway | nothing is lost; a trace that had arrived can be sent twice. Its traces are free again after 2 minutes |
| Two runs at the same time | no trace is taken by both |
| The buffer is full (100 MB) | new traces are dropped, logged once an hour |
| A trace is older than 24 hours | deleted unsent, the number is logged |
| The database or disk fails while saving | that trace is lost, the request is not affected |

A run stops after 50 seconds and leaves the rest for the next one. One upload
may take 60 seconds; the `timeout` setting applies to connecting (older
Symfony HttpClient releases cannot limit that alone, so there only the 60
seconds apply).

## Show what is sent

`perfbase:show` prints a trace in readable form and sends nothing: its attributes, calls, queries, messages and server details.

```bash
php bin/console perfbase:show --run="app:import-orders --limit=5"   # run a command and print its trace
php bin/console perfbase:show                                       # the newest trace that waits (database or file)
```

`--run` really runs the command. It ignores the sample rate, but not your `include` and `exclude` lists. It needs an extension that has `perfbase_decode()`.

## What Gets Profiled

### HTTP Requests

The bundle profiles main HTTP requests through:

- `kernel.request`
- `kernel.response`
- `kernel.exception`
- `kernel.terminate`

Behavior:

- main requests only
- route templates are preferred for stable naming
- response status codes are attached when available
- only responses whose status code is in `profile_http_status_codes` are submitted; by default that includes `2xx` and `5xx`
- the exception class name is attached on exception paths, never its message
- trace submission happens during terminate

HTTP attributes include:

- `source=http`
- `action`
- `http_method`
- `http_url`
- `http_status_code`
- `user_ip`
- `user_agent`
- `user_id` when somebody is logged in; see [User ID](#user-id)
- `environment`
- `app_version`
- `hostname`
- `php_version`

#### User ID

`user_id` is what the public method `getId()` of your user class returns: a
number, a text, or an object such as a `Uuid`. Without one it is the user
identifier of Symfony. An e-mail address is never sent: if there is nothing
else, the trace has no `user_id`.

In that case you can set a value yourself, in a controller or a listener. It
is ignored when the request is not recorded:

```php
if (function_exists('perfbase_set_attribute')) {
    perfbase_set_attribute('user_id', $customerNumber);
}
```

A value the bundle finds itself is written when the request ends and replaces
yours.

### Console Commands

The bundle profiles console commands through:

- `console.command`
- `console.error`
- `console.terminate`

Console attributes include:

- `source=console`
- `action`
- `exit_code`
- `exception`
- `environment`
- `app_version`
- `hostname`
- `php_version`

`exception` holds the class name of the error only. Messages can contain
personal data or secrets, so they are never attached to a trace.

A command run while another command or a request is being profiled gets no
trace of its own: its calls are part of the outer trace. So exclude
long-running commands that serve requests from console profiling.

## Naming and Cardinality

Span names and `action` values are intentionally low-cardinality.

HTTP naming preference:

1. Route path template such as `GET /articles/{id}`
2. Route name
3. Raw request path

Example HTTP span:

```text
http.GET./articles/{id}
```

Example console span:

```text
console.cache:clear
```

## URL and Privacy Behavior

`http_url` keeps the query string, because it often identifies the operation
(`/api.php?method=example`), but the values of credential-looking parameters are
replaced with `REDACTED` by the PHP SDK's `UrlSanitizer`: names such as `token`,
`access_token`, `password`, `api_key`, `signature`, `X-Amz-Signature`, `nonce`,
`PHPSESSID` and `email`. Symfony normalises the query string, so parameters appear
sorted by name.

Example:

```text
https://example.com/api.php?method=example&token=secret
```

becomes:

```text
https://example.com/api.php?method=example&token=REDACTED
```

`action` never contains the query string: it uses the route path template
(`GET /articles/{id}`), so traces stay grouped by route.

## Filters

The bundle supports include and exclude filters for both HTTP and console
profiling.

Supported pattern styles:

- `*` or `.*` to match everything
- glob patterns such as `admin/*` or `app:*`
- regex patterns such as `/^GET \/health$/`

HTTP matching evaluates these inputs when available:

- route path template
- route name
- request path
- `METHOD path`
- controller string

Example:

```yaml
perfbase:
  include:
    http:
      - 'GET /api/*'
      - 'app_api_*'
    console:
      - 'app:*'
  exclude:
    http:
      - 'GET /health'
      - '/^GET \\/_profiler/'
    console:
      - 'messenger:consume'   # keep long-running workers excluded when overriding
      - 'cache:clear'
```

## Failure Model

The bundle is designed to fail open.

- In normal production mode, profiling failures do not break requests or commands
- If `log_errors=true`, failures are logged
- If `debug=true`, profiling exceptions are re-thrown
- An environment variable that is missing or cannot be read switches profiling off and is logged
- A trace that could not be submitted is discarded, so none of it ends up in the next one

This behavior is implemented by [`PerfbaseErrorHandler.php`](src/Support/PerfbaseErrorHandler.php)
and the lazy client boot path in [`PerfbaseClientProvider.php`](src/Support/PerfbaseClientProvider.php).

## Architecture Notes

This package is intentionally thin.

- It does not build trace payloads itself
- It delegates extension access to `perfbase/php-sdk`, and submission too in `sync` mode
- Buffered sending lives here: [`src/Buffer/`](src/Buffer), with Symfony's HTTP
  client when it is there and ext-curl otherwise

Primary runtime pieces:

- [`src/PerfbaseBundle.php`](src/PerfbaseBundle.php)
- [`src/DependencyInjection/Configuration.php`](src/DependencyInjection/Configuration.php)
- [`src/DependencyInjection/PerfbaseExtension.php`](src/DependencyInjection/PerfbaseExtension.php)
- [`src/Profiling/AbstractProfiler.php`](src/Profiling/AbstractProfiler.php)
- [`src/Lifecycle/HttpRequestLifecycle.php`](src/Lifecycle/HttpRequestLifecycle.php)
- [`src/Lifecycle/ConsoleCommandLifecycle.php`](src/Lifecycle/ConsoleCommandLifecycle.php)
- [`src/EventSubscriber/HttpProfilerSubscriber.php`](src/EventSubscriber/HttpProfilerSubscriber.php)
- [`src/EventSubscriber/ConsoleProfilerSubscriber.php`](src/EventSubscriber/ConsoleProfilerSubscriber.php)
- [`src/Support/FilterMatcher.php`](src/Support/FilterMatcher.php)
- [`src/Support/SpanNaming.php`](src/Support/SpanNaming.php)
- [`src/Support/PerfbaseClientProvider.php`](src/Support/PerfbaseClientProvider.php)

## Limitations

This release does not currently provide:

- Messenger worker instrumentation
- profiling for Symfony subrequests
- request body or response body capture
- Symfony Web Profiler toolbar integration

If Messenger support is added later, it should be implemented as a separate
lifecycle and subscriber path.

## Quality and Verification

Verification commands:

```bash
composer run test
composer run phpstan
composer run lint
php fixture-app/smoke.php
```

The package includes:

- unit tests for config, helpers, lifecycles, and error handling
- integration tests for HTTP and console event flows
- an install-level fixture app under [`fixture-app/`](fixture-app)
- GitHub Actions CI for:
  - PHP `7.4` + Symfony `5.4`
  - PHP `8.0` through `8.6` + Symfony `5.4`
  - PHP `8.1` through `8.6` + Symfony `6.4`
  - PHP `8.2` through `8.6` + Symfony `7.x`
  - PHP `8.4` through `8.6` + Symfony `8.x` (on PHP `8.4` also against the lowest `8.0` release, which carries an unpatched advisory)
  - PHP `8.4` and `8.6` + the upcoming Symfony `8.2` pre-release (allowed to fail)
  - fixture-app smoke verification

Current coverage:

- methods: `80.00%`
- lines: `95.27%`

## Symfony Flex

The repository includes a recipe source under [`recipe/`](recipe/) and bundle
metadata in [`composer.json`](composer.json).

That recipe is not consumed automatically from this repository. Symfony Flex
will use it only after it has been published to the Symfony recipes ecosystem
or another configured recipe source.

## Development

This repository is shaped as a normal publishable library:

- `perfbase/php-sdk` is resolved from Packagist
- `composer.lock` is not committed
- there are no monorepo-only path repositories in the package manifest

Local development:

```bash
composer install
composer run test
composer run phpstan
php fixture-app/smoke.php
```

## Documentation

Full documentation is available at [perfbase.com/docs](https://perfbase.com/docs).

- **Docs**: [perfbase.com/docs](https://perfbase.com/docs)
- **Issues**: [github.com/perfbaseorg/symfony/issues](https://github.com/perfbaseorg/symfony/issues)
- **Support**: [support@perfbase.com](mailto:support@perfbase.com)

## License

Apache-2.0. See [LICENSE.txt](LICENSE.txt).

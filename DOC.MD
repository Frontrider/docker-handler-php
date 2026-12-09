# docker-handler

A PHP library port of [compose-overlay](https://github.com/Frontrider/compose-overlay).
It provides compose YAML loading and merging, project resolution, backend
selection, Caddyfile generation, data folder resolution, locking, volume/secret
preparation, stats collection, and a PHP implementation of the udocker compose
engine.

The primary API is the backend-agnostic `ComposeOverlay` facade. Callers issue
project operations such as `up()`, `down()`, `ps()`, `logs()`, and `exec()`
without knowing whether the host is running Docker Compose or udocker. The
facade selects the runtime, prepares udocker volumes/secrets internally, and
generates Caddy configuration when configured.

The lower-level engine classes remain available for callers that need direct
control. There is no CLI in this port. udocker itself is an external host
dependency and is not bundled.

Detailed project documentation is kept here in `DOC.MD`; the `README.md` stays
minimal.

## One facade for both runtimes

```php
use DockerHandler\ComposeOverlay;
use DockerHandler\Backend\UpOptions;
use DockerHandler\Backend\DownOptions;

$app = new ComposeOverlay(
    '/srv/apps/blog',
    environment: [
        'GREETING' => 'hello',
        'COMPOSE_PROFILES' => 'extra',
    ],
);

$app->up(new UpOptions(services: ['web']));

$status = $app->getStatus('web');       // ServiceStatus
$logs = $app->getLogs('web', tail: 100); // string
$app->execute('web', ['sh', '-c', 'php bin/console cache:clear']);

$app->down(new DownOptions(volumes: true));
```

Custom `environment` values are applied to compose interpolation, override
values from `.env`, and are forwarded to Docker Compose commands. Existing
`env_file`/`.env` handling remains unchanged.

The same calls work on Docker Compose and udocker:

- Docker Compose is selected when available.
- Otherwise the in-process udocker engine is used.
- Volume mappings, secrets, configs, and optional Caddyfile generation are
  prepared internally before an udocker `up()`.
- `getConfig()` returns the merged compose document independently of the
  selected runtime.

The facade exposes typed operations rather than command strings:

```php
$app->up();                         // bool
$app->down();                       // bool
$app->start(['web']);               // bool
$app->stop(['web']);                // bool
$app->restart(['web']);             // bool
$app->create(['web']);              // bool
$app->remove(['web']);              // bool
$app->pause(['web']);               // bool
$app->unpause(['web']);             // bool
$app->kill(['web'], 'SIGTERM');     // bool
$app->pull(['web']);                // bool
$app->execute('web', $command);     // bool
$app->runOnce('web', $command);     // bool
$app->copy($source, $destination);  // bool

$app->getStatus('web');             // ServiceStatus
$app->getServices();                // ServiceStatus[]
$app->getLogs('web', 100);          // string
$app->getConfig();                  // array
$app->getImages();                  // string[]
$app->getPorts('web');              // array
$app->getContainers();              // ContainersReport
$app->getStats();                   // ContainerStats[]
$app->getMachineUsage();            // MachineUsage
$app->caddyConfig($target);         // CaddyPlan
```

`getStats()` collects stats for all selected containers in one bulk call where
the runtime supports it, instead of requiring one call per container. The
returned map is keyed by container name (or service name for udocker).

`followLogs()` provides streaming logs without a CLI:

```php
$app->followLogs(
    function (string $line, ?string $service): void {
        echo $service !== null ? "{$service}: {$line}\n" : "{$line}\n";
    },
    ['web'],
    tail: 50,
    shouldStop: fn (): bool => $stopRequested,
);
```

Docker Compose runs `logs --follow`; udocker follows the engine log files
directly. `shouldStop` is checked between reads.

`backendKind()` is available for diagnostics only; normal application code
should not branch on it. The constructor also accepts an explicit backend name
and injectable backend/executor objects for tests and advanced embedding.

## Install

```bash
composer require frontrider/docker-handler
```

Requirements: PHP 8.1+, `ext-json`, and `symfony/yaml`.

## Modules

| Python module | PHP namespace |
| --- | --- |
| `app_manager.compose_model` | `DockerHandler\Compose\ComposeModel` |
| `app_manager.project` | `DockerHandler\Project\ProjectResolver`, `Project` |
| `app_manager.backend` / `backends` | `DockerHandler\Backend\*` |
| `app_manager.caddy` | `DockerHandler\Caddy\Caddy` |
| `app_manager.data` | `DockerHandler\Data\DataDirectory` |
| `app_manager.locking` | `DockerHandler\Locking\ProjectLock` |
| `app_manager.stats` | `DockerHandler\Stats\*` |
| `app_manager.volumes` | `DockerHandler\Volumes\VolumeManager`, `VolumeStore` |
| `app_manager.secret_files` | `DockerHandler\Secrets\SecretManager`, `FileStore` |
| `app_manager.log_pump` | `DockerHandler\Log\*` and `resources/python/log_pump.py` |
| `app_manager.udocker_compose` | `DockerHandler\Engine\*` |

## Usage

### Resolve a project and load the merged compose document

```php
use DockerHandler\Project\ProjectResolver;

$project = ProjectResolver::resolveProject('/srv/apps/blog');
$document = ProjectResolver::loadComposeDocument($project);

$services = $document['services'];
```

`resolveProject()` supports `-C`-style paths, explicit compose files, default
override files, `COMPOSE_FILE`, env files, include expansion, and project name
validation.

### Pick a compose backend

```php
use DockerHandler\Backend\BackendResolver;

$backend = BackendResolver::resolveBackend(); // auto: docker -> docker-compose -> udocker
echo $backend->kind;                          // docker, docker-compose, udocker-compose, custom
```

### Build compose arguments

```php
use DockerHandler\Backend\ComposeCommand;
use DockerHandler\Backend\UpOptions;
use DockerHandler\Backend\DownOptions;

$up = ComposeCommand::buildUpArgv($project, new UpOptions(services: ['web']));
$down = ComposeCommand::buildDownArgv($project, new DownOptions(volumes: true));

// Pass these to ComposeRunner, or run the compose CLI yourself.
```

### Run the udocker engine in-process

`UdockerCompose` exposes the engine as library methods, not as a CLI:

```php
use DockerHandler\Engine\UdockerCompose;

$engine = new UdockerCompose(
    ['/srv/apps/blog/compose.yaml'],
    projectName: 'blog',
    profiles: ['extra'],
    projectDirectory: '/srv/apps/blog',
);

$engine->cmdUp(null, true);
$engine->cmdPs();
$engine->cmdLogs(['web'], false, 100);
$engine->cmdDown();
```

Available engine commands include `cmdUp`, `cmdDown`, `cmdPs`, `cmdPull`,
`cmdLogs`, `cmdRestart`, `cmdStop`, `cmdStart`, `cmdExec`, `cmdRun`, `cmdKill`,
`cmdTop`, `cmdImages`, `cmdPort`, `cmdCp`, `cmdRm`, `cmdCreate`, `cmdPause`,
`cmdUnpause`, `cmdEvents`, and `cmdConfig`.

Restart supervision is caller-driven in library mode: `cmdUp()` starts the
supervisor state, and the host application calls `$engine->supervisor->tick()`
on its own timer. The `cmdKill()` SIGKILL path clears the stored PID and marks
the service stopped; `EngineRuntime::kill()` targets the actual process group
when one exists.

### Generate a Caddyfile from compose labels

```php
use DockerHandler\Caddy\Caddy;

$plan = Caddy::prepareCaddyConfig($project, '/etc/caddy/conf.d/blog.caddy');
// $plan->sites, $plan->warnings, $plan->path
```

### Prepare udocker volumes and secrets

```php
use DockerHandler\Data\DataDirectory;
use DockerHandler\Volumes\VolumeManager;
use DockerHandler\Secrets\SecretManager;

$dataDir = DataDirectory::resolveDataDir();

$volumes = VolumeManager::prepareVolumeLinks($project, $dataDir);
$secrets = SecretManager::prepareSecretFiles($project, $dataDir);

// Pass write: false to compute the plans without touching the filesystem.
```

### Collect stack and machine stats

```php
use DockerHandler\Stats\StatsCollector;

$report = StatsCollector::collectContainers($project, $backend);
$usage = StatsCollector::collectMachineUsage();
```

### Log rotation and the bundled Python pump

The original Python `log_pump.py` is kept in
`resources/python/log_pump.py`. When the selected backend is
`udocker-compose`, `LogPumpFactory` launches that script, matching the original
engine. For Docker or custom backends it uses the native PHP `RotatingWriter`.

```php
use DockerHandler\Log\LogPumpFactory;

$sink = LogPumpFactory::forBackend(
    'udocker-compose',       // uses resources/python/log_pump.py
    '/var/log/compose/web.log',
    '10m',
    3,
);

$sink->write($serviceOutput);
$sink->close();
```

Use `PythonLogPump::scriptPath()` if you need the bundled helper path directly.
The script requires `python3` (or `python`) on `PATH`; udocker is itself a
Python tool, so this is normally already present.

## Tests

Set up local dependencies once:

```bash
./python.sh
```

Then run everything with:

```bash
composer test
```

Reports are written to `build/junit.xml`, `build/testdox.html`, and
`build/testdox.txt`.

The current suite collects 522 tests and 939 assertions. In an environment
without Docker Compose, 137 parity tests are skipped; they are still collected
and run automatically when Docker Compose and its daemon are available.
`composer.json` sets `process-timeout` to `0` because a full run with Docker
runtime parity can exceed Composer's default 300-second script timeout.

The suite mirrors the Python unit tests for compose merging, interpolation,
extends, project resolution, backend selection, Caddy generation, data folders,
locking, stats, volume/secret preparation, log rotation, and engine compose
parsing. The upstream CLI tests are intentionally not ported because this
project has no CLI; the library command surface is covered directly instead.

`tests/EngineCommandsTest.php` covers the in-process engine command API without
starting containers: `cmdConfig`, `cmdImages`, `cmdPort`, `cmdPs`, invalid
service/path handling, stopped-service pause/kill/unpause behavior, running
service removal protection, and project name/file forwarding.

`tests/ComposeOverlayTest.php` verifies that the facade translates the same
backend-agnostic calls to the expected Compose arguments, exposes the merged
config independently of the runtime, and generates Caddy config internally.
The udocker runtime suite also runs `ComposeOverlay` end to end through
`up`, `ps`, `logs`, `exec`, `restart`, `stop`, `start`, and `down`.

`tests/DockerComposeParityTest.php` is the real-world check. When
`docker compose` is available it compares our merged model against
`docker compose config --format json` for every original extends fixture and
the upstream multi-file fixture. That includes the `!reset` and `!override`
cases. The parity tests skip automatically when Docker Compose is unavailable.

`tests/AllFeaturesParityTest.php` compares the complete all-features fixture
field by field against Docker Compose.

`tests/RuntimeParityTest.php` runs the same all-features stack with Docker
Compose and with udocker, then compares dependency results, stored files,
resolver settings, process limits, service availability, and Caddy routing.
Docker's embedded `127.0.0.11` resolver is ignored and the real upstreams are
read from its `ExtServers` comment, matching udocker's direct nameservers.
Caddy routing uses the same generated Caddyfile in both runtimes, avoiding a
Docker-socket dependency in the test. It skips unless both Docker Compose with
a running daemon and udocker are available.

`tests/RuntimeScenariosTest.php` executes the remaining upstream runtime
fixtures on real udocker, including profiles, health and completed
dependencies, restart policy, stop signals, copy-up, anonymous volumes, tmpfs,
extends, multi-file projects, whoami over HTTP, whoami through a generated
Caddyfile, and the complete all-features stack. It also exercises the engine
lifecycle against `tests/integration/lifecycle`: create, start, ps, top, pause,
unpause, restart, stop, kill, remove, exec, run `--rm`, pull, and copy in both
directions between the host and a container.

### udocker integration test

`tests/UdockerIntegrationTest.php` runs a compose fixture through real udocker
using the PHP engine classes directly. It first prepares named volumes with the
PHP `VolumeManager`, so it also checks that our project state is usable by
udocker.

It runs automatically with `composer test`. The test finds udocker from
`UDOCKER_COMPOSE_UDOCKER`, `PATH`, or the local `venv/bin/udocker` created by
`python.sh`. Set `DOCKER_HANDLER_UDOCKER_INTEGRATION=0` to skip it.

Use `sandbox/run-sandbox.sh` to execute commands in that image:

```bash
./sandbox/run-sandbox.sh php -v
./sandbox/run-sandbox.sh composer install
./sandbox/run-sandbox.sh udocker version
./sandbox/run-sandbox.sh composer test
```

`run-sandbox.sh` builds the image from `sandbox/Dockerfile` when needed, mounts
the project at `/workspace`, and enables `SYS_PTRACE` plus an unconfined seccomp
profile for udocker's PRoot mode. When it is already inside the sandbox it runs
commands directly instead of invoking Docker again.

The udocker integration test skips when udocker is not available; run
`./python.sh` to install it locally. The `docker compose` parity tests skip
inside the sandbox because Docker Compose is not available there; they run on a
host where it is installed.

## Differences from the Python project

- The udocker engine is ported to PHP (`src/Engine/`).
- udocker itself remains an external host tool; it is not bundled.
- The Python log pump is the only bundled Python file and is still used for
  udocker log rotation, as in the original project.

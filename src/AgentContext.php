<?php

declare(strict_types=1);

namespace Wibiesana\Padi\Core;

use PDO;

/**
 * AgentContext - Auto-generates AI agent context files (.agents/skills/padi-php/)
 *
 * Mirrors PadiBase's `sync_ai_context` workflow for Padi PHP REST API projects:
 * - Only runs in development mode unless forced (never pollutes production).
 * - Introspects active database tables/columns/foreign keys when reachable.
 * - Extracts registered routes from `app/Routes/api.php` without executing it.
 * - Preserves user-edited `.agents/rules/dev-workflow.md` once created.
 */
class AgentContext
{
    /**
     * Check whether the current environment is development.
     */
    public static function isDevelopment(): bool
    {
        $env = strtolower(trim((string) Env::get('APP_ENV', 'development')));
        return $env === '' || $env === 'development' || $env === 'dev' || $env === 'local';
    }

    /**
     * Synchronize `.agents/` context files for the project at `$baseDir`.
     *
     * @return array{synced: bool, skipped_reason?: string, files: array<int, string>, table_count: int, route_count: int}
     */
    public static function sync(string $baseDir, bool $force = false): array
    {
        $baseDir = rtrim($baseDir, "/\\");

        if (!$force && !self::isDevelopment()) {
            return [
                'synced' => false,
                'skipped_reason' => 'APP_ENV is not development',
                'files' => [],
                'table_count' => 0,
                'route_count' => 0,
            ];
        }

        $agentsDir = $baseDir . DIRECTORY_SEPARATOR . '.agents';
        $rulesDir = $agentsDir . DIRECTORY_SEPARATOR . 'rules';
        $skillDir = $agentsDir . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'padi-php';

        foreach ([$rulesDir, $skillDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                return [
                    'synced' => false,
                    'skipped_reason' => "Could not create directory: {$dir}",
                    'files' => [],
                    'table_count' => 0,
                    'route_count' => 0,
                ];
            }
        }

        $tablesInfo = self::introspectDatabase();
        $modelRelations = self::extractModelRelations($baseDir . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Models');
        $routesInfo = self::extractRoutes($baseDir . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Routes' . DIRECTORY_SEPARATOR . 'api.php');
        $writtenFiles = [];

        // Auto-generated skill documentation (always refreshed)
        $skillFiles = [
            'SKILL.md' => self::generateSkillIndexMd($tablesInfo['tables'], $routesInfo['routes']),
            'tables.md' => self::generateTablesMd($tablesInfo, $modelRelations),
            'api-list.md' => self::generateApiListMd($routesInfo),
            'auth-api.md' => self::generateAuthApiMd(),
            'models-and-migrations.md' => self::generateModelsAndMigrationsMd(),
            'realtime-and-queue.md' => self::generateRealtimeAndQueueMd(),
            'security-and-worker-mode.md' => self::generateSecurityAndWorkerModeMd(),
        ];

        foreach ($skillFiles as $filename => $content) {
            $path = $skillDir . DIRECTORY_SEPARATOR . $filename;
            file_put_contents($path, $content);
            $writtenFiles[] = ".agents/skills/padi-php/{$filename}";
        }

        // Seed default dev-workflow rule only if missing so user customizations persist
        $devWorkflowPath = $rulesDir . DIRECTORY_SEPARATOR . 'dev-workflow.md';
        if (!file_exists($devWorkflowPath)) {
            file_put_contents($devWorkflowPath, self::generateDevWorkflowRuleMd());
            $writtenFiles[] = '.agents/rules/dev-workflow.md';
        }

        return [
            'synced' => true,
            'files' => $writtenFiles,
            'table_count' => count($tablesInfo['tables']),
            'route_count' => count($routesInfo['routes']),
        ];
    }

    /**
     * Introspect active database schema safely without throwing if DB is offline.
     *
     * @return array{connected: bool, driver: string, error: ?string, tables: array<string, array{columns: array<int, array<string, string>>, foreign_keys: array<int, array<string, string>>}>}
     */
    private static function introspectDatabase(): array
    {
        $result = [
            'connected' => false,
            'driver' => 'unknown',
            'error' => null,
            'tables' => [],
        ];

        try {
            $driver = strtolower(DatabaseManager::getDriver());
            $result['driver'] = $driver;
            $db = DatabaseManager::connection();
            $result['connected'] = true;

            $tableNames = self::fetchTableNames($db, $driver);
            foreach ($tableNames as $table) {
                $result['tables'][$table] = [
                    'columns' => self::fetchTableColumns($db, $driver, $table),
                    'foreign_keys' => self::fetchForeignKeys($db, $driver, $table),
                ];
            }
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * @return array<int, string>
     */
    private static function fetchTableNames(PDO $db, string $driver): array
    {
        $sql = match ($driver) {
            'sqlite' => "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
            'pgsql', 'postgres', 'postgresql' => "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY table_name",
            default => 'SHOW TABLES',
        };

        $stmt = $db->query($sql);
        if ($stmt === false) {
            return [];
        }

        $tables = [];
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            $name = (string) ($row[0] ?? '');
            if ($name !== '') {
                $tables[] = $name;
            }
        }

        sort($tables);
        return $tables;
    }

    /**
     * @return array<int, array{name: string, type: string, nullable: string, key: string, default: string, extra: string}>
     */
    private static function fetchTableColumns(PDO $db, string $driver, string $table): array
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            return [];
        }

        $columns = [];

        if ($driver === 'sqlite') {
            $stmt = $db->query('PRAGMA table_info(' . $db->quote($table) . ')');
            if ($stmt === false) {
                return [];
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $isPk = (bool) ($row['pk'] ?? false);
                $type = (string) ($row['type'] ?? 'TEXT');
                $columns[] = [
                    'name' => (string) ($row['name'] ?? ''),
                    'type' => $type,
                    'nullable' => ((int) ($row['notnull'] ?? 0) === 1) ? 'NO' : 'YES',
                    'key' => $isPk ? 'PRI' : '',
                    'default' => $row['dflt_value'] !== null ? (string) $row['dflt_value'] : 'NULL',
                    'extra' => ($isPk && str_contains(strtolower($type), 'int')) ? 'auto_increment' : '',
                ];
            }
            return $columns;
        }

        if (in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
            $stmt = $db->prepare(
                'SELECT column_name, data_type, is_nullable, column_default '
                . 'FROM information_schema.columns '
                . 'WHERE table_schema = \'public\' AND table_name = :table '
                . 'ORDER BY ordinal_position'
            );
            $stmt->execute(['table' => $table]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $default = $row['column_default'] !== null ? (string) $row['column_default'] : 'NULL';
                $columns[] = [
                    'name' => (string) ($row['column_name'] ?? ''),
                    'type' => (string) ($row['data_type'] ?? ''),
                    'nullable' => (string) ($row['is_nullable'] ?? 'YES'),
                    'key' => '',
                    'default' => $default,
                    'extra' => str_contains($default, 'nextval') ? 'auto_increment' : '',
                ];
            }
            return $columns;
        }

        $stmt = $db->query("DESCRIBE `{$table}`");
        if ($stmt === false) {
            return [];
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $columns[] = [
                'name' => (string) ($row['Field'] ?? ''),
                'type' => (string) ($row['Type'] ?? ''),
                'nullable' => (string) ($row['Null'] ?? 'YES'),
                'key' => (string) ($row['Key'] ?? ''),
                'default' => $row['Default'] !== null ? (string) $row['Default'] : 'NULL',
                'extra' => (string) ($row['Extra'] ?? ''),
            ];
        }

        return $columns;
    }

    /**
     * @return array<int, array{column: string, ref_table: string, ref_column: string}>
     */
    private static function fetchForeignKeys(PDO $db, string $driver, string $table): array
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            return [];
        }

        $fks = [];

        if ($driver === 'sqlite') {
            $stmt = $db->query('PRAGMA foreign_key_list(' . $db->quote($table) . ')');
            if ($stmt === false) {
                return [];
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $fks[] = [
                    'column' => (string) ($row['from'] ?? ''),
                    'ref_table' => (string) ($row['table'] ?? ''),
                    'ref_column' => (string) ($row['to'] ?? ''),
                ];
            }
            return $fks;
        }

        if (in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
            $stmt = $db->prepare(
                'SELECT kcu.column_name, ccu.table_name AS ref_table, ccu.column_name AS ref_column '
                . 'FROM information_schema.table_constraints tc '
                . 'JOIN information_schema.key_column_usage kcu '
                . '  ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema '
                . 'JOIN information_schema.constraint_column_usage ccu '
                . '  ON ccu.constraint_name = tc.constraint_name AND ccu.table_schema = tc.table_schema '
                . 'WHERE tc.constraint_type = \'FOREIGN KEY\' AND tc.table_schema = \'public\' AND tc.table_name = :table'
            );
            $stmt->execute(['table' => $table]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $fks[] = [
                    'column' => (string) ($row['column_name'] ?? ''),
                    'ref_table' => (string) ($row['ref_table'] ?? ''),
                    'ref_column' => (string) ($row['ref_column'] ?? ''),
                ];
            }
            return $fks;
        }

        $stmt = $db->prepare(
            'SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME '
            . 'FROM information_schema.KEY_COLUMN_USAGE '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND REFERENCED_TABLE_NAME IS NOT NULL'
        );
        $stmt->execute(['table' => $table]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $fks[] = [
                'column' => (string) ($row['COLUMN_NAME'] ?? ''),
                'ref_table' => (string) ($row['REFERENCED_TABLE_NAME'] ?? ''),
                'ref_column' => (string) ($row['REFERENCED_COLUMN_NAME'] ?? ''),
            ];
        }

        return $fks;
    }

    /**
     * Statically parse `app/Routes/api.php` to extract route metadata without side effects.
     *
     * @return array{found: bool, routes: array<int, array{method: string, path: string, handler: string, middleware: string}>}
     */
    private static function extractRoutes(string $routesFile): array
    {
        if (!is_file($routesFile)) {
            return ['found' => false, 'routes' => []];
        }

        $content = file_get_contents($routesFile);
        if ($content === false) {
            return ['found' => false, 'routes' => []];
        }

        $routes = [];
        $lines = preg_split('/\R/', $content) ?: [];
        /** @var array<int, array{prefix: string, middleware: array<int, string>, depth: int}> $groupStack */
        $groupStack = [];
        $braceDepth = 0;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '/*')) {
                continue;
            }

            // Detect opening of `$router->group([...], function (...) {`
            if (preg_match('/\$router->group\(\s*\[(.*?)\]\s*,/', $trimmed, $gm) === 1) {
                $opts = $gm[1];
                $prefix = '';
                $mw = [];
                if (preg_match("/'prefix'\s*=>\s*'([^']*)'/", $opts, $pm) === 1) {
                    $prefix = trim($pm[1], '/');
                }
                if (preg_match("/'middleware'\s*=>\s*\[(.*?)\]/", $opts, $mm) === 1) {
                    if (preg_match_all("/'([^']+)'/", $mm[1], $mList) > 0) {
                        $mw = $mList[1];
                    }
                }
                $braceDepth += substr_count($trimmed, '{') - substr_count($trimmed, '}');
                $groupStack[] = [
                    'prefix' => $prefix,
                    'middleware' => $mw,
                    'depth' => $braceDepth,
                ];
                continue;
            }

            // Detect route definitions `$router->get('/path', 'Controller@method')...`
            if (preg_match('/\$router->(get|post|put|patch|delete|options|any)\(\s*[\'"]([^\'"]*)[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $trimmed, $rm) === 1) {
                $method = strtoupper($rm[1]);
                $rawPath = $rm[2];
                $handler = $rm[3];

                $prefixes = [];
                $mwList = [];
                foreach ($groupStack as $g) {
                    if ($g['prefix'] !== '') {
                        $prefixes[] = $g['prefix'];
                    }
                    foreach ($g['middleware'] as $m) {
                        $mwList[] = $m;
                    }
                }

                // Inline middleware: ->middleware('Foo') or ->middleware(['Foo', 'Bar'])
                if (preg_match('/->middleware\(\s*(?:\[(.*?)\]|[\'"]([^\'"]+)[\'"])\s*\)/', $trimmed, $im) === 1) {
                    if ($im[2] !== '') {
                        $mwList[] = $im[2];
                    } elseif (preg_match_all("/['\"]([^'\"]+)['\"]/", $im[1], $imList) > 0) {
                        foreach ($imList[1] as $m) {
                            $mwList[] = $m;
                        }
                    }
                }

                $fullPrefix = implode('/', $prefixes);
                $fullPath = '/' . ltrim(($fullPrefix !== '' ? $fullPrefix . '/' : '') . ltrim($rawPath, '/'), '/');
                if ($fullPath !== '/' && str_ends_with($fullPath, '/')) {
                    $fullPath = rtrim($fullPath, '/');
                }

                $mwUnique = array_values(array_unique($mwList));
                $routes[] = [
                    'method' => $method,
                    'path' => $fullPath,
                    'handler' => $handler,
                    'middleware' => empty($mwUnique) ? 'Public' : implode(', ', $mwUnique),
                ];
            }

            $braceDepth += substr_count($trimmed, '{') - substr_count($trimmed, '}');
            while (!empty($groupStack) && $braceDepth < end($groupStack)['depth']) {
                array_pop($groupStack);
            }
        }

        return ['found' => true, 'routes' => $routes];
    }

    /**
     * @param array<string, mixed> $tables
     * @param array<int, mixed> $routes
     */
    private static function generateSkillIndexMd(array $tables, array $routes): string
    {
        $tableCount = count($tables);
        $routeCount = count($routes);
        $tableSummary = $tableCount > 0 ? implode(', ', array_map(static fn (string $t): string => "`{$t}`", array_keys($tables))) : '*(database not connected or no tables yet)*';

        return <<<MD
---
name: padi-php
description: >-
  Auto-generated project context for the Padi PHP REST API Framework covering active
  database tables, API routes, PHP 8.4+ strict typing, ActiveRecord models and migrations,
  JWT auth and RBAC, Mercure realtime SSE, background queues, CLI commands, security
  guardrails, and FrankenPHP worker-mode safety. Use whenever creating or editing
  controllers, models, routes, middleware, jobs, migrations, configs, or `.env` settings.
---

# Padi PHP REST API Skill Context (`.agents/skills/padi-php/`)

> **Auto-generated by Padi CLI** on `php padi serve`, `php padi migrate`, `php padi migrate:rollback`, `php padi generate:crud`, `php padi generate:crud-all`, or `php padi sync:agents` (development mode only).

## Core Rules

1. **Use Built-in Core & Generators First**: Prefer `php padi generate:crud <table>` / `make:*` and `wibiesana/padi-core` helpers (`ActiveRecord`, `ModelQuery`, `Controller`, `Validator`, `Cache`, `Queue`, `Realtime`) over reinventing boilerplate.
2. **Modern PHP 8.4+ Strict Typing**:
   - Start every PHP file (including configs, routes, migrations, CLI `padi`, and tests) with `declare(strict_types=1);`.
   - Declare explicit return types on controller actions, typed class constants (`private const int ...`), and `readonly` on immutable constructor-injected dependencies.
   - Use `#[\Override]` **only** when the parent class actually defines the method (e.g., `beforeSave`, `afterSave`, `beforeDelete` in `ActiveRecord`; `setUp` in PHPUnit `TestCase`).
   - Do **not** convert `'Controller@method'` string route handlers to `[Controller::class, 'method']`, because `Router` accepts `callable|string` and non-static array pairs are not valid `callable` in PHP 8.x.
3. **FrankenPHP Worker-Mode Safety**: Keep controllers stateless, avoid unbounded static caches, clear per-request state via `Application::cleanupRequest()`, and always roll back started transactions on `\Throwable`.
4. **English Repository Conventions**: Keep all comments, docblocks, identifiers, CLI output, error strings, and docs in English.

## Documentation Map

| File | Purpose |
|---|---|
| [tables.md](tables.md) | Active database tables, columns, foreign keys, inverse relations, and ActiveRecord model relations ({$tableCount} tables) |
| [api-list.md](api-list.md) | Registered routes from `app/Routes/api.php`, `'Controller@method'` convention, middleware, and response helpers ({$routeCount} routes) |
| [auth-api.md](auth-api.md) | JWT authentication, password reset, `remember_me` refresh flow, and RBAC helpers/middleware |
| [models-and-migrations.md](models-and-migrations.md) | `ActiveRecord` patterns, `\$hidden`, relations, `batchInsert`/`upsert`, and standardized migrations |
| [realtime-and-queue.md](realtime-and-queue.md) | FrankenPHP Mercure SSE broadcasting and async background jobs (`Queue`) |
| [security-and-worker-mode.md](security-and-worker-mode.md) | Security rules, FrankenPHP worker-mode safety checklist, Docker modes, and production `.env` |

## Snapshot

- **Active Tables ({$tableCount}):** {$tableSummary}
- **Registered Routes ({$routeCount}):** see [api-list.md](api-list.md)

## Project Layout

- `app/Controllers/` — HTTP controllers (`AuthController`, `UserController`, `SiteController`, `PasswordResetController`, demo RBAC/Realtime controllers)
- `app/Models/` — `ActiveRecord` models (`User`, `PasswordReset`)
- `app/Middleware/` — `AuthMiddleware`, `CorsMiddleware`, `RateLimitMiddleware`, `RoleMiddleware`
- `app/Jobs/` — Background queue jobs (`SendEmailJob`, `BroadcastRealtimeJob`)
- `app/Routes/api.php` — API route definitions returning a `Router` instance
- `config/` — `app.php`, `auth.php`, `database.php`, `mail.php`
- `database/migrations/` — Numbered migrations (`001_create_users_table.php`, `002_create_password_resets_table.php`)
- `public/index.php` — HTTP & FrankenPHP worker entrypoint
- `padi` — CLI entrypoint (`php padi <command>`)
- `tests/` — PHPUnit 12 tests (`phpunit.xml`, `tests/TestCase.php`)

## CLI Quick Reference (`php padi`)

| Command | Description | Environment |
|---|---|---|
| `php padi init` | Run interactive setup wizard (`.env`, database, config) | Initial setup |
| `php padi serve` | Start dev server (`--frankenphp` or `--worker` supported) | Dev |
| `php padi serve:frankenphp` | Start FrankenPHP in standard HTTP mode (alias: `frankenphp`) | Dev & Prod |
| `php padi serve:worker` | Start FrankenPHP in worker mode (alias: `frankenphp:worker`) | Dev & Prod |
| `php padi sync:agents` | Regenerate `.agents/skills/padi-php/` context (alias: `agents:sync`, `--force`) | Dev only |
| `php padi make:controller <name>` | Generate a new controller | Dev |
| `php padi make:model <table_name>` | Generate a new model from a database table | Dev |
| `php padi make:migration <name>` | Generate a new migration file | Dev |
| `php padi migrate` | Run pending migrations and refresh `.agents` | Dev & Prod |
| `php padi migrate:rollback` | Rollback the last migration and refresh `.agents` | Dev (careful in Prod) |
| `php padi migrate:status` | Show migration status | Dev & Prod |
| `php padi generate:crud <table_name>` | Generate full CRUD and refresh `.agents` (alias: `g`) | Dev |
| `php padi generate:crud-all` | Generate full CRUD for all tables and refresh `.agents` (alias: `ga`) | Dev |
| `php padi queue:work [queue]` | Process queued jobs (`--once`, `--stop-when-empty`; alias: `queue`) | Dev & Prod |

## Verification Commands

- Lint all PHP files: `Get-ChildItem -Recurse -Filter *.php | Where-Object { \$_.FullName -notmatch '\\\\vendor\\\\' } | ForEach-Object { php -d error_reporting=E_ALL -l \$_.FullName }`
- Lint CLI binary: `php -d error_reporting=E_ALL -l padi`
- Run tests (when dev deps installed): `composer test`

MD;
    }

    /**
     * Statically scan `app/Models/` (including `Base/`) for ActiveRecord relation methods.
     *
     * @return array<string, array{model: string, file: string, relations: array<int, array{method: string, type: string, target: string}>}>
     */
    private static function extractModelRelations(string $modelsDir): array
    {
        if (!is_dir($modelsDir)) {
            return [];
        }

        $relationsByTable = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($modelsDir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $fileInfo) {
            if (!$fileInfo instanceof \SplFileInfo || strtolower($fileInfo->getExtension()) !== 'php') {
                continue;
            }

            $content = file_get_contents($fileInfo->getPathname());
            if ($content === false) {
                continue;
            }

            $className = $fileInfo->getBasename('.php');
            if (preg_match('/\bclass\s+([a-zA-Z_][a-zA-Z0-9_]*)\b/', $content, $cm) === 1) {
                $className = $cm[1];
            }

            $table = '';
            if (preg_match('/protected\s+(?:string\s+)?\$table\s*=\s*[\'"]([^\'"]+)[\'"]/', $content, $tm) === 1) {
                $table = $tm[1];
            }

            $found = [];
            // Match `public function foo(...): ... { ... $this->hasMany(Target::class, ...) ... }`
            if (preg_match_all('/function\s+([a-zA-Z_][a-zA-Z0-9_]*)\s*\([^)]*\)[^{]*\{([^{}]*(?:\{[^{}]*\}[^{}]*)*)\}/s', $content, $matches, PREG_SET_ORDER) > 0) {
                foreach ($matches as $m) {
                    $methodName = $m[1];
                    $body = $m[2];
                    if (preg_match('/\$this->(hasMany|hasOne|belongsTo|belongsToMany)\(\s*([^,\)\s]+)/', $body, $rm) === 1) {
                        $found[] = [
                            'method' => $methodName,
                            'type' => $rm[1],
                            'target' => trim($rm[2], "'\""),
                        ];
                    }
                }
            }

            if (empty($found)) {
                continue;
            }

            $key = $table !== '' ? $table : $className;
            $relative = str_replace('\\', '/', ltrim(substr($fileInfo->getPathname(), strlen($modelsDir)), '/\\'));
            if (!isset($relationsByTable[$key])) {
                $relationsByTable[$key] = [
                    'model' => $className,
                    'file' => "app/Models/{$relative}",
                    'relations' => [],
                ];
            }

            foreach ($found as $rel) {
                $exists = false;
                foreach ($relationsByTable[$key]['relations'] as $existing) {
                    if ($existing['method'] === $rel['method'] && $existing['type'] === $rel['type']) {
                        $exists = true;
                        break;
                    }
                }
                if (!$exists) {
                    $relationsByTable[$key]['relations'][] = $rel;
                }
            }
        }

        ksort($relationsByTable);
        return $relationsByTable;
    }

    /**
     * @param array{connected: bool, driver: string, error: ?string, tables: array<string, array{columns: array<int, array<string, string>>, foreign_keys: array<int, array<string, string>>}>} $info
     * @param array<string, array{model: string, file: string, relations: array<int, array{method: string, type: string, target: string}>}> $modelRelations
     */
    private static function generateTablesMd(array $info, array $modelRelations = []): string
    {
        $md = "# Database Tables & Schema\n\n";
        $md .= "> **Auto-generated by Padi CLI (`php padi sync:agents`).**\n\n";

        if (!$info['connected']) {
            $reason = $info['error'] ?? 'Database connection unavailable';
            $md .= "- **Status:** Not connected (`driver`: `{$info['driver']}`)\n";
            $md .= "- **Note:** Configure `.env` database credentials and run `php padi migrate` or `php padi sync:agents` to populate live table schemas.\n";
            $md .= "- **Details:** `{$reason}`\n";
        } else {
            $tableCount = count($info['tables']);
            $md .= "- **Driver:** `{$info['driver']}`\n";
            $md .= "- **Total Tables:** {$tableCount}\n\n";

            if ($tableCount === 0) {
                $md .= "*No tables found. Run `php padi migrate` to create initial tables.*\n";
            } else {
                // Build inverse foreign key map: ref_table => [ ['table' => ..., 'column' => ..., 'ref_column' => ...] ]
                $referencedBy = [];
                foreach ($info['tables'] as $childTable => $childMeta) {
                    foreach ($childMeta['foreign_keys'] as $fk) {
                        $refTable = $fk['ref_table'];
                        $referencedBy[$refTable][] = [
                            'table' => $childTable,
                            'column' => $fk['column'],
                            'ref_column' => $fk['ref_column'],
                        ];
                    }
                }

                foreach ($info['tables'] as $table => $meta) {
                    $md .= "## `{$table}`\n\n";
                    $md .= "| Column | Type | Nullable | Key | Default | Extra |\n";
                    $md .= "|---|---|---|---|---|---|\n";
                    foreach ($meta['columns'] as $col) {
                        $md .= sprintf(
                            "| `%s` | `%s` | %s | %s | %s | %s |\n",
                            $col['name'],
                            $col['type'],
                            $col['nullable'],
                            $col['key'] !== '' ? "`{$col['key']}`" : '-',
                            $col['default'],
                            $col['extra'] !== '' ? "`{$col['extra']}`" : '-'
                        );
                    }

                    if (!empty($meta['foreign_keys'])) {
                        $md .= "\n**Foreign Keys:**\n";
                        foreach ($meta['foreign_keys'] as $fk) {
                            $md .= "- `{$fk['column']}` -> `{$fk['ref_table']}.{$fk['ref_column']}`\n";
                        }
                    }

                    if (!empty($referencedBy[$table])) {
                        $md .= "\n**Referenced By (Inverse Relations):**\n";
                        foreach ($referencedBy[$table] as $ref) {
                            $md .= "- `{$ref['table']}.{$ref['column']}` -> `{$table}.{$ref['ref_column']}`\n";
                        }
                    }

                    if (!empty($modelRelations[$table]['relations'])) {
                        $md .= "\n**Model Relations (`{$modelRelations[$table]['file']}`):**\n";
                        foreach ($modelRelations[$table]['relations'] as $rel) {
                            $md .= "- `{$rel['method']}()` (`{$rel['type']}` -> `{$rel['target']}`)\n";
                        }
                    }

                    $md .= "\n";
                }
            }
        }

        // Also list any model relations whose table was not in the connected DB output
        $extraModels = array_filter(
            $modelRelations,
            static fn (string $key): bool => !isset($info['tables'][$key]),
            ARRAY_FILTER_USE_KEY
        );
        if (!empty($extraModels)) {
            $md .= "\n## ActiveRecord Model Relations (`app/Models/`)\n\n";
            foreach ($extraModels as $key => $entry) {
                $md .= "### `{$entry['model']}` (`{$key}` — `{$entry['file']}`)\n\n";
                foreach ($entry['relations'] as $rel) {
                    $md .= "- `{$rel['method']}()` (`{$rel['type']}` -> `{$rel['target']}`)\n";
                }
                $md .= "\n";
            }
        }

        return $md;
    }

    /**
     * @param array{found: bool, routes: array<int, array{method: string, path: string, handler: string, middleware: string}>} $info
     */
    private static function generateApiListMd(array $info): string
    {
        $md = <<<MD
# API Routes, Middleware & Response Format

> **Auto-generated by Padi CLI (`php padi sync:agents`).**

All API routes are registered in `app/Routes/api.php`, which instantiates `Wibiesana\Padi\Core\Router`, defines route groups, and returns `\$router`.

## Route Handler Rule

Always use `'Controller@method'` strings (or closures) for route handlers:

```php
\$router->get('/users', 'UserController@index');
\$router->post('/auth/login', 'AuthController@login')->middleware('RateLimitMiddleware');
```

> **Important:** `Router` types handlers as `callable|string`. Do **not** pass `[UserController::class, 'index']` for non-static controller methods—it is not a valid `callable` in PHP 8.x and will trigger a `TypeError`.

## Registered Routes (`app/Routes/api.php`)


MD;

        if (!$info['found'] || empty($info['routes'])) {
            $md .= "*No routes parsed from `app/Routes/api.php`.*\n\n";
        } else {
            $md .= "| Method | Path | Handler | Middleware |\n";
            $md .= "|---|---|---|---|\n";
            foreach ($info['routes'] as $route) {
                $md .= sprintf(
                    "| `%s` | `%s` | `%s` | %s |\n",
                    $route['method'],
                    $route['path'],
                    $route['handler'],
                    $route['middleware']
                );
            }
            $md .= "\n";
        }

        $md .= <<<MD
## Middleware

- `AuthMiddleware`: Reads Bearer token from `\$request->bearerToken()`, verifies via `Auth::verifyToken(\$token)`, and assigns decoded claims to `\$request->user`.
- `RoleMiddleware`: Accepts comma-separated roles (`RoleMiddleware:admin,teacher`). Returns `401` if unauthenticated or `403` if role does not match.
- `RateLimitMiddleware`: Sliding-window limiter backed by `Cache` (Redis or file), keyed with `hash('xxh128', \$ip)`. Configured by `RATE_LIMIT_MAX` and `RATE_LIMIT_WINDOW`.
- `CorsMiddleware`: Kept for backward compatibility; CORS headers are handled in `Application::handleCors()`.

## Controller Return Types & Responses

- Return plain arrays directly for auto-wrapped Router responses (`RESPONSE_FORMAT`: `full`, `simple`, or `raw`).
- Shorthand helpers on `Controller`:
  - `\$this->created(\$data)` — HTTP 201
  - `\$this->noContent()` — HTTP 204 (`null`)
  - `\$this->simple(\$data, 'success', 'CODE', 200)`
  - `\$this->raw(\$data, 200)`
- **Important (`databaseError`)**: `Controller::databaseError()` returns `void` (not `never`). Always add `return null;` after calling `\$this->databaseError(...)` inside a `catch (\PDOException \$e)` block, and ensure the method return type allows `null` (e.g., `mixed`, `?array`, or `null`).

MD;

        return $md;
    }

    private static function generateAuthApiMd(): string
    {
        return <<<MD
# Authentication & RBAC

> **Auto-generated by Padi CLI (`php padi sync:agents`).**

## JWT Authentication

- Configuration lives in `config/auth.php` (`JWT_SECRET`, `JWT_ALGORITHM`, `JWT_EXPIRY`, `JWT_REFRESH_EXPIRATION`).
- **Token generation**: `Auth::generateToken(array \$payload, int \$ttl)`
- **Token verification**: `Auth::verifyToken(string \$token)` (used inside `AuthMiddleware`)
- **Current user ID**: `Auth::userId()` (used automatically by `ActiveRecord` audit fields `created_by` / `updated_by`)
- **Authenticated payload**: `\$this->request->user` (available after `AuthMiddleware`)

### Auth Endpoints (`AuthController` & `PasswordResetController`)

- `POST /auth/register` — Validates username, unique email, confirmed password (uppercase, lowercase, digit, special char), assigns `role = 'user'`, optionally queues `SendEmailJob` if `SEND_WELCOME_EMAIL=true`.
- `POST /auth/login` — Accepts email or username, checks `password_verify()`, enforces `isActive()`, supports `remember_me` (uses typed constant `private const int REMEMBER_ME_TTL = 365 * 24 * 60 * 60;`), and strips `password` and `remember_token` from the `user` object.
- `POST /auth/refresh` — Exchanges `remember_token` for a fresh JWT (`self::REMEMBER_ME_TTL`).
- `POST /auth/logout` — Stateless logout endpoint (extend with token blacklist if needed).
- `GET /auth/me` — Returns `\$this->request->user` (`AuthMiddleware` required).
- `POST /auth/forgot-password` & `POST /auth/reset-password` — Uses `PasswordReset` model with 1-hour expiry (`time() + 3600`). Debug token is only included when `filter_var(Env::get('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN)` is `true` (and `APP_ENV=development` enforces debug off in production via `config/app.php`).

## Role-Based Access Control (RBAC)

Use either route-level middleware or controller helpers (see `ExampleRBACController.php`):

- **Middleware**: `->middleware(['AuthMiddleware', 'RoleMiddleware:admin,teacher'])`
- **Controller helpers** (throw `401` if unauthenticated, `403` if unauthorized):
  - `\$this->requireRole('admin')`
  - `\$this->requireAnyRole(['admin', 'teacher'])`
  - `\$this->hasRole('teacher')` / `\$this->hasAnyRole([...])`
  - `\$this->isAdmin()`
  - `\$this->isOwner((int)\$resourceUserId)` (strict integer comparison)
  - `\$this->requireAdminOrOwner((int)\$resourceUserId)`

MD;
    }

    private static function generateModelsAndMigrationsMd(): string
    {
        return <<<MD
# Models (`ActiveRecord`) & Database Migrations

> **Auto-generated by Padi CLI (`php padi sync:agents`).**

## ActiveRecord Model Conventions

Every model extends `Wibiesana\Padi\Core\ActiveRecord` and declares `declare(strict_types=1);`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Wibiesana\Padi\Core\ActiveRecord;

class Product extends ActiveRecord
{
    protected string \$table = 'products';
    protected string|array \$primaryKey = 'id';
    protected array \$fillable = ['name', 'price', 'status'];
    protected array \$hidden = ['secret_token'];
    protected bool \$useAudit = true;
    protected string \$timestampFormat = 'unix'; // 'unix' or 'datetime'

    #[\Override]
    protected function beforeSave(array &\$data, bool \$insert): bool
    {
        return parent::beforeSave(\$data, \$insert);
    }
}
```

### Key Rules

- **Sensitive fields (`\$hidden`)**: Always list `password`, `remember_token`, API keys, and tokens in `\$hidden`. `ActiveRecord` automatically strips `\$hidden` fields in `find()`, `all()`, `where()`, `paginate()`, and eager-loaded relations (`with()` / `loadRelations()`), and excludes them from `search()`.
- **Password hashing**: Check with `password_get_info(\$data['password'])['algo'] === null` and hash with `PASSWORD_DEFAULT` rather than hardcoding `'\$2y\$'` / `PASSWORD_BCRYPT`.
- **`#[\Override]` accuracy**: Only apply `#[\Override]` to methods that exist on `ActiveRecord` (`beforeSave`, `afterSave`, `beforeDelete`). Do **not** add it to custom methods like `getValidationRules()`.
- **Relations & Eager Loading**:
  - Helpers: `hasMany()`, `hasOne()`, `belongsTo()`, `belongsToMany()`.
  - `loadRelations()` automatically blocks base `ActiveRecord` methods (e.g., `deleteAll`, `clearColumnsCache`) from being invoked as relation names, chunks `IN (...)` queries in batches of 500 IDs, and strips `\$relatedModel->getHidden()` after nested loading.
- **Query & Write Safety**:
  - `paginate()` prefixes condition placeholders with `:where_` so conditions never collide with `:limit` or `:offset`.
  - Write methods (`insertRecord`, `updateRecord`, `updateAll`, `upsert`) guard against empty `\$data` after `filterFillable()` and `beforeSave()`.
  - `batchInsert()` wraps multi-chunk inserts in a worker-mode-safe transaction (only calling `beginTransaction()` when not already in a transaction, and rolling back on any `\Throwable`).
  - Prefer `static::find()` (`ModelQuery`), `findOrFail()`, `filterWhere()`, and `upsert()` for clean, composable queries.
- **Multi-Database Switching**: Set `protected ?string \$connection = 'pgsql';` (or `mysql`, `mariadb`, `sqlite`, `sqlite_memory`). Column metadata caches and `table_count` cache keys are scoped per `{connection}:{table}`.

## Database Migrations

Always standardize migrations using `return new class` with `DatabaseManager::connection()`, `DatabaseManager::getDriver()`, and `match (\$driver)`:

```php
<?php

declare(strict_types=1);

use Wibiesana\Padi\Core\DatabaseManager;

return new class
{
    public function up(): void
    {
        \$db = DatabaseManager::connection();
        \$driver = DatabaseManager::getDriver();

        \$sql = match (\$driver) {
            'sqlite' => 'CREATE TABLE IF NOT EXISTS items (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(255) NOT NULL)',
            'pgsql' => 'CREATE TABLE IF NOT EXISTS items (id SERIAL PRIMARY KEY, name VARCHAR(255) NOT NULL)',
            default => 'CREATE TABLE IF NOT EXISTS items (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        };

        \$db->exec(\$sql);
    }

    public function down(): void
    {
        \$db = DatabaseManager::connection();
        \$db->exec('DROP TABLE IF EXISTS items');
    }
};
```

Manage migrations with:
- `php padi make:migration <name>`
- `php padi migrate`
- `php padi migrate:rollback`
- `php padi migrate:status`

MD;
    }

    private static function generateRealtimeAndQueueMd(): string
    {
        return <<<MD
# Realtime SSE (Mercure) & Background Queues

> **Auto-generated by Padi CLI (`php padi sync:agents`).**

## FrankenPHP Mercure Realtime

Padi integrates with FrankenPHP's built-in Mercure hub via `Wibiesana\Padi\Core\Realtime` (see `ExampleRealtimeController.php`):

- **Public broadcast**: `Realtime::publish('public-chat', \$payload)`
- **Private broadcast**: `Realtime::publish("user-notifications-{\$userId}", \$payload, true)`
- **Targeted groups**: `Realtime::publish('system-alerts', \$payload, true, ['admin', 'moderators'])`
- **Subscriber JWT**: `Realtime::generateSubscriberJwt(\$topics)` and `Realtime::getHubUrl()`
- Always authorize requested topics before issuing a subscriber JWT so users cannot subscribe to another user's private channel.
- In production, always set strong `MERCURE_PUBLISHER_JWT_KEY` and `MERCURE_SUBSCRIBER_JWT_KEY` matching your `Caddyfile`.

## Background Queue Jobs

Queue jobs live in `app/Jobs/` and implement `public function handle(array \$data): void`:

- `App\Jobs\SendEmailJob` — Sends email via `Wibiesana\Padi\Core\Email::send()`.
- `App\Jobs\BroadcastRealtimeJob` — Publishes Mercure events asynchronously off the main HTTP thread (recommended for high-load production).

### Dispatching & Processing

```php
use Wibiesana\Padi\Core\Queue;

Queue::push(\App\Jobs\SendEmailJob::class, [
    'email' => \$user['email'],
    'subject' => 'Welcome',
    'body' => 'Thank you for registering!',
]);
```

Run the worker via CLI:

```bash
php padi queue:work              # Continuous worker
php padi queue:work --once       # Process a single job
php padi queue:work --stop-when-empty
```

### Key Environment Settings

- `QUEUE_DRIVER`: `sync` (default), `database`, or `redis`
- `QUEUE_MAX_ATTEMPTS`: Max retries before marking failed (default `3`)
- `QUEUE_SLEEP`: Polling sleep in seconds (supports decimals like `0.5`)
- `QUEUE_GC_INTERVAL`: `gc_collect_cycles()` interval (default `100` jobs)
- `QUEUE_MAX_JOBS`: Graceful worker exit threshold for supervisor restarts (default `1000`, `0` = unlimited)

MD;
    }

    private static function generateSecurityAndWorkerModeMd(): string
    {
        return <<<MD
# Security & FrankenPHP Worker-Mode Guardrails

> **Auto-generated by Padi CLI (`php padi sync:agents`).**

## Security Rules

- **Boolean env checks**: Always parse `APP_DEBUG` and other boolean flags with `filter_var(Env::get('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN)` instead of `=== 'true'`.
- **Debug isolation**: `config/app.php` forces `app_debug = false` outside `APP_ENV=development`. Never expose stack traces, SQL queries, or debug reset tokens in production.
- **Strict comparisons**: Use strict `===` and `in_array(..., true)`. Cast and guard non-array IDs (e.g., `if (!is_array(\$id) && (int)\$id === 1)` in `User::beforeDelete()`).
- **SQL safety**: Always use prepared statements and `\$this->validateIdentifier()` for dynamic column names. Exclude `\$hidden` fields from search and eager-loaded relations.
- **Fast cache-key hashing**: Prefer `hash('xxh128', ...)` (as in `RateLimitMiddleware`) or `hash('xxh3', ...)` over `md5()` for non-cryptographic cache keys.
- **Trusted proxies**: Configure `TRUSTED_PROXIES` with exact proxy IPs/CIDRs only—never `0.0.0.0/0`.

## FrankenPHP Worker-Mode Safety

In worker mode (`Caddyfile` / `Caddyfile.worker`), the PHP process handles many requests sequentially (`MAX_REQUESTS`, default `500`):

- **No unbounded static state**: Never store request data or growing arrays in static properties. Any static metadata cache must be bounded/TTL-managed and cleared in `ActiveRecord::clearColumnsCache()`.
- **Immutable dependencies**: Mark constructor-injected dependencies `readonly` (e.g., `private readonly User \$model;`). Note: avoid `protected readonly` if subclasses need to reassign the property after `parent::__construct()`.
- **Transactions**: Whenever starting a DB transaction manually (or in `batchInsert()`), guard with `!\$this->db->inTransaction()` and always `rollBack()` inside `catch (\Throwable \$e)` so open transactions never leak to the next request.
- **Per-request cleanup**: `Application::cleanupRequest()` clears superglobals, `Auth::reset()`, query logs, and error history after every request, runs `gc_collect_cycles()` every `GC_INTERVAL` (default `50`), and calls `ActiveRecord::clearColumnsCache()` before graceful restart at `MAX_REQUESTS`.
- **L1 cache bounds**: Keep `CACHE_L1_MAX` (default `1000`) and `CACHE_L1_MAX_MEMORY_MB` (default `64`) configured to prevent memory creep.

## Docker & Deployment

- `Dockerfile` uses multi-stage builds pinned to `dunglas/frankenphp:php8.4` and activates `php.ini-production` in the `production` stage.
- Compose files (`docker-compose.yml`, `docker-compose.standard.yml`, `docker-compose.worker.yml`) omit deprecated top-level `version:` keys.
- Standard mode: `docker compose -f docker-compose.standard.yml up -d` (port `8086`)
- Worker mode: `docker compose -f docker-compose.worker.yml up -d` (port `8087`)

## Production `.env` Checklist

- `APP_ENV=production`, `APP_DEBUG=false`, `DEBUG_SHOW_QUERIES=false`
- `JWT_SECRET` >= 32 random chars (`php -r "echo bin2hex(random_bytes(32));"`)
- `CORS_ALLOWED_ORIGINS` restricted to trusted domains (avoid `*` with credentials)
- `CACHE_DRIVER=redis` for distributed caching and race-free rate limiting
- `COLUMNS_CACHE_TTL=3600` (set `0` only if schema never changes without worker restart)
- `TRUSTED_PROXIES` restricted to your reverse proxy / load balancer IPs
- Strong `MERCURE_PUBLISHER_JWT_KEY` and `MERCURE_SUBSCRIBER_JWT_KEY`
- HTTPS/TLS enabled in production

MD;
    }

    private static function generateDevWorkflowRuleMd(): string
    {
        return <<<MD
---
trigger: always_on
description: Workspace development workflow rule for Padi PHP REST API projects (dev mode vs build/release)
---

# Padi PHP REST API Development Workflow

- **Do not automatically run `docker compose build`, `composer update`, or `release.bat` after editing PHP, config, or route files**, unless the user explicitly asks for it.
- **Do not automatically run destructive database commands** (`php padi migrate:rollback`, `DROP TABLE`, `TRUNCATE`, or broad `DELETE`) without explicit user confirmation.
- **Use lightweight verification during development**:
  - Syntax check edited PHP files with `php -d error_reporting=E_ALL -l <file>`.
  - Run `composer test` only when dev dependencies are installed and relevant.
  - Refresh `.agents/skills/padi-php/` context with `php padi sync:agents` after schema or route changes (it also runs automatically on `serve`, `migrate`, and `generate:crud` in development mode).
- **Only run production builds, Docker rebuilds, or release scripts** when the user explicitly requests a build, deployment, or release.

MD;
    }
}

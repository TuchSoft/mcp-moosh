<?php
/**
 * moosh REST bridge for Moodle.
 *
 * Deploy this single file in the Moodle installation root (next to config.php),
 * or set MOODLE_ROOT to the Moodle root. Configure MOOSH_BRIDGE_API_SECRET and
 * optionally MOOSH_ROOT (the directory containing moosh.php and vendor/).
 */
declare(strict_types=1);

const BRIDGE_VERSION = '1.1.0';
const MOOSH_REPO_DEFAULT = 'https://github.com/tmuras/moosh.git';
const HARDCODED_SECRET = false;

header('Content-Type: application/json; charset=utf-8');

function respond(array $payload, int $status = 200): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function env_required(string $name): string {
    $value = getenv($name);
    if ($value === false || trim($value) === '') {
        respond(['ok' => false, 'error' => "Missing required server configuration: {$name}"], 500);
    }
    return $value;
}

function constant_time_secret_check(string $configured): void {
    $present = '';
    if (isset($_SERVER['HTTP_X_MOOSH_KEY'])) {
        $present = (string) $_SERVER['HTTP_X_MOOSH_KEY'];
    } elseif (isset($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^Bearer\\s+(.+)$/i', (string) $_SERVER['HTTP_AUTHORIZATION'], $m)) {
        $present = (string) $m[1];
    }
    if ($present === '' || !hash_equals($configured, $present)) {
        respond(['ok' => false, 'error' => 'Unauthorized'], 401);
    }
}

function json_input(): array {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        respond(['ok' => false, 'error' => 'POST required'], 405);
    }
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        respond(['ok' => false, 'error' => 'Empty JSON request body'], 400);
    }
    try {
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        respond(['ok' => false, 'error' => 'Invalid JSON: ' . $e->getMessage()], 400);
    }
    if (!is_array($data)) {
        respond(['ok' => false, 'error' => 'JSON object required'], 400);
    }
    return $data;
}

function moodle_root(): string {
    $configured = getenv('MOODLE_ROOT');
    $root = ($configured !== false && trim($configured) !== '') ? $configured : __DIR__;
    $root = realpath($root) ?: '';
    if ($root === '' || !is_file($root . '/config.php')) {
        respond(['ok' => false, 'error' => 'Moodle root not found or config.php missing'], 500);
    }
    return $root;
}

function moosh_candidates(): array {
    $configured = getenv('MOOSH_ROOT');
    $candidates = [];
    if ($configured !== false && trim($configured) !== '') {
        $candidates[] = $configured;
    }
    $install = getenv('MOOSH_INSTALL_DIR');
    if ($install !== false && trim($install) !== '') {
        $candidates[] = $install;
    }
    $candidates[] = __DIR__ . '/moosh';
    $candidates[] = '/opt/moosh';
    $candidates[] = '/usr/share/moosh';
    return array_values(array_unique($candidates));
}

function find_moosh_root(): ?string {
    foreach (moosh_candidates() as $candidate) {
        $dir = realpath($candidate);
        if ($dir && is_file($dir . '/moosh.php') && is_file($dir . '/vendor/autoload.php')) {
            return $dir;
        }
    }
    return null;
}

function moosh_root(): string {
    $dir = find_moosh_root();
    if ($dir !== null) return $dir;
    respond([
        'ok' => false,
        'error' => 'Moosh is not installed on this Moodle server.',
        'code' => 'moosh_missing',
        'hint' => 'Call mode=install_moosh (or use the MCP moosh_install tool) when installation is enabled.'
    ], 503);
}

function command_exists(string $command): bool {
    $path = getenv('PATH') ?: '';
    foreach (explode(PATH_SEPARATOR, $path) as $dir) {
        if ($dir === '') continue;
        $candidate = $dir . DIRECTORY_SEPARATOR . $command;
        if (is_file($candidate) && is_executable($candidate)) return true;
    }
    return false;
}

function run_process(array $argv, ?string $cwd, int $timeout, ?string $stdin = null): array {
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = proc_open($argv, $spec, $pipes, $cwd, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) return ['exit_code' => -1, 'stdout' => '', 'stderr' => 'Unable to start process'];
    if ($stdin !== null) fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $started = microtime(true);
    $timedOut = false;
    while (true) {
        $status = proc_get_status($proc);
        foreach ([1, 2] as $i) {
            $chunk = stream_get_contents($pipes[$i]);
            if ($chunk !== false && $chunk !== '') {
                if ($i === 1) $stdout .= $chunk; else $stderr .= $chunk;
            }
        }
        if (!$status['running']) break;
        if ((microtime(true) - $started) > $timeout) {
            $timedOut = true;
            proc_terminate($proc, 9);
            break;
        }
        usleep(50000);
    }
    foreach ([1, 2] as $i) {
        $chunk = stream_get_contents($pipes[$i]);
        if ($chunk !== false) {
            if ($i === 1) $stdout .= $chunk; else $stderr .= $chunk;
        }
        fclose($pipes[$i]);
    }
    $exitCode = proc_close($proc);
    if ($timedOut) $stderr .= "\nBridge timeout exceeded ({$timeout}s).\n";
    return ['exit_code' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
}

function bridge_status(string $moodleRoot): array {
    $moosh = find_moosh_root();
    $installEnabled = filter_var(getenv('MOOSH_BRIDGE_ENABLE_INSTALL') ?: '0', FILTER_VALIDATE_BOOL);
    $installDir = getenv('MOOSH_INSTALL_DIR');
    if ($installDir === false || trim($installDir) === '') $installDir = '/opt/moosh';
    return [
        'bridge_version' => BRIDGE_VERSION,
        'moodle_root' => $moodleRoot,
        'moosh_installed' => $moosh !== null,
        'moosh_root' => $moosh,
        'install_enabled' => $installEnabled,
        'install_dir' => $installDir,
        'git_available' => command_exists('git'),
        'composer_available' => command_exists('composer') || command_exists('composer.phar'),
    ];
}

function install_moosh(string $moodleRoot, array $request): array {
    if (!filter_var(getenv('MOOSH_BRIDGE_ENABLE_INSTALL') ?: '0', FILTER_VALIDATE_BOOL)) {
        respond(['ok' => false, 'error' => 'Remote moosh installation is disabled. Set MOOSH_BRIDGE_ENABLE_INSTALL=1 to enable it.'], 403);
    }
    if (find_moosh_root() !== null) {
        return ['already_installed' => true, 'status' => bridge_status($moodleRoot)];
    }
    if (!command_exists('git')) respond(['ok' => false, 'error' => 'git is required for automatic moosh installation.'], 500);
    if (!command_exists('composer') && !command_exists('composer.phar')) {
        respond(['ok' => false, 'error' => 'Composer is required for automatic moosh installation. Install Composer or provide composer/composer.phar on PATH.'], 500);
    }

    $repo = $request['repo'] ?? (getenv('MOOSH_REPO') ?: MOOSH_REPO_DEFAULT);
    $branch = $request['branch'] ?? (getenv('MOOSH_BRANCH') ?: 'master');
    $installDir = getenv('MOOSH_INSTALL_DIR');
    if ($installDir === false || trim($installDir) === '') $installDir = '/opt/moosh';
    $installDir = rtrim((string)$installDir, DIRECTORY_SEPARATOR);
    if (!preg_match('#^https://github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:\\.git)?$#', (string)$repo)) {
        respond(['ok' => false, 'error' => 'repo must be an HTTPS GitHub repository URL'], 400);
    }
    if (!preg_match('/^[A-Za-z0-9._-]+$/', (string)$branch)) respond(['ok' => false, 'error' => 'Invalid branch'], 400);
    if ($installDir === '' || $installDir === '/' || $installDir === $moodleRoot) respond(['ok' => false, 'error' => 'Unsafe moosh installation directory'], 400);

    $parent = dirname($installDir);
    if (!is_dir($parent) && !mkdir($parent, 0755, true)) respond(['ok' => false, 'error' => 'Unable to create moosh installation parent directory'], 500);
    if (file_exists($installDir)) respond(['ok' => false, 'error' => 'MOOSH_INSTALL_DIR already exists but does not contain a usable moosh installation.'], 409);

    $timeout = (int)(getenv('MOOSH_INSTALL_TIMEOUT') ?: 900);
    $gitResult = run_process(['git', 'clone', '--depth', '1', '--branch', (string)$branch, (string)$repo, $installDir], $parent, $timeout);
    if ($gitResult['exit_code'] !== 0) {
        @rmdir($installDir);
        respond(['ok' => false, 'error' => 'git clone failed', 'result' => $gitResult], 500);
    }

    $composer = command_exists('composer') ? 'composer' : 'composer.phar';
    $composerArgs = [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist'];
    $composerResult = run_process($composerArgs, $installDir, $timeout);
    if ($composerResult['exit_code'] !== 0 || !is_file($installDir . '/moosh.php') || !is_file($installDir . '/vendor/autoload.php')) {
        respond(['ok' => false, 'error' => 'Composer install failed or moosh installation is incomplete', 'result' => $composerResult], 500);
    }

    $installed = find_moosh_root();
    if ($installed === null) respond(['ok' => false, 'error' => 'Moosh installation completed but the bridge could not locate the installed files'], 500);
    return [
        'installed' => true,
        'moosh_root' => $installed,
        'repo' => $repo,
        'branch' => $branch,
        'composer' => $composerResult,
        'status' => bridge_status($moodleRoot),
    ];
}

function load_moosh_library(string $mooshDir): void {
    static $loaded = false;
    if ($loaded) {
        return;
    }
    require_once $mooshDir . '/vendor/autoload.php';
    require_once $mooshDir . '/includes/functions.php';
    require_once $mooshDir . '/includes/default_options.php';
    $loaded = true;
}

function command_classes(string $mooshDir, string $moodleRoot): array {
    load_moosh_library($mooshDir);
    $version = moosh_moodle_version($moodleRoot);
    $versions = moosh_generate_version_list($version);
    $versions[] = 'Generic';
    $classes = moosh_load_all_commands($mooshDir, $versions);
    $local = home_dir() . DIRECTORY_SEPARATOR . '.moosh';
    if ($local && is_dir($local)) {
        $extra = moosh_load_all_commands($local, $versions);
        if ($extra) {
            $classes = array_merge($classes, $extra);
        }
    }
    return array_values(array_unique($classes));
}

function source_comment(string $source): string {
    $comment = null;
    if (preg_match('/(\/\*\*.*?\*\/)[\s\r\n]*(?:abstract\s+|final\s+)?class\s+\w+/s', $source, $m)) {
        $comment = $m[1];
    } elseif (preg_match('/\/\*\*(.*?)\*\//s', $source, $m)) {
        $comment = $m[0];
    }
    if ($comment === null) return '';
    $body = preg_replace('/^\/\*\*|\*\/$/', '', $comment);
    $lines = preg_split('/\R/', (string)$body);
    $summary = [];
    foreach ($lines as $line) {
        $line = trim(preg_replace('/^\s*\*\s?/', '', $line));
        if ($line === '' || str_starts_with($line, '@')) {
            if ($summary) break;
            continue;
        }
        $summary[] = $line;
    }
    return trim(implode(' ', $summary));
}

function parse_literal_metadata(string $source): array {
    $options = [];
    if (preg_match_all('/\$this->addOption\(\s*\'([^\']+)\'\s*,\s*\'([^\']*)\'(?:\s*,\s*([^\)]+))?\s*\);/', $source, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $spec = $m[1];
            $description = $m[2];
            $defaultExpr = isset($m[3]) ? trim($m[3]) : null;
            $options[] = [
                'spec' => $spec,
                'description' => $description,
                'default_expr' => $defaultExpr,
            ];
        }
    }
    $args = [];
    if (preg_match_all('/\$this->addArgument\(\s*\'([^\']+)\'(?:\s*,\s*([A-Z0-9_]+))?\s*\);/', $source, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $args[] = ['name' => $m[1], 'type' => $m[2] ?? null];
        }
    }
    $parentName = null;
    $group = null;
    if (preg_match("/parent::\\s*__construct\\(\\s*'([^']+)'\\s*,\\s*'([^']+)'\\s*\\)/", $source, $m)) {
        $parentName = $m[1];
        $group = $m[2];
    } elseif (preg_match("/parent::\\s*__construct\\(\\s*'([^']+)'\\s*\\)/", $source, $m)) {
        $parentName = $m[1];
    }
    return ['options' => $options, 'arguments' => $args, 'name' => $parentName, 'group' => $group];
}

function reflect_property(object $object, string $property): mixed {
    try {
        $ref = new ReflectionObject($object);
        while ($ref) {
            if ($ref->hasProperty($property)) {
                $p = $ref->getProperty($property);
                if (!$p->isPublic()) {
                    $p->setAccessible(true);
                }
                return $p->getValue($object);
            }
            $ref = $ref->getParentClass();
        }
    } catch (Throwable $e) {
        return null;
    }
    return null;
}

function to_jsonable_default(mixed $value): mixed {
    if (is_scalar($value) || $value === null) return $value;
    if (is_array($value)) return $value;
    return (string) $value;
}

function normalize_option_spec(string $spec): array {
    $left = $spec;
    $type = null;
    if (strpos($left, '=') !== false) {
        [$left, $type] = explode('=', $left, 2);
    }
    $repeatable = str_ends_with($left, '+');
    $optionalValue = str_ends_with($left, '?');
    $takesValue = str_ends_with($left, ':') || $repeatable || $optionalValue;
    $left = rtrim($left, ':?+');
    $parts = explode('|', $left);
    $short = count($parts) === 2 ? $parts[0] : null;
    $long = count($parts) === 2 ? $parts[1] : $parts[0];
    return [
        'short' => $short,
        'long' => $long,
        'takes_value' => $takesValue,
        'optional_value' => $optionalValue,
        'repeatable' => $repeatable,
        'type' => $type,
        'spec' => $spec,
    ];
}

function instantiate_metadata(string $className): ?object {
    try {
        ob_start();
        $object = new $className();
        ob_end_clean();
        return $object;
    } catch (Throwable $e) {
        if (ob_get_level()) ob_end_clean();
        return null;
    }
}

function inspect_command(string $className): ?array {
    try {
        $ref = new ReflectionClass($className);
        $file = $ref->getFileName();
        if (!$file || !is_readable($file)) return null;
        $source = file_get_contents($file);
        if ($source === false) return null;
        $parsed = parse_literal_metadata($source);
        $object = instantiate_metadata($className);

        $name = $parsed['name'] ?? null;
        $group = $parsed['group'] ?? null;
        $description = source_comment($source);
        $argumentNames = $parsed['arguments'];
        $minArguments = null;
        $maxArguments = null;
        $defaults = [];
        $options = [];

        if ($object) {
            $name = method_exists($object, 'getName') ? $object->getName() : $name;
            $group = reflect_property($object, 'group') ?? $group;
            $argumentNamesProp = reflect_property($object, 'argumentNames');
            if (is_array($argumentNamesProp)) {
                $argumentNames = array_map(static fn($v) => ['name' => (string)$v, 'type' => null], $argumentNamesProp);
            }
            $minArgumentsProp = reflect_property($object, 'minArguments');
            $maxArgumentsProp = reflect_property($object, 'maxArguments');
            if (is_int($minArgumentsProp)) $minArguments = $minArgumentsProp;
            if (is_int($maxArgumentsProp)) $maxArguments = $maxArgumentsProp;
            $defaultsProp = reflect_property($object, 'options');
            if (is_array($defaultsProp)) {
                foreach ($defaultsProp as $long => $default) $defaults[(string)$long] = to_jsonable_default($default);
            }
            $specCollection = reflect_property($object, 'spec');
            if ($specCollection instanceof Traversable) {
                foreach ($specCollection as $option) {
                    $short = reflect_property($option, 'short');
                    $long = reflect_property($option, 'long');
                    $desc = reflect_property($option, 'description');
                    $parameter = reflect_property($option, 'parameter');
                    $type = reflect_property($option, 'type');
                    if ($long !== null) {
                        $synthetic = ($short ? $short . '|' : '') . $long;
                        $parameterString = is_string($parameter) ? $parameter : '';
                        if ($parameterString !== '') $synthetic .= $parameterString;
                        $item = normalize_option_spec($synthetic);
                        $item['description'] = is_string($desc) ? $desc : '';
                        if ($type !== null) $item['type'] = is_string($type) ? $type : $item['type'];
                        if (array_key_exists($item['long'], $defaults)) $item['default'] = $defaults[$item['long']];
                        else $item['default'] = null;
                        $options[$item['long']] = $item;
                    }
                }
            }
        }

        foreach ($parsed['options'] as $raw) {
            $item = normalize_option_spec($raw['spec']);
            $item['description'] = $raw['description'];
            $item['default'] = array_key_exists($item['long'], $defaults) ? $defaults[$item['long']] : null;
            $options[$item['long']] = array_merge($options[$item['long']] ?? [], $item);
        }

        if (!$name) return null;
        return [
            'name' => (string)$name,
            'group' => $group ? (string)$group : 'system',
            'description' => $description,
            'class' => $className,
            'file' => $file,
            'min_arguments' => $minArguments ?? count($argumentNames),
            'max_arguments' => $maxArguments ?? count($argumentNames),
            'arguments' => array_values($argumentNames),
            'options' => array_values($options),
            'bootstrap_level' => $object ? reflect_property($object, 'BOOTSTRAP_FULL') : null,
            'parse_arguments' => $object ? (bool)$object->parseArguments() : true,
        ];
    } catch (Throwable $e) {
        return null;
    }
}

function build_schema(string $mooshDir, string $moodleRoot): array {
    $commands = [];
    foreach (command_classes($mooshDir, $moodleRoot) as $className) {
        $meta = inspect_command($className);
        if ($meta) $commands[] = $meta;
    }
    usort($commands, static fn($a, $b) => strcmp($a['name'], $b['name']));
    return [
        'bridge_version' => BRIDGE_VERSION,
        'moosh_root' => $mooshDir,
        'moodle_root' => $moodleRoot,
        'commands' => $commands,
    ];
}

function execute_moosh(string $mooshDir, string $moodleRoot, array $request): array {
    $command = $request['command'] ?? null;
    if (!is_string($command) || $command === '') {
        respond(['ok' => false, 'error' => 'command is required'], 400);
    }
    if (!preg_match('/^[a-zA-Z0-9._:-]+$/', $command)) {
        respond(['ok' => false, 'error' => 'Invalid command name'], 400);
    }

    $args = $request['args'] ?? [];
    $options = $request['options'] ?? [];
    $global = $request['global_options'] ?? [];
    if (!is_array($args) || !is_array($options) || !is_array($global)) {
        respond(['ok' => false, 'error' => 'args, options and global_options must be JSON objects/arrays as documented'], 400);
    }

    $argv = [PHP_BINARY, $mooshDir . '/moosh.php', '-p', $moodleRoot, '-n'];
    if (!empty($global['verbose'])) $argv[] = '--verbose';
    if (!empty($global['performance'])) $argv[] = '--performance';
    if (!empty($global['no_login'])) $argv[] = '--no-login';
    if (isset($global['user']) && $global['user'] !== '' && $global['user'] !== null) {
        $argv[] = '--user=' . (string)$global['user'];
    }
    if (isset($global['config_overrides'])) {
        $overrides = $global['config_overrides'];
        if (!is_array($overrides)) respond(['ok' => false, 'error' => 'global_options.config_overrides must be an object'], 400);
        foreach ($overrides as $key => $value) {
            if (!preg_match('/^[A-Za-z0-9_.-]+$/', (string)$key)) respond(['ok' => false, 'error' => 'Invalid config override name'], 400);
            $argv[] = '-o';
            $argv[] = (string)$key . '=' . (string)$value;
        }
    }
    $argv[] = $command;

    foreach ($options as $long => $value) {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', (string)$long)) respond(['ok' => false, 'error' => 'Invalid option name'], 400);
        if (is_bool($value)) {
            if ($value) $argv[] = '--' . $long;
            continue;
        }
        if (is_array($value)) {
            foreach ($value as $one) $argv[] = '--' . $long . '=' . (string)$one;
        } elseif ($value !== null) {
            $argv[] = '--' . $long . '=' . (string)$value;
        }
    }

    foreach ($args as $arg) {
        if (is_array($arg) || is_object($arg)) respond(['ok' => false, 'error' => 'Command arguments must be scalar values'], 400);
        $argv[] = (string)$arg;
    }

    $timeout = (int)(getenv('MOOSH_BRIDGE_TIMEOUT') ?: 300);
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = proc_open($argv, $spec, $pipes, $moodleRoot, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) respond(['ok' => false, 'error' => 'Unable to start moosh process'], 500);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $started = microtime(true);
    while (true) {
        $status = proc_get_status($proc);
        foreach ([1, 2] as $i) {
            $chunk = stream_get_contents($pipes[$i]);
            if ($chunk !== false && $chunk !== '') {
                if ($i === 1) $stdout .= $chunk; else $stderr .= $chunk;
            }
        }
        if (!$status['running']) break;
        if ((microtime(true) - $started) > $timeout) {
            proc_terminate($proc, 9);
            $stderr .= "\nBridge timeout exceeded ({$timeout}s).\n";
            break;
        }
        usleep(50000);
    }
    foreach ([1, 2] as $i) {
        $chunk = stream_get_contents($pipes[$i]);
        if ($chunk !== false) {
            if ($i === 1) $stdout .= $chunk; else $stderr .= $chunk;
        }
        fclose($pipes[$i]);
    }
    $exitCode = proc_close($proc);
    return [
        'exit_code' => $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'command' => $command,
        'duration_ms' => (int)round((microtime(true) - $started) * 1000),
    ];
}

if (getenv('MOOSH_BRIDGE_LIBRARY_MODE') !== '1') {
    $secret = HARDCODED_SECRET ?? env_required('MOOSH_BRIDGE_API_SECRET');
    constant_time_secret_check($secret);
    $request = json_input();
    $root = moodle_root();
    $mode = $request['mode'] ?? null;
    if ($mode === 'status') {
        respond(['ok' => true, 'status' => bridge_status($root)]);
    }
    if ($mode === 'install_moosh') {
        respond(['ok' => true, 'result' => install_moosh($root, $request)]);
    }
    $mooshDir = moosh_root();
    if ($mode === 'schema') {
        respond(['ok' => true, 'schema' => build_schema($mooshDir, $root)]);
    }
    if ($mode === 'execute') {
        $result = execute_moosh($mooshDir, $root, $request);
        respond(['ok' => $result['exit_code'] === 0, 'result' => $result]);
    }
    respond(['ok' => false, 'error' => 'mode must be status, install_moosh, schema or execute'], 400);
}

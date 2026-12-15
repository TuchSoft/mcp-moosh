<?php
declare(strict_types=1);

putenv('MOOSH_BRIDGE_LIBRARY_MODE=1');
putenv('MOOSH_BRIDGE_ENABLE_INSTALL=0');
putenv('MOOSH_INSTALL_DIR=/tmp/moosh-test-install');
require dirname(__DIR__) . '/mcpbridge.php';

function assert_true(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function assert_same(mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\nexpected: " . var_export($expected, true) . "\nactual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

assert_same('https://github.com/tmuras/moosh.git', MOOSH_REPO_DEFAULT, 'default repository is stable');

$normalized = normalize_option_spec('v|verbose');
assert_same('v', $normalized['short'], 'short option parsed');
assert_same('verbose', $normalized['long'], 'long option parsed');
assert_same(false, $normalized['takes_value'], 'flag does not take a value');

$withValue = normalize_option_spec('e|email:');
assert_same(true, $withValue['takes_value'], 'value option parsed');
assert_same(false, $withValue['repeatable'], 'single value option is not repeatable');

$repeatable = normalize_option_spec('tag+');
assert_same(true, $repeatable['takes_value'], 'repeatable option takes values');
assert_same(true, $repeatable['repeatable'], 'repeatable flag detected');

$tmp = sys_get_temp_dir() . '/moosh-bridge-' . bin2hex(random_bytes(4));
mkdir($tmp, 0755, true);
file_put_contents($tmp . '/config.php', "<?php\n");
putenv('MOODLE_ROOT=' . $tmp);

putenv('MOOSH_ROOT=' . $tmp . '/missing');
assert_same(null, find_moosh_root(), 'missing moosh is reported');

$source = <<<'PHP'
<?php
/**
 * Example command description.
 */
class ExampleCommand {
    public function __construct() {
        parent::__construct('example', 'user');
        $this->addOption('v|verbose', 'Show details');
        $this->addArgument('username');
    }
}
PHP;

$meta = parse_literal_metadata($source);
assert_same('example', $meta['name'], 'command name metadata parsed');
assert_same('user', $meta['group'], 'group metadata parsed');
assert_same('username', $meta['arguments'][0]['name'], 'argument metadata parsed');
assert_same('v|verbose', $meta['options'][0]['spec'], 'option metadata parsed');
assert_true(str_contains(source_comment($source), 'Example command description.'), 'description parsed');

$proc = run_process([PHP_BINARY, '-r', 'fwrite(STDOUT, "out"); fwrite(STDERR, "err");'], null, 10);
assert_same(0, $proc['exit_code'], 'process exits successfully');
assert_same('out', $proc['stdout'], 'stdout captured');
assert_same('err', $proc['stderr'], 'stderr captured');

putenv('MOOSH_BRIDGE_ENABLE_INSTALL=0');

echo "PASS: bridge unit tests\n";

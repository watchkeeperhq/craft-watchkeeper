<?php

declare(strict_types=1);

const ADAPTERS_DIRECTORY = __DIR__ . '/../src/adapters';

const FRAMEWORK_NAME = '/^\\\\?(craft|yii)(\\\\|$)/i';

const RUNTIME_FUNCTIONS = [
    'getenv', 'putenv', 'get_cfg_var', 'ini_get', 'ini_get_all', 'ini_set', 'ini_alter', 'ini_restore', 'set_time_limit',
    'phpversion', 'php_uname', 'php_sapi_name', 'php_ini_loaded_file', 'php_ini_scanned_files', 'zend_version',
    'extension_loaded', 'get_loaded_extensions', 'get_extension_funcs', 'memory_get_usage', 'memory_get_peak_usage',
    'sys_get_temp_dir', 'gethostname', 'getmypid', 'getmyuid', 'get_current_user', 'apache_getenv',
];

const RUNTIME_FUNCTION_PREFIXES = ['opcache_', 'posix_'];

const RUNTIME_CONSTANTS = [
    'PHP_VERSION', 'PHP_MAJOR_VERSION', 'PHP_MINOR_VERSION', 'PHP_RELEASE_VERSION', 'PHP_VERSION_ID', 'PHP_EXTRA_VERSION',
    'PHP_OS', 'PHP_OS_FAMILY', 'PHP_SAPI', 'PHP_BINARY', 'PHP_BINDIR', 'PHP_LIBDIR', 'PHP_EXTENSION_DIR',
    'PHP_CONFIG_FILE_PATH', 'PHP_CONFIG_FILE_SCAN_DIR', 'DEFAULT_INCLUDE_PATH', 'PEAR_INSTALL_DIR', 'PEAR_EXTENSION_DIR',
];

const RUNTIME_VARIABLES = ['$_ENV', '$_SERVER', '$GLOBALS'];

const DYNAMIC_FUNCTIONS = [
    'class_exists', 'interface_exists', 'trait_exists', 'enum_exists', 'function_exists', 'is_a', 'is_subclass_of',
    'method_exists', 'property_exists', 'constant', 'defined', 'call_user_func', 'call_user_func_array',
    'get_class_methods', 'class_implements', 'forward_static_call', 'forward_static_call_array',
];

/*
 * Craft finds these by convention and requires them to extend its base classes; they may name
 * that base class and nothing else from Craft. The keygen command must read the key from the environment.
 * Craft's createSettingsModel() must return a craft\base\Model, so the settings model extends it.
 * Craft's queue runs only jobs that implement its job interface, so the push job extends craft\queue\BaseJob.
 */
const ENTRY_POINT_ALLOWANCES = [
    'Plugin.php' => ['craft\base\Plugin'],
    'models/Settings.php' => ['craft\base\Model'],
    'console/controllers/KeygenController.php' => ['craft\console\Controller', '$_SERVER', 'getenv'],
    'console/controllers/PreviewController.php' => ['craft\console\Controller'],
    'console/controllers/StatusController.php' => ['craft\console\Controller'],
    'console/controllers/PushController.php' => ['craft\console\Controller'],
    'jobs/PushJob.php' => ['craft\queue\BaseJob'],
];

/**
 * @return list<string>
 */
function sourceFiles(): array
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src', FilesystemIterator::SKIP_DOTS));
    $paths = [];

    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $paths[] = (string) $file->getRealPath();
        }
    }

    sort($paths);

    return $paths;
}

function relativeSourcePath(string $path): string
{
    return substr($path, strlen((string) realpath(__DIR__ . '/../src')) + 1);
}

/**
 * @return list<string>
 */
function forbiddenReferences(string $code): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($code),
        fn (PhpToken $token): bool => ! $token->isIgnorable(),
    ));
    $references = [];

    foreach ($tokens as $index => $token) {
        $reference = forbiddenReference($token, $tokens[$index - 1] ?? null, $tokens[$index + 1] ?? null);

        if ($reference !== null) {
            $references[] = $reference;
        }
    }

    return $references;
}

function forbiddenReference(PhpToken $token, ?PhpToken $previous, ?PhpToken $next): ?string
{
    if ($token->is(T_VARIABLE)) {
        return forbiddenVariable($token, $previous, $next);
    }

    if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
        $value = $token->is(T_CONSTANT_ENCAPSED_STRING) ? substr($token->text, 1, -1) : $token->text;
        $value = str_replace('\\\\', '\\', $value);

        return isForbiddenName($value) ? $token->text : null;
    }

    if (! $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
        return null;
    }

    $isMemberOrDeclaration = $previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST]) ?? false;
    $isNamedArgument = $next?->text === ':';

    if ($token->is(T_STRING) && ($isMemberOrDeclaration || $isNamedArgument)) {
        return null;
    }

    $name = $token->text . ($next?->is(T_NS_SEPARATOR) ? '\\' : '');

    return isForbiddenName($name) || in_array(ltrim($name, '\\'), RUNTIME_CONSTANTS, true) ? ltrim($name, '\\') : null;
}

function forbiddenVariable(PhpToken $token, ?PhpToken $previous, ?PhpToken $next): ?string
{
    if (in_array($token->text, RUNTIME_VARIABLES, true)) {
        return $token->text;
    }

    if ($previous?->is(T_NEW) ?? false) {
        return "new {$token->text}";
    }

    return ($next?->is(T_DOUBLE_COLON) ?? false) ? "{$token->text}::" : null;
}

function isForbiddenName(string $name): bool
{
    $function = strtolower(ltrim($name, '\\'));

    if (preg_match(FRAMEWORK_NAME, $name) === 1 || in_array($function, [...RUNTIME_FUNCTIONS, ...DYNAMIC_FUNCTIONS], true)) {
        return true;
    }

    foreach (RUNTIME_FUNCTION_PREFIXES as $prefix) {
        if (str_starts_with($function, $prefix)) {
            return true;
        }
    }

    return false;
}

it('keeps Craft, PHP runtime and environment reads inside the adapters (CAP-3, AD-5)', function() {
    $adapters = (string) realpath(ADAPTERS_DIRECTORY);
    $violations = [];

    foreach (sourceFiles() as $path) {
        if (str_starts_with($path, $adapters . DIRECTORY_SEPARATOR)) {
            continue;
        }

        $allowed = ENTRY_POINT_ALLOWANCES[relativeSourcePath($path)] ?? [];
        $unexpected = array_values(array_diff(forbiddenReferences((string) file_get_contents($path)), $allowed));

        if ($unexpected !== []) {
            $violations[relativeSourcePath($path)] = $unexpected;
        }
    }

    expect($violations)->toBe([]);
});

it('detects a forbidden reference however it is written', function(string $code, array $expected) {
    expect(forbiddenReferences("<?php {$code}"))->toBe($expected);
})->with([
    'use statement' => ['use craft\helpers\App;', ['craft\helpers\App']],
    'use statement in another case' => ['use CRAFT\Helpers\App;', ['CRAFT\Helpers\App']],
    'group use of craft' => ['use craft\{helpers\App, base\Model};', ['craft\\']],
    'group use of yii' => ['use yii\{base\Model};', ['yii\\']],
    'fully qualified static access' => ['$a = \Craft::$app;', ['Craft']],
    'lowercase static access' => ['$a = \craft::$app;', ['craft']],
    'imported class' => ['use Craft; $a = Craft::$app;', ['Craft', 'Craft']],
    'yii class constant' => ['$b = \yii\base\Model::class;', ['yii\base\Model']],
    'yii facade' => ['Yii::t("a", "b");', ['Yii']],
    'qualified name in code' => ['new craft\db\Query();', ['craft\db\Query']],
    'class name in a string' => ["\$c = 'Craft';", ["'Craft'"]],
    'namespaced class in a single-quoted string' => ["\$c = 'craft\\\\helpers\\\\App';", ["'craft\\\\helpers\\\\App'"]],
    'namespaced class in a double-quoted string' => ['$c = "\\\\yii\\\\base\\\\Model";', ['"\\\\yii\\\\base\\\\Model"']],
    'class name inside an interpolated string' => ['$c = "craft\\\\{$x}";', ['craft\\\\']],
    'class_exists' => ["class_exists(\$name);", ['class_exists']],
    'call_user_func' => ["call_user_func(\$callable);", ['call_user_func']],
    'dynamic new' => ['new $class();', ['new $class']],
    'dynamic static call' => ['$class::create();', ['$class::']],
    'getenv' => ["getenv('X');", ['getenv']],
    'getenv in another case' => ["\\GETENV('X');", ['GETENV']],
    'getenv as a callable string' => ["array_map('getenv', \$names);", ["'getenv'"]],
    'getenv as a first-class callable' => ['$f = getenv(...);', ['getenv']],
    'env superglobal' => ["\$a = \$_ENV['X'];", ['$_ENV']],
    'server superglobal' => ["\$a = \$_SERVER['X'];", ['$_SERVER']],
    'globals' => ["\$a = \$GLOBALS['_SERVER'];", ['$GLOBALS']],
    'get_cfg_var' => ["get_cfg_var('memory_limit');", ['get_cfg_var']],
    'ini_get' => ["ini_get('x');", ['ini_get']],
    'opcache function' => ['opcache_get_configuration();', ['opcache_get_configuration']],
    'PHP_OS' => ['$os = PHP_OS;', ['PHP_OS']],
    'PHP_VERSION fully qualified' => ['$v = \PHP_VERSION;', ['PHP_VERSION']],
]);

it('ignores names that only look like forbidden references', function(string $code) {
    expect(forbiddenReferences("<?php {$code}"))->toBe([]);
})->with([
    'method call' => ['$this->craft();'],
    'property' => ['$this->craft;'],
    'nullsafe property' => ['$this?->craft;'],
    'static member' => ['Foo::craft();'],
    'named argument' => ['f(craft: 1);'],
    'method declaration' => ['class A { function craft() {} }'],
    'constant declaration' => ['class A { const YII = 1; }'],
    'string that merely contains the word' => ["\$a = ':craft';"],
    'class whose name starts with the word' => ['new CraftAdapter();'],
    'variable call' => ['$probe();'],
]);

it('finds the builder and the adapters among the scanned files', function() {
    expect(array_map(relativeSourcePath(...), sourceFiles()))
        ->toContain('services/ReportBuilder.php', 'adapters/RuntimeCraftAdapter.php')
    ;
});

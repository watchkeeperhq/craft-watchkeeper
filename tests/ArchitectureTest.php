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
 * Craft's dashboard shows only widgets that extend its base widget, so the status widget extends craft\base\Widget.
 * The onboarding controller extends Craft's web controller and returns its responses; the asset bundle extends Craft's
 * and depends on the control panel's own bundle.
 */
const ENTRY_POINT_ALLOWANCES = [
    'Plugin.php' => ['craft\base\Plugin'],
    'models/Settings.php' => ['craft\base\Model'],
    'controllers/OnboardingController.php' => ['craft\web\Controller', 'yii\web\Response', 'yii\web\ServerErrorHttpException'],
    'assets/OnboardingAsset.php' => ['craft\web\AssetBundle', 'craft\web\assets\cp\CpAsset'],
    'console/controllers/KeygenController.php' => ['craft\console\Controller', '$_SERVER', 'getenv'],
    'console/controllers/PreviewController.php' => ['craft\console\Controller'],
    'console/controllers/StatusController.php' => ['craft\console\Controller'],
    'console/controllers/PushController.php' => ['craft\console\Controller'],
    'jobs/PushJob.php' => ['craft\queue\BaseJob'],
    'widgets/StatusWidget.php' => ['craft\base\Widget'],
];

/**
 * @return list<PhpToken>
 */
function significantTokens(string $code): array
{
    return array_values(array_filter(
        PhpToken::tokenize($code),
        fn (PhpToken $token): bool => ! $token->isIgnorable(),
    ));
}

/**
 * @return list<string>
 */
function sourceFiles(): array
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src', FilesystemIterator::SKIP_DOTS));
    $paths = [];

    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php' && ! str_contains($file->getPathname(), '/src/translations/')) {
            $paths[] = (string) $file->getRealPath();
        }
    }

    sort($paths);

    return $paths;
}

/**
 * Tokens in a translation file other than the declaration and one returned array of string pairs.
 *
 * @return list<string>
 */
function translationFileViolations(string $code): array
{
    $allowed = [T_OPEN_TAG, T_DECLARE, T_STRING, T_LNUMBER, T_RETURN, T_CONSTANT_ENCAPSED_STRING, T_DOUBLE_ARROW, T_COMMENT, T_WHITESPACE];
    $violations = [];

    foreach (PhpToken::tokenize($code) as $token) {
        $isPunctuation = in_array($token->text, ['(', ')', '=', ';', '[', ']', ','], true);

        if (! $isPunctuation && ! $token->is($allowed)) {
            $violations[] = $token->text;
        }

        if ($token->is(T_STRING) && ! in_array($token->text, ['strict_types'], true)) {
            $violations[] = $token->text;
        }
    }

    return $violations;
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
    $tokens = significantTokens($code);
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

it('keeps translation files to data: one returned array of strings, scanned apart from the code', function() {
    $files = glob(__DIR__ . '/../src/translations/*/*.php') ?: [];

    expect($files)->not->toBe([]);

    foreach ($files as $file) {
        expect(translationFileViolations((string) file_get_contents($file)))->toBe([]);
    }
});

it('finds code in a translation file', function(string $code) {
    expect(translationFileViolations("<?php return [{$code}];"))->not->toBe([]);
})->with(['exec("x")', "'a' => \$b", "'a' => 'b' . 'c'", "'a' => B::C"]);

it('finds the builder and the adapters among the scanned files', function() {
    expect(array_map(relativeSourcePath(...), sourceFiles()))
        ->toContain('services/ReportBuilder.php', 'adapters/RuntimeCraftAdapter.php')
    ;
});

const FORBIDDEN_FUNCTIONS = [
    'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'create_function', 'unserialize', 'dl',
    'file_put_contents', 'fwrite', 'fputs', 'fputcsv', 'ftruncate', 'unlink', 'rename', 'mkdir', 'rmdir', 'touch', 'copy',
    'chmod', 'chown', 'chgrp', 'lchown', 'lchgrp', 'symlink', 'link', 'tempnam', 'tmpfile', 'move_uploaded_file', 'error_log',
    'mail', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_socket_server',
];

const FORBIDDEN_FUNCTION_PREFIXES = ['pcntl_', 'curl_', 'socket_', 'ftp_'];

const FORBIDDEN_CLASSES = ['filehelper', 'basefilehelper', 'splfileobject', 'spltempfileobject', 'ziparchive', 'phar', 'phardata'];

const READ_ONLY_FOPEN_MODES = ["'r'", "'rb'", '"r"', '"rb"'];

const WRITE_METHOD_PREFIXES = ['save', 'delete', 'set', 'remove', 'insert', 'upsert', 'batchinsert', 'truncate', 'drop', 'execute', 'flush'];

const WRITE_METHODS = [
    'createcommand', 'createtable', 'update', 'updateall', 'updateallcounters', 'updateattributes', 'updatecounters',
    'processconfigchanges', 'applyexternalchanges', 'applyconfigchanges', 'regenerateexternalconfig', 'rebuild',
    'installplugin', 'uninstallplugin', 'enableplugin', 'disableplugin', 'switchedition',
    'writetofile', 'writefile', 'writefilefromstream', 'renamefile', 'copyfile', 'createdirectory', 'deletedirectory', 'deletefile',
];

// The agent's own settings reader and the variable Craft's settings template expects start with "set" but write nothing.
const NOT_WRITE_METHODS = ['settings', 'settingshtml'];

const URL_RULE_NAMES = [
    'urlmanager', 'geturlmanager', 'urlrule', 'registerurlrulesevent', 'event_register_cp_url_rules', 'event_register_site_url_rules',
    'registerurlrules', 'addrules', 'cpurlrules', 'siteurlrules', 'urlrules', 'hascpsection', 'hascpsettings', 'controllermap',
    'controllernamespace',
];

const DEPENDENCY_ALLOWLIST = ['php', 'ext-sodium', 'craftcms/cms', 'psr/clock', 'watchkeeperhq/watchkeeper-protocol'];

/*
 * AD-4's side effects: the push state and gate adapters write the agent's own cache entries.
 * The settings model filters what Craft assigns to it in memory; Craft's own plugin-settings save stores it.
 * The settings page is Craft's own plugin settings screen, not a URL rule the plugin registers.
 */
const READ_ONLY_ALLOWANCES = [
    'adapters/CachePushGateStore.php' => ['->set', '->delete'],
    'adapters/CachePushStateWriter.php' => ['->set'],
    'models/Settings.php' => ['::setAttributes'],
    'Plugin.php' => ['url rule: hasCpSettings'],
];

/*
 * AD-5's only web controller: control panel only, never anonymous, admins only even where allowAdminChanges is false,
 * POST only, and exactly these actions.
 */
const WEB_CONTROLLERS = [
    'controllers/OnboardingController.php' => ['actionGenerateKey', 'actionTestConnection', 'actionSendReport'],
];

const WEB_CONTROLLER_GUARDS = [
    '$allowAnonymous = self :: ALLOW_ANONYMOUS_NEVER ;',
    '$this -> requireCpRequest ( ) ;',
    '$this -> requireAdmin ( false ) ;',
    '$this -> requirePostRequest ( ) ;',
    '$this -> requireAcceptsJson ( ) ;',
];

/**
 * @return list<string>
 */
function readOnlyViolations(string $code): array
{
    $tokens = significantTokens($code);
    $violations = [];
    $insideBackticks = false;

    foreach ($tokens as $index => $token) {
        if ($token->text === '`') {
            $insideBackticks = ! $insideBackticks;

            if ($insideBackticks) {
                $violations[] = 'backticks';
            }

            continue;
        }

        $violation = readOnlyViolation($tokens, $index);

        if ($violation !== null) {
            $violations[] = $violation;
        }
    }

    return $violations;
}

/**
 * @param list<PhpToken> $tokens
 */
function readOnlyViolation(array $tokens, int $index): ?string
{
    $token = $tokens[$index];
    $previous = $tokens[$index - 1] ?? null;
    $next = $tokens[$index + 1] ?? null;

    if ($token->is(T_EVAL)) {
        return 'eval';
    }

    if ($token->is([T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE])) {
        return includesLiteralPath($tokens, $index) ? null : strtolower($token->text) . ' of a non-literal path';
    }

    $name = identifierName($token);

    if ($name === null) {
        return null;
    }

    if (in_array(strtolower(lastSegment($name)), URL_RULE_NAMES, true)) {
        return 'url rule: ' . lastSegment($name);
    }

    if ($token->is(T_STRING) && ($previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) ?? false)) {
        return writeMethodCall($tokens, $index);
    }

    if ($token->is([T_CONSTANT_ENCAPSED_STRING]) && isWriteMethod($name)) {
        return "'{$name}'";
    }

    if ($token->is(T_STRING) && $next?->text === ':') {
        return null;
    }

    return forbiddenFunctionOrClass($tokens, $index, $name);
}

function identifierName(PhpToken $token): ?string
{
    if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
        return str_replace('\\\\', '\\', substr($token->text, 1, -1));
    }

    if ($token->is(T_VARIABLE)) {
        return substr($token->text, 1);
    }

    return $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) ? $token->text : null;
}

function lastSegment(string $name): string
{
    $segments = explode('\\', $name);

    return end($segments);
}

/**
 * @param list<PhpToken> $tokens
 */
function writeMethodCall(array $tokens, int $index): ?string
{
    $operator = $tokens[$index - 1];
    $receiver = $tokens[$index - 2] ?? null;
    $isOwnStaticMethod = $operator->is(T_DOUBLE_COLON) && in_array(strtolower((string) $receiver?->text), ['self', 'static'], true);

    if ($isOwnStaticMethod || ($tokens[$index + 1] ?? null)?->text !== '(' || ! isWriteMethod($tokens[$index]->text) || isHeaderWrite($tokens, $index)) {
        return null;
    }

    return ($operator->is(T_DOUBLE_COLON) ? '::' : '->') . $tokens[$index]->text;
}

/**
 * A response or request header set straight on getHeaders(), which AD-5 exempts because it persists nothing.
 *
 * @param list<PhpToken> $tokens
 */
function isHeaderWrite(array $tokens, int $index): bool
{
    $receiver = array_map(fn (PhpToken $token): string => $token->text, array_slice($tokens, max(0, $index - 5), 5));

    return strtolower($tokens[$index]->text) === 'set' && array_map(strtolower(...), array_slice($receiver, 1)) === ['getheaders', '(', ')', '->'] && $receiver[0] === '->';
}

function isWriteMethod(string $name): bool
{
    $method = strtolower($name);

    if (preg_match('/^[a-z_][a-z0-9_]*$/', $method) !== 1 || in_array($method, NOT_WRITE_METHODS, true)) {
        return false;
    }

    if (in_array($method, WRITE_METHODS, true)) {
        return true;
    }

    foreach (WRITE_METHOD_PREFIXES as $prefix) {
        if (str_starts_with($method, $prefix)) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<PhpToken> $tokens
 */
function forbiddenFunctionOrClass(array $tokens, int $index, string $name): ?string
{
    $token = $tokens[$index];
    $previous = $tokens[$index - 1] ?? null;

    if ($token->is(T_STRING) && ($previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST]) ?? false)) {
        return null;
    }

    $function = strtolower(ltrim($name, '\\'));

    if (in_array(strtolower(lastSegment($name)), FORBIDDEN_CLASSES, true)) {
        return lastSegment($name);
    }

    if (in_array($function, FORBIDDEN_FUNCTIONS, true)) {
        return $function;
    }

    foreach (FORBIDDEN_FUNCTION_PREFIXES as $prefix) {
        if (str_starts_with($function, $prefix)) {
            return $function;
        }
    }

    if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
        return in_array($function, ['assert', 'fopen'], true) ? $function : null;
    }

    if ($function === 'assert') {
        return isStringArgument(callArgument($tokens, $index, 0)) ? 'assert with a string' : null;
    }

    if ($function === 'fopen') {
        $mode = callArgument($tokens, $index, 1);

        return count($mode) === 1 && in_array($mode[0]->text, READ_ONLY_FOPEN_MODES, true) ? null : 'fopen with a write or unknown mode';
    }

    return null;
}

/**
 * The tokens of one argument of the call that starts at $index, or all remaining tokens when the call is not a plain call.
 *
 * @param list<PhpToken> $tokens
 * @return list<PhpToken>
 */
function callArgument(array $tokens, int $index, int $position): array
{
    if (($tokens[$index + 1] ?? null)?->text !== '(') {
        return [];
    }

    $depth = 0;
    $argument = 0;
    $collected = [];

    for ($cursor = $index + 1; $cursor < count($tokens); $cursor++) {
        $text = $tokens[$cursor]->text;

        if (in_array($text, ['(', '[', '{'], true) || $tokens[$cursor]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;

            if ($depth === 1) {
                continue;
            }
        }

        if (in_array($text, [')', ']', '}'], true)) {
            $depth--;

            if ($depth === 0) {
                break;
            }
        }

        if ($depth === 1 && $text === ',') {
            $argument++;

            continue;
        }

        if ($argument === $position) {
            $collected[] = $tokens[$cursor];
        }
    }

    return $collected;
}

/**
 * @param list<PhpToken> $argument
 */
function isStringArgument(array $argument): bool
{
    return $argument !== [] && ($argument[0]->is([T_CONSTANT_ENCAPSED_STRING, T_START_HEREDOC]) || $argument[0]->text === '"');
}

/**
 * @param list<PhpToken> $tokens
 */
function includesLiteralPath(array $tokens, int $index): bool
{
    $path = array_map(
        fn (PhpToken $token): string => $token->is(T_CONSTANT_ENCAPSED_STRING) ? 'literal' : $token->text,
        array_slice($tokens, $index + 1, 4),
    );

    return array_slice($path, 0, 2) === ['literal', ';']
        || array_slice($path, 0, 3) === ['(', 'literal', ')']
        || $path === ['__DIR__', '.', 'literal', ';'];
}

/**
 * @return list<string>
 */
function webControllerViolations(string $relativePath, string $code): array
{
    if (str_starts_with($relativePath, 'controllers/')) {
        return approvedWebControllerViolations($relativePath, $code);
    }

    if (str_starts_with($relativePath, 'console/controllers/')) {
        return [];
    }

    $tokens = significantTokens($code);
    $violations = [];

    foreach ($tokens as $index => $token) {
        $declaresClass = $token->is(T_CLASS) && ! ($tokens[$index - 1] ?? null)?->is(T_DOUBLE_COLON);
        $named = $tokens[$index + 1] ?? null;

        if (($declaresClass || $token->is(T_EXTENDS)) && $named !== null && preg_match('/controller$/i', $named->text) === 1) {
            $violations[] = "{$named->text} outside console/controllers";
        }
    }

    return $violations;
}

/**
 * The statements at the top of beforeAction() up to the parent call, where the guards must run before any action does.
 */
function guardedPrologue(string $joined): string
{
    $matched = preg_match('/function beforeAction \( \$action \) : bool \{ ((?:(?!return|if|\}).)*?) return parent :: beforeAction \( \$action \) ;/', $joined, $match);

    return $matched === 1 ? $match[1] : '';
}

/**
 * @return list<string>
 */
function approvedWebControllerViolations(string $relativePath, string $code): array
{
    $approvedActions = WEB_CONTROLLERS[$relativePath] ?? null;

    if ($approvedActions === null) {
        return ["{$relativePath} is not an approved web controller"];
    }

    $tokens = significantTokens($code);
    $joined = implode(' ', array_map(fn (PhpToken $token): string => $token->text, $tokens));
    $violations = [];
    $guarded = guardedPrologue($joined);

    foreach (WEB_CONTROLLER_GUARDS as $guard) {
        $inPrologue = str_starts_with($guard, '$allowAnonymous') ? str_contains($joined, $guard) : str_contains($guarded, $guard);

        if (! $inPrologue) {
            $violations[] = "missing {$guard}";
        }
    }

    $anonymousSettings = 0;

    foreach ($tokens as $index => $token) {
        $named = $tokens[$index + 1] ?? null;

        if (in_array($token->text, ['$allowAnonymous', 'allowAnonymous', 'ALLOW_ANONYMOUS_LIVE', 'ALLOW_ANONYMOUS_OFFLINE'], true)) {
            $anonymousSettings++;
        }

        if ($token->is(T_FUNCTION) && $named !== null && str_starts_with($named->text, 'action') && ! in_array($named->text, $approvedActions, true)) {
            $violations[] = "unapproved action {$named->text}";
        }
    }

    if ($anonymousSettings !== 1) {
        $violations[] = 'anonymous access set other than once to ALLOW_ANONYMOUS_NEVER';
    }

    return array_values(array_unique($violations));
}

/**
 * @param array<string, string> $require
 * @return list<string>
 */
function dependencyViolations(array $require): array
{
    return array_values(array_diff(array_keys($require), DEPENDENCY_ALLOWLIST));
}

/**
 * @param array<string, string> $require
 * @return list<string>
 */
function protocolDependencyViolations(array $require): array
{
    return array_values(array_filter(
        array_keys($require),
        // PSR-20 is an interface-only package that the owner allowed on 5 December 2026; nothing else may come in.
        fn (string $package): bool => ! in_array($package, ['php', 'psr/clock'], true) && ! str_starts_with($package, 'ext-'),
    ));
}

/**
 * @return array<string, string>
 */
function requiredPackages(string $composerJson): array
{
    $manifest = json_decode((string) file_get_contents($composerJson), true, 512, JSON_THROW_ON_ERROR);

    /** @var array<string, string> */
    return is_array($manifest) && is_array($manifest['require'] ?? null) ? $manifest['require'] : [];
}

it('keeps the agent read-only: no shell, eval, writes, Craft saves or URL rules anywhere in the source (CAP-11, AD-5)', function() {
    $violations = [];

    foreach (sourceFiles() as $path) {
        $relative = relativeSourcePath($path);
        $code = (string) file_get_contents($path);
        $unexpected = array_values(array_diff(readOnlyViolations($code), READ_ONLY_ALLOWANCES[$relative] ?? []));
        $unexpected = [...$unexpected, ...webControllerViolations($relative, $code)];

        if ($unexpected !== []) {
            $violations[$relative] = $unexpected;
        }
    }

    expect($violations)->toBe([]);
});

it('uses every read-only allowance, so none outlives the call it excuses', function() {
    foreach (READ_ONLY_ALLOWANCES as $relative => $allowed) {
        $found = readOnlyViolations((string) file_get_contents(__DIR__ . "/../src/{$relative}"));

        expect(array_values(array_diff($allowed, $found)))->toBe([]);
    }
});

it('detects every forbidden function, however it is written (CAP-11)', function(string $code, array $expected) {
    expect(readOnlyViolations("<?php {$code}"))->toBe($expected);
})->with([
    'exec' => ['exec($command);', ['exec']],
    'shell_exec' => ['shell_exec($command);', ['shell_exec']],
    'system' => ['system($command);', ['system']],
    'passthru' => ['passthru($command);', ['passthru']],
    'proc_open' => ['proc_open($command, [], $pipes);', ['proc_open']],
    'popen' => ["popen(\$command, 'r');", ['popen']],
    'pcntl_exec' => ['pcntl_exec($path);', ['pcntl_exec']],
    'eval' => ['eval($code);', ['eval']],
    'create_function' => ["create_function('', \$code);", ['create_function']],
    'unserialize' => ['unserialize($body);', ['unserialize']],
    'assert with a single-quoted string' => ["assert('1 === 1');", ['assert with a string']],
    'assert with a double-quoted string' => ['assert("$code");', ['assert with a string']],
    'assert with a heredoc' => ["assert(<<<CODE\n1\nCODE);", ['assert with a string']],
    'backticks' => ['$out = `ls`;', ['backticks']],
    'backticks with interpolation' => ['$out = `ls $dir`;', ['backticks']],
    'include of a variable' => ['include $path;', ['include of a non-literal path']],
    'require_once of a concatenation' => ["require_once \$dir . '/a.php';", ['require_once of a non-literal path']],
    'require of __DIR__ and a variable' => ['require __DIR__ . $file;', ['require of a non-literal path']],
    'fully qualified' => ['\exec($command);', ['exec']],
    'another case' => ['EXEC($command);', ['exec']],
    'callable string' => ["array_map('shell_exec', \$commands);", ['shell_exec']],
    'callable string in another case' => ["array_map('\\\\System', \$commands);", ['system']],
    'first-class callable' => ['$run = passthru(...);', ['passthru']],
    'curl' => ['curl_exec($handle);', ['curl_exec']],
    'socket' => ["fsockopen('example.com', 80);", ['fsockopen']],
    'mail' => ["mail('a@example.com', 'b', 'c');", ['mail']],
]);

it('detects every filesystem write (CAP-11)', function(string $code, array $expected) {
    expect(readOnlyViolations("<?php {$code}"))->toBe($expected);
})->with([
    'file_put_contents' => ["file_put_contents('a', 'b');", ['file_put_contents']],
    'fopen for writing' => ["fopen('a', 'w');", ['fopen with a write or unknown mode']],
    'fopen for appending' => ["fopen('a', 'ab');", ['fopen with a write or unknown mode']],
    'fopen for reading and writing' => ["fopen('a', 'r+');", ['fopen with a write or unknown mode']],
    'fopen with a variable mode' => ['fopen($path, $mode);', ['fopen with a write or unknown mode']],
    'fopen without a mode' => ['fopen($path);', ['fopen with a write or unknown mode']],
    'fopen as a callable' => ["array_map('fopen', \$paths);", ['fopen']],
    'fwrite' => ['fwrite($handle, $data);', ['fwrite']],
    'fputs' => ['fputs($handle, $data);', ['fputs']],
    'unlink' => ['unlink($path);', ['unlink']],
    'rename' => ['rename($from, $to);', ['rename']],
    'mkdir' => ['mkdir($path);', ['mkdir']],
    'rmdir' => ['rmdir($path);', ['rmdir']],
    'touch' => ['touch($path);', ['touch']],
    'copy' => ['copy($from, $to);', ['copy']],
    'chmod' => ['chmod($path, 0777);', ['chmod']],
    'tempnam' => ["tempnam('/tmp', 'x');", ['tempnam']],
    'tmpfile' => ['tmpfile();', ['tmpfile']],
    'symlink' => ['symlink($from, $to);', ['symlink']],
    'error_log to a file' => ["error_log('x', 3, \$path);", ['error_log']],
    'Craft file helper' => ["\\craft\\helpers\\FileHelper::writeToFile(\$path, 'x');", ['FileHelper', '::writeToFile']],
    'imported file helper' => ["use yii\\helpers\\FileHelper; FileHelper::createDirectory(\$path);", ['FileHelper', 'FileHelper', '::createDirectory']],
    'file helper by name' => ["\$helper = 'craft\\\\helpers\\\\FileHelper';", ['FileHelper']],
    'SplFileObject' => ["new SplFileObject(\$path, 'w');", ['SplFileObject']],
    'volume write' => ["\$fs->writeFileFromStream(\$path, \$stream);", ['->writeFileFromStream']],
    'volume delete' => ['$fs->deleteFile($path);', ['->deleteFile']],
]);

it('detects Craft save, delete and set calls and project config writes (CAP-11)', function(string $code, array $expected) {
    expect(readOnlyViolations("<?php {$code}"))->toBe($expected);
})->with([
    'element save' => ['Craft::$app->getElements()->saveElement($entry);', ['->saveElement']],
    'element delete' => ['Craft::$app->elements->deleteElement($entry);', ['->deleteElement']],
    'plugin settings save' => ['$plugins->savePluginSettings($plugin, []);', ['->savePluginSettings']],
    'licence key set' => ["\$plugins->setPluginLicenseKey('a', 'b');", ['->setPluginLicenseKey']],
    'project config set' => ["Craft::\$app->getProjectConfig()->set('a', 1);", ['->set']],
    'project config remove' => ["Craft::\$app->projectConfig->remove('a');", ['->remove']],
    'project config apply' => ['$config->applyExternalChanges();', ['->applyExternalChanges']],
    'project config nullsafe' => ["\$config?->set('a', 1);", ['->set']],
    'model save' => ['$record->save();', ['->save']],
    'static record delete' => ['Record::deleteAll();', ['::deleteAll']],
    'database insert helper' => ["Db::insert('{{%a}}', []);", ['::insert']],
    'database command' => ["\$db->createCommand()->update('{{%a}}', [])->execute();", ['->createCommand', '->update', '->execute']],
    'plugin install' => ["\$plugins->installPlugin('a');", ['->installPlugin']],
    'cache flush' => ['$cache->flush();', ['->flush']],
    'method in another case' => ['$record->SAVE();', ['->SAVE']],
    'method in lower case' => ["\$plugins->setpluginlicensekey('a', 'b');", ['->setpluginlicensekey']],
    'first-class callable' => ['$save = $record->save(...);', ['->save']],
    'method name as a callable string' => ["\$f = [\$record, 'saveElement'];", ["'saveElement'"]],
]);

it('detects URL rule registration and control panel routes (CAP-11, AD-5)', function(string $code, array $expected) {
    expect(readOnlyViolations("<?php {$code}"))->toBe($expected);
})->with([
    'cp url rules event' => ['Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, $f);', ['url rule: UrlManager', 'url rule: UrlManager', 'url rule: EVENT_REGISTER_CP_URL_RULES']],
    'url manager by name' => ["\$e = 'craft\\\\web\\\\UrlManager';", ['url rule: UrlManager']],
    'register url rules event class' => ['function f(RegisterUrlRulesEvent $e) {}', ['url rule: RegisterUrlRulesEvent']],
    'rules added at runtime' => ['$app->getUrlManager()->addRules([]);', ['url rule: getUrlManager', 'url rule: addRules']],
    'url manager property' => ['$app->urlManager;', ['url rule: urlManager']],
    'registerUrlRules' => ['$this->registerUrlRules();', ['url rule: registerUrlRules']],
    'cpUrlRules in config' => ["\$config = ['cpUrlRules' => []];", ['url rule: cpUrlRules']],
    'siteUrlRules' => ['$siteUrlRules = [];', ['url rule: siteUrlRules']],
    'control panel section' => ['class P { public bool $hasCpSection = true; }', ['url rule: hasCpSection']],
    'settings page' => ['$this->hasCpSettings = true;', ['url rule: hasCpSettings']],
    'controller map' => ["\$this->controllerMap = ['a' => 'B'];", ['url rule: controllerMap']],
    'controller namespace' => ["\$this->controllerNamespace = 'a';", ['url rule: controllerNamespace']],
]);

it('ignores read-only code that only looks like a forbidden call', function(string $code) {
    expect(readOnlyViolations("<?php {$code}"))->toBe([]);
})->with([
    'own static method' => ['self::updateConfig([]);'],
    'own late static method' => ['static::setUp();'],
    'method declaration' => ['class A { public function setSettings(array $s): void {} }'],
    'method named exec' => ['$query->exec();'],
    'static method named system' => ['Foo::system();'],
    'constant that starts with set' => ['Foo::SETTINGS;'],
    'property named save' => ['$a->save;'],
    'agent settings reader' => ['$this->agent->settings();'],
    'named argument' => ['f(copy: true);'],
    'fopen for reading' => ["fopen('a', 'r');"],
    'fopen for binary reading' => ['fopen($path, "rb");'],
    'assert with an expression' => ['assert($a === 1);'],
    'literal include' => ["require 'a.php';"],
    'literal include in parentheses' => ["include_once('a.php');"],
    'include relative to the file' => ["require __DIR__ . '/a.php';"],
    'string that merely contains a name' => ["\$a = 'exec now';"],
    'cache read' => ["\$cache->get('a');"],
    'cache add' => ["\$cache->add('a', 1, 60);"],
    'queue push' => ['$queue->push($job);'],
]);

function guardedController(string $body = '', string $guards = ''): string
{
    $guards = $guards !== '' ? $guards : '$this->requireCpRequest(); $this->requireAdmin(false); $this->requirePostRequest(); $this->requireAcceptsJson();';

    return "class OnboardingController extends Controller { protected array|bool|int \$allowAnonymous = self::ALLOW_ANONYMOUS_NEVER; public function beforeAction(\$action): bool { {$guards} return parent::beforeAction(\$action); } public function actionGenerateKey() {} public function actionTestConnection() {} {$body} }";
}

it('accepts the onboarding controller only with every guard and only its approved actions (CAP-11, AD-5)', function(string $code, array $expected) {
    expect(webControllerViolations('controllers/OnboardingController.php', "<?php {$code}"))->toBe($expected);
})->with([
    'guarded' => [guardedController(), []],
    'extra action' => [guardedController('public function actionSaveSettings() {}'), ['unapproved action actionSaveSettings']],
    'admin check that needs admin changes' => [guardedController(guards: '$this->requireCpRequest(); $this->requireAdmin(); $this->requirePostRequest(); $this->requireAcceptsJson();'), ['missing $this -> requireAdmin ( false ) ;']],
    'no control panel check' => [guardedController(guards: '$this->requireAdmin(false); $this->requirePostRequest(); $this->requireAcceptsJson();'), ['missing $this -> requireCpRequest ( ) ;']],
    'no post check' => [guardedController(guards: '$this->requireCpRequest(); $this->requireAdmin(false); $this->requireAcceptsJson();'), ['missing $this -> requirePostRequest ( ) ;']],
    'guards after an early return' => [guardedController(guards: 'if ($action->id === "a") { return true; } $this->requireCpRequest(); $this->requireAdmin(false); $this->requirePostRequest(); $this->requireAcceptsJson();'), ['missing $this -> requireCpRequest ( ) ;', 'missing $this -> requireAdmin ( false ) ;', 'missing $this -> requirePostRequest ( ) ;', 'missing $this -> requireAcceptsJson ( ) ;']],
    'guards in another method' => [guardedController('private function unused(): void { $this->requireCpRequest(); $this->requireAdmin(false); $this->requirePostRequest(); $this->requireAcceptsJson(); }', '$guarded = false;'), ['missing $this -> requireCpRequest ( ) ;', 'missing $this -> requireAdmin ( false ) ;', 'missing $this -> requirePostRequest ( ) ;', 'missing $this -> requireAcceptsJson ( ) ;']],
    'anonymous action' => [guardedController('public function init(): void { $this->allowAnonymous = ["test-connection" => self::ALLOW_ANONYMOUS_LIVE]; }'), ['anonymous access set other than once to ALLOW_ANONYMOUS_NEVER']],
    'anonymous by default' => [str_replace('ALLOW_ANONYMOUS_NEVER', 'ALLOW_ANONYMOUS_LIVE', guardedController()), ['missing $allowAnonymous = self :: ALLOW_ANONYMOUS_NEVER ;', 'anonymous access set other than once to ALLOW_ANONYMOUS_NEVER']],
]);

it('exempts only header writes straight on getHeaders() from the set ban', function(string $code, array $expected) {
    expect(readOnlyViolations("<?php {$code}"))->toBe($expected);
})->with([
    'response header' => ["\$response->getHeaders()->set('Cache-Control', 'no-store');", []],
    'project config set' => ["\$config->set('a', 1);", ['->set']],
    'set after another call' => ["\$app->getProjectConfig()->set('a', 1);", ['->set']],
    'chained set after a header set' => ["\$response->getHeaders()->set('A', 'b')->set('C', 'd');", ['->set']],
    'headers saved' => ["\$response->getHeaders()->save();", ['->save']],
]);

it('rejects controllers in Craft\'s web namespace (CAP-11, AD-5)', function(string $path, string $code, array $expected) {
    expect(webControllerViolations($path, "<?php {$code}"))->toBe($expected);
})->with([
    'unapproved web controller' => ['controllers/ReportController.php', 'class ReportController {}', ['controllers/ReportController.php is not an approved web controller']],
    'controller class elsewhere' => ['http/IngestController.php', 'class IngestController {}', ['IngestController outside console/controllers']],
    'anonymous class extending a controller' => ['adapters/A.php', 'new class extends \craft\web\Controller {};', ['\craft\web\Controller outside console/controllers']],
    'console controller' => ['console/controllers/PushController.php', 'class PushController extends Controller {}', []],
    'class constant' => ['adapters/A.php', '$a = PushController::class;', []],
]);

it('allows only Craft, sodium, PSR-20 and the protocol package as dependencies (CAP-11, AD-5)', function() {
    expect(dependencyViolations(requiredPackages(__DIR__ . '/../composer.json')))->toBe([])
        ->and(protocolDependencyViolations(requiredPackages(__DIR__ . '/../vendor/watchkeeperhq/watchkeeper-protocol/composer.json')))->toBe([])
    ;
});

it('rejects a dependency off the allowlist', function(string $package) {
    expect(dependencyViolations(['php' => '^8.2', 'craftcms/cms' => '^5.0', $package => '*']))->toBe([$package]);
})->with(['guzzlehttp/guzzle', 'ext-curl', 'symfony/process', 'craftcms/cms-extra']);

it('accepts every package on the allowlist', function() {
    expect(dependencyViolations(['php' => '^8.2', 'ext-sodium' => '*', 'craftcms/cms' => '^5.0', 'psr/clock' => '^1.0', 'watchkeeperhq/watchkeeper-protocol' => '*']))->toBe([])
        ->and(protocolDependencyViolations(['php' => '^8.2', 'ext-json' => '*', 'psr/clock' => '^1.0']))->toBe([])
    ;
});

it('rejects a protocol package that would bring in a library', function() {
    expect(protocolDependencyViolations(['php' => '^8.2', 'ext-json' => '*', 'symfony/process' => '^7.0']))->toBe(['symfony/process']);
});

const TEMPLATE_FORBIDDEN = '/<script|<style|\bstyle=|\{%-?\s*(js|script|css|do|includeJs|includeCss|header|redirect)\b|craft\.app|\|\s*raw\b|\bon[a-z]+=/i';

it('keeps the control panel templates free of scripts, styles, raw output and direct Craft calls (AD-5)', function() {
    $templates = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src/templates', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'twig') {
            $templates[] = $file->getPathname();
        }
    }

    $violations = [];

    foreach ($templates as $template) {
        if (preg_match(TEMPLATE_FORBIDDEN, (string) file_get_contents($template), $match) === 1) {
            $violations[basename($template)] = $match[0];
        }
    }

    expect($templates)->not->toBe([])
        ->and($violations)->toBe([])
    ;
});

it('detects scripts, raw output and Craft calls in a template', function(string $code) {
    expect(preg_match(TEMPLATE_FORBIDDEN, $code))->toBe(1);
})->with([
    'script tag' => ['<script>alert(1)</script>'],
    'js tag' => ['{% js %}x{% endjs %}'],
    'do tag' => ['{% do craft.app.projectConfig.set("a", 1) %}'],
    'craft app' => ['{{ craft.app.config.general.securityKey }}'],
    'raw filter' => ['{{ preview|raw }}'],
    'inline handler' => ['<button onclick="x()">'],
    'inline style' => ['<p style="color: red">'],
]);

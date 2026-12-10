<?php

declare(strict_types=1);

// Offline tests: no .env, network, application database, or real credentials.
require_once dirname(__DIR__) . '/autoload.php';

use Voltix\Application;
use Voltix\Auth\Authorization;
use Voltix\Auth\NativeSession;
use Voltix\Auth\Passwords;
use Voltix\Config\SessionConfig;
use Voltix\Users\EmployeeInput;
use Voltix\Database\Errors;
use Voltix\Http\ApiException;
use Voltix\Http\Context;
use Voltix\Http\CsvResponse;
use Voltix\Http\JsonResponse;
use Voltix\Http\Request;
use Voltix\Http\Router;
use Voltix\Modules\ModuleSupport;
use Voltix\Validation\Validator;

$checks = 0;
function expect(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $checks++;
}
function apiError(Closure $action, int $status, string $code): void
{
    try {
        $action();
    } catch (ApiException $error) {
        expect($error->status === $status && $error->errorCode === $code, $code . ' response');
        return;
    }
    throw new RuntimeException('FAIL: Expected ' . $code);
}

try {
    expect(ModuleSupport::publicRow(['product_id' => 123, 'quantity_change' => -1], true,
        ['product_id', 'quantity_change']) === ['product_id' => '123', 'quantity_change' => -1],
        'movement foreign key is a string while quantities remain integers');
    expect(ModuleSupport::publicRow(['product_id' => PHP_INT_MAX], true, ['product_id'])['product_id'] === '9223372036854775807',
        'PostgreSQL bigint maximum remains exact before JSON serialization');
    expect(ModuleSupport::publicRow(['product_id' => null], true, ['product_id'])['product_id'] === null,
        'optional foreign key null is preserved');
    $identity = null;
    $csrfChecks = 0;
    $authChecks = 0;
    $router = new Router(static function () use (&$identity, &$authChecks): ?array { $authChecks++; return $identity; },
        static function (Request $request) use (&$csrfChecks): void {
            $csrfChecks++;
            if ($request->header('X-CSRF-Token') !== 'offline-token') {
                throw new ApiException(403, 'CSRF_FAILED', 'Invalid CSRF token.');
            }
        });
    $router->add('GET', '/api/users/{id}', static fn (Context $context) => JsonResponse::success(['id' => $context->params['id']]),
        ['users:write'], roles: ['admin']);
    $router->add('POST', '/api/users/{id}', static fn (Context $context) => JsonResponse::success($context->request->json()),
        ['users:write'], roles: ['admin']);
    $app = new Application(static fn () => null, $router);
    $router->add('GET', '/api/example/export', static fn () => JsonResponse::success(['export' => true]), public: true);
    $router->add('GET', '/api/example/{id}', static fn () => JsonResponse::success(['export' => false]), public: true);
    $router->add('POST', '/api/example/{id}', static fn () => JsonResponse::success([]), public: true);
    expect($app->handle('GET', '/api/example/export')->payload['data']['export'], 'literal route wins independently of registration order');
    expect($app->handle('POST', '/api/example/export')->status === 405, 'literal path reserves its allowed methods');
    expect($app->handle('GET', '/missing')->status === 404 && $authChecks === 0, 'unknown routes skip authentication');
    $response = $app->handle('PUT', '/api/users/7');
    expect($response->status === 405 && $response->headers['Allow'] === 'GET, HEAD, POST' && $authChecks === 0,
        '405 advertises allowed methods without session or database work');
    expect($app->handle('GET', '/api/users/7')->status === 401, 'unauthenticated reads rejected');
    expect($app->handle('POST', '/api/users/7')->status === 401 && $csrfChecks === 0, 'authenticate before CSRF');
    $identity = ['id' => '2', 'role_code' => 'staff', 'status' => 'active', 'permissions' => ['product:read']];
    expect($app->handle('POST', '/api/users/7', ['X-Role' => 'admin'], '{')->status === 403,
        'staff cannot override role using headers or reach JSON parsing');
    $identity['permissions'][] = 'users:write';
    expect($app->handle('GET', '/api/users/7')->status === 403, 'employee routes still require Admin role');
    $identity['role_code'] = 'admin';
    expect($app->handle('GET', '/api/users/7?role=staff')->payload['data']['id'] === '7', 'route parameters ignore query identity');
    expect($app->handle('HEAD', '/api/users/7')->status === 200, 'HEAD uses protected GET handler');
    expect($app->handle('POST', '/api/users/7')->payload['error']['code'] === 'CSRF_FAILED', 'write requires CSRF');
    $headers = ['Content-Type' => 'application/json; charset=utf-8', 'X-CSRF-Token' => 'offline-token'];
    expect($app->handle('POST', '/api/users/7', $headers, '{"name":"Test"}')->status === 200, 'authorized JSON write');
    expect($app->handle('POST', '/api/users/7', $headers, '{')->status === 400, 'malformed JSON rejected');
    foreach (['[]', 'null', '1', '"text"'] as $body) {
        expect($app->handle('POST', '/api/users/7', $headers, $body)->status === 400, 'JSON object required');
    }
    expect($app->handle('POST', '/api/users/7', ['X-CSRF-Token' => 'offline-token'], '{}')->status === 415, 'JSON content type required');
    expect($app->handle('POST', '/api/users/7', $headers, str_repeat(' ', 1048577))->status === 413, 'body size bounded');
    expect($app->handle('GET', '//other.example/api/health')->status === 400, 'absolute authority rejected');
    expect($app->handle('GET', '/api/users/7/')->status === 404, 'trailing slash not silently redirected');
    apiError(static fn () => (new Request('DELETE', '/api/users/7', body: '{}'))->requireEmptyBody(), 400, 'UNEXPECTED_BODY');
    foreach (['0', '-1', '1.1', '9223372036854775808', "1' OR 1=1", ['1']] as $id) {
        apiError(static fn () => Validator::id($id), 422, 'VALIDATION_ERROR');
    }
    expect(Validator::id('9223372036854775807') === '9223372036854775807', 'full bigint retained as string');
    expect(Validator::text('  Employee  ', 'name', 120) === 'Employee', 'text normalized');
    expect(Validator::email('Admin@Voltix.test') === 'admin@voltix.test', 'email case normalized');
    expect(Validator::integer('-2', 'quantity_change', -1000000, 1000000) === -2, 'signed stock quantities supported');
    expect(Validator::decimal('123.4', 'price') === '123.40', 'decimal normalized without floating point');
    expect(Validator::decimal('1000000000000.00', 'price') === '1000000000000.00', 'decimal upper bound retained exactly');
    foreach (['1000000000000.01', '1e2', 'NaN', '1.001', 1.2, '-1.00'] as $amount) {
        apiError(static fn () => Validator::decimal($amount, 'price'), 422, 'VALIDATION_ERROR');
    }
    expect(Validator::date('2028-02-29', 'date') === '2028-02-29', 'valid leap day accepted');
    apiError(static fn () => Validator::date('2026-02-29', 'date'), 422, 'VALIDATION_ERROR');
    expect(Validator::boolean(false, 'enabled') === false, 'JSON false preserved');
    apiError(static fn () => Validator::boolean('false', 'enabled'), 422, 'VALIDATION_ERROR');
    apiError(static fn () => Validator::items([], 'items'), 422, 'VALIDATION_ERROR');
    $nested = (new Request('POST', '/api/example', ['Content-Type' => 'application/json'], '{"items":[{"quantity":2}]}'))->json();
    expect($nested['items'][0]['quantity'] === 2, 'nested JSON decoded to reusable associative arrays');
    apiError(static fn () => Validator::only(['role' => 'admin'], ['name']), 422, 'VALIDATION_ERROR');
    apiError(static fn () => Validator::text("bad\0value", 'name', 120), 422, 'VALIDATION_ERROR');
    apiError(static fn () => Validator::integer(['page'], 'page', 1, 100), 422, 'VALIDATION_ERROR');
    foreach (['23505' => 409, '23514' => 409, '42501' => 403, '08006' => 503, 'XX000' => 500] as $state => $status) {
        $error = new PDOException('sensitive SQL and bindings', (int) $state);
        // PDO codes may contain alphabetic SQLSTATEs.
        $error->errorInfo = [$state];
        $property = new ReflectionProperty(Exception::class, 'code');
        $property->setValue($error, $state);
        $translated = Errors::translate($error);
        expect($translated->status === $status && !str_contains(json_encode($translated->response()->payload), 'sensitive'),
            'database errors mapped without native details');
    }
    $password = bin2hex(random_bytes(16)) . ' ';
    $hash = Passwords::hash($password);
    expect(password_verify($password, $hash) && !password_verify(trim($password), $hash), 'password whitespace preserved');
    expect(!Passwords::needsRehash($hash), 'current password policy accepted');
    foreach (['short', str_repeat('x', 73), "twelve-characters\0", ['password']] as $invalid) {
        apiError(static fn () => Passwords::validate($invalid), 422, 'VALIDATION_ERROR');
    }
    $fields = EmployeeInput::fields(['employee_code' => 'EMP-T', 'name' => 'Offline', 'email' => 'offline@voltix.test',
        'role_code' => 'staff', 'password' => $password], true);
    expect(password_verify($password, $fields['password_hash']) && !isset($fields['password']) && $fields['status'] === 'active',
        'employee creation hashes password and applies schema defaults');
    foreach (['id', 'password_hash', 'permissions', 'last_active_at', 'created_at'] as $field) {
        apiError(static fn () => EmployeeInput::fields([$field => 'injected'], false), 422, 'VALIDATION_ERROR');
    }
    apiError(static fn () => EmployeeInput::fields([], false), 422, 'VALIDATION_ERROR');
    apiError(static fn () => EmployeeInput::fields(['role_code' => 'superadmin'], false), 422, 'VALIDATION_ERROR');
    apiError(static fn () => EmployeeInput::fields(['status' => 'inactive'], false), 422, 'VALIDATION_ERROR');
    apiError(static fn () => EmployeeInput::filters(['page' => '0']), 422, 'VALIDATION_ERROR');
    expect(EmployeeInput::filters([]) === ['page' => 1, 'per_page' => 25], 'pagination bounded defaults');

    $csv = CsvResponse::fromRows(['text', 'quantity', 'price', 'optional'], [
        [" \u{00A0}\u{FEFF}=SUM(1,2)", -7, '-14.00', null],
        ["quote, \"text\"\nnext line", 0, '1.00', ''],
        ["\t+SUM(1,2)", 1, '2.00', '-1+2'],
        ['@SUM(1,2)', 2, '3.00', ' -SUM(1,2)'],
    ], "../exports\r\nUnsafe.csv");
    ob_start();
    $csv->send();
    $csvBody = ob_get_clean();
    $csvStream = fopen('php://memory', 'r+');
    fwrite($csvStream, $csvBody);
    rewind($csvStream);
    fgetcsv($csvStream, escape: '');
    expect(fgetcsv($csvStream, escape: '') === ["' \u{00A0}\u{FEFF}=SUM(1,2)", '-7', '-14.00', ''],
        'shared CSV neutralizes whitespace-prefixed formulas and preserves signed numeric values');
    expect(fgetcsv($csvStream, escape: '') === ["quote, \"text\"\nnext line", '0', '1.00', ''],
        'shared CSV preserves quotes, commas, newlines and empty cells');
    expect(fgetcsv($csvStream, escape: '') === ["'\t+SUM(1,2)", '1', '2.00', "'-1+2"]
        && fgetcsv($csvStream, escape: '') === ["'@SUM(1,2)", '2', '3.00', "' -SUM(1,2)"],
        'shared CSV protects all formula prefixes across inventory and commerce exports');
    fclose($csvStream);
    expect($csv->headers['Content-Disposition'] === 'attachment; filename="exports-Unsafe.csv"', 'shared CSV sanitizes download filenames');
    ob_start();
    $csv->send(true);
    expect(ob_get_clean() === '', 'shared CSV emits no body for HEAD');

    $sessionEnvironment = [];
    foreach (['APP_ENV', 'SESSION_COOKIE_SECURE', 'SESSION_IDLE_SECONDS', 'SESSION_ABSOLUTE_SECONDS'] as $key) {
        $sessionEnvironment[$key] = getenv($key);
        putenv($key);
    }
    $previousAddress = $_SERVER['REMOTE_ADDR'] ?? null;
    try {
        expect(SessionConfig::fromEnvironment()->secure, 'Secure cookies are the configuration default');
        putenv('SESSION_COOKIE_SECURE=false');
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        try { SessionConfig::fromEnvironment(); expect(false, 'production cookie downgrade rejected'); }
        catch (RuntimeException $error) { if (str_starts_with($error->getMessage(), 'FAIL:')) { throw $error; } expect(true, 'production cookie downgrade rejected'); }
        putenv('APP_ENV=development');
        $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
        try { SessionConfig::fromEnvironment(); expect(false, 'nonloopback cookie downgrade rejected'); }
        catch (RuntimeException $error) { if (str_starts_with($error->getMessage(), 'FAIL:')) { throw $error; } expect(true, 'nonloopback cookie downgrade rejected'); }
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        expect(!SessionConfig::fromEnvironment()->secure, 'explicit loopback HTTP development allowed');
    } finally {
        foreach ($sessionEnvironment as $key => $value) { $value === false ? putenv($key) : putenv($key . '=' . $value); }
        if ($previousAddress === null) { unset($_SERVER['REMOTE_ADDR']); } else { $_SERVER['REMOTE_ADDR'] = $previousAddress; }
    }

    $sessionDirectory = sys_get_temp_dir() . '/voltix-session-tests-' . bin2hex(random_bytes(8));
    mkdir($sessionDirectory, 0700);
    $originalSavePath = session_save_path();
    session_save_path($sessionDirectory);
    $now = 100000;
    $session = new NativeSession(new SessionConfig(true, 60, 120), static function () use (&$now): int { return $now; });
    try {
        expect($session->identity() === null, 'anonymous session has no identity');
        $token = $session->csrfToken();
        expect(strlen($token) === 64 && $session->csrfToken() === $token, 'CSRF token stable within session');
        apiError(static fn () => $session->verifyCsrf(str_repeat('0', 64)), 403, 'CSRF_FAILED');
        $session->verifyCsrf($token);
        $options = session_get_cookie_params();
        expect($options['secure'] && $options['httponly'] && $options['samesite'] === 'Strict' && $options['path'] === '/api'
            && ini_get('session.use_strict_mode') === '1' && ini_get('session.use_only_cookies') === '1', 'secure session settings');
        $user = ['id' => '1', 'role_code' => 'admin', 'status' => 'active', 'password_hash' => $hash, 'updated_at' => 'test-version'];
        $oldId = session_id();
        $session->establish($user);
        expect(session_id() !== $oldId && $session->csrfToken() !== $token, 'login rotates identifier and CSRF');
        expect($session->identity()['user_id'] === '1' && !isset($_SESSION['role_code'], $_SESSION['password_hash']), 'session retains minimal identity');
        apiError(static fn () => $session->verifyCsrf($token), 403, 'CSRF_FAILED');
        $now += 61;
        expect($session->identity() === null, 'idle expiry removes authentication');
        $session->establish($user);
        for ($i = 0; $i < 3; $i++) { $now += 40; $session->csrfToken(); }
        expect($session->identity() === null, 'absolute expiry despite ongoing activity');
        $session->establish($user);
        $session->destroy();
        expect(session_status() !== PHP_SESSION_ACTIVE && session_id() === '', 'logout destroys session and identifier');
        expect($session->identity() === null, 'logout leaves no authenticated session');
    } finally {
        if (session_status() === PHP_SESSION_ACTIVE) { $session->destroy(); }
        session_save_path($originalSavePath);
        foreach (glob($sessionDirectory . '/sess_*') ?: [] as $file) { unlink($file); }
        rmdir($sessionDirectory);
    }
    echo $checks . " shared-foundation offline checks passed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof RuntimeException && str_starts_with($error->getMessage(), 'FAIL:')
        ? $error->getMessage() . "\n" : "Foundation tests could not complete; no exception details printed.\n");
    exit(1);
}

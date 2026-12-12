<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/autoload.php';
require_once __DIR__ . '/TestDatabase.php';

use Voltix\Auth\AuthService;
use Voltix\Auth\NativeSession;
use Voltix\Config\SessionConfig;
use Voltix\Database\Errors;
use Voltix\Database\Transaction;
use Voltix\Http\ApiException;
use Voltix\Suppliers\SupplierRepository;
use Voltix\Users\EmployeeService;
use Voltix\Users\InitialAdmin;
use Voltix\Users\PostgresUsers;

$checks = 0;
$stage = 'safe test target validation';
$server = null;
function expect(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: ' . $label); }
    $checks++;
}
function apiError(Closure $operation, int $status, string $code): void
{
    try { $operation(); } catch (PDOException $error) { $caught = Errors::translate($error); }
    catch (ApiException $error) { $caught = $error; }
    expect(isset($caught) && $caught->status === $status && $caught->errorCode === $code, $code . ' rejected safely');
}

final class Browser
{
    public string $cookie = '';
    public function __construct(private readonly string $base)
    {
    }
    public function request(string $method, string $path, ?array $payload = null, ?string $token = null, array $extra = [], ?string $raw = null): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($payload !== null || $raw !== null) { $headers['Content-Type'] = 'application/json'; }
        if ($token !== null) { $headers['X-CSRF-Token'] = $token; }
        if ($this->cookie !== '') { $headers['Cookie'] = 'VOLTIXSESSID=' . $this->cookie; }
        $headers = array_replace($headers, $extra);
        $lines = [];
        foreach ($headers as $name => $value) { $lines[] = $name . ': ' . $value; }
        $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines),
            'content' => $raw ?? ($payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR)),
            'timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0]]);
        $body = file_get_contents($this->base . $path, false, $context);
        if ($body === false || !isset($http_response_header)) { throw new RuntimeException('FAIL: HTTP response available'); }
        preg_match('~^HTTP/\S+ (\d+)~', $http_response_header[0], $status);
        foreach ($http_response_header as $header) {
            if (preg_match('/^Set-Cookie: VOLTIXSESSID=([^;]*)/i', $header, $cookie)) {
                $this->cookie = $cookie[1] === 'deleted' ? '' : $cookie[1];
            }
        }
        $responseHeaders = implode("\n", $http_response_header);
        $isJson = preg_match('~^Content-Type:\s*application/json\b~im', $responseHeaders) === 1;
        return ['status' => (int) $status[1], 'body' => $body,
            'json' => $body !== '' && $isJson ? json_decode($body, true, flags: JSON_THROW_ON_ERROR) : null,
            'headers' => $responseHeaders];
    }
    public function login(string $email, #[SensitiveParameter] string $password): array
    {
        $csrf = $this->request('GET', '/api/auth/csrf')['json']['data']['csrf_token'];
        return $this->request('POST', '/api/auth/login', ['email' => $email, 'password' => $password], $csrf);
    }
}

try {
    $pdo = TestDatabase::connect();
    expect($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) === false, 'PostgreSQL still binds parameters natively');
    $bound = $pdo->prepare('SELECT CAST(:literal AS text) AS literal, CAST(:number AS integer) AS number, CAST(:flag AS boolean) AS flag');
    $literal = "quote ' backslash \\ and SQL ; SELECT 1; --";
    $bound->bindValue(':literal', $literal);
    $bound->bindValue(':number', 7, PDO::PARAM_INT);
    $bound->bindValue(':flag', false, PDO::PARAM_BOOL);
    $bound->execute();
    $boundResult = $bound->fetch();
    expect($boundResult['literal'] === $literal && $boundResult['number'] === 7 && $boundResult['flag'] === false,
        'single-call native binding preserves SQL-looking text, integer and boolean types');
    expect((int) $pdo->query('SELECT count(*) FROM pg_catalog.pg_prepared_statements')->fetchColumn() === 0,
        'one-shot native statements do not create named server prepares');
    unset($bound);
    $users = new PostgresUsers($pdo);
    $setup = new InitialAdmin($users);
    $adminEmail = 'foundation-admin@voltix.test';
    $adminPassword = bin2hex(random_bytes(16));
    $replacement = bin2hex(random_bytes(16));
    $staffPassword = bin2hex(random_bytes(16));
    $stage = 'Admin setup';
    expect($setup->initialize($adminEmail, 'TEST-ADMIN', 'Foundation Admin', $adminPassword)['result'] === 'created', 'first Admin created');
    $admin = $users->findByEmail($adminEmail);
    expect(password_verify($adminPassword, $admin['password_hash']), 'Admin hash accepted by PostgreSQL and PHP');
    expect($setup->initialize($adminEmail, '', '', $replacement)['result'] === 'unchanged', 'repeat setup cannot reset implicitly');
    expect(password_verify($adminPassword, $users->findByEmail($adminEmail)['password_hash']), 'implicit setup preserves existing password');
    expect($setup->initialize($adminEmail, '', '', $replacement, true)['result'] === 'password_initialized', 'explicit Admin reset');
    $adminPassword = $replacement;
    $version = $users->findByEmail($adminEmail)['updated_at'];
    expect($setup->initialize($adminEmail, '', '', $adminPassword, true)['result'] === 'unchanged'
        && $users->findByEmail($adminEmail)['updated_at'] === $version, 'same password reset idempotent');
    apiError(static fn () => $setup->initialize('another-admin@voltix.test', 'TEST-OTHER', 'Other', $adminPassword), 409, 'ADMIN_ALREADY_EXISTS');
    apiError(static fn () => $setup->initialize('missing-admin@voltix.test', '', '', $adminPassword, true), 404, 'USER_NOT_FOUND');

    $stage = 'database authentication and employee services';
    session_save_path(getenv('VOLTIX_TEST_CLUSTER'));
    $session = new NativeSession(new SessionConfig(false));
    $auth = new AuthService($users, $session);
    apiError(static fn () => $auth->current(), 401, 'UNAUTHENTICATED');
    apiError(static fn () => $auth->login(['email' => $adminEmail, 'password' => bin2hex(random_bytes(16))]), 401, 'INVALID_CREDENTIALS');
    apiError(static fn () => $auth->login(['email' => 'missing@voltix.test', 'password' => $adminPassword]), 401, 'INVALID_CREDENTIALS');
    $login = $auth->login(['email' => strtoupper($adminEmail), 'password' => $adminPassword]);
    expect(in_array('users:write', $login['permissions'], true) && !isset($login['user']['password_hash']), 'Admin catalog permissions and safe projection');
    $actor = $auth->current();
    expect($actor['last_active_at'] !== null, 'login records activity');
    $employees = new EmployeeService($users);
    $staff = $employees->create($actor, ['employee_code' => 'TEST-STAFF', 'name' => 'Foundation Staff', 'email' => 'foundation-staff@voltix.test',
        'password' => $staffPassword, 'role_code' => 'staff']);
    $staffId = $staff['id'];
    expect(is_string($staffId) && !isset($staff['password'], $staff['password_hash']), 'employee creation hides credentials');
    $stored = $users->findById($staffId);
    expect($stored['password_hash'] !== $staffPassword && password_verify($staffPassword, $stored['password_hash']), 'employee password stored as valid hash');
    $staffActor = $stored + ['permissions' => $users->permissions('staff')];
    expect(count($staffActor['permissions']) === 8 && !in_array('users:write', $staffActor['permissions'], true), 'existing Staff permission catalog reused');
    apiError(static fn () => $employees->update($staffActor, $staffId, ['role_code' => 'admin']), 403, 'FORBIDDEN');
    apiError(static fn () => $employees->create($staffActor, []), 403, 'FORBIDDEN');
    apiError(static fn () => $setup->initialize($staff['email'], '', '', $adminPassword, true), 409, 'ADMIN_SETUP_CONFLICT');
    apiError(static fn () => $employees->update($actor, (string) $actor['id'], ['role_code' => 'staff']), 409, 'SELF_REMOVAL_FORBIDDEN');
    apiError(static fn () => $employees->update($actor, (string) $actor['id'], ['status' => 'suspended']), 409, 'SELF_REMOVAL_FORBIDDEN');
    expect($employees->list($actor, ['q' => "%' OR 1=1 --"])['total'] === 0, 'search injection treated literally');
    expect($employees->list($actor, ['q' => 'Foundation', 'role_code' => 'staff'])['total'] === 1, 'employee search and role filtering');
    expect($employees->list($actor, ['page' => '2', 'per_page' => '1'])['items'][0]['id'] === $staffId, 'stable pagination');
    apiError(static fn () => $employees->create($actor, ['employee_code' => 'TEST-DUPLICATE', 'name' => 'Duplicate', 'email' => strtoupper($staff['email']),
        'password' => $staffPassword, 'role_code' => 'staff']), 409, 'DUPLICATE_RECORD');
    expect(!$pdo->inTransaction(), 'failed write transaction rolled back');
    $employees->update($actor, $staffId, ['phone' => '+20 100 555 0000']);
    expect($users->findById($staffId)['phone'] === '+20 100 555 0000', 'employee update persists');
    $stage = 'database transaction guarantees';
    expect(Transaction::run($pdo, static fn (PDO $db) => $db->query('SHOW transaction_isolation')->fetchColumn()) === 'read committed', 'READ COMMITTED enforced');
    $before = $employees->list($actor, [])['total'];
    try {
        Transaction::run($pdo, static function () use ($users, $stored): void {
            $users->create(['employee_code' => 'TEST-ROLLBACK', 'name' => 'Rollback', 'email' => 'rollback@voltix.test',
                'password_hash' => $stored['password_hash'], 'role_code' => 'staff', 'status' => 'active', 'phone' => '']);
            throw new RuntimeException('test rollback');
        });
    } catch (RuntimeException) { /* Expected rollback. */ }
    expect($employees->list($actor, [])['total'] === $before && $users->findByEmail('rollback@voltix.test') === null, 'failed transaction leaves no employee');
    try {
        Transaction::run($pdo, static function (PDO $db) use ($actor): void {
            $statement = $db->prepare("INSERT INTO voltix.sales(cashier_id, payment_method) VALUES (:actor, 'card')");
            $statement->execute(['actor' => $actor['id']]);
        });
        expect(false, 'deferred commit failure rejected');
    } catch (PDOException $error) { expect($error->getCode() === '23514', 'deferred commit failure caught'); }
    expect(!$pdo->inTransaction() && (int) $pdo->query('SELECT count(*) FROM voltix.sales')->fetchColumn() === 0, 'deferred failure leaves no draft');
    try {
        Transaction::run($pdo, static function (PDO $db) use ($actor): void {
            $statement = $db->prepare("UPDATE voltix.users SET status = 'suspended' WHERE id = :id");
            $statement->execute(['id' => $actor['id']]);
        });
        expect(false, 'last Admin retained');
    } catch (PDOException $error) { expect($error->getCode() === '23514', 'database last-Admin trigger remains authoritative'); }
    $legacyPassword = bin2hex(random_bytes(4));
    $legacyHash = password_hash($legacyPassword, PASSWORD_BCRYPT, ['cost' => 10]);
    $users->create(['employee_code' => 'TEST-LEGACY', 'name' => 'Legacy Account', 'email' => 'legacy@voltix.test',
        'password_hash' => $legacyHash, 'role_code' => 'staff', 'status' => 'active', 'phone' => '']);
    expect($auth->login(['email' => 'legacy@voltix.test', 'password' => $legacyPassword])['user']['role_code'] === 'staff',
        'legacy password can sign in despite new-account minimum');
    $upgraded = $users->findByEmail('legacy@voltix.test')['password_hash'];
    expect($upgraded !== $legacyHash && password_verify($legacyPassword, $upgraded) && !\Voltix\Auth\Passwords::needsRehash($upgraded),
        'legacy hash upgraded through real database login');
    $session->destroy();

    $stage = 'limited runtime role on disposable database';
    $pdo->exec(<<<'SQL'
        CREATE ROLE voltix_test_runtime NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION;
        GRANT CONNECT ON DATABASE voltix_foundation_test TO voltix_test_runtime;
        GRANT USAGE ON SCHEMA voltix TO voltix_test_runtime;
        GRANT SELECT ON ALL TABLES IN SCHEMA voltix TO voltix_test_runtime;
        GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA voltix TO voltix_test_runtime;
        GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA voltix TO voltix_test_runtime;
        GRANT INSERT, UPDATE, DELETE ON voltix.users, voltix.categories, voltix.suppliers, voltix.products,
            voltix.supplier_requests, voltix.sales, voltix.sale_items, voltix.stock_receipts,
            voltix.stock_receipt_items, voltix.returns, voltix.return_items TO voltix_test_runtime;
        GRANT UPDATE ON voltix.store_settings TO voltix_test_runtime;
        GRANT INSERT ON voltix.stock_movements TO voltix_test_runtime;
        SQL);
    $limited = TestDatabase::connectAsRuntime();
    expect((int) $limited->query("SELECT (current_user = 'voltix_test_runtime'
        AND NOT has_table_privilege('voltix.stock_movements', 'UPDATE')
        AND NOT has_table_privilege('voltix.stock_movements', 'DELETE')
        AND NOT has_schema_privilege('voltix', 'CREATE'))::int")->fetchColumn() === 1,
        'HTTP and concurrent workers use a limited role without ledger mutation or schema creation privileges');
    $limited = null;
    $stage = 'HTTP server startup';
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = substr($address, strrpos($address, ':') + 1);
    $base = 'http://127.0.0.1:' . $port;
    $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'display_startup_errors=0', '-d', 'expose_php=0',
        '-d', 'session.save_path=' . getenv('VOLTIX_TEST_CLUSTER'), '-S', '127.0.0.1:' . $port,
        '-t', dirname(__DIR__) . '/public', __DIR__ . '/http-router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', getenv('VOLTIX_TEST_CLUSTER') . '/http.log', 'a'],
            2 => ['file', getenv('VOLTIX_TEST_CLUSTER') . '/http.log', 'a']], $pipes, dirname(__DIR__, 2), null,
        ['bypass_shell' => true, 'create_no_window' => true]);
    expect(is_resource($server), 'HTTP test server started');
    fclose($pipes[0]);
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.1);
        if ($probe !== false) { fclose($probe); $ready = true; break; }
        usleep(100000);
    }
    expect($ready, 'HTTP server became ready');
    $browser = new Browser($base);
    $stage = 'HTTP routing and anonymous access';
    expect($browser->request('GET', '/api/health')['json'] === ['success' => true, 'data' => ['status' => 'ok']], 'health contract preserved');
    $head = $browser->request('HEAD', '/api/health');
    expect($head['status'] === 200 && $head['body'] === '', 'HEAD emits no body');
    expect(str_contains(strtolower($head['headers']), 'cache-control: no-store') && str_contains(strtolower($head['headers']), 'x-content-type-options: nosniff'), 'security headers emitted');
    foreach (['/.env', '/.git/config', '/database/schema.sql', '/backend/tests/http-router.php'] as $path) {
        $result = $browser->request('GET', $path);
        expect($result['status'] === 404 && !str_contains($result['headers'], 'Set-Cookie'), 'unknown/private routes remain inaccessible');
    }
    foreach (['/api/products', '/api/sales'] as $path) {
        expect($browser->request('GET', $path)['status'] === 401, 'registered product and sales routes remain protected anonymously');
    }
    $method = $browser->request('POST', '/api/health');
    expect($method['status'] === 405 && str_contains($method['headers'], 'Allow: GET, HEAD'), 'HTTP method restrictions');
    foreach (['GET', 'POST', 'PATCH', 'DELETE'] as $method) {
        $path = in_array($method, ['PATCH', 'DELETE'], true) ? '/api/users/' . $staffId : '/api/users';
        expect($browser->request($method, $path, extra: ['X-Role' => 'admin', 'X-User-Id' => $actor['id']])['status'] === 401, 'anonymous employee endpoints rejected');
    }
    expect($browser->request('GET', '/api/auth/me')['status'] === 401, 'anonymous current user rejected');
    $browser->cookie = str_repeat('a', 32);
    $csrfResponse = $browser->request('GET', '/api/auth/csrf');
    $csrf = $csrfResponse['json']['data']['csrf_token'];
    expect($browser->cookie !== str_repeat('a', 32), 'strict sessions reject attacker-selected identifier');
    expect(str_contains($csrfResponse['headers'], 'HttpOnly') && str_contains($csrfResponse['headers'], 'SameSite=Strict')
        && str_contains($csrfResponse['headers'], 'path=/api'), 'HTTP cookie flags');
    $anonymousCookie = $browser->cookie;
    expect($browser->request('POST', '/api/auth/login', ['email' => $adminEmail, 'password' => $adminPassword])['json']['error']['code'] === 'CSRF_FAILED', 'login CSRF required');
    expect($browser->request('POST', '/api/auth/login', token: $csrf, raw: '{')['status'] === 400, 'HTTP malformed JSON rejected');
    expect($browser->request('POST', '/api/auth/login', token: $csrf, extra: ['Content-Type' => 'text/plain'], raw: '{}')['status'] === 415, 'HTTP content type enforced');
    $invalid = $browser->request('POST', '/api/auth/login', ['email' => $adminEmail, 'password' => bin2hex(random_bytes(16))], $csrf);
    $missing = $browser->request('POST', '/api/auth/login', ['email' => 'missing@voltix.test', 'password' => $adminPassword], $csrf);
    expect($invalid['status'] === 401 && $invalid['json'] === $missing['json'], 'unknown and invalid credentials use same error');
    expect($browser->request('POST', '/api/auth/login', ['email' => $adminEmail, 'password' => $adminPassword, 'role_code' => 'admin'], $csrf)['status'] === 422, 'login rejects caller-selected identity fields');
    $stage = 'HTTP login and sessions';
    $result = $browser->request('POST', '/api/auth/login', ['email' => $adminEmail, 'password' => $adminPassword], $csrf);
    expect($result['status'] === 200 && $result['json']['data']['user']['id'] === (string) $actor['id'], 'HTTP Admin login');
    $adminToken = $result['json']['data']['csrf_token'];
    expect($browser->cookie !== $anonymousCookie && $adminToken !== $csrf, 'HTTP login rotates session and CSRF');
    expect(!str_contains($result['body'], $adminPassword) && !str_contains($result['body'], 'password_hash'), 'login response excludes credentials');
    $old = new Browser($base);
    $old->cookie = $anonymousCookie;
    expect($old->request('GET', '/api/auth/me')['status'] === 401, 'pre-login identifier cannot be replayed');
    $querySession = new Browser($base);
    expect($querySession->request('GET', '/api/auth/me?VOLTIXSESSID=' . $browser->cookie)['status'] === 401, 'URL session IDs ignored');
    expect($browser->request('GET', '/api/auth/me')['json']['data']['user']['role_code'] === 'admin', 'current user resolves database role');
    expect($browser->request('POST', '/api/auth/logout', token: $csrf)['status'] === 403
        && $browser->request('GET', '/api/auth/me')['status'] === 200, 'old CSRF cannot log out authenticated user');
    $stage = 'HTTP employee administration';
    $created = $browser->request('POST', '/api/users', ['employee_code' => 'HTTP-STAFF', 'name' => 'HTTP Staff', 'email' => 'http-staff@voltix.test',
        'role_code' => 'staff', 'password' => $staffPassword], $adminToken);
    expect($created['status'] === 201 && str_contains($created['headers'], 'Location: /api/users/'), 'HTTP employee creation');
    $httpId = $created['json']['data']['user']['id'];
    expect(!str_contains($created['body'], 'password_hash') && !str_contains($created['body'], $staffPassword), 'employee output excludes passwords');
    expect($browser->request('GET', '/api/users/' . $httpId)['status'] === 200, 'HTTP retrieve employee');
    expect($browser->request('GET', '/api/users?role_code=staff&per_page=1')['json']['data']['per_page'] === 1, 'HTTP directory pagination');
    expect($browser->request('GET', '/api/users?q%5B%5D=bad')['status'] === 422, 'array query values rejected');
    expect($browser->request('GET', '/api/users/9223372036854775808')['status'] === 422, 'overflow bigint rejected');
    expect($browser->request('GET', '/api/users/9223372036854775807')['status'] === 404, 'missing employee returns 404');
    expect($browser->request('PATCH', '/api/users/' . $httpId, ['role_code' => 'superadmin'], $adminToken)['status'] === 422, 'HTTP role validation');
    expect($browser->request('PATCH', '/api/users/' . $httpId, ['password_hash' => 'injected'], $adminToken)['status'] === 422, 'hash mass assignment rejected');
    expect($browser->request('PATCH', '/api/users/' . $httpId, ['name' => 'Updated HTTP Staff', 'phone' => '+20 100 555 1111'], $adminToken)['status'] === 200, 'HTTP employee update');
    expect($browser->request('PATCH', '/api/users/' . $httpId, ['email' => strtoupper($adminEmail)], $adminToken)['status'] === 409, 'case-insensitive unique email conflict');
    expect($browser->request('PATCH', '/api/users/' . $actor['id'], ['status' => 'suspended'], $adminToken)['json']['error']['code'] === 'SELF_REMOVAL_FORBIDDEN', 'HTTP self-suspension blocked');
    $staffBrowser = new Browser($base);
    $staffLogin = $staffBrowser->login('http-staff@voltix.test', $staffPassword);
    expect($staffLogin['status'] === 200 && !in_array('users:write', $staffLogin['json']['data']['permissions'], true), 'HTTP Staff login');
    $staffToken = $staffLogin['json']['data']['csrf_token'];
    foreach ([['GET', '/api/users'], ['GET', '/api/users/' . $actor['id']], ['POST', '/api/users'],
        ['PATCH', '/api/users/' . $httpId], ['DELETE', '/api/users/' . $actor['id']]] as [$method, $path]) {
        $response = $staffBrowser->request($method, $path, ['role_code' => 'admin', 'user_id' => $actor['id'], 'permissions' => ['users:write']], $staffToken,
            ['X-Role' => 'admin', 'X-User-Id' => $actor['id']]);
        expect($response['status'] === 403 && $response['json']['error']['code'] === 'FORBIDDEN', 'Staff cannot impersonate Admin on any employee method');
    }
    expect($users->findById($httpId)['role_code'] === 'staff', 'impersonation attempts leave database role unchanged');
    $stage = 'HTTP commerce and concurrent posting';
    require_once __DIR__ . '/commerce.php';
    testCommerce($pdo, $browser, $staffBrowser, $adminToken, $staffToken, (string) $actor['id'], $httpId, new Browser($base));
    $stage = 'HTTP employee deactivation';
    expect($browser->request('DELETE', '/api/users/' . $httpId, token: $adminToken)['json']['data']['user']['status'] === 'suspended', 'DELETE suspends employee');
    expect($users->findById($httpId) !== null && $staffBrowser->request('GET', '/api/auth/me')['status'] === 401, 'deactivation retains history and revokes session');
    $suspendedLogin = $staffBrowser->login('http-staff@voltix.test', $staffPassword);
    expect($suspendedLogin['status'] === 401 && $suspendedLogin['json'] === $invalid['json'], 'suspended account uses generic credential error');
    expect($browser->request('PATCH', '/api/users/' . $httpId, ['status' => 'active'], $adminToken)['status'] === 200, 'employee reactivation');
    expect($staffBrowser->request('GET', '/api/auth/me')['status'] === 401, 'reactivation does not resurrect old session');
    $staffLogin = $staffBrowser->login('http-staff@voltix.test', $staffPassword);
    expect($staffLogin['status'] === 200, 'reactivated employee can sign in again');
    expect($browser->request('DELETE', '/api/users/' . $httpId, token: $adminToken)['status'] === 200, 'suspend without touching existing session');
    expect($browser->request('PATCH', '/api/users/' . $httpId, ['status' => 'active'], $adminToken)['status'] === 200, 'reactivate before old session is used');
    expect($staffBrowser->request('GET', '/api/auth/me')['status'] === 401, 'fast suspend/reactivate cycle still revokes unused old session');
    expect($staffBrowser->login('http-staff@voltix.test', $staffPassword)['status'] === 200, 'fresh login required after suspension cycle');
    $newStaffPassword = bin2hex(random_bytes(16));
    expect($browser->request('PATCH', '/api/users/' . $httpId, ['password' => $newStaffPassword], $adminToken)['status'] === 200, 'Admin resets employee password');
    expect($staffBrowser->request('GET', '/api/auth/me')['status'] === 401, 'password reset revokes employee session');
    expect($staffBrowser->login('http-staff@voltix.test', $staffPassword)['status'] === 401, 'old password rejected after reset');
    expect($staffBrowser->login('http-staff@voltix.test', $newStaffPassword)['status'] === 200, 'new password accepted');
    expect($browser->request('PATCH', '/api/users/' . $httpId, ['role_code' => 'admin'], $adminToken)['status'] === 200, 'Admin can explicitly assign an Admin role');
    expect($staffBrowser->request('GET', '/api/auth/me')['status'] === 401, 'role change requires fresh login');
    expect($browser->request('PATCH', '/api/users/' . $httpId, ['role_code' => 'staff'], $adminToken)['status'] === 200, 'Admin can demote another employee');

    $stage = 'HTTP products, inventory, suppliers, purchasing and settings';
    $categoryResponse = $browser->request('POST', '/api/categories', ['name' => 'QA Electronics'], $adminToken);
    expect($categoryResponse['status'] === 201 && isset($categoryResponse['json']['data']['category']['id']), 'category creation');
    $categoryId = $categoryResponse['json']['data']['category']['id'];
    expect($browser->request('GET', '/api/categories?q=QA')['json']['data']['total'] === 1, 'category search and pagination contract');
    $unusedCategory = $browser->request('POST', '/api/categories', ['name' => 'Unused QA Category'], $adminToken)['json']['data']['category']['id'];
    expect($browser->request('PATCH', '/api/categories/' . $unusedCategory, ['name' => 'Unused QA Category Renamed'], $adminToken)['status'] === 200,
        'category update');
    expect($browser->request('DELETE', '/api/categories/' . $unusedCategory, token: $adminToken)['status'] === 200, 'unreferenced category deletion');
    $supplierBaseline = commerceData($browser->request('GET', '/api/suppliers'), 200, 'suppliers retained from commerce fixtures');
    $existingSupplierIds = array_column($supplierBaseline['items'], 'id');
    $existingActiveSupplierIds = array_column(array_filter($supplierBaseline['items'],
        static fn (array $supplier): bool => $supplier['status'] === 'active'), 'id');
    $supplierResponse = $browser->request('POST', '/api/suppliers', ['name' => 'QA Distribution', 'contact_person' => 'QA Contact',
        'phone' => '+20 100 555 2222', 'email' => 'qa-distribution@voltix.test', 'address' => 'Cairo', 'status' => 'active'], $adminToken);
    expect($supplierResponse['status'] === 201 && isset($supplierResponse['json']['data']['supplier']['id']), 'supplier creation');
    $supplierId = $supplierResponse['json']['data']['supplier']['id'];
    expect($browser->request('PATCH', '/api/suppliers/' . $supplierId, ['contact_person' => 'QA Contact Updated'], $adminToken)['status'] === 200,
        'supplier update');
    $supplierList = $browser->request('GET', '/api/suppliers?status=active');
    expect($supplierList['status'] === 200 && ($supplierList['json']['success'] ?? null) === true
        && isset($supplierList['json']['data']), 'supplier list returns HTTP 200 with the success envelope');
    $supplierData = $supplierList['json']['data'];
    $supplierItems = array_column($supplierData['items'], null, 'id');
    expect($supplierData['total'] === count($existingActiveSupplierIds) + 1 && $supplierData['page'] === 1 && $supplierData['per_page'] === 25
        && array_column($supplierData['items'], 'id') === [...$existingActiveSupplierIds, $supplierId]
        && $supplierItems[$supplierId]['contact_person'] === 'QA Contact Updated', 'supplier list and filter');
    $annexSupplier = $browser->request('POST', '/api/suppliers', ['name' => 'QA Distribution Annex'], $adminToken);
    $inactiveSupplier = $browser->request('POST', '/api/suppliers', ['name' => 'QA Distribution %_!', 'status' => 'inactive'], $adminToken);
    expect($annexSupplier['status'] === 201 && $inactiveSupplier['status'] === 201, 'supplier listing fixtures created');
    $annexSupplierId = $annexSupplier['json']['data']['supplier']['id'];
    $inactiveSupplierId = $inactiveSupplier['json']['data']['supplier']['id'];
    foreach ([
        ['', [...$existingSupplierIds, $supplierId, $inactiveSupplierId, $annexSupplierId], count($existingSupplierIds) + 3, 1, 25],
        ['?status=active', [...$existingActiveSupplierIds, $supplierId, $annexSupplierId], count($existingActiveSupplierIds) + 2, 1, 25],
        ['?status=inactive', [$inactiveSupplierId], 1, 1, 25],
        ['?q=annex&status=active', [$annexSupplierId], 1, 1, 25],
        ['?q=annex&status=inactive', [], 0, 1, 25],
        ['?q=' . rawurlencode('QA Contact Updated'), [$supplierId], 1, 1, 25],
        ['?q=' . rawurlencode('%_!'), [$inactiveSupplierId], 1, 1, 25],
        ['?q=' . rawurlencode("x' OR 1=1 --"), [], 0, 1, 25],
        ['?status=active&q=QA%20Distribution&per_page=1&page=1', [$supplierId], 2, 1, 1],
        ['?status=active&q=QA%20Distribution&per_page=1&page=2', [$annexSupplierId], 2, 2, 1],
        ['?status=active&q=QA%20Distribution&per_page=1&page=3', [], 2, 3, 1],
    ] as [$query, $expectedIds, $total, $page, $perPage]) {
        $listed = $browser->request('GET', '/api/suppliers' . $query);
        expect($listed['status'] === 200 && ($listed['json']['success'] ?? null) === true && isset($listed['json']['data']),
            'supplier listing success envelope for ' . $query);
        $data = $listed['json']['data'];
        expect($data['total'] === $total && $data['page'] === $page && $data['per_page'] === $perPage
            && array_column($data['items'], 'id') === $expectedIds, 'supplier filtering, ordering and pagination for ' . $query);
    }
    foreach (['?status=archived' => 'status', '?status[]=active' => 'status', '?q[]=annex' => 'q',
        '?page=0' => 'page', '?per_page=101' => 'per_page', '?role_code=admin' => 'request'] as $query => $field) {
        $invalidSupplierList = $browser->request('GET', '/api/suppliers' . $query);
        expect($invalidSupplierList['status'] === 422 && $invalidSupplierList['json']['error']['code'] === 'VALIDATION_ERROR'
            && isset($invalidSupplierList['json']['error']['fields'][$field]), 'supplier filter validation for ' . $query);
    }
    $anonymousSuppliers = (new Browser($base))->request('GET', '/api/suppliers?status=active');
    expect($anonymousSuppliers['status'] === 401 && $anonymousSuppliers['json']['error']['code'] === 'UNAUTHENTICATED',
        'supplier listing requires authentication');
    Transaction::run($pdo, static function () use ($pdo, $supplierId): void {
        $pdo->exec('SET LOCAL search_path = pg_catalog');
        $repository = new SupplierRepository($pdo);
        foreach ([
            ['company_name' => ' qa   distribution ', 'email' => '', 'phone' => ''],
            ['company_name' => 'Unmatched company', 'email' => ' QA-DISTRIBUTION@VOLTIX.TEST ', 'phone' => ''],
            ['company_name' => 'Unmatched company', 'email' => '', 'phone' => '0020 (100) 555-2222'],
        ] as $candidate) {
            $matches = $repository->candidates($candidate, true);
            expect(count($matches) === 1 && (string) $matches[0]['id'] === $supplierId,
                'supplier canonical matching does not depend on session search_path');
        }
    });
    foreach ([$annexSupplierId, $inactiveSupplierId] as $fixtureSupplierId) {
        expect($browser->request('DELETE', '/api/suppliers/' . $fixtureSupplierId, token: $adminToken)['status'] === 200,
            'unreferenced supplier listing fixture deleted');
    }
    $productPayload = ['sku' => 'QA-PRODUCT-1', 'name' => 'QA Product One', 'category_id' => $categoryId,
        'supplier_id' => $supplierId, 'price' => '99.90', 'cost' => '50.00', 'low_stock_threshold' => 5,
        'description' => 'Safe disposable integration fixture', 'initial_stock' => 10];
    expect($browser->request('POST', '/api/products', $productPayload, $adminToken)['status'] === 201, 'product creation with opening ledger movement');
    $productResponse = $browser->request('GET', '/api/products?q=QA-PRODUCT-1', extra: ['X-Role' => 'staff']);
    expect($productResponse['status'] === 200, 'product search');
    $adminProduct = $browser->request('GET', '/api/products?q=QA-PRODUCT-1')['json']['data']['items'][0];
    $productId = $adminProduct['id'];
    expect($adminProduct['stock'] === 10 && $adminProduct['cost'] === '50.00' && $adminProduct['supplier_name'] === 'QA Distribution',
        'admin product projection includes cost and supplier details');
    expect($browser->request('GET', '/api/products/9223372036854775807')['status'] === 404, 'missing product returns 404');
    expect($browser->request('POST', '/api/products', ['name' => 'Incomplete'], $adminToken)['status'] === 422, 'product required-field validation');
    expect($browser->request('PATCH', '/api/products/' . $productId, ['stock' => 999], $adminToken)['status'] === 422,
        'product stock is not mass assignable');
    expect($browser->request('PATCH', '/api/products/' . $productId, ['name' => 'QA Product One Updated', 'price' => '101.10'], $adminToken)['status'] === 200,
        'product metadata update');
    expect($browser->request('PATCH', '/api/products/' . $productId, ['status' => 'archived'], $adminToken)['status'] === 200
        && $browser->request('PATCH', '/api/products/' . $productId, ['status' => 'active'], $adminToken)['status'] === 200, 'product archive and restore');
    $productWithoutOpening = $browser->request('POST', '/api/products', ['sku' => 'QA-PRODUCT-2', 'name' => 'QA Product Two',
        'category_id' => $categoryId, 'price' => '20.00', 'cost' => '10.00', 'low_stock_threshold' => 2], $adminToken);
    expect($productWithoutOpening['status'] === 201, 'product without initial stock remains eligible for initial workflow');
    $productTwoId = $productWithoutOpening['json']['data']['product']['id'];
    $initial = $browser->request('POST', '/api/inventory/initial', ['product_id' => $productTwoId, 'quantity' => 4,
        'reason' => 'QA opening count'], $adminToken);
    expect($initial['status'] === 201 && $initial['json']['data']['stock'] === 4, 'initial inventory endpoint');
    expect($browser->request('POST', '/api/inventory/initial', ['product_id' => $productTwoId, 'quantity' => 1,
        'reason' => 'Duplicate opening'], $adminToken)['status'] === 409, 'duplicate initial stock rejected');
    $adjusted = $browser->request('POST', '/api/inventory/adjustments', ['product_id' => $productId, 'quantity_change' => -7,
        'reason' => 'QA count correction', 'reference' => 'QA-ADJUST-1'], $adminToken);
    expect($adjusted['status'] === 201 && $adjusted['json']['data']['stock'] === 3, 'signed stock adjustment');
    $insufficient = $browser->request('POST', '/api/inventory/adjustments', ['product_id' => $productId, 'quantity_change' => -4,
        'reason' => 'Too much stock removal'], $adminToken);
    expect($insufficient['status'] === 409 && $insufficient['json']['error']['code'] === 'INSUFFICIENT_STOCK', 'insufficient stock rejected');
    expect($browser->request('POST', '/api/inventory/adjustments', ['product_id' => '9223372036854775807', 'quantity_change' => 1,
        'reason' => 'Missing product'], $adminToken)['status'] === 404, 'invalid inventory product returns 404');
    $summary = $browser->request('GET', '/api/inventory/summary')['json']['data'];
    expect(array_key_exists('inventory_value', $summary) && array_key_exists('by_category', $summary), 'admin inventory summary includes value');
    expect($browser->request('GET', '/api/inventory?stock_status=low')['json']['data']['total'] >= 1, 'low-stock filtering and alert source');
    $duplicateLines = $browser->request('POST', '/api/stock-receipts', ['supplier_id' => $supplierId, 'delivery_reference' => 'QA-DUP-LINES',
        'items' => [['product_id' => $productId, 'quantity' => 1], ['product_id' => $productId, 'quantity' => 2]]], $adminToken);
    expect($duplicateLines['status'] === 422, 'duplicate receipt lines rejected');
    $beforeReceiveMovements = (int) $pdo->query("SELECT count(*) FROM voltix.stock_movements WHERE movement_type = 'receive'")->fetchColumn();
    $receipt = $browser->request('POST', '/api/stock-receipts', ['supplier_id' => $supplierId, 'delivery_reference' => 'QA-DELIVERY-1',
        'items' => [['product_id' => $productId, 'quantity' => 2], ['product_id' => $productTwoId, 'quantity' => 1]]], $adminToken);
    expect($receipt['status'] === 201 && $receipt['json']['data']['receipt']['state'] === 'posted'
        && count($receipt['json']['data']['receipt']['items']) === 2, 'multi-line receiving posts atomically');
    $receiptId = $receipt['json']['data']['receipt']['id'];
    expect($browser->request('GET', '/api/stock-receipts/' . $receiptId)['json']['data']['receipt']['items'][0]['quantity'] >= 1, 'receipt history detail');
    $beforeFailedReceipt = (int) $pdo->query('SELECT count(*) FROM voltix.stock_receipts')->fetchColumn();
    expect($browser->request('POST', '/api/stock-receipts', ['supplier_id' => $supplierId, 'delivery_reference' => 'QA-ROLLBACK',
        'items' => [['product_id' => '9223372036854775807', 'quantity' => 1]]], $adminToken)['status'] === 422
        && (int) $pdo->query('SELECT count(*) FROM voltix.stock_receipts')->fetchColumn() === $beforeFailedReceipt, 'receiving transaction rollback');
    $movements = $browser->request('GET', '/api/stock-movements?movement_type=receive')['json']['data'];
    expect(array_reduce($movements['items'], static fn (bool $valid, array $movement): bool =>
        $valid && is_string($movement['product_id']), true), 'movement product foreign keys remain JSON strings');
    expect($movements['total'] === $beforeReceiveMovements + 2 && $browser->request('GET', '/api/stock-movements/export')['status'] === 200,
        'movement history preserves commerce receipts and adds both received lines');
    $staffModule = new Browser($base);
    $staffModuleLogin = $staffModule->login('http-staff@voltix.test', $newStaffPassword);
    expect($staffModuleLogin['status'] === 200, 'fresh Staff session for module permissions');
    $staffModuleToken = $staffModuleLogin['json']['data']['csrf_token'];
    $staffProduct = $staffModule->request('GET', '/api/products/' . $productId);
    expect($staffProduct['status'] === 200 && !array_key_exists('cost', $staffProduct['json']['data']['product'])
        && !array_key_exists('supplier_email', $staffProduct['json']['data']['product']), 'Staff product projection hides cost and contacts');
    $staffProductExport = $staffModule->request('GET', '/api/products/export');
    $staffInventoryExport = $staffModule->request('GET', '/api/inventory/export');
    expect($staffProductExport['status'] === 200 && $staffInventoryExport['status'] === 200
        && !str_contains(strtolower($staffProductExport['body'] . $staffInventoryExport['body']), 'supplier_email')
        && !str_contains(strtolower($staffProductExport['body'] . $staffInventoryExport['body']), 'cost'),
        'Staff CSV exports hide supplier contacts and cost fields');
    $staffSummary = $staffModule->request('GET', '/api/inventory/summary');
    expect($staffSummary['status'] === 200 && !array_key_exists('inventory_value', $staffSummary['json']['data']), 'Staff inventory value is hidden');
    expect($staffModule->request('POST', '/api/inventory/adjustments', ['product_id' => $productId, 'quantity_change' => 1,
        'reason' => 'Staff attempt'], $staffModuleToken)['status'] === 403, 'Staff inventory write denied');
    foreach (['/api/suppliers', '/api/suppliers?status=active&q=QA', '/api/suppliers?status=invalid'] as $path) {
        $staffSuppliers = $staffModule->request('GET', $path, extra: ['X-Role' => 'admin', 'X-User-Id' => $actor['id']]);
        expect($staffSuppliers['status'] === 403 && $staffSuppliers['json']['error']['code'] === 'FORBIDDEN',
            'Staff supplier listing denied before validation despite forged identity headers');
    }
    expect($staffModule->request('PATCH', '/api/settings', ['store_name' => 'Not allowed'], $staffModuleToken)['status'] === 403,
        'Staff settings writes denied');
    expect($staffModule->request('GET', '/api/settings')['status'] === 200, 'Staff can read operational settings');
    $settings = $browser->request('PATCH', '/api/settings', ['tax_rate' => '15.25', 'scan_sound' => false], $adminToken);
    expect($settings['status'] === 200 && $settings['json']['data']['settings']['tax_rate'] === '15.25'
        && $settings['json']['data']['settings']['scan_sound'] === false, 'Admin settings update with exact decimals');
    $public = new Browser($base);
    $today = (new DateTimeImmutable('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
    $publicRequest = $public->request('POST', '/api/supplier-requests', ['request_type' => 'products', 'company_name' => 'QA Public Offer',
        'contact_person' => 'Public Contact', 'email' => 'qa-public-offer@voltix.test', 'phone' => '+20 100 555 3333',
        'address' => 'Giza', 'notes' => 'Disposable request', 'product_name' => 'QA Offer Product', 'category_name' => 'Audio',
        'quantity' => 12, 'offered_unit_price_egp' => '499.95', 'expected_delivery_date' => $today]);
    expect($publicRequest['status'] === 201 && $publicRequest['json']['data']['status'] === 'Pending'
        && !array_key_exists('id', $publicRequest['json']['data']), 'public supplier request has restricted response and no CSRF dependency');
    expect($public->request('GET', '/api/supplier-requests')['status'] === 401, 'public supplier requests cannot be enumerated');
    $requestList = $browser->request('GET', '/api/supplier-requests?q=' . rawurlencode('QA Public Offer'))['json']['data'];
    expect($requestList['total'] === 1, 'admin supplier request queue');
    $requestId = $requestList['items'][0]['id'];
    $review = $browser->request('POST', '/api/supplier-requests/' . $requestId . '/review', ['decision' => 'Approved'], $adminToken);
    expect($review['status'] === 200 && $review['json']['data']['request']['status'] === 'Approved'
        && $review['json']['data']['supplier']['name'] === 'QA Public Offer', 'supplier request approval creates a supplier without stock side effects');
    expect($browser->request('POST', '/api/supplier-requests/' . $requestId . '/review', ['decision' => 'Rejected'], $adminToken)['status'] === 409,
        'supplier request review is final');
    $rejectionPublic = $public->request('POST', '/api/supplier-requests', ['request_type' => 'supplier', 'company_name' => 'QA Rejected Supplier',
        'contact_person' => 'Reject Contact', 'email' => 'qa-rejected@voltix.test', 'phone' => '+20 100 555 4444', 'address' => 'Cairo']);
    expect($rejectionPublic['status'] === 201, 'second public supplier request for rejection flow');
    $rejectionId = $browser->request('GET', '/api/supplier-requests?q=' . rawurlencode('QA Rejected Supplier'))['json']['data']['items'][0]['id'];
    $rejection = $browser->request('POST', '/api/supplier-requests/' . $rejectionId . '/review', ['decision' => 'Rejected'], $adminToken);
    expect($rejection['status'] === 200 && $rejection['json']['data']['request']['status'] === 'Rejected'
        && $rejection['json']['data']['supplier'] === null, 'supplier request rejection has no supplier side effect');
    expect($browser->request('POST', '/api/supplier-requests/' . $rejectionId . '/review', ['decision' => 'Approved'], $adminToken)['status'] === 409,
        'rejected request cannot be approved later');
    expect($browser->request('DELETE', '/api/suppliers/' . $supplierId, token: $adminToken)['status'] === 409,
        'referenced supplier deletion is blocked');
    expect($browser->request('DELETE', '/api/products/' . $productId, token: $adminToken)['status'] === 409,
        'product deletion with stock history is blocked');
    expect($browser->request('DELETE', '/api/categories/' . $categoryId, token: $adminToken)['status'] === 409,
        'referenced category deletion is blocked');
    expect($browser->request('PATCH', '/api/settings', ['tax_rate' => '14.00', 'scan_sound' => true], $adminToken)['status'] === 200,
        'settings fixture restored before test completion');

    $stage = 'combined HTTP receiving, checkout, return, inventory and reporting';
    require_once __DIR__ . '/combined.php';
    testCombinedWorkflow($browser, $staffModule, $adminToken, $staffModuleToken, (string) $actor['id'], $httpId);

    $stage = 'HTTP logout and errors';
    $adminReplay = $browser->cookie;
    expect($browser->request('POST', '/api/auth/logout', token: $adminToken)['json']['data']['logged_out'] === true, 'HTTP logout');
    expect($browser->cookie === '' && $browser->request('GET', '/api/auth/me')['status'] === 401, 'logout expires browser cookie');
    $old->cookie = $adminReplay;
    expect($old->request('GET', '/api/auth/me')['status'] === 401, 'logged-out identifier cannot be replayed');
    $loggedAgain = $browser->login($adminEmail, $adminPassword);
    expect($loggedAgain['status'] === 200, 'sign in after logout');
    $secondAdminBrowser = new Browser($base);
    expect($secondAdminBrowser->login($adminEmail, $adminPassword)['status'] === 200, 'new Admin sign-in succeeds');
    expect($browser->request('GET', '/api/auth/me')['status'] === 401, 'new sign-in expires older account session');
    $failure = $browser->request('GET', '/api/test/error');
    expect($failure['status'] === 500 && $failure['json']['error']['code'] === 'INTERNAL_ERROR'
        && !str_contains($failure['body'], 'sentinel'), 'unexpected error sanitized');
    expect((int) $pdo->query("SELECT count(*) FROM information_schema.tables WHERE table_schema = 'voltix' AND table_type = 'BASE TABLE'")->fetchColumn() === 16,
        'existing sixteen-table schema preserved');
    echo $checks . " local PostgreSQL and HTTP integration checks passed.\n";
    if (getenv('VOLTIX_FRONTEND_TESTS') === '1') {
        $stage = 'real browser frontend integration on the disposable database';
        require __DIR__ . '/frontend.php';
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Integration checks stopped during ' . $stage . '. '
        . ($error instanceof RuntimeException && str_starts_with($error->getMessage(), 'FAIL:') ? $error->getMessage() : 'Exception type: ' . $error::class . '. No native exception details printed.') . "\n");
    $failed = true;
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
}
exit(isset($failed) ? 1 : 0);

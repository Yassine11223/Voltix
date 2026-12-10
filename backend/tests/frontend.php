<?php

declare(strict_types=1);

// Included only after integration.php has validated and provisioned its disposable cluster.
TestDatabase::connect();
$frontendActor = $users->findByEmail($adminEmail);
$frontendActor['permissions'] = $users->permissions($frontendActor['role_code']);
$frontendPassword = bin2hex(random_bytes(16));
$frontendStaffPassword = bin2hex(random_bytes(16));
$employees->create($frontendActor, ['employee_code' => 'FRONTEND-ADMIN', 'name' => 'Frontend Admin',
    'email' => 'frontend-admin@voltix.test', 'role_code' => 'admin', 'password' => $frontendPassword]);
// Force more than one actual API page, without any stock or transaction fixture changes.
$frontendServices = new \Voltix\Services(TestDatabase::connectAsRuntime());
$paginationCategory = $frontendServices->products()->createCategory($frontendActor, ['name' => 'Browser pagination']);
for ($index = 1; $index <= 101; $index++) {
    $frontendServices->products()->create($frontendActor, ['sku' => 'BROWSER-PAGE-' . $index,
        'name' => sprintf('Pagination product %03d', $index), 'category_id' => $paginationCategory['id'],
        'price' => '1.00', 'cost' => '0.00']);
}
$process = proc_open(['node', __DIR__ . '/frontend.cjs'],
    [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $frontendPipes, dirname(__DIR__, 2), null,
    ['bypass_shell' => true, 'create_no_window' => true]);
if (!is_resource($process)) {
    throw new RuntimeException('FAIL: Existing Node.js is required for the optional frontend checks.');
}
// Secrets travel through stdin and the browser protocol only, never arguments or logs.
fwrite($frontendPipes[0], json_encode(['base' => $base, 'cluster' => getenv('VOLTIX_TEST_CLUSTER'),
    'adminEmail' => 'frontend-admin@voltix.test', 'adminPassword' => $frontendPassword,
    'staffEmail' => 'frontend-staff@voltix.test', 'staffPassword' => $frontendStaffPassword], JSON_THROW_ON_ERROR));
fclose($frontendPipes[0]);
if (proc_close($process) !== 0) {
    throw new RuntimeException('FAIL: Frontend browser checks failed; see the sanitized check label above.');
}

<?php

declare(strict_types=1);

use Voltix\Database\Transaction;

/** Assertions use the public API unless a fixture needs a historical timestamp or a database lock. */
function commerceData(array $response, int $status, string $label): array
{
    expect($response['status'] === $status && ($response['json']['success'] ?? false),
        $label . ' (received HTTP ' . $response['status'] . ' ' . ($response['json']['error']['code'] ?? '') . ')');
    return $response['json']['data'];
}

function commerceRejected(array $response, array $statuses, string $label): void
{
    expect(in_array($response['status'], $statuses, true) && ($response['json']['success'] ?? true) === false,
        $label . ' (received HTTP ' . $response['status'] . ')');
}

function commerceScalar(PDO $db, string $sql, array $params = []): string
{
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return (string) $statement->fetchColumn();
}

function demoProduct(PDO $db, string $categoryId, string $actorId, string $sku, int $opening): string
{
    $productId = commerceScalar($db, "INSERT INTO voltix.products (sku, name, category_id, price, cost, low_stock_threshold)
        VALUES (?, ?, ?, 1.00, 0.50, 2) RETURNING id", [$sku, $sku, $categoryId]);
    commerceScalar($db, "INSERT INTO voltix.stock_movements (product_id, movement_type, quantity_change, reason, actor_id)
        VALUES (?, 'initial', ?, 'Test opening stock', ?) RETURNING id", [$productId, $opening, $actorId]);
    return $productId;
}

function onHand(PDO $db, string $id): int
{
    return (int) commerceScalar($db, 'SELECT stock FROM voltix.product_inventory WHERE id = ?', [$id]);
}

function returnLine(string $lineId, int $quantity, bool $restock): array
{
    return ['sale_item_id' => $lineId, 'quantity' => $quantity, 'reason' => 'Other', 'restock' => $restock];
}

function historicalSale(PDO $db, string $actor, string $product, string $cairoTime): array
{
    return Transaction::run($db, static function (PDO $db) use ($actor, $product, $cairoTime): array {
        $id = commerceScalar($db, "INSERT INTO voltix.sales (cashier_id, payment_method, sold_at)
            VALUES (?, 'card', CAST(? AS timestamp) AT TIME ZONE 'Africa/Cairo') RETURNING id", [$actor, $cairoTime]);
        $item = commerceScalar($db, 'INSERT INTO voltix.sale_items (sale_id, product_id, quantity) VALUES (?, ?, 1) RETURNING id',
            [$id, $product]);
        commerceScalar($db, "UPDATE voltix.sales SET state = 'posted' WHERE id = ? RETURNING id", [$id]);
        return ['id' => $id, 'line' => $item];
    });
}

function testReceivedInventory(PDO $db, Browser $admin, string $adminToken, string $adminId, string $categoryId): void
{
    $supplier = commerceScalar($db, "INSERT INTO voltix.suppliers (name) VALUES ('Commerce receipt supplier') RETURNING id");
    $product = commerceScalar($db, "INSERT INTO voltix.products (sku, name, category_id, supplier_id, price)
        VALUES ('COM-RECEIVED', 'Original headphones', ?, ?, 42.00) RETURNING id", [$categoryId, $supplier]);
    Transaction::run($db, static function (PDO $db) use ($supplier, $product, $adminId): void {
        $receipt = commerceScalar($db, 'INSERT INTO voltix.stock_receipts (supplier_id, received_by_id)
            VALUES (?, ?) RETURNING id', [$supplier, $adminId]);
        commerceScalar($db, 'INSERT INTO voltix.stock_receipt_items (receipt_id, product_id, quantity) VALUES (?, ?, 1) RETURNING id',
            [$receipt, $product]);
        commerceScalar($db, "UPDATE voltix.stock_receipts SET state = 'posted' WHERE id = ? RETURNING id", [$receipt]);
    });
    expect(onHand($db, $product) === 1, 'physical receiving posts a unit to the shared ledger');
    $cart = ['payment_method' => 'card', 'items' => [['product_id' => $product, 'quantity' => 1]]];
    $sold = commerceData($admin->request('POST', '/api/sales', $cart, $adminToken), 201, 'checkout from received inventory')['sale'];
    expect($sold['total'] === '47.88' && onHand($db, $product) === 0, 'checkout uses the physically received unit');
    $tax = commerceScalar($db, 'SELECT tax_rate FROM voltix.store_settings WHERE id');
    try {
        $db->prepare("UPDATE voltix.products SET name = 'Revised headphones', price = 51.00 WHERE id = ?")->execute([$product]);
        $db->exec('UPDATE voltix.store_settings SET tax_rate = 7.50 WHERE id');
        $receipt = commerceData($admin->request('GET', '/api/sales/' . $sold['id'] . '/receipt'), 200, 'historical sale receipt')['sale'];
        $line = $receipt['items'][0];
        expect($line['product_name'] === 'Original headphones' && $line['unit_price'] === '42.00' && $receipt['tax_rate'] === '14.00'
            && $receipt['tax_amount'] === '5.88' && $receipt['total'] === '47.88',
            'historical receipt retains the catalog name, assessed price and tax at checkout');
        $body = ['sale_id' => $sold['id'], 'refund_method' => 'card', 'items' => [returnLine($line['id'], 1, true)]];
        $refund = commerceData($admin->request('POST', '/api/returns', $body, $adminToken), 201, 'refund after catalog and tax changes')['return'];
        expect($refund['total_refund'] === '47.88' && $refund['items'][0]['product_name'] === 'Original headphones'
            && onHand($db, $product) === 1, 'refund pays the original assessed amount and restores one unit to receiving ledger');
    } finally {
        $db->prepare('UPDATE voltix.store_settings SET tax_rate = ? WHERE id')->execute([$tax]);
    }
}

/** All workers must be blocked inside PostgreSQL before releasing the contended row. */
function racePosts(PDO $db, string $lockSql, string $id, array $actors, string $url, array $body): void
{
    $workers = [];
    $db->beginTransaction();
    try {
        commerceScalar($db, $lockSql, [$id]);
        foreach ($actors as $actor) {
            $worker = proc_open([PHP_BINARY, __DIR__ . '/posting-worker.php', $actor, $url, base64_encode(json_encode($body, JSON_THROW_ON_ERROR))],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', getenv('VOLTIX_TEST_CLUSTER') . '/race.log', 'a']],
                $pipes, null, null, ['bypass_shell' => true, 'create_no_window' => true]);
            expect(is_resource($worker), 'posting worker launched');
            fclose($pipes[0]);
            $workers[] = [$worker, $pipes[1]];
        }
        $deadline = microtime(true) + 4.5;
        do {
            $db->query('SELECT pg_stat_clear_snapshot()')->fetchColumn();
            $waiting = (int) commerceScalar($db, "SELECT count(*) FROM pg_stat_activity
                WHERE datname = current_database() AND application_name = 'voltix-posting-race' AND wait_event_type = 'Lock'");
            if ($waiting === count($actors)) { break; }
            usleep(20000);
        } while (microtime(true) < $deadline);
        expect($waiting === count($actors), 'both posting requests are concurrently waiting for database locks');
        $db->commit();
        $statuses = [];
        foreach ($workers as [$worker, $out]) {
            $statuses[] = (int) stream_get_contents($out);
        }
        sort($statuses);
        expect($statuses === [201, 409], 'only one contested posting commits (HTTP ' . implode(', ', $statuses) . ')');
    } finally {
        if ($db->inTransaction()) { $db->rollBack(); }
        foreach ($workers as [$worker, $out]) {
            fclose($out);
            proc_close($worker);
        }
    }
}

function csvRows(array $response): array
{
    expect($response['status'] === 200 && stripos($response['headers'], 'Content-Type: text/csv') !== false,
        'export has CSV success content type');
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $response['body']);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, escape: '')) !== false) { $rows[] = $row; }
    fclose($stream);
    return $rows;
}

/** Freeze public CSV contracts before moving their response formatting into the controller. */
function testCommerceCsvContracts(Browser $admin, Browser $staff): void
{
    $exports = [
        '/api/sales/export' => ['sales.csv', ['id', 'sale_code', 'state', 'sold_at', 'cashier_id', 'cashier_name', 'customer_name', 'note', 'discount_type', 'discount_value', 'subtotal', 'discount_amount', 'tax_rate', 'tax_amount', 'total', 'currency_symbol', 'payment_method', 'amount_tendered', 'change_due', 'items_count', 'units_sold', 'refunded_total', 'net_total', 'status']],
        '/api/reports/summary/export' => ['voltix-summary.csv', ['sales_count', 'gross_sales', 'refunds', 'net_sales', 'average_sale', 'units_sold']],
        '/api/reports/sales-trend/export' => ['voltix-sales-trend.csv', ['period', 'sales_count', 'gross_sales', 'refunds', 'net_sales']],
        '/api/reports/products/export' => ['voltix-products.csv', ['product_id', 'product_name', 'sku', 'units_sold', 'gross_sales', 'refunds', 'net_sales']],
        '/api/reports/cashiers/export' => ['voltix-cashiers.csv', ['cashier_id', 'cashier_name', 'sales_count', 'gross_sales', 'refunds', 'net_sales']],
        '/api/reports/inventory/export' => ['voltix-inventory.csv', ['product_id', 'sku', 'name', 'stock', 'cost', 'inventory_value']],
    ];
    foreach ($exports as $path => [$filename, $columns]) {
        $response = $admin->request('GET', $path);
        $rows = csvRows($response);
        expect($rows[0] === $columns, $path . ' preserves exact CSV column order');
        expect(stripos($response['headers'], 'Content-Disposition: attachment; filename="' . $filename . '"') !== false,
            $path . ' preserves the download filename');
        foreach (['Cache-Control: no-store', 'X-Content-Type-Options: nosniff', 'Referrer-Policy: no-referrer'] as $header) {
            expect(stripos($response['headers'], $header) !== false, $path . ' preserves ' . $header);
        }
        expect(str_ends_with($response['body'], "\r\n"), $path . ' uses the existing CRLF record ending');
        $head = $admin->request('HEAD', $path);
        expect($head['status'] === 200 && $head['body'] === ''
            && stripos($head['headers'], 'Content-Type: text/csv') !== false
            && stripos($head['headers'], 'Content-Disposition: attachment; filename="' . $filename . '"') !== false,
            $path . ' preserves HEAD status, headers and empty body');
        commerceRejected($staff->request('GET', $path), [403], $path . ' remains admin-only');
        $query = str_contains($path, '/inventory/') ? '?category_id=9223372036854775807' : '?date_to=1999-01-01';
        $empty = csvRows($admin->request('GET', $path . $query));
        expect($empty[0] === $columns, $path . ' preserves column headers without matching records');
        if (str_contains($path, '/summary/')) {
            expect($empty === [$columns, ['0', '0.00', '0.00', '0.00', '0.00', '0']],
                'empty summary CSV preserves the zero aggregate row');
        } else {
            expect($empty === [$columns], $path . ' returns a header-only CSV without matching records');
        }
    }
}

function testCommerceReporting(PDO $db, Browser $admin, Browser $staff, string $adminToken, string $staffToken,
    string $adminId, string $staffId, string $first, string $second, string $saleId, string $categoryId): void
{
    testCommerceCsvContracts($admin, $staff);
    $dashboard = commerceData($admin->request('GET', '/api/dashboard'), 200, 'admin dashboard');
    expect($dashboard['sales_count'] === 2 && $dashboard['gross_sales'] === '4.45' && $dashboard['refunds'] === '3.31'
        && $dashboard['net_sales'] === '1.14' && $dashboard['units_sold'] === 4, 'dashboard totals include each payment and refund once');
    expect($dashboard['inventory_value'] === '1.00' && $dashboard['low_stock_count'] === 1 && $dashboard['out_of_stock_count'] === 1
        && count($dashboard['stock_by_category']) === 1, 'inventory value, low and depleted stock derive from ledger');
    $own = commerceData($staff->request('GET', '/api/dashboard'), 200, 'staff dashboard');
    expect($own['sales_count'] === 1 && $own['gross_sales'] === '3.31' && $own['refunds'] === '3.31'
        && $own['net_sales'] === '0.00' && $own['recent_sales'][0]['id'] === $saleId && count($own['recent_sales']) === 1,
        'staff dashboard includes all refunds against visible sales, including ones processed by admin');
    expect(!preg_match('/"(?:inventory_value|cost|supplier_phone|supplier_email)"\s*:/', json_encode($own, JSON_THROW_ON_ERROR)),
        'staff dashboard contains no costs, valuations or supplier contact data');
    foreach (['/api/reports/summary', '/api/reports/products', '/api/reports/cashiers', '/api/reports/inventory',
        '/api/reports/sales-trend', '/api/reports/summary/export', '/api/sales/export'] as $path) {
        commerceRejected($staff->request('GET', $path), [403], 'staff cannot access storewide report or export');
    }
    $summary = commerceData($admin->request('GET', '/api/reports/summary'), 200, 'summary report');
    expect($summary['sales_count'] === 2 && $summary['average_sale'] === '2.23' && $summary['net_sales'] === '1.14'
        && $summary['units_sold'] === 4, 'average sale uses gross paid, rounded in exact decimal');
    $cashiers = commerceData($admin->request('GET', '/api/reports/cashiers'), 200, 'cashier report');
    $byCashier = array_column($cashiers['items'], null, 'cashier_id');
    expect($byCashier[$staffId]['gross_sales'] === '3.31' && $byCashier[$staffId]['refunds'] === '3.31'
        && $byCashier[$adminId]['net_sales'] === '1.14', 'refunds attributed to original cashier');
    $products = commerceData($admin->request('GET', '/api/reports/products'), 200, 'product report');
    $productRows = array_column($products['items'], null, 'product_id');
    $grossCents = array_sum(array_map(static fn (array $row): int => (int) str_replace('.', '', $row['gross_sales']), $productRows));
    $refundedCents = array_sum(array_map(static fn (array $row): int => (int) str_replace('.', '', $row['refunds']), $productRows));
    expect($grossCents === 445 && $refundedCents === 331 && $productRows[$first]['units_sold'] === 3 && $productRows[$second]['units_sold'] === 1,
        'product allocations reconcile to header payment and refund totals');
    $stock = commerceData($admin->request('GET', '/api/reports/inventory?category_id=' . $categoryId . '&per_page=1'), 200, 'inventory report');
    expect($stock['total'] === 2 && count($stock['items']) === 1 && $stock['items'][0]['cost'] === '0.50'
        && is_int($stock['items'][0]['stock']), 'inventory report filters and paginates actual stock and cost');
    foreach (['summary', 'sales-trend', 'cashiers', 'products', 'inventory'] as $type) {
        $csv = csvRows($admin->request('GET', '/api/reports/' . $type . '/export'));
        expect(count($csv) >= 2 && count($csv[0]) === count($csv[1]), 'report export includes consistent headers and rows for ' . $type);
    }
    $csv = csvRows($admin->request('GET', '/api/sales/export?payment_method=card'));
    expect(count($csv) === 2 && in_array('\'=SUM(1,2) "walk-in"', $csv[1], true),
        'sales CSV applies filters, escapes quotes and neutralizes formula prefixes');
    $head = $admin->request('HEAD', '/api/sales/export');
    expect($head['status'] === 200 && $head['body'] === '' && stripos($head['headers'], 'Content-Type: text/csv') !== false, 'HEAD export has no body');
    commerceRejected($admin->request('GET', '/api/reports/summary?date_from=2026-02-30'), [422], 'report rejects nonexistent date');
    commerceRejected($admin->request('GET', '/api/reports/summary?date_from=2020-01-02&date_to=2020-01-01'), [422], 'reversed date range rejected');

    // Four surrounding timestamps distinguish inclusive Cairo calendar dates from UTC days and a <= midnight end.
    $historicalProduct = demoProduct($db, $categoryId, $adminId, 'COM-HISTORY', 5);
    historicalSale($db, $staffId, $historicalProduct, '2020-02-09 23:59:59');
    $old = historicalSale($db, $staffId, $historicalProduct, '2020-02-10 00:00:00');
    historicalSale($db, $staffId, $historicalProduct, '2020-02-10 23:59:59');
    historicalSale($db, $staffId, $historicalProduct, '2020-02-11 00:00:00');
    $day = '?date_from=2020-02-10&date_to=2020-02-10';
    $history = commerceData($admin->request('GET', '/api/sales' . $day), 200, 'Cairo day sale history');
    expect($history['total'] === 2, 'sale filters include both day boundaries and exclude adjacent dates');
    $eligible = commerceData($admin->request('GET', '/api/sales?returnable_only=true'), 200, 'admin eligible sales');
    expect($eligible['total'] === 1 && $eligible['items'][0]['cashier_id'] === $adminId,
        'eligible sale lookup excludes old sales and fully returned sales');
    $staffEligible = commerceData($staff->request('GET', '/api/sales?returnable_only=true'), 200, 'staff eligible sales');
    expect($staffEligible['total'] === 0, 'staff cannot find other cashiers or older owned sales through the eligible sale lookup');
    foreach (['', '/receipt'] as $suffix) {
        commerceRejected($staff->request('GET', '/api/sales/' . $old['id'] . $suffix), [404], 'staff cannot read an old owned sale');
    }
    $oldReturn = ['sale_id' => $old['id'], 'refund_method' => 'card', 'items' => [returnLine($old['line'], 1, false)]];
    commerceRejected($staff->request('POST', '/api/returns', $oldReturn, $staffToken), [404], 'staff cannot return an old owned sale');
    commerceRejected($admin->request('POST', '/api/returns', $oldReturn, $adminToken), [409], 'admin needs an override after 14 days');
    commerceData($admin->request('POST', '/api/returns', $oldReturn + ['override_return_window' => true], $adminToken), 201, 'authorized admin overrides return window');
    $historic = commerceData($admin->request('GET', '/api/reports/summary' . $day), 200, 'historic period cash flow');
    expect($historic['sales_count'] === 2 && $historic['gross_sales'] === '2.28' && $historic['refunds'] === '0.00'
        && $historic['net_sales'] === '2.28', 'later refund does not reduce earlier cash flow');
    foreach (['day', 'month'] as $groupBy) {
        $trend = commerceData($admin->request('GET', '/api/reports/sales-trend' . $day . '&group_by=' . $groupBy), 200, 'Cairo trend bucket');
        expect(count($trend['items']) === 1 && str_starts_with($trend['items'][0]['period'], '2020-02')
            && $trend['items'][0]['sales_count'] === 2 && $trend['items'][0]['net_sales'] === '2.28', 'trend buckets respect inclusive Cairo days');
    }
    $modern = '?date_from=2021-01-01';
    $periodNow = commerceData($admin->request('GET', '/api/reports/summary' . $modern), 200, 'refund date in later period');
    expect($periodNow['sales_count'] === 2 && $periodNow['gross_sales'] === '4.45' && $periodNow['refunds'] === '4.45'
        && $periodNow['net_sales'] === '0.00', 'later period includes refund on a sale outside selected period');
    $productNow = commerceData($admin->request('GET', '/api/reports/products' . $modern), 200, 'refund-only product');
    $refundOnly = array_column($productNow['items'], null, 'product_id')[$historicalProduct];
    expect($refundOnly['units_sold'] === 0 && $refundOnly['gross_sales'] === '0.00' && $refundOnly['net_sales'] === '-1.14',
        'refund-only product remains visible in selected period');
    $staffNow = commerceData($staff->request('GET', '/api/dashboard' . $modern), 200, 'staff dashboard after old refund');
    expect($staffNow['refunds'] === '3.31' && $staffNow['sales_count'] === 1, 'dashboard excludes current refunds on staff sales outside seven-day visibility');
    $empty = commerceData($admin->request('GET', '/api/reports/summary?date_to=1999-01-01'), 200, 'empty period');
    expect($empty['sales_count'] === 0 && $empty['average_sale'] === '0.00' && $empty['net_sales'] === '0.00', 'empty aggregates have contract types');
}

function testCommerce(PDO $db, Browser $admin, Browser $staff, string $adminToken, string $staffToken,
    string $adminId, string $staffId, Browser $anonymous): void
{
    foreach (['/api/sales', '/api/returns', '/api/dashboard', '/api/reports/summary'] as $path) {
        commerceRejected($anonymous->request('GET', $path), [401], 'business route requires login');
    }
    $categoryId = commerceScalar($db, "INSERT INTO voltix.categories (name) VALUES ('Commerce test') RETURNING id");
    $first = demoProduct($db, $categoryId, $adminId, 'COM-A', 4);
    $second = demoProduct($db, $categoryId, $adminId, 'COM-B', 1);
    $cart = ['items' => [['product_id' => $first, 'quantity' => 2], ['product_id' => $second, 'quantity' => 1]],
        'payment_method' => 'cash', 'amount_tendered' => '5.00', 'discount_type' => 'fixed', 'discount_value' => '0.10'];
    commerceRejected($staff->request('POST', '/api/sales', $cart), [403], 'checkout requires CSRF');
    foreach ([
        $cart + ['cashier_id' => $adminId], $cart + ['total' => '0.00'],
        array_replace($cart, ['items' => [['product_id' => $first, 'quantity' => 1, 'unit_price' => '-1.00']]]),
        array_replace($cart, ['items' => [['product_id' => $first, 'quantity' => 0]]]),
        array_replace($cart, ['items' => [['product_id' => $first, 'quantity' => 1.25]]]),
        array_replace($cart, ['items' => [['product_id' => $first, 'quantity' => '1']]]),
        array_replace($cart, ['items' => [$cart['items'][0], $cart['items'][0]]]),
        array_replace($cart, ['payment_method' => 'wire']),
        array_replace($cart, ['payment_method' => 'card']),
        array_replace($cart, ['amount_tendered' => 5.00]),
        array_diff_key($cart, ['amount_tendered' => true]),
    ] as $bad) {
        commerceRejected($staff->request('POST', '/api/sales', $bad, $staffToken), [422], 'invalid checkout input');
    }
    $objectCart = array_replace($cart, ['items' => (object) $cart['items']]);
    commerceRejected($staff->request('POST', '/api/sales', token: $staffToken, raw: json_encode($objectCart, JSON_THROW_ON_ERROR)),
        [422], 'numeric object keys cannot impersonate a JSON item array');
    commerceRejected($staff->request('POST', '/api/sales', array_replace($cart, ['amount_tendered' => '3.30']), $staffToken),
        [409, 422], 'cash must cover the authoritative total');
    commerceRejected($staff->request('POST', '/api/sales', array_replace($cart, ['discount_value' => '0.31']), $staffToken),
        [403, 409, 422], 'staff fixed discount capped at ten percent');
    $unavailable = $cart;
    $unavailable['items'][1]['quantity'] = 2;
    commerceRejected($staff->request('POST', '/api/sales', $unavailable, $staffToken), [409], 'multi-line sale rejects insufficient stock');
    try {
        $db->exec('UPDATE voltix.store_settings SET prevent_negative_stock = false WHERE id');
        commerceRejected($staff->request('POST', '/api/sales', $unavailable, $staffToken), [409], 'POS checks available quantity even when inventory allows negative stock');
        $db->exec('UPDATE voltix.store_settings SET auto_deduct_stock = false WHERE id');
        commerceRejected($staff->request('POST', '/api/sales', $cart, $staffToken), [409], 'checkout cannot sell without recording a stock deduction');
    } finally {
        $db->exec('UPDATE voltix.store_settings SET prevent_negative_stock = true, auto_deduct_stock = true WHERE id');
    }
    expect(onHand($db, $first) === 4 && onHand($db, $second) === 1
        && commerceScalar($db, 'SELECT count(*) FROM voltix.sales') === '0', 'failed checkout retains original stock and leaves no draft');

    $response = $staff->request('POST', '/api/sales', $cart, $staffToken);
    $saleId = commerceData($response, 201, 'staff cash checkout')['sale']['id'];
    expect(is_string($saleId) && str_contains($response['headers'], 'Location: /api/sales/' . $saleId), 'sale location uses a bigint string ID');
    $detailsResponse = $staff->request('GET', '/api/sales/' . $saleId);
    $sale = commerceData($detailsResponse, 200, 'sale details')['sale'];
    expect(preg_match('/^X-Sale-Version:\s*0\s*$/im', $detailsResponse['headers']) === 1, 'initial sale version has zero processed returns');
    expect($sale['subtotal'] === '3.00' && $sale['discount_amount'] === '0.10' && $sale['tax_amount'] === '0.41'
        && $sale['total'] === '3.31' && $sale['change_due'] === '1.69' && $sale['items_count'] === 2
        && $sale['units_sold'] === 3 && $sale['cashier_id'] === $staffId && $sale['state'] === 'posted',
        'checkout uses catalog price, tax, fixed discount, cashier identity and exact change');
    expect(preg_match('/T.*(?:Z|[+-]\d\d:\d\d)$/D', $sale['sold_at']) === 1, 'sale timestamp includes an RFC 3339 offset');
    $lines = array_column($sale['items'], null, 'product_id');
    expect($lines[$first]['unit_price'] === '1.00' && $lines[$first]['line_total'] === '2.00'
        && $lines[$first]['returnable_quantity'] === 2 && $lines[$second]['returnable_quantity'] === 1,
        'sale items expose snapshots and per-line return eligibility');
    expect(onHand($db, $first) === 2 && onHand($db, $second) === 0, 'posting emits one stock deduction per sold line');
    $receipt = commerceData($staff->request('GET', '/api/sales/' . $saleId . '/receipt'), 200, 'sale receipt');
    expect($receipt['sale']['sale_code'] === $sale['sale_code'] && count($receipt['sale']['items']) === 2
        && $receipt['store']['store_name'] === 'Voltix Electronics', 'sale receipt has store identity and priced lines');

    $adminCart = ['payment_method' => 'card', 'items' => [['product_id' => $first, 'quantity' => 1]],
        'customer_name' => '=SUM(1,2) "walk-in"'];
    $other = commerceData($admin->request('POST', '/api/sales', $adminCart, $adminToken), 201, 'admin card checkout')['sale'];
    expect($other['amount_tendered'] === '1.14' && $other['change_due'] === '0.00', 'card tender is exactly the paid total');
    $own = commerceData($staff->request('GET', '/api/sales?per_page=1'), 200, 'staff sale history');
    expect($own['total'] === 1 && $own['items'][0]['id'] === $saleId, 'staff history contains only their sale');
    commerceRejected($staff->request('GET', '/api/sales?cashier_id=' . $adminId), [403], 'cashier filter cannot widen staff scope');
    foreach (['', '/receipt'] as $suffix) {
        commerceRejected($staff->request('GET', '/api/sales/' . $other['id'] . $suffix), [404], 'other cashier sale is hidden');
    }
    $filtered = commerceData($admin->request('GET', '/api/sales?payment_method=cash&q=' . urlencode($sale['sale_code'])), 200, 'sale search');
    expect($filtered['total'] === 1 && $filtered['items'][0]['id'] === $saleId, 'sale search combines code and payment filters');

    $return = ['sale_id' => $saleId, 'refund_method' => 'cash', 'items' => [returnLine($lines[$first]['id'], 1, true)]];
    commerceRejected($staff->request('POST', '/api/returns', $return), [403], 'return requires CSRF');
    commerceRejected($staff->request('POST', '/api/returns', $return + ['override_return_window' => true], $staffToken), [403],
        'staff cannot override return window');
    $duplicateLine = array_replace($return, ['items' => [$return['items'][0], $return['items'][0]]]);
    commerceRejected($staff->request('POST', '/api/returns', $duplicateLine, $staffToken), [422], 'repeated sale line is rejected');
    $version = ['X-Sale-Version' => '0'];
    $partial = commerceData($staff->request('POST', '/api/returns', $return, $staffToken, $version), 201, 'partial refund');
    expect($partial['return']['total_refund'] === '1.10' && $partial['sale']['status'] === 'partially_returned'
        && $partial['sale']['net_total'] === '2.21' && onHand($db, $first) === 2, 'partial refund prorates payment and restores one unit');
    $replay = $staff->request('POST', '/api/returns', $return, $staffToken, $version);
    commerceRejected($replay, [409], 'retry of still-eligible partial refund is blocked by the sale version');
    expect($replay['json']['error']['code'] === 'TRANSACTION_CONFLICT' && onHand($db, $first) === 2,
        'retry reports a transaction conflict and cannot restore another unit');
    commerceRejected($staff->request('POST', '/api/returns', $return, $staffToken), [409],
        'unversioned replay also prevents an identical partial refund while units are eligible');
    $afterReplay = $staff->request('GET', '/api/sales/' . $saleId);
    $balances = array_column(commerceData($afterReplay, 200, 'sale after duplicate partial request')['sale']['items'], null, 'product_id');
    $partialSales = commerceData($staff->request('GET', '/api/sales?returnable_only=true'), 200, 'partially returned eligible sale');
    expect(array_column($partialSales['items'], 'id') === [$saleId], 'a partially returned owned sale remains eligible');
    expect(preg_match('/^X-Sale-Version:\s*1\s*$/im', $afterReplay['headers']) === 1 && $balances[$first]['returnable_quantity'] === 1,
        'a duplicate partial request leaves one unit eligible and advances the original version only once');
    $tooMany = array_replace($return, ['items' => [returnLine($lines[$first]['id'], 2, true)]]);
    commerceRejected($staff->request('POST', '/api/returns', $tooMany, $staffToken), [409], 'previously returned unit cannot be refunded twice');
    $otherSale = commerceData($admin->request('GET', '/api/sales/' . $other['id']), 200, 'other sale detail')['sale'];
    $wrongSale = array_replace($return, ['items' => [returnLine($otherSale['items'][0]['id'], 1, true)]]);
    commerceRejected($staff->request('POST', '/api/returns', $wrongSale, $staffToken), [404, 409, 422], 'line from a different sale is rejected');
    $otherReturn = array_replace($wrongSale, ['sale_id' => $other['id']]);
    commerceRejected($staff->request('POST', '/api/returns', $otherReturn, $staffToken), [404], 'other cashier sale cannot be refunded by staff');
    $db->prepare("UPDATE voltix.products SET status = 'archived' WHERE id = ?")->execute([$second]);
    $inventory = commerceData($admin->request('GET', '/api/reports/inventory?category_id=' . $categoryId), 200, 'full inventory ledger report');
    expect(array_key_exists($second, array_column($inventory['items'], null, 'product_id')), 'inventory report includes archived catalog balances');
    $final = array_replace($return, ['items' => [returnLine($lines[$first]['id'], 1, false), returnLine($lines[$second]['id'], 1, true)]]);
    $completed = commerceData($admin->request('POST', '/api/returns', $final, $adminToken), 201, 'full remaining refund');
    expect($completed['return']['total_refund'] === '2.21' && $completed['sale']['refunded_total'] === '3.31'
        && $completed['sale']['net_total'] === '0.00' && $completed['sale']['status'] === 'fully_returned',
        'final refund reconciles the last cent to the paid balance');
    $refundId = $completed['return']['id'];
    $refundReceipt = commerceData($admin->request('GET', '/api/returns/' . $refundId . '/receipt'), 200, 'refund receipt');
    expect(count($refundReceipt['return']['items']) === 2 && array_column($refundReceipt['return']['items'], 'restock') === [false, false]
        && $refundReceipt['store']['store_name'] === 'Voltix Electronics' && onHand($db, $first) === 2 && onHand($db, $second) === 0,
        'archived products and non-restock returns issue no inventory movement');
    commerceRejected($admin->request('POST', '/api/returns', $final, $adminToken), [409], 'repeat final refund is rejected');
    $returnHistory = commerceData($staff->request('GET', '/api/returns?sale_id=' . $saleId), 200, 'staff refund history');
    expect($returnHistory['total'] === 1 && $returnHistory['items'][0]['id'] === $partial['return']['id'],
        'staff refund history contains only personally processed refunds');
    $linked = commerceData($staff->request('GET', '/api/sales/' . $saleId . '/receipt'), 200, 'staff receipt after admin return')['sale'];
    expect(array_column($linked['returns'], 'id') === [$partial['return']['id']] && $linked['refunded_total'] === '3.31',
        'staff linked return details respect processor visibility while original sale balances include every posted refund');
    commerceRejected($staff->request('GET', '/api/returns?processed_by_id=' . $adminId), [403], 'processor filter cannot widen staff scope');
    commerceRejected($staff->request('GET', '/api/returns/' . $refundId), [404], 'other processor refund hidden');
    $db->prepare("UPDATE voltix.products SET status = 'active' WHERE id = ?")->execute([$second]);
    testCommerceReporting($db, $admin, $staff, $adminToken, $staffToken, $adminId, $staffId, $first, $second, $saleId, $categoryId);
    testReceivedInventory($db, $admin, $adminToken, $adminId, $categoryId);

    $batchProducts = [demoProduct($db, $categoryId, $adminId, 'COM-PARTIAL-A', 3),
        demoProduct($db, $categoryId, $adminId, 'COM-PARTIAL-B', 3)];
    $batchCart = ['payment_method' => 'card',
        'items' => array_map(static fn (string $id): array => ['product_id' => $id, 'quantity' => 3], $batchProducts)];
    $batchId = commerceData($staff->request('POST', '/api/sales', $batchCart, $staffToken), 201, 'repeated partial return fixture')['sale']['id'];
    $batchSale = commerceData($staff->request('GET', '/api/sales/' . $batchId), 200, 'priced batch sale')['sale'];
    $batchReturn = ['sale_id' => $batchId, 'refund_method' => 'card',
        'items' => array_map(static fn (array $line): array => returnLine($line['id'], 1, true), $batchSale['items'])];
    commerceData($staff->request('POST', '/api/returns', $batchReturn, $staffToken), 201, 'first unversioned partial of each line');
    $reordered = array_replace($batchReturn, ['items' => array_reverse($batchReturn['items'])]);
    commerceRejected($staff->request('POST', '/api/returns', $reordered, $staffToken), [409],
        'reordering lines cannot replay an unversioned partial refund');
    $freshDetails = $staff->request('GET', '/api/sales/' . $batchId);
    $remaining = commerceData($freshDetails, 200, 'refreshed eligibility after unversioned replay')['sale']['items'];
    expect(array_column($remaining, 'returnable_quantity') === [2, 2]
        && preg_match('/^X-Sale-Version:\s*(\d+)\s*$/im', $freshDetails['headers'], $match) === 1,
        'reordered replay leaves the same balances and provides a fresh sale version');
    $intentional = commerceData($staff->request('POST', '/api/returns', $batchReturn, $staffToken, ['X-Sale-Version' => $match[1]]),
        201, 'another identical partial refund with a freshly observed version');
    expect($intentional['sale']['refunded_total'] === '4.56' && array_map(static fn (string $id): int => onHand($db, $id), $batchProducts) === [2, 2],
        'fresh version allows deliberate refund of the next units exactly once');

    $secondAdmin = commerceData($admin->request('POST', '/api/users', ['employee_code' => 'COM-RACE',
        'email' => 'commerce-race@voltix.test', 'name' => 'Concurrent cashier', 'role_code' => 'admin',
        'password' => bin2hex(random_bytes(16))], $adminToken), 201, 'independent concurrent cashier')['user']['id'];
    $contended = demoProduct($db, $categoryId, $adminId, 'COM-RACE', 1);
    $raceSale = ['payment_method' => 'card', 'items' => [['product_id' => $contended, 'quantity' => 1]]];
    racePosts($db, 'SELECT id FROM voltix.products WHERE id = ? FOR UPDATE', $contended, [$adminId, $secondAdmin], '/api/sales', $raceSale);
    expect(onHand($db, $contended) === 0 && commerceScalar($db, 'SELECT count(*) FROM voltix.sale_items WHERE product_id = ?', [$contended]) === '1',
        'simultaneous checkouts consume the last unit exactly once');
    $readRace = $db->prepare('SELECT id, sale_id FROM voltix.sale_items WHERE product_id = ?');
    $readRace->execute([$contended]);
    $raceLine = $readRace->fetch();
    $raceRefund = ['sale_id' => (string) $raceLine['sale_id'], 'refund_method' => 'card', 'items' => [returnLine((string) $raceLine['id'], 1, true)]];
    racePosts($db, 'SELECT id FROM voltix.sales WHERE id = ? FOR UPDATE', $raceRefund['sale_id'], [$adminId, $secondAdmin], '/api/returns', $raceRefund);
    expect(onHand($db, $contended) === 1 && commerceScalar($db, 'SELECT sum(total_refund) FROM voltix.returns WHERE sale_id = ?', [$raceRefund['sale_id']]) === '1.14',
        'concurrent attempt to refund the last unit pays and restocks only once');
}

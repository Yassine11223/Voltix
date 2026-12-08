<?php

declare(strict_types=1);

/** Both implementations operate on the same fixtures through the authenticated HTTP API. */
function testCombinedWorkflow(Browser $admin, Browser $staff, string $adminToken, string $staffToken,
    string $adminId, string $staffId): void
{
    $cents = static fn (string $amount): int => (int) str_replace('.', '', $amount);
    $settings = commerceData($admin->request('GET', '/api/settings'), 200, 'combined original settings')['settings'];
    $restore = array_intersect_key($settings, array_flip(['tax_rate', 'prevent_negative_stock', 'auto_deduct_stock']));
    $before = commerceData($admin->request('GET', '/api/reports/summary'), 200, 'combined financial baseline');
    $dashboardBefore = commerceData($admin->request('GET', '/api/dashboard'), 200, 'combined inventory baseline');
    $cashiersBefore = commerceData($admin->request('GET', '/api/reports/cashiers?per_page=100'), 200, 'combined cashier baseline');
    $cashierBefore = array_column($cashiersBefore['items'], null, 'cashier_id')[$staffId];

    try {
        commerceData($admin->request('PATCH', '/api/settings', ['tax_rate' => '10.00',
            'prevent_negative_stock' => true, 'auto_deduct_stock' => true], $adminToken), 200, 'configure combined POS through settings API');
        $category = commerceData($admin->request('POST', '/api/categories', ['name' => 'Combined HTTP workflow'], $adminToken),
            201, 'combined category')['category']['id'];
        $supplier = commerceData($admin->request('POST', '/api/suppliers', ['name' => 'Combined HTTP Supplier',
            'email' => 'combined-supplier@voltix.test'], $adminToken), 201, 'combined supplier')['supplier']['id'];
        $speaker = commerceData($admin->request('POST', '/api/products', ['sku' => 'COMBINED-SPEAKER',
            'name' => 'Combined Speaker', 'category_id' => $category, 'supplier_id' => $supplier,
            'price' => '20.00', 'cost' => '8.00', 'description' => '=SUM(1,2) "offer"'], $adminToken),
            201, 'combined speaker with no opening movement')['product']['id'];
        $cable = commerceData($admin->request('POST', '/api/products', ['sku' => 'COMBINED-CABLE',
            'name' => 'Combined Cable', 'category_id' => $category, 'supplier_id' => $supplier,
            'price' => '5.00', 'cost' => '2.00'], $adminToken), 201, 'combined cable with no opening movement')['product']['id'];
        $empty = commerceData($admin->request('GET', '/api/inventory?category_id=' . $category), 200, 'combined empty inventory');
        expect($empty['total'] === 2 && array_column($empty['items'], 'stock') === [0, 0], 'new catalog entries have no stock before receiving');

        $delivery = ['supplier_id' => $supplier, 'delivery_reference' => 'COMBINED-DELIVERY',
            'items' => [['product_id' => $speaker, 'quantity' => 10], ['product_id' => $cable, 'quantity' => 4]]];
        commerceRejected($staff->request('POST', '/api/stock-receipts', $delivery, $staffToken), [403], 'cashier cannot receive supplier stock');
        $receipt = commerceData($admin->request('POST', '/api/stock-receipts', $delivery, $adminToken), 201, 'combined physical receiving')['receipt'];
        expect($receipt['state'] === 'posted' && $receipt['received_by_id'] === $adminId && count($receipt['items']) === 2,
            'combined receipt commits both lines with the authenticated receiver');
        $receiptRead = commerceData($admin->request('GET', '/api/stock-receipts/' . $receipt['id']), 200, 'combined receipt history')['receipt'];
        expect(array_column($receiptRead['items'], 'quantity') === [10, 4], 'receipt history retains both received quantities');
        $received = commerceData($admin->request('GET', '/api/inventory/summary?category_id=' . $category), 200, 'combined received inventory');
        expect($received['total_units'] === 14 && $received['inventory_value'] === '88.00', 'receiving feeds the catalog inventory ledger and valuation');

        $tooMany = ['payment_method' => 'card', 'items' => [['product_id' => $speaker, 'quantity' => 11]]];
        $rejected = $staff->request('POST', '/api/sales', $tooMany, $staffToken);
        commerceRejected($rejected, [409], 'combined checkout cannot oversell received stock');
        expect($rejected['json']['error']['code'] === 'INSUFFICIENT_STOCK', 'combined oversell preserves the stock conflict contract');
        $cart = ['payment_method' => 'cash', 'amount_tendered' => '100.00',
            'items' => [['product_id' => $speaker, 'quantity' => 3], ['product_id' => $cable, 'quantity' => 2]]];
        $sale = commerceData($staff->request('POST', '/api/sales', $cart, $staffToken), 201, 'combined staff checkout')['sale'];
        expect($sale['cashier_id'] === $staffId && $sale['subtotal'] === '70.00' && $sale['tax_rate'] === '10.00'
            && $sale['tax_amount'] === '7.00' && $sale['total'] === '77.00' && $sale['change_due'] === '23.00',
            'checkout consumes catalog prices and operational settings with exact totals and cashier attribution');
        $detail = $staff->request('GET', '/api/sales/' . $sale['id']);
        $saleItems = array_column(commerceData($detail, 200, 'combined sale detail')['sale']['items'], null, 'product_id');
        expect(preg_match('/^X-Sale-Version:\s*0\s*$/im', $detail['headers']) === 1, 'combined sale exposes its initial return version');
        $afterSale = commerceData($admin->request('GET', '/api/inventory?category_id=' . $category), 200, 'combined inventory after checkout');
        $saleStock = array_column($afterSale['items'], 'stock', 'id');
        expect($saleStock[$speaker] === 7 && $saleStock[$cable] === 2, 'checkout deducts both lines from received inventory');

        commerceData($admin->request('PATCH', '/api/products/' . $speaker, ['price' => '25.00'], $adminToken), 200, 'change catalog price after checkout');
        commerceData($admin->request('PATCH', '/api/settings', ['tax_rate' => '7.50'], $adminToken), 200, 'change operational tax after checkout');
        $return = ['sale_id' => $sale['id'], 'refund_method' => 'cash',
            'items' => [returnLine($saleItems[$speaker]['id'], 1, true), returnLine($saleItems[$cable]['id'], 1, false)]];
        $refund = commerceData($staff->request('POST', '/api/returns', $return, $staffToken, ['X-Sale-Version' => '0']),
            201, 'combined partial return')['return'];
        expect($refund['processed_by_id'] === $staffId && $refund['total_refund'] === '27.50',
            'return refunds the saved prices and tax despite later catalog and settings changes');
        $refundDetail = commerceData($staff->request('GET', '/api/returns/' . $refund['id']), 200, 'combined return detail')['return'];
        $refundItems = array_column($refundDetail['items'], null, 'sale_item_id');
        expect($refundItems[$saleItems[$speaker]['id']]['refund_amount'] === '22.00'
            && $refundItems[$saleItems[$speaker]['id']]['restock'] === true
            && $refundItems[$saleItems[$cable]['id']]['refund_amount'] === '5.50'
            && $refundItems[$saleItems[$cable]['id']]['restock'] === false, 'combined return preserves per-line refund and restock choices');
        $replay = $staff->request('POST', '/api/returns', $return, $staffToken, ['X-Sale-Version' => '0']);
        commerceRejected($replay, [409], 'combined return replay is rejected');
        expect($replay['json']['error']['code'] === 'TRANSACTION_CONFLICT', 'combined return retry cannot refund or restock twice');
        $saleReceipt = commerceData($staff->request('GET', '/api/sales/' . $sale['id'] . '/receipt'), 200, 'combined sale receipt after return')['sale'];
        expect($saleReceipt['total'] === '77.00' && $saleReceipt['tax_rate'] === '10.00' && $saleReceipt['refunded_total'] === '27.50'
            && $saleReceipt['net_total'] === '49.50' && $saleReceipt['status'] === 'partially_returned',
            'saved sale receipt reconciles the posted return and retains its original tax snapshot');

        $stock = commerceData($admin->request('GET', '/api/inventory?category_id=' . $category), 200, 'combined inventory after return');
        $stockById = array_column($stock['items'], null, 'id');
        expect($stockById[$speaker]['stock'] === 8 && $stockById[$cable]['stock'] === 2,
            'only the selected return line restores inventory');
        $inventorySummary = commerceData($admin->request('GET', '/api/inventory/summary?category_id=' . $category), 200, 'combined final inventory summary');
        expect($inventorySummary['total_products'] === 2 && $inventorySummary['total_units'] === 10
            && $inventorySummary['inventory_value'] === '68.00', 'catalog inventory summary reconciles receiving, checkout and selected restocking');
        $ledger = commerceData($admin->request('GET', '/api/stock-movements?product_id=' . $speaker), 200, 'combined speaker ledger');
        $movements = array_reverse($ledger['items']);
        expect($ledger['total'] === 3 && array_column($movements, 'movement_type') === ['receive', 'sale', 'return']
            && array_column($movements, 'quantity_change') === [10, -3, 1]
            && array_column($movements, 'stock_before') === [0, 10, 7] && array_column($movements, 'stock_after') === [10, 7, 8],
            'one ledger records the complete receiving, sale and return sequence without duplicate movements');
        $receiptItems = array_column($receiptRead['items'], null, 'product_id');
        expect($movements[0]['receipt_item_id'] === $receiptItems[$speaker]['id']
            && $movements[1]['sale_item_id'] === $saleItems[$speaker]['id']
            && $movements[2]['return_item_id'] === $refundItems[$saleItems[$speaker]['id']]['id'], 'combined ledger links each source document line');
        $cableLedger = commerceData($admin->request('GET', '/api/stock-movements?product_id=' . $cable), 200, 'combined non-restocked ledger');
        expect($cableLedger['total'] === 2 && array_column(array_reverse($cableLedger['items']), 'quantity_change') === [4, -2],
            'non-restocked refund creates no stock movement');

        $report = commerceData($admin->request('GET', '/api/reports/inventory?category_id=' . $category), 200, 'combined inventory report');
        $reportById = array_column($report['items'], null, 'product_id');
        expect($report['total'] === 2 && $reportById[$speaker]['stock'] === 8 && $reportById[$speaker]['inventory_value'] === '64.00'
            && $reportById[$cable]['stock'] === 2 && $reportById[$cable]['inventory_value'] === '4.00',
            'commerce inventory report agrees with catalog stock and valuation');
        $after = commerceData($admin->request('GET', '/api/reports/summary'), 200, 'combined final financial report');
        expect($after['sales_count'] === $before['sales_count'] + 1 && $after['units_sold'] === $before['units_sold'] + 5
            && $cents($after['gross_sales']) - $cents($before['gross_sales']) === 7700
            && $cents($after['refunds']) - $cents($before['refunds']) === 2750
            && $cents($after['net_sales']) - $cents($before['net_sales']) === 4950,
            'financial summary counts the combined sale and refund once in exact cents');
        $productReport = commerceData($admin->request('GET', '/api/reports/products?per_page=100'), 200, 'combined product financial report');
        $productRows = array_column($productReport['items'], null, 'product_id');
        expect($productRows[$speaker]['units_sold'] === 3 && $productRows[$speaker]['gross_sales'] === '66.00'
            && $productRows[$speaker]['refunds'] === '22.00' && $productRows[$speaker]['net_sales'] === '44.00'
            && $productRows[$cable]['gross_sales'] === '11.00' && $productRows[$cable]['refunds'] === '5.50',
            'product report allocates original payments and refunds to the catalog products');
        $cashiers = commerceData($admin->request('GET', '/api/reports/cashiers?per_page=100'), 200, 'combined final cashier report');
        $cashier = array_column($cashiers['items'], null, 'cashier_id')[$staffId];
        expect($cashier['sales_count'] === $cashierBefore['sales_count'] + 1
            && $cents($cashier['gross_sales']) - $cents($cashierBefore['gross_sales']) === 7700
            && $cents($cashier['refunds']) - $cents($cashierBefore['refunds']) === 2750,
            'cashier report attributes the combined sale and refund to the authenticated seller');
        $trend = commerceData($admin->request('GET', '/api/reports/sales-trend?group_by=day'), 200, 'combined sales trend');
        expect(array_sum(array_column($trend['items'], 'sales_count')) === $after['sales_count']
            && array_sum(array_map(static fn (array $row): int => $cents($row['net_sales']), $trend['items'])) === $cents($after['net_sales']),
            'sales trend reconciles period cash flow with the summary report');
        $dashboard = commerceData($admin->request('GET', '/api/dashboard'), 200, 'combined final dashboard');
        expect($dashboard['gross_sales'] === $after['gross_sales'] && $dashboard['refunds'] === $after['refunds']
            && $dashboard['net_sales'] === $after['net_sales'] && $dashboard['total_products'] === $dashboardBefore['total_products'] + 2
            && $dashboard['total_units'] === $dashboardBefore['total_units'] + 10
            && $cents($dashboard['inventory_value']) - $cents($dashboardBefore['inventory_value']) === 6800,
            'dashboard agrees with both financial reports and the shared stock ledger');

        $csv = csvRows($admin->request('GET', '/api/reports/inventory/export?category_id=' . $category));
        $csvProducts = [];
        foreach (array_slice($csv, 1) as $row) { $csvProducts[$row[0]] = array_combine($csv[0], $row); }
        expect(count($csvProducts) === 2 && $csvProducts[$speaker]['stock'] === '8' && $csvProducts[$speaker]['inventory_value'] === '64.00'
            && $csvProducts[$cable]['stock'] === '2', 'inventory report CSV agrees with final API balances');
        $movementCsv = csvRows($admin->request('GET', '/api/stock-movements/export?product_id=' . $speaker));
        $quantityColumn = array_search('quantity_change', $movementCsv[0], true);
        expect(array_column(array_slice($movementCsv, 1), $quantityColumn) === ['1', '-3', '10'],
            'shared CSV preserves signed ledger quantities after merging both implementations');
        $staffProducts = csvRows($staff->request('GET', '/api/products/export?category_id=' . $category));
        $descriptionColumn = array_search('description', $staffProducts[0], true);
        expect(in_array("'=SUM(1,2) \"offer\"", array_column(array_slice($staffProducts, 1), $descriptionColumn), true)
            && !in_array('cost', $staffProducts[0], true) && !in_array('supplier_email', $staffProducts[0], true),
            'catalog export shares CSV formula protection and preserves Staff field restrictions');
        $staffSummary = commerceData($staff->request('GET', '/api/inventory/summary?category_id=' . $category), 200, 'combined Staff inventory summary');
        expect($staffSummary['total_units'] === 10 && !array_key_exists('inventory_value', $staffSummary),
            'Staff can reconcile stock while valuation remains protected');
        commerceRejected($staff->request('GET', '/api/reports/inventory?category_id=' . $category), [403], 'Staff remains barred from inventory valuation reports');
    } finally {
        commerceData($admin->request('PATCH', '/api/settings', $restore, $adminToken), 200, 'restore combined settings fixture');
    }
}

-- Optional demonstration data, for a fresh REVIEW database only. Run after schema.sql.
-- Rerunning fails without modifying existing business data. Nothing is overwritten.
-- The two bcrypt cost-12 hashes were generated locally from independent CSPRNG
-- 32-byte secrets; those secrets were discarded. No known login password is seeded.
-- Configure your own local passwords/hashes as described in README.md.
BEGIN;
SET LOCAL search_path = voltix, pg_catalog;
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '30s';

DO $$
DECLARE admin_id bigint; staff_id bigint; tech_id bigint; nova_id bigint; circuit_id bigint;
    receipt_id bigint; first_sale bigint; second_sale bigint; third_sale bigint;
    first_return bigint; second_return bigint; request_id bigint;
BEGIN
    PERFORM pg_advisory_xact_lock(8611, 2);
    IF EXISTS (SELECT 1 FROM users) OR EXISTS (SELECT 1 FROM categories)
       OR EXISTS (SELECT 1 FROM products) OR EXISTS (SELECT 1 FROM suppliers)
       OR EXISTS (SELECT 1 FROM supplier_requests) OR EXISTS (SELECT 1 FROM sales)
       OR EXISTS (SELECT 1 FROM returns) OR EXISTS (SELECT 1 FROM stock_receipts)
       OR EXISTS (SELECT 1 FROM stock_movements) THEN
        RAISE EXCEPTION 'seed.sql requires an empty business dataset; existing data has been preserved';
    END IF;

    INSERT INTO users(employee_code, name, email, password_hash, role_code)
    VALUES ('EMP-001', 'Store Administrator', 'admin@voltix.test',
        '$2a$12$7Pbk40AK2TK2wqfmboTcQe6lv9bMuNOha/1A8KECZC43f5p4Kt4bS', 'admin')
    RETURNING id INTO admin_id;
    INSERT INTO users(employee_code, name, email, password_hash, role_code)
    VALUES ('EMP-002', 'Front Cashier Staff', 'staff@voltix.test',
        '$2a$12$IMatcv8RmGiI7f3rWenuNeUut8/09HClBrsMgeHdRydb4wm0Wd8oG', 'staff')
    RETURNING id INTO staff_id;

    INSERT INTO categories(name) VALUES ('Smartphones'), ('Laptops'), ('Tablets'), ('Accessories'),
        ('Audio'), ('Gaming'), ('Smart Home'), ('Cameras'), ('Storage'), ('Networking');
    INSERT INTO suppliers(name, contact_person, phone, email, address)
    VALUES ('TechSource Ltd', 'Maya Hassan', '+20 100 555 0101', 'maya@techsource.example', 'Cairo, Egypt')
    RETURNING id INTO tech_id;
    INSERT INTO suppliers(name, contact_person, phone, email, address)
    VALUES ('Nova Distribution', 'Omar Adel', '+20 100 555 0102', 'sales@nova.example', 'Cairo, Egypt')
    RETURNING id INTO nova_id;
    INSERT INTO suppliers(name, contact_person, phone, email, address)
    VALUES ('Circuit Hub', 'Lina Samir', '+20 100 555 0103', 'hello@circuithub.example', 'Cairo, Egypt')
    RETURNING id INTO circuit_id;

    INSERT INTO products(sku, name, category_id, supplier_id, price, cost, low_stock_threshold, status)
    SELECT v.sku, v.name, c.id,
        CASE v.supplier WHEN 'tech' THEN tech_id WHEN 'nova' THEN nova_id ELSE circuit_id END,
        v.price, v.cost, v.threshold, v.status
    FROM (VALUES
        ('APL-IP15-128', 'iPhone 15 128GB', 'Smartphones', 'tech', 799.99, 650, 5, 'active'),
        ('ANK-HUB-8IN1', 'USB-C Hub 8-in-1', 'Accessories', 'circuit', 49.99, 22, 10, 'active'),
        ('UGR-GAN-65W', '65W GaN Charger', 'Accessories', 'circuit', 39.99, 18, 10, 'active'),
        ('SNY-PS5-SLIM', 'PS5 Slim Disc', 'Gaming', 'nova', 499.99, 410, 3, 'active'),
        ('NET-CAT6-10M', 'Cat6 Cable 10m', 'Networking', 'tech', 12.99, 6, 20, 'active'),
        ('SNY-WH1000XM5', 'WH-1000XM5', 'Audio', 'circuit', 349.99, 260, 4, 'active'),
        ('APL-MBA-M3', 'MacBook Air M3', 'Laptops', 'tech', 1199.99, 920, 3, 'active'),
        ('BEL-WCHG-PAD', 'Wireless Charging Pad', 'Accessories', 'nova', 29.99, 15, 5, 'archived')
    ) AS v(sku, name, category, supplier, price, cost, threshold, status)
    JOIN categories c ON c.name = v.category;

    INSERT INTO stock_movements(product_id, movement_type, quantity_change, reason, actor_id)
    SELECT p.id, 'initial', v.quantity, 'Opening demonstration stock', admin_id
    FROM (VALUES ('APL-IP15-128',24), ('ANK-HUB-8IN1',42), ('UGR-GAN-65W',8), ('SNY-PS5-SLIM',0),
                 ('NET-CAT6-10M',80), ('SNY-WH1000XM5',2), ('APL-MBA-M3',7), ('BEL-WCHG-PAD',0)) v(sku,quantity)
    JOIN products p ON p.sku = v.sku ORDER BY p.id;

    -- A two-item delivery is distinct from approving an offer.
    INSERT INTO stock_receipts(supplier_id, received_by_id, delivery_reference)
    VALUES (tech_id, admin_id, 'DEMO-DELIVERY-001') RETURNING id INTO receipt_id;
    INSERT INTO stock_receipt_items(receipt_id, product_id, quantity)
    SELECT receipt_id, p.id, v.quantity FROM (VALUES ('ANK-HUB-8IN1',5), ('NET-CAT6-10M',10)) v(sku,quantity)
    JOIN products p ON p.sku = v.sku;
    UPDATE stock_receipts SET state = 'posted' WHERE id = receipt_id;

    INSERT INTO sales(cashier_id, sold_at, discount_type, discount_value, payment_method, customer_name)
    VALUES (staff_id, CURRENT_TIMESTAMP - interval '2 days', 'percent', 5, 'card', 'Demo customer')
    RETURNING id INTO first_sale;
    INSERT INTO sale_items(sale_id, product_id, quantity)
    SELECT first_sale, p.id, v.quantity FROM (VALUES ('APL-IP15-128',1), ('ANK-HUB-8IN1',2)) v(sku,quantity)
    JOIN products p ON p.sku = v.sku;
    UPDATE sales SET state = 'posted' WHERE id = first_sale;

    INSERT INTO sales(cashier_id, payment_method, amount_tendered)
    VALUES (admin_id, 'cash', 500) RETURNING id INTO second_sale;
    INSERT INTO sale_items(sale_id, product_id, quantity)
    SELECT second_sale, id, 1 FROM products WHERE sku = 'SNY-WH1000XM5';
    UPDATE sales SET state = 'posted' WHERE id = second_sale;

    INSERT INTO sales(cashier_id, discount_type, discount_value, payment_method, amount_tendered)
    VALUES (staff_id, 'fixed', 1, 'cash', 100) RETURNING id INTO third_sale;
    INSERT INTO sale_items(sale_id, product_id, quantity)
    SELECT third_sale, id, 3 FROM products WHERE sku = 'NET-CAT6-10M';
    UPDATE sales SET state = 'posted' WHERE id = third_sale;

    INSERT INTO returns(sale_id, processed_by_id, refund_method, note)
    VALUES (first_sale, staff_id, 'card', 'One hub returned; the phone and other hub were kept.')
    RETURNING id INTO first_return;
    INSERT INTO return_items(return_id, sale_id, sale_item_id, quantity, reason, restock)
    SELECT first_return, first_sale, si.id, 1, 'Customer changed mind', true
    FROM sale_items si JOIN products p ON p.id = si.product_id
    WHERE si.sale_id = first_sale AND p.sku = 'ANK-HUB-8IN1';
    UPDATE returns SET state = 'posted' WHERE id = first_return;

    INSERT INTO returns(sale_id, processed_by_id, refund_method, note)
    VALUES (second_sale, admin_id, 'cash', 'Defective headphones; no restock.') RETURNING id INTO second_return;
    INSERT INTO return_items(return_id, sale_id, sale_item_id, quantity, reason, restock)
    SELECT second_return, second_sale, id, 1, 'Defective', false FROM sale_items WHERE sale_id = second_sale;
    UPDATE returns SET state = 'posted' WHERE id = second_return;

    INSERT INTO stock_movements(product_id, movement_type, quantity_change, reason, actor_id)
    SELECT id, 'adjust', -1, 'Damaged: demonstration stock adjustment', admin_id
    FROM products WHERE sku = 'UGR-GAN-65W';
    -- Historical sale price stays 799.99 even though the current price is now 809.99.
    UPDATE products SET price = 809.99 WHERE sku = 'APL-IP15-128';

    INSERT INTO supplier_requests(request_type, company_name, contact_person, email, phone, address, notes)
    VALUES ('supplier', 'Orbit Wholesale', 'Sara Youssef', 'team@orbit.example', '+20 100 555 0105',
        'Cairo, Egypt', 'Pending supplier application.');
    INSERT INTO supplier_requests(request_type, company_name, contact_person, email, phone, address,
        product_name, category_name, quantity, offered_unit_price_egp, expected_delivery_date)
    VALUES ('products', 'Pixel Partners', 'Karim Nabil', 'orders@pixel.example', '+20 100 555 0104',
        'Cairo, Egypt', 'GoPro HERO12', 'Cameras', 12, 499.95,
        (CURRENT_TIMESTAMP AT TIME ZONE 'Africa/Cairo')::date + 7);
    INSERT INTO supplier_requests(request_type, company_name, contact_person, email, phone, address,
        product_name, category_name, quantity, offered_unit_price_egp, expected_delivery_date)
    VALUES ('products', 'TechSource Ltd', 'Maya Hassan', 'maya@techsource.example', '+20 100 555 0101',
        'Cairo, Egypt', 'USB-C Hub 8-in-1', 'Accessories', 20, 1500,
        (CURRENT_TIMESTAMP AT TIME ZONE 'Africa/Cairo')::date + 10) RETURNING id INTO request_id;
    UPDATE supplier_requests SET status = 'Approved', supplier_id = tech_id, reviewed_by_id = admin_id WHERE id = request_id;
    INSERT INTO supplier_requests(request_type, company_name, contact_person, email, phone, address)
    VALUES ('supplier', 'Example Declined Supplier', 'Demo Contact', 'contact@declined.example', '+20 100 555 0199',
        'Cairo, Egypt') RETURNING id INTO request_id;
    UPDATE supplier_requests SET status = 'Rejected', reviewed_by_id = admin_id WHERE id = request_id;
END $$;
SET CONSTRAINTS ALL IMMEDIATE;
COMMIT;

SELECT sale_code, items_count, total, refunded_total, status FROM voltix.sale_summary ORDER BY id;
SELECT sku, stock, stock_status FROM voltix.product_inventory ORDER BY id;

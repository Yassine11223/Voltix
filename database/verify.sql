-- Run after schema.sql; seed.sql is optional. Use a disposable/review database.
-- ALL fixtures and changes roll back, including successful tests. Identity sequences
-- can still advance (normal PostgreSQL behavior). Run with psql ON_ERROR_STOP=1.
BEGIN;
SET LOCAL search_path = voltix, pg_catalog;
SET LOCAL TIME ZONE 'UTC';
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

CREATE TEMP TABLE verification_results (
    test_name text PRIMARY KEY,
    passed boolean NOT NULL CHECK (passed)
) ON COMMIT DROP;

CREATE FUNCTION pg_temp.assert_true(test_name text, condition boolean) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    IF condition IS DISTINCT FROM true THEN RAISE EXCEPTION 'FAIL: %', test_name; END IF;
    INSERT INTO verification_results VALUES (test_name, true);
END $$;

CREATE FUNCTION pg_temp.expect_error(test_name text, statement text, expected_state text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE actual_state text;
BEGIN
    BEGIN
        EXECUTE statement;
    EXCEPTION WHEN OTHERS THEN
        GET STACKED DIAGNOSTICS actual_state = RETURNED_SQLSTATE;
        IF NOT actual_state = ANY(string_to_array(expected_state, ',')) THEN
            RAISE EXCEPTION 'FAIL: % expected SQLSTATE %, received %: %', test_name, expected_state, actual_state, SQLERRM;
        END IF;
        INSERT INTO verification_results VALUES (test_name, true);
        RETURN;
    END;
    RAISE EXCEPTION 'FAIL: % unexpectedly accepted invalid data', test_name;
END $$;

-- Helpers exist only in this connection's temporary schema.
CREATE FUNCTION pg_temp.make_sale(actor bigint, lines jsonb, discount_type text DEFAULT 'none',
    discount_value numeric DEFAULT 0, method text DEFAULT 'card', tendered numeric DEFAULT 0,
    at_time timestamptz DEFAULT CURRENT_TIMESTAMP) RETURNS bigint
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
DECLARE document_id bigint;
BEGIN
    INSERT INTO sales(cashier_id, discount_type, discount_value, payment_method, amount_tendered, sold_at)
    VALUES (actor, discount_type, discount_value, method, tendered, at_time) RETURNING id INTO document_id;
    INSERT INTO sale_items(sale_id, product_id, quantity)
    SELECT document_id, x.product_id, x.quantity FROM jsonb_to_recordset(lines) x(product_id bigint, quantity integer);
    UPDATE sales SET state = 'posted' WHERE id = document_id;
    RETURN document_id;
END $$;

CREATE FUNCTION pg_temp.make_return(original_sale bigint, actor bigint, lines jsonb,
    override_window boolean DEFAULT false) RETURNS bigint
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
DECLARE document_id bigint;
BEGIN
    INSERT INTO returns(sale_id, processed_by_id, refund_method, override_return_window)
    VALUES (original_sale, actor, 'card', override_window) RETURNING id INTO document_id;
    INSERT INTO return_items(return_id, sale_id, sale_item_id, quantity, reason, restock)
    SELECT document_id, original_sale, x.sale_item_id, x.quantity, x.reason, x.restock
    FROM jsonb_to_recordset(lines) x(sale_item_id bigint, quantity integer, reason text, restock boolean);
    UPDATE returns SET state = 'posted' WHERE id = document_id;
    RETURN document_id;
END $$;

DO $$
<<fixtures>>
DECLARE suffix text := substr(replace(gen_random_uuid()::text, '-', ''), 1, 12);
    admin_id bigint; staff_id bigint; other_staff bigint; supplier_id bigint; category_id bigint;
    product_a bigint; product_b bigint; rounding_product bigint; empty_product bigint;
    first_sale bigint; other_sale bigint; old_sale bigint; no_stock_sale bigint;
    first_return bigint; next_return bigint; final_return bigint; rounding_sale bigint;
    sale_line_a bigint; sale_line_b bigint; rounding_line bigint; receipt_id bigint; request_id bigint;
    movement_id bigint; count_before bigint; a_before bigint; b_before bigint;
    lines jsonb; one_line jsonb; return_lines jsonb;
    test_hash text := '$2a$12$7Pbk40AK2TK2wqfmboTcQe6lv9bMuNOha/1A8KECZC43f5p4Kt4bS';
BEGIN
    PERFORM pg_temp.assert_true('01 all sixteen tables exist',
        (SELECT count(*) = 16 FROM information_schema.tables WHERE table_schema = 'voltix' AND table_type = 'BASE TABLE')
        AND NOT EXISTS (SELECT 1 FROM unnest(ARRAY['roles','permissions','role_permissions','users','categories',
            'suppliers','products','supplier_requests','store_settings','sales','sale_items',
            'stock_receipts','stock_receipt_items','returns','return_items','stock_movements']) t(name)
            WHERE to_regclass('voltix.' || name) IS NULL));
    PERFORM pg_temp.assert_true('02 all four derived views exist',
        (SELECT count(*) = 4 FROM information_schema.views WHERE table_schema = 'voltix'));
    PERFORM pg_temp.assert_true('03 foreign keys are validated',
        NOT EXISTS (SELECT 1 FROM pg_constraint c JOIN pg_namespace n ON n.oid = c.connamespace
                    WHERE n.nspname = 'voltix' AND c.contype = 'f' AND NOT c.convalidated));
    PERFORM pg_temp.assert_true('04 no floating point money storage',
        NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'voltix'
                    AND data_type IN ('real','double precision')));
    PERFORM pg_temp.assert_true('05 staff has sale and own-return permissions',
        (SELECT count(*) = 2 FROM role_permissions WHERE role_code = 'staff'
            AND permission_code IN ('pos:sell','returns:process:own')));
    PERFORM pg_temp.assert_true('06 staff has no administrative write permissions',
        NOT EXISTS (SELECT 1 FROM role_permissions WHERE role_code = 'staff' AND permission_code IN
            ('product:write','inventory:write','supplier:write','users:write','settings:write','returns:override')));
    PERFORM pg_temp.assert_true('07 all document completion checks are deferred',
        (SELECT count(*) = 3 FROM pg_constraint WHERE connamespace = 'voltix'::regnamespace
            AND conname IN ('sales_complete','receipts_complete','returns_complete') AND condeferrable AND condeferred));

    -- Self-contained fixtures: these tests also work without demonstration data.
    INSERT INTO users(employee_code,name,email,password_hash,role_code)
    VALUES ('VA-'||suffix,'Verification Admin','va-'||suffix||'@voltix.test',test_hash,'admin') RETURNING id INTO admin_id;
    INSERT INTO users(employee_code,name,email,password_hash,role_code)
    VALUES ('VS-'||suffix,'Verification Staff','vs-'||suffix||'@voltix.test',test_hash,'staff') RETURNING id INTO staff_id;
    INSERT INTO users(employee_code,name,email,password_hash,role_code)
    VALUES ('VO-'||suffix,'Other Staff','vo-'||suffix||'@voltix.test',test_hash,'staff') RETURNING id INTO other_staff;
    INSERT INTO categories(name) VALUES ('Verification '||suffix) RETURNING id INTO category_id;
    INSERT INTO suppliers(name,email) VALUES ('Verification '||suffix,'supplier-'||suffix||'@voltix.test') RETURNING id INTO supplier_id;
    INSERT INTO products(sku,name,category_id,supplier_id,price,cost,low_stock_threshold)
    VALUES (' verify  a-'||suffix||' ','Verification A',category_id,supplier_id,19.99,10,2) RETURNING id INTO product_a;
    INSERT INTO products(sku,name,category_id,supplier_id,price,cost)
    VALUES ('VERIFY-B-'||suffix,'Verification B',category_id,supplier_id,5.25,2) RETURNING id INTO product_b;
    INSERT INTO products(sku,name,category_id,price,cost)
    VALUES ('VERIFY-C-'||suffix,'Rounding product',category_id,0.05,0) RETURNING id INTO rounding_product;
    INSERT INTO products(sku,name,category_id,price)
    VALUES ('VERIFY-D-'||suffix,'Empty product',category_id,10) RETURNING id INTO empty_product;
    UPDATE store_settings SET tax_rate = 14, auto_deduct_stock = true, prevent_negative_stock = true WHERE id;
    INSERT INTO stock_movements(product_id,movement_type,quantity_change,reason,actor_id)
    VALUES (product_a,'initial',10,'Verification opening',admin_id),
           (product_b,'initial',20,'Verification opening',admin_id),
           (rounding_product,'initial',10,'Verification opening',admin_id),
           (empty_product,'initial',0,'Verification zero opening',admin_id);

    PERFORM pg_temp.assert_true('08 SKU canonicalization matches inventory store',
        (SELECT sku = 'VERIFY A-'||upper(suffix) FROM products WHERE id = product_a));
    PERFORM pg_temp.expect_error('09 normalized duplicate SKU rejected', format(
        'INSERT INTO products(sku,name,category_id,price) VALUES (%L,''duplicate'',%s,1)', 'verify   a-'||suffix,category_id),'23505');
    PERFORM pg_temp.expect_error('10 email uniqueness is case insensitive',format(
        'INSERT INTO users(employee_code,name,email,password_hash,role_code) VALUES (%L,''Duplicate'',%L,%L,''staff'')',
        'VD-'||suffix,upper('vs-'||suffix||'@voltix.test'),test_hash),'23505');
    PERFORM pg_temp.expect_error('11 unknown category FK rejected',format(
        'INSERT INTO products(sku,name,category_id,price) VALUES (%L,''Bad FK'',9223372036854775807,1)', 'BAD-'||suffix),'23503');
    PERFORM pg_temp.expect_error('12 nonpositive price rejected',format('UPDATE products SET price = 0 WHERE id = %s',product_a),'23514');
    PERFORM pg_temp.expect_error('13 negative cost rejected',format('UPDATE products SET cost = -1 WHERE id = %s',product_a),'23514');
    PERFORM pg_temp.expect_error('14 nonfinite money rejected',format('UPDATE products SET price = ''NaN'' WHERE id = %s',product_a),'23514');
    PERFORM pg_temp.expect_error('15 negative warning threshold rejected',format('UPDATE products SET low_stock_threshold = -1 WHERE id = %s',product_a),'23514');
    PERFORM pg_temp.expect_error('16 raw password encoding rejected',format('UPDATE users SET password_hash = ''invalid-hash'' WHERE id = %s',staff_id),'23514');
    PERFORM pg_temp.expect_error('17 referenced supplier deletion rejected',format('DELETE FROM suppliers WHERE id = %s',supplier_id),'23503,23001');
    PERFORM pg_temp.expect_error('18 staff cannot adjust stock',format(
        'INSERT INTO stock_movements(product_id,movement_type,quantity_change,reason,actor_id) VALUES (%s,''adjust'',1,''Unauthorized'',%s)',product_a,staff_id),'42501');
    PERFORM pg_temp.expect_error('19 adjustment cannot cause negative stock',format(
        'INSERT INTO stock_movements(product_id,movement_type,quantity_change,reason,actor_id) VALUES (%s,''adjust'',-11,''Invalid'',%s)',product_a,admin_id),'23514');
    PERFORM pg_temp.expect_error('20 initial stock cannot be applied twice',format(
        'INSERT INTO stock_movements(product_id,movement_type,quantity_change,reason,actor_id) VALUES (%s,''initial'',1,''Duplicate opening'',%s)',product_a,admin_id),'23514');

    lines := jsonb_build_array(jsonb_build_object('product_id',product_a,'quantity',2),jsonb_build_object('product_id',product_b,'quantity',3));
    one_line := jsonb_build_array(jsonb_build_object('product_id',product_a,'quantity',1));
    first_sale := pg_temp.make_sale(staff_id,lines,'percent',5);
    SELECT id INTO sale_line_a FROM sale_items WHERE sale_id = first_sale AND product_id = product_a;
    SELECT id INTO sale_line_b FROM sale_items WHERE sale_id = first_sale AND product_id = product_b;
    PERFORM pg_temp.assert_true('21 one sale contains multiple items',
        (SELECT items_count = 2 AND units_sold = 5 FROM sale_summary WHERE id = first_sale));
    PERFORM pg_temp.assert_true('22 discount then tax totals are exact',
        (SELECT subtotal = 55.73 AND discount_amount = 2.79 AND tax_amount = 7.41 AND total = 60.35 FROM sales WHERE id = first_sale));
    PERFORM pg_temp.assert_true('23 checkout changes both stock balances',
        (SELECT stock = 8 FROM product_inventory WHERE id = product_a) AND (SELECT stock = 17 FROM product_inventory WHERE id = product_b));
    PERFORM pg_temp.assert_true('24 each sold line has its own movement',
        (SELECT count(*) = 2 FROM stock_movements m JOIN sale_items si ON si.id = m.sale_item_id WHERE si.sale_id = first_sale));
    PERFORM pg_temp.assert_true('25 card tender and change are derived correctly',
        (SELECT amount_tendered = total AND change_due = 0 FROM sales WHERE id = first_sale));
    PERFORM pg_temp.expect_error('26 zero item quantity rejected',format(
        'SELECT pg_temp.make_sale(%s,%L::jsonb)',staff_id,jsonb_build_array(jsonb_build_object('product_id',product_a,'quantity',0))),'23514');
    PERFORM pg_temp.expect_error('27 repeated product in a sale rejected',format(
        'SELECT pg_temp.make_sale(%s,%L::jsonb)',staff_id,one_line||one_line),'23505');
    PERFORM pg_temp.expect_error('28 staff percent discount limit enforced',format(
        'SELECT pg_temp.make_sale(%s,%L::jsonb,''percent'',11)',staff_id,one_line),'23514');
    PERFORM pg_temp.expect_error('29 staff fixed discount limit enforced',format(
        'SELECT pg_temp.make_sale(%s,%L::jsonb,''fixed'',3)',staff_id,one_line),'23514');
    PERFORM pg_temp.expect_error('30 inadequate cash tender rejected',format(
        'SELECT pg_temp.make_sale(%s,%L::jsonb,''none'',0,''cash'',0)',staff_id,one_line),'23514');
    SELECT count(*) INTO count_before FROM sales;
    PERFORM pg_temp.expect_error('31 insufficient stock rolls back whole multi-item checkout',format(
        'SELECT pg_temp.make_sale(%s,%L::jsonb)',staff_id,
        jsonb_build_array(jsonb_build_object('product_id',product_a,'quantity',1),jsonb_build_object('product_id',product_b,'quantity',999))),'23514');
    PERFORM pg_temp.assert_true('32 failed checkout leaves no sale or stock change',
        (SELECT count(*) = count_before FROM sales) AND (SELECT stock = 8 FROM product_inventory WHERE id = product_a)
        AND (SELECT stock = 17 FROM product_inventory WHERE id = product_b));
    PERFORM pg_temp.expect_error('33 posted sale cannot be rewritten',format('UPDATE sales SET total = 0 WHERE id = %s',first_sale),'23514');
    PERFORM pg_temp.expect_error('34 posted sale item cannot be rewritten',format('UPDATE sale_items SET unit_price = 1 WHERE id = %s',sale_line_a),'23514');
    PERFORM pg_temp.expect_error('35 posted sale cannot gain new lines',format(
        'INSERT INTO sale_items(sale_id,product_id,quantity) VALUES (%s,%s,1)',first_sale,rounding_product),'23514');
    PERFORM pg_temp.expect_error('36 posted sale cannot be deleted',format('DELETE FROM sales WHERE id = %s',first_sale),'23514');
    PERFORM pg_temp.expect_error('37 draft cannot survive a transaction boundary',format(
        'DO $case$ BEGIN INSERT INTO sales(cashier_id,payment_method) VALUES (%s,''card''); SET CONSTRAINTS ALL IMMEDIATE; END $case$',staff_id),'23514');
    SET CONSTRAINTS ALL DEFERRED;

    other_sale := pg_temp.make_sale(other_staff,one_line,'none',0,'cash',100);
    PERFORM pg_temp.assert_true('38 cash change is preserved',
        (SELECT total = 22.79 AND change_due = 77.21 FROM sales WHERE id = other_sale));
    return_lines := jsonb_build_array(jsonb_build_object('sale_item_id',sale_line_a,'quantity',1,'reason','Other','restock',true));
    PERFORM pg_temp.expect_error('39 return item must belong to its return original sale',format(
        'SELECT pg_temp.make_return(%s,%s,%L::jsonb)',other_sale,admin_id,return_lines),'23503');
    PERFORM pg_temp.expect_error('40 staff cannot return a different cashier sale',format(
        'SELECT pg_temp.make_return(%s,%s,%L::jsonb)',first_sale,other_staff,return_lines),'42501');

    return_lines := return_lines || jsonb_build_array(jsonb_build_object('sale_item_id',sale_line_b,'quantity',1,'reason','Defective','restock',false));
    SELECT stock INTO a_before FROM product_inventory WHERE id = product_a;
    first_return := pg_temp.make_return(first_sale,staff_id,return_lines);
    PERFORM pg_temp.assert_true('41 one return contains multiple original sale items',
        (SELECT count(*) = 2 FROM return_items WHERE return_id = first_return));
    PERFORM pg_temp.assert_true('42 only the eligible line is restocked',
        (SELECT stock = a_before + 1 FROM product_inventory WHERE id = product_a)
        AND (SELECT stock = 17 FROM product_inventory WHERE id = product_b)
        AND (SELECT count(*) = 1 FROM stock_movements m JOIN return_items ri ON ri.id = m.return_item_id WHERE ri.return_id = first_return));
    PERFORM pg_temp.assert_true('43 returned and remaining units are derived',
        (SELECT returned_quantity = 1 AND returnable_quantity = 1 FROM sale_item_balances WHERE id = sale_line_a)
        AND (SELECT status = 'partially_returned' FROM sale_summary WHERE id = first_sale));
    PERFORM pg_temp.assert_true('44 partial refund prorates original discount and tax',
        (SELECT ri.refund_amount = round(si.unit_price * (1 - s.discount_amount / s.subtotal) * (1 + s.tax_rate / 100),2)
         FROM return_items ri JOIN sale_items si ON si.id = ri.sale_item_id JOIN sales s ON s.id = si.sale_id
         WHERE ri.return_id = first_return AND ri.sale_item_id = sale_line_a));
    PERFORM pg_temp.expect_error('45 cumulative excessive return rejected',format(
        'SELECT pg_temp.make_return(%s,%s,%L::jsonb)',first_sale,staff_id,
        jsonb_build_array(jsonb_build_object('sale_item_id',sale_line_a,'quantity',2,'reason','Other','restock',true))),'23514');
    PERFORM pg_temp.expect_error('46 repeated original item in one return rejected',format(
        'SELECT pg_temp.make_return(%s,%s,%L::jsonb)',first_sale,staff_id,
        jsonb_build_array(jsonb_build_object('sale_item_id',sale_line_a,'quantity',1,'reason','Other','restock',true)) ||
        jsonb_build_array(jsonb_build_object('sale_item_id',sale_line_a,'quantity',1,'reason','Other','restock',true))),'23505');
    PERFORM pg_temp.expect_error('47 unsupported return reason rejected',format(
        'SELECT pg_temp.make_return(%s,%s,%L::jsonb)',first_sale,staff_id,
        jsonb_build_array(jsonb_build_object('sale_item_id',sale_line_a,'quantity',1,'reason','invalid','restock',false))),'23514');

    UPDATE products SET price = 29.99, status = 'archived' WHERE id = product_a;
    PERFORM pg_temp.assert_true('48 current price changes preserve historical sale price',
        (SELECT unit_price = 19.99 AND line_total = 39.98 FROM sale_items WHERE id = sale_line_a));
    PERFORM pg_temp.expect_error('49 archived SKU remains reserved',format(
        'INSERT INTO products(sku,name,category_id,price) VALUES (%L,''duplicate archived'',%s,1)', 'verify a-'||suffix,category_id),'23505');
    PERFORM pg_temp.expect_error('50 archived product cannot be sold',format('SELECT pg_temp.make_sale(%s,%L::jsonb)',staff_id,one_line),'23514');
    SELECT stock INTO a_before FROM product_inventory WHERE id = product_a;
    next_return := pg_temp.make_return(first_sale,admin_id,
        jsonb_build_array(jsonb_build_object('sale_item_id',sale_line_a,'quantity',1,'reason','Other','restock',true)));
    PERFORM pg_temp.assert_true('51 archived product refunds skip requested restock',
        (SELECT NOT restock FROM return_items WHERE return_id = next_return)
        AND (SELECT stock = a_before FROM product_inventory WHERE id = product_a));
    final_return := pg_temp.make_return(first_sale,admin_id,
        jsonb_build_array(jsonb_build_object('sale_item_id',sale_line_b,'quantity',2,'reason','Other','restock',true)));
    PERFORM pg_temp.assert_true('52 full returns settle exactly the original paid total',
        (SELECT status = 'fully_returned' AND refunded_total = total AND net_total = 0 FROM sale_summary WHERE id = first_sale));
    PERFORM pg_temp.expect_error('53 already returned units cannot be returned again',format(
        'SELECT pg_temp.make_return(%s,%s,%L::jsonb)',first_sale,admin_id,
        jsonb_build_array(jsonb_build_object('sale_item_id',sale_line_b,'quantity',1,'reason','Other','restock',true))),'23514');
    PERFORM pg_temp.expect_error('54 posted refund amounts cannot be edited',format('UPDATE return_items SET refund_amount = 0 WHERE return_id = %s',first_return),'23514');
    PERFORM pg_temp.expect_error('55 historical products cannot be deleted',format('DELETE FROM products WHERE id = %s',product_a),'23503,23001');

    rounding_sale := pg_temp.make_sale(staff_id,jsonb_build_array(jsonb_build_object('product_id',rounding_product,'quantity',3)));
    SELECT id INTO rounding_line FROM sale_items WHERE sale_id = rounding_sale;
    return_lines := jsonb_build_array(jsonb_build_object('sale_item_id',rounding_line,'quantity',1,'reason','Other','restock',false));
    first_return := pg_temp.make_return(rounding_sale,staff_id,return_lines);
    next_return := pg_temp.make_return(rounding_sale,staff_id,return_lines);
    final_return := pg_temp.make_return(rounding_sale,staff_id,return_lines);
    PERFORM pg_temp.assert_true('56 fractional-cent partial refunds are capped and reconciled',
        (SELECT total_refund = 0.06 FROM returns WHERE id = first_return)
        AND (SELECT total_refund = 0.06 FROM returns WHERE id = next_return)
        AND (SELECT total_refund = 0.05 FROM returns WHERE id = final_return)
        AND (SELECT total = 0.17 AND refunded_total = 0.17 FROM sale_summary WHERE id = rounding_sale));

    old_sale := pg_temp.make_sale(staff_id,jsonb_build_array(jsonb_build_object('product_id',product_b,'quantity',1)),
        'none',0,'card',0,CURRENT_TIMESTAMP - interval '15 days');
    SELECT jsonb_build_array(jsonb_build_object('sale_item_id',id,'quantity',1,'reason','Other','restock',false))
        INTO return_lines FROM sale_items WHERE sale_id = old_sale;
    PERFORM pg_temp.expect_error('57 expired return needs an administrator override',format(
        'SELECT pg_temp.make_return(%s,%s,%L::jsonb)',old_sale,admin_id,return_lines),'23514');
    PERFORM pg_temp.expect_error('58 staff cannot override expired own sales',format(
        'SELECT pg_temp.make_return(%s,%s,%L::jsonb,true)',old_sale,staff_id,return_lines),'42501');
    next_return := pg_temp.make_return(old_sale,admin_id,return_lines,true);
    PERFORM pg_temp.assert_true('59 admin override is recorded', (SELECT override_return_window FROM returns WHERE id = next_return));

    SELECT stock INTO b_before FROM product_inventory WHERE id = product_b;
    INSERT INTO stock_receipts(supplier_id,received_by_id,delivery_reference)
    VALUES (supplier_id,admin_id,'VERIFY-'||suffix) RETURNING id INTO receipt_id;
    INSERT INTO stock_receipt_items(receipt_id,product_id,quantity) VALUES (receipt_id,product_b,2),(receipt_id,rounding_product,3);
    UPDATE stock_receipts SET state = 'posted' WHERE id = receipt_id;
    PERFORM pg_temp.assert_true('60 supplier delivery is linked to two receiving movements',
        (SELECT count(*) = 2 FROM stock_movements m JOIN stock_receipt_items i ON i.id = m.receipt_item_id
         JOIN stock_receipts r ON r.id = i.receipt_id WHERE r.id = fixtures.receipt_id AND r.supplier_id = fixtures.supplier_id)
        AND (SELECT stock = b_before + 2 FROM product_inventory WHERE id = product_b));
    SELECT m.id INTO movement_id FROM stock_movements m JOIN stock_receipt_items i ON i.id = m.receipt_item_id
        WHERE i.receipt_id = fixtures.receipt_id AND i.product_id = product_b;
    PERFORM pg_temp.expect_error('61 duplicate movement for a receipt item rejected',format(
        'INSERT INTO stock_movements(product_id,movement_type,quantity_change,reason,actor_id,receipt_item_id)
         SELECT product_id,''receive'',quantity_change,''Duplicate'',actor_id,receipt_item_id FROM stock_movements WHERE id = %s',movement_id),'23505');
    PERFORM pg_temp.expect_error('62 movement product must match source item',format(
        'INSERT INTO stock_movements(product_id,movement_type,quantity_change,reason,actor_id,receipt_item_id)
         SELECT %s,''receive'',quantity_change,''Wrong product'',actor_id,receipt_item_id FROM stock_movements WHERE id = %s',rounding_product,movement_id),'23514');
    PERFORM pg_temp.expect_error('63 movement quantity must match source item',format(
        'INSERT INTO stock_movements(product_id,movement_type,quantity_change,reason,actor_id,receipt_item_id)
         SELECT product_id,''receive'',99,''Wrong quantity'',actor_id,receipt_item_id FROM stock_movements WHERE id = %s',movement_id),'23514');
    PERFORM pg_temp.expect_error('64 movement history cannot be edited',format('UPDATE stock_movements SET quantity_change = 99 WHERE id = %s',movement_id),'23514');
    PERFORM pg_temp.expect_error('65 movement history cannot be deleted',format('DELETE FROM stock_movements WHERE id = %s',movement_id),'23514');
    PERFORM pg_temp.expect_error('66 movement history cannot be truncated','TRUNCATE stock_movements','23514');
    PERFORM pg_temp.expect_error('67 posted receipt cannot be deleted',format('DELETE FROM stock_receipts WHERE id = %s',receipt_id),'23514');
    PERFORM pg_temp.expect_error('68 absent movement product rejected',format(
        'INSERT INTO stock_movements(product_id,movement_type,quantity_change,reason,actor_id) VALUES (9223372036854775807,''adjust'',1,''Missing'',%s)',admin_id),'23503');

    INSERT INTO supplier_requests(request_type,company_name,contact_person,email,phone,address,
        product_name,category_name,quantity,offered_unit_price_egp,expected_delivery_date)
    VALUES ('products','Verification '||suffix,'Demo','offer-'||suffix||'@voltix.test','01005550101','Cairo',
        'Proposed product','Proposed category',4,1500,(CURRENT_TIMESTAMP AT TIME ZONE 'Africa/Cairo')::date + 5)
    RETURNING id INTO request_id;
    PERFORM pg_temp.expect_error('69 staff cannot approve supplier requests',format(
        'UPDATE supplier_requests SET status = ''Approved'',supplier_id = %s,reviewed_by_id = %s WHERE id = %s',supplier_id,staff_id,request_id),'42501');
    PERFORM pg_temp.expect_error('70 approval requires a supplier relationship',format(
        'UPDATE supplier_requests SET status = ''Approved'',reviewed_by_id = %s WHERE id = %s',admin_id,request_id),'23514');
    SELECT count(*) INTO count_before FROM stock_movements;
    UPDATE supplier_requests SET status = 'Approved',supplier_id = fixtures.supplier_id,reviewed_by_id = admin_id WHERE id = request_id;
    PERFORM pg_temp.assert_true('71 approving a supplier offer never adds inventory', (SELECT count(*) = count_before FROM stock_movements));
    PERFORM pg_temp.expect_error('72 request review is a one-time transition',format(
        'UPDATE supplier_requests SET status = ''Rejected'',supplier_id = NULL,reviewed_by_id = %s WHERE id = %s',admin_id,request_id),'23514');
    PERFORM pg_temp.assert_true('73 Egyptian phone matching follows public form normalization',
        canonical_phone('01005550101') = canonical_phone('+20 100 555 0101') AND canonical_phone('00201005550101') = '201005550101');
    PERFORM pg_temp.expect_error('74 incomplete product offer rejected',format(
        'INSERT INTO supplier_requests(request_type,company_name,contact_person,email,phone,address)
         VALUES (''products'',''Demo'',''Demo'',%L,''01005550101'',''Cairo'')','bad-'||suffix||'@voltix.test'),'23514');
    PERFORM pg_temp.expect_error('75 submitted requests cannot already be approved',format(
        'INSERT INTO supplier_requests(request_type,company_name,contact_person,email,phone,address,status)
         VALUES (''supplier'',''Demo'',''Demo'',%L,''01005550101'',''Cairo'',''Approved'')','bad-'||suffix||'@voltix.test'),'23514');

    UPDATE store_settings SET auto_deduct_stock = false WHERE id;
    SELECT stock INTO b_before FROM product_inventory WHERE id = product_b;
    SELECT count(*) INTO count_before FROM stock_movements;
    no_stock_sale := pg_temp.make_sale(staff_id,jsonb_build_array(jsonb_build_object('product_id',product_b,'quantity',1)));
    PERFORM pg_temp.assert_true('76 disabled stock deduction is snapshotted and honored',
        (SELECT NOT auto_deduct_stock FROM sales WHERE id = no_stock_sale)
        AND (SELECT count(*) = count_before FROM stock_movements)
        AND (SELECT stock = b_before FROM product_inventory WHERE id = product_b));
    PERFORM pg_temp.expect_error('77 stock availability still checked when deduction is disabled',format(
        'SELECT pg_temp.make_sale(%s,%L::jsonb)',staff_id,jsonb_build_array(jsonb_build_object('product_id',empty_product,'quantity',1))),'23514');
    UPDATE store_settings SET auto_deduct_stock = true,prevent_negative_stock = false WHERE id;
    no_stock_sale := pg_temp.make_sale(staff_id,jsonb_build_array(jsonb_build_object('product_id',empty_product,'quantity',1)));
    PERFORM pg_temp.assert_true('78 explicit negative-stock setting is honored',
        (SELECT stock = -1 AND stock_status = 'out' FROM product_inventory WHERE id = empty_product)
        AND (SELECT NOT prevent_negative_stock FROM sales WHERE id = no_stock_sale));
    UPDATE store_settings SET prevent_negative_stock = true WHERE id;
    PERFORM pg_temp.expect_error('79 suspended employee cannot complete a sale',format(
        'DO $case$ BEGIN UPDATE users SET status = ''suspended'' WHERE id = %s;
         PERFORM pg_temp.make_sale(%s,%L::jsonb); END $case$',staff_id,staff_id,
        jsonb_build_array(jsonb_build_object('product_id',product_b,'quantity',1))),'42501');
    PERFORM pg_temp.expect_error('80 last active administrator cannot be suspended',format(
        'DO $case$ BEGIN UPDATE users SET status = ''suspended'' WHERE role_code = ''admin'' AND id <> %s;
         UPDATE users SET status = ''suspended'' WHERE id = %s; END $case$',admin_id,admin_id),'23514');
    PERFORM pg_temp.expect_error('81 singleton settings cannot be removed','DELETE FROM store_settings','23514');

    PERFORM pg_temp.assert_true('82 inventory is exactly the sum of the ledger', NOT EXISTS (
        SELECT 1 FROM product_inventory p WHERE p.stock <> coalesce((SELECT sum(quantity_change) FROM stock_movements m WHERE m.product_id = p.id),0)));
    PERFORM pg_temp.assert_true('83 movement before-after arithmetic is consistent', NOT EXISTS (
        SELECT 1 FROM stock_movements WHERE stock_after <> stock_before + quantity_change));
    PERFORM pg_temp.assert_true('84 every stock-deducting sale line has one matching movement', NOT EXISTS (
        SELECT 1 FROM sale_items si JOIN sales s ON s.id = si.sale_id LEFT JOIN stock_movements m ON m.sale_item_id = si.id
        WHERE s.state = 'posted' AND ((s.auto_deduct_stock AND (m.id IS NULL OR m.quantity_change <> -si.quantity OR m.product_id <> si.product_id))
            OR (NOT s.auto_deduct_stock AND m.id IS NOT NULL))));
    PERFORM pg_temp.assert_true('85 every received line has one matching movement', NOT EXISTS (
        SELECT 1 FROM stock_receipt_items i JOIN stock_receipts r ON r.id = i.receipt_id LEFT JOIN stock_movements m ON m.receipt_item_id = i.id
        WHERE r.state = 'posted' AND (m.id IS NULL OR m.product_id <> i.product_id OR m.quantity_change <> i.quantity)));
    PERFORM pg_temp.assert_true('86 return movement exists exactly when restock is true', NOT EXISTS (
        SELECT 1 FROM return_items ri JOIN returns r ON r.id = ri.return_id JOIN sale_items si ON si.id = ri.sale_item_id
        LEFT JOIN stock_movements m ON m.return_item_id = ri.id WHERE r.state = 'posted'
        AND ((ri.restock AND (m.id IS NULL OR m.quantity_change <> ri.quantity OR m.product_id <> si.product_id))
            OR (NOT ri.restock AND m.id IS NOT NULL))));
    PERFORM pg_temp.assert_true('87 no original line is over-returned', NOT EXISTS (SELECT 1 FROM sale_item_balances WHERE returnable_quantity < 0));
    PERFORM pg_temp.assert_true('88 refunds never exceed original payment', NOT EXISTS (SELECT 1 FROM sale_summary WHERE refunded_total > total));
    PERFORM pg_temp.assert_true('89 stored sale subtotals agree with item snapshots', NOT EXISTS (
        SELECT 1 FROM sales s WHERE s.state = 'posted' AND s.subtotal <> (SELECT sum(line_total) FROM sale_items WHERE sale_id = s.id)));
    PERFORM pg_temp.assert_true('90 stored return totals agree with return items', NOT EXISTS (
        SELECT 1 FROM returns r WHERE r.state = 'posted' AND r.total_refund <> (SELECT sum(refund_amount) FROM return_items WHERE return_id = r.id)));
    PERFORM pg_temp.expect_error('91 empty sale cannot be posted',format('SELECT pg_temp.make_sale(%s,''[]''::jsonb)',staff_id),'23514');
    PERFORM pg_temp.expect_error('92 nonfinite sale dates rejected',format(
        'SELECT pg_temp.make_sale(%s,%L::jsonb,''none'',0,''card'',0,''-infinity''::timestamptz)',staff_id,
        jsonb_build_array(jsonb_build_object('product_id',product_b,'quantity',1))),'23514');
    PERFORM pg_temp.expect_error('93 public offer cannot have a past delivery date',format(
        'INSERT INTO supplier_requests(request_type,company_name,contact_person,email,phone,address,product_name,category_name,
         quantity,offered_unit_price_egp,expected_delivery_date) VALUES (''products'',''Demo'',''Demo'',%L,''01005550101'',''Cairo'',
         ''Demo product'',''Demo category'',1,1,DATE ''2000-01-01'')','past-'||suffix||'@voltix.test'),'23514');
    other_sale := pg_temp.make_sale(admin_id,jsonb_build_array(jsonb_build_object('product_id',product_b,'quantity',1)),'percent',100);
    PERFORM pg_temp.assert_true('94 admin can complete a fully discounted sale',
        (SELECT total = 0 AND amount_tendered = 0 AND discount_amount = subtotal FROM sales WHERE id = other_sale));
    SELECT jsonb_build_array(jsonb_build_object('sale_item_id',id,'quantity',1,'reason','Other','restock',false))
        INTO return_lines FROM sale_items WHERE sale_id = other_sale;
    next_return := pg_temp.make_return(other_sale,admin_id,return_lines);
    PERFORM pg_temp.assert_true('95 fully discounted sale returns have zero refund',
        (SELECT total_refund = 0 FROM returns WHERE id = next_return));
END $$;

-- Force deferred checks BEFORE reporting a pass; the following ROLLBACK cannot hide them.
SET CONSTRAINTS ALL IMMEDIATE;
SELECT test_name, passed FROM verification_results ORDER BY test_name;
SELECT count(*) AS tests_passed, bool_and(passed) AS all_passed FROM verification_results;
ROLLBACK;

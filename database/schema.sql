-- Voltix Phase 2. Run once, as the database owner, in an EMPTY review database.
-- PostgreSQL 16+; no extensions, superuser privileges, or Neon-specific APIs.
-- No DROP/IF NOT EXISTS: an existing voltix schema makes the whole file fail safely.
BEGIN;
CREATE SCHEMA voltix;
REVOKE ALL ON SCHEMA voltix FROM PUBLIC;
SET LOCAL search_path = voltix, pg_catalog;

CREATE FUNCTION canonical_text(value text) RETURNS text
LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE
SET search_path = pg_catalog
AS $$ SELECT lower(btrim(regexp_replace(normalize(value, NFKC), '[[:space:]]+', ' ', 'g'))) $$;

CREATE FUNCTION canonical_phone(value text) RETURNS text
LANGUAGE plpgsql IMMUTABLE STRICT PARALLEL SAFE
SET search_path = pg_catalog
AS $$
DECLARE digits text := regexp_replace(value, '[^0-9]', '', 'g');
BEGIN
    IF left(digits, 2) = '00' THEN digits := substr(digits, 3); END IF;
    IF digits ~ '^01[0-9]{9}$' THEN digits := '20' || substr(digits, 2); END IF;
    RETURN CASE WHEN digits ~ '^[0-9]{7,15}$' THEN digits ELSE NULL END;
END $$;

CREATE TABLE roles (
    code text PRIMARY KEY CHECK (code IN ('admin', 'staff')),
    name text NOT NULL CHECK (btrim(name) <> '')
);
CREATE TABLE permissions (
    code text PRIMARY KEY CHECK (btrim(code) <> ''),
    description text NOT NULL CHECK (btrim(description) <> '')
);
CREATE TABLE role_permissions (
    role_code text NOT NULL REFERENCES roles(code) ON DELETE CASCADE,
    permission_code text NOT NULL REFERENCES permissions(code) ON DELETE CASCADE,
    PRIMARY KEY (role_code, permission_code)
);
CREATE INDEX role_permissions_permission_idx ON role_permissions(permission_code);

CREATE TABLE users (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    employee_code varchar(30) NOT NULL UNIQUE CHECK (btrim(employee_code) <> ''),
    name varchar(120) NOT NULL CHECK (btrim(name) <> ''),
    email varchar(254) NOT NULL CHECK (email ~ '^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$'),
    -- PHP password_hash/password_verify compatible encodings, never raw passwords.
    password_hash text NOT NULL CHECK (
        password_hash ~ '^\$2[aby]\$(1[0-6])\$[./A-Za-z0-9]{53}$'
        OR password_hash ~ '^\$argon2id\$v=19\$m=[0-9]+,t=[0-9]+,p=[0-9]+\$[A-Za-z0-9+/]+\$[A-Za-z0-9+/]+$'
    ),
    role_code text NOT NULL REFERENCES roles(code) ON DELETE RESTRICT,
    status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended')),
    phone varchar(40) NOT NULL DEFAULT '',
    last_active_at timestamptz CHECK (last_active_at IS NULL OR isfinite(last_active_at)),
    created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX users_email_key ON users(lower(email));
CREATE INDEX users_role_idx ON users(role_code);

CREATE TABLE categories (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name varchar(80) NOT NULL CHECK (btrim(name) <> '')
);
CREATE UNIQUE INDEX categories_name_key ON categories(canonical_text(name));

CREATE TABLE suppliers (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    supplier_code text GENERATED ALWAYS AS
        ('S-' || lpad(id::text, greatest(3, length(id::text)), '0')) STORED UNIQUE,
    name varchar(120) NOT NULL CHECK (btrim(name) <> ''),
    contact_person varchar(100) NOT NULL DEFAULT '',
    phone varchar(40) NOT NULL DEFAULT '',
    email varchar(254) NOT NULL DEFAULT '' CHECK
        (email = '' OR email ~ '^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$'),
    address varchar(500) NOT NULL DEFAULT '',
    status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'inactive')),
    created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX suppliers_name_key ON suppliers(canonical_text(name));
-- Contact matches identify candidates, not unique companies: ambiguity is possible in JS.
CREATE INDEX suppliers_email_idx ON suppliers(canonical_text(email)) WHERE email <> '';
CREATE INDEX suppliers_phone_idx ON suppliers(canonical_phone(phone)) WHERE phone <> '';

CREATE TABLE products (
    id bigint GENERATED ALWAYS AS IDENTITY (START WITH 1001) PRIMARY KEY,
    product_code text GENERATED ALWAYS AS ('P-' || id::text) STORED UNIQUE,
    sku varchar(100) NOT NULL UNIQUE CHECK (btrim(sku) <> ''),
    name varchar(160) NOT NULL CHECK (btrim(name) <> ''),
    category_id bigint NOT NULL REFERENCES categories(id) ON DELETE RESTRICT,
    supplier_id bigint REFERENCES suppliers(id) ON DELETE RESTRICT,
    price numeric(18,2) NOT NULL CHECK (price > 0 AND price <= 1000000000000),
    cost numeric(18,2) NOT NULL DEFAULT 0 CHECK (cost BETWEEN 0 AND 1000000000000),
    low_stock_threshold integer NOT NULL DEFAULT 5 CHECK (low_stock_threshold >= 0),
    description text NOT NULL DEFAULT '',
    status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
    created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
    -- Stock is derived from stock_movements; there is no independently editable balance.
);
CREATE INDEX products_category_idx ON products(category_id);
CREATE INDEX products_supplier_idx ON products(supplier_id);
CREATE INDEX products_active_name_idx ON products(name) WHERE status = 'active';

CREATE TABLE supplier_requests (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    request_code text NOT NULL DEFAULT ('SR-' || gen_random_uuid()::text) UNIQUE,
    request_type text NOT NULL CHECK (request_type IN ('supplier', 'products')),
    company_name varchar(120) NOT NULL CHECK (btrim(company_name) <> ''),
    contact_person varchar(100) NOT NULL CHECK (btrim(contact_person) <> ''),
    email varchar(254) NOT NULL CHECK (email ~ '^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$'),
    phone varchar(30) NOT NULL CHECK
        (phone ~ '^\+?[0-9[:space:]()-]+$' AND canonical_phone(phone) IS NOT NULL),
    address varchar(500) NOT NULL CHECK (btrim(address) <> ''),
    notes varchar(2000) NOT NULL DEFAULT '',
    -- A public proposal can name a category/product that does not yet exist.
    product_name varchar(160),
    category_name varchar(80),
    quantity integer,
    offered_unit_price_egp numeric(18,2),
    expected_delivery_date date CHECK (expected_delivery_date IS NULL OR
        (isfinite(expected_delivery_date) AND expected_delivery_date <= DATE '9999-12-31')),
    status text NOT NULL DEFAULT 'Pending' CHECK (status IN ('Pending', 'Approved', 'Rejected')),
    supplier_id bigint REFERENCES suppliers(id) ON DELETE RESTRICT,
    submitted_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP CHECK (isfinite(submitted_at)),
    reviewed_at timestamptz CHECK (reviewed_at IS NULL OR isfinite(reviewed_at)),
    reviewed_by_id bigint REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT request_product_fields CHECK (
        (request_type = 'supplier' AND product_name IS NULL AND category_name IS NULL
         AND quantity IS NULL AND offered_unit_price_egp IS NULL AND expected_delivery_date IS NULL)
        OR
        (request_type = 'products' AND product_name IS NOT NULL AND btrim(product_name) <> ''
         AND category_name IS NOT NULL AND btrim(category_name) <> ''
         AND quantity IS NOT NULL AND quantity BETWEEN 1 AND 1000000
         AND offered_unit_price_egp IS NOT NULL AND offered_unit_price_egp > 0
         AND offered_unit_price_egp <= 1000000000 AND expected_delivery_date IS NOT NULL)
    ),
    CONSTRAINT request_review_fields CHECK (
        (status = 'Pending' AND supplier_id IS NULL AND reviewed_at IS NULL AND reviewed_by_id IS NULL)
        OR (status = 'Approved' AND supplier_id IS NOT NULL AND reviewed_at IS NOT NULL AND reviewed_by_id IS NOT NULL)
        OR (status = 'Rejected' AND supplier_id IS NULL AND reviewed_at IS NOT NULL AND reviewed_by_id IS NOT NULL)
    ),
    CHECK (reviewed_at IS NULL OR reviewed_at >= submitted_at)
);
CREATE INDEX supplier_requests_queue_idx ON supplier_requests(status, submitted_at DESC);
CREATE INDEX supplier_requests_supplier_idx ON supplier_requests(supplier_id);
CREATE INDEX supplier_requests_reviewer_idx ON supplier_requests(reviewed_by_id);

CREATE TABLE store_settings (
    id boolean PRIMARY KEY DEFAULT true CHECK (id),
    store_name varchar(160) NOT NULL DEFAULT 'Voltix Electronics' CHECK (btrim(store_name) <> ''),
    store_branch varchar(160) NOT NULL DEFAULT 'Main Downtown Retail',
    store_phone varchar(40) NOT NULL DEFAULT '',
    store_email varchar(254) NOT NULL DEFAULT '' CHECK
        (store_email = '' OR store_email ~ '^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$'),
    store_address varchar(500) NOT NULL DEFAULT '',
    store_tax_id varchar(80) NOT NULL DEFAULT '',
    currency_symbol varchar(10) NOT NULL DEFAULT '$' CHECK (btrim(currency_symbol) <> ''),
    tax_rate numeric(5,2) NOT NULL DEFAULT 14 CHECK (tax_rate BETWEEN 0 AND 100),
    receipt_header varchar(500) NOT NULL DEFAULT 'Thank you for choosing Voltix Electronics!',
    receipt_footer varchar(1000) NOT NULL DEFAULT
        'Returns or exchanges valid within 14 days of purchase with original receipt and unsealed manufacturer packaging.',
    auto_print boolean NOT NULL DEFAULT true,
    scan_sound boolean NOT NULL DEFAULT true,
    low_stock_threshold integer NOT NULL DEFAULT 5 CHECK (low_stock_threshold >= 1),
    prevent_negative_stock boolean NOT NULL DEFAULT true,
    auto_deduct_stock boolean NOT NULL DEFAULT true,
    updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);
INSERT INTO store_settings(id) VALUES (true);

-- Draft is a transaction assembly state ONLY. Deferred triggers forbid committing drafts.
CREATE TABLE sales (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    sale_code text GENERATED ALWAYS AS
        ('S-' || lpad(id::text, greatest(6, length(id::text)), '0')) STORED UNIQUE,
    state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'posted')),
    sold_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP CHECK (isfinite(sold_at)),
    cashier_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    cashier_name varchar(120) NOT NULL DEFAULT '',
    customer_name varchar(200) NOT NULL DEFAULT '',
    note varchar(1000) NOT NULL DEFAULT '',
    discount_type text NOT NULL DEFAULT 'none' CHECK (discount_type IN ('none', 'percent', 'fixed')),
    discount_value numeric(18,2) NOT NULL DEFAULT 0 CHECK (discount_value BETWEEN 0 AND 1000000000000),
    subtotal numeric(18,2) NOT NULL DEFAULT 0 CHECK (subtotal BETWEEN 0 AND 1000000000000),
    discount_amount numeric(18,2) NOT NULL DEFAULT 0,
    tax_rate numeric(5,2) NOT NULL DEFAULT 0 CHECK (tax_rate BETWEEN 0 AND 100),
    tax_amount numeric(18,2) NOT NULL DEFAULT 0,
    total numeric(18,2) NOT NULL DEFAULT 0 CHECK (total BETWEEN 0 AND 1000000000000),
    currency_symbol varchar(10) NOT NULL DEFAULT '$',
    payment_method text NOT NULL CHECK (payment_method IN ('cash', 'card')),
    amount_tendered numeric(18,2) NOT NULL DEFAULT 0 CHECK (amount_tendered BETWEEN 0 AND 1000000000000),
    change_due numeric(18,2) GENERATED ALWAYS AS (amount_tendered - total) STORED,
    auto_deduct_stock boolean NOT NULL DEFAULT true,
    prevent_negative_stock boolean NOT NULL DEFAULT true,
    CHECK ((discount_type = 'none' AND discount_value = 0)
        OR (discount_type = 'percent' AND discount_value <= 100)
        OR discount_type = 'fixed'),
    CHECK (discount_amount BETWEEN 0 AND subtotal),
    CHECK (state = 'draft' OR discount_amount = CASE discount_type WHEN 'percent' THEN round(subtotal * discount_value / 100, 2)
        WHEN 'fixed' THEN discount_value ELSE 0 END),
    CHECK (tax_amount = round((subtotal - discount_amount) * tax_rate / 100, 2)),
    CHECK (total = subtotal - discount_amount + tax_amount),
    CHECK (state = 'draft' OR (amount_tendered >= total
        AND (payment_method = 'cash' OR amount_tendered = total)))
);
CREATE INDEX sales_cashier_date_idx ON sales(cashier_id, sold_at DESC);
CREATE INDEX sales_date_idx ON sales(sold_at DESC);

CREATE TABLE sale_items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    sale_id bigint NOT NULL REFERENCES sales(id) ON DELETE RESTRICT,
    product_id bigint NOT NULL REFERENCES products(id) ON DELETE RESTRICT,
    product_name varchar(160) NOT NULL DEFAULT '',
    sku varchar(100) NOT NULL DEFAULT '',
    unit_price numeric(18,2) NOT NULL DEFAULT 0 CHECK (unit_price BETWEEN 0 AND 1000000000000),
    quantity integer NOT NULL CHECK (quantity BETWEEN 1 AND 1000000),
    line_total numeric(24,2) GENERATED ALWAYS AS (unit_price * quantity) STORED,
    UNIQUE (sale_id, product_id),
    UNIQUE (id, sale_id) -- Target for return_items' same-sale composite FK.
);
CREATE INDEX sale_items_product_idx ON sale_items(product_id);

CREATE TABLE stock_receipts (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    receipt_code text GENERATED ALWAYS AS
        ('D-' || lpad(id::text, greatest(6, length(id::text)), '0')) STORED UNIQUE,
    state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'posted')),
    supplier_id bigint NOT NULL REFERENCES suppliers(id) ON DELETE RESTRICT,
    received_by_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    received_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP CHECK (isfinite(received_at)),
    delivery_reference varchar(200) NOT NULL DEFAULT ''
);
CREATE INDEX stock_receipts_supplier_date_idx ON stock_receipts(supplier_id, received_at DESC);
CREATE INDEX stock_receipts_actor_idx ON stock_receipts(received_by_id);
CREATE TABLE stock_receipt_items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    receipt_id bigint NOT NULL REFERENCES stock_receipts(id) ON DELETE RESTRICT,
    product_id bigint NOT NULL REFERENCES products(id) ON DELETE RESTRICT,
    quantity integer NOT NULL CHECK (quantity BETWEEN 1 AND 1000000),
    UNIQUE (receipt_id, product_id)
);
CREATE INDEX stock_receipt_items_product_idx ON stock_receipt_items(product_id);

CREATE TABLE returns (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    return_code text GENERATED ALWAYS AS
        ('R-' || lpad(id::text, greatest(6, length(id::text)), '0')) STORED UNIQUE,
    state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'posted')),
    sale_id bigint NOT NULL REFERENCES sales(id) ON DELETE RESTRICT,
    processed_by_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    processed_by_name varchar(120) NOT NULL DEFAULT '',
    returned_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP CHECK (isfinite(returned_at)),
    refund_method text NOT NULL CHECK (refund_method IN ('cash', 'card')),
    total_refund numeric(18,2) NOT NULL DEFAULT 0 CHECK (total_refund BETWEEN 0 AND 1000000000000),
    override_return_window boolean NOT NULL DEFAULT false,
    note varchar(1000) NOT NULL DEFAULT '',
    UNIQUE (id, sale_id)
);
CREATE INDEX returns_sale_date_idx ON returns(sale_id, returned_at DESC);
CREATE INDEX returns_actor_date_idx ON returns(processed_by_id, returned_at DESC);
CREATE TABLE return_items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    return_id bigint NOT NULL,
    sale_id bigint NOT NULL,
    sale_item_id bigint NOT NULL,
    quantity integer NOT NULL CHECK (quantity BETWEEN 1 AND 1000000),
    reason text NOT NULL CHECK (reason IN ('Defective', 'Wrong item', 'Customer changed mind', 'Damaged in store', 'Other')),
    restock boolean NOT NULL,
    refund_amount numeric(18,2) NOT NULL DEFAULT 0 CHECK (refund_amount BETWEEN 0 AND 1000000000000),
    UNIQUE (return_id, sale_item_id),
    FOREIGN KEY (return_id, sale_id) REFERENCES returns(id, sale_id) ON DELETE RESTRICT,
    FOREIGN KEY (sale_item_id, sale_id) REFERENCES sale_items(id, sale_id) ON DELETE RESTRICT
    -- sale_id is repeated only to enforce that both parents refer to the SAME sale.
);
CREATE INDEX return_items_sale_item_idx ON return_items(sale_item_id, sale_id);

CREATE TABLE stock_movements (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    product_id bigint NOT NULL REFERENCES products(id) ON DELETE RESTRICT,
    movement_type text NOT NULL CHECK (movement_type IN ('initial', 'adjust', 'receive', 'sale', 'return')),
    quantity_change integer NOT NULL CHECK (quantity_change BETWEEN -1000000 AND 1000000),
    stock_before bigint NOT NULL DEFAULT 0,
    stock_after bigint NOT NULL DEFAULT 0,
    reason varchar(1000) NOT NULL CHECK (btrim(reason) <> ''),
    reference varchar(200) NOT NULL DEFAULT '',
    actor_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    actor_name varchar(120) NOT NULL DEFAULT '',
    product_name varchar(160) NOT NULL DEFAULT '',
    sku varchar(100) NOT NULL DEFAULT '',
    occurred_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP CHECK (isfinite(occurred_at)),
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp() CHECK (isfinite(recorded_at)),
    sale_item_id bigint UNIQUE REFERENCES sale_items(id) ON DELETE RESTRICT,
    receipt_item_id bigint UNIQUE REFERENCES stock_receipt_items(id) ON DELETE RESTRICT,
    return_item_id bigint UNIQUE REFERENCES return_items(id) ON DELETE RESTRICT,
    CHECK (stock_after = stock_before + quantity_change),
    CHECK (
        (movement_type = 'initial' AND quantity_change >= 0 AND num_nonnulls(sale_item_id, receipt_item_id, return_item_id) = 0)
        OR (movement_type = 'adjust' AND quantity_change <> 0 AND num_nonnulls(sale_item_id, receipt_item_id, return_item_id) = 0)
        OR (movement_type = 'sale' AND quantity_change < 0 AND sale_item_id IS NOT NULL AND receipt_item_id IS NULL AND return_item_id IS NULL)
        OR (movement_type = 'receive' AND quantity_change > 0 AND receipt_item_id IS NOT NULL AND sale_item_id IS NULL AND return_item_id IS NULL)
        OR (movement_type = 'return' AND quantity_change > 0 AND return_item_id IS NOT NULL AND sale_item_id IS NULL AND receipt_item_id IS NULL)
    )
);
CREATE UNIQUE INDEX stock_movements_initial_key ON stock_movements(product_id) WHERE movement_type = 'initial';
CREATE INDEX stock_movements_product_idx ON stock_movements(product_id, id) INCLUDE (quantity_change);
CREATE INDEX stock_movements_date_idx ON stock_movements(occurred_at DESC);
CREATE INDEX stock_movements_actor_idx ON stock_movements(actor_id);

-- These are fixed application roles, not PostgreSQL login roles.
INSERT INTO roles(code, name) VALUES ('admin', 'Administrator'), ('staff', 'Staff / Cashier');
INSERT INTO permissions(code, description) VALUES
    ('dashboard:read', 'View the permitted operational dashboard'),
    ('product:read', 'View products'), ('product:write', 'Create, edit and archive products'),
    ('product:delete', 'Delete products without historical references'),
    ('inventory:read', 'View stock'), ('inventory:write', 'Receive and adjust stock'),
    ('movement:read', 'View stock movement history'), ('pos:sell', 'Complete POS checkout'),
    ('sales:read:own', 'View own sales from the last seven days'), ('sales:read:all', 'View all sales'),
    ('sales:export', 'Export sales'), ('returns:process:own', 'Return own visible sales'),
    ('returns:process:all', 'Return any eligible sale'), ('returns:read:own', 'View own processed returns'),
    ('returns:read:all', 'View all returns'), ('returns:override', 'Override the fourteen-day return window'),
    ('supplier:read', 'View suppliers'), ('supplier:write', 'Manage suppliers and review requests'),
    ('supplier:delete', 'Delete unreferenced suppliers'), ('reports:read', 'View and export reports'),
    ('users:write', 'Manage employees'), ('settings:write', 'Manage settings and data utilities');
INSERT INTO role_permissions SELECT 'admin', code FROM permissions;
INSERT INTO role_permissions(role_code, permission_code)
SELECT 'staff', code FROM permissions WHERE code IN (
    'dashboard:read', 'product:read', 'inventory:read', 'movement:read', 'pos:sell',
    'sales:read:own', 'returns:process:own', 'returns:read:own'
);

CREATE VIEW product_inventory AS
SELECT p.*, coalesce(m.stock, 0)::bigint AS stock,
    CASE WHEN coalesce(m.stock, 0) <= 0 THEN 'out'
         WHEN m.stock <= p.low_stock_threshold THEN 'low' ELSE 'in-stock' END AS stock_status
FROM products p LEFT JOIN (
    SELECT product_id, sum(quantity_change) AS stock FROM stock_movements GROUP BY product_id
) m ON m.product_id = p.id;

CREATE VIEW sale_item_balances AS
SELECT si.*, coalesce(r.returned_quantity, 0)::bigint AS returned_quantity,
    si.quantity - coalesce(r.returned_quantity, 0) AS returnable_quantity
FROM sale_items si LEFT JOIN (
    SELECT ri.sale_item_id, sum(ri.quantity) AS returned_quantity
    FROM return_items ri JOIN returns r ON r.id = ri.return_id
    WHERE r.state = 'posted' GROUP BY ri.sale_item_id
) r ON r.sale_item_id = si.id;

CREATE VIEW sale_summary AS
SELECT s.*, b.items_count, b.units_sold, coalesce(r.refunded_total, 0) AS refunded_total,
    s.total - coalesce(r.refunded_total, 0) AS net_total,
    CASE WHEN b.returned_units = b.units_sold THEN 'fully_returned'
         WHEN b.returned_units > 0 THEN 'partially_returned' ELSE 'completed' END AS status
FROM sales s JOIN (
    SELECT sale_id, count(*) AS items_count, sum(quantity) AS units_sold,
        sum(returned_quantity) AS returned_units FROM sale_item_balances GROUP BY sale_id
) b ON b.sale_id = s.id
LEFT JOIN (SELECT sale_id, sum(total_refund) AS refunded_total FROM returns
    WHERE state = 'posted' GROUP BY sale_id) r ON r.sale_id = s.id
WHERE s.state = 'posted';

CREATE VIEW return_summary AS
SELECT r.*, s.sale_code, s.currency_symbol, b.items_count, b.units_returned
FROM returns r JOIN sales s ON s.id = r.sale_id
JOIN (SELECT return_id, count(*) AS items_count, sum(quantity) AS units_returned
      FROM return_items GROUP BY return_id) b ON b.return_id = r.id
WHERE r.state = 'posted';

-- Volatile trigger queries take fresh snapshots after row/advisory locks under READ COMMITTED.
-- Reject other write isolation levels rather than silently permitting stale aggregate checks.
CREATE FUNCTION require_read_committed() RETURNS void
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
BEGIN
    IF current_setting('transaction_isolation') <> 'read committed' THEN
        RAISE EXCEPTION 'Voltix writes require READ COMMITTED isolation' USING ERRCODE = '25001';
    END IF;
END $$;

CREATE FUNCTION require_permission(actor bigint, permission text) RETURNS void
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM users u JOIN role_permissions rp ON rp.role_code = u.role_code
                   WHERE u.id = actor AND u.status = 'active' AND rp.permission_code = permission) THEN
        RAISE EXCEPTION 'Active employee % requires permission %', actor, permission USING ERRCODE = '42501';
    END IF;
END $$;

CREATE FUNCTION touch_record() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
BEGIN
    IF NEW.id IS DISTINCT FROM OLD.id THEN
        RAISE EXCEPTION 'Record identifiers are immutable' USING ERRCODE = '23514';
    END IF;
    NEW.updated_at := clock_timestamp();
    RETURN NEW;
END $$;
CREATE TRIGGER products_touch BEFORE UPDATE ON products FOR EACH ROW EXECUTE FUNCTION touch_record();
CREATE TRIGGER suppliers_touch BEFORE UPDATE ON suppliers FOR EACH ROW EXECUTE FUNCTION touch_record();
CREATE TRIGGER settings_touch BEFORE UPDATE ON store_settings FOR EACH ROW EXECUTE FUNCTION touch_record();
CREATE TRIGGER users_touch BEFORE UPDATE ON users FOR EACH ROW EXECUTE FUNCTION touch_record();

CREATE FUNCTION normalize_product_sku() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
BEGIN
    NEW.sku := upper(btrim(regexp_replace(NEW.sku, '[[:space:]]+', ' ', 'g')));
    RETURN NEW;
END $$;
CREATE TRIGGER products_normalize_sku BEFORE INSERT OR UPDATE OF sku ON products
FOR EACH ROW EXECUTE FUNCTION normalize_product_sku();

CREATE FUNCTION protect_last_admin() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
BEGIN
    PERFORM require_read_committed();
    IF OLD.role_code = 'admin' AND OLD.status = 'active'
       AND (TG_OP = 'DELETE' OR NEW.role_code <> 'admin' OR NEW.status <> 'active') THEN
        PERFORM pg_advisory_xact_lock(8611, 1);
        IF NOT EXISTS (SELECT 1 FROM users WHERE role_code = 'admin' AND status = 'active' AND id <> OLD.id) THEN
            RAISE EXCEPTION 'The last active administrator must be retained' USING ERRCODE = '23514';
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER users_protect_admin BEFORE UPDATE OR DELETE ON users
FOR EACH ROW EXECUTE FUNCTION protect_last_admin();

CREATE FUNCTION review_supplier_request() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
BEGIN
    PERFORM require_read_committed();
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'Pending' THEN
            RAISE EXCEPTION 'New requests must be Pending' USING ERRCODE = '23514';
        END IF;
        IF NEW.expected_delivery_date < (CURRENT_TIMESTAMP AT TIME ZONE 'Africa/Cairo')::date THEN
            RAISE EXCEPTION 'Delivery date cannot precede submission day in Cairo' USING ERRCODE = '23514';
        END IF;
    ELSE
        IF OLD.status <> 'Pending' OR NEW.status NOT IN ('Approved', 'Rejected') THEN
            RAISE EXCEPTION 'Only Pending requests can be reviewed, once' USING ERRCODE = '23514';
        END IF;
        IF (to_jsonb(NEW) - ARRAY['status','supplier_id','reviewed_at','reviewed_by_id'])
           IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','supplier_id','reviewed_at','reviewed_by_id']) THEN
            RAISE EXCEPTION 'Submitted request content is immutable' USING ERRCODE = '23514';
        END IF;
        PERFORM require_permission(NEW.reviewed_by_id, 'supplier:write');
        NEW.reviewed_at := CURRENT_TIMESTAMP;
    END IF;
    RETURN NEW; -- No stock operations here. Approval and receiving are separate workflows.
END $$;
CREATE TRIGGER supplier_requests_review BEFORE INSERT OR UPDATE ON supplier_requests
FOR EACH ROW EXECUTE FUNCTION review_supplier_request();

CREATE FUNCTION guard_document_line() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
DECLARE parent_id bigint; parent_state text;
BEGIN
    PERFORM require_read_committed();
    IF TG_OP = 'UPDATE' AND (NEW.id <> OLD.id OR
        to_jsonb(NEW)->>TG_ARGV[1] IS DISTINCT FROM to_jsonb(OLD)->>TG_ARGV[1]) THEN
        RAISE EXCEPTION 'Line identity and parent are immutable' USING ERRCODE = '23514';
    END IF;
    parent_id := (CASE WHEN TG_OP = 'DELETE' THEN to_jsonb(OLD) ELSE to_jsonb(NEW) END ->> TG_ARGV[1])::bigint;
    EXECUTE format('SELECT state FROM voltix.%I WHERE id = $1 FOR UPDATE', TG_ARGV[0]) INTO parent_state USING parent_id;
    IF parent_state IS NULL THEN
        RAISE EXCEPTION 'Missing parent document' USING ERRCODE = '23503';
    END IF;
    IF parent_state <> 'draft' THEN
        RAISE EXCEPTION 'Posted document lines are immutable' USING ERRCODE = '23514';
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER sale_items_guard BEFORE INSERT OR UPDATE OR DELETE ON sale_items
FOR EACH ROW EXECUTE FUNCTION guard_document_line('sales', 'sale_id');
CREATE TRIGGER receipt_items_guard BEFORE INSERT OR UPDATE OR DELETE ON stock_receipt_items
FOR EACH ROW EXECUTE FUNCTION guard_document_line('stock_receipts', 'receipt_id');
CREATE TRIGGER return_items_guard BEFORE INSERT OR UPDATE OR DELETE ON return_items
FOR EACH ROW EXECUTE FUNCTION guard_document_line('returns', 'return_id');

CREATE FUNCTION prepare_sale() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
DECLARE settings store_settings%ROWTYPE; actor users%ROWTYPE; line record; available bigint;
BEGIN
    PERFORM require_read_committed();
    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'draft' THEN RAISE EXCEPTION 'Assemble a draft before posting' USING ERRCODE = '23514'; END IF;
        RETURN NEW;
    END IF;
    IF OLD.state = 'posted' THEN RAISE EXCEPTION 'Posted sales are immutable; use a return' USING ERRCODE = '23514'; END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    IF NEW.id <> OLD.id THEN RAISE EXCEPTION 'Sale identity is immutable' USING ERRCODE = '23514'; END IF;
    IF NEW.state <> 'posted' THEN RETURN NEW; END IF;
    PERFORM require_permission(NEW.cashier_id, 'pos:sell');
    SELECT * INTO STRICT actor FROM users WHERE id = NEW.cashier_id;
    SELECT * INTO STRICT settings FROM store_settings WHERE id FOR SHARE;
    IF NEW.sold_at > CURRENT_TIMESTAMP THEN RAISE EXCEPTION 'Sale date is in the future' USING ERRCODE = '23514'; END IF;
    IF NOT EXISTS (SELECT 1 FROM sale_items WHERE sale_id = NEW.id) THEN
        RAISE EXCEPTION 'A sale needs at least one item' USING ERRCODE = '23514';
    END IF;
    -- Consistent ordering avoids the common multi-product checkout deadlock.
    PERFORM p.id FROM products p JOIN sale_items si ON si.product_id = p.id
        WHERE si.sale_id = NEW.id ORDER BY p.id FOR UPDATE OF p;
    FOR line IN SELECT si.product_id, si.quantity, p.status FROM sale_items si
        JOIN products p ON p.id = si.product_id WHERE si.sale_id = NEW.id LOOP
        IF line.status <> 'active' THEN RAISE EXCEPTION 'Archived products cannot be sold' USING ERRCODE = '23514'; END IF;
        SELECT coalesce(sum(quantity_change), 0) INTO available FROM stock_movements WHERE product_id = line.product_id;
        IF settings.prevent_negative_stock AND line.quantity > available THEN
            RAISE EXCEPTION 'Insufficient stock for product %', line.product_id USING ERRCODE = '23514';
        END IF;
    END LOOP;
    UPDATE sale_items si SET product_name = p.name, sku = p.sku, unit_price = p.price
        FROM products p WHERE si.sale_id = NEW.id AND si.product_id = p.id;
    SELECT sum(line_total) INTO NEW.subtotal FROM sale_items WHERE sale_id = NEW.id;
    NEW.cashier_name := actor.name;
    NEW.currency_symbol := settings.currency_symbol;
    NEW.tax_rate := settings.tax_rate;
    NEW.auto_deduct_stock := settings.auto_deduct_stock;
    NEW.prevent_negative_stock := settings.prevent_negative_stock;
    IF actor.role_code = 'staff' AND
       ((NEW.discount_type = 'percent' AND NEW.discount_value > 10)
        OR (NEW.discount_type = 'fixed' AND NEW.discount_value > NEW.subtotal * 0.10)) THEN
        RAISE EXCEPTION 'Staff discounts are limited to ten percent' USING ERRCODE = '23514';
    END IF;
    NEW.discount_amount := CASE NEW.discount_type WHEN 'percent' THEN round(NEW.subtotal * NEW.discount_value / 100, 2)
        WHEN 'fixed' THEN NEW.discount_value ELSE 0 END;
    NEW.tax_amount := round((NEW.subtotal - NEW.discount_amount) * NEW.tax_rate / 100, 2);
    NEW.total := NEW.subtotal - NEW.discount_amount + NEW.tax_amount;
    IF NEW.payment_method = 'card' THEN NEW.amount_tendered := NEW.total; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER sales_prepare BEFORE INSERT OR UPDATE OR DELETE ON sales
FOR EACH ROW EXECUTE FUNCTION prepare_sale();

CREATE FUNCTION prepare_receipt() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
BEGIN
    PERFORM require_read_committed();
    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'draft' THEN RAISE EXCEPTION 'Assemble a draft before posting' USING ERRCODE = '23514'; END IF;
        RETURN NEW;
    END IF;
    IF OLD.state = 'posted' THEN RAISE EXCEPTION 'Posted receipts are immutable' USING ERRCODE = '23514'; END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    IF NEW.id <> OLD.id THEN RAISE EXCEPTION 'Receipt identity is immutable' USING ERRCODE = '23514'; END IF;
    IF NEW.state <> 'posted' THEN RETURN NEW; END IF;
    PERFORM require_permission(NEW.received_by_id, 'inventory:write');
    IF NEW.received_at > CURRENT_TIMESTAMP THEN RAISE EXCEPTION 'Receipt date is in the future' USING ERRCODE = '23514'; END IF;
    IF NOT EXISTS (SELECT 1 FROM stock_receipt_items WHERE receipt_id = NEW.id) THEN
        RAISE EXCEPTION 'A receipt needs at least one item' USING ERRCODE = '23514';
    END IF;
    PERFORM p.id FROM products p JOIN stock_receipt_items i ON i.product_id = p.id
        WHERE i.receipt_id = NEW.id ORDER BY p.id FOR UPDATE OF p;
    IF EXISTS (SELECT 1 FROM stock_receipt_items i JOIN products p ON p.id = i.product_id
               WHERE i.receipt_id = NEW.id AND p.status <> 'active') THEN
        RAISE EXCEPTION 'Only active products can be received' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER receipts_prepare BEFORE INSERT OR UPDATE OR DELETE ON stock_receipts
FOR EACH ROW EXECUTE FUNCTION prepare_receipt();

CREATE FUNCTION prepare_return() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
DECLARE original sales%ROWTYPE; actor users%ROWTYPE; line record; already bigint;
    paid numeric; balance numeric; amount numeric; last_line bigint; final_return boolean;
BEGIN
    PERFORM require_read_committed();
    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'draft' THEN RAISE EXCEPTION 'Assemble a draft before posting' USING ERRCODE = '23514'; END IF;
        RETURN NEW;
    END IF;
    IF OLD.state = 'posted' THEN RAISE EXCEPTION 'Posted returns are immutable' USING ERRCODE = '23514'; END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    IF NEW.id <> OLD.id OR NEW.sale_id <> OLD.sale_id THEN
        RAISE EXCEPTION 'Return identity and original sale are immutable' USING ERRCODE = '23514';
    END IF;
    IF NEW.state <> 'posted' THEN RETURN NEW; END IF;
    -- Serializes ALL returns of this sale, including quantity and refund-balance checks.
    SELECT * INTO STRICT original FROM sales WHERE id = NEW.sale_id FOR UPDATE;
    SELECT * INTO STRICT actor FROM users WHERE id = NEW.processed_by_id;
    PERFORM require_permission(NEW.processed_by_id,
        CASE WHEN actor.role_code = 'admin' THEN 'returns:process:all' ELSE 'returns:process:own' END);
    IF original.state <> 'posted' OR original.sold_at > CURRENT_TIMESTAMP
       OR NEW.returned_at < original.sold_at OR NEW.returned_at > CURRENT_TIMESTAMP THEN
        RAISE EXCEPTION 'Invalid original sale or return date' USING ERRCODE = '23514';
    END IF;
    IF actor.role_code = 'staff' AND (original.cashier_id <> actor.id OR CURRENT_TIMESTAMP - original.sold_at > interval '7 days') THEN
        RAISE EXCEPTION 'Staff can return only their own sales from the last seven days' USING ERRCODE = '42501';
    END IF;
    IF NEW.override_return_window THEN PERFORM require_permission(actor.id, 'returns:override'); END IF;
    IF CURRENT_TIMESTAMP - original.sold_at > interval '14 days' AND NOT NEW.override_return_window THEN
        RAISE EXCEPTION 'The fourteen-day return window has expired' USING ERRCODE = '23514';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM return_items WHERE return_id = NEW.id) THEN
        RAISE EXCEPTION 'A return needs at least one item' USING ERRCODE = '23514';
    END IF;
    PERFORM p.id FROM products p JOIN sale_items si ON si.product_id = p.id
        JOIN return_items ri ON ri.sale_item_id = si.id
        WHERE ri.return_id = NEW.id ORDER BY p.id FOR UPDATE OF p;
    -- Match the prototype: archived products may be refunded, but are not restocked.
    UPDATE return_items ri SET restock = false FROM sale_items si JOIN products p ON p.id = si.product_id
        WHERE ri.return_id = NEW.id AND ri.sale_item_id = si.id AND p.status <> 'active';
    SELECT coalesce(sum(total_refund), 0) INTO paid FROM returns WHERE sale_id = NEW.sale_id AND state = 'posted';
    balance := original.total - paid;
    IF balance < 0 THEN RAISE EXCEPTION 'Refund history exceeds original payment' USING ERRCODE = '23514'; END IF;
    FOR line IN SELECT ri.*, si.unit_price, si.quantity AS sold_quantity FROM return_items ri
        JOIN sale_items si ON si.id = ri.sale_item_id WHERE ri.return_id = NEW.id ORDER BY ri.id LOOP
        SELECT coalesce(sum(ri.quantity), 0) INTO already FROM return_items ri JOIN returns r ON r.id = ri.return_id
            WHERE ri.sale_item_id = line.sale_item_id AND r.state = 'posted';
        IF already + line.quantity > line.sold_quantity THEN
            RAISE EXCEPTION 'Return quantity exceeds sold quantity for sale item %', line.sale_item_id USING ERRCODE = '23514';
        END IF;
        amount := least(balance, round(line.unit_price * line.quantity *
            (CASE WHEN original.subtotal = 0 THEN 0 ELSE 1 - original.discount_amount / original.subtotal END)
            * (1 + original.tax_rate / 100), 2));
        UPDATE return_items SET refund_amount = amount WHERE id = line.id;
        balance := balance - amount;
        last_line := line.id;
    END LOOP;
    SELECT NOT EXISTS (
        SELECT 1 FROM sale_item_balances si LEFT JOIN return_items ri
            ON ri.sale_item_id = si.id AND ri.return_id = NEW.id
        WHERE si.sale_id = NEW.sale_id AND si.returnable_quantity <> coalesce(ri.quantity, 0)
    ) INTO final_return;
    -- Cap every partial refund; settle rounding cents on the final returned line.
    IF final_return THEN UPDATE return_items SET refund_amount = refund_amount + balance WHERE id = last_line; END IF;
    SELECT sum(refund_amount) INTO NEW.total_refund FROM return_items WHERE return_id = NEW.id;
    NEW.processed_by_name := actor.name;
    RETURN NEW;
END $$;
CREATE TRIGGER returns_prepare BEFORE INSERT OR UPDATE OR DELETE ON returns
FOR EACH ROW EXECUTE FUNCTION prepare_return();

CREATE FUNCTION guard_stock_movement() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
DECLARE p products%ROWTYPE; origin record; before_quantity bigint; prevent_negative boolean := true;
BEGIN
    PERFORM require_read_committed();
    SELECT * INTO p FROM products WHERE id = NEW.product_id FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Missing movement product' USING ERRCODE = '23503'; END IF;
    IF NEW.movement_type IN ('initial', 'adjust') THEN
        PERFORM require_permission(NEW.actor_id, 'inventory:write');
        IF NEW.movement_type = 'initial' AND EXISTS (SELECT 1 FROM stock_movements WHERE product_id = NEW.product_id) THEN
            RAISE EXCEPTION 'Initial stock must be the first movement' USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.movement_type = 'sale' THEN
        SELECT si.product_id, -si.quantity AS delta, s.cashier_id AS actor, s.state, s.auto_deduct_stock AS enabled,
            s.prevent_negative_stock AS prevent, s.sold_at AS at, s.sale_code AS ref
        INTO origin FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE si.id = NEW.sale_item_id;
        IF NOT FOUND THEN RAISE EXCEPTION 'Missing sale item' USING ERRCODE = '23503'; END IF;
        prevent_negative := origin.prevent;
    ELSIF NEW.movement_type = 'receive' THEN
        SELECT i.product_id, i.quantity AS delta, r.received_by_id AS actor, r.state, true AS enabled,
            r.received_at AS at, r.delivery_reference::text AS ref
        INTO origin FROM stock_receipt_items i JOIN stock_receipts r ON r.id = i.receipt_id WHERE i.id = NEW.receipt_item_id;
        IF NOT FOUND THEN RAISE EXCEPTION 'Missing receipt item' USING ERRCODE = '23503'; END IF;
    ELSIF NEW.movement_type = 'return' THEN
        SELECT si.product_id, ri.quantity AS delta, r.processed_by_id AS actor, r.state, ri.restock AS enabled,
            r.returned_at AS at, r.return_code AS ref
        INTO origin FROM return_items ri JOIN returns r ON r.id = ri.return_id
            JOIN sale_items si ON si.id = ri.sale_item_id WHERE ri.id = NEW.return_item_id;
        IF NOT FOUND THEN RAISE EXCEPTION 'Missing return item' USING ERRCODE = '23503'; END IF;
    END IF;
    IF NEW.movement_type IN ('sale', 'receive', 'return') THEN
        IF origin.state <> 'posted' OR NOT origin.enabled OR NEW.product_id <> origin.product_id
           OR NEW.quantity_change <> origin.delta OR NEW.actor_id <> origin.actor THEN
            RAISE EXCEPTION 'Movement does not match its posted source line' USING ERRCODE = '23514';
        END IF;
        NEW.occurred_at := origin.at;
        NEW.reference := origin.ref;
    END IF;
    SELECT coalesce(sum(quantity_change), 0) INTO before_quantity FROM stock_movements WHERE product_id = NEW.product_id;
    IF NEW.quantity_change < 0 AND before_quantity + NEW.quantity_change < 0 AND prevent_negative THEN
        RAISE EXCEPTION 'Stock cannot fall below zero' USING ERRCODE = '23514';
    END IF;
    NEW.stock_before := before_quantity;
    NEW.stock_after := before_quantity + NEW.quantity_change;
    NEW.product_name := p.name;
    NEW.sku := p.sku;
    SELECT name INTO NEW.actor_name FROM users WHERE id = NEW.actor_id;
    NEW.recorded_at := clock_timestamp();
    UPDATE products SET updated_at = NEW.recorded_at WHERE id = NEW.product_id;
    RETURN NEW;
END $$;
CREATE TRIGGER stock_movements_guard BEFORE INSERT ON stock_movements
FOR EACH ROW EXECUTE FUNCTION guard_stock_movement();

CREATE FUNCTION post_stock_movements() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
BEGIN
    IF NEW.state <> 'posted' OR OLD.state = 'posted' THEN RETURN NULL; END IF;
    IF TG_TABLE_NAME = 'sales' THEN
        IF NEW.auto_deduct_stock THEN
            INSERT INTO stock_movements(product_id, movement_type, quantity_change, reason, actor_id, sale_item_id)
            SELECT product_id, 'sale', -quantity, 'POS sale', NEW.cashier_id, id
            FROM sale_items WHERE sale_id = NEW.id ORDER BY product_id;
        END IF;
    ELSIF TG_TABLE_NAME = 'stock_receipts' THEN
        INSERT INTO stock_movements(product_id, movement_type, quantity_change, reason, actor_id, receipt_item_id)
        SELECT product_id, 'receive', quantity, 'Delivery received', NEW.received_by_id, id
        FROM stock_receipt_items WHERE receipt_id = NEW.id ORDER BY product_id;
    ELSIF TG_TABLE_NAME = 'returns' THEN
        INSERT INTO stock_movements(product_id, movement_type, quantity_change, reason, actor_id, return_item_id)
        SELECT si.product_id, 'return', ri.quantity, ri.reason, NEW.processed_by_id, ri.id
        FROM return_items ri JOIN sale_items si ON si.id = ri.sale_item_id
        WHERE ri.return_id = NEW.id AND ri.restock ORDER BY si.product_id;
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER sales_post AFTER UPDATE ON sales FOR EACH ROW EXECUTE FUNCTION post_stock_movements();
CREATE TRIGGER receipts_post AFTER UPDATE ON stock_receipts FOR EACH ROW EXECUTE FUNCTION post_stock_movements();
CREATE TRIGGER returns_post AFTER UPDATE ON returns FOR EACH ROW EXECUTE FUNCTION post_stock_movements();

CREATE FUNCTION require_posted_document() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
DECLARE final_state text;
BEGIN
    EXECUTE format('SELECT state FROM voltix.%I WHERE id = $1', TG_TABLE_NAME) INTO final_state USING NEW.id;
    IF final_state = 'draft' THEN
        RAISE EXCEPTION 'Incomplete % document %: post it before commit', TG_TABLE_NAME, NEW.id USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER sales_complete AFTER INSERT OR UPDATE ON sales
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_posted_document();
CREATE CONSTRAINT TRIGGER receipts_complete AFTER INSERT OR UPDATE ON stock_receipts
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_posted_document();
CREATE CONSTRAINT TRIGGER returns_complete AFTER INSERT OR UPDATE ON returns
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_posted_document();

CREATE FUNCTION reject_history_change() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, voltix AS $$
BEGIN
    RAISE EXCEPTION 'History/configuration cannot be removed this way; use documented workflows' USING ERRCODE = '23514';
END $$;
CREATE TRIGGER movements_immutable BEFORE UPDATE OR DELETE ON stock_movements
FOR EACH ROW EXECUTE FUNCTION reject_history_change();
CREATE TRIGGER settings_keep_singleton BEFORE DELETE ON store_settings
FOR EACH ROW EXECUTE FUNCTION reject_history_change();
CREATE TRIGGER requests_keep_history BEFORE DELETE ON supplier_requests
FOR EACH ROW EXECUTE FUNCTION reject_history_change();
-- Row triggers do not protect against TRUNCATE; block it explicitly on durable data.
DO $$
DECLARE table_name text;
BEGIN
    FOREACH table_name IN ARRAY ARRAY['users','products','suppliers','categories','store_settings',
        'supplier_requests','sales','sale_items','stock_receipts','stock_receipt_items',
        'returns','return_items','stock_movements'] LOOP
        EXECUTE format('CREATE TRIGGER no_truncate BEFORE TRUNCATE ON voltix.%I FOR EACH STATEMENT EXECUTE FUNCTION voltix.reject_history_change()', table_name);
    END LOOP;
END $$;

-- All functions are SECURITY INVOKER. The future trusted backend still authenticates
-- callers and checks every read/write; actor_id is attribution, not proof of identity.
REVOKE ALL ON ALL TABLES IN SCHEMA voltix FROM PUBLIC;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA voltix FROM PUBLIC;
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA voltix FROM PUBLIC;
ALTER DEFAULT PRIVILEGES IN SCHEMA voltix REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
COMMIT;

# Voltix PostgreSQL relationships

This diagram covers all 16 tables in `schema.sql`. Attributes are abbreviated to keep the relationships readable; the SQL file defines every column, type, index, and constraint.

```mermaid
erDiagram
    roles ||--o{ users : assigns
    roles ||--o{ role_permissions : grants
    permissions ||--o{ role_permissions : includes
    categories ||--o{ products : classifies
    suppliers o|--o{ products : preferred_supplier
    suppliers o|--o{ supplier_requests : approved_link
    users o|--o{ supplier_requests : reviews
    suppliers ||--o{ stock_receipts : delivers
    users ||--o{ stock_receipts : receives
    stock_receipts ||--|{ stock_receipt_items : contains
    products ||--o{ stock_receipt_items : received_product
    users ||--o{ sales : cashier
    sales ||--|{ sale_items : contains
    products ||--o{ sale_items : sold_product
    sales ||--o{ returns : original_sale
    users ||--o{ returns : processes
    returns ||--|{ return_items : contains
    sale_items ||--o{ return_items : original_line
    products ||--o{ stock_movements : ledger
    users ||--o{ stock_movements : records
    sale_items o|--o| stock_movements : sale_source
    stock_receipt_items o|--|| stock_movements : receiving_source
    return_items o|--o| stock_movements : restock_source

    roles {
        text code PK
        text name
    }
    permissions {
        text code PK
        text description
    }
    role_permissions {
        text role_code PK, FK
        text permission_code PK, FK
    }
    users {
        bigint id PK
        varchar employee_code UK
        varchar name
        varchar email UK
        text password_hash
        text role_code FK
        text status
        varchar phone
        timestamptz last_active_at
    }
    categories {
        bigint id PK
        varchar name UK
    }
    suppliers {
        bigint id PK
        text supplier_code UK
        varchar name UK
        varchar contact_person
        varchar phone
        varchar email
        varchar address
        text status
    }
    products {
        bigint id PK
        text product_code UK
        varchar sku UK
        varchar name
        bigint category_id FK
        bigint supplier_id FK
        numeric price
        numeric cost
        integer low_stock_threshold
        text description
        text status
    }
    supplier_requests {
        bigint id PK
        text request_code UK
        text request_type
        varchar company_name
        varchar contact_person
        varchar email
        varchar phone
        varchar address
        varchar product_name
        varchar category_name
        integer quantity
        numeric offered_unit_price_egp
        date expected_delivery_date
        text status
        bigint supplier_id FK
        bigint reviewed_by_id FK
        timestamptz submitted_at
        timestamptz reviewed_at
    }
    stock_receipts {
        bigint id PK
        text receipt_code UK
        text state
        bigint supplier_id FK
        bigint received_by_id FK
        timestamptz received_at
        varchar delivery_reference
    }
    stock_receipt_items {
        bigint id PK
        bigint receipt_id FK
        bigint product_id FK
        integer quantity
    }
    sales {
        bigint id PK
        text sale_code UK
        text state
        bigint cashier_id FK
        varchar cashier_name
        timestamptz sold_at
        varchar customer_name
        text discount_type
        numeric discount_value
        numeric subtotal
        numeric discount_amount
        numeric tax_rate
        numeric tax_amount
        numeric total
        text payment_method
        numeric amount_tendered
        numeric change_due
        boolean auto_deduct_stock
        boolean prevent_negative_stock
    }
    sale_items {
        bigint id PK
        bigint sale_id FK
        bigint product_id FK
        varchar product_name
        varchar sku
        numeric unit_price
        integer quantity
        numeric line_total
    }
    returns {
        bigint id PK
        text return_code UK
        text state
        bigint sale_id FK
        bigint processed_by_id FK
        varchar processed_by_name
        timestamptz returned_at
        text refund_method
        numeric total_refund
        boolean override_return_window
    }
    return_items {
        bigint id PK
        bigint return_id FK
        bigint sale_id FK
        bigint sale_item_id FK
        integer quantity
        text reason
        boolean restock
        numeric refund_amount
    }
    stock_movements {
        bigint id PK
        bigint product_id FK
        text movement_type
        integer quantity_change
        bigint stock_before
        bigint stock_after
        varchar reason
        varchar reference
        bigint actor_id FK
        varchar actor_name
        varchar product_name
        varchar sku
        timestamptz occurred_at
        timestamptz recorded_at
        bigint sale_item_id FK, UK
        bigint receipt_item_id FK, UK
        bigint return_item_id FK, UK
    }
    store_settings {
        boolean id PK
        varchar store_name
        varchar store_branch
        varchar store_phone
        varchar store_email
        varchar store_address
        varchar store_tax_id
        varchar currency_symbol
        numeric tax_rate
        varchar receipt_header
        varchar receipt_footer
        boolean auto_print
        boolean scan_sound
        integer low_stock_threshold
        boolean prevent_negative_stock
        boolean auto_deduct_stock
    }
```

- Sales, receipts, and returns contain one or more lines when committed. `draft` exists only while assembling a transaction; deferred checks require posting before commit.
- Each movement has exactly one product and actor. `initial`/`adjust` have no transaction source; `sale`/`receive`/`return` have exactly one source of the appropriate type. Source line IDs are unique within the ledger. A posted receipt line always has one movement. A sale line has one when stock deduction is enabled; a return line has one when restocking is enabled. The optional source ends above allow other movement types in the same ledger.
- `return_items` uses composite FKs `(return_id, sale_id)` and `(sale_item_id, sale_id)`. They enforce that the return header and original item belong to the same sale. Product, name, SKU, and original unit price come from that sale item; they are not repeated on the return item.
- A product has at most one preferred supplier, matching the current product form. A delivery can come from any supplier; it does not have to match that preference. Public proposals retain their own submitted company/contact/category text and can refer to products that do not exist yet.
- `store_settings` is a singleton with no employee account, branch, or inventory relationship. The branch is currently a display label. Tax, currency symbol, and stock flags are copied to each sale as transaction facts.
- Four views add no stored entities: `product_inventory`, `sale_item_balances`, `sale_summary`, and `return_summary`. Inventory balances, returned quantities, return status, and net sale totals are derived.
- Historical references use `ON DELETE RESTRICT` and default `ON UPDATE NO ACTION`. Archive products, deactivate suppliers, and suspend employees that have history. Only role/permission mapping rows use delete cascades.

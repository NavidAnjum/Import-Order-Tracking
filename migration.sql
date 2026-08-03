-- Migration SQL for Import Order Tracking
-- Run this ONCE on the live database before deploying

-- purchase_orders table - new columns
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS bank_name VARCHAR(255) NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS lc_amount DECIMAL(15,2) NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS po_comment TEXT NULL;
ALTER TABLE purchase_orders ADD COLUMN transmitted_lc_comment TEXT NULL;
ALTER TABLE purchase_orders ADD COLUMN lc_sendback_comment TEXT NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS payment_date DATE NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS shipment_comment TEXT NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS coo_receiving_date DATE NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS phytosanitary_receiving_date DATE NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS invoice_amount DECIMAL(15,2) NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS commercial_docs_comment TEXT NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS endorsed_docs_comment TEXT NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS cnf_comment TEXT NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS port_demurrage_amount DECIMAL(15,2) NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS container_demurrage_amount DECIMAL(15,2) NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS depot_charge_amount DECIMAL(15,2) NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS truck_loading_comment TEXT NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS transport_agency VARCHAR(255) NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS assessment_date DATE NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS delivery_date DATE NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS no_of_trucks INT NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS destuffing_date DATE NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS deferred_lc_payment_date DATE NULL;

-- Shipment mode (needed before migration INSERT references it)
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS shipment_mode VARCHAR(50) NULL;

-- LC type fields (if not already present)
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS payment_type VARCHAR(20) NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS lc_type VARCHAR(20) NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS lc_deferred_days INT NULL;

-- finance_shipment_amounts new columns
ALTER TABLE finance_shipment_amounts ADD COLUMN IF NOT EXISTS bank_name VARCHAR(255) NULL;
ALTER TABLE finance_shipment_amounts ADD COLUMN IF NOT EXISTS funds_available VARCHAR(20) NULL;

-- po_items table - new columns
ALTER TABLE po_items ADD COLUMN IF NOT EXISTS matched_rm_id INT NULL;
ALTER TABLE po_items ADD COLUMN IF NOT EXISTS bond_unit_name VARCHAR(100) NULL;

-- New tables
CREATE TABLE IF NOT EXISTS shipment_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    po_id INT NOT NULL,
    po_item_id INT NOT NULL,
    shipped_qty DECIMAL(15,2) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_po_id (po_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS finance_shipment_amounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    po_id INT NOT NULL UNIQUE,
    amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    amount_date DATE NOT NULL,
    remarks TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_po_id (po_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_page_access (
    user_id INT NOT NULL,
    page VARCHAR(150) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, page)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ========================================
-- Multi-Shipment Support
-- ========================================

-- New shipments table (per-shipment data)
CREATE TABLE IF NOT EXISTS shipments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    po_id INT NOT NULL,
    shipment_number INT NOT NULL DEFAULT 1,
    copy_doc_from_supplier_date DATE NULL,
    commercial_sharing_date DATE NULL,
    dhl_number VARCHAR(100) NULL,
    dhl_sharing_date DATE NULL,
    ship_on_board_date DATE NULL,
    shipment_mode VARCHAR(50) NULL,
    bl_number VARCHAR(100) NULL,
    truck_receipt_number VARCHAR(100) NULL,
    airway_bill_number VARCHAR(100) NULL,
    fcr_details TEXT NULL,
    container_type VARCHAR(50) NULL,
    coo_receiving_date DATE NULL,
    phytosanitary_receiving_date DATE NULL,
    invoice_amount DECIMAL(15,2) NULL,
    shipment_comment TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_po_shipment (po_id, shipment_number),
    INDEX idx_po_id (po_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Add shipment_id to shipment_items (IF NOT EXISTS for safe re-run)
ALTER TABLE shipment_items ADD COLUMN IF NOT EXISTS shipment_id INT NULL AFTER po_id;
ALTER TABLE shipment_items ADD INDEX IF NOT EXISTS idx_shipment_id (shipment_id);

-- Modify finance_shipment_amounts for per-shipment tracking
ALTER TABLE finance_shipment_amounts DROP INDEX IF EXISTS po_id;
ALTER TABLE finance_shipment_amounts ADD COLUMN IF NOT EXISTS shipment_id INT NULL AFTER po_id;
-- Only add unique key if it doesn't exist (safe to re-run)
SET @exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_shipment_amounts' AND INDEX_NAME = 'uk_po_shipment');
SET @sql = IF(@exists = 0, 'ALTER TABLE finance_shipment_amounts ADD UNIQUE KEY uk_po_shipment (po_id, shipment_id)', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Add tracking columns to purchase_orders
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS current_shipment_id INT NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS shipment_count INT DEFAULT 0;

-- Migrate existing shipment data into shipments table (only if purchase_orders has the old columns)
-- Skip if columns like truck_receipt_number don't exist on purchase_orders
SET @has_old_shipment_cols = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_orders' AND COLUMN_NAME = 'truck_receipt_number');
SET @migrate_sql = IF(@has_old_shipment_cols > 0,
    'INSERT IGNORE INTO shipments (po_id, shipment_number, copy_doc_from_supplier_date, commercial_sharing_date,
        dhl_number, dhl_sharing_date, ship_on_board_date, shipment_mode,
        bl_number, truck_receipt_number, airway_bill_number, fcr_details, container_type,
        coo_receiving_date, phytosanitary_receiving_date, invoice_amount, shipment_comment)
    SELECT id, 1, copy_doc_from_supplier_date, commercial_sharing_date,
        dhl_number, dhl_sharing_date, ship_on_board_date, shipment_mode,
        bl_number, truck_receipt_number, airway_bill_number, fcr_details, container_type,
        coo_receiving_date, phytosanitary_receiving_date, invoice_amount, shipment_comment
    FROM purchase_orders
    WHERE shipment_mode IS NOT NULL AND shipment_mode != ''''',
    'SELECT 1');
PREPARE migrate_stmt FROM @migrate_sql;
EXECUTE migrate_stmt;
DEALLOCATE PREPARE migrate_stmt;

-- Link purchase_orders to their migrated shipment
UPDATE purchase_orders po
JOIN shipments s ON s.po_id = po.id AND s.shipment_number = 1
SET po.current_shipment_id = s.id, po.shipment_count = 1
WHERE po.shipment_mode IS NOT NULL AND po.shipment_mode != ''
AND po.current_shipment_id IS NULL;

-- Link existing shipment_items to their shipment
UPDATE shipment_items si
JOIN shipments s ON s.po_id = si.po_id AND s.shipment_number = 1
SET si.shipment_id = s.id
WHERE si.shipment_id IS NULL;

-- Link existing finance_shipment_amounts to their shipment
UPDATE finance_shipment_amounts fa
JOIN shipments s ON s.po_id = fa.po_id AND s.shipment_number = 1
SET fa.shipment_id = s.id
WHERE fa.shipment_id IS NULL;

-- Fix: Drop single-column UNIQUE on po_id (prevents multiple shipments per PO)
-- The correct constraint is the composite key uk_po_shipment(po_id, shipment_number)
ALTER TABLE shipments DROP INDEX IF EXISTS po_id;

-- ========================================
-- Per-Shipment Workflow Tracking
-- ========================================

-- Add current_step column to track each shipment's workflow position
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS current_step VARCHAR(50) NULL;

-- Backfill current_step based on PO status fields (for existing data)
-- Order matters: later steps override earlier ones

-- Shipments that have shipment data saved
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'shipment_saved'
WHERE s.current_step IS NULL AND po.shipment_mode IS NOT NULL;

-- Shipments that have finance amount recorded
UPDATE shipments s
JOIN finance_shipment_amounts fa ON fa.shipment_id = s.id
SET s.current_step = 'finance_done'
WHERE fa.amount IS NOT NULL AND fa.amount > 0;

-- Sea route: original docs shared
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'docs_original_shared'
WHERE s.shipment_mode = 'by_sea' AND po.doc_shared_to_logistics_date IS NOT NULL;

-- Non-sea route: endorsed docs shared
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'docs_endorsed_shared'
WHERE s.shipment_mode != 'by_sea' AND po.endorsed_copy_sharing_date IS NOT NULL
  AND s.current_step = 'finance_done';

-- CNF done (sea only)
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'cnf_done'
WHERE po.doc_sent_to_cnf_date IS NOT NULL AND s.current_step = 'docs_original_shared';

-- Coordination done (sea only)
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'coordination_done'
WHERE po.container_landing_date IS NOT NULL AND s.current_step = 'cnf_done';

-- Bond cleared
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'bond_cleared'
WHERE po.bond_clearance_date IS NOT NULL
  AND s.current_step IN ('coordination_done', 'docs_endorsed_shared');

-- BTMA done
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'btma_done'
WHERE po.btma_money_status = 'available' AND s.current_step = 'bond_cleared';

-- Truck loaded
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'truck_loaded'
WHERE po.truck_load_date IS NOT NULL AND s.current_step = 'btma_done';

-- Received
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'received'
WHERE po.product_receiving_date IS NOT NULL AND s.current_step = 'truck_loaded';

-- ========================================
-- Local Warehouse Route (import_type = 'local')
-- Route: Step 03 → Step 14 → 15 → 13 → 16
-- ========================================

-- Create shipments for existing local POs that already have bank_submission_date
INSERT IGNORE INTO shipments (po_id, shipment_number, shipment_mode, current_step)
SELECT po.id, 1, 'from_local_warehouse', 'local_bank_submitted'
FROM purchase_orders po
WHERE po.import_type = 'local' AND po.bank_submission_date IS NOT NULL
AND NOT EXISTS (SELECT 1 FROM shipments s WHERE s.po_id = po.id);

-- Link local POs to their shipments
UPDATE purchase_orders po
JOIN shipments s ON s.po_id = po.id AND s.shipment_number = 1
SET po.current_shipment_id = s.id, po.shipment_count = 1, po.shipment_mode = 'from_local_warehouse'
WHERE po.import_type = 'local' AND po.current_shipment_id IS NULL;

-- Create shipment_items for local PO shipments (all items with full qty)
INSERT IGNORE INTO shipment_items (po_id, shipment_id, po_item_id, shipped_qty)
SELECT pi.po_id, s.id, pi.id, pi.ordered_qty
FROM po_items pi
JOIN purchase_orders po ON pi.po_id = po.id
JOIN shipments s ON s.po_id = po.id AND s.shipment_number = 1
WHERE po.import_type = 'local'
AND NOT EXISTS (SELECT 1 FROM shipment_items si WHERE si.po_item_id = pi.id AND si.shipment_id = s.id);

-- Advance local shipments based on existing progress
UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'bond_cleared'
WHERE po.import_type = 'local' AND po.bond_clearance_date IS NOT NULL AND s.current_step = 'local_bank_submitted';

UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'btma_done'
WHERE po.import_type = 'local' AND po.btma_money_status = 'available' AND s.current_step = 'bond_cleared';

UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'truck_loaded'
WHERE po.import_type = 'local' AND po.truck_load_date IS NOT NULL AND s.current_step = 'btma_done';

UPDATE shipments s
JOIN purchase_orders po ON s.po_id = po.id
SET s.current_step = 'received'
WHERE po.import_type = 'local' AND po.product_receiving_date IS NOT NULL AND s.current_step = 'truck_loaded';

-- ========================================
-- Local Purchase VAT Chalan System
-- Separate from PO/Requisition workflow
-- ========================================

CREATE TABLE IF NOT EXISTS vat_chalans (
    id INT AUTO_INCREMENT PRIMARY KEY,
    chalan_no VARCHAR(100) NOT NULL,
    chalan_date DATE NOT NULL,
    supplier_name VARCHAR(255) NULL,
    remarks TEXT NULL,
    status ENUM('pending','partially_processed','completed') DEFAULT 'pending',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS vat_chalan_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    chalan_id INT NOT NULL,
    item_name VARCHAR(255) NOT NULL,
    item_qty DECIMAL(15,2) NOT NULL DEFAULT 0,
    item_hs_code VARCHAR(50) NULL,
    matched_rm_id INT NULL,
    bond_status ENUM('pending','approved','rejected') DEFAULT 'pending',
    bond_remarks TEXT NULL,
    bond_processed_at DATETIME NULL,
    bond_processed_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_chalan_id (chalan_id),
    INDEX idx_bond_status (bond_status),
    FOREIGN KEY (chalan_id) REFERENCES vat_chalans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ========================================
-- PO Step 2 additions: currency, declaration_no, per-item hs_code
-- ========================================

ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS currency VARCHAR(10) DEFAULT 'USD';
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS declaration_no VARCHAR(100) DEFAULT NULL;
ALTER TABLE po_items ADD COLUMN IF NOT EXISTS hs_code VARCHAR(50) DEFAULT NULL;
ALTER TABLE po_items ADD COLUMN IF NOT EXISTS declaration VARCHAR(255) DEFAULT NULL;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS bond_type ENUM('bond','no_bond') NOT NULL DEFAULT 'bond';

-- ========================================
-- Master Items (item_code → HS code bridge)
-- ========================================

CREATE TABLE IF NOT EXISTS master_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    item_code VARCHAR(100) NOT NULL,
    item_name VARCHAR(255) NOT NULL,
    hs_code VARCHAR(50) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_item_code (item_code),
    INDEX idx_hs_code (hs_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

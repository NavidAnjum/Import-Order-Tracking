-- ============================================================
-- Performance Indexes for Import Order Tracking System
-- Run once against database: talhagr1_bond
-- Safe to re-run: uses CREATE INDEX IF NOT EXISTS (MySQL 8.0.29+)
-- or will show "Duplicate key name" warnings (safe to ignore)
-- ============================================================

-- =====================
-- purchase_orders table
-- =====================

-- Foreign key: used in every JOIN to requisitions
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_requisition_id (requisition_id);

-- Bond workflow filtering
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_bond_status (bond_status);

-- Composite: dashboard "in transit" filter (bl_number IS NOT NULL AND product_receiving_date IS NULL)
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_transit (bl_number, product_receiving_date);

-- Sorting: dashboard ORDER BY
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_updated_at (updated_at);

-- Workflow step date columns used in WHERE IS NOT NULL filters + ORDER BY
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_bank_submission_date (bank_submission_date);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_buyer_feedback_date (buyer_feedback_date);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_feedback_submission_date (feedback_submission_date);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_clearing_date (clearing_date);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_lc_sharing_date (lc_sharing_to_supplier_date);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_ship_on_board_date (ship_on_board_date);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_date_sent_to_bond (date_sent_to_bond);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_bond_clearance_date (bond_clearance_date);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_truck_load_date (truck_load_date);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_container_landing_date (container_landing_date);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_doc_sent_to_cnf_date (doc_sent_to_cnf_date);

-- Search: po_no, supplier_name, lc_number (used in LIKE searches)
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_po_no (po_no);
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_supplier_name (supplier_name(50));
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_lc_number (lc_number);

-- Composite: money_available + clearing_date (step 7 filter)
ALTER TABLE purchase_orders ADD INDEX IF NOT EXISTS idx_po_money_clearing (money_available, clearing_date);

-- ===============
-- po_items table
-- ===============

-- Foreign key: used in every JOIN from po_items
ALTER TABLE po_items ADD INDEX IF NOT EXISTS idx_pi_po_id (po_id);

-- Item matching and propagation
ALTER TABLE po_items ADD INDEX IF NOT EXISTS idx_pi_item_code (item_code);

-- Bond matching logic
ALTER TABLE po_items ADD INDEX IF NOT EXISTS idx_pi_matched_rm_id (matched_rm_id);

-- Requisition detail join
ALTER TABLE po_items ADD INDEX IF NOT EXISTS idx_pi_requisition_detail_id (requisition_detail_id);

-- ==================
-- shipment_items table
-- ==================

ALTER TABLE shipment_items ADD INDEX IF NOT EXISTS idx_si_po_id (po_id);
ALTER TABLE shipment_items ADD INDEX IF NOT EXISTS idx_si_po_item_id (po_item_id);

-- ==================
-- received_items table
-- ==================

ALTER TABLE received_items ADD INDEX IF NOT EXISTS idx_ri_po_id (po_id);
ALTER TABLE received_items ADD INDEX IF NOT EXISTS idx_ri_po_item_id (po_item_id);

-- ============================
-- finance_shipment_amounts table
-- ============================

ALTER TABLE finance_shipment_amounts ADD INDEX IF NOT EXISTS idx_fsa_po_id (po_id);

-- =======================
-- requisition_details table
-- =======================

ALTER TABLE requisition_details ADD INDEX IF NOT EXISTS idx_rd_requisition_id (requisition_id);

-- ===================
-- requisitions table
-- ===================

ALTER TABLE requisitions ADD INDEX IF NOT EXISTS idx_req_req_no (req_no);

-- =======================
-- material_hs_codes table
-- =======================

ALTER TABLE material_hs_codes ADD INDEX IF NOT EXISTS idx_mhc_material_id (material_id);
-- Note: idx_hs_code already exists from CREATE TABLE, skip duplicate

-- ===================
-- raw_materials table
-- ===================

-- Note: raw_materials has no item_code column; indexing description for lookups
ALTER TABLE raw_materials ADD INDEX IF NOT EXISTS idx_rm_description (description(50));

-- ===================
-- user_page_access table
-- ===================

-- Skipped: table does not exist in current schema
-- ALTER TABLE user_page_access ADD INDEX IF NOT EXISTS idx_upa_user_page (user_id, page);

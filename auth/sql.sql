-- ============================================
-- Import Order Tracking System - Database Schema
-- ============================================

-- Users Table
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(100),
    role_id INT DEFAULT 2,
    department_id INT,
    status ENUM('active', 'pending', 'inactive') DEFAULT 'pending',
    last_login DATETIME,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Departments Table
CREATE TABLE IF NOT EXISTS departments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    code VARCHAR(20) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Insert Default Departments
INSERT INTO departments (name, code) VALUES
('Purchase', 'PURCH'),
('Commercial', 'COMM'),
('Finance', 'FIN'),
('Logistics', 'LOG'),
('Store', 'STORE'),
('Bond', 'BOND');

-- Requisitions Table (Main data from CSV)
CREATE TABLE IF NOT EXISTS requisitions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sl_no INT,
    req_no VARCHAR(50),
    department VARCHAR(100),
    rr_apr_dt DATE,
    item_code VARCHAR(50),
    item_name VARCHAR(255),
    pr_uom VARCHAR(50),
    buyer VARCHAR(100),
    customer_po_no VARCHAR(100),
    order_buyer VARCHAR(100),
    required_qty DECIMAL(15,2),
    po_no VARCHAR(50),
    po_date DATE,
    comments TEXT,
    po_status VARCHAR(50),
    po_approval_date DATE,
    supplier_name VARCHAR(200),
    supplier_site VARCHAR(200),
    po_uom VARCHAR(50),
    ordered_qty DECIMAL(15,2),
    unit_price DECIMAL(15,4),
    ordered_amount DECIMAL(15,2),
    lcm_shipment_number VARCHAR(100),
    lc_number VARCHAR(100),
    receipt_number VARCHAR(100),
    mrr_date DATE,
    challan_number VARCHAR(100),
    gate_received_qty DECIMAL(15,2),
    return_qty DECIMAL(15,2),
    net_gate_received_qty DECIMAL(15,2),
    accept_not_delivered_qty DECIMAL(15,2),
    rejected_qty DECIMAL(15,2),
    delivered_qty DECIMAL(15,2),
    available_for_delivery_qty DECIMAL(15,2),
    invoice_no VARCHAR(100),
    invoice_date DATE,
    invoice_status VARCHAR(50),
    payment_method VARCHAR(50),
    invoice_qty DECIMAL(15,2),
    invoice_amount DECIMAL(15,2),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_req_no (req_no),
    INDEX idx_po_no (po_no),
    INDEX idx_item_code (item_code)
);

-- Workflow Tracking Table (Tracks each requisition through 16 steps)
CREATE TABLE IF NOT EXISTS workflow_tracking (
    id INT AUTO_INCREMENT PRIMARY KEY,
    requisition_id INT NOT NULL,
    current_step VARCHAR(50) DEFAULT 'requisition',
    status ENUM('pending', 'in_progress', 'completed', 'on_hold') DEFAULT 'pending',
    
    -- Step 2: Purchase PI/PO
    pi_number VARCHAR(100),
    pi_date DATE,
    po_date DATE,
    po_approval_date DATE,
    date_sent_to_bond DATE,
    
    -- Step 3: Commercial Bank
    bank_submission_date DATE,
    draft_lc_sharing_date DATE,
    
    -- Step 4: Purchase Feedback
    buyer_feedback_date DATE,
    feedback_details TEXT,
    
    -- Step 5: Commercial Feedback
    feedback_submission_date DATE,
    
    -- Step 6: Finance Clearing
    clearing_date DATE,
    money_available ENUM('yes', 'no', 'pending'),
    finance_approval_status ENUM('approved', 'pending', 'rejected', 'on_hold'),
    approved_amount DECIMAL(15,2),
    
    -- Step 7: Commercial Transmitted LC
    transmitted_lc_date DATE,
    lc_number VARCHAR(100),
    lc_opening_date DATE,
    lc_expiry_date DATE,
    lc_amount DECIMAL(15,2),
    lc_currency VARCHAR(10),
    issuing_bank VARCHAR(200),
    advising_bank VARCHAR(200),
    
    -- Step 8: Purchase LC to Supplier
    lc_sharing_date DATE,
    supplier_confirmation_date DATE,
    
    -- Step 9: Shipment
    shipping_doc_copy_date DATE,
    commercial_sharing_date DATE,
    dhl_number VARCHAR(100),
    dhl_sharing_date DATE,
    ship_on_board_date DATE,
    bl_number VARCHAR(100),
    container_type ENUM('fcl', 'lcl', 'bulk'),
    vessel_name VARCHAR(200),
    port_of_loading VARCHAR(200),
    port_of_discharge VARCHAR(200),
    
    -- Step 10: Commercial Documents
    original_doc_receiving_date DATE,
    received_by_commercial_date DATE,
    doc_shared_to_logistics_date DATE,
    doc_bl TINYINT(1) DEFAULT 0,
    doc_invoice TINYINT(1) DEFAULT 0,
    doc_packing TINYINT(1) DEFAULT 0,
    doc_coo TINYINT(1) DEFAULT 0,
    doc_insurance TINYINT(1) DEFAULT 0,
    doc_inspection TINYINT(1) DEFAULT 0,
    
    -- Step 11: Logistics CNF
    doc_sent_to_cnf_date DATE,
    cnf_agent_name VARCHAR(200),
    cnf_contact VARCHAR(100),
    cnf_phone VARCHAR(50),
    cnf_advance_amount DECIMAL(15,2),
    
    -- Step 12: Logistics Coordination
    container_landing_date DATE,
    container_detention_date DATE,
    port_demurrage_start_date DATE,
    depo_charge_amount DECIMAL(15,2),
    demurrage_amount DECIMAL(15,2),
    
    -- Step 13: Truck Loading
    truck_load_date DATE,
    can_load_within_4_days ENUM('yes', 'no') DEFAULT 'no',
    
    -- Step 14: Bond Department
    bond_type ENUM('btma', 'bond_proapto'),
    import_type ENUM('im4', 'im7', 'local'),
    hs_code VARCHAR(50),
    duty_amount DECIMAL(15,2),
    duty_payment_date DATE,
    duty_challan_no VARCHAR(100),
    vat_challan_no VARCHAR(100),
    vat_amount DECIMAL(15,2),
    bond_quantity_used DECIMAL(15,2),
    bank_guarantee_amount DECIMAL(15,2),
    
    -- Step 15: Finance BTMA
    btma_money_available ENUM('yes', 'no', 'pending'),
    btma_approval_date DATE,
    btma_amount DECIMAL(15,2),
    
    -- Step 16: Store Receiving
    store_name VARCHAR(100),
    store_type ENUM('bond', 'non_bond'),
    product_receiving_date DATE,
    item_received_qty DECIMAL(15,2),
    
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    
    FOREIGN KEY (requisition_id) REFERENCES requisitions(id) ON DELETE CASCADE,
    INDEX idx_current_step (current_step),
    INDEX idx_status (status)
);

-- Raw Materials / Bond Master Table
CREATE TABLE IF NOT EXISTS raw_materials (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sl_no INT,
    description VARCHAR(255) NOT NULL,
    prappota_start_date DATE,
    prappota_expiry_date DATE,
    total_import DECIMAL(15,2) DEFAULT 0,
    import_bond_benefits DECIMAL(15,2) DEFAULT 0,
    remaining_balance DECIMAL(15,2) DEFAULT 0,
    unit_name VARCHAR(50),
    bonded_ware_house_1 VARCHAR(100),
    bonded_ware_house_2 VARCHAR(100),
    bonded_ware_house_3 VARCHAR(100),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Material HS Codes Table
CREATE TABLE IF NOT EXISTS material_hs_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    material_id INT NOT NULL,
    hs_code VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (material_id) REFERENCES raw_materials(id) ON DELETE CASCADE,
    INDEX idx_hs_code (hs_code)
);

-- Bond Transactions Table (For quantity deductions)
CREATE TABLE IF NOT EXISTS bond_transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    material_id INT NOT NULL,
    requisition_id INT,
    transaction_type ENUM('import', 'deduction', 'adjustment') NOT NULL,
    quantity DECIMAL(15,2) NOT NULL,
    balance_before DECIMAL(15,2),
    balance_after DECIMAL(15,2),
    vat_challan_no VARCHAR(100),
    notes TEXT,
    created_by INT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (material_id) REFERENCES raw_materials(id) ON DELETE CASCADE,
    FOREIGN KEY (requisition_id) REFERENCES requisitions(id) ON DELETE SET NULL
);

-- Activity Log Table
CREATE TABLE IF NOT EXISTS activity_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    action VARCHAR(100) NOT NULL,
    table_name VARCHAR(50),
    record_id INT,
    details TEXT,
    ip_address VARCHAR(45),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_id (user_id),
    INDEX idx_action (action)
);

-- Insert Default Admin User (password: admin123)
INSERT INTO users (username, password, full_name, email, role_id, status) VALUES
('admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'System Admin', 'admin@company.com', 1, 'active');
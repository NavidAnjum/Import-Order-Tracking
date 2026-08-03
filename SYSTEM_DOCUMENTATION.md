# Import Order Tracking System - Complete Step-by-Step Documentation

## System Overview

**Technology:** PHP / MySQL on XAMPP
**Database:** `talhagr1_bond`
**Layout:** Two-panel design - PO card list (left 350px) + detail/form panel (right)
**Authentication:** Role-based access via `auth/session.php` with `requirePageAccess()`

### Roles (7 Total)
| # | Role | Responsible Steps |
|---|------|-------------------|
| 1 | **Admin** | Full access to all steps + admin panel |
| 2 | **Purchase** | Steps 1, 2, 4, 8, 9 |
| 3 | **Commercial** | Steps 3, 5, 7, 10a, 10b |
| 4 | **Finance** | Steps 6, 9.5, 15 |
| 5 | **Logistics** | Steps 11, 12, 13 |
| 6 | **Store/Warehouse** | Step 16 |
| 7 | **Bond** | Steps 2.5, 14 |

### Two Workflow Routes

**Route A - Sea Shipment (`by_sea`):**
```
1 -> 2 -> 2.5 -> 3 -> 4 -> 5 -> 6 -> 7 -> 8 -> 9 -> 9.5 -> 10a -> 11 -> 12 -> 14 -> 15 -> 13 -> 16
```

**Route B - Non-Sea Shipment (`by_road`, `by_air`, `from_epz`, `from_local_warehouse`):**
```
1 -> 2 -> 2.5 -> 3 -> 4 -> 5 -> 6 -> 7 -> 8 -> 9 -> 9.5 -> 10b -> 14 -> 15 -> 13 -> 16
```

> Steps 14 (Bond Dept) and 15 (Finance BTMA) are **common** to both routes.

---

## Dashboard (`dashboard.php`)

**Role:** All roles (requires login)
**Purpose:** Central overview of all running import processes with workflow visualization

### Features
- **Filterable list** of all Purchase Orders with status tracking
- **Search** by PO number, supplier name, requisition number, or LC number
- **Status filters:** Active, Completed, In Transit, All Orders
- **Additional filters:** Department workload, Shipment Mode, Requisition Unit, Date Range
- **Sortable columns:** PO Number, Req No, Supplier, LC Number, Last Updated
- **Pagination:** 10 POs per page
- **Visual workflow progress** for each PO showing which step it's currently at
- **Summary cards:** Total Orders, Active/In Progress, In Transit, Completed, Active Order Value, VAT Chalans
- **Requisition Summary:** Total requisitions, unit-wise counts, and requisitions without PO
- **Department Workload:** Active POs grouped by current responsible department
- **Multi-shipment display:** POs with multiple or partial shipments expand into per-shipment rows
- **VAT Chalan summary:** Recent local purchase chalans with approved/rejected/pending item counts

### Displayed Information per PO
- PO Number, Requisition Number, Supplier Name
- LC Number and item count
- Current step with department color-coded badges
- Progress bar and completed/total step count
- Aging at the current step
- Last updated date
- Shipment number badge when the row represents a specific shipment

### Detail Modal
- PO summary with supplier, requisition, LC, BL, and department information
- Route badge for Sea or Non-Sea workflow
- Two-row visual workflow timeline with completed, current, and pending steps
- Step timeline table showing received date, completed date, days held, and status
- PO item table with ordered quantity, unit price, and total
- Quick links to continue the current step or edit the PO

---

## Step 1: Requisition Upload (`01-requisition.php`)

**Role:** Store/Warehouse Department (and Admin)
**Purpose:** Bulk import requisitions from CSV or Oracle ERP TSV file

> Note: `auth/config.php` grants Step 1 access to Store/Warehouse (role 6) and Admin, not Purchase. Purchase Department creates POs from those requisitions in Step 2 but does not have access to the upload page.

### How It Works
1. User uploads a CSV file or Oracle ERP TSV export containing requisition data
2. System auto-detects CSV vs TSV delimiter and maps headers to database fields
3. Creates **requisition headers** (`requisitions` table) grouped by Req No + Unit
4. Creates **requisition detail** rows (`requisition_details` table) for each item
5. Duplicate detection: skips records with same Req No + Item Code + PO No
6. For Oracle TSV uploads, `Location` is treated as the requisition Unit and item Unit
7. For Oracle TSV uploads, `Quantity` populates both `required_qty` and `ordered_qty` when no separate ordered quantity exists
8. Bond balance warning: checks items against raw materials and warns if quantity exceeds balance (records are still saved)

### CSV Columns Imported
| CSV Header | Database Column |
|-----------|----------------|
| S. No. | sl_no |
| Req No | req_no |
| Department | department |
| RR Apr Dt | rr_apr_dt |
| Item Code | item_code |
| Item Name | item_name |
| PR UOM | pr_uom |
| Buyer | buyer |
| Customer PO Num | customer_po_no |
| Order Buyer | order_buyer |
| Required Qty | required_qty |
| PO Num | po_no |
| PO Date | po_date |
| Comments | comments |
| PO Status | po_status |
| PO Approval Date | po_approval_date |
| Supplier Name | supplier_name |
| Supplier Site | supplier_site |
| PO UOM | po_uom |
| Ordered Qty | ordered_qty |
| Unit Price | unit_price |
| Ordered Amount | ordered_amount |
| LCM Shipment Number | lcm_shipment_number |
| LC Number | lc_number |
| Receipt Number | receipt_number |
| MRR Date | mrr_date |
| Challan Number | challan_number |
| Gate Received Qty | gate_received_qty |
| Return Qty | return_qty |
| Net Gate Received Qty | net_gate_received_qty |
| Accept - Not Delivered Qty | accept_not_delivered_qty |
| Rejected Qty | rejected_qty |
| Delivered Qty | delivered_qty |
| Available For Delivery Qty | available_for_delivery_qty |
| Invoice No | invoice_no |
| Invoice Date | invoice_date |
| Invoice Status | invoice_status |
| Payment Method | payment_method |
| Invoice Qty | invoice_qty |
| Invoice Amt | invoice_amount |

### Oracle TSV Columns Imported
| TSV Header | Database Column / Behavior |
|-----------|----------------------------|
| Requesting Org | department |
| Number | req_no |
| Line | sl_no |
| Item | item_code |
| Description | item_name |
| Quantity | required_qty and ordered_qty |
| UOM | pr_uom and po_uom |
| Price | unit_price |
| Amount | ordered_amount |
| Requester | buyer |
| Need-By | rr_apr_dt |
| Qty Delivered | delivered_qty |
| Location | supplier_site and requisition division_name/unit |
| Order Number / Order Num | po_no |
| Purchasing Org | order_buyer |
| Contract Num | customer_po_no |
| Category | category |

### Page Layout
- **Left panel:** Searchable list of requisition cards showing Req No, Department, Unit, Item Count, and RR Date
- **Right panel:** When a requisition is selected, shows compact header info and a simplified items table
- Items table shows only: Item Code, Item Name, Ordered Qty, Unit
- TSV Unit is displayed from the file's `Location` column
- Download CSV template link available

### Actions
- **Upload CSV/TSV** - Bulk import with confirmation prompt
- **Search** by Req No

---

## Step 2: Purchase PI/PO (`02-purchase-pi-po.php`)

**Role:** Purchase Department
**Purpose:** Select items from one or multiple requisitions and create a Purchase Order

### How It Works
1. User selects one or more requisitions by entering requisition numbers in searchable selector rows
2. System displays all items from selected requisitions in a checkbox table
3. User can optionally import a PO CSV/TSV file; the page matches uploaded rows by item code and pre-fills matching items
4. User checks items to include, enters or reviews **Ordered Qty** and **Unit Price** per item
5. User selects **Bond** or **No Bond** for the PO route
6. User fills in PO details (PO Number, dates, supplier, etc.)
7. System calculates totals automatically via JavaScript
8. Creates PO in `purchase_orders` table and items in `po_items` table

### Editable Fields (Form)
| Field | Type | Required |
|-------|------|----------|
| Unit | Dropdown (from `division_info.division_name`) | No |
| Bond Type | Card selector (`bond` / `no_bond`) | Yes |
| PO/LC Amount | Number | No |
| PO Number | Text | **Yes** |
| PO Date | Date | No |
| PO Approval Date | Date | **Yes** |
| PI Number | Text | No |
| PI Date | Date | No |
| Supplier Name | Text | No |
| Date Sent to Bond Dept | Date | No |
| Comment / Remarks | Textarea | No |

### Items Table Columns
| Column | Type |
|--------|------|
| Select (checkbox) | Checkbox |
| Item Code | Read-only (from requisition) |
| Item Name | Read-only (from requisition) |
| HS Code | Dropdown from imported `hs_codes` reference only |
| Declaration | Editable text, initially filled from selected HS code description |
| Required Qty | Read-only |
| Order Qty | Number input |
| Unit Price | Number input |
| Total Amount | Auto-calculated |

### Page Layout
- **Section 1:** Multi-requisition number search with "Add Another Requisition" button
- **Recent POs list:** Searchable list of existing POs (clickable to edit)
- **Section 2:** Items selection table with checkboxes
- **Section 3:** PO/PI details form with grid layout
- **Comment section** at bottom

### Actions
- **Import PO CSV/TSV** - Optional prefill helper; matches by item code and fills Order Qty, Unit Price, PO Number, Supplier, and Currency when available
- **Create PO** / **Update PO** - Save button; submits immediately with no confirmation dialog
- **Update PO Approval Date** - Available even after the PO has moved beyond Step 2; other PO fields remain locked
- **Next: Bond Processing** - Navigate to step 2.5 when Bond is selected
- If **No Bond** is selected, bond processing is skipped and downstream Store Receiving defaults to Non-Bond Store

### Validation
- **PO Number** and **PO Approval Date** are required — enforced at PHP level (not browser HTML5 `required`)
- **Order Qty** has no upper limit — user can order more than the requisition's required qty
- **HS Code** is required for Bond items and optional for No Bond items, including imported No Bond POs
- At least one item must be checked with qty > 0
- On success, a browser alert popup confirms "PO created successfully! (N items added from N requisition(s))"
- On failure, a browser alert shows the exact error (missing PO number, no items selected, etc.)

### Technical Notes
- Form uses a hidden `save_po=1` field to trigger the PHP handler; the submit button is disabled after click to prevent double-submission but its `name` attribute is not relied on for POST detection
- PO CSV/TSV import is browser-side only. It does not create or update a PO until the user reviews the matched rows and saves the form.
- Writes to two tables: `purchase_orders` (header) and `po_items` (one row per selected item)
- Does **not** affect `raw_materials.remaining_balance` — bond deduction only happens at Step 2.5
- Deleting a Step 2 PO directly from the database (before Step 2.5 approval) has no impact on bond quantities

### Status Set: `in_progress`

---

## Step 2.5: Bond Processing (`2.5-bond-processing.php`)

**Role:** Bond Department
**Purpose:** Review PO items, match to raw materials, check bond quotas, approve/reject

### How It Works
1. System automatically matches PO items to raw materials using:
   - **HS Code matching** (exact, prefix, or first 4 digits)
   - **Name matching** as fallback
2. Bond officer reviews matched items and remaining balances
3. Selects import type: **IM4** (standard) or **IM7** (special: bank guarantee / entitlement extension / unconditional disposal)
4. On approval, system deducts ordered quantities from raw material balances
5. Double-deduction prevention via `prevBondStatus` check

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Import Type | Dropdown (IM4 / IM7) | **Yes** |
| IM7 Option (if IM7) | Dropdown (Bank Guarantee / Entitlement Extension / Unconditional Disposal) | Conditional |
| Bond Approval Date | Date | **Yes** |
| Bond Remarks | Textarea | No |

### Status Set: `bond_approved`

### Bond Quota Deduction
- POs marked `bond_type = 'no_bond'` are filtered out of Bond Processing
- PO item `hs_code` is matched against Bond Master `material_hs_codes`
- Matching supports exact HS code, prefix, and first 4 digits; multiple HS codes separated by comma, line break, or `&` are handled
- On first approval only, ordered quantity is deducted from matched `raw_materials.remaining_balance`
- Matched raw material is stored on the PO item when `po_items.matched_rm_id` exists
- A deduction row is written to `bond_transactions` when that table exists

---

## Step 3: Commercial Bank Submission (`03-commercial-bank-submission.php`)

**Role:** Commercial Department
**Purpose:** Submit documents to bank and share draft LC with Purchase Department

### Prerequisites
- PO must have `bond_status = 'approved'`, or `bond_type = 'no_bond'`

### Read-Only Display
- Requisition details (Req No, Department, PI Number, Supplier)
- Import Type with badge (IM4/IM7)
- Bond Approval Date
- PO Items table (Item Code, Name, Qty, Price, Total)
- Progress Timeline (Steps 1-5)

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Payment Type | Dropdown (LC / TT) | **Yes** |
| LC Type (if LC) | Dropdown (Sight / Deferred / UPAS) | No |
| Deferred Days (if Deferred) | Number | No |
| Bank Submission Date | Date | **Yes** |
| Draft LC Sharing Date | Date | No |
| Commercial Remarks | Textarea | No |

### Actions
- **Save Commercial Details** - Updates PO record
- **Next: Purchase Feedback** - Navigate to step 4 (shown after bank submission date is set)

### Status Set: `commercial_processing`

---

## Step 4: Purchase Buyer Feedback (`04-purchase-buyer-feedback.php`)

**Role:** Purchase Department
**Purpose:** Record buyer feedback after bank submission

### Prerequisites
- PO must have `bank_submission_date` set

### Read-Only Display
- Requisition details, PI Number, Import Type
- Bank Submission Date, Draft LC Sharing Date
- PO Items table
- Progress Timeline (Steps 1-6)

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Buyer Feedback Date | Date | **Yes** |
| Feedback Remarks / Notes | Textarea | No |

### Actions
- **Save Buyer Feedback** - Updates PO record
- **Next: Commercial Feedback** - Navigate to step 5

### Status Set: `buyer_feedback_received`

---

## Step 5: Commercial Feedback Submission (`05-commercial-feedback-submission.php`)

**Role:** Commercial Department
**Purpose:** Submit feedback to bank after receiving buyer's feedback

### Prerequisites
- PO must have `buyer_feedback_date` set

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Feedback Submission Date | Date | **Yes** |
| Feedback Submission Comment | Textarea | No |

### Actions
- **Save** - Updates PO record
- **Next: Finance Clearing** - Navigate to step 6

### Status Set: `feedback_submitted`

---

## Step 6: Finance Clearing (`06-finance-clearing.php`)

**Role:** Finance Department
**Purpose:** Record finance clearing status and payment details

### Prerequisites
- PO must have `feedback_submission_date` set

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Clearing Date | Date | No |
| Money Available | Dropdown (Available / Not Available) | No |
| Payment Date | Date | No |
| Finance Comment | Textarea | No |

### Logic
- If money is "available" -> status = `finance_cleared`
- If money is "not available" -> status = `finance_pending`

### Actions
- **Save Finance Clearing** - Updates PO record
- **Next: Transmitted LC** - Navigate to step 7

### Status Set: `finance_cleared` or `finance_pending`

---

## Step 7: Commercial Transmitted LC (`07-commercial-transmitted-lc.php`)

**Role:** Commercial Department
**Purpose:** Record transmitted LC details after finance clearing

### Prerequisites
- PO must have finance clearing done

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Transmitted LC Date | Date | No |
| LC Number | Text | No |
| LC Opening Date | Date | No |
| Transmitted LC Comment | Textarea | No |

### Actions
- **Save LC Details** - Updates PO record
- **Next: LC to Supplier** - Navigate to step 8

### Status Set: `lc_transmitted`

---

## Step 8: Purchase LC to Supplier (`08-purchase-lc-to-supplier.php`)

**Role:** Purchase Department
**Purpose:** Record date when LC is shared with supplier

### Prerequisites
- PO must have LC transmitted

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| LC Sharing to Supplier Date | Date | No |
| LC Sharing Comment | Textarea | No |

### Actions
- **Save** - Updates PO record
- **Next: Shipment** - Navigate to step 9

### Status Set: `lc_shared_supplier`

---

## Step 9: Shipment (`09-shipment.php`)

**Role:** Purchase Department
**Purpose:** Record shipment details, shipping mode, and shipped quantities per item

### Prerequisites
- PO must have LC shared with supplier

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Copy Doc from Supplier Date | Date | No |
| Commercial Sharing Date | Date | No |
| DHL Number | Text | No |
| DHL Sharing Date | Date | No |
| Ship on Board Date | Date | No |
| **Shipment Mode** | Dropdown | **Yes** |
| BL Number (if By Sea) | Text | **Conditional** |
| Truck Receipt Number (if By Road/EPZ) | Text | **Conditional** |
| Airway Bill Number (if By Air) | Text | **Conditional** |
| FCR Details | Text | No |
| Container Type | Dropdown (20ft / 40ft / Bulk) | No |
| COO Receiving Date | Date | No |
| Phytosanitary Receiving Date | Date | No |
| Shipment Comment | Textarea | No |

### Shipment Modes
| Mode | Required Document |
|------|-------------------|
| `by_sea` | BL Number |
| `by_road` | Truck Receipt Number |
| `by_air` | Airway Bill Number |
| `from_epz` | Truck Receipt Number |
| `from_local_warehouse` | None |

### Items Shipped Quantities
- Per PO item, user enters **Shipped Qty** (stored in `shipment_items` table)
- Each saved shipment is tracked in the `shipments` table with its own `shipment_number`, shipment mode, document numbers, invoice amount, and `current_step`
- Partial shipments are supported; remaining ordered quantity can continue into later shipments
- Bond balance warning if shipped qty exceeds raw material balance

### Actions
- **Save Shipment** - Updates PO-level compatibility fields, creates/updates a `shipments` row, and creates `shipment_items` records
- **Next step** depends on shipment mode:
  - By Sea -> Step 9.5 (Finance Amount) -> Step 10a (Original Docs)
  - Non-Sea -> Step 9.5 (Finance Amount) -> Step 10b (Endorsed Docs)

### Status Set: `shipment_processed`

---

## Step 9.5: Finance Shipment Amount (`09-5-finance-amount.php`)

**Role:** Finance Department
**Purpose:** Record and approve the financial amount associated with a specific shipment

### Prerequisites
- Shipment must be saved in the `shipments` table with `current_step = 'shipment_saved'`

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Amount | Number | No |
| Amount Date | Date | **Yes** |
| Bank Name | Text | No |
| Funds Available | Checkbox | Required to submit/advance when the column exists |
| Remarks | Textarea | No |

### Storage
- Data stored in separate `finance_shipment_amounts` table by `po_id` and `shipment_id`
- Uses `INSERT ... ON DUPLICATE KEY UPDATE` for upsert

### Actions
- **Save Finance Amount** - Creates/updates record
- **Submit** - Advances the shipment to `current_step = 'finance_done'` only when funds are available
- **Send Back** - Returns the shipment to `current_step = 'shipment_saved'`
- **Next** depends on shipment mode:
  - By Sea -> Step 10a (Original Docs)
  - Non-Sea -> Step 10b (Endorsed Docs)

### Status Set: `finance_amount_recorded`

---

## Step 10a: Commercial Original Docs (`10-commercial-docs.php`) - SEA ROUTE ONLY

**Role:** Commercial Department
**Purpose:** Record original document receiving and sharing to logistics (for By Sea shipments)

### Prerequisites
- Selected shipment must have `current_step = 'finance_done'`
- If not, redirects to Step 9.5

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Original Doc Receiving Date | Date | No |
| Original Doc Collection Date | Date | No |
| Doc Shared to Logistics Date | Date | No |
| Commercial Docs Comment | Textarea | No |

### Actions
- **Save** - Updates PO record
- **Submit** - Sets the selected shipment to `current_step = 'docs_original_shared'`
- **Next: CNF Agent** - Navigate to step 11

### Status Set: `docs_received`

---

## Step 10b: Commercial Endorsed Docs (`10-commercial-endorsed-docs.php`) - NON-SEA ROUTE

**Role:** Commercial Department
**Purpose:** Record endorsed copy document receiving (for Road/Air/EPZ/Local shipments)

### Prerequisites
- Shipment mode must be `by_road`, `by_air`, `from_epz`, or `from_local_warehouse`
- Selected shipment must have `current_step = 'finance_done'`
- Must have truck receipt number or airway bill number set when required by mode

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Endorsed Copy Receiving Date | Date | No |
| Endorsed Copy Sharing Date | Date | No |
| Endorsed Docs Comment | Textarea | No |

### Actions
- **Save** - Updates PO record
- **Submit** - Sets the selected shipment to `current_step = 'docs_endorsed_shared'`
- **Next: Bond Department** - Navigate to step 14 (skips steps 11-12)

### Status Set: `endorsed_docs_received`

---

## Step 11: Logistics CNF Agent (`11-logistics-cnf.php`) - SEA ROUTE ONLY

**Role:** Logistics Department
**Purpose:** Assign CNF (Clearing & Forwarding) agent for customs clearance

### Prerequisites
- PO must have `doc_shared_to_logistics_date` set

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Doc Sent to CNF Date | Date | No |
| CNF Agent Name | Text | No |
| CNF Advance Amount | Number | No |
| CNF Comment | Textarea | No |

### Actions
- **Save CNF Details** - Updates PO record
- **Next: Logistics Coordination** - Navigate to step 12

### Status Set: `cnf_processing`

---

## Step 12: Logistics Coordination (`12-logistics-coordination.php`) - SEA ROUTE ONLY

**Role:** Logistics Department
**Purpose:** Track container landing, detention charges, and demurrage

### Prerequisites
- PO must have CNF agent assigned OR bond type selection made

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Container Landing Date | Date | No |
| Detention Charge Date | Date | No |
| Port Demurrage Start Date | Date | No |
| Port Demurrage Amount | Number | No |
| Container Demurrage Amount | Number | No |
| Logistics Remarks | Textarea | No |
| Assessment HS Code | Per-item dropdown from `hs_codes`; inline creation is available | No, only if different from declared HS code |

### Important Logic
- System calculates **days elapsed** since container landing
- If container is loaded **within 4 days** -> goes directly to Step 13 (Truck Loading)
- If container stays **beyond 4 days** -> triggers Bond Department (Step 14) and Finance BTMA (Step 15) before truck loading
- Assessment HS codes are stored per PO item in `po_items.assessment_hs_code`; blank means the declared PO HS code still applies

### Actions
- **Save Logistics Details** - Updates PO record
- **Next: Bond Department** (if > 4 days) or **Next: Truck Loading** (if <= 4 days)

### Status Set: `logistics_processing`

---

## Step 14: Bond Department Clearance (`14-bond-department.php`) - COMMON STEP

**Role:** Bond Department
**Purpose:** Select bond clearance type for port clearance

### Prerequisites
- Container has been at port more than 4 days, OR
- Non-sea shipment endorsed docs received

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Bond Type Selection | Dropdown (BTMA / Bond Proapto) | **Yes** |
| Bond Clearance Date | Date | No |
| Bond Clearance Remarks | Textarea | No |

### Bond Types
| Type | Description | Next Step |
|------|-------------|-----------|
| **BTMA** | Bangladesh Textile Mills Association | Goes to Step 15 (Finance BTMA) |
| **Bond Proapto** | Direct bond clearance | Goes to Step 13 (Truck Loading) |

### Display
- PO items table with ordered qty and shipped qty
- PO details (dates, shipment info)

### Status Set: `pending_finance_btma` (if BTMA) or `bond_proapto_processing` (if Bond Proapto)

---

## Step 15: Finance BTMA (`15-finance-btma.php`) - COMMON STEP

**Role:** Finance Department
**Purpose:** Confirm money availability for BTMA clearance

### Prerequisites
- PO must have bond clearance date or bond type selection

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| BTMA Money Status | Dropdown (Available / Not Available / Pending) | No |
| BTMA Finance Date | Date | No |
| BTMA Finance Remarks | Textarea | No |

### Logic
- If money "available" -> routes to Step 13 (Truck Loading)
- If money "not available" -> stays pending

### Actions
- **Save Finance Details** - Updates PO record
- **Next: Truck Loading** - Navigate to step 13 (shown when money is available)

### Status Set: `btma_approved` (if available) or `btma_pending_funds` (if not)

---

## Step 13: Logistics Truck Loading (`13-logistics-truck-loading.php`) - COMMON STEP

**Role:** Logistics Department
**Purpose:** Record truck loading and transport details for delivery to store

### Prerequisites (any one):
- Container landed within 4 days (from Step 12)
- Bond Proapto clearance received (from Step 14)
- BTMA money available (from Step 15)
- Non-sea shipment with endorsed docs sharing date

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Truck Load Date | Date | No |
| Truck Number | Text | No |
| Transport Agency | Text | No |
| Assessment Date | Date | No |
| Delivery Date | Date | No |
| No. of Trucks | Number | No |
| Truck Loading Comment | Textarea | No |

### Actions
- **Save Truck Loading** - Updates PO record
- **Next: Store Receiving** - Navigate to step 16

### Status Set: `truck_loaded`

---

## Step 16: Store Receiving (`16-store-receiving.php`) - FINAL STEP

**Role:** Store/Warehouse Department
**Purpose:** Record product receiving at store, supports full and partial receiving

> Sidebar label may show this as **18. Store Receiving**. The implementation file remains `16-store-receiving.php`.

### Prerequisites
- PO must have truck loading completed

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Store Name | Bond / Non-Bond card selector | Yes |
| Product Receiving Date | Date | No |
| Store Remarks | Textarea | No |
| Received Qty (per item) | Number per PO item | No |

### Store Selection Auto-Fill
- Store Receiving reads the saved PO `bond_type`
- `bond_type = 'bond'` auto-selects **Bond Store**
- `bond_type = 'no_bond'` auto-selects **Non-Bond Store**
- If `store_name` was already manually saved on the PO, that saved value is kept
- Submit fallback also saves the correct store from `bond_type` if no store value is posted

### Receiving Status Logic
- Compares **total received qty** against **total ordered qty**
- `pending` - No items received yet (received = 0)
- `partial` - Some items received (received < ordered)
- `completed` - All items received (received >= ordered)

### Storage
- Received quantities stored in `received_items` table
- Per-item tracking with `po_item_id` reference

### Actions
- **Save Receiving** - Updates PO record and received_items
- Marks PO as `completed` when all items are fully received

### Status Set: `awaiting_receiving`, `partial_received`, or `completed`

---

## Local Purchase VAT Chalan (`local-purchase-chalan.php`, `local-purchase-bond.php`)

**Roles:** Purchase Department for chalan entry, Bond Department for bond review
**Purpose:** Record local purchase VAT chalans and approve/reject item-level bond deductions

### How It Works
1. Purchase enters a VAT chalan with one or more raw material items and quantities
2. Bond department reviews pending chalan items
3. Items can be linked to raw materials manually when auto-match is unavailable
4. Approval deducts the item quantity from `raw_materials.remaining_balance`
5. Rejection marks the item without deduction
6. Parent chalan status updates to `pending`, `partially_processed`, or `completed`

### Live Schema Safety
- `local-purchase-bond.php` validates/creates required `vat_chalans` and `vat_chalan_items` structures before use
- Optional structures are checked before querying:
  - `material_hs_codes`
  - `master_items`
  - `vat_chalan_items.matched_rm_id`
- If optional HS-code tables are unavailable, the page falls back to raw material name matching and still loads

---

## Database Tables

### Core Tables
| Table | Purpose |
|-------|---------|
| `requisitions` | Requisition headers (req_no, department, buyer, division_name/unit) |
| `requisition_details` | Line items from CSV/TSV upload |
| `purchase_orders` | Main PO table with ALL workflow fields, including `bond_type` |
| `po_items` | Items selected for each PO |
| `shipments` | Per-shipment tracking rows with shipment number, mode, document fields, invoice amount, and current step |
| `shipment_items` | Shipped quantities per shipment and PO item |
| `received_items` | Received quantities per PO item |
| `finance_shipment_amounts` | Finance amount per shipment (separate table) |
| `raw_materials` | Bond raw materials with HS codes and balances |
| `vat_chalans` | Local purchase VAT chalan headers |
| `vat_chalan_items` | Local purchase VAT chalan items and bond review status |

### Reference Tables
| Table | Purpose |
|-------|---------|
| `units` | Factory/business units |
| `lien_banks` | Lien banks for LC |
| `unit_lien_banks` | Mapping between units and banks |
| `users` | System users with role assignments |
| `hs_codes` | HS code reference with item descriptions imported from `HS CODE.xlsx`; lookup page is read-only, while selected workflow pages can add missing codes inline |
| `division_info` | Read-only unit/division reference imported from `unit.sql` |
| `material_hs_codes` | Optional HS code mapping table for raw materials |
| `master_items` | Optional item code to HS code mapping table |

---

## HS Code Reference (`hs-codes.php`)

**Role:** All logged-in users
**Purpose:** Read-only lookup section for item descriptions and H.S. codes

### Storage
- Data stored in separate `hs_codes` table
- Initial data imported from `HS CODE.xlsx`
- Repeated H.S. codes are allowed when descriptions differ

### Display
- Search by H.S. code, description, or remarks
- Paginated list showing SL, Description of Goods, H.S. Code, and Remarks
- No create or edit actions are shown on this lookup page
- Step 2 PO item entry and Step 12 Logistics Coordination can add a missing HS code/declaration inline when needed

---

## Units Reference (`units-reference.php`)

**Role:** All logged-in users
**Purpose:** Lookup and manage unit/division information

### Storage
- Data stored in separate `division_info` table
- Initial data imported from `unit.sql`

### Display
- Search by unit short name, full name, address, or location
- Paginated list showing ID, Unit, Full Name, Address, and Location
- Create and edit actions are available from the same page

---

## Current Implementation Notes

### Requisition Upload Format

- Oracle-style requisition uploads use TSV format
- The required header structure must stay in order from `Requesting Org` through `Contract Num`
- Extra columns after `Contract Num` are allowed and ignored
- `Number` is the requisition number
- Requisition rows are grouped by `req_no + Location`
- Different uploaded files may contain many different requisition numbers, but the header structure must stay consistent
- Oracle TSV duplicate checking now keeps separate rows by `Line` (`sl_no`) when the same item appears multiple times in the same requisition
- `Category` from Oracle TSV is now stored in `requisition_details.category`

### How Requisitions Are Added Now

Current requisition upload behavior:

1. The uploader accepts CSV or Oracle-style TSV files.
2. For Oracle TSV, the header must match the standard structure from `Requesting Org` through `Contract Num`.
3. Each row is read as one requisition item line.
4. Requisition headers are created or reused using:
   `req_no + Location`
5. For Oracle TSV, `Location` is treated as the requisition unit/division.
6. Requisition detail rows are then inserted into `requisition_details`.

Current Oracle TSV field handling:

- `Requesting Org` -> `department`
- `Number` -> `req_no`
- `Line` -> `sl_no`
- `Item` -> `item_code`
- `Description` -> `item_name`
- `Category` -> `category`
- `Quantity` -> `required_qty` and fallback `ordered_qty`
- `UOM` -> `pr_uom` and fallback `po_uom`
- `Price` -> `unit_price`
- `Amount` -> `ordered_amount`
- `Requester` -> `buyer`
- `Need-By` -> `rr_apr_dt`
- `Qty Delivered` -> `delivered_qty`
- `Location` -> requisition division/unit and `supplier_site`
- `Order Number` -> `po_no`
- `Purchasing Org` -> `order_buyer`
- `Contract Num` -> `customer_po_no`
- `Rev` -> currently not stored

Current duplicate behavior:

- CSV uploads still use the older duplicate rule based on requisition, item, and PO
- Oracle TSV uploads keep separate repeated item rows when `Line` is different
- For Oracle TSV, the effective duplicate check is:
  `requisition_id + item_code + po_no + sl_no`

### Live Deployment Note

For live deployment, the requisition upload update may require this database column:

```sql
ALTER TABLE requisition_details
ADD COLUMN category VARCHAR(255) NULL AFTER item_name;
```

Notes:

- local code can auto-add this column when `01-requisition.php` runs
- live will only auto-add it if the database user has `ALTER TABLE` permission
- if live schema-change permission is restricted, run the SQL manually before deployment

For the PO item Bond org-unit matching update, live also requires this database column:

```sql
ALTER TABLE po_items
ADD COLUMN bond_unit_name VARCHAR(100) NULL AFTER uom;
```

Notes:

- this column is not auto-created by `02-purchase-pi-po.php` or `2.5-bond-processing.php`
- if `po_items.bond_unit_name` is missing on live, the page will not work correctly for the new org-unit-based Bond matching flow
- run the SQL manually on live before deploying this feature

### Bond HS Code Matching

The system currently works with two HS-code sources:

- PO HS code from the PO item
- Bond HS code from `material_hs_codes` linked to a parent raw material

Matching rule:

- the PO item HS code is matched against bond HS codes
- if a match is found, the PO item is linked to the parent raw material record
- quantity deduction is applied to the parent `raw_materials.remaining_balance`

### Shared Bond Balance Rule

- one raw material may contain multiple bond HS codes
- those HS codes do not have separate balances
- all of them share one total prapota quantity and one remaining balance
- if any one of those HS codes is used, the same shared remaining balance must be reduced

Example:

- Raw material has HS codes `4804.11.00`, `4804.31.00`, `4804.41.00`
- Shared remaining balance is `1000`
- Using `4804.11.00` for `200` reduces balance to `800`
- Later using `4804.31.00` for `100` reduces the same balance to `700`

### Matching Behavior Implemented In Code

- Bond approval in `2.5-bond-processing.php` deducts from the parent raw material
- Local purchase bond approval in `local-purchase-bond.php` deducts from the parent raw material
- Shipment IM7 warning logic in `09-shipment.php` now follows the same raw-material matching rule
- When `matched_rm_id` exists, that linked raw material is used first
- If no manual link exists, the system falls back to HS-code matching
- HS codes are matching keys only; quantity ownership stays with the parent raw material

### Bond Master Import Status

- `bond_items_new.xlsx` contains far more bond items than are currently present in `raw_materials`
- At the time of review, the database contained only `39` raw material rows
- The current `bond_master.php` upload flow only accepts CSV, not XLSX directly
- The workbook therefore needs a proper import path if all bond items are to be loaded from the Excel file

---

## Dashboard PDF Export (`dashboard_export.php`, `export_dashboard_pdf.cjs`)

**Role:** Automated / external script (token-protected, no browser login required)
**Purpose:** Save the dashboard print view as a PDF file for email attachment or archiving

### How It Works
1. `export_dashboard_pdf.cjs` launches a headless browser, loads `dashboard_export.php` with a secret token, and captures the page as a PDF.
2. `dashboard_export.php` validates `DASHBOARD_EXPORT_TOKEN` from `.env.local` before rendering; it is not accessible without the token.
3. The PDF is written to `E:\xampp\htdocs\email\data\import-order-dashboard-YYYY-MM-DD.pdf` by default.
4. The mail script at `E:\xampp\htdocs\email\luaak.php` can attach the saved PDF from that directory.

### Run
```powershell
npm run export:dashboard-pdf
```

### Optional Arguments
```powershell
node export_dashboard_pdf.cjs --req-unit NTTML
node export_dashboard_pdf.cjs --status all
node export_dashboard_pdf.cjs --output "E:\xampp\htdocs\email\data\custom-name.pdf"
```

> This does not affect the existing **Download PDF** button inside the dashboard browser UI.

---

## Admin User Access (`admin-user-access.php`)

**Role:** Admin only
**Purpose:** Manage system users — create, edit, deactivate accounts and assign roles

### Features
- List all users with role badges
- Create new user (username, password, role, department)
- Edit existing user (change role, reset password, toggle active status)

---

## Master Data Management (`master_data/index.php`, `master_data/items.php`)

**Role:** Admin, Purchase, Bond (varies by page)
**Purpose:** Manage reference data used across workflow steps

### `master_data/index.php`
- Accessible to all roles (shown in sidebar for all)
- Landing page linking to available master data sections

### `master_data/items.php`
- Accessible to Admin, Purchase, and Bond roles
- Manage the `master_items` table — item code to HS code mapping
- Used as an optional lookup source during bond matching and VAT chalan review
- If the table is missing, pages that reference it fall back gracefully

---

## Common UI Patterns

1. **Two-Panel Layout:** Left panel (350-400px) shows PO/requisition card list, right panel shows details and forms
2. **PO Card:** Shows PO number, requisition, supplier, amount, and status badge
3. **Status Badges:** Color-coded (green=completed, yellow=pending, blue=in-progress, red=issues)
4. **Progress Timeline:** Visual step tracker showing completed, current, and upcoming steps
5. **Items Table:** Dark header (2c3e50), alternating row colors, totals footer
6. **Form Sections:** Gray background (f8f9fa) with blue-bordered titles
7. **Comment/Remarks:** Every step has a textarea for notes

---

## Workflow Summary Diagram

```
[1. Requisition CSV/TSV Upload]
         |
[2. Purchase PI/PO Creation]
         |
[Bond? yes -> 2.5 Bond Processing & Approval]
         |
[Bond? no  -> skip 2.5]
         |
[3. Commercial Bank Submission]
         |
[4. Purchase Buyer Feedback]
         |
[5. Commercial Feedback to Bank]
         |
[6. Finance Clearing]
         |
[7. Commercial Transmitted LC]
         |
[8. Purchase LC to Supplier]
         |
[9. Shipment Processing]
         |
[9.5 Finance Shipment Amount]
         |
    +---------+-----------+
    |                     |
[10a. Original Docs]  [10b. Endorsed Docs]
  (By Sea only)       (Non-Sea routes)
    |                     |
[11. CNF Agent]           |
    |                     |
[12. Logistics Coord]     |
    |                     |
    +----------+----------+
               |
       [14. Bond Department]
               |
       [15. Finance BTMA]
               |
       [13. Truck Loading]
               |
       [16/18. Store Receiving]
              ===
          COMPLETED
```

---

*Last updated on: June 22, 2026 (Step 2 form behavior documented)*
*System: Import Order Tracking v1.0*

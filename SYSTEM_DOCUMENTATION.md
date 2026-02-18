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
1 → 2 → 2.5 → 3 → 4 → 5 → 6 → 7 → 8 → 9 → 9.5 → 10a → 11 → 12 → 14 → 15 → 13 → 16
```

**Route B - Non-Sea Shipment (`by_road`, `by_air`, `from_epz`, `from_local_warehouse`):**
```
1 → 2 → 2.5 → 3 → 4 → 5 → 6 → 7 → 8 → 9 → 9.5 → 10b → 14 → 15 → 13 → 16
```

> Steps 14 (Bond Dept) and 15 (Finance BTMA) are **common** to both routes.

---

## Dashboard (`dashboard.php`)

**Role:** All roles (requires login)
**Purpose:** Central overview of all running import processes with workflow visualization

### Features
- **Filterable list** of all Purchase Orders with status tracking
- **Search** by PO number, supplier name, requisition number, or LC number
- **Status filters:** Active, Completed, In Transit
- **Additional filters:** Department, Shipment Mode, Date Range
- **Sortable columns:** PO Number, Req No, Supplier, LC Number, Last Updated
- **Pagination:** 10 POs per page
- **Visual workflow progress** for each PO showing which step it's currently at

### Displayed Information per PO
- PO Number, Requisition Number, Supplier Name
- LC Number, Shipment Mode
- Current status with color-coded badges
- Step-by-step timeline showing completed, current, and pending steps

---

## Step 1: Requisition Upload (`01-requisition.php`)

**Role:** Purchase Department
**Purpose:** Bulk import requisitions from CSV file

### How It Works
1. User uploads a CSV file containing requisition data
2. System parses CSV with 40 columns and maps them to database fields
3. Creates **requisition headers** (`requisitions` table) grouped by Req No
4. Creates **requisition detail** rows (`requisition_details` table) for each item
5. Duplicate detection: skips records with same Req No + Item Code + PO No
6. Bond balance warning: checks items against raw materials and warns if quantity exceeds balance (records are still saved)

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

### Page Layout
- **Left panel (400px):** Searchable list of requisition cards showing Req No, Department, Item Count, RR Date, Total Amount
- **Right panel:** When a requisition is selected, shows header info + scrollable items table
- Items table shows: Item Code, Item Name, PO No, PO Date, Supplier, Ordered Qty, Unit Price, Amount, LC Number, MRR Date, Gate Received, Delivered, Invoice No
- Each item has **Edit** and **Delete** buttons
- Download CSV template link available

### Actions
- **Upload Full CSV** - Bulk import with confirmation prompt
- **Edit** individual item - Redirects to edit_01-requisition.php
- **Delete** individual item - With confirmation prompt
- **Search** by Req No

---

## Step 2: Purchase PI/PO (`02-purchase-pi-po.php`)

**Role:** Purchase Department
**Purpose:** Select items from one or multiple requisitions and create a Purchase Order

### How It Works
1. User selects one or more requisitions from dropdown(s)
2. System displays all items from selected requisitions in a checkbox table
3. User checks items to include, enters **Ordered Qty** and **Unit Price** per item
4. User fills in PO details (PO Number, dates, supplier, etc.)
5. System calculates totals automatically via JavaScript
6. Creates PO in `purchase_orders` table and items in `po_items` table

### Editable Fields (Form)
| Field | Type | Required |
|-------|------|----------|
| Unit | Dropdown (from `units` table) | No |
| Lien Bank | Dropdown (from `lien_banks` table, filtered by unit) | No |
| PO/LC Amount | Number | No |
| PO Number | Text | **Yes** |
| PO Date | Date | No |
| PO Approval Date | Date | No |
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
| Required Qty | Read-only |
| Order Qty | Number input |
| Unit Price | Number input |
| Total Amount | Auto-calculated |

### Page Layout
- **Section 1:** Multi-requisition selector with "Add Another Requisition" button
- **Recent POs list:** Searchable list of existing POs (clickable to edit)
- **Section 2:** Items selection table with checkboxes
- **Section 3:** PO/PI details form with grid layout
- **Comment section** at bottom

### Actions
- **Create PO** / **Update PO** - Save button
- **Create New PO** - Reset form for new PO
- **Next: Bond Processing** - Navigate to step 2.5 (shown after PO is saved)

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

---

## Step 3: Commercial Bank Submission (`03-commercial-bank-submission.php`)

**Role:** Commercial Department
**Purpose:** Submit documents to bank and share draft LC with Purchase Department

### Prerequisites
- PO must have `bond_status = 'approved'`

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
- If money is "available" → status = `finance_cleared`
- If money is "not available" → status = `finance_pending`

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
- Bond balance warning if shipped qty exceeds raw material balance

### Actions
- **Save Shipment** - Updates PO and creates shipment_items records
- **Next step** depends on shipment mode:
  - By Sea → Step 9.5 (Finance Amount) → Step 10a (Original Docs)
  - Non-Sea → Step 9.5 (Finance Amount) → Step 10b (Endorsed Docs)

### Status Set: `shipment_processed`

---

## Step 9.5: Finance Shipment Amount (`09-5-finance-amount.php`)

**Role:** Finance Department
**Purpose:** Record the financial amount associated with the shipment

### Prerequisites
- PO must have shipment processed

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Amount | Number | No |
| Amount Date | Date | **Yes** |
| Remarks | Textarea | No |

### Storage
- Data stored in separate `finance_shipment_amounts` table (not in purchase_orders)
- Uses `INSERT ... ON DUPLICATE KEY UPDATE` for upsert

### Actions
- **Save Finance Amount** - Creates/updates record
- **Next** depends on shipment mode

### Status Set: `finance_amount_recorded`

---

## Step 10a: Commercial Original Docs (`10-commercial-docs.php`) - SEA ROUTE ONLY

**Role:** Commercial Department
**Purpose:** Record original document receiving and sharing to logistics (for By Sea shipments)

### Prerequisites
- PO must have finance shipment amount recorded (`finance_shipment_amounts.amount_date` must exist)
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
- **Next: CNF Agent** - Navigate to step 11

### Status Set: `docs_received`

---

## Step 10b: Commercial Endorsed Docs (`10-commercial-endorsed-docs.php`) - NON-SEA ROUTE

**Role:** Commercial Department
**Purpose:** Record endorsed copy document receiving (for Road/Air/EPZ/Local shipments)

### Prerequisites
- Shipment mode must be `by_road`, `by_air`, `from_epz`, or `from_local_warehouse`
- Must have truck receipt number or airway bill number set

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Endorsed Copy Receiving Date | Date | No |
| Endorsed Copy Sharing Date | Date | No |
| Endorsed Docs Comment | Textarea | No |

### Actions
- **Save** - Updates PO record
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

### Important Logic
- System calculates **days elapsed** since container landing
- If container is loaded **within 4 days** → goes directly to Step 13 (Truck Loading)
- If container stays **beyond 4 days** → triggers Bond Department (Step 14) and Finance BTMA (Step 15) before truck loading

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
- If money "available" → routes to Step 13 (Truck Loading)
- If money "not available" → stays pending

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

### Prerequisites
- PO must have truck loading completed

### Editable Fields
| Field | Type | Required |
|-------|------|----------|
| Store Name | Text | No |
| Product Receiving Date | Date | No |
| Store Remarks | Textarea | No |
| Received Qty (per item) | Number per PO item | No |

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

## Database Tables

### Core Tables
| Table | Purpose |
|-------|---------|
| `requisitions` | Requisition headers (req_no, department, buyer) |
| `requisition_details` | Line items from CSV upload |
| `purchase_orders` | Main PO table with ALL workflow fields |
| `po_items` | Items selected for each PO |
| `shipment_items` | Shipped quantities per PO item |
| `received_items` | Received quantities per PO item |
| `finance_shipment_amounts` | Finance amount per PO (separate table) |
| `raw_materials` | Bond raw materials with HS codes and balances |

### Reference Tables
| Table | Purpose |
|-------|---------|
| `units` | Factory/business units |
| `lien_banks` | Lien banks for LC |
| `unit_lien_banks` | Mapping between units and banks |
| `users` | System users with role assignments |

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
[1. Requisition CSV Upload]
         |
[2. Purchase PI/PO Creation]
         |
[2.5 Bond Processing & Approval]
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
       [16. Store Receiving]
              ===
          COMPLETED
```

---

*Document generated on: February 9, 2026*
*System: Import Order Tracking v1.0*

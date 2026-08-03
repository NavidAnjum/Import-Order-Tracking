# AI Requisition TSV Spec

## Purpose

This document defines the accepted Oracle-style TSV format for requisition upload in this system.

Use this spec when:
- building an AI workflow that generates or validates requisition files
- writing an import script
- checking whether a user-uploaded TSV file is valid

This spec reflects the current behavior in [01-requisition.php](/E:/xampp/htdocs/import_order_tracking/01-requisition.php:167).

## File Type

- Format: `TSV` (tab-separated values)
- Extension: `.tsv` or `.txt`
- Encoding: standard text encoding is expected
- Header row: required
- Data rows: one requisition item per row

## Required Header Structure

For Oracle TSV uploads, the file must follow this exact header order from the first column through `Contract Num`.

```text
Requesting Org
Number
Line
Rev
Item
Description
Category
Quantity
UOM
Price
Amount
Requester
Need-By
Qty Delivered
Location
Order Number
Purchasing Org
Contract Num
```

Rules:
- Column order must match exactly through `Contract Num`
- Extra columns after `Contract Num` are allowed and ignored
- The first header is used to detect Oracle TSV format
- If the required header sequence does not match, the upload must be rejected

## Business Meaning

- `Number` is the requisition number
- The same `Number` may appear on multiple rows
- Each row represents one line item under that requisition
- Many different requisition numbers may appear across different uploaded files
- `Location` is treated as the requisition unit/division for Oracle TSV uploads

## Column Mapping

| TSV Header | System Field | Notes |
|---|---|---|
| `Requesting Org` | `department` | Source organization name |
| `Number` | `req_no` | Requisition number |
| `Line` | `sl_no` | Line number |
| `Rev` | not imported | Required in structure, not currently stored |
| `Item` | `item_code` | Item code |
| `Description` | `item_name` | Item description |
| `Category` | `category` | Optional internal category |
| `Quantity` | `required_qty` | Also copied to `ordered_qty` if no ordered qty exists |
| `UOM` | `pr_uom` | Also copied to `po_uom` if missing |
| `Price` | `unit_price` | Numeric |
| `Amount` | `ordered_amount` | Numeric |
| `Requester` | `buyer` | Requester name |
| `Need-By` | `rr_apr_dt` | Parsed as date when possible |
| `Qty Delivered` | `delivered_qty` | Numeric |
| `Location` | `supplier_site` and requisition division/unit | Important for unit tracking |
| `Order Number` | `po_no` | PO reference |
| `Purchasing Org` | `order_buyer` | Purchasing organization |
| `Contract Num` | `customer_po_no` | Customer/contract reference |

## Import Rules

- Empty rows should be skipped
- Rows without `Number` should be skipped
- Numeric values may contain commas and should be normalized before import
- Dates should be converted to `YYYY-MM-DD` when parseable
- `ordered_qty` defaults to `Quantity`
- `po_uom` defaults to `UOM`

## Grouping Logic

The uploader groups requisition headers by:

```text
req_no + Location
```

That means:
- all rows with the same `Number` and `Location` belong to the same requisition header
- the same requisition number in a different `Location` is treated as a separate requisition context

## Duplicate Logic

For Oracle TSV uploads, detail rows are treated as duplicates when this combination already exists:

```text
requisition_id + item_code + po_no + sl_no
```

When a duplicate is found:
- the row is skipped
- some missing detail fields may still be updated by the importer

For legacy CSV uploads, the older duplicate key is still used:

```text
requisition_id + item_code + po_no
```

## Minimum Validation Checklist

An AI or machine validator should confirm:

1. The file is tab-separated
2. The first 18 headers exactly follow the required Oracle sequence
3. `Number` exists on each usable row
4. `Item`, `Description`, `Quantity`, and `Location` are present for normal business use
5. Extra columns after `Contract Num` are ignored, not treated as an error

## Recommended Output Constraint For AI

If an AI generates this file format, it should:

- preserve the required header order exactly
- avoid renaming headers
- keep `Number` as the requisition number
- keep one item per row
- keep `Location` populated with the unit/division code
- allow repeated `Number` values across multiple item rows

## Example Header Row

```tsv
Requesting Org	Number	Line	Rev	Item	Description	Category	Quantity	UOM	Price	Amount	Requester	Need-By	Qty Delivered	Location	Order Number	Purchasing Org	Contract Num
```

## Notes

- Files matching this spec are intended for the requisition uploader in `01-requisition.php`
- This is the preferred machine-readable format for future requisition uploads
- If business users change the Oracle export layout, this spec and the importer must be updated together

## Bond HS Code Matching Rule

This system uses two different HS-code sources:

- PO HS code: the HS code attached to the PO item during the purchase flow
- Bond HS code: one or more HS codes attached to a bond raw material item

The match process works like this:

- a PO item HS code is compared against the HS codes linked to bond raw materials
- if one bond HS code matches, that PO item is treated as consuming that bond raw material
- quantity is reduced from the parent bond raw material balance, not from an individual HS code entry

## Shared Balance Rule

Multiple bond HS codes may belong to the same raw material record.

That means:

- many bond HS codes can share one total prapota quantity
- they also share one remaining balance
- using any one of those HS codes must reduce the same shared remaining balance

Example:

- Raw material `Kraft Liner paper`
- Bond HS codes: `4804.11.00`, `4804.31.00`, `4804.41.00`
- Shared remaining balance: `1000`

If a PO item uses `4804.11.00` for quantity `200`:

- new remaining balance becomes `800`

If a later PO item uses `4804.31.00` for quantity `100`:

- new remaining balance becomes `700`

Even though the HS codes are different, they consume the same parent bond balance.

## Machine Interpretation Rule

An AI, script, or importer must treat:

- `material_hs_codes` as matching keys
- `raw_materials` as the owner of the actual bond quantity and remaining balance

It must not assign a separate balance to each HS code when those HS codes belong to the same raw material record.

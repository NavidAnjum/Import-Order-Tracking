# Bond Matching Rules

## Current Rule

Bond matching in `2.5-bond-processing.php` now uses these checks:

1. Match by `HS code`
2. Prefer same `unit`
3. Only consider Bond Master rows whose date range is active for the reference date

Active means:

- `reference_date >= prappota_start_date`
- `reference_date <= prappota_expiry_date`

If a Bond Master row is expired or not yet started, it is ignored.

## Reference Date

The system uses:

- `bond_approval_date` during approval and quota deduction
- current date as preview fallback before approval

## What Happens Now

### Case 1: Old bond expired, new bond active, same HS code

No manual action is needed.

The expired row is ignored and the active row can be matched.

### Case 2: New bond not started yet

It will not match yet.

The screen should show a no-match style message such as:

- `Bond validity date not active.`

### Case 3: No active bond row for the HS code

Approval is blocked.

The screen may show:

- `Bond date expired.`
- `Bond validity date not active.`
- `No Bond Master HS code match.`
- `Unit mismatch for active bond item.`

## Duplicate HS Codes

Duplicate HS codes are still possible in Bond Master.

That means:

- same HS code can exist in multiple Bond Master rows
- same HS code with different date ranges is allowed
- same HS code with overlapping active date ranges is also possible

## Important Limitation

The system does **not** yet guarantee `newest date wins`.

Current selection order is:

1. active date-range match
2. same unit if possible
3. first active match found

So if two active Bond Master rows overlap for the same HS code and unit, the system may choose whichever matching row appears first.

## Recommended Data Practice

For reliable behavior:

- allow same HS code across different non-overlapping date periods
- avoid overlapping active duplicate HS codes for the same unit

## Future Improvement

If needed, matching can be made stricter by:

1. filtering to active rows
2. preferring same unit
3. preferring the latest `prappota_start_date`
4. then preferring the latest `id`

That would make the newest valid bond row win consistently.

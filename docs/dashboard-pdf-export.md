# Dashboard PDF Export

This export flow saves the same dashboard print view as a PDF without interactive login.

## Files

- `dashboard_export.php`
- `export_dashboard_pdf.cjs`

## Run

```powershell
npm run export:dashboard-pdf
```

By default the PDF is saved to:

```text
E:\xampp\htdocs\email\data\import-order-dashboard-YYYY-MM-DD.pdf
```

## Optional arguments

```powershell
node export_dashboard_pdf.cjs --req-unit NTTML
node export_dashboard_pdf.cjs --status all
node export_dashboard_pdf.cjs --output "E:\xampp\htdocs\email\data\custom-name.pdf"
```

## Notes

- `dashboard_export.php` is token-protected using `DASHBOARD_EXPORT_TOKEN` from `.env.local`.
- This does not change the existing `Download PDF` button.
- Your mail script in `E:\xampp\htdocs\email\luaak.php` can later attach the saved PDF from `E:\xampp\htdocs\email\data\`.

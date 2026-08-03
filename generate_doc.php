<?php
/**
 * Generate WORKFLOW_GUIDE.docx with embedded screenshots
 * Run: php generate_doc.php
 */

$docxFile = __DIR__ . '/WORKFLOW_GUIDE.docx';
$ssDir    = __DIR__ . '/screenshots';

// Remove old file
if (file_exists($docxFile)) unlink($docxFile);

$zip = new ZipArchive();
if ($zip->open($docxFile, ZipArchive::CREATE) !== true) {
    die("Cannot create docx\n");
}

// ── Image catalog ──────────────────────────────────────────────
// Each entry: id (rId), filename, caption
$images = [];
$rId = 10; // start relationship IDs at 10 to avoid conflicts

// Ordered list of screenshots with titles
$steps = [
    ['dashboard',                    'Dashboard - Active Orders Overview'],
    ['dashboard-2',                  'Dashboard - Scrolled (Status & Progress)'],
    ['01-requisition',               'Step 1: Requisition (CSV Upload)'],
    ['02-purchase-pi-po',            'Step 2: Purchase PI/PO Entry'],
    ['02-purchase-pi-po-2',          'Step 2: Purchase PI/PO (Scrolled - Items & Details)'],
    ['2.5-bond-processing',          'Step 3: Bond Processing'],
    ['2.5-bond-processing-2',        'Step 3: Bond Processing (Scrolled - Items)'],
    ['03-commercial-bank-submission', 'Step 4: Commercial - Bank Submission'],
    ['03-commercial-bank-submission-2','Step 4: Bank Submission (Scrolled - Details)'],
    ['04-purchase-buyer-feedback',   'Step 5: Purchase - Buyer Feedback'],
    ['05-commercial-feedback',       'Step 6: Commercial - Feedback Submission'],
    ['06-finance-clearing',          'Step 7: Finance - Clearing Payment'],
    ['07-commercial-transmitted-lc', 'Step 8: Commercial - Transmitted LC'],
    ['08-purchase-lc-to-supplier',   'Step 9: Purchase - LC to Supplier'],
    ['09-shipment',                  'Step 10: Shipment Details'],
    ['09-shipment-2',                'Step 10: Shipment (Scrolled - Items & Tabs)'],
    ['09-5-finance-amount',          'Step 11: Finance - Shipment Amount'],
    ['10-commercial-docs',           'Step 12a: Commercial - Original Documents (Sea)'],
    ['10-commercial-endorsed-docs',  'Step 12b: Commercial - Endorsed Documents (Non-Sea)'],
    ['11-logistics-cnf',             'Step 13: Logistics - C&F Agent (Sea Only)'],
    ['12-logistics-coordination',    'Step 14: Logistics - Coordination (Sea Only)'],
    ['13-logistics-truck-loading',   'Step 17: Logistics - Truck Loading'],
    ['14-bond-department',           'Step 15: Bond Department Clearance'],
    ['15-finance-btma',              'Step 16: Finance - BTMA'],
    ['16-store-receiving',           'Step 18: Store/Warehouse Receiving'],
    ['local-purchase-chalan',        'Local Purchase: VAT Chalan Entry (Purchase Dept)'],
    ['local-purchase-bond',          'Local Purchase: VAT Chalan Bond Review (Bond Dept)'],
];

foreach ($steps as $s) {
    $file = $ssDir . '/' . $s[0] . '.png';
    if (!file_exists($file)) continue;
    $images[] = [
        'rId'     => 'rId' . $rId,
        'file'    => $s[0] . '.png',
        'path'    => $file,
        'caption' => $s[1],
    ];
    $rId++;
}

// ── Helpers ─────────────────────────────────────────────────────
function esc($t) { return htmlspecialchars($t, ENT_XML1, 'UTF-8'); }

// EMU: 1 inch = 914400 EMU. Image width = 6.2 inches (fits A4 with margins)
function imgSize($path, $maxWidthInches = 6.2) {
    $info = getimagesize($path);
    if (!$info) return [5905500, 3937000]; // fallback ~6.5 x 4.3 inches
    $w = $info[0]; $h = $info[1];
    $emuW = (int)($maxWidthInches * 914400);
    $scale = $emuW / $w;
    $emuH = (int)($h * $scale);
    return [$emuW, $emuH];
}

// ── Build document.xml ──────────────────────────────────────────
$body = '';

// Helper functions for XML generation
function heading1($text) {
    return '<w:p><w:pPr><w:pStyle w:val="Heading1"/><w:spacing w:before="360" w:after="120"/></w:pPr>'
         . '<w:r><w:rPr><w:b/><w:sz w:val="48"/><w:color w:val="1a5276"/></w:rPr>'
         . '<w:t>' . esc($text) . '</w:t></w:r></w:p>';
}

function heading2($text) {
    return '<w:p><w:pPr><w:pStyle w:val="Heading2"/><w:spacing w:before="240" w:after="80"/></w:pPr>'
         . '<w:r><w:rPr><w:b/><w:sz w:val="36"/><w:color w:val="2e86c1"/></w:rPr>'
         . '<w:t>' . esc($text) . '</w:t></w:r></w:p>';
}

function heading3($text) {
    return '<w:p><w:pPr><w:pStyle w:val="Heading3"/><w:spacing w:before="180" w:after="60"/></w:pPr>'
         . '<w:r><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="117a65"/></w:rPr>'
         . '<w:t>' . esc($text) . '</w:t></w:r></w:p>';
}

function para($text, $bold = false, $italic = false, $size = 22) {
    $rpr = '<w:sz w:val="' . $size . '"/>';
    if ($bold) $rpr .= '<w:b/>';
    if ($italic) $rpr .= '<w:i/>';
    return '<w:p><w:pPr><w:spacing w:after="80"/></w:pPr>'
         . '<w:r><w:rPr>' . $rpr . '</w:rPr>'
         . '<w:t xml:space="preserve">' . esc($text) . '</w:t></w:r></w:p>';
}

function bullet($text) {
    return '<w:p><w:pPr><w:pStyle w:val="ListParagraph"/><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr><w:spacing w:after="40"/></w:pPr>'
         . '<w:r><w:rPr><w:sz w:val="22"/></w:rPr>'
         . '<w:t xml:space="preserve">' . esc($text) . '</w:t></w:r></w:p>';
}

$imgCounter = 1;
function imgBlock($rId, $w, $h, $caption) {
    global $imgCounter;
    $id = $imgCounter++;
    $xml = '<w:p><w:pPr><w:jc w:val="center"/></w:pPr>'
         . '<w:r><w:drawing>'
         . '<wp:inline distT="0" distB="0" distL="0" distR="0">'
         . '<wp:extent cx="' . $w . '" cy="' . $h . '"/>'
         . '<wp:effectExtent l="0" t="0" r="0" b="0"/>'
         . '<wp:docPr id="' . $id . '" name="Picture ' . $id . '"/>'
         . '<wp:cNvGraphicFramePr><a:graphicFrameLocks xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" noChangeAspect="1"/></wp:cNvGraphicFramePr>'
         . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
         . '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
         . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
         . '<pic:nvPicPr><pic:cNvPr id="' . $id . '" name="Picture ' . $id . '"/><pic:cNvPicPr/></pic:nvPicPr>'
         . '<pic:blipFill><a:blip r:embed="' . $rId . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
         . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $w . '" cy="' . $h . '"/></a:xfrm>'
         . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
         . '</pic:pic></a:graphicData></a:graphic>'
         . '</wp:inline></w:drawing></w:r></w:p>';
    // Caption below image
    $xml .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="200"/></w:pPr>'
          . '<w:r><w:rPr><w:i/><w:sz w:val="20"/><w:color w:val="555555"/></w:rPr>'
          . '<w:t>' . esc($caption) . '</w:t></w:r></w:p>';
    return $xml;
}

function pageBreak() {
    return '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
}

function hrLine() {
    return '<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="cccccc"/></w:pBdr><w:spacing w:after="200"/></w:pPr></w:p>';
}

// ── TITLE PAGE ──────────────────────────────────────────────────
$body .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="3000"/></w:pPr>'
       . '<w:r><w:rPr><w:b/><w:sz w:val="72"/><w:color w:val="1a5276"/></w:rPr>'
       . '<w:t>Import Order Tracking System</w:t></w:r></w:p>';
$body .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="200"/></w:pPr>'
       . '<w:r><w:rPr><w:sz w:val="32"/><w:color w:val="555555"/></w:rPr>'
       . '<w:t>Workflow Guide &amp; User Manual</w:t></w:r></w:p>';
$body .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="400"/></w:pPr>'
       . '<w:r><w:rPr><w:sz w:val="24"/><w:color w:val="888888"/></w:rPr>'
       . '<w:t>Generated: ' . date('F j, Y') . '</w:t></w:r></w:p>';
$body .= pageBreak();

// ── TABLE OF CONTENTS ───────────────────────────────────────────
$body .= heading1('Table of Contents');
$tocItems = [
    '1. System Overview',
    '2. User Roles',
    '3. Workflow Routes',
    '4. Dashboard',
    '5. Step-by-Step Workflow Guide',
    '   5.1  Step 1: Requisition',
    '   5.2  Step 2: Purchase PI/PO',
    '   5.3  Step 3: Bond Processing',
    '   5.4  Step 4: Commercial Bank Submission',
    '   5.5  Step 5: Buyer Feedback',
    '   5.6  Step 6: Commercial Feedback',
    '   5.7  Step 7: Finance Clearing',
    '   5.8  Step 8: Transmitted LC',
    '   5.9  Step 9: LC to Supplier',
    '   5.10 Step 10: Shipment',
    '   5.11 Step 11: Finance Amount',
    '   5.12 Step 12a: Original Documents (Sea)',
    '   5.13 Step 12b: Endorsed Documents (Non-Sea)',
    '   5.14 Step 13: C&F Agent',
    '   5.15 Step 14: Logistics Coordination',
    '   5.16 Step 15: Bond Department',
    '   5.17 Step 16: Finance BTMA',
    '   5.18 Step 17: Truck Loading',
    '   5.19 Step 18: Store Receiving',
    '6. Multi-Shipment System',
    '7. Local Purchase Workflow',
    '   7.1  Local Purchase: VAT Chalan Entry',
    '   7.2  Local Purchase: VAT Chalan Bond Review',
    '8. Workflow Flow Summary',
];
foreach ($tocItems as $t) {
    $body .= para($t, false, false, 22);
}
$body .= pageBreak();

// ── SECTION 1: OVERVIEW ─────────────────────────────────────────
$body .= heading1('1. System Overview');
$body .= para('The Import Order Tracking System is a web-based application that manages the complete lifecycle of import purchase orders from requisition to warehouse receiving. It provides real-time tracking across 7 departments with role-based access control.');
$body .= para('');
$body .= para('Key Features:', true);
$body .= bullet('End-to-end purchase order tracking across 16 workflow steps');
$body .= bullet('Role-based access control with 7 user roles');
$body .= bullet('Multi-shipment support for splitting orders into multiple deliveries');
$body .= bullet('Per-shipment progress tracking with independent workflow progression');
$body .= bullet('Support for Sea, Non-Sea, and Local purchase routes');
$body .= bullet('Bond department quantity management with raw material deduction');
$body .= bullet('Real-time dashboard with status filtering and progress indicators');

// ── SECTION 2: ROLES ────────────────────────────────────────────
$body .= heading1('2. User Roles');
$roles = [
    ['Admin',           'Full access to all pages and system configuration'],
    ['Purchase Dept',   'PO creation, buyer feedback, LC sharing, shipment entry'],
    ['Commercial Dept', 'Bank submission, LC processing, document handling'],
    ['Finance Dept',    'Payment clearing, shipment amounts, BTMA processing'],
    ['Logistics Dept',  'C&F coordination, truck loading, transport management'],
    ['Store/Warehouse', 'Final goods receiving and warehouse confirmation'],
    ['Bond Dept',       'Bond processing, import type classification, bond clearance'],
];
foreach ($roles as $i => $r) {
    $body .= para(($i+1) . '. ' . $r[0], true);
    $body .= para('   ' . $r[1]);
}

// ── SECTION 3: ROUTES ───────────────────────────────────────────
$body .= heading1('3. Workflow Routes');
$body .= heading2('Import - Sea Route');
$body .= para('For shipments arriving by sea:');
$body .= para('Steps 1-10 > 11 (Finance Amount) > 12a (Original Docs) > 13 (C&F) > 14 (Coordination) > 15 (Bond) > 16 (Finance BTMA) > 17 (Truck) > 18 (Store)');

$body .= heading2('Import - Non-Sea Route');
$body .= para('For shipments by road, air, EPZ, or local warehouse:');
$body .= para('Steps 1-10 > 11 (Finance Amount) > 12b (Endorsed Docs) > 15 (Bond) > 16 (Finance BTMA) > 17 (Truck) > 18 (Store)');

$body .= heading2('Local Purchase Route');
$body .= para('For local purchases (no international shipping):');
$body .= para('Steps 2-9 > 15 (Bond - Vat Chalan) > 18 (Store)');
$body .= para('Note: Steps 3, 10, 11, 12, 13, 14, 16, and 17 are skipped for local purchases.', false, true);

$body .= pageBreak();

// ── SECTION 4: DASHBOARD ────────────────────────────────────────
$body .= heading1('4. Dashboard');
$body .= para('The Dashboard provides an overview of all purchase orders with real-time status tracking. Users can filter by status (Active, Completed, All) and search by PO number, supplier, or description.');
$body .= para('');
$body .= para('Features:', true);
$body .= bullet('Color-coded status badges showing current workflow step');
$body .= bullet('Progress bar indicating completion percentage');
$body .= bullet('Per-shipment rows for multi-shipment POs (S1, S2 badges)');
$body .= bullet('Remaining quantity indicator for partially shipped orders');
$body .= bullet('Click any row to navigate to the current step page');

// Dashboard screenshots
foreach ($images as $img) {
    if (strpos($img['file'], 'dashboard') === 0) {
        list($w, $h) = imgSize($img['path']);
        $body .= imgBlock($img['rId'], $w, $h, $img['caption']);
    }
}
$body .= pageBreak();

// ── SECTION 5: STEP-BY-STEP GUIDE ───────────────────────────────
$body .= heading1('5. Step-by-Step Workflow Guide');

// Step descriptions
$stepDescs = [
    '01-requisition' => [
        'title' => 'Step 1: Requisition (CSV Upload)',
        'dept'  => 'Purchase Department',
        'desc'  => 'The workflow begins when the Purchase department uploads a CSV file containing requisition data. Each row in the CSV creates a new Purchase Order (PO) in the system. The CSV should contain columns for PO number, supplier, description, items, and quantities.',
        'fields'=> 'CSV file upload with automatic PO creation',
    ],
    '02-purchase-pi-po' => [
        'title' => 'Step 2: Purchase PI/PO Entry',
        'dept'  => 'Purchase Department',
        'desc'  => 'The Purchase department enters or edits the Proforma Invoice (PI) and Purchase Order details. This includes supplier information, item details with quantities and prices, HS codes, and purchase type (Import or Local). Multiple items can be added per PO with dynamic row management.',
        'fields'=> 'PO Number, Date, Supplier, Purchase Type (Import/Local), Item Name, Quantity, Unit Price, HS Code, Currency, Comments',
    ],
    '2.5-bond-processing' => [
        'title' => 'Step 3: Bond Processing',
        'dept'  => 'Bond Department',
        'desc'  => 'The Bond department reviews each PO and classifies its import type (IM4, IM7, or BTMA). For approved POs, the system automatically deducts quantities from the raw materials bond balance using HS code matching. This step is skipped for local purchases.',
        'fields'=> 'Import Type selection (IM4/IM7/BTMA), per-item approval with automatic bond quantity deduction',
    ],
    '03-commercial-bank-submission' => [
        'title' => 'Step 4: Commercial - Bank Submission',
        'dept'  => 'Commercial Department',
        'desc'  => 'The Commercial department submits the LC (Letter of Credit) application to the bank. This includes bank details, LC amount, submission date, and related documentation references.',
        'fields'=> 'Bank Name, LC Number, Submission Date, Amount, Remarks',
    ],
    '04-purchase-buyer-feedback' => [
        'title' => 'Step 5: Purchase - Buyer Feedback',
        'dept'  => 'Purchase Department',
        'desc'  => 'The Purchase department records buyer feedback on the order, including any amendments, price negotiations, or delivery schedule updates from the supplier.',
        'fields'=> 'Feedback details, amendment notes, supplier communication records',
    ],
    '05-commercial-feedback' => [
        'title' => 'Step 6: Commercial - Feedback Submission',
        'dept'  => 'Commercial Department',
        'desc'  => 'The Commercial department processes and submits feedback from the buyer to the bank, handling any LC amendments or clarifications required.',
        'fields'=> 'Feedback submission details, LC amendment references',
    ],
    '06-finance-clearing' => [
        'title' => 'Step 7: Finance - Clearing Payment',
        'dept'  => 'Finance Department',
        'desc'  => 'The Finance department processes the payment clearing for the LC. This includes recording payment dates, clearing amounts, and bank charges.',
        'fields'=> 'Payment Date, Clearing Amount, Bank Charges, Payment Reference',
    ],
    '07-commercial-transmitted-lc' => [
        'title' => 'Step 8: Commercial - Transmitted LC',
        'dept'  => 'Commercial Department',
        'desc'  => 'The Commercial department records the LC transmission details after the bank has transmitted the LC to the supplier\'s bank.',
        'fields'=> 'Transmission Date, LC Reference, Bank Confirmation Details',
    ],
    '08-purchase-lc-to-supplier' => [
        'title' => 'Step 9: Purchase - LC to Supplier',
        'dept'  => 'Purchase Department',
        'desc'  => 'The Purchase department shares the LC details with the supplier and records their acknowledgment and expected shipment timeline.',
        'fields'=> 'LC Sharing Date, Supplier Acknowledgment, Expected Shipment Date',
    ],
    '09-shipment' => [
        'title' => 'Step 10: Shipment Details',
        'dept'  => 'Purchase Department',
        'desc'  => 'The Purchase department enters shipment details including mode of transport, BL/AWB numbers, vessel information, and per-item quantities. Multiple shipments can be created for a single PO using the tab interface. Items can be split across shipments with remaining quantity tracking.',
        'fields'=> 'Shipment Mode (Sea/Road/Air/EPZ/Local), BL/AWB Number, Vessel Name, ETD/ETA Dates, Per-item Quantities, COO/Phytosanitary Dates',
    ],
    '09-5-finance-amount' => [
        'title' => 'Step 11: Finance - Shipment Amount',
        'dept'  => 'Finance Department',
        'desc'  => 'The Finance department records the financial details for each shipment, including invoice amounts, freight charges, insurance, and other costs. This step works per-shipment.',
        'fields'=> 'Invoice Amount, Freight, Insurance, Other Charges, Remarks',
    ],
    '10-commercial-docs' => [
        'title' => 'Step 12a: Original Documents (Sea Route)',
        'dept'  => 'Commercial Department',
        'desc'  => 'For sea shipments, the Commercial department processes the original shipping documents received from the bank, including Bill of Lading, commercial invoice, and packing list.',
        'fields'=> 'Document Receipt Date, BL Number, Document Status, Comments',
    ],
    '10-commercial-endorsed-docs' => [
        'title' => 'Step 12b: Endorsed Documents (Non-Sea Route)',
        'dept'  => 'Commercial Department',
        'desc'  => 'For non-sea shipments (road, air, EPZ, local warehouse), the Commercial department processes endorsed shipping documents.',
        'fields'=> 'Document Receipt Date, AWB/Transport Number, Endorsement Status, Comments',
    ],
    '11-logistics-cnf' => [
        'title' => 'Step 13: C&F Agent (Sea Only)',
        'dept'  => 'Logistics Department',
        'desc'  => 'For sea shipments, the Logistics department coordinates with the C&F (Clearing and Forwarding) agent for customs clearance and port handling.',
        'fields'=> 'C&F Agent Name, Assignment Date, Customs Declaration, Port Handling Status',
    ],
    '12-logistics-coordination' => [
        'title' => 'Step 14: Logistics Coordination (Sea Only)',
        'dept'  => 'Logistics Department',
        'desc'  => 'The Logistics department manages port operations including demurrage tracking, container management, and customs coordination for sea shipments.',
        'fields'=> 'Port Demurrage Amount, Container Demurrage Amount, Coordination Status, Remarks',
    ],
    '13-logistics-truck-loading' => [
        'title' => 'Step 17: Truck Loading',
        'dept'  => 'Logistics Department',
        'desc'  => 'The Logistics department arranges and records truck loading details for transporting goods from the port/warehouse to the final destination. This step is skipped for local purchases.',
        'fields'=> 'Transport Agency, Number of Trucks, Assessment Date, Delivery Date, Loading Details',
    ],
    '14-bond-department' => [
        'title' => 'Step 15: Bond Department Clearance',
        'dept'  => 'Bond Department',
        'desc'  => 'The Bond department processes the final bond clearance for the shipment. For import POs, this involves selecting the bond type (IM4/IM7/BTMA). For local purchases, only the "Vat Chalan" option is available. Bond clearance remarks and documentation are recorded.',
        'fields'=> 'Bond Type (IM4/IM7/BTMA or Vat Chalan for local), Clearance Remarks, Processing Date',
    ],
    '15-finance-btma' => [
        'title' => 'Step 16: Finance - BTMA',
        'dept'  => 'Finance Department',
        'desc'  => 'The Finance department processes BTMA (Bangladesh Textile Mills Association) related financial documentation. This step is skipped for local purchases.',
        'fields'=> 'BTMA Reference, Processing Date, Financial Details, Remarks',
    ],
    '16-store-receiving' => [
        'title' => 'Step 18: Store/Warehouse Receiving',
        'dept'  => 'Store/Warehouse Department',
        'desc'  => 'The final step where the Store/Warehouse department confirms physical receipt of goods. This marks the completion of the workflow for the shipment.',
        'fields'=> 'Receiving Date, Quantity Received, Condition Notes, Storage Location, Remarks',
    ],
    'local-purchase-chalan' => [
        'title' => 'Local Purchase: VAT Chalan Entry',
        'dept'  => 'Purchase Department',
        'desc'  => 'The Purchase department creates VAT Chalans for local purchases. Items are selected from the bond item list and quantities are specified. Each chalan records the supplier, chalan number, date, and line items with HS codes for bond tracking.',
        'fields'=> 'Chalan Number, Chalan Date, Supplier Name, Bond Items with Quantities, HS Code (auto-filled), Remarks',
    ],
    'local-purchase-bond' => [
        'title' => 'Local Purchase: VAT Chalan Bond Review',
        'dept'  => 'Bond Department',
        'desc'  => 'The Bond department reviews submitted VAT Chalans for local purchases. Each chalan item can be approved or rejected. Approved items trigger automatic raw material quantity deduction using HS code matching. The overall chalan status updates once all items are reviewed.',
        'fields'=> 'Chalan Item Approval/Rejection, Raw Material Deduction (auto by HS code), Bond Status, Review Remarks',
    ],
];

// Map screenshot filenames to step keys
$stepScreenshots = [];
foreach ($images as $img) {
    $key = str_replace('.png', '', $img['file']);
    // Remove -2 suffix to get base key
    $baseKey = preg_replace('/-2$/', '', $key);
    if (!isset($stepScreenshots[$baseKey])) $stepScreenshots[$baseKey] = [];
    $stepScreenshots[$baseKey][] = $img;
}

$stepNum = 1;
foreach ($stepDescs as $key => $step) {
    $body .= heading2('5.' . $stepNum . ' ' . $step['title']);
    $body .= para('Department: ' . $step['dept'], true);
    $body .= para($step['desc']);
    $body .= para('Key Fields: ' . $step['fields'], false, true, 20);
    $body .= para('');

    // Add screenshots for this step
    if (isset($stepScreenshots[$key])) {
        foreach ($stepScreenshots[$key] as $img) {
            list($w, $h) = imgSize($img['path']);
            $body .= imgBlock($img['rId'], $w, $h, $img['caption']);
        }
    }

    $body .= hrLine();
    $stepNum++;
}

$body .= pageBreak();

// ── SECTION 6: MULTI-SHIPMENT ───────────────────────────────────
$body .= heading1('6. Multi-Shipment System');
$body .= para('The system supports splitting a single Purchase Order into multiple shipments. This is useful when suppliers ship goods in batches or when different items in a PO arrive separately.');
$body .= para('');
$body .= para('Key Features:', true);
$body .= bullet('Tab-based interface in Step 9 for managing multiple shipments per PO');
$body .= bullet('Per-item quantity allocation across shipments with remaining quantity tracking');
$body .= bullet('Independent workflow progression - each shipment moves through steps 10-16 independently');
$body .= bullet('Dashboard shows individual shipment rows with S1, S2 badges');
$body .= bullet('"Remaining" badge indicates the PO still has unshipped quantities');
$body .= bullet('Shipment locking - shipments approved at Step 9.5 become read-only at Step 9');
$body .= para('');
$body .= para('How It Works:', true);
$body .= para('1. In Step 9, create the first shipment and allocate quantities to items.');
$body .= para('2. If not all quantities are shipped, a "Remaining" indicator appears.');
$body .= para('3. Create additional shipments using the "+" tab to ship remaining quantities.');
$body .= para('4. Each shipment follows its own route (Sea or Non-Sea) through steps 10-16.');
$body .= para('5. The dashboard shows per-shipment progress with independent status tracking.');

// ── SECTION 7: LOCAL PURCHASE ───────────────────────────────────
$body .= heading1('7. Local Purchase Workflow');
$body .= para('Local purchases follow a simplified workflow that skips international shipping and customs-related steps. There are two local purchase sub-flows: the standard local purchase PO flow, and the VAT Chalan flow for direct bond item tracking.');
$body .= para('');
$body .= para('Differences from Import Workflow:', true);
$body .= bullet('Purchase Type is set to "Local" at PO creation (Step 2)');
$body .= bullet('Step 2.5 (Bond Processing) is skipped entirely');
$body .= bullet('Step 14 shows only "Vat Chalan" option instead of IM4/IM7/BTMA');
$body .= bullet('Step 15 (Finance BTMA) is skipped');
$body .= bullet('Step 13 (Truck Loading) is skipped');
$body .= bullet('After Bond clearance (Step 14), PO goes directly to Store Receiving (Step 16)');
$body .= para('');
$body .= para('Local Purchase PO Flow:', true);
$body .= para('Step 2 (PO) > Step 3-8 (Commercial/Finance) > Step 14 (Bond - Vat Chalan) > Step 16 (Store Receiving)');
$body .= para('');
$body .= heading2('7.1 Local Purchase: VAT Chalan Entry');
$body .= para('Department: Purchase Department', true);
$body .= para('The VAT Chalan system provides a standalone flow for tracking local purchase items directly against bond raw materials — separate from the main PO workflow.');
$body .= para('');
$body .= para('How to create a VAT Chalan:', true);
$body .= bullet('Navigate to Local Purchase > VAT Chalan Entry');
$body .= bullet('Enter the Chalan Number, Chalan Date, and Supplier Name');
$body .= bullet('Select bond items from the list and enter quantities');
$body .= bullet('HS codes are auto-filled from the master item list');
$body .= bullet('Submit the chalan for Bond Department review');
$body .= para('');
$body .= heading2('7.2 Local Purchase: VAT Chalan Bond Review');
$body .= para('Department: Bond Department', true);
$body .= para('After a VAT Chalan is submitted, the Bond Department reviews and approves or rejects each line item.');
$body .= para('');
$body .= para('Review Process:', true);
$body .= bullet('Open the pending VAT Chalan from the Bond Review page');
$body .= bullet('Each item shows the matched raw material (by HS code) and the requested quantity');
$body .= bullet('Approve or reject each item individually');
$body .= bullet('Approved items automatically deduct quantity from the raw materials bond balance');
$body .= bullet('Once all items are reviewed, the chalan status updates to Approved/Rejected');

$body .= pageBreak();

// ── SECTION 8: FLOW SUMMARY ─────────────────────────────────────
$body .= heading1('8. Workflow Flow Summary');
$body .= heading2('Import - Sea Route (18 steps)');
$body .= para('1.Req > 2.PO > 3.Bond Processing > 4.Commercial > 5.Buyer Feedback > 6.Commercial Feedback > 7.Finance Clearing > 8.Transmitted LC > 9.LC to Supplier > 10.Shipment > 11.Finance Amount > 12a.Original Docs > 13.C&F > 14.Coordination > 15.Bond Clearance > 16.Finance BTMA > 17.Truck Loading > 18.Store Receiving');

$body .= heading2('Import - Non-Sea Route (16 steps)');
$body .= para('1.Req > 2.PO > 3.Bond Processing > 4.Commercial > 5.Buyer Feedback > 6.Commercial Feedback > 7.Finance Clearing > 8.Transmitted LC > 9.LC to Supplier > 10.Shipment > 11.Finance Amount > 12b.Endorsed Docs > 15.Bond Clearance > 16.Finance BTMA > 17.Truck Loading > 18.Store Receiving');

$body .= heading2('Local Purchase Route (Simplified)');
$body .= para('2.PO > 4.Commercial > 5.Buyer Feedback > 6.Commercial Feedback > 7.Finance Clearing > 8.Transmitted LC > 9.LC to Supplier > 15.Bond Clearance (Vat Chalan) > 18.Store Receiving');

$body .= para('');
$body .= hrLine();
$body .= para('End of Document', true);
$body .= para('This document was auto-generated on ' . date('F j, Y') . '.');

// ── Assemble document.xml ───────────────────────────────────────
$docXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
  xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
  xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
<w:body>' . $body . '
<w:sectPr>
  <w:pgSz w:w="12240" w:h="15840"/>
  <w:pgMar w:top="1080" w:right="1080" w:bottom="1080" w:left="1080" w:header="720" w:footer="720" w:gutter="0"/>
</w:sectPr>
</w:body></w:document>';

$zip->addFromString('word/document.xml', $docXml);

// ── styles.xml ──────────────────────────────────────────────────
$stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:style w:type="paragraph" w:default="1" w:styleId="Normal">
    <w:name w:val="Normal"/>
    <w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:sz w:val="22"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading1">
    <w:name w:val="heading 1"/>
    <w:pPr><w:spacing w:before="360" w:after="120"/></w:pPr>
    <w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:sz w:val="48"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading2">
    <w:name w:val="heading 2"/>
    <w:pPr><w:spacing w:before="240" w:after="80"/></w:pPr>
    <w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:sz w:val="36"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading3">
    <w:name w:val="heading 3"/>
    <w:pPr><w:spacing w:before="180" w:after="60"/></w:pPr>
    <w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:sz w:val="28"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="ListParagraph">
    <w:name w:val="List Paragraph"/>
    <w:pPr><w:ind w:left="720"/></w:pPr>
    <w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:sz w:val="22"/></w:rPr>
  </w:style>
</w:styles>';
$zip->addFromString('word/styles.xml', $stylesXml);

// ── numbering.xml (for bullet lists) ────────────────────────────
$numberingXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:abstractNum w:abstractNumId="0">
    <w:nsid w:val="00000001"/>
    <w:multiLevelType w:val="hybridMultilevel"/>
    <w:lvl w:ilvl="0" w:tplc="04090001">
      <w:start w:val="1"/>
      <w:numFmt w:val="bullet"/>
      <w:lvlText w:val="&#xF0B7;"/>
      <w:lvlJc w:val="left"/>
      <w:pPr><w:ind w:left="720" w:hanging="360"/></w:pPr>
      <w:rPr><w:rFonts w:ascii="Symbol" w:hAnsi="Symbol" w:hint="default"/></w:rPr>
    </w:lvl>
  </w:abstractNum>
  <w:num w:numId="1">
    <w:abstractNumId w:val="0"/>
  </w:num>
</w:numbering>';
$zip->addFromString('word/numbering.xml', $numberingXml);

// ── Add images to word/media/ ───────────────────────────────────
foreach ($images as $img) {
    $zip->addFile($img['path'], 'word/media/' . $img['file']);
}

// ── word/_rels/document.xml.rels ─────────────────────────────────
$rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>';
foreach ($images as $img) {
    $rels .= "\n" . '  <Relationship Id="' . $img['rId'] . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/' . $img['file'] . '"/>';
}
$rels .= "\n</Relationships>";
$zip->addFromString('word/_rels/document.xml.rels', $rels);

// ── _rels/.rels ─────────────────────────────────────────────────
$zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>');

// ── [Content_Types].xml ─────────────────────────────────────────
$ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Default Extension="png" ContentType="image/png"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
  <Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>
  <Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>
</Types>';
$zip->addFromString('[Content_Types].xml', $ct);

$zip->close();

$size = round(filesize($docxFile) / 1024);
echo "Done! Generated WORKFLOW_GUIDE.docx ({$size} KB) with " . count($images) . " screenshots.\n";

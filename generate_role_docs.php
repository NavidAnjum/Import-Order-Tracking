<?php
/**
 * Generate role-specific WORKFLOW_GUIDE documents
 * Run: php generate_role_docs.php
 */

$ssDir = __DIR__ . '/screenshots';
$outDir = __DIR__ . '/docs';
if (!is_dir($outDir)) mkdir($outDir, 0777, true);

// ── Role definitions ────────────────────────────────────────────
$roles = [
    'purchase' => [
        'name'  => 'Purchase Department',
        'desc'  => 'The Purchase Department handles PO creation, buyer feedback, LC sharing with suppliers, shipment entry, and VAT Chalan creation for local purchases. You are responsible for the initial order setup and supplier coordination.',
        'steps' => ['02-purchase-pi-po','04-purchase-buyer-feedback','08-purchase-lc-to-supplier','09-shipment','local-purchase-chalan'],
    ],
    'commercial' => [
        'name'  => 'Commercial Department',
        'desc'  => 'The Commercial Department manages bank submissions, LC processing, feedback submission, transmitted LC records, and document handling for both sea and non-sea shipments.',
        'steps' => ['03-commercial-bank-submission','05-commercial-feedback','07-commercial-transmitted-lc','10-commercial-docs','10-commercial-endorsed-docs'],
    ],
    'finance' => [
        'name'  => 'Finance Department',
        'desc'  => 'The Finance Department handles payment clearing, shipment amount recording, and BTMA financial processing.',
        'steps' => ['06-finance-clearing','09-5-finance-amount','15-finance-btma'],
    ],
    'logistics' => [
        'name'  => 'Logistics Department',
        'desc'  => 'The Logistics Department coordinates C&F agents, manages port operations and demurrage, and arranges truck loading for goods delivery.',
        'steps' => ['11-logistics-cnf','12-logistics-coordination','13-logistics-truck-loading'],
    ],
    'store' => [
        'name'  => 'Store / Warehouse',
        'desc'  => 'The Store/Warehouse Department is responsible for uploading requisition data via CSV to create new purchase orders, and for confirming the physical receipt of goods, completing the final step of the workflow.',
        'steps' => ['01-requisition','16-store-receiving'],
    ],
    'bond' => [
        'name'  => 'Bond Department',
        'desc'  => 'The Bond Department handles bond processing with import type classification, raw material quantity deduction, final bond clearance for shipments, and VAT Chalan bond review for local purchases.',
        'steps' => ['2.5-bond-processing','14-bond-department','local-purchase-bond'],
    ],
];

// ── Step metadata ───────────────────────────────────────────────
$stepMeta = [
    '01-requisition' => [
        'title' => 'Step 1: Requisition (CSV Upload)',
        'desc'  => 'Upload a CSV file containing requisition data. Each row in the CSV creates a new Purchase Order (PO) in the system. The CSV should contain columns for PO number, supplier, description, items, and quantities.',
        'fields'=> 'CSV file upload with automatic PO creation',
    ],
    '02-purchase-pi-po' => [
        'title' => 'Step 2: Purchase PI/PO Entry',
        'desc'  => 'Enter or edit the Proforma Invoice (PI) and Purchase Order details. This includes supplier information, item details with quantities and prices, HS codes, and purchase type (Import or Local). Multiple items can be added per PO with dynamic row management.',
        'fields'=> 'PO Number, Date, Supplier, Purchase Type (Import/Local), Item Name, Quantity, Unit Price, HS Code, Currency, Comments',
    ],
    '2.5-bond-processing' => [
        'title' => 'Step 3: Bond Processing',
        'desc'  => 'Review each PO and classify its import type (IM4, IM7, or BTMA). For approved POs, the system automatically deducts quantities from the raw materials bond balance using HS code matching. This step is skipped for local purchases.',
        'fields'=> 'Import Type selection (IM4/IM7/BTMA), per-item approval with automatic bond quantity deduction',
    ],
    '03-commercial-bank-submission' => [
        'title' => 'Step 4: Commercial - Bank Submission',
        'desc'  => 'Submit the LC (Letter of Credit) application to the bank. This includes bank details, LC amount, submission date, and related documentation references.',
        'fields'=> 'Bank Name, LC Number, Submission Date, Amount, Remarks',
    ],
    '04-purchase-buyer-feedback' => [
        'title' => 'Step 5: Purchase - Buyer Feedback',
        'desc'  => 'Record buyer feedback on the order, including any amendments, price negotiations, or delivery schedule updates from the supplier.',
        'fields'=> 'Feedback details, amendment notes, supplier communication records',
    ],
    '05-commercial-feedback' => [
        'title' => 'Step 6: Commercial - Feedback Submission',
        'desc'  => 'Process and submit feedback from the buyer to the bank, handling any LC amendments or clarifications required.',
        'fields'=> 'Feedback submission details, LC amendment references',
    ],
    '06-finance-clearing' => [
        'title' => 'Step 7: Finance - Clearing Payment',
        'desc'  => 'Process the payment clearing for the LC. This includes recording payment dates, clearing amounts, and bank charges.',
        'fields'=> 'Payment Date, Clearing Amount, Bank Charges, Payment Reference',
    ],
    '07-commercial-transmitted-lc' => [
        'title' => 'Step 8: Commercial - Transmitted LC',
        'desc'  => 'Record the LC transmission details after the bank has transmitted the LC to the supplier\'s bank.',
        'fields'=> 'Transmission Date, LC Reference, Bank Confirmation Details',
    ],
    '08-purchase-lc-to-supplier' => [
        'title' => 'Step 9: Purchase - LC to Supplier',
        'desc'  => 'Share the LC details with the supplier and record their acknowledgment and expected shipment timeline.',
        'fields'=> 'LC Sharing Date, Supplier Acknowledgment, Expected Shipment Date',
    ],
    '09-shipment' => [
        'title' => 'Step 10: Shipment Details',
        'desc'  => 'Enter shipment details including mode of transport, BL/AWB numbers, vessel information, and per-item quantities. Multiple shipments can be created for a single PO using the tab interface. Items can be split across shipments with remaining quantity tracking.',
        'fields'=> 'Shipment Mode (Sea/Road/Air/EPZ/Local), BL/AWB Number, Vessel Name, ETD/ETA Dates, Per-item Quantities, COO/Phytosanitary Dates',
    ],
    '09-5-finance-amount' => [
        'title' => 'Step 11: Finance - Shipment Amount',
        'desc'  => 'Record the financial details for each shipment, including invoice amounts, freight charges, insurance, and other costs. This step works per-shipment.',
        'fields'=> 'Invoice Amount, Freight, Insurance, Other Charges, Remarks',
    ],
    '10-commercial-docs' => [
        'title' => 'Step 12a: Original Documents (Sea Route)',
        'desc'  => 'For sea shipments, process the original shipping documents received from the bank, including Bill of Lading, commercial invoice, and packing list.',
        'fields'=> 'Document Receipt Date, BL Number, Document Status, Comments',
    ],
    '10-commercial-endorsed-docs' => [
        'title' => 'Step 12b: Endorsed Documents (Non-Sea Route)',
        'desc'  => 'For non-sea shipments (road, air, EPZ, local warehouse), process endorsed shipping documents.',
        'fields'=> 'Document Receipt Date, AWB/Transport Number, Endorsement Status, Comments',
    ],
    '11-logistics-cnf' => [
        'title' => 'Step 13: C&F Agent (Sea Only)',
        'desc'  => 'Coordinate with the C&F (Clearing and Forwarding) agent for customs clearance and port handling of sea shipments.',
        'fields'=> 'C&F Agent Name, Assignment Date, Customs Declaration, Port Handling Status',
    ],
    '12-logistics-coordination' => [
        'title' => 'Step 14: Logistics Coordination (Sea Only)',
        'desc'  => 'Manage port operations including demurrage tracking, container management, and customs coordination for sea shipments.',
        'fields'=> 'Port Demurrage Amount, Container Demurrage Amount, Coordination Status, Remarks',
    ],
    '13-logistics-truck-loading' => [
        'title' => 'Step 17: Truck Loading',
        'desc'  => 'Arrange and record truck loading details for transporting goods from the port/warehouse to the final destination. This step is skipped for local purchases.',
        'fields'=> 'Transport Agency, Number of Trucks, Assessment Date, Delivery Date, Loading Details',
    ],
    '14-bond-department' => [
        'title' => 'Step 15: Bond Department Clearance',
        'desc'  => 'Process the final bond clearance for the shipment. For import POs, select the bond type (IM4/IM7/BTMA). For local purchases, only the "Vat Chalan" option is available.',
        'fields'=> 'Bond Type (IM4/IM7/BTMA or Vat Chalan for local), Clearance Remarks, Processing Date',
    ],
    '15-finance-btma' => [
        'title' => 'Step 16: Finance - BTMA',
        'desc'  => 'Process BTMA (Bangladesh Textile Mills Association) related financial documentation. This step is skipped for local purchases.',
        'fields'=> 'BTMA Reference, Processing Date, Financial Details, Remarks',
    ],
    '16-store-receiving' => [
        'title' => 'Step 18: Store/Warehouse Receiving',
        'desc'  => 'Confirm physical receipt of goods. This marks the completion of the workflow for the shipment.',
        'fields'=> 'Receiving Date, Quantity Received, Condition Notes, Storage Location, Remarks',
    ],
    'local-purchase-chalan' => [
        'title' => 'Local Purchase: VAT Chalan Entry',
        'desc'  => 'Create VAT Chalans for local purchases. Select items from the bond item list and specify quantities. Each chalan records the supplier, chalan number, date, and line items with HS codes for bond tracking. Submitted chalans are reviewed by the Bond Department.',
        'fields'=> 'Chalan Number, Chalan Date, Supplier Name, Bond Items with Quantities, HS Code (auto-filled), Remarks',
    ],
    'local-purchase-bond' => [
        'title' => 'Local Purchase: VAT Chalan Bond Review',
        'desc'  => 'The Bond Department reviews submitted VAT Chalans for local purchases. Each chalan item can be approved or rejected. Approved items trigger automatic raw material quantity deduction using HS code matching. The overall chalan status updates once all items are reviewed.',
        'fields'=> 'Chalan Item Approval/Rejection, Raw Material Deduction (auto by HS code), Bond Status, Review Remarks',
    ],
];

// ── Screenshot catalog ──────────────────────────────────────────
$allScreenshots = [
    'dashboard'                     => ['dashboard.png'],
    'dashboard-2'                   => ['dashboard-2.png'],
    '01-requisition'                => ['01-requisition.png'],
    '02-purchase-pi-po'             => ['02-purchase-pi-po.png', '02-purchase-pi-po-2.png'],
    '2.5-bond-processing'           => ['2.5-bond-processing.png', '2.5-bond-processing-2.png'],
    '03-commercial-bank-submission' => ['03-commercial-bank-submission.png', '03-commercial-bank-submission-2.png'],
    '04-purchase-buyer-feedback'    => ['04-purchase-buyer-feedback.png'],
    '05-commercial-feedback'        => ['05-commercial-feedback.png'],
    '06-finance-clearing'           => ['06-finance-clearing.png'],
    '07-commercial-transmitted-lc'  => ['07-commercial-transmitted-lc.png'],
    '08-purchase-lc-to-supplier'    => ['08-purchase-lc-to-supplier.png'],
    '09-shipment'                   => ['09-shipment.png', '09-shipment-2.png'],
    '09-5-finance-amount'           => ['09-5-finance-amount.png'],
    '10-commercial-docs'            => ['10-commercial-docs.png'],
    '10-commercial-endorsed-docs'   => ['10-commercial-endorsed-docs.png'],
    '11-logistics-cnf'              => ['11-logistics-cnf.png'],
    '12-logistics-coordination'     => ['12-logistics-coordination.png'],
    '13-logistics-truck-loading'    => ['13-logistics-truck-loading.png'],
    '14-bond-department'            => ['14-bond-department.png'],
    '15-finance-btma'               => ['15-finance-btma.png'],
    '16-store-receiving'            => ['16-store-receiving.png'],
    'local-purchase-chalan'         => ['local-purchase-chalan.png'],
    'local-purchase-bond'           => ['local-purchase-bond.png'],
];

// Screenshot captions
$screenshotCaptions = [
    'dashboard.png'                       => 'Dashboard - Active Orders Overview',
    'dashboard-2.png'                     => 'Dashboard - Scrolled (Status & Progress)',
    '01-requisition.png'                  => 'Step 1: Requisition (CSV Upload)',
    '02-purchase-pi-po.png'               => 'Step 2: Purchase PI/PO Entry',
    '02-purchase-pi-po-2.png'             => 'Step 2: Purchase PI/PO (Scrolled - Items & Details)',
    '2.5-bond-processing.png'             => 'Step 3: Bond Processing',
    '2.5-bond-processing-2.png'           => 'Step 3: Bond Processing (Scrolled - Items)',
    '03-commercial-bank-submission.png'   => 'Step 4: Bank Submission',
    '03-commercial-bank-submission-2.png' => 'Step 4: Bank Submission (Scrolled)',
    '04-purchase-buyer-feedback.png'      => 'Step 5: Buyer Feedback',
    '05-commercial-feedback.png'          => 'Step 6: Feedback Submission',
    '06-finance-clearing.png'             => 'Step 7: Clearing Payment',
    '07-commercial-transmitted-lc.png'    => 'Step 8: Transmitted LC',
    '08-purchase-lc-to-supplier.png'      => 'Step 9: LC to Supplier',
    '09-shipment.png'                     => 'Step 10: Shipment Details',
    '09-shipment-2.png'                   => 'Step 10: Shipment (Scrolled - Items)',
    '09-5-finance-amount.png'             => 'Step 11: Finance Amount',
    '10-commercial-docs.png'              => 'Step 12a: Original Documents (Sea)',
    '10-commercial-endorsed-docs.png'     => 'Step 12b: Endorsed Documents (Non-Sea)',
    '11-logistics-cnf.png'                => 'Step 13: C&F Agent',
    '12-logistics-coordination.png'       => 'Step 14: Logistics Coordination',
    '13-logistics-truck-loading.png'      => 'Step 17: Truck Loading',
    '14-bond-department.png'              => 'Step 15: Bond Clearance',
    '15-finance-btma.png'                 => 'Step 16: Finance BTMA',
    '16-store-receiving.png'              => 'Step 18: Store Receiving',
    'local-purchase-chalan.png'           => 'Local Purchase: VAT Chalan Entry',
    'local-purchase-bond.png'            => 'Local Purchase: VAT Chalan Bond Review',
];

// ── XML Helpers ─────────────────────────────────────────────────
function esc($t) { return htmlspecialchars($t, ENT_XML1, 'UTF-8'); }

function imgSize($path, $maxWidthInches = 6.2) {
    $info = getimagesize($path);
    if (!$info) return [5905500, 3937000];
    $w = $info[0]; $h = $info[1];
    $emuW = (int)($maxWidthInches * 914400);
    $scale = $emuW / $w;
    $emuH = (int)($h * $scale);
    return [$emuW, $emuH];
}

function heading1($text) {
    return '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr>'
         . '<w:r><w:rPr><w:b/><w:sz w:val="48"/><w:color w:val="1a5276"/></w:rPr>'
         . '<w:t>' . esc($text) . '</w:t></w:r></w:p>';
}

function heading2($text) {
    return '<w:p><w:pPr><w:pStyle w:val="Heading2"/></w:pPr>'
         . '<w:r><w:rPr><w:b/><w:sz w:val="36"/><w:color w:val="2e86c1"/></w:rPr>'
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

function pageBreak() {
    return '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
}

function hrLine() {
    return '<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="cccccc"/></w:pBdr><w:spacing w:after="200"/></w:pPr></w:p>';
}

$GLOBALS['_imgCounter'] = 1;
function imgBlock($rId, $w, $h, $caption) {
    $id = $GLOBALS['_imgCounter']++;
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
    $xml .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="200"/></w:pPr>'
          . '<w:r><w:rPr><w:i/><w:sz w:val="20"/><w:color w:val="555555"/></w:rPr>'
          . '<w:t>' . esc($caption) . '</w:t></w:r></w:p>';
    return $xml;
}

// ── DOCX packaging helpers ──────────────────────────────────────
function buildDocx($filePath, $bodyXml, $imageFiles, $ssDir) {
    if (file_exists($filePath)) unlink($filePath);

    $zip = new ZipArchive();
    if ($zip->open($filePath, ZipArchive::CREATE) !== true) {
        echo "  ERROR: Cannot create $filePath\n";
        return;
    }

    // Collect images with rIds
    $images = [];
    $rId = 10;
    foreach ($imageFiles as $file) {
        $path = $ssDir . '/' . $file;
        if (!file_exists($path)) continue;
        $images[] = ['rId' => 'rId' . $rId, 'file' => $file, 'path' => $path];
        $rId++;
    }

    // document.xml
    $docXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
  xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
  xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
<w:body>' . $bodyXml . '
<w:sectPr>
  <w:pgSz w:w="12240" w:h="15840"/>
  <w:pgMar w:top="1080" w:right="1080" w:bottom="1080" w:left="1080" w:header="720" w:footer="720" w:gutter="0"/>
</w:sectPr>
</w:body></w:document>';
    $zip->addFromString('word/document.xml', $docXml);

    // styles.xml
    $zip->addFromString('word/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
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
  <w:style w:type="paragraph" w:styleId="ListParagraph">
    <w:name w:val="List Paragraph"/>
    <w:pPr><w:ind w:left="720"/></w:pPr>
    <w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:sz w:val="22"/></w:rPr>
  </w:style>
</w:styles>');

    // numbering.xml
    $zip->addFromString('word/numbering.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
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
</w:numbering>');

    // Add images
    foreach ($images as $img) {
        $zip->addFile($img['path'], 'word/media/' . $img['file']);
    }

    // word/_rels/document.xml.rels
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>';
    foreach ($images as $img) {
        $rels .= "\n" . '  <Relationship Id="' . $img['rId'] . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/' . $img['file'] . '"/>';
    }
    $rels .= "\n</Relationships>";
    $zip->addFromString('word/_rels/document.xml.rels', $rels);

    // _rels/.rels
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>');

    // [Content_Types].xml
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Default Extension="png" ContentType="image/png"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
  <Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>
  <Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>
</Types>');

    $zip->close();
    return count($images);
}

// ── Generate each role document ─────────────────────────────────
foreach ($roles as $roleKey => $role) {
    $GLOBALS['_imgCounter'] = 1; // reset per document

    // Collect all image files needed for this role
    $neededImages = [];
    // Always include dashboard
    $neededImages[] = 'dashboard.png';
    if (file_exists($ssDir . '/dashboard-2.png')) $neededImages[] = 'dashboard-2.png';

    foreach ($role['steps'] as $stepKey) {
        if (isset($allScreenshots[$stepKey])) {
            foreach ($allScreenshots[$stepKey] as $f) {
                if (file_exists($ssDir . '/' . $f)) $neededImages[] = $f;
            }
        }
    }
    $neededImages = array_unique($neededImages);

    // Build rId map: filename => rId
    $rIdMap = [];
    $rId = 10;
    foreach ($neededImages as $f) {
        $rIdMap[$f] = 'rId' . $rId;
        $rId++;
    }

    // ── Build body XML ──────────────────────────────────────────
    $body = '';

    // Title page
    $body .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="3000"/></w:pPr>'
           . '<w:r><w:rPr><w:b/><w:sz w:val="64"/><w:color w:val="1a5276"/></w:rPr>'
           . '<w:t>Import Order Tracking</w:t></w:r></w:p>';
    $body .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="200"/></w:pPr>'
           . '<w:r><w:rPr><w:b/><w:sz w:val="40"/><w:color w:val="2e86c1"/></w:rPr>'
           . '<w:t>' . esc($role['name']) . ' Guide</w:t></w:r></w:p>';
    $body .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="400"/></w:pPr>'
           . '<w:r><w:rPr><w:sz w:val="24"/><w:color w:val="888888"/></w:rPr>'
           . '<w:t>Generated: ' . date('F j, Y') . '</w:t></w:r></w:p>';
    $body .= pageBreak();

    // Role overview
    $body .= heading1('Your Role: ' . $role['name']);
    $body .= para($role['desc']);
    $body .= para('');
    $body .= para('Your Workflow Steps:', true);
    foreach ($role['steps'] as $sk) {
        if (isset($stepMeta[$sk])) {
            $body .= bullet($stepMeta[$sk]['title']);
        }
    }
    $body .= pageBreak();

    // Dashboard section
    $body .= heading1('Dashboard');
    $body .= para('The Dashboard shows all purchase orders with their current status. Use it to find orders that need your attention and track progress.');
    $body .= para('');
    $body .= bullet('Filter by status: Active, Completed, or All');
    $body .= bullet('Search by PO number, supplier, or description');
    $body .= bullet('Click any row to navigate to the step page');
    $body .= bullet('Color-coded badges show current step and progress');
    $body .= para('');

    // Dashboard screenshots
    foreach (['dashboard.png', 'dashboard-2.png'] as $df) {
        if (isset($rIdMap[$df])) {
            $path = $ssDir . '/' . $df;
            list($w, $h) = imgSize($path);
            $cap = $screenshotCaptions[$df] ?? 'Dashboard';
            $body .= imgBlock($rIdMap[$df], $w, $h, $cap);
        }
    }
    $body .= pageBreak();

    // Step-by-step sections
    $body .= heading1('Your Steps - Detailed Guide');
    $stepNum = 1;
    foreach ($role['steps'] as $stepKey) {
        if (!isset($stepMeta[$stepKey])) continue;
        $sm = $stepMeta[$stepKey];

        $body .= heading2($stepNum . '. ' . $sm['title']);
        $body .= para($sm['desc']);
        $body .= para('');
        $body .= para('Key Fields:', true, false, 20);
        // Split fields by comma and show as bullets
        $fields = array_map('trim', explode(',', $sm['fields']));
        foreach ($fields as $f) {
            $body .= bullet($f);
        }
        $body .= para('');

        // Screenshots for this step
        if (isset($allScreenshots[$stepKey])) {
            foreach ($allScreenshots[$stepKey] as $imgFile) {
                if (isset($rIdMap[$imgFile])) {
                    $path = $ssDir . '/' . $imgFile;
                    list($w, $h) = imgSize($path);
                    $cap = $screenshotCaptions[$imgFile] ?? $sm['title'];
                    $body .= imgBlock($rIdMap[$imgFile], $w, $h, $cap);
                }
            }
        }

        $body .= hrLine();
        $stepNum++;
    }

    // Workflow context
    $body .= pageBreak();
    $body .= heading1('Overall Workflow Context');
    $body .= para('Understanding where your steps fit in the complete workflow:');
    $body .= para('');
    $body .= para('Import - Sea Route:', true);
    $body .= para('1.Req > 2.PO > 3.Bond Processing > 4.Commercial > 5.Buyer Feedback > 6.Commercial Feedback > 7.Finance Clearing > 8.Transmitted LC > 9.LC to Supplier > 10.Shipment > 11.Finance Amount > 12a.Original Docs > 13.C&F > 14.Coordination > 15.Bond Clearance > 16.Finance BTMA > 17.Truck Loading > 18.Store Receiving', false, false, 20);
    $body .= para('');
    $body .= para('Import - Non-Sea Route:', true);
    $body .= para('1.Req > 2.PO > 3.Bond Processing > 4.Commercial > 5.Buyer Feedback > 6.Commercial Feedback > 7.Finance Clearing > 8.Transmitted LC > 9.LC to Supplier > 10.Shipment > 11.Finance Amount > 12b.Endorsed Docs > 15.Bond Clearance > 16.Finance BTMA > 17.Truck Loading > 18.Store Receiving', false, false, 20);
    $body .= para('');
    $body .= para('Local Purchase Route:', true);
    $body .= para('2.PO > 4.Commercial > 5.Buyer Feedback > 6.Commercial Feedback > 7.Finance Clearing > 8.Transmitted LC > 9.LC to Supplier > 15.Bond Clearance (Vat Chalan) > 18.Store Receiving', false, false, 20);

    $body .= para('');
    $body .= hrLine();
    $body .= para('End of ' . $role['name'] . ' Guide', true);
    $body .= para('Generated on ' . date('F j, Y'));

    // Build the docx
    $fileName = 'Guide_' . preg_replace('/[^a-zA-Z0-9]+/', '_', $role['name']) . '.docx';
    $filePath = $outDir . '/' . $fileName;
    $imgCount = buildDocx($filePath, $body, $neededImages, $ssDir);
    $size = file_exists($filePath) ? round(filesize($filePath) / 1024) : 0;
    echo "Generated: $fileName ({$size} KB, {$imgCount} images)\n";
}

echo "\nAll done! Files saved in: docs/\n";

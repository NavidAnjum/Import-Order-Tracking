$ErrorActionPreference = 'Stop'

$outPath = Join-Path $PSScriptRoot 'Import_Order_Tracking_Requisition_PO_Import_Guide.docx'
$tmpRoot = Join-Path $PSScriptRoot '_tmp_import_order_docx'

if (Test-Path $tmpRoot) {
    Remove-Item -LiteralPath $tmpRoot -Recurse -Force
}

New-Item -ItemType Directory -Path $tmpRoot | Out-Null
New-Item -ItemType Directory -Path (Join-Path $tmpRoot '_rels') | Out-Null
New-Item -ItemType Directory -Path (Join-Path $tmpRoot 'word') | Out-Null
New-Item -ItemType Directory -Path (Join-Path $tmpRoot 'word\_rels') | Out-Null
New-Item -ItemType Directory -Path (Join-Path $tmpRoot 'word\media') | Out-Null
New-Item -ItemType Directory -Path (Join-Path $tmpRoot 'docProps') | Out-Null

function Escape-Xml([string]$text) {
    return [System.Security.SecurityElement]::Escape($text)
}

function Para([string]$text, [string]$style = 'Normal') {
    $safe = Escape-Xml $text
    if ($style -eq 'Title') {
        return "<w:p><w:pPr><w:pStyle w:val=`"Title`"/></w:pPr><w:r><w:t>$safe</w:t></w:r></w:p>"
    }
    if ($style -eq 'Heading1') {
        return "<w:p><w:pPr><w:pStyle w:val=`"Heading1`"/></w:pPr><w:r><w:t>$safe</w:t></w:r></w:p>"
    }
    if ($style -eq 'Heading2') {
        return "<w:p><w:pPr><w:pStyle w:val=`"Heading2`"/></w:pPr><w:r><w:t>$safe</w:t></w:r></w:p>"
    }
    if ($style -eq 'Bullet') {
        return "<w:p><w:pPr><w:pStyle w:val=`"ListParagraph`"/><w:numPr><w:ilvl w:val=`"0`"/><w:numId w:val=`"1`"/></w:numPr></w:pPr><w:r><w:t>$safe</w:t></w:r></w:p>"
    }
    return "<w:p><w:r><w:t xml:space=`"preserve`">$safe</w:t></w:r></w:p>"
}

function Table([string[]]$headers, [string[][]]$rows) {
    $xml = '<w:tbl><w:tblPr><w:tblStyle w:val="TableGrid"/><w:tblW w:w="0" w:type="auto"/><w:tblBorders><w:top w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:left w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:right w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:insideH w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:insideV w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/></w:tblBorders></w:tblPr>'
    $xml += '<w:tr>'
    foreach ($h in $headers) {
        $xml += '<w:tc><w:tcPr><w:shd w:fill="D9EAF7"/></w:tcPr>' + (Para $h) + '</w:tc>'
    }
    $xml += '</w:tr>'
    foreach ($row in $rows) {
        $xml += '<w:tr>'
        foreach ($cell in $row) {
            $xml += '<w:tc>' + (Para $cell) + '</w:tc>'
        }
        $xml += '</w:tr>'
    }
    $xml += '</w:tbl>'
    return $xml
}

function ImageBlock([string]$relId, [int]$docPrId, [string]$name, [string]$caption, [double]$widthInches, [double]$heightInches) {
    $cx = [int64]($widthInches * 914400)
    $cy = [int64]($heightInches * 914400)
    $safeName = Escape-Xml $name
    $imageXml = @"
<w:p>
  <w:r>
    <w:drawing>
      <wp:inline distT="0" distB="0" distL="0" distR="0" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">
        <wp:extent cx="$cx" cy="$cy"/>
        <wp:effectExtent l="0" t="0" r="0" b="0"/>
        <wp:docPr id="$docPrId" name="$safeName"/>
        <wp:cNvGraphicFramePr>
          <a:graphicFrameLocks xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" noChangeAspect="1"/>
        </wp:cNvGraphicFramePr>
        <a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
          <a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">
            <pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">
              <pic:nvPicPr>
                <pic:cNvPr id="$docPrId" name="$safeName"/>
                <pic:cNvPicPr/>
              </pic:nvPicPr>
              <pic:blipFill>
                <a:blip r:embed="$relId" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/>
                <a:stretch><a:fillRect/></a:stretch>
              </pic:blipFill>
              <pic:spPr>
                <a:xfrm>
                  <a:off x="0" y="0"/>
                  <a:ext cx="$cx" cy="$cy"/>
                </a:xfrm>
                <a:prstGeom prst="rect"><a:avLst/></a:prstGeom>
              </pic:spPr>
            </pic:pic>
          </a:graphicData>
        </a:graphic>
      </wp:inline>
    </w:drawing>
  </w:r>
</w:p>
"@
    return $imageXml + (Para $caption)
}

$body = ''
$body += Para 'Import Order Tracking System' 'Title'
$body += Para 'Requisition and PO Import User Guide'
$body += Para 'Prepared for Talha Group'
$body += Para 'Date: 30 June 2026'

$body += Para 'Purpose' 'Heading1'
$body += Para 'This document explains the updated workflow for requisition upload, duplicate requisition numbers across different org/unit, and PO CSV/TSV import in Step 2 Purchase PI/PO.'

$body += Para 'Summary of Recent Changes' 'Heading1'
$body += Para 'Step 1 now supports the same requisition number for different org/unit, such as 1234 for NTTML and 1234 for ZZAL.' 'Bullet'
$body += Para 'Step 1 search now shows all matching requisitions on the left side instead of only opening the first matching requisition.' 'Bullet'
$body += Para 'Step 2 allows PO CSV/TSV import after selecting one or multiple requisitions.' 'Bullet'
$body += Para 'PO import matches rows by item code and fills order quantity, unit price, PO number, supplier, and currency when available.' 'Bullet'
$body += Para 'HS Code is mandatory for Bond items and optional for No Bond items.' 'Bullet'

$body += Para 'Step 1: Requisition Upload' 'Heading1'
$body += Para 'Use Step 1 only for requisition files. Oracle-style requisition TSV files must start with Requesting Org and contain columns through Contract Num. Example: 1234.tsv belongs in Step 1 because it starts with Requesting Org and uses Location as the unit.'
$body += ImageBlock 'rId3' 1 'step-1-requisition-upload.png' 'Figure 1: Step 1 requisition upload and requisition list screen.' 6.4 3.6
$body += Table @('Action', 'Expected Result') @(
    @('Upload valid requisition TSV/CSV', 'Creates or updates requisition header and item rows.'),
    @('Upload req no 1234 for NTTML when 1234 already exists for ZZAL', 'Creates a separate 1234 record for NTTML.'),
    @('Search 1234 in Step 1', 'Shows both 1234 | NTTML and 1234 | ZZAL on the left list.'),
    @('Click one record from the left list', 'Shows only that org/unit version in the right detail panel.')
)

$body += Para 'Step 2: Purchase PI/PO' 'Heading1'
$body += Para 'Use Step 2 to create or update PO information from selected requisitions. A user can select one requisition or multiple requisitions before importing the PO file.'
$body += ImageBlock 'rId4' 2 'step-2-purchase-pi-po.png' 'Figure 2: Step 2 Purchase PI/PO screen for requisition selection and item entry.' 6.4 3.6
$body += Para 'When a requisition number exists in multiple units, the page asks the user to choose the correct org/unit before loading the items.' 'Bullet'
$body += Para 'After requisitions are selected, the item table appears and the user can either fill quantities manually or import a PO CSV/TSV file.' 'Bullet'
$body += Para 'Manual entry still works the same as before.' 'Bullet'

$body += Para 'PO CSV/TSV Import Rules' 'Heading2'
$body += ImageBlock 'rId5' 3 'step-2-purchase-pi-po-import.png' 'Figure 3: Step 2 item table where imported PO data is reviewed before saving.' 6.4 3.6
$body += Table @('Field', 'Behavior') @(
    @('Item Code', 'Used as the matching key between PO file rows and selected requisition items.'),
    @('Quantity', 'Fills Order Qty for matched item rows.'),
    @('Price', 'Fills Unit Price for matched item rows.'),
    @('Amount', 'Used to calculate price if price is blank but amount and quantity are available.'),
    @('Number / PO Number', 'Can fill PO Number.'),
    @('Supplier', 'Can fill Supplier Name.'),
    @('Currency', 'Can fill Currency when the currency exists in the Step 2 dropdown.')
)

$body += Para 'Important Matching Note' 'Heading2'
$body += Para 'If the PO import shows only 1 matched item and many unmatched item codes, it means only one item code in the PO file exists in the selected requisition item list. This is not a file upload error; it means the selected requisition(s) do not contain the other item codes.'

$body += Para 'Bond and No Bond HS Code Rule' 'Heading1'
$body += Table @('PO Type', 'HS Code Requirement') @(
    @('Bond', 'HS Code is mandatory for every selected item. The system blocks save if any selected Bond item has no HS code.'),
    @('No Bond', 'HS Code is optional. Imported No Bond PO items can be saved without HS code.')
)

$body += Para 'Live Database Migration' 'Heading1'
$body += Para 'The live database migration was run successfully. The old unique req_no-only index was dropped and a new unique key was added using req_no plus division_name. This allows the same requisition number to exist separately for different units.'
$body += Para 'Migration output confirmed:' 'Heading2'
$body += Para 'Dropped old unique req_no index.'
$body += Para 'Added unique req_no + division_name index.'
$body += Para 'Backfilled current requisitions to NTTML.'
$body += Para 'Backfilled admin users to NTTML and Store/Warehouse users to ZUAL.'
$body += Para 'Requisitions NTTML: 107'
$body += Para 'Requisitions ZZAL: 26'

$body += Para 'Testing Checklist' 'Heading1'
$body += Para 'Open Step 1 and search 1234. Both NTTML and ZZAL records should appear in the left list.' 'Bullet'
$body += Para 'Open Step 2, select requisition 1234 for NTTML, then add another requisition if needed.' 'Bullet'
$body += Para 'Import the PO CSV/TSV file and review matched item count before saving.' 'Bullet'
$body += Para 'For Bond PO, select HS code for every selected item before saving.' 'Bullet'
$body += Para 'For No Bond PO, HS code can be left blank.' 'Bullet'

$documentXml = @"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    $body
    <w:sectPr>
      <w:pgSz w:w="12240" w:h="15840"/>
      <w:pgMar w:top="1440" w:right="1080" w:bottom="1440" w:left="1080" w:header="720" w:footer="720" w:gutter="0"/>
    </w:sectPr>
  </w:body>
</w:document>
"@

$stylesXml = @"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:style w:type="paragraph" w:default="1" w:styleId="Normal">
    <w:name w:val="Normal"/>
    <w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:sz w:val="22"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Title">
    <w:name w:val="Title"/>
    <w:basedOn w:val="Normal"/>
    <w:rPr><w:b/><w:sz w:val="40"/><w:color w:val="1F4E79"/></w:rPr>
    <w:pPr><w:spacing w:after="180"/></w:pPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading1">
    <w:name w:val="heading 1"/>
    <w:basedOn w:val="Normal"/>
    <w:rPr><w:b/><w:sz w:val="30"/><w:color w:val="1F4E79"/></w:rPr>
    <w:pPr><w:spacing w:before="300" w:after="120"/></w:pPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading2">
    <w:name w:val="heading 2"/>
    <w:basedOn w:val="Normal"/>
    <w:rPr><w:b/><w:sz w:val="26"/><w:color w:val="2F5597"/></w:rPr>
    <w:pPr><w:spacing w:before="220" w:after="100"/></w:pPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="ListParagraph">
    <w:name w:val="List Paragraph"/>
    <w:basedOn w:val="Normal"/>
    <w:pPr><w:ind w:left="720"/></w:pPr>
  </w:style>
  <w:style w:type="table" w:styleId="TableGrid">
    <w:name w:val="Table Grid"/>
    <w:tblPr><w:tblBorders><w:top w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:left w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:right w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:insideH w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/><w:insideV w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/></w:tblBorders></w:tblPr>
  </w:style>
</w:styles>
"@

$numberingXml = @"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:abstractNum w:abstractNumId="0">
    <w:lvl w:ilvl="0">
      <w:start w:val="1"/>
      <w:numFmt w:val="bullet"/>
      <w:lvlText w:val="•"/>
      <w:lvlJc w:val="left"/>
      <w:pPr><w:ind w:left="720" w:hanging="360"/></w:pPr>
    </w:lvl>
  </w:abstractNum>
  <w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>
</w:numbering>
"@

$contentTypesXml = @"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Default Extension="png" ContentType="image/png"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
  <Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>
  <Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>
  <Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>
  <Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>
</Types>
"@

$relsXml = @"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>
</Relationships>
"@

$docRelsXml = @"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/01-requisition.png"/>
  <Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/02-purchase-pi-po.png"/>
  <Relationship Id="rId5" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/02-purchase-pi-po-2.png"/>
</Relationships>
"@

$coreXml = @"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
  <dc:title>Import Order Tracking Requisition and PO Import Guide</dc:title>
  <dc:creator>Codex</dc:creator>
  <cp:lastModifiedBy>Codex</cp:lastModifiedBy>
  <dcterms:created xsi:type="dcterms:W3CDTF">2026-06-30T00:00:00Z</dcterms:created>
  <dcterms:modified xsi:type="dcterms:W3CDTF">2026-06-30T00:00:00Z</dcterms:modified>
</cp:coreProperties>
"@

$appXml = @"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">
  <Application>Codex</Application>
</Properties>
"@

Set-Content -LiteralPath (Join-Path $tmpRoot '[Content_Types].xml') -Value $contentTypesXml -Encoding UTF8
Set-Content -LiteralPath (Join-Path $tmpRoot '_rels\.rels') -Value $relsXml -Encoding UTF8
Set-Content -LiteralPath (Join-Path $tmpRoot 'word\document.xml') -Value $documentXml -Encoding UTF8
Set-Content -LiteralPath (Join-Path $tmpRoot 'word\styles.xml') -Value $stylesXml -Encoding UTF8
Set-Content -LiteralPath (Join-Path $tmpRoot 'word\numbering.xml') -Value $numberingXml -Encoding UTF8
Set-Content -LiteralPath (Join-Path $tmpRoot 'word\_rels\document.xml.rels') -Value $docRelsXml -Encoding UTF8
Set-Content -LiteralPath (Join-Path $tmpRoot 'docProps\core.xml') -Value $coreXml -Encoding UTF8
Set-Content -LiteralPath (Join-Path $tmpRoot 'docProps\app.xml') -Value $appXml -Encoding UTF8

$images = @(
    '01-requisition.png',
    '02-purchase-pi-po.png',
    '02-purchase-pi-po-2.png'
)
foreach ($image in $images) {
    $source = Join-Path $PSScriptRoot "screenshots\$image"
    if (!(Test-Path $source)) {
        throw "Missing screenshot: $source"
    }
    Copy-Item -LiteralPath $source -Destination (Join-Path $tmpRoot "word\media\$image") -Force
}

if (Test-Path $outPath) {
    try {
        Remove-Item -LiteralPath $outPath -Force
    } catch {
        $outPath = Join-Path $PSScriptRoot 'Import_Order_Tracking_Requisition_PO_Import_Guide_Updated.docx'
        if (Test-Path $outPath) {
            Remove-Item -LiteralPath $outPath -Force
        }
    }
}

Add-Type -AssemblyName System.IO.Compression.FileSystem
[System.IO.Compression.ZipFile]::CreateFromDirectory($tmpRoot, $outPath)
Remove-Item -LiteralPath $tmpRoot -Recurse -Force

Write-Output $outPath

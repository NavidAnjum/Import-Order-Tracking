<?php
/**
 * Step 3: Bond Department Processing
 * Review POs, check quotas, update raw materials
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$user = getCurrentUser();
$message = '';
$messageType = '';

function tableExists($conn, $table) {
    $safe = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '$safe'");
    return $res && $res->num_rows > 0;
}

function columnExists($conn, $table, $column) {
    if (!tableExists($conn, $table)) {
        return false;
    }
    $safeTable = $conn->real_escape_string($table);
    $safeCol = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `$safeTable` LIKE '$safeCol'");
    return $res && $res->num_rows > 0;
}

$hasMaterialHsCodes = tableExists($conn, 'material_hs_codes');
$hasMasterItems = tableExists($conn, 'master_items');
$hasRawMaterials = tableExists($conn, 'raw_materials');
$hasPoBondType = columnExists($conn, 'purchase_orders', 'bond_type');
$hasPoBondStatus = columnExists($conn, 'purchase_orders', 'bond_status');
$hasPoBondRemarks = columnExists($conn, 'purchase_orders', 'bond_remarks');
$hasPoBondApprovalDate = columnExists($conn, 'purchase_orders', 'bond_approval_date');
$hasPoIm7Option = columnExists($conn, 'purchase_orders', 'im7_option');
$hasPoItemsMatchedRmId = columnExists($conn, 'po_items', 'matched_rm_id');
$hasPoItemsHsCode = columnExists($conn, 'po_items', 'hs_code');
$hasPoItemsBondUnitName = columnExists($conn, 'po_items', 'bond_unit_name');
$hasBondTransactions = tableExists($conn, 'bond_transactions');
$hasPoItemsReqId = columnExists($conn, 'po_items', 'requisition_id');

// Helper: find matching raw material for a PO item
// $rmHsCodeMap: array of rm_id => [hs_code1, hs_code2, ...] from material_hs_codes table
function normalizeHsCode($value) {
    return preg_replace('/[^0-9]/', '', trim((string)$value));
}

function splitHsCodes($value) {
    $value = trim((string)$value);
    if ($value === '') return [];

    $parts = preg_split('/\s*(?:,|&|;|\r\n|\r|\n)\s*/', $value);
    $codes = [];
    foreach ($parts as $part) {
        $norm = normalizeHsCode($part);
        if ($norm !== '') $codes[] = $norm;
    }
    return array_values(array_unique($codes));
}

function hsCodesMatch($itemCode, $bondCode) {
    $itemCode = normalizeHsCode($itemCode);
    $bondCode = normalizeHsCode($bondCode);

    if ($itemCode === '' || $bondCode === '') return false;
    if ($itemCode === $bondCode) return true;
    if (strlen($bondCode) >= 4 && strpos($itemCode, $bondCode) === 0) return true;
    if (strlen($itemCode) >= 4 && strpos($bondCode, $itemCode) === 0) return true;
    return strlen($itemCode) >= 4 && strlen($bondCode) >= 4 && substr($itemCode, 0, 4) === substr($bondCode, 0, 4);
}

function normalizeBondUnitCode($value) {
    $value = strtoupper(trim((string)$value));
    if ($value === '') {
        return '';
    }

    $compact = preg_replace('/[^A-Z0-9]+/', '', $value);
    if ($compact === '') {
        return '';
    }

    $aliases = [
        'NOMANTERRYTOWELMILLSLIMITED' => 'NTTML',
        'NOMANTERRYTOWELMILLSLTD' => 'NTTML',
        'NOMANTERRYTOWELMILLSLIMITED' => 'NTTML',
        'NOMANTERRYTOWELMILLSLTD' => 'NTTML',
        'TALHAFABRICSLIMITED' => 'TFL',
        'ZABERZUBAIRACCESSORIESLIMITED' => 'ZZAL',
        'ZABERZUBAIRACCESSORIESLTD' => 'ZZAL',
        'NOMANFABRICSLIMITED1' => 'NFL-1',
        'NOMANFABRICSLIMITED2' => 'NFL-2',
        'NICESPINNINGLIMITED' => 'NSL',
        'NICESYNTHETICYARNMILLSLTD' => 'NSYML',
        'MARIUMTEXTILEMILLSLTD' => 'MTML',
        'ARTEXTFABRICSLIMITED' => 'AFL',
        'ARTEXKNITLTD' => 'AKL',
        'GULSHANCORPORATEOFFICE' => 'GCO',
        'GULSHANHEADOFFICE' => 'GHO',
        'SUFIAFABRICSLIMITED1' => 'SFL-1',
        'SUFIAFABRICSLIMITED2' => 'SFL-2',
        'SUFIAFABRICSLIMITED3' => 'SFL-3',
        'ZABERZUBAIRACCESSORIESLIMITED' => 'ZZAL',
    ];

    if (isset($aliases[$compact])) {
        return $aliases[$compact];
    }

    $measurementUnits = [
        'KG', 'KGS', 'KILOGRAM', 'KILOGRAMS',
        'G', 'GRAM', 'GRAMS',
        'TON', 'TONS', 'MT', 'MTON', 'METRICTON',
        'L', 'LT', 'LTR', 'LITRE', 'LITER', 'LITERS',
        'PCS', 'PC', 'PIECE', 'PIECES', 'DOZEN',
        'M', 'METER', 'METRE', 'METERS', 'METRES',
        'SQM', 'M2', 'CM', 'MM',
    ];
    if (in_array($compact, $measurementUnits, true)) {
        return '';
    }

    return $compact;
}

function normalizeLookupKey($value) {
    $value = strtoupper(trim((string)$value));
    if ($value === '') {
        return '';
    }

    return preg_replace('/[^A-Z0-9]+/', '', $value);
}

function buildBondPoRequisitionContext($conn, $poId, $hasPoItemsReqId = false) {
    $context = [
        'reqs' => [],
        'item_code_index' => [],
        'item_name_index' => [],
    ];

    $poId = intval($poId);
    if ($poId <= 0) {
        return $context;
    }

    $reqIds = [];

    $poReqRes = $conn->query("SELECT requisition_id FROM purchase_orders WHERE id = $poId LIMIT 1");
    if ($poReqRes && $poReq = $poReqRes->fetch_assoc()) {
        $primaryReqId = intval($poReq['requisition_id'] ?? 0);
        if ($primaryReqId > 0) {
            $reqIds[$primaryReqId] = true;
        }
    }

    $linkedReqRes = $conn->query("
        SELECT DISTINCT rd.requisition_id
        FROM po_items pi
        INNER JOIN requisition_details rd ON rd.id = pi.requisition_detail_id
        WHERE pi.po_id = $poId
          AND rd.requisition_id IS NOT NULL
    ");
    if ($linkedReqRes) {
        while ($row = $linkedReqRes->fetch_assoc()) {
            $rid = intval($row['requisition_id'] ?? 0);
            if ($rid > 0) {
                $reqIds[$rid] = true;
            }
        }
    }

    if (empty($reqIds)) {
        return $context;
    }

    $reqIdList = implode(',', array_map('intval', array_keys($reqIds)));
    $detailRes = $conn->query("
        SELECT r.id AS req_id, r.req_no, r.department, r.division_name,
               rd.id AS detail_id, rd.item_code, rd.item_name
        FROM requisitions r
        LEFT JOIN requisition_details rd ON rd.requisition_id = r.id
        WHERE r.id IN ($reqIdList)
        ORDER BY r.id ASC, rd.id ASC
    ");

    if (!$detailRes) {
        return $context;
    }

    while ($row = $detailRes->fetch_assoc()) {
        $reqId = intval($row['req_id'] ?? 0);
        if ($reqId <= 0) {
            continue;
        }

        if (!isset($context['reqs'][$reqId])) {
            $context['reqs'][$reqId] = [
                'req_no' => trim((string)($row['req_no'] ?? '')),
                'department' => trim((string)($row['department'] ?? '')),
                'division_name' => trim((string)($row['division_name'] ?? '')),
                'org_unit' => normalizeBondUnitCode($row['division_name'] ?? ''),
            ];
        }

        $codeKey = normalizeLookupKey($row['item_code'] ?? '');
        if ($codeKey !== '') {
            $context['item_code_index'][$codeKey][$reqId] = true;
        }

        $nameKey = normalizeLookupKey($row['item_name'] ?? '');
        if ($nameKey !== '') {
            $context['item_name_index'][$nameKey][$reqId] = true;
        }
    }

    return $context;
}

function resolveBondItemOrgContext($item, $poContext = []) {
    $savedUnit = normalizeBondUnitCode($item['bond_unit_name'] ?? '');
    if ($savedUnit !== '') {
        return [
            'unit' => $savedUnit,
            'status' => 'resolved',
            'message' => '',
        ];
    }

    $directReqUnit = normalizeBondUnitCode($item['item_req_division_name'] ?? '');
    if ($directReqUnit !== '') {
        return [
            'unit' => $directReqUnit,
            'status' => 'resolved',
            'message' => '',
        ];
    }

    $itemReqId = intval($item['item_requisition_id'] ?? 0);
    if ($itemReqId > 0 && isset($poContext['reqs'][$itemReqId])) {
        $unit = normalizeBondUnitCode($poContext['reqs'][$itemReqId]['division_name'] ?? '');
        if ($unit !== '') {
            return [
                'unit' => $unit,
                'status' => 'resolved',
                'message' => '',
            ];
        }
    }

    $candidateReqIds = [];
    $itemCodeKey = normalizeLookupKey($item['item_code'] ?? '');
    $itemNameKey = normalizeLookupKey($item['item_name'] ?? '');

    if ($itemCodeKey !== '' && !empty($poContext['item_code_index'][$itemCodeKey])) {
        $candidateReqIds = array_keys($poContext['item_code_index'][$itemCodeKey]);
    } elseif ($itemNameKey !== '' && !empty($poContext['item_name_index'][$itemNameKey])) {
        $candidateReqIds = array_keys($poContext['item_name_index'][$itemNameKey]);
    }

    $candidateReqIds = array_values(array_unique(array_map('intval', $candidateReqIds)));
    if (empty($candidateReqIds)) {
        return [
            'unit' => '',
            'status' => 'missing',
            'message' => 'Unable to determine org unit from requisition. Please ask Purchase to update the org for this item.',
        ];
    }

    $unitMap = [];
    $reqLabels = [];
    foreach ($candidateReqIds as $reqId) {
        $info = $poContext['reqs'][$reqId] ?? null;
        if (!$info) {
            continue;
        }

        $unit = normalizeBondUnitCode($info['division_name'] ?? '');
        $reqNo = trim((string)($info['req_no'] ?? ''));
        $reqLabels[] = $reqNo !== '' ? $reqNo : ('Req ' . $reqId);

        if ($unit !== '') {
            $unitMap[$unit] = $unit;
        }
    }

    if (count($unitMap) === 1) {
        return [
            'unit' => array_values($unitMap)[0],
            'status' => 'resolved',
            'message' => '',
        ];
    }

    if (count($unitMap) > 1) {
        return [
            'unit' => '',
            'status' => 'ambiguous',
            'message' => 'Item exists in multiple requisitions (' . implode(', ', array_unique($reqLabels)) . ') with different org units (' . implode(', ', array_values($unitMap)) . '). Please ask Purchase to update the org for this item.',
        ];
    }

    return [
        'unit' => '',
        'status' => 'missing',
        'message' => 'Unable to determine org unit from requisition. Please ask Purchase to update the org for this item.',
    ];
}

function getRawMaterialById($rawMats, $rmId) {
    $targetId = intval($rmId);
    if ($targetId <= 0) return null;
    foreach ($rawMats as $rm) {
        if (intval($rm['id'] ?? 0) === $targetId) {
            return $rm;
        }
    }
    return null;
}

function getBondOrgUnit($item) {
    $orgStatus = trim((string)($item['bond_org_status'] ?? ''));
    if (in_array($orgStatus, ['ambiguous', 'missing'], true)) {
        return '';
    }

    $resolvedUnit = normalizeBondUnitCode($item['resolved_bond_unit_name'] ?? '');
    if ($resolvedUnit !== '') {
        return $resolvedUnit;
    }

    $bondUnit = normalizeBondUnitCode($item['bond_unit_name'] ?? '');
    if ($bondUnit !== '') {
        return $bondUnit;
    }

    $poDepartment = normalizeBondUnitCode($item['po_department'] ?? '');
    if ($poDepartment !== '') {
        return $poDepartment;
    }

    $fallback = normalizeBondUnitCode($item['req_unit_name'] ?? '');
    if ($fallback !== '') {
        return $fallback;
    }

    return normalizeBondUnitCode($item['uom'] ?? '');
}

function hasExplicitBondOrgUnit($item) {
    return normalizeBondUnitCode($item['resolved_bond_unit_name'] ?? ($item['bond_unit_name'] ?? '')) !== '';
}

function normalizeBondReferenceDate($value) {
    $value = trim((string)$value);
    if ($value === '') {
        return date('Y-m-d');
    }

    $ts = strtotime($value);
    return $ts ? date('Y-m-d', $ts) : date('Y-m-d');
}

function getPoBondReferenceDate($poOrDate) {
    if (is_array($poOrDate)) {
        $poDate = trim((string)($poOrDate['po_date'] ?? ''));
        if ($poDate !== '') {
            return normalizeBondReferenceDate($poDate);
        }

        $bondApprovalDate = trim((string)($poOrDate['bond_approval_date'] ?? ''));
        if ($bondApprovalDate !== '') {
            return normalizeBondReferenceDate($bondApprovalDate);
        }

        return normalizeBondReferenceDate(date('Y-m-d'));
    }

    return normalizeBondReferenceDate($poOrDate);
}

function isRawMaterialActiveForDate($rm, $referenceDate) {
    $referenceDate = normalizeBondReferenceDate($referenceDate);
    $startDate = !empty($rm['prappota_start_date']) ? date('Y-m-d', strtotime($rm['prappota_start_date'])) : '';
    $expiryDate = !empty($rm['prappota_expiry_date']) ? date('Y-m-d', strtotime($rm['prappota_expiry_date'])) : '';

    if ($startDate !== '' && $referenceDate < $startDate) {
        return false;
    }
    if ($expiryDate !== '' && $referenceDate > $expiryDate) {
        return false;
    }

    return true;
}

function getRawMaterialDateStatus($rm, $referenceDate) {
    $referenceDate = normalizeBondReferenceDate($referenceDate);
    $startDate = !empty($rm['prappota_start_date']) ? date('Y-m-d', strtotime($rm['prappota_start_date'])) : '';
    $expiryDate = !empty($rm['prappota_expiry_date']) ? date('Y-m-d', strtotime($rm['prappota_expiry_date'])) : '';

    if ($startDate !== '' && $referenceDate < $startDate) {
        return 'not_started';
    }
    if ($expiryDate !== '' && $referenceDate > $expiryDate) {
        return 'expired';
    }

    return 'active';
}

function explainBondMatchFailure($item, $rawMats, $rmHsCodeMap = [], $referenceDate = null) {
    $referenceDate = normalizeBondReferenceDate($referenceDate ?? date('Y-m-d'));
    $orgStatus = trim((string)($item['bond_org_status'] ?? ''));
    if ($orgStatus === 'ambiguous') {
        return trim((string)($item['bond_org_message'] ?? '')) ?: 'Bond org unit is ambiguous.';
    }
    if ($orgStatus === 'missing') {
        return trim((string)($item['bond_org_message'] ?? '')) ?: 'Bond org unit is missing.';
    }

    $itemHsCode = trim($item['hs_code'] ?? '');
    $itemUnit = strtolower(getBondOrgUnit($item));
    $itemHsCodes = splitHsCodes($itemHsCode);

    if (empty($itemHsCodes)) {
        return 'No HS code on PO item.';
    }

    $dateMatched = [];
    foreach ($rawMats as $rm) {
        $hsCodes = $rmHsCodeMap[$rm['id']] ?? [];
        foreach ($hsCodes as $hsCode) {
            foreach (splitHsCodes($hsCode) as $bondHsNorm) {
                foreach ($itemHsCodes as $itemHsNorm) {
                    if (hsCodesMatch($itemHsNorm, $bondHsNorm)) {
                        $dateMatched[] = $rm;
                        break 3;
                    }
                }
            }
        }
    }

    if (empty($dateMatched)) {
        return 'No Bond Master HS code match.';
    }

    $unitScopedMatches = $dateMatched;
    if ($itemUnit !== '') {
        $matchedByUnit = [];
        foreach ($dateMatched as $rm) {
            if (normalizeBondUnitCode($rm['unit_name'] ?? '') === strtoupper($itemUnit)) {
                $matchedByUnit[] = $rm;
            }
        }
        if (!empty($matchedByUnit)) {
            $unitScopedMatches = $matchedByUnit;
        }
    }

    $activeCandidates = [];
    foreach ($unitScopedMatches as $rm) {
        if (isRawMaterialActiveForDate($rm, $referenceDate)) {
            $activeCandidates[] = $rm;
        }
    }

    if (empty($activeCandidates)) {
        $allExpired = true;
        foreach ($unitScopedMatches as $rm) {
            if (getRawMaterialDateStatus($rm, $referenceDate) !== 'expired') {
                $allExpired = false;
                break;
            }
        }
        if ($allExpired) {
            return 'Bond date expired.';
        }
        return 'Bond validity date not active.';
    }

    if ($itemUnit !== '') {
        foreach ($activeCandidates as $rm) {
            if (normalizeBondUnitCode($rm['unit_name'] ?? '') === strtoupper($itemUnit)) {
                return 'No issue';
            }
        }
        return 'No Match';
    }

    return 'No active bond match.';
}

function formatBondApprovalItemLabel($item) {
    $itemName = trim((string)($item['item_name'] ?? ''));
    $orderedQty = floatval($item['ordered_qty'] ?? 0);
    $unit = trim((string)($item['uom'] ?? ''));

    $label = $itemName !== '' ? $itemName : trim((string)($item['item_code'] ?? ''));
    if ($orderedQty > 0 || $unit !== '') {
        $label .= ' (' . number_format($orderedQty, 2);
        if ($unit !== '') {
            $label .= ' ' . $unit;
        }
        $label .= ')';
    }

    return $label;
}

function summarizeBondApprovalIssues($issueGroups) {
    $messages = [];

    if (!empty($issueGroups['expired'])) {
        $messages[] = 'Bond Entitlement expired for: ' . implode('; ', $issueGroups['expired']) . '. Please update the Bond entitlement validity date range.';
    }
    if (!empty($issueGroups['not_active'])) {
        $messages[] = 'Bond Entitlement is not active yet for: ' . implode('; ', $issueGroups['not_active']) . '. Please check the Bond Master start date.';
    }
    if (!empty($issueGroups['no_hs'])) {
        $messages[] = 'No Bond Master HS code match found for: ' . implode('; ', $issueGroups['no_hs']) . '. Please check the HS code in Bond Master.';
    }
    if (!empty($issueGroups['org_ambiguous'])) {
        $messages[] = 'Bond org unit is ambiguous for: ' . implode('; ', $issueGroups['org_ambiguous']) . '. Please ask Purchase to confirm the correct unit and update the org for these items.';
    }
    if (!empty($issueGroups['org_missing'])) {
        $messages[] = 'Bond org unit is missing for: ' . implode('; ', $issueGroups['org_missing']) . '. Please ask Purchase to update the org for these items.';
    }
    if (!empty($issueGroups['unit_mismatch'])) {
        $messages[] = 'Bond Master org unit mismatch found for: ' . implode('; ', $issueGroups['unit_mismatch']) . '. Please check the org unit mapping in Bond Master.';
    }
    if (!empty($issueGroups['no_match'])) {
        $messages[] = 'No active Bond Master match found for: ' . implode('; ', $issueGroups['no_match']) . '. Please check HS code, unit, and bond validity date range in Bond Master.';
    }
    if (!empty($issueGroups['insufficient'])) {
        $messages[] = 'Insufficient Bond Entitlement balance for: ' . implode('; ', $issueGroups['insufficient']) . '. Please increase quota or choose a different IM7 option.';
    }

    return implode(' ', $messages);
}

function findMatchingRM($item, $rawMats, $rmHsCodeMap = [], $referenceDate = null) {
    $itemHsCode = trim($item['hs_code'] ?? '');
    $orgStatus = trim((string)($item['bond_org_status'] ?? ''));
    if (in_array($orgStatus, ['ambiguous', 'missing'], true)) {
        return null;
    }

    $itemUnit = strtolower(getBondOrgUnit($item));
    $itemHsCodes = splitHsCodes($itemHsCode);
    $referenceDate = normalizeBondReferenceDate($referenceDate ?? date('Y-m-d'));

    // Try HS code matching against each raw material group's HS codes
    if (!empty($itemHsCodes)) {
        $hsMatches = [];
        foreach ($rawMats as $rm) {
            $hsCodes = $rmHsCodeMap[$rm['id']] ?? [];
            foreach ($hsCodes as $hsCode) {
                foreach (splitHsCodes($hsCode) as $bondHsNorm) {
                    foreach ($itemHsCodes as $itemHsNorm) {
                        if (hsCodesMatch($itemHsNorm, $bondHsNorm)) {
                            $hsMatches[] = $rm;
                            break 3;
                        }
                    }
                }
            }
        }

        if (!empty($hsMatches)) {
            $activeMatches = [];
            foreach ($hsMatches as $rm) {
                if (isRawMaterialActiveForDate($rm, $referenceDate)) {
                    $activeMatches[] = $rm;
                }
            }

            if ($itemUnit !== '') {
                foreach ($activeMatches as $rm) {
                    if (normalizeBondUnitCode($rm['unit_name'] ?? '') === strtoupper($itemUnit)) {
                        return $rm;
                    }
                }
                return null;
            }

            return $activeMatches[0] ?? null;
        }
    }

    return null;
}

function resolveMatchedRM($item, $rawMats, $rmHsCodeMap = [], $referenceDate = null) {
    $referenceDate = normalizeBondReferenceDate($referenceDate ?? date('Y-m-d'));
    $manualMatch = getRawMaterialById($rawMats, $item['matched_rm_id'] ?? 0);
    if ($manualMatch && isRawMaterialActiveForDate($manualMatch, $referenceDate)) {
        return $manualMatch;
    }

    return findMatchingRM($item, $rawMats, $rmHsCodeMap, $referenceDate);
}

// Build HS code map and master items lookup (used in approval + display)
$_rmHsCodeMap = [];
if ($hasMaterialHsCodes) {
    $_hsRes = $conn->query("SELECT material_id, hs_code FROM material_hs_codes");
    if ($_hsRes) { while ($_r = $_hsRes->fetch_assoc()) { $_rmHsCodeMap[intval($_r['material_id'])][] = $_r['hs_code']; } }
}

$_masterItemsMap = [];
if ($hasMasterItems) {
    $_miRes = $conn->query("SELECT item_code, hs_code FROM master_items WHERE hs_code IS NOT NULL AND hs_code != ''");
    if ($_miRes) { while ($_r = $_miRes->fetch_assoc()) { $_masterItemsMap[$_r['item_code']] = $_r['hs_code']; } }
}

// Build flat list of all HS codes with their RM description for dropdown
$_allHsCodes = [];
if ($hasMaterialHsCodes && $hasRawMaterials) {
    $_hsListRes = $conn->query("SELECT mhc.hs_code, rm.description FROM material_hs_codes mhc JOIN raw_materials rm ON rm.id = mhc.material_id ORDER BY mhc.hs_code");
    if ($_hsListRes) { while ($_r = $_hsListRes->fetch_assoc()) { $_allHsCodes[] = $_r; } }
}

// Handle quota update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_quota'])) {
    $material_id = intval($_POST['material_id'] ?? 0);
    $new_quota = floatval($_POST['new_quota'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');
    
    if (!$hasRawMaterials) {
        $message = 'Raw materials table is not available on this database schema yet.';
        $messageType = 'error';
    } elseif ($material_id > 0 && $new_quota >= 0) {
        $stmt = $conn->prepare("UPDATE raw_materials SET remaining_balance = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("di", $new_quota, $material_id);
        
        if ($stmt->execute()) {
            $message = 'Quota updated successfully!';
            $messageType = 'success';
        } else {
            $message = 'Error updating quota: ' . $stmt->error;
            $messageType = 'error';
        }
        $stmt->close();
    }
}

// Handle bond approval
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_bond'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $bond_status = trim($_POST['bond_status'] ?? '');
    $bond_remarks = trim($_POST['bond_remarks'] ?? '');
    $bond_approval_date = !empty($_POST['bond_approval_date']) ? $_POST['bond_approval_date'] : date('Y-m-d');
    $import_type = trim($_POST['import_type'] ?? '');
    $im7_option = trim($_POST['im7_option'] ?? '');

    // Clear im7_option if not IM7
    if ($import_type != 'im7') $im7_option = '';

    // Check previous status to prevent double deduction
    $prevBondStatus = null;
    if ($po_id > 0 && $hasPoBondStatus) {
        $prevCheck = $conn->query("SELECT bond_status FROM purchase_orders WHERE id = $po_id");
        if ($prevCheck && $prevRow = $prevCheck->fetch_assoc()) {
            $prevBondStatus = $prevRow['bond_status'];
        }
    }

    if ($po_id > 0) {
        $poReferenceDate = normalizeBondReferenceDate(date('Y-m-d'));
        $poDateRes = $conn->query("SELECT po_date, bond_approval_date FROM purchase_orders WHERE id = $po_id LIMIT 1");
        if ($poDateRes && $poDateRow = $poDateRes->fetch_assoc()) {
            $poReferenceDate = getPoBondReferenceDate($poDateRow);
        }

        $reqJoinExpr = $hasPoItemsReqId ? "COALESCE(rd.requisition_id, pi.requisition_id)" : "rd.requisition_id";
        $approvalIssues = [
            'expired' => [],
            'not_active' => [],
            'no_hs' => [],
            'org_ambiguous' => [],
            'org_missing' => [],
            'unit_mismatch' => [],
            'no_match' => [],
            'insufficient' => [],
        ];
        $bondPoContext = buildBondPoRequisitionContext($conn, $po_id, $hasPoItemsReqId);
        if ($bond_status == 'approved' && $prevBondStatus != 'approved' && $hasRawMaterials) {
            $rmAllForValidation = [];
            $rmValidationResult = $conn->query("SELECT id, description, remaining_balance, unit_name, prappota_start_date, prappota_expiry_date FROM raw_materials");
            if ($rmValidationResult) {
                while ($rm = $rmValidationResult->fetch_assoc()) {
                    $rmAllForValidation[] = $rm;
                }
            }

            $itemColsForValidation = "pi.id, pi.item_code, pi.item_name, pi.uom, pi.ordered_qty,
                rd.requisition_id AS item_requisition_id,
                r.req_no AS item_req_no,
                r.department AS item_req_department,
                r.division_name AS item_req_division_name,
                COALESCE(NULLIF(TRIM(pi.bond_unit_name), ''), NULLIF(TRIM(rd.supplier_site), ''), NULLIF(TRIM(r.division_name), ''), 'NTTML') AS req_unit_name,
                COALESCE(NULLIF(TRIM(r.department), ''), NULLIF(TRIM(r.division_name), ''), 'NTTML') AS po_department";
            if ($hasPoItemsMatchedRmId) $itemColsForValidation .= ", matched_rm_id";
            if ($hasPoItemsHsCode) $itemColsForValidation .= ", hs_code";
            $validationItemsResult = $conn->query("
                SELECT $itemColsForValidation
                FROM po_items pi
                LEFT JOIN requisition_details rd ON rd.id = pi.requisition_detail_id
                LEFT JOIN requisitions r ON r.id = $reqJoinExpr
                WHERE pi.po_id = $po_id
            ");
            if ($validationItemsResult) {
                while ($item = $validationItemsResult->fetch_assoc()) {
                    if (empty($item['hs_code']) && !empty($item['item_code']) && isset($_masterItemsMap[$item['item_code']])) {
                        $item['hs_code'] = $_masterItemsMap[$item['item_code']];
                    }
                    $orgResolution = resolveBondItemOrgContext($item, $bondPoContext);
                    $item['resolved_bond_unit_name'] = $orgResolution['unit'] ?? '';
                    $item['bond_org_status'] = $orgResolution['status'] ?? '';
                    $item['bond_org_message'] = $orgResolution['message'] ?? '';

                    $matched = resolveMatchedRM($item, $rmAllForValidation, $_rmHsCodeMap, $poReferenceDate);
                    if (!$matched) {
                        $failureReason = explainBondMatchFailure($item, $rmAllForValidation, $_rmHsCodeMap, $poReferenceDate);
                        $label = formatBondApprovalItemLabel($item);
                        if ($failureReason === 'Bond date expired.') {
                            $approvalIssues['expired'][] = $label;
                        } elseif ($failureReason === 'Bond validity date not active.') {
                            $approvalIssues['not_active'][] = $label;
                        } elseif ($failureReason === 'No Bond Master HS code match.') {
                            $approvalIssues['no_hs'][] = $label;
                        } elseif (($item['bond_org_status'] ?? '') === 'ambiguous') {
                            $approvalIssues['org_ambiguous'][] = $label;
                        } elseif (($item['bond_org_status'] ?? '') === 'missing') {
                            $approvalIssues['org_missing'][] = $label;
                        } elseif ($failureReason === 'No Match') {
                            $approvalIssues['unit_mismatch'][] = $label;
                        } else {
                            $approvalIssues['no_match'][] = $label;
                        }
                        continue;
                    }

                    if ($import_type === 'im7' && $im7_option === 'current_entitlement') {
                        $orderedQty = floatval($item['ordered_qty'] ?? 0);
                        $remainingBalance = floatval($matched['remaining_balance'] ?? 0);
                        $unit = trim((string)($item['uom'] ?? ''));
                        if ($orderedQty > $remainingBalance) {
                            $approvalIssues['insufficient'][] = formatBondApprovalItemLabel($item)
                                . ' (required: ' . number_format($orderedQty, 2) . ($unit !== '' ? ' ' . $unit : '')
                                . ', available: ' . number_format($remainingBalance, 2) . ($unit !== '' ? ' ' . $unit : '') . ')';
                        }
                    }
                }
            }
        }

        $hasApprovalIssues = false;
        foreach ($approvalIssues as $group) {
            if (!empty($group)) {
                $hasApprovalIssues = true;
                break;
            }
        }

        if ($hasApprovalIssues) {
            $message = 'Bond approval blocked. ' . summarizeBondApprovalIssues($approvalIssues);
            $messageType = 'error';
        } else {
        // Update with import_type and IM7 option
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            import_type = ?, im7_option = ?, bond_status = ?, bond_remarks = ?, bond_approval_date = ?,
            status = CASE WHEN ? = 'approved' THEN 'bond_approved' ELSE 'bond_rejected' END,
            updated_at = NOW() WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("ssssssi", $import_type, $im7_option, $bond_status, $bond_remarks, $bond_approval_date, $bond_status, $po_id);
        }
        
        if ($stmt && $stmt->execute()) {
            // Deduct from raw materials if newly approved (prevent double deduction)
            if ($bond_status == 'approved' && $prevBondStatus != 'approved' && $hasRawMaterials) {
                // Load all raw materials for matching
                $rmAll = [];
                $rmResult = $conn->query("SELECT id, description, remaining_balance, unit_name, prappota_start_date, prappota_expiry_date FROM raw_materials");
                if ($rmResult) { while ($rm = $rmResult->fetch_assoc()) { $rmAll[] = $rm; } }

                $poReqId = null;
                $poNoForLog = '';
                $poInfoResult = $conn->query("SELECT requisition_id, po_no FROM purchase_orders WHERE id = $po_id");
                if ($poInfoResult && $poInfo = $poInfoResult->fetch_assoc()) {
                    $poReqId = !empty($poInfo['requisition_id']) ? intval($poInfo['requisition_id']) : null;
                    $poNoForLog = $poInfo['po_no'] ?? '';
                }

            $itemCols = "pi.id, pi.item_code, pi.item_name, pi.uom, pi.ordered_qty,
                    rd.requisition_id AS item_requisition_id,
                    r.req_no AS item_req_no,
                    r.department AS item_req_department,
                    r.division_name AS item_req_division_name,
                    COALESCE(NULLIF(TRIM(pi.bond_unit_name), ''), NULLIF(TRIM(rd.supplier_site), ''), NULLIF(TRIM(r.division_name), ''), 'NTTML') AS req_unit_name,
                    COALESCE(NULLIF(TRIM(r.department), ''), NULLIF(TRIM(r.division_name), ''), 'NTTML') AS po_department";
                if ($hasPoItemsMatchedRmId) $itemCols .= ", matched_rm_id";
                if ($hasPoItemsHsCode) $itemCols .= ", hs_code";
                $itemsResult = $conn->query("
                    SELECT $itemCols
                    FROM po_items pi
                    LEFT JOIN requisition_details rd ON rd.id = pi.requisition_detail_id
                    LEFT JOIN requisitions r ON r.id = $reqJoinExpr
                    WHERE pi.po_id = $po_id
                ");
                while ($item = $itemsResult->fetch_assoc()) {
                    $qty = floatval($item['ordered_qty']);
                    // Prefer the HS code selected on this PO item, then fall back to master_items.
                    if (empty($item['hs_code']) && !empty($item['item_code']) && isset($_masterItemsMap[$item['item_code']])) {
                        $item['hs_code'] = $_masterItemsMap[$item['item_code']];
                    }
                    $orgResolution = resolveBondItemOrgContext($item, $bondPoContext);
                    $item['resolved_bond_unit_name'] = $orgResolution['unit'] ?? '';
                    $item['bond_org_status'] = $orgResolution['status'] ?? '';
                    $item['bond_org_message'] = $orgResolution['message'] ?? '';
                    $matched = resolveMatchedRM($item, $rmAll, $_rmHsCodeMap, $poReferenceDate);
                    if ($matched && $qty > 0) {
                        $balanceBefore = floatval($matched['remaining_balance']);
                        $newBalance = max(0, $balanceBefore - $qty);
                        $stmtD = $conn->prepare("UPDATE raw_materials SET remaining_balance = ?, updated_at = NOW() WHERE id = ?");
                        $stmtD->bind_param("di", $newBalance, $matched['id']);
                        $stmtD->execute();
                        $stmtD->close();

                        if ($hasPoItemsMatchedRmId && empty($item['matched_rm_id'])) {
                            $stmtM = $conn->prepare("UPDATE po_items SET matched_rm_id = ? WHERE id = ?");
                            if ($stmtM) {
                                $stmtM->bind_param("ii", $matched['id'], $item['id']);
                                $stmtM->execute();
                                $stmtM->close();
                            }
                        }

                        if ($hasBondTransactions) {
                            $notes = "Auto deducted on bond approval for PO {$poNoForLog}; item {$item['item_code']}; HS " . ($item['hs_code'] ?? '');
                            $stmtT = $conn->prepare("INSERT INTO bond_transactions (material_id, requisition_id, transaction_type, quantity, balance_before, balance_after, notes, created_by) VALUES (?, ?, 'deduction', ?, ?, ?, ?, ?)");
                            if ($stmtT) {
                                $createdBy = intval($user['id'] ?? 0);
                                $stmtT->bind_param("iidddsi", $matched['id'], $poReqId, $qty, $balanceBefore, $newBalance, $notes, $createdBy);
                                $stmtT->execute();
                                $stmtT->close();
                            }
                        }

                        // Update local array so subsequent items see updated balance
                        foreach ($rmAll as &$r) {
                            if ($r['id'] == $matched['id']) { $r['remaining_balance'] = $newBalance; break; }
                        }
                        unset($r);
                    }
                }
            }
            
            $message = 'Bond ' . ($bond_status == 'approved' ? 'approved' : 'rejected') . ' successfully!';
            $messageType = 'success';
        } else {
            $message = 'Error: ' . ($stmt ? $stmt->error : $conn->error);
            $messageType = 'error';
        }
        if ($stmt) {
            $stmt->close();
        }
        }
    }
}



// Handle redirect message
if (isset($_GET['msg']) && $_GET['msg'] === 'linked') {
    $message = 'Raw material linked successfully!';
    $messageType = 'success';
}

// Get selected PO
$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedPO = null;
$poItems = [];

if ($selectedPoId > 0) {
    $bondTypeFilter = $hasPoBondType ? "AND (po.bond_type IS NULL OR po.bond_type != 'no_bond')" : "";
    $reqJoinExpr = $hasPoItemsReqId ? "COALESCE(rd.requisition_id, pi.requisition_id)" : "rd.requisition_id";
    $poResult = $conn->query("
        SELECT po.*, r.req_no, r.department, r.buyer
        FROM purchase_orders po
        LEFT JOIN requisitions r ON po.requisition_id = r.id
        WHERE po.id = $selectedPoId
        $bondTypeFilter
    ");
    if ($poResult && $poResult->num_rows > 0) {
        $selectedPO = $poResult->fetch_assoc();
    }
    $bondPoContext = buildBondPoRequisitionContext($conn, $selectedPoId, $hasPoItemsReqId);
    
    $itemsResult = $conn->query("
        SELECT pi.*,
               rd.requisition_id AS item_requisition_id,
               r.req_no AS item_req_no,
               r.department AS item_req_department,
               r.division_name AS item_req_division_name,
               COALESCE(NULLIF(TRIM(pi.bond_unit_name), ''), NULLIF(TRIM(rd.supplier_site), ''), NULLIF(TRIM(r.division_name), ''), 'NTTML') AS req_unit_name,
               COALESCE(NULLIF(TRIM(r.department), ''), NULLIF(TRIM(r.division_name), ''), 'NTTML') AS po_department
        FROM po_items pi
        LEFT JOIN requisition_details rd ON rd.id = pi.requisition_detail_id
        LEFT JOIN requisitions r ON r.id = $reqJoinExpr
        WHERE pi.po_id = $selectedPoId
    ");
    if ($itemsResult) {
        while ($item = $itemsResult->fetch_assoc()) {
            $orgResolution = resolveBondItemOrgContext($item, $bondPoContext);
            $item['resolved_bond_unit_name'] = $orgResolution['unit'] ?? '';
            $item['bond_org_status'] = $orgResolution['status'] ?? '';
            $item['bond_org_message'] = $orgResolution['message'] ?? '';
            $poItems[] = $item;
        }
    }
}

$bondReferenceDate = getPoBondReferenceDate($selectedPO ?? []);

// Get all pending POs for bond review
$pendingPOs = [];
$pendingBondStatusFilter = $hasPoBondStatus ? "AND (po.bond_status IS NULL OR po.bond_status = 'pending')" : "";
$pendingBondTypeFilter = $hasPoBondType ? "AND (po.bond_type IS NULL OR po.bond_type != 'no_bond')" : "";
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, 
           COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    WHERE po.date_sent_to_bond IS NOT NULL
    $pendingBondStatusFilter
    AND (po.import_type IS NULL OR po.import_type != 'local')
    $pendingBondTypeFilter
    GROUP BY po.id
    ORDER BY po.date_sent_to_bond DESC
");
if ($pendingResult) {
    while ($row = $pendingResult->fetch_assoc()) {
        $pendingPOs[] = $row;
    }
}

// Get all raw materials for quota management
$rawMaterials = [];
if ($hasRawMaterials) {
    if ($hasMaterialHsCodes) {
        $rmResult = $conn->query("
            SELECT rm.*, GROUP_CONCAT(mhc.hs_code SEPARATOR ', ') AS hs_codes
            FROM raw_materials rm
            LEFT JOIN material_hs_codes mhc ON rm.id = mhc.material_id
            GROUP BY rm.id
            ORDER BY rm.description
        ");
    } else {
        $rmResult = $conn->query("SELECT *, NULL AS hs_codes FROM raw_materials ORDER BY description");
    }
    if ($rmResult) {
        while ($rm = $rmResult->fetch_assoc()) {
            $rawMaterials[] = $rm;
        }
    }
}
// Build label→id map for JS lookup
$rmLabelMap = [];
foreach ($rawMaterials as $rm) {
    $label = $rm['description'] . ' (' . number_format($rm['remaining_balance'], 0) . ')';
    $rmLabelMap[$label] = intval($rm['id']);
}

$conn->close();
?>

<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; }
    .success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
    .error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
    
    .tabs { display: flex; gap: 5px; margin-bottom: 20px; border-bottom: 2px solid #ddd; padding-bottom: 10px; }
    .tab-btn { padding: 12px 25px; border: none; background: #f8f9fa; cursor: pointer; border-radius: 5px 5px 0 0; font-size: 14px; font-weight: 600; }
    .tab-btn.active { background: #3498db; color: white; }
    .tab-btn:hover:not(.active) { background: #e9ecef; }
    .tab-content { display: none; }
    .tab-content.active { display: block; }
    
    .form-section { background: #f8f9fa; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
    .form-section h3 { margin-top: 0; color: #2c3e50; border-bottom: 2px solid #3498db; padding-bottom: 10px; }
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #34495e; font-size: 13px; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
    
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-size: 14px; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-danger { background: #e74c3c; color: white; }
    .btn-primary { background: #3498db; color: white; }
    .btn:hover { opacity: 0.9; }
    
    /* PO Cards */
    .po-card { 
        background: white; border: 2px solid #ddd; border-radius: 8px; 
        padding: 15px; margin-bottom: 15px; cursor: pointer; transition: all 0.2s;
    }
    .po-card:hover { border-color: #3498db; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
    .po-card-header h4 { margin: 0; color: #2c3e50; }
    .po-card-body { font-size: 13px; color: #7f8c8d; }
    .po-card-body p { margin: 5px 0; }
    
    /* Import Type Badges */
    .badge { padding: 5px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; }
    .badge-im4 { background: #3498db; color: white; }
    .badge-im7 { background: #9b59b6; color: white; }
    .badge-btma { background: #f39c12; color: white; }
    .badge-local { background: #27ae60; color: white; }
    
    /* Items Table */
    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 15px; }
    .items-table th { background: #2c3e50; color: white; padding: 12px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; }
    .items-table tr:nth-child(even) { background: #f9f9f9; }
    .bond-layout { display: grid; grid-template-columns: minmax(280px, 350px) minmax(0, 1fr); gap: 20px; align-items: start; }
    .bond-layout > div { min-width: 0; }
    .bond-table-wrap { width: 100%; max-width: 100%; overflow-x: auto; overflow-y: hidden; border: 1px solid #d8e2ec; border-radius: 8px; margin-top: 12px; }
    .bond-items-table { width: 100%; min-width: 900px; table-layout: fixed; margin-top: 0; }
    .bond-items-table th { vertical-align: middle; white-space: nowrap; }
    .bond-items-table td { vertical-align: top; background: #fff; overflow-wrap: anywhere; word-break: break-word; }
    .bond-items-table tbody tr.has-issue td { background: #fff5f5; }
    .bond-items-table .bond-col-code { width: 13%; }
    .bond-items-table .bond-col-name { width: 21%; }
    .bond-items-table .bond-col-hs { width: 10%; }
    .bond-items-table .bond-col-qty { width: 10%; }
    .bond-items-table .bond-col-balance { width: 13%; background: #9b59b6; }
    .bond-items-table .bond-col-status { width: 10%; text-align: center; background: #9b59b6; }
    .bond-code { display: block; white-space: normal; word-break: break-word; line-height: 1.5; font-size: 11px; color: #26384a; }
    .bond-name { font-weight: 600; color: #24384f; line-height: 1.35; }
    .bond-match { display: block; margin-top: 6px; color: #8e44ad; font-size: 11px; line-height: 1.35; }
    .bond-help { display: block; margin-top: 6px; color: #c0392b; font-size: 11px; line-height: 1.35; }
    .bond-number { text-align: right; font-weight: 600; white-space: nowrap; }
    .bond-unit { display: block; margin-top: 3px; color: #607080; font-size: 11px; font-weight: 500; }
    .bond-balance-cell { background: #f6edfb !important; }
    .bond-status { display: inline-flex; align-items: center; justify-content: center; width: 100%; max-width: 86px; min-width: 0; padding: 5px 8px; border-radius: 999px; font-size: 12px; font-weight: 700; box-sizing: border-box; }
    .bond-status.ok { background: #e8f8ef; color: #1f8f53; }
    .bond-status.insufficient { background: #fde8ec; color: #d9304f; }
    .bond-status.missing { background: #fff4db; color: #9a6700; }
    .bond-total-row td { background: #2c3e50 !important; color: white; border-color: #2c3e50; }
    
    /* PO Details */
    .po-details { background: white; border: 2px solid #3498db; border-radius: 8px; padding: 20px; }
    .po-details h3 { margin-top: 0; color: #2c3e50; }
    .detail-row { display: flex; gap: 30px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { display: block; font-size: 11px; color: #7f8c8d; text-transform: uppercase; }
    .detail-item span { font-size: 15px; font-weight: 600; color: #2c3e50; }
    
    /* Import Type Info Box */
    .import-info { padding: 15px; border-radius: 8px; margin: 15px 0; }
    .import-info.im4 { background: #e8f4fd; border-left: 4px solid #3498db; }
    .import-info.im7 { background: #f3e8fd; border-left: 4px solid #9b59b6; }
    .import-info.btma { background: #fef5e7; border-left: 4px solid #f39c12; }
    .import-info.local { background: #e8fdf0; border-left: 4px solid #27ae60; }
    .import-info h4 { margin: 0 0 10px 0; }
    .import-info p { margin: 5px 0; font-size: 13px; }
    
    /* Quota Table */
    .quota-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .quota-table th { background: #9b59b6; color: white; padding: 12px; text-align: left; }
    .quota-table td { padding: 10px; border: 1px solid #ddd; }
    .quota-table tr:nth-child(even) { background: #f9f9f9; }
    .quota-low { background: #f8d7da !important; }
    .quota-ok { background: #d4edda !important; }
    .edit-quota-btn { padding: 5px 10px; background: #f39c12; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 12px; }
    
    /* Approval Box */
    .approval-box { background: #fff3cd; border: 2px solid #ffc107; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .approval-box h4 { margin: 0 0 15px 0; color: #856404; }
    .approval-buttons { display: flex; gap: 15px; margin-top: 15px; }
    
    /* Modal */
    .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; }
    .modal.show { display: flex; align-items: center; justify-content: center; }
    .modal-content { background: white; border-radius: 8px; padding: 25px; width: 90%; max-width: 500px; }
    .modal-content h3 { margin-top: 0; }
    .modal-close { float: right; font-size: 24px; cursor: pointer; color: #999; }
    @media (max-width: 1200px) {
        .bond-layout { grid-template-columns: minmax(260px, 320px) minmax(0, 1fr); }
        .po-details { padding: 16px; }
    }
    @media (max-width: 980px) {
        .bond-layout { grid-template-columns: 1fr; }
        .bond-items-table { min-width: 820px; }
    }
    @media (max-width: 640px) {
        .bond-items-table { min-width: 760px; }
        .items-table th, .items-table td { padding: 8px; }
        .detail-row { gap: 14px; }
        .detail-item { min-width: 120px; }
    }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>🏦 Bond Department</h1>
        <p style="color: #7f8c8d; margin-bottom: 20px;">Review POs, manage quotas, and process bond approvals</p>
        
        <?php if ($message): ?>
            <div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <!-- Tabs -->
        <div class="tabs">
            <button class="tab-btn active" onclick="showTab('pending')">📋 Pending POs (<?php echo count($pendingPOs); ?>)</button>
            <button class="tab-btn" onclick="showTab('quotas')">📊 Raw Material Quotas</button>
            <button class="tab-btn" onclick="showTab('history')">📜 Approval History</button>
        </div>

        <!-- Tab 1: Pending POs -->
        <div id="tab-pending" class="tab-content active">
            <div class="bond-layout">
                <!-- PO List -->
                <div>
                    <h3 style="margin-top: 0;">Pending for Bond Review</h3>
                    <input type="text" id="searchPO" placeholder="Search PO, Req, Supplier..."
                           style="width: 100%; padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; margin-bottom: 10px; font-size: 13px;"
                           onkeyup="filterPOCards(this.value)">
                    <?php if (!empty($pendingPOs)): ?>
                        <?php foreach ($pendingPOs as $po): ?>
                        <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>"
                             data-search="<?php echo htmlspecialchars(strtolower($po['po_no'] . ' ' . $po['req_no'] . ' ' . ($po['supplier_name'] ?? ''))); ?>"
                             onclick="window.location.href='2.5-bond-processing.php?po_id=<?php echo $po['id']; ?>'">
                            <div class="po-card-header">
                                <h4>PO Number: <?php echo htmlspecialchars($po['po_no']); ?></h4>
                                <span class="badge badge-<?php echo $po['import_type'] ?? 'im4'; ?>">
                                    <?php echo strtoupper($po['import_type'] ?? 'N/A'); ?>
                                </span>
                            </div>
                            <div class="po-card-body">
                                <p><strong>Req:</strong> <?php echo htmlspecialchars($po['req_no']); ?></p>
                                <p><strong>Supplier:</strong> <?php echo htmlspecialchars($po['supplier_name'] ?? 'N/A'); ?></p>
                                <p><strong>Items:</strong> <?php echo $po['item_count']; ?> | <strong>Amount:</strong> <?php echo formatCurrency($po['total_amount'] ?? 0, $po['currency'] ?? 'BDT'); ?></p>
                                <p><strong>Sent:</strong> <?php echo $po['date_sent_to_bond'] ? date('d-m-Y', strtotime($po['date_sent_to_bond'])) : 'N/A'; ?></p>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p style="color: #7f8c8d; font-style: italic;">No pending POs for bond review.</p>
                    <?php endif; ?>
                </div>

                <!-- PO Details -->
                <div>
                    <?php if ($selectedPO): ?>
                    <div class="po-details">
                        <h3>PO Details: PO Number <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                        
                        <div class="detail-row">
                            <div class="detail-item">
                                <label>Requisition</label>
                                <span><?php echo htmlspecialchars($selectedPO['req_no']); ?></span>
                            </div>
                            <div class="detail-item">
                                <label>Department</label>
                                <span><?php echo htmlspecialchars($selectedPO['department']); ?></span>
                            </div>
                            <div class="detail-item">
                                <label>PI Number</label>
                                <span><?php echo htmlspecialchars($selectedPO['pi_number'] ?? 'N/A'); ?></span>
                            </div>
                            <div class="detail-item">
                                <label>Supplier</label>
                                <span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span>
                            </div>
                        </div>
                        
                        <div class="detail-row">
                            <div class="detail-item">
                                <label>PO Date</label>
                                <span><?php echo $selectedPO['po_date'] ? date('d-m-Y', strtotime($selectedPO['po_date'])) : 'N/A'; ?></span>
                            </div>
                            <div class="detail-item">
                                <label>PI Date</label>
                                <span><?php echo $selectedPO['pi_date'] ? date('d-m-Y', strtotime($selectedPO['pi_date'])) : 'N/A'; ?></span>
                            </div>
                            <div class="detail-item">
                                <label>Sent to Bond</label>
                                <span><?php echo $selectedPO['date_sent_to_bond'] ? date('d-m-Y', strtotime($selectedPO['date_sent_to_bond'])) : 'N/A'; ?></span>
                            </div>
                        </div>

                        <!-- Items Table with Bond Quota -->
                        <h4 style="margin-top: 20px;">PO Items & Bond Quota Check</h4>
                        <div class="bond-table-wrap">
                        <table class="items-table bond-items-table">
                            <thead>
                                <tr>
                                    <th class="bond-col-code">Item Code</th>
                                    <th class="bond-col-name">Item Name</th>
                                    <th class="bond-col-hs">HS Code</th>
                                    <th class="bond-col-qty">Ordered Qty</th>
                                    <th class="bond-col-balance">Bond Balance</th>
                                    <th class="bond-col-balance">After Order</th>
                                    <th class="bond-col-status">Status</th>
                                    <th class="bond-col-qty">Unit Price</th>
                                    <th class="bond-col-qty">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $grandTotal = 0;
                                $hasQuotaIssue = false;
                                
                                // Load raw materials for matching
                                $rawMatsConn = getDBConnection();
                                $rawMatsResult = $hasRawMaterials
                                    ? $rawMatsConn->query("SELECT id, description, remaining_balance, unit_name, prappota_start_date, prappota_expiry_date FROM raw_materials")
                                    : false;
                                $rawMats = [];
                                if ($rawMatsResult) {
                                    while ($rm = $rawMatsResult->fetch_assoc()) {
                                        $rawMats[] = $rm;
                                    }
                                }
                                $rawMatsConn->close();
                                
                                foreach ($poItems as $item):
                                    $grandTotal += $item['total_amount'];
                                    $orderedQty = floatval($item['ordered_qty']);

                                    // Prefer the HS code selected on this PO item, then fall back to master_items.
                                    $displayItem = $item;
                                    if (empty($displayItem['hs_code']) && !empty($item['item_code']) && isset($_masterItemsMap[$item['item_code']])) {
                                        $displayItem['hs_code'] = $_masterItemsMap[$item['item_code']];
                                    }
                                    $orgResolution = resolveBondItemOrgContext($displayItem, $bondPoContext);
                                    $displayItem['resolved_bond_unit_name'] = $orgResolution['unit'] ?? '';
                                    $displayItem['bond_org_status'] = $orgResolution['status'] ?? '';
                                    $displayItem['bond_org_message'] = $orgResolution['message'] ?? '';

                                    $matchedRM = findMatchingRM($displayItem, $rawMats, $_rmHsCodeMap, $bondReferenceDate);
                                    $matchFailureReason = $matchedRM ? '' : explainBondMatchFailure($displayItem, $rawMats, $_rmHsCodeMap, $bondReferenceDate);
                                    $isExpiredFailure = !$matchedRM && stripos($matchFailureReason, 'expired') !== false;

                                    $bondBalance = $matchedRM ? floatval($matchedRM['remaining_balance']) : null;
                                    $afterOrder = $bondBalance !== null ? $bondBalance - $orderedQty : null;
                                    $isInsufficient = ($afterOrder !== null && $afterOrder < 0);
                                    if ($isInsufficient) $hasQuotaIssue = true;
                                    $unit = $matchedRM ? $matchedRM['unit_name'] : $item['uom'];
                                ?>
                                <tr class="<?php echo ($isInsufficient || !$matchedRM) ? 'has-issue' : ''; ?>">
                                    <td><code class="bond-code"><?php echo htmlspecialchars($item['item_code']); ?></code></td>
                                    <td>
                                        <span class="bond-name"><?php echo htmlspecialchars($item['item_name']); ?></span>
                                        <?php if ($matchedRM): ?>
                                        <span class="bond-match">Matched: <?php echo htmlspecialchars($matchedRM['description']); ?></span>
                                        <?php elseif (($displayItem['bond_org_status'] ?? '') === 'ambiguous' || ($displayItem['bond_org_status'] ?? '') === 'missing'): ?>
                                        <span class="bond-help"><?php echo htmlspecialchars($matchFailureReason); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><code><?php echo htmlspecialchars($displayItem['hs_code'] ?? '-'); ?></code></td>
                                    <td class="bond-number"><?php echo number_format($orderedQty, 2); ?><span class="bond-unit"><?php echo htmlspecialchars($unit); ?></span></td>
                                    <td class="bond-number bond-balance-cell">
                                        <?php if ($bondBalance !== null): ?>
                                            <?php echo number_format($bondBalance, 2); ?><span class="bond-unit"><?php echo htmlspecialchars($unit); ?></span>
                                        <?php else: ?>
                                            <span style="color: #999;"><?php echo htmlspecialchars($matchFailureReason !== '' ? $matchFailureReason : 'No active match'); ?></span>
                                        <?php endif; ?>
                                        <?php if (!$matchedRM): ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="bond-number bond-balance-cell" style="color: <?php echo $isInsufficient ? '#dc3545' : '#27ae60'; ?>;">
                                        <?php if ($afterOrder !== null): ?>
                                            <?php echo number_format($afterOrder, 2); ?><span class="bond-unit"><?php echo htmlspecialchars($unit); ?></span>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td class="bond-balance-cell" style="text-align: center;">
                                        <?php if ($bondBalance === null): ?>
                                            <span class="bond-status missing">
                                                <?php
                                                    if (($displayItem['bond_org_status'] ?? '') === 'ambiguous' || ($displayItem['bond_org_status'] ?? '') === 'missing') {
                                                        echo 'Update Org';
                                                    } elseif ($isExpiredFailure) {
                                                        echo 'Expired';
                                                    } else {
                                                        echo 'No Match';
                                                    }
                                                ?>
                                            </span>
                                        <?php elseif ($isInsufficient): ?>
                                            <span class="bond-status insufficient">Insufficient</span>
                                        <?php else: ?>
                                            <span class="bond-status ok">OK</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="bond-number"><?php echo formatCurrency($item['unit_price'], $selectedPO['currency'] ?? 'BDT'); ?></td>
                                    <td class="bond-number"><?php echo formatCurrency($item['total_amount'], $selectedPO['currency'] ?? 'BDT'); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr class="bond-total-row">
                                    <td colspan="7" style="text-align: right; font-weight: 600;">Grand Total:</td>
                                    <td colspan="2" style="text-align: right; font-weight: 600;"><?php echo formatCurrency($grandTotal, $selectedPO['currency'] ?? 'BDT'); ?></td>
                                </tr>
                            </tfoot>
                        </table>
                        </div>

                        <?php if ($hasQuotaIssue && ($selectedPO['import_type'] ?? '') == 'im7'): ?>
                        <div style="background: #f8d7da; border: 2px solid #dc3545; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <h4 style="color: #721c24; margin: 0 0 10px 0;">⚠️ Quota Insufficient Warning</h4>
                            <p style="margin: 0; color: #721c24;">
                                One or more items exceed available bond quota. Options:
                            </p>
                            <ul style="margin: 10px 0; color: #721c24;">
                                <li><strong>Entitlement Extension:</strong> Go to "Raw Material Quotas" tab and increase quota</li>
                                <li><strong>Bank Guarantee:</strong> Process with bank guarantee instead</li>
                                <li><strong>Reject:</strong> Return to Purchase Dept to adjust quantities</li>
                            </ul>
                        </div>
                        <?php endif; ?>

                        <!-- Approval Box -->
                        <div class="approval-box">
                            <h4>🔐 Bond Processing & Approval</h4>
                            <form method="POST" action="">
                                <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                                
                                <!-- Import Type Selection -->
                                <div style="background: #fff; border: 2px solid #3498db; border-radius: 8px; padding: 15px; margin-bottom: 15px;">
                                    <h4 style="margin: 0 0 15px 0; color: #2c3e50;">1️⃣ Select Import Type *</h4>
                                    
                                    <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px;">
                                        <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'im4' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                            <input type="radio" name="import_type" value="im4" <?php echo ($selectedPO['import_type'] ?? '') == 'im4' ? 'checked' : ''; ?> onchange="selectImportType('im4')" required style="display: none;">
                                            <div style="font-size: 24px;">🔵</div>
                                            <strong>IM4</strong>
                                            <small style="display: block; color: #7f8c8d;">Duty Paid (Full)</small>
                                        </label>

                                        <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'im7' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                            <input type="radio" name="import_type" value="im7" <?php echo ($selectedPO['import_type'] ?? '') == 'im7' ? 'checked' : ''; ?> onchange="selectImportType('im7')" style="display: none;">
                                            <div style="font-size: 24px;">🟣</div>
                                            <strong>IM7</strong>
                                            <small style="display: block; color: #7f8c8d;">Bonded (Duty Free)</small>
                                        </label>

                                        <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'btma' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                            <input type="radio" name="import_type" value="btma" <?php echo ($selectedPO['import_type'] ?? '') == 'btma' ? 'checked' : ''; ?> onchange="selectImportType('btma')" style="display: none;">
                                            <div style="font-size: 24px;">🟠</div>
                                            <strong>BTMA</strong>
                                            <small style="display: block; color: #7f8c8d;">Reduced Duty</small>
                                        </label>


                                    </div>
                                </div>
                                
                                <!-- IM7 Sub-options - Shows only when IM7 selected -->
                                <div id="im7OptionsBox" style="background: #f3e8fd; border: 2px solid #9b59b6; border-radius: 8px; padding: 15px; margin-bottom: 15px; display: <?php echo ($selectedPO['import_type'] ?? '') == 'im7' ? 'block' : 'none'; ?>;">
                                    <h4 style="margin: 0 0 15px 0; color: #9b59b6;">2️⃣ IM7 Bond Option (Required for IM7)</h4>
                                    
                                    <div style="display: flex; flex-direction: column; gap: 10px;">
                                        <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                            <input type="radio" name="im7_option" value="bank_guarantee" <?php echo ($selectedPO['im7_option'] ?? '') == 'bank_guarantee' ? 'checked' : ''; ?>>
                                            <div>
                                                <strong>🏦 Bank Guarantee</strong>
                                                <small style="display: block; color: #7f8c8d;">Full duty kept with bank. Refundable if quota fully used.</small>
                                            </div>
                                        </label>
                                        
                                        <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                            <input type="radio" name="im7_option" value="entitlement_extension" <?php echo ($selectedPO['im7_option'] ?? '') == 'entitlement_extension' ? 'checked' : ''; ?>>
                                            <div>
                                                <strong>📈 Entitlement Extension</strong>
                                                <small style="display: block; color: #7f8c8d;">Increase quota based on average monthly usage.</small>
                                            </div>
                                        </label>
                                        
                                        <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                            <input type="radio" name="im7_option" value="unconditional_disposal" <?php echo ($selectedPO['im7_option'] ?? '') == 'unconditional_disposal' ? 'checked' : ''; ?>>
                                            <div>
                                                <strong>✅ Deferment Condition </strong>
                                                <small style="display: block; color: #7f8c8d;">Biyojon Shorto</small>
                                            </div>
                                        </label>

                                        <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                            <input type="radio" name="im7_option" value="current_entitlement" <?php echo ($selectedPO['im7_option'] ?? '') == 'current_entitlement' ? 'checked' : ''; ?>>
                                            <div>
                                                <strong>🟠 Current Entitlement</strong>
                                                <small style="display: block; color: #7f8c8d;">From Current Entitlement</small>
                                            </div>
                                        </label>
                                    </div>
                                    
                                    <p style="margin: 15px 0 0 0; color: #9b59b6; font-size: 12px;">
                                        ⚠️ IM7 will deduct from raw material quota upon approval.
                                    </p>
                                </div>
                                
                                <!-- Approval Details -->
                                <div style="background: #f8f9fa; border-radius: 8px; padding: 15px; margin-bottom: 15px;">
                                    <h4 style="margin: 0 0 15px 0; color: #2c3e50;">3️⃣ Approval Details</h4>
                                    <div class="form-group">
                                        <label>Bond Approval Date</label>
                                        <input type="date" name="bond_approval_date" value="<?php echo date('Y-m-d'); ?>">
                                    </div>
                                    
                                    <div class="form-group">
                                        <label>Remarks / Notes</label>
                                        <textarea name="bond_remarks" rows="3" placeholder="Add any remarks or conditions..."><?php echo htmlspecialchars($selectedPO['bond_remarks'] ?? ''); ?></textarea>
                                    </div>
                                </div>
                                
                                <div class="approval-buttons">
                                    <button type="submit" name="approve_bond" class="btn btn-success" onclick="document.querySelector('[name=bond_status]').value='approved'">
                                        ✅ Approve Bond
                                    </button>
                                    <button type="submit" name="approve_bond" class="btn btn-danger" onclick="document.querySelector('[name=bond_status]').value='rejected'">
                                        ❌ Reject
                                    </button>
                                    <input type="hidden" name="bond_status" value="approved">
                                </div>
                            </form>
                        </div>
                    </div>
                    <?php else: ?>
                    <div style="text-align: center; padding: 50px; color: #7f8c8d;">
                        <h3>👈 Select a PO from the list</h3>
                        <p>Click on any pending PO to view details and process bond approval</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Tab 2: Raw Material Quotas -->
        <div id="tab-quotas" class="tab-content">
            <div class="form-section">
                <h3>📊 Raw Material Quotas (Bond Items)</h3>
                <p style="color: #7f8c8d; margin-bottom: 15px;">Manage and update raw material quotas for IM7 bonded imports</p>
                
                <?php if (!empty($rawMaterials)): ?>
                <table class="quota-table">
                    <thead>
                        <tr>
                            <th>Material Description</th>
                            <th>HS Code</th>
                            <th>Unit</th>
                            <th>Initial Quota (KG)</th>
                            <th>Remaining Balance (KG)</th>
                            <th>Usage %</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rawMaterials as $rm): 
                            $initial = floatval($rm['total_import'] ?? 0);
                            if ($initial <= 0) $initial = floatval($rm['remaining_balance']);
                            $remaining = floatval($rm['remaining_balance']);
                            $usagePercent = $initial > 0 ? (($initial - $remaining) / $initial) * 100 : 0;
                            $isLow = $usagePercent > 80;
                        ?>
                        <tr class="<?php echo $isLow ? 'quota-low' : ''; ?>">
                            <td><strong><?php echo htmlspecialchars($rm['description']); ?></strong></td>
                            <td><?php echo htmlspecialchars($rm['hs_codes'] ?? 'N/A'); ?></td>
                            <td><?php echo htmlspecialchars($rm['unit_name'] ?? 'KG'); ?></td>
                            <td style="text-align: right;"><?php echo number_format($initial, 2); ?></td>
                            <td style="text-align: right; font-weight: 600;"><?php echo number_format($remaining, 2); ?></td>
                            <td style="text-align: right;">
                                <span style="color: <?php echo $isLow ? '#dc3545' : '#27ae60'; ?>; font-weight: 600;">
                                    <?php echo number_format($usagePercent, 1); ?>%
                                </span>
                            </td>
                            <td>
                                <button type="button" class="edit-quota-btn" 
                                        onclick="openQuotaModal(<?php echo $rm['id']; ?>, '<?php echo htmlspecialchars($rm['description']); ?>', <?php echo $remaining; ?>)">
                                    ✏️ Update
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                <p style="color: #7f8c8d; font-style: italic;">No raw materials found. Please add raw materials first.</p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Tab 3: Approval History -->
        <div id="tab-history" class="tab-content">
            <div class="form-section">
                <h3>📜 Bond Approval History</h3>
                <?php
                $historyResult = $conn = getDBConnection();
                if ($hasPoBondStatus) {
                    $historyOrderBy = $hasPoBondApprovalDate ? "po.bond_approval_date DESC" : "po.id DESC";
                    $historyQuery = $conn->query("
                        SELECT po.*, r.req_no 
                        FROM purchase_orders po
                        LEFT JOIN requisitions r ON po.requisition_id = r.id
                        WHERE po.bond_status IS NOT NULL
                        ORDER BY $historyOrderBy
                        LIMIT 50
                    ");
                } else {
                    $historyQuery = false;
                }
                ?>
                
                <?php if ($historyQuery && $historyQuery->num_rows > 0): ?>
                <table class="items-table">
                    <thead>
                        <tr>
                            <th>PO Number</th>
                            <th>Req No</th>
                            <th>Import Type</th>
                            <th>Status</th>
                            <th>Approval Date</th>
                            <th>Remarks</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($h = $historyQuery->fetch_assoc()): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($h['po_no']); ?></strong></td>
                            <td><?php echo htmlspecialchars($h['req_no']); ?></td>
                            <td><span class="badge badge-<?php echo $h['import_type'] ?? 'im4'; ?>"><?php echo strtoupper($h['import_type'] ?? 'N/A'); ?></span></td>
                            <td>
                                <?php if ($h['bond_status'] == 'approved'): ?>
                                <span style="color: #27ae60; font-weight: 600;">✅ Approved</span>
                                <?php else: ?>
                                <span style="color: #dc3545; font-weight: 600;">❌ Rejected</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo $h['bond_approval_date'] ? date('d-m-Y', strtotime($h['bond_approval_date'])) : 'N/A'; ?></td>
                            <td><?php echo htmlspecialchars($h['bond_remarks'] ?? '-'); ?></td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
                <?php else: ?>
                <p style="color: #7f8c8d; font-style: italic;">No approval history found.</p>
                <?php endif; ?>
                <?php $conn->close(); ?>
            </div>
        </div>
    </div>
</main>

<!-- Quota Update Modal -->
<div class="modal" id="quotaModal">
    <div class="modal-content">
        <span class="modal-close" onclick="closeQuotaModal()">&times;</span>
        <h3>Update Quota</h3>
        <form method="POST" action="">
            <input type="hidden" name="material_id" id="modal_material_id">
            
            <div class="form-group">
                <label>Material</label>
                <input type="text" id="modal_material_name" disabled style="background: #f8f9fa;">
            </div>
            
            <div class="form-group">
                <label>New Quota / Remaining Balance</label>
                <input type="number" name="new_quota" id="modal_new_quota" step="0.01" min="0" required>
            </div>
            
            <div class="form-group">
                <label>Reason for Update</label>
                <textarea name="reason" rows="2" placeholder="Entitlement extension, correction, etc."></textarea>
            </div>
            
            <button type="submit" name="update_quota" class="btn btn-success">💾 Update Quota</button>
        </form>
    </div>
</div>


<script>
function showTab(tabName) {
    document.querySelectorAll('.tab-content').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    
    document.getElementById('tab-' + tabName).classList.add('active');
    event.target.classList.add('active');
}

function selectImportType(type) {
    document.querySelectorAll('.import-type-card').forEach(card => {
        card.style.borderColor = '#ddd';
        card.style.background = 'white';
    });

    const selected = document.querySelector('input[name="import_type"]:checked');
    if (selected) {
        const card = selected.closest('.import-type-card');
        card.style.borderColor = '#27ae60';
        card.style.background = '#d4edda';
    }

    // Show/hide IM7 options
    const im7Box = document.getElementById('im7OptionsBox');
    if (type === 'im7') {
        im7Box.style.display = 'block';
    } else {
        im7Box.style.display = 'none';
        document.querySelectorAll('input[name="im7_option"]').forEach(r => r.checked = false);
    }
}

function openQuotaModal(id, name, current) {
    document.getElementById('modal_material_id').value = id;
    document.getElementById('modal_material_name').value = name;
    document.getElementById('modal_new_quota').value = current;
    document.getElementById('quotaModal').classList.add('show');
}

function closeQuotaModal() {
    document.getElementById('quotaModal').classList.remove('show');
}

// Close modal on outside click
document.getElementById('quotaModal').addEventListener('click', function(e) {
    if (e.target === this) closeQuotaModal();
});

// Initialize import type card styles on page load
document.addEventListener('DOMContentLoaded', function() {
    const selectedType = document.querySelector('input[name="import_type"]:checked');
    if (selectedType) {
        const card = selectedType.closest('.import-type-card');
        if (card) {
            card.style.borderColor = '#27ae60';
            card.style.background = '#d4edda';
        }
    }
});

function filterPOCards(query) {
    query = query.toLowerCase().trim();
    document.querySelectorAll('#tab-pending .po-card').forEach(function(card) {
        var text = card.getAttribute('data-search') || '';
        card.style.display = text.indexOf(query) !== -1 ? '' : 'none';
    });
}
</script>

<?php include 'includes/footer.php'; ?>

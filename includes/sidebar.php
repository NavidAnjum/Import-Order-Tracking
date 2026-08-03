<?php
$currentPage = basename($_SERVER['PHP_SELF']);
function sidebarActive($page) {
    global $currentPage;
    return ($currentPage === $page) ? ' class="active"' : '';
}

// Workflow items grouped by section
$mainItems = [
    '01-requisition.php' => '1. Requisition',
    '02-purchase-pi-po.php' => '2. Purchase (PI/PO)',
    '2.5-bond-processing.php' => '3. Bond Processing',
    '03-commercial-bank-submission.php' => '4. Commercial (Bank)',
    '04-purchase-buyer-feedback.php' => '5. Purchase (Feedback)',
    '05-commercial-feedback-submission.php' => '6. Commercial (Feedback)',
    '06-finance-clearing.php' => '7. Finance',
    '07-commercial-transmitted-lc.php' => '8. Commercial (LC)',
    '08-purchase-lc-to-supplier.php' => '9. Purchase (LC to Supplier)',
    '09-shipment.php' => '10. Shipment',
    '09-5-finance-amount.php' => '11. Finance Amount',
];
$seaItems = [
    '10-commercial-docs.php' => '12a. Original Docs (Sea)',
];
$nonSeaItems = [
    '10-commercial-endorsed-docs.php' => '12b. Endorsed Docs (Non-Sea)',
];
$logisticsItems = [
    '11-logistics-cnf.php' => '13. Logistics (CNF)',
    '12-logistics-coordination.php' => '14. Logistics (Coord)',
];
$commonItems = [
    '14-bond-department.php' => '15. Bond Dept',
    '15-finance-btma.php' => '16. Finance (BTMA)',
    '13-logistics-truck-loading.php' => '17. Truck Loading',
    '16-store-receiving.php' => '18. Store Receiving',
];
$localPurchaseItems = [
    'local-purchase-chalan.php' => 'VAT Chalan Entry',
    'local-purchase-bond.php' => 'VAT Chalan (Bond)',
];
$referenceItems = [
    'hs-codes.php' => 'HS Code Reference',
    'units-reference.php' => 'Units Reference',
];
$bottomItems = [
    'dashboard.php' => '&larr; Back to Dashboard',
    'bond_master.php' => '&larr; Back to BOND',
    'master_data/index.php' => 'Master Data',
    'master_data/items.php' => 'Master Items',
];
?>
<div class="sidebar">
    <h2>Workflow Trace</h2>
    <ul>
        <?php foreach ($mainItems as $pg => $label):
            if (hasPageAccess($pg)): ?>
            <li><a href="<?php echo $pg; ?>"<?php echo sidebarActive($pg); ?>><?php echo $label; ?></a></li>
        <?php endif; endforeach; ?>

        <?php
        $hasSeaAccess = false;
        foreach ($seaItems as $pg => $label) { if (hasPageAccess($pg)) { $hasSeaAccess = true; break; } }
        if ($hasSeaAccess): ?>
        <li style="padding: 5px 10px; color: #8e9eab; font-size: 11px; font-weight: 600; margin-top: 10px;">BY SEA ROUTE:</li>
        <?php foreach ($seaItems as $pg => $label):
            if (hasPageAccess($pg)): ?>
            <li><a href="<?php echo $pg; ?>"<?php echo sidebarActive($pg); ?>><?php echo $label; ?></a></li>
        <?php endif; endforeach; endif; ?>

        <?php
        $hasNonSeaAccess = false;
        foreach ($nonSeaItems as $pg => $label) { if (hasPageAccess($pg)) { $hasNonSeaAccess = true; break; } }
        if ($hasNonSeaAccess): ?>
        <li style="padding: 5px 10px; color: #8e9eab; font-size: 11px; font-weight: 600; margin-top: 10px;">NON-SEA ROUTE:</li>
        <?php foreach ($nonSeaItems as $pg => $label):
            if (hasPageAccess($pg)): ?>
            <li><a href="<?php echo $pg; ?>"<?php echo sidebarActive($pg); ?>><?php echo $label; ?></a></li>
        <?php endif; endforeach; endif; ?>

        <?php
        $hasLogisticsAccess = false;
        foreach ($logisticsItems as $pg => $label) { if (hasPageAccess($pg)) { $hasLogisticsAccess = true; break; } }
        if ($hasLogisticsAccess): ?>
        <li style="padding: 5px 10px; color: #8e9eab; font-size: 11px; font-weight: 600; margin-top: 10px;">LOGISTICS:</li>
        <?php foreach ($logisticsItems as $pg => $label):
            if (hasPageAccess($pg)): ?>
            <li><a href="<?php echo $pg; ?>"<?php echo sidebarActive($pg); ?>><?php echo $label; ?></a></li>
        <?php endif; endforeach; endif; ?>

        <?php
        $hasCommonAccess = false;
        foreach ($commonItems as $pg => $label) { if (hasPageAccess($pg)) { $hasCommonAccess = true; break; } }
        if ($hasCommonAccess): ?>
        <li style="padding: 5px 10px; color: #8e9eab; font-size: 11px; font-weight: 600; margin-top: 10px;">COMMON:</li>
        <?php foreach ($commonItems as $pg => $label):
            if (hasPageAccess($pg)): ?>
            <li><a href="<?php echo $pg; ?>"<?php echo sidebarActive($pg); ?>><?php echo $label; ?></a></li>
        <?php endif; endforeach; endif; ?>

        <?php
        $hasLocalPurchaseAccess = false;
        foreach ($localPurchaseItems as $pg => $label) { if (hasPageAccess($pg)) { $hasLocalPurchaseAccess = true; break; } }
        if ($hasLocalPurchaseAccess): ?>
        <li style="padding: 5px 10px; color: #8e9eab; font-size: 11px; font-weight: 600; margin-top: 10px;">LOCAL PURCHASE:</li>
        <?php foreach ($localPurchaseItems as $pg => $label):
            if (hasPageAccess($pg)): ?>
            <li><a href="<?php echo $pg; ?>"<?php echo sidebarActive($pg); ?>><?php echo $label; ?></a></li>
        <?php endif; endforeach; endif; ?>

        <?php if (isLoggedIn()): ?>
        <li style="padding: 5px 10px; color: #8e9eab; font-size: 11px; font-weight: 600; margin-top: 10px;">REFERENCE:</li>
        <?php foreach ($referenceItems as $pg => $label): ?>
            <li><a href="<?php echo $pg; ?>"<?php echo sidebarActive($pg); ?>><?php echo $label; ?></a></li>
        <?php endforeach; endif; ?>

        <hr style="border-color:#34495e; margin:20px 0;">

        <hr style="border-color:#34495e; margin:10px 0;">

        <?php foreach ($bottomItems as $pg => $label):
            if (hasPageAccess($pg)): ?>
            <li><a href="<?php echo $pg; ?>"<?php echo sidebarActive(basename($pg)); ?>><?php echo $label; ?></a></li>
        <?php endif; endforeach; ?>

        <?php if (!empty($_SESSION['user_id']) && intval($_SESSION['user_id']) === 1): ?>
        <li><a href="admin-user-access.php"<?php echo sidebarActive('admin-user-access.php'); ?>>User Access</a></li>
        <?php endif; ?>

    </ul>
</div>
<script>
document.addEventListener('DOMContentLoaded', function() {
    var active = document.querySelector('.sidebar a.active');
    if (active) {
        var sidebar = document.querySelector('.sidebar');
        sidebar.scrollTop = active.offsetTop - sidebar.offsetTop - 20;
    }
});
</script>

<div class="main-wrapper">

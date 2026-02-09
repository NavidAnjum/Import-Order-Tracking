<?php
$currentPage = basename($_SERVER['PHP_SELF']);
function sidebarActive($page) {
    global $currentPage;
    return ($currentPage === $page) ? ' class="active"' : '';
}
?>
<div class="sidebar">
    <h2>Workflow Trace</h2>
    <ul>
        <li><a href="01-requisition.php"<?php echo sidebarActive('01-requisition.php'); ?>>1. Requisition</a></li>
        <li><a href="02-purchase-pi-po.php"<?php echo sidebarActive('02-purchase-pi-po.php'); ?>>2. Purchase (PI/PO)</a></li>
        <li><a href="2.5-bond-processing.php"<?php echo sidebarActive('2.5-bond-processing.php'); ?>>2.5 Bond Processing</a></li>
        <li><a href="03-commercial-bank-submission.php"<?php echo sidebarActive('03-commercial-bank-submission.php'); ?>>3. Commercial (Bank)</a></li>
        <li><a href="04-purchase-buyer-feedback.php"<?php echo sidebarActive('04-purchase-buyer-feedback.php'); ?>>4. Purchase (Feedback)</a></li>
        <li><a href="05-commercial-feedback-submission.php"<?php echo sidebarActive('05-commercial-feedback-submission.php'); ?>>5. Commercial (Feedback)</a></li>
        <li><a href="06-finance-clearing.php"<?php echo sidebarActive('06-finance-clearing.php'); ?>>6. Finance</a></li>
        <li><a href="07-commercial-transmitted-lc.php"<?php echo sidebarActive('07-commercial-transmitted-lc.php'); ?>>7. Commercial (LC)</a></li>
        <li><a href="08-purchase-lc-to-supplier.php"<?php echo sidebarActive('08-purchase-lc-to-supplier.php'); ?>>8. Purchase (LC to Supplier)</a></li>
        <li><a href="09-shipment.php"<?php echo sidebarActive('09-shipment.php'); ?>>9. Shipment</a></li>
        <li><a href="09-5-finance-amount.php"<?php echo sidebarActive('09-5-finance-amount.php'); ?>>9.5 Finance Amount</a></li>

        <li style="padding: 5px 10px; color: #8e9eab; font-size: 11px; font-weight: 600; margin-top: 10px;">BY SEA ROUTE:</li>
        <li><a href="10-commercial-docs.php"<?php echo sidebarActive('10-commercial-docs.php'); ?>>10a. Original Docs (Sea)</a></li>
        <li><a href="11-logistics-cnf.php"<?php echo sidebarActive('11-logistics-cnf.php'); ?>>11. Logistics (CNF)</a></li>
        <li><a href="12-logistics-coordination.php"<?php echo sidebarActive('12-logistics-coordination.php'); ?>>12. Logistics (Coord)</a></li>

        <li style="padding: 5px 10px; color: #8e9eab; font-size: 11px; font-weight: 600; margin-top: 10px;">NON-SEA ROUTE:</li>
        <li><a href="10-commercial-endorsed-docs.php"<?php echo sidebarActive('10-commercial-endorsed-docs.php'); ?>>10b. Endorsed Docs (Road/Air)</a></li>

        <li style="padding: 5px 10px; color: #8e9eab; font-size: 11px; font-weight: 600; margin-top: 10px;">COMMON:</li>
        <li><a href="14-bond-department.php"<?php echo sidebarActive('14-bond-department.php'); ?>>14. Bond Dept</a></li>
        <li><a href="15-finance-btma.php"<?php echo sidebarActive('15-finance-btma.php'); ?>>15. Finance</a></li>
        <li><a href="13-logistics-truck-loading.php"<?php echo sidebarActive('13-logistics-truck-loading.php'); ?>>16. Truck Loading</a></li>
        <li><a href="16-store-receiving.php"<?php echo sidebarActive('16-store-receiving.php'); ?>>17. Store Receiving</a></li>

        <hr style="border-color:#34495e; margin:20px 0;">

        <li><a href="dashboard.php"<?php echo sidebarActive('dashboard.php'); ?>>← Back to Dashboard</a></li>
        <li><a href="bond_master.php"<?php echo sidebarActive('bond_master.php'); ?>>← Back to BOND</a></li>
        <li><a href="master_data/index.php">Master Data</a></li>
        <?php
        if (session_status() == PHP_SESSION_NONE) { session_start(); }
        if (!empty($_SESSION['user_id']) && intval($_SESSION['user_id']) === 1): ?>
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

<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

define('APP_INIT', true);
require_once __DIR__ . '/../app/core/auth.php';
require_once __DIR__ . '/../app/config/database.php';

require_role('admin');

$adminId   = $_SESSION['user_name'] ?? 'Admin';
$adminName = $_SESSION['user_name'] ?? 'Admin';
$success   = $error = null;
$grantedLinks = [];

/* ===============================
   GRANT OFFER ACCESS TO PUBLISHER(S)
================================ */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (isset($_POST['assign_offer'])) {
        $publisherIds = $_POST['affiliate_ids'] ?? [];
        // Support single or multiple selected publishers
        if (!is_array($publisherIds) && !empty($_POST['affiliate_id'])) {
            $publisherIds = [(int)$_POST['affiliate_id']];
        }
        $offerId       = (int)($_POST['offer_id'] ?? 0);
        $payoutType    = $_POST['payout_type'] ?? 'default';
        $customPayout  = isset($_POST['custom_payout']) && $_POST['custom_payout'] !== '' ? (float)$_POST['custom_payout'] : null;
        $dailyCap      = isset($_POST['daily_cap']) && $_POST['daily_cap'] !== '' ? (int)$_POST['daily_cap'] : null;
        $capType       = in_array($_POST['cap_type'] ?? '', ['conversions', 'clicks'], true) ? $_POST['cap_type'] : 'conversions';
        $notes         = trim($_POST['notes'] ?? '');

        if (empty($publisherIds) || !$offerId) {
            $error = 'Please select at least one Publisher and a Campaign Offer.';
        } else {
            try {
                // Fetch target offer details for link generation
                $ofStmt = $pdo->prepare("SELECT offer_id, offer_name, offer_url, is_event_based FROM offers WHERE offer_id = ?");
                $ofStmt->execute([$offerId]);
                $targetOffer = $ofStmt->fetch(PDO::FETCH_ASSOC);
                $eventPayoutsInput = $_POST['event_payouts'] ?? [];
                $isTargetEventBased = !empty($targetOffer['is_event_based']);

                // Dynamic column inspection for safe schema handling
                $aoaCols = [];
                try {
                    $aoaCols = $pdo->query("SHOW COLUMNS FROM affiliate_offer_approval")->fetchAll(PDO::FETCH_COLUMN);
                } catch (Exception $e) {}

                $grantedCount = 0;

                foreach ($publisherIds as $pid) {
                    $pid = (int)$pid;
                    if (!$pid) continue;

                    // Check if permission exists
                    $checkStmt = $pdo->prepare("SELECT id FROM affiliate_offer_approval WHERE affiliate_id = ? AND offer_id = ? LIMIT 1");
                    $checkStmt->execute([$pid, $offerId]);
                    $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

                    if ($existing) {
                        // Update status to approved if already existed
                        $updFields = ["status = 'approved'"];
                        $updParams = [':id' => $existing['id']];
                        if (in_array('approved_at', $aoaCols, true)) {
                            $updFields[] = "approved_at = NOW()";
                        }
                        if ($customPayout !== null && in_array('custom_payout', $aoaCols, true)) {
                            $updFields[] = "custom_payout = :payout";
                            $updParams[':payout'] = $customPayout;
                        }
                        if ($dailyCap !== null && in_array('daily_cap', $aoaCols, true)) {
                            $updFields[] = "daily_cap = :daily_cap";
                            $updParams[':daily_cap'] = $dailyCap;
                        }
                        if (in_array('cap_type', $aoaCols, true)) {
                            $updFields[] = "cap_type = :cap_type";
                            $updParams[':cap_type'] = $capType;
                        }
                        if ($notes !== '' && in_array('notes', $aoaCols, true)) {
                            $updFields[] = "notes = :notes";
                            $updParams[':notes'] = $notes;
                        }
                        if (in_array('suspended_by_user_block', $aoaCols, true)) {
                            $updFields[] = "suspended_by_user_block = 0";
                        }
                        $upd = $pdo->prepare("UPDATE affiliate_offer_approval SET " . implode(', ', $updFields) . " WHERE id = :id");
                        $upd->execute($updParams);
                    } else {
                        // Insert new access approval dynamically
                        $insCols = ['affiliate_id', 'offer_id', 'status'];
                        $insVals = [':affiliate_id', ':offer_id', "'approved'"];
                        $insParams = [
                            ':affiliate_id' => $pid,
                            ':offer_id'     => $offerId
                        ];

                        if (in_array('payout_type', $aoaCols, true)) {
                            $insCols[] = 'payout_type';
                            $insVals[] = ':payout_type';
                            $insParams[':payout_type'] = $payoutType;
                        }
                        if (in_array('custom_payout', $aoaCols, true) && $customPayout !== null) {
                            $insCols[] = 'custom_payout';
                            $insVals[] = ':custom_payout';
                            $insParams[':custom_payout'] = $customPayout;
                        }
                        if (in_array('daily_cap', $aoaCols, true) && $dailyCap !== null) {
                            $insCols[] = 'daily_cap';
                            $insVals[] = ':daily_cap';
                            $insParams[':daily_cap'] = $dailyCap;
                        }
                        if (in_array('cap_type', $aoaCols, true)) {
                            $insCols[] = 'cap_type';
                            $insVals[] = ':cap_type';
                            $insParams[':cap_type'] = $capType;
                        }
                        if (in_array('notes', $aoaCols, true)) {
                            $insCols[] = 'notes';
                            $insVals[] = ':notes';
                            $insParams[':notes'] = $notes;
                        }
                        if (in_array('created_by', $aoaCols, true)) {
                            $insCols[] = 'created_by';
                            $insVals[] = ':created_by';
                            $insParams[':created_by'] = $adminId;
                        }
                        if (in_array('approved_at', $aoaCols, true)) {
                            $insCols[] = 'approved_at';
                            $insVals[] = 'NOW()';
                        }
                        if (in_array('created_at', $aoaCols, true)) {
                            $insCols[] = 'created_at';
                            $insVals[] = 'NOW()';
                        }

                        $ins = $pdo->prepare("INSERT INTO affiliate_offer_approval (" . implode(', ', $insCols) . ") VALUES (" . implode(', ', $insVals) . ")");
                        $ins->execute($insParams);
                    }

                    if ($isTargetEventBased && is_array($eventPayoutsInput)) {
                        save_affiliate_event_payouts($pdo, $offerId, $pid, $eventPayoutsInput, (string)$adminName);
                    }

                    // Fetch publisher details for link display
                    $uStmt = $pdo->prepare("SELECT name, email FROM users WHERE user_id = ?");
                    $uStmt->execute([$pid]);
                    $uData = $uStmt->fetch(PDO::FETCH_ASSOC);

                    // Generate unique tracking URL for this publisher
                    $trackingLink = "https://offeronmedia.com/click.php?aff_id={$pid}&offer_id={$offerId}";

                    $grantedLinks[] = [
                        'publisher_id'   => $pid,
                        'publisher_name' => $uData['name'] ?? "Publisher #{$pid}",
                        'publisher_email'=> $uData['email'] ?? '',
                        'offer_id'       => $offerId,
                        'offer_name'     => $targetOffer['offer_name'] ?? "Offer #{$offerId}",
                        'tracking_link'  => $trackingLink
                    ];

                    $grantedCount++;
                }

                $success = "Access granted to $grantedCount publisher(s) successfully!";

            } catch (PDOException $e) {
                $error = 'Database error: ' . $e->getMessage();
            }
        }
    }
    
    // Bulk status update
    if (isset($_POST['bulk_status'])) {
        $selectedAssignments = $_POST['selected_assignments'] ?? [];
        $bulkStatus = $_POST['bulk_status'];
        
        if (!empty($selectedAssignments)) {
            $placeholders = implode(',', array_fill(0, count($selectedAssignments), '?'));
            $stmt = $pdo->prepare("UPDATE affiliate_offer_approval SET status = ?, approved_at = NOW() WHERE id IN ($placeholders)");
            $stmt->execute(array_merge([$bulkStatus], $selectedAssignments));
            $success = count($selectedAssignments) . ' access permission(s) updated to ' . ucfirst($bulkStatus);
        }
    }

    // Individual action / Edit Rule (supports custom payout, daily cap limit, cap type, and status)
    if (isset($_POST['update_status']) || isset($_POST['update_access_status']) || isset($_POST['edit_rule'])) {
        $approvalId   = (int)($_POST['approval_id'] ?? 0);
        $newStatus    = $_POST['status'] ?? 'approved';
        $customPayout = isset($_POST['custom_payout']) && $_POST['custom_payout'] !== '' ? (float)$_POST['custom_payout'] : null;
        $dailyCap     = isset($_POST['daily_cap']) && $_POST['daily_cap'] !== '' ? (int)$_POST['daily_cap'] : null;
        $capType      = in_array($_POST['cap_type'] ?? '', ['conversions', 'clicks'], true) ? $_POST['cap_type'] : 'conversions';
        $notes        = trim($_POST['notes'] ?? '');

        if ($approvalId && in_array($newStatus, ['approved', 'rejected', 'pending'], true)) {
            $aoaCols = [];
            try {
                $aoaCols = $pdo->query("SHOW COLUMNS FROM affiliate_offer_approval")->fetchAll(PDO::FETCH_COLUMN);
            } catch (Exception $e) {}

            $updFields = ["status = :status"];
            $updParams = [':status' => $newStatus, ':id' => $approvalId];

            if ($newStatus === 'approved' && in_array('approved_at', $aoaCols, true)) {
                $updFields[] = "approved_at = NOW()";
            }
            if (in_array('approved_by', $aoaCols, true)) {
                $updFields[] = "approved_by = :approved_by";
                $updParams[':approved_by'] = auth_user_id();
            }
            if (in_array('custom_payout', $aoaCols, true)) {
                $updFields[] = "custom_payout = :custom_payout";
                $updParams[':custom_payout'] = $customPayout;
            }
            if (in_array('daily_cap', $aoaCols, true)) {
                $updFields[] = "daily_cap = :daily_cap";
                $updParams[':daily_cap'] = $dailyCap;
            }
            if (in_array('cap_type', $aoaCols, true)) {
                $updFields[] = "cap_type = :cap_type";
                $updParams[':cap_type'] = $capType;
            }
            if (in_array('notes', $aoaCols, true) && $notes !== '') {
                $updFields[] = "notes = :notes";
                $updParams[':notes'] = $notes;
            }

            $stmt = $pdo->prepare("UPDATE affiliate_offer_approval SET " . implode(', ', $updFields) . " WHERE id = :id");
            $stmt->execute($updParams);

            // If event-based offer and event_payouts were submitted, save event-wise overrides
            if (isset($_POST['event_payouts']) && is_array($_POST['event_payouts'])) {
                $aoaMeta = $pdo->prepare("
                    SELECT aoa.affiliate_id, aoa.offer_id, o.is_event_based
                    FROM affiliate_offer_approval aoa
                    JOIN offers o ON o.offer_id = aoa.offer_id
                    WHERE aoa.id = ? LIMIT 1
                ");
                $aoaMeta->execute([$approvalId]);
                $metaRow = $aoaMeta->fetch(PDO::FETCH_ASSOC);
                if ($metaRow && !empty($metaRow['is_event_based'])) {
                    save_affiliate_event_payouts($pdo, (int)$metaRow['offer_id'], (int)$metaRow['affiliate_id'], $_POST['event_payouts'], (string)$adminName);
                }
            }

            $success = 'Offer access permission and cap logic updated successfully!';
        }
    }
}

/* ===============================
   FETCH AFFILIATES & OFFERS
================================ */
$affiliates = $pdo->query("SELECT user_id, name, email, company FROM users WHERE role_id = 3 AND status = 'active' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$offers = $pdo->query("SELECT offer_id, offer_name, payout, currency, visibility, status, is_event_based FROM offers WHERE LOWER(TRIM(status)) != 'archived' ORDER BY offer_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$offerEventsMap = get_events_for_offers($pdo, array_column($offers, 'offer_id'), false);
$affEventOverridesMap = get_all_affiliate_event_payouts_map($pdo);

/* ===============================
   FETCH ALL ACCESS ASSIGNMENTS
================================ */
$aoaCols = $pdo->query("SHOW COLUMNS FROM affiliate_offer_approval")->fetchAll(PDO::FETCH_COLUMN);
$payoutTypeCol = in_array('payout_type', $aoaCols, true) ? "aoa.payout_type" : "'default' AS payout_type";

$sql = "
    SELECT 
        aoa.id,
        aoa.status,
        {$payoutTypeCol},
        aoa.custom_payout,
        aoa.daily_cap,
        aoa.cap_type,
        aoa.notes,
        aoa.created_at,
        u.user_id as affiliate_id,
        u.name AS affiliate_name,
        u.email AS affiliate_email,
        u.account_manager_id,
        am.name AS manager_name,
        o.offer_id,
        o.offer_name,
        o.visibility,
        o.currency,
        o.is_event_based,
        o.payout as original_payout
    FROM affiliate_offer_approval aoa
    INNER JOIN users u ON u.user_id = aoa.affiliate_id
    LEFT JOIN users am ON am.user_id = u.account_manager_id AND am.role_id = 2
    INNER JOIN offers o ON o.offer_id = aoa.offer_id
    ORDER BY aoa.id DESC
";
$assignments = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// Totals & Pending Queue Extraction
$stats = [
    'total' => count($assignments),
    'approved' => 0,
    'pending' => 0,
    'rejected' => 0
];
$pendingRequests = [];
foreach ($assignments as $as) {
    if ($as['status'] === 'approved') {
        $stats['approved']++;
    } elseif ($as['status'] === 'pending') {
        $stats['pending']++;
        $pendingRequests[] = $as;
    } elseif ($as['status'] === 'rejected') {
        $stats['rejected']++;
    }
}
$pendingOfferCount = count($pendingRequests);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Offer Approvals & Campaign Access | Admin Panel</title>
    
    <!-- Google Font -->
    <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Source+Sans+Pro:300,400,400i,600,700&display=fallback">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- AdminLTE 3 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
    <!-- DataTables -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
    <!-- Select2 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css">

    <style>
        .card-custom {
            border-radius: 12px;
            border: none;
            box-shadow: 0 4px 18px rgba(0,0,0,0.06);
            margin-bottom: 25px;
            background: #ffffff;
        }

        .stat-card-custom {
            border-radius: 12px;
            background: #ffffff;
            padding: 20px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.03);
            text-align: center;
        }

        .stat-card-custom .stat-number {
            font-size: 26px;
            font-weight: 800;
            color: #1e293b;
        }

        .stat-card-custom .stat-label {
            font-size: 12px;
            font-weight: 600;
            color: #64748b;
            text-transform: uppercase;
        }

        .select2-container--bootstrap4 .select2-selection--single {
            height: 46px !important;
            border-radius: 8px !important;
            border: 1px solid #cbd5e1 !important;
            padding: 8px 14px !important;
            background-color: #ffffff !important;
            display: flex !important;
            align-items: center !important;
        }

        .select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered {
            color: #1e293b !important;
            font-weight: 600 !important;
            font-size: 14px !important;
            padding-left: 0 !important;
            line-height: normal !important;
        }

        .select2-container--bootstrap4 .select2-selection--single .select2-selection__placeholder {
            color: #64748b !important;
            font-weight: 400 !important;
        }

        .select2-container--bootstrap4 .select2-selection--multiple {
            min-height: 46px !important;
            border-radius: 8px !important;
            border: 1px solid #cbd5e1 !important;
            padding: 4px 8px !important;
            display: flex !important;
            align-items: center !important;
            flex-wrap: wrap !important;
        }

        .select2-container--bootstrap4 .select2-selection--multiple .select2-selection__choice {
            background-color: #4f46e5 !important;
            border: none !important;
            color: #ffffff !important;
            border-radius: 6px !important;
            padding: 4px 10px !important;
            font-weight: 600 !important;
            font-size: 13px !important;
            margin: 2px 4px !important;
            display: inline-flex !important;
            align-items: center !important;
        }

        .select2-container--bootstrap4 .select2-selection--multiple .select2-selection__choice__remove {
            color: #ffffff !important;
            margin-right: 6px !important;
            font-size: 14px !important;
            line-height: 1 !important;
        }

        .generated-link-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-left: 4px solid #10b981;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 15px;
        }

        @media (max-width: 767.98px) {
            .stat-boxes-row > [class*="col-"] {
                flex: 0 0 50% !important;
                max-width: 50% !important;
                padding-left: 6px !important;
                padding-right: 6px !important;
            }
        }
    </style>
</head>
<body class="hold-transition sidebar-mini layout-fixed">
<div class="wrapper">

    <!-- Navbar -->
    <nav class="main-header navbar navbar-expand navbar-white navbar-light">
        <ul class="navbar-nav">
            <li class="nav-item">
                <a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a>
            </li>
            <li class="nav-item d-none d-sm-inline-block"><a href="dashboard.php" class="nav-link">Dashboard</a></li>
            <li class="nav-item d-none d-sm-inline-block"><a href="offers.php" class="nav-link">Campaigns</a></li>
            <li class="nav-item d-none d-sm-inline-block"><a href="campaign_access.php" class="nav-link active font-weight-bold">Offer Approvals</a></li>
        </ul>
    </nav>

    <!-- Sidebar -->
    <?php include __DIR__ . '/sidebar.php'; ?>

    <!-- Content Wrapper -->
    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6">
                        <h1 class="m-0 font-weight-bold">Offer Approvals & Campaign Access Permissions</h1>
                    </div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="dashboard.php">Home</a></li>
                            <li class="breadcrumb-item active">Offer Approvals</li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <!-- Main Content -->
        <div class="content">
            <div class="container-fluid">

                <!-- Alert Messages -->
                <?php if ($success): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="fas fa-check-circle mr-2"></i><?php echo htmlspecialchars($success); ?>
                    <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
                </div>
                <?php endif; ?>

                <?php if ($error): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="fas fa-exclamation-triangle mr-2"></i><?php echo htmlspecialchars($error); ?>
                    <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
                </div>
                <?php endif; ?>

                <!-- Summary Stat Cards -->
                <div class="row mb-4 stat-boxes-row">
                    <div class="col-6 col-md-3">
                        <div class="stat-card-custom">
                            <div class="stat-number text-primary"><?php echo number_format($stats['total']); ?></div>
                            <div class="stat-label">Total Permissions</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card-custom">
                            <div class="stat-number text-success"><?php echo number_format($stats['approved']); ?></div>
                            <div class="stat-label">Approved Access</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <a href="#pending-queue" style="text-decoration: none; color: inherit;">
                            <div class="stat-card-custom" style="<?php if ($stats['pending'] > 0): ?>border: 2px solid #f59e0b; background-color: #fffbeb;<?php endif; ?>">
                                <div class="stat-number text-warning">
                                    <?php echo number_format($stats['pending']); ?>
                                    <?php if ($stats['pending'] > 0): ?>
                                        <small class="badge badge-warning text-dark font-weight-bold" style="font-size: 0.65rem; vertical-align: middle;">ACTION NEEDED</small>
                                    <?php endif; ?>
                                </div>
                                <div class="stat-label font-weight-bold">Pending Review</div>
                            </div>
                        </a>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card-custom">
                            <div class="stat-number text-danger"><?php echo number_format($stats['rejected']); ?></div>
                            <div class="stat-label">Blocked / Rejected</div>
                        </div>
                    </div>
                </div>

                <!-- Pending Offer Applications Queue -->
                <?php if (!empty($pendingRequests)): ?>
                <div class="card card-warning card-outline shadow-sm mb-4" id="pending-queue" style="border-radius: 12px; border-top: 4px solid #f59e0b;">
                    <div class="card-header bg-warning py-3 d-flex justify-content-between align-items-center flex-wrap">
                        <h5 class="card-title font-weight-bold mb-0 text-dark">
                            <i class="fas fa-clock mr-2"></i>Pending Offer Applications Queue (<?php echo count($pendingRequests); ?>)
                        </h5>
                        <span class="badge badge-dark px-3 py-2"><?php echo count($pendingRequests); ?> Awaiting Approval</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="thead-light">
                                    <tr>
                                        <th>Publisher</th>
                                        <th>Campaign Offer</th>
                                        <th>Default Payout</th>
                                        <th>Custom Payout</th>
                                        <th>Daily Cap & Rule</th>
                                        <th>Applied Date</th>
                                        <th class="text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($pendingRequests as $pReq): ?>
                                    <tr>
                                        <td>
                                            <strong class="text-dark">#<?php echo $pReq['affiliate_id']; ?> - <?php echo htmlspecialchars($pReq['affiliate_name']); ?></strong>
                                            <small class="d-block text-muted"><?php echo htmlspecialchars($pReq['affiliate_email']); ?></small>
                                            <?php if (!empty($pReq['manager_name'])): ?>
                                                <small class="badge badge-light border text-primary mt-1"><i class="fas fa-user-tie mr-1"></i>AM: <?php echo htmlspecialchars($pReq['manager_name']); ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php $pVisMeta = get_offer_visibility_meta($pReq['visibility'] ?? 'public'); ?>
                                            <strong class="text-primary">#<?php echo $pReq['offer_id']; ?> - <?php echo htmlspecialchars($pReq['offer_name']); ?></strong>
                                            <div><span class="badge badge-<?php echo $pVisMeta['badge']; ?>"><i class="fas <?php echo $pVisMeta['icon']; ?> mr-1"></i><?php echo htmlspecialchars($pVisMeta['label']); ?></span></div>
                                            <?php if (!empty($pReq['notes'])): ?>
                                                <small class="d-block text-muted mt-1"><i class="fas fa-comment-alt mr-1"></i><?php echo htmlspecialchars($pReq['notes']); ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php
                                                $pEvents = !empty($pReq['is_event_based']) ? ($offerEventsMap[(int)$pReq['offer_id']] ?? []) : [];
                                                if (!empty($pEvents)):
                                            ?>
                                                <span class="badge badge-info mb-1"><i class="fas fa-layer-group mr-1"></i>Event-Based</span>
                                                <?php foreach ($pEvents as $pev): ?>
                                                    <div class="small text-muted"><?php echo htmlspecialchars($pev['event_label']); ?>: <strong><?php echo format_currency($pev['payout'], $pReq['currency'] ?? 'USD'); ?></strong></div>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <span class="badge badge-light border font-weight-bold"><?php echo format_currency($pReq['original_payout'], $pReq['currency'] ?? 'USD'); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <form method="post">
                                            <input type="hidden" name="update_access_status" value="1">
                                            <input type="hidden" name="approval_id" value="<?php echo $pReq['id']; ?>">
                                            <td>
                                                <?php if (!empty($pEvents)): ?>
                                                    <div style="min-width: 190px;">
                                                        <?php foreach ($pEvents as $pev): ?>
                                                        <div class="input-group input-group-sm mb-1">
                                                            <div class="input-group-prepend"><span class="input-group-text text-xs" style="min-width: 82px;"><?php echo htmlspecialchars($pev['event_name']); ?></span></div>
                                                            <input type="number" step="0.01" min="0" name="event_payouts[<?php echo (int)$pev['id']; ?>]" class="form-control" placeholder="<?php echo number_format($pev['payout'], 2); ?>">
                                                        </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="input-group input-group-sm" style="width: 120px;">
                                                        <div class="input-group-prepend"><span class="input-group-text">$</span></div>
                                                        <input type="number" step="0.01" min="0" name="custom_payout" class="form-control" placeholder="<?php echo number_format($pReq['original_payout'], 2); ?>" value="<?php echo $pReq['custom_payout'] ?? ''; ?>">
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="input-group input-group-sm" style="width: 190px;">
                                                    <input type="number" step="1" min="1" name="daily_cap" class="form-control" placeholder="Unlimited" value="<?php echo $pReq['daily_cap'] ?? ''; ?>">
                                                    <div class="input-group-append">
                                                        <select name="cap_type" class="custom-select form-control-sm">
                                                            <option value="conversions" <?php echo ($pReq['cap_type'] ?? '') === 'conversions' ? 'selected' : ''; ?>>Leads</option>
                                                            <option value="clicks" <?php echo ($pReq['cap_type'] ?? '') === 'clicks' ? 'selected' : ''; ?>>Clicks</option>
                                                        </select>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                <small class="text-muted"><i class="far fa-clock mr-1"></i><?php echo date('M d, H:i', strtotime($pReq['created_at'])); ?></small>
                                            </td>
                                            <td class="text-right" style="white-space: nowrap;">
                                                <button type="submit" name="status" value="approved" class="btn btn-sm btn-success font-weight-bold mr-1">
                                                    <i class="fas fa-check mr-1"></i> Approve
                                                </button>
                                                <button type="submit" name="status" value="rejected" class="btn btn-sm btn-outline-danger font-weight-bold" onclick="return confirm('Reject offer application for this publisher?')">
                                                    <i class="fas fa-times mr-1"></i> Reject
                                                </button>
                                            </td>
                                        </form>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Granted Links Output Box -->
                <?php if (!empty($grantedLinks)): ?>
                <div class="card card-custom p-4 border-success">
                    <h4 class="font-weight-bold text-success mb-3"><i class="fas fa-link mr-2"></i>Generated Campaign Tracking Links</h4>
                    <?php foreach ($grantedLinks as $gIndex => $gLink): ?>
                        <div class="generated-link-box">
                            <div class="d-flex justify-content-between align-items-center flex-wrap mb-2">
                                <div>
                                    <strong class="text-dark"><i class="fas fa-user mr-1 text-primary"></i><?php echo htmlspecialchars($gLink['publisher_name']); ?></strong> 
                                    <small class="text-muted">(<?php echo htmlspecialchars($gLink['publisher_email']); ?>)</small>
                                </div>
                                <span class="badge badge-info p-2"><i class="fas fa-bullhorn mr-1"></i><?php echo htmlspecialchars($gLink['offer_name']); ?></span>
                            </div>
                            
                            <div class="input-group">
                                <input type="text" id="trackUrl_<?php echo $gIndex; ?>" class="form-control font-weight-bold bg-white" value="<?php echo htmlspecialchars($gLink['tracking_link']); ?>" readonly>
                                <div class="input-group-append">
                                    <button type="button" class="btn btn-primary font-weight-bold" onclick="copyLink('trackUrl_<?php echo $gIndex; ?>')">
                                        <i class="fas fa-copy mr-1"></i> Copy Link
                                    </button>
                                    <a href="https://api.whatsapp.com/send?text=<?php echo urlencode("Here is your tracking link for " . $gLink['offer_name'] . ": " . $gLink['tracking_link']); ?>" target="_blank" class="btn btn-success font-weight-bold">
                                        <i class="fab fa-whatsapp mr-1"></i> Share
                                    </a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <!-- Grant New Access Card -->
                <div class="card card-custom p-4">
                    <h4 class="font-weight-bold text-primary mb-3"><i class="fas fa-key mr-2"></i>Grant Private Offer Access & Generate Tracking Links</h4>
                    <form method="post" id="adminGrantAccessForm">
                        <input type="hidden" name="assign_offer" value="1">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group mb-3">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <label class="font-weight-bold mb-0">Select Publisher(s) <span class="text-danger">*</span></label>
                                        <div>
                                            <button type="button" class="btn btn-xs btn-outline-primary" id="btnAdminSelectAllPubs">Select All</button>
                                            <button type="button" class="btn btn-xs btn-outline-secondary ml-1" id="btnAdminClearAllPubs">Clear</button>
                                        </div>
                                    </div>
                                    <select name="affiliate_ids[]" id="adminPublisherSelect" class="form-control select2" multiple="multiple" data-placeholder="Search and choose publisher(s)..." required>
                                        <?php foreach ($affiliates as $aff): ?>
                                        <option value="<?php echo $aff['user_id']; ?>" data-name="<?php echo htmlspecialchars($aff['name'], ENT_QUOTES); ?>">
                                            #<?php echo $aff['user_id']; ?> - <?php echo htmlspecialchars($aff['name']); ?> (<?php echo htmlspecialchars($aff['email']); ?><?php if ($aff['company']) echo ' • ' . htmlspecialchars($aff['company']); ?>)
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                    
                                    <!-- Selected Publisher Chips Container -->
                                    <div class="mt-2 p-2 bg-light rounded border">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <small class="text-muted font-weight-bold text-uppercase">Selected Publishers (<span id="adminPubCount">0</span>):</small>
                                        </div>
                                        <div id="adminSelectedPubsContainer" class="d-flex flex-wrap" style="gap: 5px; min-height: 28px;">
                                            <span class="text-muted small font-italic" id="noAdminPubsMsg">No publishers selected yet.</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group mb-3">
                                    <label class="font-weight-bold">Select Campaign Offer <span class="text-danger">*</span></label>
                                    <select name="offer_id" id="adminOfferSelect" class="form-control select2" data-placeholder="Choose Campaign Offer..." required>
                                        <option value=""></option>
                                        <?php 
                                            $preOfferId = (int)($_GET['offer_id'] ?? 0);
                                            foreach ($offers as $of): 
                                        ?>
                                        <option value="<?php echo $of['offer_id']; ?>" data-event-based="<?php echo !empty($of['is_event_based']) ? '1' : '0'; ?>" data-currency="<?php echo htmlspecialchars($of['currency'] ?? 'USD'); ?>" <?php echo ($preOfferId === (int)$of['offer_id']) ? 'selected' : ''; ?>>
                                            #<?php echo $of['offer_id']; ?> - <?php echo htmlspecialchars($of['offer_name']); ?> <?php echo !empty($of['is_event_based']) ? '[Event-Based]' : '($' . number_format($of['payout'], 2) . ')'; ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="row">
                                    <div class="col-md-6" id="adminSinglePayoutGroup">
                                        <div class="form-group mb-3">
                                            <label class="font-weight-bold">Custom Payout Override</label>
                                            <div class="input-group">
                                                <div class="input-group-prepend"><span class="input-group-text">$</span></div>
                                                <input type="number" step="0.01" min="0" name="custom_payout" class="form-control" placeholder="Default Payout">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-6" id="adminEventPayoutsContainer" style="display:none;">
                                        <div class="form-group mb-3">
                                            <label class="font-weight-bold text-info"><i class="fas fa-layer-group mr-1"></i>Event-Wise Payout Overrides</label>
                                            <div id="adminEventPayoutsInputs" class="p-2 bg-light rounded border"></div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group mb-3">
                                            <label class="font-weight-bold">Daily Cap & Rule</label>
                                            <div class="input-group">
                                                <input type="number" step="1" min="1" name="daily_cap" class="form-control" placeholder="Unlimited">
                                                <div class="input-group-append">
                                                    <select name="cap_type" class="custom-select" style="max-width: 140px; font-weight: 600;">
                                                        <option value="conversions">Leads / Day</option>
                                                        <option value="clicks">Clicks / Day</option>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="form-group mb-3">
                                    <label class="font-weight-bold">Admin Note (Optional)</label>
                                    <input type="text" name="notes" class="form-control" placeholder="e.g. VIP deal, high volume approval">
                                </div>

                                <button type="submit" class="btn btn-success btn-block font-weight-bold shadow-sm" style="height: 44px; border-radius: 8px; font-size: 15px;">
                                    <i class="fas fa-check-circle mr-1"></i> Grant Access & Generate Links
                                </button>
                            </div>
                        </div>
                    </form>
                </div>

                <!-- Access Approvals Directory -->
                <div class="card card-custom p-4">
                    <h4 class="font-weight-bold text-primary mb-3"><i class="fas fa-list-check mr-2"></i>Publisher Campaign Access & Links Registry</h4>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle" id="accessDataTable">
                            <thead class="thead-light">
                                <tr>
                                    <th>ID</th>
                                    <th>Publisher</th>
                                    <th>Campaign Offer</th>
                                    <th>Payout Rate</th>
                                    <th>Daily Cap Rule</th>
                                    <th>Tracking Link</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($assignments as $idx => $as): ?>
                                <?php $tblLink = "https://offeronmedia.com/click.php?aff_id={$as['affiliate_id']}&offer_id={$as['offer_id']}"; ?>
                                <tr>
                                    <td><strong>#<?php echo $as['id']; ?></strong></td>
                                    <td>
                                        <strong class="text-dark font-weight-bold"><?php echo htmlspecialchars($as['affiliate_name']); ?></strong>
                                        <small class="d-block text-muted"><?php echo htmlspecialchars($as['affiliate_email']); ?></small>
                                        <?php if (!empty($as['account_manager_id']) && !empty($as['manager_name'])): ?>
                                            <div class="mt-1">
                                                <a href="manager_profile.php?id=<?php echo $as['account_manager_id']; ?>" class="badge badge-light border text-primary" data-toggle="tooltip" title="Click to view Affiliate Manager Profile">
                                                    <i class="fas fa-user-tie text-primary mr-1"></i><?php echo htmlspecialchars($as['manager_name']); ?>
                                                </a>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php $asVisMeta = get_offer_visibility_meta($as['visibility'] ?? 'public'); ?>
                                        <strong class="text-primary">#<?php echo $as['offer_id']; ?> - <?php echo htmlspecialchars($as['offer_name']); ?></strong>
                                        <div><span class="badge badge-<?php echo $asVisMeta['badge']; ?>"><i class="fas <?php echo $asVisMeta['icon']; ?> mr-1"></i><?php echo htmlspecialchars($asVisMeta['label']); ?></span></div>
                                    </td>
                                    <td>
                                        <?php
                                            $asEvents = !empty($as['is_event_based']) ? ($offerEventsMap[(int)$as['offer_id']] ?? []) : [];
                                            $asKey = (int)$as['affiliate_id'] . '_' . (int)$as['offer_id'];
                                            $asOverrides = $affEventOverridesMap[$asKey] ?? [];
                                            if (!empty($asEvents)):
                                        ?>
                                            <span class="badge badge-info mb-1"><i class="fas fa-layer-group mr-1"></i>Event-Wise</span>
                                            <?php foreach ($asEvents as $aev):
                                                $evId = (int)$aev['id'];
                                                $hasOvr = isset($asOverrides[$evId]);
                                                $effPay = $hasOvr ? (float)$asOverrides[$evId]['custom_payout'] : (float)$aev['payout'];
                                            ?>
                                                <div class="small">
                                                    <span class="text-muted"><?php echo htmlspecialchars($aev['event_label']); ?>:</span>
                                                    <strong class="<?php echo $hasOvr ? 'text-primary' : 'text-success'; ?>"><?php echo format_currency($effPay, $as['currency']); ?></strong>
                                                    <?php if ($hasOvr): ?><span class="badge badge-light border text-primary">Custom</span><?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <strong class="text-success"><?php echo format_currency($as['custom_payout'] ?? $as['original_payout'], $as['currency']); ?></strong>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($as['daily_cap']) && (int)$as['daily_cap'] > 0): ?>
                                            <?php if (($as['cap_type'] ?? '') === 'clicks'): ?>
                                                <span class="badge badge-info p-2"><i class="fas fa-mouse-pointer mr-1"></i><?php echo number_format($as['daily_cap']); ?> clicks/day</span>
                                            <?php else: ?>
                                                <span class="badge badge-primary p-2"><i class="fas fa-bullseye mr-1"></i><?php echo number_format($as['daily_cap']); ?> leads/day</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge badge-light border text-muted">Unlimited</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="input-group input-group-sm" style="min-width: 240px;">
                                            <input type="text" id="tblUrl_<?php echo $idx; ?>" class="form-control text-xs" value="<?php echo $tblLink; ?>" readonly>
                                            <div class="input-group-append">
                                                <button type="button" class="btn btn-outline-primary btn-sm" onclick="copyLink('tblUrl_<?php echo $idx; ?>')" title="Copy Link"><i class="fas fa-copy"></i></button>
                                                <a href="https://api.whatsapp.com/send?text=<?php echo urlencode("Tracking link for " . $as['offer_name'] . ": " . $tblLink); ?>" target="_blank" class="btn btn-outline-success btn-sm" title="Share Link"><i class="fab fa-whatsapp"></i></a>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <?php 
                                        $stClass = 'secondary';
                                        if ($as['status'] === 'approved') $stClass = 'success';
                                        elseif ($as['status'] === 'pending') $stClass = 'warning';
                                        elseif ($as['status'] === 'rejected') $stClass = 'danger';
                                        ?>
                                        <span class="badge badge-<?php echo $stClass; ?> p-2"><?php echo ucfirst($as['status']); ?></span>
                                    </td>
                                    <td style="white-space: nowrap;">
                                        <button type="button" 
                                                class="btn btn-sm btn-outline-primary mr-1 font-weight-bold" 
                                                title="Edit Cap & Payout Rule"
                                                onclick="openEditRuleModal(<?php echo htmlspecialchars(json_encode([
                                                    'id' => (int)$as['id'],
                                                    'affiliate_id' => (int)$as['affiliate_id'],
                                                    'affiliate_name' => $as['affiliate_name'],
                                                    'offer_id' => (int)$as['offer_id'],
                                                    'offer_name' => $as['offer_name'],
                                                    'currency' => $as['currency'] ?? 'USD',
                                                    'is_event_based' => !empty($as['is_event_based']) ? 1 : 0,
                                                    'events' => $asEvents,
                                                    'event_overrides' => array_map(function($r) { return (float)$r['custom_payout']; }, $asOverrides),
                                                    'payout' => $as['custom_payout'] ?? $as['original_payout'],
                                                    'daily_cap' => $as['daily_cap'] ?? '',
                                                    'cap_type' => $as['cap_type'] ?? 'conversions',
                                                    'status' => $as['status'],
                                                    'notes' => $as['notes'] ?? ''
                                                ]), ENT_QUOTES); ?>)">
                                            <i class="fas fa-sliders-h mr-1"></i> Edit Rule
                                        </button>
                                        <form method="post" class="d-inline">
                                            <input type="hidden" name="approval_id" value="<?php echo $as['id']; ?>">
                                            <input type="hidden" name="update_status" value="1">
                                            <?php if ($as['status'] !== 'approved'): ?>
                                            <button type="submit" name="status" value="approved" class="btn btn-sm btn-outline-success mr-1" title="Approve Access"><i class="fas fa-check"></i></button>
                                            <?php endif; ?>
                                            <?php if ($as['status'] !== 'rejected'): ?>
                                            <button type="submit" name="status" value="rejected" class="btn btn-sm btn-outline-danger" title="Block Access" onclick="return confirm('Block access for this publisher?')"><i class="fas fa-ban"></i></button>
                                            <?php endif; ?>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- Edit Cap & Rule Modal -->
    <div class="modal fade" id="editRuleModal" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content" style="border-radius: 14px; border: none; overflow: hidden;">
                <form method="post">
                    <input type="hidden" name="edit_rule" value="1">
                    <input type="hidden" name="approval_id" id="editRuleApprovalId" value="">
                    
                    <div class="modal-header bg-primary text-white">
                        <h5 class="modal-title font-weight-bold">
                            <i class="fas fa-sliders-h mr-2"></i>Edit Cap & Access Rule
                        </h5>
                        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    
                    <div class="modal-body p-4">
                        <div class="mb-3 p-3 bg-light rounded border">
                            <div class="mb-1"><small class="text-muted text-uppercase font-weight-bold">Publisher:</small> <strong id="editRulePubName" class="text-dark"></strong></div>
                            <div><small class="text-muted text-uppercase font-weight-bold">Campaign:</small> <strong id="editRuleOfferName" class="text-primary"></strong></div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group mb-3">
                                    <label class="font-weight-bold">Daily Cap Limit</label>
                                    <input type="number" step="1" min="0" name="daily_cap" id="editRuleDailyCap" class="form-control" placeholder="Leave empty for unlimited">
                                    <small class="text-muted">Max volume per day (empty/0 = unlimited)</small>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group mb-3">
                                    <label class="font-weight-bold">Cap Rule Logic</label>
                                    <select name="cap_type" id="editRuleCapType" class="custom-select font-weight-bold">
                                        <option value="conversions">Leads / Conversions per Day</option>
                                        <option value="clicks">Clicks / Traffic per Day</option>
                                    </select>
                                    <small class="text-muted">Choose what metric triggers the cap.</small>
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6" id="editRuleSinglePayoutGroup">
                                <div class="form-group mb-3">
                                    <label class="font-weight-bold">Custom Payout Override</label>
                                    <div class="input-group">
                                        <div class="input-group-prepend"><span class="input-group-text font-weight-bold">$</span></div>
                                        <input type="number" step="0.01" min="0" name="custom_payout" id="editRulePayout" class="form-control" placeholder="Default Payout">
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-12" id="editRuleEventPayoutsGroup" style="display:none;">
                                <div class="form-group mb-3">
                                    <label class="font-weight-bold text-info"><i class="fas fa-layer-group mr-1"></i>Event-Wise Custom Payout Overrides</label>
                                    <div id="editRuleEventPayoutsInputs" class="p-2 bg-light rounded border"></div>
                                    <small class="text-muted">Leave blank on an event to use the campaign's default event payout.</small>
                                </div>
                            </div>
                            <div class="col-md-6" id="editRuleStatusGroup">
                                <div class="form-group mb-3">
                                    <label class="font-weight-bold">Access Status</label>
                                    <select name="status" id="editRuleStatus" class="custom-select font-weight-bold">
                                        <option value="approved">Approved (Traffic Active)</option>
                                        <option value="pending">Pending Review</option>
                                        <option value="rejected">Blocked / Rejected</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="form-group mb-0">
                            <label class="font-weight-bold">Admin Note (Optional)</label>
                            <input type="text" name="notes" id="editRuleNotes" class="form-control" placeholder="e.g. VIP cap increase, traffic testing">
                        </div>
                    </div>
                    
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary font-weight-bold" data-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success font-weight-bold px-4">
                            <i class="fas fa-save mr-1"></i> Save Rule Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <footer class="main-footer">
        <div class="float-right d-none d-sm-inline"><strong>Admin Panel v3.0</strong></div>
        <strong>Copyright &copy; <?php echo date('Y'); ?> <a href="#">Offer on Media</a>.</strong> All rights reserved.
    </footer>
</div>

<!-- SCRIPTS -->
<script src="https://code.jquery.com/jquery-3.6.4.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/js/adminlte.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
function copyLink(elementId) {
    var copyText = document.getElementById(elementId);
    copyText.select();
    copyText.setSelectionRange(0, 99999);
    navigator.clipboard.writeText(copyText.value);
    alert("Tracking link copied to clipboard:\n" + copyText.value);
}

var adminOfferEventsMap = <?php echo json_encode($offerEventsMap); ?>;

function renderEventPayoutInputsHtml(events, overridesMap, currency) {
    var sym = currency === 'INR' ? '₹' : '$';
    var html = '';
    (events || []).forEach(function(ev) {
        var ovr = (overridesMap && overridesMap[ev.id] !== undefined) ? overridesMap[ev.id] : '';
        html += '<div class="input-group input-group-sm mb-2">' +
            '<div class="input-group-prepend"><span class="input-group-text font-weight-bold" style="min-width: 130px;">' + $('<div>').text(ev.event_label + ' (' + ev.event_name + ')').html() + '</span></div>' +
            '<div class="input-group-prepend"><span class="input-group-text">' + sym + '</span></div>' +
            '<input type="number" step="0.01" min="0" name="event_payouts[' + ev.id + ']" class="form-control font-weight-bold" placeholder="Default: ' + parseFloat(ev.payout).toFixed(2) + '" value="' + (ovr !== '' ? ovr : '') + '">' +
            '</div>';
    });
    return html;
}

function syncAdminGrantOfferPayoutFields() {
    var sel = $('#adminOfferSelect').find(':selected');
    var offerId = $('#adminOfferSelect').val();
    var isEv = String(sel.data('event-based') || '0') === '1';
    var curr = sel.data('currency') || 'USD';
    var events = adminOfferEventsMap[offerId] || [];

    if (isEv && events.length > 0) {
        $('#adminSinglePayoutGroup').hide();
        $('#adminEventPayoutsInputs').html(renderEventPayoutInputsHtml(events, null, curr));
        $('#adminEventPayoutsContainer').show();
    } else {
        $('#adminEventPayoutsContainer').hide();
        $('#adminEventPayoutsInputs').html('');
        $('#adminSinglePayoutGroup').show();
    }
}

function openEditRuleModal(rule) {
    $('#editRuleApprovalId').val(rule.id);
    $('#editRulePubName').text('#' + rule.affiliate_id + ' - ' + rule.affiliate_name);
    $('#editRuleOfferName').text('#' + rule.offer_id + ' - ' + rule.offer_name);
    $('#editRuleDailyCap').val(rule.daily_cap !== null && rule.daily_cap !== '' ? rule.daily_cap : '');
    $('#editRuleCapType').val(rule.cap_type || 'conversions');
    $('#editRulePayout').val(rule.payout || '');
    $('#editRuleStatus').val(rule.status || 'approved');
    $('#editRuleNotes').val(rule.notes || '');

    if (rule.is_event_based && rule.events && rule.events.length > 0) {
        $('#editRuleSinglePayoutGroup').hide();
        $('#editRuleStatusGroup').removeClass('col-md-6').addClass('col-md-12');
        $('#editRuleEventPayoutsInputs').html(renderEventPayoutInputsHtml(rule.events, rule.event_overrides || {}, rule.currency || 'USD'));
        $('#editRuleEventPayoutsGroup').show();
    } else {
        $('#editRuleEventPayoutsGroup').hide();
        $('#editRuleEventPayoutsInputs').html('');
        $('#editRuleStatusGroup').removeClass('col-md-12').addClass('col-md-6');
        $('#editRuleSinglePayoutGroup').show();
    }
    $('#editRuleModal').modal('show');
}

$(document).ready(function() {
    $('.select2').select2({
        theme: 'bootstrap4',
        width: '100%',
        allowClear: true
    });

    $('#adminOfferSelect').on('change', syncAdminGrantOfferPayoutFields);
    syncAdminGrantOfferPayoutFields();

    // Dynamic Publisher Chips sync
    function updateAdminPublisherChips() {
        var selectedData = $('#adminPublisherSelect').select2('data') || [];
        var count = selectedData.length;
        $('#adminPubCount').text(count);

        var container = $('#adminSelectedPubsContainer');
        if (count === 0) {
            container.html('<span class="text-muted small font-italic" id="noAdminPubsMsg">No publishers selected yet.</span>');
            return;
        }

        var html = '';
        selectedData.forEach(function(item) {
            html += '<span class="badge badge-primary p-2 d-inline-flex align-items-center" style="font-size: 12px; border-radius: 6px;">' +
                    $('<div>').text(item.text).html() +
                    '<button type="button" class="btn btn-xs text-white p-0 ml-2 btn-remove-admin-tag" data-id="' + item.id + '" style="background:none; border:none; font-weight:bold; font-size:14px; line-height:1;">&times;</button>' +
                    '</span>';
        });
        container.html(html);
    }

    $('#adminPublisherSelect').on('change', function() {
        updateAdminPublisherChips();
    });

    $(document).on('click', '.btn-remove-admin-tag', function(e) {
        e.preventDefault();
        var id = $(this).data('id');
        var currentVals = $('#adminPublisherSelect').val() || [];
        var newVals = currentVals.filter(function(v) { return String(v) !== String(id); });
        $('#adminPublisherSelect').val(newVals).trigger('change');
    });

    $('#btnAdminSelectAllPubs').on('click', function() {
        var allIds = [];
        $('#adminPublisherSelect option').each(function() {
            if ($(this).val()) allIds.push($(this).val());
        });
        $('#adminPublisherSelect').val(allIds).trigger('change');
    });

    $('#btnAdminClearAllPubs').on('click', function() {
        $('#adminPublisherSelect').val([]).trigger('change');
    });

    $('#accessDataTable').DataTable({
        pageLength: 10,
        responsive: true,
        order: [[0, 'desc']]
    });
});
</script>
</body>
</html>
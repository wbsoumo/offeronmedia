<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

define('APP_INIT', true);

require_once __DIR__ . '/../app/core/auth.php';
require_once __DIR__ . '/../app/config/database.php';

require_role('affiliate');

$affiliateId = auth_user_id();
$affiliateName = $_SESSION['user_name'] ?? 'Affiliate';
$offerId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($offerId <= 0) {
    header("Location: offers.php");
    exit;
}

/* -------------------------------------------------
   FETCH OFFER DETAILS & CHECK ACCESSIBILITY (PUBLIC OR APPROVED)
-------------------------------------------------- */
$stmt = $pdo->prepare("
    SELECT 
        o.offer_id,
        o.offer_name,
        o.offer_description,
        o.category,
        o.payout,
        o.currency,
        o.is_event_based,
        o.offer_url,
        o.status AS offer_status,
        o.visibility,
        o.daily_cap,
        aoa.status AS approval_status,
        aoa.custom_payout
    FROM offers o
    LEFT JOIN affiliate_offer_approval aoa 
      ON aoa.offer_id = o.offer_id 
     AND aoa.affiliate_id = ?
    WHERE o.offer_id = ?
    LIMIT 1
");
$stmt->execute([$affiliateId, $offerId]);
$offer = $stmt->fetch(PDO::FETCH_ASSOC);

$offerEvents = !empty($offer['is_event_based']) ? get_offer_events($pdo, $offerId, true) : [];
$affEventPayoutsData = (!empty($offer['is_event_based'])) ? get_affiliate_event_payouts($pdo, $offerId, $affiliateId) : ['by_event_id' => [], 'by_event_name' => []];
$affEventOverrides = $affEventPayoutsData['by_event_id'] ?? [];

$offerStatus = strtolower(trim((string) ($offer['offer_status'] ?? '')));
if (!$offer || $offerStatus === 'archived' || !in_array($offerStatus, ['approved', 'active', 'live'], true)) {
    http_response_code(403);
    die('
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <title>Campaign Unavailable | Offer on Media</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    </head>
    <body class="bg-light d-flex align-items-center justify-content-center" style="min-height: 100vh;">
        <div class="card p-5 shadow text-center" style="max-width: 520px; border-radius: 16px; border: none;">
            <div class="mb-4">
                <span class="d-inline-flex align-items-center justify-content-center bg-secondary text-white rounded-circle" style="width: 72px; height: 72px; font-size: 32px;">
                    <i class="fas fa-box-archive"></i>
                </span>
            </div>
            <h3 class="font-weight-bold text-dark mb-2">Campaign Archived or Inactive</h3>
            <p class="text-muted mb-4">This campaign offer has been archived or is inactive and cannot be opened. Affiliates cannot view or generate links for archived campaigns.</p>
            <a href="offers.php" class="btn btn-primary font-weight-bold px-4 py-2"><i class="fas fa-arrow-left mr-2"></i>Back to Active Campaigns</a>
        </div>
    </body>
    </html>
    ');
}

$visibility = normalize_offer_visibility($offer['visibility'] ?? 'public');
$appStatus = strtolower(trim((string) ($offer['approval_status'] ?? '')));

// Rejection Gate: If affiliate is rejected or blocked for this offer, deny access
if (in_array($appStatus, ['rejected', 'blocked', 'suspended'], true)) {
    http_response_code(403);
    die('
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <title>Offer Access Denied | Affiliate Hub</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    </head>
    <body class="bg-light d-flex align-items-center justify-content-center" style="min-height: 100vh;">
        <div class="card p-5 shadow text-center" style="max-width: 520px; border-radius: 16px; border: none;">
            <div class="mb-4">
                <span class="d-inline-flex align-items-center justify-content-center bg-danger text-white rounded-circle" style="width: 72px; height: 72px; font-size: 32px;">
                    <i class="fas fa-ban"></i>
                </span>
            </div>
            <h3 class="font-weight-bold text-dark mb-2">Campaign Access Rejected</h3>
            <p class="text-muted mb-4">
                Your permission to run this offer (#' . $offerId . ' - ' . htmlspecialchars($offer['offer_name']) . ') has been rejected or revoked by the network administrator. Live tracking links are deactivated.
            </p>
            <div>
                <a href="offers.php" class="btn btn-primary font-weight-bold px-4 py-2">
                    <i class="fas fa-arrow-left mr-1"></i> Back to My Offers
                </a>
            </div>
        </div>
    </body>
    </html>
    ');
}

$isApproved = ($visibility === 'public' || $appStatus === 'approved');

// Private Offer Gate: Unapproved affiliates cannot access or view private campaigns
if ($visibility === 'private' && $appStatus !== 'approved') {
    http_response_code(403);
    die('
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <title>Private Campaign Restricted | Affiliate Hub</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    </head>
    <body class="bg-light d-flex align-items-center justify-content-center" style="min-height: 100vh;">
        <div class="card p-5 shadow text-center" style="max-width: 520px; border-radius: 16px; border: none;">
            <div class="mb-4">
                <span class="d-inline-flex align-items-center justify-content-center bg-danger text-white rounded-circle" style="width: 72px; height: 72px; font-size: 32px;">
                    <i class="fas fa-lock"></i>
                </span>
            </div>
            <h3 class="font-weight-bold text-dark mb-2">Private Campaign Offer</h3>
            <p class="text-muted mb-4">
                This campaign offer is private and only available to selected publishers. Access must be granted directly by your dedicated Account Manager or Network Admin.
            </p>
            <div>
                <a href="offers.php" class="btn btn-primary font-weight-bold px-4 py-2">
                    <i class="fas fa-arrow-left mr-1"></i> Back to My Offers
                </a>
            </div>
        </div>
    </body>
    </html>
    ');
}

/* -------------------------------------------------
   FETCH PUBLISHER STATS FOR THIS OFFER
-------------------------------------------------- */
$statsStmt = $pdo->prepare("
    SELECT 
        COUNT(DISTINCT c.click_id) AS total_clicks,
        SUM(CASE WHEN cv.status = 'approved' THEN 1 ELSE 0 END) AS total_conversions,
        IFNULL(SUM(CASE WHEN cv.status = 'approved' THEN cv.payout ELSE 0 END), 0) AS total_earned
    FROM clicks c
    LEFT JOIN conversions cv ON cv.click_id = c.click_id AND cv.affiliate_id = ?
    WHERE c.offer_id = ? AND c.affiliate_id = ?
");
$statsStmt->execute([$affiliateId, $offerId, $affiliateId]);
$pStats = $statsStmt->fetch(PDO::FETCH_ASSOC);

$totalClicks = (int) ($pStats['total_clicks'] ?? 0);
$totalConversions = (int) ($pStats['total_conversions'] ?? 0);
$totalEarned = (float) ($pStats['total_earned'] ?? 0);
$cr = $totalClicks > 0 ? number_format(($totalConversions / $totalClicks) * 100, 2) : '0.00';
$epc = $totalClicks > 0 ? number_format($totalEarned / $totalClicks, 2) : '0.00';

/* -------------------------------------------------
   GENERATE PRIMARY TRACKING URL
-------------------------------------------------- */
$trackingUrl = "https://offeronmedia.com/click.php?offer_id={$offerId}&aff_id={$affiliateId}";
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>#<?php echo $offer['offer_id']; ?> - <?php echo htmlspecialchars($offer['offer_name']); ?> | Affiliate Portal
    </title>

    <!-- Google Font -->
    <link rel="stylesheet"
        href="https://fonts.googleapis.com/css?family=Source+Sans+Pro:300,400,400i,600,700&display=fallback">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- AdminLTE 3 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">

    <style>
        .card-custom {
            border-radius: 12px;
            border: none;
            box-shadow: 0 4px 18px rgba(0, 0, 0, 0.06);
            margin-bottom: 25px;
            background: #ffffff;
        }

        .hero-banner {
            background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
            border-radius: 12px;
            padding: 25px 30px;
            color: #ffffff;
            margin-bottom: 25px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.15);
        }

        .stat-card-custom {
            border-radius: 12px;
            background: #ffffff;
            padding: 20px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.03);
            text-align: center;
            margin-bottom: 15px;
        }

        .stat-card-custom .stat-number {
            font-size: 24px;
            font-weight: 800;
            color: #1e293b;
        }

        .stat-card-custom .stat-label {
            font-size: 11px;
            font-weight: 600;
            color: #64748b;
            text-transform: uppercase;
        }

        .url-box {
            background: #0f172a;
            color: #38bdf8;
            padding: 15px 20px;
            border-radius: 10px;
            font-family: monospace;
            font-size: 15px;
            word-break: break-all;
            border: 1px solid #334155;
        }
    </style>
</head>

<body class="hold-transition sidebar-mini layout-fixed">
    <div class="wrapper">

        <!-- Navbar -->
        <nav class="main-header navbar navbar-expand navbar-white navbar-light">
            <ul class="navbar-nav">
                <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#"><i class="fas fa-bars"></i></a>
                </li>
                <li class="nav-item d-none d-sm-inline-block"><a href="dashboard.php" class="nav-link">Dashboard</a>
                </li>
                <li class="nav-item d-none d-sm-inline-block"><a href="offers.php" class="nav-link">All Campaigns</a>
                </li>
                <li class="nav-item d-none d-sm-inline-block"><a href="#" class="nav-link active">Offer Details</a></li>
            </ul>
            <ul class="navbar-nav ml-auto">
                <li class="nav-item">
                    <a class="nav-link text-danger font-weight-bold" href="../logout.php"><i
                            class="fas fa-sign-out-alt mr-1"></i> Logout</a>
                </li>
            </ul>
        </nav>

        <!-- Sidebar -->
        <aside class="main-sidebar sidebar-dark-primary elevation-4">
            <a href="dashboard.php" class="brand-link text-center">
                <span class="brand-text font-weight-light" style="font-size: 1.4rem;">
                    <i class="fas fa-rocket mr-2"></i><strong>Offer on Media</strong>
                </span>
            </a>

            <div class="sidebar">
                <nav class="mt-2">
                    <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu">
                        <li class="nav-item">
                            <a href="dashboard.php" class="nav-link">
                                <i class="nav-icon fas fa-tachometer-alt"></i>
                                <p>Dashboard</p>
                            </a>
                        </li>

                        <li class="nav-header">CAMPAIGNS</li>
                        <li class="nav-item">
                            <a href="offers.php" class="nav-link active">
                                <i class="nav-icon fas fa-gift"></i>
                                <p>All Campaigns</p>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="approved_offers.php" class="nav-link">
                                <i class="nav-icon fas fa-check-circle"></i>
                                <p>My Approved Offers</p>
                            </a>
                        </li>

                        <li class="nav-header">ANALYTICS & LOGS</li>
                        <li class="nav-item">
                            <a href="clicks.php" class="nav-link">
                                <i class="nav-icon fas fa-mouse-pointer"></i>
                                <p>Click Logs</p>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="reports.php" class="nav-link">
                                <i class="nav-icon fas fa-chart-line"></i>
                                <p>Performance & Conversions</p>
                            </a>
                        </li>

                        <li class="nav-header">TOOLS & POSTBACKS</li>
                        <li class="nav-item">
                            <a href="link-builder.php" class="nav-link">
                                <i class="nav-icon fas fa-link"></i>
                                <p>Link Builder</p>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="postback.php" class="nav-link">
                                <i class="nav-icon fas fa-code"></i>
                                <p>Postback Settings</p>
                            </a>
                        </li>

                        <li class="nav-header">ACCOUNT</li>
                        <li class="nav-item">
                            <a href="profile.php" class="nav-link">
                                <i class="nav-icon fas fa-user-cog"></i>
                                <p>Profile & Payments</p>
                            </a>
                        </li>
                    </ul>
                </nav>
            </div>
        </aside>

        <!-- Content Wrapper -->
        <div class="content-wrapper">
            <div class="content-header">
                <div class="container-fluid">
                    <div class="row mb-2">
                        <div class="col-sm-6">
                            <h1 class="m-0 font-weight-bold">Campaign Details</h1>
                        </div>
                        <div class="col-sm-6">
                            <ol class="breadcrumb float-sm-right">
                                <li class="breadcrumb-item"><a href="dashboard.php">Home</a></li>
                                <li class="breadcrumb-item"><a href="offers.php">Offers</a></li>
                                <li class="breadcrumb-item active">#<?php echo $offer['offer_id']; ?></li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

            <div class="content">
                <div class="container-fluid">

                    <?php if (!empty($_GET['requested'])): ?>
                        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
                            <i class="fas fa-check-circle mr-2"></i><strong>Request Submitted!</strong> Your request to
                            promote this campaign has been sent to the Admin and your Account Manager. Once approved, your
                            tracking link will unlock automatically.
                            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
                        </div>
                    <?php elseif (!empty($_GET['already_requested'])): ?>
                        <div class="alert alert-info alert-dismissible fade show shadow-sm" role="alert">
                            <i class="fas fa-clock mr-2"></i><strong>Pending Approval:</strong> You have already submitted a
                            request for this campaign. Please wait for Admin or Account Manager approval.
                            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
                        </div>
                    <?php elseif (!empty($_GET['error'])): ?>
                        <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
                            <i class="fas fa-exclamation-triangle mr-2"></i><?php echo htmlspecialchars($_GET['error']); ?>
                            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
                        </div>
                    <?php endif; ?>

                    <!-- Hero Banner -->
                    <div class="hero-banner">
                        <div class="d-flex justify-content-between align-items-center flex-wrap">
                            <div>
                                <span
                                    class="badge badge-info p-2 mb-2"><?php echo htmlspecialchars($offer['category'] ?: 'General'); ?></span>
                                <h2 class="font-weight-bold mb-1">#<?php echo $offer['offer_id']; ?> -
                                    <?php echo htmlspecialchars($offer['offer_name']); ?>
                                </h2>
                                <p class="mb-0 text-white-50">
                                    <?php echo htmlspecialchars($offer['offer_description'] ?: 'High converting campaign offer with instant postback tracking.'); ?>
                                </p>
                            </div>
                            <div class="mt-3 mt-md-0 text-right">
                                <?php if (!empty($offer['is_event_based'])): ?>
                                    <span class="badge badge-info mb-1">Event-Based Campaign (<?php echo count($offerEvents); ?> Goals)</span>
                                    <span class="d-block text-white-50 small">Event Payout Range</span>
                                    <h3 class="font-weight-bold text-success mb-0">
                                        <?php echo htmlspecialchars(format_offer_payout_summary($offer, $offerEvents, $affEventOverrides)); ?> <?php echo htmlspecialchars($offer['currency'] ?? 'USD'); ?>
                                    </h3>
                                <?php else:
                                    $effOfferPayout = ($offer['custom_payout'] !== null && $offer['custom_payout'] !== '') ? (float)$offer['custom_payout'] : (float)$offer['payout'];
                                ?>
                                    <span class="d-block text-white-50 small">Payout Rate</span>
                                    <h2 class="font-weight-bold text-success mb-0">
                                        <?php echo format_currency($effOfferPayout, $offer['currency'] ?? 'USD'); ?> <?php echo htmlspecialchars($offer['currency'] ?? 'USD'); ?>
                                    </h2>
                                    <?php if ($offer['custom_payout'] !== null && $offer['custom_payout'] !== ''): ?>
                                        <span class="badge badge-primary mt-1">Custom Override Applied</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Performance Stats Bar -->
                    <div class="row mb-4 stat-boxes-row">
                        <div class="col-6 col-md-3">
                            <div class="stat-card-custom">
                                <div class="stat-number text-primary"><?php echo number_format($totalClicks); ?></div>
                                <div class="stat-label">Total Clicks</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="stat-card-custom">
                                <div class="stat-number text-success"><?php echo number_format($totalConversions); ?>
                                </div>
                                <div class="stat-label">Conversions</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="stat-card-custom">
                                <div class="stat-number text-info"><?php echo $cr; ?>%</div>
                                <div class="stat-label">Conversion Rate</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="stat-card-custom">
                                <div class="stat-number text-success">$<?php echo number_format($totalEarned, 2); ?>
                                </div>
                                <div class="stat-label">Earned Payout</div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <!-- Tracking Link Generator -->
                        <div class="col-lg-7">
                            <div class="card card-custom p-4">
                                <h4 class="font-weight-bold text-primary mb-3"><i class="fas fa-link mr-2"></i>Your S2S
                                    Tracking Link</h4>

                                <?php if ($isApproved): ?>
                                    <label class="font-weight-bold small text-muted">Primary Target Tracking URL:</label>
                                    <div class="url-box mb-3" id="trackingUrlText">
                                        <?php echo htmlspecialchars($trackingUrl); ?>
                                    </div>

                                    <div class="d-flex mb-3">
                                        <button class="btn btn-success font-weight-bold mr-2 flex-grow-1 py-2"
                                            onclick="copyToClipboard()">
                                            <i class="fas fa-clipboard mr-1"></i> Copy Tracking Link
                                        </button>
                                        <a href="<?php echo htmlspecialchars($trackingUrl); ?>" target="_blank"
                                            class="btn btn-outline-primary font-weight-bold py-2">
                                            <i class="fas fa-external-link-alt mr-1"></i> Test Link
                                        </a>
                                    </div>

                                    <hr>
                                    <h5 class="font-weight-bold text-dark mb-2"><i
                                            class="fas fa-sliders-h text-info mr-1"></i> Add Custom SubIDs & Sub-Affiliate
                                        ID</h5>
                                    <div class="form-group mb-2">
                                        <input type="text" id="subAffIdInput" class="form-control"
                                            placeholder="Enter sub_aff_id / sub_aff (e.g. sub_publisher_01)"
                                            oninput="updateTrackingUrl()">
                                    </div>
                                    <div class="form-group mb-2">
                                        <input type="text" id="sub1Input" class="form-control"
                                            placeholder="Enter sub1 (e.g. facebook)" oninput="updateTrackingUrl()">
                                    </div>
                                    <div class="form-group mb-2">
                                        <input type="text" id="sub2Input" class="form-control"
                                            placeholder="Enter sub2 (e.g. campaign_01)" oninput="updateTrackingUrl()">
                                    </div>
                                <?php elseif ($appStatus === 'pending'): ?>
                                    <div class="alert alert-info p-4 mb-0" style="border-radius: 10px;">
                                        <h5 class="font-weight-bold mb-2"><i class="fas fa-clock mr-2"></i> Approval Pending
                                        </h5>
                                        <p class="mb-2">Your request to run this campaign is currently awaiting approval
                                            from the Network Admin or your Account Manager.</p>
                                        <p class="mb-0 small">Once approved, your S2S tracking link will appear right here
                                            and you can start sending traffic.</p>
                                    </div>
                                <?php else: ?>
                                    <div class="alert alert-warning p-4 mb-0" style="border-radius: 10px;">
                                        <h5 class="font-weight-bold mb-2"><i class="fas fa-user-check mr-2"></i> Approval
                                            Required</h5>
                                        <p class="mb-3">This campaign requires approval from the Network Admin or your
                                            Account Manager before you can access tracking links and start traffic.</p>
                                        <form method="post" action="request_offer.php">
                                            <input type="hidden" name="offer_id" value="<?php echo $offerId; ?>">
                                            <input type="hidden" name="redirect" value="view">
                                            <div class="form-group mb-3">
                                                <label class="font-weight-bold small text-dark">Traffic Source / Promotion
                                                    Note (Optional)</label>
                                                <input type="text" name="notes" class="form-control"
                                                    placeholder="e.g. Facebook Ads / Push Traffic, 50 leads/day">
                                            </div>
                                            <button type="submit" class="btn btn-warning font-weight-bold px-4">
                                                <i class="fas fa-paper-plane mr-1"></i> Request Access
                                            </button>
                                        </form>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Offer Specifications -->
                        <div class="col-lg-5">
                            <div class="card card-custom p-4">
                                <h4 class="font-weight-bold text-dark mb-3"><i
                                        class="fas fa-info-circle mr-2"></i>Campaign Specifications</h4>

                                <table class="table table-sm borderless">
                                    <tr>
                                        <th class="text-muted font-weight-normal">Offer ID:</th>
                                        <td class="font-weight-bold">#<?php echo $offer['offer_id']; ?></td>
                                    </tr>
                                    <tr>
                                        <th class="text-muted font-weight-normal">Category:</th>
                                        <td><span
                                                class="badge badge-info p-2"><?php echo htmlspecialchars($offer['category'] ?: 'General'); ?></span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th class="text-muted font-weight-normal">Daily Cap Limit:</th>
                                        <td class="font-weight-bold text-dark">
                                            <?php echo $offer['daily_cap'] ? number_format($offer['daily_cap']) . ' leads/day' : 'Unlimited'; ?>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th class="text-muted font-weight-normal">Access Visibility:</th>
                                        <td>
                                            <?php $visMeta = get_offer_visibility_meta($offer['visibility'] ?? 'public'); ?>
                                            <span class="badge badge-<?php echo $visMeta['badge']; ?> p-2">
                                                <i class="fas <?php echo $visMeta['icon']; ?> mr-1"></i>
                                                <?php echo htmlspecialchars($visMeta['label']); ?>
                                            </span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th class="text-muted font-weight-normal">Conversion Mode:</th>
                                        <td>
                                            <?php if (!empty($offer['is_event_based'])): ?>
                                                <span class="badge badge-primary p-2"><i class="fas fa-layer-group mr-1"></i> Event-Based (Multi-Goal)</span>
                                            <?php else: ?>
                                                <span class="badge badge-light border p-2">Standard (Single Conversion)</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                </table>
                            </div>

                            <?php if (!empty($offer['is_event_based']) && !empty($offerEvents)): ?>
                            <div class="card card-custom p-4">
                                <h5 class="font-weight-bold text-primary mb-2"><i class="fas fa-bullseye mr-2"></i>Campaign Goals &amp; Event Payouts</h5>
                                <p class="text-muted small mb-3">Each goal converts independently per click when the advertiser fires <code>&amp;event=TOKEN</code>. Pass <code>{event}</code> in your postback URL to receive the exact goal name.</p>
                                <div class="table-responsive">
                                    <table class="table table-sm table-hover mb-0">
                                        <thead class="thead-light">
                                            <tr>
                                                <th>Goal</th>
                                                <th>Event Token</th>
                                                <th class="text-right">Your Payout</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($offerEvents as $ev):
                                                $evId = (int)$ev['id'];
                                                $hasOv = isset($affEventOverrides[$evId]);
                                                $effEvPayout = $hasOv ? (float)$affEventOverrides[$evId] : (float)$ev['payout'];
                                            ?>
                                            <tr>
                                                <td>
                                                    <strong><?php echo htmlspecialchars($ev['event_label']); ?></strong>
                                                    <?php if (!empty($ev['is_default'])): ?>
                                                        <span class="badge badge-light border ml-1">Default</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><code><?php echo htmlspecialchars($ev['event_name']); ?></code></td>
                                                <td class="text-right">
                                                    <strong class="text-success"><?php echo format_currency($effEvPayout, $offer['currency'] ?? 'USD'); ?></strong>
                                                    <?php if ($hasOv): ?>
                                                        <small class="d-block text-primary font-weight-bold">Custom Rate</small>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                </div>
            </div>
        </div>

        <footer class="main-footer">
            <div class="float-right d-none d-sm-inline"><strong>Affiliate Portal v3.0</strong></div>
            <strong>Copyright &copy; <?php echo date('Y'); ?> <a href="#">Offer on Media</a>.</strong> All rights
            reserved.
        </footer>
    </div>

    <!-- SCRIPTS -->
    <script src="https://code.jquery.com/jquery-3.6.4.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/js/adminlte.min.js"></script>
    <script>
        var baseUrl = "<?php echo $trackingUrl; ?>";

        function updateTrackingUrl() {
            var sa = document.getElementById('subAffIdInput').value.trim();
            var s1 = document.getElementById('sub1Input').value.trim();
            var s2 = document.getElementById('sub2Input').value.trim();
            var finalUrl = baseUrl;
            if (sa !== '') finalUrl += '&sub_aff_id=' + encodeURIComponent(sa);
            if (s1 !== '') finalUrl += '&sub1=' + encodeURIComponent(s1);
            if (s2 !== '') finalUrl += '&sub2=' + encodeURIComponent(s2);
            document.getElementById('trackingUrlText').innerText = finalUrl;
        }

        function copyToClipboard() {
            var text = document.getElementById('trackingUrlText').innerText;
            navigator.clipboard.writeText(text).then(function () {
                alert('Tracking link copied to clipboard!');
            });
        }
    </script>
</body>

</html>
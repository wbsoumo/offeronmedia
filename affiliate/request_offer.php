<?php
define('APP_INIT', true);

require_once __DIR__ . '/../app/core/auth.php';
require_once __DIR__ . '/../app/config/database.php';

require_role('affiliate');

$affiliateId = auth_user_id();
$offerId     = isset($_POST['offer_id']) ? (int)$_POST['offer_id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
$redirectTo  = ($_POST['redirect'] ?? $_GET['redirect'] ?? 'view');
$notes       = trim((string)($_POST['notes'] ?? ''));

$redirectBase = ($redirectTo === 'offers') ? 'offers.php' : "offer_view.php?id={$offerId}";
$sep = (strpos($redirectBase, '?') !== false) ? '&' : '?';

if ($offerId <= 0) {
    header('Location: offers.php?error=' . urlencode('Invalid campaign selected.'));
    exit;
}

// Check if offer exists, is active/approved, and check visibility
$offerCheck = $pdo->prepare("
    SELECT offer_id, offer_name, status, visibility
    FROM offers
    WHERE offer_id = :oid
    LIMIT 1
");
$offerCheck->execute(['oid' => $offerId]);
$offer = $offerCheck->fetch(PDO::FETCH_ASSOC);

$offerStatus = strtolower(trim((string)($offer['status'] ?? '')));
if (!$offer || $offerStatus === 'archived' || !in_array($offerStatus, ['approved', 'active', 'live'], true)) {
    header('Location: offers.php?error=' . urlencode('This campaign is not available for requests.'));
    exit;
}

$visibility = normalize_offer_visibility($offer['visibility'] ?? 'public');
if ($visibility === 'private') {
    header('Location: offers.php?error=' . urlencode('This campaign is private and can only be assigned by an Admin or your Account Manager.'));
    exit;
}

if ($visibility === 'public') {
    header("Location: offer_view.php?id={$offerId}");
    exit;
}

// Check if already applied or assigned
$check = $pdo->prepare("
    SELECT id, status
    FROM affiliate_offer_approval
    WHERE affiliate_id = :aid
      AND offer_id = :oid
    LIMIT 1
");
$check->execute([
    'aid' => $affiliateId,
    'oid' => $offerId
]);
$existing = $check->fetch(PDO::FETCH_ASSOC);

if ($existing) {
    $existingStatus = strtolower(trim((string)$existing['status']));
    if ($existingStatus === 'approved') {
        header("Location: offer_view.php?id={$offerId}");
        exit;
    }
    if (in_array($existingStatus, ['rejected', 'blocked', 'suspended'], true)) {
        header('Location: offers.php?error=' . urlencode('Your access to this campaign has been rejected or blocked.'));
        exit;
    }
    header("Location: {$redirectBase}{$sep}already_requested=1");
    exit;
}

// Insert pending approval request
$aoaCols = [];
try {
    $aoaCols = $pdo->query("SHOW COLUMNS FROM affiliate_offer_approval")->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {}

$cols = ['affiliate_id', 'offer_id', 'status'];
$vals = [':aid', ':oid', "'pending'"];
$params = [
    'aid' => $affiliateId,
    'oid' => $offerId
];

if ($notes !== '' && in_array('notes', $aoaCols, true)) {
    $cols[] = 'notes';
    $vals[] = ':notes';
    $params['notes'] = mb_substr($notes, 0, 500);
}
if (in_array('created_by', $aoaCols, true)) {
    $cols[] = 'created_by';
    $vals[] = ':created_by';
    $params['created_by'] = 'Affiliate Request';
}
if (in_array('created_at', $aoaCols, true)) {
    $cols[] = 'created_at';
    $vals[] = 'NOW()';
}

$insert = $pdo->prepare("INSERT INTO affiliate_offer_approval (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ")");
$insert->execute($params);

header("Location: {$redirectBase}{$sep}requested=1");
exit;

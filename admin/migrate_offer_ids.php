<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

define('APP_INIT', true);
require_once __DIR__ . '/../app/core/auth.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/services/OfferIdMigrationService.php';

require_role('admin');

$message = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_offer_id_migration'])) {
    try {
        // Allow explicit re-check / shift of any remaining offers <= 10000 if requested
        $pdo->prepare("DELETE FROM `schema_migrations` WHERE `migration_key` = ?")->execute(['shift_offer_ids_after_10000']);
        $res = ensure_offer_ids_above_10000($pdo);
        $message = 'Migration executed: ' . json_encode($res);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
} else {
    try {
        $autoRes = ensure_offer_ids_above_10000($pdo);
        if (($autoRes['status'] ?? '') === 'applied') {
            $message = 'Auto-migration applied cleanly: ' . json_encode($autoRes);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$stats = $pdo->query("
    SELECT
        COUNT(*) AS total_offers,
        SUM(CASE WHEN offer_id <= 10000 THEN 1 ELSE 0 END) AS legacy_count,
        COALESCE(MIN(offer_id), 0) AS min_id,
        COALESCE(MAX(offer_id), 0) AS max_id
    FROM `offers`
")->fetch(PDO::FETCH_ASSOC);

$statusRow = $pdo->query("SHOW TABLE STATUS LIKE 'offers'")->fetch(PDO::FETCH_ASSOC);
$autoInc = $statusRow['Auto_increment'] ?? 'N/A';

$sampleOffers = $pdo->query("SELECT offer_id, offer_name, status, visibility FROM offers ORDER BY offer_id ASC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Offer ID Migration (>10,000) | Admin Console</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-light p-4">
<div class="container" style="max-width: 900px;">
    <div class="card shadow-sm">
        <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
            <h4 class="mb-0"><i class="fas fa-database mr-2"></i>Offer ID &gt; 10,000 Migration Status</h4>
            <a href="offers.php" class="btn btn-sm btn-light text-dark font-weight-bold">Back to Campaigns</a>
        </div>
        <div class="card-body">
            <?php if ($message): ?>
                <div class="alert alert-success"><?php echo htmlspecialchars($message); ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-danger"><strong>Error:</strong> <?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <div class="row text-center mb-4">
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold mb-0"><?php echo (int)($stats['total_offers'] ?? 0); ?></div>
                        <small class="text-muted">Total Offers</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold mb-0 <?php echo ((int)($stats['legacy_count'] ?? 0) > 0) ? 'text-danger' : 'text-success'; ?>">
                            <?php echo (int)($stats['legacy_count'] ?? 0); ?>
                        </div>
                        <small class="text-muted">IDs &le; 10,000</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold mb-0"><?php echo (int)($stats['min_id'] ?? 0); ?> .. <?php echo (int)($stats['max_id'] ?? 0); ?></div>
                        <small class="text-muted">Current ID Range</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold text-primary mb-0"><?php echo htmlspecialchars((string)$autoInc); ?></div>
                        <small class="text-muted">Next AUTO_INCREMENT</small>
                    </div>
                </div>
            </div>

            <?php if ((int)($stats['legacy_count'] ?? 0) > 0): ?>
            <form method="post" class="mb-4">
                <button type="submit" name="run_offer_id_migration" value="1" class="btn btn-danger font-weight-bold">
                    <i class="fas fa-play mr-1"></i> Shift All Offers &le; 10,000 Now
                </button>
            </form>
            <?php else: ?>
                <div class="alert alert-info mb-4">
                    <i class="fas fa-check-circle mr-1"></i> All offers are already &gt; 10,000 and next campaign will start at <strong>#<?php echo htmlspecialchars((string)$autoInc); ?></strong>.
                </div>
            <?php endif; ?>

            <h5 class="font-weight-bold">Current Offers (First 25)</h5>
            <table class="table table-sm table-bordered bg-white mb-0">
                <thead class="thead-light">
                    <tr><th>Offer ID</th><th>Campaign Name</th><th>Status</th><th>Visibility</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($sampleOffers as $row): ?>
                    <tr>
                        <td><strong>#<?php echo (int)$row['offer_id']; ?></strong></td>
                        <td><?php echo htmlspecialchars($row['offer_name']); ?></td>
                        <td><?php echo htmlspecialchars($row['status']); ?></td>
                        <td><?php echo htmlspecialchars($row['visibility']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>

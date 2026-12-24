<?php
/**
 * Offer Events & Event-Wise Postback / Payout Service
 * Shared across Admin, Manager, Advertiser, Affiliate portals and postback.php.
 */

if (!defined('APP_INIT')) {
    die('Direct access not allowed');
}

/**
 * Normalize an event/goal slug (lowercase a-z, 0-9, underscore, hyphen).
 */
function normalize_event_slug($raw)
{
    $slug = strtolower(trim((string)$raw));
    $slug = preg_replace('/[\s]+/', '_', $slug);
    $slug = preg_replace('/[^a-z0-9_-]/', '', $slug);
    $slug = trim((string)$slug, '_-');
    return substr((string)$slug, 0, 100);
}

/**
 * Fetch defined events/goals for a single offer.
 */
function get_offer_events(PDO $pdo, $offerId, $activeOnly = false)
{
    $offerId = (int)$offerId;
    if ($offerId <= 0) {
        return [];
    }

    try {
        $sql = "SELECT id, offer_id, event_name, event_label, revenue, payout, is_default, status, created_at, updated_at
                FROM offer_events
                WHERE offer_id = ?";
        if ($activeOnly) {
            $sql .= " AND status = 'active'";
        }
        $sql .= " ORDER BY is_default DESC, id ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$offerId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Fetch events grouped by offer_id for a list of offer IDs.
 */
function get_events_for_offers(PDO $pdo, array $offerIds, $activeOnly = false)
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $offerIds))));
    if (empty($ids)) {
        return [];
    }

    try {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT id, offer_id, event_name, event_label, revenue, payout, is_default, status
                FROM offer_events
                WHERE offer_id IN ($placeholders)";
        if ($activeOnly) {
            $sql .= " AND status = 'active'";
        }
        $sql .= " ORDER BY is_default DESC, id ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($ids);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int)$row['offer_id']][] = $row;
        }
        return $grouped;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Parse event repeater arrays posted from Offer Create/Edit forms.
 */
function parse_posted_offer_events(array $post)
{
    $names     = $post['event_name'] ?? [];
    $labels    = $post['event_label'] ?? [];
    $revs      = $post['event_revenue'] ?? [];
    $pays      = $post['event_payout'] ?? [];
    $statuses  = $post['event_status'] ?? [];
    $defIndex  = isset($post['event_default']) ? (string)$post['event_default'] : '0';

    if (!is_array($names)) {
        return [];
    }

    $events = [];
    $seen = [];
    $count = max(count($names), count($labels), count($revs), count($pays));

    for ($i = 0; $i < $count; $i++) {
        $rawLabel = trim((string)($labels[$i] ?? ''));
        $rawName  = trim((string)($names[$i] ?? ''));
        $slug     = normalize_event_slug($rawName !== '' ? $rawName : $rawLabel);
        $rev      = isset($revs[$i]) && $revs[$i] !== '' ? (float)$revs[$i] : 0.0;
        $pay      = isset($pays[$i]) && $pays[$i] !== '' ? (float)$pays[$i] : 0.0;
        $status   = (isset($statuses[$i]) && strtolower((string)$statuses[$i]) === 'paused') ? 'paused' : 'active';

        if ($slug === '' && $rawLabel === '' && $rev <= 0 && $pay <= 0) {
            continue;
        }
        if ($slug === '') {
            continue;
        }
        if (isset($seen[$slug])) {
            continue;
        }
        $seen[$slug] = true;

        $events[] = [
            'event_name'  => $slug,
            'event_label' => $rawLabel !== '' ? $rawLabel : ucwords(str_replace(['_', '-'], ' ', $slug)),
            'revenue'     => round($rev, 2),
            'payout'      => round($pay, 2),
            'status'      => $status,
            'is_default'  => ((string)$i === $defIndex) ? 1 : 0,
        ];
    }

    if (!empty($events)) {
        $hasDefault = false;
        foreach ($events as $ev) {
            if (!empty($ev['is_default'])) {
                $hasDefault = true;
                break;
            }
        }
        if (!$hasDefault) {
            $events[0]['is_default'] = 1;
        }
    }

    return $events;
}

/**
 * Validate parsed event rows against payout rules. Returns error string or null.
 */
function validate_offer_events(array $events, $payoutType = 'cpa')
{
    if (empty($events)) {
        return 'Event-based campaigns require at least one Goal / Event with a valid Event Token.';
    }

    foreach ($events as $idx => $ev) {
        $num = $idx + 1;
        if ($ev['event_name'] === '') {
            return "Event #{$num}: Event Token is required (letters, numbers, underscores).";
        }
        if ($ev['revenue'] <= 0) {
            return "Event '{$ev['event_label']}': Revenue must be greater than zero.";
        }
        if ($ev['payout'] < 0) {
            return "Event '{$ev['event_label']}': Payout cannot be negative.";
        }
        if ($payoutType !== 'revshare' && $ev['payout'] > $ev['revenue']) {
            return "Event '{$ev['event_label']}': Affiliate payout cannot exceed advertiser revenue.";
        }
        if ($payoutType === 'revshare' && $ev['payout'] > 100) {
            return "Event '{$ev['event_label']}': Revenue share percentage cannot exceed 100%.";
        }
    }

    return null;
}

/**
 * Save offer event mode and upsert/sync rows in offer_events.
 */
function save_offer_events(PDO $pdo, $offerId, $isEventBased, array $events)
{
    $offerId = (int)$offerId;
    if ($offerId <= 0) {
        return;
    }

    $isEventBased = $isEventBased ? 1 : 0;
    $pdo->prepare("UPDATE offers SET is_event_based = ? WHERE offer_id = ?")->execute([$isEventBased, $offerId]);

    if (!$isEventBased) {
        return;
    }

    $existingStmt = $pdo->prepare("SELECT id, event_name FROM offer_events WHERE offer_id = ?");
    $existingStmt->execute([$offerId]);
    $existingBySlug = [];
    foreach ($existingStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $existingBySlug[$row['event_name']] = (int)$row['id'];
    }

    $keptSlugs = [];
    $updStmt = $pdo->prepare("
        UPDATE offer_events
        SET event_label = ?, revenue = ?, payout = ?, is_default = ?, status = ?, updated_at = NOW()
        WHERE id = ?
    ");
    $insStmt = $pdo->prepare("
        INSERT INTO offer_events (offer_id, event_name, event_label, revenue, payout, is_default, status, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
    ");

    foreach ($events as $ev) {
        $slug = $ev['event_name'];
        $keptSlugs[] = $slug;
        if (isset($existingBySlug[$slug])) {
            $updStmt->execute([
                $ev['event_label'],
                $ev['revenue'],
                $ev['payout'],
                $ev['is_default'],
                $ev['status'],
                $existingBySlug[$slug]
            ]);
        } else {
            $insStmt->execute([
                $offerId,
                $slug,
                $ev['event_label'],
                $ev['revenue'],
                $ev['payout'],
                $ev['is_default'],
                $ev['status']
            ]);
        }
    }

    // Delete removed events and their affiliate custom overrides
    foreach ($existingBySlug as $slug => $evId) {
        if (!in_array($slug, $keptSlugs, true)) {
            $pdo->prepare("DELETE FROM affiliate_event_payouts WHERE offer_id = ? AND event_id = ?")->execute([$offerId, $evId]);
            $pdo->prepare("DELETE FROM offer_events WHERE id = ?")->execute([$evId]);
        }
    }
}

/**
 * Fetch affiliate custom event payout overrides for an (offer_id, affiliate_id) pair.
 * Returns ['by_event_id' => [...], 'by_event_name' => [...]].
 */
function get_affiliate_event_payouts(PDO $pdo, $offerId, $affiliateId)
{
    $offerId = (int)$offerId;
    $affiliateId = (int)$affiliateId;
    $result = ['by_event_id' => [], 'by_event_name' => []];
    if ($offerId <= 0 || $affiliateId <= 0) {
        return $result;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT event_id, event_name, custom_payout
            FROM affiliate_event_payouts
            WHERE offer_id = ? AND affiliate_id = ?
        ");
        $stmt->execute([$offerId, $affiliateId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result['by_event_id'][(int)$row['event_id']] = (float)$row['custom_payout'];
            $result['by_event_name'][$row['event_name']] = (float)$row['custom_payout'];
        }
    } catch (Throwable $e) {}

    return $result;
}

/**
 * Fetch all affiliate event payout overrides grouped by (affiliate_id, offer_id).
 */
function get_all_affiliate_event_payouts_map(PDO $pdo, $affiliateId = null)
{
    $map = [];
    try {
        $sql = "
            SELECT aep.affiliate_id, aep.offer_id, aep.event_id, aep.event_name, aep.custom_payout,
                   oe.event_label, oe.payout AS default_payout
            FROM affiliate_event_payouts aep
            LEFT JOIN offer_events oe ON oe.id = aep.event_id
        ";
        $params = [];
        if ($affiliateId !== null) {
            $sql .= " WHERE aep.affiliate_id = ?";
            $params[] = (int)$affiliateId;
        }
        $sql .= " ORDER BY oe.is_default DESC, oe.id ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (int)$row['affiliate_id'] . '_' . (int)$row['offer_id'];
            $map[$key][(int)$row['event_id']] = $row;
        }
    } catch (Throwable $e) {}
    return $map;
}

/**
 * Save event-wise custom payout overrides for an affiliate on an event-based offer.
 * Empty values delete any existing override so the event reverts to default payout.
 */
function save_affiliate_event_payouts(PDO $pdo, $offerId, $affiliateId, array $eventPayoutsById, $updatedBy = '')
{
    $offerId = (int)$offerId;
    $affiliateId = (int)$affiliateId;
    if ($offerId <= 0 || $affiliateId <= 0) {
        return;
    }

    $events = get_offer_events($pdo, $offerId, false);
    if (empty($events)) {
        return;
    }

    $upsertStmt = $pdo->prepare("
        INSERT INTO affiliate_event_payouts (affiliate_id, offer_id, event_id, event_name, custom_payout, updated_by, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
        ON DUPLICATE KEY UPDATE
            event_name = VALUES(event_name),
            custom_payout = VALUES(custom_payout),
            updated_by = VALUES(updated_by),
            updated_at = NOW()
    ");
    $delStmt = $pdo->prepare("
        DELETE FROM affiliate_event_payouts
        WHERE affiliate_id = ? AND offer_id = ? AND event_id = ?
    ");

    foreach ($events as $ev) {
        $evId = (int)$ev['id'];
        $raw = $eventPayoutsById[$evId] ?? ($eventPayoutsById[(string)$evId] ?? null);
        if ($raw !== null && $raw !== '' && is_numeric($raw) && (float)$raw >= 0) {
            $upsertStmt->execute([
                $affiliateId,
                $offerId,
                $evId,
                $ev['event_name'],
                round((float)$raw, 2),
                $updatedBy !== '' ? $updatedBy : 'System'
            ]);
        } else {
            $delStmt->execute([$affiliateId, $offerId, $evId]);
        }
    }
}

/**
 * Resolve affiliate outgoing postback in priority order:
 * 1) Offer + Event specific
 * 2) Offer-wide (all events)
 * 3) Global + Event specific
 * 4) Global fallback (all offers & events)
 */
function resolve_affiliate_offer_postback(PDO $pdo, $affiliateId, $offerId, $eventName = '')
{
    $affiliateId = (int)$affiliateId;
    $offerId = (int)$offerId;
    $eventSlug = ($eventName !== '' && $eventName !== 'default') ? normalize_event_slug($eventName) : '';

    try {
        // 1. Offer + Event specific
        if ($eventSlug !== '') {
            $stmt = $pdo->prepare("
                SELECT * FROM affiliate_postbacks
                WHERE affiliate_id = ? AND offer_id = ? AND event_name = ? AND status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$affiliateId, $offerId, $eventSlug]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;

            $stmt = $pdo->prepare("
                SELECT * FROM affiliate_offer_postbacks
                WHERE affiliate_id = ? AND offer_id = ? AND event_name = ? AND status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$affiliateId, $offerId, $eventSlug]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
        }

        // 2. Offer-wide (event_name = '' or NULL)
        $stmt = $pdo->prepare("
            SELECT * FROM affiliate_postbacks
            WHERE affiliate_id = ? AND offer_id = ? AND (event_name = '' OR event_name IS NULL) AND status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$affiliateId, $offerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;

        $stmt = $pdo->prepare("
            SELECT * FROM affiliate_offer_postbacks
            WHERE affiliate_id = ? AND offer_id = ? AND (event_name = '' OR event_name IS NULL) AND status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$affiliateId, $offerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;

        // 3. Global + Event specific
        if ($eventSlug !== '') {
            $stmt = $pdo->prepare("
                SELECT * FROM affiliate_postbacks
                WHERE affiliate_id = ? AND (offer_id IS NULL OR offer_id = 0) AND event_name = ? AND status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$affiliateId, $eventSlug]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
        }

        // 4. Global fallback
        $stmt = $pdo->prepare("
            SELECT * FROM affiliate_postbacks
            WHERE affiliate_id = ? AND (offer_id IS NULL OR offer_id = 0) AND (event_name = '' OR event_name IS NULL) AND status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$affiliateId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    } catch (Throwable $e) {
        return null;
    }

    return null;
}

/**
 * Format payout summary for display (handles both standard and event-based campaigns).
 */
function format_offer_payout_summary(array $offer, array $events = [], array $affEventOverrides = [])
{
    $currency = $offer['currency'] ?? 'USD';
    if (empty($offer['is_event_based']) || empty($events)) {
        return format_currency($offer['payout'] ?? 0, $currency);
    }

    $vals = [];
    foreach ($events as $ev) {
        if (($ev['status'] ?? 'active') !== 'active') continue;
        $evId = (int)$ev['id'];
        if (isset($affEventOverrides[$evId])) {
            $ov = $affEventOverrides[$evId];
            if (is_array($ov) && isset($ov['custom_payout']) && $ov['custom_payout'] !== null && $ov['custom_payout'] !== '') {
                $p = (float)$ov['custom_payout'];
            } elseif (!is_array($ov) && $ov !== null && $ov !== '') {
                $p = (float)$ov;
            } else {
                $p = (float)$ev['payout'];
            }
        } else {
            $p = (float)$ev['payout'];
        }
        $vals[] = $p;
    }
    if (empty($vals)) {
        return format_currency($offer['payout'] ?? 0, $currency);
    }
    $min = min($vals);
    $max = max($vals);
    if (abs($min - $max) < 0.001) {
        return format_currency($min, $currency);
    }
    return format_currency($min, $currency) . ' - ' . format_currency($max, $currency);
}

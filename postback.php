<?php
/**
 * Secure Advertiser Postback + Event-Wise Affiliate Dispatcher
 * Production Safe Version
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

define('APP_INIT', true);
require_once __DIR__ . '/app/config/database.php';
require_once __DIR__ . '/app/services/EventService.php';

/* =====================================================
   Helper: Safe Log
===================================================== */
function logAdvertiserPostback(PDO $pdo, $raw, $ip, $clickId, $status, $eventName = null)
{
    try {
        $stmt = $pdo->prepare("
            INSERT INTO postback_logs
            (raw_request, ip_address, click_id, status, event_name, created_at)
            VALUES (:raw, :ip, :click_id, :status, :event_name, NOW())
        ");
        $stmt->execute([
            'raw'        => (string)$raw,
            'ip'         => (string)$ip,
            'click_id'   => (string)$clickId,
            'status'     => (string)$status,
            'event_name' => $eventName !== null && $eventName !== '' ? (string)$eventName : null
        ]);
    } catch (Throwable $e) {
        // Fallback if event_name column unavailable
        try {
            $stmt = $pdo->prepare("
                INSERT INTO postback_logs
                (raw_request, ip_address, click_id, status, created_at)
                VALUES (:raw, :ip, :click_id, :status, NOW())
            ");
            $stmt->execute([
                'raw'      => (string)$raw,
                'ip'       => (string)$ip,
                'click_id' => (string)$clickId,
                'status'   => (string)$status
            ]);
        } catch (Throwable $e2) {}
    }
}

/* =====================================================
   Helper: Fire Affiliate Postback
===================================================== */
function fireAffiliatePostback(PDO $pdo, array $data)
{
    $ch = curl_init($data['url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_SSL_VERIFYPEER => false
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO affiliate_postback_logs
            (affiliate_id, offer_id, conversion_id, event_name, postback_url, http_code, response, created_at)
            VALUES (?,?,?,?,?,?,?,NOW())
        ");
        $stmt->execute([
            $data['affiliate_id'],
            $data['offer_id'],
            $data['conversion_id'],
            $data['event_name'] ?? null,
            $data['url'],
            $httpCode,
            substr((string)$response, 0, 1000)
        ]);
    } catch (Throwable $e) {
        $stmt = $pdo->prepare("
            INSERT INTO affiliate_postback_logs
            (affiliate_id, offer_id, conversion_id, postback_url, http_code, response, created_at)
            VALUES (?,?,?,?,?,?,NOW())
        ");
        $stmt->execute([
            $data['affiliate_id'],
            $data['offer_id'],
            $data['conversion_id'],
            $data['url'],
            $httpCode,
            substr((string)$response, 0, 1000)
        ]);
    }
}

/* =====================================================
   Capture Request
===================================================== */

$rawRequest = $_SERVER['REQUEST_URI'] ?? '';
$ipAddress  = $_SERVER['REMOTE_ADDR'] ?? '';

$clickId  = trim((string)($_GET['click_id'] ?? ''));
$status   = $_GET['status'] ?? 'approved';
$amount   = (isset($_GET['amount']) && $_GET['amount'] !== '' && is_numeric($_GET['amount'])) ? (float)$_GET['amount'] : null;
$txid     = $_GET['txid'] ?? ($_GET['transaction_id'] ?? null);
$token    = $_GET['token'] ?? '';
$rawEvent = $_GET['event'] ?? ($_GET['goal'] ?? ($_GET['event_name'] ?? ''));

if ($clickId === '') {
    http_response_code(400);
    exit('MISSING_CLICK_ID');
}

if (!in_array($status, ['approved', 'pending', 'rejected'], true)) {
    $status = 'approved';
}

/* =====================================================
   Start Transaction
===================================================== */
$pdo->beginTransaction();

try {

    /* -------------------------------------------------
       Fetch Click + Offer + Advertiser (WITH ROW LOCKING)
    -------------------------------------------------- */
    $stmt = $pdo->prepare("
        SELECT
            c.click_id,
            c.offer_id,
            c.affiliate_id,
            c.sub1, c.sub2, c.sub3, c.sub4, c.sub5,
            c.country,
            c.device,
            o.payout,
            o.revenue,
            o.postback_token,
            o.status AS offer_status,
            o.advertiser_id,
            o.is_event_based
        FROM clicks c
        INNER JOIN offers o ON o.offer_id = c.offer_id
        WHERE c.click_id = ?
        FOR UPDATE
    ");
    $stmt->execute([$clickId]);
    $click = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$click) {
        logAdvertiserPostback($pdo, $rawRequest, $ipAddress, $clickId, 'invalid_click');
        $pdo->rollBack();
        exit('INVALID_CLICK');
    }

    if (!in_array(strtolower($click['offer_status']), ['approved', 'active', 'live'], true)) {
        logAdvertiserPostback($pdo, $rawRequest, $ipAddress, $clickId, 'offer_inactive');
        $pdo->rollBack();
        exit('OFFER_NOT_ACTIVE');
    }

    /* -------------------------------------------------
       Advertiser IP Whitelist Check
    -------------------------------------------------- */
    $ipCheckStmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM advertiser_ip_whitelist 
        WHERE advertiser_id = :aid
    ");
    $ipCheckStmt->execute(['aid' => $click['advertiser_id']]);
    $whitelistCount = (int)$ipCheckStmt->fetchColumn();

    if ($whitelistCount > 0) {
        $ipVerifyStmt = $pdo->prepare("
            SELECT COUNT(*) 
            FROM advertiser_ip_whitelist 
            WHERE advertiser_id = :aid AND ip_address = INET6_ATON(:ip)
        ");
        $ipVerifyStmt->execute([
            'aid' => $click['advertiser_id'],
            'ip'  => $ipAddress
        ]);
        if ((int)$ipVerifyStmt->fetchColumn() === 0) {
            logAdvertiserPostback($pdo, $rawRequest, $ipAddress, $clickId, 'ip_not_whitelisted');
            $pdo->rollBack();
            http_response_code(403);
            exit('IP_NOT_WHITELISTED');
        }
    }

    /* -------------------------------------------------
       Token Validation
    -------------------------------------------------- */
    if (empty($click['postback_token']) ||
        $token === '' ||
        !hash_equals((string)$click['postback_token'], (string)$token)) {

        logAdvertiserPostback($pdo, $rawRequest, $ipAddress, $clickId, 'invalid_token');
        $pdo->rollBack();
        exit('INVALID_TOKEN');
    }

    /* -------------------------------------------------
       Determine Event Mode, Payout & Revenue
    -------------------------------------------------- */
    $isEventBased = !empty($click['is_event_based']);
    $eventId      = null;
    $eventName    = 'default';
    $revenue      = (float)$click['revenue'];
    $payout       = (float)$click['payout'];

    if ($isEventBased) {
        $offerEvents = get_offer_events($pdo, (int)$click['offer_id'], true);
        $requestedSlug = normalize_event_slug($rawEvent);

        $matchedEvent = null;
        if ($requestedSlug !== '') {
            foreach ($offerEvents as $ev) {
                if ($ev['event_name'] === $requestedSlug) {
                    $matchedEvent = $ev;
                    break;
                }
            }
            if (!$matchedEvent) {
                logAdvertiserPostback($pdo, $rawRequest, $ipAddress, $clickId, 'invalid_event', $requestedSlug);
                $pdo->rollBack();
                http_response_code(400);
                exit('INVALID_EVENT');
            }
        } else {
            // Fallback to default event if configured
            foreach ($offerEvents as $ev) {
                if (!empty($ev['is_default'])) {
                    $matchedEvent = $ev;
                    break;
                }
            }
            if (!$matchedEvent) {
                logAdvertiserPostback($pdo, $rawRequest, $ipAddress, $clickId, 'missing_event');
                $pdo->rollBack();
                http_response_code(400);
                exit('MISSING_EVENT');
            }
        }

        $eventId   = (int)$matchedEvent['id'];
        $eventName = $matchedEvent['event_name'];
        $revenue   = (float)$matchedEvent['revenue'];
        $payout    = (float)$matchedEvent['payout'];

        // Apply event-wise affiliate payout override if configured
        $affEventOverrides = get_affiliate_event_payouts($pdo, (int)$click['offer_id'], (int)$click['affiliate_id']);
        if (isset($affEventOverrides['by_event_id'][$eventId])) {
            $payout = (float)$affEventOverrides['by_event_id'][$eventId];
        }
    } else {
        // Standard single-conversion campaign: apply standard custom_payout override if configured
        $ovrStmt = $pdo->prepare("
            SELECT custom_payout
            FROM affiliate_offer_approval
            WHERE affiliate_id = ? AND offer_id = ?
            LIMIT 1
        ");
        $ovrStmt->execute([$click['affiliate_id'], $click['offer_id']]);
        $ovrVal = $ovrStmt->fetchColumn();
        if ($ovrVal !== false && $ovrVal !== null && $ovrVal !== '') {
            $payout = (float)$ovrVal;
        }
    }

    if ($amount !== null && $amount >= 0 && $amount <= ($payout * 2)) {
        $payout = $amount;
    }

    /* -------------------------------------------------
       Event-Aware Duplicate Protection (WITH ROW LOCKING)
    -------------------------------------------------- */
    $dup = $pdo->prepare("SELECT conversion_id FROM conversions WHERE click_id = ? AND event_name = ? FOR UPDATE");
    $dup->execute([$clickId, $eventName]);

    if ($dup->fetch()) {
        logAdvertiserPostback($pdo, $rawRequest, $ipAddress, $clickId, 'duplicate', $isEventBased ? $eventName : null);
        $pdo->rollBack();
        exit('DUPLICATE');
    }

    /* -------------------------------------------------
       Insert Conversion
    -------------------------------------------------- */
    $insert = $pdo->prepare("
        INSERT INTO conversions
        (click_id, offer_id, affiliate_id, advertiser_id, event_id, event_name, payout, revenue, status, transaction_id, source, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?, 'postback', NOW())
    ");

    $insert->execute([
        $clickId,
        $click['offer_id'],
        $click['affiliate_id'],
        $click['advertiser_id'],
        $eventId,
        $eventName,
        $payout,
        $revenue,
        $status,
        $txid
    ]);

    $conversionId = $pdo->lastInsertId();

    /* -------------------------------------------------
       Credit Affiliate
    -------------------------------------------------- */
    if ($status === 'approved') {
        $pdo->prepare("
            UPDATE users
            SET balance = balance + ?
            WHERE user_id = ?
        ")->execute([$payout, $click['affiliate_id']]);
    }

    /* -------------------------------------------------
       Affiliate Postback Dispatch (Event + Offer > Offer > Global + Event > Global)
    -------------------------------------------------- */
    $dispatchEvent = $isEventBased ? $eventName : '';
    $postback = resolve_affiliate_offer_postback($pdo, (int)$click['affiliate_id'], (int)$click['offer_id'], $dispatchEvent);

    $fireTrigger = !empty($postback['fire_status']) ? strtolower($postback['fire_status']) : 'approved';
    if ($postback && in_array($fireTrigger, [$status, 'all'], true)) {

        $tokens = [
            '{click_id}'       => $clickId,
            '{conversion_id}'  => $conversionId,
            '{transaction_id}' => (string)($txid ?? ''),
            '{txid}'           => (string)($txid ?? ''),
            '{offer_id}'       => $click['offer_id'],
            '{affiliate_id}'   => $click['affiliate_id'],
            '{event}'          => $eventName,
            '{event_name}'     => $eventName,
            '{payout}'         => $payout,
            '{revenue}'        => $revenue,
            '{status}'         => $status,
            '{sub_aff_id}'     => $click['sub1'] ?? '',
            '{sub_aff}'        => $click['sub1'] ?? '',
            '{sub1}'           => $click['sub1'] ?? '',
            '{sub2}'           => $click['sub2'] ?? '',
            '{sub3}'           => $click['sub3'] ?? '',
            '{sub4}'           => $click['sub4'] ?? '',
            '{sub5}'           => $click['sub5'] ?? '',
            '{p1}'             => $click['sub1'] ?? '',
            '{p2}'             => $click['sub2'] ?? '',
            '{p3}'             => $click['sub3'] ?? '',
            '{p4}'             => $click['sub4'] ?? '',
            '{p5}'             => $click['sub5'] ?? '',
            '{ip}'             => $ipAddress,
            '{country}'        => $click['country'] ?? '',
            '{device}'         => $click['device'] ?? ''
        ];

        $finalUrl = str_replace(
            array_keys($tokens),
            array_values($tokens),
            $postback['postback_url']
        );

        fireAffiliatePostback($pdo, [
            'affiliate_id'  => $click['affiliate_id'],
            'offer_id'      => $click['offer_id'],
            'conversion_id' => $conversionId,
            'event_name'    => $isEventBased ? $eventName : null,
            'url'           => $finalUrl
        ]);
    }

    /* -------------------------------------------------
       Final Log
    -------------------------------------------------- */
    logAdvertiserPostback($pdo, $rawRequest, $ipAddress, $clickId, 'accepted', $isEventBased ? $eventName : null);

    $pdo->commit();
    exit('OK');

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    echo "ERROR: " . $e->getMessage();
    echo "<br>LINE: " . $e->getLine();
    exit;
}

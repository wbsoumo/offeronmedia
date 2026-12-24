<?php
if (!defined('APP_INIT')) {
    die('Direct access not allowed');
}

require_once __DIR__ . '/EventService.php';

function fireAffiliatePostback(PDO $pdo, array $conversion)
{
    /*
    $conversion must include:
    affiliate_id, offer_id, click_id,
    conversion_id, payout, status (optional: event_name, revenue)
    */
    $eventName = $conversion['event_name'] ?? '';
    $pbRow = resolve_affiliate_offer_postback(
        $pdo,
        (int)$conversion['affiliate_id'],
        (int)$conversion['offer_id'],
        (string)$eventName
    );
    $postback = $pbRow['postback_url'] ?? '';

    if (!$postback) {
        return; // nothing to fire
    }

    /* TOKEN REPLACEMENT */
    $replace = [
        '{click_id}'      => $conversion['click_id'],
        '{conversion_id}' => $conversion['conversion_id'],
        '{offer_id}'      => $conversion['offer_id'],
        '{affiliate_id}'  => $conversion['affiliate_id'],
        '{event}'         => $eventName ?: 'default',
        '{event_name}'    => $eventName ?: 'default',
        '{payout}'        => $conversion['payout'],
        '{revenue}'       => $conversion['revenue'] ?? $conversion['payout'],
        '{status}'        => $conversion['status'],
        '{currency}'      => $conversion['currency'] ?? 'USD'
    ];

    $finalUrl = str_replace(
        array_keys($replace),
        array_values($replace),
        $postback
    );

    /* FIRE (NON-BLOCKING) */
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $finalUrl,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false
    ]);
    curl_exec($ch);
    curl_close($ch);
}

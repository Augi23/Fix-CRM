<?php
/**
 * OVĚŘENÍ KLIENTA PRO WEB applefix.cz (v4.9.0) — např. kontrola IMEI je jen pro klienty.
 * Web sem server-to-server pošle údaje, které klient zadal v přihlášení na webu. Platí
 * PŘESNĚ totéž přihlášení jako do klientské zóny (login.php): telefon, e-mail nebo číslo
 * zakázky + PIN zakázky; zakázka s neověřeným PINem (rezervace z webu) nepouští.
 *
 * Zabezpečení: jen náš web (X-Feed-Token proti eshop_feed_token, nebo localhost).
 * Brzda proti hádání PINu: max 5 chybných pokusů na jeden identifikátor a 10 z jedné
 * adresy klienta (posílá ji web) za 15 minut — počítá se v tabulce login_attempts.
 *
 * Vstup: POST application/json { "identifier": "...", "pin": "...", "client_ip": "..." }
 * Odpověď: 200 { ok:true, customer:{ id, name, company } } | 401 { ok:false } | 429 { ok:false, error:"too_many" }
 */
ob_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';
require_once '../klient/includes/auth.php';
if (ob_get_length()) ob_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$remote   = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$isLocal  = in_array($remote, ['127.0.0.1', '::1', ''], true);
$expected = crmEshopFeedToken();
$provided = (string)($_SERVER['HTTP_X_FEED_TOKEN'] ?? '');
if (!$isLocal && !($expected !== '' && $provided !== '' && hash_equals($expected, $provided))) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden']); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']); exit;
}

$body = json_decode(file_get_contents('php://input') ?: '', true);
$identifier = trim((string)($body['identifier'] ?? ''));
$pin = trim((string)($body['pin'] ?? ''));
$clientIp = mb_substr(trim((string)($body['client_ip'] ?? '')), 0, 64);
if ($identifier === '' || $pin === '' || mb_strlen($identifier) > 120 || mb_strlen($pin) > 20) {
    usleep(300000);
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'invalid_credentials']); exit;
}

// klíče do login_attempts (sloupec ip má 45 znaků): identifikátor a adresa klienta zvlášť
$keyId = 'wk:' . substr(sha1(mb_strtolower(preg_replace('/\s+/', '', $identifier))), 0, 40);
$keyIp = 'wi:' . substr(sha1($clientIp !== '' ? $clientIp : $remote), 0, 40);
$fails = static function (string $k) use ($pdo): int {
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        $st->execute([$k]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
};
if ($fails($keyId) >= 5 || $fails($keyIp) >= 10) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'too_many']); exit;
}

$lookup = clientLookupCustomerAndOrders($pdo, $identifier);
$customer = $lookup['customer'];
$matched = null;
foreach ($lookup['orders'] as $order) {
    if (hash_equals(trim((string)($order['pin_code'] ?? '')), $pin)) { $matched = $order; break; }
}

if (!$customer || !$matched) {
    try {
        $ins = $pdo->prepare("INSERT INTO login_attempts (ip, created_at) VALUES (?, NOW())");
        $ins->execute([$keyId]);
        $ins->execute([$keyIp]);
    } catch (Throwable $e) {}
    usleep(400000);
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'invalid_credentials']); exit;
}

// PIN prokázal konkrétní zakázku → klient je záznam, kterému zakázka patří (stejně jako login.php)
$owner = (int)($matched['customer_id'] ?? 0);
if ($owner > 0 && $owner !== (int)$customer['id'] && isset($lookup['customers'][$owner])) {
    $customer = $lookup['customers'][$owner];
}
try { $pdo->prepare("DELETE FROM login_attempts WHERE ip IN (?, ?)")->execute([$keyId, $keyIp]); } catch (Throwable $e) {}

echo json_encode(['ok' => true, 'customer' => [
    'id' => (int)$customer['id'],
    'name' => trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')),
    'company' => (string)($customer['company'] ?? ''),
]], JSON_UNESCAPED_UNICODE);

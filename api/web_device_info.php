<?php
/**
 * ÚDAJE O ZAŘÍZENÍ PRO WEB applefix.cz (v4.9.4) — kontrola IMEI / sériového čísla na webu.
 * Web (jen přihlášený klient z CRM nebo správce webu) sem server-to-server pošle IMEI nebo
 * sériové číslo Apple. Odpověď je z iFreeiCloud přes includes/imei_info.php: stejný účet
 * a STEJNÁ paměť dotazů jako naskladnění, takže se každé zařízení platí jen jednou.
 * Kontrolu odcizení v databázi PČR dělá web sám (je zdarma).
 *
 * Zabezpečení: jen náš web (X-Feed-Token proti eshop_feed_token, nebo localhost).
 * Brzda kreditu: placený dotaz nejvýš WEB_DEV_LIMIT_KDO× za 24 h na jednoho klienta
 * a WEB_DEV_LIMIT_DEN× za 24 h celkem (tabulka web_device_lookups). Odpověď z paměti
 * dotazů je zdarma, a proto bez limitu. Když brzda nejde ověřit, placený dotaz se nepošle.
 *
 * Vstup: POST application/json { "query": "IMEI nebo SN", "who": "klient:123" }
 * Odpověď: 200 { ok, kind: imei|serial, source: cache|api|none, info:{…}|null, brand, error }
 *   error: '' | limit_who | limit_all | not_apple | not_found
 *   400 { ok:false, error:"invalid" } = neplatný tvar (web ho má poznat sám už předem)
 */
ob_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';
require_once '../includes/imei_info.php';
if (ob_get_length()) ob_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const WEB_DEV_LIMIT_KDO = 5;    // placené dotazy na jednoho klienta za 24 h
const WEB_DEV_LIMIT_DEN = 40;   // placené dotazy z webu celkem za 24 h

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
$query = strtoupper(preg_replace('/[\s\-]+/', '', (string)($body['query'] ?? '')) ?? '');
$who = mb_substr(trim((string)($body['who'] ?? '')), 0, 64);
$kind = preg_match('/^\d{14,15}$/', $query) ? 'imei' : (afxAppleSerialNormalize($query) !== '' ? 'serial' : '');
if ($who === '' || $kind === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid']); exit;
}

// zavolá se jen těsně před PLACENÝM dotazem (viz afxDeviceInfoLookup)
$brzda = static function () use ($pdo, $who, $query): ?string {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS web_device_lookups (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            who VARCHAR(64) NOT NULL,
            query VARCHAR(20) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_who (who, created_at),
            KEY idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $st = $pdo->prepare("SELECT COUNT(*) FROM web_device_lookups WHERE who = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)");
        $st->execute([$who]);
        if ((int)$st->fetchColumn() >= WEB_DEV_LIMIT_KDO) { return 'limit_who'; }
        $all = (int)$pdo->query("SELECT COUNT(*) FROM web_device_lookups WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)")->fetchColumn();
        if ($all >= WEB_DEV_LIMIT_DEN) { return 'limit_all'; }
        $pdo->prepare("INSERT INTO web_device_lookups (who, query) VALUES (?, ?)")->execute([$who, substr($query, 0, 20)]);
        return null;
    } catch (Throwable $e) {
        error_log('web_device_info brzda: ' . $e->getMessage());
        return 'limit_all';   // brzdu nejde ověřit → radši bez placeného dotazu
    }
};

$res = $kind === 'imei'
    ? afxImeiInfoLookup($query, true, $brzda)
    : afxSerialInfoLookup($query, true, $brzda);

$error = '';
if (!$res['ok']) {
    if (!empty($res['limited'])) { $error = (string)$res['error']; }
    elseif (($res['brand'] ?? '') !== '') { $error = 'not_apple'; }
    else { $error = 'not_found'; }
}
// webu jen to, co klientovi ukáže (bez interních příznaků katalogu)
$info = null;
if ($res['ok'] && is_array($res['info'])) {
    $info = array_intersect_key($res['info'], array_flip([
        'device_type', 'model', 'capacity', 'color', 'model_number', 'serial', 'imei', 'imei2',
        'find_my', 'lost_mode', 'sim_lock', 'replaced', 'warranty', 'purchase_date', 'raw_model', 'thumbnail',
    ]));
}
echo json_encode([
    'ok' => (bool)$res['ok'],
    'kind' => $kind,
    'source' => (string)$res['source'],
    'info' => $info,
    'brand' => (string)($res['brand'] ?? ''),
    'error' => $error,
], JSON_UNESCAPED_UNICODE);

<?php
/**
 * Webhook: cenová nabídka výkupu z applefix.cz (Výkup → „Zavolejte mi“), v4.7.7.
 * Na rozdíl od api/website_booking.php NEZAKLÁDÁ zakázku ani zákazníka — jen záznam
 * v tabulce vykup_nabidky (seznam vykup_nabidky.php) a push upozornění.
 *
 * Autentizace stejným sdíleným klíčem jako rezervace (settings 'web_booking_key'),
 * v hlavičce X-AFX-KEY nebo v poli key. JSON:
 *   ref        jednoznačné ID poptávky z webu (opakované odeslání se nezdvojí)
 *   name, phone, email
 *   category   iPhone / iPad / MacBook / …   brand, model, storage
 *   condition  stav zařízení   box, receipt   (true/false)
 *   price      orientační výkupní cena v Kč (číslo, může chybět)
 *   branch     pobočka   lang   jazyk zákazníka   note   poznámka
 */
require_once '../includes/config.php';
require_once '../includes/functions.php';
require_once '../includes/vykup_nabidky.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$raw = (string)file_get_contents('php://input');
$in = str_starts_with(trim($raw), '{') ? (json_decode($raw, true) ?: []) : [];
if (!$in) { $in = $_POST; }

$given = (string)($_SERVER['HTTP_X_AFX_KEY'] ?? ($in['key'] ?? ''));
$expected = (string)get_setting('web_booking_key', '');
if ($expected === '' || !hash_equals($expected, $given)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid key']);
    exit;
}

$str = static fn(string $k, int $max = 190): string => mb_substr(trim(is_scalar($in[$k] ?? null) ? (string)$in[$k] : ''), 0, $max, 'UTF-8');
$name  = $str('name');
$phone = $str('phone', 60);
$email = $str('email');
$model = $str('model');
if (mb_strlen($name, 'UTF-8') < 2 || strlen(preg_replace('/\D/', '', $phone)) < 9 || $model === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Missing name, phone or model']);
    exit;
}
$ref = preg_replace('/[^A-Za-z0-9_-]/', '', $str('ref', 64));
$priceDigits = preg_replace('/\D/', '', (string)($in['price'] ?? ''));
$price = ($priceDigits !== '' && strlen($priceDigits) <= 8) ? (int)$priceDigits : null;
$lang = preg_replace('/[^a-z]/', '', strtolower($str('lang', 5)));

if (!ensureVykupNabidkySchema($pdo)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error']);
    exit;
}

try {
    if ($ref !== '') {
        $st = $pdo->prepare("SELECT id FROM vykup_nabidky WHERE web_ref = ? LIMIT 1");
        $st->execute([$ref]);
        $existing = (int)$st->fetchColumn();
        if ($existing > 0) {   // opakované odeslání téže poptávky
            echo json_encode(['success' => true, 'message' => 'Duplicate', 'id' => $existing]);
            exit;
        }
    }
    $pdo->prepare("INSERT INTO vykup_nabidky
        (web_ref, customer_name, phone, email, category, brand, model, storage, item_condition,
         has_box, has_receipt, price, branch, lang, note, raw_payload)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            $ref !== '' ? $ref : null, $name, $phone, $email, $str('category', 60), $str('brand', 60), $model,
            $str('storage', 40), $str('condition', 80), !empty($in['box']) ? 1 : 0, !empty($in['receipt']) ? 1 : 0,
            $price, $str('branch', 120), $lang !== '' ? $lang : null, $str('note', 2000),
            mb_substr($raw !== '' ? $raw : json_encode($_POST, JSON_UNESCAPED_UNICODE), 0, 20000, 'UTF-8'),
        ]);
    $id = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    error_log('vykup_nabidka: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error']);
    exit;
}

// Odpověď webu hned; push a potvrzovací e-mail zákazníkovi až po ní (zákazník nečeká na Apple ani na SMTP).
echo json_encode(['success' => true, 'message' => 'Created', 'id' => $id]);
if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }

try {
    require_once '../includes/notify_push.php';
    if (function_exists('crmPushVykupNabidka')) {
        $n = crmVykupNabidkaGet($pdo, $id) ?? [];
        crmPushVykupNabidka($pdo, $id, crmVykupNabidkaDevice($n), $price);
    }
} catch (Throwable $e) { /* push nikdy neshodí příjem nabídky */ }

// potvrzení přijetí zákazníkovi (v jazyce webu, ze kterého poptávku poslal) — v4.7.11
try { crmVykupNabidkaSendMail($pdo, $id, 'confirm'); }
catch (Throwable $e) { error_log('vykup_nabidka confirm mail: ' . $e->getMessage()); }

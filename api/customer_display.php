<?php
/**
 * ZÁKAZNICKÝ DISPLEJ (druhý monitor na recepci) — most obsluha ↔ displej.
 *
 * Zaměstnanecká strana (session + CSRF u zápisů):
 *   GET  ?action=info                 → zajistí řádek+token své pobočky, vrátí
 *                                       {url, mode, state_id, reply_id}
 *   POST {action:'push', mode, payload?, csrf_token}
 *                                     → pošle stav na displej
 *                                       (mode: idle | client_form | cart | receipt)
 *   GET  ?action=reply&after=<id>     → odpověď klienta s reply_id > after
 *                                       ({reply_id, reply} nebo {reply_id: after})
 *
 * Strana displeje (token, ŽÁDNÁ session — klient nesmí do CRM):
 *   GET  ?token=..&action=state&after=<id> → {state_id, mode, payload} (jen změna)
 *   GET  ?token=..&action=products         → produkty pro reklamní kolotoč
 *   POST {token, action:'reply', data}     → klientem vyplněný formulář
 */
ob_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';
if (ob_get_length()) ob_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function cdFail(int $http, string $error): void {
    http_response_code($http);
    echo json_encode(['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

ensureCustomerDisplayTable();

/** „A – jako nové" → „Stav A"; „Nový" → „Nový" (slovo se nepředsazuje). */
function cdGradeLine(string $grade): string {
    $tok = trim(explode(' ', trim($grade))[0]);
    return mb_strlen($tok) <= 2 ? 'Stav ' . $tok : $tok;
}

/**
 * Produkt pro reklamní kolotoč rozložený na řádky (v4.8.2):
 *   MacBook Pro 14″ M2 Max (2023)      ← název (model + procesor, bez parametrů)
 *   12 core CPU / 30 core GPU
 *   32 GB RAM
 *   1 TB SSD
 *   Space Gray / Stav A / Baterie 92 %   (každý údaj na vlastním řádku, nejvýš 6)
 * Parametry se berou z uložených polí produktu (raw_csv = data z naskladnění);
 * starší kusy mají jádra/RAM/úložiště jen v názvu → dočtou se z něj (jako cenovka).
 */
function cdProductSpec(array $p): array {
    $raw = json_decode((string)($p['raw_csv'] ?? ''), true);
    if (!is_array($raw)) { $raw = []; }
    $title = trim((string)($p['title'] ?? ''));
    $manuf = trim((string)($p['manufacturer'] ?? ''));
    $color = trim((string)($p['color'] ?? ''));
    $cap   = trim((string)($p['capacity'] ?? ''));
    $grade = trim((string)($p['grade'] ?? ''));
    $bat   = trim(str_replace('%', '', (string)($p['battery'] ?? '')));
    $ram   = trim((string)($raw['[PARAMETER "RAM"]'] ?? ''));
    $cpu   = trim((string)($raw['CPU_JADRA'] ?? ''));
    $gpu   = trim((string)($raw['GPU_JADRA'] ?? ''));
    $gpuModel = trim((string)($raw['[PARAMETER "Grafická karta"]'] ?? ''));
    $proc  = trim((string)($raw['[PARAMETER "Procesor"]'] ?? ''));

    // starší kusy: „… 10 CPU 16 GPU, 16 GB/1 TB SSD …" jen v názvu
    if ($cpu === '' && preg_match('/(\d+)\s*CPU\b/u', $title, $m)) { $cpu = $m[1]; }
    if ($gpu === '' && preg_match('/(\d+)\s*GPU\b/u', $title, $m)) { $gpu = $m[1]; }
    if (preg_match('/(\d+\s*GB)\s*\/\s*(\d+(?:[.,]\d+)?\s*(?:GB|TB))(?:\s*SSD)?/u', $title, $m)) {
        if ($ram === '') { $ram = $m[1]; }
        if ($cap === '') { $cap = $m[2]; }
    }
    // Komponenty a příslušenství („Kingston Fury 16 GB DDR4 …") mají parametry přímo
    // v názvu a nic dalšího strukturovaného — název se nekrátí, jinak by zmizelo „DDR4 3200 MHz".
    $kind = (string)($p['catalog_kind'] ?? '') ?: (string)($raw['KATALOG_REZIM'] ?? '');
    $structured = !in_array($kind, ['component', 'accessory'], true)
        && ($cpu !== '' || $ram !== '' || trim((string)($raw['[PARAMETER "Model"]'] ?? '')) !== '');
    if (!$structured) {
        $name = $title;
        if ($color !== '' && mb_strtolower(mb_substr($name, -mb_strlen($color) - 1)) === mb_strtolower(' ' . $color)) {
            $name = rtrim(mb_substr($name, 0, mb_strlen($name) - mb_strlen($color) - 1));
        }
        $lines = [];
        if ($color !== '') { $lines[] = $color; }
        if ($grade !== '') { $lines[] = cdGradeLine($grade); }
        return ['name' => $name, 'lines' => $lines];
    }
    $isComputer = $ram !== '' || $cpu !== '' || $gpu !== ''
        || preg_match('/mac\s?book|imac|mac\s?mini|mac\s?studio|mac\s?pro|notebook|laptop/iu', $title . ' ' . ($p['model'] ?? ''));

    // Název = začátek názvu produktu před prvním parametrem (jádra, RAM, kapacita)
    $name = $title;
    $cut = mb_strlen($name);
    foreach (['/\s\d+\s*CPU\b/u', '/\s\d+\s*GB\b/u', '/\s\d+(?:[.,]\d+)?\s*TB\b/u'] as $re) {
        if (preg_match($re, $name, $m, PREG_OFFSET_CAPTURE)) {
            $cut = min($cut, mb_strlen(substr($name, 0, $m[0][1])));
        }
    }
    $name = rtrim(mb_substr($name, 0, $cut), " ,/-");
    foreach ([$color, $grade, $cap] as $suf) {   // barva/stav/kapacita na konci názvu → do řádků
        if ($suf !== '' && mb_strlen($name) > mb_strlen($suf) + 1
            && mb_strtolower(mb_substr($name, -mb_strlen($suf) - 1)) === mb_strtolower(' ' . $suf)) {
            $name = rtrim(mb_substr($name, 0, mb_strlen($name) - mb_strlen($suf) - 1), " ,");
        }
    }
    if ($name === '') { $name = $title; }
    if ($manuf !== '' && mb_strtolower($manuf) !== 'apple' && mb_stripos($name, $manuf) === false) {
        $name = $manuf . ' ' . $name;
    }

    $lines = [];
    // procesor jen když ho název ještě nenese (Windows notebooky: „Intel Core i7-1165G7")
    if ($proc !== '' && mb_stripos($name, $proc) === false) { $lines[] = $proc; }
    if ($cpu !== '' || $gpu !== '') {
        $lines[] = implode(' / ', array_filter([
            $cpu !== '' ? $cpu . ' core CPU' : '',
            $gpu !== '' ? $gpu . ' core GPU' : '',
        ]));
    }
    if ($gpuModel !== '' && mb_stripos($name, $gpuModel) === false) { $lines[] = $gpuModel; }
    if ($ram !== '') { $lines[] = $ram . ' RAM'; }
    if ($cap !== '') { $lines[] = $cap . ($isComputer && !preg_match('/SSD|HDD/i', $cap) ? ' SSD' : ''); }
    if ($color !== '') { $lines[] = $color; }
    if ($grade !== '') { $lines[] = cdGradeLine($grade); }
    if ($bat !== '' && is_numeric($bat)) { $lines[] = 'Baterie ' . (int)$bat . ' %'; }
    return ['name' => $name, 'lines' => array_slice(array_values(array_filter($lines, 'strlen')), 0, 6)];
}

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$body = [];
if ($method === 'POST') {
    $raw = (string)file_get_contents('php://input');
    $body = json_decode($raw ?: '', true);
    if (!is_array($body)) $body = $_POST;
}
$action = (string)($body['action'] ?? $_GET['action'] ?? '');
$token  = trim((string)($body['token'] ?? $_GET['token'] ?? ''));

$allowedModes = ['idle', 'client_form', 'cart', 'receipt'];

/* ── Strana displeje (token) ─────────────────────────────────────────── */
if ($token !== '') {
    if (!preg_match('/^[a-f0-9]{32,64}$/', $token)) cdFail(403, 'forbidden');
    $sel = $pdo->prepare("SELECT branch_id, state_id, mode, payload, updated_at FROM customer_display WHERE token = ?");
    $sel->execute([$token]);
    $row = $sel->fetch(PDO::FETCH_ASSOC);
    if (!$row) cdFail(403, 'forbidden');
    $branch = (int)$row['branch_id'];

    if ($action === 'state') {
        $after = isset($_GET['after']) ? max(0, (int)$_GET['after']) : 0;
        if ((int)$row['state_id'] <= $after) {
            echo json_encode(['ok' => true, 'state_id' => $after], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $mode = (string)$row['mode'];
        $payload = json_decode((string)($row['payload'] ?? ''), true);
        // Zatuchlý stav (čerstvě zapnutý monitor ráno): starší než 30 minut
        // nemá smysl přehrávat — místo včerejšího košíku rovnou reklama.
        // Účtenka expiruje po 30 s: displej se sám vrací k reklamě, server
        // musí stav dorovnat, jinak indikátor v CRM tvrdí „účtenka" donekonečna.
        $age = !empty($row['updated_at']) ? time() - strtotime((string)$row['updated_at']) : 0;
        if (($mode !== 'idle' && $age > 1800) || ($mode === 'receipt' && $age > 30)) {
            $mode = 'idle'; $payload = null;
        }
        echo json_encode([
            'ok' => true,
            'state_id' => (int)$row['state_id'],
            'mode' => $mode,
            'payload' => is_array($payload) ? $payload : null,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'products') {
        // Reklamní kolotoč: viditelné skladem-dostupné produkty e-shopu (bez cizích dat)
        ensureProductsTable();
        if (function_exists('ensureProductsHideEshopColumn')) ensureProductsHideEshopColumn();
        if (function_exists('ensureProductsLoanColumns')) ensureProductsLoanColumns();
        try {
            // NÁHODNÉ produkty z e-shopu (v4.8.2, přání majitele — dřív 10 nejnovějších
            // pořád dokola): skladem a nerezervované, viditelné na e-shopu, s cenou.
            // Každé načtení (displej ho opakuje po 10 min) vybere jinou várku.
            // Fotka s DĚDIČNOSTÍ přesně jako e-shop feed: vlastní studiovka kusu →
            // vlastní fotka → studiovka MODELU přes productModelKey(model, color).
            $q = $pdo->query("SELECT title, manufacturer, model, color, capacity, grade, battery,
                                     price, raw_csv, catalog_kind, studio_image_url, image_url
                              FROM products
                              WHERE stock_qty - COALESCE(reserved_qty, 0) > 0
                                AND (hide_eshop IS NULL OR hide_eshop = 0)
                                AND loan_at IS NULL AND price > 0
                              ORDER BY RAND() LIMIT 200");
            $map = function_exists('crmModelPhotoMap') ? crmModelPhotoMap() : [];
            $abs = static function (string $u): string {
                $u = function_exists('productImageDisplayUrl') ? productImageDisplayUrl($u) : $u;
                if ($u !== '' && str_starts_with($u, 'media/products/')) { $u = 'https://admin.applefix.cloud/' . ltrim($u, '/'); }
                return $u;
            };
            $items = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $img = trim((string)($p['studio_image_url'] ?? '')) ?: trim((string)($p['image_url'] ?? ''));
                if ($img === '' && $map && function_exists('productModelKey')) {
                    $mk = productModelKey($p['model'] ?? '', $p['color'] ?? '');
                    if ($mk !== '' && !empty($map[$mk])) { $img = (string)$map[$mk]; }
                }
                $img = $abs($img);
                if ($img === '') continue;   // bez fotky se na displeji nedá nic ukázat
                $spec = cdProductSpec($p);
                $items[] = [
                    'title' => $spec['name'],
                    'lines' => $spec['lines'],      // každý údaj na vlastním řádku
                    'manufacturer' => (string)($p['manufacturer'] ?? ''),
                    'price' => (float)$p['price'],
                    'image' => $img,
                ];
                if (count($items) >= 40) break;
            }
        } catch (Throwable $e) { $items = []; }
        echo json_encode(['ok' => true, 'products' => $items], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'reply' && $method === 'POST') {
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        // Bílá listina polí + tvrdé délkové limity — nic jiného se neuloží.
        $clean = [];
        $fields = ['customer_type' => 20, 'first_name' => 80, 'last_name' => 80,
                   'phone' => 40, 'email' => 120, 'address' => 300,
                   'ico' => 20, 'dic' => 20, 'company_name' => 160];
        foreach ($fields as $k => $max) {
            $v = trim((string)($data[$k] ?? ''));
            if ($v !== '') $clean[$k] = mb_substr(strip_tags($v), 0, $max);
        }
        if (($clean['customer_type'] ?? '') !== 'company') $clean['customer_type'] = 'private';
        if (($clean['first_name'] ?? '') === '' && ($clean['company_name'] ?? '') === '') cdFail(400, 'empty');
        // Odpověď se přijme JEN když obsluha formulář opravdu vyžádala
        // (mode = client_form) a hned se „spotřebuje" (mode → idle bez zvednutí
        // state_id, displej dobíhá poděkování sám). Brání podvrženým odpovědím
        // od kohokoli, kdo zná URL displeje, i spamu mimo vyžádání.
        $upd = $pdo->prepare("UPDATE customer_display
                              SET reply_id = reply_id + 1, reply = ?, mode = 'idle', payload = NULL
                              WHERE branch_id = ? AND mode = 'client_form'");
        $upd->execute([json_encode($clean, JSON_UNESCAPED_UNICODE), $branch]);
        if ($upd->rowCount() === 0) cdFail(409, 'not_requested');
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    cdFail(400, 'bad_action');
}

/* ── Zaměstnanecká strana (session) ──────────────────────────────────── */
if (!isset($_SESSION['user_id']) && !isset($_SESSION['tech_id'])) cdFail(401, 'unauthorized');
$branch = (int)getCurrentStaffBranchId();
if ($branch <= 0) cdFail(400, 'no_branch');

if ($method === 'POST' && !validateCsrfToken((string)($body['csrf_token'] ?? ''))) cdFail(403, 'csrf');

if ($action === 'info') {
    $sel = $pdo->prepare("SELECT token, state_id, mode, reply_id, updated_at FROM customer_display WHERE branch_id = ?");
    $sel->execute([$branch]);
    $row = $sel->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        try {
            $newToken = bin2hex(random_bytes(24));
            $pdo->prepare("INSERT INTO customer_display (branch_id, token, mode) VALUES (?, ?, 'idle')")
                ->execute([$branch, $newToken]);
            $row = ['token' => $newToken, 'state_id' => 0, 'mode' => 'idle', 'reply_id' => 0];
        } catch (Throwable $e) {
            // souběh dvou zařízení při prvním použití → řádek už existuje
            $sel->execute([$branch]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);
            if (!$row) cdFail(500, 'internal_error');
        }
    }
    // indikátor musí ukazovat totéž co displej: účtenka po 30 s (a cokoli po
    // 30 min) expiruje na reklamu — displej se k ní sám vrací
    $infoMode = (string)$row['mode'];
    $infoAge = !empty($row['updated_at']) ? time() - strtotime((string)$row['updated_at']) : 0;
    if (($infoMode !== 'idle' && $infoAge > 1800) || ($infoMode === 'receipt' && $infoAge > 30)) {
        $infoMode = 'idle';
    }
    echo json_encode([
        'ok' => true,
        'url' => 'display.php?token=' . $row['token'],
        'mode' => $infoMode,
        'state_id' => (int)$row['state_id'],
        'reply_id' => (int)$row['reply_id'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'push' && $method === 'POST') {
    $mode = (string)($body['mode'] ?? '');
    if (!in_array($mode, $allowedModes, true)) cdFail(400, 'bad_mode');
    $payload = $body['payload'] ?? null;
    $json = is_array($payload) ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null;
    if ($json !== null && strlen($json) > 100000) cdFail(400, 'payload_too_big');
    // Řádek nemusí existovat (displej ještě nebyl nastaven) — pak push jen no-op info
    $upd = $pdo->prepare("UPDATE customer_display
                          SET state_id = state_id + 1, mode = ?, payload = ?
                          WHERE branch_id = ?");
    $upd->execute([$mode, $json, $branch]);
    if ($upd->rowCount() === 0) {
        $newToken = bin2hex(random_bytes(24));
        $pdo->prepare("INSERT INTO customer_display (branch_id, token, state_id, mode, payload) VALUES (?, ?, 1, ?, ?)")
            ->execute([$branch, $newToken, $mode, $json]);
    }
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'reply') {
    $after = isset($_GET['after']) ? max(0, (int)$_GET['after']) : 0;
    $sel = $pdo->prepare("SELECT reply_id, reply FROM customer_display WHERE branch_id = ?");
    $sel->execute([$branch]);
    $row = $sel->fetch(PDO::FETCH_ASSOC);
    $replyId = (int)($row['reply_id'] ?? 0);
    if (!$row || $replyId <= $after) {
        echo json_encode(['ok' => true, 'reply_id' => max($after, $replyId)], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $reply = json_decode((string)($row['reply'] ?? ''), true);
    echo json_encode(['ok' => true, 'reply_id' => $replyId,
                      'reply' => is_array($reply) ? $reply : null], JSON_UNESCAPED_UNICODE);
    exit;
}

cdFail(400, 'bad_action');

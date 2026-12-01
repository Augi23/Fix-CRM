<?php
/**
 * Detail skladového produktu (v4.7.0) — data pro okno, které se otevře klikem na
 * název kusu ve Skladu → Produkty. Jen ke čtení, smí každý přihlášený (obsluha na
 * prodejně detail potřebuje, i když sama nenaskladňuje).
 *
 *   GET  ?id=N                     → vše o kusu + časová osa kontrol PČR
 *   POST action=pcr_check id=N     → nová kontrola v databázi PČR; zapíše se do
 *                                    historie (kdy, kdo, výsledek) a vrátí osu znovu
 */
ob_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';
require_once '../includes/product_catalog.php';
require_once '../includes/pcr.php';
ob_clean();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id']) && empty($_SESSION['tech_id'])) {
    echo json_encode(['success' => false, 'message' => __('unauthorized')]); exit;
}

ensureProductsTable();
ensureProductsPosColumn();
ensureProductsCrmColumns();
ensureProductsHideEshopColumn();
if (function_exists('ensureProductsVykupColumns')) { ensureProductsVykupColumns(); }
if (function_exists('ensureProductsEshopNoteColumn')) { ensureProductsEshopNoteColumn(); }

$action = (string)($_POST['action'] ?? 'get');
$id = (int)($_REQUEST['id'] ?? 0);

$st = $pdo->prepare("SELECT * FROM products WHERE id = ?");
$st->execute([$id]);
$p = $st->fetch(PDO::FETCH_ASSOC);
if (!$p) { echo json_encode(['success' => false, 'message' => 'Produkt nenalezen.']); exit; }

/** Kód kusu jako IMEI: 14–15 číslic, jinak '' (sériové číslo nebo interní AFX- kód). */
$imeiOf = static function (string $code): string {
    $c = trim($code);
    if (str_starts_with(strtoupper($c), 'AFX') || str_starts_with(strtoupper($c), 'PREVIEW')) return '';
    $d = preg_replace('/\D+/', '', $c) ?? '';
    // SN s pár číslicemi („C02XK1Y2JG5J") není IMEI — musí být skoro celé číselné
    return (strlen($d) >= 14 && strlen($d) <= 16 && strlen($d) >= strlen($c) - 2) ? $d : '';
};
$dt = static function ($v): string {
    $t = $v ? strtotime((string)$v) : 0;
    return $t ? date('j. n. Y H:i', $t) : '';
};
$pcrRows = static function (array $p) use ($dt): array {
    $out = [];
    foreach (afxPcrHistory($p) as $r) {
        $r['at_label'] = $dt($r['at']);
        $out[] = $r;
    }
    return $out;
};

// ── nová kontrola PČR ──
if ($action === 'pcr_check') {
    if (function_exists('crmIsAccountant') && crmIsAccountant() && !crmCanManageProducts()) {
        echo json_encode(['success' => false, 'message' => 'Kontrola IMEI není pro roli účetní.']); exit;
    }
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => __('csrf_token_invalid')]); exit;
    }
    require_once '../includes/rate_limit.php';
    checkApiRateLimit('pcr_check', 200, 3600);   // web PČR je cizí služba, nezahlcovat

    // IMEI: kód kusu, nebo ručně zadané (kus vedený pod sériovým číslem)
    $imei = $imeiOf((string)$p['product_code']);
    $manual = preg_replace('/\D+/', '', (string)($_POST['imei'] ?? '')) ?? '';
    if ($imei === '' && $manual !== '') { $imei = $manual; }
    if ((string)($p['catalog_kind'] ?? '') === 'component') {
        echo json_encode(['success' => false, 'message' => 'PC komponenty IMEI nemají — kontrola PČR se jich netýká.'], JSON_UNESCAPED_UNICODE); exit;
    }
    if (strlen($imei) < 14 || strlen($imei) > 16) {
        echo json_encode(['success' => false, 'message' => 'Zadej platné IMEI (14–15 číslic) — podle sériového čísla PČR hledat neumí.'], JSON_UNESCAPED_UNICODE); exit;
    }

    $who = mb_substr(trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? '')), 0, 64);
    // Kontrola při naskladnění byla dosud jen v řádku produktu — než ji nový výsledek
    // přepíše, uloží se do historie, ať z časové osy nezmizí.
    try {
        afxEnsurePcrChecksTable();
        $has = $pdo->prepare("SELECT COUNT(*) FROM product_pcr_checks WHERE product_id = ? AND kind = 'stock'");
        $has->execute([$id]);
        if ((int)$has->fetchColumn() === 0 && ($first = afxPcrStockCheckFromProduct($p)) !== null) {
            afxPcrLogCheck($id, $first['imei'], $first['status'], $first['text'], 'stock', $first['by'], $first['at'] !== '' ? $first['at'] : null);
        }
    } catch (Throwable $e) { error_log('product_detail pcr backfill: ' . $e->getMessage()); }

    $res = afxPcrCheckImei($imei);
    afxPcrLogCheck($id, $imei, (string)$res['status'], (string)$res['text'], 'manual', $who);
    // Jednoznačný výsledek se propíše i do řádku produktu (tabulka, e-shop, export).
    // Chyba spojení ani „neověřeno" dřívější platný výsledek nepřepisují.
    if (in_array($res['status'], ['clean', 'stolen'], true)) {
        try {
            $pdo->prepare("UPDATE products SET pcr_status = ?, pcr_result = ?, pcr_checked_at = NOW() WHERE id = ?")
                ->execute([$res['status'], mb_substr((string)$res['text'], 0, 255), $id]);
        } catch (Throwable $e) { error_log('product_detail pcr update: ' . $e->getMessage()); }
    }
    crmAuditLog('products.pcr_check', [
        'entity_type' => 'products', 'entity_id' => $id, 'entity_label' => (string)$p['title'],
        'summary' => 'Kontrola PČR u „' . $p['title'] . '“ (IMEI ' . $imei . '): '
            . ($res['status'] === 'clean' ? 'v pořádku' : ($res['status'] === 'stolen' ? 'ODCIZENO' : 'neověřeno')),
    ]);
    $st->execute([$id]);
    $p = $st->fetch(PDO::FETCH_ASSOC) ?: $p;
    echo json_encode(['success' => true, 'status' => (string)$res['status'], 'text' => (string)$res['text'],
        'history' => $pcrRows($p)], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── detail ──
$raw = json_decode((string)($p['raw_csv'] ?? ''), true) ?: [];
$rawStr = static fn(string $k): string => isset($raw[$k]) && is_scalar($raw[$k]) ? trim((string)$raw[$k]) : '';
$isComponent = (string)($p['catalog_kind'] ?? '') === 'component' || $rawStr('KATALOG_REZIM') === 'component';
$typ = $rawStr('[PARAMETER "Typ zařízení"]') ?: $rawStr('PRODUKT_TYP');
$gradeTok = trim((string)($p['grade'] ?? ''));
$gradeLabel = $gradeTok;
foreach (AFX_GRADE_LABELS as $gl) {
    if (explode(' ', $gl)[0] === $gradeTok) { $gradeLabel = $gl; break; }
}

// Parametry v pevném pořadí; co kus nemá, se nevypisuje. Zbylé [PARAMETER "…"]
// (kolonky PC komponent, hodinek…) se připojí za ně tak, jak jsou uložené.
$params = [];
$seen = [];
$add = static function (string $label, string $value) use (&$params, &$seen): void {
    $value = trim($value);
    if ($value === '' || isset($seen[mb_strtolower($label)])) return;
    $seen[mb_strtolower($label)] = true;
    $params[] = ['label' => $label, 'value' => $value];
};
$add('Typ', $typ);
$add('Výrobce', (string)($p['manufacturer'] ?? ''));
// u komponenty je products.model složený text pro cenovku — skutečný model je v KOMPONENTA_MODEL
$add('Model', $isComponent ? $rawStr('KOMPONENTA_MODEL') : (string)($p['model'] ?? ''));
$add($isComponent ? 'Kapacita' : 'Úložiště', (string)($p['capacity'] ?? ''));
$add('RAM', $rawStr('[PARAMETER "RAM"]'));
$add('Procesor', $rawStr('[PARAMETER "Procesor"]'));
$add('Jader CPU', $rawStr('CPU_JADRA'));
$add('Jader GPU', $rawStr('GPU_JADRA'));
$add('Grafická karta', $rawStr('[PARAMETER "Grafická karta"]'));
$add('Barva', (string)($p['color'] ?? ''));
$add('Kondice baterie', (string)($p['battery'] ?? ''));
$add('Ročník', $rawStr('[PARAMETER "Ročník"]'));
$add('Generace', $rawStr('[PARAMETER "Generace"]'));
$skip = ['výrobce', 'typ zařízení', 'model', 'kapacita', 'barva', 'stav', 'baterie', 'výrobce procesoru'];
foreach ($raw as $k => $v) {
    if (!is_scalar($v) || !preg_match('/^\[PARAMETER "(.+)"\]$/u', (string)$k, $m)) continue;
    if (in_array(mb_strtolower($m[1]), $skip, true)) continue;
    $add($m[1], (string)$v);
}

$media = static function (?string $u): string { return productImageDisplayUrl((string)$u); };
$gallery = [];
$galRaw = json_decode((string)($p['gallery_images'] ?? ''), true);
if (is_array($galRaw)) {
    foreach ($galRaw as $g) { $u = $media(is_string($g) ? $g : ''); if ($u !== '') $gallery[] = $u; }
}
$studio = $media($p['studio_image_url'] ?? '');
$studioInherited = false;
if ($studio === '' && function_exists('crmModelPhotoMap') && function_exists('productModelKey')) {
    try {
        $mk = productModelKey((string)($p['model'] ?? ''), (string)($p['color'] ?? ''));
        $map = crmModelPhotoMap();
        if ($mk !== '' && !empty($map[$mk])) { $studio = $media($map[$mk]); $studioInherited = $studio !== ''; }
    } catch (Throwable $e) {}
}

$branchId = (int)($p['branch_id'] ?? 0) ?: skladBranchIdForStockKey((string)($p['stock_key'] ?? ''));
$price = (float)$p['price'];
// Nákupní cena a marže jen pro ty, kdo sklad spravují (stejně jako stránka Sklad → Produkty);
// ostatním přihlášeným detail poslouží bez nich.
$purchase = ($p['purchase_price'] ?? null) === null || (string)$p['purchase_price'] === '' || !crmCanManageProducts()
    ? null : (float)$p['purchase_price'];
$qty = (int)$p['stock_qty'];
$reserved = (int)($p['reserved_qty'] ?? 0);
$loaned = function_exists('productIsLoaned') ? productIsLoaned($p) : !empty($p['loan_at']);

$repair = null;
try {
    $rm = crmStockRepairOrders([$id]);
    if (!empty($rm[$id])) { $repair = ['id' => (int)$rm[$id]['id'], 'code' => (string)$rm[$id]['code']]; }
} catch (Throwable $e) {}

// prodeje kusu na kase (e-shopové objednávky se do pokladny zapisují také)
$sales = [];
try {
    $ss = $pdo->prepare("SELECT s.id, s.sale_number, s.created_at, s.status, s.seller_name, s.payment_method, i.quantity, i.unit_price
        FROM pos_sale_items i JOIN pos_sales s ON s.id = i.sale_id
        WHERE i.item_type = 'product' AND i.item_id = ? ORDER BY s.created_at DESC LIMIT 6");
    $ss->execute([$id]);
    $payLabel = ['cash' => 'hotově', 'card' => 'kartou', 'invoice' => 'na fakturu'];
    foreach ($ss->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sales[] = ['id' => (int)$r['id'], 'number' => (string)$r['sale_number'], 'at' => $dt($r['created_at']),
            'cancelled' => (string)$r['status'] === 'cancelled', 'seller' => (string)$r['seller_name'],
            'pay' => $payLabel[(string)$r['payment_method']] ?? (string)$r['payment_method'],
            'qty' => (int)$r['quantity'], 'price' => (float)$r['unit_price']];
    }
} catch (Throwable $e) {}

// co se s kusem dělo (naskladnění, úpravy, zápůjčky, kontroly PČR…)
$events = [];
try {
    $es = $pdo->prepare("SELECT action, actor_name, summary, created_at FROM audit_log
        WHERE entity_type = 'products' AND entity_id = ? ORDER BY id DESC LIMIT 8");
    $es->execute([$id]);
    foreach ($es->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $events[] = ['label' => crmAuditActionLabel((string)$r['action']), 'by' => (string)($r['actor_name'] ?? ''),
            'summary' => (string)($r['summary'] ?? ''), 'at' => $dt($r['created_at'])];
    }
} catch (Throwable $e) {}

$code = (string)$p['product_code'];
$internalCode = str_starts_with(strtoupper($code), 'AFX') || str_starts_with(strtoupper($code), 'PREVIEW');
$imei = $imeiOf($code);
$isAccountant = function_exists('crmIsAccountant') && crmIsAccountant() && !crmCanManageProducts();
// Databáze PČR eviduje jen mobilní telefony (IMEI). Kontrola proto nedává smysl u PC
// komponent, příslušenství (kabel, kryt…) ani u počítačů bez IMEI — tam se karta neukáže.
$accTypeIds = array_column(afxProductAccessoryTypes(), 'id');
try { foreach ((afxCatalogCustomAll()['accessory_type'][''] ?? []) as $__at) { $accTypeIds[] = (string)$__at; } } catch (Throwable $e) {}
$isAccessory = $rawStr('KATALOG_REZIM') === 'accessory'
    || $rawStr('[PARAMETER "Pro model"]') !== '' || $rawStr('[PARAMETER "Vlastnost"]') !== ''
    || (trim((string)($p['manufacturer'] ?? '')) === '' && in_array($typ, $accTypeIds, true));
// Bez IMEI se kontrola nabízí jen u telefonů a tabletů (IMEI se dá dopsat ručně) —
// hodinky, sluchátka, konzole ani počítače v evidenci mobilů nejsou.
$phoneLike = $typ === '' || in_array(mb_strtolower($typ), ['iphone', 'telefon', 'ipad', 'tablet'], true);
$pcrHistory = (!$isComponent && !$isAccessory) ? $pcrRows($p) : [];
$pcrDecided = false;
foreach ($pcrHistory as $__r) { if (in_array($__r['status'], ['clean', 'stolen'], true)) { $pcrDecided = true; break; } }
$pcrApplicable = !$isComponent && !$isAccessory && ($imei !== '' || $phoneLike || $pcrDecided);

echo json_encode(['success' => true, 'product' => [
    'id' => $id,
    'title' => (string)$p['title'],
    'code' => $code,
    'code_kind' => $internalCode ? 'internal' : (($imei !== '' && !$isComponent) ? 'imei' : 'serial'),
    'kind' => $isComponent ? 'component' : ((int)($p['is_vykup'] ?? 0) === 1 ? 'vykup' : 'product'),
    'type' => $typ,
    'grade' => $gradeTok,
    'grade_label' => $gradeLabel,
    'battery' => trim((string)($p['battery'] ?? '')),
    'params' => $params,
    'price' => $price,
    'purchase_price' => $purchase,
    'margin' => ($purchase !== null && $price > 0) ? round($price - $purchase, 2) : null,
    'margin_pct' => ($purchase !== null && $purchase > 0 && $price > 0) ? round(($price - $purchase) / $purchase * 100) : null,
    'stock_qty' => $qty,
    'reserved_qty' => $reserved,
    'stock_value' => ($price > 0 && $qty > 0) ? round($price * $qty, 2) : null,
    'branch' => skladBranchLabel($branchId),
    'stock_key' => (string)($p['stock_key'] ?? ''),
    'hide_eshop' => (int)($p['hide_eshop'] ?? 0) === 1,
    'eshop_note' => trim((string)($p['eshop_note'] ?? '')),
    'short_desc' => $rawStr('[SHORT_DESCRIPTION]'),
    'source' => (string)($p['source'] ?? 'app'),
    'is_vykup' => (int)($p['is_vykup'] ?? 0) === 1,
    'vykup_document_id' => (int)($p['vykup_document_id'] ?? 0),
    'moved_to_inventory_id' => (int)($p['moved_to_inventory_id'] ?? 0),
    'added_at' => $dt($p['added_at'] ?? ''),
    'created_by' => trim((string)($p['created_by'] ?? '')),
    'updated_at' => $dt($p['updated_at'] ?? ''),
    'last_sold_at' => $dt($p['last_sold_at'] ?? ''),
    'pos_sold' => !empty($p['pos_sold_at']),
    'loaned' => $loaned,
    'loan' => $loaned ? [
        'to' => trim((string)($p['loan_to'] ?? '')), 'note' => trim((string)($p['loan_note'] ?? '')),
        'at' => $dt($p['loan_at'] ?? ''), 'by' => trim((string)($p['loan_by'] ?? '')),
        'customer_id' => (int)($p['loan_customer_id'] ?? 0),
    ] : null,
    'repair' => $repair,
    'image' => $media($p['image_url'] ?? ''),
    'studio' => $studio,
    'studio_inherited' => $studioInherited,
    'gallery' => $gallery,
    'has_360' => (int)($p['has_360'] ?? 0) === 1 || trim((string)($p['video_360_url'] ?? '')) !== '',
    'sales' => $sales,
    'events' => $events,
    'pcr' => [
        'imei' => $imei,
        'applicable' => $pcrApplicable,
        'can_check' => !$isAccountant && $pcrApplicable,
        'status' => (string)($p['pcr_status'] ?? ''),
        'history' => $pcrApplicable ? $pcrHistory : [],
    ],
]], JSON_UNESCAPED_UNICODE);

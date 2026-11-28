<?php
/**
 * ČTECÍ JSON FEED PRODUKTŮ PRO VLASTNÍ E-SHOP.
 * Zdroj = tabulka `products` (Sklad → Produkty). Vlastní e-shop (běží na STEJNÉM
 * serveru jako CRM) si sem chodí pro aktuální stav produktů — polling nebo po importu.
 *
 * Auth (stačí jedno):
 *   - požadavek ze stejného serveru (127.0.0.1/::1) → BEZ tokenu (e-shop běží lokálně),
 *   - přihlášené vedení (crmCanManageProducts) — pro ruční náhled feedu,
 *   - token: ?token=<t> nebo hlavička X-Feed-Token proti settingu `eshop_feed_token`
 *     (vygeneruje se automaticky, viz crmEshopFeedToken()) — pro vzdálený přístup.
 *
 * Parametry (GET):
 *   token=<t>            token (jen vzdáleně)
 *   code=<kód>           jeden produkt podle product_code
 *   in_stock=1           jen dostupné (stock_qty − reserved_qty > 0)
 *   updated_since=<ISO>  jen produkty změněné od data (inkrementální sync, sloupec updated_at)
 *   limit=<n>            max 2000 (default 500), offset=<n>
 *
 * Odpověď: { ok, generated_at, count, total, limit, offset, products:[ … ] }
 * Ceny jsou KONEČNÉ. AppleFix je neplátce DPH, takže se DPH nevyčísluje vůbec —
 * e-shop NESMÍ z prodejní ceny žádnou DPH odvozovat. Příznak se z historických
 * důvodů jmenuje vat_margin_scheme_90, ale znamená právě „cena je konečná, DPH
 * se nevyčísluje" (§90 může uplatnit jen plátce — oprava 30.9.2026).
 */
ob_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';
if (ob_get_length()) ob_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

ensureProductsTable();
if (function_exists('ensureProductsPosColumn')) { try { ensureProductsPosColumn(); } catch (Throwable $e) {} }
if (function_exists('ensureProductsCrmColumns')) { try { ensureProductsCrmColumns(); } catch (Throwable $e) {} }
// Knihovna studiových fotek modelů — produkt bez vlastní studiovky ji zdědí (viz níže).
$modelPhotos = function_exists('crmModelPhotoMap') ? crmModelPhotoMap() : [];
if (function_exists('ensureProductsLoanColumns')) { ensureProductsLoanColumns(); }
if (function_exists('ensureProductsHideEshopColumn')) { ensureProductsHideEshopColumn(); }

// ── auth ─────────────────────────────────────────────────────────────────────
$remote   = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$isLocal  = in_array($remote, ['127.0.0.1', '::1', ''], true);
$sessionOk = (!empty($_SESSION['user_id']) || !empty($_SESSION['tech_id'])) && crmCanManageProducts();
$expected  = crmEshopFeedToken();
$provided  = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_FEED_TOKEN'] ?? ''));
$tokenOk   = ($expected !== '' && $provided !== '' && hash_equals($expected, $provided));
if (!$isLocal && !$sessionOk && !$tokenOk) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (function_exists('ensureEshopReservationSchema')) { try { ensureEshopReservationSchema(); } catch (Throwable $e) {} }

// ── parametry ────────────────────────────────────────────────────────────────
$code         = trim((string)($_GET['code'] ?? ''));
$inStockOnly  = ($_GET['in_stock'] ?? '') === '1';
$updatedSince = trim((string)($_GET['updated_since'] ?? ''));
$limit        = max(1, min(2000, (int)($_GET['limit'] ?? 500)));
$offset       = max(0, (int)($_GET['offset'] ?? 0));

$where = []; $params = [];
if ($code !== '')       { $where[] = 'product_code = ?'; $params[] = $code; }
$where[] = 'loan_at IS NULL';   // zapůjčené / v komisi nejsou naše k prodeji
$where[] = 'hide_eshop = 0';    // checkbox „Nezobrazovat na e-shopu" v naskladnění
$where[] = 'NOT ' . crmStockRepairOpenSql('products.id');   // skladový kus v interní opravě („Reklamace") se neprodává
// DOSTUPNOST = sklad − rezervace z e-shopu (platba při vyzvednutí): rezervovaný
// kus na prodejně fyzicky leží, ale nikdo jiný si ho koupit nesmí.
if ($inStockOnly)       { $where[] = '(stock_qty - COALESCE(reserved_qty, 0)) > 0'; }
if ($updatedSince !== '') {
    $tsN = strtotime($updatedSince);
    if ($tsN) { $where[] = 'updated_at >= ?'; $params[] = date('Y-m-d H:i:s', $tsN); }
}
$wsql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

try {
    $cst = $pdo->prepare("SELECT COUNT(*) FROM products$wsql");
    $cst->execute($params);
    $total = (int)$cst->fetchColumn();

    $st = $pdo->prepare("SELECT * FROM products$wsql ORDER BY updated_at DESC, id DESC LIMIT $limit OFFSET $offset");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $products = [];
    foreach ($rows as $p) {
        $raw = json_decode((string)($p['raw_csv'] ?? ''), true);
        if (!is_array($raw)) $raw = [];

        // Cena je konečná, DPH se nevyčísluje: [VAT]=0. Věty „§90" / „zvláštní režim"
        // se v popisech už negenerují (neplátce DPH), zůstávají jen pro starší kusy.
        $shortDesc = (string)($raw['[SHORT_DESCRIPTION]'] ?? $raw['SHORT_DESCRIPTION'] ?? '');
        $vatVal    = trim((string)($raw['[VAT]'] ?? $raw['VAT'] ?? ''));
        $margin90  = ($vatVal === '0' || $vatVal === '0.0' || $vatVal === '0.00')
                     || (mb_stripos($shortDesc, '§90') !== false)
                     || (mb_stripos($shortDesc, 'zvláštní režim') !== false);

        // Média jen z whitelistovaného hostu (admin.applefix.cloud / media/products) → absolutní URL.
        $absUrl = static function (?string $u): string {
            $u = productImageDisplayUrl((string)$u);
            if ($u !== '' && str_starts_with($u, 'media/products/')) { $u = 'https://admin.applefix.cloud/' . ltrim($u, '/'); }
            return $u;
        };
        $img = $absUrl($p['image_url'] ?? '');
        // Galerie média: studiová fotka (hlavní), klasické fotky (pole), 360° video.
        $studio = $absUrl($p['studio_image_url'] ?? '');
        // Dědičnost: chybí-li vlastní studiovka, vezmi ji z knihovny fotek modelů podle
        // rodiny+barvy (productModelKey). Per-produkt studiovka má vždy přednost.
        $studioInherited = false;
        if ($studio === '' && $modelPhotos && function_exists('productModelKey')) {
            $mk = productModelKey($p['model'] ?? '', $p['color'] ?? '');
            if ($mk !== '' && isset($modelPhotos[$mk])) {
                $studio = $absUrl($modelPhotos[$mk]);
                $studioInherited = ($studio !== '');
            }
        }
        $gallery = [];
        $galRaw = json_decode((string)($p['gallery_images'] ?? ''), true);
        if (is_array($galRaw)) { foreach ($galRaw as $g) { $u = $absUrl(is_string($g) ? $g : ''); if ($u !== '') { $gallery[] = $u; } } }
        $video360 = $absUrl($p['video_360_url'] ?? '');
        // Per-produkt volba sekcí Galerie (checkboxy v CRM): vypnutá sekce se na eshop nepošle.
        // show_studio vypne i DĚDĚNOU studiovku (platí pro celý produkt) → katalog spadne na image.
        $showStudio  = !isset($p['show_studio'])  || (int)$p['show_studio']  === 1;
        $showGallery = !isset($p['show_gallery']) || (int)$p['show_gallery'] === 1;
        $show360     = !isset($p['show_360'])     || (int)$p['show_360']     === 1;
        if (!$showStudio)  { $studio = ''; $studioInherited = false; }
        if (!$showGallery) { $gallery = []; }
        if (!$show360)     { $video360 = ''; }

        // Pobočka kusu: autorita = branch_id řádku (import i přesuny ho drží v kroku se
        // stock_key). Fallback přes stock_key platí JEN pro čerstvou DB, kde sloupec
        // branch_id ještě neexistuje (feed nevolá ensureSkladBranchSchema()).
        $branchId = (int)($p['branch_id'] ?? 0) ?: skladBranchIdForStockKey((string)($p['stock_key'] ?? ''));
        $branchLabel = skladBranchLabel($branchId);
        $productType = trim((string)($raw['[PARAMETER "Typ zařízení"]'] ?? $raw['PRODUKT_TYP'] ?? ''));
        $accessoryForModel = trim((string)($raw['[PARAMETER "Pro model"]'] ?? ''));
        $accessoryProperty = trim((string)($raw['[PARAMETER "Vlastnost"]'] ?? ''));
        $accessoryNote = trim((string)($raw['[PARAMETER "Vlastní text"]'] ?? ''));
        $processorFamily = trim((string)($raw['[PARAMETER "Výrobce procesoru"]'] ?? $raw['PROCESOR_TYP'] ?? ''));
        $processor = trim((string)($raw['[PARAMETER "Procesor"]'] ?? ''));

        $products[] = [
            'code'                 => (string)$p['product_code'],
            'title'                => (string)$p['title'],
            'manufacturer'         => $p['manufacturer'] !== null ? (string)$p['manufacturer'] : null,
            'category_code'        => $p['category_code'] !== null ? (string)$p['category_code'] : null,
            'product_type'         => $productType !== '' ? $productType : null,
            // PC komponenta naskladněná formulářem „PC komponenty" (v4.7.0): skupina pro
            // strom e-shopu (Ostatní zařízení › Komponenty › …); u ostatních kusů null.
            'component_group'      => (string)($raw['KATALOG_REZIM'] ?? '') === 'component'
                                        ? (trim((string)($raw['KOMPONENTA_SKUPINA'] ?? '')) ?: 'Další komponenty') : null,
            'model'                => $p['model'] !== null ? (string)$p['model'] : null,
            'accessory_for_model'  => $accessoryForModel !== '' ? $accessoryForModel : null,
            'accessory_property'   => $accessoryProperty !== '' ? $accessoryProperty : null,
            'accessory_note'       => $accessoryNote !== '' ? $accessoryNote : null,
            'capacity'             => $p['capacity'] !== null ? (string)$p['capacity'] : null,
            'color'                => $p['color'] !== null ? (string)$p['color'] : null,
            'grade'                => $p['grade'] !== null ? (string)$p['grade'] : null,
            'battery'              => $p['battery'] !== null ? (string)$p['battery'] : null,
            'processor_family'     => $processorFamily !== '' ? $processorFamily : null,
            'processor'            => $processor !== '' ? $processor : null,
            'price'                => (float)$p['price'],
            'currency'             => 'CZK',
            'prices_include_vat'   => true,
            'vat_margin_scheme_90' => (bool)$margin90,
            'in_stock'             => ((int)$p['stock_qty'] - (int)($p['reserved_qty'] ?? 0)) > 0,
            'stock_qty'            => max(0, (int)$p['stock_qty'] - (int)($p['reserved_qty'] ?? 0)),
            'stock_total'          => (int)$p['stock_qty'],                    // fyzicky na prodejně (vč. rezervovaných)
            'reserved_qty'         => (int)($p['reserved_qty'] ?? 0),          // čeká na vyzvednutí a zaplacení
            'stock_location'       => (string)($p['stock_key'] ?? ''),
            'branch_id'            => $branchId,
            'branch_label'         => $branchLabel,   // „Praha 8 - Karlín" / „Praha 1 - Černá Růže"
            'short_description'    => $shortDesc,
            'eshop_note'           => trim((string)($p['eshop_note'] ?? '')) ?: null,
            'image'                => $img !== '' ? $img : null,
            'studio_image'         => $studio !== '' ? $studio : null,
            'studio_inherited'     => $studioInherited,   // true = zděděná z knihovny modelů (ne per-produkt)
            'gallery_images'       => $gallery,           // vždy pole (i prázdné) → eshop může map()
            'video_360_url'        => $video360 !== '' ? $video360 : null,
            'has_360'              => $video360 !== '',   // odvozeno z videa
            'show_360'             => $show360,           // eshop podle toho gate-uje 360° prohlídku (snímky čte z disku)
            'pcr_result'           => $p['pcr_result'] !== null ? (string)$p['pcr_result'] : null,
            'added_at'             => $p['added_at'] !== null ? (string)$p['added_at'] : null,
            'updated_at'           => (string)$p['updated_at'],
            'last_seen_at'         => (string)$p['last_seen_at'],
            // Kompletní zdrojová data (SHORT_DESCRIPTION, RAM, procesor, ročník, generace, CPU/GPU…).
            // Pozn.: [IMAGES] z tohoto pole jsou cizí URL — pro obrázek použij pole `image`.
            'attributes'           => $raw,
        ];
    }

    echo json_encode([
        'ok'           => true,
        'generated_at' => date('c'),
        'count'        => count($products),
        'total'        => $total,
        'limit'        => $limit,
        'offset'       => $offset,
        'products'     => $products,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}

<?php
/**
 * SKLAD → PRODUKTY — bazarová elektronika a příslušenství pro e-shop.
 * Plní se importem souboru z naskladňovací Mac appky (~/Desktop/AppleFix-produkty.csv,
 * formát Upgates CSV). Import = upsert podle kódu produktu (sériové číslo / AFX-…),
 * takže opakované nahrání stejného souboru nic nerozbije.
 * Servisní náhradní díly zůstávají v záložce Servis (inventory.php) — oddělené tabulky.
 */
require_once 'includes/config.php';
require_once 'includes/functions.php';
require_once 'includes/product_catalog.php';
require_once 'includes/header.php';
ensureProductsTable();
ensureProductsPosColumn();
ensureProductsCrmColumns();

$canManage = crmCanManageProducts();

// výchozí prodejna dle pobočky přihlášeného (Na Příkopě = Černá Růže = sklad vaclavak)
$__myBranch = null;
try {
    $__bs = $pdo->prepare("SELECT code FROM branches WHERE id = ?");
    $__bs->execute([(int)getCurrentStaffBranchId()]);
    $__myBranch = (string)$__bs->fetchColumn();
} catch (Throwable $e) {}
$defaultStockKey = $__myBranch === 'prikope' ? 'vaclavak' : 'karlin';

$limit = 50;
$page = isset($_GET['p']) && is_numeric($_GET['p']) ? (int)$_GET['p'] : 1;
if ($page < 1) $page = 1;
$offset = ($page - 1) * $limit;

$search = trim((string)($_GET['search'] ?? ''));
$avail = (string)($_GET['avail'] ?? '');   // '' = vše, 'in' = skladem, 'out' = vyprodáno, 'loan' = zapůjčené
ensureProductsLoanColumns();
ensureSkladBranchSchema();
ensureProductsHideEshopColumn();
ensureEshopReservationSchema();   // reserved_qty — badge „rezervováno pro e-shop"
// Pobočka skladu (vybraná ?branch, jinak vlastní). Vidí se obě; MĚNIT jen zaměstnanec pobočky.
$skladBranch = skladBranchOrOwn();
$canModifyStock = crmCanModifyBranchStock($skladBranch);
$canManageBranch = $canManage && $canModifyStock;
// Prodejna (stock_key) i nová položka jdou do PRÁVĚ zobrazené pobočky (ne dle přihlášeného).
$skladBranchCode = skladBranchCode($skladBranch);
$defaultStockKey = $skladBranchCode === 'prikope' ? 'vaclavak' : 'karlin';

$where_clauses = ['branch_id = ?'];
$params = [$skladBranch];
if ($search !== '') {
    $where_clauses[] = "(title LIKE ? OR product_code LIKE ? OR model LIKE ?)";
    $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%";
}
if ($avail === 'in')   { $where_clauses[] = "stock_qty > 0 AND loan_at IS NULL"; }
if ($avail === 'out')  { $where_clauses[] = "stock_qty <= 0"; }
if ($avail === 'loan') { $where_clauses[] = "loan_at IS NOT NULL"; }

// Kategorie: '' = Produkty (vše) · 'prislusenstvi' = jen doplňky (kabely, kryty, boxy, adaptéry…).
// Doplněk = má accessory-slovo v názvu, NEBO název/model neodpovídá žádnému zařízení/značce.
// (Zrcadlí kategorii „Příslušenství" na e-shopu; „kryt na iPhone" tak spadne mezi doplňky, ne mezi telefony.)
$cat = (string)($_GET['cat'] ?? '');
$isAccessoryTab = ($cat === 'prislusenstvi');
$isVykupTab = ($cat === 'vykupy');
$isComponentTab = ($cat === 'komponenty');   // PC komponenty (v4.7.0) — products.catalog_kind
ensureProductsVykupColumns();
ensureProductsCrmColumns();
$catWhere = ''; $catParams = [];
if ($isVykupTab) {
    // Výkupy = kusy naskladněné z výkupních listů (products.is_vykup; mají
    // vlastní záložku a do Produktů/Příslušenství se nemíchají)
    $where_clauses[] = "COALESCE(is_vykup, 0) = 1";
} elseif ($isAccessoryTab) {
    $__ac = afxProductAccessoryCond();   // jediný zdroj pravdy (functions.php)
    $catWhere = $__ac['sql'];
    $where_clauses[] = $catWhere;
    foreach ($__ac['params'] as $__p) { $params[] = $__p; $catParams[] = $__p; }
    $where_clauses[] = "COALESCE(is_vykup, 0) = 0";
} elseif ($isComponentTab) {
    $catWhere = "catalog_kind = 'component'";
    $where_clauses[] = $catWhere;
    $where_clauses[] = "COALESCE(is_vykup, 0) = 0";
} else {
    $where_clauses[] = "COALESCE(is_vykup, 0) = 0";
}
$where_sql = " WHERE " . implode(" AND ", $where_clauses);

$total_stmt = $pdo->prepare("SELECT COUNT(*) FROM products" . $where_sql);
$total_stmt->execute($params);
$total_count = (int)$total_stmt->fetchColumn();
$total_pages = (int)ceil($total_count / $limit);

// Hledaný kus může být v JINÉ záložce (Výkupy / Příslušenství) nebo na druhé pobočce —
// např. iPhone založený z výkupního listu je jen ve Výkupech, takže hledání v běžných
// Produktech vrátilo prázdno, i když kus existuje. Najdi ho a přepni zobrazení tam.
$gsAltUrl = '';
if ($search !== '' && $total_count === 0) {
    try {
        $alt = $pdo->prepare("SELECT id, branch_id, COALESCE(is_vykup,0) AS is_vykup FROM products
            WHERE title LIKE ? OR product_code LIKE ? OR model LIKE ? ORDER BY (stock_qty > 0) DESC, id DESC LIMIT 1");
        $alt->execute(["%$search%", "%$search%", "%$search%"]);
        if ($a = $alt->fetch(PDO::FETCH_ASSOC)) {
            $altCat = '';
            if ((int)$a['is_vykup'] === 1) { $altCat = 'vykupy'; }
            elseif ($isComponentTab) { $altCat = ''; }   // mimo komponenty → hledej ve „všech" produktech
            else {
                $__ac2 = afxProductAccessoryCond();
                $isAcc = $pdo->prepare("SELECT COUNT(*) FROM products WHERE id = ? AND " . $__ac2['sql']);
                $isAcc->execute(array_merge([(int)$a['id']], $__ac2['params']));
                if ((int)$isAcc->fetchColumn() > 0) { $altCat = 'prislusenstvi'; }
            }
            $altBranch = (int)$a['branch_id'] ?: (int)$skladBranch;
            if ($altCat !== $cat || $altBranch !== (int)$skladBranch) {
                $gsAltUrl = 'products.php?branch=' . $altBranch . ($altCat !== '' ? '&cat=' . $altCat : '') . '&search=' . rawurlencode($search);
            }
        }
    } catch (Throwable $e) { error_log('products alt search: ' . $e->getMessage()); }
}

// Řazení klikem na záhlaví (v4.6.0) — klíč sloupce → SQL; výchozí zůstává added_at DESC, id DESC.
// Cena = to, co sloupec skutečně ukazuje (prodejní, u čerstvého výkupu nákupní); baterie „87 %" jako číslo;
// dostupnost: vyprodáno (0) < zapůjčeno (1) < skladem (2), pak podle kusů.
$sort = crmListSort([
    'title'   => 'title',
    'code'    => 'product_code',
    'grade'   => 'grade',
    'battery' => "CAST(NULLIF(REGEXP_REPLACE(COALESCE(battery, ''), '[^0-9]', ''), '') AS UNSIGNED)",
    'price'   => '(CASE WHEN price > 0 THEN price ELSE COALESCE(purchase_price, 0) END)',
    'avail'   => '(CASE WHEN loan_at IS NOT NULL THEN 1 WHEN stock_qty > 0 THEN 2 ELSE 0 END), stock_qty',
    'added'   => 'added_at, id',
    'loan'    => 'loan_at',
], 'added_at DESC, id DESC');
$stmt = $pdo->prepare("SELECT * FROM products" . $where_sql . " ORDER BY {$sort['sql']} LIMIT $limit OFFSET $offset");
$stmt->execute($params);
$products = $stmt->fetchAll();
// skladové kusy v interní opravě (tlačítko Reklamace, v3.96.0) — nejsou k prodeji, dokud zakázka neskončí
$__repairMap = crmStockRepairOrders(array_column($products, 'id'));

// Sloupec „Zápůjčka“ se ukazuje jen když dává smysl — při filtru Zapůjčeno,
// nebo když je na stránce aspoň jeden zapůjčený kus. Jinak by v široké tabulce
// zabíral místo naprázdno. Při přidání dalšího sloupce upravit i colspan níže.
$showLoanCol = ($avail === 'loan');
if (!$showLoanCol) {
    foreach ($products as $__p) { if (!empty($__p['loan_at'])) { $showLoanCol = true; break; } }
    unset($__p);
}

$statStmt = $pdo->prepare("SELECT COUNT(*) AS total,
        SUM(CASE WHEN stock_qty > 0 AND loan_at IS NULL THEN stock_qty ELSE 0 END) AS in_stock,
        SUM(CASE WHEN stock_qty > 0 AND loan_at IS NULL THEN price * stock_qty ELSE 0 END) AS stock_value,
        SUM(CASE WHEN loan_at IS NOT NULL THEN 1 ELSE 0 END) AS loaned
    FROM products WHERE branch_id = ?" . ($catWhere ? " AND $catWhere" : ""));
$statStmt->execute(array_merge([$skladBranch], $catParams));
$stats = $statStmt->fetch();

// Import z appky ODSTRANĚN (1.8.2026) — produkty se naskladňují výhradně v CRM.
?>
<?php if ($gsAltUrl !== ''): ?>
<div class="alert alert-info d-flex align-items-center gap-2">
    <i class="fas fa-circle-info"></i>
    <div>Hledaný kus je v jiné záložce nebo na jiné pobočce — přepínám tam… <a href="<?php echo e($gsAltUrl); ?>">Otevřít</a></div>
</div>
<script>window.location.replace(<?php echo json_encode($gsAltUrl); ?>);</script>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-0"><?php echo __('inventory'); ?></h2>
        <small class="text-muted"><?php echo $cat === 'prislusenstvi' ? 'Příslušenství' : ($isComponentTab ? 'PC komponenty' : 'Produkty pro e-shop'); ?>: <?php echo (int)($stats['total'] ?? 0); ?> ·
            skladem <?php echo (int)($stats['in_stock'] ?? 0); ?> ks ·
            hodnota <?php echo formatMoney((float)($stats['stock_value'] ?? 0)); ?><?php
            if ((int)($stats['loaned'] ?? 0) > 0): ?> · <a href="products.php?avail=loan" style="color:#A78BFA">zapůjčeno <?php echo (int)$stats['loaned']; ?></a><?php endif; ?></small>
    </div>
    <div class="d-flex gap-2 align-items-center flex-wrap justify-content-end">
        <button class="btn btn-outline-info" data-bs-toggle="collapse" data-bs-target="#filterPanel">
            <i class="fas fa-filter me-2"></i> <?php echo __('filters'); ?>
        </button>
        <button class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#stockHistoryModal" title="Posledních 20 naskladněných produktů — kdo je naskladnil a kdy">
            <i class="fas fa-clock-rotate-left me-2"></i> Historie naskladnění
        </button>
        <?php
        // předvolená prodejna tisku = právě zobrazená pobočka skladu (na stránce
        // tisku jde jedním klikem přepnout na Vše nebo druhou prodejnu)
        $__invSk = 'karlin';
        try {
            $__ib = $pdo->prepare("SELECT code FROM branches WHERE id = ?");
            $__ib->execute([(int)$skladBranch]);
            if ((string)$__ib->fetchColumn() === 'prikope') { $__invSk = 'vaclavak'; }
        } catch (Throwable $e) {}
        ?>
        <a class="btn btn-outline-secondary" href="print_inventura.php?prodejna=<?php echo e($__invSk); ?>&amp;auto=1" target="_blank"
           title="Inventurní soupis všech kusů skladem (= nabídka e-shopu) na papír A4 — s odškrtávacím polem na konci každého řádku">
            <i class="fas fa-print me-2"></i> Inventura A4
        </a>
        <?php if (!$canModifyStock): ?>
        <span class="badge bg-secondary align-self-center" title="Do skladu jiné pobočky můžeš jen nahlížet"><i class="fas fa-eye me-1"></i>jen prohlížení</span>
        <?php endif; ?>
        <?php if ($canManageBranch): ?>
        <button class="btn btn-success" id="productCreateOpen" data-bs-toggle="modal" data-bs-target="#productCreateModal">
            <i class="fas fa-box-open me-2"></i> <?php echo $isAccessoryTab ? 'Naskladnit příslušenství' : ($isComponentTab ? 'Naskladnit komponentu' : 'Naskladnit produkt'); ?>
        </button>
        <?php endif; ?>
    </div>
</div>

<?php require 'includes/inventory_tabs.php'; ?>

<?php
// Historie naskladnění — posledních 20 produktů (obdoba panelu „Naposledy přidané"
// v Mac appce): kdo kus naskladnil (created_by dle přihlášení) a kdy (added_at).
$__histRows = [];
try {
    $__histRows = $pdo->query(
        "SELECT title, product_code, price, source, created_by,
                COALESCE(added_at, first_seen_at) AS stocked_at
         FROM products
         ORDER BY COALESCE(added_at, first_seen_at) DESC, id DESC
         LIMIT 20"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $__histRows = []; }
?>

<style>
/* Našeptávač klientů v okně zápůjčky (v4.5.2): globální styl dělá položky seznamu průhledné,
   takže nabídka splývala s textem pod sebou. Tady má vlastní neprůhledný panel. */
#loanToSuggest {
  margin-top: 6px; padding: 5px;
  background: linear-gradient(180deg, #1f2229, #16181d);
  border: 1px solid rgba(255,255,255,.12); border-radius: 12px;
  box-shadow: 0 18px 44px rgba(0,0,0,.6) !important;
  -webkit-overflow-scrolling: touch; overscroll-behavior: contain;
}
#loanToSuggest .loan-sug {
  display: block; width: 100%; text-align: left;
  padding: 8px 10px !important; border: 0 !important; border-radius: 8px !important;
  background: transparent !important; color: #f2f4f8 !important;
}
#loanToSuggest .loan-sug + .loan-sug { margin-top: 1px; }
#loanToSuggest .loan-sug .fw-semibold { font-size: 14px !important; line-height: 1.3; }
#loanToSuggest .loan-sug .small { font-size: 12.5px !important; line-height: 1.3; margin-top: 1px; color: rgba(235,240,250,.62) !important; }
#loanToSuggest .loan-sug:hover,
#loanToSuggest .loan-sug:focus-visible { background: #0a84ff !important; color: #fff !important; outline: none; }
#loanToSuggest .loan-sug:hover .small,
#loanToSuggest .loan-sug:focus-visible .small { color: rgba(255,255,255,.86) !important; }
html[data-lg-theme="light"] #loanToSuggest {
  background: #fff; border-color: rgba(16,22,34,.14);
  box-shadow: 0 18px 44px rgba(16,22,34,.22) !important;
}
html[data-lg-theme="light"] #loanToSuggest .loan-sug { color: #10161f !important; }
html[data-lg-theme="light"] #loanToSuggest .loan-sug .small { color: rgba(16,22,34,.6) !important; }
html[data-lg-theme="light"] #loanToSuggest .loan-sug:hover,
html[data-lg-theme="light"] #loanToSuggest .loan-sug:focus-visible { color: #fff !important; }
html[data-lg-theme="light"] #loanToSuggest .loan-sug:hover .small,
html[data-lg-theme="light"] #loanToSuggest .loan-sug:focus-visible .small { color: rgba(255,255,255,.86) !important; }
/* Tabulka produktů (v4.5.2): globální styl nafukuje každý <span>, .small a .badge na 18 px,
   takže štítky a data byly větší než název produktu a sloupce se mačkaly. Tady má tabulka
   vlastní velikosti: úzké sloupce (kód, stav, baterie, cena, datum, akce) se smrští na obsah,
   místo dostane Produkt, Dostupnost a Zápůjčka. */
.afx-prod-table > thead > tr > th { white-space: nowrap; }
.afx-prod-table > tbody > tr > td { padding-top: 11px; padding-bottom: 11px; font-size: 13.5px; }
.afx-prod-table th.c-tight, .afx-prod-table td.c-tight { width: 1%; white-space: nowrap; }
.afx-prod-table td span { font-size: inherit !important; }
.afx-prod-table td.c-prod { min-width: 250px; }
.afx-prod-table .pt-title { font-size: 14px; font-weight: 600; line-height: 1.3; }
.afx-prod-table .pt-sub { font-size: 12px; line-height: 1.35; margin-top: 2px; color: rgba(235,240,250,.6); }
.afx-prod-table td code { font-size: 12px; white-space: nowrap; }
.afx-prod-table td.c-price { font-size: 14px; }
.afx-prod-table .pt-note { font-size: 11.5px; font-weight: 400; line-height: 1.35; margin-top: 3px; color: rgba(235,240,250,.6); }
.afx-prod-table .pt-line { margin-top: 4px; }
.afx-prod-table .pt-note.is-reserved { color: #ffd479; }
html[data-lg-theme="light"] .afx-prod-table .pt-note.is-reserved { color: #a35a00; }
.afx-prod-table td .badge.pt-chip {
  font-size: 11.5px !important; font-weight: 600; line-height: 1.2; letter-spacing: 0;
  padding: 3px 8px !important; border-radius: 999px !important; white-space: nowrap;
}
.afx-prod-table td .badge.pt-chip.is-loan {
  background: rgba(139,92,246,.2) !important; color: #cdbdff !important; border: 1px solid rgba(139,92,246,.45) !important;
}
html[data-lg-theme="light"] .afx-prod-table td .badge.pt-chip.is-loan { background: rgba(139,92,246,.14) !important; color: #5b33c4 !important; }
.afx-prod-table td.c-avail { min-width: 150px; }
.afx-prod-table .pt-date { font-size: 12.5px; line-height: 1.35; }
.afx-prod-table td.c-loan { min-width: 190px; max-width: 280px; }
.afx-prod-table .pt-loan-note { font-size: 12.5px; font-weight: 600; line-height: 1.35; white-space: normal; }
.afx-prod-table .pt-loan-who { font-size: 12px; line-height: 1.35; margin-top: 3px; }
.afx-prod-table .afx-row-actions { flex-wrap: nowrap; }
.afx-prod-table .afx-row-actions .btn .pt-btn-label { font-size: 12px !important; font-weight: 600; }
html[data-lg-theme="light"] .afx-prod-table .pt-sub,
html[data-lg-theme="light"] .afx-prod-table .pt-note { color: rgba(16,22,34,.6); }
/* Naskladnění — přepínač druhu zboží a kolonky PC komponent (v4.7.0) */
.pc-preview-desc { color: rgba(255,255,255,.75); overflow-wrap: anywhere; }
html[data-lg-theme="light"] .pc-preview-desc { color: rgba(16,22,34,.75); }
/* tablet: Bootstrap drží okno na 500 px až do 992 px, sloupce col-md-* se v něm mačkaly */
@media (min-width: 576px) and (max-width: 1199.98px) {
  #productCreateModal .modal-dialog { max-width: calc(100vw - 32px); }
}
@media (max-width: 991.98px) {
  .pc-mode-switch .pc-mode-label { flex: 0 0 100%; padding: 2px 6px; }
}
.pc-mode-switch {
  display: flex; align-items: center; flex-wrap: wrap; gap: 6px;
  padding: 6px; border-radius: 14px;
  background: rgba(255,255,255,.05); border: 1px solid rgba(255,255,255,.1);
}
.pc-mode-switch .pc-mode-label {
  font-size: 12px !important; font-weight: 600; letter-spacing: .02em; text-transform: uppercase;
  color: rgba(235,240,250,.55); padding: 0 8px 0 6px;
}
.pc-mode-switch .pc-mode-btn {
  flex: 1 1 150px; display: inline-flex; align-items: center; justify-content: center; gap: 8px;
  min-height: 40px; padding: 8px 14px; border-radius: 10px; border: 1px solid transparent;
  background: transparent; color: rgba(235,240,250,.78);
  font-size: 14px !important; font-weight: 600; line-height: 1.2; cursor: pointer;
  transition: background .15s ease, color .15s ease, border-color .15s ease;
}
.pc-mode-switch .pc-mode-btn i { font-size: 14px; opacity: .85; }
.pc-mode-switch .pc-mode-btn:hover { background: rgba(255,255,255,.07); color: #fff; }
.pc-mode-switch .pc-mode-btn:focus-visible { outline: 2px solid #55d4ff; outline-offset: 1px; }
.pc-mode-switch .pc-mode-btn.active {
  background: linear-gradient(180deg, rgba(85,212,255,.26), rgba(10,132,255,.24));
  border-color: rgba(85,212,255,.55); color: #fff;
  box-shadow: 0 4px 14px -6px rgba(10,132,255,.7);
}
.pc-comp-box {
  padding: 14px 16px 16px; border-radius: 14px;
  background: rgba(85,212,255,.06); border: 1px solid rgba(85,212,255,.22);
}
.pc-comp-box .pc-comp-head {
  display: flex; align-items: center; gap: 8px; margin-bottom: 10px;
  font-size: 13.5px !important; font-weight: 600; color: #9fe6ff;
}
.pc-comp-box .pc-comp-head span { font-size: inherit !important; }
.pc-comp-box .pc-comp-empty { font-size: 13px !important; color: rgba(235,240,250,.6); }
html[data-lg-theme="light"] .pc-mode-switch { background: rgba(16,22,34,.04); border-color: rgba(16,22,34,.12); }
html[data-lg-theme="light"] .pc-mode-switch .pc-mode-label { color: rgba(16,22,34,.72); } /* dřív .55 = 3,9 : 1 */
html[data-lg-theme="light"] .pc-mode-switch .pc-mode-btn { color: rgba(16,22,34,.75); }
html[data-lg-theme="light"] .pc-mode-switch .pc-mode-btn:hover { background: rgba(16,22,34,.06); color: #10161f; }
html[data-lg-theme="light"] .pc-mode-switch .pc-mode-btn.active {
  background: linear-gradient(180deg, #0a6fd6, #0058bd); border-color: #0058bd; color: #fff; /* dřív #2f9bff→#0a7bf0 = 2,9 : 1 */
}
html[data-lg-theme="light"] .pc-comp-box { background: rgba(10,132,255,.05); border-color: rgba(10,132,255,.25); }
html[data-lg-theme="light"] .pc-comp-box .pc-comp-head { color: #0a63c7; }
html[data-lg-theme="light"] .pc-comp-box .pc-comp-empty { color: rgba(16,22,34,.68); }
/* Štítek PČR v naskladnění: barvy podle stavu (data-pcr nastavuje setBadge). Dřív inline
   styl jen pro tmavý vzhled — ve světlém šedá #9aa3b2 na bílé = 2,5 : 1. */
#pcPcrBadge { background: rgba(255,255,255,.06); color: #9aa3b2; }
#pcPcrBadge[data-pcr="clean"] { background: rgba(26,140,86,.25); color: #6fe08d; }
#pcPcrBadge[data-pcr="stolen"] { background: rgba(200,40,40,.3); color: #ff8080; }
#pcPcrBadge[data-pcr="unknown"], #pcPcrBadge[data-pcr="error"] { background: rgba(150,120,30,.25); color: #ffd76b; }
html[data-lg-theme="light"] #pcPcrBadge { background: rgba(16,22,34,.06); color: #4a5361; }
html[data-lg-theme="light"] #pcPcrBadge[data-pcr="clean"] { background: rgba(36,160,74,.13); color: #14702f; }
html[data-lg-theme="light"] #pcPcrBadge[data-pcr="stolen"] { background: rgba(224,69,58,.12); color: #b3261c; }
html[data-lg-theme="light"] #pcPcrBadge[data-pcr="unknown"],
html[data-lg-theme="light"] #pcPcrBadge[data-pcr="error"] { background: rgba(224,138,0,.14); color: #8a5200; }
/* Výsledek k IMEI / z připojeného zařízení: tón podle data-tone, zvýraznění třídami pc-ii-*.
   Dřív inline barvy pro tmavý vzhled (světlá zelená/žlutá na bílé 1,5–1,9 : 1). */
#pcImeiInfo { color: rgba(255,255,255,.6); }
#pcImeiInfo[data-tone="ok"], #pcImeiInfo .pc-ii-ok { color: #7ce39a; }
#pcImeiInfo[data-tone="warn"], #pcImeiInfo .pc-ii-warn { color: #ffc46b; }
#pcImeiInfo[data-tone="bad"], #pcImeiInfo .pc-ii-bad { color: #ff6b6b; }
#pcImeiInfo .pc-ii-muted { color: rgba(235,240,250,.62); }
html[data-lg-theme="light"] #pcImeiInfo { color: rgba(16,22,34,.68); }
html[data-lg-theme="light"] #pcImeiInfo[data-tone="ok"], html[data-lg-theme="light"] #pcImeiInfo .pc-ii-ok { color: #14702f; }
html[data-lg-theme="light"] #pcImeiInfo[data-tone="warn"], html[data-lg-theme="light"] #pcImeiInfo .pc-ii-warn { color: #8a5200; }
html[data-lg-theme="light"] #pcImeiInfo[data-tone="bad"], html[data-lg-theme="light"] #pcImeiInfo .pc-ii-bad { color: #b3261c; }
html[data-lg-theme="light"] #pcImeiInfo .pc-ii-muted { color: rgba(16,22,34,.62); }
/* Dotyk / telefon: akční tlačítka v řádku tabulky byla 32 px široká a zavírací křížek
   a malá tlačítka v okně naskladnění 32–34 px — cíl aspoň 40 × 40 px. */
/* QA 12/2026 — čitelnost seznamu produktů (oba vzhledy):
   - ikona „bez fotky" měla text-muted + opacity .25 → 1,4–1,5 : 1; teď ≥ 3 : 1
   - čas přidání ve světlém 4,45 : 1, „Prodáno na kase" 4,49 : 1 → ≥ 4,5
   - vysvětlivky ikon v pruhu nad záložkami (includes/inventory_tabs.php) ve světlém 3,9 : 1
   - ikona Reklamace #f97316 ve světlém 2,5 : 1 → #c2410c; fialová zápůjčky ve světlém
     (#8B5CF6 4,2 : 1 u textu „Vráceno") → #6d28d9 */
.afx-prod-table .pt-nophoto-ico { color: rgba(255,255,255,.62); }
html[data-lg-theme="light"] .afx-prod-table .pt-nophoto-ico { color: rgba(0,0,0,.5); }
/* prázdný seznam: ikona s opacity .25 měla 1,7–2,2 : 1 → ≥ 3 : 1 */
.afx-prod-table .afx-empty-ico { color: rgba(255,255,255,.5); }
html[data-lg-theme="light"] .afx-prod-table .afx-empty-ico { color: rgba(0,0,0,.45); }
html[data-lg-theme="light"] .afx-prod-table .pt-date .afx-datetime-t { color: rgba(0,0,0,.62) !important; opacity: 1 !important; }
html[data-lg-theme="light"] .afx-prod-table td .badge.bg-warning.text-dark { color: #8a3d00 !important; }
html[data-lg-theme="light"] .afx-row-legend { color: rgba(0,0,0,.64); }
html[data-lg-theme="light"] .afx-row-legend i[style*="f97316"] { color: #c2410c !important; }
.afx-prod-table .pt-rekl-ico { color: #f97316; }
html[data-lg-theme="light"] .afx-prod-table .pt-rekl-ico { color: #c2410c; }
.afx-prod-table .pt-loan-ico { color: #a78bfa !important; }
html[data-lg-theme="light"] .afx-prod-table .pt-loan-ico { color: #6d28d9 !important; }
@media (pointer: coarse), (max-width: 575.98px) {
  .afx-prod-table .afx-row-actions > .btn,
  .afx-prod-table td.c-tight > .btn-sm { min-width: 40px !important; min-height: 40px !important; justify-content: center; }
  #productCreateModal .btn-close { width: 40px; height: 40px; padding: 0; background-size: 14px; }
  #productCreateModal .btn-sm { min-height: 40px !important; }
  /* pruh pobočky nad záložkami (includes/inventory_tabs.php): „Přepnout pobočku" 34 px */
  a.btn-sm[href="inventory.php"] { min-height: 40px !important; display: inline-flex; align-items: center; }
}
/* Okno naskladnění na iPadu/telefonu (≤ 1080 px): tělo okna mělo výšku odhadnutou
   globálně (100dvh − 210 px) bez ohledu na skutečnou hlavičku a patičku (na telefonu
   má patička dva řádky tlačítek) → poslední pole končilo natěsno u patičky / pod ní.
   Teď se tělo jen roztáhne do zbytku okna (flex) a okno nikdy nepřeroste obrazovku;
   rezerva dole + scroll-padding drží zaměřené pole nad patičkou s tlačítky. */
@media (max-width: 1080px) {
  #productCreateModal .modal-content { max-height: calc(100dvh - var(--bs-modal-margin, .5rem) * 2); }
  #productCreateModal .modal-header,
  #productCreateModal .modal-footer { flex-shrink: 0; }
  #productCreateModal .modal-body {
    max-height: none; flex: 1 1 auto; min-height: 0; overflow-y: auto;
    padding-bottom: 32px !important; scroll-padding-bottom: 32px;
    overscroll-behavior: contain;
  }
}
/* Telefon: patička okna v jednom řádku (Zrušit + hlavní tlačítko), hláška nad nimi
   jen když něco hlásí — dřív se zalomila do dvou řádků a ubírala 55 px z formuláře. */
@media (max-width: 575.98px) {
  #productCreateModal .modal-footer { flex-wrap: wrap; gap: 8px; }
  #productCreateModal .modal-footer > * { margin: 0 !important; }
  #productCreateModal #pcMsg { flex: 1 0 100%; }
  #productCreateModal #pcMsg:empty { display: none; }
  #productCreateModal .modal-footer > .btn-secondary { flex: 0 0 auto; }
  #productCreateModal #pcSavePrintBtn { flex: 1 1 0; min-width: 0; white-space: normal !important; line-height: 1.2; } /* v2 .btn má nowrap !important — na 360 px text přetékal o 4 px */
}
/* filtry seznamu: „Použít“ / „Zrušit“ měly na telefonu 32 px → dotykový cíl 40 px */
@media (max-width: 575.98px), (pointer: coarse) {
  form[action="products.php"] .btn-sm { min-height: 40px !important; }
}
</style>
<!-- Zapůjčeno / komisní prodej: kus fyzicky není u nás, ale ve skladu zůstává -->
<div class="modal fade" id="productLoanModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header border-0">
        <h5 class="modal-title"><i class="fas fa-hand-holding-heart me-2" style="color:#8B5CF6"></i>Zapůjčeno / komisní prodej</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="small text-white-75 mb-3" id="loanProductTitle"></div>
        <input type="hidden" id="loanProductId">
        <div class="mb-3">
          <label class="form-label small">Komu <span class="text-danger">*</span></label>
          <div class="position-relative">
            <input type="text" class="form-control" id="loanTo" placeholder="začni psát jméno nebo telefon klienta…" maxlength="120" autocomplete="off">
            <input type="hidden" id="loanCustomerId">
            <div id="loanToSuggest" class="position-absolute w-100" style="z-index:1060; top:100%; max-height:260px; overflow-y:auto; display:none"></div>
          </div>
          <div class="form-text small" id="loanToHint">Vyber klienta z databáze — zápůjčka se pak ukáže v jeho kartě. Jde napsat i jméno mimo databázi.</div>
        </div>
        <div class="mb-2">
          <label class="form-label small">Důvod zapůjčení / poznámka</label>
          <input type="text" class="form-control" id="loanNote" placeholder="např. náhrada po dobu servisu, vrátí 20. 10." maxlength="255">
          <div class="form-text small">Ukáže se v seznamu skladu ve sloupci Zápůjčka.</div>
        </div>
        <div class="small text-white-50">Kus zůstane ve skladu i v přehledech, ale na e-shop se posílat nebude.</div>
      </div>
      <div class="modal-footer border-0">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Zrušit</button>
        <button type="button" class="btn text-white" style="background:#8B5CF6" id="loanSaveBtn">Označit jako zapůjčené</button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="stockHistoryModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-secondary text-white">
            <div class="modal-header border-secondary">
                <h5 class="modal-title"><i class="fas fa-clock-rotate-left me-2 text-info"></i>Historie naskladnění — posledních 20 produktů</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="table-responsive">
                    <table class="table table-dark table-hover align-middle mb-0">
                        <thead><tr><th>Produkt</th><th class="text-end">Cena</th><th>Naskladnil</th><th>Kdy</th></tr></thead>
                        <tbody>
                        <?php if (empty($__histRows)): ?>
                            <tr><td colspan="4" class="text-center text-white-50 py-4">Zatím žádné naskladněné produkty.</td></tr>
                        <?php else: foreach ($__histRows as $hr):
                            $__hrTs = $hr['stocked_at'] ? strtotime((string)$hr['stocked_at']) : false;
                            // čas 00:00 = appka poslala jen datum → hodiny nezobrazovat
                            $__hrWhen = $__hrTs ? date(date('H:i', $__hrTs) === '00:00' ? 'j.n.Y' : 'j.n.Y H:i', $__hrTs) : '—';
                            $__hrWho = trim((string)($hr['created_by'] ?? ''));
                        ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold"><?php echo e($hr['title']); ?></div>
                                    <div class="small text-white-50 font-monospace"><?php echo e($hr['product_code']); ?></div>
                                </td>
                                <td class="text-end fw-bold" style="white-space:nowrap;"><?php echo number_format((float)$hr['price'], 0, ',', ' '); ?> Kč</td>
                                <td>
                                    <?php echo $__hrWho !== '' ? e($__hrWho) : '<span class="text-white-50">appka</span>'; ?>
                                    <?php if (($hr['source'] ?? 'app') !== 'crm'): ?><div class="small text-white-50">import z appky</div><?php endif; ?>
                                </td>
                                <td style="white-space:nowrap;"><?php echo e($__hrWhen); ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="collapse mb-4 <?php echo ($search !== '' || $avail !== '') ? 'show' : ''; ?>" id="filterPanel">
    <div class="card card-body shadow-sm">
        <form action="products.php" method="GET" class="row g-3">
            <input type="hidden" name="branch" value="<?php echo (int)$skladBranch; ?>">
            <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?php echo e($cat); ?>"><?php endif; ?>
            <?php foreach (crmSortQueryParams($sort) as $__sk => $__sv): ?><input type="hidden" name="<?php echo e($__sk); ?>" value="<?php echo e($__sv); ?>"><?php endforeach; ?>
            <div class="col-md-6">
                <label class="form-label small">Hledat (název, kód, model)</label>
                <input type="text" name="search" class="form-control form-control-sm" value="<?php echo e($search); ?>" placeholder="např. iPhone 13, F2LLD…">
            </div>
            <div class="col-md-3">
                <label class="form-label small">Dostupnost</label>
                <select name="avail" class="form-select form-select-sm">
                    <option value="" <?php echo $avail === '' ? 'selected' : ''; ?>>Vše</option>
                    <option value="in" <?php echo $avail === 'in' ? 'selected' : ''; ?>>Skladem</option>
                    <option value="out" <?php echo $avail === 'out' ? 'selected' : ''; ?>>Vyprodáno</option>
                    <option value="loan" <?php echo $avail === 'loan' ? 'selected' : ''; ?>>Zapůjčeno/Komisní prod.</option>
                </select>
            </div>
            <div class="col-md-3 d-flex align-items-end gap-2">
                <button type="submit" class="btn btn-sm btn-primary flex-grow-1"><?php echo __('apply_btn'); ?></button>
                <a href="products.php?branch=<?php echo (int)$skladBranch; ?><?php echo $cat !== '' ? '&cat=' . e($cat) : ''; ?>" class="btn btn-sm btn-outline-secondary"><?php echo __('reset_btn'); ?></a>
            </div>
        </form>
    </div>
</div>

<?php /* gx-0: jediný sloupec — vodorovný gutter (1.5rem = 27 px při 18px písmu) vystrkoval
         řádek o 1,5 px za okraj obsahu na telefonu; čistý posun karty byl stejně nulový */ ?>
<div class="row gx-0 gy-4">
    <div class="col-12">
        <div class="card shadow-sm border-0">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 afx-prod-table"<?php echo crmSortTableAttrs($sort); ?>>
                        <thead class="table-dark">
                            <tr>
                                <th class="ps-4 c-tight"><?php echo __('photo_col'); ?></th>
                                <?php echo crmSortTh('title', 'Produkt'); ?>
                                <?php echo crmSortTh('code', 'Kód', 'class="c-tight"'); ?>
                                <?php echo crmSortTh('grade', 'Stav', 'class="c-tight"'); ?>
                                <?php echo crmSortTh('battery', 'Baterie', 'class="c-tight"'); ?>
                                <?php echo crmSortTh('price', 'Cena', 'class="c-tight"'); ?>
                                <?php echo crmSortTh('avail', 'Dostupnost'); ?>
                                <?php echo crmSortTh('added', 'Naskladněno', 'class="c-tight"'); ?>
                                <?php if ($showLoanCol): ?><?php echo crmSortTh('loan', 'Zápůjčka'); ?><?php endif; ?>
                                <th class="text-end pe-4 c-tight"><?php echo __('action'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($products)): ?>
                                <tr>
                                    <td colspan="<?php echo $showLoanCol ? 10 : 9; ?>" class="text-center py-5 text-muted">
                                        <i class="fas fa-mobile-alt fa-3x mb-3 d-block afx-empty-ico" aria-hidden="true"></i>
                                        Zatím žádné produkty.<?php echo $canManage ? ' Naskladni první kus tlačítkem „Naskladnit produkt" vpravo nahoře.' : ''; ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($products as $p): ?>
                                <?php $img = productImageDisplayUrl($p['image_url'] ?? ''); ?>
                                <tr>
                                    <td class="ps-4 c-tight">
                                        <?php if ($img !== ''): ?>
                                            <a href="<?php echo e($img); ?>" data-fancybox="products">
                                                <img src="<?php echo e($img); ?>" class="rounded shadow-sm" style="width: 40px; height: 40px; object-fit: cover;" loading="lazy">
                                            </a>
                                        <?php else: ?>
                                            <div class="bg-dark bg-opacity-25 rounded d-flex align-items-center justify-content-center shadow-sm border border-secondary" style="width: 40px; height: 40px;">
                                                <i class="fas fa-image pt-nophoto-ico" aria-hidden="true"></i>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="prod-preview c-prod" data-id="<?php echo (int)$p['id']; ?>" style="cursor:pointer;" title="Kliknutím otevřeš detail produktu">
                                        <div class="pt-title"><?php echo e($p['title']); ?></div>
                                        <div class="pt-sub">
                                            <?php echo e(trim(($p['manufacturer'] ?? '') . ' ' . ($p['model'] ?? ''))); ?>
                                            <?php if (!empty($p['capacity'])): ?> · <?php echo e($p['capacity']); ?><?php endif; ?>
                                            <?php if (!empty($p['color'])): ?> · <?php echo e($p['color']); ?><?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="c-tight"><code><?php echo e($p['product_code']); ?></code></td>
                                    <td class="c-tight">
                                        <?php if (!empty($p['grade'])): ?>
                                            <span class="badge bg-info text-dark pt-chip">Stav <?php echo e($p['grade']); ?></span>
                                        <?php else: ?>
                                            <span class="text-white-75">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="c-tight">
                                        <?php if (!empty($p['battery'])): ?>
                                            <span class="fw-medium"><?php echo e($p['battery']); ?></span>
                                        <?php else: ?>
                                            <span class="text-white-75">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="fw-bold text-primary c-tight c-price">
                                        <?php
                                        // Sloupec „Cena" je PRODEJNÍ cena. U čerstvého výkupu ještě není
                                        // stanovená (0) — místo nuly ukážeme, za kolik jsme kus vykoupili,
                                        // ať obsluha vidí, s čím počítat (marži řeší § 90 při prodeji).
                                        $__pp = isset($p['purchase_price']) ? (float)$p['purchase_price'] : 0.0;
                                        $__showBuy = ((float)$p['price'] <= 0) && $__pp > 0;
                                        ?>
                                        <?php if ($__showBuy): ?>
                                            <span class="text-warning" title="Výkupní (nákupní) cena — prodejní cena zatím nenastavená"><?php echo formatMoney($__pp); ?></span>
                                            <div class="pt-note fw-normal">výkup · bez prodejní ceny</div>
                                        <?php else: ?>
                                            <?php echo formatMoney((float)$p['price']); ?>
                                            <?php if ($__pp > 0): ?>
                                                <div class="pt-note fw-normal" title="Výkupní / nákupní cena">nákup <?php echo formatMoney($__pp); ?></div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="c-avail">
                                        <?php if (productIsLoaned($p)): ?>
                                            <span class="badge pt-chip is-loan" title="<?php echo e(($p['loan_to'] ?? '') . (!empty($p['loan_at']) ? ' · od ' . date('j.n.Y', strtotime($p['loan_at'])) : '') . (!empty($p['loan_note']) ? ' · ' . $p['loan_note'] : '')); ?>">Zapůjčeno / komise</span>
                                            <?php /* komu: jen když vedle není sloupec Zápůjčka, jinak by tu bylo totéž dvakrát */ ?>
                                            <?php if (!$showLoanCol): ?><div class="pt-note"><i class="fas fa-user-tag me-1"></i><?php if ((int)($p['loan_customer_id'] ?? 0) > 0): ?><a href="edit_customer.php?id=<?php echo (int)$p['loan_customer_id']; ?>" class="text-reset" title="Otevřít kartu klienta"><?php echo e($p['loan_to'] ?? ''); ?></a><?php else: ?><?php echo e($p['loan_to'] ?? ''); ?><?php endif; ?></div><?php endif; ?>
                                        <?php elseif ((int)$p['stock_qty'] > 1): ?>
                                            <span class="badge bg-success pt-chip">Skladem <?php echo (int)$p['stock_qty']; ?> ks</span>
                                        <?php elseif ((int)$p['stock_qty'] > 0): ?>
                                            <span class="badge bg-success pt-chip">Skladem</span>
                                        <?php elseif (!empty($p['pos_sold_at'])): ?>
                                            <span class="badge bg-warning text-dark pt-chip" title="Prodáno přes Pokladnu — CRM ho automaticky drží vyprodaný, i kdyby ho soubor z appky ještě hlásil skladem">Prodáno na kase</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary pt-chip">Vyprodáno</span>
                                        <?php endif; ?>
                                        <?php /* rezervace z e-shopu: kus fyzicky leží na prodejně, ale je zamluvený
                                                 objednávkou s platbou při vyzvednutí — prodat ho smí jen ta objednávka */ ?>
                                        <?php if (!empty($__repairMap[(int)$p['id']])): $__rep = $__repairMap[(int)$p['id']]; ?>
                                            <div class="pt-line"><a href="view_order.php?id=<?php echo (int)$__rep['id']; ?>" class="badge text-decoration-none pt-chip" style="background:#FF9F0A;color:#1a1000" title="Interní zakázka na opravu — kus se do dokončení neprodává (e-shop ani Pokladna)"><i class="fas fa-screwdriver-wrench me-1"></i>V opravě · <?php echo e($__rep['code']); ?></a></div>
                                        <?php endif; ?>
                                        <?php if ((int)($p['reserved_qty'] ?? 0) > 0): ?>
                                            <div class="pt-note is-reserved" title="Objednávka z e-shopu s platbou při vyzvednutí — zaplatí se na kase přes „Rezervace e-shopu“"><i class="fas fa-clock me-1"></i>rezervováno pro e-shop<?php echo (int)$p['reserved_qty'] > 1 ? ' (' . (int)$p['reserved_qty'] . ' ks)' : ''; ?></div>
                                        <?php endif; ?>
                                        <?php if ((int)$p['stock_qty'] <= 0 && !empty($p['last_sold_at']) && !productIsLoaned($p)): ?>
                                            <div class="pt-note" title="Kdy se kus prodal (kasa i e-shop)"><i class="fas fa-cart-shopping me-1"></i>prodáno <?php echo date('j. n. Y H:i', strtotime((string)$p['last_sold_at'])); ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($p['stock_key'])): ?>
                                            <div class="pt-note"><?php echo $p['stock_key'] === 'karlin' ? 'Karlín' : 'Václavák'; ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($p['hide_eshop'])): ?>
                                            <div class="pt-note" title="Kus je v CRM, ale feed ho na e-shop neposílá"><i class="fas fa-eye-slash me-1"></i>skrytý na e-shopu</div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="c-tight c-added">
                                        <?php if (!empty($p['added_at'])): ?>
                                            <div class="pt-date"><?php echo crmDateTime($p['added_at']); ?></div>
                                        <?php else: ?>
                                            <span class="text-white-75">—</span>
                                        <?php endif; ?>
                                        <?php if (trim((string)($p['created_by'] ?? '')) !== ''): ?>
                                            <div class="pt-note"><i class="fas fa-user" style="font-size:.85em;margin-right:.25em;"></i><?php echo e($p['created_by']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <?php if ($showLoanCol): ?>
                                    <td class="c-loan">
                                        <?php if (!empty($p['loan_at'])): ?>
                                            <?php $loanNote = trim((string)($p['loan_note'] ?? '')); ?>
                                            <?php if ($loanNote !== ''): ?>
                                                <div class="pt-loan-note"><?php echo e($loanNote); ?></div>
                                            <?php else: ?>
                                                <div class="pt-note fst-italic">důvod nevyplněn</div>
                                            <?php endif; ?>
                                            <?php if (trim((string)($p['loan_to'] ?? '')) !== ''): ?>
                                                <div class="pt-loan-who"><i class="fas fa-user-tag me-1" style="color:#8B5CF6"></i><?php if ((int)($p['loan_customer_id'] ?? 0) > 0): ?><a href="edit_customer.php?id=<?php echo (int)$p['loan_customer_id']; ?>" class="text-reset" title="Otevřít kartu klienta"><?php echo e($p['loan_to']); ?></a><?php else: ?><?php echo e($p['loan_to']); ?><?php endif; ?></div>
                                            <?php endif; ?>
                                            <?php
                                                $loanFrom = strtotime((string)$p['loan_at']);
                                                $loanDays = $loanFrom ? (int)floor((time() - $loanFrom) / 86400) : null;
                                            ?>
                                            <div class="pt-note">
                                                <?php if ($loanFrom): ?>od <?php echo date('j.n.Y', $loanFrom); ?><?php endif; ?>
                                                <?php if ($loanDays !== null): ?> · <?php echo $loanDays; ?>&nbsp;<?php echo ($loanDays === 1 ? 'den' : ($loanDays >= 2 && $loanDays <= 4 ? 'dny' : 'dní')); ?><?php endif; ?>
                                                <?php if (trim((string)($p['loan_by'] ?? '')) !== ''): ?><br>zapsal(a) <?php echo e($p['loan_by']); ?><?php endif; ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-white-75">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <?php endif; ?>
                                    <?php if ($canManageBranch): ?>
                                    <td class="text-end pe-4 c-tight">
                                        <div class="btn-group btn-group-sm afx-row-actions">
                                            <?php if ($isVykupTab): ?>
                                                <?php if ((int)($p['moved_to_inventory_id'] ?? 0) > 0): ?>
                                                    <a class="btn btn-white border" href="edit_inventory.php?id=<?php echo (int)$p['moved_to_inventory_id']; ?>" title="Už převedeno na sklad dílů — otevřít kartu dílu"><i class="fas fa-microchip text-success"></i></a>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-white border vykup-to-parts-btn" data-id="<?php echo (int)$p['id']; ?>" data-title="<?php echo e($p['title']); ?>" data-cost="<?php echo $p['purchase_price'] !== null && $p['purchase_price'] !== '' ? (float)$p['purchase_price'] : ''; ?>" title="Převést na sklad náhradních dílů (dárce na díly)"><i class="fas fa-microchip text-info"></i></button>
                                                    <button type="button" class="btn btn-white border vykup-to-sale-btn" data-id="<?php echo (int)$p['id']; ?>" data-title="<?php echo e($p['title']); ?>" data-price="<?php echo (float)($p['price'] ?? 0); ?>" title="Zařadit do prodeje (záložka Produkty / e-shop)"><i class="fas fa-store text-success"></i></button>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-white border text-info product-label-btn" data-id="<?php echo (int)$p['id']; ?>" title="Vytisknout cenový štítek (Brother QL-8xx)"><i class="fas fa-tag"></i></button>
                                            <button type="button" class="btn btn-white border text-danger product-label-btn" data-id="<?php echo (int)$p['id']; ?>" data-akce="1" title="Štítek AKCE — cenovka červeně (jen s černo-červenou rolí DK-22251!)"><i class="fas fa-fire"></i></button>
                                            <button type="button" class="btn btn-white border product-loan-btn" data-id="<?php echo (int)$p['id']; ?>" data-title="<?php echo e($p['title']); ?>" data-loaned="<?php echo productIsLoaned($p) ? '1' : '0'; ?>" data-to="<?php echo e($p['loan_to'] ?? ''); ?>" data-note="<?php echo e($p['loan_note'] ?? ''); ?>" title="<?php echo productIsLoaned($p) ? 'Vráceno — vrátit kus do skladu' : 'Zapůjčit / komisní prodej'; ?>"><?php if (productIsLoaned($p)): ?><i class="fas fa-rotate-left pt-loan-ico"></i><span class="ms-1 pt-btn-label pt-loan-ico">Vráceno</span><?php else: ?><i class="fas fa-hand-holding-heart pt-loan-ico"></i><?php endif; ?></button>
                                            <?php if (!empty($__repairMap[(int)$p['id']])): ?>
                                            <a class="btn btn-white border" href="view_order.php?id=<?php echo (int)$__repairMap[(int)$p['id']]['id']; ?>" title="V opravě — otevřít interní zakázku <?php echo e($__repairMap[(int)$p['id']]['code']); ?>"><i class="fas fa-screwdriver-wrench" style="color:#FF9F0A"></i></a>
                                            <?php elseif (crmInternalCustomerId() > 0 && (int)$p['stock_qty'] > 0): ?>
                                            <button type="button" class="btn btn-white border" onclick="window.afxStockReklamace && afxStockReklamace(<?php echo (int)$p['id']; ?>)" title="Reklamace — kus potřebuje před prodejem opravit: založí interní zakázku a stáhne ho z prodeje"><i class="fas fa-rotate-left pt-rekl-ico"></i></button>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-white border product-edit-btn" data-id="<?php echo (int)$p['id']; ?>" title="Upravit produkt"><i class="fas fa-edit text-warning"></i></button>
                                            <button type="button" class="btn btn-white border tr-add-btn" data-type="product" data-id="<?php echo (int)$p['id']; ?>" data-name="<?php echo e($p['title']); ?>" title="Přesun na druhou pobočku"><i class="fas fa-right-left text-info"></i></button>
                                            <button type="button" class="btn btn-white border text-danger product-delete-btn" data-id="<?php echo (int)$p['id']; ?>" data-title="<?php echo e($p['title']); ?>" title="<?php echo __('delete'); ?>"><i class="fas fa-trash"></i></button>
                                        </div>
                                    </td>
                                    <?php else: ?>
                                    <td class="text-end pe-4 c-tight">
                                        <button type="button" class="btn btn-sm btn-white border text-info product-label-btn" data-id="<?php echo (int)$p['id']; ?>" title="Vytisknout cenový štítek"><i class="fas fa-tag"></i></button>
                                        <button type="button" class="btn btn-sm btn-white border text-danger product-label-btn" data-id="<?php echo (int)$p['id']; ?>" data-akce="1" title="Štítek AKCE — cenovka červeně (jen s černo-červenou rolí DK-22251!)"><i class="fas fa-fire"></i></button>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <?php if ($total_pages > 1): ?>
        <?php
            $params_p = array_merge($_GET, crmSortQueryParams($sort));   // řazení se nese i přes stránkování
            unset($params_p['p']);
            $qs = http_build_query($params_p);
            $url_pre = $qs ? "&$qs" : "";

            $pagination_window = 10;
            if ($total_pages <= $pagination_window) {
                $start_page = 1;
                $end_page = $total_pages;
            } else {
                $half_window = (int)floor($pagination_window / 2);
                $start_page = max(1, $page - $half_window);
                $end_page = $start_page + $pagination_window - 1;
                if ($end_page > $total_pages) {
                    $end_page = $total_pages;
                    $start_page = max(1, $end_page - $pagination_window + 1);
                }
            }
        ?>
        <nav class="mt-4">
            <ul class="pagination pagination-sm justify-content-center flex-wrap gap-1">
                <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                    <a class="page-link" href="?p=<?php echo max(1, $page - 1) . $url_pre; ?>" aria-label="Previous"><i class="fas fa-chevron-left"></i></a>
                </li>
                <?php if ($start_page > 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                <?php for ($i = $start_page; $i <= $end_page; $i++): ?>
                    <li class="page-item <?php echo $page == $i ? 'active' : ''; ?>">
                        <a class="page-link" href="?p=<?php echo $i . $url_pre; ?>"><?php echo $i; ?></a>
                    </li>
                <?php endfor; ?>
                <?php if ($end_page < $total_pages): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                    <a class="page-link" href="?p=<?php echo min($total_pages, $page + 1) . $url_pre; ?>" aria-label="Next"><i class="fas fa-chevron-right"></i></a>
                </li>
            </ul>
        </nav>
        <?php endif; ?>
    </div>
</div>

<?php if ($canManage): ?>
<!-- ═══ NASKLADNIT PRODUKT — náhrada Mac appky (v2.3.0) ═══ -->
<div class="modal fade" id="productCreateModal" tabindex="-1" data-bs-focus="false">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content glass-card">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fas fa-box-open me-2 text-success"></i><span id="pcTitleMode">Naskladnit produkt</span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-4">
                    <!-- ── formulář ── -->
                    <?php /* Formulář dostává většinu šířky; pravý panel je jen kontrolní náhled
                             (název, popis, foto) — při 5/12 lámal popisky polí do dvou řádků. */ ?>
                    <div class="col-lg-8 col-xxl-9">
                        <input type="hidden" id="pcEditId" value="">
                        <input type="hidden" id="pcImageUrl" value="">
                        <input type="hidden" id="pcStudioUrl" value="">
                        <input type="hidden" id="pcGalleryUrls" value="">
                        <input type="hidden" id="pcVideo360Url" value="">
                        <div class="row g-3">
                            <?php /* Druh zboží (v4.7.0): přepíná sadu kolonek — zařízení / příslušenství /
                                     PC komponenty. Výchozí je podle záložky, ze které se formulář otevřel. */ ?>
                            <div class="col-12">
                                <div class="pc-mode-switch" id="pcModeSwitch" role="group" aria-label="Co naskladňuješ">
                                    <span class="pc-mode-label">Co naskladňuješ</span>
                                    <button type="button" class="pc-mode-btn" data-mode="product"><i class="fas fa-mobile-alt"></i>Zařízení</button>
                                    <button type="button" class="pc-mode-btn" data-mode="accessory"><i class="fas fa-plug"></i>Příslušenství</button>
                                    <button type="button" class="pc-mode-btn" data-mode="component"><i class="fas fa-microchip"></i>PC komponenty</button>
                                </div>
                            </div>
                            <!-- ── 1) ZAŘÍZENÍ — co naskladňuješ ─────────────────────────
                                 „Vlastní…" pole se VŽDY otevírá POD svým výběrem (jednotné). -->
                            <div class="col-12">
                                <div class="d-flex align-items-center gap-2 mb-1">
                                    <i class="fas fa-mobile-alt text-info" id="pcDeviceIcon"></i>
                                    <span class="fw-semibold" id="pcDeviceHeading">Zařízení</span>
                                </div>
                            </div>
                            <div class="col-md-4" id="pcManufacturerGroup">
                                <label class="form-label small">Výrobce</label>
                                <select id="pcManufacturer" class="form-select"></select>
                                <input type="text" id="pcManufacturerCustom" class="form-control mt-1" placeholder="vlastní výrobce…" style="display:none;">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small" id="pcTypLabel">Typ zařízení</label>
                                <select id="pcTyp" class="form-select"></select>
                                <input type="text" id="pcTypCustom" class="form-control mt-1" placeholder="vlastní typ…" style="display:none;">
                            </div>
                            <div class="col-md-4" id="pcModelGroup">
                                <label class="form-label small">Model <span class="text-danger">*</span></label>
                                <select id="pcModel" class="form-select"></select>
                                <input type="text" id="pcModelCustom" class="form-control mt-1" placeholder="vlastní model…" style="display:none;">
                            </div>
                            <?php /* PC komponenty: model/řada je volný text s našeptávačem (dřív zadané modely
                                     téhož typu) a pod ním kolonky podle typu — vykresluje renderComponentFields(). */ ?>
                            <div class="col-md-4" id="pcCompModelGroup" style="display:none;">
                                <label class="form-label small">Model / řada <span class="text-white-50">(nepovinné)</span></label>
                                <input type="text" id="pcCompModel" class="form-control" list="pcCompModelList" maxlength="120" autocomplete="off" placeholder="např. Fury Beast, 970 EVO Plus">
                                <datalist id="pcCompModelList"></datalist>
                            </div>
                            <div class="col-12" id="pcComponentFields" style="display:none;">
                                <div class="pc-comp-box">
                                    <div class="pc-comp-head"><i class="fas fa-sliders" id="pcCompIcon"></i><span id="pcCompHeading">Parametry</span></div>
                                    <div class="row g-3" id="pcComponentFieldsRow"></div>
                                </div>
                            </div>
                            <div class="col-md-6" id="pcAccessoryForModelGroup" style="display:none;">
                                <label class="form-label small">Pro model</label>
                                <input type="text" id="pcAccessoryForModel" class="form-control" placeholder="např. iPhone 15 Pro">
                            </div>
                            <div class="col-md-6" id="pcAccessoryPropertyGroup" style="display:none;">
                                <label class="form-label small">Vlastnost</label>
                                <select id="pcAccessoryProperty" class="form-select"></select>
                                <input type="text" id="pcAccessoryPropertyCustom" class="form-control mt-1" placeholder="vlastní vlastnost…" style="display:none;">
                            </div>
                            <?php /* Úložiště/Baterie/RAM jen kde dávají smysl — řídí syncFieldVisibility() */ ?>
                            <div class="col-md-3 pc-field-cap">
                                <label class="form-label small">Úložiště</label>
                                <select id="pcCap" class="form-select"></select>
                            </div>
                            <?php /* Apple Watch: velikost/konektivita u všech hodinek,
                                     materiál a sklo jen u Apple — řídí syncFieldVisibility() */ ?>
                            <div class="col-md-3 pc-field-watch" style="display:none;">
                                <label class="form-label small">Velikost pouzdra</label>
                                <select id="pcWatchSize" class="form-select"></select>
                            </div>
                            <div class="col-md-3 pc-field-watch" style="display:none;">
                                <label class="form-label small">Konektivita</label>
                                <select id="pcWatchConn" class="form-select"></select>
                            </div>
                            <div class="col-md-3 pc-field-watchcase" style="display:none;">
                                <label class="form-label small">Materiál pouzdra</label>
                                <select id="pcWatchCase" class="form-select"></select>
                            </div>
                            <div class="col-md-3 pc-field-watchcase" style="display:none;">
                                <label class="form-label small">Krycí sklo</label>
                                <select id="pcWatchGlass" class="form-select"></select>
                            </div>
                            <div class="col-md-3" id="pcColorGroup">
                                <label class="form-label small">Barva</label>
                                <select id="pcColor" class="form-select"></select>
                                <input type="text" id="pcColorCustom" class="form-control mt-1" placeholder="vlastní barva…" style="display:none;">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small">Stav</label>
                                <select id="pcGrade" class="form-select"></select>
                            </div>
                            <div class="col-md-3 pc-field-battery">
                                <label class="form-label small">Baterie</label>
                                <div class="input-group">
                                    <input type="number" id="pcBattery" class="form-control" min="0" max="100">
                                    <span class="input-group-text">%</span>
                                </div>
                            </div>
                            <div class="col-md-3 pc-field-ram">
                                <label class="form-label small">RAM</label>
                                <select id="pcRam" class="form-select"></select>
                            </div>
                            <div class="col-md-3 pc-processor" style="display:none;">
                                <label class="form-label small">Procesor:</label>
                                <select id="pcProcessorFamily" class="form-select"></select>
                            </div>
                            <div class="col-md-6 pc-processor pc-processor-model" style="display:none;">
                                <label class="form-label small">Model procesoru</label>
                                <select id="pcProcessorModel" class="form-select"></select>
                                <input type="text" id="pcProcessorModelCustom" class="form-control mt-1" placeholder="vlastní procesor…" style="display:none;">
                            </div>
                            <?php /* Jádra jen kde dávají smysl: Mac = CPU+GPU jádra, běžný
                                     notebook/PC = CPU jádra + Grafická karta, ostatní nic. */ ?>
                            <div class="col-md-3 pc-core-cpu">
                                <label class="form-label small">Jader CPU</label>
                                <select id="pcCpu" class="form-select"></select>
                            </div>
                            <div class="col-md-3 pc-core-gpu">
                                <label class="form-label small">Jader GPU</label>
                                <select id="pcGpu" class="form-select"></select>
                            </div>
                            <div class="col-md-6 pc-gpu-model" style="display:none;">
                                <label class="form-label small">Grafická karta</label>
                                <select id="pcGpuModel" class="form-select"></select>
                                <input type="text" id="pcGpuModelCustom" class="form-control mt-1" placeholder="vlastní grafika…" style="display:none;">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small">Ročník</label>
                                <select id="pcRocnik" class="form-select"></select>
                            </div>
                            <div class="col-md-3 pc-ipad" style="display:none;">
                                <label class="form-label small">Generace</label>
                                <select id="pcGenerace" class="form-select"></select>
                            </div>

                            <!-- ── 2) IDENTIFIKACE KUSU ── -->
                            <div class="col-12">
                                <hr class="border-secondary opacity-25 my-1">
                                <div class="d-flex align-items-center gap-2 mb-1">
                                    <i class="fas fa-barcode text-info"></i>
                                    <span class="fw-semibold">Identifikace kusu</span>
                                </div>
                            </div>
                            <div class="col-md-8" id="pcSerialGroup">
                                <label class="form-label small"><span id="pcSerialLabel">SN / IMEI</span> <span class="text-white-50">(naskenuj čtečkou nebo zapiš)</span></label>
                                <input type="text" id="pcSerial" class="form-control" autocomplete="off">
                                <?php /* doplnění údajů z IMEI (v3.61.0) — vyplní se sem výsledek z iFreeiCloud */ ?>
                                <div id="pcImeiInfo" class="small mt-2" style="display:none;"></div>
                                <?php /* čtení z telefonu připojeného k Macu (v3.62.0) — zdarma, umí i baterii */ ?>
                                <?php /* obal kvůli skrývání: globální styl dává .btn display !important */ ?>
                                <div id="pcDeviceReadWrap">
                                <button type="button" class="btn btn-sm btn-outline-info mt-2" id="pcDeviceRead">
                                    <i class="fab fa-apple me-1"></i>Načíst z připojeného zařízení
                                </button>
                                </div>
                            </div>
                            <div class="col-md-4 align-items-end" id="pcPcrGroup" style="display:flex;">
                                <div id="pcPcrBadge" class="w-100 text-center small fw-bold rounded py-2" data-pcr="none">PČR: nekontrolováno</div>
                            </div>
                            <div class="col-12" id="pcAccessoryTextGroup" style="display:none;">
                                <label class="form-label small">Vlastní text</label>
                                <input type="text" id="pcAccessoryText" class="form-control" placeholder="např. poznámka k příslušenství">
                            </div>

                            <!-- ── 3) CENA A PRODEJ ── -->
                            <div class="col-12">
                                <hr class="border-secondary opacity-25 my-1">
                                <div class="d-flex align-items-center gap-2 mb-1">
                                    <i class="fas fa-coins text-warning"></i>
                                    <span class="fw-semibold">Cena a prodej</span>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small">Počet kusů</label>
                                <input type="number" id="pcQty" class="form-control" value="1" min="0" step="1"
                                       title="Kolik stejných kusů naskladňuješ. U zboží se sériovým číslem nechej 1 — SN má každý kus vlastní.">
                                <div class="form-text small text-white-50">u SN vždy 1</div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small">Prodejní cena <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="text" id="pcPrice" class="form-control" inputmode="numeric">
                                    <span class="input-group-text">Kč</span>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small">Nákupní cena</label>
                                <div class="input-group">
                                    <input type="text" id="pcPurchasePrice" class="form-control" inputmode="numeric"
                                           title="Za kolik jsme kus vykoupili/nakoupili. Potřeba pro daň z přirážky u použitého zboží (§ 90) — bez ní ji zpětně nespočítáme.">
                                    <span class="input-group-text">Kč</span>
                                </div>
                                <div class="form-text small text-white-50">Nepovinné — § 90 (daň z přirážky).</div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small">Prodejna</label>
                                <select id="pcStockKey" class="form-select">
                                    <option value="karlin">Karlín</option>
                                    <option value="vaclavak">Černá Růže</option>
                                </select>
                            </div>
                            <?php /* Pod xxl (iPad, notebook 1024) byl sloupec 89 px a „Nezobrazovat na e-shopu"
                                     přetékalo přes okraj formuláře → tam zaškrtávátka v řádku pod cenami. */ ?>
                            <div class="col-12 col-xxl-2 d-flex flex-row flex-wrap flex-xxl-column justify-content-start justify-content-xxl-end column-gap-4 row-gap-1 pb-1">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="pcSold">
                                    <label class="form-check-label small" for="pcSold">Prodáno <span class="text-white-50">(Vyprodáno)</span></label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="pcHideEshop">
                                    <label class="form-check-label small" for="pcHideEshop">Nezobrazovat na e-shopu</label>
                                </div>
                            </div>
                            <div class="col-12">
                                <label class="form-label small">Popis pro e-shop <span class="text-white-50">(zobrazí se u produktu pod názvem)</span></label>
                                <textarea id="pcEshopNote" class="form-control" rows="2" maxlength="2000" placeholder="Např. Kompletní původní balení, nová baterie, faktura s zárukou…"></textarea>
                            </div>

                            <!-- ── 4) FOTKY A MÉDIA ── -->
                            <div class="col-12">
                                <hr class="border-secondary opacity-25 my-1">
                                <div class="d-flex align-items-center gap-2 mb-2">
                                    <i class="fas fa-images text-primary"></i>
                                    <span class="fw-semibold">Fotky a média</span>
                                    <span class="text-white-50 small">— studiová fotka · klasické fotky (Sbazar/Bazos) · 360° video</span>
                                </div>
                                <div class="row g-3 mb-1">
                                    <div class="col-md-5">
                                        <label class="form-label small">Foto produktu <span class="text-white-50">(rychlá fotka — náhled v CRM)</span></label>
                                        <input type="file" id="pcPhoto" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,.webp,image/*">
                                    </div>
                                </div>
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <label class="form-label small mb-1 d-flex align-items-center gap-2">
                                            <input class="form-check-input mt-0" type="checkbox" id="pcShowStudio" checked>
                                            <span>1. Studiová fotka <span class="text-white-50">(bez pozadí → hlavní fotka na eshopu + Meta/Google katalog)</span></span>
                                        </label>
                                        <input type="file" id="pcStudioPhoto" class="form-control form-control-sm" accept="image/*">
                                        <div id="pcStudioWrap" class="mt-2 d-flex align-items-center gap-2" style="display:none!important;">
                                            <img id="pcStudioThumb" src="" alt="studio" class="rounded" style="max-height:78px;max-width:120px;object-fit:contain;background:rgba(255,255,255,.05);padding:4px;">
                                            <button type="button" id="pcStudioClear" class="btn btn-sm btn-link text-danger p-0">odebrat</button>
                                        </div>
                                        <div class="form-check form-switch mt-2">
                                            <input class="form-check-input" type="checkbox" id="pcStudioWholeModel" checked>
                                            <label class="form-check-label small text-white-75" for="pcStudioWholeModel">
                                                Použít pro <b>celý model</b> <span class="text-white-50">(všechny kusy + budoucí)</span>
                                            </label>
                                        </div>
                                        <div id="pcStudioModelNote" class="small mt-1"></div>
                                    </div>
                                    <div class="col-md-8">
                                        <label class="form-label small mb-1 d-flex align-items-center gap-2">
                                            <input class="form-check-input mt-0" type="checkbox" id="pcShowGallery" checked>
                                            <span>2. Klasické fotky <span class="text-white-50">(fotky kusu — Sbazar/Bazos + galerie na eshopu, max 10)</span></span>
                                        </label>
                                        <div id="pcGallerySlots" class="d-flex flex-wrap gap-2"></div>
                                        <button type="button" id="pcGalleryAdd" class="btn btn-sm btn-outline-secondary mt-2"><i class="fas fa-plus me-1"></i>Přidat foto</button>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label small mb-1 d-flex align-items-center gap-2">
                                            <input class="form-check-input mt-0" type="checkbox" id="pcShow360" checked>
                                            <span>3. 360° prohlídka <span class="text-white-50">(FOTKY z točny — 8 až 48 kolem dokola; nebo video se dvěma otočkami. Server sám odmaže pozadí a vyrobí otáčení na eshop)</span></span>
                                        </label>
                                        <input type="file" id="pcVideo360" class="form-control form-control-sm" multiple accept="image/jpeg,image/png,image/webp,image/heic,.jpg,.jpeg,.png,.webp,.heic,.heif,video/mp4,video/quicktime,video/webm,.mp4,.mov,.webm">
                                        <div id="pcVideoStatus" class="small mt-1"></div>
                                        <div id="pcVideo360Proc" class="small mt-1" style="display:none"></div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- ── živý náhled ── -->
                    <div class="col-lg-4 col-xxl-3">
                        <div class="glass-panel p-3 border-secondary h-100 d-flex flex-column">
                            <div class="small text-white-50 mb-1">Název produktu (generuje se sám)</div>
                            <div id="pcPreviewTitle" class="fs-6 fw-bold mb-3" style="overflow-wrap:anywhere;">—</div>
                            <div class="small text-white-50 mb-1">Popis</div>
                            <div id="pcPreviewDesc" class="small mb-3 pc-preview-desc">—</div>
                            <div id="pcPreviewImgWrap" class="mb-3" style="display:none;">
                                <img id="pcPreviewImg" src="" alt="foto" class="rounded shadow-sm" style="max-width:130px;max-height:130px;object-fit:cover;">
                            </div>
                            <div id="pcHint" class="alert alert-warning border-0 py-2 small" style="display:none;"></div>
                            <div class="mt-auto small text-white-50">Dnes přidáno: <strong id="pcTodayCount"><?php
                                try { echo (int)$pdo->query("SELECT COUNT(*) FROM products WHERE DATE(added_at) = CURDATE()")->fetchColumn(); }
                                catch (Throwable $e) { echo '—'; } ?></strong> ks</div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <span id="pcMsg" class="me-auto small"></span>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                <?php /* Při NASKLADNĚNÍ je jediná možnost „Přidat a vytisknout štítek" (přání
                         majitele 1.8.2026): dřív tu bylo i holé „Přidat" a zboží pak leželo
                         v regále bez cenovky, protože si obsluha vybrala vedlejší tlačítko.
                         Tenhle knoflík zůstává jen pro EDITACI jako „Uložit změny". */ ?>
                <?php /* obal kvůli skrývání: globální styl dává .btn display !important */ ?>
                <span id="pcSaveBtnWrap" style="display:none;"><button type="button" class="btn btn-outline-success" id="pcSaveBtn"><i class="fas fa-save me-1"></i> Uložit změny</button></span>
                <button type="button" class="btn btn-success" id="pcSavePrintBtn" title="Ctrl/Cmd + Enter"><i class="fas fa-tag me-1"></i> Přidat a vytisknout štítek</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
function printProductLabel(productId, copies, akce) {
    copies = Math.max(1, Math.min(20, parseInt(copies || 1, 10) || 1));
    var fd = new FormData();
    fd.append('action', 'print_product');
    fd.append('id', productId);
    fd.append('copies', String(copies));
    if (akce) { fd.append('akce', '1'); }
    fd.append('csrf_token', '<?php echo $_SESSION['csrf_token'] ?? ''; ?>');
    return fetch('api/print_label_server.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (d.ok) { return { ok: true, copies: d.copies || copies, via_bridge: false }; }
            if (d.bridge_ok && d.bridge_product && (d.not_paired || d.unreachable || d.local) && window.afxProductLabelViaBridge) {
                return window.afxProductLabelViaBridge(d.bridge_product, d.copies || copies, d.printer_model, d.red_media)
                    .then(function (printed) {
                        if (printed) { return { ok: true, copies: d.copies || copies, via_bridge: true }; }
                        throw new Error(d.error || 'Lokální můstek štítek nevytiskl.');
                    });
            }
            throw new Error(d.error || 'Tisk selhal.');
        });
}

// tisk cenového štítku — smí každý přihlášený (recepce tiskne cenovky)
$(document).on('click', '.product-label-btn', function () {
    var btn = this, ic = btn.querySelector('i');
    if (btn.disabled) return;
    btn.disabled = true;
    ic.className = 'fas fa-spinner fa-spin';
    var akce = btn.dataset.akce === '1';
    var icDefault = akce ? 'fas fa-fire' : 'fas fa-tag';
    printProductLabel(btn.dataset.id, 1, akce)
        .then(function (d) {
            btn.disabled = false; ic.className = icDefault;
            showAlert((akce ? 'AKČNÍ štítek (červený) ' : 'Štítek ') + (d.via_bridge ? 'vytištěn přes tenhle počítač.' : 'odeslán na tiskárnu.'));
        })
        .catch(function (err) { btn.disabled = false; ic.className = icDefault; showAlert('Tisk selhal: ' + escHtml(err.message || '')); });
});

<?php if ($canManage): ?>
// ═══ Naskladnit produkt — port Mac appky ═══
(function () {
    <?php /* Seznamy = vestavěný katalog + vlastní hodnoty z product_catalog_custom
             (co se jednou vyplní přes „✏️ Vlastní…", je příště v nabídce). */
    $pcMerged = afxProductCatalogMerged(); ?>
    var CATALOG = <?php echo json_encode([
        'manufacturers' => $pcMerged['manufacturers'],
        'types' => $pcMerged['types'],
        'accessoryTypes' => $pcMerged['accessoryTypes'],
        'accessoryColors' => $pcMerged['accessoryColors'],
        'accessoryProperties' => $pcMerged['accessoryProperties'],
        'componentManufacturers' => $pcMerged['componentManufacturers'],
        'componentTypes' => $pcMerged['componentTypes'],
        'componentColors' => $pcMerged['componentColors'],
        'componentModels' => $pcMerged['componentModels'] ?: new stdClass(),
        'componentGenericFields' => $pcMerged['componentGenericFields'],
        'caps' => AFX_CAPS, 'rams' => AFX_RAMS, 'cpus' => AFX_CPU_CORES, 'gpus' => AFX_GPU_CORES,
        'gpuModels' => $pcMerged['gpuModels'],
        'processors' => $pcMerged['processors'],
        'watchSizes' => AFX_WATCH_SIZES, 'watchConn' => AFX_WATCH_CONNECTIVITY,
        'watchCases' => AFX_WATCH_CASES, 'watchGlass' => AFX_WATCH_GLASS,
        'grades' => AFX_GRADE_LABELS,
        'years' => array_map('strval', range(2026, 2010)),
        'gens' => array_map('strval', range(1, 11)),
    ], JSON_UNESCAPED_UNICODE); ?>;
    var CSRF = '<?php echo $_SESSION['csrf_token'] ?? ''; ?>';
    var DEFAULT_STOCK = '<?php echo $defaultStockKey; ?>';
    // Druh zboží (v4.7.0): 'product' = zařízení, 'accessory' = příslušenství, 'component' = PC
    // komponenta. Výchozí podle záložky; přepíná se nahoře ve formuláři (USER_MODE = poslední
    // volba obsluhy, editace kusu si režim dočasně přepne podle toho, co kus je).
    var DEFAULT_MODE = '<?php echo $isComponentTab ? 'component' : ($isAccessoryTab ? 'accessory' : 'product'); ?>';
    var MODE = DEFAULT_MODE, USER_MODE = DEFAULT_MODE;
    var ACCESSORY_MODE = MODE === 'accessory';
    var COMPONENT_MODE = MODE === 'component';
    var CUSTOM = '✏️ Vlastní…';
    function setMode(m) {
        MODE = (m === 'accessory' || m === 'component') ? m : 'product';
        ACCESSORY_MODE = MODE === 'accessory';
        COMPONENT_MODE = MODE === 'component';
        document.querySelectorAll('#pcModeSwitch .pc-mode-btn').forEach(function (b) {
            var on = b.dataset.mode === MODE;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }
    function newItemTitle() {
        return COMPONENT_MODE ? 'Naskladnit PC komponentu' : (ACCESSORY_MODE ? 'Naskladnit příslušenství' : 'Naskladnit produkt');
    }

    var el = function (id) { return document.getElementById(id); };
    var $manuf = el('pcManufacturer'), $manufC = el('pcManufacturerCustom'), $typC = el('pcTypCustom');
    var $typ = el('pcTyp'), $model = el('pcModel'), $modelC = el('pcModelCustom'),
        $accessoryForModel = el('pcAccessoryForModel'), $accessoryProperty = el('pcAccessoryProperty'), $accessoryPropertyC = el('pcAccessoryPropertyCustom'),
        $accessoryText = el('pcAccessoryText'),
        $compModel = el('pcCompModel'), $compRow = el('pcComponentFieldsRow'),
        $cap = el('pcCap'), $color = el('pcColor'), $colorC = el('pcColorCustom'),
        $watchSize = el('pcWatchSize'), $watchConn = el('pcWatchConn'),
        $watchCase = el('pcWatchCase'), $watchGlass = el('pcWatchGlass'),
        $grade = el('pcGrade'), $stockKey = el('pcStockKey'), $bat = el('pcBattery'),
        $price = el('pcPrice'), $purchase = el('pcPurchasePrice'), $serial = el('pcSerial'), $ram = el('pcRam'),
        $processorFamily = el('pcProcessorFamily'), $processorModel = el('pcProcessorModel'), $processorModelC = el('pcProcessorModelCustom'),
        $cpu = el('pcCpu'), $gpu = el('pcGpu'), $gpuModel = el('pcGpuModel'), $gpuModelC = el('pcGpuModelCustom'),
        $rocnik = el('pcRocnik'), $gen = el('pcGenerace'),
        $sold = el('pcSold'), $photo = el('pcPhoto'), $imageUrl = el('pcImageUrl'),
        $badge = el('pcPcrBadge'), $msg = el('pcMsg'), $hint = el('pcHint'), $editId = el('pcEditId');

    // Stejný nativní mechanismus jako pole Stav: pouze naplnění <select>.
    function fillSelect(sel, values, withEmpty, withCustom) {
        sel.innerHTML = '';
        if (withEmpty) sel.appendChild(new Option('—', ''));
        values.forEach(function (v) { sel.appendChild(new Option(v, v)); });
        if (withCustom) sel.appendChild(new Option(CUSTOM, CUSTOM));
    }
    function manufacturerVal() { return ACCESSORY_MODE ? '' : ($manuf.value === CUSTOM ? $manufC.value.trim() : $manuf.value.trim()); }
    // výrobci: zařízení mají své (Apple, Samsung…), komponenty své (Kingston, Corsair…)
    function manufList() { return COMPONENT_MODE ? (CATALOG.componentManufacturers || []) : CATALOG.manufacturers; }
    function fillManufacturers() { fillSelect($manuf, manufList(), COMPONENT_MODE, true); }
    function typVal() { return $typ.value === CUSTOM ? $typC.value.trim() : $typ.value; }
    function typeMatchesManufacturer(t, manuf) { return (t.manuf || '') === manuf; }
    function typeMatchesCategory(t, categoryCode) {
        return !!categoryCode && (t.k === categoryCode || ((t.kmatch || []).indexOf(categoryCode) >= 0));
    }
    function typeOptionsForManufacturer(manuf) {
        if (ACCESSORY_MODE) return CATALOG.accessoryTypes || [];
        if (COMPONENT_MODE) return CATALOG.componentTypes || [];
        var opts = CATALOG.types.filter(function (t) { return typeMatchesManufacturer(t, manuf); });
        // Vlastní výrobce může mít pár VLASTNÍCH typů (custom:true) — ty ale nesmí
        // vytlačit obecnou nabídku (Telefon, Tablet…), proto se obecné typy PŘIPOJÍ,
        // dokud výrobce nemá žádný vestavěný typ. Dedup níž nechá vyhrát specifický def.
        if (!opts.some(function (t) { return !t.custom; }) || $manuf.value === CUSTOM) {
            opts = opts.concat(CATALOG.types.filter(function (t) { return !(t.manuf || ''); }));
        }
        var seen = {};
        return opts.filter(function (t) {
            if (seen[t.id]) return false;
            seen[t.id] = true;
            return true;
        });
    }
    function typeDef() {
        var tv = typVal();
        var mv = manufacturerVal();
        if (COMPONENT_MODE) {
            var ltv = String(tv).toLowerCase();
            for (var c = 0; c < (CATALOG.componentTypes || []).length; c++) {
                if (String(CATALOG.componentTypes[c].id).toLowerCase() === ltv) return CATALOG.componentTypes[c];
            }
            // vlastní typ komponenty → jedna obecná kolonka „Specifikace" (zrcadlo afxProductComponentTypeById)
            return { id: tv, prefix: tv, group: 'Další komponenty', icon: 'fa-puzzle-piece', manuf: '', k: '', cap: false, ram: false, gen: false,
                colors: CATALOG.componentColors || [], models: [], component: true, color: true, custom: true,
                fields: CATALOG.componentGenericFields || [] };
        }
        if (ACCESSORY_MODE) {
            for (var a = 0; a < (CATALOG.accessoryTypes || []).length; a++) {
                if (CATALOG.accessoryTypes[a].id === tv) return CATALOG.accessoryTypes[a];
            }
            return { id: tv, manuf: '', k: '', cap: false, ram: false, gen: false, colors: CATALOG.accessoryColors || [], models: [], accessory: true };
        }
        for (var i = 0; i < CATALOG.types.length; i++) {
            if (CATALOG.types[i].id === tv && typeMatchesManufacturer(CATALOG.types[i], mv)) return CATALOG.types[i];
        }
        for (var j = 0; j < CATALOG.types.length; j++) {
            if (CATALOG.types[j].id === tv && !(CATALOG.types[j].manuf || '')) {
                var g = Object.assign({}, CATALOG.types[j]);
                g.manuf = mv;
                return g;
            }
        }
        return { id: tv, manuf: mv, k: '', cap: true, ram: false, gen: false, colors: [], models: [] };
    }
    function modelVal() {
        if (ACCESSORY_MODE) return typVal();
        if (COMPONENT_MODE) return $compModel.value.replace(/\|/g, ' ').replace(/\s+/g, ' ').trim();
        return $model.value === CUSTOM ? $modelC.value.trim() : $model.value.trim();
    }
    function accessoryForModelVal() { return ACCESSORY_MODE ? $accessoryForModel.value.trim() : ''; }
    function accessoryPropertyVal() { return ACCESSORY_MODE ? ($accessoryProperty.value === CUSTOM ? $accessoryPropertyC.value.trim() : $accessoryProperty.value.trim()) : ''; }
    function accessoryTextVal() { return ACCESSORY_MODE ? $accessoryText.value.trim() : ''; }
    function serialVal() { return ACCESSORY_MODE ? '' : $serial.value.trim(); }
    function colorVal() {
        if (COMPONENT_MODE && !typeDef().color) return '';   // barva jen u skříní a vlastních typů
        return $color.value === CUSTOM ? $colorC.value.trim() : $color.value.trim();
    }
    function processorFamilyVal() {
        var fam = $processorFamily.value.trim();
        return processorFamiliesForType().indexOf(fam) >= 0 ? fam : '';
    }
    function processorModelVal() { return $processorModel.value === CUSTOM ? $processorModelC.value.trim() : $processorModel.value.trim(); }
    function typeHasProcessorFields() {
        // komponenty nikdy: typ „Procesor"/„Počítačová skříň" by jinak chytil slova „pc"/„počítač"
        if (ACCESSORY_MODE || COMPONENT_MODE) return false;
        var hay = (typVal() + ' ' + modelVal()).toLowerCase();
        return ['macbook', 'notebook', 'laptop', 'počítač', 'pocitac', 'computer', 'desktop', 'pc', 'imac', 'mac mini', 'mac studio', 'mac pro']
            .some(function (needle) { return hay.indexOf(needle) >= 0; });
    }
    function gpuModelVal() { return $gpuModel.value === CUSTOM ? $gpuModelC.value.trim() : $gpuModel.value.trim(); }
    // JS zrcadlo afxProductCoreFieldsMode(): 'apple' = Jader CPU+GPU (Mac hardware),
    // 'pc' = Jader CPU + Grafická karta (běžný notebook/PC), '' = nic (telefony…).
    function coreFieldsMode() {
        if (ACCESSORY_MODE || COMPONENT_MODE || !typeHasProcessorFields()) return '';
        if (typeDef().manuf === 'Apple') return 'apple';
        var hay = (typVal() + ' ' + modelVal()).toLowerCase();
        return ['macbook', 'imac', 'mac mini', 'mac studio', 'mac pro']
            .some(function (needle) { return hay.indexOf(needle) >= 0; }) ? 'apple' : 'pc';
    }
    function syncCoreVisibility() {
        var mode = coreFieldsMode();
        document.querySelectorAll('.pc-core-cpu').forEach(function (n) { n.style.display = mode !== '' ? '' : 'none'; });
        document.querySelectorAll('.pc-core-gpu').forEach(function (n) { n.style.display = mode === 'apple' ? '' : 'none'; });
        document.querySelectorAll('.pc-gpu-model').forEach(function (n) { n.style.display = mode === 'pc' ? '' : 'none'; });
        syncFieldVisibility();
    }
    // JS zrcadlo afxProductFieldRelevance(): Úložiště jen kde t.cap, Baterie jen
    // u zařízení s baterií, RAM jen u telefonů/tabletů/počítačů/konzolí.
    function fieldRelevance() {
        if (ACCESSORY_MODE || COMPONENT_MODE) return { cap: false, battery: false, ram: false };
        var t = typeDef();
        var id = String(t.id || '').toLowerCase();
        var hay = (typVal() + ' ' + modelVal()).toLowerCase();
        var desktop = id === 'pc' || ['imac', 'mac mini', 'mac studio', 'mac pro', 'počítač', 'pocitac', 'desktop']
            .some(function (n) { return hay.indexOf(n) >= 0; });
        var noBattery = desktop || id === 'apple tv' || id === 'homepod';
        var noRam = ['apple watch', 'hodinky', 'airpods', 'sluchátka', 'apple tv', 'homepod'].indexOf(id) >= 0;
        // zrcadlo afxProductIsWatch()/afxProductIsAppleWatch()
        var isAppleWatch = !!t.watch || hay.indexOf('apple watch') >= 0;
        var isWatch = isAppleWatch || id === 'hodinky';
        return { cap: !!t.cap, battery: !noBattery, ram: !noRam, watch: isWatch, watchCase: isAppleWatch };
    }
    function syncFieldVisibility() {
        var rel = fieldRelevance();
        document.querySelectorAll('.pc-field-cap').forEach(function (n) { n.style.display = rel.cap ? '' : 'none'; });
        document.querySelectorAll('.pc-field-battery').forEach(function (n) { n.style.display = rel.battery ? '' : 'none'; });
        document.querySelectorAll('.pc-field-ram').forEach(function (n) { n.style.display = rel.ram ? '' : 'none'; });
        document.querySelectorAll('.pc-field-watch').forEach(function (n) { n.style.display = rel.watch ? '' : 'none'; });
        document.querySelectorAll('.pc-field-watchcase').forEach(function (n) { n.style.display = rel.watchCase ? '' : 'none'; });
    }
    function processorFamiliesForType() {
        if (!typeHasProcessorFields()) return [];
        return typeDef().manuf === 'Apple' ? ['Intel', 'M chip - ARM'] : ['AMD', 'Intel'];
    }
    function processorDisplayVal() {
        if (!typeHasProcessorFields()) return '';
        var fam = processorFamilyVal(), model = processorModelVal();
        if (!fam) return '';
        if (!model) return fam;
        var low = model.toLowerCase();
        if (fam !== 'M chip - ARM' && low.indexOf(fam.toLowerCase()) >= 0) return model;
        if (fam === 'M chip - ARM') {
            if (/^(apple\s+)?m\d/i.test(model)) return model;
            return 'Apple ' + model;
        }
        return fam + ' ' + model;
    }
    function normSpec(s) { return String(s || '').toLowerCase().replace(/[^a-z0-9á-ž]+/gi, ' ').replace(/\s+/g, ' ').trim(); }
    function titleHasProcessor(titleBase, processor) {
        var hay = normSpec(titleBase), needle = normSpec(processor);
        var noBrand = needle.replace(/^(apple|amd|intel)\s+/, '').trim();
        var chip = needle.match(/\bm\d(?:\s+(?:pro|max|ultra))?\b/);
        if (chip && hay.indexOf(chip[0]) >= 0) return true;
        return !!needle && (hay.indexOf(needle) >= 0 || (!!noBrand && hay.indexOf(noBrand) >= 0));
    }
    function processorTitlePart(titleBase, processor) {
        if (!processor || titleHasProcessor(titleBase, processor)) return '';
        var part = processor, m = part.match(/^(Intel|AMD|Apple)\s+/);
        if (m && (' ' + normSpec(titleBase) + ' ').indexOf(' ' + m[1].toLowerCase() + ' ') >= 0) {
            part = part.replace(/^(Intel|AMD|Apple)\s+/, '');
        }
        return part.trim();
    }
    function displayModelVal(t, model) {
        model = String(model || '').trim();
        if (ACCESSORY_MODE) {
            var base = model || String((t && t.id) || '').trim();
            var parts = [base];
            if (accessoryForModelVal()) parts.push('pro ' + accessoryForModelVal());
            if (accessoryPropertyVal()) parts.push(accessoryPropertyVal());
            return parts.filter(Boolean).join(' ').trim();
        }
        if (!model) return '';
        var typeId = String((t && t.id) || '').trim();
        var manuf = String((t && t.manuf) || manufacturerVal() || '').trim();
        var low = model.toLowerCase();
        if (typeId && low.indexOf(typeId.toLowerCase()) === 0) return model;
        if (manuf && low.indexOf(manuf.toLowerCase()) === 0) return model;
        if (manuf && manuf !== 'Apple') return model;
        if (typeId) return typeId + ' ' + model;
        return model;
    }
    function titleModelVal(t, displayModel) {
        var manuf = String((t && t.manuf) || manufacturerVal() || '').trim();
        if (manuf && manuf !== 'Apple' && displayModel.toLowerCase().indexOf(manuf.toLowerCase()) !== 0) {
            return manuf + ' ' + displayModel;
        }
        return displayModel;
    }
    function clearProcessor() {
        fillSelect($processorFamily, processorFamiliesForType(), true, false);
        $processorFamily.value = '';
        fillSelect($processorModel, [], true, false);
        $processorModel.value = '';
        $processorModelC.value = '';
        $processorModelC.style.display = 'none';
    }
    function syncProcessorFamilyOptions() {
        var families = processorFamiliesForType();
        var current = $processorFamily.value.trim();
        fillSelect($processorFamily, families, true, false);
        if (current && families.indexOf(current) >= 0) {
            $processorFamily.value = current;
            return;
        }
        $processorFamily.value = '';
        fillSelect($processorModel, [], true, false);
        $processorModel.value = '';
        $processorModelC.value = '';
        $processorModelC.style.display = 'none';
    }
    function syncProcessorVisibility() {
        var show = !ACCESSORY_MODE && !COMPONENT_MODE && typeHasProcessorFields();
        if (show) syncProcessorFamilyOptions();
        document.querySelectorAll('.pc-processor').forEach(function (n) { n.style.display = show ? '' : 'none'; });
        if (!show) clearProcessor();
        document.querySelectorAll('.pc-processor-model').forEach(function (n) { n.style.display = (show && processorFamilyVal()) ? '' : 'none'; });
        syncCoreVisibility();
    }
    function onProcessorFamily(clearModel) {
        var fam = processorFamilyVal();
        if (!fam) $processorFamily.value = '';
        fillSelect($processorModel, (fam && CATALOG.processors[fam]) ? CATALOG.processors[fam] : [], true, !!fam);
        if (clearModel) {
            $processorModel.value = '';
            $processorModelC.value = '';
            $processorModelC.style.display = 'none';
        }
        syncProcessorVisibility();
        refreshPreview();
    }
    function setProcessorValues(fam, model) {
        clearProcessor();
        if (!typeHasProcessorFields() || !fam || processorFamiliesForType().indexOf(fam) < 0 || !CATALOG.processors[fam]) { syncProcessorVisibility(); return; }
        $processorFamily.value = fam;
        onProcessorFamily(false);
        if ((CATALOG.processors[fam] || []).indexOf(model) >= 0) { $processorModel.value = model; }
        else if (model) { $processorModel.value = CUSTOM; $processorModelC.style.display = ''; $processorModelC.value = model; }
        syncProcessorVisibility();
        refreshPreview();
    }

    // ── PC KOMPONENTY: kolonky podle typu (def.fields z includes/product_catalog.php) ──
    var compInputs = {};   // klíč pole → { f: definice, sel, custom, input }
    function renderComponentFields(def) {
        $compRow.innerHTML = '';
        compInputs = {};
        var fields = (def && def.fields) || [];
        fields.forEach(function (f) {
            var col = document.createElement('div');
            col.className = 'col-sm-6 col-md-' + (f.width || 3);
            var lab = document.createElement('label');
            lab.className = 'form-label small';
            lab.textContent = f.label + (f.title ? '' : '');
            col.appendChild(lab);
            var rec = { f: f };
            if (f.options && f.options.length) {
                var sel = document.createElement('select');
                sel.className = 'form-select';
                sel.setAttribute('data-comp-key', f.key);
                fillSelect(sel, f.options, true, !!f.custom);
                col.appendChild(sel);
                rec.sel = sel;
                if (f.custom) {
                    var ci = document.createElement('input');
                    ci.type = 'text'; ci.className = 'form-control mt-1'; ci.maxLength = 80;
                    ci.placeholder = 'vlastní hodnota…'; ci.style.display = 'none';
                    ci.addEventListener('input', refreshPreview);
                    col.appendChild(ci);
                    rec.custom = ci;
                }
                sel.addEventListener('change', function () {
                    if (rec.custom) { rec.custom.style.display = sel.value === CUSTOM ? '' : 'none'; if (sel.value === CUSTOM) rec.custom.focus(); }
                    refreshPreview();
                });
            } else {
                var inp = document.createElement('input');
                inp.type = 'text'; inp.className = 'form-control'; inp.maxLength = 80;
                inp.setAttribute('data-comp-key', f.key);
                if (f.placeholder) inp.placeholder = f.placeholder;
                if (f.suffix) {
                    inp.inputMode = 'decimal';
                    var grp = document.createElement('div'); grp.className = 'input-group';
                    var sfx = document.createElement('span'); sfx.className = 'input-group-text'; sfx.textContent = f.suffix;
                    grp.appendChild(inp); grp.appendChild(sfx);
                    col.appendChild(grp);
                } else {
                    col.appendChild(inp);
                }
                inp.addEventListener('input', refreshPreview);
                rec.input = inp;
            }
            compInputs[f.key] = rec;
            $compRow.appendChild(col);
        });
        if (!fields.length) {
            var none = document.createElement('div');
            none.className = 'col-12 pc-comp-empty';
            none.textContent = 'Tenhle typ nemá žádné zvláštní parametry.';
            $compRow.appendChild(none);
        }
        el('pcCompHeading').textContent = 'Parametry' + (def && def.id ? ' — ' + def.id : '');
        el('pcCompIcon').className = 'fas ' + ((def && def.icon) || 'fa-sliders');
    }
    function escapeRe(x) { return String(x).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
    // hodnota kolonky tak, jak ji uloží server (zrcadlo afxProductComponentValues: jednotka u čísla)
    function compFieldVal(key) {
        var r = compInputs[key];
        if (!r) return '';
        var v = r.sel ? (r.sel.value === CUSTOM ? (r.custom ? r.custom.value : '') : r.sel.value) : r.input.value;
        v = String(v || '').replace(/[|\r\n]+/g, ' ').replace(/\s+/g, ' ').trim();
        if (v.length > 80) v = v.substring(0, 80);
        if (v && r.f.suffix) {
            // jednotka vždy stejně: „5400h" i „5400 h" → „5400 h"
            v = v.replace(new RegExp('\\s*' + escapeRe(r.f.suffix) + '$', 'i'), '').trim();
            if (v) v += ' ' + r.f.suffix;
        }
        return v;
    }
    function setCompFieldVal(key, val) {
        var r = compInputs[key];
        val = String(val == null ? '' : val);
        if (!r) return;
        if (r.sel) {
            var has = Array.prototype.some.call(r.sel.options, function (o) { return o.value === val; });
            if (has || !val) { r.sel.value = val; if (r.custom) { r.custom.value = ''; r.custom.style.display = 'none'; } }
            else if (r.custom) { r.sel.value = CUSTOM; r.custom.value = val; r.custom.style.display = ''; }
            else { setSelectValue(r.sel, val); }
        } else {
            if (r.f.suffix) val = val.replace(new RegExp('\\s*' + escapeRe(r.f.suffix) + '$', 'i'), '');
            r.input.value = val;
        }
    }
    function compValues() {
        var out = {};
        Object.keys(compInputs).forEach(function (k) { var v = compFieldVal(k); if (v) out[k] = v; });
        return out;
    }
    function compTitleParts(def, vals, withCap) {
        var before = [], after = [];
        ((def && def.fields) || []).forEach(function (f) {
            if (!f.title) return;
            var v = vals[f.key] || '';
            if (!v || (f.titleSkip || []).indexOf(v) >= 0) return;
            if (!withCap && f.key === 'capacity') return;
            var part = f.titleFmt ? String(f.titleFmt).replace('%s', v) : v;
            (f.before ? before : after).push(part);
        });
        return { before: before, after: after };
    }
    function compModelClean() {
        var manuf = manufacturerVal(), m = modelVal();
        if (manuf && m.toLowerCase() === manuf.toLowerCase()) return '';
        if (manuf && m.toLowerCase().indexOf(manuf.toLowerCase() + ' ') === 0) m = m.substring(manuf.length).trim();
        return m;
    }
    // JS zrcadlo afxProductAssembleComponent() — „Operační paměť Kingston Fury Beast 16 GB DDR4…"
    function buildComponentTitle() {
        var def = typeDef(), vals = compValues(), manuf = manufacturerVal(), model = compModelClean();
        var parts = compTitleParts(def, vals, true);
        var core = [].concat(manuf ? [manuf] : [], parts.before, model ? [model] : [], parts.after).join(' ').trim();
        var prefix = String(def.prefix || def.id || '').trim();
        var out = [];
        if (prefix && core.toLowerCase().indexOf(prefix.toLowerCase()) < 0) out.push(prefix);
        if (core) out.push(core);
        if (colorVal()) out.push(colorVal());
        return out.join(' ').trim();
    }
    function buildComponentDesc() {
        var def = typeDef(), vals = compValues(), out = [];
        var gr = ($grade.value || '').split(' ')[0] || 'A';
        if (gr) out.push('Stav: ' + gr);
        if (def.id) out.push('Typ: ' + def.id);
        if (manufacturerVal()) out.push('Výrobce: ' + manufacturerVal());
        if (compModelClean()) out.push('Model: ' + compModelClean());
        (def.fields || []).forEach(function (f) { if (vals[f.key]) out.push(f.label + ': ' + vals[f.key]); });
        if (colorVal()) out.push('Barva: ' + colorVal());
        out.push('Neplátce DPH — cena je konečná');
        return out.join(' | ');
    }
    // našeptávač modelů: dřív zadané modely téhož typu; u procesoru navíc katalog procesorů výrobce
    function updateCompModelList() {
        var dl = el('pcCompModelList');
        if (!dl) return;
        dl.innerHTML = '';
        if (!COMPONENT_MODE) return;
        var def = typeDef(), list = ((CATALOG.componentModels || {})[def.id] || []).slice();
        if (def.id === 'Procesor' && CATALOG.processors[manufacturerVal()]) {
            CATALOG.processors[manufacturerVal()].forEach(function (x) { if (list.indexOf(x) < 0) list.push(x); });
        }
        list.slice(0, 400).forEach(function (x) { var o = document.createElement('option'); o.value = x; dl.appendChild(o); });
    }
    function syncColorGroup() {
        var g = el('pcColorGroup');
        if (g) g.style.display = (COMPONENT_MODE && !typeDef().color) ? 'none' : '';
    }

    // JS zrcadlo build_title() — jen pro živý náhled, server počítá autoritativně
    function buildTitle() {
        if (COMPONENT_MODE) return buildComponentTitle();
        var t = typeDef();
        var model = modelVal();
        var dm = displayModelVal(t, model);
        var titleModel = titleModelVal(t, dm);
        var cap = t.cap ? $cap.value : '';
        // t.ram = jen „macový" formát názvu (X/Y SSD); RAM a jádra dle relevance typu
        // (Mac = CPU+GPU, PC = jen CPU, hodinky/sluchátka bez RAM, ostatní nic).
        var coreMode = coreFieldsMode();
        var ram = fieldRelevance().ram ? $ram.value : '',
            cpu = coreMode !== '' ? $cpu.value : '', gpu = coreMode === 'apple' ? $gpu.value : '';
        var mem = t.ram
            ? ((ram && cap) ? ram + '/' + cap + ' SSD' : (ram ? ram + ' RAM' : cap))
            : [ram ? ram + ' RAM' : '', cap].filter(Boolean).join(' ');
        var cores = [cpu ? cpu + ' CPU' : '', gpu ? gpu + ' GPU' : ''].filter(Boolean).join(' ');
        var processor = processorDisplayVal();
        var specParts = [];
        var processorTitle = processorTitlePart(titleModel, processor);
        if (processorTitle) specParts.push(processorTitle);
        if (cores && mem) specParts.push(cores + ', ' + mem);
        else if (cores || mem) specParts.push(cores || mem);
        var spec = specParts.join(', ');
        // hodinky: velikost a konektivita jdou do názvu (stejně jako na serveru)
        var wrel = fieldRelevance();
        var wv = function (sel) { return (sel.value && sel.value !== CUSTOM) ? sel.value : ''; };
        var watchTitle = wrel.watch ? [wv($watchSize), wv($watchConn)].filter(Boolean).join(' ') : '';
        // stav (grade) do názvu nepatří — jen v buňce/parametru/popisu
        return [titleModel, spec, watchTitle, colorVal()].filter(Boolean).join(' ').trim();
    }
    function buildDesc() {
        if (COMPONENT_MODE) return buildComponentDesc();
        var t = typeDef();
        var out = [];
        var gr = ($grade.value || '').split(' ')[0] || 'A';
        if (gr) out.push('Stav: ' + gr);
        var rel = fieldRelevance();
        if (rel.battery && $bat.value) out.push('Kondice baterie: ' + $bat.value + ' %');
        var processor = processorDisplayVal();
        if (processor) out.push('Procesor: ' + processor);
        var coreMode = coreFieldsMode();
        if (coreMode !== '' && $cpu.value) out.push('Jader CPU: ' + $cpu.value);
        if (coreMode === 'apple' && $gpu.value) out.push('Jader GPU: ' + $gpu.value);
        if (coreMode === 'pc' && gpuModelVal()) out.push('Grafická karta: ' + gpuModelVal());
        if (rel.ram && $ram.value) out.push('RAM: ' + $ram.value);
        if (t.cap && $cap.value) out.push('Úložiště: ' + $cap.value);
        if (accessoryForModelVal()) out.push('Pro model: ' + accessoryForModelVal());
        if (accessoryPropertyVal()) out.push('Vlastnost: ' + accessoryPropertyVal());
        if (accessoryTextVal()) out.push('Vlastní text: ' + accessoryTextVal());
        if (colorVal()) out.push('Barva: ' + colorVal());
        if ($rocnik.value) out.push('Ročník: ' + $rocnik.value);
        if (t.gen && $gen.value) out.push('Generace: ' + $gen.value);
        // Neplátce DPH — žádný §90 (musí souhlasit s afxProductAssemble()).
        out.push('Neplátce DPH — cena je konečná');
        return out.join(' | ');
    }
    function refreshPreview() {
        el('pcPreviewTitle').textContent = buildTitle() || '—';
        el('pcPreviewDesc').textContent = buildDesc();
    }

    function onManufacturer() {
        var opts = typeOptionsForManufacturer(manufacturerVal());
        fillSelect($typ, opts.map(function (t) { return t.id; }), false, true);
        $typC.style.display = 'none';
        onType();
    }

    function onType() {
        var t = typeDef();
        fillSelect($model, t.models || [], true, true);
        fillSelect($color, t.colors || [], true, true);
        $modelC.style.display = 'none'; $colorC.style.display = 'none';
        clearProcessor();
        syncProcessorVisibility();
        document.querySelectorAll('.pc-ipad').forEach(function (n) { n.style.display = t.gen ? '' : 'none'; });
        // PC komponenta: jiný typ = jiná sada kolonek (staré hodnoty se zahodí)
        if (COMPONENT_MODE) { renderComponentFields(t); updateCompModelList(); }
        syncColorGroup();
        refreshPreview();
    }

    function syncCatalogModeLayout() {
        var accessoryOnlyIds = ['pcCap', 'pcBattery', 'pcRam', 'pcCpu', 'pcGpu', 'pcGpuModel', 'pcRocnik'];
        var heading = el('pcDeviceHeading'), icon = el('pcDeviceIcon'), typLabel = el('pcTypLabel');
        // „bez zařízení" = příslušenství i PC komponenty: žádná baterie, RAM zařízení, procesor, ročník…
        var noDevice = ACCESSORY_MODE || COMPONENT_MODE;
        var show = function (id, on, disp) { var n = el(id); if (n) n.style.display = on ? (disp || '') : 'none'; };
        if (heading) heading.textContent = COMPONENT_MODE ? 'PC komponenta' : (ACCESSORY_MODE ? 'Příslušenství' : 'Zařízení');
        if (typLabel) typLabel.textContent = COMPONENT_MODE ? 'Typ komponenty' : (ACCESSORY_MODE ? 'Typ příslušenství' : 'Typ zařízení');
        if (icon) icon.className = COMPONENT_MODE ? 'fas fa-microchip text-info' : (ACCESSORY_MODE ? 'fas fa-plug text-info' : 'fas fa-mobile-alt text-info');
        show('pcManufacturerGroup', !ACCESSORY_MODE);
        show('pcModelGroup', !noDevice);
        show('pcCompModelGroup', COMPONENT_MODE);
        show('pcComponentFields', COMPONENT_MODE);
        show('pcAccessoryForModelGroup', ACCESSORY_MODE);
        show('pcAccessoryPropertyGroup', ACCESSORY_MODE);
        show('pcSerialGroup', !ACCESSORY_MODE);
        show('pcPcrGroup', !noDevice, 'flex');
        show('pcDeviceReadWrap', !noDevice);
        show('pcAccessoryTextGroup', ACCESSORY_MODE);
        if (el('pcSerialLabel')) el('pcSerialLabel').textContent = COMPONENT_MODE ? 'Sériové číslo (SN)' : 'SN / IMEI';
        accessoryOnlyIds.forEach(function (id) {
            var n = el(id), box = n ? n.closest('[class*="col-md-"]') : null;
            if (box) box.style.display = noDevice ? 'none' : '';
            if (noDevice && n) n.value = '';
        });
        if (noDevice) {
            $bat.value = '';
            $ram.value = '';
            $cpu.value = '';
            $gpu.value = '';
            $gpuModel.value = '';
            $gpuModelC.value = '';
            $gpuModelC.style.display = 'none';
            $rocnik.value = '';
            $gen.value = '';
            if (ACCESSORY_MODE) $serial.value = '';   // komponenta sériové číslo mít může
            // POZOR: editProductCode se tu NEmaže — syncCatalogModeLayout() běží i na KONCI
            // načtení existujícího kusu, takže by právě načtený kód zahodila a 360° by
            // u příslušenství nešla nahrát nikdy. Reset patří tam, kde začíná nový kus.
            clearProcessor();
            // Při prvotní inicializaci je badgeStyles ještě nedefinované.
            // Nevyhazovat zde JS chybu: jinak se onManufacturer() už nespustí
            // a dropdowny Typ a Barva zůstanou úplně bez položek.
            if (typeof badgeStyles !== 'undefined' && badgeStyles) setBadge('none');
            if (typeof renderImeiInfo === 'function' && typeof $imeiInfo !== 'undefined') renderImeiInfo('');
        }
        if (!ACCESSORY_MODE) {
            $accessoryForModel.value = '';
            $accessoryProperty.value = '';
            $accessoryPropertyC.value = '';
            $accessoryPropertyC.style.display = 'none';
            $accessoryText.value = '';
        }
        if (!COMPONENT_MODE) { $compModel.value = ''; }
        // režim jader/grafiky až PO přepnutí layoutu — smyčka výš boxy plošně odkryla
        syncCoreVisibility();
        syncColorGroup();
        syncQtyWithSerial();   // příslušenství SN maže → pole „Počet kusů" se musí zase odemknout
    }
    // Přepnutí druhu zboží: jiní výrobci, jiné typy, jiné kolonky. Rozepsané hodnoty
    // specifické pro předchozí druh se zahodí (cena, počet, fotky a SN zůstávají).
    function applyMode(m) {
        setMode(m);
        fillManufacturers();
        $manufC.value = ''; $manufC.style.display = 'none';
        $typC.value = ''; $typC.style.display = 'none';
        if (MODE === 'product' && CATALOG.manufacturers.indexOf('Apple') >= 0) $manuf.value = 'Apple';
        syncCatalogModeLayout();
        onManufacturer();
        el('pcTitleMode').textContent = $editId.value ? 'Upravit produkt' : newItemTitle();
        refreshPreview();
    }

    // hodnota mimo výčet selectu se nesmí tiše zahodit (starší kusy: 3 TB, rok 2009…)
    function setSelectValue(sel, val) {
        val = val || '';
        if (val !== '' && !Array.prototype.some.call(sel.options, function (o) { return o.value === val; })) {
            sel.insertBefore(new Option(val, val), sel.options[sel.options.length] || null);
        }
        sel.value = val;
    }
    function setManufacturerValue(val) {
        val = val || '';
        if ((val && manufList().indexOf(val) >= 0) || (COMPONENT_MODE && !val)) {
            $manuf.value = val;   // komponenta smí být bez výrobce (prázdná volba „—")
            $manufC.value = '';
            $manufC.style.display = 'none';
        } else {
            $manuf.value = CUSTOM;
            $manufC.value = val;
            $manufC.style.display = '';
        }
        onManufacturer();
    }
    function inferManufacturerFromProduct(p) {
        var manuf = p.manufacturer || '';
        if (manuf || COMPONENT_MODE) return manuf;
        CATALOG.types.forEach(function (t) { if (!manuf && typeMatchesCategory(t, p.category_code || '')) manuf = t.manuf || ''; });
        CATALOG.manufacturers.forEach(function (m) {
            if (!manuf && p.title && p.title.toLowerCase().indexOf(m.toLowerCase() + ' ') === 0) manuf = m;
        });
        return manuf;
    }
    function inferAccessoryTypeFromText(text, opts) {
        if (!ACCESSORY_MODE) return '';
        var hay = (' ' + String(text || '').toLowerCase() + ' ').replace(/\s+/g, ' ');
        var hasOption = function (id) {
            return opts.some(function (t) { return t.id === id; });
        };
        var rules = [
            ['Kabel USB-C', ['usb-c', 'usb c', 'type-c', 'type c']],
            ['Kabel Lightning', ['lightning', 'lighting']],
            ['Kabel Micro USB', ['micro usb', 'micro-usb']],
            ['Kabel HDMI', ['hdmi']],
            ['Kabel USB-A', ['usb-a', 'usb a']],
            ['Obal / kryt', ['obal', 'kryt', 'pouzdro', 'case', 'cover']],
            ['Ochranné sklo', ['sklo', 'glass']],
            ['Fólie', ['folie', 'fólie']],
            ['Adaptér', ['adaptér', 'adapter']],
            ['Nabíječka', ['nabíječka', 'nabijecka', 'charger']],
            ['Redukce / hub', ['redukce', 'hub']],
            ['Klávesnice', ['klávesnice', 'klavesnice', 'keyboard']],
            ['Myš', ['myš', 'mys', 'mouse']],
            ['Sluchátka', ['sluchátka', 'sluchatka', 'airpods', 'beats', 'headphone', 'earphone']],
            ['Powerbanka', ['powerbanka', 'powerbank']],
            ['MagSafe příslušenství', ['magsafe']],
            ['Řemínek', ['řemínek', 'reminek', 'pásek', 'pasek', 'strap']],
            ['Stylus / Apple Pencil', ['stylus', 'pencil', 'apple pencil']],
            ['AirTag / lokátor', ['airtag', 'lokátor', 'lokator']],
            ['Dock / stanice', ['dock', 'stanice']],
            ['Držák / stojan', ['držák', 'drzak', 'stojan']],
            ['Čtečka karet', ['čtečka', 'ctecka', 'reader']],
            ['Externí disk / box', ['externí disk', 'externi disk', 'box']],
            ['Reproduktor', ['reproduktor', 'speaker']],
        ];
        for (var i = 0; i < rules.length; i++) {
            if (!hasOption(rules[i][0])) continue;
            for (var j = 0; j < rules[i][1].length; j++) {
                if (hay.indexOf(rules[i][1][j]) >= 0) return rules[i][0];
            }
        }
        return '';
    }
    function inferTypeFromProduct(p) {
        var opts = typeOptionsForManufacturer(manufacturerVal());
        var typ = p.typ || '';
        if (typ && opts.some(function (t) { return t.id === typ; })) return typ;
        // stejný typ jinou velikostí písmen („kabel napájecí" × „Kabel napájecí")
        var ci = typ ? opts.filter(function (t) { return String(t.id).toLowerCase() === typ.toLowerCase(); }) : [];
        if (ci.length) return ci[0].id;
        // uložený typ, který nabídka nezná, se NESMÍ vrátit jako nalezený — select by zůstal
        // prázdný a kus by nešel uložit; volající ho otevře jako „✏️ Vlastní…"
        if (typ) return '';
        opts.forEach(function (t) { if (!typ && typeMatchesCategory(t, p.category_code || '')) typ = t.id; });
        opts.forEach(function (t) { if (!typ && p.title && p.title.indexOf(t.id) === 0) typ = t.id; });
        if (ACCESSORY_MODE && !typ) {
            var hay = ((p.title || '') + ' ' + (p.model || '')).toLowerCase();
            typ = inferAccessoryTypeFromText(hay, opts);
            opts.forEach(function (t) {
                if (!typ && hay.indexOf(String(t.id || '').toLowerCase()) >= 0) typ = t.id;
            });
        }
        return typ;
    }

    // init
    setMode(MODE);
    fillManufacturers();
    fillSelect($cap, CATALOG.caps, true, false);
    // hodinky: prázdná volba navrch (u starších kusů se nemusí vědět), vlastní hodnota povolená
    fillSelect($watchSize, CATALOG.watchSizes || [], true, true);
    fillSelect($watchConn, CATALOG.watchConn || [], true, false);
    fillSelect($watchCase, CATALOG.watchCases || [], true, true);
    fillSelect($watchGlass, CATALOG.watchGlass || [], true, false);
    fillSelect($grade, CATALOG.grades, false, false);
    fillSelect($ram, CATALOG.rams, true, false);
    fillSelect($processorFamily, [], true, false);
    fillSelect($processorModel, [], true, false);
    fillSelect($accessoryProperty, CATALOG.accessoryProperties || [], true, true);
    fillSelect($cpu, CATALOG.cpus, true, false);
    fillSelect($gpu, CATALOG.gpus, true, false);
    fillSelect($gpuModel, CATALOG.gpuModels || [], true, true);
    fillSelect($rocnik, CATALOG.years, true, false);
    fillSelect($gen, CATALOG.gens, true, false);
    $grade.value = 'Nový';
    $stockKey.value = DEFAULT_STOCK;
    if (MODE === 'product' && CATALOG.manufacturers.indexOf('Apple') >= 0) $manuf.value = 'Apple';
    syncCatalogModeLayout();
    onManufacturer();

    $manuf.addEventListener('change', function () {
        $manufC.style.display = $manuf.value === CUSTOM ? '' : 'none';
        // u komponent typ na výrobci nezávisí — změna výrobce nesmí smazat rozepsané kolonky
        if (COMPONENT_MODE) { updateCompModelList(); refreshPreview(); return; }
        onManufacturer();
    });
    $typ.addEventListener('change', function () {
        $typC.style.display = $typ.value === CUSTOM ? '' : 'none';
        onType();
    });
    // vlastní typ komponenty napsaný stejně jako vestavěný („procesor") → přepnout na něj,
    // ať dostane svoje kolonky místo obecné „Specifikace"
    $typC.addEventListener('change', function () {
        if (!COMPONENT_MODE || $typ.value !== CUSTOM) return;
        var d = typeDef();
        if (d && !d.custom && d.id) { $typ.value = d.id; $typC.value = ''; $typC.style.display = 'none'; onType(); }
    });
    $typC.addEventListener('input', function () {
        if (COMPONENT_MODE) el('pcCompHeading').textContent = 'Parametry' + (typVal() ? ' — ' + typVal() : '');
    });
    $compModel.addEventListener('input', refreshPreview);
    document.querySelectorAll('#pcModeSwitch .pc-mode-btn').forEach(function (b) {
        b.addEventListener('click', function () {
            if (b.dataset.mode === MODE) return;
            USER_MODE = b.dataset.mode;
            applyMode(b.dataset.mode);
        });
    });
    $model.addEventListener('change', function () { $modelC.style.display = $model.value === CUSTOM ? '' : 'none'; syncProcessorVisibility(); refreshPreview(); });
    $color.addEventListener('change', function () { $colorC.style.display = $color.value === CUSTOM ? '' : 'none'; refreshPreview(); });
    $processorFamily.addEventListener('change', function () { onProcessorFamily(true); });
    $processorModel.addEventListener('change', function () { $processorModelC.style.display = $processorModel.value === CUSTOM ? '' : 'none'; refreshPreview(); });
    $gpuModel.addEventListener('change', function () { $gpuModelC.style.display = $gpuModel.value === CUSTOM ? '' : 'none'; refreshPreview(); });
    $accessoryProperty.addEventListener('change', function () { $accessoryPropertyC.style.display = $accessoryProperty.value === CUSTOM ? '' : 'none'; refreshPreview(); });
    [$manufC, $typC, $modelC].forEach(function (n) {
        n.addEventListener('input', function () { syncProcessorVisibility(); refreshPreview(); });
        n.addEventListener('change', function () { syncProcessorVisibility(); refreshPreview(); });
    });
    [$manufC, $typC, $modelC, $accessoryForModel, $accessoryPropertyC, $accessoryText, $colorC, $cap, $grade, $bat, $ram, $processorModelC, $cpu, $gpu, $gpuModelC, $rocnik, $gen, $watchSize, $watchConn].forEach(function (n) {
        n.addEventListener('input', refreshPreview);
        n.addEventListener('change', refreshPreview);
    });

    // ── PČR badge (živý, orientační — server kontroluje znovu) ──
    // Barvy štítku jsou v CSS (#pcPcrBadge[data-pcr]) — dřív natvrdo pro tmavý vzhled,
    // takže ve světlém byl text 2,5 : 1 a zelená/žlutá skoro nečitelné.
    var badgeStyles = {
        clean: 'PČR: V POŘÁDKU',
        stolen: 'PČR: POZOR – ODCIZENO',
        unknown: 'PČR: NEOVĚŘENO',
        error: 'PČR: NEOVĚŘENO (chyba)',
        notimei: 'PČR: není IMEI',
        none: 'PČR: nekontrolováno',
    };
    function setBadge(status) {
        var key = badgeStyles[status] ? status : 'none';
        $badge.setAttribute('data-pcr', key); $badge.textContent = badgeStyles[key];
    }
    // formGen: generace formuláře — pozdní odpovědi (PČR, foto) z PŘEDCHOZÍHO kusu
    // nesmí zapsat do už vyčištěného/nového formuláře
    var formGen = 0;
    var pending = 0;   // počet BĚŽÍCÍCH uploadů (hlavní foto + studio + galerie + video) — save() počká na všechny

    $serial.addEventListener('blur', function () {
        var v = $serial.value.trim();
        if (ACCESSORY_MODE || COMPONENT_MODE) { return; }   // disk ani paměť IMEI nemají
        if (v.replace(/\D/g, '').length < 14) { setBadge(v ? 'notimei' : 'none'); return; }
        $badge.setAttribute('data-pcr', 'none'); $badge.textContent = 'PČR: kontroluji…';
        var gen = formGen;
        var fd = new FormData();
        fd.append('imei', v); fd.append('csrf_token', CSRF);
        fetch('api/product_pcr.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (gen === formGen) setBadge(d.status || 'error'); })
            .catch(function () { if (gen === formGen) setBadge('error'); });
    });

    // ── doplnění údajů podle IMEI (v3.61.0) ────────────────────────────────
    // Naskenuje se IMEI a formulář si sám doplní výrobce, typ, model, úložiště
    // a barvu; navíc ukáže Find My / SIM-lock / záruku, což je při výkupu
    // použitého kusu to nejdůležitější. Dotaz je PLACENÝ, proto se ptáme až
    // po opuštění pole, jen jednou na stejné IMEI (server má navíc cache).
    var $imeiInfo = el('pcImeiInfo');
    var imeiAsked = '';

    // Nastaví hodnotu POUZE tehdy, když ji katalog zná. Neznámé hodnoty se
    // schválně NEvyplňují do „✏️ Vlastní…" — po uložení by se natrvalo zapsaly
    // do číselníku (a s nimi i případný nesmysl z API). Jen se nabídnou v hlášce.
    function pcSetSelect(sel, custom, value) {
        if (!sel || !value) return false;
        var want = String(value).trim().toLowerCase();
        for (var i = 0; i < sel.options.length; i++) {
            if (sel.options[i].value.trim().toLowerCase() === want) {
                sel.value = sel.options[i].value;
                if (custom) { custom.value = ''; custom.style.display = 'none'; }
                return true;
            }
        }
        return false;
    }
    function pcFieldEmpty(sel, custom) {
        if (!sel) return false;
        if (sel.value === CUSTOM) { return !custom || custom.value.trim() === ''; }
        return sel.value.trim() === '';
    }

    function renderImeiInfo(html, tone) {
        if (!$imeiInfo) return;
        if (!html) { $imeiInfo.style.display = 'none'; $imeiInfo.innerHTML = ''; return; }
        // barva podle tónu je v CSS (#pcImeiInfo[data-tone]) — pro světlý vzhled tmavší odstíny
        $imeiInfo.setAttribute('data-tone', (tone === 'bad' || tone === 'warn' || tone === 'ok') ? tone : 'info');
        $imeiInfo.style.color = '';
        $imeiInfo.innerHTML = html;
        $imeiInfo.style.display = '';
    }

    // Formulář je „čistý", dokud v něm není ručně vyplněný model ani barva.
    // Jen tehdy se smí sáhnout na výrobce/typ — jejich změna přeplní kaskádou
    // Model, Barvu i procesor (onManufacturer → onType → clearProcessor),
    // takže by jinak smazala to, co obsluha právě napsala.
    function pcFormUntouched() {
        return pcFieldEmpty($model, $modelC) && pcFieldEmpty($color, $colorC)
            && (!$cap || $cap.value.trim() === '');
    }

    function applyImeiInfo(info) {
        var filled = [], skipped = [];
        var untouched = pcFormUntouched();

        // typ zařízení: select NEMÁ prázdnou volbu (po otevření svítí „iPhone"),
        // takže se nesmí testovat na prázdnotu — porovnává se s tím, co říká IMEI
        if (untouched && info.device_type && typVal() !== info.device_type) {
            if (info.manufacturer && manufacturerVal() !== info.manufacturer
                && pcSetSelect($manuf, $manufC, info.manufacturer)) {
                onManufacturer(); filled.push('výrobce');
            }
            if (pcSetSelect($typ, $typC, info.device_type)) { onType(); filled.push('typ'); }
        }

        if (info.model && pcFieldEmpty($model, $modelC)) {
            if (pcSetSelect($model, $modelC, info.model)) { filled.push('model'); }
            else { skipped.push('model „' + info.model + '"'); }
        }
        if (info.capacity && $cap && $cap.value.trim() === '') {
            if (info.capacity_known && pcSetSelect($cap, null, info.capacity)) { filled.push('úložiště'); }
            else { skipped.push('úložiště „' + info.capacity + '"'); }
        }
        if (info.color && pcFieldEmpty($color, $colorC)) {
            if (info.color_known && pcSetSelect($color, $colorC, info.color)) { filled.push('barva'); }
            else { skipped.push('barva „' + info.color + '"'); }
        }
        syncProcessorVisibility();
        refreshPreview();
        return { filled: filled, skipped: skipped };
    }

    function imeiWarnings(info) {
        var w = [];
        if (info.find_my === true) w.push('<b>Find My je ZAPNUTÉ</b> — zařízení je zamčené na iCloud účet');
        if (info.lost_mode === true) w.push('<b>Režim ztraceno</b>');
        if (info.sim_lock === true) w.push('<b>SIM-lock</b> (zamčeno na operátora)');
        if (info.replaced === true) w.push('kus byl vyměněný Applem');
        return w;
    }

    var imeiBusy = false;      // běží dotaz → save() na něj počká (jinak by se
                               // varování „Find My" nikdy neukázalo)
    function lookupImei(value) {
        var digits = String(value || '').replace(/\D/g, '');
        if (ACCESSORY_MODE || COMPONENT_MODE) { return; }
        if (digits.length < 14) { renderImeiInfo(''); imeiAsked = ''; return; }
        // u editace je formulář vyplněný z databáze — dotaz by jen stál kredit
        if ($editId.value) { return; }
        if (digits === imeiAsked) { return; }
        imeiAsked = digits;
        var gen = formGen;
        imeiBusy = true;
        renderImeiInfo('<i class="fas fa-spinner fa-spin me-1"></i>Zjišťuji údaje k IMEI…', '');
        var fd = new FormData();
        fd.append('imei', digits); fd.append('csrf_token', CSRF);
        return fetch('api/imei_lookup.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (gen !== formGen) return;         // mezitím se otevřel jiný kus
                if (!d || !d.ok || !d.info) {
                    if (!d || d.source !== 'cache') { imeiAsked = ''; }   // ať jde zkusit znovu
                    // ne-Apple: výrobce doplnit jen do nerozepsaného formuláře
                    var note = escapeHtmlSafe((d && d.error) || 'Údaje k IMEI se nepodařilo zjistit.');
                    if (d && d.brand && pcFormUntouched() && manufacturerVal() !== d.brand
                        && pcSetSelect($manuf, $manufC, d.brand)) {
                        onManufacturer(); refreshPreview();
                        note += ' <span class="pc-ii-ok">Výrobce doplněn.</span>';
                    }
                    renderImeiInfo('<i class="fas fa-circle-info me-1"></i>' + note, 'warn');
                    return;
                }
                var info = d.info;
                var res = applyImeiInfo(info);
                var parts = [];
                if (info.raw_model) parts.push('<b>' + escapeHtmlSafe(info.raw_model) + '</b>');
                if (info.serial) parts.push('SN ' + escapeHtmlSafe(info.serial));
                if (info.warranty) parts.push(escapeHtmlSafe(info.warranty));
                if (info.purchase_date) parts.push('koupeno ' + escapeHtmlSafe(info.purchase_date));
                var warn = imeiWarnings(info);
                var line = '<i class="fas fa-wand-magic-sparkles me-1"></i>' + parts.join(' · ');
                if (res.filled.length) line += '<br><span class="pc-ii-ok">Doplněno: ' + res.filled.join(', ') + '.</span>';
                if (res.skipped.length) {
                    line += '<br><span class="pc-ii-warn">Katalog nezná ' + escapeHtmlSafe(res.skipped.join(', '))
                        + ' — vyber ručně (nebo přes „✏️ Vlastní…").</span>';
                }
                if (d.source === 'cache') {
                    line += ' <span class="pc-ii-muted">(zjištěno ' + escapeHtmlSafe(String(d.checked_at || '').slice(0, 16)) + ')</span>';
                }
                if (warn.length) {
                    line += '<br><span class="pc-ii-bad"><i class="fas fa-triangle-exclamation me-1"></i>'
                        + warn.join(' · ') + '</span>';
                }
                renderImeiInfo(line, warn.length ? 'bad' : 'ok');
            })
            .catch(function () {
                imeiAsked = '';
                if (gen === formGen) { renderImeiInfo('<i class="fas fa-circle-info me-1"></i>Dotaz na údaje k IMEI se nepodařilo odeslat.', 'warn'); }
            })
            .then(function () { imeiBusy = false; });
    }
    function escapeHtmlSafe(t) {
        return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
        });
    }
    // ── načtení z telefonu připojeného kabelem k Macu (v3.62.0) ──────────
    // Údaje posílá můstek (device-bridge) na server, odsud se jen vyzvednou.
    // Zdarma a navíc s kondicí baterie — proto je to první volba, iFreeiCloud
    // zůstává pro kusy, které zrovna nejsou po ruce.
    var $deviceBtn = el('pcDeviceRead');
    if ($deviceBtn) {
        $deviceBtn.addEventListener('click', function () {
            var gen = formGen;
            $deviceBtn.disabled = true;
            renderImeiInfo('<i class="fas fa-spinner fa-spin me-1"></i>Čtu připojené zařízení…', '');
            fetch('api/device_last.php', { credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (gen !== formGen) return;
                    if (!d || !d.ok || !d.info) {
                        renderImeiInfo('<i class="fas fa-circle-info me-1"></i>' + escapeHtmlSafe((d && d.error) || 'Zařízení se nepodařilo přečíst.'), 'warn');
                        return;
                    }
                    var info = d.info;
                    // IMEI a sériové číslo se přepíšou vždy — čtou se přímo ze zařízení,
                    // takže jsou spolehlivější než cokoli opsaného ručně
                    if (info.imei) { $serial.value = info.imei; imeiAsked = String(info.imei).replace(/\D/g, ''); }
                    else if (info.serial) { $serial.value = info.serial; }
                    var res = applyImeiInfo(info);
                    if (info.battery && $bat && $bat.value.trim() === '') {
                        $bat.value = String(info.battery); res.filled.push('baterie');
                    }
                    var parts = [];
                    if (info.model || info.product_type) parts.push('<b>' + escapeHtmlSafe(info.model || info.product_type) + '</b>');
                    if (info.capacity) parts.push(escapeHtmlSafe(info.capacity));
                    if (info.ios) parts.push('iOS ' + escapeHtmlSafe(info.ios));
                    if (info.battery) {
                        parts.push('baterie ' + (info.battery | 0) + ' %'
                            + (info.battery_cycles ? ' (' + (info.battery_cycles | 0) + ' cyklů)' : ''));
                    }
                    if (info.serial) parts.push('SN ' + escapeHtmlSafe(info.serial));
                    var line = '<i class="fab fa-apple me-1"></i>' + parts.join(' · ')
                        + ' <span class="pc-ii-muted">(' + escapeHtmlSafe(d.station || 'Mac') + ')</span>';
                    if (res.filled.length) line += '<br><span class="pc-ii-ok">Doplněno: ' + res.filled.join(', ') + '.</span>';
                    if (res.skipped.length) {
                        line += '<br><span class="pc-ii-warn">Katalog nezná ' + escapeHtmlSafe(res.skipped.join(', ')) + ' — vyber ručně.</span>';
                    }
                    if (info.activation && info.activation !== 'Activated') {
                        line += '<br><span class="pc-ii-warn">Stav aktivace: ' + escapeHtmlSafe(info.activation) + '</span>';
                    }
                    renderImeiInfo(line, 'ok');
                    refreshPreview();
                })
                .catch(function () {
                    if (gen === formGen) { renderImeiInfo('<i class="fas fa-circle-info me-1"></i>Můstek se nepodařilo oslovit.', 'warn'); }
                })
                .then(function () { $deviceBtn.disabled = false; });
        });
    }

    var imeiTimer = null;
    $serial.addEventListener('input', function () {
        clearTimeout(imeiTimer);
        var v = $serial.value;
        if (COMPONENT_MODE) { return; }
        if (String(v).replace(/\D/g, '').length < 14) { renderImeiInfo(''); imeiAsked = ''; return; }
        imeiTimer = setTimeout(function () { lookupImei(v); }, 700);   // dopsání/doskenování
    });
    $serial.addEventListener('blur', function () { clearTimeout(imeiTimer); lookupImei($serial.value); });

    // ── foto: upload hned po výběru ──
    $photo.addEventListener('change', function () {
        if (!$photo.files.length) return;
        var code = $serial.value.trim() || ('foto-' + Date.now());
        var gen = formGen;
        var fd = new FormData();
        fd.append('image', $photo.files[0]);
        fd.append('code', code);
        fd.append('csrf_token', CSRF);
        pending++;
        $msg.textContent = 'Nahrávám fotku…';
        fetch('api/upload_product_image.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                pending--;
                if (gen !== formGen) return;   // formulář mezitím přešel na další kus
                if (d.success) {
                    $imageUrl.value = d.url;
                    el('pcPreviewImg').src = d.url;
                    el('pcPreviewImgWrap').style.display = '';
                    $msg.textContent = 'Foto přiloženo.';
                } else { $msg.textContent = 'Foto se nenahrálo: ' + (d.message || ''); }
            })
            .catch(function () { pending--; if (gen === formGen) $msg.textContent = 'Foto se nenahrálo (síť).'; });
    });

    // ── Galerie média: studiová fotka, klasické fotky (dynamické sloty), 360° video ──
    var $studioPhoto = el('pcStudioPhoto'), $studioUrl = el('pcStudioUrl'),
        $studioWrap = el('pcStudioWrap'), $studioThumb = el('pcStudioThumb'),
        $gallerySlots = el('pcGallerySlots'), $galleryUrls = el('pcGalleryUrls'), $galleryAdd = el('pcGalleryAdd'),
        $video360 = el('pcVideo360'), $video360Url = el('pcVideo360Url'), $videoStatus = el('pcVideoStatus');
    var galUrls = [];                                        // URL nahraných klasických fotek (dle pořadí slotů)
    function baseCode() { return $serial.value.trim() || ('foto-' + Date.now()); }
    // Kód editovaného kusu — u příslušenství je SN skryté a kód (AFX-…) generuje server,
    // takže bez tohohle by 360° u doplňků nešlo navázat vůbec.
    var editProductCode = '';
    // 360° se k produktu váže VÝHRADNĚ přes kód (složka produkty-360/<kód>/ na disku, žádné
    // pole v DB) — fallback 'foto-<timestamp>' z baseCode() by sadu poslal do složky, kterou
    // eshop nikdy nenajde. Prázdná návratová hodnota = 360° zatím nelze nahrát.
    function code360() { return $serial.value.trim() || editProductCode; }
    function require360Code() {
        var c = code360();
        if (!c) {
            showAlert('Nejdřív vyplň sériové číslo kusu — 360° prohlídka se k produktu váže přes něj.'
                + (ACCESSORY_MODE ? ' U příslušenství produkt nejdřív ulož a pak ho otevři k úpravě.' : '')
                + (COMPONENT_MODE ? ' Komponentu bez sériového čísla nejdřív ulož a pak ji otevři k úpravě.' : ''));
        }
        return c;
    }

    // (1) studiová fotka — průhledné PNG (variant=studio, keep_alpha)
    $studioPhoto.addEventListener('change', function () {
        if (!this.files.length) return;
        var gen = formGen; pending++;
        var fd = new FormData();
        fd.append('image', this.files[0]); fd.append('code', baseCode());
        fd.append('variant', 'studio'); fd.append('keep_alpha', '1'); fd.append('csrf_token', CSRF);
        fetch('api/upload_product_image.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                pending--; if (gen !== formGen) return;
                if (!d.success) { showAlert('Studiová fotka se nenahrála: ' + (d.message || '')); return; }
                $studioUrl.value = d.url; $studioThumb.src = d.url; $studioWrap.style.setProperty('display', 'flex', 'important');
                // „Použít pro celý model" → zapiš i do knihovny fotek modelů (zdědí ji všechny kusy modelu)
                var note = el('pcStudioModelNote');
                if (!el('pcStudioWholeModel').checked) { note.textContent = ''; return; }
                var mv = modelVal(), cv = colorVal();
                if (!mv) { note.textContent = '⚠ Doplň model, ať se fotka přiřadí celému modelu.'; note.className = 'small mt-1 text-warning'; return; }
                note.textContent = 'Přiřazuji celému modelu…'; note.className = 'small mt-1 text-white-50';
                var mf = new FormData();
                mf.append('action', 'set'); mf.append('model', mv); mf.append('color', cv);
                mf.append('studio_url', d.url); mf.append('csrf_token', CSRF);
                fetch('api/model_photos.php', { method: 'POST', body: mf, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (s) {
                        note.textContent = s.success ? ('✓ přiřazeno celému modelu (' + mv + (cv ? ' · ' + cv : '') + ')') : ('Model se nepřiřadil: ' + (s.message || ''));
                        note.className = 'small mt-1 ' + (s.success ? 'text-success' : 'text-danger');
                    })
                    .catch(function () { note.textContent = 'Model se nepřiřadil (síť).'; note.className = 'small mt-1 text-danger'; });
            })
            .catch(function () { pending--; if (gen === formGen) showAlert('Studiová fotka se nenahrála (síť).'); });
    });
    el('pcStudioClear').addEventListener('click', function () {
        $studioUrl.value = ''; $studioThumb.src = ''; $studioWrap.style.setProperty('display', 'none', 'important'); $studioPhoto.value = '';
        el('pcStudioModelNote').textContent = '';
    });

    // (2) klasické fotky — dynamické sloty (3 → max 10)
    function syncGalleryHidden() {
        $galleryUrls.value = JSON.stringify(galUrls.filter(function (u) { return !!u; }));
    }
    function addGallerySlot(url) {
        var idx = $gallerySlots.children.length;
        if (idx >= 10) return;
        var slot = document.createElement('div'); slot.style.width = '98px';
        var thumb = document.createElement('img');
        thumb.className = 'rounded d-block mb-1';
        thumb.style.cssText = 'width:98px;height:74px;object-fit:cover;background:rgba(255,255,255,.05);' + (url ? '' : 'display:none;');
        if (url) { thumb.src = url; }
        var inp = document.createElement('input');
        inp.type = 'file'; inp.accept = 'image/*'; inp.className = 'form-control form-control-sm';
        inp.style.cssText = 'font-size:10px;padding:2px 4px;';
        inp.addEventListener('change', function () {
            if (!this.files.length) return;
            var gen = formGen; pending++;
            var fd = new FormData();
            fd.append('image', this.files[0]); fd.append('code', baseCode());
            fd.append('variant', 'g' + idx); fd.append('csrf_token', CSRF);
            fetch('api/upload_product_image.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    pending--; if (gen !== formGen) return;
                    if (d.success) { galUrls[idx] = d.url; thumb.src = d.url; thumb.style.display = ''; syncGalleryHidden(); }
                    else { showAlert('Fotka se nenahrála: ' + (d.message || '')); }
                })
                .catch(function () { pending--; if (gen === formGen) showAlert('Fotka se nenahrála (síť).'); });
        });
        slot.appendChild(thumb); slot.appendChild(inp);
        $gallerySlots.appendChild(slot);
        $galleryAdd.style.display = ($gallerySlots.children.length >= 10) ? 'none' : '';
    }
    $galleryAdd.addEventListener('click', function () { addGallerySlot(''); });

    // (3) 360° prohlídka — FOTKY z točny (preferované) NEBO video (starší cesta).
    //     Rozliší se podle vybraných souborů: obrázky → upload_product_360_photos.php,
    //     jedno video → upload_product_video.php. Míchat dohromady nejde.
    $video360.addEventListener('change', function () {
        if (!this.files.length) return;
        var files = Array.prototype.slice.call(this.files);
        var isImg = function (f) { return /^image\//.test(f.type) || /\.(jpe?g|png|webp|heic|heif)$/i.test(f.name); };
        var isVid = function (f) { return /^video\//.test(f.type) || /\.(mp4|mov|webm|m4v)$/i.test(f.name); };
        var imgs = files.filter(isImg), vids = files.filter(isVid);
        var gen = formGen;

        if (imgs.length && vids.length) {
            $videoStatus.textContent = 'Vyber buď fotky, nebo jedno video — ne obojí najednou.';
            $videoStatus.className = 'small mt-1 text-danger'; this.value = ''; return;
        }
        // bez kódu produktu nemá 360° kam patřit — odmítnout DŘÍV, než se nahraje ~1 GB fotek
        if (!require360Code()) {
            $videoStatus.textContent = 'Nejdřív vyplň sériové číslo — 360° se váže na kód kusu.';
            $videoStatus.className = 'small mt-1 text-danger'; this.value = ''; return;
        }
        if (imgs.length) {
            if (imgs.length < 8) {
                $videoStatus.textContent = 'Na 360° je potřeba aspoň 8 fotek dokola (vybráno ' + imgs.length + ').';
                $videoStatus.className = 'small mt-1 text-danger'; return;
            }
            pending++;
            $videoStatus.textContent = 'Nahrávám ' + imgs.length + ' fotek…'; $videoStatus.className = 'small mt-1 text-white-50';
            var fdp = new FormData();
            imgs.forEach(function (f) { fdp.append('photos[]', f); });
            // kolik fotek KLIENT vybral — PHP nad max_file_uploads soubory tiše zahazuje,
            // server podle expected_count ořezanou sadu odmítne místo tichého úspěchu
            fdp.append('expected_count', String(imgs.length));
            fdp.append('code', code360()); fdp.append('csrf_token', CSRF);
            fetch('api/upload_product_360_photos.php', { method: 'POST', body: fdp, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    pending--; if (gen !== formGen) return;
                    // server při uploadu fotek smazal případné starší video (poslední upload vyhrává)
                    // → nenechat v DB URL na neexistující soubor
                    if (d.success && d.count === imgs.length) { $video360Url.value = ''; $videoStatus.textContent = '✓ ' + d.count + ' fotek nahráno — server teď odmaže pozadí a vyrobí 360°.'; $videoStatus.className = 'small mt-1 text-success'; poll360(code360(), true); }
                    else if (d.success) { // pojistka proti TICHÉMU ořezu sady (server bez kontroly expected_count)
                        $video360Url.value = '';
                        $videoStatus.textContent = 'Pozor: server přijal jen ' + d.count + ' z ' + imgs.length + ' fotek — sada je neúplná, nahraj ji prosím celou znovu.';
                        $videoStatus.className = 'small mt-1 text-danger';
                    }
                    else { $videoStatus.textContent = 'Fotky se nenahrály: ' + (d.message || ''); $videoStatus.className = 'small mt-1 text-danger'; }
                })
                .catch(function () { pending--; if (gen === formGen) { $videoStatus.textContent = 'Fotky se nenahrály (síť).'; $videoStatus.className = 'small mt-1 text-danger'; } });
            return;
        }
        if (vids.length !== 1) {
            $videoStatus.textContent = 'Vyber fotky z točny (8+), nebo přesně jedno video.';
            $videoStatus.className = 'small mt-1 text-danger'; return;
        }
        pending++;
        $videoStatus.textContent = 'Nahrávám video…'; $videoStatus.className = 'small mt-1 text-white-50';
        var fd = new FormData();
        fd.append('video', vids[0]); fd.append('code', code360()); fd.append('csrf_token', CSRF);
        fetch('api/upload_product_video.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                pending--; if (gen !== formGen) return;
                if (d.success) { $video360Url.value = d.url; $videoStatus.textContent = '✓ Video nahráno — 360° se teď vyrobí na serveru.'; $videoStatus.className = 'small mt-1 text-success'; poll360(code360(), true); }
                else { $videoStatus.textContent = 'Video se nenahrálo: ' + (d.message || ''); $videoStatus.className = 'small mt-1 text-danger'; }
            })
            .catch(function () { pending--; if (gen === formGen) { $videoStatus.textContent = 'Video se nenahrálo (síť).'; $videoStatus.className = 'small mt-1 text-danger'; } });
    });

    // ── 360° zpracování (fáze 2): stav se odvozuje z disku na serveru, průběžně se pollne ──
    var $video360Proc = document.getElementById('pcVideo360Proc');
    var poll360Timer = null, poll360Left = 0;
    function render360(st) {
        if (!st || st.status === 'none') { $video360Proc.style.display = 'none'; $video360Proc.innerHTML = ''; return; }
        $video360Proc.style.display = '';
        if (st.status === 'ready') {
            $video360Proc.innerHTML = '<span class="text-success">✓ 360° prohlídka hotová (' + st.frames + ' snímků)</span>' +
                (st.preview ? ' <img src="' + st.preview + '" alt="" style="height:34px;vertical-align:middle;border-radius:5px;margin-left:6px;background:#fff">' : '') +
                ' <button type="button" id="pcRegen360" class="btn btn-outline-secondary btn-sm py-0 ms-1">Přegenerovat</button>';
        } else if (st.status === 'manual') { // sada *.webp v eshopu bez zdroje v CRM (nahraná ručně) — eshop ji zobrazuje, přegenerovat nejde
            $video360Proc.innerHTML = '<span class="text-success">✓ 360° prohlídka: ručně nahraná sada (' + st.frames + ' snímků)</span>' +
                (st.preview ? ' <img src="' + st.preview + '" alt="" style="height:34px;vertical-align:middle;border-radius:5px;margin-left:6px;background:#fff">' : '');
        } else if (st.status === 'failed') { // dispatcher zdroj odložil (marker .failed) — bez zásahu to znovu nepojede
            $video360Proc.innerHTML = '<span class="text-danger">✖ 360° zpracování selhalo. Zkontroluj sadu (ostré fotky, celý produkt v záběru) a zkus to znovu, případně nahraj fotky nové.</span>' +
                ' <button type="button" id="pcRegen360" class="btn btn-outline-secondary btn-sm py-0 ms-1">Zkusit znovu</button>';
        } else { // processing
            $video360Proc.innerHTML = '<span class="text-info"><span class="spinner-border spinner-border-sm me-1" style="width:.8rem;height:.8rem"></span>360° se zpracovává na serveru… (pár minut, u větší sady fotek až ~20)</span>';
        }
    }
    function poll360(code, first) {
        if (poll360Timer) { clearTimeout(poll360Timer); poll360Timer = null; }
        if (!code) return;
        if (first) { poll360Left = 300; }              // ~25 min stropu (300×5 s) — birefnet na CPU: ~29 s/fotku, 36 fotek ≈ 18 min
        fetch('api/status_360.php?code=' + encodeURIComponent(code), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (st) {
                if (!st || !st.success) { render360({ status: 'none' }); return; }
                render360(st);
                if (st.status === 'processing' && poll360Left-- > 0) {
                    poll360Timer = setTimeout(function () { poll360(code, false); }, 5000);
                }
            }).catch(function () {});
    }
    $video360Proc.addEventListener('click', function (e) {
        if (e.target && e.target.id === 'pcRegen360') {
            var code = code360(); if (!code) return;   // bez kódu není co přegenerovat
            $video360Proc.innerHTML = '<span class="text-info">Spouštím přegenerování…</span>';
            var fd = new FormData(); fd.append('action', 'regen'); fd.append('code', code); fd.append('csrf_token', CSRF);
            fetch('api/status_360.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); }).then(function () { poll360(code, true); })
                .catch(function () {});
        }
    });
    // dopsané/změněné SN → znovu zjistit 360° stav z disku serveru (znovunaskladnění kusu,
    // který už 360° má — bez tohohle by se stav ukázal až po zavření a novém otevření modalu)
    $serial.addEventListener('blur', function () {
        var sn = code360();
        if (sn) { poll360(sn, true); } else { render360({ status: 'none' }); }
    });

    // reset / naplnění celé Galerie (nový produkt = prázdno, editace = z produktu)
    function resetGalleryAll(gallery, studio, video, flags) {
        flags = flags || {};
        el('pcShowStudio').checked  = flags.studio  !== 0;   // výchozí zapnuto
        el('pcShowGallery').checked = flags.gallery !== 0;
        el('pcShow360').checked     = flags.v360    !== 0;
        $studioUrl.value = studio || ''; $studioPhoto.value = ''; el('pcStudioModelNote').textContent = '';
        if (studio) { $studioThumb.src = studio; $studioWrap.style.setProperty('display', 'flex', 'important'); }
        else { $studioThumb.src = ''; $studioWrap.style.setProperty('display', 'none', 'important'); }
        galUrls = []; $gallerySlots.innerHTML = ''; $galleryAdd.style.display = '';
        var list = (gallery && gallery.length) ? gallery : [];
        var n = Math.min(10, Math.max(3, list.length));
        for (var i = 0; i < n; i++) { if (list[i]) { galUrls[i] = list[i]; } addGallerySlot(list[i] || ''); }
        syncGalleryHidden();
        $video360Url.value = video || ''; $video360.value = '';
        if (video) { $videoStatus.textContent = '✓ Video nahráno.'; $videoStatus.className = 'small mt-1 text-success'; poll360(code360(), true); }
        else {
            $videoStatus.textContent = ''; $videoStatus.className = 'small mt-1';
            // i bez videa může mít kus 360° z FOTEK (stav žije jen na disku serveru) → zeptat se.
            // POZOR: ptát se jen se SKUTEČNÝM kódem — baseCode() má fallback 'foto-…' a byl by vždy
            // truthy (mrtvá else-větev + nesmyslný dotaz při každém otevření prázdného modalu).
            var sn360 = code360();
            if (sn360) { poll360(sn360, true); } else { render360({ status: 'none' }); }
        }
    }
    resetGalleryAll([], '', '');                              // úvodní stav = 3 prázdné sloty

    // ── uložení (create/update), stolen force flow, sériové naskladňování ──
    var saving = false;
    var savedSomething = false;   // řídí reload po zavření modalu (ne křehký text v $msg)
    var qtyOriginal = '';                   // počet při otevření editace (optimistický zámek)
    var qtyBeforeSold = '1';                // počet před zaškrtnutím „Prodáno" (pro vrácení)

    // ── Vlastní hodnoty po ÚSPĚŠNÉM uložení rovnou do nabídek ──
    // Server je trvale zapsal do product_catalog_custom (další načtení stránky je má
    // v CATALOG z DB); tohle je jen zrcadlo do běžící stránky, ať platí hned bez F5.
    function listHasCI(list, v) {
        v = String(v).toLowerCase();
        return (list || []).some(function (x) { return String(x).toLowerCase() === v; });
    }
    // vrátí hodnotu tak, jak už v seznamu je („apple" → „Apple"), jinak beze změny
    function canonicalCI(list, v) {
        var lv = String(v).toLowerCase();
        for (var i = 0; i < (list || []).length; i++) {
            if (String(list[i]).toLowerCase() === lv) return list[i];
        }
        return v;
    }
    function typeDefRef(id, manuf) {
        var lid = String(id).toLowerCase(), lm = String(manuf || '').toLowerCase();
        var list = ACCESSORY_MODE ? (CATALOG.accessoryTypes || []) : CATALOG.types;
        for (var i = 0; i < list.length; i++) {
            if (String(list[i].id).toLowerCase() === lid && (ACCESSORY_MODE || String(list[i].manuf || '').toLowerCase() === lm)) return list[i];
        }
        return null;
    }
    function ensureTypeDefFor(id, manuf) {
        var d = typeDefRef(id, manuf);
        if (d) return d;
        if (ACCESSORY_MODE) {
            d = { id: id, manuf: '', k: '', cap: false, ram: false, gen: false, colors: (CATALOG.accessoryColors || []).slice(), models: [], accessory: true, custom: true };
            CATALOG.accessoryTypes.push(d);
            return d;
        }
        var generic = null;
        for (var g = 0; g < CATALOG.types.length; g++) {
            if (String(CATALOG.types[g].id).toLowerCase() === String(id).toLowerCase() && !(CATALOG.types[g].manuf || '')) { generic = CATALOG.types[g]; break; }
        }
        d = generic
            ? Object.assign({}, generic, { manuf: manuf, custom: true, models: (generic.models || []).slice(), colors: (generic.colors || []).slice() })
            : { id: id, manuf: manuf, k: '', cap: true, ram: false, gen: false, colors: [], models: [], custom: true };
        CATALOG.types.push(d);
        return d;
    }
    function absorbCustomValues() {
        try {
            if (COMPONENT_MODE) {
                var cm = manufacturerVal();
                if ($manuf.value === CUSTOM && cm) {
                    if (!listHasCI(CATALOG.componentManufacturers, cm)) CATALOG.componentManufacturers.push(cm);
                    cm = canonicalCI(CATALOG.componentManufacturers, cm);
                    fillManufacturers();
                    $manuf.value = cm; $manufC.value = ''; $manufC.style.display = 'none';
                }
                var cdef = typeDef();
                if ($typ.value === CUSTOM && typVal()) {
                    if (cdef.custom && !(CATALOG.componentTypes || []).some(function (x) { return x === cdef; })) {
                        cdef = JSON.parse(JSON.stringify(cdef));
                        CATALOG.componentTypes.push(cdef);
                    }
                    fillSelect($typ, CATALOG.componentTypes.map(function (x) { return x.id; }), false, true);
                    $typ.value = cdef.id; $typC.value = ''; $typC.style.display = 'none';
                }
                Object.keys(compInputs).forEach(function (k) {
                    var r = compInputs[k];
                    if (!r.sel || !r.custom || r.sel.value !== CUSTOM) return;
                    var v = compFieldVal(k);
                    // r.f je táž definice jako v CATALOG.componentTypes → příští vykreslení ji už nabídne
                    if (v && !listHasCI(r.f.options, v)) r.f.options.push(v);
                });
                var cmdl = compModelClean();   // bez zopakovaného výrobce, stejně jako server
                if (cmdl && cdef.id) {
                    CATALOG.componentModels = CATALOG.componentModels || {};
                    var ml = CATALOG.componentModels[cdef.id] = CATALOG.componentModels[cdef.id] || [];
                    if (!listHasCI(ml, cmdl)) ml.push(cmdl);
                }
                var ccol = colorVal();
                if ($color.value === CUSTOM && ccol) {
                    (CATALOG.componentTypes || []).forEach(function (x) {
                        x.colors = x.colors || [];
                        if (!listHasCI(x.colors, ccol)) x.colors.push(ccol);
                    });
                }
                return;
            }
            var mv = ACCESSORY_MODE ? '' : manufacturerVal();
            var tv = typVal();
            if (!ACCESSORY_MODE && $manuf.value === CUSTOM && mv) {
                if (!listHasCI(CATALOG.manufacturers, mv)) CATALOG.manufacturers.push(mv);
                mv = canonicalCI(CATALOG.manufacturers, mv);   // „apple" → „Apple"
                fillSelect($manuf, CATALOG.manufacturers, false, true);
                $manuf.value = mv;
                $manufC.value = '';
                $manufC.style.display = 'none';
            }
            if ($typ.value === CUSTOM && tv) {
                tv = ensureTypeDefFor(tv, mv).id;   // kanonická podoba („iphone" → „iPhone")
                fillSelect($typ, typeOptionsForManufacturer(mv).map(function (t) { return t.id; }), false, true);
                $typ.value = tv;
                $typC.value = '';
                $typC.style.display = 'none';
            }
            var mdl = modelVal(), col = colorVal();
            if (!ACCESSORY_MODE && (($model.value === CUSTOM && mdl) || ($color.value === CUSTOM && col))) {
                var def = ensureTypeDefFor(tv, mv);
                if ($model.value === CUSTOM && mdl && !listHasCI(def.models, mdl)) def.models.push(mdl);
                if ($color.value === CUSTOM && col && !listHasCI(def.colors, col)) def.colors.push(col);
            }
            if (ACCESSORY_MODE && $color.value === CUSTOM && col) {
                if (!listHasCI(CATALOG.accessoryColors, col)) CATALOG.accessoryColors.push(col);
                (CATALOG.accessoryTypes || []).forEach(function (t) {
                    t.colors = t.colors || [];
                    if (!listHasCI(t.colors, col)) t.colors.push(col);
                });
            }
            var prop = accessoryPropertyVal();
            if (ACCESSORY_MODE && $accessoryProperty.value === CUSTOM && prop) {
                if (!listHasCI(CATALOG.accessoryProperties, prop)) CATALOG.accessoryProperties.push(prop);
                fillSelect($accessoryProperty, CATALOG.accessoryProperties, true, true);
                $accessoryProperty.value = canonicalCI(CATALOG.accessoryProperties, prop);
                $accessoryPropertyC.value = '';
                $accessoryPropertyC.style.display = 'none';
            }
            var fam = processorFamilyVal(), pm = processorModelVal();
            if (fam && $processorModel.value === CUSTOM && pm && CATALOG.processors[fam] && !listHasCI(CATALOG.processors[fam], pm)) {
                CATALOG.processors[fam].push(pm);
            }
            var gm = gpuModelVal();
            // stejné hradlo jako v save() — mimo režim 'pc' server grafiku nedostal
            // a neregistroval, lokální vstřebání by vyrobilo ducha do prvního F5
            if (coreFieldsMode() === 'pc' && $gpuModel.value === CUSTOM && gm) {
                if (!listHasCI(CATALOG.gpuModels, gm)) CATALOG.gpuModels.push(gm);
                fillSelect($gpuModel, CATALOG.gpuModels, true, true);
                $gpuModel.value = canonicalCI(CATALOG.gpuModels, gm);
                $gpuModelC.value = '';
                $gpuModelC.style.display = 'none';
            }
        } catch (e) { /* jen kosmetika běžící stránky — uložení už proběhlo */ }
    }

    function save(printAfter, force) {
        // Prázdné pole „Počet kusů" by se odeslalo jako 0 → kus by se naskladnil rovnou
        // jako VYPRODANÝ: v regále leží, na kase ani e-shopu ho nikdo nenajde.
        var qtyRaw = String((el('pcQty') || {}).value || '').trim();
        var qty = parseInt(qtyRaw, 10);
        if (qtyRaw === '' || isNaN(qty) || qty < 0) {
            $msg.innerHTML = '<span class="text-danger">Vyplň počet kusů (alespoň 1).</span>';
            if (el('pcQty')) { el('pcQty').focus(); }
            return;
        }
        if (qty > 9999) { qty = 9999; }
        if (!$sold.checked && qty < 1) {
            $msg.innerHTML = '<span class="text-danger">Vyplň počet kusů (alespoň 1).</span>';
            if (el('pcQty')) { el('pcQty').focus(); }
            return;
        }
        if (saving) { showAlert('Ukládání už běží — vydrž vteřinku.'); return; }
        // běžící dotaz na IMEI musí doběhnout — jinak by se kus uložil dřív,
        // než se ukáže varování „Find My je zapnuté" (a kredit by přišel vniveč)
        if (typeof imeiBusy !== 'undefined' && imeiBusy) {
            $msg.innerHTML = '<span class="text-warning fw-bold">Počkej — zjišťuji údaje k IMEI…</span>';
            setTimeout(function () { if (!imeiBusy && !saving) { save(printAfter, force); } }, 600);
            return;
        }
        if (pending > 0) {
            // zaseknuté nahrávání fotky umí naskladnění blokovat donekonečna — řekni to nahlas
            $msg.innerHTML = '<span class="text-warning fw-bold">Počkej — média se ještě nahrávají… (' + pending + ')</span>';
            showAlert('Ještě se nahrávají fotky (' + pending + '). Počkej pár vteřin, nebo obnov stránku (F5) — rozepsaný produkt zůstane jako koncept.');
            return;
        }
        if (COMPONENT_MODE) {
            // model je u komponenty nepovinný — stačí typ a aspoň něco, z čeho půjde složit název
            var compErr = !typVal() ? 'Vyber typ komponenty.'
                : ((!manufacturerVal() && !modelVal() && !Object.keys(compValues()).length) ? 'Vyplň aspoň výrobce, model nebo některý parametr komponenty.' : '');
            if (compErr) { $msg.innerHTML = '<span class="text-danger fw-bold">' + compErr + '</span>'; showAlert(compErr); return; }
        } else if (!modelVal()) { $msg.innerHTML = '<span class="text-danger fw-bold">' + (ACCESSORY_MODE ? 'Vyber typ příslušenství.' : 'Vyplň model.') + '</span>'; showAlert(ACCESSORY_MODE ? 'Vyber typ příslušenství.' : 'Vyplň model.'); return; }
        if (!$price.value.trim()) { $msg.innerHTML = '<span class="text-danger fw-bold">Vyplň cenu.</span>'; showAlert('Vyplň cenu.'); return; }
        saving = true;
        $msg.textContent = 'Ukládám…';
        var fd = new FormData();
        fd.append('action', $editId.value ? 'update' : 'create');
        if ($editId.value) fd.append('id', $editId.value);
        fd.append('csrf_token', CSRF);
        fd.append('catalog_mode', MODE);
        if (COMPONENT_MODE) {
            var cvals = compValues();
            Object.keys(cvals).forEach(function (k) { fd.append('comp[' + k + ']', cvals[k]); });
        }
        fd.append('manufacturer', manufacturerVal());
        fd.append('typ', typVal());
        fd.append('model', modelVal());
        fd.append('accessory_for_model', accessoryForModelVal());
        fd.append('accessory_property', accessoryPropertyVal());
        fd.append('accessory_note', accessoryTextVal());
        // cap se posílá beze změny (stejně jako cpu/gpu/baterie/RAM) — ořez podle typu
        // dělá autoritativně server; JS ořez by kus z appky posílal jako „změněný"
        // a mikroúprava (doplnění nákupní ceny) by spadla do plného přepisu.
        fd.append('cap', $cap.value);
        fd.append('color', colorVal());
        fd.append('grade', $grade.value);
        fd.append('battery', $bat.value);
        fd.append('price', $price.value.trim());
        fd.append('purchase_price', $purchase.value.trim());   // nepovinné; prázdné = neznámá nákupní cena
        fd.append('serial', serialVal());
        fd.append('ram', $ram.value);
        fd.append('processor_family', typeHasProcessorFields() ? processorFamilyVal() : '');
        fd.append('processor_model', typeHasProcessorFields() ? processorModelVal() : '');
        // cpu/gpu se posílají VŽDY tak, jak jsou v polích — ořezává je autoritativně
        // až server (afxProductAssemble podle režimu jader). Kdyby je ořezal už JS,
        // kus z appky s historickými jádry v raw_csv by při pouhém doplnění nákupní
        // ceny vypadal „změněný" a import-neutrální mikroúprava by se překlopila na
        // plný přepis (jádra pryč z názvu + pos_sold_at = NULL). Náhled gatuje sám.
        fd.append('cpu', $cpu.value);
        fd.append('gpu', $gpu.value);
        fd.append('gpu_model', coreFieldsMode() === 'pc' ? gpuModelVal() : '');
        fd.append('rocnik', $rocnik.value);
        fd.append('generace', $gen.value);   // ořez podle typu dělá server (viz cap výš)
        if ($sold.checked) fd.append('sold', '1');
        fd.append('stock_qty', String(qty));
        if (qtyOriginal !== '') { fd.append('stock_qty_orig', qtyOriginal); }
        fd.append('stock_key', $stockKey.value);
        fd.append('watch_size', $watchSize.value);
        fd.append('watch_conn', $watchConn.value);
        fd.append('watch_case', $watchCase.value);
        fd.append('watch_glass', $watchGlass.value);
        fd.append('image_url', $imageUrl.value);
        fd.append('studio_url', $studioUrl.value);
        fd.append('gallery_urls', $galleryUrls.value);
        fd.append('video360_url', $video360Url.value);
        // volba sekcí: co z Galerie se u tohohle kusu použije na eshopu/v katalogu
        fd.append('show_studio', el('pcShowStudio').checked ? '1' : '0');
        fd.append('show_gallery', el('pcShowGallery').checked ? '1' : '0');
        fd.append('show_360', el('pcShow360').checked ? '1' : '0');
        fd.append('hide_eshop', el('pcHideEshop').checked ? '1' : '0');
        fd.append('eshop_note', (el('pcEshopNote') ? el('pcEshopNote').value.trim() : ''));
        if (force) fd.append('force', '1');
        fetch('api/product_create.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                saving = false;
                if (d.needs_confirmation) {
                    if (confirm(d.confirm_text)) { save(printAfter, true); }
                    else { $msg.textContent = 'Neuloženo (odcizené zařízení).'; }
                    return;
                }
                if (!d.success) {
                    var m = d.message || 'Uložení selhalo.';
                    $msg.innerHTML = '<span class="text-danger fw-bold">' + escHtml(m) + '</span>'
                        + (d.duplicate && d.existing_url ? ' <a class="btn btn-sm btn-outline-info ms-2" href="' + escHtml(d.existing_url) + '"><i class="fas fa-arrow-up-right-from-square me-1"></i>Otevřít existující kus</a>' : '');
                    // neplatný token = mezitím proběhlo (od)přihlášení jinde a tahle
                    // záložka je zastaralá — bez jasné hlášky to vypadá jako mrtvé tlačítko
                    if (/token|přihlá/i.test(m)) {
                        showAlert('Přihlášení se mezitím změnilo — obnov stránku (F5). Rozepsaný produkt zůstane uložený jako koncept.');
                    }
                    return;
                }
                savedSomething = true;
                absorbCustomValues();   // PŘED resetem — čte hodnoty z polí „Vlastní…"
                try { if (window.__clearProductDraft) window.__clearProductDraft(); } catch (e) {}   // úspěšně uloženo → koncept pryč
                el('pcTodayCount').textContent = d.today_count;
                $msg.textContent = ($editId.value ? 'Uloženo: ' : 'Naskladněno: ') + d.title;
                if (d.hint) { $hint.textContent = d.hint; $hint.style.display = ''; }
                else { $hint.style.display = 'none'; }
                // Selhání tisku se dřív jen připsalo za hlášku „Naskladněno" drobným
                // písmem — obsluha to přehlédla a zjistila až u regálu, že štítek není.
                function labelFail(err) {
                    $msg.innerHTML = '<span class="text-danger fw-bold">⚠️ Štítek se NEVYTISKL</span> ' +
                        '<span class="text-white-50">(' + String(err).replace(/</g, '&lt;') + ')</span> · ' +
                        'zboží je naskladněné, štítek dotiskni ikonou <i class="fas fa-tag"></i> u řádku';
                    if (window.showAlert) { showAlert('Štítek se nevytiskl: ' + err); }
                }
                var printPromise = Promise.resolve();
                if (printAfter && d.id) {
                    // dávka štítků jen při NASKLADNĚNÍ; editace by jinak vytiskla tolik
                    // štítků, kolik je zrovna kusů skladem
                    var labelCopies = $editId.value ? 1 : Math.min(20, Math.max(1, qty));
                    printPromise = printProductLabel(d.id, labelCopies)
                        .then(function (p) {
                            if (p.copies && p.copies > 1) { $msg.textContent += ' · vytištěno ' + p.copies + ' štítků'; }
                            else if (p.via_bridge) { $msg.textContent += ' · štítek vytištěn přes tenhle počítač'; }
                        })
                        .catch(function (err) { labelFail(err.message || 'tisk selhal'); });
                }
                // reload při editaci až PO doběhnutí tisku — unload by in-flight tisk zrušil
                if ($editId.value) { printPromise.then(function () { location.reload(); }); return; }
                // vyčistit vše KROMĚ Typ / Stav / Prodejna — sériové naskladňování jako v appce
                formGen++;
                imeiAsked = ''; renderImeiInfo('');   // výsledek z IMEI patří předchozímu kusu
                editProductCode = '';   // předchozí kus je uložený; 360° dalšího nesmí jít do jeho složky
                [$modelC, $compModel, $accessoryForModel, $accessoryPropertyC, $accessoryText, $colorC, $bat, $price, $purchase, $serial].forEach(function (n) { n.value = ''; });
                onType();   // Model/Barva se přeplní z katalogu — včetně právě vstřebaných vlastních hodnot
                $model.value = ''; $color.value = ''; $cap.value = '';
                $accessoryProperty.value = ''; $accessoryPropertyC.style.display = 'none';
                clearProcessor(); syncProcessorVisibility();
                $ram.value = ''; $cpu.value = ''; $gpu.value = ''; $rocnik.value = ''; $gen.value = '';
                $gpuModel.value = ''; $gpuModelC.value = ''; $gpuModelC.style.display = 'none';
                $modelC.style.display = 'none'; $colorC.style.display = 'none';
                $sold.checked = false;
        // Počet patří ke KONKRÉTNÍ položce — bez vynulování by další kus (klidně telefon)
        // dostal počet toho předchozího a e-shop i kasa by nabízely zboží, které není.
        if (el('pcQty')) { el('pcQty').value = '1'; el('pcQty').disabled = false; }
        qtyBeforeSold = '1';
        syncQtyWithSerial();                    // SN je vyčištěné → pole zase odemknout
                [$watchSize, $watchConn, $watchCase, $watchGlass].forEach(function (n) { n.value = ''; });
                $photo.value = ''; $imageUrl.value = '';
                resetGalleryAll([], '', '');
                el('pcPreviewImgWrap').style.display = 'none';
                setBadge('none');
                refreshPreview();
            })
            .catch(function () { saving = false; $msg.textContent = 'Síťová chyba — zkus to znovu.'; });
    }
    // Sériové číslo = jeden konkrétní kus → počet se zamkne na 1 (dva kusy se
    // stejným SN nedávají smysl a e-shop i kasa by je nerozlišily).
    function syncQtyWithSerial() {
        var q = el('pcQty'), sn = serialVal();
        if (!q) { return; }
        if (sn !== '') {
            // POZOR: jen SRÁŽET dolů, nikdy nezvyšovat. Prodaný kus má 0 ks a natvrdo
            // dosazená 1 by ho editací vrátila na sklad (a smazala stopu prodeje).
            if ((parseInt(q.value, 10) || 0) > 1) { q.value = '1'; }
            q.readOnly = true;
            q.title = 'Kus se sériovým číslem je vždy jeden.';
        } else {
            q.readOnly = false;
            q.title = 'Kolik stejných kusů naskladňuješ.';
        }
    }
    $serial.addEventListener('input', syncQtyWithSerial);
    syncQtyWithSerial();

    // „Prodáno" = vyprodáno (0 ks). Bez provázání by šlo mít zaškrtnuto Prodáno a v poli
    // 5 ks — server uloží 0 a pět kusů tiše zmizí ze skladu.
    $sold.addEventListener('change', function () {
        var q = el('pcQty'); if (!q) { return; }
        if ($sold.checked) { qtyBeforeSold = q.value || '1'; q.value = '0'; q.disabled = true; }
        else { q.disabled = false; q.value = (parseInt(qtyBeforeSold, 10) > 0) ? qtyBeforeSold : '1'; }
    });
    el('pcQty').addEventListener('input', function () {
        if (parseInt(this.value, 10) > 0 && $sold.checked) { $sold.checked = false; }
    });

    el('pcSaveBtn').addEventListener('click', function () { save(false, false); });
    el('pcSavePrintBtn').addEventListener('click', function () { save(true, false); });
    document.getElementById('productCreateModal').addEventListener('keydown', function (e) {
        if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') { e.preventDefault(); save(true, false); }
    });
    // Typ a Barva jsou obyčejné nativní selecty stejně jako Stav.
    document.getElementById('productCreateModal').addEventListener('shown.bs.modal', function () {
        refreshPreview();
    });
    // po zavření modalu obnovit tabulku (nové kusy) — při otevřeném se nerefreshuje
    document.getElementById('productCreateModal').addEventListener('hidden.bs.modal', function () {
        if (savedSomething) { location.reload(); }
    });
    el('productCreateOpen').addEventListener('click', function () {
        // režim NOVÝ produkt — vyčistit VŠE (i pozůstatky předchozí editace)
        formGen++;
        imeiAsked = ''; renderImeiInfo('');
        $editId.value = '';
        editProductCode = '';   // jinak by 360° z nového kusu spadla do složky předchozího
        // editace mohla režim dočasně přepnout (kus jiného druhu) → zpět na volbu obsluhy
        if (MODE !== USER_MODE) { applyMode(USER_MODE); }
        el('pcTitleMode').textContent = newItemTitle();
        if (el('pcQty')) { el('pcQty').value = '1'; el('pcQty').readOnly = false; el('pcQty').disabled = false; }
        qtyOriginal = ''; qtyBeforeSold = '1';
        el('pcSaveBtnWrap').style.display = 'none';      // při naskladnění se štítek tiskne vždy
        el('pcSavePrintBtn').innerHTML = '<i class="fas fa-tag me-1"></i> Přidat a vytisknout štítek';
        $manufC.value = ''; $manufC.style.display = 'none';
        if (!ACCESSORY_MODE && $manuf.value === CUSTOM) { $manuf.value = COMPONENT_MODE ? '' : 'Apple'; onManufacturer(); }
        $typC.value = ''; $typC.style.display = 'none';
        if ($typ.value === CUSTOM) { onManufacturer(); }
        [$modelC, $compModel, $accessoryForModel, $accessoryPropertyC, $accessoryText, $colorC, $bat, $price, $purchase, $serial].forEach(function (n) { n.value = ''; });
        if (COMPONENT_MODE) { onType(); }   // kolonky komponenty načisto
        $model.value = ''; $color.value = ''; $cap.value = '';
        $accessoryProperty.value = ''; $accessoryPropertyC.style.display = 'none';
        clearProcessor(); syncProcessorVisibility();
        $ram.value = ''; $cpu.value = ''; $gpu.value = ''; $rocnik.value = ''; $gen.value = '';
        $gpuModel.value = ''; $gpuModelC.value = ''; $gpuModelC.style.display = 'none';
        $modelC.style.display = 'none'; $colorC.style.display = 'none';
        $sold.checked = false;
        el('pcHideEshop').checked = false;
        if (el('pcEshopNote')) { el('pcEshopNote').value = ''; }
        [$watchSize, $watchConn, $watchCase, $watchGlass].forEach(function (n) { n.value = ''; });
        $photo.value = ''; $imageUrl.value = '';
        resetGalleryAll([], '', '');
        el('pcPreviewImgWrap').style.display = 'none';
        $hint.style.display = 'none';
        $msg.textContent = '';
        setBadge('none');
        syncCatalogModeLayout();
        refreshPreview();
    });

    // ── editace existujícího produktu ──
    $(document).on('click', '.product-edit-btn', function () {
        var id = this.dataset.id;
        fetch('api/product_create.php?action=get&id=' + id, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.success) { showAlert(d.message || 'Načtení selhalo.'); return; }
                var p = d.product;
                formGen++;
                imeiAsked = ''; renderImeiInfo('');   // výsledek z IMEI patří předchozímu kusu
                $editId.value = p.id;
                el('pcTitleMode').textContent = 'Upravit produkt';
                if (el('pcQty')) {
                    el('pcQty').value = (p.stock_qty !== undefined && p.stock_qty !== null) ? p.stock_qty : (p.sold ? 0 : 1);
                    el('pcQty').disabled = false;
                }
                // původní počet — server podle něj pozná, že mezitím někdo prodával
                qtyOriginal = (p.stock_qty !== undefined && p.stock_qty !== null) ? String(p.stock_qty) : '';
                qtyBeforeSold = (parseInt(qtyOriginal, 10) > 0) ? qtyOriginal : '1';
                el('pcSaveBtnWrap').style.display = '';   // u editace se štítek tisknout nemusí
                el('pcSaveBtn').innerHTML = '<i class="fas fa-save me-1"></i> Uložit změny';
                el('pcSavePrintBtn').innerHTML = '<i class="fas fa-tag me-1"></i> Uložit a vytisknout štítek';
                // Druh zboží podle KUSU, ne podle záložky: komponenta má příznak, příslušenství se
                // pozná podle vyplněných „doplňkových" polí nebo typu, který zařízení nemají.
                var devTypeIds = CATALOG.types.map(function (x) { return x.id; });
                var accOnlyType = !!p.typ && (CATALOG.accessoryTypes || []).some(function (x) { return x.id === p.typ; }) && devTypeIds.indexOf(p.typ) < 0;
                // „Sluchátka" apod. jsou typ příslušenství I zařízení: starší doplněk se pozná tak,
                // že nemá výrobce a jeho model začíná názvem typu (tak ho skládá režim příslušenství).
                var accByShape = !!p.typ && !p.manufacturer
                    && (CATALOG.accessoryTypes || []).some(function (x) { return x.id === p.typ; })
                    && String(p.model || '').toLowerCase().indexOf(String(p.typ).toLowerCase()) === 0;
                var pMode = p.catalog_kind === 'component' ? 'component'
                    : ((p.catalog_kind === 'accessory' || p.accessory_for_model || p.accessory_property || p.accessory_note || accOnlyType || accByShape) ? 'accessory'
                        : (DEFAULT_MODE === 'accessory' ? 'accessory' : 'product'));
                if (pMode !== MODE) { setMode(pMode); fillManufacturers(); syncCatalogModeLayout(); }
                setManufacturerValue(inferManufacturerFromProduct(p));
                // typ odvodit z raw_csv / kategorie / názvu; NEZNÁMÝ typ se drží jako Vlastní,
                // aby editace starého nebo ručně založeného kusu nespadla na cizí kategorii.
                var typ = inferTypeFromProduct(p);
                if (typ) { $typ.value = typ; $typC.value = ''; $typC.style.display = 'none'; }
                else { $typ.value = CUSTOM; $typC.value = p.typ || ''; $typC.style.display = ''; }
                onType();
                var t = typeDef();
                if (COMPONENT_MODE) {
                    // komponenta: model je volný text, kolonky se plní z uložených hodnot
                    $compModel.value = p.comp_model || '';
                    var pc = p.component || {};
                    Object.keys(pc).forEach(function (k) { setCompFieldVal(k, pc[k]); });
                } else {
                // model bez prefixu typu (display_model ho přidává zpět)
                var m = p.model || '';
                var mvNow = manufacturerVal();
                if (mvNow && mvNow !== 'Apple' && m.toLowerCase().indexOf(mvNow.toLowerCase() + ' ') === 0) {
                    m = m.substring(mvNow.length).trim();
                }
                if (t.models.indexOf(m) >= 0) { $model.value = m; }
                else if (m) { $model.value = CUSTOM; $modelC.style.display = ''; $modelC.value = m; }
                }
                $accessoryForModel.value = p.accessory_for_model || '';
                $accessoryText.value = p.accessory_note || '';
                setSelectValue($accessoryProperty, p.accessory_property || '');
                if ((p.accessory_property || '') && (CATALOG.accessoryProperties || []).indexOf(p.accessory_property) < 0) {
                    $accessoryProperty.value = CUSTOM;
                    $accessoryPropertyC.style.display = '';
                    $accessoryPropertyC.value = p.accessory_property;
                } else {
                    $accessoryPropertyC.style.display = 'none';
                    $accessoryPropertyC.value = '';
                }
                if (t.colors.indexOf(p.color) >= 0) { $color.value = p.color; }
                else if (p.color) { $color.value = CUSTOM; $colorC.style.display = ''; $colorC.value = p.color; }
                syncProcessorVisibility();
                setSelectValue($cap, p.cap);
                setSelectValue($watchSize, p.watch_size); setSelectValue($watchConn, p.watch_conn);
                setSelectValue($watchCase, p.watch_case); setSelectValue($watchGlass, p.watch_glass);
                // grade token → celý label
                var gl = CATALOG.grades.filter(function (g) { return g.split(' ')[0] === p.grade; });
                $grade.value = gl.length ? gl[0] : 'Nový';
                $bat.value = p.battery || '';
                $price.value = p.price || '';
                $purchase.value = p.purchase_price || '';   // '' = u kusu nikdy nezadaná (nepřepisovat nulou)
                $serial.value = p.serial || '';
                editProductCode = p.product_code || '';   // 360° u kusů bez SN (příslušenství)
                setSelectValue($ram, p.ram); setProcessorValues(p.processor_family || '', p.processor_model || '');
                setSelectValue($cpu, p.cpu); setSelectValue($gpu, p.gpu);
                if ((p.gpu_model || '') && (CATALOG.gpuModels || []).indexOf(p.gpu_model) < 0) {
                    $gpuModel.value = CUSTOM;
                    $gpuModelC.style.display = '';
                    $gpuModelC.value = p.gpu_model;
                } else {
                    $gpuModel.value = p.gpu_model || '';
                    $gpuModelC.value = '';
                    $gpuModelC.style.display = 'none';
                }
                setSelectValue($rocnik, p.rocnik); setSelectValue($gen, p.generace);
                $sold.checked = !!p.sold;
                syncQtyWithSerial();   // AŽ TEĎ — funkce se řídí i stavem „Prodáno"
                el('pcHideEshop').checked = !!parseInt(p.hide_eshop || 0, 10);
                if (el('pcEshopNote')) { el('pcEshopNote').value = p.eshop_note || ''; }
                $stockKey.value = p.stock_key || DEFAULT_STOCK;
                $imageUrl.value = p.image_url || '';
                if (p.image_url) { el('pcPreviewImg').src = p.image_url; el('pcPreviewImgWrap').style.display = ''; }
                else { el('pcPreviewImgWrap').style.display = 'none'; }
                var galArr = []; try { galArr = p.gallery_images ? JSON.parse(p.gallery_images) : []; } catch (e) { galArr = []; }
                resetGalleryAll(Array.isArray(galArr) ? galArr : [], p.studio_image_url || '', p.video_360_url || '',
                    { studio: p.show_studio, gallery: p.show_gallery, v360: p.show_360 });
                setBadge(p.pcr_status || 'none');
                syncCatalogModeLayout();
                $msg.textContent = p.source === 'app' ? 'Pozor: kus z appky — uložením ho převezme CRM (import appky ho už nepřepíše).' : '';
                refreshPreview();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('productCreateModal')).show();
            })
            .catch(function () { showAlert('Načtení produktu selhalo.'); });
    });
})();

// dataset.title = surový text (HTML entity už dekódované) — showConfirm ale renderuje
// přes innerHTML, takže se název MUSÍ escapovat tady, jinak <img onerror> z CSV = XSS
function escHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}
$(document).on('click', '.product-delete-btn', function () {
    var id = this.dataset.id;
    var title = this.dataset.title || '';
    showConfirm('Smazat produkt „' + escHtml(title) + '" ze skladu? (V souboru appky zůstane — při dalším importu by se vrátil.)', function () {
        $.post('api/delete_product.php', { id: id, csrf_token: '<?php echo $_SESSION['csrf_token'] ?? ''; ?>' }, function (res) {
            if (res.success) { location.reload(); }
            else { showAlert('<?php echo __('error_prefix'); ?>' + (res.message || '')); }
        }).fail(function (xhr) {
            var msg = 'Smazání selhalo';
            try { msg = (JSON.parse(xhr.responseText).message || msg); } catch (e) {}
            showAlert(msg + ' — obnov stránku (⌘R) a zkus to znovu.');
        });
    });
});

// Zapůjčeno / komisní prodej — zapnutí přes modal, vrácení jedním klikem
$(document).on('click', '.product-loan-btn', function () {
    var d = this.dataset;
    if (d.loaned === '1') {
        showConfirm('Kus „' + escHtml(d.title || '') + '" je vrácený? Vrátí se do skladu a půjde zase na e-shop.', function () {
            $.post('api/product_loan.php', { id: d.id, action: 'return', csrf_token: '<?php echo $_SESSION['csrf_token'] ?? ''; ?>' }, function (res) {
                if (res.success) { location.reload(); } else { showAlert(res.message || 'Nepovedlo se'); }
            });
        });
        return;
    }
    document.getElementById('loanProductId').value = d.id;
    document.getElementById('loanProductTitle').textContent = d.title || '';
    document.getElementById('loanTo').value = d.to || '';
    document.getElementById('loanNote').value = d.note || '';
    loanSetCustomer(0);
    new bootstrap.Modal(document.getElementById('productLoanModal')).show();
});
// Našeptávač klientů z databáze (api/search_customers.php) — výběr uloží vazbu na klienta,
// ruční přepsání jména vazbu zruší (zůstane jen volné jméno)
var loanSugTimer = null, loanSugSeq = 0;
function loanSetCustomer(id, label) {
    document.getElementById('loanCustomerId').value = id > 0 ? id : '';
    var h = document.getElementById('loanToHint');
    h.innerHTML = id > 0
        ? '<i class="fas fa-link me-1" style="color:#8B5CF6"></i>Propojeno s klientem <b>' + escHtml(label || '') + '</b> — zápůjčka se ukáže v jeho kartě.'
        : 'Vyber klienta z databáze — zápůjčka se pak ukáže v jeho kartě. Jde napsat i jméno mimo databázi.';
}
function loanHideSuggest() { var b = document.getElementById('loanToSuggest'); b.style.display = 'none'; b.innerHTML = ''; }
$(document).on('input', '#loanTo', function () {
    loanSetCustomer(0);
    var q = this.value.trim();
    clearTimeout(loanSugTimer);
    if (q.length < 2) { loanHideSuggest(); return; }
    loanSugTimer = setTimeout(function () {
        var seq = ++loanSugSeq;
        $.getJSON('api/search_customers.php', { q: q }, function (d) {
            if (seq !== loanSugSeq) return;
            var box = document.getElementById('loanToSuggest'), res = (d && d.results) || [];
            if (!res.length) { loanHideSuggest(); return; }
            box.innerHTML = res.slice(0, 10).map(function (r) {
                return '<button type="button" class="loan-sug" data-id="' + r.id + '" data-name="' + escHtml(r.name || r.text) + '">'
                    + '<div class="fw-semibold">' + escHtml(r.name || r.text) + '</div>'
                    + (r.phone ? '<div class="small">' + escHtml(r.phone) + '</div>' : '') + '</button>';
            }).join('');
            box.style.display = 'block';
        });
    }, 220);
});
$(document).on('mousedown', '.loan-sug', function (e) {
    e.preventDefault();
    document.getElementById('loanTo').value = this.dataset.name;
    loanSetCustomer(parseInt(this.dataset.id, 10), this.dataset.name);
    loanHideSuggest();
});
$(document).on('blur', '#loanTo', function () { setTimeout(loanHideSuggest, 150); });
$(document).on('keydown', '#loanTo', function (e) { if (e.key === 'Escape') { loanHideSuggest(); e.stopPropagation(); } });
$(document).on('click', '#loanSaveBtn', function () {
    var to = document.getElementById('loanTo').value.trim();
    if (!to) { showAlert('Vyplň, komu je kus zapůjčen.'); return; }
    var btn = this; btn.disabled = true;
    $.post('api/product_loan.php', {
        id: document.getElementById('loanProductId').value, action: 'lend', loan_to: to,
        loan_note: document.getElementById('loanNote').value.trim(),
        loan_customer_id: document.getElementById('loanCustomerId').value || 0,
        csrf_token: '<?php echo $_SESSION['csrf_token'] ?? ''; ?>'
    }, function (res) {
        if (res.success) { location.reload(); }
        else { btn.disabled = false; showAlert(res.message || 'Nepovedlo se'); }
    }).fail(function () { btn.disabled = false; showAlert('Uložení selhalo — obnov stránku a zkus to znovu.'); });
});
<?php endif; ?>
</script>

<script>
// Přesun produktu na druhou pobočku — přidat do seznamu přesunu (produkt se přesouvá celý)
$(document).on('click', '.tr-add-btn', function () {
    var t = this.dataset.type, id = this.dataset.id, name = this.dataset.name || '';
    if (t === 'product' && !confirm('Přidat „' + name + '" do přesunu na druhou pobočku? Produkt se přesune celý (po potvrzení zdrojovou pobočkou).')) return;
    var fd = new FormData();
    fd.append('from_branch', '<?php echo (int)$skladBranch; ?>'); fd.append('type', t); fd.append('source_id', id); fd.append('qty', 1);
    fd.append('csrf_token', '<?php echo $_SESSION['csrf_token'] ?? ''; ?>');
    fetch('api/transfer_add.php', {method: 'POST', body: fd, credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (d) { if (window.showAlert) showAlert(d.message); else alert(d.message); })
        .catch(function () { alert('Síťová chyba.'); });
});
</script>

<!-- Detail produktu (v4.7.0) — klik na název řádku; funguje ve všech záložkách produktů.
     Data z api/product_detail.php (jen ke čtení) + časová osa kontrol PČR s ruční kontrolou. -->
<style>
#prodPreviewModal .modal-dialog { max-width: 940px; }
#prodPreviewModal .modal-body { padding: 18px 20px 20px; }
#prodPreviewModal .pd span, #prodPreviewModal .pd small, #prodPreviewModal .pd a, #prodPreviewModal .pd code { font-size: inherit !important; }
.pd { font-size: 13.5px; line-height: 1.45; color: #eef2f8; }
.pd-hero { display: flex; gap: 18px; align-items: stretch; }
.pd-photo {
  flex: 0 0 132px; width: 132px; height: 132px; border-radius: 16px; overflow: hidden;
  background: linear-gradient(160deg, rgba(255,255,255,.1), rgba(255,255,255,.03));
  border: 1px solid rgba(255,255,255,.12);
  display: flex; align-items: center; justify-content: center;
}
.pd-photo img { width: 100%; height: 100%; object-fit: contain; padding: 6px; }
.pd-photo i { font-size: 34px; color: rgba(255,255,255,.22); }
.pd-main { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; gap: 8px; }
.pd-title { font-size: 20px !important; font-weight: 700; line-height: 1.25; letter-spacing: -.01em; overflow-wrap: anywhere; }
.pd-chips { display: flex; flex-wrap: wrap; gap: 6px; }
.pd-chip {
  display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px;
  font-size: 12px !important; font-weight: 600; line-height: 1.3; white-space: nowrap;
  background: rgba(255,255,255,.08); border: 1px solid rgba(255,255,255,.12); color: #e8edf5;
}
.pd-chip i { font-size: 11px; opacity: .85; }
.pd-chip code { background: none; color: inherit; padding: 0; font-weight: 600; }
.pd-chip.is-ok { background: rgba(48,209,88,.16); border-color: rgba(48,209,88,.4); color: #7fe7a0; }
.pd-chip.is-off { background: rgba(142,142,147,.18); border-color: rgba(142,142,147,.38); color: #c9ccd3; }
.pd-chip.is-warn { background: rgba(255,159,10,.16); border-color: rgba(255,159,10,.42); color: #ffc46b; }
.pd-chip.is-bad { background: rgba(255,69,58,.18); border-color: rgba(255,69,58,.45); color: #ff9a92; }
.pd-chip.is-info { background: rgba(85,212,255,.14); border-color: rgba(85,212,255,.38); color: #9fe6ff; }
.pd-chip.is-violet { background: rgba(139,92,246,.2); border-color: rgba(139,92,246,.45); color: #cdbdff; }
.pd-price { flex: 0 0 auto; text-align: right; display: flex; flex-direction: column; justify-content: center; padding-left: 8px; }
.pd-price-main { font-size: 26px !important; font-weight: 800; line-height: 1.1; color: #6fd0ff; white-space: nowrap; }
.pd-price-sub { font-size: 12px !important; color: rgba(235,240,250,.62); margin-top: 4px; white-space: nowrap; }
.pd-price-sub b { color: #7fe7a0; font-weight: 700; }
.pd-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 16px; }
.pd-card {
  border-radius: 16px; padding: 14px 16px;
  background: rgba(255,255,255,.045); border: 1px solid rgba(255,255,255,.1);
}
.pd-card.is-wide { grid-column: 1 / -1; }
.pd-card-head {
  display: flex; align-items: center; gap: 9px; margin-bottom: 10px;
  font-size: 12px !important; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: rgba(235,240,250,.6);
}
.pd-card-head i {
  width: 26px; height: 26px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center;
  font-size: 12px; color: #fff; background: #0a84ff;
}
.pd-card-head i.c-green { background: #30b158; } .pd-card-head i.c-amber { background: #e08a00; }
.pd-card-head i.c-violet { background: #7d5bed; } .pd-card-head i.c-slate { background: #5b6472; }
.pd-card-head i.c-red { background: #e0453a; }
.pd-rows { display: grid; grid-template-columns: minmax(96px, 38%) 1fr; column-gap: 12px; row-gap: 7px; }
.pd-rows dt { margin: 0; font-weight: 400; color: rgba(235,240,250,.58); }
.pd-rows dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
.pd-rows dd .pd-muted { font-weight: 400; }
.pd-muted { color: rgba(235,240,250,.58); }
.pd-text { white-space: pre-line; overflow-wrap: anywhere; }
.pd-thumbs { display: flex; flex-wrap: wrap; gap: 8px; }
.pd-thumbs a { width: 64px; height: 64px; border-radius: 10px; overflow: hidden; border: 1px solid rgba(255,255,255,.12); background: rgba(255,255,255,.05); display: block; }
.pd-thumbs img { width: 100%; height: 100%; object-fit: cover; }
/* ── kontrola PČR ── */
.pd-pcr-now {
  display: flex; align-items: center; gap: 12px; padding: 11px 14px; border-radius: 13px; margin-bottom: 12px;
  background: rgba(142,142,147,.14); border: 1px solid rgba(142,142,147,.3);
}
.pd-pcr-now .pd-pcr-ico { width: 38px; height: 38px; border-radius: 50%; flex: 0 0 38px; display: flex; align-items: center; justify-content: center; font-size: 17px; background: rgba(255,255,255,.1); }
.pd-pcr-now .pd-pcr-h { font-size: 15px !important; font-weight: 700; line-height: 1.25; }
.pd-pcr-now .pd-pcr-s { font-size: 12.5px !important; color: rgba(235,240,250,.68); margin-top: 1px; }
.pd-pcr-now.is-clean { background: rgba(48,209,88,.13); border-color: rgba(48,209,88,.4); }
.pd-pcr-now.is-clean .pd-pcr-ico { background: #30b158; color: #fff; } .pd-pcr-now.is-clean .pd-pcr-h { color: #7fe7a0; }
.pd-pcr-now.is-stolen { background: rgba(255,69,58,.16); border-color: rgba(255,69,58,.5); }
.pd-pcr-now.is-stolen .pd-pcr-ico { background: #e0453a; color: #fff; } .pd-pcr-now.is-stolen .pd-pcr-h { color: #ff9a92; }
.pd-pcr-now.is-unknown { background: rgba(255,159,10,.13); border-color: rgba(255,159,10,.42); }
.pd-pcr-now.is-unknown .pd-pcr-ico { background: #e08a00; color: #fff; } .pd-pcr-now.is-unknown .pd-pcr-h { color: #ffc46b; }
.pd-pcr-act { margin-left: auto; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; justify-content: flex-end; }
.pd-pcr-act input { width: 190px; }
.pd-tl { list-style: none; margin: 0; padding: 0 0 0 4px; }
.pd-tl li { position: relative; padding: 0 0 14px 26px; }
.pd-tl li:last-child { padding-bottom: 0; }
.pd-tl li::before { content: ''; position: absolute; left: 6px; top: 16px; bottom: -2px; width: 2px; background: rgba(255,255,255,.12); }
.pd-tl li:last-child::before { display: none; }
.pd-tl .pd-dot { position: absolute; left: 0; top: 3px; width: 14px; height: 14px; border-radius: 50%; background: #8e8e93; box-shadow: 0 0 0 3px rgba(142,142,147,.22); }
.pd-tl li.is-clean .pd-dot { background: #30d158; box-shadow: 0 0 0 3px rgba(48,209,88,.24); }
.pd-tl li.is-stolen .pd-dot { background: #ff453a; box-shadow: 0 0 0 3px rgba(255,69,58,.26); }
.pd-tl li.is-unknown .pd-dot { background: #ff9f0a; box-shadow: 0 0 0 3px rgba(255,159,10,.24); }
.pd-tl .pd-tl-top { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; }
.pd-tl .pd-tl-kind { font-weight: 700; }
.pd-tl .pd-tl-when { color: rgba(235,240,250,.62); }
.pd-tl .pd-tl-text { margin-top: 3px; color: rgba(235,240,250,.7); font-size: 12.5px !important; overflow-wrap: anywhere; }
.pd-tl li.is-new { animation: pdFlash 1.8s ease-out 1; border-radius: 10px; }
@keyframes pdFlash { 0% { background: rgba(85,212,255,.28); } 100% { background: transparent; } }
.pd-list { list-style: none; margin: 0; padding: 0; }
.pd-list li { display: flex; flex-wrap: wrap; gap: 2px 10px; padding: 6px 0; border-top: 1px solid rgba(255,255,255,.07); }
.pd-list li:first-child { border-top: 0; padding-top: 0; }
.pd-list .pd-list-main { font-weight: 600; }
.pd-list .pd-list-side { margin-left: auto; color: rgba(235,240,250,.62); white-space: nowrap; }
.pd-list .pd-list-sub { flex: 0 0 100%; color: rgba(235,240,250,.62); font-size: 12.5px !important; overflow-wrap: anywhere; }
@media (max-width: 767.98px) {
  .pd-hero { flex-wrap: wrap; }
  .pd-photo { flex-basis: 96px; width: 96px; height: 96px; }
  .pd-main { flex-basis: calc(100% - 114px); }
  .pd-price { flex-basis: 100%; text-align: left; padding-left: 0; flex-direction: row; align-items: baseline; gap: 12px; }
  .pd-grid { grid-template-columns: 1fr; }
  .pd-pcr-now { flex-wrap: wrap; }
  .pd-pcr-act { margin-left: 0; width: 100%; justify-content: flex-start; }
  .pd-pcr-act input { flex: 1 1 150px; width: auto; }
}
html[data-lg-theme="light"] .pd { color: #10161f; }
html[data-lg-theme="light"] .pd-photo { background: #f2f4f8; border-color: rgba(16,22,34,.12); }
html[data-lg-theme="light"] .pd-photo i { color: rgba(16,22,34,.22); }
html[data-lg-theme="light"] .pd-chip { background: rgba(16,22,34,.06); border-color: rgba(16,22,34,.12); color: #1b2430; }
html[data-lg-theme="light"] .pd-chip.is-ok { background: rgba(36,160,74,.13); border-color: rgba(36,160,74,.4); color: #14702f; }
html[data-lg-theme="light"] .pd-chip.is-off { background: rgba(16,22,34,.07); border-color: rgba(16,22,34,.16); color: #4a5361; }
html[data-lg-theme="light"] .pd-chip.is-warn { background: rgba(224,138,0,.14); border-color: rgba(224,138,0,.42); color: #8a5200; }
html[data-lg-theme="light"] .pd-chip.is-bad { background: rgba(224,69,58,.12); border-color: rgba(224,69,58,.42); color: #b3261c; }
html[data-lg-theme="light"] .pd-chip.is-info { background: rgba(10,132,255,.1); border-color: rgba(10,132,255,.36); color: #0a5cc0; }
html[data-lg-theme="light"] .pd-chip.is-violet { background: rgba(125,91,237,.12); border-color: rgba(125,91,237,.4); color: #5b33c4; }
html[data-lg-theme="light"] .pd-price-main { color: #0a6fe0; }
html[data-lg-theme="light"] .pd-price-sub, html[data-lg-theme="light"] .pd-muted,
html[data-lg-theme="light"] .pd-rows dt, html[data-lg-theme="light"] .pd-card-head,
html[data-lg-theme="light"] .pd-tl .pd-tl-when, html[data-lg-theme="light"] .pd-tl .pd-tl-text,
html[data-lg-theme="light"] .pd-list .pd-list-side, html[data-lg-theme="light"] .pd-list .pd-list-sub,
html[data-lg-theme="light"] .pd-pcr-now .pd-pcr-s { color: rgba(16,22,34,.62); }
html[data-lg-theme="light"] .pd-price-sub b { color: #14702f; }
html[data-lg-theme="light"] .pd-card { background: #fff; border-color: rgba(16,22,34,.1); box-shadow: 0 1px 2px rgba(16,22,34,.05); }
html[data-lg-theme="light"] .pd-thumbs a { border-color: rgba(16,22,34,.12); background: #f2f4f8; }
html[data-lg-theme="light"] .pd-pcr-now { background: rgba(16,22,34,.05); border-color: rgba(16,22,34,.14); }
html[data-lg-theme="light"] .pd-pcr-now:not(.is-clean):not(.is-stolen):not(.is-unknown) .pd-pcr-ico { background: rgba(16,22,34,.1); }
html[data-lg-theme="light"] .pd-pcr-now.is-clean { background: rgba(36,160,74,.1); border-color: rgba(36,160,74,.4); }
html[data-lg-theme="light"] .pd-pcr-now.is-clean .pd-pcr-h { color: #14702f; }
html[data-lg-theme="light"] .pd-pcr-now.is-stolen { background: rgba(224,69,58,.1); border-color: rgba(224,69,58,.45); }
html[data-lg-theme="light"] .pd-pcr-now.is-stolen .pd-pcr-h { color: #b3261c; }
html[data-lg-theme="light"] .pd-pcr-now.is-unknown { background: rgba(224,138,0,.1); border-color: rgba(224,138,0,.42); }
html[data-lg-theme="light"] .pd-pcr-now.is-unknown .pd-pcr-h { color: #8a5200; }
html[data-lg-theme="light"] .pd-tl li::before { background: rgba(16,22,34,.12); }
html[data-lg-theme="light"] .pd-list li { border-top-color: rgba(16,22,34,.08); }
</style>
<div class="modal fade" id="prodPreviewModal" tabindex="-1" data-bs-focus="false">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fas fa-box-open me-2 text-info"></i>Detail produktu</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zavřít"></button>
            </div>
            <div class="modal-body" id="ppBody"><div class="text-center py-4 text-white-75"><i class="fas fa-circle-notch fa-spin me-2"></i>Načítám…</div></div>
            <div class="modal-footer">
                <button type="button" id="ppLabel" class="btn btn-sm btn-outline-info"><i class="fas fa-tag me-1"></i>Cenový štítek</button>
                <span class="flex-grow-1"></span>
                <span class="d-none d-sm-inline"><button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Zavřít</button></span>
                <button type="button" id="ppEdit" class="btn btn-sm btn-warning" style="display:none;"><i class="fas fa-edit me-1"></i>Upravit</button>
            </div>
        </div>
    </div>
</div>
<script>
// ── detail produktu: klik na název řádku → přehledné okno (api/product_detail.php) ──
(function () {
    var modalEl = document.getElementById('prodPreviewModal');
    var modal = modalEl ? new bootstrap.Modal(modalEl) : null;
    var body = document.getElementById('ppBody');
    var CSRF = '<?php echo $_SESSION['csrf_token'] ?? ''; ?>';
    var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); };
    var kc = function (v) { return (v == null || v === '') ? '—' : (Number(v).toLocaleString('cs-CZ', {maximumFractionDigits: 2}) + ' Kč'); };
    var ppId = 0, ppSeq = 0;

    var PCR = {
        clean:   { cls: 'is-clean',   chip: 'is-ok',   ico: 'fa-shield-halved',        h: 'V pořádku',  s: 'IMEI není v databázi odcizených mobilních telefonů.' },
        stolen:  { cls: 'is-stolen',  chip: 'is-bad',  ico: 'fa-triangle-exclamation', h: 'ODCIZENO',   s: 'IMEI je vedené v databázi Policie ČR jako odcizené!' },
        unknown: { cls: 'is-unknown', chip: 'is-warn', ico: 'fa-circle-question',      h: 'Neověřeno',  s: 'Databáze PČR nevrátila jednoznačnou odpověď.' },
        error:   { cls: 'is-unknown', chip: 'is-warn', ico: 'fa-plug-circle-xmark',    h: 'Kontrola se nepovedla', s: 'Web PČR neodpověděl — zkus to za chvíli znovu.' },
        notimei: { cls: '',           chip: 'is-off',  ico: 'fa-barcode',              h: 'Není IMEI',  s: 'Kus je vedený pod sériovým číslem — podle něj PČR hledat neumí.' },
        none:    { cls: '',           chip: 'is-off',  ico: 'fa-shield',               h: 'Nekontrolováno', s: 'U tohoto kusu zatím žádná kontrola neproběhla.' }
    };
    var KIND = { stock: 'Při naskladnění', edit: 'Při změně SN / IMEI', manual: 'Ruční kontrola' };

    function rowsHtml(rows) {
        var h = '';
        rows.forEach(function (r) { if (r && r[1] !== '' && r[1] != null) { h += '<dt>' + r[0] + '</dt><dd>' + r[1] + '</dd>'; } });
        return h ? '<dl class="pd-rows">' + h + '</dl>' : '<div class="pd-muted">Žádné údaje.</div>';
    }
    function card(icon, color, title, inner, wide, id) {
        return '<section class="pd-card' + (wide ? ' is-wide' : '') + '"' + (id ? ' id="' + id + '"' : '') + '>'
            + '<div class="pd-card-head"><i class="fas ' + icon + (color ? ' ' + color : '') + '"></i><span>' + title + '</span></div>' + inner + '</section>';
    }
    function timelineHtml(history, newId, ownImei) {
        if (!history || !history.length) { return '<div class="pd-muted">Zatím žádná kontrola.</div>'; }
        var h = '<ol class="pd-tl">';
        history.forEach(function (r) {
            var st = PCR[r.status] || PCR.unknown;
            h += '<li class="' + st.cls + (newId && r.id === newId ? ' is-new' : '') + '"><span class="pd-dot"></span>'
                + '<div class="pd-tl-top"><span class="pd-tl-kind">' + esc(KIND[r.kind] || 'Kontrola') + '</span>'
                + '<span class="pd-chip ' + st.chip + '">' + esc(st.h) + '</span>'
                + '<span class="pd-tl-when"><i class="far fa-clock me-1"></i>' + esc(r.at_label || '—')
                + (r.by ? ' · <i class="fas fa-user me-1" style="font-size:.85em;"></i>' + esc(r.by) : '')
                // ručně dopsané IMEI (kus vedený pod SN) — ať je vidět, které číslo se ověřovalo
                + ((r.imei && /^\d{14,16}$/.test(r.imei) && r.imei !== ownImei) ? ' · IMEI ' + esc(r.imei) : '') + '</span></div>'
                + (r.text ? '<div class="pd-tl-text">' + esc(r.text) + '</div>' : '')
                + '</li>';
        });
        return h + '</ol>';
    }
    function pcrNowHtml(pcr) {
        var last = (pcr.history && pcr.history.length) ? pcr.history[pcr.history.length - 1] : null;
        // „stav teď" = poslední JEDNOZNAČNÁ kontrola; nepovedený pokus dřívější výsledek nepřebíjí
        var decisive = null;
        (pcr.history || []).forEach(function (r) { if (r.status === 'clean' || r.status === 'stolen') { decisive = r; } });
        var cur = decisive || last;
        var st = cur ? (PCR[cur.status] || PCR.unknown) : (pcr.imei ? PCR.none : PCR.notimei);
        var sub = cur ? ('Poslední kontrola ' + esc(cur.at_label || '—') + (cur.by ? ' · ' + esc(cur.by) : '')) : st.s;
        var act = '';
        if (pcr.can_check) {
            act = '<div class="pd-pcr-act">'
                + (pcr.imei ? '' : '<input type="text" id="ppPcrImei" class="form-control form-control-sm" inputmode="numeric" maxlength="17" placeholder="IMEI (15 číslic)" aria-label="IMEI pro kontrolu">')
                + '<button type="button" id="ppPcrBtn" class="btn btn-sm btn-primary"><i class="fas fa-rotate me-1"></i>Zkontrolovat teď</button></div>';
        }
        return '<div class="pd-pcr-now ' + st.cls + '"><div class="pd-pcr-ico"><i class="fas ' + st.ico + '"></i></div>'
            + '<div><div class="pd-pcr-h">' + esc(st.h) + '</div><div class="pd-pcr-s">' + sub + '</div></div>' + act + '</div>';
    }
    function pcrCardInner(pcr, newId) {
        return pcrNowHtml(pcr)
            + (pcr.imei ? '' : '<div class="pd-muted mb-2">Kus není vedený pod IMEI. Pokud IMEI znáš (krabička, *#06#), zadej ho a kontrola se k tomuto kusu zapíše.</div>')
            + timelineHtml(pcr.history, newId, pcr.imei || '');
    }

    function render(p) {
        var photo = p.studio || p.image || (p.gallery && p.gallery[0]) || '';
        var chips = '';
        var codeIco = p.code_kind === 'imei' ? 'IMEI' : (p.code_kind === 'serial' ? 'SN' : 'Kód');
        chips += '<span class="pd-chip"><i class="fas fa-barcode"></i>' + codeIco + ' <code>' + esc(p.code) + '</code></span>';
        if (p.type) { chips += '<span class="pd-chip is-info">' + esc(p.type) + '</span>'; }
        if (p.grade) { chips += '<span class="pd-chip"><i class="fas fa-star"></i>Stav ' + esc(p.grade_label || p.grade) + '</span>'; }
        var st = '';
        if (p.loaned) { st += '<span class="pd-chip is-violet"><i class="fas fa-hand-holding-heart"></i>Zapůjčeno</span>'; }
        else if (p.stock_qty > 0) { st += '<span class="pd-chip is-ok"><i class="fas fa-check"></i>Skladem ' + p.stock_qty + ' ks</span>'; }
        else { st += '<span class="pd-chip is-off"><i class="fas fa-box-archive"></i>' + (p.pos_sold ? 'Prodáno na kase' : 'Vyprodáno') + '</span>'; }
        if (p.reserved_qty > 0) { st += '<span class="pd-chip is-warn"><i class="fas fa-clock"></i>Rezervace e-shopu ' + p.reserved_qty + ' ks</span>'; }
        if (p.repair) { st += '<a class="pd-chip is-warn text-decoration-none" href="view_order.php?id=' + p.repair.id + '"><i class="fas fa-screwdriver-wrench"></i>V opravě ' + esc(p.repair.code) + '</a>'; }
        if (p.hide_eshop) { st += '<span class="pd-chip is-off"><i class="fas fa-eye-slash"></i>Skrytý na e-shopu</span>'; }
        else if (p.stock_qty > 0 && !p.loaned) { st += '<span class="pd-chip is-info"><i class="fas fa-globe"></i>Na e-shopu</span>'; }
        if (p.pcr && p.pcr.applicable) {
            var dec = null;
            (p.pcr.history || []).forEach(function (r) { if (r.status === 'clean' || r.status === 'stolen') { dec = r; } });
            if (dec) { st += '<span class="pd-chip ' + PCR[dec.status].chip + '"><i class="fas ' + PCR[dec.status].ico + '"></i>PČR: ' + esc(PCR[dec.status].h) + '</span>'; }
        }

        var priceSub = '';
        if (p.purchase_price != null) {
            priceSub += 'nákup ' + kc(p.purchase_price);
            if (p.margin != null) { priceSub += ' · marže <b>' + kc(p.margin) + (p.margin_pct != null ? ' (' + p.margin_pct + ' %)' : '') + '</b>'; }
        }
        var h = '<div class="pd"><div class="pd-hero">'
            + '<div class="pd-photo">' + (photo
                ? '<a href="' + esc(photo) + '" data-fancybox="prodprev"><img src="' + esc(photo) + '" alt=""></a>'
                : '<i class="fas fa-image"></i>') + '</div>'
            + '<div class="pd-main"><div class="pd-title">' + esc(p.title) + '</div>'
            + '<div class="pd-chips">' + chips + '</div><div class="pd-chips">' + st + '</div></div>'
            + '<div class="pd-price"><div class="pd-price-main">' + (p.price > 0 ? kc(p.price) : '<span class="pd-muted" style="font-size:16px !important;">bez prodejní ceny</span>') + '</div>'
            + (priceSub ? '<div class="pd-price-sub">' + priceSub + '</div>' : '')
            + (p.stock_value != null && p.stock_qty > 1 ? '<div class="pd-price-sub">skladem za ' + kc(p.stock_value) + '</div>' : '')
            + '</div></div><div class="pd-grid">';

        // parametry
        h += card(p.kind === 'component' ? 'fa-microchip' : 'fa-sliders', '', 'Parametry',
            rowsHtml((p.params || []).map(function (x) { return [esc(x.label), esc(x.value)]; })));

        // sklad a prodej
        var origin = p.is_vykup ? ('Výkup' + (p.vykup_document_id ? ' · <a href="dokument.php?id=' + p.vykup_document_id + '">výkupní list</a>' : ''))
            : (p.source === 'crm' ? 'Naskladněno v CRM' : 'Import z původní appky');
        var stockRows = [
            ['Pobočka', esc(p.branch || '—')],
            ['Počet', '<span>' + p.stock_qty + ' ks</span>' + (p.reserved_qty > 0 ? ' <span class="pd-muted">(z toho ' + p.reserved_qty + ' rezervováno)</span>' : '')],
            ['Naskladněno', p.added_at ? esc(p.added_at) + (p.created_by ? ' <span class="pd-muted">· ' + esc(p.created_by) + '</span>' : '') : ''],
            ['Původ', origin],
            ['Poslední prodej', p.last_sold_at ? esc(p.last_sold_at) : ''],
            ['Poslední změna', p.updated_at ? esc(p.updated_at) : ''],
            ['Číslo kusu', '#' + p.id]
        ];
        if (p.loaned && p.loan) {
            stockRows.splice(2, 0, ['Zapůjčeno', (p.loan.customer_id ? '<a href="edit_customer.php?id=' + p.loan.customer_id + '">' + esc(p.loan.to || 'klient') + '</a>' : esc(p.loan.to || 'ano'))
                + (p.loan.at ? ' <span class="pd-muted">· od ' + esc(p.loan.at) + '</span>' : '')
                + (p.loan.note ? '<div class="pd-muted">' + esc(p.loan.note) + '</div>' : '')]);
        }
        if (p.moved_to_inventory_id) {
            stockRows.push(['Převedeno', '<a href="edit_inventory.php?id=' + p.moved_to_inventory_id + '">na sklad náhradních dílů</a>']);
        }
        h += card('fa-warehouse', 'c-green', 'Sklad a prodej', rowsHtml(stockRows));

        // PČR
        if (p.pcr && p.pcr.applicable) {
            h += card('fa-shield-halved', 'c-violet', 'Kontrola v databázi Policie ČR', '<div id="ppPcrBox">' + pcrCardInner(p.pcr, 0) + '</div>', true);
        }

        // popis pro e-shop (strojový souhrn parametrů se neopakuje — je v kartě Parametry)
        if (p.eshop_note) {
            h += card('fa-align-left', 'c-slate', 'Popis pro e-shop', '<div class="pd-text">' + esc(p.eshop_note) + '</div>', true);
        }

        // fotky
        var pics = [];
        if (p.studio) { pics.push(p.studio); }
        if (p.image && pics.indexOf(p.image) < 0) { pics.push(p.image); }
        (p.gallery || []).forEach(function (g) { if (pics.indexOf(g) < 0) { pics.push(g); } });
        if (pics.length > 1 || p.has_360) {
            h += card('fa-images', 'c-amber', 'Fotky a média',
                '<div class="pd-thumbs">' + pics.map(function (u) { return '<a href="' + esc(u) + '" data-fancybox="prodprev"><img src="' + esc(u) + '" alt="" loading="lazy"></a>'; }).join('') + '</div>'
                + '<div class="pd-muted mt-2">' + pics.length + ' ' + (pics.length === 1 ? 'fotka' : (pics.length >= 2 && pics.length <= 4 ? 'fotky' : 'fotek'))
                + (p.studio_inherited ? ' · studiová fotka zděděná z knihovny modelů' : '')
                + (p.has_360 ? ' · <i class="fas fa-rotate"></i> 360° prohlídka' : '') + '</div>', !(p.sales && p.sales.length));
        }

        // prodeje
        if (p.sales && p.sales.length) {
            h += card('fa-cash-register', 'c-green', 'Prodeje', '<ul class="pd-list">' + p.sales.map(function (s) {
                return '<li><span class="pd-list-main">' + esc(s.number) + (s.cancelled ? ' <span class="pd-chip is-bad">storno</span>' : '') + '</span>'
                    + '<span class="pd-list-side">' + s.qty + ' ks · ' + kc(s.price) + '</span>'
                    + '<span class="pd-list-sub">' + esc(s.at) + ' · ' + esc(s.pay) + (s.seller ? ' · ' + esc(s.seller) : '') + '</span></li>';
            }).join('') + '</ul>', !(pics.length > 1 || p.has_360));
        }

        // historie
        if (p.events && p.events.length) {
            h += card('fa-clock-rotate-left', 'c-slate', 'Co se s kusem dělo', '<ul class="pd-list">' + p.events.map(function (e) {
                return '<li><span class="pd-list-main">' + esc(e.label) + '</span><span class="pd-list-side">' + esc(e.at) + (e.by ? ' · ' + esc(e.by) : '') + '</span>'
                    + (e.summary ? '<span class="pd-list-sub">' + esc(e.summary) + '</span>' : '') + '</li>';
            }).join('') + '</ul>', true);
        }
        h += '</div></div>';
        body.innerHTML = h;
    }

    function load(id) {
        var seq = ++ppSeq;
        body.innerHTML = '<div class="text-center py-5 text-white-75"><i class="fas fa-circle-notch fa-spin me-2"></i>Načítám…</div>';
        fetch('api/product_detail.php?id=' + encodeURIComponent(id), {credentials: 'same-origin', cache: 'no-store'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (seq !== ppSeq) { return; }
                if (!d.success) { body.innerHTML = '<div class="alert alert-danger mb-0">' + esc(d.message || 'Chyba') + '</div>'; return; }
                render(d.product);
                modalEl._pcr = d.product.pcr;
            })
            .catch(function () { if (seq === ppSeq) { body.innerHTML = '<div class="alert alert-danger mb-0">Síťová chyba — zkus to znovu.</div>'; } });
    }

    $(document).on('click', '.prod-preview', function () {
        var id = this.dataset.id;
        if (!id || !modal) { return; }
        ppId = id;
        var editRowBtn = document.querySelector('.product-edit-btn[data-id="' + id + '"]');
        document.getElementById('ppEdit').style.display = editRowBtn ? '' : 'none';
        modal.show();
        load(id);
    });

    // ?open=ID (sken čárového kódu z cenovky, v4.9.10) → rovnou detail kusu
    (function () {
        var openId = String(+(new URLSearchParams(location.search).get('open') || 0) || '');
        if (!openId || !modal) { return; }
        ppId = openId;
        var editRowBtn = document.querySelector('.product-edit-btn[data-id="' + openId + '"]');
        document.getElementById('ppEdit').style.display = editRowBtn ? '' : 'none';
        modal.show();
        load(openId);
    }());

    // ruční kontrola PČR → nový řádek časové osy (kdy, kdo, jak dopadla)
    $(document).on('click', '#ppPcrBtn', function () {
        var btn = this, box = document.getElementById('ppPcrBox'), pcr = modalEl._pcr || {};
        var imeiEl = document.getElementById('ppPcrImei');
        var imei = imeiEl ? imeiEl.value.replace(/\D/g, '') : '';
        if (imeiEl && (imei.length < 14 || imei.length > 16)) { showAlert('Zadej platné IMEI (14–15 číslic).'); imeiEl.focus(); return; }
        var forId = ppId;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-circle-notch fa-spin me-1"></i>Kontroluji v databázi PČR…';
        var fd = new FormData();
        fd.append('action', 'pcr_check'); fd.append('id', forId); fd.append('csrf_token', CSRF);
        if (imei) { fd.append('imei', imei); }
        fetch('api/product_detail.php', {method: 'POST', body: fd, credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (forId !== ppId || !box) { return; }
                if (!d.success) {
                    btn.disabled = false; btn.innerHTML = '<i class="fas fa-rotate me-1"></i>Zkontrolovat teď';
                    showAlert(d.message || 'Kontrola se nepovedla.'); return;
                }
                pcr.history = d.history || [];
                modalEl._pcr = pcr;
                var newId = pcr.history.length ? pcr.history[pcr.history.length - 1].id : 0;
                box.innerHTML = pcrCardInner(pcr, newId);
                if (imeiEl && document.getElementById('ppPcrImei')) { document.getElementById('ppPcrImei').value = imei; }
                if (d.status === 'stolen') { showAlert('⚠️ POZOR — IMEI je v databázi Policie ČR vedené jako ODCIZENÉ. Kus neprodávej a informuj vedení.'); }
            })
            .catch(function () {
                btn.disabled = false; btn.innerHTML = '<i class="fas fa-rotate me-1"></i>Zkontrolovat teď';
                showAlert('Síťová chyba — kontrola neproběhla.');
            });
    });

    document.getElementById('ppEdit').addEventListener('click', function () {
        var btn = document.querySelector('.product-edit-btn[data-id="' + ppId + '"]');
        if (modal) { modal.hide(); }
        if (btn) { setTimeout(function () { btn.click(); }, 250); }
    });
    document.getElementById('ppLabel').addEventListener('click', function () {
        var btn = document.querySelector('.product-label-btn[data-id="' + ppId + '"]');
        if (btn) { if (modal) { modal.hide(); } setTimeout(function () { btn.click(); }, 250); }
    });
}());
</script>

<?php if ($isVykupTab && $canManageBranch): ?>
<!-- Výkup → prodej: prodejní cena + viditelnost na e-shopu -->
<div class="modal fade" id="vykupSaleModal" tabindex="-1" data-bs-focus="false">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fas fa-store me-2 text-success"></i>Zařadit do prodeje</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="vsProductId">
                <div class="alert alert-info border-0 mb-3">
                    <div class="small text-muted mb-1">Vykoupený kus</div>
                    <div class="fw-semibold" id="vsTitle"></div>
                </div>
                <label class="form-label">Prodejní cena</label>
                <div class="input-group mb-3">
                    <input type="number" id="vsPrice" class="form-control" min="1" step="1" placeholder="např. 4990">
                    <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                </div>
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="vsEshop" checked>
                    <label class="form-check-label" for="vsEshop">Rovnou zobrazit na e-shopu</label>
                </div>
                <div class="small text-white-50 mt-2">Kus se přesune ze záložky Výkupy do <b>Produktů</b>; fotky a popis mu případně doplníš tam.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Zavřít</button>
                <button type="button" class="btn btn-success" id="vsSave"><i class="fas fa-check me-1"></i>Zařadit do prodeje</button>
            </div>
        </div>
    </div>
</div>
<script>
// Výkupy → převody: na sklad dílů (dárce) / do prodeje
(function () {
    var saleModalEl = document.getElementById('vykupSaleModal');
    var saleModal = saleModalEl ? new bootstrap.Modal(saleModalEl) : null;

    function vykupPost(data, btn) {
        if (btn) { btn.disabled = true; }
        var fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        fd.append('csrf_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
        fetch('api/vykup_transfer.php', {method: 'POST', body: fd, credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.success) { showAlert(d.message); setTimeout(function () { location.reload(); }, 900); }
                else { if (btn) { btn.disabled = false; } showAlert(d.message || 'Nepovedlo se'); }
            })
            .catch(function () { if (btn) { btn.disabled = false; } showAlert('Síťová chyba.'); });
    }

    $(document).on('click', '.vykup-to-parts-btn', function () {
        var id = this.dataset.id, title = this.dataset.title || '', cost = this.dataset.cost, btn = this;
        showConfirm('Převést „' + title + '" na sklad náhradních dílů (dárce na díly)? Vznikne karta dílu'
            + (cost ? ' s nákupní cenou ' + cost + ' Kč' : '') + '; kus ve Výkupech zůstane provázaný s 0 ks.', function () {
            vykupPost({op: 'to_parts', product_id: id}, btn);
        });
    });

    $(document).on('click', '.vykup-to-sale-btn', function () {
        document.getElementById('vsProductId').value = this.dataset.id;
        document.getElementById('vsTitle').textContent = this.dataset.title || '';
        var pr = parseFloat(this.dataset.price || '0');
        document.getElementById('vsPrice').value = pr > 0 ? pr : '';
        document.getElementById('vsEshop').checked = true;
        if (saleModal) { saleModal.show(); }
        setTimeout(function () { document.getElementById('vsPrice').focus(); }, 350);
    });

    document.getElementById('vsSave').addEventListener('click', function () {
        var price = document.getElementById('vsPrice').value;
        if (!price || parseFloat(price) <= 0) { showAlert('Zadej prodejní cenu.'); return; }
        vykupPost({
            op: 'to_sale',
            product_id: document.getElementById('vsProductId').value,
            price: price,
            show_eshop: document.getElementById('vsEshop').checked ? 1 : 0
        }, this);
    });
}());
</script>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>

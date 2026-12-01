<?php
require_once 'includes/config.php';
require_once 'includes/functions.php';

require_once 'includes/scan_resolver.php';

ensureOrderCreatedByColumn();   // sloupec „kdo zakázku vytvořil" (levý sloupec seznamu)
ensureOrderDeviceBranchColumn(); // fyzické umístění zařízení (přesun mezi pobočkami)
ensureOrdersSourceColumn();     // source + legacy_code (migrace 7/2026) — hledání níže se na legacy_code ptá
ensureOrderDiagColumns();       // jen diagnostika × odhad opravy (v4.5.0)

require_once 'includes/header.php';
// Třídění pošty na pozadí (levná kontrola, běh max. 1× za ~3 min). Patří do
// api/notify_poll.php, jenže tam aktualizace na serveru zatím nesmí zapisovat.
require_once __DIR__ . '/posta/lib.php';
crmMailSortMaybeSchedule();

// ── Pagination ────────────────────────────────────────────────────────────────
$limit  = 13;
$page   = max(1, (int)($_GET['p'] ?? 1));
$offset = ($page - 1) * $limit;

// FIX #7: Whitelist filter values to prevent unexpected SQL behavior
$allowed_statuses = getAllowedOrderFilterStatuses();
$filter_status    = in_array($_GET['filter'] ?? '', $allowed_statuses, true) ? $_GET['filter'] : null;
// &group=1 = celá skupina stavu (dlaždice s počty); bez něj přesně zvolený stav (v4.1.3)
$filter_group_mode = $filter_status !== null && !empty($_GET['group']);

$orders       = [];
$total_orders = 0;

if (isset($pdo)) {
    try {
        $search = trim($_GET['search'] ?? '');

        $where_clauses = [];
        $sql_params    = []; // FIX #9: renamed from $params to avoid collision with pagination block

        addOrderBranchScope($where_clauses, $sql_params, 'o', true);
        $branch_filter = crmCanSeeAllOrders() ? (int)($_GET['branch_id'] ?? 0) : 0;
        if ($branch_filter > 0) {
            $where_clauses[] = 'o.branch_id = ?';
            $sql_params[] = $branch_filter;
        }

        // Filtr podle technika (?tech=<technician_id>)
        $tech_filter = (int)($_GET['tech'] ?? 0);
        if ($tech_filter > 0) {
            $where_clauses[] = 'o.technician_id = ?';
            $sql_params[] = $tech_filter;
        }

        // FIX #1: exact ID match also via PDO parameter
        if ($search !== '') {
            $term = "%$search%";
            if (is_numeric($search)) {
                $where_clauses[] = '(o.order_code LIKE ? OR o.legacy_code LIKE ? OR o.id LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone LIKE ? OR o.device_model LIKE ? OR o.problem_description LIKE ? OR o.serial_number LIKE ? OR o.serial_number_2 LIKE ? OR o.id = ?)';
                for ($i = 0; $i < 10; $i++) $sql_params[] = $term;
                $sql_params[] = (int)$search;
            } else {
                $where_clauses[] = '(o.order_code LIKE ? OR o.legacy_code LIKE ? OR o.id LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone LIKE ? OR o.device_model LIKE ? OR o.problem_description LIKE ? OR o.serial_number LIKE ? OR o.serial_number_2 LIKE ?)';
                for ($i = 0; $i < 10; $i++) $sql_params[] = $term;
            }
        }

        if ($filter_status) {
            // Dřív se vždy bralo celou skupinou a „Připraveno k převzetí" navíc přes 'done'
            // (= i Vydáno a Nevyzvednuto). Teď přesný stav (+ staré aliasy), skupina jen z dlaždic.
            $__filterList = getOrderStatusFilterList($filter_status, $filter_group_mode);
            $where_clauses[] = 'o.status IN (' . implode(',', array_map(static fn($st) => $pdo->quote($st), $__filterList)) . ')';
        }

        $where_sql = $where_clauses ? ' WHERE ' . implode(' AND ', $where_clauses) : '';

        // Rezervace z webu se zobrazují jako běžné zakázky (auto-vytvoření ve webhooku).
        // Pojistka: pokud některá konverze dřív selhala, potichu ji zopakovat tady.
        try {
            ensureWebBookingsSchema();
            $pendingWb = $pdo->query("SELECT id FROM web_bookings WHERE status = 'new' ORDER BY id ASC LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($pendingWb as $wbId) { crmCreateOrderFromWebBooking((int)$wbId); }
        } catch (Throwable $e) { /* jen pojistka */ }

        // Count
        $count_stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM orders o JOIN customers c ON o.customer_id = c.id' . $where_sql
        );
        $count_stmt->execute($sql_params);
        $total_orders = (int)$count_stmt->fetchColumn();

        // Fetch orders
        $search_id      = is_numeric($search) ? (int)$search : 0;
        $fetch_params   = $sql_params;

        // Řazení klikem na záhlaví (v4.6.0): klíč z ?sort= se přeloží přes tenhle bílý seznam,
        // směr dostane každá část výrazu. Bez sort/neznámý klíč = dosavadní pořadí (orderSortSql,
        // tj. přesná shoda ID první → kódy APF… → číslo kódu sestupně). Při aktivním řazení se
        // placeholder „o.id = ?" v ORDER BY nepoužije, proto se $search_id přidá jen bez řazení.
        $ordersSortAllowed = [
            'order_code'  => "CAST(NULLIF(REGEXP_REPLACE(COALESCE(o.order_code, ''), '[^0-9]', ''), '') AS UNSIGNED), o.id",
            'created'     => 'o.created_at, o.id',
            'client'      => 'c.last_name, c.first_name',
            'device'      => 'o.device_brand, o.device_model',
            'problem'     => 'o.problem_description',
            'status'      => 'o.status, o.updated_at',
            'technician'  => 't.name',
            'priority'    => "FIELD(COALESCE(o.priority, 'Normal'), 'Low', 'Normal', 'High')",
            'price'       => 'COALESCE(o.final_cost, o.estimated_cost)',
            'last_change' => '(SELECT MAX(l.changed_at) FROM order_status_log l WHERE l.order_id = o.id)',
        ];
        $sort = crmListSort($ordersSortAllowed, orderSortSql('o', 'o.id = ?'));
        if (!$sort['active']) { $fetch_params[] = $search_id; }

        $stmt = $pdo->prepare(
            'SELECT o.*, c.first_name, c.last_name, c.phone, c.email, t.name as tech_name,
                    (SELECT MAX(l.changed_at) FROM order_status_log l WHERE l.order_id = o.id) AS last_status_change,
                    (SELECT MAX(wb.appointment_at) FROM web_bookings wb WHERE wb.order_id = o.id) AS web_appointment_at
             FROM orders o
             JOIN customers c ON o.customer_id = c.id
             LEFT JOIN technicians t ON o.technician_id = t.id'
            . $where_sql
            . ' ORDER BY ' . $sort['sql'] . "
              LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute($fetch_params);
        $orders = $stmt->fetchAll();

        // FIX #4: Pre-load media flags in one query instead of N+1 in loop
        $has_media_ids = [];
        if (!empty($orders)) {
            $order_ids    = array_column($orders, 'id');
            $placeholders = implode(',', array_fill(0, count($order_ids), '?'));
            $m_stmt       = $pdo->prepare(
                "SELECT order_id FROM order_attachments WHERE order_id IN ($placeholders) GROUP BY order_id"
            );
            $m_stmt->execute($order_ids);
            $has_media_ids = array_flip($m_stmt->fetchAll(PDO::FETCH_COLUMN));
        }

    } catch (PDOException $e) {
        error_log('orders.php query error: ' . $e->getMessage());
    }
}

$total_pages = $total_orders > 0 ? (int)ceil($total_orders / $limit) : 1;
if (!isset($sort)) { $sort = crmListSort([], ''); }   // bez DB: záhlaví bez aktivního řazení
$order_templates_raw = trim((string)get_setting('order_templates', ''));
$order_templates = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $order_templates_raw))));

$order_note_templates_raw = trim((string)get_setting('order_note_templates', ''));
$order_note_templates = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $order_note_templates_raw))));

$sla_new_hours = (int)get_setting('sla_new_hours', 24);
$sla_progress_hours = (int)get_setting('sla_progress_hours', 72);
$now_ts = time();

// FIX #9 (stats): single query instead of 4 separate queries
$s_new = $s_pending = $s_progress = $s_ready = 0;
if (isset($pdo)) {
    try {
        $stats_where  = '';
        $stats_params = [];
        if (!crmCanSeeAllOrders()) {
            // stejná logika jako addOrderBranchScope: svoje přiřazené zakázky se počítají vždy
            $__stTid = (int)($_SESSION['tech_id'] ?? 0);
            if ($__stTid > 0) {
                $stats_where  = ' AND (branch_id = ? OR technician_id = ?)';
                $stats_params[] = getCurrentStaffBranchId();
                $stats_params[] = $__stTid;
            } else {
                $stats_where  = ' AND branch_id = ?';
                $stats_params[] = getCurrentStaffBranchId();
            }
        } elseif ((int)($_GET['branch_id'] ?? 0) > 0) {
            $stats_where = ' AND branch_id = ?';
            $stats_params[] = (int)$_GET['branch_id'];
        }
        // Migrace 7/2026: hlavní číslo = jen zakázky vzniklé v CRM (source <> 'legacy');
        // importované ze zakazkovylist.cz šedě v závorce za číslem (skryto při 0)
        $s = $pdo->prepare(
            "SELECT
                SUM(status IN (" . orderStatusSqlIn($pdo, 'new') . ") AND source <> 'legacy') as cnt_new,
                SUM(status IN (" . orderStatusSqlIn($pdo, 'pending_approval') . ") AND source <> 'legacy') as cnt_pending,
                SUM(status IN (" . orderStatusSqlIn($pdo, 'in_progress') . ") AND source <> 'legacy') as cnt_progress,
                SUM(status IN (" . orderStatusSqlIn($pdo, 'completed') . ") AND source <> 'legacy') as cnt_ready,
                SUM(status IN (" . orderStatusSqlIn($pdo, 'new') . ") AND source = 'legacy') as leg_new,
                SUM(status IN (" . orderStatusSqlIn($pdo, 'pending_approval') . ") AND source = 'legacy') as leg_pending,
                SUM(status IN (" . orderStatusSqlIn($pdo, 'in_progress') . ") AND source = 'legacy') as leg_progress,
                SUM(status IN (" . orderStatusSqlIn($pdo, 'completed') . ") AND source = 'legacy') as leg_ready
             FROM orders WHERE 1=1" . $stats_where
        );
        $s->execute($stats_params);
        $stats_row  = $s->fetch();
        $s_new      = (int)($stats_row['cnt_new'] ?? 0);
        $s_pending  = (int)($stats_row['cnt_pending'] ?? 0);
        $s_progress = (int)($stats_row['cnt_progress'] ?? 0);
        $s_ready    = (int)($stats_row['cnt_ready'] ?? 0);
        $s_new_leg      = (int)($stats_row['leg_new'] ?? 0);
        $s_pending_leg  = (int)($stats_row['leg_pending'] ?? 0);
        $s_progress_leg = (int)($stats_row['leg_progress'] ?? 0);
        $s_ready_leg    = (int)($stats_row['leg_ready'] ?? 0);
    } catch (PDOException $e) {
        error_log('orders.php stats error: ' . $e->getMessage());
    }
}
$s_new_leg = $s_new_leg ?? 0; $s_pending_leg = $s_pending_leg ?? 0;
$s_progress_leg = $s_progress_leg ?? 0; $s_ready_leg = $s_ready_leg ?? 0;

// Nepřidělené / Nedokončené (stejná čísla jako dlaždice na nástěnce):
// vedení = obě pobočky, řadoví zaměstnanci = jen svoje pobočka
$__uGlobal = crmCanSeeAllOrders();
$__uBranch = (int)getCurrentStaffBranchId();
$__uCond = (!$__uGlobal && $__uBranch > 0) ? " AND branch_id = " . $__uBranch : '';
$__uLabel = $__uGlobal ? 'Obě pobočky' : getBranchLabel($__uBranch);
$__uActive = orderStatusSqlIn($pdo, 'active');
try {
    $__uRow = $pdo->query("SELECT
            SUM((technician_id IS NULL OR technician_id = 0) AND source <> 'legacy') AS ua,
            SUM(source <> 'legacy') AS uf,
            SUM((technician_id IS NULL OR technician_id = 0) AND source = 'legacy') AS ua_leg,
            SUM(source = 'legacy') AS uf_leg
        FROM orders WHERE status IN ($__uActive)" . $__uCond)->fetch();
    $__unassigned = (int)($__uRow['ua'] ?? 0);
    $__unfinished = (int)($__uRow['uf'] ?? 0);
    $__unassigned_leg = (int)($__uRow['ua_leg'] ?? 0);
    $__unfinished_leg = (int)($__uRow['uf_leg'] ?? 0);
} catch (Throwable $e) { $__unassigned = $__unfinished = $__unassigned_leg = $__unfinished_leg = 0; }

// FIX #5: Load technicians once (used in both New Order and Quick Edit modals)
$techs_list = getActiveTechnicians(true);   // volny vyber technika — vsichni aktivni
$branches = getBranches();
$active_branch_filter = crmCanSeeAllOrders() ? (int)($_GET['branch_id'] ?? 0) : getCurrentStaffBranchId();
?>

<?php /* v4.7.9 rozložení + čitelnost seznamu zakázek (QA lupa 150/200 %, oba vzhledy).
   Dlaždice: mřížka podle SKUTEČNÉ šířky (container query) — lupa CRM zvětšuje přes zoom na <html>,
   media queries (col-xl-2) by pořád viděly 1440 px a 6 dlaždic by se vtěsnalo do 720 px.
   Tabulka: když se nevejde, roluje vodorovně uvnitř karty (třída .is-scroll z JS níž), ne celá stránka. */ ?>
<style>
.orders-stats { container-type: inline-size; container-name: ostats; }
.orders-stats-grid { display: grid; gap: 1rem; grid-template-columns: repeat(6, minmax(0, 1fr)); }
@container ostats (max-width: 1199px) { .orders-stats-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@container ostats (max-width: 699px)  { .orders-stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@container ostats (max-width: 439px)  { .orders-stats-grid { grid-template-columns: minmax(0, 1fr); } }
.orders-stat-col { min-width: 0; }
.orders-stat-col > a { display: block; height: 100%; }
.orders-stat-col > a > .card { height: 100%; }
.orders-stat-col .card > .d-flex > div { min-width: 0; }
.orders-stat-col .card h4, .orders-stat-col .card p { overflow-wrap: break-word; hyphens: auto; }
.card .orders-table-wrap.is-scroll { overflow-x: auto !important; -webkit-overflow-scrolling: touch; overscroll-behavior-x: contain; }
/* Než se sáhne po rolování, zkusí se tabulku zhustit (užší okraje buněk, zalomené záhlaví,
   kratší náhled popisu) — při 1366–1440 px bez lupy se tak vejde celá. */
.orders-table-wrap.is-compact .orders-center-table > thead > tr > th,
.orders-table-wrap.is-compact .orders-center-table > tbody > tr > td { padding-left: .55rem !important; padding-right: .55rem !important; }
.orders-table-wrap.is-compact .orders-center-table > thead > tr > th:first-child,
.orders-table-wrap.is-compact .orders-center-table > tbody > tr > td:first-child { padding-left: 1rem !important; }
.orders-table-wrap.is-compact .orders-center-table > thead > tr > th { white-space: normal !important; }
.orders-table-wrap.is-compact .orders-center-table > tbody > tr > td:nth-child(4) .text-truncate { max-width: 180px !important; }

/* Sekundární texty v barevných řádcích (telefon, e-mail, S/N, čas, technik, autor):
   dřív světlá šedá z tmavého vzhledu i ve světlém (S/N 1,3 : 1), čas s opacity .6 (2,7 : 1),
   v tmavém na sytém tónu řádku ~3,1 : 1 → jedna barva s ≥ 4,5 : 1 na všech tónech řádků. */
.orders-center-table { --ord-sec: rgba(238, 242, 250, .9); }
html[data-lg-theme="light"] .orders-center-table { --ord-sec: rgba(0, 0, 0, .7); }
.orders-table-wrap .orders-center-table tbody tr.order-row > td .text-white-75:not(i),
.orders-table-wrap .orders-center-table tbody tr.order-row > td .text-white-50:not(i),
.orders-table-wrap .orders-center-table tbody tr.order-row > td .crm-phone-text,
.orders-table-wrap .orders-center-table tbody tr.order-row > td .afx-datetime-t { color: var(--ord-sec) !important; opacity: 1 !important; }
html:not([data-lg-theme="light"]) .orders-table-wrap .orders-center-table .afx-branch-tag { color: var(--ord-sec) !important; }
html[data-lg-theme="light"] .orders-table-wrap .orders-center-table td .badge.bg-warning.text-dark { color: #8a3d00 !important; }
html[data-lg-theme="light"] .orders-center-table th.ts-th .ts-arrow { opacity: 1 !important; }
/* světlý vzhled: aktivní položka v menu filtrů (Stav / Technik / …) — globální modrá
   rgba(10,132,255,.92) s bílým textem jen 3,32 : 1 → #0a5fc2 (6,1 : 1, při najetí 4,9 : 1) */
html[data-lg-theme="light"] .orders-status-filter .crm-filter-dd-menu .dropdown-item.crm-filter-dd-item.active,
html[data-lg-theme="light"] .orders-status-filter .crm-filter-dd-menu .dropdown-item.crm-filter-dd-item:active { background: #0a5fc2 !important; color: #fff !important; }
/* světlý vzhled: odkazy v řádku (č. zakázky, telefon, e-mail) — globální #0A66CC měl na tónu
   řádku při najetí myší jen 4,1–4,4 : 1 → o stupeň tmavší modrá (≥ 5,2 : 1 na všech tónech) */
html[data-lg-theme="light"] .orders-table-wrap .orders-center-table tbody tr.order-row > td a:not(.btn):not(.dropdown-item):not(:hover) { color: #0055b8 !important; }
/* mobil/iPad (≤ 1080 px — tam se lupa CRM nepoužívá, media query je v pořádku): dotykové cíle ≥ 40 px */
/* mobil: řada filtrů byla vodorovně rolovací (z dob čipů) → overflow ořízl rozbalené menu Stav
   na jednu položku. Teď jsou to 3 rozbalovací tlačítka → zalomit, menu se ukáže celé. */
@media (max-width: 767.98px) {
  .d-flex.orders-status-filter { flex-wrap: wrap !important; overflow: visible !important; }
}
@media (max-width: 1080px) {
  .orders-status-filter .crm-filter-dd-toggle { min-height: 40px !important; }
  .orders-center-table .afx-row-actions .btn { min-height: 40px !important; min-width: 40px !important; }
  .orders-center-table td a.order-code-main,
  .orders-center-table td a.phone-qr-trigger,
  .orders-center-table td a[href^="mailto:"] { display: inline-flex !important; align-items: center; min-height: 40px; }
}
/* tmavý vzhled: barevné texty a ikony (značka, e-mail, foto, doprava, koš) na sytých tónech řádků
   (zelená Připraveno, žlutá, oranžová …) měly 2,6–4,4 : 1 → světlejší odstíny téže barvy */
html:not([data-lg-theme="light"]) .orders-table-wrap .orders-center-table tbody tr.order-row > td .text-info { color: #9edcff !important; }
html:not([data-lg-theme="light"]) .orders-table-wrap .orders-center-table tbody tr.order-row > td .text-primary { color: #a8d4ff !important; }
html:not([data-lg-theme="light"]) .orders-table-wrap .orders-center-table tbody tr.order-row > td .text-success { color: #8af0a8 !important; }
html:not([data-lg-theme="light"]) .orders-table-wrap .orders-center-table tbody tr.order-row > td .text-danger { color: #ffb0ba !important; }
html:not([data-lg-theme="light"]) .orders-table-wrap .orders-center-table tbody tr.order-row > td .badge.bg-warning.text-dark { color: #cfe6ff !important; }
html:not([data-lg-theme="light"]) .orders-table-wrap .orders-center-table tbody tr.order-row > td .btn-outline-danger:not(:hover) { color: #ffa3b1 !important; }
</style>
<div class="orders-stats mb-4"><div class="orders-stats-grid">
    <div class="orders-stat-col">
        <a href="?filter=<?php echo urlencode('Přijato'); ?>&group=1" class="text-decoration-none">
            <div class="card bg-primary bg-opacity-10 border-0 p-3 <?php echo isOrderStatusIn($filter_status, 'new') ? 'ring-2 ring-primary border-primary border-1 shadow-sm' : ''; ?>">
                <div class="d-flex align-items-center">
                    <i class="fas fa-clipboard-list text-primary fa-2x me-3"></i>
                    <div>
                        <h4 class="mb-0 text-white"><?php echo $s_new; ?><?php if ($s_new_leg > 0): ?> <span class="crm-stat-secondary">(<?php echo $s_new_leg; ?>)</span><?php endif; ?></h4>
                        <p class="text-white-75 mb-0 small"><?php echo __('new_orders'); ?></p>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <div class="orders-stat-col">
        <a href="?filter=<?php echo urlencode('Čeká na zákazníka'); ?>&group=1" class="text-decoration-none">
            <div class="card bg-info bg-opacity-10 border-0 p-3 <?php echo isOrderStatusIn($filter_status, 'pending_approval') ? 'ring-2 ring-info border-info border-1 shadow-sm' : ''; ?>">
                <div class="d-flex align-items-center">
                    <i class="fas fa-handshake text-info fa-2x me-3"></i>
                    <div>
                        <h4 class="mb-0 text-white"><?php echo $s_pending; ?><?php if ($s_pending_leg > 0): ?> <span class="crm-stat-secondary">(<?php echo $s_pending_leg; ?>)</span><?php endif; ?></h4>
                        <p class="text-white-75 mb-0 small"><?php echo __('pending_approval_orders'); ?></p>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <div class="orders-stat-col">
        <a href="?filter=<?php echo urlencode('V opravě'); ?>&group=1" class="text-decoration-none">
            <div class="card bg-warning bg-opacity-10 border-0 p-3 <?php echo isOrderStatusIn($filter_status, 'in_progress') ? 'ring-2 ring-warning border-warning border-1 shadow-sm' : ''; ?>">
                <div class="d-flex align-items-center">
                    <i class="fas fa-spinner text-warning fa-2x me-3"></i>
                    <div>
                        <h4 class="mb-0 text-white"><?php echo $s_progress; ?><?php if ($s_progress_leg > 0): ?> <span class="crm-stat-secondary">(<?php echo $s_progress_leg; ?>)</span><?php endif; ?></h4>
                        <p class="text-white-75 mb-0 small"><?php echo __('in_progress_orders'); ?></p>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <div class="orders-stat-col">
        <a href="?filter=<?php echo urlencode('Připraveno k převzetí'); ?>&group=1" class="text-decoration-none">
            <div class="card bg-success bg-opacity-10 border-0 p-3 <?php echo (isOrderStatusIn($filter_status, 'completed')) ? 'ring-2 ring-success border-success border-1 shadow-sm' : ''; ?>">
                <div class="d-flex align-items-center">
                    <i class="fas fa-check-double text-success fa-2x me-3"></i>
                    <div>
                        <h4 class="mb-0 text-white"><?php echo $s_ready; ?><?php if ($s_ready_leg > 0): ?> <span class="crm-stat-secondary">(<?php echo $s_ready_leg; ?>)</span><?php endif; ?></h4>
                        <p class="text-white-75 mb-0 small"><?php echo __('completed_orders'); ?></p>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <?php /* Nepřidělené + Nedokončené — stejná řada, stejný styl karet */ ?>
    <div class="orders-stat-col">
        <a href="orders.php" class="text-decoration-none" title="Aktivní zakázky bez technika — <?php echo e($__uLabel); ?>">
            <div class="card bg-danger bg-opacity-10 border-0 p-3">
                <div class="d-flex align-items-center">
                    <i class="fas fa-user-slash text-danger fa-2x me-3"></i>
                    <div>
                        <h4 class="mb-0 text-white"><?php echo $__unassigned; ?><?php if ($__unassigned_leg > 0): ?> <span class="crm-stat-secondary">(<?php echo $__unassigned_leg; ?>)</span><?php endif; ?></h4>
                        <p class="text-white-75 mb-0 small">Nepřidělené zakázky</p>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <div class="orders-stat-col">
        <a href="orders.php" class="text-decoration-none" title="Všechny rozpracované zakázky — <?php echo e($__uLabel); ?>">
            <div class="card border-0 p-3" style="background: rgba(191,90,242,.10);">
                <div class="d-flex align-items-center">
                    <i class="fas fa-list-check fa-2x me-3" style="color:#BF5AF2;"></i>
                    <div>
                        <h4 class="mb-0 text-white"><?php echo $__unfinished; ?><?php if ($__unfinished_leg > 0): ?> <span class="crm-stat-secondary">(<?php echo $__unfinished_leg; ?>)</span><?php endif; ?></h4>
                        <p class="text-white-75 mb-0 small">Nedokončené zakázky</p>
                    </div>
                </div>
            </div>
        </a>
    </div>
</div></div>

<?php /* v4.6.0 (přání majitele 27. 11. 2026): velký nadpis s POČTEM zakázek hned vedle,
         vpravo vysvětlivky ikon, které jsou na konci každého řádku. */ ?>
<div class="d-flex justify-content-between align-items-end flex-wrap gap-3 mb-4">
    <div>
        <div class="d-flex align-items-baseline gap-3 flex-wrap">
            <h1 class="mb-0 fw-bold" style="font-size:2.3rem;letter-spacing:-.02em;"><?php echo __('orders'); ?></h1>
            <span class="fw-bold text-info" style="font-size:2rem;letter-spacing:-.02em;" title="<?php echo $filter_status ? e(__('status')) . ': ' . e(getOrderStatusLabel($filter_status)) : e(__('all_orders')); ?>"><?php echo number_format((int)$total_orders, 0, ',', ' '); ?></span>
            <span class="text-white-75" style="font-size:1rem;"><?php echo $filter_status ? e(getOrderStatusLabel($filter_status)) : e(__('all_orders')); ?></span>
        </div>
        <?php if($filter_status): ?>
            <div class="mt-1">
                <a href="orders.php" class="text-danger small"><i class="fas fa-times me-1"></i><?php echo e(__('cancel')); ?> filtr</a>
            </div>
        <?php endif; ?>
        <?php /* Pobočkový filtr (admin/Boss/manažer) se přesunul do dropdownu „Pobočka" v řádku Filtrování. */ ?>
        <?php if (!crmCanSeeAllOrders()): ?>
            <div class="mt-1"><span class="badge bg-secondary"><i class="fas fa-store me-1"></i><?php echo e(getBranchLabel(getCurrentStaffBranchId())); ?></span></div>
        <?php endif; ?>
    </div>
    <div class="afx-icon-legend d-none d-lg-flex align-items-center flex-wrap gap-3 text-white-75 small" aria-label="Vysvětlivky ikon na konci řádku">
        <span class="text-white-50 text-uppercase" style="font-size:.68rem;letter-spacing:.06em;">Ikony v řádku</span>
        <span><i class="fas fa-bolt text-primary me-1"></i><?php echo __('quick_status'); ?></span>
        <span><i class="fas fa-print me-1"></i><?php echo __('print'); ?></span>
        <?php if (crmCanUseInvoices()): ?><span><i class="fas fa-file-invoice-dollar text-success me-1"></i><?php echo __('accounting'); ?></span><?php endif; ?>
        <?php if (crmCanDeleteOrders()): ?><span><i class="fas fa-trash text-danger me-1"></i><?php echo __('delete'); ?></span><?php endif; ?>
    </div>
</div>

<?php
// ── Filtr podle stavu (chips) — všechny aktuální stavy + „Vše" ──
$status_defs = getOrderStatusDefinitions();
$branch_qs   = ($active_branch_filter > 0 && crmCanSeeAllOrders()) ? '&branch_id=' . (int)$active_branch_filter : '';
$search_qs   = !empty($_GET['search']) ? '&search=' . urlencode($_GET['search']) : '';
$tech_qs     = $tech_filter > 0 ? '&tech=' . (int)$tech_filter : '';
$status_qs   = $filter_status ? '&filter=' . urlencode($filter_status) . ($filter_group_mode ? '&group=1' : '') : '';
$sort_qs     = ($sq = http_build_query(crmSortQueryParams($sort))) ? '&' . $sq : '';   // v4.6.0: řazení přežije změnu filtru
$__techs     = getActiveTechnicians(true);
?>
<?php /* Jedna řada: vlevo „Nová zakázka", vpravo filtry (prohozeno na přání 9.8.2026 —
         dřív filtry vlevo a tlačítko o řádek níž vpravo). */ ?>
<div class="d-flex flex-wrap gap-2 mb-3 align-items-center justify-content-between">
    <div class="d-flex gap-2 align-items-center">
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newOrderModal">
            <i class="fas fa-plus me-2"></i> <?php echo __('new_order'); ?>
        </button>
        <?php if(!empty($_GET['search'])): ?>
            <a href="orders.php" class="btn btn-outline-secondary"><?php echo __('cancel'); ?></a>
        <?php endif; ?>
    </div>
    <div class="orders-status-filter d-flex flex-wrap gap-2 align-items-center">
    <span class="text-white-75 fw-semibold me-1" style="font-size:13.5px;"><i class="fas fa-filter me-2"></i>Filtrování</span>
    <?php $__curBadge = ($filter_status && isset($status_defs[$filter_status])) ? $status_defs[$filter_status]['badge'] : ''; ?>
    <div class="dropdown">
        <button class="btn btn-sm dropdown-toggle crm-filter-dd-toggle<?php echo $__curBadge ? ' chip--' . e($__curBadge) : ''; ?>" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false">
            <?php if ($filter_status): ?><span class="chip-dot"></span><?php echo e(getOrderStatusLabel($filter_status)); ?><?php else: ?><i class="fas fa-layer-group"></i> Stav<?php endif; ?>
        </button>
        <ul class="dropdown-menu crm-filter-dd-menu shadow">
            <li>
                <a class="dropdown-item crm-filter-dd-item<?php echo $filter_status ? '' : ' active'; ?>" href="orders.php?<?php echo ltrim($branch_qs . $search_qs . $tech_qs . $sort_qs, '&'); ?>">
                    <i class="fas fa-layer-group"></i> <?php echo __('all_orders'); ?>
                </a>
            </li>
            <?php foreach ($status_defs as $st => $meta): if (!empty($meta['legacy'])) continue; ?>
            <li>
                <a class="dropdown-item crm-filter-dd-item chip--<?php echo e($meta['badge']); ?><?php echo ($filter_status === $st) ? ' active' : ''; ?>" href="orders.php?filter=<?php echo urlencode($st) . $branch_qs . $search_qs . $tech_qs . $sort_qs; ?>">
                    <span class="chip-dot"></span><?php echo e(getOrderStatusLabel($st)); ?>
                </a>
            </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php /* Filtr zaměstnanců — dropdown ve stylu „Stav" */ ?>
    <?php $__curTech = null; foreach ($__techs as $__t) { if ($tech_filter === (int)$__t['id']) { $__curTech = $__t; break; } } ?>
    <div class="dropdown">
        <button class="btn btn-sm dropdown-toggle crm-filter-dd-toggle" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 16 16" fill="currentColor" style="vertical-align:-2px;"><path d="M7 14s-1 0-1-1 1-4 5-4 5 3 5 4-1 1-1 1zm4-6a3 3 0 1 0 0-6 3 3 0 0 0 0 6m-5.784 6A2.24 2.24 0 0 1 5 13c0-1.355.68-2.75 1.936-3.72A6.3 6.3 0 0 0 5 9c-4 0-5 3-5 4s1 1 1 1z"/><path d="M4.5 8a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5"/></svg> <?php echo $__curTech ? e((string)$__curTech['name']) : 'Zaměstnanci'; ?>
        </button>
        <ul class="dropdown-menu crm-filter-dd-menu shadow">
            <li><a class="dropdown-item crm-filter-dd-item<?php echo $tech_filter === 0 ? ' active' : ''; ?>" href="orders.php?<?php echo ltrim($status_qs . $branch_qs . $search_qs . $sort_qs, '&'); ?>"><i class="fas fa-users"></i> Všichni zaměstnanci</a></li>
            <?php foreach ($__techs as $__t): ?>
            <li><a class="dropdown-item crm-filter-dd-item<?php echo $tech_filter === (int)$__t['id'] ? ' active' : ''; ?>" href="orders.php?tech=<?php echo (int)$__t['id'] . $status_qs . $branch_qs . $search_qs . $sort_qs; ?>"><i class="fas fa-user"></i> <?php echo e((string)$__t['name']); ?></a></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php /* Filtr poboček — dropdown „Pobočka" (jen admin/Boss; dřív chipy v hlavičce) */ ?>
    <?php if (crmCanSeeAllOrders() && !empty($branches)): ?>
    <div class="dropdown">
        <button class="btn btn-sm dropdown-toggle crm-filter-dd-toggle" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false">
            <i class="fas fa-store"></i> <?php echo $active_branch_filter > 0 ? e(getBranchLabel($active_branch_filter)) : 'Pobočka'; ?>
        </button>
        <ul class="dropdown-menu crm-filter-dd-menu shadow">
            <li><a class="dropdown-item crm-filter-dd-item<?php echo $active_branch_filter === 0 ? ' active' : ''; ?>" href="orders.php?<?php echo ltrim($status_qs . $search_qs . $tech_qs . $sort_qs, '&'); ?>"><i class="fas fa-layer-group"></i> <?php echo __('all_branches'); ?></a></li>
            <?php foreach ($branches as $branch): ?>
            <li><a class="dropdown-item crm-filter-dd-item<?php echo $active_branch_filter === (int)$branch['id'] ? ' active' : ''; ?>" href="orders.php?branch_id=<?php echo (int)$branch['id'] . $status_qs . $search_qs . $tech_qs . $sort_qs; ?>"><i class="fas fa-store"></i> <?php echo e($branch['name']); ?></a></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>
    </div>
</div>

<div class="card glass-card shadow-sm border-0">
    <div class="card-body p-0">
        <div class="table-responsive orders-table-wrap">
            <table class="table table-hover align-middle mb-0 orders-center-table"<?php echo crmSortTableAttrs($sort); ?>>
                <thead class="bg-transparent sticky-top" style="z-index: 10;">
                    <tr>
                        <?php /* v4.6.0: klik na záhlaví řadí celý seznam na serveru (klíče viz $ordersSortAllowed) */ ?>
                        <?php echo crmSortTh('order_code', __('order_no') . ' / ' . __('created'), 'class="ps-4"'); ?>
                        <?php echo crmSortTh('client', __('client')); ?>
                        <?php echo crmSortTh('device', __('device_model')); ?>
                        <?php echo crmSortTh('problem', __('problem')); ?>
                        <?php echo crmSortTh('status', __('status')); ?>
                        <?php echo crmSortTh('priority', __('priority'), 'class="col-priority"'); ?>
                        <?php echo crmSortTh('price', __('amount')); ?>
                        <th class="text-end pe-4"><?php echo __('action'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($orders)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-5 text-white-75">
                                <i class="fas fa-folder-open fa-3x mb-3 d-block opacity-25"></i>
                                <?php echo __('not_found'); ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($orders as $order): ?>
                        <?php
                            // FIX #4: use pre-loaded array instead of per-row query
                            $has_media   = isset($has_media_ids[$order['id']]);
                            $device_icon = getDeviceIcon($order['device_type']);
                            $client_phone = $order['phone'] ?? '';
                            $phone_clean  = normalizePhoneForTel($client_phone);
                        ?>
                        <?php [$staleCls, $staleTitle] = orderStaleRowAttrs($order); ?>
                        <?php $__isInternal = crmIsInternalCustomer($order['customer_id'] ?? 0); ?>
                        <?php // Importované zakázky (source='legacy') = šedý řádek bez stavové barvy; stav barevně jen v pilulce Stav
                              $__rowCls = (($order['source'] ?? 'crm') === 'legacy') ? 'order-row--legacy' : 'order-row--status-' . getOrderStatusBadgeToken($order['status']); ?>
                        <tr class="order-row <?php echo e($__rowCls); ?><?php echo $staleCls; ?><?php echo $__isInternal ? ' order-row--internal' : ''; ?>"<?php echo $staleTitle ? ' title="' . e($staleTitle) . '"' : ''; ?> data-order-url="view_order.php?id=<?php echo (int)$order['id']; ?>" style="cursor: pointer;">
                            <td class="ps-4">
                                <a href="view_order.php?id=<?php echo (int)$order['id']; ?>" class="order-code-main text-decoration-none"><?php echo e(orderDisplayCode($order)); ?></a>
                                <?php if($has_media): ?>
                                    <i class="fas fa-camera text-info ms-1" title="<?php echo __('media_files'); ?>"></i>
                                <?php endif; ?>
                                <?php if (($__legacyCode = trim((string)($order['legacy_code'] ?? ''))) !== ''): ?>
                                    <div class="order-code-prev">(<?php echo __('ord_prev_code'); ?> <?php echo e($__legacyCode); ?>)</div>
                                <?php endif; ?>
                                <div class="text-white-75" style="font-size:10.5px;line-height:1.3;white-space:nowrap;"><?php echo crmDateTime($order['created_at'], false); ?></div>
                                <?php if (trim((string)($order['created_by_name'] ?? '')) !== ''): ?>
                                    <div class="text-white-50" style="font-size:.72rem;" title="Zakázku vytvořil(a)"><i class="fas fa-user-pen me-1" style="font-size:.65rem;"></i><?php echo e($order['created_by_name']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($__isInternal): ?>
                                    <div><span class="afx-internal-chip" title="Interní zakázka — není pro veřejného klienta"><i class="fas fa-screwdriver-wrench"></i>Interní</span></div>
                                    <div class="small text-white-50 mt-1"><?php echo e($order['first_name'] . ' ' . $order['last_name']); ?></div>
                                <?php else: ?>
                                    <div><?php echo e($order['first_name'] . ' ' . $order['last_name']); ?></div>
                                <?php endif; ?>
                                <?php if($client_phone): ?>
                                    <?php if ($phone_clean !== ''): ?>
                                    <a class="phone-qr-trigger small text-white-75 text-decoration-none crm-phone-text"
                                       href="tel:<?php echo e($phone_clean); ?>"
                                       data-phone="<?php echo e($phone_clean); ?>"
                                       onclick="event.stopPropagation();">
                                        <i class="fas fa-phone me-1 text-success"></i><?php echo e($client_phone); ?>
                                    </a>
                                    <?php else: ?>
                                    <div class="small text-white-75 crm-phone-text">
                                        <i class="fas fa-phone me-1 text-success"></i><?php echo e($client_phone); ?>
                                    </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if (!empty($order['email'])): ?>
                                    <div><a class="small text-white-75 text-decoration-none" href="mailto:<?php echo e($order['email']); ?>" onclick="event.stopPropagation();">
                                        <i class="fas fa-envelope me-1 text-info"></i><?php echo e($order['email']); ?>
                                    </a></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="fw-medium text-primary"><?php echo $device_icon; ?> <?php echo htmlspecialchars($order['device_brand']); ?></div>
                                <div class="device-model-lg"><?php echo htmlspecialchars($order['device_model']); ?></div>
                                <?php if(!empty($order['serial_number'])): ?>
                                    <div class="small text-white-75"><i class="fas fa-barcode me-1"></i><?php echo __('sn1'); ?>: <?php echo htmlspecialchars($order['serial_number']); ?></div>
                                <?php endif; ?>
                                <?php if(!empty($order['serial_number_2'])): ?>
                                    <div class="small text-white-75"><i class="fas fa-barcode me-1"></i><?php echo __('sn2'); ?>: <?php echo htmlspecialchars($order['serial_number_2']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="text-truncate" style="max-width: 240px; font-size: 0.92rem; line-height: 1.35;" title="<?php echo htmlspecialchars($order['problem_description']); ?>">
                                    <?php echo htmlspecialchars($order['problem_description']); ?>
                                </div>
                            </td>
                            <td class="cell-status">
                                <?php echo getStatusBadge($order['status']); ?><?php echo crmDeviceLocationPill($order); ?><?php echo crmPrepaidPill($order); ?>
                                <?php if (!empty($order['web_appointment_at'])):
                                    $wbTs = strtotime((string)$order['web_appointment_at']);
                                    $wbToday = $wbTs && date('Y-m-d', $wbTs) === date('Y-m-d');
                                ?>
                                <div class="afx-booked-chip<?php echo $wbToday ? ' is-today' : ''; ?>" title="<?php echo e(__('web_booking_no')); ?>">
                                    <i class="far fa-calendar-check"></i>
                                    <b><?php echo $wbToday ? __('today') : date('j.n.', $wbTs); ?> <?php echo date('H:i', $wbTs); ?></b>
                                </div>
                                <?php endif; ?>
                                <?php if(!empty($order['shipping_method'])): ?>
                                    <div class="mt-1 small text-info"><i class="fas fa-truck me-1"></i><?php echo htmlspecialchars(crmTranslateWebServiceMethod((string)$order['shipping_method'])); ?></div>
                                <?php endif; ?>
                                <?php if(crmIsAdminLevel() && $order['extra_expenses'] > 0): ?>
                                    <div class="mt-1 small text-danger"><i class="fas fa-minus-circle me-1"></i><?php echo __('extra_expenses'); ?>: <?php echo e($order['extra_expenses']); ?></div>
                                <?php endif; ?>
                                <div class="small text-white-75 mt-1">
                                    <i class="far fa-clock me-1"></i><?php echo date('d.m.Y H:i', strtotime($order['updated_at'])); ?>
                                </div>
                                <?php if(!empty($order['tech_name'])): ?>
                                <div class="small text-white-75 mt-1">
                                    <i class="fas fa-user-cog me-1"></i><?php echo htmlspecialchars($order['tech_name']); ?>
                                </div>
                                <?php endif; ?>
                                <?php if (crmCanSeeAllOrders() && !empty($order['branch_id'])): ?>
                                <div class="small mt-1"><span class="badge bg-dark border border-secondary afx-branch-tag"><i class="fas fa-store me-1"></i><?php echo e(getBranchLabel((int)$order['branch_id'])); ?></span></div>
                                <?php endif; ?>
                            </td>
                            <td class="col-priority"><?php echo getOrderPriorityBadge($order['priority'] ?? 'Normal', (string)$order['status']); ?></td>
                            <td class="fw-bold text-white"><?php if (crmOrderPricePending($order)): ?><span class="badge bg-warning text-dark" title="Přijato jen na diagnostiku<?php echo (float)($order['diag_fee'] ?? 0) > 0 ? ' (' . e(formatMoney((float)$order['diag_fee'])) . ')' : ''; ?> — cena opravy ještě není stanovená">diagnostika</span><?php else: echo formatMoney($order['final_cost'] ?: $order['estimated_cost']); endif; ?></td>
                            <td class="text-end pe-4">
                                <?php
                                    // Od 1.6.1: rychlou změnu stavu smí provést KAŽDÝ zaměstnanec
                                    // (dřív jen vedoucí nebo přiřazený technik — u cizích/nepřiřazených
                                    // zakázek technici neměli v seznamu žádné rychlé ovládání).
                                    $can_quick = true;
                                ?>
                                <?php
                                    $can_cancel = !isOrderStatusIn($order['status'], 'cancelled') && !isOrderStatusIn($order['status'], 'collected');
                                    $show_quick = $can_quick && (
                                        !isOrderStatusIn($order['status'], 'terminal') || $can_cancel
                                    );
                                ?>
                                <?php // inline quick-status buttons removed; using dropdown only ?>
                                <div class="btn-group btn-group-sm shadow-sm afx-row-actions">
                                    <?php if ($show_quick): ?>
                                    <div class="dropdown">
                                        <button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" title="<?php echo __('quick_status'); ?>">
                                            <i class="fas fa-bolt text-primary"></i>
                                        </button>
                                        <ul class="dropdown-menu shadow dropdown-menu-end">
                                            <?php // Kontextový DALŠÍ krok podle aktuálního stavu ?>
                                            <?php if (isOrderStatusIn($order['status'], 'new')): ?>
                                                <li><a class="dropdown-item quick-status-btn" href="javascript:void(0)" data-id="<?php echo (int)$order['id']; ?>" data-status="V opravě"><i class="fas fa-play me-2 text-primary"></i><?php echo __('move_to_in_progress'); ?></a></li>
                                            <?php elseif (isOrderStatusIn($order['status'], 'pending_approval') || isOrderStatusIn($order['status'], 'waiting_parts') || isOrderStatusIn($order['status'], 'in_progress')): ?>
                                                <li><a class="dropdown-item quick-status-btn" href="javascript:void(0)" data-id="<?php echo (int)$order['id']; ?>" data-status="Připraveno k převzetí"><i class="fas fa-check me-2 text-success"></i><?php echo __('move_to_completed'); ?></a></li>
                                            <?php endif; ?>
                                            <?php // Přímý skok na „Vydáno" — kdykoli když zakázka ještě není vydaná/stornovaná
                                                  // (rychlé uzavření na recepci bez proklikávání mezikroků). ?>
                                            <?php if (!isOrderStatusIn($order['status'], 'collected') && !isOrderStatusIn($order['status'], 'cancelled')): ?>
                                                <li><a class="dropdown-item quick-status-btn" href="javascript:void(0)" data-id="<?php echo (int)$order['id']; ?>" data-status="Vydáno"><i class="fas fa-box me-2 text-info"></i><?php echo __('move_to_collected'); ?></a></li>
                                            <?php endif; ?>
                                            <?php if ($can_cancel): ?>
                                                <li><a class="dropdown-item quick-status-btn" href="javascript:void(0)" data-id="<?php echo (int)$order['id']; ?>" data-status="Stornováno"><i class="fas fa-ban me-2 text-danger"></i><?php echo __('cancel'); ?></a></li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                    <?php endif; ?>
                                    <div class="dropdown">
                                        <button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" title="<?php echo __('print'); ?>">
                                            <i class="fas fa-print"></i>
                                        </button>
                                        <ul class="dropdown-menu shadow dropdown-menu-end">
                                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="openUniversalPreview('print_order.php?id=<?php echo $order['id']; ?>', '<?php echo __('order_header'); ?> #<?php echo $order['id']; ?>')"><i class="fas fa-file-invoice me-2 text-primary"></i> <?php echo __('a4_invoice'); ?></a></li>
                                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="openUniversalPreview('print_workshop.php?id=<?php echo $order['id']; ?>', '<?php echo __('work_order'); ?> #<?php echo $order['id']; ?>')"><i class="fas fa-tools me-2 text-warning"></i> <?php echo __('work_order'); ?></a></li>
                                        </ul>
                                    </div>
                                    <?php /* Účtování: admin, Boss a pobočkový manažer (v3.70.0); mazání zůstává jen adminovi */ ?>
                                    <?php if (crmCanUseInvoices()): ?>
                                    <button type="button" class="btn btn-outline-secondary accounting-btn" data-id="<?php echo $order['id']; ?>" title="<?php echo __('accounting'); ?>">
                                        <i class="fas fa-file-invoice-dollar text-success"></i>
                                    </button>
                                    <?php endif; ?>
                                    <?php if (crmCanDeleteOrders()): ?>
                                    <button type="button" class="btn btn-outline-danger" onclick="event.stopPropagation(); deleteOrder(<?php echo (int)$order['id']; ?>);" title="<?php echo __('delete'); ?>">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<script>
// v4.7.9: tabulka širší než karta (lupa CRM 150–200 %, menší okno) → vodorovné rolování uvnitř karty.
// Jen když je potřeba: jinak zůstává overflow:visible, aby rozbalovací menu akcí nic neořezávalo.
(function () {
    var w = document.querySelector('.orders-table-wrap'), t = w && w.querySelector('table');
    if (!w || !t) return;
    var busy = false;
    function fit() {
        if (busy) return; busy = true;
        w.classList.remove('is-compact', 'is-scroll');
        if (t.offsetWidth > w.clientWidth + 1) {
            w.classList.add('is-compact');                                   // 1) zhustit
            if (t.offsetWidth > w.clientWidth + 1) w.classList.add('is-scroll');   // 2) až pak rolovat
        }
        busy = false;
    }
    fit();
    if (window.ResizeObserver) new ResizeObserver(fit).observe(w);
    window.addEventListener('resize', fit);
})();
// v4.7.9: menu filtru „Stav" má ~15 položek — při lupě 150–200 % bylo vyšší než okno a horní
// položky (Všechny zakázky, Přijato) utekly nad obraz. Výška max. 60 % okna (přepočteno na lupu
// CRM = zoom na <html>, vh by se zvětšilo s ní), zbytek roluje uvnitř menu.
document.querySelectorAll('.orders-status-filter [data-bs-toggle="dropdown"]').forEach(function (tg) {
    tg.addEventListener('show.bs.dropdown', function () {
        var m = tg.parentElement.querySelector('.dropdown-menu');
        if (!m) return;
        var z = parseFloat(document.documentElement.style.zoom) || 1;
        var r = tg.getBoundingClientRect(), ih = window.innerHeight;
        var room = Math.max(ih - r.bottom, r.top) - 12;                 // víc místa pod, nebo nad tlačítkem
        m.style.setProperty('max-height', Math.round(Math.max(180, Math.min(room, ih * 0.7)) / z) + 'px', 'important');
        m.style.setProperty('overflow-y', 'auto', 'important');
    });
});
</script>

<!-- Pagination -->
<?php if ($total_pages > 1): ?>
<nav class="mt-4">
    <ul class="pagination justify-content-center">
        <?php
        // FIX #9: renamed to $query_params to avoid confusion with SQL $sql_params
        $query_params = $_GET;
        unset($query_params['p']);
        $url_prefix = ($qs = http_build_query($query_params)) ? "&$qs" : '';
        ?>
        
        <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
            <a class="page-link border-0 shadow-sm rounded-circle mx-1" href="?p=<?php echo $page - 1 . $url_prefix; ?>">
                <i class="fas fa-chevron-left"></i>
            </a>
        </li>

        <?php 
        $start = max(1, $page - 2);
        $end = min($total_pages, $page + 2);
        
        if ($start > 1) {
            echo '<li class="page-item"><a class="page-link border-0 shadow-sm rounded-circle mx-1" href="?p=1'.$url_prefix.'">1</a></li>';
            if ($start > 2) echo '<li class="page-item disabled"><span class="page-link border-0 bg-transparent">...</span></li>';
        }

        for ($i = $start; $i <= $end; $i++): 
        ?>
            <li class="page-item <?php echo $page == $i ? 'active' : ''; ?>">
                <a class="page-link border-0 shadow-sm rounded-circle mx-1" href="?p=<?php echo $i . $url_prefix; ?>">
                    <?php echo $i; ?>
                </a>
            </li>
        <?php endfor; ?>

        <?php 
        if ($end < $total_pages) {
            if ($end < $total_pages - 1) echo '<li class="page-item disabled"><span class="page-link border-0 bg-transparent">...</span></li>';
            echo '<li class="page-item"><a class="page-link border-0 shadow-sm rounded-circle mx-1" href="?p='.$total_pages.$url_prefix.'">'.$total_pages.'</a></li>';
        }
        ?>

        <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
            <a class="page-link border-0 shadow-sm rounded-circle mx-1" href="?p=<?php echo $page + 1 . $url_prefix; ?>">
                <i class="fas fa-chevron-right"></i>
            </a>
        </li>
    </ul>
</nav>
<?php endif; ?>



<!-- QR Popover Container -->
<div class="qr-popover" id="phoneQrPopover">
    <div class="qr-phone-label" id="qrPhoneLabel"></div>
    <div id="qrContainer"></div>
    <a href="#" class="btn btn-sm btn-success qr-call-btn" id="qrCallBtn">
        <i class="fas fa-phone me-1"></i><?php echo __('call'); ?>
    </a>
</div>

<div class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index: 1080;">
    <div id="quickStatusToast" class="toast align-items-center text-bg-success border-0" role="alert" aria-live="assertive" aria-atomic="true">
        <div class="d-flex">
            <div class="toast-body" id="quickStatusToastBody"></div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
        </div>
    </div>
</div>

<script>
// Phone QR Popover using Google Charts API (no library needed)
document.addEventListener('DOMContentLoaded', function() {
    // Upozornění uložené před reloadem (chybějící díl, platba se nezapsala) —
    // stejný mechanismus jako v detailu zakázky, jinak by hláška zmizela.
    try {
        const __pn = sessionStorage.getItem('afx_payment_note');
        if (__pn) {
            const __pw = sessionStorage.getItem('afx_payment_warn') === '1';
            sessionStorage.removeItem('afx_payment_note');
            sessionStorage.removeItem('afx_payment_warn');
            if (window.showAlert) {
                showAlert((__pw ? '⚠️ ' : '') + __pn);
            }
        }
    } catch (e) {}

    const popover = document.getElementById('phoneQrPopover');
    const qrContainer = document.getElementById('qrContainer');
    const phoneLabel = document.getElementById('qrPhoneLabel');
    const callBtn = document.getElementById('qrCallBtn');
    let hideTimeout;

    document.querySelectorAll('.phone-qr-trigger').forEach(el => {
        el.addEventListener('mouseenter', function(e) {
            clearTimeout(hideTimeout);
            const phone = this.dataset.phone;
            if (!phone) return;

            // Generate QR code using QR Server API
            const qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=120x120&data=' + encodeURIComponent('tel:' + phone);
            qrContainer.innerHTML = '<img src="' + qrUrl + '" alt="QR" style="width:120px;height:120px;">';

            phoneLabel.textContent = phone;
            callBtn.href = 'tel:' + phone;

            // Position popover
            const rect = e.target.getBoundingClientRect();
            popover.style.left = (rect.right + 10) + 'px';
            popover.style.top = rect.top + 'px';
            popover.style.display = 'block';
        });

        el.addEventListener('mouseleave', function() {
            hideTimeout = setTimeout(() => {
                popover.style.display = 'none';
            }, 300);
        });
    });

    popover.addEventListener('mouseenter', function() {
        clearTimeout(hideTimeout);
    });

    popover.addEventListener('mouseleave', function() {
        popover.style.display = 'none';
    });
});
</script>

<!-- New Order Modal moved to includes/modals/new_order_modal.php and included via footer.php -->

<!-- Quick View & Edit Modal -->
<?php /* quickPaymentModal zrušen (v3.49.0): platba zakázek jde výhradně přes Pokladnu */ ?>

<!-- „Provedená oprava" je povinná před dokončením/výdejem — doplnění přímo z rychlých tlačítek -->
<div class="modal fade" id="repairSolutionQuickModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content glass-card border-warning border-2 text-white">
            <div class="modal-header bg-warning bg-opacity-10 border-bottom-0">
                <h5 class="modal-title"><i class="fas fa-screwdriver-wrench me-2 text-warning"></i><?php echo __('repair_solution'); ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="small text-white-75 mb-2"><?php echo __('repair_solution_required'); ?></div>
                <textarea id="repairSolutionQuickInput" class="form-control" rows="4" placeholder="<?php echo e(__('repair_solution_ph')); ?>"></textarea>
            </div>
            <div class="modal-footer border-top-0 justify-content-center">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                <button type="button" class="btn btn-warning px-4" id="repairSolutionQuickSaveBtn">
                    <i class="fas fa-check me-2"></i><?php echo __('confirm'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="quickOrderModal" tabindex="-1" data-bs-focus="false">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="quickOrderTitle"><?php echo __('order_header'); ?> #</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="quickOrderBody">
                <div class="text-center py-4">
                    <div class="spinner-border text-primary" role="status"></div>
                </div>
            </div>
            <div class="modal-footer d-flex justify-content-between">
                <div>
                    <?php if(hasPermission('admin_access')): ?>
                    <button type="button" class="btn btn-outline-danger me-2" id="deleteQuickOrderBtn"><?php echo __('delete'); ?></button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('close'); ?></button>
                </div>
                <div class="d-flex gap-2">
                    <div class="dropdown dropup">
                        <button class="btn btn-outline-info dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport">
                            <i class="fas fa-print me-2"></i> <?php echo __('print'); ?>
                        </button>
                        <ul class="dropdown-menu shadow dropdown-menu-end">
                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="openUniversalPreview('print_order.php?id=${o.id}', '<?php echo __('order_header'); ?> #' + o.id)"><i class="fas fa-file-invoice me-2 text-primary"></i> <?php echo __('a4_invoice'); ?></a></li>
                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="openUniversalPreview('print_workshop.php?id=${o.id}', '<?php echo __('work_order'); ?> #' + o.id)"><i class="fas fa-tools me-2 text-warning"></i> <?php echo __('work_order'); ?></a></li>
                        </ul>
                    </div>
                    <a href="#" id="fullViewBtn" class="btn btn-outline-primary"><?php echo __('open_full_view'); ?></a>
                    <button type="button" class="btn btn-primary" id="saveQuickOrderBtn"><?php echo __('save_changes'); ?></button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// FIX #3: escHTML prevents XSS when injecting data into innerHTML/template literals
function escHTML(str) {
    if (str === null || str === undefined) return '';
    const d = document.createElement('div');
    d.appendChild(document.createTextNode(String(str)));
    return d.innerHTML;
}

const canEditQuickTechnician = true;   // od 1.6.0: technika smi zmenit kazdy zamestnanec

$(document).ready(function() {
    $('.order-modal-trigger').on('click', function() {
        const id = $(this).data('id');
        $('#quickOrderTitle').text('<?php echo __('order_header'); ?> #' + id);
        $('#quickOrderModal').modal('show');
        $('#quickOrderBody').html('<div class="text-center py-4"><div class="spinner-border text-primary" role="status"></div></div>');
        $('#fullViewBtn').attr('href', 'view_order.php?id=' + id);
        $('#saveQuickOrderBtn').prop('disabled', true);

        $.get('api/get_order_details.php', {id: id}, function(res) {
            if (res && res.success) {
                const o = res.order;
                const attachments = res.attachments || [];
                
                let mediaHtml = '';
                if (attachments.length > 0) {
                    mediaHtml = '<div class="row g-2 mt-2">';
                    attachments.forEach(file => {
                        const isVideo = String(file.file_type || '').includes('video');
                        mediaHtml += `
                            <div class="col-3 col-md-2" id="media-item-${file.id}">
                                <div class="card h-100 shadow-sm border position-relative">
                                    ${file.can_delete ? `<button type="button" class="btn btn-danger btn-sm position-absolute top-0 end-0 p-1 line-height-1" style="z-index: 10; font-size: 0.6rem;" onclick="deleteMedia(${file.id})">
                                        <i class="fas fa-times"></i>
                                    </button>` : ''}
                                    <div class="ratio ratio-1x1 bg-dark bg-opacity-25 border-secondary overflow-hidden">
                                        ${isVideo ? 
                                            `<div class="w-100 h-100 d-flex align-items-center justify-content-center bg-dark"><i class="fas fa-video text-white"></i></div>` : 
                                            `<img src="${file.file_path}" class="w-100 h-100 object-fit-cover d-block" alt="Attachment">`
                                        }
                                    </div>
                                </div>
                            </div>`;
                    });
                    mediaHtml += '</div>';
                } else {
                    mediaHtml = '<div class="text-white-75 small mt-2"><?php echo __('no_media_files'); ?></div>';
                }

                let html = `
                    <form id="quickOrderForm" enctype="multipart/form-data">
                        <input type="hidden" name="order_id" value="${(+o.id) || 0}">
                        <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['csrf_token'] ?? ''); ?>">
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label text-white-75 small mb-1"><?php echo __('client_and_date'); ?></label>
                                <div class="fw-bold">${escHTML(o.first_name)} ${escHTML(o.last_name)}</div>
                                <div class="small text-primary"><i class="far fa-clock me-1"></i>${new Date(o.created_at).toLocaleString()}</div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label text-white-75 small mb-1"><?php echo __('device'); ?></label>
                                <div class="fw-bold">${escHTML(o.device_brand)} ${escHTML(o.device_model)}</div>
                                <div class="badge ${o.order_type == 'Warranty' ? 'bg-success' : 'bg-secondary'}">${o.order_type == 'Warranty' ? '<?php echo __('warranty'); ?>' : '<?php echo __('non_warranty'); ?>'}</div>
                                ${o.shipping_method ? `<div class="mt-1 small text-info"><i class="fas fa-truck me-1"></i>${escHTML(o.shipping_method)}</div>` : ''}
                                ${res.role == 'admin' && o.extra_expenses > 0 ? `<div class="mt-1 small text-danger"><i class="fas fa-minus-circle me-1"></i><?php echo __('extra_expenses'); ?>: ${escHTML(o.extra_expenses)}</div>` : ''}
                            </div>
                            <div class="col-md-4">
                                <label class="form-label text-white-75 small mb-1"><?php echo __('serial_numbers'); ?></label>
                                <div class="small"><?php echo __('sn1'); ?>: <strong>${escHTML(o.serial_number) || '---'}</strong></div>
                                <div class="small"><?php echo __('sn2'); ?>: <strong>${escHTML(o.serial_number_2) || '---'}</strong></div>
                            </div>
                            
                            <hr class="my-3">

                            <div class="col-12 col-sm-6 col-md-3">
                                <label class="form-label"><?php echo __('status'); ?></label>
                                <select name="status" class="form-select">
                                    <?php foreach (getOrderStatusOptions(true) as $statusValue => $statusLabel): ?>
                                    <option value="<?php echo e($statusValue); ?>" ${o.status==<?php echo json_encode($statusValue, JSON_UNESCAPED_UNICODE); ?> ? 'selected':''}><?php echo e($statusLabel); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12 col-sm-6 col-md-3">
                                <label class="form-label"><?php echo __('technician'); ?></label>
                                <select name="technician_id" class="form-select" ${!canEditQuickTechnician ? 'disabled' : ''}>
                                    <option value="">-- <?php echo __('edit'); ?> --</option>
                                    <?php
                                    // FIX #5: use pre-loaded $techs_list
                                    foreach ($techs_list as $t): ?>
                                        <option value="<?php echo (int)$t['id']; ?>"><?php echo e($t['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12 col-sm-6 col-md-3">
                                <label class="form-label"><?php echo __('price_estimated'); ?></label>
                                <div class="input-group">
                                    <input type="number" step="1" name="estimated_cost" class="form-control" value="${Math.round(o.estimated_cost || 0)}" ${Number(o.price_pending) === 1 ? 'disabled title="Přijato jen na diagnostiku — cenu stanov v detailu zakázky"' : ''}>
                                    <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                                </div>
                            </div>
                            <div class="col-12 col-sm-6 col-md-3">
                                <label class="form-label"><?php echo __('price_final'); ?></label>
                                <div class="input-group">
                                    <input type="number" step="1" name="final_cost" class="form-control" value="${Math.round(o.final_cost || o.estimated_cost || 0)}" ${Number(o.price_pending) === 1 ? 'disabled title="Přijato jen na diagnostiku — cenu stanov v detailu zakázky"' : ''}>
                                    <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                                </div>
                            </div>
                            <div class="col-md-12 ${res.role == 'admin' ? '' : 'd-none'}">
                                <label class="form-label"><?php echo __('extra_expenses_desc'); ?></label>
                                <div class="input-group">
                                    <input type="number" name="extra_expenses" class="form-control" step="1" value="${Math.round(o.extra_expenses || 0)}">
                                    <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><?php echo __('problem'); ?></label>
                                <textarea name="problem_description" class="form-control" rows="3"></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><?php echo __('notes'); ?></label>
                                <textarea name="technician_notes" class="form-control" rows="3"></textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label"><?php echo __('repair_solution'); ?></label>
                                <textarea name="repair_solution" class="form-control" rows="3" placeholder="<?php echo e(__('repair_solution_ph')); ?>"></textarea>
                            </div>

                            <div class="col-12 mt-3">
                                <label class="form-label"><?php echo __('media_files'); ?></label>
                                ${mediaHtml}
                            </div>
                            <div class="col-12">
                                <label class="form-label"><?php echo __('add_media_files'); ?></label>
                                <input type="file" name="files[]" class="form-control" multiple accept="image/*,video/*">
                                <div class="form-text"><?php echo __('upload_multiple_hint'); ?></div>
                            </div>
                        </div>
                    </form>
                `;
                $('#quickOrderBody').html(html);
                // FIX #3: Use .val() for textarea content to prevent XSS via innerHTML
                $('#quickOrderBody textarea[name="problem_description"]').val(o.problem_description || '');
                $('#quickOrderBody textarea[name="technician_notes"]').val(o.technician_notes || '');
                $('#quickOrderBody textarea[name="repair_solution"]').val(o.repair_solution || '');
                $('#quickOrderBody select[name="technician_id"]').val(o.technician_id);
                
                // Update print links in modal footer
                const footerLinks = $('#quickOrderModal .modal-footer .dropdown-item');
                footerLinks.eq(0).attr('onclick', `openUniversalPreview('print_order.php?id=${o.id}', '<?php echo __('order_header'); ?> #${o.id}')`);
                footerLinks.eq(1).attr('onclick', `openUniversalPreview('print_workshop.php?id=${o.id}', '<?php echo __('work_order'); ?> #${o.id}')`);

                $('#saveQuickOrderBtn').prop('disabled', false);
                
                // Set delete order button action
                $('#deleteQuickOrderBtn').off('click').on('click', function() {
                    deleteOrder(o.id);
                });
            } else {
                const message = (res && res.message) ? res.message : '<?php echo __('error'); ?>';
                $('#quickOrderBody').html('<div class="alert alert-danger">' + message + '</div>');
            }
        });
    });

    $('#saveQuickOrderBtn').off('click').on('click', function(e) {
        e.preventDefault();
        const form = $('#quickOrderForm');
        const formData = new FormData(form[0]);
        const btn = $(this);
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> <?php echo __('saving'); ?>...');
        
        $.ajax({
            url: 'api/update_order_full.php',
            type: 'POST',
            data: formData,
            dataType: 'json',
            processData: false,
            contentType: false,
            cache: false,
            success: function(res) {
                if (res.success) {
                    // upozornění ze serveru (chybějící díl apod.) ať se neztratí reloadem
                    if (res.message) {
                        try {
                            sessionStorage.setItem('afx_payment_note', res.message);
                            sessionStorage.setItem('afx_payment_warn', '1');
                        } catch (e) {}
                    }
                    // Hide modal first
                    const modalEl = document.getElementById('quickOrderModal');
                    const modalInstance = bootstrap.Modal.getInstance(modalEl);
                    if (modalInstance) modalInstance.hide();
                    
                    // Small delay before reload to ensure UI state is clean
                    setTimeout(() => {
                        window.location.reload();
                    }, 150);
                } else {
                    btn.prop('disabled', false).text('<?php echo __('save_changes'); ?>');
                    showAlert('<?php echo __('error'); ?>: ' + res.message);
                }
            },
            error: function(xhr, status, error) {
                btn.prop('disabled', false).text('<?php echo __('save_changes'); ?>');
                showAlert('<?php echo __('error'); ?>');
            }
        });
    });

    // (Helpers moved to main.js)

    $('.order-template-select').on('change', function() {
        const value = $(this).val();
        if (!value) return;
        const targetName = $(this).data('target');
        const $area = $(this).closest('form').find('textarea[name="' + targetName + '"]');
        if (!$area.length) return;
        const current = $area.val().trim();
        $area.val(current ? (current + "\n" + value) : value).trigger('input');
        $(this).val('');
    });

    function showQuickToast(message, type) {
        const toastEl = document.getElementById('quickStatusToast');
        const toastBody = document.getElementById('quickStatusToastBody');
        if (!toastEl || !toastBody) return showAlert(message);
        toastEl.classList.remove('text-bg-success', 'text-bg-danger');
        toastEl.classList.add(type === 'success' ? 'text-bg-success' : 'text-bg-danger');
        toastBody.textContent = message;
        const toast = new bootstrap.Toast(toastEl);
        toast.show();
    }

    function performQuickStatusUpdate(id, status, btn, repairSolution, paymentMethod) {
        const data = { order_id: id, status: status };
        if (repairSolution) { data.repair_solution = repairSolution; }
        if (paymentMethod) { data.payment_method = paymentMethod; }
        $.post('api/update_order_status.php', data, function(res) {
            if (res.success) {
                const warn = !!res.payment_warning;
                showQuickToast(res.payment_note ? res.payment_note : '<?php echo __('updated_success'); ?>', warn ? 'danger' : 'success');
                // varování si obsluha musí stihnout přečíst → reload až po dojetí toastu
                setTimeout(() => window.location.reload(), warn ? 5000 : (res.payment_note ? 1600 : 300));
            } else if (res.code === 'price_pending') {
                // v4.5.0: přijato jen na diagnostiku a cena není stanovená → stanovit v detailu zakázky
                if (btn) btn.prop('disabled', false);
                showConfirm(res.message + ' Otevřít zakázku?', function () { window.location.href = 'view_order.php?id=' + encodeURIComponent(id); });
            } else if (res.code === 'pickup_signature_required') {
                // v4.2.0: výdej bez podpisu klienta server odmítne → podepsat rovnou tady a dokončit
                showPickupSignQuick(id, status, btn, res, repairSolution, paymentMethod);
            } else if (res.code === 'repair_solution_required') {
                // Chybí „Provedená oprava" → doplnit rovnou v okně a přechod dokončit.
                // Zvolenou platbu MUSÍME protáhnout dál (přednostně tu, kterou vrátil
                // server), jinak se výdej dokončí bez ní — hotovost nedojde do pokladny
                // a faktura s QR se nevystaví, přitom obsluha vidí zelené „Aktualizováno".
                showRepairSolutionQuickModal(id, status, btn, res.payment_method || paymentMethod || '');
            } else {
                if (btn) btn.prop('disabled', false);
                showQuickToast(res.message || '<?php echo __('error'); ?>', 'danger');
            }
        }, 'json').fail(function() {
            if (btn) btn.prop('disabled', false);
            showQuickToast('<?php echo __('error'); ?>', 'danger');
        });
    }

    // Podpis klienta při převzetí přímo ze seznamu (celoobrazovkový pad); po uložení se
    // bleskové „Vydáno" pošle znovu. Tablet a výdej bez podpisu (vedení) nabízí detail zakázky.
    function showPickupSignQuick(id, status, btn, res, repairSolution, paymentMethod) {
        const who = [res.order_label, res.customer, res.device].filter(Boolean).join(' · ');
        afxSignaturePad({
            title: '<?php echo __('sign_pad_title_pickup'); ?>',
            subtitle: who,
            terms: '<?php echo __('sign_terms_pickup'); ?>',
            onSave: function (dataUrl) {
                const fd = new FormData();
                fd.append('order_id', id);
                fd.append('sig_type', 'vydej');
                fd.append('image', dataUrl);
                fd.append('csrf_token', '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>');
                fetch('api/save_signature.php', { method: 'POST', body: fd })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        if (j.ok) { performQuickStatusUpdate(id, status, btn, repairSolution, paymentMethod); }
                        else { if (btn) btn.prop('disabled', false); showQuickToast('Podpis se neuložil: ' + (j.error || 'chyba') + ' — zakázka zůstává nevydaná.', 'danger'); }
                    })
                    .catch(function () { if (btn) btn.prop('disabled', false); showQuickToast('Chyba spojení — podpis se neuložil.', 'danger'); });
            },
            onCancel: function () {
                if (btn) btn.prop('disabled', false);
                showQuickToast('Bez podpisu klienta při převzetí zakázku vydat nejde. Podpis na tabletu nabízí detail zakázky.', 'danger');
            }
        });
    }

    function showRepairSolutionQuickModal(id, status, btn, paymentMethod) {
        const m = $('#repairSolutionQuickModal');
        // text z předchozí zakázky se NESMÍ přenést do jiné (seznam se mezitím nereloaduje)
        $('#repairSolutionQuickInput').val('').removeClass('is-invalid');
        m.modal('show');
        setTimeout(function() { $('#repairSolutionQuickInput').trigger('focus'); }, 300);
        m.off('hidden.bs.modal').on('hidden.bs.modal', function() { if (btn) btn.prop('disabled', false); });
        $('#repairSolutionQuickInput').off('input').on('input', function() { $(this).removeClass('is-invalid'); });
        $('#repairSolutionQuickSaveBtn').off('click').on('click', function() {
            const val = ($('#repairSolutionQuickInput').val() || '').trim();
            if (!val) { $('#repairSolutionQuickInput').addClass('is-invalid').trigger('focus'); return; }
            // uložení: tlačítko nechat disabled (re-enable řeší chybová větev performQuickStatusUpdate);
            // hidden handler odvázat, jinak by tlačítko povolil během letícího POSTu (dvojklik = duplicitní request)
            m.off('hidden.bs.modal');
            m.modal('hide');
            performQuickStatusUpdate(id, status, btn, val, paymentMethod);
        });
    }

    $('.quick-status-btn').on('click', function() {
        const id = $(this).data('id');
        const status = $(this).data('status');
        if (!id || !status) return;
        const btn = $(this);
        btn.prop('disabled', true);

        if (status === 'Stornováno') {
            return showConfirm('<?php echo __('delete_confirm'); ?>', function() {
                performQuickStatusUpdate(id, status, btn);
            });
        }

        // Bleskové „Vydáno" jde rovnou — platba se od v3.49.0 zaznamenává VÝHRADNĚ
        // přes Pokladnu (zakázka se tam najde vyhledáváním; u nezaplaceného výdeje
        // API vrátí varování s pokynem, které toast obsluze ukáže).
        performQuickStatusUpdate(id, status, btn);
    });

    $(document).on('click', '.order-row', function(e) {
        if ($(e.target).closest('a, button, .btn, .dropdown, .dropdown-menu, .dropdown-item, .phone-qr-trigger, .quick-status-btn, .accounting-btn, input, select, textarea, label').length) {
            return;
        }
        const url = $(this).data('order-url');
        if (url) window.location.href = url;
    });

    $(document).on('keydown', '.order-row', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
            const url = $(this).data('order-url');
            if (url) {
                e.preventDefault();
                window.location.href = url;
            }
        }
    });

    // Inline New Customer: company/private toggle
    $('input[name="customer_type"]').on('change', function() {
        if ($(this).val() === 'company') {
            $('#inline_company_fields').removeClass('d-none');
            $('#inline_first_name').val('Firma');
            $('#inline_last_name').val('');
        } else {
            $('#inline_company_fields').addClass('d-none');
            $('#inline_first_name').val('');
            $('#inline_last_name').val('');
        }
    });

    // Inline New Customer: ARES fetch
    $('#inline_btn_fetch_ares').on('click', function() {
        const ico = $('#inline_ico_input').val().trim();
        if (!ico) return showAlert('<?php echo __('enter_ico'); ?>');
        
        const btn = $(this);
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');

        $.ajax({
            url: `https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/${ico}`,
            method: 'GET',
            dataType: 'json',
            success: function(data) {
                btn.prop('disabled', false).html('<i class="fas fa-search me-1"></i> <?php echo __('fetch_ares'); ?>');
                if (data && data.obchodniJmeno) {
                    $('#inline_ares_name').val(data.obchodniJmeno);
                    $('#inline_last_name').val(data.obchodniJmeno);
                    $('#inline_first_name').val('Firma');
                    
                    if (data.dic) {
                        $('#inline_ares_dic').val(data.dic);
                    }

                    if (data.sidlo) {
                        const s = data.sidlo;
                        const addr = `${s.nazevUlice || ''} ${s.cisloDomovni || ''}${s.cisloOrientacni ? '/' + s.cisloOrientacni : ''}, ${s.psc || ''} ${s.nazevObce || ''}`;
                        $('#inline_address').val(addr.trim());
                    }
                } else {
                    showAlert('<?php echo __('ares_data_not_found'); ?>');
                }
            },
            error: function() {
                btn.prop('disabled', false).html('<i class="fas fa-search me-1"></i> <?php echo __('fetch_ares'); ?>');
                showAlert('<?php echo __('ares_fetch_error'); ?>');
            }
        });
    });

    // Inline New Customer: AJAX submit and bind to New Order select
    // (namespace .saveCust NAHRADÍ globální handler z main.js — bez toho se
    // klient odesílal dvakrát a vznikali duplicitní klienti)
    $('#saveNewCustomerBtn').off('click.saveCust').on('click.saveCust', function() {
        const $panel = $('#newCustomerInlineForm');
        const firstName = $('#inline_first_name').val().trim();
        const lastName = $('#inline_last_name').val().trim();
        const phone = $('#inline_phone').val().trim();
        const email = ($('#inline_email').val() || '').trim();

        if (!firstName || !lastName || !phone || !email || email.indexOf('@') < 1) {
            showAlert('<?php echo __('fill_required_fields'); ?>');
            return;
        }
        
        const btn = $(this);
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> <?php echo __('saving'); ?>...');

        const formData = {
            first_name: firstName,
            last_name: lastName,
            phone: phone,
            email: $panel.find('input[name="inline_email"]').val() || '',
            address: $('#inline_address').val() || '',
            customer_type: $panel.find('input[name="customer_type"]:checked').val() || 'private',
            language: $('#inline_language').val() || 'cs',
            ico: $('#inline_ico_input').val() || '',
            company_name: $('#inline_ares_name').val() || '',
            dic: $('#inline_ares_dic').val() || '',
            csrf_token: $('input[name="csrf_token"]').first().val()
        };

        $.post('api/add_customer.php', formData, function(res) {
            btn.prop('disabled', false).html('<i class="fas fa-check me-2"></i><?php echo __('save'); ?>');
            if (res.success) {
                const id = res.id;
                const label = (lastName + ' ' + firstName).trim() + (phone ? ' (' + phone + ')' : '');
                const $select = $('.select2-customer');
                if ($select.length) {
                    const newOption = new Option(label, id, true, true);
                    $select.append(newOption).trigger('change');
                }
                // Reset inline form fields
                $('#inline_first_name, #inline_last_name, #inline_phone, #inline_ares_name, #inline_ares_dic, #inline_ico_input').val('');
                $panel.find('input[name="inline_email"]').val('');
                $('#inline_address').val('');
                $('#inline_company_fields').addClass('d-none');
                $panel.find('#inline_type_private').prop('checked', true);
                // Collapse the panel
                const collapseEl = document.getElementById('inlineNewCustomerPanel');
                const bsCollapse = bootstrap.Collapse.getInstance(collapseEl);
                if (bsCollapse) bsCollapse.hide();
            } else {
                showAlert(res.message || '<?php echo __('add_client_error'); ?>');
            }
        }, 'json').fail(function() {
            btn.prop('disabled', false).html('<i class="fas fa-check me-2"></i><?php echo __('save'); ?>');
            showAlert('<?php echo __('network_error_client'); ?>');
        });
    });

    // Accounting Modal Logic
    $('.accounting-btn').on('click', function() {
        const orderId = $(this).data('id');
        $('#invoiceModal').modal('show');
        $('#invoiceForm').trigger('reset');
        $('#invoiceOrderId').val(orderId);
        $('#dynamic-items-container').html(`
            <div class="row g-2 mb-2 item-row">
                <div class="col-8">
                    <input type="text" name="item_name[]" class="form-control form-control-sm" value="<?php echo __('repair_service'); ?> #${orderId}" required>
                </div>
                <div class="col-3">
                    <input type="number" name="item_price[]" class="form-control form-control-sm item-price" step="0.01" required>
                </div>
                <div class="col-1">
                    <button type="button" class="btn btn-sm btn-outline-primary add-item-btn"><i class="fas fa-plus"></i></button>
                </div>
            </div>
        `);
        
        $.get('api/get_invoice_data.php', {order_id: orderId}, function(res) {
            if (res.success) {
                // další volné číslo z řady (ne číslo zakázky — to rozbíjelo souvislou řadu, v4.1.1)
                $('#invoiceNumber').val(res.next_invoice_number || '');
                $('#variableSymbol').val(res.variable_symbol || res.next_invoice_number || '');
                $('#dateIssue').val(res.date_issue);
                $('#dateTax').val(res.date_tax);
                $('#dateDue').val(res.date_due);
                $('#totalAmount').val(res.total_amount);
                $('#invoiceCustomerName').text(res.order.company || (res.order.first_name + ' ' + res.order.last_name));
                
                // Show hints
                $('#orderProblemHint').text(res.order.problem_description);
                $('#orderNotesHint').text(res.order.technician_notes || '---');
                
                // Set initial price to total amount
                $('.item-price').val(res.total_amount);
            } else {
                showAlert(res.message);
                $('#invoiceModal').modal('hide');
            }
        });
    });

    // Dynamic items logic
    $(document).on('click', '.add-item-btn', function() {
        const newRow = `
            <div class="row g-2 mb-2 item-row">
                <div class="col-8">
                    <input type="text" name="item_name[]" class="form-control form-control-sm" placeholder="<?php echo __('invoice_item_placeholder'); ?>" required>
                </div>
                <div class="col-3">
                    <input type="number" name="item_price[]" class="form-control form-control-sm item-price" step="0.01" required>
                </div>
                <div class="col-1">
                    <button type="button" class="btn btn-sm btn-outline-danger remove-item-btn"><i class="fas fa-minus"></i></button>
                </div>
            </div>
        `;
        $('#dynamic-items-container').append(newRow);
    });

    $(document).on('click', '.remove-item-btn', function() {
        $(this).closest('.item-row').remove();
        calculateInvoiceTotal();
    });

    $(document).on('input', '.item-price', function() {
        calculateInvoiceTotal();
    });

    function calculateInvoiceTotal() {
        let total = 0;
        $('.item-price').each(function() {
            total += parseFloat($(this).val()) || 0;
        });
        $('#totalAmount').val(total.toFixed(2));
    }

    $('#saveInvoiceBtn').on('click', function() {
        const formData = $('#invoiceForm').serialize();
        $(this).prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');
        
        $.post('api/create_invoice.php', formData, function(res) {
            if (res.success) {
                window.open('print_invoice.php?id=' + res.id, '_blank');
                location.reload();
            } else {
                showAlert(res.message);
                $('#saveInvoiceBtn').prop('disabled', false).text('<?php echo __('create_invoice'); ?>');
            }
        });
    });
});
</script>

<!-- Invoice Modal -->
<div class="modal fade" id="invoiceModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="invoiceForm">
                <input type="hidden" name="order_id" id="invoiceOrderId">
                <div class="modal-header">
                    <h5 class="modal-title"><?php echo __('invoice'); ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row mb-3 border-bottom pb-2">
                        <div class="col-md-6">
                            <label class="form-label text-white-75 small"><?php echo __('client'); ?></label>
                            <div id="invoiceCustomerName" class="fw-bold"></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-white-75 small"><?php echo __('hint_problem_notes'); ?></label>
                            <div class="small text-danger" id="orderProblemHint"></div>
                            <div class="small text-white-75 italic" id="orderNotesHint"></div>
                        </div>
                    </div>
                    
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('invoice_number'); ?></label>
                            <input type="text" name="invoice_number" id="invoiceNumber" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('variable_symbol'); ?></label>
                            <input type="text" name="variable_symbol" id="variableSymbol" class="form-control">
                        </div>
                        
                        <div class="col-12 mt-3 mb-1">
                            <label class="form-label fw-bold"><?php echo __('invoice_items_label'); ?></label>
                            <div id="dynamic-items-container">
                                <!-- Dynamic rows here -->
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('date_issue'); ?></label>
                            <input type="date" name="date_issue" id="dateIssue" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('date_tax'); ?></label>
                            <input type="date" name="date_tax" id="dateTax" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('date_due'); ?></label>
                            <input type="date" name="date_due" id="dateDue" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('total_to_pay'); ?></label>
                            <div class="input-group">
                                <input type="number" name="total_amount" id="totalAmount" class="form-control" step="0.01" required>
                                <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="button" id="saveInvoiceBtn" class="btn btn-success"><?php echo __('create_invoice'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Language Selection for Reception Act Modal -->
<script>

function deleteMedia(id) {
    if (typeof showConfirm !== 'function') {
        if (confirm('<?php echo __('confirm_delete_file'); ?>')) {
            $.post('api/delete_media.php', {id: id}, function(res) {
                if (res.success) $('#media-item-' + id).fadeOut();
                else alert('<?php echo __('error'); ?>: ' + res.message);
            });
        }
        return;
    }
    showConfirm('<?php echo __('confirm_delete_file'); ?>', function() {
        $.post('api/delete_media.php', {id: id}, function(res) {
            if (res.success) {
                $('#media-item-' + id).fadeOut();
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });
}

function deleteOrder(id) {
    showConfirm('<?php echo __('confirm_delete_order_full'); ?>', function() {
        $.post('api/delete_order.php', {id: id}, function(res) {
            if (res.success) {
                showAlert('<?php echo __('order_deleted'); ?>');
                location.reload();
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });
}
</script>

<?php require_once 'includes/footer.php'; ?>

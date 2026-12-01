<?php
require_once 'includes/config.php';
require_once 'includes/functions.php';
require_once 'includes/header.php';

function complaintStatusUi(?string $status): array
{
    $s = mb_strtolower(trim((string)$status));

    if ($s === '') return ['row' => '', 'badge' => 'bg-secondary', 'label' => '—'];
    if (str_contains($s, 'přij') || str_contains($s, 'nova') || str_contains($s, 'nová')) return ['row' => 'table-primary', 'badge' => 'bg-primary', 'label' => $status];
    if (str_contains($s, 'řeš') || str_contains($s, 'oprav') || str_contains($s, 'proces')) return ['row' => 'table-warning', 'badge' => 'bg-warning text-dark', 'label' => $status];
    if (str_contains($s, 'ček') || str_contains($s, 'zákazn')) return ['row' => 'table-info', 'badge' => 'bg-info text-dark', 'label' => $status];
    if (str_contains($s, 'vyří') || str_contains($s, 'dokon') || str_contains($s, 'hotov')) return ['row' => 'table-success', 'badge' => 'bg-success', 'label' => $status];
    if (str_contains($s, 'zamít') || str_contains($s, 'storn') || str_contains($s, 'zruš')) return ['row' => 'table-danger', 'badge' => 'bg-danger', 'label' => $status];

    return ['row' => '', 'badge' => 'bg-secondary', 'label' => $status];
}

$hasClientCols = false;
$cc = [];
if (isset($pdo)) {
    ensureComplaintsClientColumns($pdo);
    ensureComplaintsWorkflowColumns($pdo);   // technik + řešení (v2.10.0)
    ensureComplaintsLegalColumns($pdo);      // zákonné náležitosti + backfill (v3.44.4)
    try {
        $cc = $pdo->query("SHOW COLUMNS FROM complaints")->fetchAll(PDO::FETCH_COLUMN);
        $hasClientCols = in_array('source', $cc, true) && in_array('staff_ack_at', $cc, true);
    } catch (Throwable $e) { $hasClientCols = false; }
}
// Nové klientské reklamace (bez reakce servisu) drž nahoře; po reakci se řadí klasicky.
$pinExpr = $hasClientCols ? "(c.source='client' AND c.staff_ack_at IS NULL) DESC, " : "";

// Řazení klikem na záhlaví (v4.6.0): klíč z ?sort= → SQL přes bílý seznam; připnuté klientské
// reklamace ({$pinExpr}) zůstávají nahoře i při řazení. Bez sort = dosavadní pořadí (číslo kódu sestupně).
$cmplSortAllowed = [
    'code'       => "CAST(SUBSTRING_INDEX(c.complaint_code, '-', -1) AS UNSIGNED), c.id",
    'received'   => 'c.created_at, c.id',
    'customer'   => 'cu.last_name, cu.first_name',
    'device'     => 'c.device',
    'order'      => 'c.order_code',
    'reason'     => 'c.complaint_reason',
    'deadline'   => 'c.created_at, c.id',          // lhůta = 30 dní od přijetí → stejné pořadí jako přijato
    'technician' => 't.name',
    'status'     => 'c.complaint_status',
];
if (in_array('requested_resolution', $cc, true)) { $cmplSortAllowed['request'] = 'c.requested_resolution'; }
$sort = crmListSort($cmplSortAllowed, "CAST(SUBSTRING_INDEX(c.complaint_code, '-', -1) AS UNSIGNED) DESC, c.id DESC");
$cmplOrderBy = " ORDER BY {$pinExpr}" . $sort['sql'];

$rows = [];
if (isset($pdo)) {
    try {
        $limit = 100;
        $page = isset($_GET['p']) && is_numeric($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
        $offset = ($page - 1) * $limit;
        $search = trim($_GET['search'] ?? '');

        // Pobočková izolace: reklamace patří pobočce SVÉ napojené zakázky. Ne-globální
        // divák (manažer/technik) vidí jen reklamace své pobočky + reklamace bez zakázky
        // (e-shopové APFARE bez order_id). Admin/Boss vidí vše (isBranchGlobalViewer).
        $cmplJoin = " LEFT JOIN orders o ON o.id = c.order_id";
        $cmplBranch = ''; $cmplBranchParams = [];
        if (!isBranchGlobalViewer()) {
            $cmplBranch = " AND (o.branch_id = ? OR c.order_id IS NULL OR c.order_id = 0)";
            $cmplBranchParams[] = getCurrentStaffBranchId();
        }

        if ($search !== '') {
            $term = "%$search%";
            $searchWhere = "(c.complaint_code LIKE ? OR c.device LIKE ? OR c.complaint_reason LIKE ? OR cu.first_name LIKE ? OR cu.last_name LIKE ? OR cu.phone LIKE ?)";
            $searchParams = [$term,$term,$term,$term,$term,$term];

            $count = $pdo->prepare("SELECT COUNT(*) FROM complaints c LEFT JOIN customers cu ON cu.id=c.customer_id" . $cmplJoin . " WHERE " . $searchWhere . $cmplBranch);
            $count->execute(array_merge($searchParams, $cmplBranchParams));
            $total = (int)$count->fetchColumn();

            $stmt = $pdo->prepare("SELECT c.*, cu.first_name, cu.last_name, t.name AS tech_name, o.problem_description AS ord_problem, o.repair_solution AS ord_solution FROM complaints c LEFT JOIN customers cu ON cu.id=c.customer_id LEFT JOIN technicians t ON t.id=c.technician_id" . $cmplJoin . " WHERE " . $searchWhere . $cmplBranch . $cmplOrderBy . " LIMIT $limit OFFSET $offset");
            $stmt->execute(array_merge($searchParams, $cmplBranchParams));
        } else {
            $whereBranch = $cmplBranch !== '' ? (' WHERE 1=1' . $cmplBranch) : '';
            $count = $pdo->prepare("SELECT COUNT(*) FROM complaints c" . $cmplJoin . $whereBranch);
            $count->execute($cmplBranchParams);
            $total = (int)$count->fetchColumn();

            $stmt = $pdo->prepare("SELECT c.*, cu.first_name, cu.last_name, t.name AS tech_name, o.problem_description AS ord_problem, o.repair_solution AS ord_solution FROM complaints c LEFT JOIN customers cu ON cu.id=c.customer_id LEFT JOIN technicians t ON t.id=c.technician_id" . $cmplJoin . $whereBranch . $cmplOrderBy . " LIMIT $limit OFFSET $offset");
            $stmt->execute($cmplBranchParams);
        }

        $rows = $stmt->fetchAll();
        $pages = max(1, (int)ceil($total / $limit));
    } catch (Throwable $e) {
        $pages = 1;
    }
}

// počty fotek k reklamacím (tabulka na starších instalacích nemusí existovat)
$complaint_photos = [];
if (!empty($rows) && isset($pdo)) {
    try {
        // Fotky žijí ve DVOU tabulkách: complaint_media (dnešní nahrávání) a
        // historická complaint_attachments — seznam dřív četl jen tu druhou, takže
        // u reklamací s fotkami ukazoval nulu.
        $ids = array_map('intval', array_column($rows, 'id'));
        $idList = implode(',', $ids);
        foreach (['complaint_media', 'complaint_attachments'] as $__ct) {
            try {
                // jen obrázky: PDF příloha dřív nafoukla počet „fotek" a proklik náhledu
                // otevřel PDF (MIN() řadí podle náhodného názvu souboru)
                $q = $pdo->query("SELECT complaint_id,
                        COUNT(CASE WHEN COALESCE(file_type,'') LIKE 'image/%' OR LOWER(file_path) REGEXP '\\.(jpg|jpeg|png|gif|webp)$' THEN 1 END) AS n,
                        MIN(CASE WHEN COALESCE(file_type,'') LIKE 'image/%' OR LOWER(file_path) REGEXP '\\.(jpg|jpeg|png|gif|webp)$' THEN file_path END) AS first_path
                                  FROM `$__ct` WHERE complaint_id IN ($idList) GROUP BY complaint_id");
                foreach ($q as $p) {
                    $cid = (int)$p['complaint_id'];
                    if (!isset($complaint_photos[$cid])) { $complaint_photos[$cid] = ['complaint_id' => $cid, 'n' => 0, 'first_path' => null]; }
                    $complaint_photos[$cid]['n'] += (int)$p['n'];
                    if (empty($complaint_photos[$cid]['first_path'])) { $complaint_photos[$cid]['first_path'] = $p['first_path']; }
                }
            } catch (Throwable $e) { /* tabulka nemusí existovat */ }
        }
    } catch (Throwable $e) { /* bez fotek */ }
}
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2><?php echo __('complaints_title'); ?></h2>
    <button class="btn fw-semibold afx-complaint-btn" data-bs-toggle="modal" data-bs-target="#newComplaintModal">
        <i class="fas fa-rotate-left me-1"></i> <?php echo __('new_complaint'); ?>
    </button>
</div>

<?php if (!empty($_GET['created'])): ?>
    <div class="alert alert-success"><i class="fas fa-check-circle me-2"></i><?php echo __('complaint'); ?> <strong><?php echo e($_GET['created']); ?></strong> <?php echo __('complaint_created_suffix'); ?></div>
<?php endif; ?>
<?php if (!empty($_GET['error'])): ?>
    <div class="alert alert-danger"><i class="fas fa-triangle-exclamation me-2"></i><?php echo e($_GET['error']); ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="GET" class="mb-3 d-flex gap-2">
            <?php foreach (crmSortQueryParams($sort) as $__sk => $__sv): /* v4.6.0: hledání nezahodí řazení */ ?>
                <input type="hidden" name="<?php echo e($__sk); ?>" value="<?php echo e($__sv); ?>">
            <?php endforeach; ?>
            <input type="text" class="form-control" name="search" placeholder="<?php echo e(__('search_complaints')); ?>" value="<?php echo e($_GET['search'] ?? ''); ?>">
            <button class="btn btn-primary" type="submit"><?php echo __('search'); ?></button>
            <?php if (!empty($_GET['search'])): ?><a class="btn btn-outline-secondary" href="reklamace.php">Reset</a><?php endif; ?>
        </form>

        <div class="table-responsive cmpl-table-wrap">
            <?php /* v4.3.0: tabulka se vejde na šířku stránky bez vodorovného posuvníku — menší písmo,
                     pevné procentní šířky sloupců, zalamování dlouhých hodnot, akce pod sebou (viz CSS dole) */ ?>
            <table class="table table-striped table-hover align-middle cmpl-table"<?php echo crmSortTableAttrs($sort); ?>>
                <thead>
                    <tr>
                        <?php /* v4.6.0: klik na záhlaví řadí celý seznam na serveru (klíče viz $cmplSortAllowed); 11 sloupců beze změny */ ?>
                        <?php echo crmSortTh('code', __('code_col')); ?>
                        <?php echo crmSortTh('received', 'Přijato', 'class="text-nowrap"'); ?>
                        <?php echo crmSortTh('customer', __('customer_col')); ?>
                        <?php echo crmSortTh('device', __('device')); ?>
                        <?php echo crmSortTh('order', 'Původní zakázka / oprava'); ?>
                        <?php echo crmSortTh('reason', __('complaint_reason_col')); ?>
                        <?php echo isset($cmplSortAllowed['request']) ? crmSortTh('request', 'Požadavek', 'class="text-nowrap"') : '<th class="text-nowrap">Požadavek</th>'; ?>
                        <?php echo crmSortTh('deadline', 'Lhůta (30 dní)', 'class="text-nowrap"'); ?>
                        <?php echo crmSortTh('technician', __('technician')); ?>
                        <?php echo crmSortTh('status', __('status_col')); ?>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php
                    $statusOptions = ['Přijato', 'V řešení', 'Čeká na zákazníka', 'Vyřízeno', 'Zamítnuto'];
                ?>
                <?php foreach ($rows as $r): ?>
                    <?php
                        $ui = complaintStatusUi($r['complaint_status'] ?? '');
                        $isNewClient = function_exists('complaintIsNewFromClient') && complaintIsNewFromClient($r);
                        $rowClass = trim(($ui['row'] ?? '') . ($isNewClient ? ' complaint-row--new-client' : ''));
                        $curStatus = (string)($r['complaint_status'] ?? '');
                        $opts = $statusOptions;
                        if ($curStatus !== '' && !in_array($curStatus, $opts, true)) { array_unshift($opts, $curStatus); }
                    ?>
                    <?php /* v4.3.8: celý řádek otevírá detail reklamace (odkazy, tlačítka a výběr stavu v řádku fungují dál po svém) */ ?>
                    <tr class="<?php echo e(trim($rowClass . ' cmpl-row')); ?>" data-cid="<?php echo (int)$r['id']; ?>"
                        data-href="view_complaint.php?id=<?php echo (int)$r['id']; ?>" tabindex="0" role="link"
                        aria-label="<?php echo e(__('cmpl_detail') . ' ' . (string)$r['complaint_code']); ?>">
                        <td>
                            <a class="fw-semibold text-decoration-none" href="view_complaint.php?id=<?php echo (int)$r['id']; ?>" title="<?php echo e(__('cmpl_detail')); ?>"><?php echo e($r['complaint_code']); ?></a>
                            <?php if ($isNewClient): ?>
                                <span class="badge bg-warning text-dark ms-1" title="<?php echo e(__('new_complaint_from_client')); ?>"><?php echo __('new_badge'); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($complaint_photos[(int)$r['id']])): $cp = $complaint_photos[(int)$r['id']]; ?>
                                <a href="<?php echo e($cp['first_path']); ?>" target="_blank" rel="noopener"
                                   class="badge bg-secondary text-decoration-none ms-1" title="<?php echo e(__('photo_documentation')); ?>">
                                    <i class="fas fa-camera"></i> <?php echo (int)$cp['n']; ?>
                                </a>
                            <?php endif; ?>
                        </td>
                        <?php /* Přijato: datum + kdo reklamaci převzal (zákonná evidence) */ ?>
                        <td class="text-nowrap small">
                            <?php echo !empty($r['created_at']) ? e(date('d.m.Y', strtotime((string)$r['created_at']))) : '—'; ?>
                            <div class="text-white-50"><?php echo !empty($r['received_by']) ? e((string)$r['received_by']) : (($r['source'] ?? '') === 'client' ? 'klientský portál' : '—'); ?></div>
                        </td>
                        <td class="small">
                            <?php echo e(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''))); ?>
                            <?php if (!empty($r['phone'])): ?><div class="text-white-50 text-nowrap"><?php echo e($r['phone']); ?></div><?php endif; ?>
                        </td>
                        <td class="small">
                            <?php echo e($r['device'] ?? ''); ?>
                            <?php if (!empty($r['serial_number'])): ?><div class="text-white-50 font-monospace" style="font-size:.72rem;"><?php echo e($r['serial_number']); ?></div><?php endif; ?>
                        </td>
                        <?php /* Původní zakázka: proklik + propsaná závada a provedená oprava */ ?>
                        <td class="small cmpl-order">
                            <?php if (($r['source'] ?? '') === 'client'): ?>
                                <span class="badge mb-1" style="background:#f97316;color:#fff">Klient</span>
                            <?php endif; ?>
                            <?php if (!empty($r['order_id'])): ?>
                                <a class="fw-semibold text-decoration-none" href="view_order.php?id=<?php echo (int)$r['order_id']; ?>" title="Otevřít zakázku">
                                    <i class="fas fa-arrow-up-right-from-square me-1" style="font-size:.65rem;"></i><?php echo e($r['order_code'] ?: ('#' . (int)$r['order_id'])); ?>
                                </a>
                                <?php if (!empty($r['ord_problem'])): ?>
                                    <div class="text-white-50" title="<?php echo e((string)$r['ord_problem']); ?>">Závada: <?php echo e(mb_strimwidth((string)$r['ord_problem'], 0, 90, '…')); ?></div>
                                <?php endif; ?>
                                <?php if (!empty($r['ord_solution'])): ?>
                                    <div class="text-white-50" title="<?php echo e((string)$r['ord_solution']); ?>">Oprava: <?php echo e(mb_strimwidth((string)$r['ord_solution'], 0, 90, '…')); ?></div>
                                <?php endif; ?>
                            <?php elseif (!empty($r['order_code'])): ?>
                                <a class="fw-semibold text-decoration-none" href="orders.php?search=<?php echo urlencode($r['order_code']); ?>" title="Vyhledat zakázku">
                                    <i class="fas fa-magnifying-glass me-1" style="font-size:.65rem;"></i><?php echo e($r['order_code']); ?>
                                </a>
                            <?php else: ?>
                                <span class="text-white-50">bez zakázky</span>
                            <?php endif; ?>
                        </td>
                        <td class="small cmpl-reason"><?php echo nl2br(e($r['complaint_reason'] ?? '')); ?></td>
                        <td class="small cmpl-req">
                            <?php echo !empty($r['requested_resolution']) ? '<span class="badge bg-secondary">' . e((string)$r['requested_resolution']) . '</span>' : '<span class="text-white-50">—</span>'; ?>
                            <?php if (!empty($r['purchase_date'])): ?><div class="text-white-50 mt-1">kou&shy;peno <?php echo e(date('d.m.Y', strtotime((string)$r['purchase_date']))); ?></div><?php endif; ?>
                        </td>
                        <?php
                            /* Lhůta: 30 dní od uplatnění. Vyřízené = zelené datum vyřízení;
                               běžící = do kdy (žlutě pod 7 dní, červeně po lhůtě). */
                            $isClosed = in_array(mb_strtolower((string)($r['complaint_status'] ?? '')), ['vyřízeno', 'zamítnuto'], true) || !empty($r['resolved_at']);
                            $dl = function_exists('complaintDeadline') ? complaintDeadline($r) : null;
                        ?>
                        <td class="small text-nowrap">
                            <?php if ($isClosed): ?>
                                <span class="text-success"><i class="fas fa-check me-1"></i><?php echo !empty($r['resolved_at']) ? e(date('d.m.Y', strtotime((string)$r['resolved_at']))) : 'vyřízeno'; ?></span>
                            <?php elseif ($dl): ?>
                                <?php $days = (int)floor(($dl->getTimestamp() - time()) / 86400); ?>
                                <?php if ($days < 0): ?>
                                    <span class="text-danger fw-bold" title="Zákonná lhůta 30 dnů uplynula"><i class="fas fa-triangle-exclamation me-1"></i>po lhůtě <?php echo abs($days); ?> d</span>
                                <?php elseif ($days <= 7): ?>
                                    <span class="text-warning fw-semibold">do <?php echo e($dl->format('d.m.')); ?> (<?php echo $days; ?> d)</span>
                                <?php else: ?>
                                    <span class="text-white-50">do <?php echo e($dl->format('d.m.')); ?> (<?php echo $days; ?> d)</span>
                                <?php endif; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td class="text-nowrap small"><?php echo !empty($r['tech_name']) ? e((string)$r['tech_name']) : '<span class="text-white-50">' . __('cmpl_unassigned') . '</span>'; ?></td>
                        <td class="cmpl-status">
                            <select class="form-select form-select-sm complaint-status-select" data-cid="<?php echo (int)$r['id']; ?>">
                                <?php foreach ($opts as $st): ?>
                                    <option value="<?php echo e($st); ?>" <?php echo $curStatus === $st ? 'selected' : ''; ?>><?php echo e($st === 'Čeká na zákazníka' ? __('status_waiting_customer') : $st); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td class="cmpl-actions">
                            <a class="btn btn-sm btn-outline-info" href="view_complaint.php?id=<?php echo (int)$r['id']; ?>" title="<?php echo e(__('cmpl_detail')); ?>">
                                <i class="fas fa-folder-open"></i>
                            </a>
                            <a class="btn btn-sm btn-outline-secondary" href="print_complaint.php?id=<?php echo (int)$r['id']; ?>" target="_blank" rel="noopener" title="Potvrzení o přijetí reklamace (protokol)">
                                <i class="fas fa-print"></i>
                            </a>
                            <a class="btn btn-sm btn-outline-success" href="print_complaint_result.php?id=<?php echo (int)$r['id']; ?>" target="_blank" rel="noopener" title="Potvrzení o vyřízení reklamace">
                                <i class="fas fa-file-circle-check"></i>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if (($pages ?? 1) > 1): ?>
            <nav><ul class="pagination mt-3">
                <?php for ($i=1; $i<=$pages; $i++): ?>
                    <li class="page-item <?php echo $i===($page ?? 1) ? 'active' : ''; ?>">
                        <?php // v4.6.0: stránkování nese i hledání a řazení
                              $__pq = http_build_query(array_merge(['p' => $i], !empty($_GET['search']) ? ['search' => (string)$_GET['search']] : [], crmSortQueryParams($sort))); ?>
                        <a class="page-link" href="?<?php echo e($__pq); ?>"><?php echo $i; ?></a>
                    </li>
                <?php endfor; ?>
            </ul></nav>
        <?php endif; ?>
    </div>
</div>

<style>
/* Tlačítko „Nová reklamace": bílá na #f97316 jen 2,8 : 1 → stejná oranžová jako tlačítko
   Reklamace v detailu zakázky (#c2410c 5,2 : 1, hover #9a3412). Třída je i v okně reklamace
   (includes/modals/new_complaint_modal.php); tady pro jistotu i přímo u stránky. */
.btn.afx-complaint-btn { background: #c2410c !important; border-color: #c2410c !important; color: #fff !important; }
.btn.afx-complaint-btn:hover, .btn.afx-complaint-btn:focus-visible, .btn.afx-complaint-btn:active { background: #9a3412 !important; border-color: #9a3412 !important; color: #fff !important; }
.btn.afx-complaint-btn i { color: inherit !important; }
@media (pointer: coarse), (max-width: 575.98px) { .btn.afx-complaint-btn { min-height: 40px !important; } }
@keyframes complaintNewPulse {
    0%, 100% { box-shadow: inset 4px 0 0 #f97316; }
    50%      { box-shadow: inset 4px 0 0 rgba(249,115,22,0.25); }
}
tr.complaint-row--new-client { animation: complaintNewPulse 2.2s ease-in-out infinite; }
tr.complaint-row--new-client:hover { animation-play-state: paused; }
@media (prefers-reduced-motion: reduce) {
    tr.complaint-row--new-client { animation: none; box-shadow: inset 4px 0 0 #f97316; }
}
/* ── Seznam reklamací bez vodorovného posuvníku (v4.3.0/4.3.1, požadavek majitele 3. 11. 2026) ──
   Dřív měly sloupce pevné min-width (220/240/170 px) a nic se nezalamovalo → 11 sloupců se
   nevešlo ani na 1 900 px. Teď: pevné rozložení s procenty, menší písmo, dlouhé hodnoty
   se zalomí, stavový select je malý a tři tlačítka akcí jsou pod sebou.
   POZOR: globální styl (fix-crm-v2.css) má u .table td, .badge i .form-select !important
   (13,5 px, nowrap, 14 px / 40 px) — proto tu musí být !important taky, jinak se odznak
   „Posouzení technikem" nezalomí a přeteče do sloupce lhůty (nález 3. 11. 2026). */
.cmpl-table { table-layout: fixed; width: 100%; }
/* Řádek = odkaz na detail reklamace (v4.3.8) */
.cmpl-table tr.cmpl-row { cursor: pointer; }
.cmpl-table tr.cmpl-row:hover > td { background-color: rgba(13,202,240,.07) !important; }
.cmpl-table tr.cmpl-row:focus-visible { outline: 2px solid #0dcaf0; outline-offset: -2px; }
.cmpl-table th, .cmpl-table td { padding: .45rem .4rem !important; overflow-wrap: anywhere; word-break: break-word; vertical-align: middle !important; }
.cmpl-table thead th { font-size: .64rem !important; letter-spacing: .04em; white-space: normal !important; }
/* Záhlaví se musí zalomit uvnitř buňky: globální `.table thead tr th { white-space: nowrap !important;
   padding: 10px 16px !important }` (fix-crm-v2.css, specificita 0,1,3) přebíjelo řádky výše (0,1,2)
   → „Původní zakázka / oprava" i šipka ⇅ přetékaly do sousedního sloupce (1024 px, 1440 px
   @150/200 %, telefon) a 32 px vodorovného paddingu dusilo úzké sloupce. Lámat jen mezi slovy. */
.cmpl-table.table thead tr th { white-space: normal !important; padding: .45rem .4rem !important;
    overflow-wrap: break-word; word-break: normal; hyphens: manual; }
/* šipka je <span> → globální `span { font-size: 18px !important }` z ní dělal 18px znak vedle
   10px textu; v záhlaví reklamací jen o kousek větší než text (barvu řeší crm-shell.css) */
.cmpl-table.table thead tr th.ts-th .ts-arrow { font-size: 1.2em !important; margin-left: 3px; }
.cmpl-table tbody td { font-size: .76rem !important; line-height: 1.3 !important; }
.cmpl-table td .small, .cmpl-table td.small, .cmpl-table td .text-white-50 { font-size: .72rem !important; }
.cmpl-table .text-nowrap { white-space: normal !important; }
.cmpl-table thead th:nth-child(1)  { width: 6.5%; }   /* kód */
.cmpl-table thead th:nth-child(2)  { width: 7.5%; }   /* přijato */
.cmpl-table thead th:nth-child(3)  { width: 10%; }    /* zákazník */
.cmpl-table thead th:nth-child(4)  { width: 10%; }    /* zařízení */
.cmpl-table thead th:nth-child(5)  { width: 14.5%; }  /* původní zakázka */
.cmpl-table thead th:nth-child(6)  { width: 14%; }    /* důvod */
.cmpl-table thead th:nth-child(7)  { width: 9%; }     /* požadavek */
.cmpl-table thead th:nth-child(8)  { width: 8.5%; }   /* lhůta */
.cmpl-table thead th:nth-child(9)  { width: 7.5%; }   /* technik */
.cmpl-table thead th:nth-child(10) { width: 8.5%; }   /* stav */
.cmpl-table thead th:nth-child(11) { width: 4%; }     /* akce */
/* datum, lhůta a jméno technika se lámou jen mezi slovy (nikdy uprostřed čísla) */
.cmpl-table td:nth-child(2), .cmpl-table td:nth-child(8), .cmpl-table td:nth-child(9) { overflow-wrap: normal; word-break: normal; }
/* lhůta: menší písmo, na jeden řádek */
.cmpl-table td:nth-child(8), .cmpl-table td:nth-child(8) span { font-size: .7rem !important; white-space: nowrap !important; }
/* odznaky (Požadavek, NOVÁ, Klient): dvouslovné hodnoty pod sebe, menší */
.cmpl-table .badge { white-space: normal !important; display: inline-block !important; max-width: 100%; text-align: left;
    overflow-wrap: normal; word-break: keep-all;   /* lámat jen mezi slovy („NOVÁ" nikdy na „NOV/Á") */
    font-size: .68rem !important; line-height: 1.25 !important; padding: 2px 6px !important; }
/* stav: malý select v užším sloupci */
.cmpl-table .cmpl-status .form-select { font-size: .7rem !important; min-height: 0 !important; height: auto !important;
    padding: 3px 1.2rem 3px 6px !important; background-position: right .3rem center !important; background-size: 10px 8px !important; }
.cmpl-table .cmpl-actions { padding-left: .15rem !important; padding-right: .15rem !important; }
.cmpl-table .cmpl-actions .btn { display: block; width: 100%; padding: .12rem .2rem !important; font-size: .7rem !important; line-height: 1.3 !important; margin: 0 0 3px; min-height: 0 !important; }
.cmpl-table .cmpl-actions .btn:last-child { margin-bottom: 0; }
/* dotyk / telefon: kompaktní tlačítka v řádku (35 × 19 px) a výběr stavu → dotykový cíl 40 px */
@media (max-width: 575.98px), (pointer: coarse) {
  .cmpl-table .cmpl-actions .btn { min-height: 40px !important; display: flex; align-items: center; justify-content: center; }
  .cmpl-table .cmpl-status .form-select { min-height: 40px !important; }
}
/* Pod 1000 px šířky tabulka posouvá vodorovně (mobil/tablet); na široké obrazovce se vejde celá
   a posuvník se neukáže. Rozhoduje skutečná šířka obalu (container query), ne šířka okna:
   s lupou CRM 150/200 % je okno pořád 1440 px, ale obal jen 870/634 px → sloupce měly
   16–30 px a slova v záhlaví se lámala po písmenech. Obal proto zůstává overflow-x: auto
   (dřív visible od 1100 px, což přetékání jen schovávalo). */
.cmpl-table-wrap { container-type: inline-size; }
@media (max-width: 1099px) { .cmpl-table { min-width: 1000px; } }
@container (max-width: 1099px) { .cmpl-table { min-width: 1000px; } }
</style>
<script>
/* Klik kamkoli do řádku otevře detail reklamace. Odkazy (zakázka, fotky, tisk), výběr stavu
   a tlačítka v řádku se chovají jako dřív. Ctrl/Cmd + klik nebo prostřední tlačítko otevře
   detail v nové záložce; označení textu myší řádek neotevře. */
(function(){
    var SKIP = 'a, button, select, input, textarea, label, option';
    function open(tr, newTab) {
        var href = tr.getAttribute('data-href');
        if (!href) { return; }
        if (newTab) { window.open(href, '_blank'); } else { window.location.href = href; }
    }
    document.querySelectorAll('tr.cmpl-row').forEach(function (tr) {
        tr.addEventListener('click', function (e) {
            if (e.target.closest(SKIP)) { return; }
            var sel = window.getSelection ? String(window.getSelection()) : '';
            if (sel.trim() !== '') { return; }
            open(tr, e.ctrlKey || e.metaKey || e.shiftKey);
        });
        tr.addEventListener('auxclick', function (e) {
            if (e.button === 1 && !e.target.closest(SKIP)) { e.preventDefault(); open(tr, true); }
        });
        tr.addEventListener('keydown', function (e) {
            if (e.target === tr && e.key === 'Enter') { e.preventDefault(); open(tr, e.ctrlKey || e.metaKey); }
        });
    });
})();
(function(){
    var CRM_CSRF = <?php echo json_encode(generateCsrfToken()); ?>;
    document.querySelectorAll('.complaint-status-select').forEach(function(sel){
        sel.addEventListener('change', function(){
            var el = this;
            var cid = el.getAttribute('data-cid');
            var status = el.value;
            el.disabled = true;
            var fd = new FormData();
            fd.append('csrf_token', CRM_CSRF);
            fd.append('id', cid);
            fd.append('status', status);
            fetch('api/update_complaint_status.php', { method:'POST', body: fd, credentials:'same-origin' })
                .then(function(r){ return r.json(); })
                .then(function(d){
                    el.disabled = false;
                    if (d.ok) {
                        var tr = el.closest('tr');
                        if (tr) tr.classList.remove('complaint-row--new-client');
                    } else {
                        alert('<?php echo __('complaint_status_change_failed'); ?>');
                    }
                })
                .catch(function(){ el.disabled = false; alert('<?php echo __('connection_error'); ?>'); });
        });
    });
})();
</script>

<?php require_once 'includes/footer.php'; ?>

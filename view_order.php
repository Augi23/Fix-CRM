<?php
require_once 'includes/config.php';
require_once 'includes/functions.php';

// Čárový kód / QR → otevři zakázku: ?scan=<číslo zakázky nebo id> se přeloží na konkrétní zakázku.
// (Musí proběhnout PŘED includes/header.php, který už posílá výstup.)
if (!isset($_GET['id']) && !isset($_GET['order_id']) && isset($_GET['scan'])) {
    $scanVal = trim((string)$_GET['scan']);
    if ($scanVal !== '') {
        $resolvedId = function_exists('resolveScannedOrderId') ? resolveScannedOrderId($pdo, $scanVal) : null;
        // není-li to zakázka, může to být čárový kód z cenovky kusu ze skladu (v4.9.10)
        $productUrl = !$resolvedId && function_exists('crmScannedProductUrl') ? crmScannedProductUrl($pdo, $scanVal) : null;
        if ($resolvedId) {
            header('Location: view_order.php?id=' . (int)$resolvedId);
        } elseif ($productUrl) {
            header('Location: ' . $productUrl);
        } else {
            header('Location: orders.php?search=' . urlencode($scanVal));
        }
        exit;
    }
}

require_once 'includes/header.php';
// Třídění pošty na pozadí (levná kontrola, běh max. 1× za ~3 min). Patří do
// api/notify_poll.php, jenže tam aktualizace na serveru zatím nesmí zapisovat.
require_once __DIR__ . '/posta/lib.php';
crmMailSortMaybeSchedule();

$id = $_GET['id'] ?? $_GET['order_id'] ?? null;
if (!$id) die(__('order_id_missing'));

ensureOrderDeviceBranchColumn(); // fyzické umístění zařízení (přesun mezi pobočkami)
ensureOrderRepairSolutionColumn(); // „Provedená oprava" (povinná před dokončením)
ensureOrderPaymentMethodColumn(); // hotově/kartou/převodem při výdeji
ensureOrderDiagColumns(); // jen diagnostika × odhad opravy (v4.5.0)
ensurePosTables(); // vazba hotovostní účtenky z kasy zpět na zakázku

$stmt = $pdo->prepare("SELECT o.*, c.first_name, c.last_name, c.phone, c.email, t.name as tech_name
                       FROM orders o 
                       JOIN customers c ON o.customer_id = c.id 
                       LEFT JOIN technicians t ON o.technician_id = t.id
                       WHERE o.id = ?");
$stmt->execute([$id]);
$order = $stmt->fetch();

if (!$order) die(__('order_not_found'));

// zapamatuj naposledy otevřenou zakázku (pro předvyplnění při objednávání dílu)
$_SESSION['last_order_id'] = (int)$order['id'];

// Branch access control: staff see only orders from their branch; managers/admins see all.
if (!canAccessOrderBranch($order)) {
    die(__('no_edit_permission'));
}

// Self-heal: zakázka bez kódu (nesmí se uživateli ukazovat interní #ID) → doplnit další v řadě.
if (trim((string)($order['order_code'] ?? '')) === '') {
    try {
        $healCode = generateNextOrderCode($pdo);
        if ($healCode !== null) {
            $pdo->prepare("UPDATE orders SET order_code = ? WHERE id = ?")->execute([$healCode, (int)$order['id']]);
            $order['order_code'] = $healCode;
        }
    } catch (Throwable $e) { /* nevadí, zobrazí se #id a doplní se příště */ }
}

// Od 1.6.1: technika u zakázky smí změnit KAŽDÝ zaměstnanec (dřív jen vedoucí).
// Definice musí být PŘED $can_handoff níže — dřív se používala nedefinovaná
// (PHP warning) a vedoucím se nezobrazovala tlačítka předání.
$can_change_technician = true;

// Předání mezi techniky: tlačítka vidí přiřazený technik (nebo vedoucí) u rozpracované zakázky
$__isOwnTech = !empty($_SESSION['tech_id']) && (int)$_SESSION['tech_id'] === (int)($order['technician_id'] ?? 0);
$can_handoff = !empty($order['technician_id'])
    && isOrderStatusIn((string)$order['status'], 'in_progress')
    && ($__isOwnTech || $can_change_technician);
$techTimes = crmGetOrderTechTimes((int)$order['id']);

// Klienta zakázky smí změnit každý s právy k zakázce; záměna skutečného klienta
// se v Historii výrazně označí „RUČNĚ ZMĚNĚN" (audit v update_order_full.php).
$__canEditCustomer = true;

// Podpisy klienta (příjem/výdej) — blok v pravém sloupci + tisk na zakázkovém listu
$orderSignatures = crmGetOrderSignatures((int)$order['id']);
$orderCashReceipt = ((string)($order['payment_method'] ?? '') === 'cash')
    ? crmOrderPosReceiptSale((int)$order['id'])
    : null;

// Vazba na rezervaci z webu (RepairPlugin) — číslo objednávky z webu se ukazuje pod kódem zakázky.
$webBookingRef = null;
try {
    $wbq = $pdo->prepare("SELECT wp_booking_id, appointment_at FROM web_bookings WHERE order_id = ? LIMIT 1");
    $wbq->execute([(int)$order['id']]);
    $webBookingRef = $wbq->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) { $webBookingRef = null; }

// Fetch parts linked to this order
$stmt = $pdo->prepare("SELECT oi.*, i.part_name FROM order_items oi JOIN inventory i ON oi.inventory_id = i.id WHERE oi.order_id = ?");
$stmt->execute([$id]);
$order_items = $stmt->fetchAll();

// Parts are loaded dynamically in the modal so technicians can search the full catalog.
$inventory = [];

// Klient se v editaci vybírá přes AJAX vyhledávání (api/search_customers.php).
// Do <select> předvyplníme JEN aktuálního zákazníka zakázky jako vybranou položku.
// DŘÍV se načítalo prvních 500 zákazníků (ORDER BY last_name LIMIT 500) — jenže
// když klient zakázky v tom seznamu nebyl (víc než 500 zákazníků / příjmení dál
// v abecedě), <select> neměl žádnou selected option a prohlížeč tiše vybral
// PRVNÍHO zákazníka v seznamu; uložení editace ho pak přepsalo. Odtud „přepsaní
// zákazníci jedním klientem". Načtením jen aktuálního klienta to nemůže nastat.
$stmt = $pdo->prepare("SELECT id, first_name, last_name, phone FROM customers WHERE id = ? LIMIT 1");
$stmt->execute([(int)$order['customer_id']]);
$customers_list = $stmt->fetchAll();

// Fetch active technicians for edit modal
$techs = getActiveTechnicians(true);   // vsichni aktivni technici (1.6.1)

$status = $order['status'] ?? getDefaultOrderStatus();
$next_status = null;
if (isOrderStatusIn($status, 'new') || isOrderStatusIn($status, 'pending_approval') || isOrderStatusIn($status, 'waiting_parts')) {
    $next_status = 'V opravě';
} elseif (isOrderStatusIn($status, 'in_progress')) {
    $next_status = 'Připraveno k převzetí';
} elseif (isOrderStatusIn($status, 'completed') || isOrderStatusIn($status, 'uncollected')) {
    $next_status = 'Vydáno';
} elseif ($status === 'Vydáno - čeká na platbu') {
    $next_status = 'Vydáno';
}
$next_label_map = [
    'V opravě' => __('move_to_in_progress'),
    'Připraveno k převzetí' => __('move_to_completed'),
    'Vydáno' => __('move_to_collected')
];
$next_label = $next_status ? ($next_label_map[$next_status] ?? __('next_step')) : '';
$show_shipping = isOrderStatusIn($status, 'done');
$show_invoice = crmCanUseInvoices()
    && isOrderStatusIn($status, 'done')
    && (($order['final_cost'] ?? 0) > 0 || ($order['estimated_cost'] ?? 0) > 0);
// $can_change_technician je definováno výše (od 1.6.1 = true pro všechny zaměstnance).
// Self-assign zvláštní režim už není potřeba — select technika je plně povolený všem.
$can_self_assign = false;
$ui_lang = crm_get_language();

// Fetch status log
$status_log = [];
try {
    ensureOrderStatusLogTable();
    $stmt = $pdo->prepare(
        "SELECT l.*, u.username, t.name AS tech_name, st.name AS status_tech_name
         FROM order_status_log l
         LEFT JOIN users u ON (l.changed_role = 'admin' AND u.id = l.changed_by)
         LEFT JOIN technicians t ON (l.changed_role <> 'admin' AND t.id = l.changed_by)
         LEFT JOIN technicians st ON st.id = l.technician_id
         WHERE l.order_id = ?
         ORDER BY l.changed_at DESC"
    );
    $stmt->execute([$id]);
    $status_log = $stmt->fetchAll();
} catch (Exception $e) {
    $status_log = [];
}

function localizedOrderStatusLabel(string $status): string {
    return getOrderStatusLabel($status);
}

// Reklamace navázané na tuhle zakázku (tlačítko „Reklamace" v hlavičce je zakládá
// s order_id) — obsluha je vidí rovnou u zakázky, klient u sebe v portálu.
$orderComplaints = [];
try {
    if (function_exists('ensureComplaintsClientColumns')) { ensureComplaintsClientColumns($pdo); }
    $__cq = $pdo->prepare("SELECT id, complaint_code, complaint_status, created_at FROM complaints WHERE order_id = ? ORDER BY id DESC LIMIT 10");
    $__cq->execute([$id]);
    $orderComplaints = $__cq->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) { $orderComplaints = []; }
// údaje pro předvyplnění modalu „Nová reklamace" (JS openComplaintForOrder v main.js)
$complaintPrefill = [
    'order_id' => (int)$order['id'],
    'order_code' => (string)orderDisplayCode($order),
    'customer_id' => (int)($order['customer_id'] ?? 0),
    'customer_label' => trim(trim((string)($order['first_name'] ?? '') . ' ' . (string)($order['last_name'] ?? ''))
        . ((string)($order['phone'] ?? '') !== '' ? ' (' . (string)$order['phone'] . ')' : '')),
    'device_type' => (string)($order['device_type'] ?? ''),
    'device_brand' => (string)($order['device_brand'] ?? ''),
    'device_model' => (string)($order['device_model'] ?? ''),
    'serial_number' => (string)($order['serial_number'] ?? ''),
    'note_prefix' => __('complaint_for_order_note'),
    // otevřené reklamace k zakázce → JS se před založením další zeptá (duplicity)
    'open_count' => count(array_filter($orderComplaints, static fn($c) => !in_array((string)($c['complaint_status'] ?? ''), ['Vyřízeno', 'Zamítnuto'], true))),
    'confirm_text' => __('order_complaint_exists_confirm'),
];

?>

<?php if (!empty($_GET['created'])): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 flex-wrap">
        <i class="fas fa-check-circle"></i>
        <span><?php echo __('complaint'); ?> <strong><?php echo e((string)$_GET['created']); ?></strong> <?php echo __('order_complaint_created_suffix'); ?></span>
        <?php if (!empty($_GET['created_id'])): ?>
            <a class="btn btn-sm btn-outline-success ms-auto" href="view_complaint.php?id=<?php echo (int)$_GET['created_id']; ?>"><i class="fas fa-rotate-left me-1"></i><?php echo __('open_complaint'); ?></a>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php if (!empty($_GET['error'])): ?>
    <div class="alert alert-danger"><i class="fas fa-triangle-exclamation me-2"></i><?php echo e((string)$_GET['error']); ?></div>
<?php endif; ?>

<div class="row vo-detail">
    <div class="col-md-8">
        <div class="card glass-card border-0 mb-4">
            <div class="card-header bg-transparent border-bottom-0 d-flex justify-content-between align-items-start flex-wrap gap-3 py-3">
                <div class="d-flex align-items-start gap-3 ord-head-main">
                    <?php 
                        $back_url = $_GET['return'] ?? "javascript:history.back()";
                    ?>
                    <a href="<?php echo $back_url; ?>" class="btn btn-outline-secondary btn-sm mt-1" title="<?php echo __('back'); ?>">
                        <i class="fas fa-arrow-left"></i>
                    </a>
                    <div>
                        <?php /* Číslo zakázky velkým písmem (v3.95.1) — klepnutím se zkopíruje */ ?>
                        <div class="ord-head-code" role="button" tabindex="0" title="<?php echo __('order'); ?> — klepnutím zkopíruješ číslo"
                             onclick="(function(el){var t=el.dataset.code;(navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){el.classList.add('copied');setTimeout(function(){el.classList.remove('copied');},1200);}).catch(function(){});})(this)"
                             data-code="<?php echo e(orderDisplayCode($order)); ?>"><?php echo e(orderDisplayCode($order)); ?><i class="fas fa-check ord-head-copied"></i></div>
                        <span class="ord-head-status"><?php echo getStatusBadge($order['status']); ?><?php echo crmDeviceLocationPill($order); ?><?php echo crmPrepaidPill($order); ?></span>
                        <div class="ord-head-sub">
                            <?php echo htmlspecialchars($order['device_model']); ?>
                            <span class="ord-head-date">· <?php echo __('created'); ?>: <?php echo date('d.m.Y H:i', strtotime($order['created_at'])); ?></span>
                        </div>
                        <?php if (($__legacyCode = trim((string)($order['legacy_code'] ?? ''))) !== ''): ?>
                            <div class="mt-1" style="font-size:.9rem; color:rgba(255,255,255,.72);"><i class="fas fa-clock-rotate-left me-1" style="font-size:.8rem;"></i>(<?php echo __('ord_prev_code'); ?> <?php echo e($__legacyCode); ?>)</div>
                        <?php endif; ?>
                        <?php /* Interní oprava skladového kusu (tlačítko Reklamace ve Skladu, v3.96.0) */ ?>
                        <?php if ((int)($order['stock_product_id'] ?? 0) > 0):
                            $__sp = null;
                            try { $__spq = $pdo->prepare("SELECT id, title, product_code, branch_id FROM products WHERE id = ?"); $__spq->execute([(int)$order['stock_product_id']]); $__sp = $__spq->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Throwable $e) {}
                            $__spOpen = !isOrderStatusIn((string)$order['status'], 'terminal'); ?>
                        <div class="small mt-1" style="color:#ffb340;">
                            <i class="fas fa-warehouse me-1"></i>Skladový kus:
                            <?php if ($__sp): ?>
                                <a style="color:#ffb340;" class="fw-semibold" href="products.php?avail=&branch=<?php echo (int)$__sp['branch_id']; ?>&search=<?php echo rawurlencode((string)($__sp['product_code'] ?: $__sp['title'])); ?>"><?php echo e((string)$__sp['title']); ?></a>
                            <?php else: ?>#<?php echo (int)$order['stock_product_id']; ?> (už není ve skladu)<?php endif; ?>
                            <span class="text-white-75">· <?php echo $__spOpen ? 'do dokončení opravy stažen z prodeje' : 'oprava hotová, kus je zpět v prodeji'; ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if ($orderComplaints): ?>
                        <div class="small mt-1" style="color:#fdba74;">
                            <i class="fas fa-rotate-left me-1"></i><?php echo __('order_complaints_line'); ?>:
                            <?php foreach ($orderComplaints as $__i => $__c): ?>
                                <?php if ($__i > 0) echo ' · '; ?>
                                <a class="fw-semibold" style="color:#fdba74;" href="view_complaint.php?id=<?php echo (int)$__c['id']; ?>"><?php echo e((string)$__c['complaint_code']); ?></a>
                                <span class="text-white-75">(<?php echo e((string)($__c['complaint_status'] ?: '—')); ?>)</span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($webBookingRef['wp_booking_id'])): ?>
                        <div class="small mt-1" style="color:#5fd2ff;">
                            <i class="fas fa-globe me-1"></i><?php echo __('web_booking_no'); ?>
                            <span class="fw-bold font-monospace"><?php echo e((string)$webBookingRef['wp_booking_id']); ?></span>
                            <?php if (!empty($webBookingRef['appointment_at'])): ?>
                                <span class="text-white-75 ms-2"><i class="far fa-clock me-1"></i><?php echo date('j.n.Y H:i', strtotime((string)$webBookingRef['appointment_at'])); ?></span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <!-- Čárový kód zakázky (Code128) v pravém horním rohu hlavičky (v4.7.5):
                     X-9100 i mobil přes náš skener → otevře tuto zakázku -->
                <div class="ord-barcode">
                    <div id="orderBarcode"></div>
                    <div class="ord-barcode-hint"><i class="fas fa-barcode me-1"></i><?php echo __('scan_to_open_order'); ?></div>
                </div>
            </div>
<style>
/* Hlavička zakázky: velké číslo vlevo, akce + stav vpravo (v3.95.1) */
.ord-head-code { font-size: 34px !important; font-weight: 800 !important; letter-spacing: .01em !important; line-height: 1.05 !important;
  color: var(--fg1, #fff) !important; cursor: pointer; display: inline-flex; align-items: center; gap: 10px; font-variant-numeric: tabular-nums; }
.ord-head-code:hover { color: #5fd2ff !important; }
.ord-head-copied { font-size: 18px !important; color: #30D158; opacity: 0; transition: opacity .2s; }
.ord-head-code.copied .ord-head-copied { opacity: 1; }
.ord-head-sub { font-size: 15px !important; color: rgba(255,255,255,.78) !important; margin-top: 4px; line-height: 1.35; }
.ord-head-sub span, .ord-head-date { font-size: 14px !important; color: rgba(255,255,255,.55) !important; }
html[data-lg-theme="light"] .ord-head-code { color: #111 !important; }
html[data-lg-theme="light"] .ord-head-sub { color: rgba(0,0,0,.72) !important; }
html[data-lg-theme="light"] .ord-head-sub span, html[data-lg-theme="light"] .ord-head-date { color: rgba(0,0,0,.62) !important; }
.ord-head-main { min-width: 0; flex: 1 1 340px; }
.ord-head-main > div:last-child { display: flex; flex-wrap: wrap; align-items: center; column-gap: 14px; row-gap: 4px; }
.ord-head-main > div:last-child > .ord-head-sub, .ord-head-main > div:last-child > div:not(.ord-head-code) { flex-basis: 100%; }
.ord-head-status { display: inline-flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.ord-head-status .badge { font-size: 15px !important; padding: 7px 12px !important; }
@media (max-width: 575.98px) { .ord-head-code { font-size: 27px !important; } .ord-head-side { align-items: flex-start !important; margin-left: 0 !important; width: 100%; } .ord-head-actions { justify-content: flex-start !important; } }
</style>
            <div class="card-body">
                <div class="row g-3 mb-4 order-summary-hl">
                    <div class="col-md-6">
                      <div class="order-summary-panel">
                        <h6 class="d-flex align-items-center justify-content-between">
                            <span><?php echo __('client'); ?></span>
                            <?php /* rychlá editace klienta přímo ze zakázky (stejné jako Upravit v seznamu
                                     klientů); &return= vrátí tlačítko „Zpět" na tuhle zakázku */ ?>
                            <a href="edit_customer.php?id=<?php echo (int)$order['customer_id']; ?>&return=<?php echo (int)$order['id']; ?>"
                               class="btn btn-sm btn-outline-secondary text-white-75 py-0 px-2" style="font-size:.7rem; line-height:1.5; opacity:.75;" title="<?php echo e(__('edit_client_btn')); ?>">
                                <i class="fas fa-edit me-1"></i><?php echo __('edit_client_btn'); ?>
                            </a>
                        </h6>
                        <p class="osh-title mb-2"><strong><?php echo htmlspecialchars($order['first_name'].' '.$order['last_name']); ?></strong>
                            <?php if (crmIsInternalCustomer($order['customer_id'] ?? 0)): ?>
                                <span class="afx-internal-chip ms-2" title="Interní zakázka — není pro veřejného klienta"><i class="fas fa-screwdriver-wrench"></i>Interní</span>
                            <?php endif; ?>
                        </p>
                        <?php echo crmCustomerLoansBox((int)($order['customer_id'] ?? 0), true); /* klient má zapůjčený kus ze skladu */ ?>
                        <?php
                            $order_phone_href = normalizePhoneForTel($order['phone'] ?? '');
                            $order_email_href = normalizeEmailForMailto($order['email'] ?? '');
                        ?>
                        <p class="osh-contact text-white-75 mb-2">
                            <i class="fas fa-phone me-2 text-success"></i>
                            <?php if ($order_phone_href !== ''): ?>
                                <a href="tel:<?php echo e($order_phone_href); ?>" class="text-reset text-decoration-none"><?php echo htmlspecialchars($order['phone']); ?></a>
                            <?php else: ?>
                                <?php echo htmlspecialchars($order['phone']); ?>
                            <?php endif; ?>
                        </p>
                        <?php if (!empty($order['email'])): ?>
                        <p class="osh-contact text-white-75 mb-0">
                            <i class="fas fa-envelope me-2 text-info"></i>
                            <?php if ($order_email_href !== ''): ?>
                                <a href="mailto:<?php echo e($order_email_href); ?>" class="text-reset text-decoration-none"><?php echo htmlspecialchars($order['email']); ?></a>
                            <?php else: ?>
                                <?php echo htmlspecialchars($order['email']); ?>
                            <?php endif; ?>
                        </p>
                        <?php endif; ?>
                      </div>
                    </div>
                    <div class="col-md-6 text-md-end">
                      <div class="order-summary-panel">
                        <h6><?php echo __('device_model'); ?></h6>
                        <p class="osh-title mb-2"><strong><?php echo htmlspecialchars($order['device_brand'] . ' ' . $order['device_model']); ?></strong></p>
                        <p class="osh-meta mb-2">
                            <?php echo htmlspecialchars(__($order['device_type'])); ?> ·
                            <strong><?php echo $order['order_type'] == 'Warranty' ? __('Warranty') : __('Non-Warranty'); ?></strong>
                        </p>
                        <h6 class="mt-3 mb-1"><?php echo __('serial_numbers'); ?></h6>
                        <p class="osh-serial mb-0">
                            <i class="fas fa-barcode me-2"></i><?php echo __('sn1'); ?>: <span><?php echo htmlspecialchars($order['serial_number'] ?: '---'); ?></span>
                        </p>
                        <?php if(!empty($order['serial_number_2'])): ?>
                        <p class="osh-serial mb-0">
                            <i class="fas fa-barcode me-2"></i><?php echo __('sn2'); ?>: <span><?php echo htmlspecialchars($order['serial_number_2']); ?></span>
                        </p>
                        <?php endif; ?>
                      </div>
                    </div>
                </div>

                <div class="row mb-4">
                    <div class="col-md-4">
                        <h6><?php echo __('pin'); ?></h6>
                        <div class="alert alert-warning bg-transparent border border-warning py-2 mb-0">
                            <code class="text-warning"><?php echo htmlspecialchars($order['pin_code'] ?: '---'); ?></code>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <h6><?php echo __('technician'); ?></h6>
                        <div class="alert alert-info bg-transparent border border-info py-2 mb-0 text-info">
                            <i class="fas fa-user-cog me-2"></i><strong><?php echo htmlspecialchars($order['tech_name'] ?: '---'); ?></strong>
                        </div>
                    </div>
                    <div class="col-md-4 text-md-end">
                        <h6><?php echo __('priority'); ?></h6>
                        <?php echo getOrderPriorityBadge($order['priority'] ?? 'Normal'); ?>
                    </div>
                </div>

                <?php if (!empty($order['work_duration_seconds']) || !empty($order['work_started_at'])): ?>
                <div class="row mb-4">
                    <div class="col-md-12">
                        <div class="alert alert-success bg-transparent border border-success py-2 mb-0">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 small">
                                <div><i class="far fa-clock me-2"></i><strong><?php echo __('work_time_on_order'); ?></strong> <?php echo formatWorkDuration($order['work_duration_seconds'] ?? 0); ?></div>
                                <?php if (!empty($order['work_started_at'])): ?>
                                    <div class="text-white-75"><?php echo __('work_start'); ?> <?php echo date('d.m.Y H:i', strtotime($order['work_started_at'])); ?><?php if (!empty($order['work_finished_at'])): ?> | <?php echo __('work_end'); ?> <?php echo date('d.m.Y H:i', strtotime($order['work_finished_at'])); ?><?php endif; ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="row mb-4">
                    <div class="col-md-12">
                        <h6><?php echo __('appearance'); ?></h6>
                        <div class="alert alert-secondary bg-transparent border border-secondary text-white-75 py-2 mb-0 small">
                            <?php echo htmlspecialchars($order['appearance'] ?: '---'); ?>
                        </div>
                    </div>
                </div>

                <h6><?php echo __('problem'); ?></h6>
                <div class="alert alert-light bg-transparent border border-secondary text-white mb-4">
                    <?php echo nl2br(htmlspecialchars($order['problem_description'])); ?>
                </div>

                <h6><?php echo __('repair_solution'); ?></h6>
                <div class="alert alert-light bg-transparent border border-secondary text-white mb-4">
                    <?php echo !empty($order['repair_solution'])
                        ? nl2br(htmlspecialchars($order['repair_solution']))
                        : '<span class="text-white-75">— ' . e(__('repair_solution_ph')) . '</span>'; ?>
                </div>

                <?php if(!empty($order['technician_notes'])): ?>
                <h6><?php echo __('notes'); ?></h6>
                <div class="alert alert-info border border-info bg-transparent text-info mb-4 small">
                    <?php echo nl2br(htmlspecialchars($order['technician_notes'])); ?>
                </div>
                <?php endif; ?>

                <h6><?php echo __('status_history'); ?></h6>
                <?php if (!empty($status_log)): ?>
                <div class="table-responsive mb-4">
                    <table class="table table-sm table-hover align-middle">
                        <thead class="bg-transparent border-bottom">
                            <tr>
                                <th class="text-white-75"><?php echo __('created'); ?></th>
                                <th class="text-white-75"><?php echo __('status'); ?></th>
                                <th class="text-white-75"><?php echo __('user'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($status_log as $log):
                                $who = $log['username'] ?? $log['tech_name'] ?? '---';
                            ?>
                            <tr>
                                <td class="small text-white-75"><?php echo date('d.m.Y H:i', strtotime($log['changed_at'])); ?></td>
                                <td>
                                    <?php if (trim((string)$log['old_status']) !== ''): ?>
                                    <span class="badge bg-transparent border border-secondary text-white-75"><?php echo htmlspecialchars(localizedOrderStatusLabel((string)$log['old_status'])); ?></span>
                                    <span class="mx-1 text-white-75" aria-hidden="true">&rarr;</span>
                                    <?php else: ?>
                                    <span class="text-white-75 me-1"><i class="fas fa-plus-circle me-1 text-success"></i><?php echo __('history_created'); ?></span>
                                    <?php endif; ?>
                                    <span class="badge bg-primary text-white"><?php echo htmlspecialchars(orderStatusHistoryLabel((string)$log['new_status'], $log['status_tech_name'] ?? null)); ?></span>
                                </td>
                                <td><?php echo htmlspecialchars($who); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div class="text-white-75 small mb-4"><?php echo __('not_found'); ?></div>
                <?php endif; ?>

                <!-- Media Section -->
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="mb-0"><?php echo __('media_files'); ?></h6>
                    <button class="btn btn-sm btn-outline-info" data-bs-toggle="modal" data-bs-target="#uploadMediaModal">
                        <i class="fas fa-upload me-1"></i> <?php echo __('upload'); ?>
                    </button>
                </div>
                <div class="row g-2 mb-4">
                    <?php 
                    ensureOrderAttachmentUploader();
                    $stmt_files = $pdo->prepare("SELECT * FROM order_attachments WHERE order_id = ? ORDER BY created_at DESC");
                    $stmt_files->execute([$id]);
                    $attachments = $stmt_files->fetchAll();
                    
                    if(empty($attachments)): ?>
                        <div class="col-12 text-white-75 small"><?php echo __('no_media_files'); ?></div>
                    <?php else:
                        foreach($attachments as $file): 
                            $is_video = strpos($file['file_type'], 'video') !== false;
                    ?>
                        <div class="col-6 col-md-3" id="media-item-<?php echo $file['id']; ?>">
                            <div class="card h-100 shadow-sm border position-relative">
                                <?php if (crmCanDeleteAttachment($file)): /* vlastní fotky každý, cizí admin a Boss */ ?>
                                <button type="button" class="btn btn-sm btn-danger position-absolute top-0 end-0 m-1 z-3 shadow-sm ord-media-del" aria-label="<?php echo __('delete'); ?>"
                                        onclick="deleteMedia(<?php echo $file['id']; ?>)" style="padding: 2px 6px; font-size: 10px;">
                                    <i class="fas fa-times"></i>
                                </button>
                                <?php endif; ?>

                                <?php if($is_video): ?>
                                    <a href="<?php echo $file['file_path']; ?>" data-fancybox="gallery" data-type="video" data-caption="<?php echo htmlspecialchars($file['file_name']); ?>">
                                        <div class="ratio ratio-1x1 bg-dark d-flex align-items-center justify-content-center">
                                            <i class="fas fa-video fa-2x text-white"></i>
                                        </div>
                                    </a>
                                <?php else: ?>
                                    <a href="<?php echo $file['file_path']; ?>" data-fancybox="gallery" data-type="image" data-caption="<?php echo htmlspecialchars($file['file_name']); ?>">
                                        <div class="ratio ratio-1x1 overflow-hidden">
                                            <img src="<?php echo $file['file_path']; ?>" class="w-100 h-100 object-fit-cover d-block" alt="Attachment">
                                        </div>
                                    </a>
                                <?php endif; ?>
                                <div class="card-footer p-1 text-center small">
                                    <div class="text-truncate text-white-75" title="<?php echo htmlspecialchars($file['file_name']); ?>">
                                        <?php echo htmlspecialchars($file['file_name']); ?>
                                    </div>
                                    <div class="text-white-75 d-flex justify-content-center align-items-center" style="font-size: 0.75rem;">
                                        <i class="far fa-clock me-1"></i>
                                        <span><?php echo date('d.m.Y H:i', strtotime($file['created_at'])); ?></span>
                                        <a href="javascript:void(0)" class="ms-1 text-primary edit-attachment-date" 
                                           data-id="<?php echo $file['id']; ?>" 
                                           data-date="<?php echo date('Y-m-d\TH:i', strtotime($file['created_at'])); ?>"
                                           title="<?php echo __('edit'); ?>">
                                            <i class="fas fa-calendar-alt" style="font-size: 0.7rem;"></i>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; endif; ?>
                </div>

                <?php
                // Objednané díly k této zakázce (nákupní seznam) — ať technik vidí, co je na cestě
                $__orderReqs = [];
                try {
                    $__rq = $pdo->prepare("SELECT item_name, quantity, status, created_at, ordered_at, received_at FROM purchase_requests
                        WHERE order_id = ? AND status IN ('pending','ordered','received') ORDER BY FIELD(status,'pending','ordered','received'), id DESC LIMIT 12");
                    $__rq->execute([(int)$order['id']]);
                    $__orderReqs = $__rq->fetchAll(PDO::FETCH_ASSOC);
                } catch (Throwable $e) {}
                ?>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="mb-0"><?php echo __('parts_used'); ?></h6>
                    <div class="d-flex gap-2 flex-wrap">
                        <?php /* v4.0.0: díl, který není skladem, se objedná rovnou odsud — vedoucí ho
                                 pak najde na Nákupním seznamu u dodavatele, po příjmu se navěsí sem */ ?>
                        <?php if (crmCanRequestProcurement()): ?>
                        <button class="btn btn-sm btn-success" type="button" data-bs-toggle="modal" data-bs-target="#orderReqModal">
                            <i class="fas fa-cart-plus me-1"></i> Objednat díl
                        </button>
                        <?php endif; ?>
                        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#addPartModal">
                            <i class="fas fa-plus me-1"></i> <?php echo __('add_part'); ?>
                        </button>
                        <?php /* QR výdej: připraví tuto zakázku, technik pak jen naskenuje QR dílu
                                 na regálu. U vydaných/stornovaných zakázek nemá smysl. */ ?>
                        <?php if (!isOrderStatusIn($status, 'collected') && !isOrderStatusIn($status, 'cancelled')): ?>
                        <button class="btn btn-sm btn-outline-warning" id="qrTakePartBtn" data-order-id="<?php echo (int)$order['id']; ?>"
                                title="Připraví tuto zakázku — pak stačí mobilem naskenovat QR kód dílu na regálu a díl se sem přidá i s cenou">
                            <i class="fas fa-qrcode me-1"></i> Vzít díl skenem QR
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($__orderReqs): ?>
                <div class="ord-reqs mb-3">
                    <?php foreach ($__orderReqs as $__r):
                        $__st = (string)$__r['status'];
                        $__lbl = $__st === 'pending' ? 'čeká na objednání' : ($__st === 'ordered' ? 'objednáno ' . date('j. n.', strtotime((string)($__r['ordered_at'] ?: $__r['created_at']))) : 'dorazilo ' . date('j. n.', strtotime((string)($__r['received_at'] ?: $__r['created_at'])))); ?>
                    <div class="ord-req is-<?php echo e($__st); ?>"><i class="fas <?php echo $__st === 'received' ? 'fa-box-open' : ($__st === 'ordered' ? 'fa-truck-fast' : 'fa-hourglass-half'); ?>"></i>
                        <b><?php echo (int)$__r['quantity']; ?>× <?php echo e($__r['item_name']); ?></b><em><?php echo e($__lbl); ?></em></div>
                    <?php endforeach; ?>
                </div>
                <style>
                .ord-reqs{display:flex;flex-direction:column;gap:6px}
                .ord-req{display:flex;align-items:center;gap:10px;padding:8px 12px;border-radius:10px;border:1px solid rgba(255,255,255,.1);background:rgba(255,255,255,.035);font-size:14px}
                html[data-lg-theme="light"] .ord-req{border-color:rgba(10,20,40,.12);background:#fff}
                .ord-req b{font-weight:600;flex:1 1 auto;min-width:0}
                .ord-req em{font-style:normal;font-size:12.5px;white-space:nowrap;opacity:.75}
                .ord-req.is-pending i{color:#f59e0b}.ord-req.is-ordered i{color:#4aa3ff}.ord-req.is-received i{color:#34c759}
                </style>
                <?php endif; ?>
                
                <div class="table-responsive">
                <table class="table table-sm border align-middle">
                    <thead class="bg-transparent border-bottom">
                        <tr>
                            <th><?php echo __('part_name'); ?></th>
                            <th class="text-center"><?php echo __('quantity'); ?></th>
                            <th class="text-end"><?php echo __('price'); ?></th>
                            <th class="text-end"><?php echo __('sum'); ?></th>
                            <th class="text-end" style="width: 80px;"><?php echo __('action'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $parts_total = 0;
                        foreach ($order_items as $item): 
                            $sum = $item['price'] * $item['quantity'];
                            $parts_total += $sum;
                        ?>
                        <tr>
                            <td><?php echo htmlspecialchars($item['part_name']); ?></td>
                            <td class="text-center"><?php echo $item['quantity']; ?></td>
                            <td class="text-end"><?php echo formatMoney($item['price']); ?></td>
                            <td class="text-end fw-bold"><?php echo formatMoney($sum); ?></td>
                            <td class="text-end">
                                <div class="btn-group btn-group-sm">
                                    <button class="btn btn-outline-primary" onclick="openEditPartModal(<?php echo htmlspecialchars(json_encode($item)); ?>)" title="<?php echo __('edit'); ?>">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <button class="btn btn-outline-danger" onclick="deletePart(<?php echo $item['id']; ?>)" title="<?php echo __('delete'); ?>">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if(empty($order_items)): ?>
                        <tr><td colspan="5" class="text-center text-white-75 py-3"><?php echo __('no_parts'); ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-4 ord-side">
        <?php /* ══ PRAVÝ SLOUPEC (v3.95.1) — seřazený podle toho, jak se se zakázkou pracuje:
                 Akce → Další krok → Platba a faktura → Výdej → Doklady a podpisy → Ruční úpravy ══ */ ?>

        <!-- ── Akce se zakázkou + kód pro skener ── -->
        <div class="card glass-card border-0 mb-3 ord-card">
            <div class="card-body">
                <div class="ord-top-actions">
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#editOrderFullModal">
                        <i class="fas fa-edit me-1"></i> <?php echo __('edit_order_btn'); ?>
                    </button>
                    <?php if(crmCanDeleteOrders()): ?>
                    <button class="btn btn-outline-danger" onclick="deleteOrder(<?php echo $order['id']; ?>)">
                        <i class="fas fa-trash me-1"></i> <?php echo __('delete'); ?>
                    </button>
                    <?php endif; ?>
                    <?php /* Reklamace k této zakázce: otevře globální modal „Nová reklamace"
                             předvyplněný ze zakázky (klient, zařízení, SN, číslo zakázky). */ ?>
                    <button type="button" class="btn fw-semibold ord-complaint-btn"
                            title="<?php echo e(__('order_create_complaint_title')); ?>"
                            onclick='openComplaintForOrder(<?php echo json_encode($complaintPrefill, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>
                        <i class="fas fa-rotate-left me-1"></i> <?php echo __('order_create_complaint_btn'); ?>
                    </button>
                </div>
            </div>
        </div>
        <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"></script>
        <script>
        (function() {
            var box = document.getElementById('orderBarcode');
            if (!box || typeof window.JsBarcode !== 'function') { if (box) box.parentNode.style.display = 'none'; return; }
            try {
                var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                box.appendChild(svg);
                JsBarcode(svg, '<?php echo e(orderDisplayCode($order)); ?>', { format: 'CODE128', displayValue: false, margin: 0, height: 38, width: 1.6 });
            } catch (e) { box.parentNode.style.display = 'none'; }
        })();
        </script>

        <!-- ── Další krok: hlavní tlačítko posunu stavu ── -->
        <div class="card glass-card border-0 mb-3 ord-card">
            <div class="card-body">
                <div class="ord-card-title"><i class="fas fa-forward-step"></i>Další krok</div>
                <?php if (($order['status'] ?? '') === 'Přijato z RepairPluginu'): ?>
                <?php /* Onboard: klient z webové rezervace (RepairPlugin) fyzicky dorazil →
                         stejná automatika jako po ručním založení: tisk štítku + okno
                         zakázkového listu s podpisem (openOrderDocChoice). */ ?>
                <div class="d-grid mb-2">
                    <button type="button" class="btn btn-info fw-semibold" id="onboardClientBtn"
                        onclick="var b=this;b.disabled=true;try{printOrderLabel(<?php echo (int)$order['id']; ?>);}catch(e){}setTimeout(function(){openOrderDocChoice(<?php echo (int)$order['id']; ?>, '<?php echo e(orderDisplayCode($order)); ?>');b.disabled=false;},450);">
                        <i class="fas fa-user-check me-2"></i>Onboard zákazníka
                    </button>
                    <div class="small text-white-50 mt-1 text-center">vytiskne štítek a otevře podpis / zakázkový list</div>
                </div>
                <?php endif; ?>
                <div class="d-grid gap-2">
                    <?php if ($next_status): ?>
                        <?php
                        // barva + ikona pulzujícího tlačítka podle CÍLOVÉHO stavu
                        $__pulseCls = ['V opravě' => 'afx-status-pulse--progress', 'Připraveno k převzetí' => 'afx-status-pulse--completed', 'Vydáno' => 'afx-status-pulse--collected'][$next_status] ?? '';
                        $__pulseIco = ['V opravě' => 'fa-play', 'Připraveno k převzetí' => 'fa-check', 'Vydáno' => 'fa-box-open'][$next_status] ?? 'fa-arrow-right';
                        ?>
                        <button type="button" class="btn btn-success afx-status-pulse ord-next-btn <?php echo $__pulseCls; ?>" id="nextStatusBtn" data-next-status="<?php echo $next_status; ?>">
                            <i class="fas <?php echo $__pulseIco; ?> me-2"></i><?php echo $next_label ?: __('next_step'); ?>
                        </button>
                    <?php else: ?>
                        <div class="text-white-75 small"><i class="fas fa-flag-checkered me-1"></i><?php echo __('no_next_step'); ?></div>
                    <?php endif; ?>
                    <?php if ($can_handoff): ?>
                    <?php /* „uvolnit dalšímu technikovi" — dokončení řeší hlavní tlačítko výše */ ?>
                    <button type="button" class="btn btn-sm btn-outline-info" onclick="afxReleaseOrder()" title="<?php echo e(__('handoff_release_hint')); ?>"><i class="fas fa-share me-1"></i><?php echo __('handoff_release'); ?></button>
                    <?php endif; ?>
                    <?php
                    /* Přesun zařízení mezi pobočkami: tlačítko vždy nabízí OPAČNOU
                       pobočku, než kde zařízení fyzicky je (návrat domů pilulku zruší). */
                    [$__mvId, $__mvShort] = crmOrderDeviceMoveTarget($order);
                    if ($__mvId > 0):
                    ?>
                    <button type="button" class="btn btn-sm btn-outline-warning" id="moveDeviceBtn"
                        onclick="afxMoveDevice(<?php echo (int)$order['id']; ?>, this)">
                        <i class="fas fa-truck-arrow-right me-1"></i>Přesunout zařízení na <?php echo e($__mvShort); ?>
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ── Platba a faktura (dřív schovaná úplně dole) ── -->
        <?php
        ensureOrderPaymentMethodColumn();
        $__pm = (string)($order['payment_method'] ?? '');
        $__st = (string)($order['status'] ?? '');
        $__amt = crmOrderPosAmount($order);
        $__paid = crmOrderPosPaidTotal((int)$order['id']);
        $__posNajde = isOrderStatusIn($__st, 'completed') || isOrderStatusIn($__st, 'uncollected') || $__st === 'Vydáno - čeká na platbu';
        $__prepayStage = crmOrderIsPrepayStage($__st);
        $__inv = null;
        try {
            $__ivq = $pdo->prepare("SELECT * FROM invoices WHERE order_id = ? AND status <> 'cancelled' ORDER BY id DESC LIMIT 1");
            $__ivq->execute([(int)$order['id']]);
            $__inv = $__ivq->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) { $__inv = null; }
        $__sale = ($__paid > 0.009 || $__pm !== '') ? crmOrderPosSale((int)$order['id']) : null;
        $__pmLabel = ['cash' => 'hotově', 'card' => 'kartou', 'transfer' => 'převodem', 'invoice' => 'fakturou', 'invoice_ico' => 'fakturou (IČO)'];
        $__posUrl = 'pokladna.php?q=' . urlencode(orderDisplayCode($order));
        ?>
        <div class="card glass-card border-0 mb-3 ord-card">
            <div class="card-body">
                <div class="ord-card-title"><i class="fas fa-money-bill-wave"></i>Platba a faktura</div>
                <?php $__pricePending = crmOrderPricePending($order); $__diagFee = (float)($order['diag_fee'] ?? 0); ?>
                <?php if ($__pricePending): /* přijato jen na diagnostiku, cena opravy ještě není (v4.5.0) */ ?>
                <div class="ord-price">
                    <span>Cena opravy</span>
                    <b class="ord-price-wait">není stanovená</b>
                </div>
                <div class="ord-diag">
                    <div class="ord-diag-h"><i class="fas fa-stethoscope"></i>Přijato jen na diagnostiku<?php echo $__diagFee > 0 ? ' · ' . formatMoney($__diagFee) : ''; ?></div>
                    <p>Než zakázku dokončíš nebo vydáš, stanov cenu: buď cenu opravy, nebo jen diagnostiku, když se neopravovalo.</p>
                    <button type="button" class="btn btn-warning w-100" data-bs-toggle="modal" data-bs-target="#priceResolveModal"><i class="fas fa-tag me-2"></i>Stanovit cenu</button>
                </div>
                <?php else: ?>
                <div class="ord-price">
                    <span><?php echo ((float)($order['final_cost'] ?? 0) > 0) ? 'Cena opravy' : 'Předpokládaná cena'; ?></span>
                    <b><?php echo formatMoney($__amt); ?></b>
                </div>
                <?php if ($__diagFee > 0): ?><div class="ord-pay-note mb-2">Přijato na diagnostiku (<?php echo formatMoney($__diagFee); ?>), cena stanovena po ní.</div><?php endif; ?>

                <?php if ($__inv): $__pi = afxInvoicePaymentInfo($__inv); ?>
                    <div class="ord-pay-state">
                        <i class="fas fa-file-invoice-dollar text-info"></i>
                        <div>Faktura <strong><?php echo e((string)$__inv['invoice_number']); ?></strong>
                            <span class="badge ms-1 <?php echo $__inv['status'] === 'paid' ? 'bg-success' : 'bg-warning text-dark'; ?>"><?php echo $__pi['partial'] ? 'částečně zaplaceno' : e(__($__inv['status'])); ?></span>
                            <div class="ord-pay-note"><?php echo formatMoney((float)$__inv['total_amount']); ?><?php if ($__pi['partial']): ?> · zbývá <?php echo formatMoney($__pi['remaining']); ?><?php endif; ?> · splatnost <?php echo e(date('j. n. Y', strtotime((string)$__inv['date_due']))); ?></div>
                        </div>
                    </div>
                    <div class="ord-btn-row">
                        <button type="button" class="btn btn-sm btn-outline-light" onclick="openUniversalPreview('print_invoice.php?id=<?php echo (int)$__inv['id']; ?>', '<?php echo __('invoice'); ?> <?php echo e((string)$__inv['invoice_number']); ?>')"><i class="fas fa-eye me-1"></i>Zobrazit</button>
                        <?php if (crmCanUseInvoices()): ?>
                        <button type="button" class="btn btn-sm btn-outline-info" onclick="afxOrderInvoiceMail(<?php echo (int)$__inv['id']; ?>, this)"><i class="fas fa-envelope me-1"></i>E-mailem</button>
                        <a class="btn btn-sm btn-outline-secondary" href="accounting.php?edit_invoice=<?php echo (int)$__inv['id']; ?>"><i class="fas fa-pen me-1"></i>Upravit</a>
                        <?php endif; ?>
                    </div>
                    <?php if ($__inv['status'] !== 'paid'): ?><div class="ord-pay-note mt-2">Úhradu převodem spáruje Účetnictví → Banka; hotově nebo kartou ji zapiš k faktuře v Účetnictví.</div><?php endif; ?>
                <?php elseif ($__paid > 0.009 || $__pm !== ''): ?>
                    <div class="ord-pay-state ok">
                        <i class="fas fa-circle-check"></i>
                        <div>Zaplaceno<?php echo $__paid > 0.009 ? ' ' . formatMoney($__paid) : ''; ?><?php echo $__pm !== '' ? ' ' . e($__pmLabel[$__pm] ?? $__pm) : ''; ?>
                            <?php if (!empty($order['prepaid_at'])): ?><div class="ord-pay-note">předem, <?php echo e(date('j. n. Y H:i', strtotime((string)$order['prepaid_at']))); ?></div><?php endif; ?>
                            <?php if ($__sale): ?><div class="ord-pay-note">doklad <?php echo e((string)$__sale['sale_number']); ?></div><?php endif; ?>
                        </div>
                    </div>
                    <?php if ($__paid > 0.009 && $__amt - $__paid > 0.009): ?>
                        <a class="btn btn-warning w-100 mt-2" href="<?php echo e($__posUrl); ?>"><i class="fas fa-cash-register me-2"></i>Doplatit <?php echo formatMoney($__amt - $__paid); ?></a>
                    <?php elseif ($__paid > 0.009 && $__paid - $__amt > 0.009): ?>
                        <div class="alert alert-warning border-0 py-2 px-3 mt-2 mb-0 small">Přeplatek <strong><?php echo formatMoney($__paid - $__amt); ?></strong> — vrať klientovi (storno a nový doklad v Pokladně).</div>
                    <?php endif; ?>
                    <?php if ($__sale && crmCanUsePos()): ?>
                    <div class="ord-btn-row mt-2">
                        <button type="button" class="btn btn-sm btn-outline-light" onclick="openUniversalPreview('print_receipt.php?id=<?php echo (int)$__sale['id']; ?>&format=58&auto=1', 'Účtenka <?php echo e((string)$__sale['sale_number']); ?>')"><i class="fas fa-receipt me-1"></i>Účtenka</button>
                        <?php if (empty($__inv) && (crmCanUseInvoices() || crmCanUsePos()) && !in_array((string)$__sale['payment_method'], ['invoice', 'invoice_ico'], true)): ?>
                        <button type="button" class="btn btn-sm btn-outline-success" onclick="afxInvoiceAfterSale(<?php echo (int)$__sale['id']; ?>, <?php echo htmlspecialchars(json_encode((string)$__sale['sale_number'], JSON_UNESCAPED_UNICODE), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode(formatMoney($__paid), JSON_UNESCAPED_UNICODE), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode((string)($__pmLabel[(string)$__sale['payment_method']] ?? ''), JSON_UNESCAPED_UNICODE), ENT_QUOTES); ?>)"><i class="fas fa-file-invoice-dollar me-1"></i>Vystavit fakturu</button>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                <?php elseif ($__amt <= 0): ?>
                    <div class="ord-pay-note">Bez částky k úhradě (0 Kč) — reklamace / záruka se neplatí.</div>
                <?php elseif ($__posNajde): ?>
                    <a class="btn btn-success w-100 ord-pay-btn" href="<?php echo e($__posUrl); ?>"><i class="fas fa-cash-register me-2"></i>Uhradit v Pokladně</a>
                    <div class="ord-pay-note mt-1">Hotově, kartou nebo fakturou — v Pokladně se vystaví i faktura s QR platbou.</div>
                <?php elseif ($__prepayStage): ?>
                    <a class="btn btn-outline-success w-100" href="<?php echo e($__posUrl); ?>"><i class="fas fa-cash-register me-2"></i>Zaplatit předem <?php echo formatMoney($__amt); ?></a>
                    <div class="ord-pay-note mt-1">Klient může zaplatit hned. Když konečná cena vyjde vyšší, při výdeji se doplatí jen rozdíl.</div>
                <?php else: ?>
                    <div class="ord-pay-note">Bez záznamu platby. Pro dodatečnou úhradu přepni stav na <strong>„Vydáno - čeká na platbu"</strong> — pak zakázku najde Pokladna.</div>
                <?php endif; ?>
                <?php endif; /* $__pricePending */ ?>
            </div>
        </div>

        <?php if ($show_shipping): ?>
        <!-- ── Výdej / doprava (jen u hotové zakázky) ── -->
        <div class="card glass-card border-0 mb-3 ord-card">
            <div class="card-body">
                <div class="ord-card-title d-flex align-items-center"><i class="fas fa-truck"></i><?php echo __('shipping'); ?>
                    <?php if(isOrderStatusIn($order['status'], 'collected')): ?><span class="badge bg-success ms-auto"><?php echo __('collected'); ?></span><?php endif; ?>
                </div>
                <form id="shippingForm">
                    <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                    <div class="row g-2">
                        <div class="col-12">
                            <label class="form-label mb-1"><?php echo __('shipping_method'); ?></label>
                            <select name="shipping_method" class="form-select">
                                <option value="" <?php echo empty($order['shipping_method']) ? 'selected' : ''; ?>>— vyber —</option>
                                <option value="Self Pickup" <?php echo $order['shipping_method'] == 'Self Pickup' ? 'selected' : ''; ?>><?php echo __('self_pickup'); ?></option>
                                <option value="Zasilkovna" <?php echo $order['shipping_method'] == 'Zasilkovna' ? 'selected' : ''; ?>>Zásilkovna</option>
                                <option value="Ceska Posta" <?php echo $order['shipping_method'] == 'Ceska Posta' ? 'selected' : ''; ?>><?php echo __('czech_post'); ?></option>
                                <option value="PPL" <?php echo $order['shipping_method'] == 'PPL' ? 'selected' : ''; ?>>PPL</option>
                                <option value="DPD" <?php echo $order['shipping_method'] == 'DPD' ? 'selected' : ''; ?>>DPD</option>
                                <option value="GLS" <?php echo $order['shipping_method'] == 'GLS' ? 'selected' : ''; ?>>GLS</option>
                                <option value="Courier" <?php echo $order['shipping_method'] == 'Courier' ? 'selected' : ''; ?>><?php echo __('courier'); ?></option>
                            </select>
                        </div>
                        <div class="col-12 <?php echo in_array($order['shipping_method'], ['Self Pickup', 'Courier', '']) ? 'd-none' : ''; ?>" id="shippingDetails">
                            <label class="form-label mb-1"><?php echo __('shipping_tracking'); ?></label>
                            <input type="text" name="shipping_tracking" class="form-control" value="<?php echo htmlspecialchars($order['shipping_tracking'] ?? ''); ?>" placeholder="<?php echo __('tracking_placeholder'); ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label mb-1"><?php echo __('shipping_date'); ?></label>
                            <input type="datetime-local" name="shipping_date" class="form-control" value="<?php echo $order['shipping_date'] ? date('Y-m-d\TH:i', strtotime($order['shipping_date'])) : ''; ?>">
                        </div>
                    </div>
                    <button type="submit" class="btn btn-outline-primary btn-sm w-100 mt-2"><?php echo __('save'); ?></button>
                    <div class="ord-pay-note mt-1">Bez vyplnění se při výdeji doplní „Osobní odběr".</div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <!-- ── Doklady, tisk a podpisy ── -->
        <div class="card glass-card border-0 mb-3 ord-card">
            <div class="card-body">
                <div class="ord-card-title"><i class="fas fa-print"></i>Doklady a podpisy</div>
                <div class="ord-doc-list">
                    <button type="button" onclick="openOrderDocChoice(<?php echo (int)$order['id']; ?>, '<?php echo e(orderDisplayCode($order)); ?>')"><i class="fas fa-file-lines text-primary"></i><span>Zakázkový list<small>tisk · e-mail · podpis</small></span></button>
                    <button type="button" onclick="openUniversalPreview('print_order.php?id=<?php echo $order['id']; ?>', '<?php echo __('order_header'); ?> <?php echo e(orderDisplayCode($order)); ?>')"><i class="fas fa-eye text-info"></i><span>Náhled zakázkového listu</span></button>
                    <button type="button" onclick="openUniversalPreview('print_workshop.php?id=<?php echo $order['id']; ?>', '<?php echo __('work_order'); ?> <?php echo e(orderDisplayCode($order)); ?>')"><i class="fas fa-tools text-warning"></i><span><?php echo __('work_order'); ?></span></button>
                    <button type="button" onclick="printOrderLabel(<?php echo (int)$order['id']; ?>)"><i class="fas fa-barcode text-info"></i><span><?php echo __('print_label'); ?></span></button>
                </div>
                <div class="ord-sigs">
                    <?php foreach (['prijem' => __('sign_reception'), 'vydej' => __('sign_pickup')] as $sigT => $sigLabel): $sig = $orderSignatures[$sigT] ?? null; ?>
                    <div class="d-flex align-items-center justify-content-between" id="sigRow-<?php echo $sigT; ?>">
                        <span class="small"><i class="fas fa-signature me-2 text-info"></i><?php echo e($sigLabel); ?></span>
                        <?php if ($sig): ?>
                            <span class="badge bg-success bg-opacity-25 text-success border border-success"><i class="fas fa-check me-1"></i><?php echo date('j.n. H:i', strtotime((string)$sig['signed_at'])); ?></span>
                        <?php else: ?>
                            <span class="d-inline-flex gap-1 align-items-center">
                                <?php /* v4.2.0: vydaná zakázka bez podpisu převzetí (z doby před vynucením) — ať je to vidět */ ?>
                                <?php if ($sigT === 'vydej' && isOrderStatusIn($status, 'collected') && crmOrderPickupSignatureRequired((string)($order['shipping_method'] ?? ''))): ?>
                                    <span class="badge bg-danger" title="Zakázka je vydaná bez podpisu klienta při převzetí">chybí!</span>
                                <?php endif; ?>
                                <button type="button" class="btn btn-sm btn-outline-info" onclick="afxSignOrder('<?php echo $sigT; ?>')"><i class="fas fa-pen-nib me-1"></i><?php echo __('sign_btn'); ?></button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" title="<?php echo __('sign_station_send'); ?>" onclick="afxSignRemote('<?php echo $sigT; ?>', this)"><i class="fas fa-tablet-screen-button"></i></button>
                            </span>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- ── Ruční úpravy: technik, stav, cena (statusForm — submit → potvrzovací okno) ── -->
        <div class="card glass-card border-0 mb-3 ord-card">
            <div class="card-body">
                <div class="ord-card-title"><i class="fas fa-sliders"></i>Stav, technik a cena</div>
                <form id="statusForm">
                    <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                    <input type="hidden" name="ui_lang" value="<?php echo e($ui_lang); ?>">
                    <div class="mb-2">
                        <label class="form-label mb-1"><?php echo __('technician'); ?></label>
                        <?php /* Od 1.6.0: technika smí u zakázky nastavit KAŽDÝ zaměstnanec —
                                 select nabízí všechny aktivní techniky a „bez technika" (0 → NULL). */ ?>
                        <select name="technician_id" class="form-select">
                            <option value="0" <?php echo empty($order['technician_id']) ? 'selected' : ''; ?>>— bez technika —</option>
                            <?php $techs = getActiveTechnicians(true); foreach($techs as $t): ?>
                            <option value="<?php echo $t['id']; ?>" <?php echo $order['technician_id'] == $t['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($t['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label mb-1 d-flex justify-content-between align-items-center">
                            <span><?php echo __('status'); ?></span>
                            <span class="text-white-75 small">
                                <span id="display_updated_at"><?php echo date('d.m.Y H:i', strtotime($order['updated_at'])); ?></span>
                                <a href="javascript:void(0)" class="ms-1 text-primary ord-date-edit" data-bs-toggle="modal" data-bs-target="#editOrderDatesModal" title="<?php echo __('edit'); ?>" aria-label="<?php echo __('edit'); ?>">
                                    <i class="fas fa-calendar-alt"></i>
                                </a>
                            </span>
                        </label>
                        <select name="status" class="form-select">
                            <?php foreach (getOrderStatusOptions(false, (string)($order['status'] ?? '')) as $statusValue => $statusLabel): ?>
                                <option value="<?php echo e($statusValue); ?>" <?php if($order['status'] === $statusValue) echo 'selected'; ?>><?php echo e($statusLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="<?php echo crmIsAdminLevel() ? 'col-6' : 'col-12'; ?>">
                            <label class="form-label mb-1"><?php echo __('work_cost'); ?></label>
                            <?php if (crmOrderPricePending($order)): ?>
                            <button type="button" class="btn btn-outline-warning w-100" data-bs-toggle="modal" data-bs-target="#priceResolveModal">Stanovit cenu</button>
                            <?php else: ?>
                            <div class="input-group">
                                <input type="number" step="1" name="final_cost" class="form-control" value="<?php echo (int)round((float)($order['final_cost'] ?? $order['estimated_cost'] ?? 0)); ?>">
                                <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php if (crmIsAdminLevel()): ?>
                        <div class="col-6">
                            <label class="form-label mb-1"><?php echo __('extra_expenses'); ?></label>
                            <div class="input-group">
                                <input type="number" name="extra_expenses" class="form-control" step="1" value="<?php echo (int)round((float)($order['extra_expenses'] ?? 0)); ?>">
                                <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <button type="submit" class="btn btn-outline-success w-100"><i class="fas fa-floppy-disk me-1"></i>Uložit změny</button>
                </form>
            </div>
        </div>

        <?php if (!empty($techTimes)): ?>
        <div class="card glass-card border-0 mb-3 ord-card">
            <div class="card-body">
                <div class="ord-card-title"><i class="fas fa-stopwatch"></i><?php echo __('tech_time_title'); ?></div>
                <?php foreach ($techTimes as $tt): ?>
                <div class="d-flex align-items-center justify-content-between mb-1">
                    <span class="small"><?php echo e($tt['tech_name']); ?><?php if ((int)$tt['running'] === 1): ?> <i class="fas fa-circle text-success ms-1" style="font-size:7px;" title="běží"></i><?php endif; ?></span>
                    <span class="small fw-bold font-monospace"><?php echo e(formatWorkDuration((int)$tt['minutes'])); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php /* Naskladnit zařízení ze zakázky jako díl na sklad dílů — jen admin a Boss
                 (neopravitelné, výkup) → 1 ks na sklad. Výjimečná akce, proto úplně dole. */ ?>
        <?php if (hasPermission('admin_access')): ?>
        <button type="button" class="btn btn-sm btn-outline-warning w-100 mb-3" id="stockAsPartBtn" title="<?php echo e(__('stock_as_part_hint')); ?>">
            <i class="fas fa-boxes-stacked me-2"></i><?php echo __('stock_as_part'); ?>
        </button>
        <?php endif; ?>

                        <script>
        /* Přesun zařízení na druhou pobočku (device_branch_id) — toast + reload,
           ať se hned překreslí oranžová pilulka i text tlačítka. */
        function afxMoveDevice(orderId, btn) {
            if (btn) { btn.disabled = true; }
            var fd = new FormData();
            fd.append('id', orderId);
            fd.append('csrf_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
            fetch('api/move_order_device.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j.ok) { throw new Error(j.error || 'Přesun selhal'); }
                    if (window.afxLabelToast) { afxLabelToast('📦 Zařízení přesunuto na ' + (j.moved_to_label || 'druhou pobočku'), true); }
                    setTimeout(function () { location.reload(); }, 600);
                })
                .catch(function (e) {
                    if (btn) { btn.disabled = false; }
                    if (window.afxLabelToast) { afxLabelToast('⚠️ ' + e.message, false); } else { alert(e.message); }
                });
        }
        function afxReleaseOrder() {
            showConfirm('<?php echo __('handoff_confirm'); ?>', function () {
                var fd = new FormData();
                fd.append('order_id', '<?php echo (int)$order['id']; ?>');
                fd.append('csrf_token', '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>');
                fetch('api/release_order.php', { method: 'POST', body: fd })
                    .then(function (r) { return r.json(); })
                    .then(function (j) { if (j.ok) { location.reload(); } else { alert(j.error || 'Chyba'); } })
                    .catch(function () { alert('Chyba spojení'); });
            });
        }
        window.AFX_SIGN_L10N = { clear: '<?php echo __('sign_clear'); ?>', cancel: '<?php echo __('cancel'); ?>', save: '<?php echo __('sign_save'); ?>' };
        <?php
        // Zakázka ve fázi výdeje (hotová / nevyzvednutá / vydaná): tlačítko „Podepsat na tabletu“
        // v okně zakázkového listu posílalo VŽDY podpis příjmu — u výdeje tak přepsalo
        // podpis z příjmu a podpis převzetí dál chyběl (nález prověrky 3. 11. 2026, v4.2.0).
        $__pickupStage = isOrderStatusIn($status, 'completed') || isOrderStatusIn($status, 'uncollected') || isOrderStatusIn($status, 'collected');
        ?>
        <?php if ($__pickupStage): ?>
        window.addEventListener('load', function () {
            var orig = window.openOrderDocChoice;
            if (typeof orig !== 'function') { return; }
            window.openOrderDocChoice = function (orderId, code) {
                orig(orderId, code);
                var signBtn = document.getElementById('orderDocSignBtn');
                var msg = document.getElementById('orderDocMsg');
                if (!signBtn) { return; }
                signBtn.onclick = function () {
                    signBtn.disabled = true;
                    var fd = new FormData();
                    fd.append('action', 'create');
                    fd.append('order_id', orderId);
                    fd.append('sig_type', 'vydej');
                    fd.append('email_after', '1');
                    fd.append('csrf_token', '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>');
                    fetch('api/request_signature.php', { method: 'POST', body: fd })
                        .then(function (r) { return r.json(); })
                        .then(function (j) {
                            if (!j.ok) { if (msg) msg.textContent = j.error || 'Chyba'; signBtn.disabled = false; return; }
                            if (msg) msg.innerHTML = '✍️ Odesláno na tablet jako <b>podpis převzetí hotové zakázky</b>' + (j.notice === 'no_email' ? ' (klient nemá e-mail — list se jen uloží s podpisem).' : ' — po podpisu se list i s podpisem pošle klientovi e-mailem.');
                        })
                        .catch(function () { if (msg) msg.textContent = 'Chyba spojení'; signBtn.disabled = false; });
                };
            };
        });
        <?php endif; ?>
        function afxSignRemote(type, btn) {
            var $row = $(btn).closest('.d-flex');
            var fd = new FormData();
            fd.append('action', 'create');
            fd.append('order_id', '<?php echo (int)$order['id']; ?>');
            fd.append('sig_type', type);
            fd.append('csrf_token', '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>');
            fetch('api/request_signature.php', { method: 'POST', body: fd })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j.ok) { alert(j.error || 'Chyba'); return; }
                    var reqId = j.request_id;
                    var $wait = $('<span class="small text-info"><i class="fas fa-tablet-screen-button me-1"></i><?php echo __('sign_station_waiting'); ?> <a href="javascript:void(0)" class="text-white-75">✕</a></span>');
                    // dřív .last().parent().find('.d-inline-flex') hledalo POTOMKY tlačítkového spanu → nic → stav se nezobrazil
                    $row.find('span.d-inline-flex').first().replaceWith($wait);
                    var iv = setInterval(function () {
                        fetch('api/request_signature.php?check=' + reqId, { cache: 'no-store' })
                            .then(function (r) { return r.json(); })
                            .then(function (c) {
                                if (c.status === 'done') { clearInterval(iv); location.reload(); }
                                if (c.status === 'cancelled' || c.status === 'missing') { clearInterval(iv); location.reload(); }
                            }).catch(function () {});
                    }, 3000);
                    $wait.find('a').on('click', function () {
                        clearInterval(iv);
                        var cf = new FormData();
                        cf.append('action', 'cancel');
                        cf.append('request_id', reqId);
                        cf.append('csrf_token', '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>');
                        fetch('api/request_signature.php', { method: 'POST', body: cf }).finally(function () { location.reload(); });
                    });
                });
        }
        function afxSignOrder(type) {
            afxSignaturePad({
                title: type === 'prijem' ? '<?php echo __('sign_pad_title_reception'); ?>' : '<?php echo __('sign_pad_title_pickup'); ?>',
                subtitle: '<?php echo e(orderDisplayCode($order)); ?> · <?php echo e(trim(($order['first_name'] ?? '') . ' ' . ($order['last_name'] ?? ''))); ?> · <?php echo e(trim(($order['device_brand'] ?? '') . ' ' . ($order['device_model'] ?? ''))); ?>',
                terms: type === 'prijem' ? '<?php echo __('sign_terms_reception'); ?>' : '<?php echo __('sign_terms_pickup'); ?>',
                onSave: function (dataUrl) {
                    var fd = new FormData();
                    fd.append('order_id', '<?php echo (int)$order['id']; ?>');
                    fd.append('sig_type', type);
                    fd.append('image', dataUrl);
                    fd.append('csrf_token', '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>');
                    fetch('api/save_signature.php', { method: 'POST', body: fd })
                        .then(function (r) { return r.json(); })
                        .then(function (j) {
                            if (j.ok) { location.reload(); }
                            else { alert(j.error || 'Chyba'); }
                        })
                        .catch(function () { alert('Chyba spojení'); });
                }
            });
        }
        </script>
        <script>
        /* Faktura zakázky e-mailem (stejné API jako v Pokladně) */
        function afxOrderInvoiceMail(invoiceId, btn, to) {
            if (btn) btn.disabled = true;
            fetch('api/invoice_email.php', {
                method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf_token: '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>', invoice_id: invoiceId, to: to || '' })
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (btn) btn.disabled = false;
                if (j.ok) { showAlert('✉️ Faktura odeslána na ' + j.to); return; }
                if (j.need_email) { var m = prompt('Klient nemá uložený e-mail. Kam fakturu poslat?'); if (m) afxOrderInvoiceMail(invoiceId, btn, m.trim()); return; }
                showAlert(j.error || 'Odeslání selhalo.');
            }).catch(function () { if (btn) btn.disabled = false; showAlert('Síťová chyba — e-mail neodešel.'); });
        }
        </script>
<style>
/* Pravý sloupec detailu zakázky (v3.95.1) */
.ord-side > .card { height: auto !important; }   /* style.css: .row > [class*=col-] > .card { height:100% } by každou kartu natáhl na výšku sloupce */
.ord-side .ord-card .card-body { padding: 16px 18px !important; }
.ord-card-title { font-size: 13px !important; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: rgba(255,255,255,.55); margin-bottom: 12px; display: flex; align-items: center; gap: 8px; }
.ord-card-title i { color: #5fb4ff; }
.ord-top-actions { display: grid; grid-template-columns: repeat(auto-fit, minmax(128px, 1fr)); gap: 8px; }
.ord-top-actions .btn { min-height: 44px; font-weight: 600; display: inline-flex; align-items: center; justify-content: center; white-space: nowrap; font-size: 14.5px !important; padding: 8px 10px !important; }
.ord-top-actions .btn i { margin-right: 6px !important; }
/* čárový kód v pravém horním rohu hlavičky zakázky: kód nahoře, popisek pod ním */
.ord-barcode { margin-left: auto; display: flex; flex-direction: column; align-items: flex-end; gap: 5px; flex: 0 0 auto; }
#orderBarcode { background: #fff; padding: 6px 8px; border-radius: 8px; line-height: 0; }
#orderBarcode svg { max-width: 190px; height: auto; }
.ord-barcode-hint { font-size: 12px !important; color: rgba(255,255,255,.5); line-height: 1.35; white-space: nowrap; }
@media (max-width: 575.98px) { .ord-barcode { margin-left: 0; align-items: flex-start; } }
.ord-next-btn { min-height: 56px; font-size: 17px !important; font-weight: 700; }
.ord-price { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; margin-bottom: 12px; }
.ord-price span { font-size: 14px !important; color: rgba(255,255,255,.6); }
.ord-price b { font-size: 26px; font-weight: 800; letter-spacing: -.02em; }
.ord-price b.ord-price-wait { font-size: 18px; color: #ffb340; letter-spacing: 0; }
.ord-diag { padding: 12px 14px; border-radius: 12px; border: 1px solid rgba(255,159,10,.5); background: rgba(255,159,10,.10); margin-bottom: 4px; }
.ord-card .card-body .ord-diag-h { display: flex; align-items: center; gap: 8px; font-size: 15px !important; font-weight: 650; text-transform: none !important; letter-spacing: 0 !important; }
.ord-card .card-body .ord-diag p { margin: 6px 0 10px; font-size: 13.5px !important; line-height: 1.4; font-weight: 400; text-transform: none !important; letter-spacing: 0 !important; color: rgba(255,255,255,.78) !important; }
html[data-lg-theme="light"] .ord-price b.ord-price-wait { color: #a85600; }
html[data-lg-theme="light"] .ord-diag { background: #fef3df; }
html[data-lg-theme="light"] .ord-card .card-body .ord-diag p { color: rgba(16,23,42,.78) !important; }   /* .card.glass-card p (--fg3 !important) jinak vyhrálo → 3,3 : 1 */
#priceResolveModal .prm-opt { position: relative; margin: 0 0 10px; border-radius: 14px; border: 1.5px solid rgba(255,255,255,.16); background: rgba(255,255,255,.04); }
#priceResolveModal .prm-head { display: block; margin: 0; padding: 14px 16px; cursor: pointer; }
#priceResolveModal .prm-head > input { position: absolute; opacity: 0; pointer-events: none; }
#priceResolveModal .prm-opt:hover { border-color: rgba(255,255,255,.34); }
#priceResolveModal .prm-opt:has(.prm-head > input:checked) { border-color: #34c759; background: rgba(52,199,89,.14); }
#priceResolveModal .prm-opt:has(.prm-head > input:focus-visible) { outline: 2px solid #0a84ff; outline-offset: 2px; }
#priceResolveModal .prm-t { display: flex; justify-content: space-between; gap: 12px; font-size: 16px !important; font-weight: 650; }
#priceResolveModal .prm-t span { font-size: inherit !important; }
#priceResolveModal .prm-d { display: block; margin-top: 2px; font-size: 13.5px !important; color: rgba(255,255,255,.66); }
#priceResolveModal .prm-more { display: none; padding: 0 16px 14px; }
#priceResolveModal .prm-opt:has(.prm-head > input:checked) .prm-more { display: block; }
#priceResolveModal .prm-more .input-group { max-width: 260px; }
#priceResolveModal .prm-note { margin: 8px 0 0; font-size: 13px !important; color: rgba(255,255,255,.62); }
#priceResolveModal .prm-opt.prm-opt--small .prm-head { padding: 9px 14px; }
#priceResolveModal .prm-opt.prm-opt--small .prm-t { font-size: 14px !important; font-weight: 500; }
#priceResolveModal .prm-warn { margin-top: 10px; padding: 9px 12px; border-radius: 10px; border: 1px solid rgba(255,159,10,.55); background: rgba(255,159,10,.12); font-size: 14px !important; }
#priceResolveModal .prm-err { margin-top: 4px; padding: 9px 12px; border-radius: 10px; background: rgba(255,69,58,.16); border: 1px solid rgba(255,69,58,.5); font-size: 14px !important; }
#priceResolveModal [hidden] { display: none !important; }
html[data-lg-theme="light"] #priceResolveModal .prm-opt { border-color: rgba(10,20,40,.16); background: rgba(10,20,40,.03); }
html[data-lg-theme="light"] #priceResolveModal .prm-opt:has(.prm-head > input:checked) { border-color: #1a7f3c; background: #e9fbee; }
html[data-lg-theme="light"] #priceResolveModal .prm-d, html[data-lg-theme="light"] #priceResolveModal .prm-note { color: rgba(16,23,42,.66); }
html[data-lg-theme="light"] #priceResolveModal .prm-warn { background: #fef3df; }
html[data-lg-theme="light"] #priceResolveModal .prm-err { background: #fdebeb; color: #8a0010; }
.ord-pay-state { display: flex; gap: 10px; align-items: flex-start; font-size: 15px; padding: 10px 12px; border-radius: 12px; background: rgba(255,255,255,.04); border: 1px solid rgba(255,255,255,.08); }
.ord-pay-state > i { font-size: 18px; margin-top: 2px; }
.ord-pay-state.ok { background: rgba(48,209,88,.10); border-color: rgba(48,209,88,.35); }
.ord-pay-state.ok > i { color: #30D158; }
.ord-pay-note { font-size: 12.5px !important; color: rgba(255,255,255,.55); line-height: 1.4; }
.ord-pay-btn { min-height: 48px; font-weight: 700; }
.ord-btn-row { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 10px; }
.ord-btn-row .btn { flex: 1 1 auto; }
.ord-doc-list { display: grid; gap: 6px; }
.ord-doc-list button { display: flex; align-items: center; gap: 12px; width: 100%; text-align: left; padding: 10px 12px; border-radius: 11px;
  border: 1px solid rgba(255,255,255,.08); background: rgba(255,255,255,.03); color: inherit; font-size: 15px; cursor: pointer; }
.ord-doc-list button:hover { background: rgba(10,132,255,.10); border-color: rgba(10,132,255,.35); }
.ord-doc-list button i { width: 20px; text-align: center; }
.ord-doc-list button span { font-size: 15px !important; }
.ord-doc-list small { display: block; font-size: 12px !important; color: rgba(255,255,255,.5); }
.ord-sigs { display: grid; gap: 8px; margin-top: 14px; padding-top: 12px; border-top: 1px solid rgba(255,255,255,.08); }
.ord-sigs .small { font-size: 14px !important; text-transform: none !important; letter-spacing: 0 !important; }
.ord-sigs .btn { font-size: 13px !important; }
.ord-side .form-label { font-size: 13px !important; color: rgba(255,255,255,.6); }
.ord-side .form-label span, .ord-side .form-label a { font-size: 13px !important; }
.ord-side .ord-card .card-body .small, .ord-side .ord-card .card-body span.small, .ord-side .ord-card .card-body div.small { font-size: 14px !important; text-transform: none !important; letter-spacing: 0 !important; font-weight: 500 !important; }
.ord-side .ord-card .badge { font-size: 12.5px !important; padding: 5px 9px !important; font-weight: 700 !important; }
.ord-side .ord-card .btn-sm, .ord-side .ord-btn-row .btn { font-size: 14px !important; padding: 7px 10px !important; }
html[data-lg-theme="light"] .ord-card-title, html[data-lg-theme="light"] .ord-price span, html[data-lg-theme="light"] .ord-pay-note,
html[data-lg-theme="light"] .ord-barcode-hint, html[data-lg-theme="light"] .ord-doc-list small, html[data-lg-theme="light"] .ord-side .form-label { color: rgba(0,0,0,.55) !important; }
html[data-lg-theme="light"] .ord-pay-state, html[data-lg-theme="light"] .ord-doc-list button { background: rgba(0,0,0,.03); border-color: rgba(0,0,0,.1); }
html[data-lg-theme="light"] .ord-sigs { border-color: rgba(0,0,0,.1); }

/* ── Čitelnost, lupa a dotyk v detailu zakázky (nálezy QA k 4.7.8) ──
   Platí pro detail (.vo-detail) a všechna okna, která se z něj otevírají. */
/* Tlumený token --fg3 (0,42 / 0,45) dával drobným textům 3,3–3,9 : 1 — .card.glass-card .small/p
   ho nastavuje s !important a přebije tím i .text-white-75 (datum, „Nenalezeno", podpisy,
   poznámky technika, placeholder select2). Tady ho zesílíme na ≥ 5,5 : 1 v obou vzhledech. */
:is(.vo-detail, #orderDocModal, #addPartModal, #orderReqModal, #uploadMediaModal, #priceResolveModal, #editOrderDatesModal, #editAttachmentDateModal,
    #shippingRequiredModal, #statusConfirmModal, #pickupSignModal, #repairSolutionModal, #stockAsPartModal, #editOrderFullModal, #editPartModal, #afterSaleInvoiceModal) { --fg3: rgba(255,255,255,.64); }
html[data-lg-theme="light"] :is(.vo-detail, #orderDocModal, #addPartModal, #orderReqModal, #uploadMediaModal, #priceResolveModal, #editOrderDatesModal, #editAttachmentDateModal,
    #shippingRequiredModal, #statusConfirmModal, #pickupSignModal, #repairSolutionModal, #stockAsPartModal, #editOrderFullModal, #editPartModal, #afterSaleInvoiceModal) { --fg3: rgba(0,0,0,.62); }
/* světlý vzhled: nadpisy panelů Klient / Model zařízení (liquid-glass 0,5 → 3,96 : 1), nadpisy karet a ikony u nich (#5fb4ff → 2,2 : 1) */
html[data-lg-theme="light"] .vo-detail .card.glass-card .order-summary-hl h6 { color: rgba(0,0,0,.62) !important; }
html[data-lg-theme="light"] .ord-card-title { color: rgba(0,0,0,.62) !important; }
html[data-lg-theme="light"] .ord-card-title i { color: #0a66c2; }
/* Reklamace: bílá na #f97316 jen 2,8 : 1 → tmavší oranžová #c2410c (5,2 : 1), hover #9a3412 (7,3 : 1) */
.ord-top-actions .ord-complaint-btn { background: #c2410c !important; border-color: #c2410c !important; color: #fff !important; }
.ord-top-actions .ord-complaint-btn:hover, .ord-top-actions .ord-complaint-btn:focus-visible, .ord-top-actions .ord-complaint-btn:active { background: #9a3412 !important; border-color: #9a3412 !important; color: #fff !important; }
.ord-top-actions .ord-complaint-btn i { color: inherit !important; }
/* Lupa CRM až 200 % / úzký pravý sloupec: globální .btn má white-space:nowrap !important, takže
   „Zaplatit předem 4 990 Kč", „Naskladnit jako díl", hlavní tlačítko stavu ap. vyjížděly ze sloupce.
   Tlačítka se v pravém sloupci zalamují; při úzkém sloupci (container query) se zmenší písmo. */
.vo-detail > [class*="col-"] { min-width: 0; }
/* telefon: mezera 1,5rem = 27 px (kořenové písmo 18 px) → okraj řádku −13,5 px při
   odsazení obsahu 12 px = přesah 1,5 px na obě strany → mezera 24 px */
@media (max-width: 575.98px) { .row.vo-detail { --bs-gutter-x: 24px; } }
.ord-side { container-type: inline-size; container-name: ordside; }
.ord-side .btn { white-space: normal !important; min-width: 0; max-width: 100%; text-align: center; overflow-wrap: break-word; }
/* řádky podpisů: tlačítka se nesmí smáčknout (dřív se „Podepsat" lámalo po písmenech) — při nedostatku místa jdou pod popisek */
.ord-sigs > .d-flex { flex-wrap: wrap; gap: 6px; }
.ord-sigs > .d-flex > span.small { flex: 1 1 8rem; min-width: 0; }
.ord-sigs > .d-flex > .d-inline-flex { flex: 0 0 auto; margin-left: auto; }
.ord-sigs .btn { white-space: nowrap !important; }
.ord-top-actions .btn { min-height: 44px !important; }
@container ordside (max-width: 300px) {
  .ord-top-actions { grid-template-columns: 1fr; }
  .ord-side .btn.ord-next-btn { font-size: 15px !important; min-height: 50px !important; }
  .ord-price { flex-wrap: wrap; }
  .ord-price b { font-size: 22px; }
  .ord-side .ord-card .card-body { padding: 14px 14px !important; }
  .ord-side .btn { font-size: 14px !important; }
  /* Cena práce / Další výdaje vedle sebe se nevešly (pole zúžené na pár px) → pod sebe */
  #statusForm .row > .col-6 { flex: 0 0 100%; max-width: 100%; }
}
/* hlavička panelu Klient: „Editace klienta" při lupě 200 % vyjížděla z úzkého panelu → zalomit pod nadpis */
.vo-detail .order-summary-hl h6.d-flex { flex-wrap: wrap; gap: 6px; }
.vo-detail .order-summary-hl h6 .btn { white-space: normal !important; min-width: 0; max-width: 100%; }
/* patička fotky (datum + ikona úpravy) v úzké dlaždici zalomit, ať text nepřetéká */
.vo-detail .card-footer .d-flex { flex-wrap: wrap; }
.vo-detail .card-footer { overflow-wrap: anywhere; min-width: 0; }
.vo-detail .card-footer .d-flex > span { font-size: 13px !important; }   /* globální span 18 px přebíjel původních 0,75rem → datum se v dlaždici lámalo po číslicích */
/* tabulka dílů: název dílu se smí zalomit (globálně nowrap) → méně vodorovného posouvání na mobilu */
.vo-detail table.border td:first-child { white-space: normal !important; min-width: 9rem; overflow-wrap: anywhere; }
/* objednané díly: barevné ikony stavu ve světlém vzhledu (2,2–2,6 : 1 → ≥ 4,5 : 1) */
html[data-lg-theme="light"] .ord-req.is-pending i { color: #b45309; }
html[data-lg-theme="light"] .ord-req.is-ordered i { color: #0a66c2; }
html[data-lg-theme="light"] .ord-req.is-received i { color: #15803d; }
/* šipky řazení v záhlaví tabulek (⇅): 0,55 × průhlednost 0,9 = 3,9 : 1 */
.vo-detail .ts-arrow { opacity: 1 !important; }
/* Dotykové cíle ≥ 40 px (jen dotyk / úzký mobil): .btn-sm měla 33–35 px, ikona kalendáře u data 11×15 */
@media (pointer: coarse), (max-width: 575.98px) {
  :is(.vo-detail, #orderDocModal, #addPartModal, #orderReqModal, #uploadMediaModal, #priceResolveModal, #editOrderDatesModal, #editAttachmentDateModal,
      #shippingRequiredModal, #statusConfirmModal, #pickupSignModal, #repairSolutionModal, #stockAsPartModal, #editOrderFullModal, #editPartModal, #afterSaleInvoiceModal) .btn { min-height: 40px !important; }
  .vo-detail .btn-group-sm > .btn, .ord-sigs .btn { min-width: 40px; }
  :is(.vo-detail, #orderDocModal, #addPartModal, #orderReqModal, #uploadMediaModal, #priceResolveModal, #editOrderDatesModal, #editAttachmentDateModal,
      #shippingRequiredModal, #statusConfirmModal, #pickupSignModal, #repairSolutionModal, #stockAsPartModal, #editOrderFullModal, #editPartModal, #afterSaleInvoiceModal) .btn-close {
    width: 40px !important; height: 40px !important; flex: 0 0 40px; padding: 0 !important; box-sizing: border-box !important; background-size: 14px !important; }
  .vo-detail .ord-date-edit, .vo-detail .edit-attachment-date { display: inline-flex; align-items: center; justify-content: center; min-width: 40px; min-height: 40px; margin: -12px 0 -12px -4px; }
  .vo-detail .ord-date-edit i, .vo-detail .edit-attachment-date i { font-size: 15px !important; }
  .vo-detail .ord-media-del { min-width: 40px; min-height: 40px !important; padding: 0 !important; font-size: 14px !important; }
  .vo-detail .ord-head-code { min-height: 40px; }
  /* telefon a e-mail klienta (odkazy tel:/mailto:) měly 23 px na výšku → 40 px; záporný okraj
     -4 px drží řádek jen o 6 px vyšší a mezera mb-2 mezi řádky brání překryvu cílů */
  .vo-detail .osh-contact > a[href^="tel:"], .vo-detail .osh-contact > a[href^="mailto:"] {
    display: inline-flex; align-items: center; min-height: 40px; margin: -4px 0; vertical-align: middle; max-width: 100%; overflow-wrap: anywhere; }
}
</style>
    </div>
</div>

<!-- Modal Add Part -->
<div class="modal fade" id="addPartModal" tabindex="-1" data-bs-focus="false">
    <div class="modal-dialog">
        <div class="modal-content glass-card border-secondary text-white">
            <form id="addPartForm">
                <?php echo csrfField(); ?>
                <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title"><?php echo __('add_part_to_order'); ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label"><?php echo __('select_part_from_warehouse'); ?></label>
                        <select name="inventory_id" id="addPartInventory" class="form-select" required></select>
                        <div class="form-text text-white-75 small"><?php echo in_array(getCurrentStaffRole(), ['engineer', 'brigadnik'], true) ? __('search_part_hint_engineer') : 'Search by name, SKU, or price.'; ?></div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?php echo __('quantity'); ?></label>
                        <input type="number" name="quantity" class="form-control" value="1" min="1">
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo __('add'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if (crmCanRequestProcurement()): ?>
<!-- Objednat díl k zakázce (v4.0.0) → nákupní seznam, navázáno na zakázku -->
<div class="modal fade" id="orderReqModal" tabindex="-1" data-bs-focus="false">
    <div class="modal-dialog">
        <div class="modal-content glass-card border-secondary text-white">
            <form id="orderReqForm">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="order_id" value="<?php echo (int)$order['id']; ?>">
                <input type="hidden" name="supplier_key" id="orderReqSupplierKey" value="">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title"><i class="fas fa-cart-plus me-2 text-success"></i>Objednat díl k zakázce</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2" id="orderReqPickWrap">
                        <label class="form-label">Díl z katalogu dodavatelů</label>
                        <select name="inventory_id" id="orderReqPart" class="form-select"></select>
                        <div class="form-text text-white-75 small">Hledej podle modelu a dílu (např. „13 pro displej"). Nahoře jsou díly skladem u dodavatele a nejlevnější.</div>
                    </div>
                    <div class="order-req-info mb-3" id="orderReqInfo" hidden></div>
                    <div class="mb-3" id="orderReqManual" hidden>
                        <label class="form-label">Název dílu</label>
                        <input type="text" name="item_name" class="form-control" placeholder="např. Displej iPhone 13 Pro OLED">
                        <label class="form-label mt-2">Dodavatel</label>
                        <select class="form-select" id="orderReqManualSupplier">
                            <?php foreach (getSupplierCatalogs() as $__sk => $__sc): ?><option value="<?php echo e($__sk); ?>"><?php echo e($__sc['name'] ?? $__sk); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <button type="button" class="btn btn-link btn-sm p-0 mb-3" id="orderReqToggle">Díl v katalogu nenajdu — zadat ručně</button>
                    <div class="row g-2 mb-3">
                        <div class="col-4">
                            <label class="form-label"><?php echo __('quantity'); ?></label>
                            <input type="number" name="quantity" class="form-control" value="1" min="1">
                        </div>
                        <div class="col-8">
                            <label class="form-label">Kdy je potřeba</label>
                            <select name="priority" class="form-select">
                                <option value="today">Ještě dnes (spěchá)</option>
                                <option value="this_week" selected>Tento týden</option>
                                <option value="later">Později</option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Poznámka pro vedoucího <span class="text-white-50">(nepovinné)</span></label>
                        <input type="text" name="notes" class="form-control" placeholder="např. originál, ne kopie">
                    </div>
                    <?php if (isOrderStatusIn($status, 'new') || isOrderStatusIn($status, 'in_progress')): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="set_waiting" value="1" id="orderReqWaiting" checked>
                        <label class="form-check-label" for="orderReqWaiting">Přepnout zakázku na „Čeká na díl"</label>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-cart-plus me-1"></i>Objednat</button>
                </div>
            </form>
        </div>
    </div>
</div>
<style>
.order-req-info{padding:10px 12px;border-radius:10px;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.1);font-size:14px}
.order-req-info a{color:#7dbbff}
.oreq-opt b{font-weight:600}.oreq-opt small{display:block;opacity:.7;font-size:12px !important}
</style>
<?php endif; ?>

<!-- Modal Upload Media -->
<div class="modal fade" id="uploadMediaModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content glass-card border-secondary text-white">
            <form id="uploadMediaForm" enctype="multipart/form-data">
                <?php echo csrfField(); ?>
                <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                <input type="hidden" name="ui_lang" value="<?php echo e($ui_lang); ?>">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title"><?php echo __('upload_media'); ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label"><?php echo __('select_files'); ?></label>
                        <input type="file" name="files[]" class="form-control" multiple accept="image/*,video/*" required>
                    </div>
                    <div id="uploadProgress" class="progress d-none mb-3">
                        <div class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width: 100%"><?php echo __('uploading'); ?>...</div>
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo __('upload'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if (crmOrderPricePending($order)):
    $__prmFee = (float)($order['diag_fee'] ?? 0);
    $__prmLines = function_exists('crmGetOrderPriceLines') ? crmGetOrderPriceLines((int)$order['id']) : [];
?>
<!-- Stanovení ceny zakázky přijaté jen na diagnostiku (v4.5.0) -->
<div class="modal fade" id="priceResolveModal" tabindex="-1" aria-labelledby="priceResolveTitle">
    <div class="modal-dialog">
        <div class="modal-content glass-card border-secondary text-white">
            <form id="priceResolveForm" data-fee="<?php echo e((string)$__prmFee); ?>">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title" id="priceResolveTitle">Stanovit cenu zakázky</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3">Zakázka byla přijata jen na diagnostiku<?php echo $__prmFee > 0 ? ' (' . formatMoney($__prmFee) . ')' : ''; ?>. Jak dopadla?</p>
                    <div class="prm-opt">
                        <label class="prm-head">
                            <input type="radio" name="mode" value="repair">
                            <span class="prm-t"><span>Opravuje se</span></span>
                            <span class="prm-d">Klient s opravou souhlasí, nebo už je opravená.</span>
                        </label>
                        <div class="prm-more">
                            <label class="form-label mb-1" for="priceResolveAmount">Cena opravy celkem</label>
                            <div class="input-group">
                                <input type="number" id="priceResolveAmount" name="amount" class="form-control" step="1" min="1" inputmode="numeric">
                                <span class="input-group-text"><?php echo e(get_setting('currency', 'Kč')); ?></span>
                            </div>
                            <p class="prm-note">Celá částka, kterou klient za zakázku zaplatí. Diagnostika se pak zvlášť neúčtuje.</p>
                            <?php foreach ($__prmLines as $__pl): ?>
                            <p class="prm-note">Při příjmu domluveno: <?php echo e((string)$__pl['label']); ?> <?php echo ((float)$__pl['amount'] > 0 ? '+' : '') . formatMoney((float)$__pl['amount']); ?> — započítej do ceny.</p>
                            <?php endforeach; ?>
                            <div class="prm-warn" data-prm-warn hidden><b data-prm-warn-amount></b> je cena diagnostiky. Jestli tolik stojí i oprava, potvrď uložení ještě jednou.</div>
                        </div>
                    </div>
                    <?php if ($__prmFee > 0): ?>
                    <div class="prm-opt">
                        <label class="prm-head">
                            <input type="radio" name="mode" value="diag_only">
                            <span class="prm-t"><span>Bez opravy, jen diagnostika</span><span><?php echo formatMoney($__prmFee); ?></span></span>
                            <span class="prm-d">Neopravovalo se. Klient zaplatí jen diagnostiku.</span>
                        </label>
                    </div>
                    <?php endif; ?>
                    <div class="prm-opt prm-opt--small">
                        <label class="prm-head">
                            <input type="radio" name="mode" value="free">
                            <span class="prm-t"><span>Neúčtovat nic (záruka, reklamace, vstřícné gesto)</span><span><?php echo formatMoney(0); ?></span></span>
                        </label>
                    </div>
                    <div class="prm-err" data-prm-err role="alert" hidden></div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Zavřít</button>
                    <button type="submit" class="btn btn-success" data-prm-save>Uložit cenu</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
(function () {
    var form = document.getElementById('priceResolveForm');
    if (!form) { return; }
    var fee = Number(form.dataset.fee) || 0;
    var amount = document.getElementById('priceResolveAmount');
    var err = form.querySelector('[data-prm-err]'), warn = form.querySelector('[data-prm-warn]');
    var save = form.querySelector('[data-prm-save]');
    var confirmedFor = null;
    var mode = function () { var r = form.querySelector('input[name="mode"]:checked'); return r ? r.value : ''; };
    // main.js po kliknutí zamkne tlačítko („Ukládám…") — když neodesíláme nebo server odmítne, hned ho vrátit
    var unlock = function () { setTimeout(function () { if (form.__afxUnlock) { form.__afxUnlock(); } save.disabled = false; }, 0); };
    var fail = function (m) { err.textContent = m; err.hidden = !m; if (m) { unlock(); } };
    form.addEventListener('change', function (e) {
        if (e.target.name === 'mode') { fail(''); if (mode() === 'repair') { setTimeout(function () { try { amount.focus(); } catch (x) {} }, 30); } }
    });
    amount.addEventListener('input', function () { confirmedFor = null; warn.hidden = true; fail(''); });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var m = mode(), v = Number(amount.value);
        if (!m) { fail('Zvol, jak zakázka dopadla.'); return; }
        if (m === 'repair' && !(v > 0)) { fail('Zadej cenu opravy.'); try { amount.focus(); } catch (x) {} return; }
        if (m === 'repair' && fee > 0 && v === fee && confirmedFor !== v) {
            form.querySelector('[data-prm-warn-amount]').textContent = v.toLocaleString('cs-CZ') + ' Kč';
            warn.hidden = false; confirmedFor = v; unlock(); return;
        }
        var fd = new FormData();
        fd.append('csrf_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
        fd.append('order_id', '<?php echo (int)$order['id']; ?>');
        fd.append('mode', m);
        if (m === 'repair') { fd.append('amount', String(v)); }
        save.disabled = true;
        fetch('api/order_price_resolve.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (j && j.ok) {
                    try { sessionStorage.setItem('afx_payment_note', j.message || 'Cena je stanovená.'); sessionStorage.setItem('afx_payment_warn', '0'); } catch (x) {}
                    location.reload();
                    return;
                }
                fail((j && j.error) || 'Cenu se nepodařilo uložit.');
            })
            .catch(function () { fail('Cenu se nepodařilo uložit. Zkus to znovu.'); });
    });
}());
</script>
<?php endif; ?>
<script>
/* Server odmítl dokončení / výdej, protože zakázka nemá stanovenou cenu → otevřít okno. */
function afxPriceResolveOpen() {
    var el = document.getElementById('priceResolveModal');
    if (el && window.bootstrap) { bootstrap.Modal.getOrCreateInstance(el).show(); }
    else if (window.showAlert) { showAlert('Zakázka nemá stanovenou cenu. Načti stránku znovu a klikni na „Stanovit cenu“.'); }
}
</script>

<!-- Modal Edit Order Dates -->
<div class="modal fade" id="editOrderDatesModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content glass-card border-secondary text-white">
            <form id="editOrderDatesForm">
                <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title"><?php echo __('edit_order_dates'); ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label"><?php echo __('created_at'); ?></label>
                        <input type="datetime-local" name="created_at" class="form-control" value="<?php echo date('Y-m-d\TH:i', strtotime($order['created_at'])); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?php echo __('updated_at'); ?></label>
                        <input type="datetime-local" name="updated_at" class="form-control" value="<?php echo date('Y-m-d\TH:i', strtotime($order['updated_at'])); ?>">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo __('save'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Edit Attachment Date -->
<div class="modal fade" id="editAttachmentDateModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content glass-card border-secondary text-white">
            <form id="editAttachmentDateForm">
                <input type="hidden" name="attachment_id" id="edit_attachment_id">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title"><?php echo __('edit_upload_date'); ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label"><?php echo __('date_time'); ?></label>
                        <input type="datetime-local" name="created_at" id="edit_attachment_date" class="form-control">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo __('save'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
$(document).ready(function() {
    // „Vzít díl skenem QR" — ozbrojí tuto zakázku (30 min), pak stačí naskenovat QR na regálu
    $('#qrTakePartBtn').on('click', function () {
        var btn = this;
        $.post('api/qr_arm.php', {order_id: btn.dataset.orderId, csrf_token: $('meta[name="csrf-token"]').attr('content')}, function (d) {
            if (d && d.success) {
                showAlert('<i class="fas fa-qrcode me-1"></i> ' + d.message + ' Výdej se přidá k této zakázce (platí 30 minut).');
            } else {
                showAlert((d && d.message) || 'Chyba');
            }
        }, 'json').fail(function () {
            showAlert('Nepodařilo se připravit zakázku — obnov stránku a zkus to znovu.');
        });
    });

    // Po reloadu ukázat výsledek platební akce z výdeje (faktura/pokladna),
    // u varování (platba se nezapsala) výstražnou ikonou místo zelené.
    try {
        const __pn = sessionStorage.getItem('afx_payment_note');
        if (__pn) {
            const __pw = sessionStorage.getItem('afx_payment_warn') === '1';
            sessionStorage.removeItem('afx_payment_note');
            sessionStorage.removeItem('afx_payment_warn');
            showAlert((__pw ? '<i class="fas fa-triangle-exclamation me-1 text-warning"></i>' : '<i class="fas fa-money-bill-wave me-1 text-success"></i>') + __pn);
        }
    } catch (e) {}

    $('#statusForm').on('submit', function(e) {
        e.preventDefault();
        const form = $(this);
        const status = form.find('select[name="status"]').val();
        const shippingMethod = $('select[name="shipping_method"]').val();
        const collectedStatuses = <?php echo json_encode(getOrderStatusList('collected'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
        
        if (collectedStatuses.includes(status)) {
            // Výdej NEblokujeme na dopravě: když není zvolena, doplní se automaticky
            // „Osobní odběr" (Self Pickup) — umožní vydat z jakéhokoli stavu jedním krokem.
            const $shipForm = $('#shippingForm');
            if ($shipForm.length) {
                const $sel = $shipForm.find('select[name="shipping_method"]');
                if ($sel.length && (!$sel.val() || $sel.val() === '')) { $sel.val('Self Pickup'); }
                $.post('api/update_shipping.php', $shipForm.serialize(), function(res) {
                    // I kdyby uložení dopravy selhalo, výdej nezastavíme — stav se změní
                    // a API u „Vydáno" dopravu stejně doplní na Osobní odběr.
                    showStatusConfirmModal(form);
                }).fail(function() {
                    showStatusConfirmModal(form);
                });
            } else {
                // Formulář dopravy není (zakázka nebyla ve stavu „hotovo") → API doplní
                // způsob předání (Osobní odběr) samo při přechodu na „Vydáno".
                showStatusConfirmModal(form);
            }
        } else {
            showStatusConfirmModal(form);
        }
    });

    $('#nextStatusBtn').on('click', function() {
        const nextStatus = $(this).data('next-status');
        if (!nextStatus) return;
        const form = $('#statusForm');
        form.find('select[name="status"]').val(nextStatus);
        form.submit();
    });

    // Naskladnit zařízení ze zakázky jako díl na sklad dílů (admin + Boss) — okno s rozpisem + poznámkami
    $('#stockAsPartBtn').on('click', function() { $('#stockAsPartModal').modal('show'); });
    $('#stockAsPartConfirm').on('click', function() {
        var $btn = $(this);
        $btn.prop('disabled', true);
        $.post('api/stock_order_as_part.php', {
            order_id: <?php echo (int)$order['id']; ?>,
            csrf_token: '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>',
            part_name: $('#stockPartName').val(),
            quantity: $('#stockPartQty').val(),
            cost_price: $('#stockPartCost').val(),
            notes: $('#stockPartNotes').val()
        }, function(res) {
            if (res && res.success) {
                showAlert('<?php echo __('stock_as_part_done'); ?>: ' + (res.part_name || ''));
                setTimeout(function() { window.location.reload(); }, 900);
            } else {
                $btn.prop('disabled', false);
                showAlert('<?php echo __('error'); ?>: ' + (res && res.message ? res.message : '<?php echo __('stock_as_part_error'); ?>'));
            }
        }, 'json').fail(function() {
            $btn.prop('disabled', false);
            showAlert('<?php echo __('stock_as_part_error'); ?>');
        });
    });

    // ... existing scripts ...
    $('#editOrderDatesForm').on('submit', function(e) {
        e.preventDefault();
        $.post('api/update_order_dates.php', $(this).serialize(), function(res) {
            if(res.success) {
                location.reload();
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });

    $('.edit-attachment-date').on('click', function() {
        $('#edit_attachment_id').val($(this).data('id'));
        $('#edit_attachment_date').val($(this).data('date'));
        $('#editAttachmentDateModal').modal('show');
    });

    $('#editAttachmentDateForm').on('submit', function(e) {
        e.preventDefault();
        $.post('api/update_attachment_date.php', $(this).serialize(), function(res) {
            if(res.success) {
                location.reload();
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });

    // Initialize Fancybox 5
    if (typeof Fancybox !== 'undefined') {
        Fancybox.bind("[data-fancybox]", {
            dragToClose: false,
            Image: {
                zoom: true,
            },
        });
    }

    // Initialize Select2
    $('.select2-customer').select2({
        placeholder: "<?php echo __('search_client_placeholder'); ?>",
        allowClear: true,
        width: '100%'
    });

    const addPartStockOnly = <?php echo in_array(getCurrentStaffRole(), ['engineer', 'brigadnik'], true) ? '1' : '0'; ?>;

    $('#addPartInventory').select2({
        dropdownParent: $('#addPartModal'),
        placeholder: "<?php echo __('search_part_placeholder'); ?>",
        width: '100%',
        ajax: {
            url: 'api/search_catalog_items.php',
            dataType: 'json',
            delay: 250,
            data: function(params) {
                return { q: params.term || '', limit: 20, stock_only: addPartStockOnly };
            },
            processResults: function(data) {
                return {
                    results: (data.results || []).map(function(item) {
                        return {
                            id: item.id,
                            text: item.text,
                            part_name: item.part_name,
                            sku: item.sku || '',
                            quantity: item.quantity || 0,
                            sale_price: item.sale_price || 0,
                            supplier_key: item.supplier_key || ''
                        };
                    })
                };
            }
        }
    });

    $('#shippingForm').on('submit', function(e) {
        e.preventDefault();
        $.post('api/update_shipping.php', $(this).serialize(), function(res) {
            if(res.success) {
                showAlert('<?php echo __('shipping_updated'); ?>');
                location.reload();
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });

    $('select[name="shipping_method"]').on('change', function() {
        const method = $(this).val();
        if (['Zasilkovna', 'Ceska Posta', 'PPL', 'DPD', 'GLS'].includes(method)) {
            $('#shippingDetails').removeClass('d-none');
        } else {
            $('#shippingDetails').addClass('d-none');
        }
    });

    // ── Objednat díl k zakázce (v4.0.0) ──
    (function () {
        var $sel = $('#orderReqPart');
        if (!$sel.length) return;
        function esc(x) { return $('<div>').text(x == null ? '' : String(x)).html(); }
        $sel.select2({
            dropdownParent: $('#orderReqModal'),
            placeholder: 'Hledej díl… (např. 13 pro displej)',
            width: '100%',
            minimumInputLength: 2,
            ajax: {
                url: 'api/search_catalog_items.php',
                dataType: 'json',
                delay: 250,
                data: function (p) { return { q: p.term || '', limit: 30, for_order: 1 }; },
                processResults: function (d) { return { results: d.results || [] }; }
            },
            templateResult: function (it) {
                if (!it.id) return it.text;
                var price = it.price > 0 ? new Intl.NumberFormat('cs-CZ', { maximumFractionDigits: 0 }).format(it.price) + ' Kč' : 'cena neověřena';
                return $('<div class="oreq-opt"><b>' + esc(it.part_name) + '</b><small>' + esc(it.supplier) + ' · ' + price
                    + (it.availability ? ' · ' + esc(it.availability) : '') + (it.in_stock_here > 0 ? ' · u nás skladem ' + it.in_stock_here + ' ks' : '') + '</small></div>');
            },
            templateSelection: function (it) { return it.part_name ? it.part_name + ' — ' + (it.supplier || '') : it.text; }
        });
        $sel.on('select2:select', function (e) {
            var it = e.params.data;
            $('#orderReqSupplierKey').val(it.supplier_key || '');
            var price = it.price > 0 ? new Intl.NumberFormat('cs-CZ', { maximumFractionDigits: 0 }).format(it.price) + ' Kč' : 'cena neověřena';
            $('#orderReqInfo').prop('hidden', false).html('<b>' + esc(it.supplier) + '</b> · ' + price + (it.checked ? ' <span class="text-white-50">(ověřeno ' + esc(it.checked) + ')</span>' : '')
                + (it.availability ? '<br>' + esc(it.availability) : '')
                + (it.in_stock_here > 0 ? '<br><span class="text-warning">Pozor: u nás je skladem ' + it.in_stock_here + ' ks — možná ho stačí vzít ze skladu.</span>' : '')
                + (it.url ? '<br><a href="' + esc(it.url) + '" target="_blank" rel="noopener">Otevřít u dodavatele ↗</a>' : ''));
        });
        $('#orderReqToggle').on('click', function () {
            var manual = $('#orderReqManual').prop('hidden');
            $('#orderReqManual').prop('hidden', !manual);
            $('#orderReqPickWrap, #orderReqInfo').prop('hidden', manual);
            if (manual) { $sel.val(null).trigger('change'); $('#orderReqInfo').html(''); }
            else { $('#orderReqManual [name=item_name]').val(''); }   // zpět na katalog: ruční název nesmí přepsat vybraný díl
            $(this).text(manual ? 'Vybrat z katalogu' : 'Díl v katalogu nenajdu — zadat ručně');
        });
        $('#orderReqForm').on('submit', function (e) {
            e.preventDefault();
            var manual = !$('#orderReqManual').prop('hidden');
            if (manual) {
                if (!$.trim($(this).find('[name=item_name]').val())) { showAlert('Napiš název dílu.'); return; }
                $('#orderReqSupplierKey').val($('#orderReqManualSupplier').val());
            } else if (!$sel.val()) { showAlert('Vyber díl z katalogu, nebo ho zadej ručně.'); return; }
            else { $(this).find('[name=item_name]').val(''); }
            var $b = $(this).find('button[type=submit]').prop('disabled', true);
            $.post('api/procurement_request.php', $(this).serialize())
                .done(function (res) {
                    if (res && res.success) { showAlert('Díl je na nákupním seznamu' + (res.waiting_set ? ', zakázka čeká na díl.' : '.')); setTimeout(function () { location.reload(); }, 700); }
                    else { $b.prop('disabled', false); showAlert('<?php echo __('error'); ?>: ' + ((res && res.message) || '')); }
                })
                .fail(function (x) { $b.prop('disabled', false); var m = ''; try { m = JSON.parse(x.responseText).message; } catch (er) {} showAlert('<?php echo __('error'); ?>: ' + (m || x.status)); });
        });
    })();

    $('#addPartForm').on('submit', function(e) {
        e.preventDefault();
        const $form = $(this);
        $.post('api/add_order_item.php', $form.serialize(), function(res) {
            if(res.success) {
                if (res.message) {
                    showAlert(res.message);
                }
                setTimeout(function() {
                    location.reload();
                }, res.auto_procurement_queued ? 900 : 200);
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });

    $('#editPartForm').on('submit', function(e) {
        e.preventDefault();
        $.post('api/update_order_item.php', $(this).serialize(), function(res) {
            if(res.success) {
                location.reload();
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });

    $('#uploadMediaForm').on('submit', function(e) {
        e.preventDefault();
        var formData = new FormData(this);
        $('#uploadProgress').removeClass('d-none');
        
        $.ajax({
            url: 'api/upload_media.php',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function(res) {
                $('#uploadProgress').addClass('d-none');
                if (res.success) {
                    showAlert('<?php echo __('files_uploaded'); ?>' + res.count);
                    location.reload();
                } else {
                    showAlert('<?php echo __('error'); ?>: ' + res.message);
                }
            },
            error: function() {
                $('#uploadProgress').addClass('d-none');
                showAlert('<?php echo __('upload_error'); ?>');
            }
        });
    });

    // Full Edit Form AJAX
    $('#editOrderFullForm').on('submit', function(e) {
        e.preventDefault();
        const btn = $(this).find('button[type="submit"]');
        const oldHtml = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> <?php echo __('saving'); ?>...');
        
        $.post('api/update_order_full.php', $(this).serialize(), function(res) {
            if(res.success) {
                if (window.afxDraft) afxDraft.clearKey('order-<?php echo (int)$order['id']; ?>-full');
                // Upozornění (např. „díl nebyl skladem") přežije reload přes
                // sessionStorage — jinak by zmizelo dřív, než ho někdo přečte.
                if (res.message) {
                    try {
                        sessionStorage.setItem('afx_payment_note', res.message);
                        sessionStorage.setItem('afx_payment_warn', '1');
                    } catch (e) {}
                }
                location.reload();
            } else {
                btn.prop('disabled', false).html(oldHtml);
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        }).fail(function(xhr) {
            btn.prop('disabled', false).html(oldHtml);
            const msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : '<?php echo __('network_error'); ?>';
            showAlert(msg);
        });
    });

    // Initialize Select2 in modal
    $('.select2-modal').select2({
        dropdownParent: $('#editOrderFullModal'),
        width: '100%'
    });

    $('.select2-tags-modal').select2({
        dropdownParent: $('#editOrderFullModal'),
        tags: true,
        width: '100%'
    });

    // Klient v editaci: AJAX vyhledávání přes VŠECHNY zákazníky (ne jen 500),
    // aktuální klient je předvybraný. Zabraňuje tichému přepisu na prvního v seznamu.
    var $custEdit = $('.select2-customer-edit');
    if ($custEdit.length) {
        $custEdit.select2({
            dropdownParent: $('#editOrderFullModal'),
            width: '100%',
            placeholder: $custEdit.data('placeholder') || 'Hledat klienta…',
            allowClear: false,
            minimumInputLength: 0,
            ajax: {
                url: 'api/search_customers.php',
                dataType: 'json',
                delay: 250,
                data: function(params) { return { q: params.term, page: params.page || 1 }; },
                processResults: function(data, params) {
                    params.page = params.page || 1;
                    return { results: data.results, pagination: { more: data.pagination.more } };
                }
            }
        });
    }
});

function deletePart(id) {
    showConfirm('<?php echo __('confirm_delete_part'); ?>', function() {
        $.post('api/delete_order_item.php', {id: id, csrf_token: '<?php echo $_SESSION['csrf_token'] ?? ''; ?>'}, function(res) {
            if (res.success) {
                location.reload();
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });
}

function openEditPartModal(item) {
    $('#edit_item_id').val(item.id);
    $('#edit_item_name').val(item.part_name);
    $('#edit_item_quantity').val(item.quantity);
    $('#edit_item_price').val(item.price);
    
    var editModal = new bootstrap.Modal(document.getElementById('editPartModal'));
    editModal.show();
}


function deleteMedia(id) {
    if (typeof showConfirm !== 'function') {
        if (confirm('<?php echo __('confirm_delete_file'); ?>')) {
            $.post('api/delete_media.php', {id: id, csrf_token: '<?php echo $_SESSION['csrf_token'] ?? ''; ?>'}, function(res) {
                if (res.success) $('#media-item-' + id).fadeOut();
                else alert('<?php echo __('error'); ?>: ' + res.message);
            });
        }
        return;
    }
    showConfirm('<?php echo __('confirm_delete_file'); ?>', function() {
        $.post('api/delete_media.php', {id: id, csrf_token: '<?php echo $_SESSION['csrf_token'] ?? ''; ?>'}, function(res) {
            if (res.success) {
                $('#media-item-' + id).fadeOut();
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });
}

// Show animated modal when shipping method is required for Collected status
function showShippingRequiredModal() {
    const modal = $('#shippingRequiredModal');
    modal.modal('show');
    
    // Add shake animation
    setTimeout(function() {
        modal.find('.modal-content').addClass('animate-shake');
        setTimeout(function() {
            modal.find('.modal-content').removeClass('animate-shake');
        }, 600);
    }, 100);
}

// Show status confirmation modal with animation
function showStatusConfirmModal(form) {
    const modal = $('#statusConfirmModal');
    const status = form.find('select[name="status"]').val();
    const statusLabels = <?php echo json_encode(getOrderStatusOptions(true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
    
    $('#confirmStatusText').text(statusLabels[status] || status);
    modal.modal('show');
    
    // Add pulse animation
    setTimeout(function() {
        modal.find('.modal-content').addClass('animate-pulse');
        setTimeout(function() {
            modal.find('.modal-content').removeClass('animate-pulse');
        }, 500);
    }, 100);
    
    // Handle confirm button
    $('#confirmStatusBtn').off('click').on('click', function() {
        const btn = $(this);
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ...');

        let __data = form.serialize();

        $.post('api/update_order_status.php', __data, function(raw) {
            let res = null;
            try {
                res = (typeof raw === 'string') ? JSON.parse(raw) : raw;
            } catch (e) {
                res = null;
            }

            if (res && res.success) {
                modal.modal('hide');
                if (res.payment_note) {
                    // krátce ukázat výsledek platební akce (faktura odeslána / hotovost v kase)
                    try {
                        sessionStorage.setItem('afx_payment_note', res.payment_note);
                        sessionStorage.setItem('afx_payment_warn', res.payment_warning ? '1' : '0');
                    } catch (e) {}
                }
                location.reload();
                return;
            }

            btn.prop('disabled', false).html('<i class="fas fa-check me-2"></i><?php echo __("confirm"); ?>');
            // v4.2.0: výdej bez podpisu klienta server odmítne → nechat podepsat a dokončit
            if (res && res.code === 'price_pending') { modal.modal('hide'); afxPriceResolveOpen(); return; }
            if (res && res.code === 'pickup_signature_required') { modal.modal('hide'); showPickupSignModal(form, res, ''); return; }
            if (res && res.code === 'repair_solution_required') {
                // Chybí „Provedená oprava" → rovnou nabídnout doplnění a přechod dokončit.
                modal.modal('hide');
                showRepairSolutionModal(form);
                return;
            }
            if (res && res.message) {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            } else if (typeof raw === 'string' && raw.trim() !== '') {
                showAlert('<?php echo __('error'); ?>: ' + raw.trim());
            } else {
                showAlert('<?php echo __('error'); ?>');
            }
        }).fail(function(xhr) {
            btn.prop('disabled', false).html('<i class="fas fa-check me-2"></i><?php echo __("confirm"); ?>');
            const text = (xhr && xhr.responseText) ? xhr.responseText : '';
            showAlert('<?php echo __('error'); ?>' + (text ? ': ' + text : ''));
        });
    });
}

// „Provedená oprava" chybí → modal s textareou; po vyplnění se stavový přechod
// pošle znovu i s repair_solution (API ho uloží a stav změní v jednom kroku).
function showRepairSolutionModal(form) {
    const m = $('#repairSolutionModal');
    m.modal('show');
    setTimeout(function() { $('#repairSolutionInput').trigger('focus'); }, 300);
    $('#repairSolutionInput').off('input').on('input', function() { $(this).removeClass('is-invalid'); });
    $('#repairSolutionSaveBtn').off('click').on('click', function() {
        const val = ($('#repairSolutionInput').val() || '').trim();
        if (!val) { $('#repairSolutionInput').addClass('is-invalid').trigger('focus'); return; }
        const btn = $(this);
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ...');
        let __data = form.serialize() + '&repair_solution=' + encodeURIComponent(val);
        $.post('api/update_order_status.php', __data, function(raw) {
            let res = null;
            try { res = (typeof raw === 'string') ? JSON.parse(raw) : raw; } catch (e) { res = null; }
            if (res && res.success) {
                if (res.payment_note) {
                    // výsledek platební akce (nebo varování) ukázat až po reloadu
                    try {
                        sessionStorage.setItem('afx_payment_note', res.payment_note);
                        sessionStorage.setItem('afx_payment_warn', res.payment_warning ? '1' : '0');
                    } catch (e) {}
                }
                location.reload();
                return;
            }
            btn.prop('disabled', false).html('<i class="fas fa-check me-2"></i><?php echo __("confirm"); ?>');
            if (res && res.code === 'price_pending') { m.modal('hide'); afxPriceResolveOpen(); return; }
            if (res && res.code === 'pickup_signature_required') { m.modal('hide'); showPickupSignModal(form, res, val); return; }
            showAlert('<?php echo __('error'); ?>' + ((res && res.message) ? ': ' + res.message : ''));
        }).fail(function() {
            btn.prop('disabled', false).html('<i class="fas fa-check me-2"></i><?php echo __("confirm"); ?>');
            showAlert('<?php echo __('error'); ?>');
        });
    });
}

/* PODPIS KLIENTA PŘI PŘEVZETÍ jako součást výdeje (v4.2.0). Server výdej bez podpisu
   odmítne (pickup_signature_required); tady se podpis dožene — na této obrazovce,
   nebo na podpisovém tabletu — a stavový přechod se pošle znovu. Vedení smí výdej
   bez podpisu výslovně odůvodnit (zapíše se do historie zakázky). */
function showPickupSignModal(form, res, repairSolution) {
    const m = $('#pickupSignModal');
    const who = [res.order_label, res.customer, res.device].filter(Boolean).join(' · ');
    $('#pickupSignWho').text(who);
    $('#pickupSignOverrideWrap').toggle(!!res.can_override);
    // .d-grid má !important → jQuery hide() by ho nepřebil; přepíná se třída
    const btnsShow = function () { $('#pickupSignBtns').addClass('d-grid').removeClass('d-none'); $('#pickupSignWait').hide(); };
    const btnsHide = function () { $('#pickupSignBtns').removeClass('d-grid').addClass('d-none'); $('#pickupSignWait').show(); };
    btnsShow();
    $('#pickupSignMsg').hide().text('');
    m.modal('show');
    // fokus do okna, ať funguje Escape i klávesnice (jinak zůstane na <body>)
    m.off('shown.bs.modal').on('shown.bs.modal', function () { $('#pickupSignHere').trigger('focus'); });

    const finish = function (reason) {
        let __data = form.serialize();
        if (repairSolution) { __data += '&repair_solution=' + encodeURIComponent(repairSolution); }
        if (reason) { __data += '&no_signature_reason=' + encodeURIComponent(reason); }
        $.post('api/update_order_status.php', __data, function(raw) {
            let r = null;
            try { r = (typeof raw === 'string') ? JSON.parse(raw) : raw; } catch (e) { r = null; }
            if (r && r.success) {
                try {
                    const note = (reason ? 'Vydáno bez podpisu klienta (důvod zapsán do historie). ' : 'Podpis klienta uložen, zakázka vydána. ') + (r.payment_note || '');
                    sessionStorage.setItem('afx_payment_note', note.trim());
                    sessionStorage.setItem('afx_payment_warn', (r.payment_warning || reason) ? '1' : '0');
                } catch (e) {}
                location.reload();
                return;
            }
            m.modal('hide');
            showAlert('<?php echo __('error'); ?>' + ((r && r.message) ? ': ' + r.message : ''));
        }).fail(function() { m.modal('hide'); showAlert('<?php echo __('error'); ?>'); });
    };

    // podpis přímo tady (iPad / dotykový displej u pultu)
    $('#pickupSignHere').off('click').on('click', function() {
        m.modal('hide');
        afxSignaturePad({
            title: '<?php echo __('sign_pad_title_pickup'); ?>',
            subtitle: who,
            terms: '<?php echo __('sign_terms_pickup'); ?>',
            onSave: function (dataUrl) {
                var fd = new FormData();
                fd.append('order_id', '<?php echo (int)$order['id']; ?>');
                fd.append('sig_type', 'vydej');
                fd.append('image', dataUrl);
                fd.append('csrf_token', '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>');
                fetch('api/save_signature.php', { method: 'POST', body: fd })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        if (j.ok) { finish(''); }
                        else { showAlert('Podpis se neuložil: ' + (j.error || 'chyba') + ' — zakázka zůstává nevydaná.'); }
                    })
                    .catch(function () { showAlert('Chyba spojení — podpis se neuložil, zakázka zůstává nevydaná.'); });
            },
            onCancel: function () { showAlert('Bez podpisu klienta při převzetí zakázku vydat nejde.'); }
        });
    });

    // podpis na tabletu: požadavek → čekání → po podpisu dokončit výdej
    $('#pickupSignTablet').off('click').on('click', function() {
        var fd = new FormData();
        fd.append('action', 'create');
        fd.append('order_id', '<?php echo (int)$order['id']; ?>');
        fd.append('sig_type', 'vydej');
        fd.append('csrf_token', '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>');
        fetch('api/request_signature.php', { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j.ok) { $('#pickupSignMsg').text(j.error || 'Chyba').show(); return; }
                var reqId = j.request_id;
                btnsHide();
                var iv = setInterval(function () {
                    fetch('api/request_signature.php?check=' + reqId, { cache: 'no-store' })
                        .then(function (r) { return r.json(); })
                        .then(function (c) {
                            if (c.status === 'done') { clearInterval(iv); $('#pickupSignWait').html('<i class="fas fa-check me-1"></i>Podepsáno — dokončuji výdej…'); finish(''); }
                            else if (c.status === 'cancelled' || c.status === 'missing') {
                                clearInterval(iv);
                                btnsShow();
                                $('#pickupSignMsg').text('Podpis na tabletu neproběhl (zrušeno nebo vypršelo) — zakázka zůstává nevydaná.').show();
                            }
                        }).catch(function () {});
                }, 3000);
                $('#pickupSignCancel').off('click').on('click', function () {
                    clearInterval(iv);
                    var cf = new FormData();
                    cf.append('action', 'cancel'); cf.append('request_id', reqId);
                    cf.append('csrf_token', '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>');
                    fetch('api/request_signature.php', { method: 'POST', body: cf }).finally(function () { btnsShow(); });
                });
                m.off('hidden.bs.modal').on('hidden.bs.modal', function () { clearInterval(iv); });
            })
            .catch(function () { $('#pickupSignMsg').text('Chyba spojení').show(); });
    });

    // vedení: výdej bez podpisu s důvodem (např. zařízení převzala třetí osoba, klient odmítl)
    $('#pickupSignOverride').off('click').on('click', function() {
        const reason = prompt('Důvod výdeje BEZ podpisu klienta (zapíše se do historie zakázky):');
        if (reason === null) { return; }
        if (!reason.trim()) { alert('Bez důvodu to nejde.'); return; }
        m.modal('hide');
        finish(reason.trim());
    });
}

// Go to shipping section
function goToShipping() {
    $('#shippingRequiredModal').modal('hide');
    // Scroll to shipping form and highlight it
    $('html, body').animate({
        scrollTop: $('#shippingForm').offset().top - 100
    }, 500);
    
    // Highlight shipping method dropdown
    $('select[name="shipping_method"]').addClass('border-danger border-2');
    setTimeout(function() {
        $('select[name="shipping_method"]').focus();
    }, 600);
}

function deleteOrder(id) {
    showConfirm('<?php echo __('confirm_delete_order_full'); ?>', function() {
        $.post('api/delete_order.php', {id: id, csrf_token: '<?php echo $_SESSION['csrf_token'] ?? ''; ?>'}, function(res) {
            if (res.success) {
                showAlert('<?php echo __('order_deleted'); ?>');
                window.location.href = 'orders.php';
            } else {
                showAlert('<?php echo __('error'); ?>: ' + res.message);
            }
        });
    });
}
</script>

<!-- Shipping Required Modal (Animated) -->
<div class="modal fade" id="shippingRequiredModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content glass-card border-warning border-3 text-white">
            <div class="modal-header bg-warning bg-opacity-25 border-bottom-0">
                <h5 class="modal-title"><i class="fas fa-exclamation-triangle me-2 text-warning"></i><?php echo __('shipping_required_title'); ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center py-4">
                <div class="mb-4">
                    <i class="fas fa-shipping-fast fa-4x text-warning mb-3 animate-bounce"></i>
                </div>
                <h5><?php echo __('before_status_collected'); ?></h5>
                <p class="text-white-75 mb-0"><?php echo __('shipping_required_msg'); ?></p>
            </div>
            <div class="modal-footer border-top-0 justify-content-center">
                <button type="button" class="btn btn-warning px-4" onclick="goToShipping()">
                    <i class="fas fa-truck me-2"></i><?php echo __('specify_shipping'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Status Confirm Modal (Animated) -->
<div class="modal fade" id="statusConfirmModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content glass-card border-success border-2 text-white">
            <div class="modal-header bg-success bg-opacity-10 border-bottom-0">
                <h5 class="modal-title"><i class="fas fa-check-circle me-2 text-success"></i><?php echo __('confirm_title'); ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center py-4">
                <div class="mb-3">
                    <i class="fas fa-clipboard-check fa-3x text-success"></i>
                </div>
                <p class="mb-0"><?php echo __('change_status_prompt'); ?></p>
                <h4 class="text-success mt-2" id="confirmStatusText"></h4>
            </div>
            <div class="modal-footer border-top-0 justify-content-center">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                <button type="button" class="btn btn-success px-4" id="confirmStatusBtn">
                    <i class="fas fa-check me-2"></i><?php echo __('confirm'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Podpis klienta při převzetí je podmínkou výdeje (v4.2.0) — podpis zde / na tabletu, pak se výdej dokončí -->
<div class="modal fade" id="pickupSignModal" tabindex="-1">
    <style>
    /* tlačítka se zalamují (mobil 375 px je jinak přetékala), čekací řádek drží pohromadě */
    #pickupSignModal .btn { white-space: normal !important; min-width: 0; }   /* globální .btn má nowrap !important */
    #pickupSignModal #pickupSignBtns { min-width: 0; }
    #pickupSignModal #pickupSignWait { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; }
    </style>
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content glass-card border-info border-2 text-white">
            <div class="modal-header bg-info bg-opacity-10 border-bottom-0">
                <h5 class="modal-title"><i class="fas fa-signature me-2 text-info"></i>Podpis klienta při převzetí</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-1">Zakázku nejde vydat bez podpisu klienta. Nechte klienta podepsat převzetí — výdej se pak dokončí sám.</p>
                <div class="small text-white-75 mb-3" id="pickupSignWho"></div>
                <div id="pickupSignBtns" class="d-grid gap-2">
                    <button type="button" class="btn btn-info fw-semibold" id="pickupSignHere"><i class="fas fa-pen-nib me-2"></i>Podepsat zde (na této obrazovce)</button>
                    <button type="button" class="btn btn-outline-light" id="pickupSignTablet"><i class="fas fa-tablet-screen-button me-2"></i>Poslat na podpisový tablet</button>
                    <div id="pickupSignOverrideWrap" class="text-center pt-1" style="display:none;">
                        <button type="button" class="btn btn-sm btn-link text-warning" id="pickupSignOverride">Vydat bez podpisu (jen vedení, s důvodem)</button>
                    </div>
                </div>
                <div id="pickupSignWait" class="text-info small" style="display:none;">
                    <span class="spinner-border spinner-border-sm"></span><span>Čeká se na podpis na tabletu…</span>
                    <a href="javascript:void(0)" id="pickupSignCancel" class="text-white-75 text-nowrap">✕ zrušit</a>
                </div>
                <div id="pickupSignMsg" class="small text-warning mt-2" style="display:none;"></div>
            </div>
        </div>
    </div>
</div>

<!-- „Provedená oprava" je povinná před dokončením/výdejem — doplnění přímo při změně stavu -->
<div class="modal fade" id="repairSolutionModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content glass-card border-warning border-2 text-white">
            <div class="modal-header bg-warning bg-opacity-10 border-bottom-0">
                <h5 class="modal-title"><i class="fas fa-screwdriver-wrench me-2 text-warning"></i><?php echo __('repair_solution'); ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="small text-white-75 mb-2"><?php echo __('repair_solution_required'); ?></div>
                <textarea id="repairSolutionInput" class="form-control" rows="4" placeholder="<?php echo e(__('repair_solution_ph')); ?>"></textarea>
            </div>
            <div class="modal-footer border-top-0 justify-content-center">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                <button type="button" class="btn btn-warning px-4" id="repairSolutionSaveBtn">
                    <i class="fas fa-check me-2"></i><?php echo __('confirm'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<?php if (hasPermission('admin_access')): ?>
<!-- Naskladnit jako díl — okno s rozpisem dílů zakázky + poznámkami (admin + Boss) -->
<div class="modal fade" id="stockAsPartModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content glass-card border-warning border-2 text-white">
            <div class="modal-header bg-warning bg-opacity-10 border-bottom-0">
                <h5 class="modal-title"><i class="fas fa-boxes-stacked me-2 text-warning"></i><?php echo __('stock_as_part'); ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="small text-white-75 mb-3"><?php echo __('stock_as_part_hint'); ?></div>
                <?php if (!empty($order_items)): ?>
                <div class="mb-3 p-2 rounded" style="background:rgba(255,255,255,.05);">
                    <div class="fw-medium small mb-1"><i class="fas fa-list-ul me-1 text-info"></i><?php echo __('stock_as_part_order_parts'); ?></div>
                    <ul class="small text-white-75 mb-0 ps-3">
                        <?php foreach ($order_items as $it): ?>
                            <li><?php echo htmlspecialchars($it['part_name']); ?> — <?php echo (int)$it['quantity']; ?> ks</li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
                <div class="mb-2">
                    <label class="form-label mb-1"><?php echo __('part_name'); ?></label>
                    <input type="text" id="stockPartName" class="form-control" value="<?php echo htmlspecialchars(preg_replace('/\s+/', ' ', trim(((string)($order['device_brand'] ?? '')) . ' ' . ((string)($order['device_model'] ?? ''))))); ?>">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label mb-1"><?php echo __('quantity'); ?></label>
                        <input type="number" id="stockPartQty" class="form-control" value="1" min="1" step="1">
                    </div>
                    <div class="col-6">
                        <label class="form-label mb-1"><?php echo __('cost_price'); ?></label>
                        <div class="input-group">
                            <input type="number" id="stockPartCost" class="form-control" value="<?php echo (int)round((float)($order['final_cost'] ?: $order['estimated_cost'] ?: 0)); ?>" step="1">
                            <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                        </div>
                    </div>
                </div>
                <div class="mb-1">
                    <label class="form-label mb-1"><?php echo __('stock_as_part_notes'); ?></label>
                    <textarea id="stockPartNotes" class="form-control" rows="3" placeholder="<?php echo e(__('stock_as_part_notes_ph')); ?>"></textarea>
                </div>
            </div>
            <div class="modal-footer border-top-0">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                <button type="button" class="btn btn-warning" id="stockAsPartConfirm"><i class="fas fa-boxes-stacked me-2"></i><?php echo __('stock_as_part'); ?></button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Full Edit Order Modal -->
<div class="modal fade" id="editOrderFullModal" tabindex="-1" data-bs-focus="false">
    <div class="modal-dialog modal-xl">
        <div class="modal-content glass-card border-secondary text-white">
            <form id="editOrderFullForm" enctype="multipart/form-data" data-draft-key="order-<?php echo (int)$order['id']; ?>-full">
                <?php echo csrfField(); ?>
                <input type="hidden" name="order_id" value="<?php echo $order['id']; ?>">
                <input type="hidden" name="ui_lang" value="<?php echo e($ui_lang); ?>">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title"><?php echo __('edit_order_title'); ?> <?php echo e(orderDisplayCode($order)); ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-12">
                            <label class="form-label"><?php echo __('client'); ?></label>
                            <select name="customer_id" class="form-select select2-customer-edit" data-placeholder="<?php echo __('search_client_placeholder'); ?>" <?php echo $__canEditCustomer ? '' : 'disabled'; ?>>
                                <?php foreach($customers_list as $cl):
                                    // předvyplněná (vybraná) položka = aktuální klient zakázky; ostatní se dohledají AJAXem
                                    $clFirst = in_array(trim((string)$cl['first_name']), ['-','–','—'], true) ? '' : trim((string)$cl['first_name']);
                                    $clLast  = in_array(trim((string)$cl['last_name']),  ['-','–','—'], true) ? '' : trim((string)$cl['last_name']);
                                    $clLabel = trim($clFirst . ' ' . $clLast);
                                    if (trim((string)$cl['phone']) !== '') { $clLabel .= ' (' . $cl['phone'] . ')'; }
                                ?>
                                    <option value="<?php echo (int)$cl['id']; ?>" selected>
                                        <?php echo htmlspecialchars($clLabel !== '' ? $clLabel : ('#' . (int)$cl['id'])); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text"><i class="fas fa-history me-1"></i>Změna klienta se zaznamenává do historie jako „ručně změněno".</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('brand'); ?></label>
                            <select name="device_brand" class="form-select select2-tags-modal">
                                <?php
                                // PAST „prvního vybraného": značka zakázky (volný text z wizardu)
                                // nemusí být v číselníku → bez selected by spadla na první ('Acer')
                                // a uložení by ji tiše přepsalo. Aktuální značku vždy doplníme.
                                require_once __DIR__ . '/includes/product_catalog.php';
                                $__brands = crmOrderBrands();   // číselník + sklad + zapamatované z příjmu
                                $__curBrand = trim((string)($order['device_brand'] ?? ''));
                                if ($__curBrand !== '' && !in_array($__curBrand, $__brands, true)) { array_unshift($__brands, $__curBrand); }
                                foreach($__brands as $brand): ?>
                                    <option value="<?php echo htmlspecialchars($brand); ?>" <?php echo ($brand === $__curBrand) ? 'selected' : ''; ?>><?php echo htmlspecialchars($brand); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('device_model'); ?></label>
                            <input type="text" name="device_model" class="form-control" value="<?php echo htmlspecialchars($order['device_model']); ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('device_type'); ?></label>
                            <select name="device_type" class="form-select">
                                <option value="Phone" <?php echo ($order['device_type'] == 'Phone') ? 'selected' : ''; ?>><?php echo __('phone_type'); ?></option>
                                <option value="Notebook" <?php echo ($order['device_type'] == 'Notebook') ? 'selected' : ''; ?>><?php echo __('notebook_type'); ?></option>
                                <?php /* PC a HDD nabízí průvodce Nové zakázky — bez nich se tu typ tiše přepsal na Telefon */ ?>
                                <option value="PC" <?php echo ($order['device_type'] == 'PC') ? 'selected' : ''; ?>>🖥️ <?php echo __('PC'); ?></option>
                                <option value="Tablet" <?php echo ($order['device_type'] == 'Tablet') ? 'selected' : ''; ?>><?php echo __('tablet_type'); ?></option>
                                <option value="HDD" <?php echo ($order['device_type'] == 'HDD') ? 'selected' : ''; ?>>💾 <?php echo __('HDD'); ?></option>
                                <option value="Other" <?php echo ($order['device_type'] == 'Other') ? 'selected' : ''; ?>><?php echo __('other_type'); ?></option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('technician'); ?></label>
                            <?php /* Od 1.6.1: povoleno všem, všichni aktivní technici
                                     (prázdná volba = beze změny — update_order_full nechá aktuálního) */ ?>
                            <select name="technician_id" class="form-select">
                                <option value=""><?php echo __('choose_option'); ?></option>
                                <?php foreach($techs as $t): ?>
                                    <option value="<?php echo $t['id']; ?>" <?php if($order['technician_id']==$t['id']) echo 'selected'; ?>>
                                        <?php echo htmlspecialchars($t['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('priority'); ?></label>
                            <select name="priority" class="form-select">
                                <?php $curPriority = normalizeOrderPriority($order['priority'] ?? 'Normal'); ?>
                                <?php foreach (getOrderPriorityOptions() as $prioValue => $prioLabel): ?>
                                    <option value="<?php echo e($prioValue); ?>" <?php echo ($curPriority === $prioValue) ? 'selected' : ''; ?>><?php echo $prioValue === 'High' ? '🔥 ' : ''; ?><?php echo e($prioLabel); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('warranty_type'); ?></label>
                            <select name="order_type" class="form-select">
                                <option value="Non-Warranty" <?php echo ($order['order_type'] == 'Non-Warranty') ? 'selected' : ''; ?>><?php echo __('paid_repair'); ?></option>
                                <option value="Warranty" <?php echo ($order['order_type'] == 'Warranty') ? 'selected' : ''; ?>><?php echo __('warranty_repair'); ?></option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('serial'); ?></label>
                            <input type="text" name="serial_number" class="form-control" value="<?php echo htmlspecialchars($order['serial_number'] ?? ''); ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('serial_2'); ?></label>
                            <input type="text" name="serial_number_2" class="form-control" value="<?php echo htmlspecialchars($order['serial_number_2'] ?? ''); ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('pin'); ?></label>
                            <input type="text" name="pin_code" class="form-control" value="<?php echo htmlspecialchars($order['pin_code'] ?? ''); ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label"><?php echo __('appearance'); ?></label>
                            <input type="text" name="appearance" class="form-control" value="<?php echo htmlspecialchars($order['appearance'] ?? ''); ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('problem'); ?></label>
                            <textarea name="problem_description" class="form-control" rows="3"><?php echo htmlspecialchars($order['problem_description']); ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('notes'); ?></label>
                            <textarea name="technician_notes" class="form-control" rows="3"><?php echo htmlspecialchars($order['technician_notes'] ?? ''); ?></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label"><?php echo __('repair_solution'); ?></label>
                            <textarea name="repair_solution" class="form-control" rows="3" placeholder="<?php echo e(__('repair_solution_ph')); ?>"><?php echo htmlspecialchars($order['repair_solution'] ?? ''); ?></textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('price_estimated'); ?></label>
                            <div class="input-group">
                                <input type="number" name="estimated_cost" class="form-control" step="1" value="<?php $v=$order['estimated_cost']; echo ($v===null||$v==='')?'':(int)round((float)$v); ?>"<?php echo crmOrderPricePending($order) ? ' disabled title="Cenu stanov tlačítkem Stanovit cenu v detailu zakázky"' : ''; ?>>
                                <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('price_final'); ?></label>
                            <div class="input-group">
                                <input type="number" name="final_cost" class="form-control" step="1" value="<?php $v=$order['final_cost']; echo ($v===null||$v==='')?'':(int)round((float)$v); ?>"<?php echo crmOrderPricePending($order) ? ' disabled title="Cenu stanov tlačítkem Stanovit cenu v detailu zakázky"' : ''; ?>>
                                <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                            </div>
                        </div>
                        <?php if (crmIsAdminLevel()): ?>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('extra_expenses'); ?></label>
                            <div class="input-group">
                                <input type="number" name="extra_expenses" class="form-control" step="1" value="<?php $v=$order['extra_expenses']; echo ($v===null||$v==='')?'':(int)round((float)$v); ?>">
                                <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if (crmOrderPricePending($order)): ?>
                        <div class="col-12 mt-1">
                            <div class="form-text"><i class="fas fa-stethoscope me-1"></i>Zakázka je přijatá jen na diagnostiku — cena (orientační) i konečná cena jsou zamčené. Cenu stanov tlačítkem <b>Stanovit cenu</b> v detailu zakázky.</div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo __('save_changes'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Edit Part -->
<div class="modal fade" id="editPartModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content glass-card border-secondary text-white">
            <form id="editPartForm">
                <?php echo csrfField(); ?>
                <input type="hidden" name="id" id="edit_item_id">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title"><?php echo __('edit_part_title'); ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label"><?php echo __('part_name'); ?></label>
                        <input type="text" id="edit_item_name" class="form-control" readonly disabled>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?php echo __('quantity'); ?></label>
                        <input type="number" name="quantity" id="edit_item_quantity" class="form-control" step="0.01" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?php echo __('price_per_unit'); ?></label>
                        <div class="input-group">
                            <input type="number" name="price" id="edit_item_price" class="form-control" step="0.01" required>
                            <span class="input-group-text"><?php echo get_setting('currency', 'Kč'); ?></span>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo __('save'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>


<?php /* okno Vystavit fakturu k prodeji (karta Platba a faktura) */ ?>
<?php require_once 'includes/modals/invoice_after_sale_modal.php'; ?>
<?php require_once 'includes/footer.php'; ?>

<?php
/* Cenové nabídky výkupu z webu (v4.7.7) — viz includes/vykup_nabidky.php.
   Zákazník si na applefix.cz spočítal výkupní cenu a chce zavolat. Tady je obsluha
   vyřídí: zavolá, případně otevře předvyplněný výkupní list, a označí Vyřízeno /
   Zamítnuto. Nezakládá se zakázka ani zákazník. */
require_once 'includes/config.php';
require_once 'includes/functions.php';
require_once 'includes/vykup_nabidky.php';

if (!isset($_SESSION['user_id']) && !isset($_SESSION['tech_id'])) { header('Location: login.php'); exit; }
// výkup je provozní agenda (hotovost z kasy) — účetní sem nepatří, stejně jako do dokument.php
if (function_exists('crmIsAccountant') && crmIsAccountant()) { header('Location: accounting.php'); exit; }

ensureVykupNabidkySchema($pdo);

$filters = ['new' => 'Čeká na zavolání', 'done' => 'Vyřízené', 'rejected' => 'Zamítnuté', 'all' => 'Vše'];
$filter = (string)($_GET['f'] ?? 'new');
if (!isset($filters[$filter])) { $filter = 'new'; }

// ── Změna stavu (POST → redirect, ať F5 nic neodešle znovu) ──
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $id = (int)($_POST['id'] ?? 0);
    $to = (string)($_POST['status'] ?? '');
    if (validateCsrfToken($_POST['csrf_token'] ?? '') && $id > 0 && in_array($to, ['new', 'done', 'rejected'], true)) {
        $who = function_exists('crmStaffDisplayName') ? crmStaffDisplayName() : '';
        $pdo->prepare("UPDATE vykup_nabidky SET status = ?, handled_by = ?, handled_at = ? WHERE id = ?")
            ->execute([$to, $to === 'new' ? null : ($who !== '' ? mb_substr($who, 0, 120, 'UTF-8') : null), $to === 'new' ? null : date('Y-m-d H:i:s'), $id]);
        if (function_exists('crmAuditLog')) {
            $n = crmVykupNabidkaGet($pdo, $id) ?? [];
            crmAuditLog('vykup_nabidka.status', [
                'entity_type' => 'vykup_nabidka', 'entity_id' => $id,
                'entity_label' => trim((string)($n['customer_name'] ?? '') . ' · ' . crmVykupNabidkaDevice($n)),
                'summary' => 'Cenová nabídka výkupu → ' . crmVykupNabidkaStatusLabel($to),
            ]);
        }
    }
    header('Location: vykup_nabidky.php?f=' . urlencode((string)($_POST['f'] ?? $filter)));
    exit;
}

$where = $filter === 'all' ? '' : 'WHERE status = ' . $pdo->quote($filter);
$rows = $pdo->query("SELECT * FROM vykup_nabidky $where ORDER BY (status = 'new') DESC, created_at DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
$counts = ['new' => 0, 'done' => 0, 'rejected' => 0];
foreach ($pdo->query("SELECT status, COUNT(*) n FROM vykup_nabidky GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $c) { $counts[$c['status']] = (int)$c['n']; }
$counts['all'] = array_sum($counts);
$csrf = generateCsrfToken();

$afxPageTitle = 'Cenové nabídky výkupu';
require_once 'includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h2 class="mb-0"><i class="fas fa-hand-holding-dollar me-2"></i>Cenové nabídky výkupu</h2>
    <a class="btn btn-outline-light" href="dokumenty.php?t=vykup"><i class="fas fa-file-signature me-1"></i>Výkupní listy</a>
</div>
<p class="text-white-50 mb-3" style="max-width:780px">
    Zákazník si na webu spočítal orientační výkupní cenu a chce, abychom mu zavolali. Nejde o zakázku na servis —
    zavolejte, domluvte prohlídku a pak nabídku označte jako vyřízenou. Konečnou cenu potvrzujeme až po prohlídce zařízení.
</p>

<ul class="nav nav-pills mb-3 flex-wrap">
    <?php foreach ($filters as $fk => $fl): ?>
    <li class="nav-item">
        <a class="nav-link <?php echo $filter === $fk ? 'active' : ''; ?>" href="vykup_nabidky.php?f=<?php echo e($fk); ?>">
            <?php echo e($fl); ?> <span class="badge <?php echo $fk === 'new' && $counts['new'] > 0 ? 'bg-warning text-dark' : 'bg-secondary'; ?> ms-1"><?php echo (int)$counts[$fk]; ?></span>
        </a>
    </li>
    <?php endforeach; ?>
</ul>

<style>
    .vkn-table { font-size: .9rem; }
    .vkn-table .vkn-dev { min-width: 190px; }
    .vkn-table .vkn-acts { width: 1%; }
    .vkn-table .vkn-acts .btn { min-width: 128px; text-align: left; }
    .vkn-st { font-weight: 700; margin-bottom: 6px; white-space: nowrap; }
    .vkn-st--new { color: #fbbf24; }
    .vkn-st--done { color: #34d399; }
    .vkn-st--rejected { color: #9ca3af; }
</style>
<div class="card">
    <div class="card-body">
        <?php if (!$rows): ?>
            <p class="text-white-50 mb-0 py-3 text-center">
                <?php echo $filter === 'new' ? 'Žádná nabídka nečeká na zavolání.' : 'Nic tu není.'; ?>
            </p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle vkn-table">
                <thead>
                    <tr>
                        <th class="text-nowrap">Přijato</th>
                        <th>Zákazník</th>
                        <th>Zařízení</th>
                        <th class="text-nowrap">Orientační cena</th>
                        <th>Stav</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): $st = (string)$r['status']; ?>
                    <tr>
                        <td class="text-nowrap small">
                            <?php echo e(date('d.m.Y H:i', strtotime((string)$r['created_at']))); ?>
                            <?php if (!empty($r['branch'])): ?><div class="text-white-50"><?php echo e((string)$r['branch']); ?></div><?php endif; ?>
                            <?php if (!empty($r['lang']) && $r['lang'] !== 'cs'): ?><div class="text-white-50">jazyk: <?php echo e(strtoupper((string)$r['lang'])); ?></div><?php endif; ?>
                        </td>
                        <td class="small">
                            <div class="fw-semibold"><?php echo e((string)$r['customer_name']); ?></div>
                            <?php if (!empty($r['phone'])): ?><a class="text-nowrap" href="tel:<?php echo e(preg_replace('/[^\d+]/', '', (string)$r['phone'])); ?>"><i class="fas fa-phone me-1"></i><?php echo e((string)$r['phone']); ?></a><?php endif; ?>
                            <?php if (!empty($r['email'])): ?><div><a href="mailto:<?php echo e((string)$r['email']); ?>" class="text-white-50"><?php echo e((string)$r['email']); ?></a></div><?php endif; ?>
                        </td>
                        <td class="small vkn-dev">
                            <div class="fw-semibold"><?php echo e(crmVykupNabidkaDevice($r)); ?></div>
                            <div class="text-white-50"><?php echo e(crmVykupNabidkaState($r)); ?></div>
                            <?php if (trim((string)($r['note'] ?? '')) !== ''): ?><div class="text-white-50 fst-italic"><?php echo e((string)$r['note']); ?></div><?php endif; ?>
                        </td>
                        <td class="text-nowrap fw-semibold"><?php echo !empty($r['price']) ? e(number_format((int)$r['price'], 0, ',', ' ')) . ' Kč' : '<span class="text-white-50">individuálně</span>'; ?></td>
                        <td class="small vkn-acts">
                            <div class="vkn-st vkn-st--<?php echo e($st); ?>"><?php echo e(crmVykupNabidkaStatusLabel($st)); ?></div>
                            <?php if ($st !== 'new' && (!empty($r['handled_by']) || !empty($r['handled_at']))): ?>
                                <div class="text-white-50 mb-1"><?php echo e(trim((string)($r['handled_by'] ?? '') . ' ' . (!empty($r['handled_at']) ? date('d.m. H:i', strtotime((string)$r['handled_at'])) : ''))); ?></div>
                            <?php endif; ?>
                            <div class="d-flex flex-column gap-1">
                                <a class="btn btn-sm btn-outline-info text-nowrap" href="dokument.php?type=vykup&amp;nabidka=<?php echo (int)$r['id']; ?>" title="Otevřít nový výkupní list předvyplněný z této nabídky"><i class="fas fa-file-signature me-1"></i>Výkupní list</a>
                                <?php foreach ($st === 'new' ? ['done' => ['Vyřízeno', 'btn-success', 'fa-check'], 'rejected' => ['Zamítnout', 'btn-outline-secondary', 'fa-xmark']] : ['new' => ['Vrátit', 'btn-outline-warning', 'fa-rotate-left']] as $to => [$lbl, $cls, $ico]): ?>
                                <form method="POST" class="m-0">
                                    <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
                                    <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                                    <input type="hidden" name="status" value="<?php echo e($to); ?>">
                                    <input type="hidden" name="f" value="<?php echo e($filter); ?>">
                                    <button class="btn btn-sm <?php echo e($cls); ?> text-nowrap w-100" type="submit"><i class="fas <?php echo e($ico); ?> me-1"></i><?php echo e($lbl); ?></button>
                                </form>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>

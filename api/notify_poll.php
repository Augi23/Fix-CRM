<?php
/* Lehký poll pro zvuková upozornění a živá počítadla v doku:
   poslední ID zakázky + poslední ID změny stavu + čísla badge.
   Klient (main.js) porovnává s uloženým stavem a přehraje zvuk. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/chat_read.php';   // identity + přečteno (v3.64.0)

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['ok' => false]); exit;
}

// Poor-man's cron: poller běží každých ~20 s od každého přihlášeného → ideální
// místo pro odpálení automatické zálohy (každých 15 minut, na pozadí).
crmBackupMaybeSchedule();
// … a jednou denně synchronizace cen a dostupnosti v katalozích dodavatelů (v4.0.0)
crmSupplierSyncMaybeSchedule();
// … a připomínka vedení k nákupnímu seznamu v 9:00 a ve 14:00
crmProcurementReminderMaybe();

// Chytrá upozornění (rozpis služeb, pokladna, lhůty…) — kontrola pravidel max 1× za minutu
require_once __DIR__ . '/../upozorneni/lib.php';
afxNotifyMaybeSchedule();

// Měření aktivního času v systému (statistiky: hodiny Bosse/adminů = práce na CRM)
crmTrackStaffActivity();

// Jednorázově srovnat zakázky bez pobočky pod výchozí pobočku (interní/importované),
// aby je technici viděli v seznamu a mohli měnit jejich stav (ne jen admin/Boss).
ensureOrdersHaveBranch();

try {
    // stejný scope jako header badge/list: svoje přiřazené zakázky se počítají vždy (v3.8.x),
    // jinak poller každý tick přepíše badge starým číslem a zvonek u cross-branch přiřazení nezazní
    $scope = orderBranchScopeSql('branch_id', 'technician_id');   // '' nebo ' AND (…)'
    $lastOrder = (int)($pdo->query("SELECT MAX(id) FROM orders" . ($scope !== '' ? ' WHERE ' . substr($scope, 5) : ''))->fetchColumn() ?: 0);
} catch (Throwable $e) { $lastOrder = 0; }
try { $lastLog = (int)($pdo->query("SELECT MAX(id) FROM order_status_log")->fetchColumn() ?: 0); } catch (Throwable $e) { $lastLog = 0; }
// STEJNÝ dotaz jako v hlavičce (includes/header.php) — bez `source <> 'legacy'`
// poller odznak po pár vteřinách přepisoval z 68 na 637: hlavička importované
// zakázky ze starého systému nepočítá, poller je počítal.
try {
    ensureOrdersSourceColumn();
    $ordersBadge = (int)($pdo->query("SELECT COUNT(*) FROM orders WHERE source <> 'legacy' AND status IN (" . orderStatusSqlIn($pdo, 'active') . ")" . orderBranchScopeSql('branch_id', 'technician_id'))->fetchColumn() ?: 0);
} catch (Throwable $e) { $ordersBadge = 0; }
try { $complaintsBadge = (int)($pdo->query("SELECT COUNT(*) FROM complaints WHERE complaint_status NOT IN ('Vyřízeno','Zamítnuto')")->fetchColumn() ?: 0); } catch (Throwable $e) { $complaintsBadge = 0; }
try { $procurementBadge = (int)($pdo->query("SELECT COUNT(*) FROM purchase_requests WHERE status IN ('pending','ordered')")->fetchColumn() ?: 0); } catch (Throwable $e) { $procurementBadge = 0; }
// nová e-shop objednávka (applefix.click) → zvuk + odznak jako u zakázek
try { $lastEshopOrder = (int)($pdo->query("SELECT MAX(id) FROM eshop_orders")->fetchColumn() ?: 0); } catch (Throwable $e) { $lastEshopOrder = 0; }

// Týmový chat: poslední zpráva od JINÉHO (zvuk) + počet nepřečtených (badge)
$lastChatOther = 0; $chatUnread = 0;
try {
    ensureStaffChatTable();
    $me = crmChatActor();
    if ($me !== null) {
        // „moje zprávy" = obě identity téhož člověka (users ↔ technicians).
        // Dřív se porovnávala jen ta aktuální, takže vlastní starší zprávy
        // z druhého přihlášení se počítaly jako cizí a bublina nešla zhasnout.
        [$notMine, $notMinePar] = crmChatNotMineSql();
        $q = $pdo->prepare("SELECT MAX(id) FROM staff_chat WHERE $notMine");
        $q->execute($notMinePar);
        $lastChatOther = (int)($q->fetchColumn() ?: 0);
        // přečteno se drží NA SERVERU — po přihlášení na jiném zařízení
        // (nebo v appce) by prohlížečová značka byla prázdná a bublina by
        // se rozsvítila znovu, i když je všechno přečtené
        $seen = max((int)($_GET['chat_seen'] ?? 0), crmChatLastSeenId());
        if ((int)($_GET['chat_seen'] ?? 0) > 0) { crmChatMarkRead((int)$_GET['chat_seen']); }
        $q = $pdo->prepare("SELECT COUNT(*) FROM staff_chat WHERE id > ? AND $notMine");
        $q->execute(array_merge([$seen], $notMinePar));
        $chatUnread = (int)($q->fetchColumn() ?: 0);
    }
} catch (Throwable $e) {}

// nepřečtená chytrá upozornění → číslo na zvonečku + toast s nejnovějším
$smartKeys = afxNotifyMyKeys();
[$smartUnread, $smartLatest] = afxNotifyUnread($smartKeys);

// Nativní appka (Android): ?smart_since=<id> → nová upozornění k zobrazení se
// zvukem; ?app=android → navíc plán připomínek směn na 36 h (appka je ukáže
// přesně včas sama, i když zrovna nemá signál nebo spí na pozadí).
$smartExtra = [];
// kanál „Appka" vypnutý vedením nebo osobně → appka nic nehlásí (jen se posune výchozí bod)
$smartAppOn = !empty(afxNotifyConfig()['global']['ch_push']) && !empty(afxNotifyPrefs(afxNotifyMyKey())['ch_push']);
if (isset($_GET['smart_since'])) {
    // noční klid: appka zobrazí běžná upozornění potichu (naléhavá a připomínky směn se zvukem)
    $smartExtra['smart_quiet'] = afxNotifyIsQuiet(new DateTimeImmutable());
    $smartExtra['smart_last_id'] = afxNotifyLastId($smartKeys);
    $smartExtra['smart_items'] = $smartAppOn ? afxNotifyItemsSince($smartKeys, max(0, (int)$_GET['smart_since'])) : [];
}
if (($_GET['app'] ?? '') === 'android') {
    $smartExtra['smart_schedule'] = $smartAppOn ? afxNotifyAppSchedule(afxNotifyMyKey(), new DateTimeImmutable()) : [];
}

echo json_encode([
    'ok' => true,
    'smart_unread' => $smartUnread,
    'smart_latest' => $smartLatest,
    // aktuální CSRF token — dlouho otevřené záložky si jím obnovují meta tag,
    // aby akce nepadaly na „neplatný bezpečnostní token"
    'csrf' => (string)($_SESSION['csrf_token'] ?? ''),
    'last_chat_other_id' => $lastChatOther,
    'chat_unread' => $chatUnread,
    'last_order_id' => $lastOrder,
    'last_eshop_order_id' => $lastEshopOrder,
    'last_status_log_id' => $lastLog,
    'orders_badge' => $ordersBadge,
    'complaints_badge' => $complaintsBadge,
    'procurement_badge' => $procurementBadge,
] + $smartExtra);

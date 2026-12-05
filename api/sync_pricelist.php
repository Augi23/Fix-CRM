<?php
/* Načtení ceníku oprav z webu applefix.cz (celý najednou), tlačítko v Nastavení → Integrace.
   Jinak se ceník načítá sám na pozadí, viz crmAutoSyncRepairPricelistLater(). */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';

if (!isset($_SESSION['user_id']) || !crmCanManageSettings()) {
    echo json_encode(['ok' => false, 'error' => 'Jen pro administrátora.']); exit;
}
if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
    echo json_encode(['ok' => false, 'error' => 'Neplatný token.']); exit;
}

set_time_limit(300);
try {
    $res = crmSyncRepairPricelist();
    echo json_encode(['ok' => true, 'models' => $res['models'], 'rows' => $res['rows']], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}

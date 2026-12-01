<?php
/**
 * Cenové nabídky výkupu z webu (v4.7.7).
 *
 * Na applefix.cz → Výkup si zákazník spočítá orientační výkupní cenu a klikne
 * „Zavolejte mi“. Dřív z toho CRM přes webhook rezervací založilo SERVISNÍ ZAKÁZKU
 * (a zákazníka) — výkup ale není oprava. Teď web posílá poptávku na vlastní endpoint
 * (api/vykup_nabidka.php) a vznikne jen záznam „Cenová nabídka výkupu“: seznam
 * vykup_nabidky.php, karta na nástěnce, odznak u Dokumentů a push upozornění.
 * Z nabídky jde jedním klikem otevřít předvyplněný výkupní list (dokument.php).
 *
 * Stavy: new = čeká na zavolání, done = vyřízeno, rejected = zamítnuto / nemá zájem.
 */

function ensureVykupNabidkySchema(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if ($pdo->inTransaction()) return false;   // DDL by transakci potichu ukončil
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS vykup_nabidky (
            id INT AUTO_INCREMENT PRIMARY KEY,
            web_ref VARCHAR(64) DEFAULT NULL,
            customer_name VARCHAR(190) NOT NULL DEFAULT '',
            phone VARCHAR(60) DEFAULT NULL,
            email VARCHAR(190) DEFAULT NULL,
            category VARCHAR(60) DEFAULT NULL,
            brand VARCHAR(60) DEFAULT NULL,
            model VARCHAR(190) DEFAULT NULL,
            storage VARCHAR(40) DEFAULT NULL,
            item_condition VARCHAR(80) DEFAULT NULL,
            has_box TINYINT(1) NOT NULL DEFAULT 0,
            has_receipt TINYINT(1) NOT NULL DEFAULT 0,
            price INT DEFAULT NULL,
            branch VARCHAR(120) DEFAULT NULL,
            lang VARCHAR(5) DEFAULT NULL,
            note TEXT NULL,
            status ENUM('new','done','rejected') NOT NULL DEFAULT 'new',
            handled_by VARCHAR(120) DEFAULT NULL,
            handled_at DATETIME NULL,
            raw_payload MEDIUMTEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_web_ref (web_ref),
            INDEX idx_status_created (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ok = true;
    } catch (Throwable $e) {
        error_log('ensureVykupNabidkySchema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/** Počet nabídek, které čekají na zavolání (odznak v menu, karta na nástěnce). */
function crmVykupNabidkyNewCount(PDO $pdo): int {
    try {
        if (!ensureVykupNabidkySchema($pdo)) return 0;
        return (int)$pdo->query("SELECT COUNT(*) FROM vykup_nabidky WHERE status = 'new'")->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

function crmVykupNabidkaGet(PDO $pdo, int $id): ?array {
    if ($id <= 0 || !ensureVykupNabidkySchema($pdo)) return null;
    $st = $pdo->prepare("SELECT * FROM vykup_nabidky WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function crmVykupNabidkaStatusLabel(string $status): string {
    return ['new' => 'Čeká na zavolání', 'done' => 'Vyřízeno', 'rejected' => 'Zamítnuto'][$status] ?? $status;
}

/** Zařízení jedním řádkem: „Apple iPhone 15 Pro · 256GB“. */
function crmVykupNabidkaDevice(array $n): string {
    $brand = trim((string)($n['brand'] ?? ''));
    $model = trim((string)($n['model'] ?? ''));
    $dev = ($brand !== '' && stripos($model, $brand) !== 0) ? trim($brand . ' ' . $model) : $model;
    $storage = trim((string)($n['storage'] ?? ''));
    return $dev . ($storage !== '' ? ' · ' . $storage : '');
}

/** Stav a příslušenství jedním řádkem (do seznamu i do výkupního listu). */
function crmVykupNabidkaState(array $n): string {
    $parts = [];
    if (trim((string)($n['item_condition'] ?? '')) !== '') $parts[] = 'Stav: ' . trim((string)$n['item_condition']);
    $parts[] = 'krabička: ' . (!empty($n['has_box']) ? 'ano' : 'ne');
    $parts[] = 'doklad o koupi: ' . (!empty($n['has_receipt']) ? 'ano' : 'ne');
    return implode(', ', $parts);
}

/** Hodnoty pro předvyplnění výkupního listu (dokument.php?type=vykup&nabidka=ID). */
function crmVykupNabidkaDocValues(array $n): array {
    $brand = trim((string)($n['brand'] ?? ''));
    $model = trim((string)($n['model'] ?? ''));
    if ($brand !== '' && stripos($model, $brand . ' ') === 0) { $model = trim(substr($model, strlen($brand))); }
    $storage = trim((string)($n['storage'] ?? ''));
    $v = [
        'customer_name'  => (string)($n['customer_name'] ?? ''),
        'customer_phone' => (string)($n['phone'] ?? ''),
        'customer_email' => (string)($n['email'] ?? ''),
        'item_brand'     => $brand,
        'item_model'     => $model . ($storage !== '' ? ' ' . $storage : ''),
        // orientační cena z webu; konečnou potvrdí obsluha po prohlídce
        'item_price'     => !empty($n['price']) ? (string)(int)$n['price'] : '',
        'item_state'     => crmVykupNabidkaState($n),
    ];
    return array_filter($v, static fn($x) => trim((string)$x) !== '');
}

<?php
/**
 * Helper Functions for CRM
 */

// Role „účetní" + uzávěrka účetních období (balík C). Celá logika je záměrně
// v samostatném souboru, aby se tenhle už tak velký soubor dál nenafukoval.
require_once __DIR__ . '/accounting_role.php';
// stráž api/* pro roli účetní — až PO srovnání relace s DB, jinak by o jeden
// požadavek zaostávala za změnou role (např. nově jmenovaná účetní by se ještě
// jednou dostala tam, kam už nemá)
if (isset($pdo)) { crmRefreshStaffSession(); }
afxAccountantApiGate();

/**
 * Return the effective internal staff role for the current employee session.
 */
function getCurrentStaffRole(): string {
    if (($_SESSION['role'] ?? '') === 'admin') {
        return 'admin';
    }

    if (($_SESSION['role'] ?? '') === 'technician') {
        return (string)($_SESSION['internal_role'] ?? 'engineer');
    }

    return (string)($_SESSION['role'] ?? '');
}

/**
 * Check if current user has a specific permission.
 * All permissions are loaded from the DB once per session and cached in $_SESSION['_perms'].
 * Cache se sama zahodí, jakmile se posune razítko práv (crmBumpStaffPermsRev) —
 * změna práv, role nebo aktivity zaměstnance tedy platí hned, ne až po odhlášení.
 */
function hasPermission($permission) {
    global $pdo;

    // Změna práv/role/aktivity se musí projevit HNED i druhému, kdo je právě
    // přihlášený — relace jinak drží stará práva celých 8 hodin (viz razítko).
    crmRefreshStaffSession();
    if (!empty($_SESSION['_staff_revoked'])) {
        crmKickRevokedStaff();   // deaktivovaný/smazaný účet rovnou odhlásit
        return false;
    }

    // Admins always have all permissions
    if (($_SESSION['role'] ?? '') === 'admin') {
        return true;
    }

    // ── BOSS = ADMIN (nadřazené pravidlo nad vším ostatním, majitel 20.7.2026) ──
    // Boss (majitel firmy) má ÚPLNĚ stejná práva jako administrátor pro JAKÉKOLI
    // oprávnění. Musí být PŘED technik-větví. getCurrentStaffRole() jen čte session
    // (žádné hasPermission → žádná rekurze). Pobočkově zůstává globální (vidí obě).
    if (getCurrentStaffRole() === 'boss') {
        return true;
    }

    // Technicians/Staff – use session-level cache
    if (($_SESSION['role'] ?? '') === 'technician' && isset($_SESSION['tech_id'])) {
        // ── ÚČETNÍ (role 'accountant') je NEPROVOZNÍ role ──
        // Musí být PŘED načtením práv i před implicitními právy níže: bez toho by
        // účetní tiše dostala edit_orders + edit_customers (dává je KAŽDÉMU
        // zaměstnanci) a mohla přepisovat zakázky a klienty. Její přístup řídí
        // VÝHRADNĚ crmCanAccountingRead()/Edit() z includes/accounting_role.php.
        if (getCurrentStaffRole() === 'accountant') {
            return crmAccountantHasPermission($permission);
        }
        if (!isset($_SESSION['_perms'])) {
            $stmt = $pdo->prepare('SELECT permission FROM tech_permissions WHERE technician_id = ?');
            $stmt->execute([$_SESSION['tech_id']]);
            $_SESSION['_perms'] = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        // admin_access grants everything
        if (in_array('admin_access', $_SESSION['_perms'], true)) {
            return true;
        }

        // POZOR: seznam implicitních práv NESMÍ být napsaný tady natvrdo — stejný
        // seznam potřebuje i Nastavení, aby zaškrtávátka neslibovala něco jiného,
        // než co systém dělá. Zdroj pravdy je crmImplicitPermissions().
        $implicitPermissions = crmImplicitPermissions(getCurrentStaffRole());

        return in_array($permission, $_SESSION['_perms'], true)
            || in_array($permission, $implicitPermissions, true);
    }

    return false;
}

/**
 * Invalidate the in-session permissions cache.
 * Call after setTechPermissions() or on logout.
 */
function invalidatePermissionsCache(): void {
    unset($_SESSION['_perms'], $_SESSION['_perms_rev']);
}

/**
 * Práva, která zaměstnanec dostává automaticky podle role — bez ohledu na to,
 * co je zaškrtnuté v Nastavení. Jediný zdroj pravdy pro hasPermission() i pro
 * kartu oprávnění v Nastavení (dřív byl seznam na dvou místech a zaškrtávátka
 * Zakázky/Klienti/Sklad tak jen předstírala, že něco řídí).
 *
 * $role = interní role zaměstnance (engineer|brigadnik|manager|boss|admin…).
 */
function crmImplicitPermissions(string $role): array {
    // Účetní je NEPROVOZNÍ role — nedostává nic (viz crmAccountantHasPermission).
    if ($role === 'accountant') {
        return [];
    }
    // Administrátor a Boss mají všechno bez ohledu na zaškrtávátka.
    if ($role === 'admin' || $role === 'boss') {
        return array_keys(getAvailablePermissions());
    }
    // VŠICHNI zaměstnanci smí upravovat zakázky I kontakty klientů — chyby si
    // opraví sami a viník je vždy dohledatelný v Historii (rozhodnutí majitele
    // 18.7.2026; střídají se za kasou a zakládají zakázky). Mazání zakázek ale
    // zůstává jen adminovi a Bossovi — viz crmCanDeleteOrders().
    // SKLAD vidí a spravuje KAŽDÝ zaměstnanec (rozhodnutí majitele 1.8.2026 —
    // „všem technikům": na Růži jsou engineeři bez skladu k ničemu a viník
    // každé změny je dohledatelný v Historii). Nákupy zůstávají manažerské.
    // Přehledy NAPŘÍČ pobočkami (vidět vše, Reporty) mají jen globální diváci =
    // admin + Boss, ti ale odešli výš. Manažer je pobočkový, proto je NEdostává —
    // dostává jen Nákupy. POZOR: zde NESMÍ být isBranchGlobalViewer() — ta volá
    // hasPermission('admin_access') a vznikla by nekonečná rekurze; proto se role
    // předává parametrem.
    $perms = ['edit_orders', 'edit_customers', 'manage_inventory'];
    if ($role === 'manager') {
        $perms[] = 'procurement_manage';
    }
    return $perms;
}

/**
 * Razítko verze zaměstnaneckých práv (system_settings). Posune ho každá změna
 * práv, role nebo aktivity zaměstnance — přihlášené relace podle něj poznají,
 * že mají práva načíst znovu.
 */
function crmStaffPermsRev(): string {
    return (string)get_setting('staff_perms_rev', '0');
}

/**
 * Posunout razítko = „všem přihlášeným přenačíst práva při dalším kliknutí".
 * Volat po KAŽDÉ změně práv, role nebo aktivity zaměstnance. Bez toho se změna
 * projeví až po odhlášení, a relace drží 8 hodin (deaktivovaný člověk by tedy
 * mohl pracovat celý zbytek směny).
 */
function crmBumpStaffPermsRev(): void {
    try {
        // uniqid s more_entropy: liší se i při dvou změnách ve stejné sekundě
        set_setting('staff_perms_rev', uniqid('', true));
    } catch (Throwable $e) {
        error_log('crmBumpStaffPermsRev: ' . $e->getMessage());
    }
    invalidatePermissionsCache();
}

/**
 * Srovná relaci zaměstnance se stavem v databázi, pokud se od jejího načtení
 * posunulo razítko práv. Obnovuje roli (i přepnutí admin ↔ technik, jak ji
 * počítá login.php) a seznam práv; u smazaného nebo deaktivovaného účtu
 * nastaví příznak, na který hasPermission() reaguje odepřením všeho.
 *
 * Čte se jen když se razítko liší — běžný požadavek tedy stojí jediné čtení
 * system_settings, které get_setting() stejně cachuje.
 */
function crmRefreshStaffSession(): void {
    global $pdo;
    if (!isset($pdo)) { return; }
    $tid = (int)($_SESSION['tech_id'] ?? 0);
    if ($tid <= 0) {
        // Účet z tabulky `users`: technická práva nemá, ale smazaný účet se musí
        // odhlásit stejně jako deaktivovaný zaměstnanec — jinak by admin, kterému
        // někdo zrušil účet, pracoval dál celých 8 hodin.
        if (is_numeric($_SESSION['user_id'] ?? null)) {
            $rev = crmStaffPermsRev();
            if (($_SESSION['_perms_rev'] ?? null) === $rev) { return; }
            try {
                $us = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
                $us->execute([(int)$_SESSION['user_id']]);
                if (!$us->fetchColumn()) { $_SESSION['_staff_revoked'] = true; }
                else { unset($_SESSION['_staff_revoked']); }
            } catch (Throwable $e) { /* nedostupná DB nesmí nikoho vyhodit */ }
            $_SESSION['_perms_rev'] = $rev;
        }
        return;
    }
    $rev = crmStaffPermsRev();
    if (isset($_SESSION['_perms'], $_SESSION['_perms_rev']) && $_SESSION['_perms_rev'] === $rev) {
        return;
    }
    try {
        $st = $pdo->prepare('SELECT role, is_active FROM technicians WHERE id = ? LIMIT 1');
        $st->execute([$tid]);
        $row = $st->fetch();
        if (!$row || (int)($row['is_active'] ?? 0) !== 1) {
            $_SESSION['_perms'] = [];
            $_SESSION['_staff_revoked'] = 1;
        } else {
            unset($_SESSION['_staff_revoked']);
            // stejné odvození jako při přihlášení (login.php) — jinak by
            // zaměstnanci odebraná administrátorská práva zůstala v relaci
            $dbRole = (string)($row['role'] ?: 'engineer');
            // POZOR: účet z tabulky `users` (numerické user_id) je admin bez ohledu na
            // to, jaký technický profil má navázaný — přepsat mu roli podle technicians
            // by ho uprostřed práce degradovalo na technika a zavřelo mu Nastavení.
            $isUsersAdmin = is_numeric($_SESSION['user_id'] ?? null) && ($_SESSION['role'] ?? '') === 'admin';
            if (!$isUsersAdmin) {
                $_SESSION['role'] = ($dbRole === 'admin') ? 'admin' : 'technician';
                $_SESSION['internal_role'] = $dbRole;
            }
            $ps = $pdo->prepare('SELECT permission FROM tech_permissions WHERE technician_id = ?');
            $ps->execute([$tid]);
            $_SESSION['_perms'] = $ps->fetchAll(PDO::FETCH_COLUMN);
        }
        $_SESSION['_perms_rev'] = $rev;
    } catch (Throwable $e) {
        error_log('crmRefreshStaffSession: ' . $e->getMessage());
    }
}

/**
 * Odhlásí zaměstnance, kterému mezitím účet zrušili nebo deaktivovali.
 *
 * Samotné odepření práv nestačí: spousta stránek CRM žádné oprávnění nekontroluje
 * (zakázky, klienti, kasa), takže propuštěný člověk by mohl do konce směny dál
 * pracovat. Relaci proto rovnou vyprázdníme a pošleme ho na přihlášení — kde ho
 * login stejně nepustí dál (přihlásit se smí jen aktivní účet).
 *
 * Když hlavičky už odešly, relace se stejně zahodí a prohlížeč se pošle na
 * přihlášení skriptem — jinak by se deaktivovaný člověk na běžné stránce
 * (kde se výstup posílá průběžně) neodhlásil prakticky nikdy.
 */
function crmKickRevokedStaff(): void {
    if (PHP_SAPI === 'cli') {
        return;
    }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    // AJAX se pozná i podle hlaviček — accounting_actions.php leží v kořeni, ale
    // volá se přes fetch a HTML odpověď by rozbila zpracování na klientovi.
    $isAjax = strpos($script, '/api/') !== false
        || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || strpos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    $_SESSION = [];

    // Hlavičky už odešly (stránka se rozkresluje) — přesměrovat serverem nejde.
    // Relaci jsme ale zahodili, takže stačí poslat prohlížeč pryč skriptem;
    // bez toho by deaktivovaný člověk dokoukal rozdělanou stránku a odhlásil se
    // až při dalším kliknutí (a na hlavních stránkách prakticky nikdy).
    if (headers_sent()) {
        echo '<script>window.location.replace("login.php");</script>';
        exit;
    }
    if ($isAjax) {
        if (ob_get_length()) { ob_clean(); }   // ať se k odpovědi nepřilepí rozepsaný výstup
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false,
            'message' => 'Tvůj účet už není aktivní. Přihlas se prosím znovu.'],
            JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: login.php');
    exit;
}

/**
 * Return all active technicians.
 * Result is statically cached for the lifetime of the current PHP request.
 */
function getBranches(bool $activeOnly = true): array {
    global $pdo;
    static $cache = [];
    $key = $activeOnly ? 'active' : 'all';
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    try {
        $where = $activeOnly ? ' WHERE is_active = 1' : '';
        $cache[$key] = $pdo->query('SELECT id, code, name, address, is_active FROM branches' . $where . ' ORDER BY id ASC')->fetchAll();
    } catch (Throwable $e) {
        $cache[$key] = [];
    }
    return $cache[$key];
}

function getBranchLabel(?int $branchId): string {
    foreach (getBranches(false) as $branch) {
        if ((int)$branch['id'] === (int)$branchId) {
            return (string)$branch['name'];
        }
    }
    return '';
}

function getDefaultBranchId(): int {
    foreach (getBranches(false) as $branch) {
        if (($branch['code'] ?? '') === 'karlin') {
            return (int)$branch['id'];
        }
    }
    $branches = getBranches(false);
    return (int)($branches[0]['id'] ?? 0);
}

function getCurrentStaffBranchId(): int {
    global $pdo;
    static $cache = [];
    $tid = (int)($_SESSION['tech_id'] ?? 0);
    $ckey = 't' . $tid;
    if (isset($cache[$ckey])) {
        return $cache[$ckey];
    }
    // Technik: zdrojem pravdy je jeho AKTUÁLNÍ pobočka v DB, ne (možná zastaralá)
    // hodnota v session. $_SESSION['branch_id'] se nastaví jen při přihlášení a nikdy
    // se neobnoví — technik přeřazený mezi pobočkami (nebo po reorganizaci poboček) by
    // jinak zůstal „uvězněný" na staré pobočce: přístup odepřen k zakázkám i špatný /
    // prázdný seznam techniků při zakládání zakázky. Proto vždy načíst z DB a session
    // s ní srovnat.
    if ($tid > 0) {
        try {
            $stmt = $pdo->prepare('SELECT branch_id FROM technicians WHERE id = ? LIMIT 1');
            $stmt->execute([$tid]);
            $branchId = (int)$stmt->fetchColumn();
            if ($branchId > 0) {
                $_SESSION['branch_id'] = $branchId; // udrž session v souladu s DB
                return $cache[$ckey] = $branchId;
            }
        } catch (Throwable $e) {}
    }
    // Účty bez tech_id (admin/personál): respektuj session, jinak výchozí pobočka.
    if (!empty($_SESSION['branch_id'])) {
        return $cache[$ckey] = (int)$_SESSION['branch_id'];
    }
    return $cache[$ckey] = getDefaultBranchId();
}

function isBranchGlobalViewer(): bool {
    // ── JEDINÉ PRAVIDLO VIDITELNOSTI POBOČEK (zjednodušeno 20.7.2026) ──
    // Obě pobočky vidí a napříč nimi spravuje POUZE admin a Boss.
    // Všichni ostatní (manažer i technik/brigádník) vidí JEN svou přidělenou
    // pobočku (technicians.branch_id → getCurrentStaffBranchId). Manažer má na své
    // pobočce plná manažerská práva, ale do druhé pobočky nevidí. Karlín (hlavní
    // pobočka) už NEMÁ žádnou výjimku — je symetrický s Na Příkopě.
    return hasPermission('admin_access') || getCurrentStaffRole() === 'boss';
}

// ─────────────────────────────────────────────────────────────────────────────
// POBOČKOVÉ SKLADY (v3.28.0, 31.7.2026) — sekce Sklad rozdělena na 2 pobočky.
// Vidí obě všichni; PŘIDÁVAT / VYSKLADŇOVAT smí jen zaměstnanec dané pobočky
// (admin + Boss globálně). Vše stávající patří Karlínu (branch_id DEFAULT).
// ─────────────────────────────────────────────────────────────────────────────

/** Runtime doplnění branch_id do skladových tabulek (migrace se na serveru nespouští).
 *  Idempotentní; vše bez pobočky → výchozí pobočka (Karlín). */
function ensureSkladBranchSchema(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    $karlin = getDefaultBranchId() ?: 1;
    foreach (['inventory', 'products', 'stock_locations'] as $tbl) {
        try {
            $has = $pdo->query("SHOW COLUMNS FROM `$tbl` LIKE 'branch_id'")->fetch();
            if ($has) continue;
            $pdo->exec("ALTER TABLE `$tbl` ADD COLUMN `branch_id` INT NOT NULL DEFAULT " . (int)$karlin);
            $pdo->exec("ALTER TABLE `$tbl` ADD INDEX `idx_{$tbl}_branch` (`branch_id`)");
            $pdo->exec("UPDATE `$tbl` SET branch_id = " . (int)$karlin . " WHERE branch_id IS NULL OR branch_id = 0");
        } catch (Throwable $e) { error_log('ensureSkladBranchSchema ' . $tbl . ': ' . $e->getMessage()); }
    }
}

/** Kód pobočky podle id (''=neznámá). */
function skladBranchCode(int $branchId): string {
    foreach (getBranches(false) as $b) if ((int)$b['id'] === $branchId) return (string)$b['code'];
    return '';
}

/** Popisek pobočky VE SKLADU — pobočka „Na Příkopě" se tu píše jako „Praha 1 - Černá Růže"
 *  (přání 31.7.2026); jinde v CRM zůstává původní název pobočky. */
function skladBranchLabel(int $branchId): string {
    if (skladBranchCode($branchId) === 'prikope') return 'Praha 1 - Černá Růže';
    return getBranchLabel($branchId) ?: ('Pobočka ' . $branchId);
}

/** ZKRATKA POBOČKY do kódů umístění: Karlín = K, Černá Růže (Na Příkopě) = CR.
 *  Kód regálu pak vypadá „RegK1" / „RegCR1", police „RegK1-P2" / „RegCR1-P2" —
 *  na štítku je tedy na první pohled vidět, do kterého skladu patří.
 *  Neznámá pobočka: první dvě písmena jejího kódu (aby kód vždycky vznikl). */
function skladBranchShort(int $branchId): string {
    $map = ['karlin' => 'K', 'prikope' => 'CR'];
    $code = skladBranchCode($branchId);
    if (isset($map[$code])) { return $map[$code]; }
    // diakritiku přepsat (jinak by z „černá" zbylo „ERN" → nesmyslná zkratka)
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $code) ?: $code;
    $fallback = strtoupper(preg_replace('/[^A-Za-z]/', '', $ascii));
    if ($fallback !== '') { return substr($fallback, 0, 2); }
    // ZKRATKA NIKDY NEKONČÍ ČÍSLICÍ — jinak by splynula s pořadovým číslem
    // („RegB31" = pobočka B3 regál 1, nebo B31?) a mohla by kolidovat.
    $letters = '';
    $n = max(1, $branchId);
    while ($n > 0) { $letters = chr(65 + (($n - 1) % 26)) . $letters; $n = intdiv($n - 1, 26); }
    return 'X' . $letters;
}

/** Vybraná pobočka Skladu z ?branch=N; 0 = nevybráno / neplatné (→ rozcestník). */
function skladSelectedBranchId(): int {
    $b = (int)($_GET['branch'] ?? 0);
    if ($b <= 0) return 0;
    foreach (getBranches(false) as $br) if ((int)$br['id'] === $b) return $b;
    return 0;
}

/** Pobočka Skladu pro sub-stránky: vybraná, jinak vlastní pobočka přihlášeného. */
function skladBranchOrOwn(): int {
    $b = skladSelectedBranchId();
    return $b > 0 ? $b : getCurrentStaffBranchId();
}

/** Smí přihlášený MĚNIT sklad dané pobočky (přidat díl, vyskladnit, upravit, smazat)?
 *  Prohlížet smí všichni; měnit jen zaměstnanec té pobočky + admin/Boss (globálně). */
function crmCanModifyBranchStock(int $branchId): bool {
    if (isBranchGlobalViewer()) return true;
    return getCurrentStaffBranchId() === (int)$branchId;
}

/** Pobočka skladového DÍLU (inventory) podle id; 0 = díl neexistuje. Prázdný branch → výchozí (Karlín). */
function crmInventoryBranchId(int $inventoryId): int {
    global $pdo;
    try {
        $st = $pdo->prepare("SELECT branch_id FROM inventory WHERE id = ?");
        $st->execute([$inventoryId]);
        $b = $st->fetchColumn();
        return $b === false ? 0 : ((int)$b ?: getDefaultBranchId());
    } catch (Throwable $e) { return 0; }
}

/** Pobočka PRODUKTU podle id; 0 = produkt neexistuje. Prázdný branch → výchozí (Karlín). */
function crmProductBranchId(int $productId): int {
    global $pdo;
    try {
        $st = $pdo->prepare("SELECT branch_id FROM products WHERE id = ?");
        $st->execute([$productId]);
        $b = $st->fetchColumn();
        return $b === false ? 0 : ((int)$b ?: getDefaultBranchId());
    } catch (Throwable $e) { return 0; }
}

/** Runtime sloupec products.hide_eshop (checkbox „Nezobrazovat na e-shopu" v naskladnění):
 *  1 = kus zůstává v CRM, ale feed pro e-shop ho vůbec neposílá. */
function ensureProductsHideEshopColumn(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'hide_eshop'")->fetch()) {
            $pdo->exec("ALTER TABLE products ADD COLUMN hide_eshop TINYINT(1) NOT NULL DEFAULT 0");
        }
    } catch (Throwable $e) { error_log('ensureProductsHideEshopColumn: ' . $e->getMessage()); }
}

/** Pobočka (id) pro „prodejnu" produktu (stock_key): vaclavak = Černá Růže = prikope; jinak Karlín. */
function skladBranchIdForStockKey(string $stockKey): int {
    $code = (strtolower(trim($stockKey)) === 'vaclavak') ? 'prikope' : 'karlin';
    foreach (getBranches(false) as $b) if (($b['code'] ?? '') === $code) return (int)$b['id'];
    return getDefaultBranchId();
}

/** SQL podmínka „produkt je Příslušenství" (kabely, kryty, adaptéry, boxy, sluchátka…) — zrcadlí
 *  kategorii „Příslušenství" na e-shopu: má accessory-slovo v názvu, NEBO název/model neodpovídá
 *  žádnému zařízení/značce (i „kryt na iPhone" = doplněk). Vrací ['sql' => '(…)', 'params' => [acc,dev]].
 *  JEDINÝ zdroj pravdy — používá products.php (filtr) i rozcestník skladu (počty). */
function afxProductAccessoryCond(): array {
    $acc = 'kryt|pouzdr|obal|kabel|adaptér|adapter|redukce|nabíj|charger|řemín|pásek|strap|sklo|fólie|folie|dock|stojan|držák|čtečk|reader|box|externí|case|cover|glass|pencil|stylus|klávesnic|keyboard|myš|mouse|sluchátk|airpods|beats|headphone|earphone|repro|speaker|powerbank|magsafe|airtag|gembird|axagon';
    $dev = 'iphone|ipad|macbook|notebook|laptop|počítač|pocitac|computer|desktop|\bpc\b|thinkpad|thinkbook|ideapad|vivobook|zenbook|aspire|latitude|pavilion|elitebook|probook|imac|mac ?mini|mac ?studio|mac ?pro|watch|[0-9]+ ?mm|playstation|nintendo|xbox|samsung|galaxy|xiaomi|redmi|poco|huawei|honor|asus|doogee|realme|oppo|oneplus|vivo|motorola|nokia|sony|lenovo|garmin|instinct|forerunner|fenix|venu|amazfit|fitbit|dji|pixel|tcl|zte|ulefone|cubot|umidigi';
    // PC komponenty (v4.7.0) mají vlastní záložku — „Kingston 16 GB DDR4" by jinak spadlo
    // sem, protože název neodpovídá žádnému zařízení. Sloupec zakládá ensureProductsCrmColumns().
    if (function_exists('ensureProductsCrmColumns')) { ensureProductsCrmColumns(); }
    return [
        'sql' => "(COALESCE(catalog_kind,'') <> 'component' AND (LOWER(CONCAT(title,' ',COALESCE(model,''))) REGEXP ? OR LOWER(CONCAT(title,' ',COALESCE(model,''))) NOT REGEXP ?))",
        'params' => [$acc, $dev],
    ];
}

/** Datum + ČAS pro „kdo/kdy" výpisy (naskladnění, úpravy, změny…). Kompaktně na jednom řádku:
 *  datum a za ním menší tlumený čas (přání 31.7.2026). $ts = UNIX timestamp nebo datetime string.
 *  Prázdné/nevalidní → „—". */
function crmDateTime($ts, bool $seconds = false): string {
    $t = is_numeric($ts) ? (int)$ts : strtotime((string)$ts);
    if (!$t) return '<span class="text-white-75">—</span>';
    return '<span style="font-size:1em;">' . date('j.n.Y', $t) . '</span>'
        . ' <span class="afx-datetime-t" style="opacity:.78;white-space:nowrap;font-size:1em;font-weight:inherit;">'
        . '<i class="far fa-clock" style="font-size:.82em;margin-right:.18em;"></i>' . date($seconds ? 'H:i:s' : 'H:i', $t)
        . '</span>';
}

/** Faktury a účetnictví smí administrátor a Boss (rozšířeno 16.7.2026 na žádost
 *  admina — dřív jen admin). Mazání zakázek a nastavení systému zůstává adminovi. */
function crmCanManageInvoices(): bool {
    return hasPermission('admin_access') || getCurrentStaffRole() === 'boss';
}

/** Kdo smí VYSTAVOVAT a odesílat faktury: vedení (admin, Boss) a nově i
 *  POBOČKOVÝ MANAŽER (v3.70.0 — manažer fakturuje zákazníkům na své prodejně).
 *  Není to totéž co crmCanManageInvoices(): ta hlídá i doklady totožnosti,
 *  storna pokladních dokladů a počáteční zůstatek — tam manažer nepatří.
 *  (Storno PRODEJE z pokladny má vlastní pravidlo crmCanCancelPosSale() a manažer
 *  ho na své prodejně od 16. 11. 2026 smí.)
 *  Účetní sem NEspadá (má vlastní cestu přes crmCanAccountingEdit), aby se
 *  nerozbilo pravidlo „účetní nemaže a nesahá na provoz". */
function crmCanIssueInvoices(): bool {
    if (empty($_SESSION['user_id']) && empty($_SESSION['tech_id'])) { return false; }
    if (function_exists('crmIsAccountant') && crmIsAccountant()) { return false; }
    return hasPermission('admin_access') || in_array(getCurrentStaffRole(), ['boss', 'manager'], true);
}

/** Přesun hotovosti mezi pokladnami poboček („z trezoru do trezoru“, v4.2.0):
 *  jen vedení — admin, Boss a pobočkový manažer (rozhodnutí majitele 3. 11. 2026).
 *  Účetní hotovostí nehýbe, běžná obsluha kasy nesmí peníze „přelévat“ jinam. */
function crmCanTransferCash(): bool {
    if (empty($_SESSION['user_id']) && empty($_SESSION['tech_id'])) { return false; }
    if (function_exists('crmIsAccountant') && crmIsAccountant()) { return false; }
    return hasPermission('admin_access') || in_array(getCurrentStaffRole(), ['boss', 'manager'], true);
}

/** Kdo se vůbec dostane k fakturám (výpis, vystavení, úprava, tisk, odeslání):
 *  vedení + manažer + role účetní. MAZÁNÍ zůstává crmCanAccountingDelete(). */
function crmCanUseInvoices(): bool {
    return crmCanIssueInvoices()
        || (function_exists('crmCanAccountingEdit') && crmCanAccountingEdit());
}

/** Plná správa katalogů dodavatelů v Nákupech/Skladu (import, přidání dodavatele)
 *  smí administrátor a Boss (rozšířeno 17.7.2026 — Boss má neomezená práva na
 *  Nákupy a Sklad: katalogy, produkty, objednávky). Zbytek sekce mu pokrývají
 *  implicitní práva manage_inventory + procurement_manage v hasPermission(). */
function crmCanManageCatalogs(): bool {
    return hasPermission('admin_access') || getCurrentStaffRole() === 'boss';
}

/** Aktualizace CRM (kontrola + instalace + diagnostika) smí od v4.3.6 KAŽDÝ
 *  přihlášený zaměstnanec (rozhodnutí majitele 20. 11. 2026, dřív jen admin a Boss).
 *  Aktualizace jen stáhne z GitHubu verzi, kterou vydal majitel (git pull --ff-only
 *  + migrace), nic jiného nezmění — ať ji může pustit kdokoli, kdo je zrovna u CRM.
 *  Klientský portál (applefix.help) sem nepatří: klient nemá user_id ani tech_id. */
function crmCanRunUpdates(): bool {
    return !empty($_SESSION['user_id']) || !empty($_SESSION['tech_id']);
}

/** Původ zakázky: 'crm' = vznikla v našem CRM, 'legacy' = import ze zakazkovylist.cz.
 *  Základ pro šedé řádky, sekundární statistiky a vyloučení importu z grafů
 *  (migrace 7/2026 — ostrý běh nastaví 'legacy' všem importovaným).
 *  Zajišťuje i orders.legacy_code — PŮVODNÍ číslo přečíslované zakázky (kolizní
 *  CRM kódy dostanou při migraci novou řadu za maximem listu); staré číslo musí
 *  zůstat dohledatelné: hledání, sken QR/čárového kódu, „(dřív …)" v UI. */
function ensureOrdersSourceColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'source'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN source VARCHAR(16) NOT NULL DEFAULT 'crm', ADD KEY idx_orders_source (source)");
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'legacy_code'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN legacy_code VARCHAR(32) NULL DEFAULT NULL, ADD KEY idx_orders_legacy_code (legacy_code)");
        }
    } catch (Throwable $e) { error_log('ensureOrdersSourceColumn: ' . $e->getMessage()); }
}

/** Kdo smí spravovat NASTAVENÍ (všechny záložky vč. správy administrátorů, záloh
 *  a banky) — administrátor a Boss (majitel firmy). ÚZKÉ oprávnění POUZE pro
 *  Nastavení a jeho endpointy; záměrně NEROZŠIŘUJE admin_access do zbytku CRM
 *  (účetnictví/nákupy/reporty zůstávají beze změny). Rozhodnutí majitele 20.7.2026. */
function crmCanManageSettings(): bool {
    return hasPermission('admin_access') || getCurrentStaffRole() === 'boss';
}

/** ID interního klienta („Interní zakázka" — evidence neveřejných zakázek
 *  pobočky Karlín). Nastavuje setting 'internal_customer_id'; 0 = nepoužívá se. */
function crmInternalCustomerId(): int {
    return (int)get_setting('internal_customer_id', '0');
}

/** Je zakázka/klient interní evidencí (ne skutečný zákazník)? */
function crmIsInternalCustomer($customerId): bool {
    $internal = crmInternalCustomerId();
    return $internal > 0 && (int)$customerId === $internal;
}

/** Historie úprav (audit log) + Kasa-prodejny v Historii = celofiremní přehled napříč
 *  pobočkami → jen admin a Boss (globální diváci). Manažer je pobočkový a audit log má
 *  u většiny záznamů prázdný branch_id, takže by se nedal spolehlivě omezit — proto ho
 *  do Historie NEpustíme (zjednodušeno 20.7.2026). */
function crmCanViewHistory(): bool {
    if (empty($_SESSION['user_id']) && empty($_SESSION['tech_id'])) {
        return false;
    }
    return isBranchGlobalViewer();
}

/** Zakázky VŠECH poboček smí otevřít a upravovat admin, Boss a od v4.3.7 i pobočkový
 *  manažer (rozhodnutí majitele 20. 11. 2026). Týká se jen zakázek — výpis, hledání,
 *  detail a úpravy. Přehledy, tržby, pokladna, sklad a nástěnka zůstávají manažerovi
 *  po jeho pobočce (isBranchGlobalViewer / orderBranchScopeSql se nemění). */
function crmCanSeeAllOrders(): bool {
    if (isBranchGlobalViewer()) { return true; }
    if (function_exists('crmIsAccountant') && crmIsAccountant()) { return false; }
    return getCurrentStaffRole() === 'manager';
}

/** $allOrdersForManager = true jen ve výpisu a hledání zakázek (orders.php,
 *  api/search_orders.php): tam manažer vidí obě pobočky. Nástěnka zůstává po pobočce. */
function addOrderBranchScope(array &$whereClauses, array &$params, string $orderAlias = 'o', bool $allOrdersForManager = false): void {
    if ($allOrdersForManager ? crmCanSeeAllOrders() : isBranchGlobalViewer()) {
        return;
    }
    $branchId = getCurrentStaffBranchId();
    if ($branchId > 0) {
        // Technik musí VŽDY vidět zakázky, které jsou mu přiřazené — i na cizí pobočce.
        // Cross-branch přiřazení je od 1.6.0 povolené, ale scope ho dřív schovával
        // (např. zakázka přijatá Na Příkopě přiřazená technikovi z Karlína).
        $tid = (int)($_SESSION['tech_id'] ?? 0);
        if ($tid > 0) {
            $whereClauses[] = '(' . $orderAlias . '.branch_id = ? OR ' . $orderAlias . '.technician_id = ?)';
            $params[] = $branchId;
            $params[] = $tid;
        } else {
            $whereClauses[] = $orderAlias . '.branch_id = ?';
            $params[] = $branchId;
        }
    }
}

function orderBranchScopeSql(string $column = 'branch_id', string $technicianColumn = ''): string {
    if (isBranchGlobalViewer()) {
        return '';
    }
    $branchId = getCurrentStaffBranchId();
    if ($branchId <= 0) {
        return '';
    }
    // Zakázky přiřazené mně počítám/vidím vždy (cross-branch přiřazení, viz addOrderBranchScope).
    // Zapíná se JEN předáním sloupce technika — jiné tabulky (pos_sales…) technician_id nemají.
    $tid = (int)($_SESSION['tech_id'] ?? 0);
    if ($technicianColumn !== '' && $tid > 0) {
        return ' AND (' . $column . ' = ' . (int)$branchId . ' OR ' . $technicianColumn . ' = ' . $tid . ')';
    }
    return ' AND ' . $column . ' = ' . (int)$branchId;
}

function canAccessOrderBranch(array $order): bool {
    if (empty($_SESSION['user_id']) && empty($_SESSION['tech_id'])) {
        return false;
    }
    if (crmCanSeeAllOrders()) {   // admin, Boss a manažer (v4.3.7)
        return true;
    }
    $orderBranchId = (int)($order['branch_id'] ?? 0);
    // Zakázka bez přiřazené pobočky (NULL/0) není „vlastněna" žádnou pobočkou →
    // smí ji obsloužit kterýkoliv přihlášený zaměstnanec. Týká se hlavně interních
    // zakázek a starších/importovaných zakázek, které vznikly bez branch_id. Jinak by
    // je viděl a měnil jen admin/Boss (globální diváci) a technik dostal „Přístup odepřen".
    if ($orderBranchId <= 0) {
        return true;
    }
    // Přiřazený technik smí na svou zakázku vždy (cross-branch přiřazení, viz addOrderBranchScope).
    $tid = (int)($_SESSION['tech_id'] ?? 0);
    if ($tid > 0 && (int)($order['technician_id'] ?? 0) === $tid) {
        return true;
    }
    return $orderBranchId === getCurrentStaffBranchId();
}

function canAssignTechnicianToOrder(?int $technicianId, ?int $branchId = null): bool {
    global $pdo;
    if (!$technicianId) {
        return true;    // „bez technika" je vždy platná volba
    }
    // Od 1.6.0 (požadavek 15.7.2026): KAŽDÝ zaměstnanec smí zakázce přiřadit
    // KTERÉHOKOLIV aktivního technika (i z jiné pobočky) — dřívější pobočkové
    // omezení blokovalo techniky při zakládání zakázek a změnách stavu.
    // Kontrola zůstává jen na existenci a aktivnosti technika.
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM technicians WHERE id = ? AND is_active = 1');
        $stmt->execute([(int)$technicianId]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Jednorázový backfill: zakázkám bez pobočky (branch_id NULL/0) přiřadí výchozí
 * pobočku (Karlín). Interní zakázky i starší/importované zakázky vznikaly bez
 * branch_id — technici (ne-globální diváci) je pak neviděli v seznamu (orderBranchScopeSql
 * je z listu vyřazuje) ani nemohli měnit jejich stav (canAccessOrderBranch).
 * Gate přes system_settings, aby těžký UPDATE proběhl jen jednou.
 */
function ensureOrdersHaveBranch(): void {
    global $pdo;
    try {
        if (get_setting('orders_branch_backfilled', '') === '1') {
            return;
        }
        $defaultBranch = getDefaultBranchId();
        if ($defaultBranch <= 0) {
            return; // bez definované pobočky nemá backfill smysl — zkusí se příště
        }
        // Pobočku odvodit z přiřazeného technika (jako původní migrace 010), fallback na
        // výchozí (Karlín). Zakázka přiřazená technikovi z jiné pobočky tak dostane SPRÁVNOU
        // pobočku, ne plošně Karlín — jinak by u ní ten technik znovu narazil na „Přístup odepřen".
        $stmt = $pdo->prepare(
            'UPDATE orders o
             LEFT JOIN technicians t ON t.id = o.technician_id
             SET o.branch_id = COALESCE(NULLIF(t.branch_id, 0), ?)
             WHERE o.branch_id IS NULL OR o.branch_id = 0'
        );
        $stmt->execute([$defaultBranch]);
        set_setting('orders_branch_backfilled', '1');
    } catch (Throwable $e) {
        /* backfill nesmí nikdy shodit request */
    }
}

/**
 * Return active technicians visible for the current staff member.
 * Managers/admins see all branches; branch staff only see their branch colleagues.
 * $allBranches = true → VŠICHNI aktivní technici bez ohledu na roli volajícího
 * (výběr technika u zakázky je od 1.6.0 volný pro všechny zaměstnance).
 */
function getActiveTechnicians(bool $allBranches = false): array {
    global $pdo;
    static $cache = [];
    $key = ($allBranches || isBranchGlobalViewer()) ? 'all' : ('branch_' . getCurrentStaffBranchId());
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    try {
        if ($allBranches || isBranchGlobalViewer()) {
            $cache[$key] = $pdo->query(
                'SELECT t.id, t.name, t.branch_id, b.name AS branch_name FROM technicians t LEFT JOIN branches b ON b.id = t.branch_id WHERE t.is_active = 1 ORDER BY b.id ASC, t.name ASC'
            )->fetchAll();
        } else {
            $stmt = $pdo->prepare(
                'SELECT t.id, t.name, t.branch_id, b.name AS branch_name FROM technicians t LEFT JOIN branches b ON b.id = t.branch_id WHERE t.is_active = 1 AND t.branch_id = ? ORDER BY t.name ASC'
            );
            $stmt->execute([getCurrentStaffBranchId()]);
            $cache[$key] = $stmt->fetchAll();
        }
    } catch (Throwable $e) {
        $cache[$key] = [];
    }
    return $cache[$key];
}


/**
 * Get all permissions for a technician
 */
function getTechPermissions($tech_id) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT permission FROM tech_permissions WHERE technician_id = ?");
    $stmt->execute([$tech_id]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Set permissions for a technician (replaces all existing)
 */
function setTechPermissions($tech_id, $permissions) {
    global $pdo;
    
    // Delete existing
    $stmt = $pdo->prepare("DELETE FROM tech_permissions WHERE technician_id = ?");
    $stmt->execute([$tech_id]);
    
    // Insert new
    if (!empty($permissions)) {
        $stmt = $pdo->prepare("INSERT INTO tech_permissions (technician_id, permission) VALUES (?, ?)");
        foreach ($permissions as $perm) {
            $stmt->execute([$tech_id, $perm]);
        }
    }

    // Změna se musí projevit hned i tomu, komu se práva mění a je zrovna
    // přihlášený — proto razítko pro cizí relace, ne jen vlastní cache.
    crmBumpStaffPermsRev();
}

/**
 * Available permissions list with descriptions
 */
function getAvailablePermissions() {
    return [
        'admin_access' => ['name' => __('perm_admin_access'), 'desc' => __('perm_admin_access_desc'), 'icon' => 'fas fa-crown text-warning'],
        // 'view_all_orders' schválně chybí: nikde se nečetlo (viditelnost poboček řídí
        // výhradně isBranchGlobalViewer — admin/Boss, rozhodnutí majitele 20.7.2026);
        // zaškrtnutí bez účinku jen mátlo.
        'edit_orders' => ['name' => __('perm_edit_orders'), 'desc' => __('perm_edit_orders_desc'), 'icon' => 'fas fa-edit text-primary'],
        'edit_customers' => ['name' => __('perm_edit_customers'), 'desc' => __('perm_edit_customers_desc'), 'icon' => 'fas fa-user-edit text-success'],
        'manage_inventory' => ['name' => 'Inventory management', 'desc' => 'Can edit inventory, adjust stock quantity, and work with the parts catalog.', 'icon' => 'fas fa-boxes text-info'],
        'procurement_manage' => ['name' => 'Procurement management', 'desc' => 'Can manage the procurement queue, mark parts as ordered/received, and delete requests.', 'icon' => 'fas fa-truck-loading text-warning'],
        'view_reports_all' => ['name' => 'Reports for all employees', 'desc' => 'Can view summary and individual reports for all technicians.', 'icon' => 'fas fa-chart-line text-success'],
        'manage_passwords' => ['name' => __('perm_manage_passwords'), 'desc' => __('perm_manage_passwords_desc'), 'icon' => 'fas fa-key text-danger'],
    ];
}

function getDeviceIcon($type) {
    switch ($type) {
        case 'Phone': return '📱';
        case 'Notebook': return '💻';
        case 'PC': return '🖥️';
        case 'Tablet': return '📟';
        case 'HDD': return '💾';
        case 'Computer': return '🖥️';
        default: return '🛠️';
    }
}

function normalizePhoneForTel(?string $phone): string {
    $phone = trim((string)$phone);
    if ($phone === '') {
        return '';
    }

    $hasPlus = strpos($phone, '+') === 0;
    $digits = preg_replace('/\D+/', '', $phone);
    if ($digits === null || $digits === '') {
        return '';
    }

    return $hasPlus ? ('+' . $digits) : $digits;
}

function normalizeEmailForMailto(?string $email): string {
    $email = trim((string)$email);
    if ($email === '') {
        return '';
    }

    return str_replace(["\r", "\n"], '', $email);
}

function getOrderStatusDefinitions(): array {
    return [
        // ── Aktuální stavový model (od 7/2026) — jen tyto lze nově vybrat ──
        'Přijato' => ['group' => 'new', 'badge' => 'new'],
        'Přijato z RepairPluginu' => ['group' => 'new', 'badge' => 'repairplugin'],
        'Čeká na technika' => ['group' => 'new', 'badge' => 'handoff'],
        'V opravě' => ['group' => 'in_progress', 'badge' => 'progress'],
        'V opravě - v externím servisu' => ['group' => 'in_progress', 'badge' => 'progress'],
        'V opravě - v autorizovaném servisu' => ['group' => 'in_progress', 'badge' => 'progress'],
        'Čeká na díl' => ['group' => 'waiting_parts', 'badge' => 'waiting'],
        'Připraveno k převzetí' => ['group' => 'completed', 'badge' => 'completed'],
        'Vydáno - čeká na platbu' => ['group' => 'collected', 'badge' => 'uncollected'],
        'Vydáno' => ['group' => 'collected', 'badge' => 'collected'],
        'Nevyzvednuto' => ['group' => 'uncollected', 'badge' => 'uncollected'],
        'Stornováno' => ['group' => 'cancelled', 'badge' => 'cancelled'],
        // ── Legacy stavy: jen pro zobrazení starších/importovaných zakázek ──
        'Zakládá se' => ['group' => 'new', 'badge' => 'new', 'legacy' => true],
        'V opravě zák. desky' => ['group' => 'in_progress', 'badge' => 'progress', 'legacy' => true],
        'V externím servisu' => ['group' => 'in_progress', 'badge' => 'progress', 'legacy' => true],
        'V aut. servisu' => ['group' => 'in_progress', 'badge' => 'progress', 'legacy' => true],
        'Čeká na zákazníka' => ['group' => 'pending_approval', 'badge' => 'pending', 'legacy' => true],
        'Čeká na platbu' => ['group' => 'pending_approval', 'badge' => 'pending', 'legacy' => true],
        'Vydáno - ČR' => ['group' => 'collected', 'badge' => 'collected', 'legacy' => true],
    ];
}

function getLegacyOrderStatusAliases(): array {
    return [
        'new' => ['New', 'Новый', 'Nová', 'Černá růže'],
        'pending_approval' => ['Pending Approval', 'На согласовании', 'K odsouhlasení', 'Čeká na schválení'],
        'in_progress' => ['In Progress', 'В работе', 'V práci', 'V procesu', 'Provádí se'],
        'waiting_parts' => ['Waiting for Parts', 'Ожидание запчастей', 'Čeká na díly', 'Čeká na díl', 'Ceka na dil', 'Čeká na diel'],
        'completed' => ['Completed', 'Готов', 'Hotovo'],
        'uncollected' => ['Uncollected'],
        'collected' => ['Collected', 'Выдан', 'Vydáno'],
        'cancelled' => ['Cancelled', 'Отменен', 'Zrušeno'],
    ];
}

function getOrderStatusAliases(): array {
    $aliases = getLegacyOrderStatusAliases();
    foreach (getOrderStatusDefinitions() as $status => $meta) {
        $aliases[$meta['group']][] = $status;
        if (($meta['badge'] ?? '') === 'uncollected') {
            $aliases['uncollected'][] = $status;
        }
    }
    foreach ($aliases as $key => $values) {
        $aliases[$key] = array_values(array_unique($values));
    }
    $aliases['done'] = array_values(array_unique(array_merge($aliases['completed'], $aliases['uncollected'], $aliases['collected'])));
    $aliases['active'] = array_values(array_unique(array_merge($aliases['new'], $aliases['pending_approval'], $aliases['in_progress'], $aliases['waiting_parts'])));
    $aliases['terminal'] = array_values(array_unique(array_merge($aliases['done'], $aliases['cancelled'])));
    return $aliases;
}

function getOrderStatusList(string $key): array {
    $aliases = getOrderStatusAliases();
    return $aliases[$key] ?? [$key];
}

function getOrderStatusOptions(bool $includeLegacy = false, ?string $ensureStatus = null): array {
    $options = [];
    foreach (getOrderStatusDefinitions() as $status => $meta) {
        if (!$includeLegacy && !empty($meta['legacy'])) { continue; }
        $options[$status] = getOrderStatusLabel($status);   // value česky, popisek dle jazyka
    }
    // u starší zakázky nabídnout i její aktuální (legacy) stav, ať se formulářem nezmění omylem
    if ($ensureStatus !== null && $ensureStatus !== '' && !isset($options[$ensureStatus])) {
        $options = [$ensureStatus => getOrderStatusLabel($ensureStatus)] + $options;
    }
    return $options;
}

function getOrderCanonicalStatuses(): array {
    return array_keys(getOrderStatusDefinitions());
}

function getAllowedOrderFilterStatuses(): array {
    $statuses = getOrderCanonicalStatuses();

    foreach (getOrderStatusAliases() as $items) {
        foreach ($items as $status) {
            if (is_string($status) && trim($status) !== '') {
                $statuses[] = $status;
            }
        }
    }

    return array_values(array_unique($statuses));
}

function getDefaultOrderStatus(): string {
    return 'Přijato';
}

function getCanonicalOrderStatusByGroup(string $group): ?string {
    return [
        'new' => 'Přijato',
        'pending_approval' => 'Čeká na zákazníka',
        'in_progress' => 'V opravě',
        'waiting_parts' => 'Čeká na díl',
        'completed' => 'Připraveno k převzetí',
        'uncollected' => 'Nevyzvednuto',
        'collected' => 'Vydáno',
        'cancelled' => 'Stornováno',
    ][$group] ?? null;
}

function normalizeOrderStatus(?string $status): string {
    $status = trim((string)$status);
    if ($status === '') {
        return getDefaultOrderStatus();
    }
    if (isset(getOrderStatusDefinitions()[$status])) {
        return $status;
    }
    if (isOrderStatusIn($status, 'uncollected')) {
        return getCanonicalOrderStatusByGroup('uncollected') ?? getDefaultOrderStatus();
    }
    $group = getOrderStatusGroup($status);
    return $group ? (getCanonicalOrderStatusByGroup($group) ?? $status) : $status;
}

function getOrderStatusGroup(string $status): ?string {
    foreach (getOrderStatusAliases() as $group => $statuses) {
        if (in_array($group, ['done', 'active', 'terminal'], true)) {
            continue;
        }
        if (in_array($status, $statuses, true)) {
            return $group;
        }
    }
    return null;
}

/**
 * Stavy, které má ukázat filtr „?filter=<stav>" v přehledu zakázek (v4.1.3).
 *  - výchozí: PŘESNĚ zvolený stav + jeho staré/cizojazyčné aliasy téže skupiny
 *    („Připraveno k převzetí" = i Hotovo/Completed, ale už NE Vydáno/Nevyzvednuto,
 *    které dřív přibalovala skupina 'done'; „Vydáno" už neukazuje „Vydáno - čeká na platbu")
 *  - $wholeGroup (dlaždice s počty, pruh na Nástěnce): celá skupina stavu, aby číslo
 *    na dlaždici sedělo na výpis („V opravě" = i externí/autorizovaný servis)
 */
function getOrderStatusFilterList(string $status, bool $wholeGroup = false): array {
    $group = getOrderStatusGroup($status);
    if ($group === null) { return [$status]; }
    $list = getOrderStatusList($group);
    if ($wholeGroup) { return $list; }
    $canonical = array_keys(array_filter(getOrderStatusDefinitions(), static fn($m) => empty($m['legacy'])));
    return array_values(array_filter($list, static fn($s) => $s === $status || !in_array($s, $canonical, true)));
}

function isOrderStatusIn(?string $status, string $key): bool {
    return in_array((string)$status, getOrderStatusList($key), true);
}

function orderStatusSqlIn(PDO $pdo, string $key): string {
    return implode(',', array_map(static fn($status) => $pdo->quote($status), getOrderStatusList($key)));
}

/**
 * Překlady kanonických stavů zakázek (DB hodnota zůstává VŽDY česky —
 * překládá se jen zobrazený popisek dle zvoleného jazyka).
 */
function getOrderStatusTranslations(): array {
    return [
        'en' => [
            'Přijato' => 'Received',
            'Přijato z RepairPluginu' => 'Received from the applefix.cz booking system',
            'Čeká na technika' => 'Waiting for technician',
            'V opravě' => 'In Repair',
            'V opravě - v externím servisu' => 'In Repair — External Service',
            'V opravě - v autorizovaném servisu' => 'In Repair — Authorized Service',
            'Čeká na díl' => 'Waiting for Part',
            'Připraveno k převzetí' => 'Ready for Pickup',
            'Vydáno - čeká na platbu' => 'Collected — Awaiting Payment',
            'Vydáno' => 'Collected',
            'Nevyzvednuto' => 'Not Collected',
            'Stornováno' => 'Cancelled',
            'Zakládá se' => 'Being Created',
            'V opravě zák. desky' => 'In Repair — Logic Board',
            'V externím servisu' => 'External Service',
            'V aut. servisu' => 'Authorized Service',
            'Čeká na zákazníka' => 'Waiting for Customer',
            'Čeká na platbu' => 'Awaiting Payment',
            'Vydáno - ČR' => 'Collected (CZ)',
        ],
        'ru' => [
            'Přijato' => 'Принято',
            'Přijato z RepairPluginu' => 'Принято из системы бронирования applefix.cz',
            'Čeká na technika' => 'Ожидает техника',
            'V opravě' => 'В ремонте',
            'V opravě - v externím servisu' => 'В ремонте — внешний сервис',
            'V opravě - v autorizovaném servisu' => 'В ремонте — авторизованный сервис',
            'Čeká na díl' => 'Ожидает запчасть',
            'Připraveno k převzetí' => 'Готово к выдаче',
            'Vydáno - čeká na platbu' => 'Выдано — ждёт оплаты',
            'Vydáno' => 'Выдано',
            'Nevyzvednuto' => 'Не забрано',
            'Stornováno' => 'Отменено',
            'Zakládá se' => 'Создаётся',
            'V opravě zák. desky' => 'Ремонт платы',
            'V externím servisu' => 'Внешний сервис',
            'V aut. servisu' => 'Авторизованный сервис',
            'Čeká na zákazníka' => 'Ожидание клиента',
            'Čeká na platbu' => 'Ожидание оплаты',
            'Vydáno - ČR' => 'Выдано (CZ)',
        ],
    ];
}

function getOrderStatusLabel(string $status): string {
    if (isset(getOrderStatusDefinitions()[$status])) {
        $lang = crm_get_language();
        if ($lang !== 'cs') {
            $map = getOrderStatusTranslations();
            return $map[$lang][$status] ?? $status;
        }
        // Hodnota v databázi zůstává „Přijato z RepairPluginu“ (je na ni navázané zakládání
        // webových zakázek, barvy i filtry); RepairPlugin už ale nejede, rezervace jdou
        // z vlastního rezervačního systému webu — proto jiný popisek (v4.7.7).
        if ($status === 'Přijato z RepairPluginu') return 'Přijato z rezervačního systému applefix.cz';
        return $status;
    }
    $legacyLabels = [
        'New' => __('new'),
        'Новый' => __('new'),
        'Nová' => __('new'),
        'Pending Approval' => __('pending_approval'),
        'На согласовании' => __('pending_approval'),
        'K odsouhlasení' => __('pending_approval'),
        'Čeká na schválení' => __('pending_approval'),
        'In Progress' => __('in_progress'),
        'В работе' => __('in_progress'),
        'V práci' => __('in_progress'),
        'V procesu' => __('in_progress'),
        'Provádí se' => __('in_progress'),
        'Waiting for Parts' => __('waiting_parts'),
        'Ожидание запчастей' => __('waiting_parts'),
        'Čeká na díly' => __('waiting_parts'),
        'Čeká na díl' => __('waiting_parts'),
        'Ceka na dil' => __('waiting_parts'),
        'Čeká na diel' => __('waiting_parts'),
        'Completed' => __('status_completed'),
        'Готов' => __('status_completed'),
        'Hotovo' => __('status_completed'),
        'Uncollected' => __('status_uncollected'),
        'Collected' => __('status_collected'),
        'Выдан' => __('status_collected'),
        'Vydáno' => __('status_collected'),
        'Cancelled' => __('status_cancelled'),
        'Отменен' => __('status_cancelled'),
        'Zrušeno' => __('status_cancelled'),
    ];
    return $legacyLabels[$status] ?? $status;
}

function orderDisplayCode(array $order): string
{
    $orderCode = trim((string)($order['order_code'] ?? ''));
    return $orderCode !== '' ? $orderCode : '#' . (int)($order['id'] ?? 0);
}

/** „ (dřív APFAZ…)" — původní číslo přečíslované zakázky (migrace 7/2026).
 *  Prázdný řetězec, pokud zakázka legacy_code nemá; $lang pro klientský portál/dokumenty. */
function orderLegacySuffix(array $order, ?string $lang = null): string
{
    $legacy = trim((string)($order['legacy_code'] ?? ''));
    if ($legacy === '') return '';
    return ' (' . __('ord_prev_code', $lang) . ' ' . $legacy . ')';
}

/**
 * Vygeneruje další číslo zakázky navazující na importovanou řadu
 * (tvar PREFIX+číslo, např. APFAZ2600485 -> APFAZ2600486).
 * Vrací null, pokud v DB žádný kód v tomto tvaru není (fallback = bez kódu).
 */
function generateNextOrderCode(PDO $pdo): ?string
{
    try {
        $row = $pdo->query(
            "SELECT order_code FROM orders
             WHERE order_code REGEXP '^[A-Za-z]+[0-9]+$'
             ORDER BY CAST(REGEXP_REPLACE(order_code, '[^0-9]', '') AS UNSIGNED) DESC
             LIMIT 1"
        )->fetch();
    } catch (Throwable $e) {
        // REGEXP/REGEXP_REPLACE nemusí být k dispozici → jednodušší dotaz (řada APFAZ…)
        try {
            $row = $pdo->query(
                "SELECT order_code FROM orders
                 WHERE order_code LIKE 'APFAZ%'
                 ORDER BY LENGTH(order_code) DESC, order_code DESC
                 LIMIT 1"
            )->fetch();
        } catch (Throwable $e2) {
            return null;   // DB nedostupná — INSERT by stejně selhal
        }
    }
    if (!$row || !preg_match('/^([A-Za-z]+)([0-9]+)$/', (string)$row['order_code'], $m)) {
        // V DB zatím žádný kód v očekávaném tvaru → založit novou řadu APFAZ<rr>00001,
        // ať zakázka NIKDY nezůstane bez kódu (jinak by se uživateli ukazovalo interní #ID).
        $m = [null, 'APFAZ', date('y') . '00000'];
    }
    $prefix = $m[1];
    $digits = $m[2];
    $len = strlen($digits);
    $next = (int)$digits + 1;
    // pojistka proti kolizi (souběžné založení)
    for ($i = 0; $i < 50; $i++) {
        $candidate = $prefix . str_pad((string)$next, $len, '0', STR_PAD_LEFT);
        $chk = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE order_code = ?');
        $chk->execute([$candidate]);
        if ((int)$chk->fetchColumn() === 0) {
            return $candidate;
        }
        $next++;
    }
    return null;
}

function orderSortSql(string $alias = 'o', ?string $exactIdExpression = null): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        $alias = 'o';
    }

    $parts = [];
    if ($exactIdExpression !== null && trim($exactIdExpression) !== '') {
        $parts[] = '(CASE WHEN ' . $exactIdExpression . ' THEN 0 ELSE 1 END)';
    }
    $parts[] = "(CASE WHEN {$alias}.order_code REGEXP '^[A-Za-z]+[0-9]+$' THEN 0 ELSE 1 END)";
    $parts[] = "CAST(NULLIF(REGEXP_REPLACE(COALESCE({$alias}.order_code, ''), '[^0-9]', ''), '') AS UNSIGNED) DESC";
    $parts[] = "{$alias}.created_at DESC";
    $parts[] = "{$alias}.id DESC";

    return implode(",\n                ", $parts);
}

/* ── ŘAZENÍ STRÁNKOVANÝCH SEZNAMŮ PODLE SLOUPCE (v4.6.0) ──────────────────────
   Klik na záhlaví (assets/js/table-sort.js) přejde na ?sort=klíč&dir=asc|desc.
   Stránka si klíče přeloží na SQL přes bílý seznam — do ORDER BY nikdy nejde nic
   z URL napřímo. Výchozí řazení zůstává přesně to, co stránka měla dosud. */

/**
 * @param array  $allowed    klíč => SQL výraz (bez ASC/DESC), např. ['created' => 'o.created_at']
 * @param string $defaultSql kompletní výchozí ORDER BY výraz (bez „ORDER BY"), když sort chybí/je neznámý
 * @return array ['key' => string|'', 'dir' => 'asc'|'desc'|'', 'sql' => string, 'active' => bool]
 */
function crmListSort(array $allowed, string $defaultSql): array {
    $key = (string)($_GET['sort'] ?? '');
    $dir = strtolower((string)($_GET['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
    if ($key === '' || !isset($allowed[$key])) {
        return ['key' => '', 'dir' => '', 'sql' => $defaultSql, 'active' => false];
    }
    $expr = (string)$allowed[$key];
    // u výrazu s víc částmi (a, b) dostane směr každá část
    $parts = array_map('trim', preg_split('/,(?![^()]*\))/', $expr));
    $sql = implode(', ', array_map(static fn(string $p): string => $p . ' ' . strtoupper($dir), $parts));
    return ['key' => $key, 'dir' => $dir, 'sql' => $sql, 'active' => true];
}

/** Atributy pro <table …> stránkovaného seznamu (server režim řazení). */
function crmSortTableAttrs(array $sort): string {
    return ' data-sort-url="1" data-sort-key="' . htmlspecialchars((string)$sort['key'], ENT_QUOTES) . '"'
        . ' data-sort-dir="' . htmlspecialchars((string)$sort['dir'], ENT_QUOTES) . '"';
}

/** Záhlaví sloupce s klíčem řazení: <th data-sort-key="…" …>Popisek</th>. $attrs = další atributy (class, style…). */
function crmSortTh(string $key, string $label, string $attrs = ''): string {
    return '<th data-sort-key="' . htmlspecialchars($key, ENT_QUOTES) . '"' . ($attrs !== '' ? ' ' . $attrs : '') . '>' . $label . '</th>';
}

/** Parametry sort/dir k přenesení do odkazů stránkování (http_build_query). */
function crmSortQueryParams(array $sort): array {
    return $sort['active'] ? ['sort' => $sort['key'], 'dir' => $sort['dir']] : [];
}

function sqlPlaceholders(array $values): string {
    return implode(',', array_fill(0, count($values), '?'));
}

/** Returns the colour token for a status (new|pending|progress|waiting|completed|uncollected|collected|cancelled|default). */
function getOrderStatusBadgeToken($status): string {
    $status = preg_replace('/\s+/u', ' ', trim((string)$status));
    $definitions = getOrderStatusDefinitions();
    $badge = $definitions[$status]['badge'] ?? null;
    if ($badge === null) {
        // dohledání bez ohledu na velikost písmen (importy / starší DB hodnoty)
        static $lcMap = null;
        if ($lcMap === null) {
            $lcMap = [];
            foreach ($definitions as $key => $meta) { $lcMap[mb_strtolower($key)] = $meta['badge']; }
        }
        $badge = $lcMap[mb_strtolower($status)] ?? null;
    }
    if ($badge === null) {
        $group = getOrderStatusGroup($status);
        $badge = [
            'new' => 'new',
            'pending_approval' => 'pending',
            'in_progress' => 'progress',
            'waiting_parts' => 'waiting',
            'completed' => isOrderStatusIn($status, 'uncollected') ? 'uncollected' : 'completed',
            'uncollected' => 'uncollected',
            'collected' => 'collected',
            'cancelled' => 'cancelled',
        ][$group] ?? 'default';
    }
    return (string)$badge;
}

function getStatusBadge($status) {
    $badge = getOrderStatusBadgeToken($status);
    return '<span class="badge status-pill status-pill--'.$badge.'">' . e(getOrderStatusLabel((string)$status)) . '</span>';
}

// ── Priorita zakázky (Low = Klidná · Normal = Normální · High = Urgentní) ────

/** Povolené hodnoty priority (DB hodnoty zůstávají anglicky, popisky se překládají). */
function getOrderPriorityValues(): array {
    return ['Low', 'Normal', 'High'];
}

function normalizeOrderPriority($priority): string {
    $priority = trim((string)$priority);
    return in_array($priority, getOrderPriorityValues(), true) ? $priority : 'Normal';
}

function getOrderPriorityLabel($priority): string {
    return match (normalizeOrderPriority($priority)) {
        'Low' => __('priority_low'),
        'High' => __('priority_high'),
        default => __('priority_normal'),
    };
}

/** Volby pro dropdown priority — vzestupně: Klidná, Normální, Urgentní. */
function getOrderPriorityOptions(): array {
    return [
        'Low' => __('priority_low'),
        'Normal' => __('priority_normal'),
        'High' => __('priority_high'),
    ];
}

function getOrderPriorityBadge($priority, ?string $orderStatus = null): string {
    $p = normalizeOrderPriority($priority);
    $token = strtolower($p);
    $icon = $p === 'High' ? '🔥 ' : '';
    // Vydaná zakázka: urgence už nehoří — šedý badge bez ohně, ať seznam nekřičí
    if ($p === 'High' && $orderStatus !== null && $orderStatus !== '' && isOrderStatusIn($orderStatus, 'collected')) {
        return '<span class="badge priority-pill priority-pill--muted">' . e(getOrderPriorityLabel($p)) . '</span>';
    }
    return '<span class="badge priority-pill priority-pill--' . $token . '">' . $icon . e(getOrderPriorityLabel($p)) . '</span>';
}


function formatMoney($amount) {
    global $pdo;
    $currency = get_setting('currency', 'Kč');
    // Ceny v Kč zobrazujeme bez desetinných míst (zaokrouhleno na celé koruny).
    return number_format((float)$amount, 0, ',', ' ') . ' ' . $currency;
}

/** Relativní český popis dne k datu (dnes/včera/před N dny), jinak ''. */
function crmRelativeDayLabel(int $ts): string {
    $day = strtotime(date('Y-m-d', $ts));
    $diff = (int)floor((strtotime('today') - $day) / 86400);
    if ($diff === 0) return 'dnes';
    if ($diff === 1) return 'včera';
    if ($diff >= 2 && $diff <= 6) return 'před ' . $diff . ' dny';
    return '';
}

/**
 * Lidsky čitelné datum a čas v češtině: „pátek 17. července 2026 · 11:07 (dnes)".
 * Přijme ISO 8601 (git %cI) i „Y-m-d H:i". Používá se hlavně v sekci Aktualizace.
 */
function crmCzechDateTime(?string $isoOrDate, bool $withWeekday = true, bool $withRelative = true): string {
    $isoOrDate = trim((string)$isoOrDate);
    if ($isoOrDate === '') return '';
    $ts = strtotime($isoOrDate);
    if ($ts === false) return $isoOrDate;
    $days = ['neděle', 'pondělí', 'úterý', 'středa', 'čtvrtek', 'pátek', 'sobota'];
    $months = ['', 'ledna', 'února', 'března', 'dubna', 'května', 'června', 'července', 'srpna', 'září', 'října', 'listopadu', 'prosince'];
    $out = ($withWeekday ? $days[(int)date('w', $ts)] . ' ' : '')
        . (int)date('j', $ts) . '. ' . $months[(int)date('n', $ts)] . ' ' . date('Y', $ts)
        . ' · ' . date('H:i', $ts);
    if ($withRelative) {
        $rel = crmRelativeDayLabel($ts);
        if ($rel !== '') { $out .= ' (' . $rel . ')'; }
    }
    return $out;
}

function get_setting($key, $default = '') {
    global $pdo;
    static $cache = [];
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        if ($val !== false) {
            $cache[$key] = $val;
            return $val;
        }
    } catch (Exception $e) {
        $cache[$key] = $default;
        return $default;
    }
    $cache[$key] = $default;
    return $default;
}

function get_setting_with_fallback($key, $default = '', ?string $envKey = null) {
    $value = trim((string) get_setting($key, ''));
    if ($value !== '') {
        return $value;
    }

    if ($envKey) {
        $envValue = trim((string) getenv($envKey));
        if ($envValue !== '') {
            return $envValue;
        }
    }

    return $default;
}

function set_setting($key, $value) {
    global $pdo;
    $stmt = $pdo->prepare("REPLACE INTO system_settings (setting_key, setting_value) VALUES (?, ?)");
    return $stmt->execute([$key, $value]);
}

/**
 * Odeslání HTML e-mailu přes SMTP (bez externí knihovny — socket klient,
 * AUTH LOGIN, STARTTLS/SSL). Nastavení z system_settings (smtp_*).
 * Vrací [bool ok, string error]. Volitelně příloha [filename, mime, data].
 */
/** Prostá textová verze HTML e-mailu (multipart/alternative).
 *  E-mail bez textové části filtry penalizují (MIME_HTML_ONLY) a čtečky bez HTML
 *  ho nezobrazí vůbec. Odkazy se vypisují jako „text (adresa)". */
function crmHtmlToPlainText(string $html): string
{
    $t = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
    $t = preg_replace('#<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', '$2 ($1)', $t) ?? $t;
    $t = preg_replace('#<(br|/p|/div|/tr|/h[1-6]|/li)\s*/?>#i', "\n", $t) ?? $t;
    $t = preg_replace('#<li\b[^>]*>#i', '- ', $t) ?? $t;
    $t = strip_tags($t);
    $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = preg_replace('/[ \t]+/u', ' ', $t) ?? $t;
    $t = preg_replace('/\n{3,}/u', "\n\n", $t) ?? $t;
    $t = implode("\n", array_map('trim', explode("\n", $t)));
    return trim($t);
}

function smtpSendMail(string $to, string $subject, string $htmlBody, ?array $attachment = null): array
{
    $host = trim((string) get_setting('smtp_host'));
    $port = (int) (get_setting('smtp_port', '587') ?: 587);
    $secure = get_setting('smtp_secure', 'tls');           // tls | ssl | none
    $user = trim((string) get_setting('smtp_user'));
    $pass = (string) get_setting('smtp_pass');
    $fromEmail = trim((string) get_setting('smtp_from_email')) ?: $user;
    $fromName  = trim((string) get_setting('smtp_from_name')) ?: get_setting('company_name', 'AppleFix');

    if ($host === '' || $fromEmail === '') {
        return [false, 'SMTP není nastavené (Nastavení → Integrace → E-mail).'];
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return [false, 'Neplatná e-mailová adresa klienta.'];
    }

    $eol = "\r\n";
    $transport = ($secure === 'ssl') ? "ssl://$host" : $host;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $fp = @stream_socket_client("$transport:$port", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) { return [false, "Spojení k SMTP selhalo: $errstr ($errno)"]; }
    stream_set_timeout($fp, 15);

    $read = function () use ($fp) {
        $data = '';
        while (($line = fgets($fp, 515)) !== false) {
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        return $data;
    };
    $cmd = function ($c) use ($fp, $read) { fwrite($fp, $c . "\r\n"); return $read(); };
    $code = fn($r) => (int) substr(trim((string)$r), 0, 3);

    $err = null;
    try {
        if ($code($read()) !== 220) throw new Exception('SMTP nepozdravil (220).');
        $ehloHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', $_SERVER['SERVER_NAME'] ?? 'localhost');
        $r = $cmd("EHLO $ehloHost");
        if ($secure === 'tls') {
            if ($code($cmd('STARTTLS')) !== 220) throw new Exception('STARTTLS odmítnut.');
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT)) {
                throw new Exception('Nepodařilo se navázat TLS.');
            }
            $cmd("EHLO $ehloHost");
        }
        if ($user !== '') {
            if ($code($cmd('AUTH LOGIN')) !== 334) throw new Exception('AUTH LOGIN odmítnut.');
            if ($code($cmd(base64_encode($user))) !== 334) throw new Exception('SMTP nepřijal uživatele.');
            if ($code($cmd(base64_encode($pass))) !== 235) throw new Exception('Přihlášení k SMTP selhalo (heslo?).');
        }
        if ($code($cmd("MAIL FROM:<$fromEmail>")) !== 250) throw new Exception('MAIL FROM odmítnut.');
        if ($code($cmd("RCPT TO:<$to>")) !== 250) throw new Exception('Příjemce odmítnut.');
        if ($code($cmd('DATA')) !== 354) throw new Exception('DATA odmítnuto.');

        $boundary = 'afx_' . bin2hex(random_bytes(8));
        $altBoundary = 'afxalt_' . bin2hex(random_bytes(8));
        // DORUČITELNOST (v3.57.1): chybějící Message-ID je jeden z nejsilnějších
        // spam signálů (filtry ho čekají u každé legitimní zprávy) a HTML bez
        // textové alternativy taky. Doména Message-ID musí sedět s From kvůli DMARC.
        $msgDomain = strstr($fromEmail, '@') !== false ? substr(strrchr($fromEmail, '@'), 1) : 'applefix.cz';
        $textBody = crmHtmlToPlainText($htmlBody);
        if ($textBody === '') { $textBody = strip_tags($htmlBody); }

        $headers  = 'From: ' . mb_encode_mimeheader($fromName) . " <$fromEmail>" . $eol;
        $headers .= "To: <$to>" . $eol;
        $headers .= 'Subject: ' . mb_encode_mimeheader($subject) . $eol;
        $headers .= 'MIME-Version: 1.0' . $eol;
        $headers .= 'Date: ' . date('r') . $eol;
        $headers .= 'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $msgDomain . '>' . $eol;
        $headers .= 'Reply-To: ' . mb_encode_mimeheader($fromName) . " <$fromEmail>" . $eol;
        $headers .= 'Auto-Submitted: auto-generated' . $eol;   // transakční pošta, ne kampaň

        // tělo = text + HTML v multipart/alternative (u příloh zabalené do multipart/mixed)
        $alt  = "--$altBoundary" . $eol;
        $alt .= 'Content-Type: text/plain; charset=UTF-8' . $eol;
        $alt .= 'Content-Transfer-Encoding: base64' . $eol . $eol;
        $alt .= chunk_split(base64_encode($textBody)) . $eol;
        $alt .= "--$altBoundary" . $eol;
        $alt .= 'Content-Type: text/html; charset=UTF-8' . $eol;
        $alt .= 'Content-Transfer-Encoding: base64' . $eol . $eol;
        $alt .= chunk_split(base64_encode($htmlBody)) . $eol;
        $alt .= "--$altBoundary--" . $eol;

        if ($attachment) {
            $headers .= "Content-Type: multipart/mixed; boundary=\"$boundary\"" . $eol . $eol;
            $body  = "--$boundary" . $eol;
            $body .= "Content-Type: multipart/alternative; boundary=\"$altBoundary\"" . $eol . $eol;
            $body .= $alt;
            $body .= "--$boundary" . $eol;
            $body .= 'Content-Type: ' . $attachment['mime'] . '; name="' . $attachment['filename'] . '"' . $eol;
            $body .= 'Content-Transfer-Encoding: base64' . $eol;
            $body .= 'Content-Disposition: attachment; filename="' . $attachment['filename'] . '"' . $eol . $eol;
            $body .= chunk_split(base64_encode($attachment['data'])) . $eol;
            $body .= "--$boundary--" . $eol;
        } else {
            $headers .= "Content-Type: multipart/alternative; boundary=\"$altBoundary\"" . $eol . $eol;
            $body = $alt;
        }
        // tečkování řádků začínajících tečkou (RFC 5321)
        $data = preg_replace('/^\./m', '..', $headers . $body);
        fwrite($fp, $data . $eol . '.' . $eol);
        if ($code($read()) !== 250) throw new Exception('Server nepřijal zprávu.');
        $cmd('QUIT');
    } catch (Exception $e) {
        $err = $e->getMessage();
    }
    fclose($fp);
    return $err ? [false, $err] : [true, ''];
}

function getDeviceBrands() {
    global $pdo;
    try {
        return $pdo->query("SELECT brand_name FROM device_brands ORDER BY brand_name ASC")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        return ['Apple', 'Samsung', 'Xiaomi', 'Other'];
    }
}

/** Výchozí (původně natvrdo zadané) katalogy — slouží jako seed a záložní seznam. */
function getDefaultSupplierCatalogs(): array {
    return [
        'mobilnidily' => [
            'name' => 'Mobilnidily.cz',
            'host' => 'mobilnidily.cz',
            'default_url' => 'https://www.mobilnidily.cz/nahradni-dily-apple/',
        ],
        'refurb-zone' => [
            'name' => 'refurb.zone',
            'host' => 'refurb.zone',
            'default_url' => 'https://refurb.zone/',
        ],
        'fixshop' => [
            'name' => 'fixshop.cz',
            'host' => 'fixshop.cz',
            'default_url' => 'https://fixshop.cz/',
        ],
    ];
}

/** Katalogy dodavatelů žijí v DB (tlačítko „Přidat katalog" na Nákupech). */
function ensureSupplierCatalogsTable(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_catalogs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            skey VARCHAR(40) NOT NULL UNIQUE,
            name VARCHAR(80) NOT NULL,
            host VARCHAR(120) NOT NULL,
            default_url VARCHAR(255) NOT NULL,
            is_active TINYINT NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Víc URL na katalog (MobileSentrix: jedna kategorie = jeden odkaz) —
        // ukládají se do default_url po řádcích, VARCHAR(255) by nestačil.
        try { $pdo->exec("ALTER TABLE supplier_catalogs MODIFY COLUMN default_url TEXT NOT NULL"); } catch (Throwable $e) {}
        if ((int)$pdo->query("SELECT COUNT(*) FROM supplier_catalogs")->fetchColumn() === 0) {
            $ins = $pdo->prepare("INSERT INTO supplier_catalogs (skey, name, host, default_url) VALUES (?, ?, ?, ?)");
            foreach (getDefaultSupplierCatalogs() as $key => $c) {
                $ins->execute([$key, $c['name'], $c['host'], $c['default_url']]);
            }
        }
    } catch (Throwable $e) { /* best-effort */ }
}

/** Uložené URL katalogu (jedna na řádek) → pole neprázdných adres. */
function supplierCatalogUrls(string $stored): array {
    $parts = preg_split('/\s+/', trim($stored)) ?: [];
    return array_values(array_filter(array_map('trim', $parts)));
}

function getSupplierCatalogs(): array {
    global $pdo;
    static $cache = null;
    if ($cache !== null) { return $cache; }
    try {
        ensureSupplierCatalogsTable();
        $out = [];
        foreach ($pdo->query("SELECT skey, name, host, default_url FROM supplier_catalogs WHERE is_active = 1 ORDER BY name") as $r) {
            $out[(string)$r['skey']] = ['name' => (string)$r['name'], 'host' => (string)$r['host'], 'default_url' => (string)$r['default_url']];
        }
        if ($out) { return $cache = $out; }
    } catch (Throwable $e) { /* fallback níže */ }
    return $cache = getDefaultSupplierCatalogs();
}

function supplierKeyFromUrl(string $url): string {
    $url = (string)(strtok(trim($url), " \n\r\t") ?: '');   // uloženo může být víc URL po řádcích
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === '') {
        return '';
    }

    foreach (getSupplierCatalogs() as $key => $supplier) {
        $supplierHost = strtolower((string)($supplier['host'] ?? ''));
        if ($supplierHost !== '' && ($host === $supplierHost || str_ends_with($host, '.' . $supplierHost))) {
            return $key;
        }
    }

    return '';
}

function supplierLabel(string $supplierKey): string {
    $catalogs = getSupplierCatalogs();
    return (string)($catalogs[$supplierKey]['name'] ?? $supplierKey);
}

function ensureProcurementSchema(): bool {
    global $pdo;

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NULL,
            supplier_key VARCHAR(50) NOT NULL,
            inventory_id INT NULL,
            item_name VARCHAR(255) NOT NULL,
            sku VARCHAR(80) DEFAULT NULL,
            quantity INT NOT NULL DEFAULT 1,
            priority ENUM('today','this_week','later') NOT NULL DEFAULT 'this_week',
            status ENUM('pending','ordered','received','cancelled') NOT NULL DEFAULT 'pending',
            notes TEXT NULL,
            requested_by INT NULL,
            requested_by_key VARCHAR(32) NULL,
            order_item_id INT NULL,
            ordered_by INT NULL,
            ordered_at TIMESTAMP NULL DEFAULT NULL,
            received_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_status (status),
            INDEX idx_supplier (supplier_key),
            INDEX idx_order (order_id),
            INDEX idx_inventory (inventory_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("ALTER TABLE `inventory` ADD COLUMN `source_supplier` VARCHAR(50) DEFAULT NULL");
    } catch (Throwable $e) {
        // ignore duplicate column/table errors below
    }

    // requested_by_key = crmStaffKey() autora („tech:15" / „user:3"). Sloupec
    // requested_by je INT a technikovo user_id „t15" by do něj spadlo jako 0,
    // takže „smaž jen svoje" by nešlo rozlišit. Klíč to řeší spolehlivě.
    try { $pdo->exec("ALTER TABLE `purchase_requests` ADD COLUMN `requested_by_key` VARCHAR(32) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE `purchase_requests` ADD INDEX idx_reqkey (requested_by_key)"); } catch (Throwable $e) {}
    // order_item_id = položka zakázky vytvořená při navěšení dílu na zakázku (po
    // naskladnění nebo ručním přiřazení). Drží ji, aby se díl navěsil jen JEDNOU
    // a šel při vrácení příjmu zase odpojit. Bez toho technik přidal díl „do
    // nákupu u zakázky", ale na zakázce se nikdy neobjevil.
    try { $pdo->exec("ALTER TABLE `purchase_requests` ADD COLUMN `order_item_id` INT NULL"); } catch (Throwable $e) {}

    try {
        $pdo->exec("ALTER TABLE `inventory` ADD COLUMN `source_url` VARCHAR(255) DEFAULT NULL");
    } catch (Throwable $e) {
        // ignore duplicate column/table errors below
    }

    return true;
}

/**
 * Ensures the inventory.is_stocked flag exists and runs a one-time backfill.
 *
 * Model:
 *  - Sklad (warehouse)  = real stock: parts manually added OR received via procurement.
 *                         Query rule: is_stocked = 1 OR quantity > 0.
 *  - Nákupy (catalog)   = supplier catalog parts you can order (source_supplier set).
 * Backfill marks manually-added items (no supplier source) as stocked; catalog items stay
 * is_stocked = 0 and only surface in Sklad while they actually have quantity > 0.
 */
function ensureInventoryStockedSchema(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        $col = $pdo->query("SHOW COLUMNS FROM inventory LIKE 'is_stocked'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE inventory ADD COLUMN is_stocked TINYINT(1) NOT NULL DEFAULT 0");
            try { $pdo->exec("ALTER TABLE inventory ADD INDEX idx_inventory_stocked (is_stocked)"); } catch (Throwable $e) {}
        }
        if (get_setting('inv_stocked_backfilled', '') !== '1') {
            // Manually-added parts (no catalog source) are real stock from the start.
            // Guard against the catalog column not existing yet (don't depend on migration order):
            // if source_supplier is absent, treat every existing row as real stock.
            $hasSupplierCol = (bool)$pdo->query("SHOW COLUMNS FROM inventory LIKE 'source_supplier'")->fetch();
            $where = $hasSupplierCol ? "(source_supplier IS NULL OR source_supplier = '')" : "1=1";
            $pdo->exec("UPDATE inventory SET is_stocked = 1 WHERE is_stocked = 0 AND " . $where);
            set_setting('inv_stocked_backfilled', '1');
        }
    } catch (Throwable $e) {
        // best-effort schema guard
    }
}

/**
 * Přiřazení pobočky a volitelného technického profilu administrátorům
 * (účty v tabulce `users`).
 * Admin má globální výhled (řídí se rolí/admin_access, ne pobočkou), ale „pro pořádek"
 * má i výchozí pobočku Karlín — aby se všude zobrazovala a předvybírala.
 * Sloupec users.technician_id umožní, aby admin login měl zároveň technický profil
 * pro převzetí práce a měření vlastního servisního času.
 */
function ensureUsersBranchColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'branch_id'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN branch_id INT NULL DEFAULT NULL");
        }
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'technician_id'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN technician_id INT NULL DEFAULT NULL, ADD KEY idx_users_technician_id (technician_id)");
        }
        if (get_setting('users_branch_backfilled', '') !== '1') {
            $def = getDefaultBranchId();   // Karlín
            // guard nastavit až po skutečném backfillu — bez výchozí pobočky (čerstvá DB,
            // výpadek dotazu) se musí příští request pokusit znovu, jinak by zůstalo NULL navždy
            if ($def > 0) {
                $pdo->prepare("UPDATE users SET branch_id = ? WHERE branch_id IS NULL OR branch_id = 0")->execute([$def]);
                set_setting('users_branch_backfilled', '1');
            }
        }
    } catch (Throwable $e) { error_log('ensureUsersBranchColumn: ' . $e->getMessage()); }
}

/** Aktivní technický profil navázaný na admin účet v `users`, nebo null.
 *  Admin tím nepřichází o žádná práva; jen dostane `tech_id` pro převzetí práce. */
function crmUserLinkedTechnician(array $user): ?array {
    global $pdo;
    $techId = (int)($user['technician_id'] ?? 0);
    if ($techId <= 0 || !isset($pdo)) { return null; }
    try {
        $st = $pdo->prepare('SELECT id, name, branch_id FROM technicians WHERE id = ? AND is_active = 1 LIMIT 1');
        $st->execute([$techId]);
        $tech = $st->fetch();
        return $tech ?: null;
    } catch (Throwable $e) {
        error_log('crmUserLinkedTechnician: ' . $e->getMessage());
        return null;
    }
}

/** SQL fragment for "this part belongs in the warehouse view" (real stock). */
function inventoryStockedWhereSql(): string {
    return '(is_stocked = 1 OR quantity > 0)';
}

/**
 * Sklad → záložka Produkty: bazarová elektronika a příslušenství pro e-shop.
 * ZÁMĚRNĚ samostatná tabulka, NE řádky v `inventory` — servisní logika
 * (výdej dílu na zakázku, QR sklad, nákupy u dodavatelů, statistiky min_stock)
 * se produktů nesmí ani dotknout. Zdroj pravdy je soubor z naskladňovací
 * appky (Upgates CSV); tabulka je jeho zrcadlo, import = upsert podle kódu.
 */
/**
 * Zákaznický displej (druhý monitor na recepci): jeden řádek na pobočku.
 * state_id/mode/payload = co obsluha poslala na displej (idle | client_form |
 * cart | receipt), reply_id/reply = co klient vyplnil na displeji (JSON).
 * Displej se autentizuje tokenem (bez zaměstnanecké session).
 */
function ensureCustomerDisplayTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_display (
            branch_id INT NOT NULL,
            token VARCHAR(64) NOT NULL,
            state_id INT NOT NULL DEFAULT 0,
            mode VARCHAR(20) NOT NULL DEFAULT 'idle',
            payload MEDIUMTEXT DEFAULT NULL,
            reply_id INT NOT NULL DEFAULT 0,
            reply MEDIUMTEXT DEFAULT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (branch_id),
            UNIQUE KEY uniq_customer_display_token (token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('ensureCustomerDisplayTable: ' . $e->getMessage()); }
}

function ensureProductsTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS products (
            id INT NOT NULL AUTO_INCREMENT,
            product_code VARCHAR(64) NOT NULL,
            title VARCHAR(255) NOT NULL,
            manufacturer VARCHAR(64) DEFAULT NULL,
            category_code VARCHAR(64) DEFAULT NULL,
            model VARCHAR(128) DEFAULT NULL,
            capacity VARCHAR(32) DEFAULT NULL,
            color VARCHAR(64) DEFAULT NULL,
            grade VARCHAR(16) DEFAULT NULL,
            battery VARCHAR(16) DEFAULT NULL,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            stock_qty INT NOT NULL DEFAULT 0,
            stock_key VARCHAR(32) NOT NULL DEFAULT '',
            image_url VARCHAR(500) DEFAULT NULL,
            pcr_result VARCHAR(255) DEFAULT NULL,
            added_at DATETIME DEFAULT NULL,
            raw_csv MEDIUMTEXT DEFAULT NULL,
            first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_products_code (product_code),
            KEY idx_products_stock (stock_qty),
            KEY idx_products_title (title)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('ensureProductsTable: ' . $e->getMessage()); }
}

/** Naskladňování produktů pro e-shop (vytvoření, import, foto, PČR, export, mazání).
 *  Sladěno s přístupem na Sklad → Produkty: header.php hlídá stránku přes 'manage_inventory',
 *  takže kdo Sklad smí spravovat, smí i naskladňovat produkty — jinak by viděl stránku bez
 *  tlačítek (přesně případ Andrey/brigádnice 21.7.2026: má manage_inventory, ale role není
 *  manažer, takže dřív tlačítko „Přidat produkt" nedostala). hasPermission('manage_inventory')
 *  pokrývá i admina a Bosse (vrací true globálně) a manažera (implicitní právo). */
function crmCanManageProducts(): bool {
    return hasPermission('manage_inventory');
}

/** Smí PŘIDAT díl na nákupní seznam (vytvořit požadavek). Každý provozní zaměstnanec —
 *  technik jen hlásí, co při opravě chybí. Účetní ne (neprovozní role).
 *  Samotné OBJEDNÁNÍ / příjem / mazání zůstává na vedení (procurement_manage). */
function crmCanRequestProcurement(): bool {
    if (empty($_SESSION['user_id']) && empty($_SESSION['tech_id'])) { return false; }
    if (function_exists('crmIsAccountant') && crmIsAccountant()) { return false; }
    return true;
}

/** Smí SPRAVOVAT nákupy — potvrdit/objednat, označit přijaté, mazat. Jen vedení. */
function crmCanManageProcurement(): bool {
    return hasPermission('procurement_manage') || hasPermission('admin_access');
}

/** Fotku produktu renderovat jen z našeho úložiště — [IMAGES] v CSV je text
 *  z cizího souboru a cizí host by byl sledovací pixel v adminu. */
function productImageDisplayUrl(?string $url): string {
    $url = trim((string)$url);
    if ($url === '') return '';
    if (str_starts_with($url, 'https://admin.applefix.cloud/') || str_starts_with($url, 'media/products/')) {
        return $url;
    }
    return '';
}

/** Token pro čtecí produktový feed vlastního e-shopu (api/eshop_feed.php).
 *  Get-or-create: při prvním použití vygeneruje stabilní token a uloží ho do
 *  settings 'eshop_feed_token'. E-shop na stejném serveru feed volá i bez tokenu
 *  (localhost), token je pro případný vzdálený přístup. */
function crmEshopFeedToken(): string {
    $t = (string)get_setting('eshop_feed_token', '');
    if ($t === '') {
        try { $t = bin2hex(random_bytes(24)); } catch (Throwable $e) { $t = md5(uniqid('afxeshop', true)); }
        set_setting('eshop_feed_token', $t);
    }
    return $t;
}

/**
 * KNIHOVNA STUDIOVÝCH FOTEK MODELŮ (model_photos).
 * Studiová fotka zepředu závisí jen na RODINĚ modelu + velikosti + BARVĚ (ne na čipu,
 * roku ani kapacitě) — jedna fotka „MacBook Pro 16 Space Gray" tak legitimně pokrývá
 * M1 Pro / M2 Max / … Produkt bez vlastní studiovky ji ve feedu ZDĚDÍ z knihovny podle
 * klíče productModelKey(model,color). Naskladní-li se nový kus známého modelu, dostane
 * fotku automaticky. Per-produkt studiovka v Galerii má vždy přednost (override).
 *
 * productModelKey() MUSÍ zůstat deterministický a shodný s párovacím enginem, kterým se
 * knihovna plní (scratchpad/match_engine.py) — jinak by dědičnost minula.
 */
function productColorCanon(?string $c): string {
    $c = trim((string)$c);
    if ($c === '') return '';
    $c = mb_strtolower($c, 'UTF-8');
    $c = str_replace(['_', '-'], ' ', $c);
    $c = trim(preg_replace('/\s+/', ' ', $c));
    static $map = [
        'spacegray' => 'space gray', 'space grey' => 'space gray', 'spacegrey' => 'space gray',
        'spaceblack' => 'space black',
        'deeppurple' => 'deep purple',
        'hvězdně bílé' => 'starlight', 'hvezdne bile' => 'starlight',
    ];
    return $map[$c] ?? $c;
}
/** Rodina modelu; u MacBooku nese i DESIGNOVOU ÉRU (intel/'' M1-M3/m4/flat), aby se
 *  generace neslily pod jednu fotku (M5 nesmí dědit render éry M1). Zachovává velikost
 *  a Pro/Plus/Max/mini/Air. MUSÍ zůstat shodná se scratchpad/seed_macs.py::model_family. */
function productModelFamily(?string $model): string {
    $m = trim((string)$model);
    if ($m === '') return '';
    $m = mb_strtolower($m, 'UTF-8');
    $m = preg_replace('/[\x{2033}"\x{201C}\x{201D}\x{2019}\']/u', '', $m); // palcové značky + uvozovky
    $m = preg_replace('/\(20\d\d\)/u', ' ', $m);                          // rok v závorkách (2021)
    // MacBook: éru urči PŘED strhnutím čipu (M5 nesmí dědit render éry M1).
    if (preg_match('/\bmacbook\b/u', $m)) {
        $isAir = (bool)preg_match('/\bair\b/u', $m);
        $era = '';
        if (preg_match('/\bm[45]\b/u', $m))                          $era = 'm4';    // M4/M5 = nová éra (space black)
        elseif (preg_match('/\bintel\b|\b(core\s*)?i[357]\b/u', $m)) $era = 'intel';
        if ($isAir && preg_match('/\bm[23]\b/u', $m))               $era = 'flat';  // M2/M3 Air = flat design (ne wedge)
        $m = preg_replace('/\bm[1-5]\s*(pro|max|ultra)?\b/u', ' ', $m);   // čip
        $m = preg_replace('/\bintel\b|\b(core\s*)?i[357]\b/u', ' ', $m);  // Intel/Core i
        $m = preg_replace('/\b\d{1,4}\s*(gb|tb)\b/u', ' ', $m);           // kapacita
        $m = preg_replace('/\b(19|20)\d\d\b/u', ' ', $m);                 // holý rok (2013/2015…)
        $m = preg_replace('/[^a-z0-9 ]/u', ' ', $m);
        $m = trim(preg_replace('/\s+/', ' ', $m));
        return $era === '' ? $m : trim($m . ' ' . $era);
    }
    // Ostatní: Intel vždy pryč; čip jen u Apple silicon iPad/iMac (gate proti „Xperia M2").
    $m = preg_replace('/\bintel\b/u', ' ', $m);
    if (preg_match('/\b(imac|ipad|mac ?studio|mac ?mini|mac ?pro)\b/u', $m)) {
        $m = preg_replace('/\bm[1-5]\s*(pro|max|ultra)?\b/u', ' ', $m);   // čip M1 / M2 Pro …
    }
    $m = preg_replace('/\b\d{1,4}\s*(gb|tb)\b/u', ' ', $m);               // kapacita (GB i TB)
    $m = preg_replace('/[^a-z0-9 ]/u', ' ', $m);                          // ostatní znaky → mezera
    $m = preg_replace('/\s+/', ' ', $m);
    return trim($m);
}
/** Kanonický klíč „rodina|barva" pro dědičnost studiové fotky. '' = nelze určit. */
function productModelKey(?string $model, ?string $color): string {
    $fam = productModelFamily($model);
    if ($fam === '') return '';
    return $fam . '|' . productColorCanon($color);
}
/** Hezký lidský popis klíče modelu pro UI (např. „MacBook Pro 16 · Space Gray"). */
function productModelKeyLabel(string $key): string {
    [$fam, $col] = array_pad(explode('|', $key, 2), 2, '');
    static $caseMap = ['iphone'=>'iPhone','ipad'=>'iPad','macbook'=>'MacBook','macstudio'=>'Mac Studio',
        'pro'=>'Pro','max'=>'Max','air'=>'Air','mini'=>'mini','plus'=>'Plus','ultra'=>'Ultra',
        'samsung'=>'Samsung','galaxy'=>'Galaxy','xiaomi'=>'Xiaomi','redmi'=>'Redmi','se'=>'SE'];
    $words = array_map(function ($w) use ($caseMap) {
        return $caseMap[$w] ?? ($w === '' ? '' : ucfirst($w));
    }, explode(' ', $fam));
    $famLabel = trim(implode(' ', $words));
    $colLabel = $col === '' ? '' : ucwords($col);
    return $colLabel === '' ? $famLabel : ($famLabel . ' · ' . $colLabel);
}
/** Tabulka knihovny studiových fotek modelů (klíč → studiová fotka). */
function ensureModelPhotosTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        // model_key má utf8mb4_bin (byte-exact) — PK rovnost pak odpovídá přesnému porovnání
        // PHP polí (isset($map[$key])); jinak by akcentované/velikostně odlišné klíče kolidovaly.
        $pdo->exec("CREATE TABLE IF NOT EXISTS model_photos (
            model_key VARCHAR(160) COLLATE utf8mb4_bin NOT NULL,
            studio_image_url VARCHAR(500) NULL DEFAULT NULL,
            label VARCHAR(200) NULL DEFAULT NULL,
            updated_by VARCHAR(64) NULL DEFAULT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (model_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('ensureModelPhotosTable: ' . $e->getMessage()); }
}
/** Mapa model_key → studiová URL z knihovny (pro dědičnost ve feedu). Cache v rámci requestu. */
function crmModelPhotoMap(): array {
    global $pdo;
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    if (!isset($pdo)) return $cache;
    try {
        ensureModelPhotosTable();
        $rows = $pdo->query("SELECT model_key, studio_image_url FROM model_photos
                             WHERE studio_image_url IS NOT NULL AND studio_image_url <> ''")
                    ->fetchAll(PDO::FETCH_KEY_PAIR);
        if (is_array($rows)) $cache = $rows;
        $cache = crmModelPhotoAliases($cache);
    } catch (Throwable $e) { $cache = []; }
    return $cache;
}

/**
 * Aliasy nad knihovnou fotek. Klíč je jen shoda textu, takže se dědičnost rozpadne
 * na drobnostech v zápisu. Vrstvy jsou PŘÍDAVNÉ a PŘESNÁ SHODA MÁ VŽDY PŘEDNOST
 * (alias se zapíše jen tam, kde ještě nic není):
 *   1) bez značky   — „samsung galaxy s22 ultra|black" = i „galaxy s22 ultra|black";
 *                     ruční zadávání značku jednou má a jindy ne. Nejednoznačné
 *                     (dvě značky, stejný zbytek, jiná fotka) se zahazuje.
 *   2) české barvy  — OBOUSMĚRNĚ (černý ↔ black). Nutné oboje: češtinu má část kusů
 *                     i část knihovny, takže jednosměrné sjednocení fotky rozbije.
 *   3) černé odstíny— space black / black titanium / midnight → black. Apple tutéž
 *                     černou pojmenovává u každé řady jinak, do CRM se píše „Black".
 *                     JEN na černou — Space Gray, Starlight ani Natural Titanium
 *                     mapovat NELZE, to jsou viditelně jiné barvy.
 * Podobnostní dopárování se tu NEDĚLÁ — vyrábí falešné shody (obal na iPhone 16 by
 * dostal fotku samotného telefonu).
 */
function crmModelPhotoAliases(array $map): array {
    static $brands = ['samsung','xiaomi','apple','google','huawei','honor','oneplus',
        'oppo','vivo','realme','motorola','nokia','sony','lenovo','asus','acer',
        'dell','hp','lg','tcl','zte','alcatel','doogee','ulefone','cat','nothing'];
    static $cz = ['černý'=>'black','černá'=>'black','černé'=>'black','cerny'=>'black',
        'bílý'=>'white','bílá'=>'white','bílé'=>'white','bily'=>'white',
        'červený'=>'red','červená'=>'red','cerveny'=>'red',
        'modrý'=>'blue','modrá'=>'blue','modry'=>'blue',
        'zelený'=>'green','zelená'=>'green','zeleny'=>'green',
        'žlutý'=>'yellow','žlutá'=>'yellow',
        'růžový'=>'pink','růžová'=>'pink','ruzovy'=>'pink',
        'fialový'=>'purple','fialová'=>'purple',
        'šedý'=>'gray','šedá'=>'gray','sedy'=>'gray',
        'zlatý'=>'gold','zlatá'=>'gold','zlaty'=>'gold',
        'stříbrný'=>'silver','stříbrná'=>'silver','stribrny'=>'silver',
        'oranžový'=>'orange','oranžová'=>'orange',
        'hnědý'=>'brown','hnědá'=>'brown'];
    static $black = ['space black','black titanium','midnight'];

    $add = [];                 // alias => url
    $clash = [];               // alias, který vyrobily dva různé zdroje s jinou fotkou
    $put = function (string $key, string $url) use (&$add, &$clash, $map) {
        if ($key === '' || $url === '') return;
        if (isset($map[$key])) return;                      // přesná shoda vyhrává
        if (isset($clash[$key])) return;
        if (isset($add[$key]) && $add[$key] !== $url) { unset($add[$key]); $clash[$key] = true; return; }
        $add[$key] = $url;
    };

    foreach ($map as $key => $url) {
        $url = (string)$url;
        [$fam, $col] = array_pad(explode('|', (string)$key, 2), 2, '');
        if ($fam === '') continue;

        // 1) bez vedoucí značky
        $bare = $fam;
        $first = explode(' ', $fam)[0] ?? '';
        if (in_array($first, $brands, true)) {
            $bare = trim(mb_substr($fam, mb_strlen($first)));
        }

        // 2) barevné varianty téhož odstínu
        $cols = [$col];
        if ($col !== '') {
            if (isset($cz[$col])) {
                $cols[] = $cz[$col];                        // čeština → angličtina
            } else {
                foreach ($cz as $czWord => $enWord) {       // angličtina → čeština
                    if ($enWord === $col) $cols[] = $czWord;
                }
            }
            // 3) odstíny černé
            if (in_array($col, $black, true)) $cols[] = 'black';
        }
        $cols = array_values(array_unique(array_filter($cols, 'strlen')));

        foreach (array_unique([$fam, $bare]) as $f) {
            if ($f === '') continue;
            foreach ($cols as $c) {
                if ($f === $fam && $c === $col) continue;   // to už je původní klíč
                $put($f . '|' . $c, $url);
            }
        }
    }
    return $map + $add;
}

/**
 * POKLADNA (kasa prodejna) — přímý prodej dílů a produktů bez zakázky.
 * pos_sales = hlavička dokladu (číslo KP…, platba, prodavač, celkem),
 * pos_sale_items = položky (snapshot názvu/ceny v okamžiku prodeje —
 * pozdější přejmenování dílu nesmí měnit historické doklady).
 */
/** Pokladní deník: pohyby hotovosti mimo prodeje (výdej na výkup, vklad, výběr).
 *  Prodeje zůstávají v pos_sales; tady je JEN hotovost, která kasou prošla navíc,
 *  aby denní stav kasy seděl na korunu (stav = prodeje hotově − výdaje + vklady). */
function ensurePosCashMovementsTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    // DDL nikdy uvnitř transakce (implicitní COMMIT v MariaDB) — zkusí se příště
    if ($pdo->inTransaction()) return;
    $done = true;
    try {
        if ($pdo->query("SHOW TABLES LIKE 'pos_cash_movements'")->fetch()) { return; }
        $pdo->exec("CREATE TABLE IF NOT EXISTS pos_cash_movements (
            id INT NOT NULL AUTO_INCREMENT,
            branch_id INT NULL DEFAULT NULL,
            direction ENUM('in','out') NOT NULL,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            purpose VARCHAR(30) NOT NULL DEFAULT 'other',
            ref_type VARCHAR(20) NULL DEFAULT NULL,
            ref_id INT NULL DEFAULT NULL,
            ref_label VARCHAR(40) NULL DEFAULT NULL,
            note VARCHAR(255) NULL DEFAULT NULL,
            created_by VARCHAR(100) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_pcm_created (created_at),
            KEY idx_pcm_ref (ref_type, ref_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* best-effort */ }
}

/** Částka z volného textu („1100,-", „5 000 Kč", „1 100,50") → float. */
function crmParseAmountCzk(?string $s): float {
    $t = str_replace([' ', "\xc2\xa0"], '', (string)$s);
    $t = preg_replace('/[^\d,\.]/', '', $t);
    $t = rtrim($t, '.,');
    if ($t === '') return 0.0;
    if (preg_match('/^(\d+)[,\.](\d{1,2})$/', $t, $m)) { return (float)($m[1] . '.' . $m[2]); }
    return (float)str_replace([',', '.'], '', $t);
}

function ensurePosTables(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    // DDL nikdy uvnitř transakce: crmOrderPosSale() se volá i z výdeje zakázky
    // (update_order_status) — CREATE TABLE tam dělal implicitní COMMIT a
    // následný commit() padal na „There is no active transaction".
    if ($pdo->inTransaction()) return;
    $done = true;
    try {
        if ($pdo->query("SHOW TABLES LIKE 'pos_sale_items'")->fetch()) { return; }
        $pdo->exec("CREATE TABLE IF NOT EXISTS pos_sales (
            id INT NOT NULL AUTO_INCREMENT,
            sale_number VARCHAR(20) NOT NULL,
            branch_id INT NULL DEFAULT NULL,
            seller_name VARCHAR(100) NOT NULL DEFAULT '',
            customer_id INT NULL DEFAULT NULL,
            order_id INT NULL DEFAULT NULL,
            payment_method ENUM('cash','card','invoice') NOT NULL DEFAULT 'cash',
            total DECIMAL(10,2) NOT NULL DEFAULT 0,
            vat_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
            is_vat_payer TINYINT(1) NOT NULL DEFAULT 0,
            invoice_id INT NULL DEFAULT NULL,
            status ENUM('completed','cancelled') NOT NULL DEFAULT 'completed',
            cancelled_at DATETIME NULL DEFAULT NULL,
            cancelled_by VARCHAR(100) NULL DEFAULT NULL,
            note VARCHAR(255) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_pos_sale_number (sale_number),
            KEY idx_pos_created (created_at),
            KEY idx_pos_order (order_id),
            KEY idx_pos_payment (payment_method)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pos_sale_items (
            id INT NOT NULL AUTO_INCREMENT,
            sale_id INT NOT NULL,
            item_type ENUM('part','product','manual','order','vykup','expense') NOT NULL,
            item_id INT NOT NULL,
            item_name VARCHAR(255) NOT NULL,
            item_code VARCHAR(64) NULL DEFAULT NULL,
            quantity INT NOT NULL DEFAULT 1,
            unit_price DECIMAL(10,2) NOT NULL DEFAULT 0,
            is_used_goods TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_pos_items_sale (sale_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$pdo->query("SHOW COLUMNS FROM pos_sales LIKE 'order_id'")->fetch()) {
            $pdo->exec("ALTER TABLE pos_sales ADD COLUMN order_id INT NULL DEFAULT NULL AFTER customer_id");
        }
        try {
            $idx = $pdo->query("SHOW INDEX FROM pos_sales WHERE Key_name = 'idx_pos_order'")->fetch(PDO::FETCH_ASSOC);
            if (!$idx) { $pdo->exec("ALTER TABLE pos_sales ADD KEY idx_pos_order (order_id)"); }
        } catch (Throwable $e) {}
        $col = $pdo->query("SHOW COLUMNS FROM pos_sale_items LIKE 'item_type'")->fetch(PDO::FETCH_ASSOC);
        if ($col && (!str_contains((string)($col['Type'] ?? ''), "'vykup'") || !str_contains((string)($col['Type'] ?? ''), "'expense'"))) {
            $pdo->exec("ALTER TABLE pos_sale_items MODIFY COLUMN item_type ENUM('part','product','manual','order','vykup','expense') NOT NULL");
        }
        if (!$pdo->query("SHOW COLUMNS FROM pos_sale_items LIKE 'grade'")->fetch()) {
            $pdo->exec("ALTER TABLE pos_sale_items ADD COLUMN grade VARCHAR(16) NULL DEFAULT NULL");
        }
        if (!$pdo->query("SHOW COLUMNS FROM pos_sale_items LIKE 'purchase_price'")->fetch()) {
            $pdo->exec("ALTER TABLE pos_sale_items ADD COLUMN purchase_price DECIMAL(12,2) NULL DEFAULT NULL");
        }
    } catch (Throwable $e) { error_log('ensurePosTables: ' . $e->getMessage()); }
}

/** products.pos_sold_at — kdy byl kus prodán na kase. Import CSV je zdroj pravdy pro
 *  stock_qty, ale prodej na kase ho předběhne: dokud se prodej nepropíše do appky,
 *  import by kus „oživil". Flag drží stock_qty na nule a import konflikt nahlásí;
 *  jakmile soubor sám hlásí prodáno (stock 0), flag se smaže — stav je srovnaný. */
function ensureProductsPosColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'pos_sold_at'")->fetch()) {
            $pdo->exec("ALTER TABLE products ADD COLUMN pos_sold_at DATETIME NULL DEFAULT NULL");
        }
    } catch (Throwable $e) { error_log('ensureProductsPosColumn: ' . $e->getMessage()); }
}

/** Sloupce pro naskladňování PŘÍMO v CRM: source ('app' = z CSV appky, 'crm' =
 *  založeno/spravováno v CRM — import appky ho NIKDY nepřepisuje), autor
 *  a výsledek PČR kontroly. */
function ensureProductsCrmColumns(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        $add = [
            'source' => "ALTER TABLE products ADD COLUMN source VARCHAR(16) NOT NULL DEFAULT 'app'",
            'created_by' => "ALTER TABLE products ADD COLUMN created_by VARCHAR(64) NULL DEFAULT NULL",
            'pcr_status' => "ALTER TABLE products ADD COLUMN pcr_status VARCHAR(16) NULL DEFAULT NULL",
            'pcr_checked_at' => "ALTER TABLE products ADD COLUMN pcr_checked_at DATETIME NULL DEFAULT NULL",
            // Galerie média (studiová fotka, klasické fotky pro Sbazar/Bazos, 360° video) — vše
            // spravováno v CRM, import appky je nikdy nepřepisuje (jsou to source='crm' data).
            'studio_image_url' => "ALTER TABLE products ADD COLUMN studio_image_url VARCHAR(500) NULL DEFAULT NULL",
            'gallery_images'   => "ALTER TABLE products ADD COLUMN gallery_images MEDIUMTEXT NULL DEFAULT NULL",
            'video_360_url'    => "ALTER TABLE products ADD COLUMN video_360_url VARCHAR(500) NULL DEFAULT NULL",
            'has_360'          => "ALTER TABLE products ADD COLUMN has_360 TINYINT(1) NOT NULL DEFAULT 0",
            // Per-produkt volba sekcí Galerie (zaškrtnutí v UI): která média se použijí na e-shopu.
            // show_studio řídí i obrázek do Meta/Google katalogu; výchozí = vše zapnuto.
            'show_studio'  => "ALTER TABLE products ADD COLUMN show_studio TINYINT(1) NOT NULL DEFAULT 1",
            'show_gallery' => "ALTER TABLE products ADD COLUMN show_gallery TINYINT(1) NOT NULL DEFAULT 1",
            'show_360'     => "ALTER TABLE products ADD COLUMN show_360 TINYINT(1) NOT NULL DEFAULT 1",
            // Druh zboží z naskladňovacího formuláře: NULL = zařízení/příslušenství (pozná se
            // z názvu jako dřív), 'component' = PC komponenta (v4.7.0, záložka Komponenty).
            'catalog_kind' => "ALTER TABLE products ADD COLUMN catalog_kind VARCHAR(16) NULL DEFAULT NULL",
        ];
        foreach ($add as $col => $ddl) {
            if (!$pdo->query("SHOW COLUMNS FROM products LIKE '" . $col . "'")->fetch()) {
                $pdo->exec($ddl);
            }
        }
    } catch (Throwable $e) { error_log('ensureProductsCrmColumns: ' . $e->getMessage()); }
}

/** Zapůjčeno / komisní prodej (29.7.2026): kus fyzicky není u nás, ale ve skladu zůstává.
 *  Dřív se to řešilo nastavením stock_qty=0 → vypadalo to jako vyprodáno a nikdo nevěděl,
 *  že kus existuje a u koho je. loan_at je NULL = kus je normálně u nás. */
/** products.is_vykup + vykup_document_id — kategorie „Výkupy" (výkupní list → produkt). */
function ensureProductsVykupColumns(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'is_vykup'")->fetch()) {
            $pdo->exec("ALTER TABLE products ADD COLUMN is_vykup TINYINT(1) NOT NULL DEFAULT 0");
            try { $pdo->exec("ALTER TABLE products ADD INDEX idx_products_vykup (is_vykup)"); } catch (Throwable $e) {}
        }
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'vykup_document_id'")->fetch()) {
            $pdo->exec("ALTER TABLE products ADD COLUMN vykup_document_id INT NULL DEFAULT NULL");
        }
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'moved_to_inventory_id'")->fetch()) {
            // výkup převedený na sklad náhradních dílů → id karty dílu (dvakrát nejde)
            $pdo->exec("ALTER TABLE products ADD COLUMN moved_to_inventory_id INT NULL DEFAULT NULL");
        }
    } catch (Throwable $e) { error_log('ensureProductsVykupColumns: ' . $e->getMessage()); }
}

function ensureProductsLoanColumns(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        $add = [
            'loan_to'   => "ALTER TABLE products ADD COLUMN loan_to VARCHAR(120) NULL DEFAULT NULL",
            'loan_at'   => "ALTER TABLE products ADD COLUMN loan_at DATETIME NULL DEFAULT NULL",
            'loan_note' => "ALTER TABLE products ADD COLUMN loan_note VARCHAR(255) NULL DEFAULT NULL",
            'loan_by'   => "ALTER TABLE products ADD COLUMN loan_by VARCHAR(120) NULL DEFAULT NULL",
            // klient z databáze, kterému je kus zapůjčen (NULL = jen volné jméno v loan_to)
            'loan_customer_id' => "ALTER TABLE products ADD COLUMN loan_customer_id INT NULL DEFAULT NULL, ADD INDEX idx_products_loan_customer (loan_customer_id)",
        ];
        foreach ($add as $col => $ddl) {
            if (!$pdo->query("SHOW COLUMNS FROM products LIKE '" . $col . "'")->fetch()) {
                $pdo->exec($ddl);
                // dosavadní zápůjčky (jen jméno textem) jednorázově propojit s klientem —
                // jen když jméno sedí přesně na JEDNOHO klienta, jinak zůstanou nepropojené
                if ($col === 'loan_customer_id') {
                    $pdo->exec("UPDATE products p
                        JOIN (SELECT p2.id AS pid, MIN(c.id) AS cid, COUNT(*) AS n
                                FROM products p2
                                JOIN customers c
                                  ON LOWER(TRIM(p2.loan_to)) IN (LOWER(TRIM(CONCAT_WS(' ', c.first_name, c.last_name))),
                                                                LOWER(TRIM(CONCAT_WS(' ', c.last_name, c.first_name))))
                               WHERE p2.loan_at IS NOT NULL AND TRIM(p2.loan_to) LIKE '% %'
                               GROUP BY p2.id) m ON m.pid = p.id AND m.n = 1
                        SET p.loan_customer_id = m.cid");
                }
            }
        }
    } catch (Throwable $e) { error_log('ensureProductsLoanColumns: ' . $e->getMessage()); }
}

/** Kusy ze skladu, které má klient právě zapůjčené (karta klienta, detail zakázky). */
function crmCustomerLoans(int $customerId): array {
    global $pdo;
    if ($customerId <= 0 || !isset($pdo)) return [];
    ensureProductsLoanColumns();
    try {
        $st = $pdo->prepare("SELECT id, title, product_code, branch_id, loan_to, loan_at, loan_note, loan_by
                               FROM products WHERE loan_customer_id = ? AND loan_at IS NOT NULL ORDER BY loan_at DESC");
        $st->execute([$customerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { error_log('crmCustomerLoans: ' . $e->getMessage()); return []; }
}

/** Upozornění „Klient má zapůjčeno" — seznam kusů s odkazem do skladu. */
function crmCustomerLoansBox(int $customerId, bool $compact = false): string {
    static $scriptDone = false;
    $loans = crmCustomerLoans($customerId);
    if (!$loans) return '';
    $canManage = crmCanManageProducts();
    $items = '';
    foreach ($loans as $l) {
        $from = strtotime((string)$l['loan_at']);
        $days = $from ? (int)floor((time() - $from) / 86400) : null;
        $daysTxt = $days === null ? '' : ' · ' . $days . "\u{00A0}" . ($days === 1 ? 'den' : ($days >= 2 && $days <= 4 ? 'dny' : 'dní'));
        $url = 'products.php?avail=loan&branch=' . (int)$l['branch_id'] . '&search=' . rawurlencode((string)($l['product_code'] ?: $l['title']));
        // vrácení jedním klikem — jen vedení pobočky, které kus patří (stejná pravidla jako ve Skladu)
        $btn = ($canManage && crmCanModifyBranchStock((int)$l['branch_id']))
            ? '<button type="button" class="btn btn-sm text-white flex-shrink-0" style="background:#8B5CF6;font-size:12px;padding:2px 10px" onclick="afxLoanReturn(this,' . (int)$l['id'] . ')" title="Klient kus vrátil — vrátit do skladu"><i class="fas fa-rotate-left me-1"></i>Vráceno</button>'
            : '';
        $items .= '<li class="d-flex align-items-start justify-content-between gap-2 py-1" style="border-top:1px solid rgba(139,92,246,.2)" data-loan-title="' . e((string)$l['title']) . '">'
            . '<div><a href="' . e($url) . '" class="fw-semibold text-reset">' . e((string)$l['title']) . '</a>'
            . ' <span class="small text-white-75">' . ($from ? 'od ' . date('j.n.Y', $from) : '') . $daysTxt
            . (trim((string)$l['loan_note']) !== '' ? ' · ' . e((string)$l['loan_note']) : '')
            . (!$compact && trim((string)$l['loan_by']) !== '' ? ' · zapsal(a) ' . e((string)$l['loan_by']) : '')
            . '</span></div>' . $btn . '</li>';
    }
    $n = count($loans);
    $html = '<div class="afx-loan-box' . ($compact ? ' afx-loan-box--compact' : '') . '" style="border:1px solid rgba(139,92,246,.45);background:rgba(139,92,246,.12);border-radius:12px;padding:' . ($compact ? '8px 12px' : '12px 16px') . ';margin-bottom:' . ($compact ? '.5rem' : '1rem') . '">'
        . '<div class="fw-semibold mb-1" style="color:#C4B5FD"><i class="fas fa-hand-holding-heart me-2"></i>Klient má zapůjčeno: ' . $n . ' zařízení</div>'
        . '<ul class="list-unstyled mb-0" style="font-size:' . ($compact ? '12.5px' : '13.5px') . '">' . $items . '</ul></div>';
    if ($canManage && !$scriptDone) {
        $scriptDone = true;
        $html .= '<script>function afxLoanReturn(btn,id){var li=btn.closest("li"),t=(li?li.getAttribute("data-loan-title"):"").replace(/[&<>"]/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;"}[c];});'
            . 'var go=function(){btn.disabled=true;var fd=new FormData();fd.append("id",id);fd.append("action","return");fd.append("csrf_token",' . json_encode((string)($_SESSION['csrf_token'] ?? '')) . ');'
            . 'fetch("api/product_loan.php",{method:"POST",body:fd,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){'
            . 'if(!d.success){btn.disabled=false;(window.showAlert||alert)(d.message||"Nepovedlo se");return;}'
            . 'var box=btn.closest(".afx-loan-box");li.remove();if(box&&!box.querySelector("li")){box.remove();}else if(box){var h=box.querySelector("div");if(h)h.lastChild.nodeValue="Klient má zapůjčeno: "+box.querySelectorAll("li").length+" zařízení";}'
            . '}).catch(function(){btn.disabled=false;(window.showAlert||alert)("Vrácení selhalo — obnov stránku a zkus to znovu.");});};'
            . 'var msg="Klient vrátil „"+t+"“? Kus se vrátí do skladu a půjde zase na e-shop.";'
            . 'if(window.showConfirm){showConfirm(msg,go);}else if(confirm(msg)){go();}}</script>';
    }
    return $html;
}

/* ── SKLADOVÝ KUS V OPRAVĚ (v3.96.0) ─────────────────────────────────────────
   Interní zakázka může nést vazbu na kus ze skladu (orders.stock_product_id) — např.
   „Reklamace" skladového iPhonu, který před prodejem potřebuje opravit. Stav „v opravě"
   se NEUKLÁDÁ u produktu, ale počítá se z otevřené zakázky (stav mimo skupinu
   terminal = hotovo/vydáno/zrušeno). Dokončením, zrušením i smazáním zakázky se kus
   sám vrátí do prodeje — žádný příznak, který by mohl zůstat viset. */

/** Sloupec orders.stock_product_id (DDL — volat MIMO transakci). */
function ensureOrderStockProductColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'stock_product_id'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN stock_product_id INT NULL DEFAULT NULL, ADD INDEX idx_orders_stock_product (stock_product_id)");
        }
    } catch (Throwable $e) { error_log('ensureOrderStockProductColumn: ' . $e->getMessage()); }
}

/** SQL podmínka „kus je právě v opravě" pro výraz s id produktu (např. 'p.id'). */
function crmStockRepairOpenSql(string $productIdExpr): string {
    global $pdo;
    ensureOrderStockProductColumn();
    return "EXISTS (SELECT 1 FROM orders o_sr WHERE o_sr.stock_product_id = " . $productIdExpr
        . " AND o_sr.status NOT IN (" . orderStatusSqlIn($pdo, 'terminal') . "))";
}

/** Otevřené opravy skladových kusů: [product_id => ['id'=>…, 'code'=>…, 'status'=>…]]. */
function crmStockRepairOrders(array $productIds): array {
    global $pdo;
    $ids = array_values(array_filter(array_map('intval', $productIds)));
    if (!$ids || !isset($pdo)) return [];
    ensureOrderStockProductColumn();
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT id, order_code, legacy_code, status, stock_product_id FROM orders
            WHERE stock_product_id IN ($in) AND status NOT IN (" . orderStatusSqlIn($pdo, 'terminal') . ") ORDER BY id DESC");
        $st->execute($ids);
        $out = [];
        foreach ($st as $r) {
            $pid = (int)$r['stock_product_id'];
            if (!isset($out[$pid])) { $out[$pid] = ['id' => (int)$r['id'], 'code' => orderDisplayCode($r), 'status' => (string)$r['status']]; }
        }
        return $out;
    } catch (Throwable $e) { error_log('crmStockRepairOrders: ' . $e->getMessage()); return []; }
}

/** Předvyplnění zakázky z kusu ve skladu: typ zařízení, značka, model, S/N, vzhled. */
function crmStockDevicePrefill(array $p): array {
    $title = trim((string)($p['title'] ?? ''));
    $t = mb_strtolower($title . ' ' . (string)($p['model'] ?? ''));
    $type = 'Other';
    if (preg_match('/iphone|galaxy|pixel|xiaomi|redmi|honor|huawei|motorola|oneplus|telefon|smartphone/u', $t)) $type = 'Phone';
    elseif (preg_match('/ipad|\btab\b|tablet/u', $t)) $type = 'Tablet';
    elseif (preg_match('/macbook|notebook|laptop|thinkpad|latitude|xps|zenbook|vivobook/u', $t)) $type = 'Notebook';
    elseif (preg_match('/imac|mac ?mini|mac ?studio|mac ?pro\b|\bpc\b/u', $t)) $type = 'PC';
    $mfr = trim((string)($p['manufacturer'] ?? ''));
    $brand = ($mfr !== '' && !preg_match('/^(mag ?safe|no name|bez obalu|case)$/i', $mfr)) ? $mfr
        : (preg_match('/iphone|ipad|mac|apple watch|airpods/u', $t) ? 'Apple' : '');
    $code = trim((string)($p['product_code'] ?? ''));
    $serial = ($code !== '' && !preg_match('/^afx-/i', $code)) ? $code : '';
    $grade = trim((string)($p['grade'] ?? ''));
    $appear = 'Skladový kus' . ($grade !== '' ? ', stav ' . $grade : '') . (trim((string)($p['battery'] ?? '')) !== '' ? ', baterie ' . trim((string)$p['battery']) : '');
    return [
        'device_type' => $type,
        'device_brand' => $brand,
        'device_model' => preg_replace('/^apple\s+/iu', '', $title),   // katalog modelů je bez „Apple“
        'serial_number' => $serial,
        'appearance' => $appear,
    ];
}

/** Je kus zapůjčený / v komisi? (řádek z products) */
function productIsLoaned(array $p): bool {
    return trim((string)($p['loan_at'] ?? '')) !== '';
}

// ─────────────────────────────────────────────────────────────────────────────
// PLATBY K FAKTURÁM (částečné platby, doplatky)
//
// Každá došlá platba je samostatný záznam v invoice_payments. Součet se drží ve
// invoices.paid_amount kvůli rychlosti výpisů a přepočítává ho JEDINÁ funkce
// afxInvoiceRecalcPaid() — nikde jinde se paid_amount nepíše.
//
// Stav faktury zůstává dvouhodnotový (zaplaceno / nezaplaceno). „Částečně zaplaceno"
// se odvozuje z paid_amount, protože se stavem pracují desítky míst v CRM (filtry
// v účetnictví, klientský portál, reporty, kasa, exporty do Pohody a Money) a nová
// hodnota v ENUMu by je tiše rozbila.
// ─────────────────────────────────────────────────────────────────────────────

/** Tabulka plateb a sloupec paid_amount (migrace 037) — pojistka, když kód nasadíme dřív,
 *  než doběhne run_migrations.php. */
function afxEnsureInvoicePayments(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    // DDL uvnitř transakce = implicitní COMMIT (rollback by pak nic nevrátil) —
    // volající si ensure pouští před transakcí, tohle je pojistka (v4.1.1)
    if ($pdo->inTransaction()) { return; }
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS invoice_payments (
            id INT NOT NULL AUTO_INCREMENT,
            invoice_id INT NOT NULL,
            amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            paid_on DATE NULL DEFAULT NULL,
            kind ENUM('bank','cash','card','other') NOT NULL DEFAULT 'other',
            bank_transaction_id INT NULL DEFAULT NULL,
            note VARCHAR(255) NULL DEFAULT NULL,
            created_by VARCHAR(120) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_payment_bank (bank_transaction_id, invoice_id),
            KEY idx_payment_invoice (invoice_id),
            KEY idx_payment_date (paid_on)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$pdo->query("SHOW COLUMNS FROM invoices LIKE 'paid_amount'")->fetch()) {
            $pdo->exec("ALTER TABLE invoices ADD COLUMN paid_amount DECIMAL(15,2) NOT NULL DEFAULT 0");
        }
    } catch (Throwable $e) { error_log('afxEnsureInvoicePayments: ' . $e->getMessage()); }
}

/** Tolerance na haléřové zaokrouhlení. U drobných částek se musí trefit přesně,
 *  aby „±1 Kč" nepokryla celou fakturu na pár desetikorun. */
function afxPayTolerance(float $total): float {
    return $total >= 100 ? 1.0 : 0.0;
}

/**
 * Přepočet zaplacené částky faktury podle evidovaných plateb + srovnání stavu.
 *
 * $allowUnpay = smí faktura spadnout ZPĚT mezi nezaplacené? Ano jen tam, kde platba
 * prokazatelně zmizela (storno v bance, odpárování, smazání platby). Jinak NE —
 * faktury označené jako zaplacené ručně, z kasy nebo kartou nemají bankovní platbu
 * a hromadný přepočet by je jinak všechny „odzaplatil" a začal upomínat klienty.
 *
 * Vrací ['paid' => …, 'remaining' => …, 'total' => …, 'status' => …].
 */
function afxInvoiceRecalcPaid(int $invoiceId, bool $allowUnpay = false): array {
    global $pdo;
    afxEnsureInvoicePayments();
    $st = $pdo->prepare("SELECT id, total_amount, status, date_due, payment_date FROM invoices WHERE id = ?");
    $st->execute([$invoiceId]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$inv) { return ['paid' => 0.0, 'remaining' => 0.0, 'total' => 0.0, 'status' => '']; }

    $sq = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) s, MAX(paid_on) d FROM invoice_payments WHERE invoice_id = ?");
    $sq->execute([$invoiceId]);
    $sum = $sq->fetch(PDO::FETCH_ASSOC);
    $paid = round((float)$sum['s'], 2);
    $total = round((float)$inv['total_amount'], 2);
    $status = (string)$inv['status'];

    $pdo->prepare("UPDATE invoices SET paid_amount = ? WHERE id = ?")->execute([$paid, $invoiceId]);

    $covered = $paid > 0 && $paid >= $total - afxPayTolerance($total);
    if ($covered && in_array($status, ['issued', 'overdue'], true)) {
        $pdo->prepare("UPDATE invoices SET status = 'paid', payment_date = ? WHERE id = ? AND status IN ('issued','overdue')")
            ->execute([(string)($sum['d'] ?? '') ?: date('Y-m-d'), $invoiceId]);
        $status = 'paid';
    } elseif (!$covered && $status === 'paid' && $allowUnpay) {
        $pdo->prepare("UPDATE invoices SET status = IF(date_due < CURDATE(), 'overdue', 'issued'), payment_date = NULL
            WHERE id = ? AND status = 'paid'")->execute([$invoiceId]);
        $status = strtotime((string)$inv['date_due']) < strtotime(date('Y-m-d')) ? 'overdue' : 'issued';
    }
    return ['paid' => $paid, 'remaining' => max(0.0, round($total - $paid, 2)), 'total' => $total, 'status' => $status];
}

/**
 * Zápis došlé platby k faktuře. Bankovní platba se pozná podle $bankTxId a k jedné
 * faktuře se dá navázat jen jednou (UNIQUE) — opakovaný pokus se tiše přeskočí,
 * aby se tatáž platba nezaúčtovala dvakrát.
 */
function afxInvoiceAddPayment(int $invoiceId, float $amount, string $kind = 'other',
                              ?string $paidOn = null, ?int $bankTxId = null, string $note = ''): bool {
    global $pdo;
    afxEnsureInvoicePayments();
    if ($invoiceId <= 0 || $amount <= 0) { return false; }
    // UZÁVĚRKA: platba se účtuje ke dni úhrady — do uzavřeného měsíce už zapsat
    // nejde, jinak by se sestavy (Přehled úhrad, Pohledávky k datu) po odevzdání
    // přiznání tiše rozešly s úřadem. RuntimeException se srozumitelnou hláškou
    // chytají vstupní body (api/kb_match.php, accounting_actions…) v catch(Throwable).
    afxAccountingAssertOpen($paidOn ?: date('Y-m-d'), 'platbu k faktuře');
    $who = trim((string)($_SESSION['user_name'] ?? $_SESSION['tech_name'] ?? 'systém'));
    try {
        $ins = $pdo->prepare("INSERT INTO invoice_payments
                (invoice_id, amount, paid_on, kind, bank_transaction_id, note, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $ins->execute([$invoiceId, round($amount, 2), $paidOn ?: date('Y-m-d'),
            in_array($kind, ['bank', 'cash', 'card', 'other'], true) ? $kind : 'other',
            $bankTxId ?: null, mb_substr($note, 0, 255) ?: null, mb_substr($who, 0, 120)]);
    } catch (PDOException $e) {
        if ((int)$e->errorInfo[1] === 1062) { return false; }   // už evidovaná platba
        throw $e;
    }
    afxInvoiceRecalcPaid($invoiceId);
    return true;
}

/** Smazání platby navázané na bankovní pohyb (odpárování, storno). Vrací počet faktur,
 *  jejichž stav se přepočítal. */
function afxInvoiceRemoveBankPayment(int $bankTxId): int {
    global $pdo;
    afxEnsureInvoicePayments();
    if ($bankTxId <= 0) { return 0; }
    $q = $pdo->prepare("SELECT DISTINCT invoice_id, paid_on FROM invoice_payments WHERE bank_transaction_id = ?");
    $q->execute([$bankTxId]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) { return 0; }
    // UZÁVĚRKA: odpárování MAŽE evidenci platby k jejímu dni úhrady — v uzavřeném
    // měsíci by to zpětně změnilo už odevzdané podklady. Kontrola PŘED mazáním,
    // aby po výjimce nezůstala platba napůl smazaná.
    foreach ($rows as $r) {
        afxAccountingAssertOpen($r['paid_on'] ?: date('Y-m-d'), 'platbu k faktuře');
    }
    $ids = array_values(array_unique(array_map(static fn(array $r) => (int)$r['invoice_id'], $rows)));
    $pdo->prepare("DELETE FROM invoice_payments WHERE bank_transaction_id = ?")->execute([$bankTxId]);
    foreach ($ids as $id) { afxInvoiceRecalcPaid($id, true); }
    return count($ids);
}

/**
 * Srovnání evidence plateb po RUČNÍ změně stavu faktury (účetnictví, detail zakázky,
 * expresní faktura, kasa). Bez toho by faktura označená ručně jako zaplacená ukazovala
 * „zaplaceno 0 z 8 500" a naopak ruční vrácení mezi nezaplacené by nechalo v evidenci
 * platbu, která nikdy nedošla.
 *
 * Bankovní platby se NIKDY nemažou — ty se ruší jen odpárováním v modulu Banka,
 * aby ruční klik nesmazal doklad o skutečně došlých penězích.
 */
function afxInvoiceSyncManualStatus(int $invoiceId, string $status, ?string $paymentMethod = null): void {
    global $pdo;
    afxEnsureInvoicePayments();
    if ($invoiceId <= 0) { return; }
    $st = $pdo->prepare("SELECT id, total_amount, paid_amount, status, payment_method FROM invoices WHERE id = ?");
    $st->execute([$invoiceId]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$inv) { return; }

    if ($status === 'paid') {
        $info = afxInvoicePaymentInfo(['total_amount' => $inv['total_amount'], 'paid_amount' => $inv['paid_amount'], 'status' => 'issued']);
        if ($info['remaining'] > 0) {
            $method = (string)($paymentMethod ?: $inv['payment_method'] ?: '');
            $kind = $method === 'cash' ? 'cash' : ($method === 'card' ? 'card' : 'other');
            afxInvoiceAddPayment($invoiceId, $info['remaining'], $kind, date('Y-m-d'), null,
                'Označeno jako zaplacené v CRM');
        }
        return;
    }
    if (in_array($status, ['issued', 'overdue', 'draft', 'cancelled'], true)) {
        // UZÁVĚRKA: ruční „odzaplacení" maže evidované platby k jejich dni úhrady.
        // Když některá spadá do uzavřeného měsíce, nesmí se smazat NIC (kontrola
        // před DELETE) — jinak by zpětně klesly úhrady v už odevzdaném období.
        $chk = $pdo->prepare("SELECT DISTINCT paid_on FROM invoice_payments
            WHERE invoice_id = ? AND bank_transaction_id IS NULL");
        $chk->execute([$invoiceId]);
        foreach ($chk->fetchAll(PDO::FETCH_COLUMN) as $paidOn) {
            afxAccountingAssertOpen($paidOn ?: date('Y-m-d'), 'platbu k faktuře');
        }
        $pdo->prepare("DELETE FROM invoice_payments WHERE invoice_id = ? AND bank_transaction_id IS NULL")
            ->execute([$invoiceId]);
        afxInvoiceRecalcPaid($invoiceId, true);
    }
}

/** Přehled zaplacení faktury pro zobrazení (seznam, detail, tisk, e-mail).
 *  Vrací ['paid','remaining','total','partial','label'] — 'partial' = něco došlo, ale ne vše. */
function afxInvoicePaymentInfo(array $invoice): array {
    $total = round((float)($invoice['total_amount'] ?? 0), 2);
    $paid = round((float)($invoice['paid_amount'] ?? 0), 2);
    $status = (string)($invoice['status'] ?? '');
    if ($status === 'paid' && $paid <= 0) { $paid = $total; }   // starší faktura bez evidence platby
    $remaining = max(0.0, round($total - $paid, 2));
    $partial = $status !== 'paid' && $paid > 0 && $remaining > 0;
    return ['paid' => $paid, 'remaining' => $remaining, 'total' => $total, 'partial' => $partial,
        'label' => $partial ? ('Zaplaceno ' . formatMoney($paid) . ' z ' . formatMoney($total)) : ''];
}

/** Objednávky z vlastního e-shopu (applefix.click). E-shop čte sklad z feedu a při
 *  dokončení objednávky sem přes api/eshop_sale.php zapíše prodej → CRM odečte kus.
 *  order_ref je UNIQUE = idempotence (opakovaný webhook prodej neodečte dvakrát). */
function ensureEshopOrdersTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS eshop_orders (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_ref VARCHAR(64) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'paid',
            items_json MEDIUMTEXT NULL,
            total DECIMAL(10,2) NOT NULL DEFAULT 0,
            customer_name VARCHAR(160) NULL DEFAULT NULL,
            customer_email VARCHAR(160) NULL DEFAULT NULL,
            customer_phone VARCHAR(48) NULL DEFAULT NULL,
            note VARCHAR(500) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_eshop_order_ref (order_ref),
            KEY idx_eshop_created (created_at),
            KEY idx_eshop_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('ensureEshopOrdersTable: ' . $e->getMessage()); }
}

/* ── UPOZORNĚNÍ NA OBJEDNÁVKY Z E-SHOPU (v3.55.0) ──────────────────────────
   Nová objednávka z applefix.click vyskočí adminům a Bossovi přes celou
   obrazovku (blok ve footer.php + api/eshop_order_alerts.php) a zmizí až
   RUČNÍM zavřením — potvrzení je PER ÚČET (každý zavírá své), takže si jí
   všimne Jan i Tomáš. Aby po nasazení nevyskočila celá historie objednávek,
   hlásí se jen objednávky od eshop_alerts_since (seje se při prvním ensure). */

function ensureEshopOrderAlertsTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    if ($pdo->inTransaction()) { return; }   // DDL by potvrdil rozdělanou transakci (implicitní COMMIT)
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS eshop_order_alert_acks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            account_key VARCHAR(16) NOT NULL,
            acked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_order_account (order_id, account_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (trim((string)get_setting('eshop_alerts_since', '')) === '') {
            $pdo->prepare("INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES ('eshop_alerts_since', ?)")
                ->execute([date('Y-m-d H:i:s')]);
        }
    } catch (Throwable $e) { error_log('ensureEshopOrderAlertsTable: ' . $e->getMessage()); }
}

/* ── REZERVACE Z E-SHOPU (v3.56.0) ─────────────────────────────────────────
   Objednávka s platbou „při vyzvednutí" (pay_id 'odber') NENÍ prodej: peníze
   ještě nepřišly a zboží leží na prodejně. Kus se proto jen REZERVUJE —
   products.reserved_qty drží počet rezervovaných kusů, DOSTUPNOST pro e-shop
   je stock_qty − reserved_qty. Skutečný prodej (odečet stock_qty, doklad,
   tržba) proběhne teprve na kase při placení. */

function ensureEshopReservationSchema(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    if ($pdo->inTransaction()) { return; }   // DDL by potvrdil rozdělanou transakci
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'reserved_qty'")->fetch()) {
            $pdo->exec("ALTER TABLE products ADD COLUMN reserved_qty INT NOT NULL DEFAULT 0");
        }
        foreach ([
            ['pay_id', "ALTER TABLE eshop_orders ADD COLUMN pay_id VARCHAR(32) NULL DEFAULT NULL"],
            ['pos_sale_id', "ALTER TABLE eshop_orders ADD COLUMN pos_sale_id INT NULL DEFAULT NULL"],
            ['collected_at', "ALTER TABLE eshop_orders ADD COLUMN collected_at DATETIME NULL DEFAULT NULL"],
            ['paid_at', "ALTER TABLE eshop_orders ADD COLUMN paid_at DATETIME NULL DEFAULT NULL"],
            ['shipped_at', "ALTER TABLE eshop_orders ADD COLUMN shipped_at DATETIME NULL DEFAULT NULL"],
            // strukturované údaje z objednávky (v3.77.2) — dřív jen slepené v note
            ['pay_label', "ALTER TABLE eshop_orders ADD COLUMN pay_label VARCHAR(120) NULL DEFAULT NULL"],
            ['ship_id', "ALTER TABLE eshop_orders ADD COLUMN ship_id VARCHAR(32) NULL DEFAULT NULL"],
            ['ship_label', "ALTER TABLE eshop_orders ADD COLUMN ship_label VARCHAR(160) NULL DEFAULT NULL"],
            ['addr_street', "ALTER TABLE eshop_orders ADD COLUMN addr_street VARCHAR(160) NULL DEFAULT NULL"],
            ['addr_zip', "ALTER TABLE eshop_orders ADD COLUMN addr_zip VARCHAR(20) NULL DEFAULT NULL"],
            ['addr_city', "ALTER TABLE eshop_orders ADD COLUMN addr_city VARCHAR(120) NULL DEFAULT NULL"],
            ['access_point_json', "ALTER TABLE eshop_orders ADD COLUMN access_point_json TEXT NULL DEFAULT NULL"],
            // volná poznámka zákazníka z pokladny e-shopu (v3.77.3) — zvlášť od systémové note
            ['customer_note', "ALTER TABLE eshop_orders ADD COLUMN customer_note TEXT NULL DEFAULT NULL"],
            // vyřízení zaplacené objednávky (v3.93.0): odesláno s číslem zásilky / předáno na prodejně
            ['fulfilled_at', "ALTER TABLE eshop_orders ADD COLUMN fulfilled_at DATETIME NULL DEFAULT NULL"],
            ['fulfill_method', "ALTER TABLE eshop_orders ADD COLUMN fulfill_method VARCHAR(16) NULL DEFAULT NULL"],
            ['tracking_no', "ALTER TABLE eshop_orders ADD COLUMN tracking_no VARCHAR(64) NULL DEFAULT NULL"],
        ] as [$col, $ddl]) {
            if (!$pdo->query("SHOW COLUMNS FROM eshop_orders LIKE '" . $col . "'")->fetch()) { $pdo->exec($ddl); }
        }
        try {
            if (!$pdo->query("SHOW INDEX FROM eshop_orders WHERE Key_name = 'idx_eshop_status'")->fetch()) {
                $pdo->exec("ALTER TABLE eshop_orders ADD KEY idx_eshop_status (status)");
            }
        } catch (Throwable $e) {}
        $pdo->exec("CREATE TABLE IF NOT EXISTS eshop_order_reservations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            product_id INT NOT NULL,
            qty INT NOT NULL DEFAULT 1,
            unit_price DECIMAL(10,2) NULL DEFAULT NULL,
            released_at DATETIME NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_res_order (order_id),
            KEY idx_res_product (product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$pdo->query("SHOW COLUMNS FROM eshop_order_reservations LIKE 'unit_price'")->fetch()) {
            $pdo->exec("ALTER TABLE eshop_order_reservations ADD COLUMN unit_price DECIMAL(10,2) NULL DEFAULT NULL");
        }
    } catch (Throwable $e) { error_log('ensureEshopReservationSchema: ' . $e->getMessage()); }
}

/** Platební metody e-shopu, u kterých peníze v okamžiku objednávky JEŠTĚ NEDORAZILY
 *  → zboží se jen REZERVUJE, prodej vznikne až po zaplacení:
 *   'odber'  = platba při vyzvednutí → prodá se na kase, až si zákazník přijde,
 *   'prevod' = bankovní převod → prodá se po připsání a spárování platby (VS = číslo
 *              objednávky; páruje kbAutoMatch… nebo ručně tlačítkem na Nástěnce).
 *  Karta (Stripe) je zaplacená online a dobírka odchází dopravci — ty jsou prodej hned. */
function afxEshopPayIsReservation(string $payId): bool {
    return in_array($payId, ['odber', 'prevod', 'dobirka'], true);
}

/** Variabilní symbol e-shopové objednávky pro platbu převodem.
 *  VLASTNÍ JMENNÝ PROSTOR: 8 + šestimístné id (8000042). Holé id (1–3 číslice)
 *  by kolidovalo s VS faktur i s překlepy zákazníků a párovač by cizí platbou
 *  odepsal sklad. Zpět na id se dostane afxEshopOrderIdFromVs(). */
function afxEshopOrderVs(int $orderId): string {
    return $orderId > 0 ? '8' . str_pad((string)$orderId, 6, '0', STR_PAD_LEFT) : '';
}

/** Číslo objednávky z variabilního symbolu; 0 = VS nepatří e-shopu. */
function afxEshopOrderIdFromVs(string $vs): int {
    $d = preg_replace('/\D+/', '', $vs) ?? '';
    if (strlen($d) !== 7 || $d[0] !== '8') { return 0; }
    return (int)substr($d, 1);
}

/** Proč objednávka čeká — pro hlášky v CRM (kasa, dlaždice, upozornění). */
function afxEshopReservationReason(string $payId): string {
    if ($payId === 'prevod')  { return 'čeká na platbu převodem'; }
    if ($payId === 'odber')   { return 'čeká na vyzvednutí a zaplacení na prodejně'; }
    if ($payId === 'dobirka') { return 'čeká na odeslání — platí se dopravci při převzetí'; }
    return 'čeká na zaplacení';
}

/** Lidský popis stavu objednávky pro CRM. */
function afxEshopStatusLabel(string $status, string $payId = ''): string {
    switch ($status) {
        case 'reserved':  return 'Rezervace — ' . afxEshopReservationReason($payId);
        case 'shipped':   return 'Odesláno — čeká na platbu od dopravce';
        case 'collected': return 'Vyzvednuto a zaplaceno na prodejně';
        case 'returned':  return 'Nedoručeno — vráceno na sklad';
        case 'cancelled': return 'Zrušeno — zboží zpět v prodeji';
        case 'paid':      return 'Zaplaceno — čeká na odeslání / předání';
        case 'fulfilled': return 'Vyřízeno — odesláno / předáno zákazníkovi';
    }
    return $status;
}

/** Co jde s objednávkou z e-shopu ručně udělat — JEDNA sada pravidel pro nástěnku CRM
 *  i administraci e-shopu (vyzvednutí řeší kasa, proto u 'odber' jen zrušení). */
function afxEshopOrderActions(string $status, string $payId): array {
    return [
        'can_pay'    => ($status === 'reserved' && $payId === 'prevod') || $status === 'shipped',
        'can_ship'   => $status === 'reserved' && $payId === 'dobirka',
        'can_return' => $status === 'shipped',
        'can_cancel' => $status === 'reserved',
        // zaplacená objednávka se uzavře odesláním (číslo zásilky) nebo předáním na prodejně
        'can_fulfill' => $status === 'paid',
    ];
}

/**
 * ZAPLACENÁ objednávka vyřízena (v3.93.0): zboží odešlo (s číslem zásilky) nebo si ho
 * zákazník převzal na prodejně. Sklad se nemění — odepsal se už při zaplacení.
 * $method = 'ship' | 'pickup'. Dřív zaplacené objednávky zůstávaly „Zaplaceno" navždy.
 */
function afxEshopMarkFulfilled(int $orderId, string $by = '', string $method = 'ship', string $tracking = ''): array {
    global $pdo;
    ensureEshopReservationSchema();
    $method = $method === 'pickup' ? 'pickup' : 'ship';
    $tracking = mb_substr(trim((string)preg_replace('/[^\p{L}\p{N} ._\/-]+/u', '', $tracking)), 0, 64);
    try {
        $st = $pdo->prepare("SELECT id, order_ref, status, total FROM eshop_orders WHERE id = ?");
        $st->execute([$orderId]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o) { return ['ok' => false, 'error' => 'Objednávka nenalezena.']; }
        if ((string)$o['status'] !== 'paid') {
            return ['ok' => false, 'error' => 'Vyřídit jde jen zaplacenou objednávku (' . $o['order_ref'] . ' je „' . afxEshopStatusLabel((string)$o['status']) . '").'];
        }
        $up = $pdo->prepare("UPDATE eshop_orders SET status = 'fulfilled', fulfilled_at = NOW(), fulfill_method = ?, tracking_no = ?
            WHERE id = ? AND status = 'paid'");
        $up->execute([$method, $tracking !== '' ? $tracking : null, $orderId]);
        if ($up->rowCount() === 0) { return ['ok' => false, 'error' => 'Objednávku mezitím vyřídil někdo jiný.']; }
    } catch (Throwable $e) {
        error_log('afxEshopMarkFulfilled: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Databázová chyba — objednávka se nezměnila.'];
    }
    try {
        crmAuditLog('eshop.order_fulfilled', [
            'entity_type' => 'eshop_order', 'entity_id' => $orderId, 'entity_label' => (string)$o['order_ref'],
            'summary' => 'Objednávka z e-shopu ' . $o['order_ref'] . ' vyřízena — '
                . ($method === 'pickup' ? 'předána zákazníkovi na prodejně' : 'odeslána' . ($tracking !== '' ? ' (zásilka ' . $tracking . ')' : ''))
                . ($by !== '' ? ' · ' . $by : ''),
        ]);
    } catch (Throwable $e) {}
    return ['ok' => true, 'error' => '', 'order_ref' => (string)$o['order_ref']];
}

/**
 * DOBÍRKA — předáno dopravci: zboží fyzicky odchází (odečet skladu, uvolnění
 * rezervace), ale peníze ještě nedorazily → stav 'shipped'. Zaplaceno se označí
 * až po připsání od dopravce (afxEshopMarkCodPaid), nedoručenou zásilku vrátí
 * na sklad afxEshopReturnToStock.
 */
function afxEshopMarkShipped(int $orderId, string $by = ''): array {
    global $pdo;
    ensureEshopReservationSchema();
    if ($pdo->inTransaction()) { return ['ok' => false, 'error' => 'Nelze uvnitř jiné transakce.']; }
    try {
        $pdo->beginTransaction();
        $lk = $pdo->prepare("SELECT id, order_ref, status, total FROM eshop_orders WHERE id = ? FOR UPDATE");
        $lk->execute([$orderId]);
        $o = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$o) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávka nenalezena.']; }
        if ((string)$o['status'] !== 'reserved') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Objednávka ' . $o['order_ref'] . ' už není rezervovaná (stav „' . $o['status'] . '").'];
        }
        $rs = $pdo->prepare("SELECT r.product_id, r.qty, p.title FROM eshop_order_reservations r
            JOIN products p ON p.id = r.product_id WHERE r.order_id = ? AND r.released_at IS NULL");
        $rs->execute([$orderId]);
        $rows = $rs->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávka nemá rezervované kusy.']; }
        // Guard počítá DOSTUPNOST a přičítá jen vlastní rezervaci (stejně jako kasa) —
        // cizí rezervace tak nejde odeslat ani omylem.
        $dec = $pdo->prepare("UPDATE products
            SET stock_qty = stock_qty - ?, pos_sold_at = IF(stock_qty = 0, NOW(), pos_sold_at), last_sold_at = NOW()
            WHERE id = ? AND stock_qty >= ? AND stock_qty - COALESCE(reserved_qty, 0) + ? >= ?");
        $rel = $pdo->prepare("UPDATE products SET reserved_qty = GREATEST(COALESCE(reserved_qty, 0) - ?, 0) WHERE id = ?");
        foreach ($rows as $r) {
            $q = max(1, (int)$r['qty']);
            $dec->execute([$q, (int)$r['product_id'], $q, $q, $q]);
            if ($dec->rowCount() === 0) { $pdo->rollBack(); return ['ok' => false, 'error' => '„' . $r['title'] . '" už není skladem — zásilku nelze odeslat.']; }
            $rel->execute([$q, (int)$r['product_id']]);
        }
        $pdo->prepare("UPDATE eshop_order_reservations SET released_at = NOW() WHERE order_id = ? AND released_at IS NULL")->execute([$orderId]);
        $fin = $pdo->prepare("UPDATE eshop_orders SET status = 'shipped', shipped_at = NOW() WHERE id = ? AND status = 'reserved'");
        $fin->execute([$orderId]);
        if ($fin->rowCount() === 0) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávku mezitím vyřídil někdo jiný.']; }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('afxEshopMarkShipped: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Databázová chyba — objednávka se nezměnila.'];
    }
    try {
        crmAuditLog('eshop.order_shipped', [
            'entity_type' => 'eshop_order', 'entity_id' => $orderId, 'entity_label' => (string)$o['order_ref'],
            'summary' => 'Objednávka z e-shopu ' . $o['order_ref'] . ' předána dopravci (dobírka ' . formatMoney((float)$o['total'])
                . ') — zboží odepsáno ze skladu, čeká se na platbu' . ($by !== '' ? ' · ' . $by : ''),
        ]);
    } catch (Throwable $e) {}
    return ['ok' => true, 'error' => '', 'order_ref' => (string)$o['order_ref']];
}

/** DOBÍRKA — peníze od dopravce dorazily. Sklad se nemění (zboží už odešlo). */
function afxEshopMarkCodPaid(int $orderId, string $by = ''): array {
    global $pdo;
    ensureEshopReservationSchema();
    try {
        $st = $pdo->prepare("SELECT id, order_ref, status, total FROM eshop_orders WHERE id = ?");
        $st->execute([$orderId]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o) { return ['ok' => false, 'error' => 'Objednávka nenalezena.']; }
        if ((string)$o['status'] !== 'shipped') {
            return ['ok' => false, 'error' => 'Označit platbu dobírky jde jen u odeslané zásilky (stav je „' . $o['status'] . '").'];
        }
        $up = $pdo->prepare("UPDATE eshop_orders SET status = 'paid', paid_at = NOW() WHERE id = ? AND status = 'shipped'");
        $up->execute([$orderId]);
        if ($up->rowCount() === 0) { return ['ok' => false, 'error' => 'Objednávku mezitím vyřídil někdo jiný.']; }
        crmAuditLog('eshop.order_paid', [
            'entity_type' => 'eshop_order', 'entity_id' => $orderId, 'entity_label' => (string)$o['order_ref'],
            'summary' => 'Dobírka k objednávce ' . $o['order_ref'] . ' zaplacena (' . formatMoney((float)$o['total'])
                . ', peníze od dopravce)' . ($by !== '' ? ' · ' . $by : ''),
        ]);
        return ['ok' => true, 'error' => '', 'order_ref' => (string)$o['order_ref']];
    } catch (Throwable $e) {
        error_log('afxEshopMarkCodPaid: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Databázová chyba — objednávka se nezměnila.'];
    }
}

/**
 * ZRUŠENÍ REZERVACE (zákazník si nepřišel, objednávku ruší, testovací objednávka…).
 * Uvolní držené kusy zpět do prodeje — bez toho by rezervovaný kus zůstal zamčený
 * navždy: z e-shopu zmizí a kasa ho odmítne prodat komukoli jinému.
 */
function afxEshopCancelReservation(int $orderId, string $by = '', string $reason = ''): array {
    global $pdo;
    ensureEshopReservationSchema();
    if ($pdo->inTransaction()) { return ['ok' => false, 'error' => 'Nelze uvnitř jiné transakce.']; }
    try {
        $pdo->beginTransaction();
        $lk = $pdo->prepare("SELECT id, order_ref, status FROM eshop_orders WHERE id = ? FOR UPDATE");
        $lk->execute([$orderId]);
        $o = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$o) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávka nenalezena.']; }
        if ((string)$o['status'] !== 'reserved') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Zrušit jde jen rezervace (stav je „' . $o['status'] . '").'];
        }
        $rs = $pdo->prepare("SELECT product_id, qty FROM eshop_order_reservations WHERE order_id = ? AND released_at IS NULL");
        $rs->execute([$orderId]);
        $free = $pdo->prepare("UPDATE products SET reserved_qty = GREATEST(COALESCE(reserved_qty, 0) - ?, 0) WHERE id = ?");
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) { $free->execute([max(1, (int)$r['qty']), (int)$r['product_id']]); }
        $pdo->prepare("UPDATE eshop_order_reservations SET released_at = NOW() WHERE order_id = ? AND released_at IS NULL")->execute([$orderId]);
        $fin = $pdo->prepare("UPDATE eshop_orders SET status = 'cancelled' WHERE id = ? AND status = 'reserved'");
        $fin->execute([$orderId]);
        if ($fin->rowCount() === 0) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávku mezitím vyřídil někdo jiný.']; }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('afxEshopCancelReservation: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Databázová chyba — rezervace se nezměnila.'];
    }
    try {
        crmAuditLog('eshop.order_cancelled', [
            'entity_type' => 'eshop_order', 'entity_id' => $orderId, 'entity_label' => (string)$o['order_ref'],
            'summary' => 'Zrušena rezervace z e-shopu ' . $o['order_ref'] . ' — zboží uvolněno zpět do prodeje'
                . ($reason !== '' ? ' (' . mb_substr($reason, 0, 120) . ')' : '') . ($by !== '' ? ' · ' . $by : ''),
        ]);
    } catch (Throwable $e) {}
    return ['ok' => true, 'error' => '', 'order_ref' => (string)$o['order_ref']];
}

/** Drží kus nevyřízená rezervace? Text pro hlášku, prázdno = volný.
 *  Používá se jako GUARD před smazáním/vynulováním kusu ve skladu. */
function afxProductReservationBlock(int $productId, int $keepQty = 0): string {
    global $pdo;
    try {
        ensureEshopReservationSchema();
        $st = $pdo->prepare("SELECT COALESCE(reserved_qty, 0) FROM products WHERE id = ?");
        $st->execute([$productId]);
        $res = (int)$st->fetchColumn();
        if ($res > 0 && $keepQty < $res) {
            $info = afxProductReservationInfo($productId);
            return 'Kus drží nevyřízená objednávka z e-shopu'
                . (!empty($info['order_ref']) ? ' ' . $info['order_ref'] : '')
                . (!empty($info['customer_name']) ? ' (' . $info['customer_name'] . ')' : '')
                . ' — nejdřív ji vyřiď nebo rezervaci zruš na Nástěnce (Prodeje z e-shopu).';
        }
        // Odeslaná dobírka: rezervace je uvolněná, ale zboží je u dopravce a může
        // se vrátit — smazání kusu by návrat na sklad tiše zahodilo.
        $sh = $pdo->prepare("SELECT o.order_ref FROM eshop_order_reservations r
            JOIN eshop_orders o ON o.id = r.order_id
            WHERE r.product_id = ? AND o.status = 'shipped' LIMIT 1");
        $sh->execute([$productId]);
        $ref = $sh->fetchColumn();
        if ($ref !== false && $ref !== null) {
            return 'Kus je u dopravce (objednávka ' . (string)$ref . ' čeká na platbu nebo návrat) — počkej, až se dobírka doplatí nebo vrátí.';
        }
        return '';
    } catch (Throwable $e) {
        // FAIL-CLOSED: guard chrání zboží zákazníka; při chybě raději nepustit dál
        error_log('afxProductReservationBlock: ' . $e->getMessage());
        return 'Nelze ověřit rezervace z e-shopu (chyba databáze) — zkus to prosím znovu.';
    }
}

/** Nedoručená zásilka se vrátila — zboží zpět na sklad (stav 'returned'). */
function afxEshopReturnToStock(int $orderId, string $by = ''): array {
    global $pdo;
    ensureEshopReservationSchema();
    if ($pdo->inTransaction()) { return ['ok' => false, 'error' => 'Nelze uvnitř jiné transakce.']; }
    try {
        $pdo->beginTransaction();
        $lk = $pdo->prepare("SELECT id, order_ref, status FROM eshop_orders WHERE id = ? FOR UPDATE");
        $lk->execute([$orderId]);
        $o = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$o) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávka nenalezena.']; }
        // Vrátit jde odeslanou zásilku (nedoručeno) i už zaplacenou objednávku
        // (odstoupení od smlouvy do 14 dnů) — v obou případech zboží fyzicky leží u nás.
        if (!in_array((string)$o['status'], ['shipped', 'paid'], true)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Vrátit na sklad jde jen odeslaná nebo zaplacená objednávka (stav je „' . $o['status'] . '").'];
        }
        // jen řádky, které se opravdu odepsaly (released) — jinak by se sklad nafoukl
        $rs = $pdo->prepare("SELECT product_id, qty FROM eshop_order_reservations WHERE order_id = ? AND released_at IS NOT NULL");
        $rs->execute([$orderId]);
        $back = $pdo->prepare("UPDATE products SET stock_qty = stock_qty + ?, pos_sold_at = NULL, last_sold_at = NULL WHERE id = ?");
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) { $back->execute([max(1, (int)$r['qty']), (int)$r['product_id']]); }
        $fin = $pdo->prepare("UPDATE eshop_orders SET status = 'returned' WHERE id = ? AND status IN ('shipped', 'paid', 'fulfilled')");
        $fin->execute([$orderId]);
        if ($fin->rowCount() === 0) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávku mezitím vyřídil někdo jiný.']; }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('afxEshopReturnToStock: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Databázová chyba — objednávka se nezměnila.'];
    }
    try {
        crmAuditLog('eshop.order_returned', [
            'entity_type' => 'eshop_order', 'entity_id' => $orderId, 'entity_label' => (string)$o['order_ref'],
            'summary' => 'Zásilka k objednávce ' . $o['order_ref'] . ' se vrátila (nedoručeno) — zboží zpět na sklad'
                . ($by !== '' ? ' · ' . $by : ''),
        ]);
    } catch (Throwable $e) {}
    return ['ok' => true, 'error' => '', 'order_ref' => (string)$o['order_ref']];
}

/**
 * REZERVACE → PRODEJ mimo kasu (zaplaceno převodem: peníze dorazily, zboží se
 * expeduje). Odečte sklad, uvolní rezervaci a objednávku překlopí na 'paid'.
 * Vyzvednutí na prodejně tudy NEJDE — to řeší kasa (doklad, tržba, šuplík).
 * Vrací ['ok' => bool, 'error' => string].
 */
function afxEshopReleaseAsSale(int $orderId, string $by = '', string $note = ''): array {
    global $pdo;
    ensureEshopReservationSchema();
    if ($pdo->inTransaction()) { return ['ok' => false, 'error' => 'Nelze uvnitř jiné transakce.']; }
    try {
        $pdo->beginTransaction();
        $lk = $pdo->prepare("SELECT id, order_ref, status, pay_id, total FROM eshop_orders WHERE id = ? FOR UPDATE");
        $lk->execute([$orderId]);
        $o = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$o) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávka nenalezena.']; }
        if ((string)$o['status'] !== 'reserved') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Objednávka ' . $o['order_ref'] . ' už není rezervovaná (stav „' . $o['status'] . '").'];
        }
        $rs = $pdo->prepare("SELECT r.id, r.product_id, r.qty, p.title FROM eshop_order_reservations r
            JOIN products p ON p.id = r.product_id
            WHERE r.order_id = ? AND r.released_at IS NULL");
        $rs->execute([$orderId]);
        $rows = $rs->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávka nemá rezervované kusy.']; }

        $dec = $pdo->prepare("UPDATE products
            SET stock_qty = stock_qty - ?, pos_sold_at = IF(stock_qty = 0, NOW(), pos_sold_at), last_sold_at = NOW()
            WHERE id = ? AND stock_qty >= ? AND stock_qty - COALESCE(reserved_qty, 0) + ? >= ?");
        $rel = $pdo->prepare("UPDATE products SET reserved_qty = GREATEST(COALESCE(reserved_qty, 0) - ?, 0) WHERE id = ?");
        foreach ($rows as $r) {
            $q = max(1, (int)$r['qty']);
            $dec->execute([$q, (int)$r['product_id'], $q, $q, $q]);
            if ($dec->rowCount() === 0) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => '„' . $r['title'] . '" už není skladem — zboží nejde vydat.'];
            }
            $rel->execute([$q, (int)$r['product_id']]);
        }
        $pdo->prepare("UPDATE eshop_order_reservations SET released_at = NOW() WHERE order_id = ? AND released_at IS NULL")
            ->execute([$orderId]);
        $fin = $pdo->prepare("UPDATE eshop_orders SET status = 'paid', paid_at = NOW() WHERE id = ? AND status = 'reserved'");
        $fin->execute([$orderId]);
        if ($fin->rowCount() === 0) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Objednávku mezitím vyřídil někdo jiný.']; }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('afxEshopReleaseAsSale: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Databázová chyba — objednávka se nezměnila.'];
    }
    try {
        crmAuditLog('eshop.order_paid', [
            'entity_type' => 'eshop_order', 'entity_id' => $orderId, 'entity_label' => (string)$o['order_ref'],
            'summary' => 'Objednávka z e-shopu ' . $o['order_ref'] . ' zaplacena (' . formatMoney((float)$o['total']) . ')'
                . ($note !== '' ? ' — ' . $note : '') . ' → zboží odepsáno ze skladu k expedici'
                . ($by !== '' ? ' · ' . $by : ''),
        ]);
    } catch (Throwable $e) {}
    return ['ok' => true, 'error' => '', 'order_ref' => (string)$o['order_ref']];
}

/** Otevřené (nevyzvednuté) rezervace kusu — pro hlášky v kase i skladu. */
function afxProductReservationInfo(int $productId): array {
    global $pdo;
    try {
        ensureEshopReservationSchema();
        $st = $pdo->prepare("SELECT o.id, o.order_ref, o.customer_name, r.qty
            FROM eshop_order_reservations r JOIN eshop_orders o ON o.id = r.order_id
            WHERE r.product_id = ? AND r.released_at IS NULL AND o.status = 'reserved'
            ORDER BY r.id ASC LIMIT 1");
        $st->execute([$productId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/** Čekající rezervace z e-shopu (pro kasu: tlačítko i vyhledávání).
 *  Vrací pole hitů s rozepsanými položkami — název, kód, počet, cena z CRM
 *  (autorita ceny je aktuální ceník skladu; e-shop prodává za stejné ceny). */
function afxEshopReservationHits(string $q = '', int $limit = 12): array {
    global $pdo;
    ensureEshopReservationSchema();
    // Kasa vyzvedává KAŽDOU čekající objednávku: když si zákazník s objednávkou
    // na převod či dobírku přijde a zaplatí na pultě, je to řádná tržba s dokladem
    // (a bankovní párování už objednávku neuvidí — hledá jen stav 'reserved').
    $sql = "SELECT o.id, o.order_ref, o.total, o.customer_name, o.customer_phone, o.created_at, o.pay_id
            FROM eshop_orders o WHERE o.status = 'reserved'";
    $par = [];
    if ($q !== '' && mb_strlen($q) < 2) { return []; }   // jedno písmeno = full scan přes LIKE
    if ($q !== '') {
        $like = '%' . $q . '%';
        $sql .= " AND (o.order_ref LIKE ? OR o.customer_name LIKE ? OR o.customer_phone LIKE ?
                   OR EXISTS (SELECT 1 FROM eshop_order_reservations r JOIN products p ON p.id = r.product_id
                              WHERE r.order_id = o.id AND r.released_at IS NULL
                                AND (p.title LIKE ? OR p.product_code LIKE ?)))";
        $par = [$like, $like, $like, $like, $like];
    }
    $sql .= " ORDER BY o.id DESC LIMIT " . max(1, min(30, $limit));
    $st = $pdo->prepare($sql);
    $st->execute($par);
    $orders = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$orders) { return []; }

    // Cena = ta, za kterou zákazník objednal (unit_price z okamžiku rezervace);
    // aktuální ceník je jen záloha pro starší řádky bez zapsané ceny.
    // LEFT JOIN schválně: kdyby kus ze skladu zmizel (smazání/přesun), NESMÍ se
    // položka tiše ztratit — checkout porovnává košík s rezervací na kus přesně
    // a nesouhlas by obsluhu zacyklil. Chybějící kus hit označí jako 'broken'.
    $its = $pdo->prepare("SELECT r.product_id, r.qty, COALESCE(r.unit_price, p.price) AS price,
            p.id AS pid, p.title, p.product_code, p.grade, p.stock_qty, p.branch_id
        FROM eshop_order_reservations r LEFT JOIN products p ON p.id = r.product_id
        WHERE r.order_id = ? AND r.released_at IS NULL ORDER BY r.id ASC");
    $myBranch = function_exists('getCurrentStaffBranchId') ? (int)getCurrentStaffBranchId() : 0;
    $globalView = function_exists('isBranchGlobalViewer') ? isBranchGlobalViewer() : true;
    $out = [];
    foreach ($orders as $o) {
        $its->execute([(int)$o['id']]);
        $items = [];
        $branchId = 0;
        $broken = '';
        $sumItems = 0.0;
        foreach ($its->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (empty($r['pid'])) {   // kus už ve skladu není
                $broken = 'Kus z objednávky už není ve skladu — rezervaci zruš na Nástěnce.';
                continue;
            }
            if ($branchId === 0) { $branchId = (int)($r['branch_id'] ?? 0); }
            $qty = max(1, (int)$r['qty']);
            $sumItems += round((float)$r['price'], 2) * $qty;
            $items[] = [
                'product_id' => (int)$r['product_id'],
                'name' => (string)$r['title'] . (trim((string)($r['grade'] ?? '')) !== '' ? ' (stav ' . trim((string)$r['grade']) . ')' : ''),
                'code' => (string)($r['product_code'] ?? ''),
                'qty' => $qty,
                'price' => round((float)$r['price'], 2),
                'stock' => (int)$r['stock_qty'],
            ];
        }
        if (!$items && $broken === '') { continue; }   // rezervace bez otevřených řádků (uvolněné)
        // Zboží cizí pobočky kasa nenabízí — checkout by ho stejně odmítl a obsluze
        // by se mezitím vysypal košík (stejné pravidlo jako u výkupů).
        if (!$globalView && $branchId > 0 && $myBranch > 0 && $branchId !== $myBranch) { continue; }
        $out[] = [
            'id' => (int)$o['id'],
            'order_ref' => (string)$o['order_ref'],
            'customer' => trim((string)($o['customer_name'] ?? '')) ?: '—',
            'phone' => trim((string)($o['customer_phone'] ?? '')),
            'total' => (float)$o['total'],
            'created' => date('j. n. Y H:i', strtotime((string)$o['created_at'])),
            'branch' => $branchId > 0 && function_exists('skladBranchLabel') ? skladBranchLabel($branchId) : '',
            'pay_id' => (string)($o['pay_id'] ?? ''),
            'reason' => afxEshopReservationReason((string)($o['pay_id'] ?? '')),
            'broken' => $broken,
            // rozdíl mezi součtem položek a objednávkou (změna ceníku mezi objednáním
            // a vyzvednutím) — kasa na něj musí obsluhu upozornit, ne ho spolknout
            'items_total' => round($sumItems, 2),
            'total_diff' => round($sumItems - (float)$o['total'], 2),
            'items' => $items,
        ];
    }
    return $out;
}

/** Klíč účtu pro potvrzení upozornění — stejný vzor jako blokace kasy/auth epochy. */
function afxEshopAlertAccountKey(): string {
    // Účty z tabulky techniků mají v user_id pseudo-klíč „t15" — (int) z něj udělalo 0,
    // takže technik, manažer i Boss sdíleli jeden klíč 'u0' a potvrzení jednoho
    // schovalo upozornění všem. Napřed tech_id, users až pro číselné user_id.
    if (!empty($_SESSION['tech_id'])) { return 't' . (int)$_SESSION['tech_id']; }
    if (is_numeric($_SESSION['user_id'] ?? null)) { return 'u' . (int)$_SESSION['user_id']; }
    return '';
}

/** Prodávat na kase smí každý přihlášený zaměstnanec (pultová operace, obě pobočky)
 *  KROMĚ ÚČETNÍ — ta je neprovozní role: nesmí prodávat, odepisovat sklad ani
 *  vystavovat doklady kasy (viz includes/accounting_role.php). Bez téhle výjimky
 *  by prošla přes api/pos_checkout.php i pos_cancel.php, protože obě session
 *  varianty dual-loginu (users i technicians) tu jinak stačí. */
function crmCanUsePos(): bool {
    if (function_exists('crmIsAccountant') && crmIsAccountant()) {
        return false;
    }
    return !empty($_SESSION['user_id']) || !empty($_SESSION['tech_id']);
}

/** Stabilní klíč přihlášeného pracovníka napříč dual-loginem (users vs technicians)
 *  — pro per-pracovník evidence typu „přečtené návody". Technik má přednost,
 *  protože tech session může nést i user_id. */
function crmStaffKey(): string {
    if (!empty($_SESSION['tech_id'])) return 'tech:' . (int)$_SESSION['tech_id'];
    if (!empty($_SESSION['user_id'])) return 'user:' . (int)$_SESSION['user_id'];
    return '';
}

/** Přečtené návody (Návody): ikonka návodu svítí bíle, dokud si ho DANÝ pracovník
 *  aspoň jednou neotevře — první rozbalení zapíše řádek sem a glow zhasne.
 *  Serverová evidence (ne localStorage), ať platí i na jiném počítači. */
function ensureGuideViewsTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS guide_views (
            id INT NOT NULL AUTO_INCREMENT,
            staff_key VARCHAR(32) NOT NULL,
            guide_id VARCHAR(64) NOT NULL,
            viewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_guide_view (staff_key, guide_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('ensureGuideViewsTable: ' . $e->getMessage()); }
}

/** STORNO prodeje jen admin/Boss — vrací zboží i peníze z evidence (stejná citlivost
 *  jako faktury; manažer faktury nesmí — pravidlo 16.7.2026). */
/**
 * pos_sales.cancel_reason — DŮVOD storna prodejky.
 *
 * Opravný účetní záznam musí být dohledatelný a srozumitelný (§ 35 zák.
 * č. 563/1991 Sb.): u storna se proto vedle „kdo" a „kdy" eviduje i „proč".
 * Text se propisuje do výdajového pokladního dokladu i do auditní stopy.
 */
function ensurePosSaleCancelReason(): bool {
    global $pdo;
    static $has = null;
    if ($has !== null) return $has;
    if (!isset($pdo)) return false;
    $has = false;
    try {
        if ($pdo->query("SHOW COLUMNS FROM pos_sales LIKE 'cancel_reason'")->fetch()) {
            $has = true;
        } else {
            $pdo->exec("ALTER TABLE pos_sales ADD COLUMN cancel_reason VARCHAR(255) NULL DEFAULT NULL");
            $has = true;
        }
    } catch (Throwable $e) { error_log('ensurePosSaleCancelReason: ' . $e->getMessage()); $has = false; }
    return $has;
}

/** STORNO PRODEJE Z POKLADNY (api/pos_cancel.php): vedení — admin, Boss a nově
 *  i POBOČKOVÝ MANAŽER (rozhodnutí majitele 16. 11. 2026; do té doby jen admin a Boss).
 *  Manažer stornuje jen doklady SVÉ prodejny — stejné pravidlo viditelnosti jako
 *  všude jinde (isBranchGlobalViewer). Doklad bez pobočky (starý záznam) nepatří
 *  žádné prodejně, ten zůstává adminovi a Bossovi. Účetní ani obsluha kasy nestornují.
 *
 *  Bez parametru odpovídá „smí tenhle člověk vůbec stornovat" (branka API, skripty
 *  na stránce); s řádkem prodeje navíc ověří pobočku (tlačítko u řádku, server). */
function crmCanCancelPosSale(?array $sale = null): bool {
    if (empty($_SESSION['user_id']) && empty($_SESSION['tech_id'])) { return false; }
    if (function_exists('crmIsAccountant') && crmIsAccountant()) { return false; }
    if (hasPermission('admin_access') || getCurrentStaffRole() === 'boss') { return true; }
    if (getCurrentStaffRole() !== 'manager') { return false; }
    if ($sale === null) { return true; }
    $saleBranch = (int)($sale['branch_id'] ?? 0);
    return $saleBranch > 0 && $saleBranch === (int)getCurrentStaffBranchId();
}

/** MAZÁNÍ zakázek jen admin a Boss — je to nevratné. Ostatní zaměstnanci zakázky
 *  jen upravují (opravují chyby), smazání je vyhrazené vedení. Rozhodnutí majitele
 *  18.7.2026. */
function crmCanDeleteOrders(): bool {
    return hasPermission('admin_access') || getCurrentStaffRole() === 'boss';
}

/** Posledních 9 číslic telefonu (bez předvolby) — klíč pro hledání duplicitních klientů. */
function crmPhoneKey(string $phone): string {
    $d = preg_replace('/\D+/', '', $phone) ?? '';
    $k = strlen($d) >= 9 ? substr($d, -9) : '';
    // výplňová čísla (000000000, 111111111, 123456789…) nejsou skutečný telefon
    if ($k === '' || preg_match('/^(\d)\1+$/', $k) || str_starts_with($k, '0000') || $k === '123456789') { return ''; }
    return $k;
}

/** Klienti se stejným telefonem (posledních 9 číslic) nebo e-mailem — kandidáti na sloučení. */
function crmFindDuplicateCustomers(string $phone, string $email = '', int $excludeId = 0, int $limit = 5): array {
    global $pdo;
    $key = crmPhoneKey($phone);
    $email = strtolower(trim($email));
    if ($key === '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { return []; }
    $conds = []; $params = [];
    if ($key !== '') { $conds[] = "RIGHT(REGEXP_REPLACE(COALESCE(c.phone,''), '[^0-9]', ''), 9) = ?"; $params[] = $key; }
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) { $conds[] = "LOWER(TRIM(c.email)) = ?"; $params[] = $email; }
    $params[] = $excludeId;
    try {
        $st = $pdo->prepare("SELECT c.id, c.first_name, c.last_name, c.company, c.phone, c.email,
                (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) AS orders_count
            FROM customers c WHERE (" . implode(' OR ', $conds) . ") AND c.id <> ? ORDER BY orders_count DESC, c.id ASC LIMIT " . (int)$limit);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { error_log('crmFindDuplicateCustomers: ' . $e->getMessage()); return []; }
}

/**
 * SLOUČENÍ KLIENTŮ (v3.93.0): vše z $dropId převede na $keepId a $dropId smaže.
 *  - zakázky, reklamace, faktury, účtenky, bankovní účty → na ponechaného klienta
 *  - u faktur slučovaného se PŘED převodem zmrazí odběratel (cust_*_override), aby se
 *    vystavený doklad nezměnil (tisk bere odběratele z karty klienta, když override chybí)
 *  - věrnostní body se sečtou, prázdné údaje ponechaného se doplní ze slučovaného
 * Smí jen admin a Boss. Vrací ['ok'=>bool, 'error'=>string, 'moved'=>[...]].
 */
function crmMergeCustomers(int $keepId, int $dropId): array {
    global $pdo;
    if ($keepId <= 0 || $dropId <= 0 || $keepId === $dropId) { return ['ok' => false, 'error' => 'Vyber dva různé klienty.']; }
    if ($pdo->inTransaction()) { return ['ok' => false, 'error' => 'Nelze uvnitř jiné transakce.']; }
    $moved = [];
    try {
        $pdo->beginTransaction();
        $lk = $pdo->prepare("SELECT * FROM customers WHERE id IN (?, ?) ORDER BY id FOR UPDATE");
        $lk->execute([min($keepId, $dropId), max($keepId, $dropId)]);
        $rows = [];
        foreach ($lk->fetchAll(PDO::FETCH_ASSOC) as $r) { $rows[(int)$r['id']] = $r; }
        if (!isset($rows[$keepId], $rows[$dropId])) { $pdo->rollBack(); return ['ok' => false, 'error' => 'Klient už neexistuje (možná ho mezitím sloučil někdo jiný).']; }
        $keep = $rows[$keepId]; $drop = $rows[$dropId];
        $dropName = trim((string)$drop['company']) !== '' ? (string)$drop['company'] : trim($drop['first_name'] . ' ' . $drop['last_name']);

        // 1) zmrazit odběratele na fakturách slučovaného klienta
        $pdo->prepare("UPDATE invoices SET
                cust_name_override    = COALESCE(NULLIF(cust_name_override, ''), ?),
                cust_address_override = COALESCE(NULLIF(cust_address_override, ''), NULLIF(?, '')),
                cust_ico_override     = COALESCE(NULLIF(cust_ico_override, ''), NULLIF(?, '')),
                cust_dic_override     = COALESCE(NULLIF(cust_dic_override, ''), NULLIF(?, ''))
            WHERE customer_id = ?")
            ->execute([$dropName, (string)$drop['address'], (string)$drop['ico'], (string)$drop['dic'], $dropId]);

        // 2) převod vazeb
        foreach (['orders', 'complaints', 'invoices', 'pos_sales'] as $tb) {
            $u = $pdo->prepare("UPDATE $tb SET customer_id = ? WHERE customer_id = ?");
            $u->execute([$keepId, $dropId]);
            $moved[$tb] = $u->rowCount();
        }
        // bankovní účty: unikátní (customer_id, account) → duplicitní účet jen smazat
        try {
            $pdo->prepare("UPDATE IGNORE customer_bank_accounts SET customer_id = ? WHERE customer_id = ?")->execute([$keepId, $dropId]);
            $pdo->prepare("DELETE FROM customer_bank_accounts WHERE customer_id = ?")->execute([$dropId]);
        } catch (Throwable $e) { /* starší DB bez tabulky */ }

        // 3) doplnit prázdné údaje + sečíst body; karta zůstává ponechaného (jinak převzít)
        $fill = [];
        foreach (['phone', 'email', 'address', 'ico', 'dic', 'company', 'preferred_language'] as $f) {
            if (array_key_exists($f, $keep) && trim((string)$keep[$f]) === '' && trim((string)($drop[$f] ?? '')) !== '') { $fill[$f] = $drop[$f]; }
        }
        $points = (int)($keep['loyalty_points'] ?? 0) + (int)($drop['loyalty_points'] ?? 0);
        $takeCard = trim((string)($keep['card_token'] ?? '')) === '' && trim((string)($drop['card_token'] ?? '')) !== '';
        $pdo->prepare("DELETE FROM customers WHERE id = ?")->execute([$dropId]);   // nejdřív smazat (unikátní card_token)
        $set = ['loyalty_points = ?']; $vals = [$points];
        foreach ($fill as $f => $v) { $set[] = "$f = ?"; $vals[] = $v; }
        if ($takeCard) { $set[] = 'card_token = ?'; $vals[] = $drop['card_token']; $set[] = 'card_created_at = ?'; $vals[] = $drop['card_created_at']; }
        $vals[] = $keepId;
        $pdo->prepare("UPDATE customers SET " . implode(', ', $set) . " WHERE id = ?")->execute($vals);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('crmMergeCustomers: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Sloučení se nepovedlo (databázová chyba) — nic se nezměnilo.'];
    }
    $keepName = trim((string)$keep['company']) !== '' ? (string)$keep['company'] : trim($keep['first_name'] . ' ' . $keep['last_name']);
    try {
        crmAuditLog('customer.merge', [
            'entity_type' => 'customer', 'entity_id' => $keepId, 'entity_label' => $keepName,
            'summary' => 'Sloučen klient #' . $dropId . ' ' . $dropName . ' (' . (string)$drop['phone'] . ') do #' . $keepId . ' ' . $keepName
                . ' — zakázky ' . ($moved['orders'] ?? 0) . ', reklamace ' . ($moved['complaints'] ?? 0)
                . ', faktury ' . ($moved['invoices'] ?? 0) . ', účtenky ' . ($moved['pos_sales'] ?? 0),
        ]);
    } catch (Throwable $e) {}
    return ['ok' => true, 'error' => '', 'moved' => $moved];
}

/** Admin NEBO Boss — Boss má stejná práva jako administrátor (majitel 16.10.2026).
 *  Používat místo přímého `$_SESSION['role'] == 'admin'`, které Bosse obcházelo. */
function crmIsAdminLevel(): bool {
    return ($_SESSION['role'] ?? '') === 'admin' || getCurrentStaffRole() === 'boss' || hasPermission('admin_access');
}

/**
 * Kdo nahrál přílohu zakázky (v3.92.0): sloupce uploaded_by_tech / uploaded_by_user.
 * Při prvním přidání sloupců se u STARÝCH fotek z příjmu zakázky (nahrané do 3 min
 * od založení) doplní autor podle toho, kdo zakázku založil (created_by_name).
 */
function ensureOrderAttachmentUploader(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) { return; }
    $done = true;
    try {
        if ($pdo->query("SHOW COLUMNS FROM order_attachments LIKE 'uploaded_by_tech'")->fetch()) { return; }
        $pdo->exec("ALTER TABLE order_attachments ADD COLUMN uploaded_by_tech INT NULL DEFAULT NULL, ADD COLUMN uploaded_by_user INT NULL DEFAULT NULL");
        $pdo->exec("UPDATE order_attachments a
            JOIN orders o ON o.id = a.order_id
            JOIN technicians t ON t.name = o.created_by_name
            SET a.uploaded_by_tech = t.id
            WHERE a.uploaded_by_tech IS NULL AND a.uploaded_by_user IS NULL
              AND o.created_by_name IS NOT NULL AND o.created_by_name <> ''
              AND a.created_at BETWEEN o.created_at - INTERVAL 1 MINUTE AND o.created_at + INTERVAL 3 MINUTE
              AND (SELECT COUNT(*) FROM technicians t2 WHERE t2.name = o.created_by_name) = 1");
    } catch (Throwable $e) { error_log('ensureOrderAttachmentUploader: ' . $e->getMessage()); }
}

/** [uploaded_by_tech, uploaded_by_user] pro právě přihlášeného (do INSERTu přílohy). */
function crmAttachmentUploader(): array {
    ensureOrderAttachmentUploader();
    $tech = (int)($_SESSION['tech_id'] ?? 0);
    $user = ($_SESSION['role'] ?? '') === 'admin' && is_numeric($_SESSION['user_id'] ?? null) ? (int)$_SESSION['user_id'] : 0;
    return [$tech > 0 ? $tech : null, $tech > 0 ? null : ($user > 0 ? $user : null)];
}

/** Smí přihlášený smazat tuto přílohu? Vlastní fotky každý, cizí jen admin a Boss. */
function crmCanDeleteAttachment(array $att): bool {
    if (crmIsAdminLevel()) { return true; }
    $tech = (int)($_SESSION['tech_id'] ?? 0);
    return $tech > 0 && (int)($att['uploaded_by_tech'] ?? 0) === $tech;
}

/**
 * Blokace odemykání kasy — PER ÚČET (jen konkrétní osoba), ne per session/kasa:
 * po 10 špatných heslech se na 15 minut zablokuje daný účet (odemčení i login),
 * ostatní zaměstnanci se ke kase normálně dostanou. Stav v system_settings.
 * Klíč účtu: 'u<id>' (users) / 't<id>' (technicians).
 */
function crmPosUnlockBlockRemaining(string $accountKey): int {
    $raw = (string)get_setting('pos_unlock_block_' . $accountKey, '');
    if ($raw === '') return 0;
    $d = json_decode($raw, true);
    $until = is_array($d) ? (int)($d['until'] ?? 0) : 0;
    return $until > time() ? $until - time() : 0;
}

/** Zapíše špatný pokus; vrací [počet_pokusů, sekund_blokace (0 = zatím neblokováno)].
 *  Počítadlo starší 30 minut se resetuje — dávno zapomenuté překlepy se nesčítají. */
function crmPosUnlockRegisterFail(string $accountKey, int $limit = 10, int $blockSeconds = 900): array {
    $raw = (string)get_setting('pos_unlock_block_' . $accountKey, '');
    $d = json_decode($raw, true);
    $fails = (is_array($d) && (time() - (int)($d['ts'] ?? 0)) < 1800) ? (int)($d['fails'] ?? 0) : 0;
    $fails++;
    $until = $fails >= $limit ? time() + $blockSeconds : 0;
    set_setting('pos_unlock_block_' . $accountKey, json_encode(['fails' => $fails, 'ts' => time(), 'until' => $until]));
    return [$fails, $until > 0 ? $blockSeconds : 0];
}

function crmPosUnlockClearFails(string $accountKey): void {
    set_setting('pos_unlock_block_' . $accountKey, '');
}

/**
 * Další volné číslo v číselné řadě faktur (prefix + 4 číslice).
 *
 * POZOR: číslo se odvozuje z NEJVYŠŠÍHO už použitého čísla v řadě, NE z počtu
 * faktur. Původní COUNT(*)+1 přidělil po smazání (nebo stornu) jediné faktury
 * číslo, které v řadě už existovalo → UNIQUE invoice_number → „Duplicate entry"
 * a spadlé uložení celé zakázky.
 *
 * $lockRow zůstává kvůli stávajícím voláním, ale NEPOUŽÍVÁ se: FOR UPDATE nad
 * LIKE 'prefix%' je zámek celého ROZSAHU, takže by na zbytek transakce zamkl
 * všechny letošní faktury. Souběh dvou kas řeší GET_LOCK u volajícího, UNIQUE
 * na invoice_number a opakování při kolizi.
 */
/**
 * Prefix číselné řady dokladů s AUTOMATICKÝM přechodem na nový rok (v4.1.1).
 * V Nastavení je uložená konkrétní hodnota ('2026', '92026', 'ODD2026'), takže by se
 * 1. 1. 2027 dál číslovalo 2026xxxx. Rok uvnitř prefixu se proto vždy nahradí
 * aktuálním — prefix bez roku (např. 'FV') se nechá, jak je.
 */
function afxInvoiceSeriesPrefix(string $settingKey, string $default): string {
    $p = trim((string)get_setting($settingKey, $default));
    if ($p === '') { $p = $default; }
    return preg_replace('/20\d{2}/', date('Y'), $p, 1) ?? $p;
}

function afxNextInvoiceNumber(PDO $pdo, string $prefix, bool $lockRow = false, int $bump = 0): string {
    $seq = 0;
    try {
        // wildcardy v prefixu (kdyby si je někdo uložil v Nastavení) nesmí rozšířit LIKE
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
        $offset = mb_strlen($prefix) + 1;   // číselná část začíná hned za prefixem
        $sql = "SELECT COALESCE(MAX(CAST(SUBSTRING(invoice_number, " . (int)$offset . ") AS UNSIGNED)), 0)
                FROM invoices WHERE invoice_number LIKE ?";
        // FOR UPDATE se ZÁMĚRNĚ nepoužívá: zamklo by všechny letošní faktury na
        // zbytek transakce (LIKE 'prefix%' je rozsah, ne řádek) a blokovalo by
        // i nesouvisející zápisy. Souběh řeší GET_LOCK u volajícího + UNIQUE na
        // invoice_number + opakování.
        unset($lockRow);
        $st = $pdo->prepare($sql);
        $st->execute([$like]);
        $seq = (int)$st->fetchColumn();
    } catch (Throwable $e) {
        // Tiché spadnutí na 0001 by vyrobilo DUPLICITNÍ číslo faktury — a to je horší
        // než chyba, protože se pozná až účetní. Radši ať volající operaci neprovede.
        error_log('afxNextInvoiceNumber: ' . $e->getMessage());
        throw new RuntimeException('Číslo faktury se nepodařilo přidělit — zkus to prosím znovu.');
    }
    // $bump: uvnitř transakce (kasa) čte každé opakování TENTÝŽ snapshot (REPEATABLE
    // READ) → po kolizi by pořád vracelo stejné číslo. Volající posune o číslo pokusu.
    return $prefix . str_pad((string)($seq + 1 + max(0, $bump)), 4, '0', STR_PAD_LEFT);
}

/* ── DVĚ FAKTURAČNÍ IDENTITY (v3.50.0): 'sro' = AppleFix s.r.o. (acc_*),
   'ico' = OSVČ majitele (ico_supplier_*). Kasa nabízí „Faktura s.r.o." a
   „Faktura IČO"; doklad si výstavce nese ve sloupci invoices.supplier. ── */

/** pos_sales.payment_method je ENUM — bez rozšíření by 'invoice_ico' spadl. */
function afxEnsurePosPaymentEnum(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM pos_sales LIKE 'payment_method'")->fetch(PDO::FETCH_ASSOC);
        if ($col && stripos((string)$col['Type'], 'invoice_ico') === false) {
            $pdo->exec("ALTER TABLE pos_sales MODIFY payment_method ENUM('cash','card','invoice','invoice_ico') NOT NULL DEFAULT 'cash'");
        }
    } catch (Throwable $e) { error_log('afxEnsurePosPaymentEnum: ' . $e->getMessage()); }
}

/** invoices.supplier: kdo doklad vystavil ('sro' výchozí | 'ico'). */
function afxEnsureInvoiceSupplierColumn(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    // DDL uvnitř transakce = implicitní COMMIT (rollback pak nic nevrátí).
    // Volající si ensure pouští před transakcí; tenhle guard je pojistka.
    if ($pdo->inTransaction()) { return; }
    $done = true;
    try { $pdo->exec("ALTER TABLE invoices ADD COLUMN supplier VARCHAR(8) NOT NULL DEFAULT 'sro'"); }
    catch (Throwable $e) { /* už existuje */ }
}

/**
 * Faktura BEZ klienta v CRM (v3.59.0) — jednorázový odběratel se vyplní přímo
 * na kase a uloží se do cust_*_override sloupců, které tu už byly pro „fakturuj
 * na jiného odběratele". Aby doklad nemusel mít kartu klienta, povolí se
 * customer_id NULL (cizí klíč NULL připouští) a přibude e-mail pro odeslání.
 * POZOR: DDL nikdy uvnitř transakce (implicitní commit) — proto guard.
 */
function afxEnsureInvoiceAdhocBuyer(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    if ($pdo->inTransaction()) { return; }   // ať se dokončí transakce, ensure doběhne příště
    $done = true;
    try { $pdo->exec("ALTER TABLE invoices ADD COLUMN cust_email_override VARCHAR(190) NULL"); }
    catch (Throwable $e) { /* už existuje */ }
    try {
        $col = $pdo->query("SHOW COLUMNS FROM invoices LIKE 'customer_id'")->fetch(PDO::FETCH_ASSOC);
        if ($col && strtoupper((string)$col['Null']) === 'NO') {
            $pdo->exec("ALTER TABLE invoices MODIFY customer_id INT(11) NULL");
        }
    } catch (Throwable $e) { error_log('afxEnsureInvoiceAdhocBuyer: ' . $e->getMessage()); }
}

/**
 * POBOČKA FAKTURY (v3.70.0). Manažer je pobočková role — bez tohohle sloupce by
 * v Účetnictví viděl i doklady druhé prodejny. Sloupec se doplní za běhu a
 * JEDNOU se dopočítá ze zakázky nebo z prodeje na kase, ke kterému faktura patří.
 */
function afxEnsureInvoiceBranch(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) { return; }
    if ($pdo->inTransaction()) { return; }   // DDL v transakci = implicitní COMMIT
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM invoices LIKE 'branch_id'")->fetch()) {
            $pdo->exec("ALTER TABLE invoices ADD COLUMN branch_id INT NULL DEFAULT NULL, ADD KEY idx_invoices_branch (branch_id)");
        }
    } catch (Throwable $e) { error_log('afxEnsureInvoiceBranch: ' . $e->getMessage()); return; }
    // jednorázový dopočet u dokladů, které vznikly před touto verzí
    if ((string)get_setting('invoices_branch_backfilled', '') === '1') { return; }
    try {
        $pdo->exec("UPDATE invoices i JOIN orders o ON o.id = i.order_id
                    SET i.branch_id = o.branch_id
                    WHERE i.branch_id IS NULL AND o.branch_id IS NOT NULL");
        $pdo->exec("UPDATE invoices i JOIN pos_sales s ON s.invoice_id = i.id
                    SET i.branch_id = s.branch_id
                    WHERE i.branch_id IS NULL AND s.branch_id IS NOT NULL");
        set_setting('invoices_branch_backfilled', '1');
    } catch (Throwable $e) { error_log('afxEnsureInvoiceBranch/backfill: ' . $e->getMessage()); }
}

/** Pobočka, na kterou se přihlášený smí u faktur dívat: 0 = bez omezení.
 *  Účetnictví se vede za firmu, takže admin, Boss i účetní vidí obě prodejny;
 *  POBOČKOVÝ MANAŽER jen svou (jediné pravidlo viditelnosti, isBranchGlobalViewer). */
function crmInvoiceBranchScope(): int {
    if (isBranchGlobalViewer()) { return 0; }
    if (function_exists('crmIsAccountant') && crmIsAccountant()) { return 0; }
    return (int)getCurrentStaffBranchId();
}

/** Doplněk do WHERE pro výpis faktur (prázdný, když se nemá omezovat). */
function crmInvoiceBranchSql(string $col = 'i.branch_id'): string {
    $b = crmInvoiceBranchScope();
    return $b > 0 ? ' AND ' . $col . ' = ' . $b : '';
}

/** Smí přihlášený vidět KONKRÉTNÍ doklad? (řádková obdoba crmInvoiceBranchSql) */
function crmCanSeeInvoiceBranch($branchId): bool {
    $scope = crmInvoiceBranchScope();
    return $scope <= 0 || (int)$branchId === $scope;
}

/** Pobočka pro NOVOU fakturu: podle zakázky, jinak podle přihlášeného. */
function crmInvoiceBranchForNew($orderId = null): ?int {
    global $pdo;
    $orderId = (int)$orderId;
    if ($orderId > 0) {
        try {
            $st = $pdo->prepare("SELECT branch_id FROM orders WHERE id = ?");
            $st->execute([$orderId]);
            $b = (int)$st->fetchColumn();
            if ($b > 0) { return $b; }
        } catch (Throwable $e) { /* fallback níž */ }
    }
    $own = (int)getCurrentStaffBranchId();
    return $own > 0 ? $own : null;
}

/**
 * Evidence odeslání faktury e-mailem: kdy a kam odešla naposledy.
 * Bez toho nikdo nepozná, jestli klient fakturu dostal — a odesílalo by se
 * podruhé „pro jistotu". Idempotentní runtime pojistka (migrace 053).
 */
function afxEnsureInvoiceEmailColumns(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) { return; }
    if ($pdo->inTransaction()) { return; }   // DDL v transakci = implicitní COMMIT
    $done = true;
    foreach (['emailed_at' => 'emailed_at DATETIME NULL DEFAULT NULL',
              'emailed_to' => 'emailed_to VARCHAR(190) NULL DEFAULT NULL'] as $name => $ddl) {
        try {
            if (!$pdo->query("SHOW COLUMNS FROM invoices LIKE " . $pdo->quote($name))->fetch()) {
                $pdo->exec("ALTER TABLE invoices ADD COLUMN " . $ddl);
            }
        } catch (Throwable $e) { error_log('afxEnsureInvoiceEmailColumns: ' . $e->getMessage()); }
    }
}

/**
 * Očištění ručně zadaného odběratele faktury (kasa i jinde).
 * Vrací ['name','address','ico','dic','email','error'] — chybová hláška je
 * neprázdná, když vstup nedává smysl; volající prodej odmítne.
 */
function afxInvoiceBuyerSanitize($raw): array {
    $b = is_array($raw) ? $raw : [];
    // pole/objekt v poli by po (string) přetypování skončil jako odběratel „Array"
    $str = static fn($k, $max) => is_scalar($b[$k] ?? null) ? trim(mb_substr((string)$b[$k], 0, $max)) : '';
    $out = [
        'name'    => $str('name', 190),
        'address' => $str('address', 400),
        'ico'     => $str('ico', 20),
        'dic'     => $str('dic', 20),
        'email'   => $str('email', 190),
        'error'   => '',
    ];
    if ($out['name'] === '') { return $out; }                       // prázdný = odběratel se nevyplňuje
    if (mb_strlen($out['name']) < 2) { $out['error'] = 'Název odběratele je příliš krátký.'; return $out; }
    if ($out['ico'] !== '') {
        $ico = preg_replace('/\D+/', '', $out['ico']) ?? '';
        if (strlen($ico) !== 8) { $out['error'] = 'IČO musí mít přesně 8 číslic (nebo ho nech prázdné).'; return $out; }
        $out['ico'] = $ico;
    }
    if ($out['dic'] !== '') {
        $out['dic'] = strtoupper(preg_replace('/\s+/', '', $out['dic']) ?? '');
        if (!preg_match('/^[A-Z]{2}[0-9A-Z]{8,12}$/', $out['dic'])) {
            $out['error'] = 'DIČ má mít tvar CZ12345678 (nebo ho nech prázdné).'; return $out;
        }
    }
    if ($out['email'] !== '' && !filter_var($out['email'], FILTER_VALIDATE_EMAIL)) {
        $out['error'] = 'E-mail odběratele nemá platný tvar.'; return $out;
    }
    return $out;
}

/** Druhá fakturační identita (OSVČ) z nastavení + příznak připravenosti. */
function afxIcoSupplier(): array {
    $s = [
        'enabled' => get_setting('ico_supplier_enabled', '0') == '1',
        'name' => trim((string)get_setting('ico_supplier_name', '')),
        'ico' => trim((string)get_setting('ico_supplier_ico', '')),
        'dic' => trim((string)get_setting('ico_supplier_dic', '')),
        'address' => trim((string)get_setting('ico_supplier_address', '')),
        'bank_account' => trim((string)get_setting('ico_supplier_bank_account', '')),
        'is_vat' => get_setting('ico_supplier_is_vat', '0') == '1',
        'prefix' => afxInvoiceSeriesPrefix('ico_supplier_invoice_prefix', '9' . date('Y')),
    ];
    $s['ready'] = $s['enabled'] && $s['name'] !== '' && $s['ico'] !== '';
    return $s;
}

/**
 * Faktura z prodeje na kase — INSERT do stávajících invoices/invoice_items.
 * Volat UVNITŘ běžící transakce checkoutu (proto ne InvoiceManager: ten si otevírá
 * vlastní transakci a má admin-only gate, prodávat smí i ne-admin).
 * Ceny kasy jsou koncové s DPH; konvence faktur = položky BEZ DPH:
 *   běžné zboží (díly) u plátce → cena/(1+sazba), vat_rate = sazba
 *   použité zboží §90 → cena beze změny, vat_rate 0 + povinná věta v poznámce
 * $items: [['name','qty','unit_price','used']]. Vrací id faktury.
 * $buyer = jednorázový odběratel vyplněný ručně (name/address/ico/dic/email);
 * uloží se do cust_*_override a MÁ PŘEDNOST před kartou klienta. Bez klienta
 * i bez odběratele fakturu vystavit nelze — doklad musí vědět, komu patří.
 */
function crmPosCreateInvoice(PDO $pdo, int $customerId, string $saleNumber, array $items, float $total, ?int $orderId = null, string $supplier = 'sro', array $buyer = []): int {
    afxEnsureInvoiceSupplierColumn();
    $bName  = trim((string)($buyer['name'] ?? ''));
    if ($customerId <= 0 && $bName === '') {
        throw new Exception('Faktura nemá odběratele — vyber zákazníka, nebo vyplň jednorázového odběratele.');
    }
    // DPH stav podle VÝSTAVCE dokladu — s.r.o. a OSVČ mohou mít jiný režim
    $isVat = $supplier === 'ico'
        ? get_setting('ico_supplier_is_vat', '0') == '1'
        : get_setting('acc_is_vat_payer', '0') == '1';
    $vatRate = (float)get_setting('acc_vat_rate', '21');
    $hasUsed = false;
    $stdBase = 0.0;    // základ DPH (ceny bez DPH po zaokrouhlení na 2 des.)
    $zeroBase = 0.0;   // §90 + neplátce (sazba 0)
    $rows = [];
    foreach ($items as $it) {
        $qty = (int)$it['qty'];
        $price = round((float)$it['unit_price'], 2);
        if (!empty($it['used'])) {
            $hasUsed = true;
            $zeroBase += $price * $qty;
            $rows[] = [(string)$it['name'], $qty, $price, 0.0];
        } elseif ($isVat) {
            $ex = round($price / (1 + $vatRate / 100), 2);
            $stdBase += $ex * $qty;
            $rows[] = [(string)$it['name'], $qty, $ex, $vatRate];
        } else {
            $zeroBase += $price * $qty;
            $rows[] = [(string)$it['name'], $qty, $price, 0.0];
        }
    }
    // total_amount a vat_amount POČÍTAT ze zaokrouhlených položek stejně, jako je
    // počítá tisk faktury (print_invoice rekapituluje z invoice_items) — jinak by
    // na jednom daňovém dokladu byla tři různá čísla. Případný halířový rozdíl
    // proti kase je daň za konvenci „položky faktury bez DPH".
    $vatAmount = $isVat ? round($stdBase * $vatRate / 100, 2) : 0.0;
    $total = round($stdBase + $vatAmount + $zeroBase, 2);

    $notes = 'Vystaveno z kasy, prodejní doklad ' . $saleNumber . '.';
    if ($hasUsed && $isVat) {
        $notes .= ' Zvláštní režim – použité zboží dle § 90 zákona č. 235/2004 Sb., o DPH.';
    }

    // vlastní číselná řada OSVČ (výchozí 9RRRR…) — číslice VS se s řadou s.r.o. nepotkají
    $prefix = $supplier === 'ico'
        ? afxInvoiceSeriesPrefix('ico_supplier_invoice_prefix', '9' . date('Y'))
        : afxInvoiceSeriesPrefix('acc_invoice_prefix', date('Y'));
    $currency = get_setting('currency', 'Kč');
    // ručně zadaný odběratel jde do overridů (tisk/e-mail/účetní sestavy je už umí)
    static $hasEmailCol = null;
    if ($hasEmailCol === null) {
        try { $hasEmailCol = (bool)$pdo->query("SHOW COLUMNS FROM invoices LIKE 'cust_email_override'")->fetch(); }
        catch (Throwable $e) { $hasEmailCol = false; }
    }
    // POZOR: prodej běží v transakci, takže afxEnsureInvoiceBranch() se tu přeskočí
    // (DDL v transakci = implicitní COMMIT). Sloupec se proto do INSERTu přidá jen
    // tehdy, když v databázi opravdu je — jinak by prodej na kase spadl.
    static $hasBranchCol = null;
    if ($hasBranchCol === null) {
        try { $hasBranchCol = (bool)$pdo->query("SHOW COLUMNS FROM invoices LIKE 'branch_id'")->fetch(); }
        catch (Throwable $e) { $hasBranchCol = false; }
    }
    $ovCols = $bName !== ''
        ? ', cust_name_override, cust_address_override, cust_ico_override, cust_dic_override' . ($hasEmailCol ? ', cust_email_override' : '')
        : '';
    $ovVals = $bName !== '' ? ', ?, ?, ?, ?' . ($hasEmailCol ? ', ?' : '') : '';
    $ins = $pdo->prepare("INSERT INTO invoices
            (invoice_number, variable_symbol, customer_id, order_id, date_issue, date_tax, date_due,
             total_amount, vat_amount, is_vat_payer, status, payment_method, payment_date, currency, notes, supplier"
             . ($hasBranchCol ? ', branch_id' : '') . $ovCols . ")
        VALUES (?, ?, ?, ?, CURDATE(), CURDATE(), DATE_ADD(CURDATE(), INTERVAL 2 DAY),
                ?, ?, ?, 'issued', 'bank_transfer', NULL, ?, ?, ?" . ($hasBranchCol ? ', ?' : '') . $ovVals . ")");
    $invoiceId = 0;
    // Číslo z MAXIMA řady pod zámkem (stejný vzor jako pokladní doklady):
    // GET_LOCK proti souběhu dvou kas, UNIQUE klíč + opakování (s posunem o $try,
    // viz níže) jako pojistka, kdyby se zámek nepodařilo získat.
    $lockName = 'afx_invoice_number';
    $haveLock = false;
    try {
        $haveLock = (int)$pdo->query("SELECT GET_LOCK(" . $pdo->quote($lockName) . ", 5)")->fetchColumn() === 1;
    } catch (Throwable $e) { /* bez zámku to zvládne opakování níže */ }
    try {
        for ($try = 0; $try < 6; $try++) {
            // $try = posun po kolizi: prodej běží v transakci, takže opakovaný
            // SELECT MAX vrací pořád totéž číslo (snapshot) — bez posunu by všech
            // 6 pokusů spadlo na stejném duplicitním čísle a s nimi celý prodej.
            $number = afxNextInvoiceNumber($pdo, $prefix, true, $try);
            try {
                $par = [$number, preg_replace('/\D/', '', $number) ?: null, $customerId > 0 ? $customerId : null, $orderId,
                    round($total, 2), round($vatAmount, 2), $isVat ? 1 : 0, $currency, $notes, $supplier];
                if ($hasBranchCol) { $par[] = crmInvoiceBranchForNew($orderId); }
                if ($bName !== '') {
                    // POZOR: prázdné pole ukládat jako NULL, ne ''. Tisk i export
                    // vyhodnocují `override ?: karta klienta` — prázdný řetězec je
                    // falsy, takže by se na doklad propašovalo IČO/adresa klienta.
                    $nn = static fn($v) => ($v = trim((string)$v)) !== '' ? $v : null;
                    array_push($par, $bName, $nn($buyer['address'] ?? ''), $nn($buyer['ico'] ?? ''), $nn($buyer['dic'] ?? ''));
                    if ($hasEmailCol) { $par[] = $nn($buyer['email'] ?? ''); }
                }
                $ins->execute($par);
                $invoiceId = (int)$pdo->lastInsertId();
                break;
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 1062) { throw $e; }   // jiná chyba než duplicitní číslo
            }
        }
    } finally {
        if ($haveLock) { try { $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($lockName) . ")"); } catch (Throwable $e) {} }
    }
    if ($invoiceId <= 0) { throw new Exception('Nepodařilo se přidělit číslo faktury.'); }

    $ii = $pdo->prepare("INSERT INTO invoice_items (invoice_id, item_name, quantity, unit, price, vat_rate) VALUES (?, ?, ?, 'ks', ?, ?)");
    foreach ($rows as $r) { $ii->execute([$invoiceId, $r[0], $r[1], $r[2], $r[3]]); }
    return $invoiceId;
}

/** Číslo prodejního dokladu KP<rr><5 číslic> — vezmi nejvyšší existující + 1.
 *  $bump = číslo pokusu při kolizi: POZOR, SELECT uvnitř transakce čte pod
 *  REPEATABLE READ pořád stejný snapshot, takže samotné opakování by vracelo
 *  IDENTICKÉ číslo donekonečna — jiné číslo zajistí právě +$bump. */
function generatePosSaleNumber(PDO $pdo, int $bump = 0): string {
    $prefix = 'KP' . date('y');
    try {
        $last = $pdo->query("SELECT sale_number FROM pos_sales WHERE sale_number LIKE '" . $prefix . "%' ORDER BY sale_number DESC LIMIT 1")->fetchColumn();
        if ($last && preg_match('/^' . $prefix . '(\d+)$/', (string)$last, $m)) {
            $num = (int)$m[1] + 1 + $bump;
            return $prefix . str_pad((string)$num, max(5, strlen($m[1])), '0', STR_PAD_LEFT);
        }
    } catch (Throwable $e) {}
    return $prefix . str_pad((string)(1 + $bump), 5, '0', STR_PAD_LEFT);
}

function crmOrderPosAmount(array $order): float {
    $final = (float)($order['final_cost'] ?? 0);
    if ($final > 0) { return round($final, 2); }
    return round((float)($order['estimated_cost'] ?? 0), 2);
}

/** Kolik už bylo na zakázku zaplaceno přes Pokladnu (platba předem / dřívější doklady). */
function crmOrderPosPaidTotal(int $orderId): float {
    global $pdo;
    if ($orderId <= 0 || !isset($pdo)) { return 0.0; }
    try {
        $st = $pdo->prepare("SELECT COALESCE(SUM(pi.unit_price * pi.quantity), 0) FROM pos_sale_items pi
            JOIN pos_sales ps ON ps.id = pi.sale_id
            WHERE pi.item_type = 'order' AND pi.item_id = ? AND ps.status = 'completed'");
        $st->execute([$orderId]);
        return round((float)$st->fetchColumn(), 2);
    } catch (Throwable $e) { error_log('crmOrderPosPaidTotal: ' . $e->getMessage()); return 0.0; }
}

/** Je zakázka ve stavu, kdy se platí „předem" (ještě není hotová / k vyzvednutí)? */
function crmOrderIsPrepayStage(string $status): bool {
    return !isOrderStatusIn($status, 'completed') && !isOrderStatusIn($status, 'uncollected')
        && !isOrderStatusIn($status, 'collected') && !isOrderStatusIn($status, 'cancelled');
}

function crmOrderPosItemName(array $order): string {
    $device = trim(preg_replace('/\s+/u', ' ', trim((string)($order['device_brand'] ?? '') . ' ' . (string)($order['device_model'] ?? ''))));
    $code = orderDisplayCode($order);
    return 'Servisní oprava ' . $code . ($device !== '' ? ' — ' . $device : '');
}

function crmOrderPosSale(int $orderId, ?string $paymentMethod = null): ?array {
    global $pdo;
    if ($orderId <= 0 || !isset($pdo)) { return null; }
    ensurePosTables();
    try {
        $wherePayment = in_array($paymentMethod, ['cash', 'card', 'invoice'], true) ? ' AND payment_method = ?' : '';
        // jeden doklad může hradit víc zakázek (v3.91.0): pos_sales.order_id nese jen
        // první z nich, ostatní jsou v položkách (item_type = 'order')
        $st = $pdo->prepare("SELECT s.id, s.sale_number, s.payment_method FROM pos_sales s
            WHERE s.status = 'completed'
              AND (s.order_id = ? OR EXISTS (SELECT 1 FROM pos_sale_items i
                    WHERE i.sale_id = s.id AND i.item_type = 'order' AND i.item_id = ?))" . str_replace('payment_method', 's.payment_method', $wherePayment) . "
            ORDER BY s.id DESC LIMIT 1");
        $params = [$orderId, $orderId];
        if ($wherePayment !== '') { $params[] = $paymentMethod; }
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        error_log('crmOrderPosSale: ' . $e->getMessage());
        return null;
    }
}

/** Všechny zakázky hrazené dokladem kasy (pos_sales.order_id + položky typu 'order'). */
function crmPosSaleOrderIds(int $saleId): array {
    global $pdo;
    if ($saleId <= 0 || !isset($pdo)) { return []; }
    $ids = [];
    try {
        $st = $pdo->prepare("SELECT order_id FROM pos_sales WHERE id = ? AND order_id IS NOT NULL
            UNION SELECT item_id FROM pos_sale_items WHERE sale_id = ? AND item_type = 'order' AND item_id > 0");
        $st->execute([$saleId, $saleId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { if ((int)$id > 0) { $ids[(int)$id] = true; } }
    } catch (Throwable $e) { error_log('crmPosSaleOrderIds: ' . $e->getMessage()); }
    return array_keys($ids);
}

function crmOrderPosReceiptSale(int $orderId): ?array {
    return crmOrderPosSale($orderId, 'cash');
}

/** $orderItemId = řádek order_items, který už na zakázce je (add_order_item) — uloží se do
 *  požadavku, aby příjem z nákupu nepřidal díl na zakázku podruhé (oprava v4.0.0). */
function queueProcurementRequestFromOrder(int $orderId, int $inventoryId, int $quantity, string $notes = '', ?int $orderItemId = null): bool {
    global $pdo;

    if ($orderId <= 0 || $inventoryId <= 0 || $quantity <= 0) {
        return false;
    }

    ensureProcurementSchema();

    $stmt = $pdo->prepare("SELECT i.id, i.part_name, i.sku, i.source_supplier, i.source_url FROM inventory i WHERE i.id = ? LIMIT 1");
    $stmt->execute([$inventoryId]);
    $inventory = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$inventory) {
        return false;
    }

    $supplierKey = trim((string)($inventory['source_supplier'] ?? ''));
    if ($supplierKey === '') {
        $supplierKey = supplierKeyFromUrl((string)($inventory['source_url'] ?? ''));
    }
    if ($supplierKey === '') {
        $catalogUrl = trim((string)get_setting('inventory_catalog_url', ''));
        $supplierKey = supplierKeyFromUrl($catalogUrl);
    }
    if ($supplierKey === '') {
        $suppliers = array_keys(getSupplierCatalogs());
        $supplierKey = $suppliers[0] ?? '';
    }
    if ($supplierKey === '') {
        return false;
    }

    $itemName = trim((string)($inventory['part_name'] ?? ''));
    if ($itemName === '') {
        return false;
    }

    $sku = trim((string)($inventory['sku'] ?? ''));
    $requestedBy = $_SESSION['user_id'] ?? ($_SESSION['tech_id'] ?? null);

    $stmt = $pdo->prepare("SELECT id, quantity, order_item_id FROM purchase_requests WHERE order_id = ? AND inventory_id = ? AND status = 'pending' LIMIT 1");
    $stmt->execute([$orderId, $inventoryId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        if ($orderItemId && empty($existing['order_item_id'])) {
            // Technik díl už objednal („Objednat díl"), teď se TENTÝŽ díl přidal na zakázku →
            // je to stejný kus: požadavek se jen připojí k řádku zakázky (jinak by příjem přidal
            // díl na zakázku podruhé a objednalo by se kusů navíc)
            $pdo->prepare("UPDATE purchase_requests SET order_item_id = ?, quantity = GREATEST(quantity, ?) WHERE id = ?")
                ->execute([$orderItemId, $quantity, $existing['id']]);
            return true;
        }
        $upd = $pdo->prepare("UPDATE purchase_requests SET quantity = quantity + ?, notes = CASE WHEN notes IS NULL OR notes = '' THEN ? ELSE notes END WHERE id = ?");
        $upd->execute([$quantity, $notes !== '' ? $notes : null, $existing['id']]);
        return true;
    }

    $stmt = $pdo->prepare("INSERT INTO purchase_requests (order_id, supplier_key, inventory_id, item_name, sku, quantity, priority, status, notes, requested_by, requested_by_key, order_item_id) VALUES (?, ?, ?, ?, ?, ?, 'this_week', 'pending', ?, ?, ?, ?)");
    $stmt->execute([
        $orderId,
        $supplierKey,
        $inventoryId,
        $itemName,
        $sku !== '' ? $sku : null,
        $quantity,
        $notes !== '' ? $notes : null,
        is_numeric($requestedBy) ? (int)$requestedBy : null,
        function_exists('crmStaffKey') ? crmStaffKey() : null,
        $orderItemId ?: null,
    ]);

    return true;
}

/**
 * Log System Error
 */
/** Chybový protokol CRM (Nastavení → Systém → Databáze). Tabulka od začátku chyběla —
 *  log_error() do ní zapisovala naslepo a vše tiše padalo do error_logu serveru,
 *  kam se nikdo nedívá. Migrace 055 ji zakládá pro čisté instalace, tahle pojistka
 *  za běhu. DDL se NIKDY nespouští uvnitř transakce (implicitní COMMIT by potvrdil
 *  půlku rozpracovaného zápisu) — v tom případě se založení odloží na další volání. (v4.1.2) */
function afxEnsureSystemErrorsTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    if ($pdo->inTransaction()) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS system_errors (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            error_type VARCHAR(50) NOT NULL DEFAULT 'system',
            message TEXT NOT NULL,
            details MEDIUMTEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_system_errors_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('afxEnsureSystemErrorsTable: ' . $e->getMessage()); }
}

/** Zápis chyby do protokolu CRM + vždy i do error_logu (ten přežije i chybějící tabulku
 *  a rollback transakce, ve které se log_error typicky volá z catch bloku). */
function log_error($message, $type = 'system', $details = '') {
    global $pdo;
    $detailsStr = is_string($details) ? $details : (string)json_encode($details, JSON_UNESCAPED_UNICODE);
    error_log('[' . $type . '] ' . $message . ($detailsStr !== '' ? ' | ' . $detailsStr : ''));
    if (!isset($pdo)) return;
    try {
        afxEnsureSystemErrorsTable();
        $stmt = $pdo->prepare("INSERT INTO system_errors (error_type, message, details) VALUES (?, ?, ?)");
        $stmt->execute([mb_substr((string)$type, 0, 50), mb_substr((string)$message, 0, 2000),
            $detailsStr !== '' ? mb_substr($detailsStr, 0, 20000) : null]);
    } catch (Throwable $e) {
        // tabulka ještě není (uvnitř transakce) nebo DB nejede — záznam je v error_logu výše
    }
}

function ensureTechnicianTelegramSchema(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;

    try {
        $hasUsername = !empty($pdo->query("SHOW COLUMNS FROM technicians LIKE 'telegram_username'")->fetchAll());
        if (!$hasUsername) {
            $pdo->exec("ALTER TABLE technicians ADD COLUMN telegram_username VARCHAR(64) DEFAULT NULL AFTER telegram_id");
        }
        try {
            $pdo->exec("CREATE INDEX idx_technicians_telegram_username ON technicians (telegram_username)");
        } catch (Exception $e) {
        }
    } catch (Exception $e) {
        error_log('ensureTechnicianTelegramSchema failed: ' . $e->getMessage());
    }
}

function parseTelegramContactInput($value): array {
    $raw = trim((string)$value);
    if ($raw === '') {
        return ['id' => null, 'username' => null, 'valid' => true, 'raw' => ''];
    }

    $compact = preg_replace('/\s+/u', '', $raw);
    if ($compact === null) $compact = $raw;

    if (preg_match('/^\+?\d+$/', $compact)) {
        return [
            'id' => ltrim($compact, '+'),
            'username' => null,
            'valid' => true,
            'raw' => $raw,
        ];
    }

    $username = ltrim($compact, '@');
    if (preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $username)) {
        return [
            'id' => null,
            'username' => strtolower($username),
            'valid' => true,
            'raw' => $raw,
        ];
    }

    return ['id' => null, 'username' => null, 'valid' => false, 'raw' => $raw];
}

function telegramContactDisplayValue($telegramId, $telegramUsername = null): string {
    $telegramId = trim((string)$telegramId);
    if ($telegramId !== '') return $telegramId;
    $telegramUsername = trim((string)$telegramUsername);
    if ($telegramUsername !== '') return '@' . ltrim($telegramUsername, '@');
    return '';
}

function runGitCommand(string $repoRoot, string $command, ?int &$exitCode = null): string {
    // exec() is frequently disabled on shared hosting via disable_functions.
    if (!function_exists('exec')) {
        $exitCode = 127;
        return 'exec() is disabled on this server (cannot run git)';
    }
    // Bypass git's "dubious ownership" refusal (exit 128) when the repo is owned by a
    // different user than the PHP/web process. safe.directory=* covers git 2.36+; the explicit
    // path also covers git 2.35.2 (where "*" is not yet honored). Per-invocation only — never persisted.
    $cmd = 'git -c ' . escapeshellarg('safe.directory=*')
         . ' -c ' . escapeshellarg('safe.directory=' . $repoRoot)
         . ' -C ' . escapeshellarg($repoRoot) . ' ' . $command . ' 2>&1';
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    $exitCode = $code;
    return trim(implode("\n", $output));
}

/**
 * GitHub access token for private-repo fetch/pull.
 * Source order: .env GITHUB_TOKEN → system_settings 'github_token'. Never persisted to git config.
 */
function githubAccessToken(): string {
    $tok = trim((string)(getenv('GITHUB_TOKEN') ?: ''));
    if ($tok === '' && function_exists('get_setting') && !empty($GLOBALS['pdo'])) {
        $tok = trim((string)get_setting('github_token', ''));
    }
    return $tok;
}

/**
 * Activates token auth for the NEXT git fetch/pull by injecting an HTTP Authorization
 * header via GIT_CONFIG_* environment variables (git 2.31+). This keeps the token OUT of
 * the command line (argv / process listing) — unlike embedding it in the remote URL, which
 * is readable by other local users via `ps`/`/proc` on shared hosting. Pair with gitEndAuth().
 * Returns true if auth was activated (token present + HTTPS github remote).
 */
function gitBeginAuth(string $repoRoot, string $remoteName = 'origin'): bool {
    $tok = githubAccessToken();
    if ($tok === '') {
        return false;
    }
    $url = (string)(gitRemoteUrl($repoRoot, $remoteName) ?? '');
    if (!preg_match('~^https://github\.com/~i', $url)) {
        return false; // SSH / non-github remote → rely on normal credential resolution
    }
    putenv('GIT_CONFIG_COUNT=1');
    putenv('GIT_CONFIG_KEY_0=http.https://github.com/.extraHeader');
    putenv('GIT_CONFIG_VALUE_0=Authorization: Basic ' . base64_encode('x-access-token:' . $tok));
    return true;
}

function gitEndAuth(): void {
    putenv('GIT_CONFIG_COUNT');
    putenv('GIT_CONFIG_KEY_0');
    putenv('GIT_CONFIG_VALUE_0');
}

/** Strip any embedded HTTPS credentials before surfacing git output to UI/logs (defense in depth). */
function sanitizeGitText(string $text): string {
    return (string)preg_replace('~https://[^@/\s]+@~i', 'https://***@', $text);
}

function gitRemoteUrl(string $repoRoot, string $remoteName = 'origin'): ?string {
    $remoteName = trim($remoteName);
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $remoteName)) {
        $remoteName = 'origin';
    }

    $code = 0;
    $url = runGitCommand($repoRoot, 'config --get remote.' . $remoteName . '.url', $code);
    if ($code !== 0 || $url === '') {
        return null;
    }
    return trim($url);
}

function gitRemoteSlugFromUrl(?string $url): ?string {
    $url = trim((string)$url);
    if ($url === '') {
        return null;
    }
    if (preg_match('~github\.com[:/](.+?)(?:\.git)?$~', $url, $m)) {
        return trim($m[1]);
    }
    return null;
}

function gitRemoteSlug(string $repoRoot): ?string {
    return gitRemoteSlugFromUrl(gitRemoteUrl($repoRoot, 'origin'));
}

/** Vytáhne první (nejnovější) číslo verze z obsahu includes/changelog.php.
 *  Changelog je jediný zdroj pravdy — nové záznamy se přidávají nahoru. */
function crmVersionFromChangelogSource(string $src): string {
    // NEJVYŠŠÍ verze v souboru, ne první nalezená. Na CRM pracuje víc relací
    // naráz a každá si píše záznam s vlastním časem — když se časy prostřídají,
    // „první v souboru" a „první po seřazení podle času" jsou různé záznamy
    // a instalovaná verze se pak nikdy neshodne s nabízenou (26. 8. 2026).
    if ($src === '' || !preg_match_all("/'version'\s*=>\s*'(\d+\.\d+\.\d+)'/", $src, $m)) {
        return '';
    }
    $best = '';
    foreach ($m[1] as $v) {
        if ($best === '' || version_compare($v, $best, '>')) { $best = $v; }
    }
    return $best;
}

/** Lidská verze CRM (formát major.minor.patch).
 *  PRAVIDLO: velké číslo = zásadní přestavba, prostřední = nové funkce,
 *  poslední = opravy a drobnosti.
 *  Zdroj pravdy = NEJVYŠŠÍ číslo verze v includes/changelog.php. Ne první
 *  záznam: seznam se řadí podle data a času a na CRM pracuje víc relací
 *  naráz, takže kolega se zápisem na pozdější hodinu, ale nižším číslem,
 *  jinak „snížil" verzi celého CRM a nabídka aktualizace pak nešla odklikat
 *  (26. 8. 2026: nainstalováno 3.63.0, hlášeno 3.60.2).
 *  VERSION zůstává jen jako fallback, kdyby changelog nešel přečíst. */
function crmAppVersion(): string {
    static $v = null;
    if ($v !== null) return $v;
    // Stejné pravidlo musí platit i pro vzdálený changelog (crmVersionFromChangelogSource),
    // jinak se „nainstalovaná" a „dostupná" verze nikdy neshodnou.
    $cl = @include __DIR__ . '/changelog.php';
    $v = '';
    if (is_array($cl)) {
        // NEJVYŠŠÍ verze ze všech záznamů — ne první po seřazení podle času.
        // Seznam se řadí podle data a času kvůli čtení, jenže verze tím pádem
        // skákala podle toho, kdo si zápis napsal s pozdějším časem.
        foreach ($cl as $e) {
            $ev = (string)($e['version'] ?? '');
            if (preg_match('/^\d+\.\d+\.\d+\z/', $ev) && ($v === '' || version_compare($ev, $v, '>'))) {
                $v = $ev;
            }
        }
    }
    if ($v === '') {
        $v = crmVersionFromChangelogSource((string)@file_get_contents(__DIR__ . '/changelog.php'));
    }
    if ($v === '') {
        $v = trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION'));
    }
    if (!preg_match('/^\d+\.\d+\.\d+\z/', $v)) { $v = '1.0.0'; }
    return $v;
}

function getGitRepoInfo(string $repoRoot): array {
    $repoRoot = rtrim($repoRoot, '/');
    $remoteName = 'origin';
    $remoteUrl = gitRemoteUrl($repoRoot, $remoteName);

    $info = [
        'repo_root' => $repoRoot,
        'branch' => 'unknown',
        'local_commit' => '',
        'local_short' => '',
        'local_date' => '',
        'dirty' => false,
        'dirty_files' => '',
        'untracked_files' => '',
        'working_tree_files' => '',
        'remote_name' => $remoteName,
        'remote_url' => $remoteUrl,
        'remote_commit' => '',
        'remote_short' => '',
        'remote_date' => '',
        'ahead_by' => null,
        'behind_by' => null,
        'update_available' => null,
        'changelog' => [],
        'remote_slug' => gitRemoteSlugFromUrl($remoteUrl),
        'token_present' => githubAccessToken() !== '',
        'error' => null,
        'error_detail' => null,
    ];

    if (!function_exists('exec')) {
        $info['error'] = 'exec() is disabled on this server';
        $info['error_detail'] = 'PHP exec() is blocked (disable_functions). Git-based self-update cannot run on this host.';
        return $info;
    }

    if (!is_dir($repoRoot . '/.git')) {
        $info['error'] = 'Repository not found';
        $info['error_detail'] = 'No .git directory at ' . $repoRoot . ' — the code was likely deployed without git (FTP/zip). Self-update needs a git clone.';
        return $info;
    }

    $code = 0;
    $branch = runGitCommand($repoRoot, 'rev-parse --abbrev-ref HEAD', $code);
    if ($code === 0 && $branch !== '') {
        $info['branch'] = $branch;
    }

    $head = runGitCommand($repoRoot, 'rev-parse HEAD', $code);
    if ($code === 0 && $head !== '') {
        $info['local_commit'] = $head;
        $info['local_short'] = substr($head, 0, 7);
    } else {
        // Local rev-parse failing means git itself can't read the repo (dubious ownership,
        // broken repo, git missing). Capture the real reason for diagnostics.
        $info['error'] = 'Git cannot read local repository';
        $info['error_detail'] = sanitizeGitText($head !== '' ? $head : 'git rev-parse HEAD returned no output (exit ' . $code . ')');
        return $info;
    }

    $localDate = runGitCommand($repoRoot, "show -s --format=%cI HEAD", $code);
    if ($code === 0 && $localDate !== '') {
        $info['local_date'] = $localDate;
    }

    $statusAll = runGitCommand($repoRoot, 'status --porcelain', $code);
    if ($code === 0 && $statusAll !== '') {
        $info['working_tree_files'] = trim($statusAll);
        $untracked = [];
        foreach (explode("\n", $statusAll) as $statusLine) {
            if (substr($statusLine, 0, 3) === '?? ') {
                $untracked[] = $statusLine;
            }
        }
        $info['untracked_files'] = trim(implode("\n", $untracked));
    }
    $trackedStatus = runGitCommand($repoRoot, 'status --porcelain --untracked-files=no', $code);
    $info['dirty'] = ($code === 0 && $trackedStatus !== '');
    // Dirty means tracked local modifications. Untracked OS/helper files are reported
    // separately, but they must not make the in-app updater look broken.
    $info['dirty_files'] = ($code === 0 && $trackedStatus !== '') ? trim($trackedStatus) : '';

    $remoteName = $info['remote_name'] ?: 'origin';
    $remoteBranch = $branch !== '' ? $branch : 'main';
    $fetchCode = 0;
    // Fetch by remote NAME with an explicit refspec so refs/remotes/<remote>/<branch> is
    // actually updated (a bare `fetch <url> <branch>` only moves FETCH_HEAD, leaving the
    // tracking ref stale → ahead/behind would be computed from outdated data). Token auth,
    // when configured, is injected via env header (gitBeginAuth) — never in the URL/argv.
    $refspec = '+' . $remoteBranch . ':refs/remotes/' . $remoteName . '/' . $remoteBranch;
    $authActive = gitBeginAuth($repoRoot, $remoteName);
    $fetchOut = runGitCommand($repoRoot, 'fetch --quiet ' . escapeshellarg($remoteName) . ' ' . escapeshellarg($refspec), $fetchCode);
    if ($authActive) { gitEndAuth(); }

    if ($fetchCode === 0) {
        $remoteRef = $remoteName . '/' . $remoteBranch;

        $remote = runGitCommand($repoRoot, 'rev-parse ' . escapeshellarg($remoteRef), $code);
        if ($code !== 0 || $remote === '') {
            $remote = runGitCommand($repoRoot, 'rev-parse FETCH_HEAD', $code);
        }

        if ($code === 0 && $remote !== '') {
            $info['remote_commit'] = $remote;
            $info['remote_short'] = substr($remote, 0, 7);
            // lidská verze dostupné aktualizace — z NEJNOVĚJŠÍHO záznamu changelogu
            // ve vzdáleném commitu (stejný zdroj pravdy jako crmAppVersion()),
            // fallback na soubor VERSION. POZOR: přes runGitCommand jako všechno
            // ostatní — dřívější shell_exec na serveru nefungoval (zakázané/bez
            // práv) → remote_version zůstala prázdná a UI pak ukazovalo
            // „v1.6.6 → v1.6.6" místo skutečné nové verze.
            $rvCode = 0;
            $rcl = (string)runGitCommand($repoRoot, 'show ' . escapeshellarg($remoteRef . ':includes/changelog.php'), $rvCode);
            $rv = ($rvCode === 0) ? crmVersionFromChangelogSource($rcl) : '';
            if ($rv === '') {
                $rvCode = 0;
                $rv = trim((string)runGitCommand($repoRoot, 'show ' . escapeshellarg($remoteRef . ':VERSION'), $rvCode));
                if ($rvCode !== 0) { $rv = ''; }
            }
            if (preg_match('/^\d+\.\d+\.\d+\z/', $rv)) { $info['remote_version'] = $rv; }
        }

        $remoteDate = runGitCommand($repoRoot, 'show -s --format=%cI ' . escapeshellarg($remoteRef), $code);
        if ($code !== 0 || $remoteDate === '') {
            $remoteDate = runGitCommand($repoRoot, 'show -s --format=%cI FETCH_HEAD', $code);
        }
        if ($code === 0 && $remoteDate !== '') {
            $info['remote_date'] = $remoteDate;
        }

        $counts = runGitCommand($repoRoot, 'rev-list --left-right --count HEAD...' . escapeshellarg($remoteRef), $code);
        if ($code !== 0 || !preg_match('/^(\d+)\s+(\d+)$/', $counts, $m)) {
            $counts = runGitCommand($repoRoot, 'rev-list --left-right --count HEAD...FETCH_HEAD', $code);
        }
        if ($code === 0 && preg_match('/^(\d+)\s+(\d+)$/', $counts, $m)) {
            $info['ahead_by'] = (int)$m[1];
            $info['behind_by'] = (int)$m[2];
            $info['update_available'] = ((int)$m[2]) > 0;
        }

        // Changelog stavíme z REMOTE větve (po fetchi): novinky čekající v aktualizaci
        // jsou vidět JEŠTĚ PŘED instalací — HEAD by ukázal jen to, co už na serveru je.
        $log = runGitCommand($repoRoot, "log --format='%H|%h|%cI|%an|%s' -n 50 " . escapeshellarg($remoteRef), $code);
        if ($code !== 0 || trim($log) === '') {
            $log = runGitCommand($repoRoot, "log --format='%H|%h|%cI|%an|%s' -n 50 FETCH_HEAD", $code);
        }
        if ($code !== 0 || trim($log) === '') {
            $log = runGitCommand($repoRoot, "log --format='%H|%h|%cI|%an|%s' -n 50 HEAD", $code);
        }
        if ($code === 0 && $log !== '') {
            foreach (explode("\n", $log) as $row) {
                $parts = explode('|', $row, 5);
                if (count($parts) === 5) {
                    $info['changelog'][] = [
                        'hash' => $parts[0],
                        'short' => $parts[1],
                        'date' => $parts[2],
                        'author' => $parts[3],
                        'message' => $parts[4],
                    ];
                }
            }
        }
    } else {
        $detail = sanitizeGitText($fetchOut !== '' ? $fetchOut : 'git fetch exited with code ' . $fetchCode);
        // Filesystem-permission failures (web user can't write to .git) also exit 128 — detect them
        // first so we don't mislabel them as a missing token.
        $looksLikePerm = (bool)preg_match('~permission denied|insufficient permission|cannot lock|unable to create|operation not permitted|failed to write|unpack-objects failed~i', $fetchOut);
        if ($looksLikePerm) {
            $info['error'] = 'Souborová práva: webový uživatel nemá zápis do .git (sjednoťte vlastníka/práva repozitáře na serveru)';
        } elseif ($info['token_present']) {
            $info['error'] = 'Git fetch failed (check the GITHUB_TOKEN scope/validity)';
        } elseif ($fetchCode === 128) {
            $info['error'] = 'Git access denied — private repo needs a GITHUB_TOKEN in .env';
        } else {
            $info['error'] = 'Git fetch failed';
        }
        $info['error_detail'] = $detail;
    }

    return $info;
}

function crmNormalizeTelegramChatId($chatId): ?string {
    $chatId = trim((string)$chatId);
    if ($chatId === '') {
        return null;
    }

    if ($chatId[0] === '+') {
        $chatId = substr($chatId, 1);
    }

    return preg_match('/^-?\d+$/', $chatId) ? $chatId : null;
}

function crmTelegramEscape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function crmBuildOrderViewLink(int $orderId): string {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $basePath = rtrim(dirname($scriptName), '/');

    if (substr($basePath, -4) === '/api') {
        $basePath = substr($basePath, 0, -4);
    }

    $basePath = rtrim($basePath === '.' ? '' : $basePath, '/');
    $path = ($basePath !== '' ? $basePath : '') . '/view_order.php?id=' . $orderId;
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . ltrim($path, '/');
    }

    if ($host === '') {
        return $path;
    }

    return $scheme . $host . $path;
}

function crmGetTechnicianById(int $technicianId): ?array {
    global $pdo;
    if ($technicianId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT id, name, role, telegram_id, is_active FROM technicians WHERE id = ? LIMIT 1');
    $stmt->execute([$technicianId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    $row['telegram_id'] = crmNormalizeTelegramChatId($row['telegram_id'] ?? null);
    return $row;
}

function crmGetOrderNotificationContext(int $orderId): ?array {
    global $pdo;
    if ($orderId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare(
        "SELECT o.id, o.status, o.technician_id, o.device_brand, o.device_model, o.problem_description,
                o.final_cost, o.estimated_cost,
                TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, ''))) AS customer_name,
                COALESCE(t.name, '') AS technician_name
         FROM orders o
         LEFT JOIN customers c ON c.id = o.customer_id
         LEFT JOIN technicians t ON t.id = o.technician_id
         WHERE o.id = ?
         LIMIT 1"
    );
    $stmt->execute([$orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    return $row;
}

function crmGetOversightRecipients($excludeTechnicianIds = []): array {
    global $pdo;
    // Přehledové (oversight) notifikace = celofiremní přehled → jen admin a Boss.
    // Manažer je pobočkový; kdyby sem patřil, dostával by Telegram detaily zakázek
    // i druhé pobočky (notifikace nejsou pobočkově filtrované). Zjednodušeno 20.7.2026.
    $stmt = $pdo->query("SELECT id, name, role, telegram_id FROM technicians WHERE is_active = 1 AND role IN ('admin', 'boss')");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Admin je v tabulce `users` (ne technicians) → jeho telegram bereme z nastavení
    // 'admin_telegram_id' (Nastavení → Integrace / ručně). Přidá se jako plnohodnotný
    // příjemce přehledových notifikací (rozhodnutí majitele 20.7.2026).
    $adminTg = crmNormalizeTelegramChatId(get_setting('admin_telegram_id', ''));
    if ($adminTg) {
        $rows[] = ['id' => 0, 'name' => 'Administrátor', 'role' => 'admin', 'telegram_id' => $adminTg];
    }

    if (!is_array($excludeTechnicianIds)) {
        $excludeTechnicianIds = [$excludeTechnicianIds];
    }

    $excludeMap = [];
    foreach ($excludeTechnicianIds as $excludeId) {
        $excludeId = (int)$excludeId;
        if ($excludeId > 0) {
            $excludeMap[$excludeId] = true;
        }
    }

    $result = [];
    foreach ($rows as $row) {
        $techId = (int)($row['id'] ?? 0);
        if ($techId > 0 && isset($excludeMap[$techId])) {
            continue;
        }

        $chatId = crmNormalizeTelegramChatId($row['telegram_id'] ?? null);
        if (!$chatId) {
            continue;
        }

        if (!isset($result[$chatId])) {
            $result[$chatId] = [
                'id' => $techId,
                'name' => (string)($row['name'] ?? ''),
                'role' => (string)($row['role'] ?? ''),
                'telegram_id' => $chatId,
            ];
        }
    }

    return array_values($result);
}

function crmFormatOrderDeviceLabel($brand, $model): string {
    $brand = trim((string)$brand);
    $model = trim((string)$model);
    $device = trim($brand . ' ' . $model);
    return $device !== '' ? $device : '-';
}

function crmFormatOrderProblemSnippet($problem): string {
    $problem = trim((string)$problem);
    if ($problem === '') {
        return '-';
    }
    return function_exists('mb_substr') ? mb_substr($problem, 0, 180) : substr($problem, 0, 180);
}

function crmNotifyOrderLifecycleEvent(array $event): void {
    $type = (string)($event['type'] ?? '');
    $orderId = (int)($event['order_id'] ?? 0);
    if ($type === '' || $orderId <= 0) {
        return;
    }

    $ctx = crmGetOrderNotificationContext($orderId);
    if (!$ctx) {
        return;
    }

    $oldStatus = trim((string)($event['old_status'] ?? ''));
    $newStatus = trim((string)($event['new_status'] ?? ($ctx['status'] ?? '')));
    $statusChanged = ($oldStatus !== '' && $newStatus !== '' && $oldStatus !== $newStatus);

    // Klientský e-mail „připraveno k vyzvednutí" — jen při přechodu DO skupiny 'completed'.
    if ($type === 'order_status_changed' && $newStatus !== '' && isOrderStatusIn($newStatus, 'completed')
        && !($oldStatus !== '' && isOrderStatusIn($oldStatus, 'completed'))) {
        crmSendPickupReadyEmail($orderId);
        // SMS přes bránu třetí strany (GoSMS) zrušena 16.10.2026 — SMS bude v budoucnu
        // posílat vlastní telefon s Androidem (rozhodnutí majitele)
    }

    // Poděkování + žádost o Google recenzi — jen při přechodu DO skupiny 'collected' (vydáno).
    if ($type === 'order_status_changed' && $newStatus !== '' && isOrderStatusIn($newStatus, 'collected')
        && !($oldStatus !== '' && isOrderStatusIn($oldStatus, 'collected'))) {
        crmSendOrderReviewEmail($orderId);
        crmAwardLoyaltyPoints($orderId);   // věrnostní body za dokončenou zakázku
    }

    $assignedTechId = isset($event['technician_id'])
        ? (int)$event['technician_id']
        : (int)($ctx['technician_id'] ?? 0);
    $previousTechId = isset($event['previous_technician_id']) ? (int)$event['previous_technician_id'] : 0;
    $technicianChanged = ($previousTechId > 0 && $assignedTechId > 0 && $previousTechId !== $assignedTechId);
    $technicianAssigned = ($assignedTechId > 0 && $previousTechId !== $assignedTechId);

    $actorRole = (string)($event['actor_role'] ?? ($_SESSION['role'] ?? ''));
    $actorTechId = (int)($event['actor_tech_id'] ?? ($_SESSION['tech_id'] ?? 0));
    $actorName = trim((string)($event['actor_name'] ?? ($_SESSION['full_name'] ?? '')));
    if ($actorName === '' && $actorTechId > 0) {
        $actor = crmGetTechnicianById($actorTechId);
        $actorName = trim((string)($actor['name'] ?? ''));
    }
    if ($actorName === '') {
        $actorName = $actorTechId > 0 ? ('Technik #' . $actorTechId) : 'Systém';
    }

    $assignedTech = $assignedTechId > 0 ? crmGetTechnicianById($assignedTechId) : null;

    // Popup „nová přidělená zakázka" pro technika (na zařízení s otevřeným CRM),
    // ale NE pokud si zakázku přidělil sám sobě.
    if ($technicianAssigned && $assignedTechId > 0 && $assignedTechId !== $actorTechId) {
        crmEnqueueTechAssignmentPopup($assignedTechId, $orderId);
    }

    // Telegram notifikace technikům a vedení zrušeny 16.10.2026 (bot odstraněn, rozhodnutí
    // majitele) — o nových a přidělených zakázkách informují push notifikace appky a popup v CRM.
}

/** Telegram bot odstraněn 16.10.2026 — funkce zůstává jako prázdná pojistka. */
function sendTelegramNotification($chatId, $message) {
    return false;
}

function ensureOrderStatusLogTable() {
    global $pdo;
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS order_status_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            old_status VARCHAR(50) NOT NULL,
            new_status VARCHAR(50) NOT NULL,
            changed_by INT NULL,
            changed_role VARCHAR(20) NULL,
            technician_id INT NULL,
            changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )"
    );
    try { $pdo->exec("ALTER TABLE order_status_log ADD COLUMN technician_id INT NULL AFTER changed_role"); } catch (Throwable $e) { /* už existuje */ }
}

function logOrderStatusChange($order_id, $old_status, $new_status) {
    if ($old_status === $new_status && $old_status !== '') return;
    global $pdo;
    try {
        if (!$pdo->inTransaction()) {
            ensureOrderStatusLogTable();
        }
        // Účty z tabulky techniků mají v user_id pseudo-klíč „t15" — do INT sloupce
        // by spadl jako chyba (strict) nebo 0, a historie stavů se u nich neukládala.
        $changed_by = is_numeric($_SESSION['user_id'] ?? null)
            ? (int)$_SESSION['user_id']
            : (!empty($_SESSION['tech_id']) ? (int)$_SESSION['tech_id'] : null);
        $changed_role = $_SESSION['role'] ?? null;
        // snímek přiděleného technika v okamžiku změny (pro „V opravě: <jméno>" v historii)
        $log_tech_id = null;
        try {
            $ts = $pdo->prepare('SELECT technician_id FROM orders WHERE id = ?');
            $ts->execute([$order_id]);
            $log_tech_id = $ts->fetchColumn() ?: null;
        } catch (Throwable $e) { /* ignore */ }
        $stmt = $pdo->prepare(
            "INSERT INTO order_status_log (order_id, old_status, new_status, changed_by, changed_role, technician_id)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$order_id, $old_status, $new_status, $changed_by, $changed_role, $log_tech_id]);
    } catch (Exception $e) {
        // ignore logging errors
    }
}

function ensureOrderWorkTrackingSchema() {
    global $pdo;
    foreach ([
        "ALTER TABLE `orders` ADD COLUMN `work_started_at` DATETIME NULL AFTER `updated_at`",
        "ALTER TABLE `orders` ADD COLUMN `work_finished_at` DATETIME NULL AFTER `work_started_at`",
        "ALTER TABLE `orders` ADD COLUMN `work_duration_seconds` INT NOT NULL DEFAULT 0 AFTER `work_finished_at`",
        "ALTER TABLE `orders` ADD COLUMN `work_started_by` INT NULL AFTER `work_duration_seconds`",
        "ALTER TABLE `orders` ADD COLUMN `work_finished_by` INT NULL AFTER `work_started_by`",
    ] as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            // Ignore duplicate-column errors and keep bootstrapping resilient.
        }
    }

    // Legacy compatibility: older builds stored this field in seconds.
    // Current behavior stores cumulative minutes in the same column.
    try {
        if (get_setting('work_duration_unit', 'seconds') !== 'minutes') {
            $pdo->exec("UPDATE orders SET work_duration_seconds = ROUND(COALESCE(work_duration_seconds, 0) / 60) WHERE COALESCE(work_duration_seconds, 0) > 0");
            set_setting('work_duration_unit', 'minutes');
        }
    } catch (Throwable $e) {
        // Keep schema bootstrap resilient.
    }

    return true;
}

/**
 * Per-technician work segments.
 *
 * orders.work_duration_seconds keeps the order's cumulative minutes (for the order detail view),
 * but it is attributed wholly to the order's CURRENT technician — which mis-credits time when a
 * job is reassigned. order_work_log records each continuous work segment (technician + minutes),
 * so reports can credit time/earnings to whoever actually did each segment.
 *
 * Transitions (mirror the orders.work_* logic):
 *   start    -> workSegmentOpen(order, tech)
 *   reassign -> workSegmentOpen(order, newTech)   (closes the previous tech's open segment first)
 *   finish   -> workSegmentClose(order)
 */
function ensureOrderWorkLogSchema(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS order_work_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            technician_id INT NULL,
            started_at DATETIME NOT NULL,
            ended_at DATETIME NULL,
            duration_minutes INT NOT NULL DEFAULT 0,
            rate_snapshot DECIMAL(10,2) NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_owl_order (order_id),
            INDEX idx_owl_tech (technician_id),
            INDEX idx_owl_ended (ended_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        // best-effort schema guard
    }
    // Add rate_snapshot to an already-existing table (earnings are priced at the rate in effect
    // when the segment was worked, so editing a rate later does not re-price past payroll).
    try { $pdo->exec("ALTER TABLE order_work_log ADD COLUMN rate_snapshot DECIMAL(10,2) NULL DEFAULT NULL"); } catch (Throwable $e) {}

    // One-time backfill: seed a single segment per historical order from its cumulative total,
    // credited to its (current) technician, so existing reports keep their numbers. Going forward,
    // reassigned jobs are split correctly via live segments.
    try {
        if (get_setting('work_log_backfilled', '') !== '1') {
            // NOT EXISTS makes the backfill idempotent (safe against a concurrent double-run).
            $pdo->exec("INSERT INTO order_work_log (order_id, technician_id, started_at, ended_at, duration_minutes, rate_snapshot)
                SELECT o.id, o.technician_id,
                       COALESCE(o.work_started_at, o.work_finished_at, o.updated_at, o.created_at),
                       COALESCE(o.work_finished_at, o.updated_at, o.created_at),
                       COALESCE(o.work_duration_seconds, 0),
                       COALESCE((SELECT t.engineer_rate FROM technicians t WHERE t.id = o.technician_id), 0)
                FROM orders o
                WHERE COALESCE(o.work_duration_seconds, 0) > 0
                  AND NOT EXISTS (SELECT 1 FROM order_work_log w2 WHERE w2.order_id = o.id)");
            set_setting('work_log_backfilled', '1');
        }
    } catch (Throwable $e) {
        // columns may not exist yet on a fresh DB → retry on a later call
    }
}

/**
 * Close the order's currently open work segment, crediting its elapsed minutes to its technician.
 * NOTE: callers must have run ensureOrderWorkLogSchema() OUTSIDE any open transaction first — the
 * CREATE TABLE there is DDL (implicit commit in MySQL) and must not run inside a transaction.
 */
function workSegmentClose(int $orderId): void {
    global $pdo;
    if ($orderId <= 0) return;
    try {
        // Snapshot the technician's rate in effect right now, so this segment's pay is fixed
        // even if the rate is edited later.
        $pdo->prepare("UPDATE order_work_log owl
            LEFT JOIN technicians t ON t.id = owl.technician_id
            SET owl.ended_at = NOW(),
                owl.duration_minutes = GREATEST(0, TIMESTAMPDIFF(MINUTE, owl.started_at, NOW())),
                owl.rate_snapshot = COALESCE(t.engineer_rate, owl.rate_snapshot, 0)
            WHERE owl.order_id = ? AND owl.ended_at IS NULL")->execute([$orderId]);
    } catch (Throwable $e) {
        // best-effort
    }
}

/** Open a new work segment for the given technician (closing any previous open one first). */
function workSegmentOpen(int $orderId, ?int $technicianId): void {
    global $pdo;
    if ($orderId <= 0) return;
    workSegmentClose($orderId);
    try {
        $pdo->prepare("INSERT INTO order_work_log (order_id, technician_id, started_at, ended_at, duration_minutes)
            VALUES (?, ?, NOW(), NULL, 0)")->execute([$orderId, ($technicianId ?: null)]);
    } catch (Throwable $e) {
        // best-effort
    }
}

/** Max. počet současně rozpracovaných zakázek („Provádí se") na jednoho technika.
 *  2 → 5 (20.7.2026) → 10 na přání majitele 23.7.2026 → 0 = NEOMEZENĚ pro všechny
 *  (přání majitele 8.10.2026). Přidělení zakázek technikovi
 *  je neomezené; limit platí jen na aktivně opravované (stav „Provádí se"). Při změně
 *  uprav i texty hlášek (technician_in_progress_limit_reached v lang_custom.php)
 *  a návod zmena-stavu. */
if (!defined('CRM_TECH_IN_PROGRESS_LIMIT')) { define('CRM_TECH_IN_PROGRESS_LIMIT', 0); /* 0 = bez limitu */ }

function getTechnicianInProgressCount($technicianId, $excludeOrderId = null) {
    global $pdo;
    if (!$technicianId) return 0;
    $sql = "SELECT COUNT(*) FROM orders WHERE technician_id = ? AND status IN (" . orderStatusSqlIn($pdo, 'in_progress') . ")";
    $params = [$technicianId];
    if ($excludeOrderId) {
        $sql .= " AND id <> ?";
        $params[] = $excludeOrderId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function formatWorkDuration($minutesTotal) {
    $minutesTotal = (int)($minutesTotal ?? 0);
    if ($minutesTotal <= 0) {
        return '—';
    }

    $days = intdiv($minutesTotal, 1440);
    $minutesTotal %= 1440;
    $hours = intdiv($minutesTotal, 60);
    $minutes = $minutesTotal % 60;

    $parts = [];
    if ($days > 0) {
        $parts[] = $days . ' d';
    }
    if ($hours > 0 || $days > 0) {
        $parts[] = $hours . ' h';
    }
    $parts[] = $minutes . ' min';

    return implode(' ', $parts);
}

/**
 * Change inventory quantity safely, preventing negative stock.
 */
function changeInventoryQuantity($inventory_id, $change) {
    global $pdo;
    if (!$inventory_id) return true;
    $change = (int)$change;
    if ($change === 0) return true;

    // ATOMICKY (quantity = quantity + ?): dřívější čtení+zápis ztrácelo update,
    // když dva lidé naskladnili tentýž díl současně mimo transakci (autocommit
    // pustil zámek FOR UPDATE hned po SELECTu).
    $upd = $pdo->prepare("UPDATE inventory SET quantity = quantity + ? WHERE id = ? AND quantity + ? >= 0");
    $upd->execute([$change, $inventory_id, $change]);
    if ($upd->rowCount() === 0) {
        $stmt = $pdo->prepare("SELECT quantity, part_name FROM inventory WHERE id = ?");
        $stmt->execute([$inventory_id]);
        $item = $stmt->fetch();
        if (!$item) {
            throw new Exception("Inventory item #{$inventory_id} not found.");
        }
        throw new Exception("Not enough stock for item '{$item['part_name']}'. Available: {$item['quantity']}, Required: " . abs($change));
    }
    return true;
}

/**
 * Process inventory changes when an order status changes.
 */
/* ═══════════════ SKLAD: QR pohyby (naskladnění / výdej na zakázku) ═══════════════
   Model 16.7.2026: sken QR na regálu = FYZICKÝ pohyb → sklad se mění OKAMŽITĚ.
   Díl vydaný přes QR má na položce zakázky stock_deducted=1, takže ho pozdější
   dokončení zakázky (processOrderInventoryChange) už NEodečte podruhé.
   Položky přidané klasicky z počítače se dál odečítají až při dokončení. */

/** Deník skladových pohybů (kdo, kdy, kolik, proč, k jaké zakázce). */
function ensureInventoryMovesTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    // DDL nikdy uvnitř transakce: crmLogInventoryMove() běží i při mazání/úpravě
    // dílu a mazání zakázky uvnitř transakce (implicitní COMMIT → chyba commitu)
    if ($pdo->inTransaction()) return;
    try {
        if ($pdo->query("SHOW TABLES LIKE 'inventory_moves'")->fetch()) { $done = true; return; }
        $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_moves (
            id INT AUTO_INCREMENT PRIMARY KEY,
            inventory_id INT NOT NULL,
            delta INT NOT NULL,
            reason VARCHAR(20) NOT NULL,               -- restock | issue | correction
            order_id INT NULL DEFAULT NULL,
            actor_name VARCHAR(100) NULL DEFAULT NULL,
            note VARCHAR(255) NULL DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_moves_item (inventory_id, created_at),
            KEY idx_moves_order (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
    } catch (Throwable $e) { error_log('ensureInventoryMovesTable: ' . $e->getMessage()); }
}

/** order_items.stock_deducted — 1 = sklad už fyzicky odečten (QR výdej). */
function ensureOrderItemStockFlag(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    if ($pdo->inTransaction()) return;   // DDL nikdy uvnitř transakce
    try {
        if (!$pdo->query("SHOW COLUMNS FROM order_items LIKE 'stock_deducted'")->fetch()) {
            $pdo->exec("ALTER TABLE order_items ADD COLUMN stock_deducted TINYINT(1) NOT NULL DEFAULT 0");
        }
        $done = true;
    } catch (Throwable $e) { error_log('ensureOrderItemStockFlag: ' . $e->getMessage()); }
}

/** Zápis pohybu do deníku (nikdy nesmí shodit hlavní operaci). */
function crmLogInventoryMove(int $inventoryId, int $delta, string $reason, ?int $orderId = null, string $note = ''): void {
    global $pdo;
    try {
        ensureInventoryMovesTable();
        $actor = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''));
        $pdo->prepare("INSERT INTO inventory_moves (inventory_id, delta, reason, order_id, actor_name, note) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$inventoryId, $delta, $reason, $orderId ?: null, $actor !== '' ? $actor : null, $note !== '' ? mb_substr($note, 0, 255) : null]);
    } catch (Throwable $e) { error_log('crmLogInventoryMove: ' . $e->getMessage()); }
}

/* ═══════════════ SKLAD: fyzická umístění (regál → police) ═══════════════
   Organizace 29.7.2026, zjednodušeno 25.9.2026: KRABIČKY ZRUŠENY (Jan: „budou
   jen regály a police"). Regál RegK1 a police RegK1-P2 mají štítek s QR
   (sklad.php?loc=<id>). Dražší díly mají vlastní kartu + svůj QR (sklad.php?qr=),
   drobné levné díly sdílí polici: buď jako samostatné karty se stejným
   umístěním (zachová vazbu na dodavatele), nebo jako jedna souhrnná karta
   („Drobné díly – iPhone 12") — obojí je podporované. Krabičky z dřívějška
   rozpustí skladDissolveBoxes() — díly zůstanou na polici, kde krabička stála. */

/** Tabulka umístění + sloupce inventory.location_id / device_model. */
function ensureStockLocationsSchema(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS stock_locations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(20) NOT NULL UNIQUE,
            name VARCHAR(120) NOT NULL DEFAULT '',
            type VARCHAR(10) NOT NULL DEFAULT 'police',
            parent_id INT NULL DEFAULT NULL,
            note VARCHAR(255) NULL DEFAULT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_locations_parent (parent_id),
            KEY idx_locations_type (type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$pdo->query("SHOW COLUMNS FROM inventory LIKE 'location_id'")->fetch()) {
            $pdo->exec("ALTER TABLE inventory ADD COLUMN location_id INT NULL DEFAULT NULL");
            try { $pdo->exec("ALTER TABLE inventory ADD INDEX idx_inventory_location (location_id)"); } catch (Throwable $e) {}
        }
        if (!$pdo->query("SHOW COLUMNS FROM inventory LIKE 'device_model'")->fetch()) {
            $pdo->exec("ALTER TABLE inventory ADD COLUMN device_model VARCHAR(64) NULL DEFAULT NULL");
            try { $pdo->exec("ALTER TABLE inventory ADD INDEX idx_inventory_model (device_model)"); } catch (Throwable $e) {}
        }
        skladDissolveBoxes($pdo);
    } catch (Throwable $e) { error_log('ensureStockLocationsSchema: ' . $e->getMessage()); }
}

/**
 * ZRUŠENÍ KRABIČEK (25.9.2026, Jan: „budou jen regály a police"). Co v krabičce
 * leželo, se z ní „vyndá" a zůstane tam, kde krabička stála — na její polici
 * (krabička přímo na regálu → regál, nezařazená → bez umístění). Název a
 * poznámka krabičky přejdou na polici, pokud police vlastní nemá — jinak by se
 * ztratilo třeba „iPhone 15 Pro Max · Celé devices". Očíslované šuplíky
 * („Šuplík 3") se nepřenáší, o obsahu nic neříkají. Pak se krabičky smažou.
 *
 * Volá se z ensureStockLocationsSchema(), tedy při prvním otevření skladu po
 * nasazení — nezávisle na tom, kdy doběhne run_migrations. Idempotentní: bez
 * krabiček je to jeden levný dotaz. Vrací počet přesunutých dílů (-1 = nic).
 */
function skladDissolveBoxes(PDO $pdo): int {
    try {
        if ($pdo->inTransaction()) { return -1; }
        if (!$pdo->query("SELECT 1 FROM stock_locations WHERE type = 'krabicka' LIMIT 1")->fetchColumn()) { return -1; }
        // dva souběžné požadavky nesmí rozpouštět naráz (stejný zámek jako zakládání umístění)
        if ((int)$pdo->query("SELECT GET_LOCK('afx_stock_loc', 5)")->fetchColumn() !== 1) { return -1; }
        try {
            $boxes = $pdo->query("SELECT id, code, name, note, parent_id FROM stock_locations
                                  WHERE type = 'krabicka' ORDER BY LENGTH(code), code")->fetchAll();
            if (!$boxes) { return -1; }
            $names = []; $notes = [];
            // id/kód zrušené krabičky → police: QR na starém štítku krabičky pak
            // dovede na polici, kde krabička stála (viz skladDissolvedBox)
            $redirect = json_decode((string)get_setting('sklad_zrusene_krabicky', ''), true);
            if (!is_array($redirect)) { $redirect = []; }
            foreach ($boxes as $b) {
                $pid = (int)($b['parent_id'] ?? 0);
                $redirect[(string)(int)$b['id']] = [$pid, (string)$b['code']];
                if ($pid <= 0) { continue; }
                $nm = trim((string)$b['name']);
                if ($nm !== '' && !preg_match('/^šuplík\s*\d*$/iu', $nm)) { $names[$pid][$nm] = $nm; }
                $nt = trim((string)($b['note'] ?? ''));
                if ($nt !== '') { $notes[$pid][$nt] = $nt; }
            }
            $pdo->beginTransaction();
            $upName = $pdo->prepare("UPDATE stock_locations SET name = ? WHERE id = ? AND TRIM(name) = ''");
            foreach ($names as $pid => $arr) { $upName->execute([mb_substr(implode(', ', $arr), 0, 120), $pid]); }
            $upNote = $pdo->prepare("UPDATE stock_locations SET note = ? WHERE id = ? AND (note IS NULL OR TRIM(note) = '')");
            foreach ($notes as $pid => $arr) { $upNote->execute([mb_substr(implode('; ', $arr), 0, 255), $pid]); }
            $moved = (int)$pdo->exec("UPDATE inventory i JOIN stock_locations b ON b.id = i.location_id AND b.type = 'krabicka'
                                      SET i.location_id = b.parent_id");
            $deleted = (int)$pdo->exec("DELETE FROM stock_locations WHERE type = 'krabicka'");
            set_setting('sklad_zrusene_krabicky', json_encode($redirect, JSON_UNESCAPED_UNICODE));
            $pdo->commit();
        } finally {
            try { $pdo->query("SELECT RELEASE_LOCK('afx_stock_loc')"); } catch (Throwable $e) {}
        }
        crmAuditLog('location.delete', [
            'entity_type' => 'stock_location', 'entity_id' => 0, 'entity_label' => 'krabičky',
            'summary' => 'Zrušeny krabičky ve skladu: smazáno ' . $deleted . ' krabiček, ' . $moved
                       . ' dílů zůstalo na polici, kde krabička stála',
        ]);
        return $moved;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable $e2) {} }
        error_log('skladDissolveBoxes: ' . $e->getMessage());
        return -1;
    }
}

/** Zrušená krabička podle id (z QR) nebo kódu (KrK028) → ['code', 'parent_id'];
 *  null = taková nebyla. Starý štítek krabičky tak vede na polici, kde stála. */
function skladDissolvedBox(int $id = 0, string $code = ''): ?array {
    $map = json_decode((string)get_setting('sklad_zrusene_krabicky', ''), true);
    if (!is_array($map)) { return null; }
    $code = strtoupper(trim($code));
    foreach ($map as $bid => $r) {
        if (!is_array($r)) { continue; }
        if (($id > 0 && (int)$bid === $id) || ($code !== '' && strtoupper((string)($r[1] ?? '')) === $code)) {
            return ['code' => (string)($r[1] ?? ''), 'parent_id' => (int)($r[0] ?? 0)];
        }
    }
    return null;
}

/** Součástky uvnitř skladového dílu (zařízení-dárce): co použitelného v něm je.
 *  is_used=1 → už vyjmutá/použitá, hledání ji nenabízí. */
function ensureInventoryComponentsTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_components (
            id INT AUTO_INCREMENT PRIMARY KEY,
            inventory_id INT NOT NULL,
            name VARCHAR(120) NOT NULL,
            is_used TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_inv_components (inventory_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
    } catch (Throwable $e) { error_log('ensureInventoryComponentsTable: ' . $e->getMessage()); }
}

/** Lidský název typu umístění. */
function stockLocationTypeLabel(string $type): string {
    return ['regal' => 'Regál', 'police' => 'Police', 'krabicka' => 'Krabička'][$type] ?? $type;
}

/** Další volný kód V RÁMCI POBOČKY: regál RegK1/RegCR1…; police <regál>-P1….
 *  (Krabičky KrK001… zrušeny 25.9.2026 — jiný typ se už nezakládá.) */
function nextStockLocationCode(PDO $pdo, string $type, int $parentId = 0, int $branchId = 0): string {
    if ($branchId <= 0) { $branchId = getDefaultBranchId(); }
    $short = skladBranchShort($branchId);
    if ($type === 'regal') {
        // Řada je PER POBOČKU: Karlín má RegK1, RegK2…, Černá Růže RegCR1, RegCR2…
        // Každá provozovna tak začíná jedničkou a ze štítku je hned poznat, kam patří.
        // Maximum se hledá podle PREFIXU KÓDU, ne podle branch_id: kdyby dvě pobočky
        // někdy dostaly stejnou zkratku, řada jen naváže — nevzniknou dva stejné kódy
        // (code má globální UNIQUE a zakládání by trvale padalo).
        $max = 0;
        $st = $pdo->prepare("SELECT code FROM stock_locations WHERE type = 'regal' AND code LIKE ?");
        $st->execute(['Reg' . $short . '%']);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) {
            if (preg_match('/^Reg' . preg_quote($short, '/') . '(\d+)$/i', (string)$c, $m)) { $max = max($max, (int)$m[1]); }
        }
        // historické kódy R1, R2… (před v3.38.4) — jen u výchozí pobočky
        $lg = $pdo->prepare("SELECT code FROM stock_locations WHERE type = 'regal' AND code REGEXP '^R[0-9]+$' AND branch_id = ?");
        $lg->execute([$branchId]);
        foreach ($lg->fetchAll(PDO::FETCH_COLUMN) as $c) {
            if (preg_match('/^R(\d+)$/', (string)$c, $m)) { $max = max($max, (int)$m[1]); }
        }
        return 'Reg' . $short . ($max + 1);
    }
    if ($type === 'police') {
        // police VŽDY patří na regál (bez něj by kód neměl z čeho vzniknout)
        if ($parentId <= 0) { throw new RuntimeException('Police se zakládá na regál — vyber regál.'); }
        $st = $pdo->prepare("SELECT code FROM stock_locations WHERE id = ?");
        $st->execute([$parentId]);
        $parentCode = (string)$st->fetchColumn();
        if ($parentCode === '') { throw new RuntimeException('Regál nenalezen.'); }

        // Police dědí kód regálu: RegK1-P1, RegK1-P2… Číslo se hledá podle PREFIXU
        // KÓDU, ne podle parent_id — police přestěhovaná na jiný regál si totiž kód
        // ponechá, a hledání mezi sourozenci by pak vyrobilo duplicitu (a zakládání
        // polic v tom regálu by natrvalo padalo na UNIQUE).
        $st = $pdo->prepare("SELECT code FROM stock_locations WHERE type = 'police' AND code LIKE ?");
        $st->execute([$parentCode . '-P%']);
        $max = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) {
            if (preg_match('/-P(\d+)$/', (string)$c, $m)) { $max = max($max, (int)$m[1]); }
        }
        return $parentCode . '-P' . ($max + 1);
    }
    throw new RuntimeException('Sklad má jen regály a police.');
}

/** Všechna umístění (+ kód/název rodiče) pro selecty, stromy a štítky. */
/** Umístění skladu. $branchId = jen regály/police DANÉ POBOČKY
 *  (null = všechny; každá provozovna má vlastní regály, sklad se nesdílí). */
function stockLocationsAll(PDO $pdo, bool $activeOnly = true, ?int $branchId = null): array {
    ensureStockLocationsSchema();
    ensureSkladBranchSchema();
    try {
        $where = [];
        $params = [];
        if ($activeOnly) { $where[] = 'l.is_active = 1'; }
        if ($branchId !== null && $branchId > 0) { $where[] = 'l.branch_id = ?'; $params[] = $branchId; }
        $sql = "SELECT l.*, p.code AS parent_code, p.name AS parent_name
                FROM stock_locations l LEFT JOIN stock_locations p ON p.id = l.parent_id"
             . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
             . " ORDER BY FIELD(l.type,'regal','police'), l.code ASC";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    } catch (Throwable $e) {
        // prázdný sklad a rozbitý dotaz vypadají v UI stejně — ať to je aspoň v logu
        error_log('stockLocationsAll: ' . $e->getMessage());
        return [];
    }
}

/** Pobočka umístění (regálu/police); 0 = neexistuje. */
function stockLocationBranchId(int $locationId): int {
    global $pdo;
    if ($locationId <= 0) { return 0; }
    try {
        $st = $pdo->prepare("SELECT branch_id FROM stock_locations WHERE id = ?");
        $st->execute([$locationId]);
        $b = $st->fetchColumn();
        return $b === false ? 0 : ((int)$b ?: getDefaultBranchId());
    } catch (Throwable $e) { return 0; }
}

/** „RegK1-P2 · iPhone 12 – drobné (RegK1)" — plný popisek umístění. */
function stockLocationFullLabel(array $loc): string {
    $s = (string)$loc['code'];
    if (trim((string)($loc['name'] ?? '')) !== '') { $s .= ' · ' . $loc['name']; }
    if (trim((string)($loc['parent_code'] ?? '')) !== '') { $s .= ' (' . $loc['parent_code'] . ')'; }
    return $s;
}

/**
 * POZIČNÍ kód umístění „R3-P2" (regál – police) pro zobrazování u DÍLŮ
 * (Jan, 9.8.2026 dle Design návrhu). Odvozuje se z hierarchie:
 *   R = číslo regálu z kódu (RegK3 → R3), P = číslo police z kódu (RegK3-P2 → P2).
 * Police se číslují SHORA (P1 = nejvrchnější) — to je věc nalepení štítků,
 * 3D náhled to kreslí stejně. (Třetí úroveň „-B4" = krabička zanikla 25.9.2026.)
 * Vrací mapu id → poziční kód; kde nejde odvodit, vrací kód umístění.
 */
function stockLocationPosCodes(PDO $pdo, array $locIds): array {
    $locIds = array_values(array_unique(array_filter(array_map('intval', $locIds))));
    if (!$locIds) { return []; }
    ensureStockLocationsSchema();
    $out = [];
    try {
        $byId = [];
        $fetch = function (array $ids) use ($pdo, &$byId): void {
            $ids = array_values(array_diff(array_unique(array_map('intval', $ids)), array_keys($byId), [0]));
            if (!$ids) { return; }
            $st = $pdo->prepare("SELECT id, code, type, parent_id FROM stock_locations WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $st->execute($ids);
            foreach ($st as $r) { $byId[(int)$r['id']] = $r; }
        };
        $fetch($locIds);
        $fetch(array_map(fn($r) => (int)($r['parent_id'] ?? 0), $byId));           // regály polic

        $num = fn($c) => preg_match('/(\d+)$/', (string)$c, $m) ? (int)$m[1] : null;
        $pno = fn($c) => preg_match('/-P(\d+)$/i', (string)$c, $m) ? (int)$m[1] : null;
        foreach ($locIds as $lid) {
            $l = $byId[$lid] ?? null;
            if (!$l) { continue; }
            if ($l['type'] === 'regal') {
                $n = $num($l['code']);
                $out[$lid] = $n !== null ? 'R' . $n : (string)$l['code'];
            } elseif ($l['type'] === 'police') {
                $rk = $byId[(int)$l['parent_id']] ?? null;
                $rn = $rk ? $num($rk['code']) : null;
                $p = $pno($l['code']);
                $out[$lid] = ($rn !== null && $p !== null) ? 'R' . $rn . '-P' . $p : (string)$l['code'];
            } else {
                $out[$lid] = (string)$l['code'];
            }
        }
    } catch (Throwable $e) { error_log('stockLocationPosCodes: ' . $e->getMessage()); }
    return $out;
}

/** Poziční kód jednoho umístění („R3-P2"); '' když umístění neexistuje. */
function stockLocationPosCode(PDO $pdo, int $locationId): string {
    if ($locationId <= 0) { return ''; }
    $m = stockLocationPosCodes($pdo, [$locationId]);
    return (string)($m[$locationId] ?? '');
}

/**
 * PRŮCHOD SKLADEM (naskladňovací kolečko): pořadí, ve kterém se obchází
 * police při zapisování obsahu — regál za regálem (R1, R2…), v regálu police
 * SHORA (P1 první); police bez rozpoznatelné pozice úplně nakonec.
 * Vrací pole id polic dané pobočky.
 */
function skladWalkSequence(PDO $pdo, int $branchId): array {
    ensureStockLocationsSchema();
    ensureSkladBranchSchema();
    try {
        $st = $pdo->prepare("SELECT id, code FROM stock_locations
            WHERE branch_id = ? AND is_active = 1 AND type = 'police'");
        $st->execute([$branchId]);
        $seq = [];
        foreach ($st as $r) {
            $rack = 9999; $pol = 999;         // bez pozice — nakonec
            if (preg_match('/(\d+)-P(\d+)$/i', (string)$r['code'], $m)) { $rack = (int)$m[1]; $pol = (int)$m[2]; }
            $seq[] = ['id' => (int)$r['id'],
                'k' => sprintf('%04d-%03d-%03d-%s', $rack, $pol, strlen((string)$r['code']), (string)$r['code'])];
        }
        usort($seq, fn($a, $b) => strcmp($a['k'], $b['k']));
        return array_column($seq, 'id');
    } catch (Throwable $e) {
        error_log('skladWalkSequence: ' . $e->getMessage());
        return [];
    }
}

/**
 * Sklad při změně stavu zakázky (dokončení = odečíst díly, vrácení = přičíst).
 *
 * NEDOSTATEK ZÁSOBY NESMÍ ZASTAVIT ZMĚNU STAVU. Zařízení je fyzicky opravené a
 * vydané — když se díl zapomněl naskladnit, je to chyba evidence, ne důvod
 * nepustit zakázku do stavu „Vydáno" (dřív změna stavu spadla na anglické
 * databázové hlášce a neuložilo se vůbec nic).
 *
 * Proto se u dokončení odečítá PLNÉ množství i do záporu, ne jen „co jde":
 * částečný odečet by rozbil evidenci, protože pozdější vrácení zakázky ze stavu
 * „hotovo" vrací celé množství podle order_items — z 1 odečteného kusu by se
 * vrátily 3 a ve skladu by vznikly kusy, které nikdy neexistovaly. Záporný stav
 * je navíc ve skladu vidět a naskladněním se sám srovná na správné číslo.
 *
 * Vrací seznam českých upozornění pro obsluhu (prázdný = vše v pořádku).
 */
function processOrderInventoryChange($order_id, $is_finishing, $was_finished): array {
    global $pdo;
    ensureOrderItemStockFlag();

    $warnings = [];
    // Položky vydané přes QR (stock_deducted=1) jsou už fyzicky odečtené —
    // dokončení/vrácení zakázky s nimi nehýbe (fyzickou pravdu drží QR pohyby).
    $sql = 'SELECT oi.inventory_id, oi.quantity, i.part_name, i.quantity AS stock
            FROM order_items oi
            LEFT JOIN inventory i ON i.id = oi.inventory_id
            WHERE oi.order_id = ? AND oi.inventory_id IS NOT NULL AND COALESCE(oi.stock_deducted, 0) = 0';

    if (!$was_finished && $is_finishing) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$order_id]);
        // vlastní UPDATE místo changeInventoryQuantity(): ta při nedostatku
        // vyhodí výjimku a shodila by celou změnu stavu
        $upd = $pdo->prepare('UPDATE inventory SET quantity = quantity - ? WHERE id = ?');
        foreach ($stmt->fetchAll() as $item) {
            $need = (int)$item['quantity'];
            if ($need <= 0) { continue; }
            $name = trim((string)($item['part_name'] ?? '')) ?: ('díl #' . (int)$item['inventory_id']);
            if ($item['stock'] === null) {
                // karta dílu ve skladu už neexistuje (smazaná) — není co odečítat
                $warnings[] = 'Díl „' . $name . '" už není ve skladu evidovaný — zakázka je uložená, sklad zkontroluj ručně.';
                continue;
            }
            // I samotný odpis smí selhat (např. jiná definice sloupce na starší
            // instalaci) — ani to nesmí shodit změnu stavu, jen se to nahlásí.
            try {
                $upd->execute([$need, (int)$item['inventory_id']]);
            } catch (Throwable $e) {
                error_log('processOrderInventoryChange (odpis): ' . $e->getMessage());
                $warnings[] = 'Díl „' . $name . '" se nepodařilo odepsat ze skladu — zakázka je uložená, sklad srovnej ručně.';
                continue;
            }
            // Skutečný stav AŽ PO odpisu: hodnota načtená před ním je při souběhu
            // dvou dokončených zakázek se stejným dílem zastaralá a minus by se
            // tiše propásl (obě by viděly „ještě to bylo skladem").
            $before = (int)$item['stock'];
            $after = null;
            try {
                $qs = $pdo->prepare("SELECT quantity FROM inventory WHERE id = ?");
                $qs->execute([(int)$item['inventory_id']]);
                $qv = $qs->fetchColumn();
                if ($qv !== false) { $after = (int)$qv; }
            } catch (Throwable $e) { /* zůstane odhad podle $before */ }
            if ($after !== null && $after < 0) {
                $chibi_real = -$after;
                $warnings[] = 'Díl „' . $name . '" nebyl celý skladem (chybí ' . $chibi_real
                    . ' ks) — zakázka je uložená, sklad doplň naskladněním.';
                crmAuditLog('inventory.shortage', [
                    'entity_type' => 'order', 'entity_id' => (int)$order_id,
                    'summary' => 'Zakázka dokončena bez zásoby: ' . $name . ' — odepsáno ' . $need
                        . ' ks, stav skladu po odpisu ' . $after . ' ks.',
                ]);
            } elseif ($after === null && $before < $need) {
                $chibi = $need - max(0, $before);
                $warnings[] = 'Díl „' . $name . '" nebyl celý skladem (chybí ' . $chibi
                    . ' ks) — zakázka je uložená, sklad doplň naskladněním.';
                crmAuditLog('inventory.shortage', [
                    'entity_type' => 'order', 'entity_id' => (int)$order_id,
                    'summary' => 'Zakázka dokončena bez zásoby: ' . $name . ' — odepsáno ' . $need
                        . ' ks, skladem bylo ' . $before . ' ks (stav jde do minusu).',
                    'details' => ['inventory_id' => (int)$item['inventory_id'], 'pozadovano' => $need, 'skladem' => $before],
                ]);
            }
        }
    } elseif ($was_finished && !$is_finishing) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$order_id]);
        // vrácení stav jen zvyšuje — nic tu selhat nemůže
        $upd = $pdo->prepare('UPDATE inventory SET quantity = quantity + ? WHERE id = ?');
        foreach ($stmt->fetchAll() as $item) {
            $qty = (int)$item['quantity'];
            if ($qty <= 0) { continue; }
            $upd->execute([$qty, (int)$item['inventory_id']]);
        }
    }
    return $warnings;
}

/** URL uvítacího zvuku zaměstnance (uploads/greetings/<username>.<ext>), null pokud není nahraný. */
function loginGreetingUrl(string $username): ?string
{
    $slug = preg_replace('/[^a-zA-Z0-9._-]/', '_', trim($username));
    if ($slug === '') { return null; }
    foreach (['mp3', 'm4a', 'wav', 'ogg'] as $ext) {
        if (is_file(__DIR__ . '/../uploads/greetings/' . $slug . '.' . $ext)) {
            return 'uploads/greetings/' . $slug . '.' . $ext;
        }
    }
    return null;
}

/* ============================================================
   HLÍDÁNÍ ZAKÁZEK BEZ POHYBU (dim efekt řádků v seznamech)
   „Bez pohybu" = od poslední změny stavu NEBO jakékoli úpravy
   zakázky (updated_at) — cokoli novějšího. Limity v hodinách:
   [pomalé dýchání, rychlé dýchání|null].
   ============================================================ */
function getOrderStaleThresholds(): array
{
    return [
        'Přijato' => [1, 2],
        'V opravě' => [1, 2],
        'V opravě - v externím servisu' => [24, null],
        'V opravě - v autorizovaném servisu' => [48, null],
        'Čeká na díl' => [1, 12],
        'Vydáno - čeká na platbu' => [24, null],
        // legacy ekvivalenty (staré zakázky si zaslouží stejnou pozornost)
        'V opravě zák. desky' => [1, 2],
        'V externím servisu' => [24, null],
        'V aut. servisu' => [48, null],
    ];
}

/** Vrátí 'fast' | 'slow' | null podle stavu a doby bez pohybu. */
function getOrderStaleLevel(string $status, int $secondsSinceActivity): ?string
{
    $thresholds = getOrderStaleThresholds()[$status] ?? null;
    if (!$thresholds || $secondsSinceActivity <= 0) { return null; }
    [$slowH, $fastH] = $thresholds;
    $hours = $secondsSinceActivity / 3600;
    if ($fastH !== null && $hours >= $fastH) { return 'fast'; }
    if ($hours >= $slowH) { return 'slow'; }
    return null;
}

/** Sekundy bez pohybu z řádku zakázky (potřebuje last_status_change z dotazu, jinak updated_at/created_at). */
function orderStaleSeconds(array $order): int
{
    $candidates = [];
    foreach (['last_status_change', 'updated_at', 'created_at'] as $col) {
        if (!empty($order[$col])) { $candidates[] = strtotime((string)$order[$col]); }
    }
    $last = $candidates ? max($candidates) : null;
    return $last ? max(0, time() - $last) : 0;
}

/** Doplní do tabulky `complaints` sloupce pro klientský portál (idempotentně,
 *  bez migrace — funguje i na starších instalacích). Volá se před prací s reklamacemi.
 *  - order_id / order_code : napojení reklamace na konkrétní zakázku
 *  - source                : 'client' = založeno z klientské sekce, jinak 'staff'
 *  - updated_at            : bump při editaci
 *  - staff_ack_at          : kdy technik/manažer poprvé zareagoval (uvolní „připíchnutí" nahoře) */
function ensureComplaintsClientColumns(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM complaints")->fetchAll(PDO::FETCH_COLUMN);
        if (!$cols) return;
        $add = [];
        if (!in_array('order_id', $cols, true))     $add[] = "ADD COLUMN `order_id` INT(11) NULL";
        if (!in_array('order_code', $cols, true))   $add[] = "ADD COLUMN `order_code` VARCHAR(30) NULL";
        if (!in_array('source', $cols, true))       $add[] = "ADD COLUMN `source` VARCHAR(20) NOT NULL DEFAULT 'staff'";
        if (!in_array('updated_at', $cols, true))   $add[] = "ADD COLUMN `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP";
        if (!in_array('staff_ack_at', $cols, true)) $add[] = "ADD COLUMN `staff_ack_at` TIMESTAMP NULL DEFAULT NULL";
        if ($add) {
            $pdo->exec("ALTER TABLE `complaints` " . implode(', ', $add));
        }
    } catch (Throwable $e) {
        // starší DB / chybějící oprávnění — reklamace fungují i bez těchto sloupců
    }
}

/** True = reklamace založená klientem, na kterou zatím nikdo ze servisu nereagoval
 *  (drží se nahoře v seznamu + pulzuje, dokud technik/manažer nezmění stav). */
function complaintIsNewFromClient(array $row): bool
{
    return ($row['source'] ?? '') === 'client' && empty($row['staff_ack_at']);
}

/** Doplní do `complaints` sloupce pro práci s reklamací jako se zakázkou
 *  (idempotentně, bez migrace — vzor ensureComplaintsClientColumns):
 *  - technician_id   : technik, který si reklamaci převzal / dostal přiřazenou
 *  - resolution_text : řešení / závěr technika (tiskne se ve vyrozumění)
 *  - resolved_at     : kdy byl závěr zapsán
 *  - resolved_by     : kdo závěr zapsal (jméno natvrdo — přežije smazání účtu) */
function ensureComplaintsWorkflowColumns(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM complaints")->fetchAll(PDO::FETCH_COLUMN);
        if (!$cols) return;
        $add = [];
        if (!in_array('technician_id', $cols, true))   $add[] = "ADD COLUMN `technician_id` INT(11) NULL DEFAULT NULL";
        if (!in_array('resolution_text', $cols, true)) $add[] = "ADD COLUMN `resolution_text` TEXT NULL";
        if (!in_array('resolved_at', $cols, true))     $add[] = "ADD COLUMN `resolved_at` DATETIME NULL DEFAULT NULL";
        if (!in_array('resolved_by', $cols, true))     $add[] = "ADD COLUMN `resolved_by` VARCHAR(100) NULL DEFAULT NULL";
        if ($add) {
            $pdo->exec("ALTER TABLE `complaints` " . implode(', ', $add));
        }
    } catch (Throwable $e) {
        error_log('ensureComplaintsWorkflowColumns: ' . $e->getMessage());
    }
}

/** Sloupce pro zákonné náležitosti reklamace (§ 19 zák. č. 634/1992 Sb.):
 *  - requested_resolution : požadovaný způsob vyřízení (oprava/výměna/vrácení peněz…)
 *  - received_by          : kdo reklamaci přijal (jméno natvrdo — přežije smazání účtu)
 *  - purchase_date        : datum zakoupení/původní opravy dle dokladu
 *  - resolution_method    : skutečný způsob vyřízení (tiskne se v potvrzení o vyřízení)
 *  Při PRVNÍM přidání sloupců proběhne backfill: starší záznamy měly „Požadavek: …",
 *  „Zakoupeno: …" a „Doklad/zakázka: …" nalepené v textu důvodu — vytáhnou se do
 *  sloupců a důvod se vyčistí (přesně to, co v seznamu vypadalo jako guláš). */
function ensureComplaintsLegalColumns(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM complaints")->fetchAll(PDO::FETCH_COLUMN);
        if (!$cols) return;
        $add = [];
        $needBackfill = !in_array('requested_resolution', $cols, true);
        if ($needBackfill)                                    $add[] = "ADD COLUMN `requested_resolution` VARCHAR(60) NULL";
        if (!in_array('received_by', $cols, true))            $add[] = "ADD COLUMN `received_by` VARCHAR(100) NULL";
        if (!in_array('purchase_date', $cols, true))          $add[] = "ADD COLUMN `purchase_date` DATE NULL";
        if (!in_array('resolution_method', $cols, true))      $add[] = "ADD COLUMN `resolution_method` VARCHAR(60) NULL";
        if ($add) $pdo->exec("ALTER TABLE `complaints` " . implode(', ', $add));

        if ($needBackfill) {
            $rows = $pdo->query("SELECT id, complaint_reason, order_code, order_id, purchase_date FROM complaints
                                  WHERE complaint_reason LIKE '%Požadavek:%' OR complaint_reason LIKE '%Doklad/zakázka:%' OR complaint_reason LIKE '%Zakoupeno:%'")
                        ->fetchAll(PDO::FETCH_ASSOC);
            $upd = $pdo->prepare("UPDATE complaints SET complaint_reason = ?, requested_resolution = COALESCE(requested_resolution, ?),
                                      purchase_date = COALESCE(purchase_date, ?), order_code = COALESCE(order_code, ?), order_id = COALESCE(order_id, ?)
                                  WHERE id = ?");
            $findOrder = $pdo->prepare("SELECT id FROM orders WHERE order_code = ? LIMIT 1");
            foreach ($rows as $r) {
                $reason = (string)$r['complaint_reason'];
                $req = $pd = $oc = null;
                if (preg_match('/Požadavek:\s*([^·\n]+)/u', $reason, $m))       $req = trim($m[1]);
                if (preg_match('/Zakoupeno:\s*(\d{1,2})\.(\d{1,2})\.(\d{4})/u', $reason, $m)) $pd = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
                if (preg_match('/Doklad\/zakázka:\s*(?:Zakázka\s*)?([A-Za-z0-9-]+)/u', $reason, $m)) $oc = trim($m[1]);
                // odřízni řádek s extras (začíná „Požadavek:" / „Zakoupeno:" / „Doklad/zakázka:")
                $clean = preg_replace('/\n?(Požadavek|Zakoupeno|Doklad\/zakázka):.*$/usD', '', $reason);
                $clean = trim((string)$clean) !== '' ? trim((string)$clean) : $reason;
                $oid = null;
                if ($oc !== null && empty($r['order_id'])) {
                    try { $findOrder->execute([$oc]); $oid = (int)$findOrder->fetchColumn() ?: null; } catch (Throwable $e) {}
                }
                $upd->execute([$clean, $req, $pd, $oc, $oid, (int)$r['id']]);
            }
        }
    } catch (Throwable $e) {
        error_log('ensureComplaintsLegalColumns: ' . $e->getMessage());
    }
}

/** Zákonná lhůta vyřízení reklamace: 30 dnů od uplatnění (spotřebitel). */
function complaintDeadline(array $c): ?DateTimeImmutable
{
    if (empty($c['created_at'])) return null;
    try { return (new DateTimeImmutable((string)$c['created_at']))->modify('+30 days'); }
    catch (Throwable $e) { return null; }
}

/** Skeny poslané z mobilní appky na „recepci" (MacBook/PC s režimem recepce).
 *  iPhone naskenuje kód → POST api/station_scan.php → zařízení stejné pobočky
 *  v režimu recepce si sken vyzvedne pollingem a samo otevře zakázku/hledání.
 *  delivered_at = claim (vyzvedne jen první posluchač, ať se neotvírá dvakrát). */
function ensureStationScansTable(PDO $pdo): void
{
    static $done = false;
    if ($done || $pdo->inTransaction()) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `station_scans` (
            `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `branch_id`    INT(11)      NOT NULL,
            `code`         VARCHAR(120) NOT NULL,
            `sent_by`      VARCHAR(100) NULL DEFAULT NULL,
            `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `delivered_at` TIMESTAMP    NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_branch_id` (`branch_id`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('ensureStationScansTable: ' . $e->getMessage()); }
}

/** Tabulka příloh reklamace nahrávaných z detailu (fotky/PDF) — analogie
 *  order_attachments u zakázek. Starší fotky z založení žijí v complaint_attachments;
 *  obě sady slévá crmGetComplaintMedia(). Soubory: uploads/complaints/<id>/. */
function ensureComplaintMediaTable(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    // DDL nikdy uvnitř transakce (implicitní COMMIT v MariaDB) — zkusí se příště
    if ($pdo->inTransaction()) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `complaint_media` (
            `id`           INT(11)      NOT NULL AUTO_INCREMENT,
            `complaint_id` INT(11)      NOT NULL,
            `file_path`    VARCHAR(255) NOT NULL,
            `file_type`    VARCHAR(100) DEFAULT NULL,
            `file_name`    VARCHAR(255) DEFAULT NULL,
            `uploaded_by`  VARCHAR(100) DEFAULT NULL,
            `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `complaint_id` (`complaint_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ensureComplaintMediaTable: ' . $e->getMessage());
    }
}

/** Vedení reklamací (mazání příloh, přeřazení technika) = admin / Boss / manažer.
 *  Prohlížet, převzít a řešit reklamaci smí každý přihlášený zaměstnanec. */
function crmComplaintCanManage(): bool
{
    return hasPermission('admin_access') || in_array(getCurrentStaffRole(), ['boss', 'manager'], true);
}

/** Jméno přihlášeného zaměstnance pro zápis natvrdo (resolved_by, uploaded_by). */
function crmStaffDisplayName(): string
{
    $name = trim((string)($_SESSION['full_name'] ?? ''));
    if ($name !== '') return $name;
    if (!empty($_SESSION['username'])) return (string)$_SESSION['username'];
    if (!empty($_SESSION['tech_id'])) return 'Technik #' . (int)$_SESSION['tech_id'];
    return 'Systém';
}

/** Procesor pro CENOVKU — bez ročníku a bez zbytečného „Apple" (přání majitele 25.8.):
 *  „Apple M1 Pro (2021)" → „M1 Pro", „Intel Core i7 (1. generace / 2010)" →
 *  „Intel Core i7 (1. generace)". Generace a kódová jména Intelu/AMD zůstávají —
 *  ta na štítku nesou informaci, ročník ne. */
function afxLabelProcessorShort(string $processor): string {
    $p = trim($processor);
    if ($p === '') { return ''; }
    // ročník v závorce úplně pryč: „(2021)", „(2025+)", „(2020/2021)"
    $p = preg_replace('/\s*\((?:19|20)\d{2}(?:\s*[+\/-]\s*(?:19|20)?\d{2,4})?\+?\)/u', '', $p) ?? $p;
    // ročník uvnitř složené závorky: „(1. generace / 2010)" → „(1. generace)"
    $p = preg_replace('/\s*[\/,]\s*(?:19|20)\d{2}(?=\s*\))/u', '', $p) ?? $p;
    // kódové jméno Intelu/AMD („/ Broadwell") se na 62mm cenovku nevejde a jen
    // by se uřízlo — generace nese tutéž informaci, ta zůstává
    $p = preg_replace('/\s*\(\s*(\d+\.\s*generace)\s*\/[^)]*\)/u', ' ($1)', $p) ?? $p;
    // „Apple" před čipem je na štítku Applu nadbytečné (M1 Pro, A18 Pro…)
    $p = preg_replace('/^Apple\s+(?=[MA]\d)/u', '', $p) ?? $p;
    return trim(preg_replace('/\s{2,}/u', ' ', $p) ?? $p);
}

/* ── NÁVŠTĚVNOST WEBŮ (v3.58.0) ────────────────────────────────────────────
   Vlastní počítadlo pro applefix.cz a applefix.click — bez cookies a bez
   ukládání IP: unikátní návštěvník = otisk (IP+prohlížeč) osolený TAJEMSTVÍM
   PLATNÝM JEN PRO DANÝ DEN, takže se návštěvy nedají spojovat napříč dny.
   Sběr: veřejný api/hit.php (1×1 pixel), zobrazení: dlaždice na Nástěnce. */

const AFX_WEB_SITES = ['cz' => 'applefix.cz', 'click' => 'applefix.click'];

function ensureWebVisitsSchema(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    if ($pdo->inTransaction()) { return; }
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS web_visits (
            id INT AUTO_INCREMENT PRIMARY KEY,
            site VARCHAR(16) NOT NULL,
            visit_date DATE NOT NULL,
            hits INT NOT NULL DEFAULT 0,
            visitors INT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_site_date (site, visit_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // jen pro odlišení unikátních návštěvníků v rámci dne; starší se mažou
        $pdo->exec("CREATE TABLE IF NOT EXISTS web_visit_uniques (
            visit_date DATE NOT NULL,
            site VARCHAR(16) NOT NULL,
            visitor_hash CHAR(32) NOT NULL,
            PRIMARY KEY (visit_date, site, visitor_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('ensureWebVisitsSchema: ' . $e->getMessage()); }
}

/** Denní sůl pro otisk návštěvníka — mění se každý den, nikam se neukládá. */
function afxWebVisitSalt(string $day): string {
    $secret = (string)get_setting('web_visit_secret', '');
    if ($secret === '') {
        try {
            $secret = bin2hex(random_bytes(16));
            set_setting('web_visit_secret', $secret);
        } catch (Throwable $e) { $secret = 'afx-fallback'; }
    }
    return hash('sha256', $secret . '|' . $day);
}

/** Je to robot? Ty se do návštěvnosti nepočítají. */
function afxWebVisitIsBot(string $ua): bool {
    if ($ua === '') { return true; }   // beacon bez prohlížeče = skript
    $u = strtolower($ua);
    foreach (['bot', 'crawl', 'spider', 'slurp', 'facebookexternalhit', 'preview', 'monitor',
              'uptime', 'pingdom', 'headless', 'curl/', 'wget', 'python-requests', 'go-http',
              'lighthouse', 'ahrefs', 'semrush', 'screaming', 'yandex', 'bingpreview'] as $needle) {
        if (str_contains($u, $needle)) { return true; }
    }
    return false;
}

/** Denní přehled návštěvnosti pro dlaždice/graf: [site => [datum => [hits, visitors]]]. */
function afxWebVisitStats(int $days = 14): array {
    global $pdo;
    ensureWebVisitsSchema();
    $out = [];
    try {
        $st = $pdo->prepare("SELECT site, visit_date, hits, visitors FROM web_visits
            WHERE visit_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY) ORDER BY visit_date ASC");
        $st->execute([max(1, min(120, $days))]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['site']][(string)$r['visit_date']] = [
                'hits' => (int)$r['hits'], 'visitors' => (int)$r['visitors'],
            ];
        }
    } catch (Throwable $e) { error_log('afxWebVisitStats: ' . $e->getMessage()); }
    return $out;
}

/** Stav reklamace v jazyce klienta. Číselník je pevný (api/update_complaint_status.php),
 *  takže stačí mapa na jazykové klíče; neznámý stav se vrátí, jak je v DB. */
function crmClientComplaintStatusLabel(string $status): string
{
    $map = [
        'Přijato' => 'cmpl_st_received',
        'V řešení' => 'cmpl_st_in_progress',
        'Čeká na zákazníka' => 'cmpl_st_waiting_customer',
        'Vyřízeno' => 'cmpl_st_resolved',
        'Zamítnuto' => 'cmpl_st_rejected',
    ];
    $key = $map[trim($status)] ?? '';
    if ($key === '') { return $status; }
    $t = __($key);
    return ($t === '' || $t === $key) ? $status : $t;
}

/** MIME typ přílohy — dopočítá se z přípony, když ho DB nemá.
 *  HEIC schválně NEplatí za zobrazitelný obrázek: prohlížeče mimo Apple ho neumí
 *  a v <img> by z něj byl rozbitý rámeček (i na tištěném protokolu). */
function crmComplaintMediaType(array $row): string
{
    $t = strtolower(trim((string)($row['file_type'] ?? '')));
    if ($t === '') {
        $ext = strtolower((string)pathinfo((string)($row['file_path'] ?? ''), PATHINFO_EXTENSION));
        if ($ext === 'jpg') { $ext = 'jpeg'; }
        if (in_array($ext, ['jpeg', 'png', 'gif', 'webp', 'heic', 'heif'], true)) { $t = 'image/' . $ext; }
        elseif ($ext === 'pdf') { $t = 'application/pdf'; }
        elseif (in_array($ext, ['mp4', 'mov', 'webm'], true)) { $t = 'video/' . $ext; }
    }
    if ($t === 'image/jpg') { $t = 'image/jpeg'; }
    return $t;
}

/** Jde příloha vykreslit jako <img> v prohlížeči i v tisku? (HEIC ne — viz výš) */
function crmComplaintMediaIsViewableImage(array $row): bool
{
    $t = crmComplaintMediaType($row);
    return in_array($t, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
}

/** Přílohy VÍC reklamací najednou (klientský portál): stejné slévání obou tabulek
 *  jako crmGetComplaintMedia, ale 2 dotazy celkem místo 2 na každou reklamaci.
 *  Vrací [complaint_id => [řádky…]] seřazené od nejstarší. */
function crmGetComplaintMediaBatch(PDO $pdo, array $complaintIds): array
{
    $ids = array_values(array_unique(array_map('intval', $complaintIds)));
    $ids = array_values(array_filter($ids, static fn($i) => $i > 0));
    if (!$ids) { return []; }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    foreach ([['complaint_media', 'media'], ['complaint_attachments', 'attachment']] as [$tbl, $src]) {
        try {
            $st = $pdo->prepare("SELECT id, complaint_id, file_path, file_type, file_name, created_at
                                 FROM `$tbl` WHERE complaint_id IN ($ph) ORDER BY id ASC");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (trim((string)($r['file_path'] ?? '')) === '') { continue; }
                $r['src'] = $src;
                $r['file_type'] = crmComplaintMediaType($r);
                $out[(int)$r['complaint_id']][] = $r;
            }
        } catch (Throwable $e) { /* starší instalace bez tabulky */ }
    }
    foreach ($out as $cid => $rows) {
        usort($rows, static fn(array $a, array $b): int => strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? '')));
        $out[$cid] = $rows;
    }
    return $out;
}

/** Všechny přílohy reklamace: nové z detailu (complaint_media, src='media')
 *  + fotky z založení (complaint_attachments, src='attachment'), seřazené od nejstarší. */
function crmGetComplaintMedia(PDO $pdo, int $complaintId): array
{
    $out = [];
    try {
        ensureComplaintMediaTable($pdo);
        $st = $pdo->prepare("SELECT id, file_path, file_type, file_name, uploaded_by, created_at
                             FROM complaint_media WHERE complaint_id = ? ORDER BY id ASC");
        $st->execute([$complaintId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $r['src'] = 'media'; $out[] = $r; }
    } catch (Throwable $e) { /* bez nových příloh */ }
    try {
        $st = $pdo->prepare("SELECT id, file_path, file_type, file_name, created_at
                             FROM complaint_attachments WHERE complaint_id = ? ORDER BY id ASC");
        $st->execute([$complaintId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $r['src'] = 'attachment'; $r['uploaded_by'] = null; $out[] = $r; }
    } catch (Throwable $e) { /* starší instalace bez tabulky */ }
    usort($out, static function (array $a, array $b): int {
        return strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? ''));
    });
    return $out;
}

/** Pošle klientovi VYROZUMĚNÍ o vyřízení reklamace e-mailem (HTML =
 *  print_complaint_result.php v embed módu vč. fotek jako data: URI).
 *  Vrací [ok, chyba, skutečný_příjemce] — vzor crmSendOrderSheetEmail. */
function crmSendComplaintResultEmail(int $complaintId, ?string $toOverride = null): array
{
    global $pdo;
    ensureComplaintsClientColumns($pdo);
    ensureComplaintsWorkflowColumns($pdo);
    $st = $pdo->prepare("SELECT c.*, cu.first_name, cu.last_name, cu.phone AS cust_phone, cu.email, cu.address, cu.preferred_language
                         FROM complaints c
                         LEFT JOIN customers cu ON cu.id = c.customer_id
                         WHERE c.id = ?");
    $st->execute([$complaintId]);
    $complaint = $st->fetch();
    if (!$complaint) { return [false, 'Reklamace nenalezena.', '']; }

    $to = trim((string)($toOverride ?? $complaint['email'] ?? ''));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return [false, 'Klient nemá platný e-mail.', $to];
    }
    if (trim((string)($complaint['resolution_text'] ?? '')) === '') {
        return [false, 'Nejdřív vyplň a ulož řešení / závěr technika.', $to];
    }

    $complaintMedia = crmGetComplaintMedia($pdo, $complaintId);

    $target_lang = crmCustomerDocLang($complaint['preferred_language'] ?? 'cs');
    // ⚠️ _l() v šabloně čte `global $target_lang` — include tady běží UVNITŘ funkce,
    // takže lokální proměnná do globálu nedoteče a tělo e-mailu by spadlo do jazyka
    // přihlášeného zaměstnance (stejná past jako u zakázkového listu, oprava v2.7.5).
    $GLOBALS['target_lang'] = $target_lang;
    $__EMAIL_MODE = true;
    if (!defined('COMPLAINT_RESULT_EMBED')) { define('COMPLAINT_RESULT_EMBED', true); }
    ob_start();
    include __DIR__ . '/../print_complaint_result.php';
    $html = ob_get_clean();

    $subject = (get_setting('company_name', 'AppleFix')) . ' — ' . __('cmpl_result_doc_title', $target_lang) . ' ' . (string)$complaint['complaint_code'];
    [$__sok, $__smsg] = smtpSendMail($to, $subject, $html);
    if ($__sok) {
        crmAuditLog('complaint.result_email', [
            'entity_type' => 'complaint', 'entity_id' => $complaintId,
            'entity_label' => (string)$complaint['complaint_code'],
            'summary' => 'Vyrozumění o reklamaci ' . $complaint['complaint_code'] . ' odesláno na ' . $to,
        ]);
    }
    // 3. prvek = skutečná adresa příjemce, ať ji UI může zobrazit („Odesláno na …").
    return [$__sok, $__smsg, $to];
}

/** Tabulka pro popup „nová přidělená zakázka" (per technik, doručí se pollingem). */
function ensureTechPopupTable(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `tech_assignment_popups` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `technician_id` INT(11) NOT NULL,
                `order_id` INT(11) NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `seen_at` TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `tech_unseen` (`technician_id`, `seen_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) { /* best-effort */ }
}

/** Zařadí technikovi popup o nově přidělené zakázce (bez duplicit, dokud si ho nepřevezme). */
function crmEnqueueTechAssignmentPopup(int $techId, int $orderId): void
{
    global $pdo;
    if ($techId <= 0 || $orderId <= 0 || !isset($pdo)) return;
    try {
        ensureTechPopupTable($pdo);
        $chk = $pdo->prepare("SELECT id FROM tech_assignment_popups WHERE technician_id = ? AND order_id = ? AND seen_at IS NULL LIMIT 1");
        $chk->execute([$techId, $orderId]);
        if ($chk->fetchColumn()) return; // už čeká nezobrazený popup
        $pdo->prepare("INSERT INTO tech_assignment_popups (technician_id, order_id) VALUES (?, ?)")->execute([$techId, $orderId]);
    } catch (Throwable $e) { /* best-effort — nesmí shodit změnu zakázky */ }
}

/** Naskenovaný kód → kandidáti (řeší CZ QWERTZ: číslice↔háčky, "-"→"=" a Y↔Z, i nekonzistentní přepis).
 *  Vrací unikátní varianty VELKÝMI písmeny, jen znaky [0-9A-Z-]. */
function scanNormalizeCandidates(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') return [];
    $mapDigits = ['+'=>'1','ě'=>'2','š'=>'3','č'=>'4','ř'=>'5','ž'=>'6','ý'=>'7','á'=>'8','í'=>'9','é'=>'0',
                  'Ě'=>'2','Š'=>'3','Č'=>'4','Ř'=>'5','Ž'=>'6','Ý'=>'7','Á'=>'8','Í'=>'9','É'=>'0'];
    $mapSymbols = ['='=>'-'];
    $mapYZ     = ['y'=>'z','z'=>'y','Y'=>'Z','Z'=>'Y'];
    $variants = [
        $raw,                                 // jak přišlo
        strtr($raw, $mapSymbols),             // česká klávesnice: US "-" přijde jako "="
        strtr($raw, $mapDigits),              // háčky→číslice
        strtr($raw, $mapDigits + $mapSymbols),
        strtr($raw, $mapYZ),                  // jen Y↔Z
        strtr($raw, $mapSymbols + $mapYZ),
        strtr($raw, $mapDigits + $mapSymbols + $mapYZ), // plný demangle
    ];
    $out = [];
    foreach ($variants as $v) {
        $v = strtoupper(preg_replace('/[^0-9A-Za-z\-]/u', '', $v));
        if ($v !== '' && !in_array($v, $out, true)) $out[] = $v;
    }
    return $out;
}

/** Přeloží naskenovaný kód na ID zakázky (zkusí víc variant demanglingu + holé číselné ID). null = nenalezeno. */
function resolveScannedOrderId(PDO $pdo, string $raw): ?int
{
    $cands = scanNormalizeCandidates($raw);
    if (!$cands) return null;
    ensureOrdersSourceColumn();   // legacy_code — QR/čárové kódy ze starých papírů musí najít zakázku i po přečíslování
    try {
        $in = implode(',', array_fill(0, count($cands), '?'));
        $st = $pdo->prepare("SELECT id FROM orders WHERE order_code IN ($in) ORDER BY id DESC LIMIT 1");
        $st->execute($cands);
        $id = $st->fetchColumn();
        if ($id) return (int)$id;
        // Stará čísla přečíslovaných zakázek (papír/QR ze zakazkovylist.cz)
        $st = $pdo->prepare("SELECT id FROM orders WHERE legacy_code IN ($in) ORDER BY id DESC LIMIT 1");
        $st->execute($cands);
        $id = $st->fetchColumn();
        if ($id) return (int)$id;
    } catch (Throwable $e) { /* ignore */ }
    foreach ($cands as $c) {
        if (ctype_digit($c)) {
            try {
                $st = $pdo->prepare("SELECT id FROM orders WHERE id = ? LIMIT 1");
                $st->execute([(int)$c]);
                $id = $st->fetchColumn();
                if ($id) return (int)$id;
            } catch (Throwable $e) { /* ignore */ }
        }
    }
    return null;
}

/**
 * Naskenovaný kód KUSU ZE SKLADU (v4.9.10) — čárový kód na cenovce nese product_code
 * (SN / IMEI / AFX-…). Přesná shoda bez ohledu na velikost písmen, i pro přepis české
 * klávesnice (scanNormalizeCandidates). Přednost má kus skladem, pak nejnovější.
 * Vrací URL Skladu → Produkty s otevřeným detailem kusu, nebo null.
 */
function crmScannedProductUrl(PDO $pdo, string $raw): ?string
{
    $cands = array_values(array_unique(array_filter(array_map(
        static fn($c) => strtoupper(trim((string)$c)), scanNormalizeCandidates($raw)),
        static fn($c) => strlen($c) >= 4)));
    if (!$cands) { return null; }
    try {
        $in = implode(',', array_fill(0, count($cands), '?'));
        $st = $pdo->prepare("SELECT id, product_code, branch_id, COALESCE(is_vykup, 0) AS is_vykup, catalog_kind
                             FROM products WHERE UPPER(product_code) IN ($in)
                             ORDER BY (stock_qty > 0) DESC, id DESC LIMIT 1");
        $st->execute($cands);
        $p = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return null; }
    if (!$p) { return null; }
    $q = ['branch' => (int)($p['branch_id'] ?? 0) ?: null, 'search' => (string)$p['product_code'], 'open' => (int)$p['id']];
    if ((int)$p['is_vykup'] === 1) { $q['cat'] = 'vykupy'; }
    elseif ((string)($p['catalog_kind'] ?? '') === 'component') { $q['cat'] = 'komponenty'; }
    return 'products.php?' . http_build_query(array_filter($q, static fn($v) => $v !== null));
}

/** Doplní sloupce pro notifikaci „připraveno k vyzvednutí" (idempotentně, bez migrace):
 *  orders.pickup_notified_at (guard proti opakovanému odeslání) + branches.opening_hours. */
function ensurePickupReadyColumns(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $oc = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
        if ($oc && !in_array('pickup_notified_at', $oc, true)) {
            $pdo->exec("ALTER TABLE `orders` ADD COLUMN `pickup_notified_at` TIMESTAMP NULL DEFAULT NULL");
        }
        $bc = $pdo->query("SHOW COLUMNS FROM branches")->fetchAll(PDO::FETCH_COLUMN);
        if ($bc && !in_array('opening_hours', $bc, true)) {
            $pdo->exec("ALTER TABLE `branches` ADD COLUMN `opening_hours` VARCHAR(255) NULL DEFAULT NULL");
        }
        if ($bc && !in_array('contact_phone', $bc, true)) {
            $pdo->exec("ALTER TABLE `branches` ADD COLUMN `contact_phone` VARCHAR(32) NULL DEFAULT NULL");
        }
        if ($bc && !in_array('contact_email', $bc, true)) {
            $pdo->exec("ALTER TABLE `branches` ADD COLUMN `contact_email` VARCHAR(128) NULL DEFAULT NULL");
        }

        // Předvyplnit kontakty poboček dle applefix.cz (jen PRÁZDNÁ pole — ruční úpravy se nepřepisují)
        $defaultHours = "Po – Út: 10:00 – 20:00\nSt – Pá: 10:00 – 18:00\nSo – Ne: po domluvě";
        foreach ($pdo->query("SELECT id, code, name, address, opening_hours, contact_phone, contact_email FROM branches")->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $key = mb_strtolower(($b['name'] ?? '') . ' ' . ($b['code'] ?? ''), 'UTF-8');
            $def = null;
            if (str_contains($key, 'karl')) {
                $def = ['phone' => '+420 704 011 939', 'email' => 'info@applefix.cz',
                        'addr' => "Křižíkova 177/29\n186 00 Praha 8 – Karlín"];
            } elseif (str_contains($key, 'růže') || str_contains($key, 'ruze') || str_contains($key, 'příkop') || str_contains($key, 'prikop') || str_contains($key, 'václav') || str_contains($key, 'vaclav')) {
                $def = ['phone' => '+420 705 926 236', 'email' => 'cerna-ruze@applefix.cz',
                        'addr' => "Na Příkopě 853\n110 00 Praha 1 – Nové Město"];
            }
            if (!$def) { continue; }
            $upd = [];
            $par = [];
            if (trim((string)$b['contact_phone']) === '') { $upd[] = 'contact_phone = ?'; $par[] = $def['phone']; }
            if (trim((string)$b['contact_email']) === '') { $upd[] = 'contact_email = ?'; $par[] = $def['email']; }
            if (trim((string)$b['address']) === '')       { $upd[] = 'address = ?';       $par[] = $def['addr']; }
            if (trim((string)$b['opening_hours']) === '') { $upd[] = 'opening_hours = ?'; $par[] = $defaultHours; }
            if ($upd) {
                $par[] = (int)$b['id'];
                $pdo->prepare('UPDATE branches SET ' . implode(', ', $upd) . ' WHERE id = ?')->execute($par);
            }
        }
    } catch (Throwable $e) { /* starší DB / bez oprávnění — funguje i bez těchto sloupců */ }
}

function labelPrinterModels(): array {
    return [
        'QL-810W' => 'Brother QL-810W',
        'QL-820NWB' => 'Brother QL-820NWB',
    ];
}

function normalizeLabelPrinterModel(?string $model): string {
    $model = strtoupper(trim((string)$model));
    return array_key_exists($model, labelPrinterModels()) ? $model : 'QL-810W';
}

/** IP tiskárny štítků PER POBOČKU: branches.label_printer_ip (NULL/'' = použij globální
 *  label_printer_ip). Umožňuje, aby štítek zakázky vyjel na tiskárně TÉ pobočky, které
 *  zakázka patří — Karlín i Na Příkopě mají každá svou Brother QL-8xx. Idempotentní.
 *  POZOR: serverový tisk (tcp 9100) funguje jen na tiskárnu, na kterou server DOSÁHNE
 *  (stejná LAN / VPN). Pobočka v jiné síti potřebuje lokálního agenta/VPN — IP se tu
 *  přesto uloží, ať je vše připravené. */
function ensureBranchPrinterColumn(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $bc = $pdo->query("SHOW COLUMNS FROM branches")->fetchAll(PDO::FETCH_COLUMN);
        if ($bc && !in_array('label_printer_ip', $bc, true)) {
            $pdo->exec("ALTER TABLE `branches` ADD COLUMN `label_printer_ip` VARCHAR(64) NULL DEFAULT NULL");
        }
        if ($bc && !in_array('label_printer_model', $bc, true)) {
            $pdo->exec("ALTER TABLE `branches` ADD COLUMN `label_printer_model` VARCHAR(32) NULL DEFAULT 'QL-810W'");
        }
        // Jak pobočka tiskne štítky (v3.81.0): 'server' = server pošle štítek přímo na
        // IP tiskárny (musí na ni dosáhnout), 'local' = tiskne POČÍTAČ OBSLUHY přes
        // místní můstek 127.0.0.1:9110. Na Příkopě není se serverem v Karlíně nijak
        // propojené, takže tam platí 'local' — server se o tiskárnu ani nepokouší.
        if ($bc && !in_array('label_printer_mode', $bc, true)) {
            $pdo->exec("ALTER TABLE `branches` ADD COLUMN `label_printer_mode` VARCHAR(16) NULL DEFAULT NULL");
        }
        // Účtenková tiskárna pobočky (v3.81.0): dřív byl cíl tisku jediný globální
        // (receipt_printer_target), takže druhá pobočka neměla kam tisknout.
        // Vložená role štítků (v3.84.0): 'red' = černo-červená DK-22251. S ní tiskárna
        // odmítne běžný černý rastr, takže se tiskne všechno dvoubarevně (bez červené).
        if ($bc && !in_array('label_media', $bc, true)) {
            $pdo->exec("ALTER TABLE `branches` ADD COLUMN `label_media` VARCHAR(16) NULL DEFAULT NULL");
        }
        if ($bc && !in_array('receipt_printer_target', $bc, true)) {
            $pdo->exec("ALTER TABLE `branches` ADD COLUMN `receipt_printer_target` VARCHAR(120) NULL DEFAULT NULL");
        }
        // JEDNORÁZOVÝ seed Karlína: 192.168.1.220 je karlínský Brother, který byl do
        // v3.39.0 natvrdo v kódu jako výchozí hodnota — bez něj by Karlín po zrušení
        // náhrady za cizí pobočku (branchPrinterIp) přestal tisknout.
        // Hlídané příznakem: kdyby se pouštěl při každém požadavku, nešlo by Karlínu
        // tiskárnu odpárovat (hned by se vrátila) ani ho trvale přepnout na jinou.
        if (get_setting('label_printer_seeded', '') === '') {
            $global = trim((string)get_setting('label_printer_ip', ''));
            if ($global === '') {
                // Nastavení bylo prázdné → IP byla natvrdo v kódu. Dosadit ji smíme
                // jen na BĚŽÍCÍ instalaci (má zakázky); na čisté/testovací DB by
                // pobočka vypadala spárovaně a tiskla do prázdna.
                $used = 0;
                try { $used = (int)$pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn(); } catch (Throwable $e) {}
                if ($used > 0) { $global = '192.168.1.220'; }
            }
            // Příznak se zapisuje PŘED UPDATE: kdyby set_setting selhalo až po něm,
            // seed by běžel při každém požadavku a odpárování Karlína by nešlo.
            set_setting('label_printer_seeded', '1');
            if ($global !== '') {
                $st = $pdo->prepare("UPDATE branches SET label_printer_ip = ?
                                     WHERE code = 'karlin' AND (label_printer_ip IS NULL OR label_printer_ip = '')");
                $st->execute([$global]);
            }
        }
    } catch (Throwable $e) { /* starší DB / bez oprávnění — pobočka pak tiskárnu „nemá" */ }
}

/** Vrátí IP tiskárny štítků SPÁROVANÉ S DANOU POBOČKOU (branches.label_printer_ip),
 *  nebo prázdný řetězec, když pobočka tiskárnu spárovanou nemá.
 *
 *  ZÁMĚRNĚ BEZ NÁHRADY ZA JINOU POBOČKU: dřív se spadlo na globální label_printer_ip,
 *  což je tiskárna v Karlíně — štítky z Na Příkopě proto vyjížděly v Karlíně a nikdo
 *  o tom nevěděl. Radši ať tisk řekne „pobočka nemá spárovanou tiskárnu" (obsluha ji
 *  spáruje v Nastavení → Tisk štítků), než aby papír vyjel o město dál.
 *  Globální nastavení slouží už jen jako dědictví pro pobočku, která si ho zdědila
 *  při zavedení sloupce (Karlín) — viz ensureBranchPrinterColumn(). */
function branchPrinterIp(?int $branchId): string {
    global $pdo;
    if (!$branchId) { return ''; }
    try {
        ensureBranchPrinterColumn();
        $st = $pdo->prepare("SELECT label_printer_ip FROM branches WHERE id = ? LIMIT 1");
        $st->execute([(int)$branchId]);
        return trim((string)$st->fetchColumn());
    } catch (Throwable $e) {
        return '';
    }
}

function branchPrinterModel(?int $branchId): string {
    global $pdo;
    if (!$branchId) { return 'QL-810W'; }
    try {
        ensureBranchPrinterColumn();
        $st = $pdo->prepare("SELECT label_printer_model FROM branches WHERE id = ? LIMIT 1");
        $st->execute([(int)$branchId]);
        return normalizeLabelPrinterModel((string)$st->fetchColumn());
    } catch (Throwable $e) {
        return 'QL-810W';
    }
}

/** Režim tisku štítků pobočky: 'server' (server tiskne přímo na IP tiskárny) nebo
 *  'local' (tiskne počítač obsluhy přes místní můstek 127.0.0.1:9110).
 *
 *  Proč to vůbec je: pobočka Na Příkopě není se serverem v Karlíně nijak propojená.
 *  Server na její tiskárnu nikdy nedosáhne, takže by při každém štítku zbytečně čekal
 *  na timeout portu 9100 a do Historie psal „tisk SELHAL", i když štítek nakonec
 *  v pořádku vyjel z můstku. V režimu 'local' se server o tiskárnu vůbec nepokouší
 *  a rovnou řekne prohlížeči, ať tiskne přes svůj můstek. */
function branchPrinterMode(?int $branchId): string {
    global $pdo;
    if (!$branchId) { return 'server'; }
    try {
        ensureBranchPrinterColumn();
        $st = $pdo->prepare("SELECT label_printer_mode FROM branches WHERE id = ? LIMIT 1");
        $st->execute([(int)$branchId]);
        return strtolower(trim((string)$st->fetchColumn())) === 'local' ? 'local' : 'server';
    } catch (Throwable $e) {
        return 'server';
    }
}

/** Je v tiskárně štítků pobočky černo-červená role (DK-22251)? Pak se tiskne vše
 *  jako dvoubarevný rastr 62red — běžný štítek nemá červené pixely, vyjede černě.
 *  S obyčejnou černou rolí by naopak tiskárna dvoubarevnou úlohu odmítla. */
function branchLabelRedMedia(?int $branchId): bool {
    global $pdo;
    if (!$branchId) { return false; }
    try {
        ensureBranchPrinterColumn();
        $st = $pdo->prepare("SELECT label_media FROM branches WHERE id = ? LIMIT 1");
        $st->execute([(int)$branchId]);
        return strtolower(trim((string)$st->fetchColumn())) === 'red';
    } catch (Throwable $e) {
        return false;
    }
}

/** Cíl tisku účtenek PRO DANOU POBOČKU (branches.receipt_printer_target), jinak
 *  globální receipt_printer_target. Tvary cíle popisuje includes/receipt_escpos.php.
 *  Prázdno = pobočka nemá serverový cíl a tiskne se přes počítač u kasy (můstek
 *  127.0.0.1:9101, případně tisková fronta + poller). */
function crmBranchReceiptTarget(?int $branchId): string {
    global $pdo;
    $branchId = (int)$branchId;
    if ($branchId > 0) {
        try {
            ensureBranchPrinterColumn();
            $st = $pdo->prepare("SELECT receipt_printer_target FROM branches WHERE id = ? LIMIT 1");
            $st->execute([$branchId]);
            $t = trim((string)$st->fetchColumn());
            if ($t !== '') { return $t; }
        } catch (Throwable $e) { /* starší DB → globální nastavení níž */ }
    }
    return trim((string)get_setting('receipt_printer_target', ''));
}

/** Smí uživatel spárovat tiskárnu dané pobočky? Admin kteroukoli, ostatní zaměstnanci
 *  JEN tu svou — aby si kluci na druhé pobočce nastavili tiskárnu sami a zároveň
 *  nikdo omylem nepřepsal tiskárnu kolegům. */
/** SKUTEČNÁ pobočka přihlášeného pracovníka z DB, nebo 0 když žádnou nemá.
 *  Rozdíl proti getCurrentStaffBranchId(): ta u člověka bez přiřazené pobočky
 *  propadne na výchozí (Karlín) — pro rozhodování „je tohle MOJE pobočka?"
 *  je takový odhad nebezpečný (cizí tiskárna, cizí štítek). */
function crmStaffBranchIdStrict(): int {
    global $pdo;
    static $cache = null;
    if ($cache !== null) { return $cache; }
    $cache = 0;
    try {
        if (!empty($_SESSION['tech_id'])) {
            $st = $pdo->prepare("SELECT branch_id FROM technicians WHERE id = ? AND is_active = 1");
            $st->execute([(int)$_SESSION['tech_id']]);
            $cache = (int)$st->fetchColumn();
        } elseif (!empty($_SESSION['user_id']) && is_numeric($_SESSION['user_id'])) {
            $st = $pdo->prepare("SELECT branch_id FROM users WHERE id = ?");
            $st->execute([(int)$_SESSION['user_id']]);
            $cache = (int)$st->fetchColumn();
        }
    } catch (Throwable $e) { $cache = 0; }
    return $cache;
}

function crmCanPairBranchPrinter(?int $branchId): bool {
    if (empty($_SESSION['user_id']) && empty($_SESSION['tech_id'])) { return false; }
    if (function_exists('crmIsAccountant') && crmIsAccountant()) { return false; }
    if (hasPermission('admin_access')) { return true; }
    if ($branchId === null || (int)$branchId <= 0) { return false; }
    $own = crmStaffBranchIdStrict();
    return $own > 0 && $own === (int)$branchId;
}

/** Jazyk komunikace zákazníka: customers.preferred_language (cs/en/ru, default cs).
 *  Volí se při zakládání zakázky u údajů klienta; e-maily klientovi odcházejí v tomto jazyce. */
function ensureCustomerLanguageColumn(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM customers")->fetchAll(PDO::FETCH_COLUMN);
        if ($cols && !in_array('preferred_language', $cols, true)) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `preferred_language` VARCHAR(5) NOT NULL DEFAULT 'cs'");
        }
    } catch (Throwable $e) { /* best-effort */ }
}

/** ── Ceník oprav z webu applefix.cz ──────────────────────────────────────
 *  Jediný zdroj ceníku oprav je web (applefix.cz, administrace webu → Ceník oprav). CRM si ho
 *  stahuje z https://applefix.cz/api/opravy/cenik-crm (TSV, klíč v hlavičce X-Crm-Key = nastavení
 *  'web_booking_key', stejný klíč, kterým web posílá rezervace) a nahradí jím celou tabulku.
 *  Řádek = model + oprava + varianta; cena NULL = „po diagnostice". Načtení: Nastavení → Integrace
 *  a samo na pozadí, když je ceník starší než 6 h (po odpovědi wizardu, api/pricelist.php).
 *  Do v4.9.11 se ceník bral z RepairPluginu na starém WordPressu, ten už na applefix.cz neběží. */
function ensureRepairPricelistTable(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS repair_pricelist (
            id INT AUTO_INCREMENT PRIMARY KEY,
            category VARCHAR(60) NOT NULL,
            brand VARCHAR(60) NOT NULL,
            model VARCHAR(120) NOT NULL,
            model_code VARCHAR(190) NULL,
            repair_name VARCHAR(150) NOT NULL,
            variant VARCHAR(150) NULL,
            price DECIMAL(10,2) NULL,
            duration_min INT NULL,
            synced_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_rpl_model (model),
            INDEX idx_rpl_brand (brand, model)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* best-effort */ }
}

/** Adresa exportu ceníku oprav na webu (jde přepsat nastavením 'web_pricelist_url'). */
function crmPricelistUrl(): string {
    $u = trim((string)get_setting('web_pricelist_url', ''));
    return $u !== '' ? $u : 'https://applefix.cz/api/opravy/cenik-crm';
}

/** Typ zařízení z webu → kategorie v CRM (stejné názvy jako dřív z RepairPluginu). */
function crmPricelistCategory(string $typ): string {
    static $map = ['Mobil' => 'Smartphone', 'Počítač' => 'Stolní počítač', 'Hodinky' => 'SmartWatch'];
    return $map[$typ] ?? $typ;
}

/** Text zkrácený na délku sloupce; seznam kódů modelu se zkracuje po celých kódech. */
function crmPricelistCut(string $s, int $max, bool $codes = false): string {
    if (mb_strlen($s) <= $max) { return $s; }
    $cut = mb_substr($s, 0, $max);
    if ($codes && ($i = mb_strrpos($cut, ',')) !== false) { $cut = mb_substr($cut, 0, $i); }
    return rtrim($cut, " ,");
}

/** Čas posledního úspěšného načtení ceníku (unix), čtený přímo z DB (get_setting si hodnoty pamatuje). */
function crmPricelistLastSyncTs(): int {
    global $pdo;
    try {
        $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'pricelist_last_sync_ts'");
        $st->execute();
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/** Stáhne ceník oprav z webu a nahradí jím celou tabulku repair_pricelist.
 *  Vrací ['models' => n, 'rows' => m]. Při chybě vyhodí výjimku a v CRM zůstane předchozí ceník. */
function crmSyncRepairPricelist(): array {
    global $pdo;
    ensureRepairPricelistTable();
    $key = (string)get_setting('web_booking_key', '');
    if ($key === '') { throw new RuntimeException('Chybí klíč pro web (Nastavení → Integrace → Rezervace z webu).'); }

    // ceník má přes 100 000 řádků: stáhne se do dočasného souboru a čte po řádcích, ne celý do paměti
    $tmp = fopen('php://temp/maxmemory:2097152', 'w+b');
    $ch = curl_init(crmPricelistUrl());
    curl_setopt_array($ch, [
        CURLOPT_FILE => $tmp,
        CURLOPT_HTTPHEADER => ['X-Crm-Key: ' . $key],
        CURLOPT_TIMEOUT => 120,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'Fix-CRM pricelist sync (admin.applefix.cloud)',
    ]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    if ($ok === false || $code !== 200) {
        fclose($tmp);
        throw new RuntimeException('Web ceník nevydal (' . ($code ? 'HTTP ' . $code : $err) . ').');
    }
    rewind($tmp);
    $head = fgets($tmp);
    if ($head === false || rtrim($head, "\r\n") !== "typ\tznacka\tmodel\tkody\toprava\tvarianta\tcena\tdoba") {
        fclose($tmp);
        throw new RuntimeException('Web poslal ceník v neznámém tvaru.');
    }

    $rows = 0;
    $models = [];
    $batch = [];
    $flush = static function () use (&$batch, $pdo): void {
        if (!$batch) { return; }
        $sql = "INSERT INTO repair_pricelist (category, brand, model, model_code, repair_name, variant, price, duration_min) VALUES "
             . implode(',', array_fill(0, count($batch), '(?,?,?,?,?,?,?,?)'));
        $pdo->prepare($sql)->execute(array_merge(...$batch));
        $batch = [];
    };
    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM repair_pricelist");
        while (($line = fgets($tmp)) !== false) {
            $c = explode("\t", rtrim($line, "\r\n"));
            if (count($c) !== 8 || $c[1] === '' || $c[2] === '' || $c[4] === '') { continue; }
            [$typ, $brand, $model, $codes, $repair, $variant, $price, $dur] = $c;
            $batch[] = [
                crmPricelistCut(crmPricelistCategory($typ), 60),
                crmPricelistCut($brand, 60),
                crmPricelistCut($model, 120),
                $codes === '' ? null : crmPricelistCut($codes, 190, true),
                crmPricelistCut($repair, 150),
                $variant === '' ? null : crmPricelistCut($variant, 150),
                (is_numeric($price) && (float)$price > 0) ? (float)$price : null,
                (ctype_digit($dur) && (int)$dur > 0) ? (int)$dur : null,
            ];
            $models[$brand . '|' . $model] = true;
            $rows++;
            if (count($batch) >= 500) { $flush(); }
        }
        $flush();
        if ($rows === 0) { throw new RuntimeException('Web poslal prázdný ceník, v CRM zůstává ten předchozí.'); }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        fclose($tmp);
        throw $e;
    }
    fclose($tmp);
    set_setting('pricelist_last_sync', date('Y-m-d H:i') . ' — z webu applefix.cz');
    set_setting('pricelist_last_sync_ts', (string)time());
    return ['models' => count($models), 'rows' => $rows];
}

/** Když je ceník z webu starší než 6 h, načte ho znovu až po odeslání odpovědi (uživatel na to nečeká).
 *  Volá ho api/pricelist.php (wizard zakázky). Souběžné načítání hlídá zámek v MySQL. */
function crmAutoSyncRepairPricelistLater(): void {
    static $registered = false;
    if ($registered || crmPricelistLastSyncTs() > time() - 6 * 3600) { return; }
    $registered = true;
    register_shutdown_function(static function (): void {
        global $pdo;
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
        if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
        $locked = false;
        try {
            $locked = (int)$pdo->query("SELECT GET_LOCK('crm_pricelist_sync', 0)")->fetchColumn() === 1;
            if (!$locked || crmPricelistLastSyncTs() > time() - 6 * 3600) { return; }
            @set_time_limit(300);
            crmSyncRepairPricelist();
        } catch (Throwable $e) {
            // další pokus nejdřív za hodinu, ať se při výpadku webu nestahuje při každém otevření wizardu
            try { set_setting('pricelist_last_sync_ts', (string)(time() - 5 * 3600)); } catch (Throwable $e2) {}
            error_log('Ceník oprav z webu: ' . $e->getMessage());
        } finally {
            if ($locked) { try { $pdo->query("SELECT RELEASE_LOCK('crm_pricelist_sync')"); } catch (Throwable $e) {} }
        }
    });
}

/** ── Podpisy klienta (iPad/tablet) ────────────────────────────────────────
 *  order_signatures: podpis při PŘÍJMU (souhlas s podmínkami) a při VÝDEJI
 *  (převzetí hotové zakázky). PNG s průhledným pozadím v uploads/signatures/,
 *  tiskne se na zakázkovém listu nad podpisovou čarou. */
function ensureOrderSignaturesTable(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS order_signatures (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            sig_type VARCHAR(20) NOT NULL,
            file_path VARCHAR(255) NOT NULL,
            signed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            requested_by VARCHAR(100) NULL,
            INDEX idx_os_order (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* best-effort */ }
}

/** Pošle klientovi zakázkový list e-mailem (HTML = print_order.php v embed módu,
 *  vč. případných podpisů). Vrací [ok, chyba]. Používá api/send_order_email.php
 *  i automatika po podpisu na tabletu. */
function crmSendOrderSheetEmail(int $orderId, ?string $toOverride = null): array {
    global $pdo;
    $st = $pdo->prepare("SELECT o.*, c.first_name, c.last_name, c.phone, c.address, c.email, c.preferred_language
                         FROM orders o JOIN customers c ON o.customer_id = c.id WHERE o.id = ?");
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order) { return [false, 'Zakázka nenalezena', '']; }

    $to = trim((string)($toOverride ?? $order['email'] ?? ''));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return [false, 'Klient nemá platný e-mail.', $to];
    }

    $it = $pdo->prepare("SELECT oi.*, i.part_name FROM order_items oi JOIN inventory i ON oi.inventory_id = i.id WHERE oi.order_id = ?");
    $it->execute([$orderId]);
    $items = $it->fetchAll();

    $target_lang = crmCustomerDocLang($order['preferred_language'] ?? 'cs');
    // ⚠️ _l() v šabloně čte `global $target_lang` — include tady běží UVNITŘ funkce,
    // takže lokální proměnná do globálu nedoteče a tělo e-mailu padalo do jazyka
    // přihlášeného zaměstnance (klientovi s EN odešel český list, jen předmět EN).
    $GLOBALS['target_lang'] = $target_lang;
    $__EMAIL_MODE = true;
    if (!defined('ORDER_DOC_EMBED')) { define('ORDER_DOC_EMBED', true); }
    ob_start();
    include __DIR__ . '/../print_order.php';
    $html = ob_get_clean();

    $subject = (get_setting('company_name', 'AppleFix')) . ' — ' . __('order_sheet', $target_lang) . ' ' . orderDisplayCode($order);
    // 3. prvek = skutečná adresa příjemce, ať ji UI může zobrazit („Odesláno na …").
    [$__sok, $__smsg] = smtpSendMail($to, $subject, $html);
    return [$__sok, $__smsg, $to];
}

/** ── Platba při výdeji zakázky (hotově / kartou / převodem) ─────────────── */

/** orders.payment_method — jak klient při výdeji zaplatil (cash|card|transfer). */
/** orders.pin_unverified — 1 = „PIN" zakázky vyplnil kdokoli na webu (rezervace
 *  z applefix.cz zapisuje heslo zařízení do pin_code) a servis ho zatím neověřil.
 *  Takový PIN klientský portál nepřijímá (revize 4. 9. 2026: útočník by si přes
 *  rezervaci s cizím telefonem zvolil PIN k cizímu účtu). Příznak zruší až
 *  podpis klienta na tabletu (klient je fyzicky u nás) nebo změna PINu obsluhou —
 *  tisk náhledu či pouhé uložení zakázky ne (to bývá triáž bez klienta). */
function ensureOrderPinUnverifiedColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM orders LIKE 'pin_unverified'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN pin_unverified TINYINT(1) NOT NULL DEFAULT 0");
        }
    } catch (Throwable $e) { error_log('ensureOrderPinUnverifiedColumn: ' . $e->getMessage()); }
}

/** Podpis klienta nebo změna PINu obsluhou → PIN platí i pro portál. */
function crmOrderPinVerified(int $orderId): void {
    global $pdo;
    if ($orderId <= 0 || !isset($pdo)) return;
    try {
        ensureOrderPinUnverifiedColumn();
        $pdo->prepare("UPDATE orders SET pin_unverified = 0 WHERE id = ? AND pin_unverified = 1")->execute([$orderId]);
    } catch (Throwable $e) { error_log('crmOrderPinVerified: ' . $e->getMessage()); }
}

function ensureOrderPaymentMethodColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    if ($pdo->inTransaction()) return;   // DDL nikdy uvnitř transakce
    $done = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_method'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN payment_method VARCHAR(20) NULL AFTER shipping_method");
        }
    } catch (Throwable $e) { error_log('ensureOrderPaymentMethodColumn: ' . $e->getMessage()); }
}

/** Vrátí id faktury k zakázce; když neexistuje, vystaví ji (1 položka Oprava …).
 *  Stejná konvence jako auto-faktura při dokončení (update_order_full). */
function crmEnsureOrderInvoice(int $orderId, string $paymentMethod = 'bank_transfer'): int {
    // UZÁVĚRKA: auto-faktura vzniká k dnešku — při zamčeném aktuálním měsíci
    // nesmí vzniknout (0 = volající vypíše vlastní hlášku „faktura nevystavena")
    if (function_exists('afxAccountingPeriodLocked') && afxAccountingPeriodLocked(date('Y-m-d'))) {
        error_log('crmEnsureOrderInvoice: zamčené období — faktura nevystavena (zakázka ' . $orderId . ')');
        return 0;
    }
    global $pdo;
    try {
        $ck = $pdo->prepare("SELECT id FROM invoices WHERE order_id = ? AND invoice_type = 'invoice' AND status <> 'cancelled' ORDER BY id DESC LIMIT 1");
        $ck->execute([$orderId]);
        $existing = (int)$ck->fetchColumn();
        if ($existing > 0) return $existing;

        $so = $pdo->prepare('SELECT o.*, c.first_name, c.last_name, c.company FROM orders o JOIN customers c ON o.customer_id = c.id WHERE o.id = ?');
        $so->execute([$orderId]);
        $orderData = $so->fetch();
        if (!$orderData) return 0;

        require_once __DIR__ . '/../models/InvoiceManager.php';
        $manager = new InvoiceManager($pdo);
        $prefix = afxInvoiceSeriesPrefix('acc_invoice_prefix', date('Y'));
        $final_price = (float)($orderData['final_cost'] ?: $orderData['estimated_cost']);

        // Číslo z MAXIMA řady a pod zámkem (viz afxNextInvoiceNumber) — COUNT+1
        // po smazané faktuře přiděloval už použité číslo a uložení spadlo.
        $lockName = 'afx_invoice_number';
        $haveLock = false;
        try {
            $haveLock = (int)$pdo->query("SELECT GET_LOCK(" . $pdo->quote($lockName) . ", 5)")->fetchColumn() === 1;
        } catch (Throwable $e) { /* bez zámku to zvládne opakování níže */ }
        $inv_number = '';
        try {
            for ($try = 0; $try < 6; $try++) {
                $inv_number = afxNextInvoiceNumber($pdo, $prefix);
                $res = $manager->saveInvoice([
                    'invoice_number' => $inv_number,
                    'customer_id' => $orderData['customer_id'],
                    'order_id' => $orderId,
                    'date_issue' => date('Y-m-d'),
                    'date_tax' => date('Y-m-d'),
                    'date_due' => date('Y-m-d', strtotime('+2 days')),   // krátká splatnost (přání majitele 18.8.2026)
                    'status' => 'issued',
                    'payment_method' => $paymentMethod,
                    'currency' => get_setting('currency', 'Kč'),
                    'is_vat_payer' => get_setting('acc_is_vat_payer', '0'),
                    'items' => [[
                        'name' => 'Oprava ' . $orderData['device_brand'] . ' ' . $orderData['device_model'],
                        'quantity' => 1,
                        'unit' => 'ks',
                        'price' => $final_price,
                        'vat_rate' => get_setting('acc_vat_rate', '21'),
                    ]],
                ]);
                if (!empty($res['success'])) {
                    // model mohl při kolizi přidělit jiné číslo — do auditu to skutečné
                    $inv_number = (string)($res['invoice_number'] ?? '') ?: $inv_number;
                    break;
                }
                // opakovat JEN při kolizi čísla; jiná chyba (zamčené období, práva)
                // by se opakováním nespravila a jen by spálila dalších pět čísel
                $err = (string)($res['error'] ?? '');
                if (stripos($err, 'Duplicate entry') === false && strpos($err, '1062') === false) {
                    error_log('crmEnsureOrderInvoice: faktura neuložena — ' . $err);
                    return 0;
                }
            }
        } finally {
            if ($haveLock) { try { $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($lockName) . ")"); } catch (Throwable $e) {} }
        }

        $ck->execute([$orderId]);
        $newId = (int)$ck->fetchColumn();
        if ($newId > 0) {
            crmAuditLog('invoice.create', [
                'entity_type' => 'invoice', 'entity_id' => $newId, 'entity_label' => $inv_number,
                'summary' => 'Faktura ' . $inv_number . ' vystavena při výdeji zakázky ' . orderDisplayCode($orderData),
            ]);
        }
        return $newId;
    } catch (Throwable $e) {
        error_log('crmEnsureOrderInvoice: ' . $e->getMessage());
        return 0;
    }
}

/** Pošle klientovi fakturu e-mailem. Od v4.8.0 je faktura PŘÍLOHA PDF (includes/invoice_pdf.php)
 *  a tělo mailu je krátký průvodní dopis + blok „Platba převodem" s QR platbou (SPAYD).
 *  Když PDF nejde vytvořit, odejde faktura postaru jako HTML v těle (print_invoice.php
 *  v embed módu) — doklad se klientovi nesmí ztratit kvůli knihovně. */
function crmSendInvoiceEmail(int $invoiceId, ?string $toOverride = null, bool $reminder = false): array {
    global $pdo;
    afxEnsureInvoiceSupplierColumn();
    $st = $pdo->prepare("SELECT i.*, c.first_name, c.last_name, c.phone, c.address, c.company, c.ico, c.dic, c.email AS cust_email,
                                c.preferred_language,
                                o.device_brand, o.device_model, o.serial_number
                         FROM invoices i
                         LEFT JOIN customers c ON i.customer_id = c.id
                         LEFT JOIN orders o ON i.order_id = o.id
                         WHERE i.id = ? LIMIT 1");
    $st->execute([$invoiceId]);
    $invoice = $st->fetch();
    if (!$invoice) { return [false, 'Faktura nenalezena', '']; }
    // rozpracovaný ani stornovaný doklad klientovi neodchází
    if (!in_array((string)$invoice['status'], ['issued', 'paid', 'overdue'], true)) {
        return [false, 'Odeslat jde jen vystavená faktura (tahle je ' . (string)$invoice['status'] . ').', ''];
    }

    // pořadí: ruční adresa z UI → e-mail jednorázového odběratele → karta klienta
    // (faktura bez klienta v CRM má adresu jen v cust_email_override)
    $to = trim((string)($toOverride ?? ''));
    if ($to === '') { $to = trim((string)($invoice['cust_email_override'] ?? '')); }
    if ($to === '') { $to = trim((string)($invoice['cust_email'] ?? '')); }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return [false, 'Klient nemá platný e-mail.', $to];
    }

    $it = $pdo->prepare("SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id ASC");
    $it->execute([$invoiceId]);
    $items = $it->fetchAll();
    $is_vat_payer = $invoice['is_vat_payer'];

    // doklad se posílá v JAZYCE KLIENTA — _l() v print_invoice.php čte $target_lang
    // přes global, takže lokální proměnná uvnitř funkce by mu byla k ničemu
    // a mail by odešel v jazyce toho, kdo zrovna klikl.
    global $target_lang;
    $target_lang = crmCustomerDocLang((string)($invoice['preferred_language'] ?? 'cs'));
    $__docLang = $target_lang;

    // Faktura jako PDF příloha (v4.8.0); při selhání postaru HTML v těle mailu.
    require_once __DIR__ . '/invoice_pdf.php';
    [$__pdfOk, $__pdfData, $__pdfName] = crmInvoicePdfRender($invoiceId, $__docLang);
    $target_lang = $__docLang;
    $html = '';
    if (!$__pdfOk) {
        error_log('crmSendInvoiceEmail #' . $invoiceId . ': PDF nevzniklo, posílám HTML — ' . $__pdfData);
        if (!defined('INVOICE_DOC_EMBED')) { define('INVOICE_DOC_EMBED', true); }
        ob_start();
        include __DIR__ . '/../print_invoice.php';
        $html = ob_get_clean();
    }

    // QR platba (jen u převodu a nezaplacené faktury) — stejný vzor jako e-shop.
    // Dobropis = peníze jdou KLIENTOVI, QR výzva k platbě k němu nepatří (v4.1.1).
    $qrBlock = '';
    if (!in_array((string)$invoice['payment_method'], ['cash', 'card', 'cod'], true)
        && (string)$invoice['status'] !== 'paid'
        && (string)($invoice['invoice_type'] ?? 'invoice') !== 'credit_note') {
        require_once __DIR__ . '/kb_api.php';
        $spayd = function_exists('afxSpaydForInvoice') ? afxSpaydForInvoice($invoice) : '';
        if ($spayd !== '') {
            $acc = (string)get_setting((string)($invoice['supplier'] ?? 'sro') === 'ico' ? 'ico_supplier_bank_account' : 'acc_bank_account', '');
            $vs = preg_replace('/\D+/', '', (string)($invoice['variable_symbol'] ?: $invoice['invoice_number']));
            $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=324x324&margin=0&data=' . rawurlencode($spayd);
            $qrBlock = '<div style="max-width:840px;margin:18px auto 0;background:#fff;border:1px solid #e8ebf0;border-radius:14px;padding:18px 22px;font-family:-apple-system,Segoe UI,Arial,sans-serif;">'
                . '<div style="font-size:11px;letter-spacing:.09em;text-transform:uppercase;color:#86868b;font-weight:600;padding-bottom:10px;">Platba převodem</div>'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="vertical-align:top;font-size:14px;color:#1d1d1f;line-height:1.7;">'
                . ($acc !== '' ? 'Číslo účtu: <strong>' . e($acc) . '</strong><br>' : '')
                . 'Částka: <strong>' . e(formatMoney((float)$invoice['total_amount'])) . '</strong><br>'
                . ($vs !== '' ? 'Variabilní symbol: <strong>' . e($vs) . '</strong><br>' : '')
                . 'Splatnost: <strong>' . e(date('d.m.Y', strtotime((string)$invoice['date_due']))) . '</strong>'
                . '</td><td width="134" style="vertical-align:top;padding-left:24px;">'
                . '<div style="border:1px solid #e8ebf0;border-radius:14px;padding:12px;background:#fff;">'
                . '<img src="' . $qrUrl . '" width="108" height="108" alt="QR platba" style="display:block;border:0;width:108px;height:108px;"></div>'
                . '<div style="font-size:11px;color:#86868b;text-align:center;padding-top:8px;">QR&nbsp;platba</div>'
                . '</td></tr></table></div>';
            if (!$__pdfOk) {
                $html = (stripos($html, '</body>') !== false)
                    ? str_ireplace('</body>', $qrBlock . '</body>', $html)
                    : $html . $qrBlock;
            }
        }
    }

    // předmět nese jméno VÝSTAVCE — u dokladu OSVČ nesmí mail tvrdit, že fakturuje s.r.o.
    $supName = (string)($invoice['supplier'] ?? 'sro') === 'ico'
        ? ((string)get_setting('ico_supplier_name', '') ?: get_setting('company_name', 'AppleFix'))
        : get_setting('company_name', 'AppleFix');
    $__isCreditDoc = (string)($invoice['invoice_type'] ?? 'invoice') === 'credit_note';
    $subject = $supName . ($__isCreditDoc ? ' — Dobropis ' : ' — Faktura ') . (string)$invoice['invoice_number'];
    if ($reminder) {
        if ($__isCreditDoc) { return [false, 'Dobropis se neupomíná — peníze jdou klientovi.', $to]; }
        // UPOMÍNKA (v3.93.0): stejná faktura + zdvořilé upozornění nahoře
        if ((string)$invoice['status'] === 'paid' || (float)($invoice['paid_amount'] ?? 0) >= (float)$invoice['total_amount'] - 0.009) {
            return [false, 'Faktura je zaplacená — upomínka nedává smysl.', $to];
        }
        $rest = max(0, (float)$invoice['total_amount'] - (float)($invoice['paid_amount'] ?? 0));
        $subject = $supName . ' — Upomínka: faktura ' . (string)$invoice['invoice_number'] . ' po splatnosti';
        $notice = '<div style="max-width:840px;margin:0 auto 18px;background:#fff7e6;border:1px solid #f5d38a;border-radius:14px;padding:16px 22px;font-family:-apple-system,Segoe UI,Arial,sans-serif;font-size:14px;line-height:1.6;color:#1d1d1f;">'
            . '<strong>Dobrý den,</strong><br>evidujeme, že faktura <strong>' . e((string)$invoice['invoice_number']) . '</strong> se splatností <strong>'
            . e(date('d.m.Y', strtotime((string)$invoice['date_due']))) . '</strong> zatím není uhrazená (zbývá <strong>' . e(formatMoney($rest)) . '</strong>). '
            . 'Prosíme o úhradu podle údajů níže. Pokud jste již zaplatili, považujte prosím tuto zprávu za bezpředmětnou — děkujeme.</div>';
        if (!$__pdfOk) {
            $html = (stripos($html, '<body') !== false)
                ? preg_replace('/(<body[^>]*>)/i', '$1' . $notice, $html, 1)
                : $notice . $html;
        }
    }
    $__attachment = null;
    if ($__pdfOk) {
        $html = crmInvoiceCoverEmailHtml($invoice, $__docLang, $supName, $qrBlock, $reminder ? $notice : '');
        $__attachment = ['filename' => $__pdfName, 'mime' => 'application/pdf', 'data' => $__pdfData];
    }
    [$ok, $msg] = smtpSendMail($to, $subject, $html, $__attachment);
    if ($ok && $reminder) {
        try {
            foreach (['reminded_at' => 'reminded_at DATETIME NULL DEFAULT NULL', 'reminder_count' => 'reminder_count INT NOT NULL DEFAULT 0'] as $__c => $__ddl) {
                if (!$pdo->query("SHOW COLUMNS FROM invoices LIKE " . $pdo->quote($__c))->fetch()) { $pdo->exec("ALTER TABLE invoices ADD COLUMN " . $__ddl); }
            }
            $pdo->prepare("UPDATE invoices SET reminded_at = NOW(), reminder_count = reminder_count + 1 WHERE id = ?")->execute([$invoiceId]);
            crmAuditLog('invoice.reminder', [
                'entity_type' => 'invoice', 'entity_id' => $invoiceId, 'entity_label' => (string)$invoice['invoice_number'],
                'summary' => 'Upomínka k faktuře ' . $invoice['invoice_number'] . ' odeslána na ' . $to,
            ]);
        } catch (Throwable $e) { error_log('crmSendInvoiceEmail/reminder: ' . $e->getMessage()); }
        return [$ok, $msg, $to];
    }
    if ($ok) {
        // ať je v seznamu faktur vidět, že klient doklad dostal (a kam)
        try {
            afxEnsureInvoiceEmailColumns();
            $pdo->prepare("UPDATE invoices SET emailed_at = NOW(), emailed_to = ? WHERE id = ?")
                ->execute([mb_substr($to, 0, 190), $invoiceId]);
        } catch (Throwable $e) { error_log('crmSendInvoiceEmail/stamp: ' . $e->getMessage()); }
        crmAuditLog('invoice.email', [
            'entity_type' => 'invoice', 'entity_id' => $invoiceId, 'entity_label' => (string)$invoice['invoice_number'],
            'summary' => 'Faktura ' . $invoice['invoice_number'] . ' odeslána e-mailem na ' . $to,
        ]);
    }
    return [$ok, $msg, $to];
}

/** Fronta požadavků pro podpisovou stanici (iPad na pultu): zaměstnanec pošle
 *  žádost z detailu zakázky, stanice si ji stáhne (poll) a po podpisu označí done. */
function ensureSignatureRequestsTable(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS signature_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            sig_type VARCHAR(20) NOT NULL,
            branch_id INT NULL,
            requested_by VARCHAR(100) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            email_after TINYINT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_sr_branch (branch_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        try { $pdo->exec("ALTER TABLE signature_requests ADD COLUMN email_after TINYINT NOT NULL DEFAULT 0"); } catch (Throwable $e) { /* už existuje */ }
    } catch (Throwable $e) { /* best-effort */ }
}

/** Podpisy REKLAMACÍ: sloupec complaint_id na požadavcích stanice (řádky reklamací
 *  mají order_id = 0) + tabulka uložených podpisů reklamačního protokolu. */
function ensureComplaintSignatureSupport(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    ensureSignatureRequestsTable();
    try { $pdo->exec("ALTER TABLE signature_requests ADD COLUMN complaint_id INT NULL"); } catch (Throwable $e) { /* už existuje */ }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS complaint_signatures (
            id INT AUTO_INCREMENT PRIMARY KEY,
            complaint_id INT NOT NULL,
            file_path VARCHAR(255) NOT NULL,
            signed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            requested_by VARCHAR(100) NULL,
            INDEX idx_cs_complaint (complaint_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* best-effort */ }
}

/** Podpis reklamačního protokolu (nejnovější) jako ['img' => data URI, 'at' => čas], jinak null. */
function crmGetComplaintSignature(int $complaintId): ?array {
    global $pdo;
    if ($complaintId <= 0) return null;
    try {
        ensureComplaintSignatureSupport();
        $st = $pdo->prepare("SELECT file_path, signed_at FROM complaint_signatures WHERE complaint_id = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$complaintId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $p = __DIR__ . '/../' . ltrim((string)$row['file_path'], '/');
        if (!is_file($p)) return null;
        return ['img' => 'data:image/png;base64,' . base64_encode((string)file_get_contents($p)), 'at' => (string)$row['signed_at']];
    } catch (Throwable $e) { return null; }
}

/** Podpisy zakázky jako mapa [sig_type => řádek]. */
function crmGetOrderSignatures(int $orderId): array {
    global $pdo;
    try {
        ensureOrderSignaturesTable();
        $st = $pdo->prepare("SELECT sig_type, file_path, signed_at FROM order_signatures WHERE order_id = ? ORDER BY id ASC");
        $st->execute([$orderId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[(string)$r['sig_type']] = $r; }
        return $out;
    } catch (Throwable $e) { return []; }
}

/** Má zakázka uložený podpis daného typu (prijem|vydej) — a existuje i soubor?
 *  Řádek bez souboru (dřív se zápis PNG nekontroloval) se nepočítá: na listu
 *  by podpis stejně nebyl. */
function crmOrderHasSignature(int $orderId, string $sigType): bool {
    global $pdo;
    if ($orderId <= 0) return false;
    try {
        ensureOrderSignaturesTable();
        $st = $pdo->prepare("SELECT file_path FROM order_signatures WHERE order_id = ? AND sig_type = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$orderId, $sigType]);
        $fp = $st->fetchColumn();
        if ($fp === false || $fp === null) return false;
        $abs = __DIR__ . '/../' . ltrim((string)$fp, '/');
        return is_file($abs) && filesize($abs) > 0;
    } catch (Throwable $e) { return false; }
}

/** Vyžaduje výdej zakázky podpis klienta „převzetí hotové zakázky“? (v4.2.0)
 *  Ano při osobním předání na prodejně (Osobní odběr nebo doprava nevyplněná —
 *  tu API při výdeji stejně doplní na Osobní odběr). Zařízení ODESLANÉ přepravcem
 *  (Zásilkovna, PPL, …) klient u pultu nepodepíše — tam se podpis nechce. */
function crmOrderPickupSignatureRequired(?string $shippingMethod): bool {
    $m = trim((string)$shippingMethod);
    return $m === '' || $m === 'Self Pickup';
}

/** Cenové řádky zakázky — rozpis ceny na zakázkovém listu (oprava, expresní
 *  příplatek, slevy…). Plní je webhook z RepairPluginu (items[]) a wizard CRM
 *  (příplatek/sleva dle priority). Rozpis se tiskne, když jsou aspoň 2 řádky. */
function ensureOrderPriceLinesTable(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    // DDL nikdy uvnitř transakce (implicitní COMMIT v MariaDB) — zkusí se příště
    if ($pdo->inTransaction()) return;
    $done = true;
    try {
        if ($pdo->query("SHOW TABLES LIKE 'order_price_lines'")->fetch()) { return; }
        $pdo->exec("CREATE TABLE IF NOT EXISTS order_price_lines (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            label VARCHAR(190) NOT NULL,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            sort INT NOT NULL DEFAULT 0,
            INDEX idx_opl_order (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* best-effort */ }
}

function crmAddOrderPriceLine(int $orderId, string $label, float $amount, int $sort = 0): void {
    global $pdo;
    // DDL NIKDY uvnitř transakce — „CREATE TABLE IF NOT EXISTS" dělá v MariaDB
    // implicitní COMMIT i když tabulka existuje → finální $pdo->commit() pak
    // spadl na „There is no active transaction" (bílá stránka „Order creation
    // failed" u každé zakázky s příplatkem/ceníkem, zakázka přitom vznikla).
    if (!$pdo->inTransaction()) {
        ensureOrderPriceLinesTable();
    }
    $pdo->prepare("INSERT INTO order_price_lines (order_id, label, amount, sort) VALUES (?, ?, ?, ?)")
        ->execute([$orderId, mb_substr(trim($label), 0, 190), round($amount, 2), $sort]);
}

function crmGetOrderPriceLines(int $orderId): array {
    global $pdo;
    try {
        ensureOrderPriceLinesTable();
        $st = $pdo->prepare("SELECT label, amount FROM order_price_lines WHERE order_id = ? ORDER BY sort ASC, id ASC");
        $st->execute([$orderId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/** Jazyk pro DOKUMENTY klienta (tisk): cs/en přímo; ukrajinsky zatím dokumenty
 *  přeložené nejsou → uk klientům se tisknou anglicky (e-maily jdou plně ukrajinsky). */
function crmCustomerDocLang($preferredLanguage): string {
    $lang = normalizeCustomerLanguage($preferredLanguage);
    return $lang === 'uk' ? 'en' : $lang;
}

/** Sloupec orders.created_by_name — jméno zaměstnance, který zakázku vytvořil
 *  (natvrdo, přežije smazání účtu). Starší zakázky ho nemají (NULL) — spolehlivá
 *  zpětná rekonstrukce není možná, tak raději nic než špatné jméno. */
/** Fyzické umístění zařízení: orders.device_branch_id (NULL = na domovské pobočce
 *  zakázky). Nastavuje api/move_order_device.php („Přesunout zařízení na …"). */
function ensureOrderDeviceBranchColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    $done = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM orders LIKE 'device_branch_id'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN device_branch_id INT NULL AFTER branch_id");
        }
    } catch (Throwable $e) { error_log('ensureOrderDeviceBranchColumn: ' . $e->getMessage()); }
}

/** Krátký název pobočky pro pilulky/tlačítka („Praha 8 - Karlín" → „Karlín"). */
function crmBranchShortLabel(?int $branchId): string {
    $name = getBranchLabel($branchId);
    if ($name === '') return '';
    $pos = mb_strrpos($name, ' - ');
    return $pos !== false ? trim(mb_substr($name, $pos + 3)) : $name;
}

/** Pobočka, kde zařízení fyzicky je (device_branch_id, jinak domovská pobočka). */
function crmOrderDeviceBranchId(array $order): int {
    $dev = (int)($order['device_branch_id'] ?? 0);
    return $dev > 0 ? $dev : (int)($order['branch_id'] ?? 0);
}

/** Cíl tlačítka „Přesunout zařízení na …" = opačná aktivní pobočka, než kde
 *  zařízení právě je. Vrací [id, krátký název] nebo [0, ''] (jediná pobočka). */
function crmOrderDeviceMoveTarget(array $order): array {
    $current = crmOrderDeviceBranchId($order);
    if ($current <= 0) { $current = getDefaultBranchId(); }
    foreach (getBranches(true) as $b) {
        if ((int)$b['id'] !== $current) {
            return [(int)$b['id'], crmBranchShortLabel((int)$b['id'])];
        }
    }
    return [0, ''];
}

/** Oranžová pilulka „zařízení je na jiné pobočce" — stejná výška/tvar jako
 *  stavová pilulka; vykreslí se jen když je zařízení mimo domovskou pobočku. */
/** Sloupec orders.prepaid_at — kdy byla zakázka zaplacená PŘEDEM přes Pokladnu (v3.94.1). */
function ensureOrderPrepaidColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo) || $pdo->inTransaction()) { return; }
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'prepaid_at'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN prepaid_at DATETIME NULL DEFAULT NULL");
        }
    } catch (Throwable $e) { error_log('ensureOrderPrepaidColumn: ' . $e->getMessage()); }
}

/** Značka „Zaplaceno předem" vedle stavu zakázky (seznamy, nástěnka, detail). */
function crmPrepaidPill(array $order): string {
    if (empty($order['prepaid_at'])) { return ''; }
    $when = date('j. n. Y H:i', strtotime((string)$order['prepaid_at']));
    return ' <span class="badge rounded-pill ms-1" style="background:rgba(48,209,88,.16);color:#5be38a;border:1px solid rgba(48,209,88,.35);font-weight:600;" title="Zaplaceno předem v Pokladně ' . e($when) . '"><i class="fas fa-circle-check me-1"></i>Zaplaceno předem</span>';
}

function crmDeviceLocationPill(array $order): string {
    $dev = (int)($order['device_branch_id'] ?? 0);
    if ($dev <= 0 || $dev === (int)($order['branch_id'] ?? 0)) return '';
    $short = crmBranchShortLabel($dev);
    if ($short === '') return '';
    return ' <span class="badge status-pill status-pill--moved" title="Zařízení je fyzicky na pobočce ' . e(getBranchLabel($dev)) . '">'
        . '<i class="fas fa-truck-arrow-right"></i>' . e($short) . '</span>';
}

function ensureOrderCreatedByColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM orders LIKE 'created_by_name'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN created_by_name VARCHAR(190) NULL AFTER created_at");
        }
        $done = true;
    } catch (Throwable $e) { error_log('ensureOrderCreatedByColumn: ' . $e->getMessage()); }
}

/** „Provedená oprava" — jak technik zakázku vyřešil; povinné před dokončením/výdejem. */
function ensureOrderRepairSolutionColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM orders LIKE 'repair_solution'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN repair_solution TEXT NULL AFTER problem_description");
        }
        $done = true;
    } catch (Throwable $e) { error_log('ensureOrderRepairSolutionColumn: ' . $e->getMessage()); }
}

/* ───────────────────────────  INTERNÍ TÝMOVÝ CHAT  ───────────────────────────
 * Jedna společná místnost pro všechny zaměstnance. Jméno autora se ukládá
 * natvrdo (přežije smazání účtu). Nové zprávy hlásí 20s poller zvukem.
 * ---------------------------------------------------------------------------- */
function ensureStaffChatTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS staff_chat (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            actor_type VARCHAR(20) NOT NULL,
            actor_id INT NOT NULL,
            author_name VARCHAR(190) NOT NULL,
            message TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
    } catch (Throwable $e) { error_log('ensureStaffChatTable: ' . $e->getMessage()); }
}

/** Přílohy chatu (v3.60.0) — jedna zpráva může nést víc souborů. */
function ensureStaffChatFilesTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    if ($pdo->inTransaction()) { return; }   // DDL v transakci = implicitní commit
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS staff_chat_files (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            message_id INT UNSIGNED NOT NULL,
            file_path VARCHAR(255) NOT NULL,
            file_name VARCHAR(255) NOT NULL,
            file_mime VARCHAR(120) NOT NULL,
            file_size INT UNSIGNED NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_message (message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
    } catch (Throwable $e) { error_log('ensureStaffChatFilesTable: ' . $e->getMessage()); }
}

/** Kam se ukládají přílohy chatu. `secure/` je na serveru blokované Caddym
 *  (403), takže se soubory dají číst JEN přes api/chat_file.php s přihlášením. */
function crmChatUploadDir(): string {
    return dirname(__DIR__) . '/secure/chat/';
}

/** Povolené typy příloh: MIME → přípona. Whitelist, ne blacklist. */
function crmChatAllowedTypes(): array {
    return [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'image/heic' => 'heic', 'image/heif' => 'heif',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/csv' => 'csv',
        'application/zip' => 'zip', 'application/x-zip-compressed' => 'zip',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'video/mp4' => 'mp4', 'video/quicktime' => 'mov',
        'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/wav' => 'wav',
    ];
}

/** Obrázek, který prohlížeč umí ukázat rovnou v bublině (HEIC jen Safari). */
function crmChatIsImageMime(string $mime): bool {
    return in_array(strtolower($mime), ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif'], true);
}

/** Strop pro přílohu chatu. Web zvládne 64 MB (.user.ini kvůli 360° fotkám),
 *  ale chat je společná nástěnka — 25 MB na soubor bohatě stačí na fotky,
 *  PDF i krátké video a nezaplní disk. Fotky se navíc zmenšují v prohlížeči. */
const AFX_CHAT_FILE_CAP = 25 * 1024 * 1024;

/** Kolik smí mít jeden soubor podle nastavení PHP (bajty). */
function crmChatMaxUploadBytes(): int {
    $toBytes = static function (string $v): int {
        $v = trim($v);
        if ($v === '') return 0;
        $unit = strtolower(substr($v, -1));
        $n = (int)$v;
        if ($unit === 'g') return $n * 1024 * 1024 * 1024;
        if ($unit === 'm') return $n * 1024 * 1024;
        if ($unit === 'k') return $n * 1024;
        return $n;
    };
    $vals = array_filter([$toBytes((string)ini_get('upload_max_filesize')), $toBytes((string)ini_get('post_max_size'))]);
    $vals[] = AFX_CHAT_FILE_CAP;
    return min($vals);
}

/**
 * Uložená relativní cesta přílohy → absolutní cesta na disku, nebo null.
 * Jediné místo, které rozhoduje, jestli soubor smí ven: musí ležet UVNITŘ
 * secure/chat (žádné ../ ven) a existovat. Používá výdej i mazání příloh.
 */
function crmChatResolveFilePath(string $relative): ?string {
    $base = realpath(crmChatUploadDir());
    if ($base === false) { return null; }
    $abs = realpath(dirname(__DIR__) . '/' . ltrim($relative, '/'));
    if ($abs === false || !is_file($abs)) { return null; }
    if (strncmp($abs, rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, strlen(rtrim($base, DIRECTORY_SEPARATOR)) + 1) !== 0) { return null; }
    return $abs;
}

/** Přílohy k daným zprávám: [message_id => [ {id,name,size,mime,is_image}, … ]] */
function crmChatFilesForMessages(array $messageIds): array {
    global $pdo;
    $ids = array_values(array_unique(array_map('intval', $messageIds)));
    $ids = array_filter($ids, static fn($i) => $i > 0);
    if (!$ids) { return []; }
    $out = [];
    try {
        $in = implode(',', $ids);
        $q = $pdo->query("SELECT id, message_id, file_name, file_mime, file_size
                          FROM staff_chat_files WHERE message_id IN ($in) ORDER BY id ASC");
        foreach ($q as $r) {
            $out[(int)$r['message_id']][] = [
                'id'       => (int)$r['id'],
                'name'     => (string)$r['file_name'],
                'mime'     => (string)$r['file_mime'],
                'size'     => (int)$r['file_size'],
                'is_image' => crmChatIsImageMime((string)$r['file_mime']),
                'url'      => 'api/chat_file.php?id=' . (int)$r['id'],
            ];
        }
    } catch (Throwable $e) { error_log('crmChatFilesForMessages: ' . $e->getMessage()); }
    return $out;
}

/** Aktér chatu = přihlášený zaměstnanec (technik nebo admin účet). */
function crmChatActor(): ?array {
    if (!empty($_SESSION['tech_id'])) return ['technician', (int)$_SESSION['tech_id']];
    if (is_numeric($_SESSION['user_id'] ?? null)) return ['user', (int)$_SESSION['user_id']];
    return null;
}

/* ─────────────────────────  KLIENTSKÁ DOMÉNA (applefix.help)  ────────────────
 * Klientský portál běží na vlastní doméně; admin CRM na admin.applefix.cloud.
 * Stejný kód, chování se větví podle HTTP hostu. Admin doména se NEMĚNÍ.
 * ---------------------------------------------------------------------------- */

/** Doména klientského portálu (nastavitelná; prázdná = vypnuto). */
function crmClientDomain(): string {
    return strtolower(trim((string)get_setting('client_domain', 'applefix.help')));
}

/** Přišel aktuální požadavek přes klientskou doménu? */
function crmIsClientDomain(): bool {
    $d = crmClientDomain();
    if ($d === '') return false;
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $h = preg_replace('/:\d+$/', '', $h);
    return $h === $d || $h === 'www.' . $d;
}

/** Absolutní URL klientského portálu pro e-maily/QR na dokumentech.
 *  Na novou doménu se přepne až settingem client_domain_live=1 (po ověření,
 *  že doména má certifikát a jede) — do té doby zůstávají odkazy staré. */
function crmClientPortalUrl(): string {
    $d = crmClientDomain();
    if ($d !== '' && get_setting('client_domain_live', '0') === '1') {
        return 'https://' . $d . '/login.php';
    }
    return 'https://admin.applefix.cloud/login.php';
}

/* ─────────────────────────  ČAS STRÁVENÝ V SYSTÉMU  ──────────────────────────
 * Měří aktivní čas každého zaměstnance v CRM (zdroj: 20s poller upozornění —
 * běží, dokud je CRM otevřené). Slouží ve statistikách hlavně pro Bosse/adminy,
 * jejichž práce (správa a vývoj CRM) není vázaná na zakázky — odměna se jim
 * počítá z hodin v systému × hodinová sazba z karty zaměstnance.
 * ---------------------------------------------------------------------------- */

/** Tabulka staff_activity: (kdo, den) → aktivní sekundy + poslední aktivita. */
function ensureStaffActivityTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS staff_activity (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            actor_type VARCHAR(20) NOT NULL,
            actor_id INT NOT NULL,
            day DATE NOT NULL,
            seconds INT NOT NULL DEFAULT 0,
            last_seen DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_actor_day (actor_type, actor_id, day),
            KEY idx_day (day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
    } catch (Throwable $e) { error_log('ensureStaffActivityTable: ' . $e->getMessage()); }
}

/** Zaznamená aktivitu přihlášeného zaměstnance (volá se z 20s polleru).
 *  Mezera do 90 s = souvislá práce (přičte se); delší pauza se nepočítá. */
function crmTrackStaffActivity(): void {
    global $pdo;
    try {
        if (!isset($pdo)) return;
        if (!empty($_SESSION['tech_id'])) {
            $type = 'technician'; $id = (int)$_SESSION['tech_id'];
        } elseif (is_numeric($_SESSION['user_id'] ?? null)) {
            $type = 'user'; $id = (int)$_SESSION['user_id'];
        } else {
            return;
        }
        if (!$pdo->inTransaction()) { ensureStaffActivityTable(); }
        $pdo->prepare(
            "INSERT INTO staff_activity (actor_type, actor_id, day, seconds, last_seen)
             VALUES (?, ?, CURDATE(), 0, NOW())
             ON DUPLICATE KEY UPDATE
                seconds = seconds + IF(TIMESTAMPDIFF(SECOND, last_seen, NOW()) BETWEEN 0 AND 90,
                                       TIMESTAMPDIFF(SECOND, last_seen, NOW()), 0),
                last_seen = NOW()"
        )->execute([$type, $id]);
    } catch (Throwable $e) { /* měření nesmí nikdy shodit poller */ }
}

/** Sloupec technicians.pay_by_time — zaměstnanec odměňovaný z ČASU v systému
 *  (brigádník/správce), ne ze zakázek. Nastavuje admin na kartě zaměstnance. */
function ensurePayByTimeColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM technicians LIKE 'pay_by_time'")->fetch()) {
            $pdo->exec("ALTER TABLE technicians ADD COLUMN pay_by_time TINYINT(1) NOT NULL DEFAULT 0");
        }
        $done = true;
    } catch (Throwable $e) { error_log('ensurePayByTimeColumn: ' . $e->getMessage()); }
}

/** Aktivní čas v systému v období: časy techniků (tech_id => sekundy) a
 *  ZVLÁŠŤ samostatné admin účty (users) — admin je vlastní osoba s vlastním
 *  řádkem ve statistikách, NIC se nemapuje na techniky (žádné domněnky).
 *  @return array{tech: array<int,int>, users: array<int, array{name:string, seconds:int}>} */
function crmGetSystemTime(string $from, string $to): array {
    global $pdo;
    $out = ['tech' => [], 'users' => []];
    try {
        ensureStaffActivityTable();
        $st = $pdo->prepare(
            "SELECT sa.actor_type, sa.actor_id, SUM(sa.seconds) AS secs
             FROM staff_activity sa WHERE sa.day BETWEEN ? AND ?
             GROUP BY sa.actor_type, sa.actor_id");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            $secs = (int)$r['secs'];
            if ($r['actor_type'] === 'technician') {
                $out['tech'][(int)$r['actor_id']] = ($out['tech'][(int)$r['actor_id']] ?? 0) + $secs;
            } else {
                $us = $pdo->prepare("SELECT full_name, username FROM users WHERE id = ?");
                $us->execute([(int)$r['actor_id']]);
                if ($u = $us->fetch()) {
                    $out['users'][] = ['name' => (string)($u['full_name'] ?: $u['username']), 'seconds' => $secs];
                }
            }
        }
    } catch (Throwable $e) {}
    return $out;
}

/* ─────────────────────────────  ZÁLOHOVÁNÍ CRM  ───────────────────────────────
 * Kompletní záloha každých ~15 minut: DB dump (gzip) + uploads (tar.gz) + kód
 * (tar.gz jen při změně git verze). Spouští se samo z notify_poll/webhooku
 * (poor-man's cron — žádný systémový cron není potřeba). Retence 48 hodin.
 * Obnova ze Nastavení → Zálohy (jen admin), před obnovou pojistná záloha.
 * ---------------------------------------------------------------------------- */

/** Adresář záloh — PŘEDNOSTNĚ mimo webroot (../crm-backups vedle aplikace),
 *  fallback backups/ v aplikaci chráněný .htaccess. */
function crmBackupBaseDir(): string {
    $root = dirname(__DIR__);                    // kořen aplikace
    $protect = static function (string $d): void {
        // ochrana pro případ, že by adresář byl v dosahu webu: Apache deny +
        // prázdný index (nginx directory listing) — defense-in-depth
        if (!file_exists($d . '/.htaccess')) { @file_put_contents($d . '/.htaccess', "Require all denied\n"); }
        if (!file_exists($d . '/index.html')) { @file_put_contents($d . '/index.html', ''); }
    };
    $pick = static function (string $base) use ($protect): ?string {
        if (!is_dir($base) && !@mkdir($base, 0750, true)) return null;
        if (!is_writable($base)) return null;
        $protect($base);
        // vlastní úložiště s náhodným jménem — i kdyby byl adresář omylem
        // veřejně dostupný (nginx ignoruje .htaccess), cesta není uhodnutelná
        $tokenFile = $base . '/.token';
        $token = trim((string)@file_get_contents($tokenFile));
        if (!preg_match('/^[a-f0-9]{24}\z/', $token)) {
            $token = bin2hex(random_bytes(12));
            @file_put_contents($tokenFile, $token);
            @chmod($tokenFile, 0600);
        }
        $store = $base . '/store-' . $token;
        if (!is_dir($store) && !@mkdir($store, 0750, true)) return null;
        $protect($store);
        return $store;
    };
    return $pick(dirname($root) . '/crm-backups')   // primárně mimo webroot
        ?? $pick($root . '/backups')                // fallback v aplikaci
        ?? sys_get_temp_dir() . '/crm-backups';     // nouzově (nemělo by nastat)
}

/** Dočasný my.cnf s přihlášením k DB — heslo nesmí do příkazové řádky (ps). */
function crmBackupMysqlCnf(): string {
    $f = crmBackupBaseDir() . '/.my.cnf';
    if (!is_file($f)) { @touch($f); }
    @chmod($f, 0600);                                // práva PŘED zápisem hesla
    $esc = static fn(string $v): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
    @file_put_contents($f, "[client]\nhost=" . $esc(DB_HOST) . "\nuser=" . $esc(DB_USER) . "\npassword=" . $esc(DB_PASS) . "\n");
    return $f;
}

/** Najde binárku (mysqldump/mariadb-dump apod.) — první existující vyhraje. */
function crmBackupFindBin(array $candidates): ?string {
    foreach ($candidates as $c) {
        $p = trim((string)@shell_exec('command -v ' . escapeshellarg($c) . ' 2>/dev/null'));
        if ($p !== '') return $p;
    }
    return null;
}

/**
 * Provede kompletní zálohu HNED (blokující, řádově sekundy).
 * @return array{0:bool,1:string} [ok, zpráva]
 */
function crmRunBackupNow(string $reason = 'auto'): array {
    if (!function_exists('exec')) { return [false, 'exec() není na serveru povolen']; }
    $base = crmBackupBaseDir();

    // probíhající OBNOVA má přednost — běžná záloha počká na další cyklus
    // (pojistná 'prerestore' záloha je součástí obnovy, ta projít musí)
    if ($reason !== 'prerestore') {
        $rl = @fopen($base . '/.restore.lock', 'c');
        if ($rl) {
            if (!flock($rl, LOCK_EX | LOCK_NB)) { fclose($rl); return [false, 'Právě probíhá obnova zálohy']; }
            flock($rl, LOCK_UN); fclose($rl);
        }
    }

    $lock = @fopen($base . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { return [false, 'Záloha už právě běží']; }
    $dir = null;
    try {
        $root = dirname(__DIR__);

        // binárka musí existovat DŘÍV, než cokoli vytvoříme
        $dump = crmBackupFindBin(['mysqldump', 'mariadb-dump']);
        if ($dump === null) { return [false, 'mysqldump není k dispozici']; }

        $stamp = date('Ymd_His');
        $prefix = ($reason === 'prerestore') ? 'prerestore_' : 'backup_';
        $dir = $base . '/' . $prefix . $stamp;
        if (!@mkdir($dir, 0750, true)) { $dir = null; return [false, 'Nelze vytvořit adresář zálohy']; }

        // ── 1) databáze (kompletní: zakázky, klienti, faktury, historie…) ──
        $cnf = crmBackupMysqlCnf();
        $dbFile = $dir . '/db.sql.gz';
        $pipeline = escapeshellarg($dump) . ' --defaults-extra-file=' . escapeshellarg($cnf)
             . ' --single-transaction --quick --routines --triggers ' . escapeshellarg(DB_NAME)
             . ' 2>' . escapeshellarg($dir . '/db.err') . ' | gzip > ' . escapeshellarg($dbFile);
        // pipefail: jinak by exit kód patřil gzipu a selhání dumpu by se maskovalo
        exec('bash -c ' . escapeshellarg('set -o pipefail; ' . $pipeline), $o1, $rc1);
        $gzOk = is_file($dbFile) && filesize($dbFile) >= 1024;
        if ($gzOk) { exec('gunzip -t ' . escapeshellarg($dbFile) . ' 2>/dev/null', $oT, $rcT); $gzOk = ($rcT === 0); }
        if ($rc1 !== 0 || !$gzOk) {
            $err = trim((string)@file_get_contents($dir . '/db.err'));
            return [false, 'Dump databáze selhal' . ($err !== '' ? ': ' . mb_substr($err, 0, 200) : '')];
        }
        @unlink($dir . '/db.err');
        $dirDone = false;   // od teď máme validní dump

        // ── 2) nahrané soubory (fotky zakázek, podpisy, přílohy reklamací) ──
        if (is_dir($root . '/uploads')) {
            exec('tar -czf ' . escapeshellarg($dir . '/files.tar.gz') . ' -C ' . escapeshellarg($root) . ' uploads 2>/dev/null', $o2, $rc2);
        }

        // ── 3) kód CRM — jen když se změnila git verze od poslední zálohy ──
        $gitHash = trim((string)@shell_exec('cd ' . escapeshellarg($root) . ' && git rev-parse HEAD 2>/dev/null'));
        $lastHash = (string)@file_get_contents($base . '/.last_code_hash');
        if ($gitHash === '' || $gitHash !== $lastHash) {
            exec('tar -czf ' . escapeshellarg($dir . '/code.tar.gz')
               . ' --exclude=./.git --exclude=./uploads --exclude=./backups --exclude=./print-bridge/.venv'
               . ' -C ' . escapeshellarg($root) . ' . 2>/dev/null', $o3, $rc3);
            if ($gitHash !== '') { @file_put_contents($base . '/.last_code_hash', $gitHash); }
        }

        // ── 4) metadata (pro přehled v UI) ──
        global $pdo;
        $counts = ['orders' => null, 'customers' => null];
        try {
            $counts['orders'] = (int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
            $counts['customers'] = (int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
        } catch (Throwable $e) {}
        @file_put_contents($dir . '/meta.json', json_encode([
            'time' => date('c'), 'reason' => $reason, 'git' => substr($gitHash, 0, 10),
            'db_bytes' => @filesize($dbFile) ?: 0,
            'files_bytes' => @filesize($dir . '/files.tar.gz') ?: 0,
            'code_bytes' => @filesize($dir . '/code.tar.gz') ?: 0,
            'orders' => $counts['orders'], 'customers' => $counts['customers'],
        ], JSON_UNESCAPED_UNICODE));

        // ── 5) retence: starší 48 h pryč (vždy ale ponechat 10 nejnovějších) ──
        $all = array_merge(glob($base . '/backup_*', GLOB_ONLYDIR) ?: [], glob($base . '/prerestore_*', GLOB_ONLYDIR) ?: []);
        usort($all, static fn($a, $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));   // dle času, ne názvu
        foreach (array_slice($all, 10) as $oldDir) {
            if (@filemtime($oldDir) < time() - 48 * 3600) {
                exec('rm -rf ' . escapeshellarg($oldDir));
            }
        }

        set_setting('backup_last_run', (string)time());
        set_setting('backup_last_status', 'OK ' . date('d.m.Y H:i:s') . ' (' . basename($dir) . ')');
        $dirDone = true;
        return [true, basename($dir)];
    } finally {
        // neúspěch nesmí nechat na disku rozbitou/prázdnou zálohu
        if ($dir !== null && empty($dirDone)) { exec('rm -rf ' . escapeshellarg($dir)); }
        flock($lock, LOCK_UN); fclose($lock);
    }
}

/** Seznam záloh pro UI (nejnovější první). */
function crmListBackups(): array {
    $base = crmBackupBaseDir();
    $out = [];
    foreach (array_merge(glob($base . '/backup_*', GLOB_ONLYDIR) ?: [], glob($base . '/prerestore_*', GLOB_ONLYDIR) ?: []) as $d) {
        $meta = json_decode((string)@file_get_contents($d . '/meta.json'), true) ?: [];
        $out[] = [
            'name' => basename($d),
            'time' => @filemtime($d) ?: 0,
            'db_bytes' => (int)($meta['db_bytes'] ?? (@filesize($d . '/db.sql.gz') ?: 0)),
            'files_bytes' => (int)($meta['files_bytes'] ?? 0),
            'code_bytes' => (int)($meta['code_bytes'] ?? 0),
            'git' => (string)($meta['git'] ?? ''),
            'orders' => $meta['orders'] ?? null,
            'customers' => $meta['customers'] ?? null,
            'prerestore' => str_starts_with(basename($d), 'prerestore_'),
        ];
    }
    usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}

/**
 * Obnoví zálohu: nejdřív POJISTNÁ záloha aktuálního stavu, pak import DB
 * a rozbalení uploads. Kód se automaticky NEobnovuje (řeší git) — jen upozorní.
 * @return array{0:bool,1:string}
 */
function crmRestoreBackup(string $name): array {
    if (!preg_match('/^(backup|prerestore)_\d{8}_\d{6}\z/', $name)) { return [false, 'Neplatný název zálohy']; }
    $base = crmBackupBaseDir();
    $dir = $base . '/' . $name;
    $dbFile = $dir . '/db.sql.gz';
    if (!is_file($dbFile)) { return [false, 'Záloha neobsahuje databázi']; }

    // zámek přes CELOU obnovu — druhé kliknutí ani auto-záloha nesmí běžet souběžně
    $rlock = @fopen($base . '/.restore.lock', 'c');
    if (!$rlock || !flock($rlock, LOCK_EX | LOCK_NB)) { return [false, 'Obnova už právě probíhá — vydržte, může trvat i minuty.']; }
    try {
        // pojistka: záloha AKTUÁLNÍHO stavu, kdyby obnova byla omyl
        [$okPre, $msgPre] = crmRunBackupNow('prerestore');
        if (!$okPre) { return [false, 'Pojistná záloha selhala (' . $msgPre . ') — obnova přerušena']; }

        $mysql = crmBackupFindBin(['mysql', 'mariadb']);
        if ($mysql === null) { return [false, 'mysql klient není k dispozici']; }
        $cnf = crmBackupMysqlCnf();
        $errF = $base . '/.restore.err';
        exec('bash -c ' . escapeshellarg('set -o pipefail; gunzip -c ' . escapeshellarg($dbFile) . ' | ' . escapeshellarg($mysql)
           . ' --defaults-extra-file=' . escapeshellarg($cnf) . ' ' . escapeshellarg(DB_NAME)
           . ' 2>' . escapeshellarg($errF)), $o, $rc);
        if ($rc !== 0) {
            $err = trim((string)@file_get_contents($errF));
            return [false, 'Import databáze selhal' . ($err !== '' ? ': ' . mb_substr($err, 0, 200) : '') . '. Aktuální stav je v pojistné záloze.'];
        }
        @unlink($errF);

        $root = dirname(__DIR__);
        if (is_file($dir . '/files.tar.gz')) {
            exec('tar -xzf ' . escapeshellarg($dir . '/files.tar.gz') . ' -C ' . escapeshellarg($root) . ' 2>/dev/null');
        }

        // audit AŽ PO importu — záznam o obnově přežije vrácení databáze zpět
        crmAuditLog('system.backup_restore', [
            'entity_type' => 'system',
            'summary' => 'Obnovena záloha ' . $name . ' (pojistná kopie stavu před obnovou: ano)',
        ]);
        set_setting('backup_last_status', 'OBNOVENO z ' . $name . ' — ' . date('d.m.Y H:i:s'));
        return [true, 'Obnoveno ze zálohy ' . $name];
    } finally {
        flock($rlock, LOCK_UN); fclose($rlock);
    }
}

/** Poor-man's cron: zavolat z častých requestů (poll/webhook). Levný check —
 *  když od poslední zálohy uplynulo 15+ minut, spustí zálohu na pozadí. */
function crmBackupMaybeSchedule(): void {
    try {
        $last = (int)get_setting('backup_last_attempt', '0');
        if (time() - $last < 900) return;                       // 15 minut
        if (!function_exists('exec')) return;
        set_setting('backup_last_attempt', (string)time());     // claim (proti souběhu)
        $php = crmBackupFindBin(['php', 'php8.3', 'php8.2', 'php8.1']);
        $script = dirname(__DIR__) . '/scripts/backup_crm.php';
        if ($php !== null && is_file($script)) {
            exec('nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' > /dev/null 2>&1 &');
        } else {
            // ať je problém vidět v UI Zálohy, ne aby zálohy tiše neběžely
            set_setting('backup_last_status', 'CHYBA: nelze spustit zálohu (' . ($php === null ? 'php-cli nenalezen' : 'chybí scripts/backup_crm.php') . ')');
        }
    } catch (Throwable $e) { /* záloha nesmí nikdy shodit request */ }
}

/** Denní synchronizace katalogů dodavatelů (v4.0.0) — stejný „poor-man's cron" jako
 *  zálohy: levná kontrola z notify_poll; jednou denně po 5:00 spustí na pozadí
 *  scripts/sync_supplier_catalogs.php (ceny, dostupnost, zmizelé díly). */
function crmSupplierSyncMaybeSchedule(): void {
    try {
        if ((int)date('G') < 5) return;
        if ((string)get_setting('supplier_sync_day', '') === date('Y-m-d')) return;
        set_setting('supplier_sync_day', date('Y-m-d'));       // claim (proti souběhu)
        crmSupplierSyncStart();
    } catch (Throwable $e) { /* synchronizace nesmí nikdy shodit request */ }
}

/** Připomínka vedení (v4.0.0): v 9:00 a ve 14:00 (první poll po tom čase), když na
 *  nákupním seznamu čekají díly k objednání → push manažerům, Bossovi a adminům. */
function crmProcurementReminderMaybe(): void {
    global $pdo;
    try {
        $h = (int)date('G');
        $slot = $h >= 14 ? '14' : ($h >= 9 ? '09' : '');
        if ($slot === '') return;
        $key = date('Y-m-d') . ' ' . $slot;
        if ((string)get_setting('procurement_reminder_slot', '') === $key) return;
        set_setting('procurement_reminder_slot', $key);          // claim (proti souběhu)
        ensureProcurementSchema();
        $r = $pdo->query("SELECT COUNT(*) n, SUM(priority = 'today') t, COUNT(DISTINCT supplier_key) s FROM purchase_requests WHERE status = 'pending'")->fetch(PDO::FETCH_ASSOC);
        $n = (int)($r['n'] ?? 0);
        if ($n === 0) return;
        require_once __DIR__ . '/push.php';
        $body = $n . ' ' . ($n === 1 ? 'díl čeká' : ($n < 5 ? 'díly čekají' : 'dílů čeká')) . ' na objednání'
            . ((int)$r['s'] > 1 ? ' u ' . (int)$r['s'] . ' dodavatelů' : '')
            . ((int)$r['t'] > 0 ? ' — ' . (int)$r['t'] . '× spěchá (ještě dnes)' : '');
        $keys = [];
        foreach ($pdo->query("SELECT id FROM technicians WHERE is_active = 1 AND role IN ('manager','boss')") as $t) { $keys[] = 'tech:' . (int)$t['id']; }
        try { foreach ($pdo->query("SELECT id FROM users WHERE role = 'admin'") as $u) { $keys[] = 'user:' . (int)$u['id']; } } catch (Throwable $e) {}
        foreach (array_unique($keys) as $k) {
            pushToStaff($pdo, $k, 'Nákupní seznam', $body, ['data' => ['url' => 'nakupni-seznam.php'], 'thread' => 'procurement']);
        }
    } catch (Throwable $e) { /* připomínka nesmí shodit request */ }
}

/** Spustí synchronizaci na pozadí (i tlačítko „Synchronizovat teď"). $skey = jen jeden dodavatel. */
function crmSupplierSyncStart(string $skey = ''): bool {
    if (!function_exists('exec')) return false;
    $php = crmBackupFindBin(['php', 'php8.3', 'php8.2', 'php8.1']);
    $script = dirname(__DIR__) . '/scripts/sync_supplier_catalogs.php';
    if ($php === null || !is_file($script)) return false;
    exec('nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ($skey !== '' ? ' ' . escapeshellarg($skey) : '') . ' > /dev/null 2>&1 &');
    return true;
}

/* ─────────────────────────────  AUDITNÍ HISTORIE  ─────────────────────────────
 * Spolehlivý záznam „kdo — kdy — co udělal" napříč CRM. Jméno aktéra se ukládá
 * NATVRDO do řádku (ne jen ID), aby historie zůstala čitelná i po smazání účtu.
 * Zápis do historie NIKDY neshodí samotnou akci (vše v try/catch).
 * ---------------------------------------------------------------------------- */

/** Vytvoří tabulku audit_log (jednou za request). NIKDY nevolat uvnitř transakce
 *  — DDL by transakci implicitně potvrdilo. crmAuditLog to hlídá sám. */
function ensureAuditLogTable(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            actor_type VARCHAR(20) NOT NULL DEFAULT 'system',
            actor_id INT NULL,
            actor_name VARCHAR(190) NOT NULL DEFAULT '',
            actor_role VARCHAR(30) NULL,
            action VARCHAR(60) NOT NULL,
            entity_type VARCHAR(30) NULL,
            entity_id INT NULL,
            entity_label VARCHAR(190) NULL,
            summary VARCHAR(255) NULL,
            details MEDIUMTEXT NULL,
            ip_address VARCHAR(45) NULL,
            branch_id INT NULL,
            PRIMARY KEY (id),
            KEY idx_created (created_at),
            KEY idx_actor (actor_type, actor_id),
            KEY idx_entity (entity_type, entity_id),
            KEY idx_action (action)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
    } catch (Throwable $e) { error_log('ensureAuditLogTable: ' . $e->getMessage()); }
}

/** Zjistí aktéra akce ze session (nebo z explicitního override v $opts). */
function crmAuditResolveActor(array $opts): array {
    if (isset($opts['actor_type'])) {
        return [
            (string)$opts['actor_type'],
            isset($opts['actor_id']) ? (int)$opts['actor_id'] : null,
            trim((string)($opts['actor_name'] ?? '')),
            isset($opts['actor_role']) ? (string)$opts['actor_role'] : null,
        ];
    }
    // Volání bez CRM session, u kterého známe skutečného člověka (admin e-shopu přes
    // api/eshop_order_paid.php) — endpoint si aktéra nastaví pro celý požadavek.
    if (!empty($GLOBALS['crmAuditActorOverride']) && is_array($GLOBALS['crmAuditActorOverride'])
        && isset($GLOBALS['crmAuditActorOverride']['actor_type'])) {
        return crmAuditResolveActor($GLOBALS['crmAuditActorOverride']);
    }
    $name = trim((string)($_SESSION['full_name'] ?? ''));
    if (!empty($_SESSION['tech_id'])) {                 // technik (i Boss/manažer)
        $role = ($_SESSION['role'] ?? '') === 'admin' ? 'admin' : (string)($_SESSION['internal_role'] ?? $_SESSION['role'] ?? 'technician');
        return ['technician', (int)$_SESSION['tech_id'], $name !== '' ? $name : ('Technik #' . (int)$_SESSION['tech_id']), $role];
    }
    if (!empty($_SESSION['user_id'])) {                 // admin účet (users)
        return ['user', is_numeric($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null, $name !== '' ? $name : (string)($_SESSION['username'] ?? 'Administrátor'), 'admin'];
    }
    if (!empty($_SESSION['client_authenticated'])) {    // klientský portál
        return ['client', (int)($_SESSION['client_customer_id'] ?? 0), trim((string)($_SESSION['client_full_name'] ?? 'Klient')), 'client'];
    }
    return ['system', null, 'Systém', null];            // webhook / automatika
}

/**
 * Zapíše jednu položku do auditní historie. Best-effort: chyba zápisu nikdy
 * neshodí volající akci. $opts: entity_type, entity_id, entity_label, summary,
 * details (pole → JSON | řetězec), branch_id, a případný override aktéra
 * actor_type/actor_id/actor_name/actor_role (např. u přihlášení).
 */
function crmAuditLog(string $action, array $opts = []): void {
    global $pdo;
    if ($action === '' || !isset($pdo)) return;
    try {
        // DDL (vytvoření tabulky) jen mimo transakci — jinak by ji implicitně potvrdilo.
        if (!$pdo->inTransaction()) { ensureAuditLogTable(); }
        [$aType, $aId, $aName, $aRole] = crmAuditResolveActor($opts);
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip !== '') { $ip = substr(trim(explode(',', (string)$ip)[0]), 0, 45); }
        $details = $opts['details'] ?? null;
        if (is_array($details)) { $details = json_encode($details, JSON_UNESCAPED_UNICODE); }
        $stmt = $pdo->prepare("INSERT INTO audit_log
            (actor_type, actor_id, actor_name, actor_role, action, entity_type, entity_id, entity_label, summary, details, ip_address, branch_id)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $aType, $aId, ($aName !== '' ? $aName : 'Neznámý'), $aRole, $action,
            $opts['entity_type'] ?? null,
            isset($opts['entity_id']) ? (int)$opts['entity_id'] : null,
            $opts['entity_label'] ?? null,
            isset($opts['summary']) ? mb_substr((string)$opts['summary'], 0, 255) : null,   // sloupec je VARCHAR(255)
            ($details !== null && $details !== '') ? $details : null,
            ($ip !== '' ? $ip : null),
            isset($opts['branch_id']) ? (int)$opts['branch_id'] : null,
        ]);
    } catch (Throwable $e) {
        error_log('crmAuditLog selhal (' . $action . '): ' . $e->getMessage());
    }

    // Push notifikace na iOS appku (bezpečný no-op bez APNs klíče; nikdy neshodí audit).
    try {
        require_once __DIR__ . '/notify_push.php';
        crmPushDispatch($pdo, $action, $opts);
    } catch (Throwable $e) { /* push je bonus */ }
}

/** Lidský český název úkonu pro zobrazení v historii. */
function crmAuditActionLabel(string $action): string {
    static $map = [
        'auth.login' => 'Přihlášení', 'auth.logout' => 'Odhlášení', 'auth.reauth' => 'Obnovení přihlášení',
        'settings.printer' => 'Spárování tiskárny štítků',
        'label.print_failed' => 'Tisk štítku selhal',
        'order.create' => 'Vytvoření zakázky', 'order.update' => 'Úprava zakázky',
        'order.status_change' => 'Změna stavu zakázky', 'order.delete' => 'Smazání zakázky',
        'customer.create' => 'Vytvoření klienta', 'customer.update' => 'Úprava klienta',
        'customer.identity_change' => 'RUČNĚ ZMĚNĚNY údaje klienta',
        'order.customer_change' => 'RUČNĚ ZMĚNĚN klient zakázky',
        'customer.delete' => 'Smazání klienta',
        'staff.create' => 'Vytvoření zaměstnance', 'staff.update' => 'Úprava zaměstnance',
        'staff.delete' => 'Smazání zaměstnance', 'staff.permissions' => 'Změna oprávnění',
        'admin.create' => 'Povýšení na administrátora', 'admin.password' => 'Změna hesla administrátora',
        'admin.delete' => 'Odstranění administrátora', 'admin.demote' => 'Odebrání admin práv',
        'order.signature_add' => 'Podpis klienta', 'order.dates_change' => 'Zpětná změna datumů',
        'order.device_move' => 'Přesun zařízení na pobočku',
        'document.create' => 'Vytvoření dokumentu', 'document.update' => 'Úprava dokumentu',
        'document.email' => 'Odeslání dokumentu e-mailem',
        'document.signature_add' => 'Podpis dokumentu',
        'order.item_add' => 'Přidání dílu k zakázce', 'order.item_update' => 'Úprava dílu zakázky',
        'order.item_delete' => 'Odebrání dílu ze zakázky',
        'invoice.create' => 'Vystavení faktury', 'invoice.update' => 'Úprava faktury',
        'invoice.delete' => 'Smazání faktury', 'invoice.status_change' => 'Změna stavu faktury',
        'invoice.credit_note' => 'Vystavení dobropisu',
        'complaint.create' => 'Vytvoření reklamace', 'complaint.status_change' => 'Změna stavu reklamace',
        'complaint.assign' => 'Převzetí/přiřazení reklamace', 'complaint.resolution' => 'Zápis řešení reklamace',
        'complaint.media_upload' => 'Nahrání přílohy reklamace', 'complaint.media_delete' => 'Smazání přílohy reklamace',
        'complaint.result_email' => 'Odeslání vyrozumění o reklamaci',
        'complaint.signature_add' => 'Podpis reklamačního protokolu',
        'procurement.create' => 'Požadavek na díl', 'procurement.status_change' => 'Změna stavu nákupu',
        'products.import' => 'Import produktů (e-shop)', 'products.delete' => 'Smazání produktu (e-shop)',
        'kasa.sale' => 'Prodej na kase', 'kasa.cancel' => 'Storno prodeje na kase',
        'kasa.cash_move' => 'Pohyb hotovosti v kase',
        'kasa.cash_transfer' => 'Přesun hotovosti mezi pokladnami',
        'kasa.staff_advance' => 'Záloha na výplatu zaměstnanci',
        'kasa.staff_advance_settle' => 'Záloha vyúčtována (stržena z výplaty)',
        'kasa.staff_advance_storno' => 'Storno zálohy na výplatu',
        'kasa.receipt_skipped' => 'Prodej bez vytištěné účtenky',
        'kasa.vykup_payout' => 'Výplata výkupu na kase',
        'order.collected_unsigned' => 'Výdej bez podpisu klienta',
        'order.payment_set' => 'Platba při výdeji',
        'invoice.email' => 'Faktura odeslána e-mailem',
        'banka.sync' => 'Synchronizace banky', 'banka.match' => 'Párování platby s fakturou',
        'complaint.assign' => 'Převzetí/přiřazení reklamace', 'complaint.resolution' => 'Řešení reklamace',
        'complaint.media_upload' => 'Příloha k reklamaci', 'complaint.media_delete' => 'Smazání přílohy reklamace',
        'complaint.result_email' => 'Vyrozumění o reklamaci e-mailem',
        'products.create' => 'Naskladnění produktu', 'products.update' => 'Úprava produktu (e-shop)',
        'products.pcr_check' => 'Kontrola PČR u produktu',
        'product_image.upload' => 'Nahrání fotky produktu',
        'procurement.assign_order' => 'Přiřazení dílu k zakázce', 'procurement.delete' => 'Smazání požadavku na díl',
        'inventory.create' => 'Naskladnění dílu', 'inventory.update' => 'Úprava skladového dílu',
        'inventory.delete' => 'Smazání skladového dílu',
        'inventory.shortage' => 'Díl chyběl skladem',
        'inventory.assign_location' => 'Přiřazení dílů do umístění', 'inventory.set_model' => 'Model u skladových dílů',
        'location.create' => 'Nové umístění skladu', 'location.update' => 'Úprava umístění skladu',
        'location.delete' => 'Smazání umístění skladu',
        'supplier_catalog.create' => 'Přidání katalogu dodavatele',
        'settings.update' => 'Změna nastavení', 'system.update' => 'Aktualizace systému',
        'sms.sent' => 'Odeslána SMS klientovi',
        'email.sent' => 'Odeslán e-mail', 'email.failed' => 'E-mail se neodeslal',
        'accounting.period_lock' => 'Uzamčení účetního období', 'accounting.period_unlock' => 'Odemčení účetního období',
        'banka.napojeni' => 'Napojení banky', 'banka.storno' => 'Storno v bance',
        'chat.delete' => 'Smazání zprávy v chatu',
        'document.id_scan' => 'Sken dokladu totožnosti', 'document.id_scan_view' => 'Zobrazení skenu dokladu totožnosti',
        'document.media_upload' => 'Příloha k dokumentu', 'document.online_fill' => 'Dokument vyplněn klientem online',
        'document.seller_reuse' => 'Převzetí prodávajícího z dřívějšího dokladu',
        'eshop.order_paid' => 'E-shop: objednávka zaplacena', 'eshop.order_shipped' => 'E-shop: objednávka odeslána',
        'eshop.order_returned' => 'E-shop: objednávka vrácena', 'eshop.order_cancelled' => 'E-shop: objednávka zrušena',
        'eshop_customer.save' => 'E-shop: uložení zákazníka',
        'inventory.restock' => 'Naskladnění dílů', 'inventory.transfer' => 'Přesun dílů mezi pobočkami',
        'kasa.cash_doc' => 'Pokladní doklad', 'kasa.cash_doc_storno' => 'Storno pokladního dokladu',
        'kasa.eshop_pickup' => 'Výdej e-shop objednávky na kase', 'kasa.expense' => 'Výdaj z kasy',
        'kasa.opening_balance' => 'Počáteční stav kasy', 'kasa.shift_open' => 'Otevření směny kasy', 'kasa.shift_close' => 'Uzavření směny kasy',
        'model_photo.set' => 'Fotka modelu nastavena', 'model_photo.clear' => 'Fotka modelu odebrána',
        'product_video.upload' => 'Nahrání 360° videa produktu',
        'supplier_catalog.delete' => 'Smazání katalogu dodavatele',
        'system.backup_run' => 'Záloha systému', 'system.backup_restore' => 'Obnova ze zálohy',
        'order.create.warn' => 'Varování při příjmu zakázky',
    ];
    return $map[$action] ?? $action;
}

/**
 * Identita klienta (jméno/příjmení/telefon/e-mail): změny jsou POVOLENÉ všem
 * zaměstnancům, ale přepis už vyplněné hodnoty se v Historii výrazně označuje
 * jako „RUČNĚ ZMĚNĚNO" (rozhodnutí Tomáše 14.7.2026 — původní admin-only zámek
 * po incidentu se záměnou klientů nahrazen důslednou auditní stopou).
 * @return array [hodnoty_k_uložení(assoc), změněná_vyplněná_pole(map pole => [z, na])]
 */
function crmGuardCustomerIdentity(array $existing, array $posted): array {
    $fields = ['first_name', 'last_name', 'phone', 'email'];
    $isBlank = static function ($v): bool {
        $v = trim((string)$v);
        return $v === '' || in_array($v, ['-', '–', '—'], true);
    };
    $values = [];
    $changes = [];   // jen PŘEPISY už vyplněných hodnot (doplnění prázdného se nehlásí)
    foreach ($fields as $f) {
        $old = trim((string)($existing[$f] ?? ''));
        $new = array_key_exists($f, $posted) ? trim((string)$posted[$f]) : $old;
        $values[$f] = $new;
        if ($new !== $old && !$isBlank($old)) {
            $changes[$f] = ['z' => $old, 'na' => $new];
        }
    }
    return [$values, $changes];
}

/**
 * Je klient zakázky jen ZÁSTUPNÝ/nevyplněný? (prázdné/„-" příjmení a jméno prázdné
 * nebo typu „Neznámý"). Pak smí klienta k zakázce PŘIDAT/přiřadit i zaměstnanec —
 * typicky u starší zakázky, kde se skutečný klient do systému vložil až později.
 * Skutečného vyplněného klienta smí přepsat jen administrátor (ochrana proti záměně).
 */
function crmCustomerIsPlaceholder(?array $cust): bool {
    if (!$cust) return true;
    $blank = static function ($v): bool {
        $v = trim((string)$v);
        return $v === '' || in_array($v, ['-', '–', '—'], true);
    };
    $first = trim((string)($cust['first_name'] ?? ''));
    $firstLower = function_exists('mb_strtolower') ? mb_strtolower($first, 'UTF-8') : strtolower($first);
    $placeholderFirst = $blank($first) || in_array($firstLower,
        ['neznámý', 'neznamy', 'neznámá', 'neznama', 'unknown', 'zákazník', 'zakaznik', 'klient', 'customer', 'walkin', 'walk-in'], true);
    return $blank($cust['last_name'] ?? '') && $placeholderFirst;
}

/** '' / null → NULL, jinak float (čárka i tečka). Pro číselné sloupce ve strict SQL. */
function crmNumOrNull($v): ?float {
    $v = trim((string)($v ?? ''));
    if ($v === '') { return null; }
    return (float)str_replace(',', '.', $v);
}

function normalizeCustomerLanguage($lang): string {
    $lang = strtolower(trim((string)$lang));
    return in_array($lang, ['cs', 'en', 'uk'], true) ? $lang : 'cs';
}

/** Kontakt POBOČKY zakázky pro všechny dokumenty (zakázkový list, účtenky, reklamační
 *  protokol, e-maily): zakázka vystavená pobočkou nese JEJÍ adresu/telefon/e-mail.
 *  Prázdná pole pobočky = fallback na globální nastavení firmy. */
function crmOrderBranchContact($branchId): array {
    global $pdo;
    $out = [
        'label'   => '',
        'address' => trim((string)get_setting('company_address', '')),
        'phone'   => trim((string)get_setting('company_phone', '')),
        'email'   => trim((string)get_setting('company_email', '')) ?: 'info@applefix.cz',
        'hours'   => '',
    ];
    try {
        if (isset($pdo) && $pdo instanceof PDO) {
            ensurePickupReadyColumns($pdo);
            if ((int)$branchId > 0) {
                $st = $pdo->prepare('SELECT name, address, opening_hours, contact_phone, contact_email FROM branches WHERE id = ? LIMIT 1');
                $st->execute([(int)$branchId]);
                if ($b = $st->fetch(PDO::FETCH_ASSOC)) {
                    $out['label'] = trim((string)($b['name'] ?? ''));
                    if (trim((string)($b['address'] ?? '')) !== '')       { $out['address'] = trim((string)$b['address']); }
                    if (trim((string)($b['contact_phone'] ?? '')) !== '') { $out['phone'] = trim((string)$b['contact_phone']); }
                    if (trim((string)($b['contact_email'] ?? '')) !== '') { $out['email'] = trim((string)$b['contact_email']); }
                    $out['hours'] = trim((string)($b['opening_hours'] ?? ''));
                }
            }
        }
    } catch (Throwable $e) { /* fallback = globální firemní údaje */ }
    // jednořádková varianta adresy pro hlavičky dokumentů
    $out['address_inline'] = trim(preg_replace('/\s*\R\s*/u', ', ', $out['address']));
    return $out;
}

/** Odešle klientovi e-mail, že je zakázka připravena k vyzvednutí (jen jednou, přes guard
 *  pickup_notified_at). Volá se při přechodu stavu do skupiny 'completed'. */
/** Stopa po každém AUTOMATICKÉM e-mailu (audit 4. 9. 2026): dosud se výsledek
 *  smtpSendMail u automatiky zahazoval, takže při špatném SMTP mlčky vypadly
 *  všechny maily a v CRM to nebylo nikde vidět. Teď má každý pokus řádek
 *  v Historii — úspěch i selhání s důvodem — a chyba jde i do error_logu. */
function crmMailAudit(string $what, bool $ok, ?string $err, array $ctx = []): void {
    $to = (string)($ctx['to'] ?? '');
    $label = mb_substr((string)($ctx['entity_label'] ?? ''), 0, 190);
    // summary je VARCHAR(255): dlouhá chyba SMTP by ve strict módu celý řádek zahodila
    $summary = ($ok ? 'Odeslán e-mail: ' : 'E-mail se NEODESLAL: ') . $what
        . ($to !== '' ? ' → ' . $to : '')
        . ($ok ? '' : ' — ' . trim((string)$err));
    try {
        crmAuditLog($ok ? 'email.sent' : 'email.failed', [
            'entity_type' => (string)($ctx['entity_type'] ?? 'system'),
            'entity_id' => (int)($ctx['entity_id'] ?? 0),
            'entity_label' => $label,
            'summary' => mb_substr($summary, 0, 255),
            'details' => ['what' => $what, 'to' => $to, 'ok' => $ok, 'error' => $ok ? null : (string)$err],
        ]);
    } catch (Throwable $e) { /* audit nesmí shodit odeslání */ }
    if (!$ok) { error_log('E-mail „' . $what . '"' . ($label !== '' ? ' (' . $label . ')' : '') . ' → ' . $to . ' selhal: ' . (string)$err); }
}

function crmSendPickupReadyEmail(int $orderId): void
{
    global $pdo;
    if ($orderId <= 0 || !isset($pdo)) return;
    try {
        ensurePickupReadyColumns($pdo);
        ensureCustomerLanguageColumn();
        ensureOrderRepairSolutionColumn();
        $st = $pdo->prepare(
            "SELECT o.id, o.order_code, o.status, o.device_brand, o.device_model, o.pin_code,
                    o.problem_description, o.repair_solution, o.final_cost, o.estimated_cost,
                    o.pickup_notified_at, o.branch_id,
                    c.first_name, c.last_name, c.email, c.preferred_language AS cust_lang,
                    b.name AS branch_name, b.address AS branch_address, b.opening_hours AS branch_hours,
                    b.contact_phone AS branch_phone, b.contact_email AS branch_email
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             LEFT JOIN branches b ON b.id = o.branch_id
             WHERE o.id = ? LIMIT 1"
        );
        $st->execute([$orderId]);
        $o = $st->fetch();
        if (!$o) return;
        if (!empty($o['pickup_notified_at'])) return;                      // už odesláno
        if (!isOrderStatusIn((string)$o['status'], 'completed')) return;   // není připraveno
        $to = trim((string)($o['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return; // není kam poslat
        if (!function_exists('smtpSendMail')) return;

        $company = get_setting('company_name', 'AppleFix');
        $code = trim((string)($o['order_code'] ?? '')) !== '' ? (string)$o['order_code'] : ('#' . $orderId);
        $subject = $company . ' — ' . [
            'cs' => 'vaše zakázka ' . $code . ' je připravena k vyzvednutí',
            'en' => 'your order ' . $code . ' is ready for pickup',
            'uk' => 'ваше замовлення ' . $code . ' готове до видачі',
        ][normalizeCustomerLanguage($o['cust_lang'] ?? 'cs')];
        $html = crmPickupReadyEmailHtml($o);

        [$ok, $err] = smtpSendMail($to, $subject, $html);
        if ($ok) {
            $pdo->prepare("UPDATE orders SET pickup_notified_at = NOW() WHERE id = ?")->execute([$orderId]);
        }
        crmMailAudit('připraveno k vyzvednutí', (bool)$ok, $err, ['entity_type' => 'order', 'entity_id' => $orderId, 'entity_label' => $code, 'to' => $to]);
    } catch (Throwable $e) {
        error_log('crmSendPickupReadyEmail #' . $orderId . ': ' . $e->getMessage());   // best-effort — nesmí shodit změnu stavu
    }
}

/** Sloupec orders.review_email_sent_at — žádost o recenzi se každé zakázce pošle max. jednou. */
/* ═══════════════════ VĚRNOSTNÍ / KLIENTSKÁ KARTA ═══════════════════
   Každý klient má kartu (card_token) → QR na recepci ho okamžitě dohledá,
   a jde přidat do Apple/Google Peněženky. Body za dokončené zakázky.
   Nastavení v Nastavení → Integrace (loyalty_*). */

function ensureLoyaltyColumns(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM customers")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('card_token', $cols, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN card_token VARCHAR(32) NULL DEFAULT NULL");
            $pdo->exec("ALTER TABLE customers ADD UNIQUE KEY uq_card_token (card_token)");
        }
        if (!in_array('loyalty_points', $cols, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN loyalty_points INT NOT NULL DEFAULT 0");
        }
        if (!in_array('card_created_at', $cols, true)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN card_created_at TIMESTAMP NULL DEFAULT NULL");
        }
        // orders.loyalty_awarded — pojistka proti dvojímu připsání bodů za tutéž zakázku
        $oc = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('loyalty_awarded', $oc, true)) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN loyalty_awarded INT NOT NULL DEFAULT 0");
        }
        $done = true;
    } catch (Throwable $e) { error_log('ensureLoyaltyColumns: ' . $e->getMessage()); }
}

/** Nastavení věrnostního programu (s výchozími hodnotami). */
function crmLoyaltyConfig(): array {
    return [
        'enabled'         => get_setting('loyalty_enabled', '1') === '1',
        'points_per_100'  => (int)get_setting('loyalty_points_per_100', '5'),   // bodů za každých 100 Kč z ceny opravy
        'points_per_order'=> (int)get_setting('loyalty_points_per_order', '20'),// bonus za každou dokončenou zakázku
    ];
}

/** Vrátí (a případně poprvé vygeneruje) token karty klienta. */
function crmGetOrCreateCardToken(int $customerId): string {
    global $pdo;
    if ($customerId <= 0) return '';
    ensureLoyaltyColumns();
    try {
        $st = $pdo->prepare("SELECT card_token FROM customers WHERE id = ?");
        $st->execute([$customerId]);
        $tok = (string)($st->fetchColumn() ?: '');
        if ($tok !== '') return $tok;
        // nový token — krátký, čitelný, unikátní: AFXC-<10 hex>
        for ($i = 0; $i < 5; $i++) {
            $cand = 'AFXC-' . strtoupper(bin2hex(random_bytes(5)));
            try {
                $pdo->prepare("UPDATE customers SET card_token = ?, card_created_at = COALESCE(card_created_at, NOW()) WHERE id = ? AND card_token IS NULL")
                    ->execute([$cand, $customerId]);
                $re = $pdo->prepare("SELECT card_token FROM customers WHERE id = ?");
                $re->execute([$customerId]);
                $tok = (string)($re->fetchColumn() ?: '');
                if ($tok !== '') return $tok;
            } catch (Throwable $e) { /* kolize unique → zkusit znovu */ }
        }
    } catch (Throwable $e) { error_log('crmGetOrCreateCardToken: ' . $e->getMessage()); }
    return '';
}

/** Připíše věrnostní body za dokončenou (vydanou) zakázku — jen jednou. */
function crmAwardLoyaltyPoints(int $orderId): void {
    global $pdo;
    $cfg = crmLoyaltyConfig();
    if (!$cfg['enabled'] || $orderId <= 0) return;
    ensureLoyaltyColumns();
    try {
        $st = $pdo->prepare("SELECT customer_id, final_cost, estimated_cost, COALESCE(loyalty_awarded,0) awarded FROM orders WHERE id = ?");
        $st->execute([$orderId]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o || (int)$o['awarded'] > 0) return;               // už připsáno
        $custId = (int)($o['customer_id'] ?? 0);
        if ($custId <= 0 || crmIsInternalCustomer($custId)) return; // interní zakázky bez bodů
        $price = (float)($o['final_cost'] ?: $o['estimated_cost'] ?: 0);
        $pts = $cfg['points_per_order'] + (int)floor($price / 100) * $cfg['points_per_100'];
        if ($pts <= 0) $pts = $cfg['points_per_order'];
        $pdo->prepare("UPDATE orders SET loyalty_awarded = ? WHERE id = ?")->execute([$pts, $orderId]);
        $pdo->prepare("UPDATE customers SET loyalty_points = loyalty_points + ? WHERE id = ?")->execute([$pts, $custId]);
        crmGetOrCreateCardToken($custId);   // pojistka, ať má klient kartu
    } catch (Throwable $e) { error_log('crmAwardLoyaltyPoints: ' . $e->getMessage()); }
}

/** Kompletní data karty klienta pro zobrazení / pass / recepci. */
function crmClientCardData(int $customerId): ?array {
    global $pdo;
    if ($customerId <= 0) return null;
    ensureLoyaltyColumns();
    try {
        $st = $pdo->prepare("SELECT id, first_name, last_name, company, phone, email, loyalty_points, card_token, card_created_at FROM customers WHERE id = ?");
        $st->execute([$customerId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return null;
        $token = (string)($c['card_token'] ?? '');
        if ($token === '') $token = crmGetOrCreateCardToken($customerId);
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE customer_id = ?");
        $cnt->execute([$customerId]);
        $active = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE customer_id = ? AND status IN (" . orderStatusSqlIn($pdo, 'active') . ")");
        $active->execute([$customerId]);
        $name = trim((string)$c['company']) !== '' ? (string)$c['company'] : trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));
        return [
            'customer_id' => $customerId,
            'name'        => $name !== '' ? $name : ('Klient #' . $customerId),
            'phone'       => (string)($c['phone'] ?? ''),
            'email'       => (string)($c['email'] ?? ''),
            'points'      => (int)($c['loyalty_points'] ?? 0),
            'token'       => $token,
            'devices_total' => (int)$cnt->fetchColumn(),
            'devices_active' => (int)$active->fetchColumn(),
            'since'       => $c['card_created_at'] ? date('Y', strtotime((string)$c['card_created_at'])) : date('Y'),
        ];
    } catch (Throwable $e) { error_log('crmClientCardData: ' . $e->getMessage()); return null; }
}

/** Najde klienta podle tokenu karty (recepce — sken QR). */
function crmCustomerIdByCardToken(string $token): int {
    global $pdo;
    $token = trim($token);
    if ($token === '') return 0;
    try {
        ensureLoyaltyColumns();
        $st = $pdo->prepare("SELECT id FROM customers WHERE card_token = ? LIMIT 1");
        $st->execute([$token]);
        return (int)($st->fetchColumn() ?: 0);
    } catch (Throwable $e) { return 0; }
}

/** URL, kterou nese QR na kartě (recepce ji naskenuje). */
function crmCardScanUrl(string $token): string {
    $host = $_SERVER['HTTP_HOST'] ?? 'admin.applefix.cloud';
    // vždy na adminskou doménu (recepce), ne na klientskou
    if (function_exists('crmIsClientDomain') && crmIsClientDomain()) { $host = 'admin.applefix.cloud'; }
    return 'https://' . $host . '/klient-karta.php?t=' . rawurlencode($token);
}

/** Adresář s certifikáty pro peněženky (mimo web root, jen pro čtení serverem). */
function crmWalletCertDir(): string {
    $dir = __DIR__ . '/../secure/wallet';
    return $dir;
}

/** Je nativní Apple Wallet karta připravena? (nahrán Pass Type cert + WWDR + nastaveny ID) */
function crmWalletAppleReady(): bool {
    $dir = crmWalletCertDir();
    return get_setting('wallet_apple_enabled', '0') === '1'
        && get_setting('wallet_apple_pass_type_id', '') !== ''
        && get_setting('wallet_apple_team_id', '') !== ''
        && is_file($dir . '/apple_cert.p12')
        && is_file($dir . '/apple_wwdr.pem');
}

/** Je Google Wallet karta připravena? (nahrán service-account JSON + issuer ID) */
function crmWalletGoogleReady(): bool {
    $dir = crmWalletCertDir();
    return get_setting('wallet_google_enabled', '0') === '1'
        && get_setting('wallet_google_issuer_id', '') !== ''
        && is_file($dir . '/google_service_account.json');
}

function ensureReviewEmailColumn(): void {
    global $pdo;
    static $done = false;
    if ($done || !isset($pdo)) return;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'review_email_sent_at'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN review_email_sent_at TIMESTAMP NULL DEFAULT NULL");
        }
        $done = true;
    } catch (Throwable $e) { error_log('ensureReviewEmailColumn: ' . $e->getMessage()); }
}

/** Odkaz přímo do okna psaní Google recenze — pobočka Křižíkova 29 (Karlín).
 *  Place ID ChIJb5zqZRmVC0cR_ysPp2WZD8M ověřeno přes Google Places API 14.7.2026
 *  (AppleFix s.r.o., Křižíkova 29, Karlín). Přepsatelné settingem google_review_url;
 *  prázdný setting = e-maily s žádostí o recenzi vypnuté. */
function crmGoogleReviewUrl(string $lang = 'cs'): string {
    $url = trim((string)get_setting('google_review_url',
        'https://search.google.com/local/writereview?placeid=ChIJb5zqZRmVC0cR_ysPp2WZD8M'));
    if ($url !== '' && !str_contains($url, 'hl=')) {
        $url .= (str_contains($url, '?') ? '&' : '?') . 'hl=' . ($lang === 'uk' ? 'uk' : ($lang === 'en' ? 'en' : 'cs'));
    }
    return $url;
}

/**
 * Po vydání zakázky: poděkování + nenásilná žádost o hodnocení na Google.
 * Odchází v jazyce klienta, každé zakázce max. jednou (review_email_sent_at).
 * Volá se z crmNotifyOrderLifecycleEvent při přechodu do skupiny 'collected'.
 */
function crmSendOrderReviewEmail(int $orderId): void {
    global $pdo;
    if ($orderId <= 0 || !isset($pdo)) return;
    try {
        ensureReviewEmailColumn();
        ensureCustomerLanguageColumn();
        $st = $pdo->prepare(
            "SELECT o.id, o.order_code, o.status, o.review_email_sent_at,
                    c.first_name, c.last_name, c.email, c.preferred_language AS cust_lang
             FROM orders o JOIN customers c ON c.id = o.customer_id
             WHERE o.id = ? LIMIT 1");
        $st->execute([$orderId]);
        $o = $st->fetch();
        if (!$o) return;
        if (!empty($o['review_email_sent_at'])) return;                    // už odesláno
        if (!isOrderStatusIn((string)$o['status'], 'collected')) return;   // jen po vydání
        if (crmCustomerIsPlaceholder($o)) return;                          // Interní/Neznámý klient
        $to = trim((string)($o['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
        $lang = normalizeCustomerLanguage($o['cust_lang'] ?? 'cs');
        if (crmGoogleReviewUrl($lang) === '') return;                      // vypnuto v nastavení
        if (!function_exists('smtpSendMail')) return;

        $company = get_setting('company_name', 'AppleFix');
        $subject = $company . ' — ' . [
            'cs' => 'děkujeme za Vaši důvěru',
            'en' => 'thank you for your trust',
            'uk' => 'дякуємо за вашу довіру',
        ][$lang];
        [$ok, $err] = smtpSendMail($to, $subject, crmReviewRequestEmailHtml($o));
        if ($ok) {
            $pdo->prepare("UPDATE orders SET review_email_sent_at = NOW() WHERE id = ?")->execute([$orderId]);
        }
        $code = trim((string)($o['order_code'] ?? '')) !== '' ? (string)$o['order_code'] : ('#' . $orderId);
        crmMailAudit('poděkování + žádost o recenzi', (bool)$ok, $err, ['entity_type' => 'order', 'entity_id' => $orderId, 'entity_label' => $code, 'to' => $to]);
    } catch (Throwable $e) {
        error_log('crmSendOrderReviewEmail #' . $orderId . ': ' . $e->getMessage());   // best-effort — nesmí shodit změnu stavu
    }
}

/** HTML e-mailu s poděkováním a žádostí o Google recenzi — „liquid glass" pojetí:
 *  jemné modravé pozadí, prosvětlená skleněná karta s vrstveným okrajem a měkkým
 *  stínem, zlaté hvězdy, tmavé pill CTA přímo do okna psaní recenze. Tabulkový
 *  layout + inline styly (Mail/Gmail/Outlook safe). Formální, vděčný tón, cs/en/uk. */
function crmReviewRequestEmailHtml(array $o): string
{
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $lang = normalizeCustomerLanguage($o['cust_lang'] ?? 'cs');
    $T = [
        'cs' => [
            'order' => 'Zakázka', 'hero' => 'Děkujeme, že jste si vybrali AppleFix',
            'body' => 'Dobrý den,<br>vaše zakázka <b>%s</b> byla dokončena a zařízení předáno. Děkujeme Vám za důvěru, kterou jste nám při opravě svěřili — velmi si jí vážíme.',
            'ask' => 'Pokud jste byli s naší prací a přístupem spokojeni, budeme vděčni, když věnujete minutku hodnocení na&nbsp;Google. Vaše zpětná vazba je pro nás tou nejcennější odměnou a pomáhá nám se dál zlepšovat.',
            'cta' => 'Ohodnotit AppleFix na Google',
            'note' => 'Hodnocení se týká naší pobočky Křižíkova&nbsp;29, Praha&nbsp;8&nbsp;–&nbsp;Karlín. Zabere necelou minutu.',
            'thanks' => 'Ještě jednou děkujeme a přejeme příjemný den.<br><b>Tým AppleFix</b>',
            'footer' => 'Tento e-mail byl odeslán automaticky po předání zakázky %s. Pokud jste s čímkoliv nebyli spokojeni, napište nám prosím na',
            'preheader' => 'Děkujeme za Vaši důvěru — Vaše hodnocení nám moc pomůže.',
        ],
        'en' => [
            'order' => 'Order', 'hero' => 'Thank you for choosing AppleFix',
            'body' => 'Hello,<br>your order <b>%s</b> has been completed and your device handed over. Thank you for the trust you placed in us — we truly appreciate it.',
            'ask' => 'If you were happy with our work and service, we would be grateful if you could take a minute to rate us on&nbsp;Google. Your feedback is the most valuable reward for us and helps us keep improving.',
            'cta' => 'Rate AppleFix on Google',
            'note' => 'The review is for our Křižíkova&nbsp;29 branch, Prague&nbsp;8&nbsp;–&nbsp;Karlín. It takes less than a minute.',
            'thanks' => 'Thank you once again and have a great day.<br><b>The AppleFix team</b>',
            'footer' => 'This e-mail was sent automatically after order %s was handed over. If anything fell short, please let us know at',
            'preheader' => 'Thank you for your trust — your rating would mean a lot to us.',
        ],
        'uk' => [
            'order' => 'Замовлення', 'hero' => 'Дякуємо, що обрали AppleFix',
            'body' => 'Доброго дня!<br>Ваше замовлення <b>%s</b> завершено, а пристрій передано. Дякуємо за довіру, яку ви нам виявили — ми дуже її цінуємо.',
            'ask' => 'Якщо ви задоволені нашою роботою та підходом, будемо вдячні, якщо ви приділите хвилинку та оціните нас у&nbsp;Google. Ваш відгук — найцінніша винагорода для нас і допомагає нам ставати кращими.',
            'cta' => 'Оцінити AppleFix у Google',
            'note' => 'Відгук стосується нашої філії Křižíkova&nbsp;29, Прага&nbsp;8&nbsp;–&nbsp;Карлін. Це займе менше хвилини.',
            'thanks' => 'Ще раз дякуємо та бажаємо гарного дня.<br><b>Команда AppleFix</b>',
            'footer' => 'Цей лист надіслано автоматично після видачі замовлення %s. Якщо щось було не так, напишіть нам на',
            'preheader' => 'Дякуємо за довіру — ваша оцінка нам дуже допоможе.',
        ],
    ];
    $t = fn(string $k): string => $T[$lang][$k] ?? $T['cs'][$k];

    $company = $e(get_setting('company_name', 'AppleFix'));
    $code = trim((string)($o['order_code'] ?? '')) !== '' ? $e($o['order_code']) : ('#' . (int)($o['id'] ?? 0));
    $reviewUrl = $e(crmGoogleReviewUrl($lang));
    $replyTo = $e(get_setting('smtp_from_email', 'servis@applefix.cz'));
    $logo = 'https://admin.applefix.cloud/assets/img/logo-black.png';
    $star = '<span style="color:#f5b942;font-size:26px;line-height:1;">&#9733;</span>';

    return '<!doctype html><html lang="' . $lang . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $company . '</title></head>'
        . '<body style="margin:0;padding:0;background:#e9eef7;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . $t('preheader') . '</div>'
        // podklad s jemným studeným gradientem (glass podsvícení)
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e9eef7;background-image:linear-gradient(165deg,#eef2fa 0%,#e6ecf8 55%,#e9eef4 100%);padding:36px 12px;"><tr><td align="center">'
        // „skleněná" karta: prosvětlená bílá, vrstvený okraj, měkký modravý stín
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;background-image:linear-gradient(180deg,rgba(255,255,255,.96),rgba(250,252,255,.92));border:1px solid rgba(255,255,255,.9);outline:1px solid rgba(160,180,215,.28);border-radius:24px;overflow:hidden;box-shadow:0 18px 50px rgba(70,100,160,.16),0 2px 8px rgba(70,100,160,.08);font-family:-apple-system,BlinkMacSystemFont,\'SF Pro Text\',\'Segoe UI\',Arial,sans-serif;">'

        // hlavička: logo + číslo zakázky
        . '<tr><td style="padding:26px 36px 20px;border-bottom:1px solid rgba(160,180,215,.18);">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td style="vertical-align:middle;"><img src="' . $logo . '" width="160" alt="' . $company . '" style="display:block;border:0;height:auto;"></td>'
        . '<td align="right" style="vertical-align:middle;font-size:12px;color:#9aa4b5;">' . $t('order') . ' <span style="font-family:ui-monospace,Menlo,monospace;font-weight:700;color:#111;">' . $code . '</span></td>'
        . '</tr></table></td></tr>'

        // hvězdy + titulek
        . '<tr><td align="center" style="padding:34px 36px 6px;">'
        . '<div style="letter-spacing:6px;">' . $star . $star . $star . $star . $star . '</div>'
        . '<div style="font-size:22px;font-weight:800;color:#16202e;margin-top:14px;letter-spacing:-.01em;">' . $t('hero') . '</div>'
        . '</td></tr>'

        // poděkování + prosba
        . '<tr><td style="padding:18px 44px 4px;"><div style="font-size:15px;line-height:1.7;color:#39445a;">'
        . sprintf($t('body'), $code) . '</div></td></tr>'
        . '<tr><td style="padding:14px 44px 4px;"><div style="font-size:15px;line-height:1.7;color:#39445a;">' . $t('ask') . '</div></td></tr>'

        // vnitřní skleněná buňka s CTA
        . '<tr><td align="center" style="padding:26px 36px 8px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:rgba(240,245,252,.85);background-image:linear-gradient(180deg,rgba(255,255,255,.75),rgba(233,240,250,.7));border:1px solid rgba(160,180,215,.32);border-radius:18px;">'
        . '<tr><td align="center" style="padding:26px 24px 24px;">'
        . '<a href="' . $reviewUrl . '" style="display:inline-block;background:#111111;color:#ffffff;text-decoration:none;font-size:16px;font-weight:700;padding:15px 40px;border-radius:14px;box-shadow:0 6px 18px rgba(17,17,17,.22);">&#9733;&nbsp;&nbsp;' . $t('cta') . '</a>'
        . '<div style="font-size:12px;color:#8b96aa;margin-top:14px;line-height:1.6;">' . $t('note') . '</div>'
        . '</td></tr></table></td></tr>'

        // podpis
        . '<tr><td align="center" style="padding:24px 44px 30px;"><div style="font-size:14px;line-height:1.7;color:#39445a;">' . $t('thanks') . '</div></td></tr>'

        // patička
        . '<tr><td style="padding:18px 36px 22px;border-top:1px solid rgba(160,180,215,.18);background:rgba(244,247,252,.7);">'
        . '<div style="font-size:11px;line-height:1.7;color:#9aa4b5;text-align:center;">' . sprintf($t('footer'), $code)
        . ' <a href="mailto:' . $replyTo . '" style="color:#5b7bb0;text-decoration:none;">' . $replyTo . '</a></div>'
        . '</td></tr>'

        . '</table></td></tr></table></body></html>';
}

/** Potvrzovací e-mail objednávky z vlastního e-shopu (applefix.click). Volá se JEDNOU
 *  z api/eshop_sale.php po prvním zpracování objednávky. U bankovního převodu nese
 *  platební údaje + QR platbu (SPAYD). Best-effort — nikdy neshodí zápis objednávky. */
function crmSendEshopOrderEmail(array $o): void
{
    if (!function_exists('smtpSendMail')) return;
    $to = trim((string)($o['to'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;

    $company = get_setting('company_name', 'AppleFix');
    $ref   = (string)($o['order_ref'] ?? '');
    $payId = (string)($o['pay_id'] ?? '');
    $subject = $company . ' — ' . ($payId === 'prevod'
        ? 'platební údaje k objednávce ' . $ref
        : 'potvrzení objednávky ' . $ref);

    [$ok, $err] = smtpSendMail($to, $subject, crmEshopOrderEmailHtml($o));
    crmMailAudit('potvrzení objednávky z e-shopu', (bool)$ok, $err, ['entity_type' => 'eshop_order', 'entity_label' => $ref, 'to' => $to]);
}

/** HTML potvrzení objednávky z e-shopu — světlý „glass" AppleFix design (jako review/pickup).
 *  Sekce: položky + celkem, platební blok dle metody (převod = účet/VS/QR), doručení, patička. */
function crmEshopOrderEmailHtml(array $o): string
{
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $money = fn($v) => number_format((float)$v, 0, ',', "\u{00A0}") . "\u{00A0}Kč";

    $company = 'AppleFix';
    $ref     = (string)($o['order_ref'] ?? '');
    $payId   = (string)($o['pay_id'] ?? '');
    $logo    = 'https://admin.applefix.cloud/assets/img/logo-black.png';
    $fn = trim((string)($o['name'] ?? ''));
    $fn = $fn !== '' ? ' ' . explode(' ', $fn)[0] : '';

    // Apple paleta — plochá bílá, žádné gradienty/sklo/stíny
    $ink = '#1d1d1f'; $mut = '#6e6e73'; $fnt = '#86868b';
    $hair = '#e8e8ed'; $hairS = '#d2d2d7'; $blue = '#0066cc';
    $ff = "-apple-system,BlinkMacSystemFont,'SF Pro Text','SF Pro Display','Helvetica Neue',Helvetica,Arial,sans-serif";
    // helper na text (explicitní vlastnosti = spolehlivé napříč klienty)
    $t = fn($size, $w, $lh, $color, $extra = '') => "font-family:$ff;font-size:{$size}px;font-weight:$w;line-height:$lh;color:$color;$extra";
    // micro-label sekce (verzálky, prostrkání)
    $label = fn($x) => '<div style="' . $t(11, 600, '1', $fnt, 'letter-spacing:.09em;text-transform:uppercase;padding-bottom:15px;') . '">' . $x . '</div>';

    // ── položky + celkem ────────────────────────────────────────
    $rows = '';
    foreach (($o['items'] ?? []) as $it) {
        $qty  = max(1, (int)($it['qty'] ?? 1));
        $line = (float)($it['price'] ?? 0) * $qty;
        $rows .= '<tr>'
            . '<td class="px-item" style="padding:15px 0;border-top:1px solid ' . $hair . ';' . $t(15, 400, '1.45', $ink) . '">'
            . $e($it['title'] ?? '') . ($qty > 1 ? '<span style="color:' . $fnt . ';"> · ' . $qty . '&nbsp;ks</span>' : '') . '</td>'
            . '<td align="right" style="padding:15px 0 15px 20px;border-top:1px solid ' . $hair . ';' . $t(15, 400, '1.45', $ink, 'white-space:nowrap;font-variant-numeric:tabular-nums;') . '">'
            . $money($line) . '</td></tr>';
    }
    $rows .= '<tr>'
        . '<td style="padding:18px 0 0;border-top:1px solid ' . $hairS . ';' . $t(16, 600, '1.2', $ink) . '">Celkem</td>'
        . '<td align="right" style="padding:18px 0 0 20px;border-top:1px solid ' . $hairS . ';' . $t(19, 600, '1.2', $ink, 'white-space:nowrap;font-variant-numeric:tabular-nums;letter-spacing:-.01em;') . '">'
        . $money($o['total'] ?? 0) . '</td></tr>';

    // ── platba dle metody ───────────────────────────────────────
    if ($payId === 'prevod') {
        $acc = trim((string)get_setting('acc_bank_account', ''));
        if (!function_exists('crmCzAccountToIban') && is_file(__DIR__ . '/kb_api.php')) { require_once __DIR__ . '/kb_api.php'; }
        $iban   = function_exists('crmCzAccountToIban') ? crmCzAccountToIban($acc) : '';
        $vs     = afxEshopOrderVs((int)($o['eshop_order_id'] ?? 0));
        $amount = number_format((float)($o['total'] ?? 0), 2, '.', '');
        $msgRaw = 'Objednavka ' . $ref;
        $msgAscii = strtoupper(preg_replace('/[^A-Za-z0-9 .,\/-]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', $msgRaw) ?: $msgRaw));

        $ln = fn($k, $v) => '<tr>'
            . '<td style="padding:9px 0;border-top:1px solid ' . $hair . ';' . $t(13, 400, '1.3', $mut, 'white-space:nowrap;') . '">' . $k . '</td>'
            . '<td align="right" style="padding:9px 0 9px 16px;border-top:1px solid ' . $hair . ';' . $t(14, 500, '1.3', $ink, 'font-variant-numeric:tabular-nums;') . '">' . $v . '</td></tr>';
        $lines = ($acc !== '' ? $ln('Číslo účtu', $e($acc)) : '')
            . $ln('Částka', $money($o['total'] ?? 0))
            . ($vs !== '' ? $ln('Variabilní symbol', $e($vs)) : '')
            . $ln('Zpráva', $e($msgRaw));

        $qrCell = '';
        if ($iban !== '') {
            $spayd = 'SPD*1.0*ACC:' . $iban . '*AM:' . $amount . '*CC:CZK'
                . ($vs !== '0' ? '*X-VS:' . $vs : '') . '*MSG:' . mb_substr($msgAscii, 0, 60);
            $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=324x324&margin=0&data=' . rawurlencode($spayd);
            $qrCell = '<td class="qrc" width="134" style="vertical-align:top;padding-left:24px;">'
                . '<div style="border:1px solid ' . $hair . ';border-radius:14px;padding:12px;background:#ffffff;">'
                . '<img src="' . $qrUrl . '" width="108" height="108" alt="QR platba" style="display:block;border:0;width:108px;height:108px;"></div>'
                . '<div style="' . $t(11, 400, '1.4', $fnt, 'text-align:center;padding-top:8px;') . '">QR&nbsp;platba</div></td>';
        }
        $payHead = $label('Platba převodem');
        $payInner = '<div style="' . $t(15, 400, '1.55', $ink, 'padding-bottom:18px;') . '">K dokončení objednávky zbývá úhrada bankovním převodem.</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
            . '<td style="vertical-align:top;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $lines . '</table></td>'
            . $qrCell . '</tr></table>'
            . '<div style="' . $t(13, 400, '1.6', $mut, 'padding-top:16px;') . '">Uveďte prosím variabilní symbol. Jakmile platbu přijmeme, dáme vám vědět.</div>';
    } elseif ($payId === 'karta') {
        $payHead = $label('Platba');
        $payInner = '<div style="' . $t(15, 500, '1.4', $ink) . '">Uhrazeno online kartou.</div>'
            . '<div style="' . $t(13, 400, '1.6', $mut, 'padding-top:6px;') . '">Platba proběhla úspěšně, objednávku připravujeme.</div>';
    } elseif ($payId === 'dobirka') {
        $payHead = $label('Platba dobírkou');
        $payInner = '<div style="' . $t(15, 400, '1.55', $ink) . '">Zaplatíte dopravci při převzetí zásilky.</div>';
    } else {
        $payHead = $label('Platba při vyzvednutí');
        $payInner = '<div style="' . $t(15, 400, '1.55', $ink) . '">Zaplatíte při vyzvednutí na prodejně — hotově nebo kartou.</div>';
    }

    // ── doručení ────────────────────────────────────────────────
    $shipLabel = trim((string)($o['ship_label'] ?? ''));
    $addr = $o['address'] ?? null;
    $addrHtml = '';
    if (is_array($addr) && trim((string)($addr['street'] ?? '')) !== '') {
        $addrHtml = '<div style="' . $t(14, 400, '1.5', $mut, 'padding-top:4px;') . '">'
            . $e($addr['street']) . ', ' . $e(trim(($addr['zip'] ?? '') . ' ' . ($addr['city'] ?? ''))) . '</div>';
    }

    // ── poznámka zákazníka (jen když ji v pokladně napsal) ──────
    $note = trim((string)($o['customer_note'] ?? ''));
    $noteHtml = $note !== ''
        ? '<tr><td class="px" style="padding:42px 48px 0;">' . $label('Vaše poznámka')
            . '<div style="' . $t(15, 400, '1.55', $ink) . '">' . nl2br($e($note)) . '</div></td></tr>'
        : '';

    // ── patička ─────────────────────────────────────────────────
    $cAddr  = trim((string)get_setting('company_address', ''));
    $cPhone = trim((string)get_setting('company_phone', ''));
    $cEmail = trim((string)get_setting('company_email', '')) ?: 'info@applefix.cz';
    $foot   = implode('&nbsp;&nbsp;·&nbsp;&nbsp;', array_map($e, array_filter([$cAddr, $cPhone])));

    return '<!doctype html><html lang="cs"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">'
        . '<title>' . $company . '</title>'
        . '<style>@media only screen and (max-width:620px){.px{padding-left:26px!important;padding-right:26px!important}.qrc{padding-left:18px!important}}</style>'
        . '</head>'
        . '<body style="margin:0;padding:0;background:#f5f5f7;-webkit-font-smoothing:antialiased;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">Souhrn vaší objednávky ' . $e($ref) . '.</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f7;"><tr><td align="center" style="padding:28px 0;">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;">'

        // header — logo vlevo
        . '<tr><td class="px" style="padding:46px 48px 0;">'
        . '<img src="' . $logo . '" width="116" alt="' . $company . '" style="display:block;border:0;height:auto;"></td></tr>'

        // eyebrow + titulek + úvod
        . '<tr><td class="px" style="padding:36px 48px 0;">'
        . '<div style="' . $t(12, 500, '1', $fnt, 'letter-spacing:.02em;font-variant-numeric:tabular-nums;') . '">Objednávka&nbsp;&nbsp;' . $e($ref) . '</div>'
        . '<div style="' . $t(30, 600, '1.12', $ink, 'letter-spacing:-.021em;padding-top:9px;') . '">Objednávka přijata</div>'
        . '<div style="' . $t(16, 400, '1.55', $mut, 'padding-top:13px;') . '">Dobrý den' . $e($fn) . ', děkujeme za váš nákup. Níže je souhrn'
        . ($payId === 'prevod' ? ' a údaje k platbě' : '') . '.</div></td></tr>'

        // položky
        . '<tr><td class="px" style="padding:34px 48px 0;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table></td></tr>'

        // platba
        . '<tr><td class="px" style="padding:42px 48px 0;">' . $payHead . $payInner . '</td></tr>'

        // doručení
        . '<tr><td class="px" style="padding:42px 48px 0;">' . $label('Doručení')
        . '<div style="' . $t(15, 500, '1.4', $ink) . '">' . ($shipLabel !== '' ? $e($shipLabel) : 'Dle volby v objednávce') . '</div>' . $addrHtml . '</td></tr>'

        // poznámka zákazníka (prázdná, když nic nenapsal)
        . $noteHtml

        // dotaz
        . '<tr><td class="px" style="padding:42px 48px 0;">'
        . '<div style="' . $t(14, 400, '1.6', $mut) . '">Máte dotaz? Napište na <a href="mailto:' . $e($cEmail) . '" style="color:' . $blue . ';text-decoration:none;">' . $e($cEmail) . '</a> nebo odpovězte na tento e-mail.</div></td></tr>'

        // patička
        . '<tr><td class="px" style="padding:38px 48px 48px;">'
        . '<div style="border-top:1px solid ' . $hair . ';padding-top:24px;">'
        . '<div style="' . $t(13, 600, '1.3', $ink, 'letter-spacing:-.01em;') . '">AppleFix</div>'
        . ($foot !== '' ? '<div style="' . $t(12, 400, '1.6', $fnt, 'padding-top:5px;') . '">' . $foot . '</div>' : '')
        . '<div style="padding-top:5px;"><a href="https://applefix.click" style="' . $t(12, 400, '1.6', $mut, 'text-decoration:none;') . '">applefix.click</a></div>'
        . '</div></td></tr>'

        . '</table></td></tr></table></body></html>';
}

/** HTML e-mailu „připraveno k vyzvednutí" — světlý AppleFix design (schváleno 13.7.2026):
 *  bílá karta, zelený stavový pruh, souhrn zakázky, CTA na klientský portál s PINem
 *  a kontaktní blok POBOČKY zakázky (Karlín / Černá růže — adresa, telefon, hodiny).
 *  Tabulkový layout + inline styly, snese Mail/Gmail/Outlook. */
function crmPickupReadyEmailHtml(array $o): string
{
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

    // Texty ve TŘECH jazycích — e-mail odchází v jazyce zákazníka (customers.preferred_language)
    $lang = normalizeCustomerLanguage($o['cust_lang'] ?? 'cs');
    $T = [
        'cs' => [
            'order' => 'Zakázka', 'hero' => 'Vaše zařízení je opravené a připravené k&nbsp;vyzvednutí',
            'body' => 'Dobrý den,<br>dokončili jsme opravu vašeho zařízení <b>%s</b>. Můžete se pro něj kdykoliv zastavit v&nbsp;otevírací době naší prodejny.',
            'summary' => 'SOUHRN ZAK&Aacute;ZKY', 'device' => 'Zařízení', 'repair' => 'Provedená oprava', 'price' => 'Cena opravy',
            'cta' => 'Sledovat zakázku online', 'pin' => 'Přihlásíte se svým e-mailem nebo telefonem a PINem zakázky:',
            'where' => 'KDE N&Aacute;S NAJDETE', 'hours' => 'OTEV&Iacute;RAC&Iacute; DOBA', 'map' => 'Ukázat na mapě',
            'hours_web' => 'Aktuální otevírací dobu najdete na', 'device_fallback' => 'vaše zařízení',
            'footer' => 'Tento e-mail byl odeslán automaticky po dokončení vaší zakázky. K&nbsp;vyzvednutí prosím uveďte číslo zakázky',
            'preheader' => 'Vaše zařízení %s je opravené a připravené k vyzvednutí.',
        ],
        'en' => [
            'order' => 'Order', 'hero' => 'Your device is repaired and ready for pickup',
            'body' => 'Hello,<br>we have finished repairing your <b>%s</b>. You are welcome to pick it up any time during our opening hours.',
            'summary' => 'ORDER SUMMARY', 'device' => 'Device', 'repair' => 'Repair performed', 'price' => 'Repair price',
            'cta' => 'Track your order online', 'pin' => 'Sign in with your e-mail or phone number and the order PIN:',
            'where' => 'WHERE TO FIND US', 'hours' => 'OPENING HOURS', 'map' => 'Show on map',
            'hours_web' => 'Current opening hours at', 'device_fallback' => 'your device',
            'footer' => 'This e-mail was sent automatically after your repair was completed. Please state your order number when picking up:',
            'preheader' => 'Your device %s is repaired and ready for pickup.',
        ],
        'uk' => [
            'order' => 'Замовлення', 'hero' => 'Ваш пристрій відремонтовано і готовий до видачі',
            'body' => 'Доброго дня!<br>Ми завершили ремонт вашого пристрою <b>%s</b>. Ви можете забрати його в будь-який час у години роботи нашого сервісу.',
            'summary' => 'ПІДСУМОК ЗАМОВЛЕННЯ', 'device' => 'Пристрій', 'repair' => 'Виконаний ремонт', 'price' => 'Вартість ремонту',
            'cta' => 'Відстежувати замовлення онлайн', 'pin' => 'Увійдіть, вказавши e-mail або телефон і PIN замовлення:',
            'where' => 'ДЕ НАС ЗНАЙТИ', 'hours' => 'ГОДИНИ РОБОТИ', 'map' => 'Показати на мапі',
            'hours_web' => 'Актуальні години роботи на', 'device_fallback' => 'ваш пристрій',
            'footer' => 'Цей лист надіслано автоматично після завершення вашого замовлення. Під час отримання, будь ласка, назвіть номер замовлення:',
            'preheader' => 'Ваш пристрій %s відремонтовано і готовий до видачі.',
        ],
    ];
    $t = fn(string $k): string => $T[$lang][$k] ?? $T['cs'][$k];
    // dny v uložené otevírací době jsou česky → přeložit pro EN/RU
    $dayMap = [
        'en' => ['Po' => 'Mon', 'Út' => 'Tue', 'St' => 'Wed', 'Čt' => 'Thu', 'Pá' => 'Fri', 'So' => 'Sat', 'Ne' => 'Sun', 'po domluvě' => 'by appointment'],
        'uk' => ['Po' => 'Пн', 'Út' => 'Вт', 'St' => 'Ср', 'Čt' => 'Чт', 'Pá' => 'Пт', 'So' => 'Сб', 'Ne' => 'Нд', 'po domluvě' => 'за домовленістю'],
    ];
    $dayTr = fn(string $v): string => isset($dayMap[$lang]) ? strtr($v, $dayMap[$lang]) : $v;

    $company = $e(get_setting('company_name', 'AppleFix'));
    $device  = trim(((string)($o['device_brand'] ?? '')) . ' ' . ((string)($o['device_model'] ?? '')));
    $device  = $device !== '' ? $e($device) : $t('device_fallback');
    $code    = trim((string)($o['order_code'] ?? '')) !== '' ? $e($o['order_code']) : ('#' . (int)($o['id'] ?? 0));
    // „Provedená oprava" (repair_solution) má přednost — label e-mailu už dnes říká
    // „Provedená oprava"; popis závady zůstává jen jako fallback u starých zakázek.
    $repair  = trim((string)($o['repair_solution'] ?? '')) ?: trim((string)($o['problem_description'] ?? ''));
    if ($repair !== '' && function_exists('mb_strimwidth')) { $repair = mb_strimwidth($repair, 0, 90, '…'); }
    $cost    = (float)(($o['final_cost'] ?? null) ?: ($o['estimated_cost'] ?? 0));
    $pin     = trim((string)($o['pin_code'] ?? ''));

    $branchName  = trim((string)($o['branch_name'] ?? '')) ?: $e(get_setting('company_name', 'AppleFix'));
    $branchAddr  = trim((string)($o['branch_address'] ?? '')) ?: trim((string)get_setting('company_address', ''));
    $branchPhone = trim((string)($o['branch_phone'] ?? '')) ?: trim((string)get_setting('company_phone', ''));
    $branchHours = trim((string)($o['branch_hours'] ?? ''));
    $mapUrl      = 'https://mapy.cz/?q=' . rawurlencode(preg_replace('/\s+/u', ' ', $branchAddr));
    $phoneHref   = preg_replace('/[^0-9+]/', '', $branchPhone);

    $logo   = 'https://admin.applefix.cloud/assets/img/logo-black.png';   // originální AppleFix wordmark
    $green  = '#76b82a';
    $portal = crmClientPortalUrl();   // klientský portál (applefix.help po aktivaci)

    $hoursRows = '';
    foreach (array_filter(array_map('trim', preg_split('/\r?\n/', $branchHours))) as $hl) {
        // řádek "Po – Út: 10:00 – 20:00" → popisek + hodnota
        $parts = explode(':', $hl, 2);
        if (count($parts) === 2) {
            $hoursRows .= '<tr><td style="color:#8a918a;padding-right:16px;white-space:nowrap;">' . $e($dayTr(trim($parts[0]))) . '</td><td><b>' . $e($dayTr(trim($parts[1]))) . '</b></td></tr>';
        } else {
            $hoursRows .= '<tr><td colspan="2" style="color:#33382f;">' . $e($dayTr($hl)) . '</td></tr>';
        }
    }

    $summaryRows = '<tr><td style="padding:6px 0;color:#8a918a;">' . $t('device') . '</td><td align="right" style="padding:6px 0;font-weight:700;">' . $device . '</td></tr>';
    if ($repair !== '') {
        $summaryRows .= '<tr><td style="padding:6px 0;color:#8a918a;border-top:1px dashed #e0e5db;">' . $t('repair') . '</td><td align="right" style="padding:6px 0;font-weight:700;border-top:1px dashed #e0e5db;">' . $e($repair) . '</td></tr>';
    }
    if ($cost > 0) {
        $summaryRows .= '<tr><td style="padding:6px 0;color:#8a918a;border-top:1px dashed #e0e5db;">' . $t('price') . '</td><td align="right" style="padding:6px 0;font-weight:800;font-size:16px;border-top:1px dashed #e0e5db;">' . $e(formatMoney($cost)) . '</td></tr>';
    }

    $pinNote = $pin !== ''
        ? '<div style="font-size:12px;color:#9aa19a;margin-top:10px;">' . $t('pin') . ' <b style="color:#33382f;">' . $e($pin) . '</b></div>'
        : '';

    return '<!doctype html><html lang="cs"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $company . '</title></head>'
        . '<body style="margin:0;padding:0;background:#eef1ee;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . sprintf($t('preheader'), $device) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1ee;padding:32px 12px;"><tr><td align="center">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:18px;overflow:hidden;box-shadow:0 10px 40px rgba(20,30,20,.10);font-family:-apple-system,BlinkMacSystemFont,\'SF Pro Text\',\'Segoe UI\',Arial,sans-serif;">'

        . '<tr><td style="padding:26px 36px 22px;border-bottom:1px solid #eceeec;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td style="vertical-align:middle;"><img src="' . $logo . '" width="168" alt="' . $company . '" style="display:block;border:0;height:auto;"></td>'
        . '<td align="right" style="vertical-align:middle;font-size:12px;color:#9aa19a;">' . $t('order') . ' <span style="font-family:ui-monospace,Menlo,monospace;font-weight:700;color:#111;">' . $code . '</span></td>'
        . '</tr></table></td></tr>'

        . '<tr><td style="background:' . $green . ';padding:18px 36px;">'
        . '<div style="font-size:17px;font-weight:800;color:#ffffff;">&#10003;&nbsp; ' . $t('hero') . '</div></td></tr>'

        . '<tr><td style="padding:30px 36px 8px;"><div style="font-size:15px;line-height:1.65;color:#33382f;">'
        . sprintf($t('body'), $device) . '</div></td></tr>'

        . '<tr><td style="padding:20px 36px 6px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f8f4;border:1px solid #e6ebe1;border-radius:12px;">'
        . '<tr><td style="padding:16px 20px 6px;font-size:11px;font-weight:700;letter-spacing:.08em;color:' . $green . ';">' . $t('summary') . '</td></tr>'
        . '<tr><td style="padding:2px 20px 14px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;color:#33382f;">' . $summaryRows . '</table></td></tr>'
        . '</table></td></tr>'

        . '<tr><td align="center" style="padding:24px 36px 8px;">'
        . '<a href="' . $portal . '" style="display:inline-block;background:#111;color:#fff;text-decoration:none;font-size:15px;font-weight:700;padding:14px 34px;border-radius:12px;">' . $t('cta') . '</a>' . $pinNote . '</td></tr>'

        . '<tr><td style="padding:26px 36px 6px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td width="52%" style="vertical-align:top;">'
        . '<div style="font-size:11px;font-weight:700;letter-spacing:.08em;color:#9aa19a;margin-bottom:8px;">' . $t('where') . '</div>'
        . '<div style="font-size:14px;line-height:1.6;color:#33382f;"><b>' . $e($branchName) . '</b><br>' . nl2br($e($branchAddr)) . '<br>'
        . ($branchPhone !== '' ? '<a href="tel:' . $e($phoneHref) . '" style="color:' . $green . ';text-decoration:none;font-weight:700;">' . $e($branchPhone) . '</a><br>' : '')
        . '<a href="' . $e($mapUrl) . '" style="color:' . $green . ';text-decoration:none;font-size:13px;">' . $t('map') . ' &rarr;</a></div></td>'
        . '<td width="48%" style="vertical-align:top;">'
        . '<div style="font-size:11px;font-weight:700;letter-spacing:.08em;color:#9aa19a;margin-bottom:8px;">' . $t('hours') . '</div>'
        . ($hoursRows !== ''
            ? '<table role="presentation" cellpadding="0" cellspacing="0" style="font-size:13.5px;color:#33382f;line-height:1.75;">' . $hoursRows . '</table>'
            : '<div style="font-size:13.5px;color:#33382f;">' . $t('hours_web') . ' <a href="https://applefix.cz" style="color:' . $green . ';text-decoration:none;">applefix.cz</a>.</div>')
        . '</td></tr></table></td></tr>'

        . '<tr><td style="padding:24px 36px 26px;"><div style="border-top:1px solid #eceeec;padding-top:16px;font-size:11.5px;line-height:1.7;color:#a7ada6;">'
        . $company . ' &middot; <a href="https://applefix.cz" style="color:' . $green . ';text-decoration:none;">applefix.cz</a> &middot; <a href="mailto:info@applefix.cz" style="color:#a7ada6;">info@applefix.cz</a><br>'
        . $t('footer') . ' <b style="color:#33382f;">' . $code . '</b>.</div></td></tr>'

        . '</table></td></tr></table></body></html>';
}

/** Datum spuštění „naostro" — zakázky vytvořené PŘED tímto dnem (import historie)
 *  se nepovažují za zaseknuté a NEPULZUJÍ. Od tohoto dne jede pulzování dle pravidel.
 *  Uloženo v nastavení (klíč pulse_golive_date), výchozí 2026-07-08. */
function crmGoLiveTs(): int
{
    static $ts = null;
    if ($ts !== null) return $ts;
    $d = trim((string) get_setting('pulse_golive_date', '2026-07-08'));
    $t = strtotime($d . ' 00:00:00');
    $ts = $t ?: strtotime('2026-07-08 00:00:00');
    return $ts;
}

/** CSS třída + title pro <tr> zakázky (prázdné, pokud je vše v pořádku).
 *  Importované/historické zakázky (created_at < go-live) nikdy nepulzují. */
function orderStaleRowAttrs(array $order): array
{
    if (!empty($order['created_at']) && strtotime((string)$order['created_at']) < crmGoLiveTs()) {
        return ['', ''];   // historie / import — neblikat
    }
    $sec = orderStaleSeconds($order);
    $level = getOrderStaleLevel((string)($order['status'] ?? ''), $sec);
    if ($level === null) { return ['', '']; }
    $cls = ' order-stale--' . $level;
    $title = __('stale_since') . ' ' . formatPresenceDuration($sec);
    return [$cls, $title];
}

/** Relativní čas „před X" (pro upozornění). */
function crmTimeAgo($when): string
{
    $t = is_numeric($when) ? (int)$when : strtotime((string)$when);
    if (!$t) return '';
    $s = max(0, time() - $t);
    if ($s < 60)    return 'právě teď';
    if ($s < 3600)  return 'před ' . floor($s / 60) . ' min';
    if ($s < 86400) return 'před ' . floor($s / 3600) . ' h';
    $d = floor($s / 86400);
    return 'před ' . $d . ' ' . ($d === 1.0 ? 'dnem' : ($d < 5 ? 'dny' : 'dny'));
}

/** Reálný feed do notifikačního panelu (od go-live dne dál).
 *  Skládá: zaseknuté zakázky (SLA) + poslední změny stavu + nové reklamace. */
function getCrmNotifications(int $limit = 15): array
{
    global $pdo;
    if (!isset($pdo)) return [];
    $golive = date('Y-m-d H:i:s', crmGoLiveTs());
    $items = [];

    // ikona + typ podle skupiny stavu
    $iconFor = function (string $status): array {
        switch (getOrderStatusGroup($status)) {
            case 'waiting_parts':    return ['warning', 'fa-clock'];
            case 'completed':        return ['success', 'fa-check'];
            case 'collected':        return ['success', 'fa-box-open'];
            case 'cancelled':        return ['info',    'fa-ban'];
            case 'new':              return ['info',    'fa-clipboard-list'];
            default:                 return ['info',    'fa-screwdriver-wrench'];
        }
    };

    try {
        // 1) zaseknuté zakázky (jen go-live+) — nahoře, vyžadují pozornost
        $st = $pdo->query(
            "SELECT o.id, o.order_code, o.status, o.device_model, o.created_at,
                    GREATEST(COALESCE(o.updated_at, o.created_at), o.created_at) AS act,
                    c.first_name, c.last_name
             FROM orders o JOIN customers c ON c.id = o.customer_id
             WHERE o.created_at >= " . $pdo->quote($golive) .
            " ORDER BY act ASC LIMIT 60");
        foreach ($st as $o) {
            $sec = orderStaleSeconds(['last_status_change' => $o['act'], 'created_at' => $o['created_at']]);
            $lvl = getOrderStaleLevel((string)$o['status'], $sec);
            if ($lvl === null) continue;
            $items[] = [
                'type' => 'warning', 'icon' => 'fa-triangle-exclamation',
                'title' => 'Bez pohybu: ' . $o['order_code'] . ' — ' . getOrderStatusLabel((string)$o['status']),
                'sub' => trim(($o['device_model'] ?? '') . ' · ' . formatPresenceDuration($sec)),
                'ts' => strtotime((string)$o['act']), 'url' => 'view_order.php?id=' . (int)$o['id'],
            ];
        }
    } catch (Throwable $e) { /* skip */ }

    try {
        // 2) poslední změny stavu z logu (go-live+)
        $st = $pdo->prepare(
            "SELECT l.new_status, l.changed_at, o.id, o.order_code, o.device_model
             FROM order_status_log l JOIN orders o ON o.id = l.order_id
             WHERE l.changed_at >= ? ORDER BY l.changed_at DESC LIMIT 20");
        $st->execute([$golive]);
        foreach ($st as $r) {
            [$type, $icon] = $iconFor((string)$r['new_status']);
            $items[] = [
                'type' => $type, 'icon' => $icon,
                'title' => $r['order_code'] . ' → ' . getOrderStatusLabel((string)$r['new_status']),
                'sub' => (string)($r['device_model'] ?? ''),
                'ts' => strtotime((string)$r['changed_at']), 'url' => 'view_order.php?id=' . (int)$r['id'],
            ];
        }
    } catch (Throwable $e) { /* log nemusí existovat */ }

    try {
        // 3) nové reklamace (go-live+)
        $st = $pdo->prepare(
            "SELECT id, complaint_code, device, created_at FROM complaints
             WHERE created_at >= ? ORDER BY created_at DESC LIMIT 10");
        $st->execute([$golive]);
        foreach ($st as $r) {
            $items[] = [
                'type' => 'warning', 'icon' => 'fa-rotate-left',
                'title' => 'Nová reklamace: ' . $r['complaint_code'],
                'sub' => (string)($r['device'] ?? ''),
                'ts' => strtotime((string)$r['created_at']), 'url' => 'reklamace.php',
            ];
        }
    } catch (Throwable $e) { /* tabulka nemusí existovat */ }

    try {
        // 4) nové objednávky z vlastního e-shopu (applefix.click) — go-live+.
        //    Dřív feed četl jen opravy/reklamace, takže e-shop prodeje byly v upozorněních neviditelné.
        if (function_exists('ensureEshopOrdersTable')) { ensureEshopOrdersTable(); }
        $st = $pdo->prepare(
            "SELECT id, order_ref, customer_name, total, created_at FROM eshop_orders
             WHERE created_at >= ? ORDER BY created_at DESC LIMIT 10");
        $st->execute([$golive]);
        foreach ($st as $r) {
            $who = trim((string)($r['customer_name'] ?? ''));
            $sub = ($who !== '' ? $who . ' · ' : '') . number_format((float)$r['total'], 0, ',', ' ') . ' Kč';
            $items[] = [
                'type' => 'success', 'icon' => 'fa-cart-shopping',
                'title' => 'E-shop objednávka: ' . $r['order_ref'],
                'sub' => $sub,
                'ts' => strtotime((string)$r['created_at']), 'url' => 'products.php',
            ];
        }
    } catch (Throwable $e) { /* tabulka nemusí existovat */ }

    try {
        // 5) PLATBY K PROVĚŘENÍ — jen pro vedení (admin, Boss).
        //    Firma nepřijímá částečné platby: když přijde jiná částka, než je na faktuře,
        //    systém ji sám nezaúčtuje a vedení se to musí dozvědět, ne to hledat v modulu.
        if (function_exists('crmCanManageInvoices') && crmCanManageInvoices()) {
            $st = $pdo->prepare(
                "SELECT t.id, t.booking_date, t.amount, t.vs, t.counterparty_name, t.match_note,
                        t.created_at, i.invoice_number
                 FROM bank_transactions t
                 LEFT JOIN invoices i ON i.id = t.matched_invoice_id
                 WHERE t.match_status = 'review' AND t.direction = 'in'
                   AND t.env = ? AND t.account_id = ?
                 ORDER BY t.id DESC LIMIT 10");
            // stejná logika jako kbApiEnv(), ale bez závislosti na kb_api.php (v patičce se nenačítá)
            $st->execute([get_setting('kb_env', 'sandbox') === 'prod' ? 'prod' : 'sandbox',
                          (string)get_setting('kb_account_id', '')]);
            foreach ($st as $r) {
                $items[] = [
                    'type' => 'warning', 'icon' => 'fa-money-bill-transfer',
                    'title' => 'Platba k prověření: ' . formatMoney((float)$r['amount'])
                        . ($r['vs'] ? ' (VS ' . $r['vs'] . ')' : ''),
                    'sub' => trim(($r['counterparty_name'] ?: 'bez názvu') . ' · '
                        . mb_substr((string)($r['match_note'] ?? ''), 0, 90)),
                    'ts' => strtotime((string)($r['created_at'] ?: $r['booking_date'])),
                    'url' => 'banka.php?match=review',
                ];
            }
        }
    } catch (Throwable $e) { /* modul banky nemusí být nastavený */ }

    // seřadit: nejnovější nahoře, deduplikovat podle title+ts, oříznout
    usort($items, fn($a, $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
    $seen = []; $out = [];
    foreach ($items as $it) {
        $k = $it['title'] . '|' . ($it['ts'] ?? 0);
        if (isset($seen[$k])) continue;
        $seen[$k] = 1; $out[] = $it;
        if (count($out) >= $limit) break;
    }
    return $out;
}

/* ============================================================
   EVIDENCE PŘÍTOMNOSTI ZAMĚSTNANCŮ (informativní, sekce Přehledy)
   Každý požadavek přihlášeného zaměstnance posune last_seen;
   mezera do 10 minut se přičítá do denního součtu. Klientský
   portál se neeviduje (klienti nemají $_SESSION['user_id']).
   ============================================================ */
function ensureStaffPresenceSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS `staff_presence_daily` (
        `user_id`        INT(11)   NOT NULL,
        `staff_type`     VARCHAR(8) NOT NULL DEFAULT 'user',
        `work_date`      DATE      NOT NULL,
        `seconds_active` INT(11)   NOT NULL DEFAULT 0,
        `first_seen`     DATETIME  DEFAULT NULL,
        `last_seen`      DATETIME  DEFAULT NULL,
        PRIMARY KEY (`staff_type`, `user_id`, `work_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // upgrade starší verze tabulky (bez staff_type)
    try {
        $has = $pdo->query("SHOW COLUMNS FROM staff_presence_daily LIKE 'staff_type'")->fetchAll();
        if (!$has) {
            $pdo->exec("ALTER TABLE staff_presence_daily ADD COLUMN staff_type VARCHAR(8) NOT NULL DEFAULT 'user' AFTER user_id");
            $pdo->exec("ALTER TABLE staff_presence_daily DROP PRIMARY KEY, ADD PRIMARY KEY (staff_type, user_id, work_date)");
        }
    } catch (Throwable $e) { /* best-effort */ }
}

function trackStaffPresence(PDO $pdo, string $staffType, int $staffId): void
{
    static $done = false;
    if ($done || $staffId <= 0 || !in_array($staffType, ['user', 'tech'], true)) { return; }
    $done = true; // max 1x za request

    $maxGapSeconds = 600; // aktivita s mezerou do 10 min se počítá vcelku
    $attempt = function () use ($pdo, $staffType, $staffId, $maxGapSeconds): void {
        $stmt = $pdo->prepare('SELECT seconds_active, UNIX_TIMESTAMP(last_seen) AS ls
                               FROM staff_presence_daily WHERE staff_type = ? AND user_id = ? AND work_date = CURDATE()');
        $stmt->execute([$staffType, $staffId]);
        $row = $stmt->fetch();
        if ($row) {
            $delta = time() - (int)$row['ls'];
            $add = ($delta > 0 && $delta <= $maxGapSeconds) ? $delta : 0;
            $upd = $pdo->prepare('UPDATE staff_presence_daily
                                  SET seconds_active = seconds_active + ?, last_seen = NOW()
                                  WHERE staff_type = ? AND user_id = ? AND work_date = CURDATE()');
            $upd->execute([$add, $staffType, $staffId]);
        } else {
            $ins = $pdo->prepare('INSERT IGNORE INTO staff_presence_daily
                                  (user_id, staff_type, work_date, seconds_active, first_seen, last_seen)
                                  VALUES (?, ?, CURDATE(), 0, NOW(), NOW())');
            $ins->execute([$staffId, $staffType]);
        }
    };
    try {
        $attempt();
    } catch (Throwable $e) {
        try { ensureStaffPresenceSchema($pdo); $attempt(); } catch (Throwable $e2) { /* nikdy neshodit request */ }
    }
}

/** 126 min -> "2h 6min", 42 min -> "42min" */
function formatPresenceDuration(int $seconds): string
{
    $minutes = intdiv(max(0, $seconds), 60);
    if ($minutes < 60) { return $minutes . 'min'; }
    return intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'min';
}


/* ============================================================
   SEGMENTY PŘIDĚLENÍ ZAKÁZKY (Přehledy → Čas na zakázkách)
   Od přidělení/přijetí do předání jinému technikovi nebo dokončení.
   Denní zobrazený čas = průnik segmentu s přítomností technika.
   Nezávislé na order_work_log (ten dál řídí odpracováno/výdělky).
   ============================================================ */
function ensureOrderAssignmentLogSchema(): void
{
    global $pdo;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS order_assignment_log (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            order_id      INT NOT NULL,
            technician_id INT NULL,
            started_at    DATETIME NOT NULL,
            ended_at      DATETIME NULL,
            created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_oal_order (order_id),
            INDEX idx_oal_tech (technician_id),
            INDEX idx_oal_ended (ended_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // jednorázově otevřít segmenty pro aktuálně aktivní přidělené zakázky
        if (function_exists('get_setting') && get_setting('assignment_log_backfilled', '') !== '1') {
            $pdo->exec("INSERT INTO order_assignment_log (order_id, technician_id, started_at)
                        SELECT o.id, o.technician_id, NOW()
                        FROM orders o
                        WHERE o.technician_id IS NOT NULL
                          AND o.status IN (" . orderStatusSqlIn($pdo, 'active') . ")
                          AND NOT EXISTS (SELECT 1 FROM order_assignment_log a WHERE a.order_id = o.id AND a.ended_at IS NULL)");
            if (function_exists('set_setting')) { set_setting('assignment_log_backfilled', '1'); }
        }
    } catch (Throwable $e) { /* best-effort */ }
}

/**
 * Srovná segment přidělení se skutečností: aktivní zakázka s technikem má mít
 * otevřený segment tohoto technika; předání zavře starý a otevře nový;
 * dokončení/storno (i odebrání technika) segment zavře.
 */
function assignmentSegmentSync(int $orderId, ?int $technicianId, ?string $status): void
{
    global $pdo;
    if ($orderId <= 0) { return; }
    $attempt = function () use ($pdo, $orderId, $technicianId, $status): void {
        $isActive = $status !== null && $status !== '' && isOrderStatusIn((string)$status, 'active');
        $desiredTech = ($isActive && $technicianId) ? (int)$technicianId : null;

        $stmt = $pdo->prepare('SELECT id, technician_id FROM order_assignment_log
                               WHERE order_id = ? AND ended_at IS NULL ORDER BY id DESC LIMIT 1');
        $stmt->execute([$orderId]);
        $open = $stmt->fetch();

        if ($open && ((int)$open['technician_id'] !== (int)$desiredTech || $desiredTech === null)) {
            $pdo->prepare('UPDATE order_assignment_log SET ended_at = NOW() WHERE id = ?')
                ->execute([(int)$open['id']]);
            $open = false;
        }
        if ($desiredTech !== null && !$open) {
            $pdo->prepare('INSERT INTO order_assignment_log (order_id, technician_id, started_at)
                           VALUES (?, ?, NOW())')->execute([$orderId, $desiredTech]);
        }
    };
    try {
        $attempt();
    } catch (Throwable $e) {
        // ensure (DDL) jen MIMO transakci — implicitní COMMIT by rozbil atomicitu
        if (!$pdo->inTransaction()) {
            try { ensureOrderAssignmentLogSchema(); $attempt(); } catch (Throwable $e2) { /* ignore */ }
        }
    }
}

/** Jednorázový import uvítacích zvuků z assets/greetings_import/ — přiřazení podle jmen. */
function importGreetingSounds(): void
{
    global $pdo;
    try {
        if (get_setting('greeting_sounds_imported_v1', '') === '1') { return; }
        $src = __DIR__ . '/../assets/greetings_import';
        $dst = __DIR__ . '/../uploads/greetings';
        if (!is_dir($src)) { return; }
        if (!is_dir($dst)) { mkdir($dst, 0755, true); }

        $translit = ['á'=>'a','č'=>'c','ď'=>'d','é'=>'e','ě'=>'e','í'=>'i','ň'=>'n','ó'=>'o','ř'=>'r',
                     'š'=>'s','ť'=>'t','ú'=>'u','ů'=>'u','ý'=>'y','ž'=>'z','ä'=>'a','ö'=>'o','ü'=>'u'];
        $slug = function (string $v) use ($translit): string {
            $v = mb_strtolower(trim($v), 'UTF-8');
            $v = strtr($v, $translit);
            return trim(preg_replace('/[^a-z0-9]+/', '_', $v) ?? '', '_');
        };
        // přezdívky v názvech souborů -> křestní jména
        $alias = ['zdenda' => 'zdenek', 'tonda' => 'antonin', 'pepa' => 'josef', 'honza' => 'jan'];

        $people = [];
        foreach ($pdo->query('SELECT username, full_name AS name FROM users')->fetchAll() as $r) { $people[] = $r; }
        foreach ($pdo->query('SELECT username, name FROM technicians WHERE is_active = 1')->fetchAll() as $r) { $people[] = $r; }

        foreach (glob($src . '/*.mp3') ?: [] as $file) {
            $base = $slug(pathinfo($file, PATHINFO_FILENAME));
            $firstTok = explode('_', $base)[0] ?? '';
            $firstTok = $alias[$firstTok] ?? $firstTok;

            $target = null;
            foreach ($people as $pp) {
                $uSlug = $slug((string)$pp['username']);
                $nSlug = $slug((string)($pp['name'] ?? ''));
                $nFirst = explode('_', $nSlug)[0] ?? '';
                if ($base === $uSlug || $base === $nSlug) { $target = $pp; break; }           // přesná shoda
                if ($firstTok !== '' && ($firstTok === $uSlug || $firstTok === $nFirst)) {    // křestní jméno
                    $target = $pp; break;
                }
            }
            if (!$target) { continue; }
            $destName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$target['username']) . '.mp3';
            if (!is_file($dst . '/' . $destName)) {
                copy($file, $dst . '/' . $destName);
            }
        }
        if (function_exists('set_setting')) { set_setting('greeting_sounds_imported_v1', '1'); }
    } catch (Throwable $e) { /* best-effort, zkusí se příště */ }
}

/** Jednorázově (9.7.2026): NOVÝ uvítací zvuk pro Tomáše Zahradníka — na rozdíl od
 *  importGreetingSounds PŘEPÍŠE už nasazený soubor v uploads/greetings. */
function refreshTomasGreeting202607(): void
{
    global $pdo;
    try {
        if (get_setting('greeting_tomas_v2_2026_07', '') === '1') { return; }
        $src = __DIR__ . '/../assets/greetings_import/tomas_zahradnik.mp3';
        $dst = __DIR__ . '/../uploads/greetings';
        if (!is_file($src)) { return; }
        if (!is_dir($dst)) { mkdir($dst, 0755, true); }

        $norm = function (string $v): string {
            $v = mb_strtolower($v, 'UTF-8');
            return strtr($v, ['á'=>'a','č'=>'c','ď'=>'d','é'=>'e','ě'=>'e','í'=>'i','ň'=>'n',
                              'ó'=>'o','ř'=>'r','š'=>'s','ť'=>'t','ú'=>'u','ů'=>'u','ý'=>'y','ž'=>'z']);
        };
        $people = [];
        foreach ($pdo->query('SELECT username, full_name AS name FROM users')->fetchAll() as $r) { $people[] = $r; }
        foreach ($pdo->query('SELECT username, name FROM technicians')->fetchAll() as $r) { $people[] = $r; }

        // kandidáti se jménem tomas; když je mezi nimi zahradník, ber jen jeho
        $matches = [];
        foreach ($people as $pp) {
            $hay = $norm(($pp['username'] ?? '') . ' ' . ($pp['name'] ?? ''));
            if (str_contains($hay, 'tomas')) { $matches[] = $pp + ['hay' => $hay]; }
        }
        $zahradnik = array_values(array_filter($matches, fn($m) => str_contains($m['hay'], 'zahradn')));
        if ($zahradnik) { $matches = $zahradnik; }

        $done = false;
        foreach ($matches as $pp) {
            $destName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$pp['username']) . '.mp3';
            if (@copy($src, $dst . '/' . $destName)) { $done = true; }
        }
        if ($done && function_exists('set_setting')) { set_setting('greeting_tomas_v2_2026_07', '1'); }
    } catch (Throwable $e) { /* best-effort, zkusí se příště */ }
}

/** Jednorázově (9.7.2026): NOVÝ uvítací zvuk pro admina — PŘEPÍŠE už nasazený
 *  uploads/greetings/admin.mp3 (import sám existující soubor nepřepisuje). */
function refreshAdminGreeting202607(): void
{
    global $pdo;
    try {
        if (get_setting('greeting_admin_v2_2026_07', '') === '1') { return; }
        $src = __DIR__ . '/../assets/greetings_import/admin.mp3';
        $dst = __DIR__ . '/../uploads/greetings';
        if (!is_file($src)) { return; }
        if (!is_dir($dst)) { mkdir($dst, 0755, true); }
        if (@copy($src, $dst . '/admin.mp3') && function_exists('set_setting')) {
            set_setting('greeting_admin_v2_2026_07', '1');
        }
    } catch (Throwable $e) { /* best-effort, zkusí se příště */ }
}

/** Jednorázově (9.7.2026): NOVÝ uvítací zvuk pro Zdendu (Victor) — PŘEPÍŠE už
 *  nasazený uploads/greetings/<username>.mp3 (restore/import existující nepřepisují).
 *  Zdroj zdenda_faceid.mp3 je verzovaný v gitu, takže se nasadí i po čistém pullu. */
function refreshZdendaGreetingVictor202607(): void
{
    global $pdo;
    try {
        if (get_setting('greeting_zdenda_victor_2026_07', '') === '1') { return; }
        $src = __DIR__ . '/../assets/greetings_import/zdenda_faceid.mp3';
        $dst = __DIR__ . '/../uploads/greetings';
        if (!is_file($src)) { return; }
        if (!is_dir($dst)) { mkdir($dst, 0755, true); }
        $norm = function (string $v): string {
            return strtr(mb_strtolower($v, 'UTF-8'),
                ['á'=>'a','č'=>'c','ď'=>'d','é'=>'e','ě'=>'e','í'=>'i','ň'=>'n','ó'=>'o',
                 'ř'=>'r','š'=>'s','ť'=>'t','ú'=>'u','ů'=>'u','ý'=>'y','ž'=>'z']);
        };
        $done = false;
        foreach ($pdo->query('SELECT username, name FROM technicians')->fetchAll() as $t) {
            $hay = $norm(($t['username'] ?? '') . ' ' . ($t['name'] ?? ''));
            if (str_contains($hay, 'zdend') || str_contains($hay, 'zdenek')) {
                $destName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$t['username']) . '.mp3';
                if (@copy($src, $dst . '/' . $destName)) { $done = true; }
            }
        }
        if ($done && function_exists('set_setting')) { set_setting('greeting_zdenda_victor_2026_07', '1'); }
    } catch (Throwable $e) { /* best-effort, zkusí se příště */ }
}

/** Zdenda: až bude jeho účet zase existovat (byl smazán), automaticky mu vrátí
 *  uvítací zvuk zdenda_faceid.mp3 → uploads/greetings/<username>.mp3.
 *  Guard se nastaví AŽ po úspěšném přiřazení, takže to zkouší, dokud účet není zpět. */
function restoreZdendaGreeting(): void
{
    global $pdo;
    try {
        if (get_setting('greeting_zdenda_restored', '') === '1') { return; }
        $src = __DIR__ . '/../assets/greetings_import/zdenda_faceid.mp3';
        $dst = __DIR__ . '/../uploads/greetings';
        if (!is_file($src)) { return; }
        $norm = function (string $v): string {
            return strtr(mb_strtolower($v, 'UTF-8'),
                ['á'=>'a','č'=>'c','ď'=>'d','é'=>'e','ě'=>'e','í'=>'i','ň'=>'n','ó'=>'o',
                 'ř'=>'r','š'=>'s','ť'=>'t','ú'=>'u','ů'=>'u','ý'=>'y','ž'=>'z']);
        };
        foreach ($pdo->query('SELECT username, name FROM technicians')->fetchAll() as $t) {
            $hay = $norm(($t['username'] ?? '') . ' ' . ($t['name'] ?? ''));
            if (str_contains($hay, 'zdend') || str_contains($hay, 'zdenek') || str_contains($hay, 'zdenek')) {
                if (!is_dir($dst)) { mkdir($dst, 0755, true); }
                $destName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$t['username']) . '.mp3';
                if (@copy($src, $dst . '/' . $destName) && function_exists('set_setting')) {
                    set_setting('greeting_zdenda_restored', '1');
                }
                break;
            }
        }
    } catch (Throwable $e) { /* best-effort, zkusí se příště */ }
}

/** Jednorázově: stav "Černá růže" (historická značka 2. pobočky) -> Přijato + pobočka Na Příkopě. */
function migrateCernaRuzeOrders(): void
{
    global $pdo;
    try {
        if (get_setting('cerna_ruze_migrated', '') === '1') { return; }
        $bid = $pdo->query("SELECT id FROM branches WHERE code = 'prikope' LIMIT 1")->fetchColumn();
        if ($bid) {
            $pdo->prepare("UPDATE orders SET branch_id = ?, status = 'Přijato' WHERE status = 'Černá růže'")
                ->execute([(int)$bid]);
        } else {
            $pdo->exec("UPDATE orders SET status = 'Přijato' WHERE status = 'Černá růže'");
        }
        if (function_exists('set_setting')) { set_setting('cerna_ruze_migrated', '1'); }
    } catch (Throwable $e) { /* best-effort, zkusí se příště */ }
}

/** Label stavu do historie pohybu: u „V opravě" doplní jméno technika (V opravě: Martin). */
function orderStatusHistoryLabel(string $status, ?string $techName): string
{
    $label = function_exists('localizedOrderStatusLabel') ? localizedOrderStatusLabel($status) : getOrderStatusLabel($status);
    if ($techName !== null && trim($techName) !== '' && isOrderStatusIn($status, 'in_progress')) {
        return $label . ': ' . trim($techName);
    }
    return $label;
}

/** Jednorázově: rozšíření ENUM orders.status o nové stavy modelu 7/2026 (staré hodnoty zůstávají). */
function ensureStatusEnum202607(): void
{
    global $pdo;
    try {
        if (get_setting('status_enum_2026_07', '') === '1') { return; }
        $pdo->exec("ALTER TABLE `orders` MODIFY `status` ENUM(
            'New','In Progress','Waiting for Parts','Pending Approval','Completed','Uncollected','Collected','Cancelled',
            'Přijato','Zakládá se','V opravě','V opravě zák. desky','V externím servisu','V aut. servisu',
            'V opravě - v externím servisu','V opravě - v autorizovaném servisu',
            'Čeká na díl','Čeká na zákazníka','Čeká na platbu','Připraveno k převzetí',
            'Vydáno - čeká na platbu','Nevyzvednuto','Vydáno','Vydáno - ČR','Stornováno'
        ) DEFAULT 'Přijato'");
        if (function_exists('set_setting')) { set_setting('status_enum_2026_07', '1'); }
    } catch (Throwable $e) { /* best-effort, zkusí se příště */ }
}

// auto-hook: běží při každém načtení functions.php v kontextu přihlášeného zaměstnance
if (session_status() === PHP_SESSION_ACTIVE
    && !empty($_SESSION['user_id'])
    && isset($pdo) && $pdo instanceof PDO
    && (basename($_SERVER['PHP_SELF'] ?? '') !== 'login.php')) {
    try {
        // technici se přihlašují z tabulky technicians (session user_id = 't<ID>')
        if (!empty($_SESSION['tech_id'])) {
            trackStaffPresence($pdo, 'tech', (int)$_SESSION['tech_id']);
        } elseif (is_numeric($_SESSION['user_id'])) {
            trackStaffPresence($pdo, 'user', (int)$_SESSION['user_id']);
        }
        migrateCernaRuzeOrders();
        ensureStatusEnum202607();
        importGreetingSounds();
        refreshTomasGreeting202607();
        refreshAdminGreeting202607();
        restoreZdendaGreeting();
        refreshZdendaGreetingVictor202607();
    } catch (Throwable $e) { /* ignore */ }
}

/**
 * Rezervace z webu (RepairPlugin Pro na applefix.cz) — runtime schéma.
 * Webhook: api/website_booking.php (klíč v settings 'web_booking_key').
 */
function ensureWebBookingsSchema(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    // DDL nikdy uvnitř transakce (implicitní COMMIT by ji zabil) — zkusí se příště
    if ($pdo->inTransaction()) return;
    $done = true;

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS web_bookings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            wp_booking_id VARCHAR(64) DEFAULT NULL,
            customer_name VARCHAR(190) NOT NULL DEFAULT '',
            phone VARCHAR(60) DEFAULT NULL,
            email VARCHAR(190) DEFAULT NULL,
            device VARCHAR(190) DEFAULT NULL,
            service VARCHAR(255) DEFAULT NULL,
            notes TEXT NULL,
            appointment_at DATETIME NULL,
            delivery_method VARCHAR(80) DEFAULT NULL,
            status ENUM('new','converted','dismissed') NOT NULL DEFAULT 'new',
            order_id INT NULL,
            caldav_uid VARCHAR(190) DEFAULT NULL,
            caldav_synced_at DATETIME NULL,
            caldav_last_error TEXT NULL,
            raw_payload MEDIUMTEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_wp_booking (wp_booking_id),
            INDEX idx_caldav_uid (caldav_uid),
            INDEX idx_status_appt (status, appointment_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* tabulka už existuje */ }

    foreach ([
        "ALTER TABLE web_bookings ADD COLUMN caldav_uid VARCHAR(190) DEFAULT NULL AFTER order_id",
        "ALTER TABLE web_bookings ADD COLUMN caldav_synced_at DATETIME NULL AFTER caldav_uid",
        "ALTER TABLE web_bookings ADD COLUMN caldav_last_error TEXT NULL AFTER caldav_synced_at",
        "ALTER TABLE web_bookings ADD INDEX idx_caldav_uid (caldav_uid)",
    ] as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) { /* už existuje / nelze přidat */ }
    }

    // sdílený klíč pro webhook z WordPressu (vygeneruje se jednou)
    try {
        if (get_setting('web_booking_key', '') === '') {
            set_setting('web_booking_key', bin2hex(random_bytes(24)));
        }
    } catch (Throwable $e) { /* settings nedostupné */ }
}

/**
 * CalDAV synchronizace webových rezervací do firemního kalendáře.
 * Nastavení: Nastavení → Integrace → Firemní kalendář (CalDAV).
 */
function crmCalDavEscapeText(string $value): string {
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $value = str_replace('\\', '\\\\', $value);
    $value = str_replace(';', '\\;', $value);
    $value = str_replace(',', '\\,', $value);
    return str_replace("\n", '\\n', $value);
}

function crmCalDavFoldLine(string $line): string {
    $out = '';
    while (strlen($line) > 73) {
        $chunk = function_exists('mb_strcut') ? mb_strcut($line, 0, 73, 'UTF-8') : substr($line, 0, 73);
        $out .= $chunk . "\r\n ";
        $line = substr($line, strlen($chunk));
    }
    return $out . $line;
}

function crmCalDavEventUid(array $booking): string {
    $sourceId = trim((string)($booking['wp_booking_id'] ?? ''));
    if ($sourceId === '') {
        $sourceId = (string)($booking['id'] ?? bin2hex(random_bytes(8)));
    }
    $safeId = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $sourceId);
    return 'applefix-web-booking-' . trim($safeId, '-') . '@admin.applefix.cloud';
}

function crmCalDavBuildIcs(array $booking, string $uid): string {
    $tz = new DateTimeZone('Europe/Prague');
    $start = new DateTime((string)$booking['appointment_at'], $tz);
    $duration = max(5, (int)get_setting('caldav_booking_duration_minutes', '30'));
    $end = (clone $start)->modify('+' . $duration . ' minutes');

    $customer = trim((string)($booking['customer_name'] ?? ''));
    $device = trim((string)($booking['device'] ?? ''));
    $service = trim((string)($booking['service'] ?? ''));
    $summaryBits = array_filter(['Rezervace opravy', $customer, $device ?: $service]);
    $summary = implode(' - ', $summaryBits);

    $descriptionParts = array_filter([
        $customer ? 'Zakaznik: ' . $customer : '',
        trim((string)($booking['phone'] ?? '')) ? 'Telefon: ' . trim((string)$booking['phone']) : '',
        trim((string)($booking['email'] ?? '')) ? 'E-mail: ' . trim((string)$booking['email']) : '',
        $device ? 'Zarizeni: ' . $device : '',
        $service ? 'Oprava: ' . $service : '',
        trim((string)($booking['delivery_method'] ?? '')) ? 'Predani: ' . trim((string)$booking['delivery_method']) : '',
        trim((string)($booking['notes'] ?? '')) ? 'Poznamka: ' . trim((string)$booking['notes']) : '',
        'Zdroj: RepairPlugin / applefix.cz',
    ]);

    $stamp = gmdate('Ymd\THis\Z');
    $lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//AppleFix//Fix-CRM Web Bookings//CS',
        'CALSCALE:GREGORIAN',
        'BEGIN:VEVENT',
        'UID:' . $uid,
        'DTSTAMP:' . $stamp,
        'DTSTART;TZID=Europe/Prague:' . $start->format('Ymd\THis'),
        'DTEND;TZID=Europe/Prague:' . $end->format('Ymd\THis'),
        'SUMMARY:' . crmCalDavEscapeText($summary),
        'DESCRIPTION:' . crmCalDavEscapeText(implode("\n", $descriptionParts)),
        'END:VEVENT',
        'END:VCALENDAR',
    ];

    return implode("\r\n", array_map('crmCalDavFoldLine', $lines)) . "\r\n";
}

function crmCalDavRequest(string $method, string $url, ?string $body = null): array {
    $user = trim((string)get_setting('caldav_booking_user', ''));
    $pass = (string)get_setting('caldav_booking_pass', '');
    if ($url === '' || $user === '' || $pass === '') {
        return [false, 'CalDAV neni nastaveny.'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_USERPWD => $user . ':' . $pass,
        CURLOPT_HTTPAUTH => CURLAUTH_ANY,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: text/calendar; charset=utf-8'],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $response = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($response === false) {
        return [false, $err ?: 'CalDAV request selhal.'];
    }
    if ($code < 200 || $code >= 300) {
        return [false, 'CalDAV HTTP ' . $code];
    }

    return [true, ''];
}

function crmSyncWebBookingToCalDav(int $bookingId): void {
    global $pdo;
    if (get_setting('caldav_booking_enabled', '0') !== '1') {
        return;
    }

    try {
        ensureWebBookingsSchema();
        $stmt = $pdo->prepare("SELECT * FROM web_bookings WHERE id = ? LIMIT 1");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$booking || empty($booking['appointment_at']) || ($booking['status'] ?? '') === 'dismissed') {
            return;
        }

        $baseUrl = rtrim(trim((string)get_setting('caldav_booking_calendar_url', '')), '/') . '/';
        if ($baseUrl === '/') {
            return;
        }

        $uid = trim((string)($booking['caldav_uid'] ?? '')) ?: crmCalDavEventUid($booking);
        $eventUrl = $baseUrl . rawurlencode($uid) . '.ics';
        [$ok, $error] = crmCalDavRequest('PUT', $eventUrl, crmCalDavBuildIcs($booking, $uid));

        if ($ok) {
            $pdo->prepare("UPDATE web_bookings SET caldav_uid = ?, caldav_synced_at = NOW(), caldav_last_error = NULL WHERE id = ?")
                ->execute([$uid, $bookingId]);
        } else {
            $pdo->prepare("UPDATE web_bookings SET caldav_uid = ?, caldav_last_error = ? WHERE id = ?")
                ->execute([$uid, $error, $bookingId]);
            error_log('crmSyncWebBookingToCalDav: ' . $error);
        }
    } catch (Throwable $e) {
        error_log('crmSyncWebBookingToCalDav: ' . $e->getMessage());
    }
}

function crmDeleteWebBookingFromCalDav(int $bookingId): void {
    global $pdo;
    if (get_setting('caldav_booking_enabled', '0') !== '1') {
        return;
    }

    try {
        ensureWebBookingsSchema();
        $stmt = $pdo->prepare("SELECT caldav_uid FROM web_bookings WHERE id = ? LIMIT 1");
        $stmt->execute([$bookingId]);
        $uid = trim((string)$stmt->fetchColumn());
        $baseUrl = rtrim(trim((string)get_setting('caldav_booking_calendar_url', '')), '/') . '/';
        if ($uid === '' || $baseUrl === '/') {
            return;
        }

        [$ok, $error] = crmCalDavRequest('DELETE', $baseUrl . rawurlencode($uid) . '.ics');
        if ($ok) {
            $pdo->prepare("UPDATE web_bookings SET caldav_synced_at = NULL, caldav_last_error = NULL WHERE id = ?")
                ->execute([$bookingId]);
        } else {
            $pdo->prepare("UPDATE web_bookings SET caldav_last_error = ? WHERE id = ?")
                ->execute([$error, $bookingId]);
        }
    } catch (Throwable $e) {
        error_log('crmDeleteWebBookingFromCalDav: ' . $e->getMessage());
    }
}

/** Runtime přidá hodnotu 'Přijato z RepairPluginu' do ENUM orders.status (idempotentní). */
function ensureRepairPluginOrderStatus(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $row = $pdo->query("SHOW COLUMNS FROM orders LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        $type = (string)($row['Type'] ?? '');
        if ($type === '' || stripos($type, 'enum(') !== 0) return;                 // není ENUM
        if (mb_strpos($type, 'Přijato z RepairPluginu') !== false) return;         // už tam je
        $newType = preg_replace('/\)\s*$/', ",'Přijato z RepairPluginu')", $type, 1);
        $pdo->exec("ALTER TABLE orders MODIFY COLUMN status $newType DEFAULT 'Přijato'");
    } catch (Throwable $e) {
        error_log('ensureRepairPluginOrderStatus: ' . $e->getMessage());
    }
}

/** Pojistka: ENUM orders.status musí znát 'Čeká na technika' (předání mezi techniky). */
function ensureHandoffOrderStatus(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $row = $pdo->query("SHOW COLUMNS FROM orders LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        $type = (string)($row['Type'] ?? '');
        if ($type === '' || stripos($type, 'enum(') !== 0) return;
        if (mb_strpos($type, 'Čeká na technika') !== false) return;
        $newType = preg_replace('/\)\s*$/', ",'Čeká na technika')", $type, 1);
        $pdo->exec("ALTER TABLE orders MODIFY COLUMN status $newType DEFAULT 'Přijato'");
    } catch (Throwable $e) {
        error_log('ensureHandoffOrderStatus: ' . $e->getMessage());
    }
}

/** Souhrn času techniků na zakázce (order_work_log, běžící segment do teď). */
function crmGetOrderTechTimes(int $orderId): array {
    global $pdo;
    try {
        $st = $pdo->prepare("SELECT COALESCE(t.name, '—') AS tech_name,
                SUM(CASE WHEN owl.ended_at IS NULL THEN GREATEST(0, TIMESTAMPDIFF(MINUTE, owl.started_at, NOW())) ELSE owl.duration_minutes END) AS minutes,
                MAX(owl.ended_at IS NULL) AS running
            FROM order_work_log owl
            LEFT JOIN technicians t ON t.id = owl.technician_id
            WHERE owl.order_id = ?
            GROUP BY owl.technician_id, t.name
            HAVING minutes > 0 OR running = 1
            ORDER BY minutes DESC");
        $st->execute([$orderId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/** Pojistka: ENUM orders.priority musí znát hodnotu 'Low' (Klidná). Idempotentní. */
function ensureOrderPriorityLowValue(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $row = $pdo->query("SHOW COLUMNS FROM orders LIKE 'priority'")->fetch(PDO::FETCH_ASSOC);
        $type = (string)($row['Type'] ?? '');
        if ($type === '' || stripos($type, 'enum(') !== 0) return;   // není ENUM → nic netřeba
        if (stripos($type, "'Low'") !== false) return;               // už tam je
        $newType = preg_replace('/\)\s*$/', ",'Low')", $type, 1);
        $pdo->exec("ALTER TABLE orders MODIFY COLUMN priority $newType DEFAULT 'Normal'");
    } catch (Throwable $e) {
        error_log('ensureOrderPriorityLowValue: ' . $e->getMessage());
    }
}

/** Lowercase bez diakritiky — pro tolerantní porovnávání textů z webu. */
function crmFoldText(string $s): string {
    $s = mb_strtolower(trim($s));
    return strtr($s, [
        'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n',
        'ó' => 'o', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z',
    ]);
}

/**
 * Rozpozná prioritu z popisku volby v RepairPluginu (normal / express / nespěchám…).
 * Vrací 'High' | 'Low' | 'Normal', nebo null pokud text prioritu nepřipomíná.
 */
function crmDetectWebPriority(string $label): ?string {
    $t = crmFoldText($label);
    if ($t === '') return null;
    // POZOR na pořadí: „nespěchám" obsahuje „spěch" a „Priorita: normální"
    // obsahuje „priorit" — Low a Normal se musí testovat před High.
    if (preg_match('/nespech|no ?rush|klid|az to bude|pozdeji/', $t)) return 'Low';
    if (preg_match('/normal|standard|bezn|klasick/', $t)) return 'Normal';
    if (preg_match('/expres|urgent|priorit|spech|do ?24|24 ?h/', $t)) return 'High';
    return null;
}

/** Je položka items[] z webhooku skutečná oprava/produkt (patří do popisu závady)? */
function crmWebItemIsService(array $item): bool {
    $type = strtolower(trim((string)($item['type'] ?? '')));
    if (in_array($type, ['repair', 'upsale', 'product'], true)) return true;
    if (in_array($type, ['extra_fee', 'fee', 'priority', 'discount', 'payment', 'shipping'], true)) return false;
    // bez typu: vyřadit jen texty vypadající jako priorita
    $name = (string)($item['name'] ?? '');
    return crmDetectWebPriority($name) === null;
}

/** Najde v items[] webhooku zvolenou prioritu (položky mimo opravy). */
function crmExtractWebPriority(array $payload): string {
    foreach (['items', 'repairs', 'line_items'] as $key) {
        $items = $payload[$key] ?? null;
        if (!is_array($items)) continue;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            if (crmWebItemIsService($item)) continue;
            $detected = crmDetectWebPriority((string)($item['name'] ?? ''));
            if ($detected !== null) return $detected;
        }
    }
    // fallback: samostatné pole v payloadu
    foreach (['priority', 'repair_priority', 'service_priority', 'appointment_priority'] as $key) {
        if (isset($payload[$key]) && is_scalar($payload[$key])) {
            $detected = crmDetectWebPriority((string)$payload[$key]);
            if ($detected !== null) return $detected;
        }
    }
    return 'Normal';
}

/**
 * Přeloží způsob předání / service_method z RepairPluginu (anglicky z pluginu)
 * do jazyka CRM. Neznámou hodnotu vrátí beze změny.
 *   „Come by our store" | „Ship Device" | „Pickup Service"
 */
function crmTranslateWebServiceMethod(string $raw, ?string $lang = null): string {
    $raw = trim($raw);
    if ($raw === '') return '';
    $lang = $lang ?: (function_exists('crm_get_language') ? crm_get_language() : 'cs');
    // 1) Kanonické hodnoty ULOŽENÉ v CRM (dropdown ve view_order.php) — přesná shoda,
    //    štítky IDENTICKÉ s dropdownem (přes existující jazykové klíče).
    switch ($raw) {
        case 'Self Pickup': return __('self_pickup', $lang);   // Osobní odběr
        case 'Ceska Posta': return __('czech_post', $lang);    // Česká pošta
        case 'Courier':     return __('courier', $lang);       // Kurýr servisu
        case 'Zasilkovna':  return 'Zásilkovna';               // značka — jen doplnit diakritiku
        case 'PPL': case 'DPD': case 'GLS': return $raw;       // značky přepravců
    }
    $t = crmFoldText($raw);
    // kanonické klíče → [cs, en, ru]
    // POZOR: „Self Pickup" (zákazník si přijde SÁM = osobní odběr) vs. „Pickup Service"
    // (vyzvedáváme MY u zákazníka = kurýr) — opačný význam, proto samostatné klíče a
    // selfpickup se MUSÍ testovat PŘED obecným pickup.
    $map = [
        'store'      => ['cs' => 'Osobně na prodejně',     'en' => 'Come by our store', 'ru' => 'Лично в магазине'],
        'selfpickup' => ['cs' => 'Osobní odběr',           'en' => 'Personal pickup',   'ru' => 'Клиент забрал сам'],
        'ship'       => ['cs' => 'Zaslání poštou',         'en' => 'Ship device',       'ru' => 'Отправка почтой'],
        'pickup'     => ['cs' => 'Vyzvednutí u zákazníka', 'en' => 'Pickup service',    'ru' => 'Забор у клиента'],
    ];
    $key = null;
    if (preg_match('/self ?-?pickup|osobni ?odber|vyzved.*(osobn|sam)|zakaznik.*(vyzved|odebr|zabral)/', $t)) $key = 'selfpickup';
    elseif (preg_match('/come ?by|our ?store|\bstore\b|osobn|prodejn|na ?prodejn/', $t))  $key = 'store';
    elseif (preg_match('/ship|posta|postou|mail|posli|zasl/', $t))                        $key = 'ship';
    elseif (preg_match('/pick ?up|vyzvednu|svoz|kuryr|courier/', $t))                     $key = 'pickup';
    if ($key === null) return $raw;                       // neznámé → nechat originál
    return $map[$key][$lang] ?? $map[$key]['cs'];
}

/**
 * Zruší rezervaci z webu při cancelled/deleted webhooku z RepairPluginu.
 * - web_booking → 'dismissed' (i když už byla převedena na zakázku)
 * - pokud z ní vznikla zakázka a ta je stále čerstvá (stav „Přijato z RepairPluginu"
 *   nebo skupina new), nastaví ji na „Stornováno" + poznámka; u rozpracované zakázky
 *   status NEmění, jen přidá varovnou poznámku (chrání práci technika).
 * - odstraní událost z firemního CalDAV kalendáře.
 */
function crmCancelWebBooking(int $bookingId): void {
    global $pdo;
    try {
        $stmt = $pdo->prepare("SELECT * FROM web_bookings WHERE id = ? LIMIT 1");
        $stmt->execute([$bookingId]);
        $b = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$b) return;

        $orderId = (int)($b['order_id'] ?? 0);
        if ($orderId > 0) {
            $o = $pdo->prepare("SELECT id, status, technician_notes FROM orders WHERE id = ? LIMIT 1");
            $o->execute([$orderId]);
            $order = $o->fetch(PDO::FETCH_ASSOC);
            if ($order) {
                $curStatus = (string)$order['status'];
                $stamp = date('j.n.Y H:i');
                $isFresh = ($curStatus === 'Přijato z RepairPluginu') || isOrderStatusIn($curStatus, 'new');
                if ($isFresh && !isOrderStatusIn($curStatus, 'cancelled')) {
                    $note = trim((string)$order['technician_notes']);
                    $note = ($note !== '' ? $note . "\n" : '') . '⚠ Rezervace zrušena na webu (RepairPlugin) ' . $stamp . ' → zakázka stornována.';
                    $pdo->prepare("UPDATE orders SET status = 'Stornováno', technician_notes = ? WHERE id = ?")
                        ->execute([$note, $orderId]);
                    if (function_exists('logOrderStatusChange')) { try { logOrderStatusChange($orderId, $curStatus, 'Stornováno'); } catch (Throwable $e) {} }
                    if (function_exists('assignmentSegmentSync')) { try { assignmentSegmentSync($orderId, $curStatus, 'Stornováno'); } catch (Throwable $e) {} }
                } else {
                    // rozpracovaná / hotová zakázka → neměnit stav, jen upozornit
                    $note = trim((string)$order['technician_notes']);
                    $note = ($note !== '' ? $note . "\n" : '') . '⚠ POZOR: zákazník zrušil rezervaci na webu ' . $stamp . ' (zakázka je již rozpracovaná — zkontrolujte).';
                    $pdo->prepare("UPDATE orders SET technician_notes = ? WHERE id = ?")->execute([$note, $orderId]);
                }
            }
        }

        // rezervace pryč z panelu (i converted) + z kalendáře
        $pdo->prepare("UPDATE web_bookings SET status = 'dismissed' WHERE id = ?")->execute([$bookingId]);
        if (function_exists('crmDeleteWebBookingFromCalDav')) { crmDeleteWebBookingFromCalDav($bookingId); }
    } catch (Throwable $e) {
        error_log('crmCancelWebBooking: ' . $e->getMessage());
    }
}

/** Odhad typu zařízení (ENUM orders.device_type) z názvu zařízení. */
function crmGuessDeviceType(string $device): string {
    $d = mb_strtolower($device);
    if (preg_match('/iphone|smartphone|\bphone\b|galaxy|pixel/u', $d)) return 'Phone';
    if (preg_match('/ipad|tablet|\btab\b/u', $d)) return 'Tablet';
    if (preg_match('/macbook|notebook|laptop|thinkpad/u', $d)) return 'Notebook';
    if (preg_match('/imac|mac ?mini|mac ?pro|mac ?studio|desktop|\bpc\b|počítač/u', $d)) return 'Computer';
    return 'Other';
}

/**
 * Pobočka zvolená zákazníkem v průvodci na novém webu: pole `afx_branch` nese KÓD pobočky
 * (branches.code, např. karlin / prikope). Vrací ID aktivní pobočky, nebo 0, když pole chybí
 * či kód neexistuje — volající pak použije výchozí pobočku. Záměrně se čte jen toto jedno
 * vlastní pole, aby se nic nezměnilo pro rezervace z RepairPluginu.
 */
function crmResolveWebBranchId(array $raw): int {
    $code = isset($raw['afx_branch']) && is_scalar($raw['afx_branch']) ? crmFoldText((string)$raw['afx_branch']) : '';
    if ($code === '') { return 0; }
    foreach (getBranches(true) as $b) {
        if (crmFoldText((string)($b['code'] ?? '')) === $code) { return (int)$b['id']; }
    }
    return 0;
}

/**
 * Z webové rezervace (web_bookings) rovnou založí ZÁKAZNÍKA (pokud neexistuje) a ZAKÁZKU „Přijato".
 * Idempotentní: pokud už rezervace má order_id nebo je dismissed, nic nedělá.
 * Vrací ID vytvořené zakázky, nebo null (nezaložilo se — rezervace zůstane v panelu k ručnímu převzetí).
 */
function crmCreateOrderFromWebBooking(int $bookingId): ?int {
    global $pdo;
    try {
        ensureWebBookingsSchema();
        $stmt = $pdo->prepare("SELECT * FROM web_bookings WHERE id = ? LIMIT 1");
        $stmt->execute([$bookingId]);
        $b = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$b) return null;
        if (!empty($b['order_id'])) return (int)$b['order_id'];        // už převzato
        if (($b['status'] ?? 'new') !== 'new') return null;            // dismissed/converted

        $raw = [];
        if (!empty($b['raw_payload'])) { $raw = json_decode((string)$b['raw_payload'], true) ?: []; }
        $pick = function(array $a, array $keys): string {
            foreach ($keys as $k) { if (isset($a[$k]) && is_scalar($a[$k]) && trim((string)$a[$k]) !== '') return trim((string)$a[$k]); }
            return '';
        };

        // ── Zákazník: najít podle telefonu (číslice) nebo e-mailu, jinak založit ──
        $name  = trim((string)($b['customer_name'] ?? ''));
        $phone = trim((string)($b['phone'] ?? ''));
        $email = trim((string)($b['email'] ?? ''));
        $parts = array_values(array_filter(preg_split('/\s+/', $name)));
        $firstName = $name;
        $lastName  = '';
        if (count($parts) >= 2) { $lastName = array_pop($parts); $firstName = implode(' ', $parts); }
        elseif (count($parts) === 1) { $firstName = $parts[0]; }
        if ($firstName === '') { $firstName = 'Zákazník z webu'; }

        $phoneDigits = preg_replace('/\D/', '', $phone);
        $customerId = 0;
        if ($phoneDigits !== '') {
            try {
                $q = $pdo->prepare("SELECT id FROM customers WHERE REGEXP_REPLACE(COALESCE(phone,''),'[^0-9]','') = ? AND ? <> '' ORDER BY id ASC LIMIT 1");
                $q->execute([$phoneDigits, $phoneDigits]);
                $customerId = (int)($q->fetchColumn() ?: 0);
            } catch (Throwable $e) {
                $q = $pdo->prepare("SELECT id FROM customers WHERE phone = ? LIMIT 1");
                $q->execute([$phone]);
                $customerId = (int)($q->fetchColumn() ?: 0);
            }
        }
        if ($customerId === 0 && $email !== '') {
            $q = $pdo->prepare("SELECT id FROM customers WHERE email = ? LIMIT 1");
            $q->execute([$email]);
            $customerId = (int)($q->fetchColumn() ?: 0);
        }
        $businessName = $pick($raw, ['customer_business_name', 'company']);
        $addressBits = array_filter([
            trim($pick($raw, ['customer_street_address', 'street']) . ' ' . $pick($raw, ['customer_house_no', 'house_no'])),
            trim($pick($raw, ['customer_zipcode', 'zipcode']) . ' ' . $pick($raw, ['customer_city', 'city'])),
            $pick($raw, ['customer_country', 'country']),
        ]);
        if ($customerId === 0) {
            $pdo->prepare("INSERT INTO customers (customer_type, first_name, last_name, phone, email, address, company)
                           VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    $businessName !== '' ? 'company' : 'private',
                    mb_substr($firstName, 0, 50), mb_substr($lastName, 0, 50),
                    mb_substr($phone, 0, 20), mb_substr($email, 0, 100),
                    implode(', ', $addressBits) ?: null, $businessName !== '' ? mb_substr($businessName, 0, 100) : null,
                ]);
            $customerId = (int)$pdo->lastInsertId();
            if (function_exists('crmGetOrCreateCardToken') && $customerId > 0) { crmGetOrCreateCardToken($customerId); }
        }

        // ── Zařízení / oprava ──
        $device = trim((string)($b['device'] ?? ''));
        $brand  = $pick($raw, ['brand', 'device_brand', 'manufacturer']);
        $model  = $pick($raw, ['model', 'device_model', 'model_name']);
        $color  = $pick($raw, ['color', 'colour']);
        if ($device === '') { $device = trim($brand . ' ' . $model . ' ' . $color); }
        $deviceModel = mb_substr($device !== '' ? $device : 'Neurčeno', 0, 100);
        $service = trim((string)($b['service'] ?? ''));
        $problem = $service !== '' ? $service : 'Objednávka z webu';
        $imei    = $pick($raw, ['customer_imei', 'imei', 'serial']);
        // Passcode zařízení z formuláře → pole PIN/heslo; priorita dle volby zákazníka
        $passcode = $pick($raw, ['custom_device_passcode', 'device_passcode', 'customer_passcode', 'passcode', 'device_pin']);
        $priority = crmExtractWebPriority($raw);

        // Poznámka technikovi: termín z webu + způsob + zákaznická poznámka
        $noteBits = ['Zdroj: web (applefix.cz)'];
        if (!empty($b['wp_booking_id'])) { $noteBits[] = 'Objednávka z webu č. ' . $b['wp_booking_id']; }
        if (!empty($b['appointment_at'])) { $noteBits[] = 'Termín z webu: ' . date('j.n.Y H:i', strtotime((string)$b['appointment_at'])); }
        if (!empty($b['delivery_method'])) { $noteBits[] = 'Způsob: ' . crmTranslateWebServiceMethod((string)$b['delivery_method'], 'cs'); }
        if (!empty($b['notes'])) { $noteBits[] = 'Poznámka zákazníka: ' . $b['notes']; }
        $techNotes = implode("\n", $noteBits);

        $estCost = (float)preg_replace('/[^0-9.]/', '', str_replace(',', '.', $pick($raw, ['total_price', 'balance_due_on_repair', 'sub_total'])));

        // ── Zakázka „Přijato z RepairPluginu" ──
        ensureRepairPluginOrderStatus();
        ensureOrderPriorityLowValue();
        $status = 'Přijato z RepairPluginu';
        // Pobočka: nový web (průvodce opravou) posílá kód pobočky, kterou si zákazník vybral;
        // RepairPlugin nic takového neposílá → výchozí pobočka jako dosud.
        $branchId = crmResolveWebBranchId($raw) ?: getDefaultBranchId();
        $orderCode = function_exists('generateNextOrderCode') ? generateNextOrderCode($pdo) : null;
        $deviceType = crmGuessDeviceType($device);

        ensureOrderCreatedByColumn();
        ensureOrderPinUnverifiedColumn();   // heslo z webu není ověřený PIN pro portál
        $pdo->prepare("INSERT INTO orders
            (customer_id, technician_id, branch_id, device_type, order_type, device_brand, device_model,
             problem_description, technician_notes, serial_number, pin_code, priority, estimated_cost, status, order_code, created_by_name, pin_unverified)
            VALUES (?, NULL, ?, ?, 'Non-Warranty', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Web (applefix.cz)', 1)")
            ->execute([
                $customerId, $branchId, $deviceType,
                mb_substr($brand !== '' ? $brand : '', 0, 100), $deviceModel,
                mb_substr($problem, 0, 5000), $techNotes,
                mb_substr($imei, 0, 100), $passcode !== '' ? mb_substr($passcode, 0, 50) : null,
                normalizeOrderPriority($priority),
                $estCost > 0 ? $estCost : null, $status, $orderCode,
            ]);
        $orderId = (int)$pdo->lastInsertId();

        if (function_exists('assignmentSegmentSync')) { try { assignmentSegmentSync($orderId, null, (string)$status); } catch (Throwable $e) {} }
        if (function_exists('logOrderStatusChange')) { try { logOrderStatusChange($orderId, '', $status); } catch (Throwable $e) {} }

        crmAuditLog('order.create', [
            'actor_type' => 'system', 'actor_name' => 'Web (RepairPlugin)',
            'entity_type' => 'order', 'entity_id' => $orderId,
            'entity_label' => ($orderCode ?: ('#' . $orderId)),
            'summary' => 'Zakázka ' . ($orderCode ?: ('#' . $orderId)) . ' založena z webu' . ($name !== '' ? ' — ' . $name : ''),
            'branch_id' => $branchId,
        ]);

        // Rozpis ceny z webu (opravy, expresní příplatek, slevy) → zakázkový list
        try {
            $sortI = 0; $linesSum = 0.0;
            foreach (['items', 'repairs', 'line_items'] as $ik) {
                if (!is_array($raw[$ik] ?? null)) { continue; }
                foreach ($raw[$ik] as $it) {
                    if (!is_array($it)) { continue; }
                    $plabel = trim((string)($it['name'] ?? ''));
                    $pamt = $it['item_subtotal'] ?? ($it['price'] ?? null);
                    if ($plabel === '' || $pamt === null || !is_numeric($pamt)) { continue; }
                    $pamt = (float)$pamt;
                    if (abs($pamt) < 0.005) { continue; }
                    crmAddOrderPriceLine($orderId, $plabel, $pamt, $sortI++);
                    $linesSum += $pamt;
                }
                break;   // items[] má přednost, další klíče jsou aliasy
            }
            // sleva mimo položky (kupón/combo) — jen pokud sedí do celkové ceny
            $combo = (float)($raw['combo_discount'] ?? 0);
            if ($combo > 0.005 && $estCost > 0
                && abs($linesSum - $estCost) > 0.01
                && abs(($linesSum - $combo) - $estCost) <= 0.01) {
                $cc = trim((string)($raw['coupon_code'] ?? ''));
                crmAddOrderPriceLine($orderId, 'Sleva' . ($cc !== '' ? ' (' . $cc . ')' : ''), -$combo, $sortI++);
            }
        } catch (Throwable $e) { /* rozpis je bonus, nesmí shodit založení */ }

        $pdo->prepare("UPDATE web_bookings SET status = 'converted', order_id = ? WHERE id = ?")
            ->execute([$orderId, $bookingId]);

        return $orderId;
    } catch (Throwable $e) {
        error_log('crmCreateOrderFromWebBooking: ' . $e->getMessage());
        return null;   // rezervace zůstane v panelu → ruční převzetí
    }
}

/** Popis produktu pro e-shop (zobrazí se na detailu pod názvem) — v3.52.7. */
function ensureProductsEshopNoteColumn(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try { $pdo->exec("ALTER TABLE products ADD COLUMN eshop_note TEXT NULL DEFAULT NULL"); }
    catch (Throwable $e) { /* už existuje */ }
}

/* ── TISKOVÁ FRONTA ÚČTENEK (v3.52.2) ──────────────────────────────────────
   Appka z TestFlightu (WKWebView) ani Safari nepustí HTTPS stránku na místní
   můstek 127.0.0.1:9101 (smíšený obsah). Kasa proto úlohu ULOŽÍ na server
   a poller na pokladním Macu si ji do ~2 s stáhne a pošle do USB tiskárny.
   Pravidlo „tiskne jen počítač s tiskárnou" platí dál — bajty vydá server
   jen držiteli tajného tokenu pobočky (agent na tom jednom počítači). */

function afxEnsurePrintJobsTable(): void {
    global $pdo;
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS pos_print_jobs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL,
            payload MEDIUMTEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            taken_at TIMESTAMP NULL DEFAULT NULL,
            INDEX idx_ppj (branch_id, taken_at, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // v4.2.0: úloha ví, ke kterému dokladu patří (dohledání nevytištěných účtenek)
        // a kdy ji agent skutečně převzal k tisku (taken_at = i zahozená prošlá úloha)
        if (!$pdo->query("SHOW COLUMNS FROM pos_print_jobs LIKE 'sale_id'")->fetch()) {
            $pdo->exec("ALTER TABLE pos_print_jobs
                ADD COLUMN sale_id INT NULL DEFAULT NULL,
                ADD COLUMN kind VARCHAR(20) NOT NULL DEFAULT 'receipt',
                ADD COLUMN printed_at DATETIME NULL DEFAULT NULL,
                ADD INDEX idx_ppj_sale (sale_id)");
        }
    } catch (Throwable $e) { error_log('afxEnsurePrintJobsTable: ' . $e->getMessage()); }
}

/** Žije agent tiskové fronty pobočky? Poller se ptá každé 2 s a stopu zapisuje
 *  nejvýš jednou za minutu (print_poll_last_<pobočka>) → „živý“ = ozval se do 2 minut.
 *  Podle toho kasa volí cestu účtenky: živý agent = fronta (spolehlivá, tiskne i
 *  z appky/Safari), jinak přímý můstek z prohlížeče + fronta jako záloha. */
function afxPrintAgentAlive(int $branchId, int $maxAgeSec = 120): bool {
    if ($branchId <= 0) return false;
    $last = trim((string)get_setting('print_poll_last_' . $branchId, ''));
    if ($last === '') return false;
    $t = strtotime($last);
    return $t !== false && $t >= time() - $maxAgeSec;
}

/** Stav tiskové úlohy pro kasu: taken = agent si ji vzal (vytiskl), expired = ležela
 *  ve frontě moc dlouho a nikdo si ji nevzal (agent neběžel). */
function afxPrintJobStatus(int $jobId): array {
    global $pdo;
    if ($jobId <= 0) return ['found' => false];
    afxEnsurePrintJobsTable();
    try {
        $st = $pdo->prepare("SELECT taken_at, printed_at, created_at FROM pos_print_jobs WHERE id = ?");
        $st->execute([$jobId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['found' => false];
        return [
            'found' => true,
            'taken' => $r['taken_at'] !== null,
            'printed' => $r['printed_at'] !== null,
            'age' => max(0, time() - (int)strtotime((string)$r['created_at'])),
        ];
    } catch (Throwable $e) { return ['found' => false]; }
}

/** Token pobočky pro stahování tiskových úloh (agent na pokladním počítači). */
function afxPrintPollToken(int $branchId, bool $create = false): string {
    $key = 'print_poll_token_' . $branchId;
    $t = trim((string)get_setting($key, ''));
    if ($t === '' && $create) {
        $t = bin2hex(random_bytes(24));
        set_setting($key, $t);
    }
    return $t;
}

/** Pobočka podle tokenu polleru (0 = neplatný token). */
function afxPrintPollBranchByToken(string $token): int {
    global $pdo;
    if (!preg_match('/^[a-f0-9]{40,64}$/', $token)) return 0;
    try {
        foreach ($pdo->query("SELECT id FROM branches") as $b) {
            $bt = trim((string)get_setting('print_poll_token_' . (int)$b['id'], ''));
            if ($bt !== '' && hash_equals($bt, $token)) return (int)$b['id'];
        }
    } catch (Throwable $e) {}
    return 0;
}

/** Zařadí hotové ESC/POS bajty do fronty pobočky (poller je vytiskne).
 *  Vrací id úlohy (kasa podle něj sleduje, jestli si ji agent vzal), 0 = selhalo. */
function afxPrintJobEnqueue(int $branchId, string $bytes, int $saleId = 0, string $kind = 'receipt'): int {
    global $pdo;
    if ($branchId <= 0 || $bytes === '') return 0;
    afxEnsurePrintJobsTable();
    try {
        // úklid: den staré úlohy nikoho nezajímají (a tabulka nenaroste)
        $pdo->exec("DELETE FROM pos_print_jobs WHERE created_at < NOW() - INTERVAL 1 DAY");
        $st = $pdo->prepare("INSERT INTO pos_print_jobs (branch_id, payload, sale_id, kind) VALUES (?, ?, ?, ?)");
        $st->execute([$branchId, base64_encode($bytes), $saleId > 0 ? $saleId : null, mb_substr($kind, 0, 20)]);
        return (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log('afxPrintJobEnqueue: ' . $e->getMessage());
        return 0;
    }
}

/** Zapíše k prodejce, že účtenka šla na papír (a kudy: queue / bridge / browser).
 *  První zápis vyhrává — dotisk už „první vytištění“ nepřepisuje. */
function afxPosSaleMarkReceiptPrinted(int $saleId, string $via): void {
    global $pdo;
    if ($saleId <= 0) return;
    if (function_exists('afxEnsurePosReceiptColumns')) { afxEnsurePosReceiptColumns(); }
    try {
        $pdo->prepare("UPDATE pos_sales SET receipt_printed_at = NOW(), receipt_print_via = ?
            WHERE id = ? AND receipt_printed_at IS NULL")->execute([mb_substr($via, 0, 16), $saleId]);
    } catch (Throwable $e) { error_log('afxPosSaleMarkReceiptPrinted: ' . $e->getMessage()); }
}

/* ── GLOBÁLNÍ ODHLÁŠENÍ (v3.52.3) ──────────────────────────────────────────
   Appka z TestFlightu (WKWebView), Chrome i mobil mají ODDĚLENÉ cookies —
   „odhlásit" v jednom z nich dřív nechalo ostatní sezení žít. Server proto
   vede u účtu čítač generace přihlášení (auth_epoch_u<id> / auth_epoch_t<id>
   v system_settings). Sezení si při loginu zapíše aktuální generaci a při
   KAŽDÉM požadavku se porovná (volání na konci tohoto souboru) — odhlášení
   generaci zvedne, čímž okamžitě umřou všechna sezení účtu všude. */

/** Klíč účtu aktuálního sezení: 'u<id>' (users) nebo 't<id>' (technicians). */
function afxAuthAccountKey(): string {
    $u = (string)($_SESSION['user_id'] ?? '');
    if ($u === '') return '';
    return str_starts_with($u, 't') ? $u : 'u' . $u;
}

/** Aktuální generace přihlášení účtu (0 = nikdy globálně neodhlášen). */
function afxAuthEpoch(string $accKey): int {
    return $accKey === '' ? 0 : (int)get_setting('auth_epoch_' . $accKey, '0');
}

/** Generace přímým dotazem: NULL = čtení selhalo (guard pak NESMÍ odhlašovat).
 *  get_setting chyby polyká a vrací default — přechodný výpadek DB by se tvářil
 *  jako epocha 0 a odhlásil by každého, kdo se kdy globálně odhlásil. */
function afxAuthEpochOrNull(string $accKey): ?int {
    global $pdo;
    if ($accKey === '' || !isset($pdo)) return null;
    try {
        $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $st->execute(['auth_epoch_' . $accKey]);
        $v = $st->fetchColumn();
        return $v === false ? 0 : (int)$v;   // řádek chybí = epocha 0 (legitimní)
    } catch (Throwable $e) {
        return null;   // dotaz selhal = nevíme → kontrola se přeskočí
    }
}

/** Zneplatní VŠECHNA sezení účtu (atomický increment — souběžné odhlášení
 *  se neztratí). U dual-loginu (admin s navázaným technikem) se odhlašují
 *  OBA účty téže osoby — „všechna zařízení" má platit na člověka. */
function afxAuthGlobalLogout(): void {
    global $pdo;
    $keys = [];
    $acc = afxAuthAccountKey();
    if ($acc !== '') { $keys[] = $acc; }
    $u = (string)($_SESSION['user_id'] ?? '');
    $techId = (int)($_SESSION['tech_id'] ?? 0);
    if ($u !== '' && !str_starts_with($u, 't') && $techId > 0) {
        $keys[] = 't' . $techId;   // admin → i jeho technický účet
    } elseif (str_starts_with($u, 't')) {
        // technik → i případný navázaný admin účet (users.technician_id)
        try {
            $st = $pdo->prepare("SELECT id FROM users WHERE technician_id = ? LIMIT 1");
            $st->execute([(int)substr($u, 1)]);
            $uid = (int)$st->fetchColumn();
            if ($uid > 0) { $keys[] = 'u' . $uid; }
        } catch (Throwable $e) {}
    }
    foreach (array_unique($keys) as $k) {
        try {
            $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, '1')
                ON DUPLICATE KEY UPDATE setting_value = setting_value + 1")
                ->execute(['auth_epoch_' . $k]);
        } catch (Throwable $e) { error_log('afxAuthGlobalLogout: ' . $e->getMessage()); }
    }
}

/** Stráž generace: sezení se starou generací se tiše zahodí (další kontrola
 *  přihlášení na stránce/API pak korektně pošle na login / vrátí 401). */
function afxAuthEpochGuard(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (empty($_SESSION['user_id']) || session_status() !== PHP_SESSION_ACTIVE) return;
    try {
        $dbEpoch = afxAuthEpochOrNull(afxAuthAccountKey());
        if ($dbEpoch === null) return;   // DB zaškobrtla → NEodhlašovat
        if ((int)($_SESSION['auth_epoch'] ?? 0) !== $dbEpoch) {
            // NE session_destroy: zabil by session i pro login.php ve stejném
            // requestu (regenerate_id by pak neměl s čím pracovat). Vyprázdnit
            // + nové ID = přihlášení pryč, session dál použitelná pro login.
            $_SESSION = [];
            session_regenerate_id(true);
            // config razí CSRF token PŘED guardem — bez nové ražby by zbytek
            // requestu (login formulář, AJAX fallback) běžel bez tokenu
            try { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); } catch (Throwable $e) {}
        }
    } catch (Throwable $e) { /* výpadek DB nesmí odhlašovat */ }
}
// cena zakázky při příjmu: jen diagnostika × odhad opravy (v4.5.0)
require_once __DIR__ . '/order_price.php';

// stráž běží při každém požadavku — functions.php inkluduje každá stránka i API
afxAuthEpochGuard();

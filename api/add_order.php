<?php
ob_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';
ob_clean();

// add_order.php returns a redirect (not JSON), so handle errors differently
if (!isset($_SESSION['user_id']) && !isset($_SESSION['tech_id'])) {
    header("Location: ../login.php");
    exit;
}

// ── Chybová stránka místo holého die() ───────────────────────────────────────
// Příjem zakázky je dlouhý formulář (klient, zařízení, závada, rozpis ceny).
// Když založení selže, personál NESMÍ přijít o vyplněná data — proto vracíme
// stránku s českou hláškou a se VŠEMI odeslanými poli schovanými ve formuláři,
// který jde odeslat znovu jedním kliknutím.
function afxOrderHiddenFields(string $name, $value): string {
    if (is_array($value)) {
        $out = '';
        foreach ($value as $k => $v) { $out .= afxOrderHiddenFields($name . '[' . $k . ']', $v); }
        return $out;
    }
    return '<input type="hidden" name="' . e($name) . '" value="' . e((string)$value) . '">';
}

function afxOrderFail(string $headline, string $detail, bool $canRetry = true): void
{
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    $hidden = '';
    if ($canRetry) {
        foreach ($_POST as $k => $v) {
            if ($k === 'csrf_token' || $k === 'files') continue;   // token vydáme čerstvý, soubory prohlížeč znovu nepošle
            $hidden .= afxOrderHiddenFields((string)$k, $v);
        }
    }
    $hadFiles = !empty($_FILES['files']['name'][0]);
    ?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Zakázku se nepodařilo založit</title>
<style>
 body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;
      background:#101014;color:#f2f2f7;
      font-family:'SF Pro Text','SF Pro Display',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;}
 .card{max-width:560px;width:100%;background:#1c1c22;border:1px solid #2e2e36;border-radius:18px;padding:28px 30px;}
 h1{font-size:20px;font-weight:600;margin:0 0 10px;}
 p{font-size:15px;font-weight:400;line-height:1.55;color:#c9c9d1;margin:0 0 14px;}
 .note{font-size:13px;color:#9a9aa5;}
 .actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:20px;}
 button,a.btn{font:inherit;font-size:15px;font-weight:500;border-radius:10px;padding:11px 18px;
      border:1px solid #3a3a44;background:#26262e;color:#f2f2f7;text-decoration:none;cursor:pointer;}
 button.primary{background:#0a84ff;border-color:#0a84ff;color:#fff;}
 form{display:inline;}
</style>
</head>
<body>
<div class="card">
    <h1><?php echo e($headline); ?></h1>
    <p><?php echo e($detail); ?></p>
    <?php if ($canRetry): ?>
        <p class="note">Vyplněné údaje jsou uložené v této stránce — tlačítkem níž je odešlete znovu, nemusíte nic přepisovat.<?php
            echo $hadFiles ? ' Fotky se ale znovu nepřipojí, přidejte je až v detailu zakázky.' : ''; ?></p>
    <?php endif; ?>
    <div class="actions">
        <?php if ($canRetry): ?>
        <form method="POST" action="add_order.php" accept-charset="UTF-8">
            <?php echo csrfField(); echo $hidden; ?>
            <button type="submit" class="primary">Zkusit odeslat znovu</button>
        </form>
        <?php endif; ?>
        <button type="button" onclick="history.back()">Zpět na formulář</button>
        <a class="btn" href="../orders.php">Přehled zakázek</a>
    </div>
</div>
</body>
</html>
    <?php
    exit;
}

/** Následující číslo v řadě zakázek (APFAZ2600959 → APFAZ2600960) se zachovaným
 *  počtem číslic. null = kód nemá očekávaný tvar (pak nemá smysl opakovat). */
function afxNextOrderCode(?string $code): ?string {
    if ($code === null || !preg_match('/^([A-Za-z]+)([0-9]+)$/', $code, $m)) return null;
    return $m[1] . str_pad((string)((int)$m[2] + 1), strlen($m[2]), '0', STR_PAD_LEFT);
}

/** Hodnota z php.ini ve tvaru „8M" na bajty. */
function afxIniBytes(string $val): int {
    $val = trim($val);
    if ($val === '') return 0;
    $unit = strtolower($val[strlen($val) - 1]);
    $num  = (int)$val;
    if ($unit === 'g') return $num * 1024 * 1024 * 1024;
    if ($unit === 'm') return $num * 1024 * 1024;
    if ($unit === 'k') return $num * 1024;
    return $num;
}

// Když je odeslaná fotka/video větší než post_max_size, PHP zahodí $_POST i
// $_FILES — kontrola CSRF pak selže a personál dostal matoucí „neplatný token".
// Pozná se to podle prázdného $_POST při nenulové délce těla požadavku.
$__postMax = afxIniBytes((string)ini_get('post_max_size'));
$__sentLen = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$_POST && !$_FILES && $__sentLen > 0) {
    $velikosti = $__postMax > 0
        ? ' Odeslali jste ' . round($__sentLen / 1048576, 1) . ' MB, server přijme najednou nejvýš '
          . round($__postMax / 1048576, 1) . ' MB.'
        : '';
    afxOrderFail(
        'Fotky jsou příliš velké',
        'Přílohy se nevešly do limitu serveru, proto se zakázka neodeslala.' . $velikosti
            . ' Vraťte se na formulář, odeberte největší fotku nebo video a zakázku odešlete znovu — přílohy jde přidat i později v detailu zakázky.',
        false   // $_POST je prázdné, není co vracet zpět
    );
}

// CSRF validation
if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
    afxOrderFail(
        'Bezpečnostní kontrola neprošla',
        'Formulář byl nejspíš otevřený moc dlouho nebo mezitím vypršelo přihlášení. Zkuste zakázku odeslat znovu; pokud to nepůjde, přihlaste se prosím a příjem zopakujte.'
    );
}

if (!function_exists('crmOrderFilesHaveUploadAttempt')) {
    function crmOrderFilesHaveUploadAttempt($files): bool {
        if (!is_array($files) || !isset($files['name'])) return false;
        $names = is_array($files['name']) ? $files['name'] : [$files['name']];
        $errors = is_array($files['error'] ?? null) ? $files['error'] : [$files['error'] ?? UPLOAD_ERR_NO_FILE];
        foreach ($names as $i => $name) {
            $err = (int)($errors[$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err !== UPLOAD_ERR_NO_FILE && trim((string)$name) !== '') {
                return true;
            }
        }
        return false;
    }
}

// ── Input validation ──────────────────────────────────────────────────────────
$customer_id      = filter_input(INPUT_POST, 'customer_id', FILTER_VALIDATE_INT);
$technician_id    = filter_input(INPUT_POST, 'technician_id', FILTER_VALIDATE_INT) ?: null;
$branch_id        = isBranchGlobalViewer() ? (filter_input(INPUT_POST, 'branch_id', FILTER_VALIDATE_INT) ?: getDefaultBranchId()) : getCurrentStaffBranchId();
$device_type      = trim($_POST['device_type'] ?? 'Other');
$order_type       = trim($_POST['order_type'] ?? 'Non-Warranty');
$device_brand     = trim($_POST['device_brand'] ?? '');
$device_model     = trim($_POST['device_model'] ?? '');
$problem_description = trim($_POST['problem_description'] ?? '');
$technician_notes = trim($_POST['technician_notes'] ?? '');
$serial_number    = trim($_POST['serial_number'] ?? '');
$serial_number_2  = trim($_POST['serial_number_2'] ?? '');
$pin_code         = trim($_POST['pin_code'] ?? '');
$appearance       = trim($_POST['appearance'] ?? '');
$priority         = normalizeOrderPriority($_POST['priority'] ?? '');
$estimated_cost   = max(0, filter_input(INPUT_POST, 'estimated_cost', FILTER_VALIDATE_FLOAT) ?: 0);
// Příplatek (Urgentní) / sleva (Klidná) k prioritě — zadává se kladné číslo
$priority_adjust  = abs((float)str_replace(',', '.', (string)($_POST['priority_adjust'] ?? 0)));
if ($priority === 'Low') { $priority_adjust = -$priority_adjust; }
elseif ($priority !== 'High') { $priority_adjust = 0.0; }
$base_cost = $estimated_cost;
if ($priority_adjust != 0.0) {
    $estimated_cost = max(0, $estimated_cost + $priority_adjust);   // celková cena vč. příplatku/slevy
}
$shipping_method  = trim($_POST['shipping_method'] ?? '') ?: null;
$status           = getDefaultOrderStatus();
$intake_upload_attempt = crmOrderFilesHaveUploadAttempt($_FILES['files'] ?? null);
$intake_photo_failed_msg = __('intake_photos_upload_failed');

if (!$customer_id || !$device_model || $pin_code === '') {
    afxOrderFail(
        'Chybí povinné údaje',
        'Zakázku nelze založit bez klienta, modelu zařízení a PINu (hesla) k zařízení. Doplňte je prosím a odešlete znovu.'
    );
}

// Cena při příjmu (v4.5.0): buď JEN DIAGNOSTIKA (cena opravy se stanoví až po ní — odhad zůstane
// prázdný, zakázku nejde dokončit ani vydat, dokud ji někdo nestanoví), nebo ODHAD ceny opravy,
// nebo zakázka bez úhrady. Formulář příjmu volbu vyžaduje (price_mode_required); jiné zdroje
// (starší otevřené okno) pole neposílají a chovají se jako dřív.
$price_mode = trim((string)($_POST['price_mode'] ?? ''));
$diag_fee = null;
$price_pending = 0;
if (!empty($_POST['price_mode_required']) && !in_array($price_mode, ['diag', 'estimate', 'free'], true)) {
    afxOrderFail('Chybí cena', 'Zvolte, jestli zakázku přijímáte jen na diagnostiku, nebo znáte odhad ceny opravy.');
}
if ($price_mode === 'diag') {
    $diag_fee = crmDiagFee($device_type);
    $price_pending = 1;
    $estimated_cost = 0.0;   // odhad opravy se schválně neukládá — viz includes/order_price.php
    $base_cost = 0.0;
} elseif ($price_mode === 'estimate') {
    if ($base_cost <= 0) {
        afxOrderFail('Chybí odhad ceny', 'Zadejte odhad ceny opravy, nebo zvolte „Jen diagnostika“, pokud cenu zatím neznáte.');
    }
} elseif ($price_mode === 'free') {
    $estimated_cost = 0.0;
    $base_cost = 0.0;
}

// Fotky při příjmu jsou doporučené, ne povinné — zakázka jde založit i bez nich
// (na přání majitele zrušeno potvrzovací okno i blokace; 26. 8. 2026).

// Skladový kus (v3.96.0): jen u INTERNÍ zakázky — „Reklamace" vlastního zařízení na prodej.
// Na dobu opravy se kus přestane nabízet (e-shop, Pokladna) — viz crmStockRepairOpenSql.
$stock_product_id = (int)($_POST['stock_product_id'] ?? 0);
if ($stock_product_id > 0) {
    ensureOrderStockProductColumn();   // DDL — před transakcí
    if (!crmIsInternalCustomer($customer_id)) {
        $stock_product_id = 0;         // u běžného klienta se vazba na sklad nepoužije
    } else {
        $__sp = $pdo->prepare("SELECT id, title FROM products WHERE id = ?");
        $__sp->execute([$stock_product_id]);
        $__spRow = $__sp->fetch(PDO::FETCH_ASSOC);
        if (!$__spRow) {
            afxOrderFail('Skladový kus nenalezen', 'Vybrané zařízení ze skladu už neexistuje. Vyberte ho znovu, nebo zakázku založte bez vazby na sklad.');
        }
        $__spOpen = crmStockRepairOrders([$stock_product_id])[$stock_product_id] ?? null;
        if ($__spOpen) {
            afxOrderFail('Kus už je v opravě', 'Zařízení „' . $__spRow['title'] . '" už má otevřenou interní zakázku ' . $__spOpen['code'] . '. Pokračujte v ní, nebo ji nejdřív dokončete.');
        }
    }
}

if (!canAssignTechnicianToOrder($technician_id, $branch_id)) {
    afxOrderFail(
        'Vybraný technik nejde přiřadit',
        'Technik už neexistuje nebo není aktivní. Vyberte jiného, nebo zakázku založte bez technika — přidělit ho jde kdykoliv později.'
    );
}

// Pobočka zakázky = pobočka zvolená při založení (u technika jeho pobočka),
// NEMĚNÍ se podle přiřazeného technika — jinak by technik přiřazením kolegy
// z jiné pobočky vlastní novou zakázku okamžitě „schoval" sám sobě
// (orderBranchScopeSql by mu ji vyřadil ze seznamu).

// ── OCHRANA PROTI DUPLICITĚ (dvojklik / vícenásobné odeslání formuláře) ──
// Stejný klient + model + popis závady během posledních 30 s = skoro jistě
// omylem několikrát odeslaný týž formulář (personál klikal na Dokončit, když
// server pomalu odpovídal). Vrátíme první zakázku místo založení další.
try {
    $__dupCheck = $pdo->prepare(
        "SELECT id FROM orders
         WHERE customer_id = ? AND device_model = ? AND COALESCE(problem_description,'') = ?
           AND created_at >= (NOW() - INTERVAL 30 SECOND)
         ORDER BY id DESC LIMIT 1"
    );
    $__dupCheck->execute([$customer_id, $device_model, $problem_description]);
    $__dupId = (int)$__dupCheck->fetchColumn();
    if ($__dupId > 0) { header('Location: ../view_order.php?id=' . $__dupId . '&dedup=1'); exit; }
} catch (Throwable $e) { /* dedup je bonus — při chybě pokračuj standardně */ }

try {
    ensureOrderPriorityLowValue();
    ensureOrderCreatedByColumn();   // DDL — před transakcí
    ensureOrderPriceLinesTable();   // DDL — před transakcí (rozpis ceny)
    ensureOrderDiagColumns();       // DDL — před transakcí (diagnostika × odhad)
    ensureWebBookingsSchema();      // DDL — před transakcí (vazba na web rezervaci)
    $pdo->beginTransaction();

    $created_by_name = trim((string)($_SESSION['full_name'] ?? '')) ?: trim((string)($_SESSION['username'] ?? ''));
    $stmt = $pdo->prepare(
        "INSERT INTO orders (customer_id, technician_id, branch_id, device_type, order_type, device_brand, device_model,
         problem_description, technician_notes, serial_number, serial_number_2, pin_code, appearance, priority, estimated_cost, shipping_method, status, order_code, created_by_name)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    // Číslo zakázky se odvozuje z nejvyššího existujícího (generateNextOrderCode).
    // Když dva lidi odešlou příjem ve stejnou chvíli, oba dostanou stejný kód a
    // druhý INSERT spadne na UNIQUE idx_orders_order_code. Není to důvod obtěžovat
    // obsluhu — prostě si vezmeme další volné číslo a zkusíme to znovu.
    // POZOR: opakované volání generateNextOrderCode() by tady nepomohlo — uvnitř
    // transakce (REPEATABLE READ) čteme pořád stejný snímek dat, takže zakázku,
    // kterou kolega commitnul až po startu naší transakce, prostě neuvidíme a
    // dostali bychom znovu totéž číslo. Další kandidát se proto počítá lokálně.
    $new_order_code = function_exists('generateNextOrderCode') ? generateNextOrderCode($pdo) : null;
    $order_id = 0;
    for ($attempt = 1; ; $attempt++) {
        try {
            $stmt->execute([
                $customer_id, $technician_id, $branch_id, $device_type, $order_type, $device_brand, $device_model,
                $problem_description, $technician_notes, $serial_number, $serial_number_2,
                $pin_code, $appearance, $priority, $estimated_cost, $shipping_method, $status, $new_order_code,
                $created_by_name !== '' ? $created_by_name : null
            ]);
            $order_id = (int)$pdo->lastInsertId();
            if ($stock_product_id > 0) {
                $pdo->prepare("UPDATE orders SET stock_product_id = ? WHERE id = ?")->execute([$stock_product_id, $order_id]);
            }
            if ($price_pending === 1) {
                $pdo->prepare("UPDATE orders SET estimated_cost = NULL, diag_fee = ?, price_pending = 1 WHERE id = ?")->execute([$diag_fee, $order_id]);
            }
            break;
        } catch (PDOException $ePdo) {
            // 1062 = duplicitní klíč; na tabulce orders je unikátní jen order_code
            $next = afxNextOrderCode($new_order_code);
            if ((int)($ePdo->errorInfo[1] ?? 0) !== 1062 || $attempt >= 5 || $next === null) { throw $ePdo; }
            $new_order_code = $next;
            usleep(random_int(40000, 150000));   // rozestup, ať se souběžné příjmy nesrazí znovu
        }
    }

    // Rozpis ceny na zakázkový list: položky z ceníku / základ opravy + příplatek/sleva
    try {
        $plItems = json_decode((string)($_POST['pricelist_items'] ?? ''), true);
        $plItems = is_array($plItems) ? array_values(array_filter($plItems, fn($i) => is_array($i) && trim((string)($i['label'] ?? '')) !== '')) : [];
        $sortN = 0;
        if ($price_mode === 'diag' || $price_mode === 'free') {
            $plItems = [];
            if ($price_mode === 'diag' && $priority_adjust != 0.0) {
                crmAddOrderPriceLine($order_id, $priority === 'High' ? 'Expresní příplatek (přednostní oprava)' : 'Sleva — oprava beze spěchu', $priority_adjust, $sortN++);
            }
        } elseif (count($plItems) > 0) {
            $linesSum = 0.0;
            foreach ($plItems as $pi) {
                $piPrice = (isset($pi['price']) && is_numeric($pi['price'])) ? (float)$pi['price'] : null;
                if ($piPrice === null) { continue; }   // „na dotaz" — jen v popisu závady
                crmAddOrderPriceLine($order_id, (string)$pi['label'], $piPrice, $sortN++);
                $linesSum += $piPrice;
            }
            // ruční úprava ceny (personál přepsal částku) → vyrovnávací řádek, ať rozpis sedí
            $diff = $base_cost - $linesSum;
            if ($sortN > 0 && abs($diff) > 0.01) {
                crmAddOrderPriceLine($order_id, 'Úprava ceny', $diff, $sortN++);
            }
            if ($priority_adjust != 0.0) {
                crmAddOrderPriceLine($order_id, $priority === 'High' ? 'Expresní příplatek (přednostní oprava)' : 'Sleva — oprava beze spěchu', $priority_adjust, $sortN++);
            }
        } elseif ($priority_adjust != 0.0 && $base_cost > 0) {
            crmAddOrderPriceLine($order_id, 'Oprava' . ($problem_description !== '' ? ': ' . (function_exists('mb_strimwidth') ? mb_strimwidth($problem_description, 0, 80, '…') : substr($problem_description, 0, 80)) : ''), $base_cost, $sortN++);
            crmAddOrderPriceLine($order_id, $priority === 'High' ? 'Expresní příplatek (přednostní oprava)' : 'Sleva — oprava beze spěchu', $priority_adjust, $sortN++);
        }
    } catch (Throwable $e) { /* rozpis je bonus */ }
    assignmentSegmentSync($order_id, $technician_id ? (int)$technician_id : null, (string)$status);

    logOrderStatusChange($order_id, '', $status);


    // Zakázka vznikla z webové rezervace → označit rezervaci jako převzatou
    $webBookingId = (int)($_POST['web_booking_id'] ?? 0);
    if ($webBookingId > 0) {
        try {
            ensureWebBookingsSchema();
            $pdo->prepare("UPDATE web_bookings SET status = 'converted', order_id = ? WHERE id = ?")
                ->execute([$order_id, $webBookingId]);
        } catch (Throwable $e) { /* rezervace zůstane v seznamu, nevadí */ }
    }

    // ── Secure file upload ────────────────────────────────────────────────────
    $intake_attachment_count = 0;
    if (!empty($_FILES['files']['name'][0])) {
        $upload_dir = __DIR__ . '/../uploads/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);

        // Protect uploads from PHP execution
        $htaccess = $upload_dir . '.htaccess';
        if (!file_exists($htaccess)) {
            file_put_contents($htaccess,
                "# Deny PHP execution in uploads\n" .
                "<FilesMatch \"\\.php$\">\n    Require all denied\n</FilesMatch>\n" .
                "RemoveHandler .php .phtml .php3 .php4 .php5\n" .
                "RemoveType .php .phtml .php3 .php4 .php5\n"
            );
        }

        $allowed_mime_to_ext = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/heic' => 'heic',
            'image/heif' => 'heif',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/x-msvideo' => 'avi',
        ];
        $allowed_exts  = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'mp4', 'mov', 'avi'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        foreach ($_FILES['files']['tmp_name'] as $key => $tmp) {
            if ($_FILES['files']['error'][$key] !== UPLOAD_ERR_OK) continue;

            $real_type = finfo_file($finfo, $tmp);
            if (!isset($allowed_mime_to_ext[$real_type])) continue;
            if (strpos($real_type, 'image/') === 0 && getimagesize($tmp) === false) continue;

            $ext = strtolower(pathinfo($_FILES['files']['name'][$key], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed_exts, true)) {
                $ext = $allowed_mime_to_ext[$real_type];
            }

            $new_name = bin2hex(random_bytes(16)) . '.' . $ext;
            if (move_uploaded_file($tmp, $upload_dir . $new_name)) {
                [$__upT, $__upU] = crmAttachmentUploader();
                $pdo->prepare("INSERT INTO order_attachments (order_id, file_path, file_type, file_name, uploaded_by_tech, uploaded_by_user) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$order_id, 'uploads/' . $new_name, $real_type, basename($_FILES['files']['name'][$key]), $__upT, $__upU]);
                $intake_attachment_count++;
            }
        }
        unset($finfo); // finfo_close() je od PHP 8.5 zastaralé — jeho hláška před JSON rozbila odpověď (QA 12/2026)
    }

    if ($intake_upload_attempt && $intake_attachment_count < 1) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        afxOrderFail('Fotky se nepodařilo uložit', (string)$intake_photo_failed_msg);
    }

    if ($pdo->inTransaction()) {
        $pdo->commit();
    } else {
        // Transakce zmizela cestou (implicitní COMMIT nějakého DDL) — zakázka je
        // v DB už uložená; zaznamenáme, ať se viník dá dohledat v auditu.
        try {
            crmAuditLog('order.create.warn', [
                'entity_type' => 'order', 'entity_id' => $order_id,
                'entity_label' => ($new_order_code ?: ('#' . $order_id)),
                'summary' => 'VAROVÁNÍ: transakce příjmu skončila implicitním commitem (DDL uvnitř transakce) — zakázka vznikla, hledá se viník.',
            ]);
        } catch (Throwable $eW) { error_log('add_order txn-lost audit: ' . $eW->getMessage()); }
    }

    // Značka/model, které obsluha dopsala ručně (v nabídce nebyly), si CRM
    // zapamatuje — od další zakázky se vybírají ze seznamu. Až PO commitu:
    // uvnitř transakce dělalo CREATE TABLE katalogu implicitní COMMIT (v3.75–3.77
    // proto u každé zakázky přibylo varování „transakce skončila implicitním commitem").
    try {
        require_once __DIR__ . '/../includes/product_catalog.php';
        crmCatalogRegisterOrderDevice($device_brand, $device_type, $device_model);
    } catch (Throwable $eCat) { error_log('add_order katalog: ' . $eCat->getMessage()); }

    // Od commitu je zakázka VYTVOŘENÁ — audit a notifikace jsou best-effort a
    // NESMÍ shodit odpověď na „Order creation failed" (uživatel by ji zkusil
    // založit znovu → duplicitní zakázky). Cokoliv tu spadne, jen se zaloguje.
    try {
        // Audit až PO commitu (mimo transakci — ensureAuditLogTable dělá DDL)
        $__dev = trim(($device_brand ?? '') . ' ' . ($device_model ?? ''));
        crmAuditLog('order.create', [
            'entity_type' => 'order', 'entity_id' => $order_id,
            'entity_label' => ($new_order_code ?: ('#' . $order_id)),
            'summary' => 'Vytvořena zakázka ' . ($new_order_code ?: ('#' . $order_id)) . ($__dev !== '' ? ' — ' . $__dev : '')
                . ($stock_product_id > 0 ? ' (interní oprava skladového kusu #' . $stock_product_id . ' — stažen z prodeje)' : ''),
            'branch_id' => $branch_id ?? null,
        ]);

        crmNotifyOrderLifecycleEvent([
            'type' => 'order_created',
            'order_id' => (int)$order_id,
            'technician_id' => (int)($technician_id ?? 0),
            'new_status' => $status,
            'actor_role' => (string)($_SESSION['role'] ?? ''),
            'actor_tech_id' => (int)($_SESSION['tech_id'] ?? 0),
            'actor_name' => (string)($_SESSION['full_name'] ?? ''),
        ]);
    } catch (Throwable $e) {
        error_log('add_order post-commit (audit/notify) selhal, zakázka #' . (int)$order_id . ' vznikla: ' . $e->getMessage());
    }

    header("Location: ../orders.php?created_order=" . (int)$order_id);
    exit;

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $errDetail = get_class($e) . ' [' . (string)$e->getCode() . ']: ' . $e->getMessage()
        . ' @ ' . basename((string)$e->getFile()) . ':' . $e->getLine();
    error_log('add_order error: ' . $errDetail);

    // Zakázka mohla PŘESTO vzniknout (implicitní commit DDL uprostřed transakce
    // rollback nezruší). Když ji najdeme, pošleme obsluhu rovnou na ni — druhé
    // odeslání formuláře by jinak vyrobilo duplicitu nebo falešnou paniku.
    try {
        $chk = $pdo->prepare(
            "SELECT id FROM orders
             WHERE customer_id = ? AND device_model = ? AND COALESCE(problem_description,'') = ?
               AND created_at >= (NOW() - INTERVAL 90 SECOND)
             ORDER BY id DESC LIMIT 1"
        );
        $chk->execute([(int)($customer_id ?? 0), (string)($device_model ?? ''), (string)($problem_description ?? '')]);
        $existingId = (int)$chk->fetchColumn();
        if ($existingId > 0) {
            try {
                crmAuditLog('order.create.recovered', [
                    'entity_type' => 'order', 'entity_id' => $existingId,
                    'summary' => 'Příjem ohlásil chybu, ale zakázka v DB vznikla — obsluha přesměrována na ni. Chyba: ' . mb_substr($errDetail, 0, 400),
                ]);
            } catch (Throwable $eA) { /* audit je bonus */ }
            header('Location: ../view_order.php?id=' . $existingId . '&recovered=1');
            exit;
        }
    } catch (Throwable $eChk) { /* kontrola je bonus */ }

    try {
        crmAuditLog('order.create.failed', [
            'entity_type' => 'order',
            'summary' => 'Založení zakázky selhalo: ' . mb_substr($errDetail, 0, 400),
        ]);
    } catch (Throwable $eA) { /* audit je bonus */ }

    afxOrderFail(
        'Zakázku se nepodařilo uložit',
        'Uložení do databáze neproběhlo, zakázka tedy nevznikla. Zkuste ji odeslat znovu — pokud to selže i podruhé, ukažte prosím správci tento technický detail: '
        . mb_substr($errDetail, 0, 220)
    );
}
?>

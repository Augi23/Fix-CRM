<?php
/**
 * Cenové nabídky výkupu z webu (v4.7.7).
 *
 * Na applefix.cz → Výkup si zákazník spočítá orientační výkupní cenu a klikne
 * „Zavolejte mi“. Dřív z toho CRM přes webhook rezervací založilo SERVISNÍ ZAKÁZKU
 * (a zákazníka) — výkup ale není oprava. Teď web posílá poptávku na vlastní endpoint
 * (api/vykup_nabidka.php) a vznikne jen záznam „Cenová nabídka výkupu“: seznam
 * vykup_nabidky.php, karta na nástěnce, odznak u dlaždice Nabídky v menu a push upozornění.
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
        ensureVykupNabidkyMailColumns($pdo);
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

/* ── E-maily zákazníkovi (v4.7.11) ─────────────────────────────────────────
   confirm = hned po přijetí nabídky z webu (api/vykup_nabidka.php),
   reject  = při „Zamítnout“, když ho obsluha nechá poslat (vykup_nabidky.php).
   „Vyřízeno“ nic neposílá: znamená, že jsme se se zákazníkem domluvili po telefonu.
   Jazyk = jazyk webu, na kterém zákazník poptávku poslal (sloupec lang). */

/** Doplní sloupce pro e-maily do tabulky z v4.7.7 (idempotentní). */
function ensureVykupNabidkyMailColumns(PDO $pdo): void {
    static $done = false;
    if ($done || $pdo->inTransaction()) return;
    $done = true;
    try {
        $have = array_column($pdo->query("SHOW COLUMNS FROM vykup_nabidky")->fetchAll(PDO::FETCH_ASSOC), 'Field');
        if (!in_array('confirm_mail_at', $have, true)) $pdo->exec("ALTER TABLE vykup_nabidky ADD COLUMN confirm_mail_at DATETIME NULL AFTER handled_at");
        if (!in_array('reject_mail_at', $have, true))  $pdo->exec("ALTER TABLE vykup_nabidky ADD COLUMN reject_mail_at DATETIME NULL AFTER confirm_mail_at");
        if (!in_array('reject_note', $have, true))     $pdo->exec("ALTER TABLE vykup_nabidky ADD COLUMN reject_note TEXT NULL AFTER reject_mail_at");
    } catch (Throwable $e) { error_log('ensureVykupNabidkyMailColumns: ' . $e->getMessage()); }
}

/** Název jazyka e-mailu pro obsluhu v CRM (do kterého jazyka zákazník web používal). */
function crmVykupNabidkaLangName(?string $lang): string {
    return ['cs' => 'česky', 'en' => 'anglicky', 'de' => 'německy', 'pl' => 'polsky', 'ru' => 'rusky', 'ua' => 'ukrajinsky', 'tr' => 'turecky', 'ar' => 'arabsky'][(string)$lang] ?? 'česky';
}

function crmVykupNabidkaMailTexts(string $lang): array {
    $T = [
        'cs' => [
            'c_subject' => 'Poptávku výkupu jsme přijali', 'c_hero' => 'Děkujeme, poptávku výkupu jsme přijali',
            'c_body' => 'děkujeme za zájem o výkup vašeho zařízení. Brzy se vám ozveme telefonicky a domluvíme prohlídku na pobočce.',
            'c_note' => 'Orientační cena platí po prohlídce zařízení. Když stav odpovídá popisu, cenu dodržíme.',
            'r_subject' => 'K vaší poptávce výkupu', 'r_hero' => 'K vaší poptávce výkupu',
            'r_body' => 'děkujeme za zájem o výkup zařízení. Výkup tohoto zařízení vám bohužel teď nabídnout nemůžeme.',
            'r_note' => 'Kdybyste měli jakýkoli dotaz nebo chtěli zařízení opravit, rádi pomůžeme.',
            'hello' => 'Dobrý den', 'summary' => 'VAŠE POPTÁVKA', 'device' => 'Zařízení', 'state' => 'Stav', 'price' => 'Orientační výkupní cena',
            'price_ind' => 'stanovíme individuálně', 'branch' => 'Pobočka', 'contact' => 'Máte dotaz? Zavolejte nám', 'auto' => 'Tento e-mail byl odeslán automaticky.',
        ],
        'en' => [
            'c_subject' => 'We have received your trade-in request', 'c_hero' => 'Thank you, we have received your trade-in request',
            'c_body' => 'thank you for your interest in selling us your device. We will call you shortly to arrange an inspection at our store.',
            'c_note' => 'The estimated price is subject to an inspection of the device. If its condition matches the description, we will honour the price.',
            'r_subject' => 'About your trade-in request', 'r_hero' => 'About your trade-in request',
            'r_body' => 'thank you for your interest in selling us your device. Unfortunately, we cannot offer to buy this device at the moment.',
            'r_note' => 'If you have any questions or would like the device repaired, we will be happy to help.',
            'hello' => 'Hello', 'summary' => 'YOUR REQUEST', 'device' => 'Device', 'state' => 'Condition', 'price' => 'Estimated buy-back price',
            'price_ind' => 'priced individually', 'branch' => 'Store', 'contact' => 'Any questions? Call us', 'auto' => 'This e-mail was sent automatically.',
        ],
        'de' => [
            'c_subject' => 'Wir haben Ihre Ankaufsanfrage erhalten', 'c_hero' => 'Danke, wir haben Ihre Ankaufsanfrage erhalten',
            'c_body' => 'vielen Dank für Ihr Interesse am Verkauf Ihres Geräts. Wir rufen Sie in Kürze an und vereinbaren eine Prüfung in unserer Filiale.',
            'c_note' => 'Der Richtpreis gilt nach Prüfung des Geräts. Entspricht der Zustand der Beschreibung, halten wir den Preis ein.',
            'r_subject' => 'Zu Ihrer Ankaufsanfrage', 'r_hero' => 'Zu Ihrer Ankaufsanfrage',
            'r_body' => 'vielen Dank für Ihr Interesse am Verkauf Ihres Geräts. Leider können wir den Ankauf dieses Geräts derzeit nicht anbieten.',
            'r_note' => 'Bei Fragen oder wenn Sie das Gerät reparieren lassen möchten, helfen wir Ihnen gern.',
            'hello' => 'Guten Tag', 'summary' => 'IHRE ANFRAGE', 'device' => 'Gerät', 'state' => 'Zustand', 'price' => 'Richtpreis für den Ankauf',
            'price_ind' => 'wird individuell festgelegt', 'branch' => 'Filiale', 'contact' => 'Fragen? Rufen Sie uns an', 'auto' => 'Diese E-Mail wurde automatisch versendet.',
        ],
        'pl' => [
            'c_subject' => 'Otrzymaliśmy Twoje zapytanie o skup', 'c_hero' => 'Dziękujemy, otrzymaliśmy Twoje zapytanie o skup',
            'c_body' => 'dziękujemy za zainteresowanie sprzedażą urządzenia. Wkrótce zadzwonimy i umówimy oględziny w naszym punkcie.',
            'c_note' => 'Cena orientacyjna obowiązuje po oględzinach urządzenia. Jeśli stan odpowiada opisowi, dotrzymamy ceny.',
            'r_subject' => 'W sprawie Twojego zapytania o skup', 'r_hero' => 'W sprawie Twojego zapytania o skup',
            'r_body' => 'dziękujemy za zainteresowanie sprzedażą urządzenia. Niestety obecnie nie możemy zaproponować skupu tego urządzenia.',
            'r_note' => 'Jeśli masz pytania lub chcesz naprawić urządzenie, chętnie pomożemy.',
            'hello' => 'Dzień dobry', 'summary' => 'TWOJE ZAPYTANIE', 'device' => 'Urządzenie', 'state' => 'Stan', 'price' => 'Orientacyjna cena skupu',
            'price_ind' => 'ustalimy indywidualnie', 'branch' => 'Punkt', 'contact' => 'Masz pytanie? Zadzwoń do nas', 'auto' => 'Ten e-mail został wysłany automatycznie.',
        ],
        'ru' => [
            'c_subject' => 'Мы получили вашу заявку на выкуп', 'c_hero' => 'Спасибо, мы получили вашу заявку на выкуп',
            'c_body' => 'спасибо за интерес к продаже вашего устройства. Мы скоро позвоним вам и договоримся об осмотре в нашем сервисе.',
            'c_note' => 'Ориентировочная цена действует после осмотра устройства. Если состояние соответствует описанию, мы сохраним цену.',
            'r_subject' => 'По вашей заявке на выкуп', 'r_hero' => 'По вашей заявке на выкуп',
            'r_body' => 'спасибо за интерес к продаже вашего устройства. К сожалению, сейчас мы не можем предложить выкуп этого устройства.',
            'r_note' => 'Если у вас есть вопросы или вы хотите отремонтировать устройство, мы с радостью поможем.',
            'hello' => 'Здравствуйте', 'summary' => 'ВАША ЗАЯВКА', 'device' => 'Устройство', 'state' => 'Состояние', 'price' => 'Ориентировочная цена выкупа',
            'price_ind' => 'определим индивидуально', 'branch' => 'Филиал', 'contact' => 'Есть вопросы? Позвоните нам', 'auto' => 'Это письмо отправлено автоматически.',
        ],
        'ua' => [
            'c_subject' => 'Ми отримали вашу заявку на викуп', 'c_hero' => 'Дякуємо, ми отримали вашу заявку на викуп',
            'c_body' => 'дякуємо за інтерес до продажу вашого пристрою. Ми незабаром зателефонуємо вам і домовимося про огляд у нашому сервісі.',
            'c_note' => 'Орієнтовна ціна діє після огляду пристрою. Якщо стан відповідає опису, ми збережемо ціну.',
            'r_subject' => 'Щодо вашої заявки на викуп', 'r_hero' => 'Щодо вашої заявки на викуп',
            'r_body' => 'дякуємо за інтерес до продажу вашого пристрою. На жаль, зараз ми не можемо запропонувати викуп цього пристрою.',
            'r_note' => 'Якщо у вас є запитання або ви хочете відремонтувати пристрій, ми з радістю допоможемо.',
            'hello' => 'Доброго дня', 'summary' => 'ВАША ЗАЯВКА', 'device' => 'Пристрій', 'state' => 'Стан', 'price' => 'Орієнтовна ціна викупу',
            'price_ind' => 'визначимо індивідуально', 'branch' => 'Філія', 'contact' => 'Є запитання? Зателефонуйте нам', 'auto' => 'Цей лист надіслано автоматично.',
        ],
        'tr' => [
            'c_subject' => 'Geri alım talebinizi aldık', 'c_hero' => 'Teşekkürler, geri alım talebinizi aldık',
            'c_body' => 'cihazınızı bize satmak istediğiniz için teşekkür ederiz. Kısa süre içinde sizi arayıp mağazamızda bir inceleme için randevu ayarlayacağız.',
            'c_note' => 'Tahmini fiyat, cihaz incelendikten sonra geçerlidir. Durumu açıklamayla uyuşuyorsa fiyata sadık kalırız.',
            'r_subject' => 'Geri alım talebiniz hakkında', 'r_hero' => 'Geri alım talebiniz hakkında',
            'r_body' => 'cihazınızı bize satmak istediğiniz için teşekkür ederiz. Maalesef şu anda bu cihaz için geri alım teklif edemiyoruz.',
            'r_note' => 'Sorularınız varsa veya cihazı onarmak isterseniz memnuniyetle yardımcı oluruz.',
            'hello' => 'Merhaba', 'summary' => 'TALEBİNİZ', 'device' => 'Cihaz', 'state' => 'Durum', 'price' => 'Tahmini geri alım fiyatı',
            'price_ind' => 'ayrıca belirlenecek', 'branch' => 'Mağaza', 'contact' => 'Sorunuz mu var? Bizi arayın', 'auto' => 'Bu e-posta otomatik olarak gönderildi.',
        ],
        'ar' => [
            'c_subject' => 'لقد استلمنا طلب إعادة الشراء', 'c_hero' => 'شكرًا لك، لقد استلمنا طلب إعادة الشراء',
            'c_body' => 'شكرًا لاهتمامك ببيع جهازك لنا. سنتصل بك قريبًا لتحديد موعد لفحص الجهاز في فرعنا.',
            'c_note' => 'السعر التقريبي ساري بعد فحص الجهاز. إذا كانت حالته مطابقة للوصف، فسنلتزم بالسعر.',
            'r_subject' => 'بخصوص طلب إعادة الشراء', 'r_hero' => 'بخصوص طلب إعادة الشراء',
            'r_body' => 'شكرًا لاهتمامك ببيع جهازك لنا. للأسف لا يمكننا حاليًا تقديم عرض لشراء هذا الجهاز.',
            'r_note' => 'إذا كان لديك أي سؤال أو أردت إصلاح الجهاز، يسعدنا مساعدتك.',
            'hello' => 'مرحبًا', 'summary' => 'طلبك', 'device' => 'الجهاز', 'state' => 'الحالة', 'price' => 'سعر الشراء التقريبي',
            'price_ind' => 'يُحدَّد بشكل فردي', 'branch' => 'الفرع', 'contact' => 'هل لديك سؤال؟ اتصل بنا', 'auto' => 'تم إرسال هذا البريد تلقائيًا.',
        ],
    ];
    return $T[$lang] ?? $T['cs'];
}

/** HTML e-mailu zákazníkovi. $kind = 'confirm' | 'reject'; $note = vlastní věta obsluhy (jen u zamítnutí). */
function crmVykupNabidkaEmailHtml(array $n, string $kind, string $note = ''): array {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $lang = (string)($n['lang'] ?? 'cs');
    $t = crmVykupNabidkaMailTexts($lang);
    $rtl = $lang === 'ar';
    $p = $kind === 'reject' ? 'r_' : 'c_';
    $company = (string)get_setting('company_name', 'AppleFix');
    $phone = trim((string)get_setting('company_phone', ''));
    // oslovení bez jména: „Dobrý den Petr“ (1. pád) je česky špatně a 5. pád se spolehlivě odvodit nedá
    $phoneShow = preg_match('/^\+?420(\d{3})(\d{3})(\d{3})$/', preg_replace('/\s+/', '', $phone), $pm) ? "+420 {$pm[1]} {$pm[2]} {$pm[3]}" : $phone;
    $green = '#76b82a';
    $logo = 'https://admin.applefix.cloud/assets/img/logo-black.png';
    $align = $rtl ? 'left' : 'right';

    $row = fn(string $k, string $v, bool $first = false) => '<tr><td style="padding:7px 0;color:#8a918a;' . ($first ? '' : 'border-top:1px dashed #e0e5db;') . '">' . $e($k) . '</td>'
        . '<td align="' . $align . '" style="padding:7px 0;font-weight:700;' . ($first ? '' : 'border-top:1px dashed #e0e5db;') . '">' . $v . '</td></tr>';
    $rows = $row($t['device'], $e(crmVykupNabidkaDevice($n)), true);
    if ($kind === 'confirm') {
        if (trim((string)($n['item_condition'] ?? '')) !== '') $rows .= $row($t['state'], $e($n['item_condition']));
        $rows .= $row($t['price'], !empty($n['price']) ? '<span dir="ltr">' . $e(number_format((int)$n['price'], 0, ',', ' ')) . ' Kč</span>' : $e($t['price_ind']));
        if (trim((string)($n['branch'] ?? '')) !== '') $rows .= $row($t['branch'], $e($n['branch']));
    }
    $noteHtml = trim($note) !== ''
        ? '<div style="margin:0 0 18px;padding:14px 16px;background:#f5f7f3;border-radius:12px;color:#33382f;font-size:15px;line-height:1.55;">' . nl2br($e(trim($note))) . '</div>'
        : '';
    $contact = $phone !== ''
        ? '<div style="margin-top:22px;font-size:14px;color:#5b625b;">' . $e($t['contact']) . ': <a href="tel:' . $e(preg_replace('/[^0-9+]/', '', $phone)) . '" style="color:#1d1d1f;font-weight:700;text-decoration:none;" dir="ltr">' . $e($phoneShow) . '</a></div>'
        : '';

    $html = '<!doctype html><html lang="' . $e($lang === 'ua' ? 'uk' : $lang) . '" dir="' . ($rtl ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($company) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#eef1ee;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1ee;padding:32px 12px;"><tr><td align="center">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" dir="' . ($rtl ? 'rtl' : 'ltr') . '" style="max-width:600px;width:100%;background:#ffffff;border-radius:18px;overflow:hidden;box-shadow:0 10px 40px rgba(20,30,20,.10);font-family:-apple-system,BlinkMacSystemFont,\'SF Pro Text\',\'Segoe UI\',Arial,sans-serif;color:#1d1d1f;text-align:' . ($rtl ? 'right' : 'left') . ';">'
        . '<tr><td style="padding:26px 30px 8px;"><img src="' . $logo . '" alt="' . $e($company) . '" height="26" style="height:26px;display:block;"></td></tr>'
        . '<tr><td style="padding:10px 30px 0;"><div style="height:4px;width:56px;background:' . $green . ';border-radius:4px;margin-bottom:18px;"></div>'
        . '<h1 style="margin:0 0 14px;font-size:24px;line-height:1.25;font-weight:800;">' . $e($t[$p . 'hero']) . '</h1>'
        . '<p style="margin:0 0 18px;font-size:15px;line-height:1.6;color:#33382f;">' . $e($t['hello']) . ',<br>' . $e($t[$p . 'body']) . '</p>'
        . $noteHtml
        . '<div style="font-size:11px;letter-spacing:.08em;color:#9aa19a;font-weight:700;margin:6px 0 4px;">' . $e($t['summary']) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;">' . $rows . '</table>'
        . '<p style="margin:18px 0 0;font-size:13px;line-height:1.55;color:#6b726b;">' . $e($t[$p . 'note']) . '</p>'
        . $contact
        . '</td></tr>'
        . '<tr><td style="padding:26px 30px 28px;font-size:12px;color:#9aa19a;">' . $e($t['auto']) . ' · ' . $e($company) . ' · <a href="https://applefix.cz" style="color:#9aa19a;">applefix.cz</a></td></tr>'
        . '</table></td></tr></table></body></html>';
    return [$company . ' — ' . $t[$p . 'subject'], $html];
}

/** Pošle zákazníkovi e-mail k nabídce. Vrací [ok, chyba]. Zapíše čas odeslání a audit. */
function crmVykupNabidkaSendMail(PDO $pdo, int $id, string $kind, string $note = ''): array {
    ensureVykupNabidkyMailColumns($pdo);
    $n = crmVykupNabidkaGet($pdo, $id);
    if (!$n) return [false, 'Nabídka nenalezena.'];
    $to = trim((string)($n['email'] ?? ''));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return [false, 'Zákazník nemá platný e-mail.'];
    $col = $kind === 'reject' ? 'reject_mail_at' : 'confirm_mail_at';
    if (!empty($n[$col])) return [true, null];   // už odesláno, podruhé ne
    if (!function_exists('smtpSendMail')) return [false, 'Odesílání e-mailů není dostupné.'];
    [$subject, $html] = crmVykupNabidkaEmailHtml($n, $kind, $note);
    [$ok, $err] = smtpSendMail($to, $subject, $html);
    if ($ok) {
        $pdo->prepare("UPDATE vykup_nabidky SET $col = NOW()" . ($kind === 'reject' ? ', reject_note = ?' : '') . " WHERE id = ?")
            ->execute($kind === 'reject' ? [trim($note) !== '' ? $note : null, $id] : [$id]);
    }
    if (function_exists('crmMailAudit')) {
        crmMailAudit($kind === 'reject' ? 'Cenová nabídka výkupu — zamítnutí' : 'Cenová nabídka výkupu — potvrzení přijetí', (bool)$ok, $err, [
            'to' => $to, 'entity_type' => 'vykup_nabidka', 'entity_id' => $id,
            'entity_label' => trim((string)$n['customer_name'] . ' · ' . crmVykupNabidkaDevice($n)),
        ]);
    }
    return [(bool)$ok, $ok ? null : (string)$err];
}

<?php
/**
 * APNs push sender — token-based auth (.p8 key over HTTP/2).
 *
 * Konfigurace z .env (na serveru, mimo git):
 *   APNS_KEY_PATH   = /secure/path/AuthKey_XXXXXXXXXX.p8
 *   APNS_KEY_ID     = XXXXXXXXXX      (10 znaků)
 *   APNS_TEAM_ID    = 43MLSD9WKF      (Team ID)
 *   APNS_BUNDLE_ID  = cloud.applefix.crm
 *   APNS_ENV        = production | sandbox   (development build = sandbox)
 *
 * Použití:
 *   require_once includes/push.php;
 *   pushToStaff($pdo, crmStaffKey(), "Nová zakázka", "APFAZ2600990 – iPhone 15");
 *   pushToAll($pdo, 'Nová zpráva', '...', ['sound'=>'chat.caf'], [$excludeUserId]);
 */

/** Hodnota konfigurace: nejdřív z nastavení CRM (system_settings), pak .env. */
function apnsCfg(string $settingKey, string $envKey, string $default = ''): string {
    if (function_exists('get_setting_with_fallback')) {
        return (string) get_setting_with_fallback($settingKey, $default, $envKey);
    }
    $v = getenv($envKey);
    return ($v !== false && $v !== '') ? (string)$v : $default;
}

/** Privátní klíč (.p8 PEM): z nastavení (apns_key_pem), jinak ze souboru dle .env. */
function apnsKeyPem(): string {
    if (function_exists('get_setting')) {
        $pem = trim((string) get_setting('apns_key_pem', ''));
        if ($pem !== '') return $pem;
    }
    $path = (string) getenv('APNS_KEY_PATH');
    if ($path !== '' && is_readable($path)) return (string) file_get_contents($path);
    return '';
}

/** Vytvoří tabulku push_tokens, pokud chybí (nezávisle na migračním runneru). */
function ensurePushTokensTable(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `push_tokens` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT UNSIGNED NOT NULL,
            `device_token` VARCHAR(200) NOT NULL,
            `platform` VARCHAR(20) NOT NULL DEFAULT 'ios',
            `apns_env` VARCHAR(10) NULL,
            `app_version` VARCHAR(40) NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_device_token` (`device_token`),
            KEY `idx_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Migrace stávající tabulky: naučené APNs prostředí per token
        // (kabelové dev buildy = sandbox, TestFlight/App Store = production).
        $col = $pdo->query("SHOW COLUMNS FROM `push_tokens` LIKE 'apns_env'")->fetch();
        if (!$col) $pdo->exec("ALTER TABLE `push_tokens` ADD COLUMN `apns_env` VARCHAR(10) NULL AFTER `platform`");
        $done = true;
    } catch (Throwable $e) { /* ignore */ }
}

function apnsConfigured(): bool {
    return apnsCfg('apns_key_id', 'APNS_KEY_ID') !== ''
        && apnsCfg('apns_team_id', 'APNS_TEAM_ID') !== ''
        && apnsCfg('apns_bundle_id', 'APNS_BUNDLE_ID', 'cloud.applefix.crm') !== ''
        && trim(apnsKeyPem()) !== '';
}

/** Vytvoří (a ~50 min cachuje) podepsaný APNs JWT. */
function apnsJwt(): ?string {
    static $cached = null;
    static $cachedAt = 0;
    if ($cached !== null && (time() - $cachedAt) < 3000) return $cached;

    $key = apnsKeyPem();
    if ($key === '') return null;
    $pkey = openssl_pkey_get_private($key);
    if (!$pkey) return null;

    $b64 = fn($d) => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
    $header = $b64(json_encode(['alg' => 'ES256', 'kid' => apnsCfg('apns_key_id', 'APNS_KEY_ID')]));
    $claims = $b64(json_encode(['iss' => apnsCfg('apns_team_id', 'APNS_TEAM_ID'), 'iat' => time()]));
    $input  = $header . '.' . $claims;

    $der = '';
    if (!openssl_sign($input, $der, $pkey, OPENSSL_ALGO_SHA256)) return null;
    $raw = apnsDerToRaw($der);           // ES256 vyžaduje raw R||S (64 B), openssl vrací DER
    if ($raw === null) return null;

    $cached = $input . '.' . $b64($raw);
    $cachedAt = time();
    return $cached;
}

/** Převod DER ECDSA podpisu na raw 64B (R||S) pro ES256. */
function apnsDerToRaw(string $der): ?string {
    $o = 0;
    if (($der[$o] ?? '') !== "\x30") return null;      // SEQUENCE
    $o += 2;
    if (($der[$o] ?? '') !== "\x02") return null;      // INTEGER R
    $o += 1;
    $rLen = ord($der[$o]); $o += 1;
    $r = substr($der, $o, $rLen); $o += $rLen;
    if (($der[$o] ?? '') !== "\x02") return null;      // INTEGER S
    $o += 1;
    $sLen = ord($der[$o]); $o += 1;
    $s = substr($der, $o, $sLen);

    $r = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT);
    $s = str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);
    if (strlen($r) !== 32 || strlen($s) !== 32) return null;
    return $r . $s;
}

/** APNs host pro dané prostředí. */
function apnsHostFor(string $env): string {
    return $env === 'production' ? 'https://api.push.apple.com' : 'https://api.sandbox.push.apple.com';
}

/** Jeden HTTP/2 request na APNs. Vrací [http_code, reason] (reason z JSON těla, např. BadDeviceToken). */
function apnsCurlOne(string $env, string $token, string $payload, array $headers): array {
    $ch = curl_init(apnsHostFor($env) . "/3/device/$token");
    curl_setopt_array($ch, [
        CURLOPT_HTTP_VERSION  => CURL_HTTP_VERSION_2_0,
        CURLOPT_POST          => true,
        CURLOPT_POSTFIELDS    => $payload,
        CURLOPT_HTTPHEADER    => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT       => 10,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $reason = '';
    if (is_string($body) && $body !== '') {
        $j = json_decode($body, true);
        if (is_array($j) && isset($j['reason'])) $reason = (string)$j['reason'];
    }
    return [$code, $reason];
}

/**
 * Víc requestů na APNs NAJEDNOU (v4.7.2). Vstup: seznam [token, prostředí].
 * Vrací seznam [http_code, reason] ve stejném pořadí.
 *
 * PROČ: dřív se každý token posílal zvlášť přes nové spojení (TLS handshake
 * ~0,5 s) a jeden po druhém. Při 29 přihlášených zařízeních tak „Nová zakázka"
 * zdržela založení webové rezervace o ~14,5 s (změřeno 30. 11. 2026).
 * Teď jdou všechny requesty paralelně přes jedno HTTP/2 spojení na host
 * (multiplex), celé odeslání trvá zhruba jako jeden request.
 */
function apnsCurlMany(array $jobs, string $payload, array $headers, int $attempt = 1): array {
    $out = [];
    if (!$jobs) return $out;
    if (!function_exists('curl_multi_init')) {
        foreach ($jobs as [$tok, $env]) { $out[] = apnsCurlOne($env, $tok, $payload, $headers); }
        return $out;
    }
    $mh = curl_multi_init();
    if (defined('CURLMOPT_PIPELINING') && defined('CURLPIPE_MULTIPLEX')) {
        curl_multi_setopt($mh, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX);
    }
    $handles = [];
    foreach ($jobs as $i => [$tok, $env]) {
        $ch = curl_init(apnsHostFor($env) . '/3/device/' . $tok);
        $opts = [
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2_0,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
        ];
        // počkat na první spojení a sdílet ho (jinak by každý handle otevřel vlastní)
        if (defined('CURLOPT_PIPEWAIT')) { $opts[CURLOPT_PIPEWAIT] = true; }
        curl_setopt_array($ch, $opts);
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch;
    }
    $curlErr = [];   // spl_object_id(handle) => CURLE_* výsledek přenosu
    $collect = static function () use ($mh, &$curlErr) {
        while ($m = curl_multi_info_read($mh)) {
            if (($m['msg'] ?? 0) === CURLMSG_DONE) { $curlErr[spl_object_id($m['handle'])] = (int)$m['result']; }
        }
    };
    $deadline = microtime(true) + 12;
    do {
        $st = curl_multi_exec($mh, $running);
        $collect();
        if ($running && $st === CURLM_OK && curl_multi_select($mh, 0.5) === -1) { usleep(5000); }
    } while ($running && $st === CURLM_OK && microtime(true) < $deadline);
    $collect();

    $retry = [];
    foreach ($handles as $i => $ch) {
        $body = curl_multi_getcontent($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $reason = '';
        if (is_string($body) && $body !== '') {
            $j = json_decode($body, true);
            if (is_array($j) && isset($j['reason'])) $reason = (string)$j['reason'];
        }
        $err = $curlErr[spl_object_id($ch)] ?? -1;
        if ($code === 0) {
            $reason = 'curl ' . $err;
            // APNs občas zavře sdílené spojení dřív, než se request odeslal
            // („Failed sending data to the peer", odmítnutý stream) → bezpečné zopakovat.
            // Při vypršení času (28) neopakovat: Apple mohl push už doručit.
            if ($err !== CURLE_OPERATION_TIMEOUTED) { $retry[] = $i; }
        }
        $out[$i] = [$code, $reason];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);

    if ($retry && $attempt < 3) {
        $again = apnsCurlMany(array_map(static fn($i) => $jobs[$i], $retry), $payload, $headers, $attempt + 1);
        foreach ($retry as $k => $i) { $out[$i] = $again[$k] ?? $out[$i]; }
    } elseif ($retry) {
        // poslední pokus po jednom (vlastní spojení) — jako před v4.7.2
        foreach ($retry as $i) { $out[$i] = apnsCurlOne($jobs[$i][1], $jobs[$i][0], $payload, $headers); }
    }
    return $out;
}

/**
 * Nízkoúrovňové odeslání na dané tokeny. Vrací [token => http_code].
 *
 * Prostředí per token: kabelové dev buildy mají sandbox tokeny, TestFlight/App
 * Store buildy produkční. Server zkusí naučené prostředí tokenu (sloupec
 * apns_env), při BadDeviceToken zkusí druhé a výsledek si k tokenu uloží —
 * flotila s mixem buildů tak funguje bez ručního přepínání APNS_ENV.
 */
function apnsSend(array $tokens, array $aps, array $custom = [], ?string $collapseId = null): array {
    if (!apnsConfigured()) return [];
    $jwt = apnsJwt();
    if (!$jwt) return [];

    $bundle = apnsCfg('apns_bundle_id', 'APNS_BUNDLE_ID', 'cloud.applefix.crm');
    $defaultEnv = apnsCfg('apns_env', 'APNS_ENV', 'sandbox') === 'production' ? 'production' : 'sandbox';
    $payload = json_encode(array_merge(['aps' => $aps], $custom));
    $tokens = array_values(array_unique($tokens));

    global $pdo;
    $db = ($pdo instanceof PDO) ? $pdo : null;

    // Naučená prostředí tokenů jedním dotazem.
    $envMap = [];
    if ($db && $tokens) {
        try {
            $ph = implode(',', array_fill(0, count($tokens), '?'));
            $stmt = $db->prepare("SELECT device_token, apns_env FROM push_tokens WHERE device_token IN ($ph)");
            $stmt->execute($tokens);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (in_array($r['apns_env'], ['production', 'sandbox'], true)) $envMap[$r['device_token']] = $r['apns_env'];
            }
        } catch (Throwable $e) { /* ignore */ }
    }

    $headers = [
        'authorization: bearer ' . $jwt,
        'apns-topic: ' . $bundle,
        'apns-push-type: alert',
        'content-type: application/json',
    ];
    if ($collapseId) $headers[] = 'apns-collapse-id: ' . substr($collapseId, 0, 64);

    // 1. kolo: všechny tokeny naráz v jejich (naučeném) prostředí
    $jobs = [];
    foreach ($tokens as $tok) {
        $tok = (string)$tok;
        $jobs[] = [$tok, $envMap[$tok] ?? $defaultEnv];
    }
    $first = apnsCurlMany($jobs, $payload, $headers);

    // 2. kolo: tokeny s BadDeviceToken naráz zkusit v druhém prostředí
    $retryJobs = [];
    foreach ($jobs as $i => [$tok, $env]) {
        [$c, $r] = $first[$i] ?? [0, ''];
        if ($c === 400 && $r === 'BadDeviceToken') {
            $retryJobs[] = [$tok, $env === 'production' ? 'sandbox' : 'production'];
        }
    }
    $second = [];
    foreach (apnsCurlMany($retryJobs, $payload, $headers) as $i => $res) { $second[$retryJobs[$i][0]] = $res; }

    $results = [];
    $invalid = [];
    foreach ($jobs as $i => [$tok, $primary]) {
        [$code, $reason] = $first[$i] ?? [0, ''];

        // Token patří do druhého prostředí? Výsledek z 2. kola, nauč se ho.
        if ($code === 400 && $reason === 'BadDeviceToken' && isset($second[$tok])) {
            $other = $primary === 'production' ? 'sandbox' : 'production';
            [$code2, $reason2] = $second[$tok];
            if ($code2 === 200 || $code2 === 410 || $reason2 !== 'BadDeviceToken') {
                $code = $code2;
                $reason = $reason2;
                if ($code2 === 200 && $db) {
                    try {
                        $db->prepare("UPDATE push_tokens SET apns_env = ? WHERE device_token = ?")
                           ->execute([$other, $tok]);
                    } catch (Throwable $e) { /* ignore */ }
                }
            }
        } elseif ($code === 200 && $db && !isset($envMap[$tok])) {
            // První úspěch bez naučeného prostředí → zapamatuj primární.
            try {
                $db->prepare("UPDATE push_tokens SET apns_env = ? WHERE device_token = ?")
                   ->execute([$primary, $tok]);
            } catch (Throwable $e) { /* ignore */ }
        }

        $results[$tok] = $code;
        // Smaž jen skutečně mrtvé tokeny: odregistrované (410), nebo neplatné v obou prostředích.
        if ($code === 410 || ($code === 400 && $reason === 'BadDeviceToken')) $invalid[] = $tok;
    }

    if ($invalid && $db) {
        try {
            $ph = implode(',', array_fill(0, count($invalid), '?'));
            $db->prepare("DELETE FROM push_tokens WHERE device_token IN ($ph)")->execute($invalid);
        } catch (Throwable $e) { /* ignore */ }
    }
    return $results;
}

/** Sestaví aps payload a odešle na tokeny. */
function pushToTokens(array $tokens, string $title, string $body, array $opts = []): void {
    if (!$tokens) return;
    $aps = [
        'alert' => ['title' => $title, 'body' => $body],
        'sound' => $opts['sound'] ?? 'default',
    ];
    if (isset($opts['badge']))     $aps['badge'] = (int)$opts['badge'];
    if (!empty($opts['thread']))   $aps['thread-id'] = (string)$opts['thread'];
    // iOS 15+: 'time-sensitive' projde i přes režim Soustředění (appka má oprávnění
    // com.apple.developer.usernotifications.time-sensitive; bez něj iOS doručí jako 'active')
    if (!empty($opts['interruption']) && in_array($opts['interruption'], ['passive', 'active', 'time-sensitive'], true)) {
        $aps['interruption-level'] = (string)$opts['interruption'];
    }
    if (isset($opts['relevance'])) $aps['relevance-score'] = max(0.0, min(1.0, (float)$opts['relevance']));
    $data = $opts['data'] ?? [];
    $collapse = $opts['collapse'] ?? null;
    apnsDefer(static function () use ($tokens, $aps, $data, $collapse) {
        apnsSend($tokens, $aps, $data, $collapse);
    });
}

/**
 * Odeslání pushů AŽ PO ODPOVĚDI (v4.7.2). Pod PHP-FPM se úloha zařadí do fronty
 * a pošle se při ukončení skriptu po fastcgi_finish_request() — klient (web
 * s rezervací, appka, prohlížeč) dostane odpověď hned a na Apple nečeká.
 * Mimo FPM (CLI skripty, cron) se pošle hned, jako dřív.
 * Volání bez argumentu = spuštění fronty (registruje se jako shutdown funkce).
 */
function apnsDefer(?callable $job = null): void {
    static $jobs = [];
    static $registered = false;
    if ($job === null) {
        if (!$jobs) return;
        $run = $jobs;
        $jobs = [];
        if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
        ignore_user_abort(true);
        @set_time_limit(60);
        foreach ($run as $j) {
            try { $j(); } catch (Throwable $e) { error_log('apnsDefer: ' . $e->getMessage()); }
        }
        return;
    }
    if (PHP_SAPI !== 'fpm-fcgi' || !function_exists('fastcgi_finish_request')) {
        try { $job(); } catch (Throwable $e) { error_log('apnsDefer: ' . $e->getMessage()); }
        return;
    }
    $jobs[] = $job;
    if (!$registered) {
        $registered = true;
        register_shutdown_function('apnsDefer');
    }
}

/** Je technik účet pro recenzenty Applu (App Review)? Ten nesmí dostávat data zákazníků. */
function pushIsReviewAccount(?string $username, ?string $name): bool {
    return strtolower(trim((string)$username)) === 'apple.review'
        || (bool)preg_match('/apple\s*review/iu', (string)$name);
}

/** Klíče pracovníků, kterým se smí posílat push: aktivní technici („tech:N“) a administrátoři
 *  („user:N“). Bez $includeReview vynechá účet App Review. null = nepodařilo se zjistit. */
function pushAllowedStaffKeys(PDO $pdo, bool $includeReview): ?array {
    try {
        $keys = [];
        foreach ($pdo->query("SELECT id, username, name FROM technicians WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC) as $t) {
            if (!$includeReview && pushIsReviewAccount($t['username'] ?? '', $t['name'] ?? '')) continue;
            $keys['tech:' . (int)$t['id']] = true;
        }
        foreach ($pdo->query("SELECT id FROM users")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $keys['user:' . (int)$id] = true;
        }
        return $keys;
    } catch (Throwable $e) {
        error_log('pushAllowedStaffKeys: ' . $e->getMessage());
        return null;
    }
}

/** Úklid adres zařízení, aby se nehromadily (jednou za běh skriptu, je to pár řádků tabulky):
 *  - adresy bez pracovníka a adresy smazaných pracovníků,
 *  - staré adresy (od reinstalace / jiného buildu), když má pracovník novější adresu
 *    a ta stará se 60 dní neozvala. Jedinou adresu pracovníka nemaže nikdy podle stáří:
 *    appka se ohlašuje jen při spuštění, takže i živá adresa může být týdny „stará“.
 *  Co se smaže omylem, appka při dalším spuštění zaregistruje znovu. */
function pushPruneTokens(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("DELETE FROM push_tokens WHERE staff_key IS NULL OR staff_key = ''
            OR (staff_key LIKE 'tech:%' AND NOT EXISTS (SELECT 1 FROM technicians t WHERE CONCAT('tech:', t.id) = push_tokens.staff_key))
            OR (staff_key LIKE 'user:%' AND NOT EXISTS (SELECT 1 FROM users u WHERE CONCAT('user:', u.id) = push_tokens.staff_key))");
        $pdo->exec("DELETE p FROM push_tokens p
            JOIN (SELECT staff_key, MAX(updated_at) AS posl FROM push_tokens GROUP BY staff_key) n ON n.staff_key = p.staff_key
            WHERE p.updated_at < n.posl AND p.updated_at < NOW() - INTERVAL 60 DAY");
    } catch (Throwable $e) { error_log('pushPruneTokens: ' . $e->getMessage()); }
}

/** Smaže adresy zařízení pracovníka (při jeho smazání). $staffKey = „tech:N“ / „user:N“. */
function pushForgetStaff(PDO $pdo, string $staffKey): void {
    if (trim($staffKey) === '') return;
    try { $pdo->prepare("DELETE FROM push_tokens WHERE staff_key = ?")->execute([$staffKey]); }
    catch (Throwable $e) { /* tabulka nemusí existovat */ }
}

/** Push konkrétnímu PRACOVNÍKOVI podle jeho klíče z crmStaffKey() („tech:15" / „user:3").
 *
 *  PROČ NE user_id: technik má v session user_id ve tvaru „t15", takže (int) z něj
 *  udělá 0 — tokeny všech techniků skončily ve společné přihrádce 0 a notifikace
 *  chodily komukoli, jen ne jim. Tokeny se proto ukládají pod staff_key
 *  (api/register_push_token.php) a cílí se výhradně podle něj. */
function pushToStaff(PDO $pdo, string $staffKey, string $title, string $body, array $opts = []): void {
    if (!apnsConfigured() || trim($staffKey) === '') return;
    ensurePushTokensTable($pdo);
    pushPruneTokens($pdo);
    $allowed = pushAllowedStaffKeys($pdo, true);
    if ($allowed !== null && !isset($allowed[$staffKey])) return;   // smazaný / neaktivní pracovník
    try {
        $stmt = $pdo->prepare("SELECT device_token FROM push_tokens WHERE staff_key = ? AND platform = 'ios'");
        $stmt->execute([$staffKey]);
        $tokens = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { return; }   // sloupec ještě neexistuje → radši neposlat nic než všem
    pushToTokens($tokens, $title, $body, $opts);
}

/** Push technikovi podle jeho id v tabulce technicians. */
function pushToTechnician(PDO $pdo, int $techId, string $title, string $body, array $opts = []): void {
    if ($techId > 0) { pushToStaff($pdo, 'tech:' . $techId, $title, $body, $opts); }
}

/** Push všem přihlášeným zařízením; $excludeStaffKeys = klíče z crmStaffKey()
 *  (typicky ten, kdo akci právě udělal — ať si nepípne vlastní zakázka). */
function pushToAll(PDO $pdo, string $title, string $body, array $opts = [], array $excludeStaffKeys = []): void {
    if (!apnsConfigured()) return;
    ensurePushTokensTable($pdo);
    pushPruneTokens($pdo);
    try {
        $rows = $pdo->query("SELECT device_token, staff_key FROM push_tokens WHERE platform = 'ios'")
                    ->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return; }
    $exclude = array_values(array_filter(array_map('strval', $excludeStaffKeys), static fn($v) => $v !== ''));
    // Jen aktivní zaměstnanci a nikdy účet pro recenzenty Applu: hromadné notifikace nesou
    // jména zákazníků. Když se seznam nedá zjistit, radši se nepošle nic než všem.
    $allowed = pushAllowedStaffKeys($pdo, false);
    if ($allowed === null) return;
    $tokens = [];
    foreach ($rows as $r) {
        $k = (string)($r['staff_key'] ?? '');
        if (isset($allowed[$k]) && !in_array($k, $exclude, true)) { $tokens[] = $r['device_token']; }
    }
    pushToTokens($tokens, $title, $body, $opts);
}

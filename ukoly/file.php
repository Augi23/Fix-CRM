<?php
/** Výdej přílohy úkolu (v4.9.8). Soubory leží v secure/chat/ukoly — napřímo je server
 *  nepustí (Caddy 403), takže jediná cesta vede tudy: přihlášený zaměstnanec, který
 *  úkol smí vidět (afxTaskCanSee), a cesta ověřená crmChatResolveFilePath.
 *  ?dl=1 vynutí stažení; jinak se PDF a obrázky ukážou rovnou v prohlížeči. */
ob_start();
require_once '../includes/config.php';
require_once '../includes/functions.php';
require_once __DIR__ . '/lib.php';
if (ob_get_length()) { ob_clean(); }

if (afxTaskMe() === '' || (empty($_SESSION['user_id']) && empty($_SESSION['tech_id']))) {
    http_response_code(403); exit('Forbidden');
}
$found = afxTaskFileForDownload(max(0, (int)($_GET['id'] ?? 0)));
if ($found === null) { http_response_code(404); exit('Not found'); }
[$abs, $name, $mime] = $found;

$mime = strtolower($mime);
if (!isset(crmChatAllowedTypes()[$mime])) { $mime = 'application/octet-stream'; }
$inline = empty($_GET['dl']) && (crmChatIsImageMime($mime) || $mime === 'application/pdf');
$fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'soubor';

header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . (int)filesize($abs));
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
    . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name));
readfile($abs);
exit;

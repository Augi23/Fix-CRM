<?php
/* Faktura jako PDF (v4.8.0) — tlačítko „Stáhnout PDF" v náhledu faktury.
   GET id, [lang], [dl=1 → stáhnout, jinak otevřít v prohlížeči].
   Oprávnění jako náhled faktury (print_invoice.php): přihlášený zaměstnanec
   a doklad jeho provozovny. */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/invoice_pdf.php';

function ipdf_fail(string $msg, int $code = 400): void {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

if (empty($_SESSION['user_id'])) { ipdf_fail(__('unauthorized'), 401); }
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { ipdf_fail(__('missing_id')); }

if (function_exists('afxEnsureInvoiceBranch')) { afxEnsureInvoiceBranch(); }
$loaded = crmInvoiceLoadForDoc($id);
if (!$loaded) { ipdf_fail(__('print_not_found'), 404); }
if (function_exists('crmCanSeeInvoiceBranch') && !crmCanSeeInvoiceBranch($loaded['invoice']['branch_id'] ?? null)) {
    ipdf_fail(__('unauthorized'), 403);
}

$lang = isset($_GET['lang']) ? crmCustomerDocLang((string)$_GET['lang']) : null;
[$ok, $data, $filename] = crmInvoicePdfRender($id, $lang);
if (!$ok) { ipdf_fail($data, 500); }

header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($data));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . (!empty($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $filename . '"');
echo $data;

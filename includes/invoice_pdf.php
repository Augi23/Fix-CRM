<?php
/**
 * FAKTURA JAKO PDF (v4.8.0) — stejná šablona jako tisk (print_invoice.php),
 * jen vykreslená na serveru knihovnou Dompdf do PDF. Používá ji:
 *   - crmSendInvoiceEmail()  → faktura odchází klientovi jako příloha PDF,
 *   - api/invoice_pdf.php    → tlačítko „Stáhnout PDF" u faktury.
 *
 * Knihovny jsou přibalené v includes/pdflib (Dompdf 3.1 + chillerlan/php-qrcode 5),
 * takže na serveru není potřeba composer ani nic instalovat — stačí aktualizace CRM.
 * Dompdf potřebuje rozšíření dom + mbstring (CRM je už používá) a pro QR obrázky gd.
 */

/** Je PDF k dispozici (knihovna + rozšíření)? Bez ní se faktura posílá postaru (HTML v těle mailu). */
function crmInvoicePdfAvailable(): bool {
    static $ok = null;
    if ($ok !== null) { return $ok; }
    $ok = extension_loaded('dom') && extension_loaded('mbstring')
        && is_file(__DIR__ . '/pdflib/autoload.php');
    if ($ok) { require_once __DIR__ . '/pdflib/autoload.php'; }
    return $ok;
}

/** QR kód (SPAYD) jako SVG data-URI — pro PDF, kde se JavaScript nespouští. '' = nejde. */
function crmQrSvgDataUri(string $data): string {
    if ($data === '' || !crmInvoicePdfAvailable()) { return ''; }
    try {
        $opts = new \chillerlan\QRCode\QROptions([
            'outputType'   => \chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
            'eccLevel'     => \chillerlan\QRCode\Common\EccLevel::M,
            'addQuietzone' => true,
            'quietzoneSize'=> 2,
            'outputBase64' => true,
            'svgUseFillAttributes' => true,
            'drawLightModules' => false,
            'connectPaths' => true,
        ]);
        return (string)(new \chillerlan\QRCode\QRCode($opts))->render($data);
    } catch (Throwable $e) {
        error_log('crmQrSvgDataUri: ' . $e->getMessage());
        return '';
    }
}

/** Načte fakturu se vším, co potřebuje šablona. null = neexistuje. */
function crmInvoiceLoadForDoc(int $invoiceId): ?array {
    global $pdo;
    $st = $pdo->prepare("SELECT i.*, c.first_name, c.last_name, c.phone, c.address, c.company, c.ico, c.dic, c.email AS cust_email,
                                c.preferred_language,
                                o.device_brand, o.device_model, o.serial_number
                         FROM invoices i
                         LEFT JOIN customers c ON i.customer_id = c.id
                         LEFT JOIN orders o ON i.order_id = o.id
                         WHERE i.id = ? LIMIT 1");
    $st->execute([$invoiceId]);
    $invoice = $st->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) { return null; }
    $it = $pdo->prepare("SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id ASC");
    $it->execute([$invoiceId]);
    return ['invoice' => $invoice, 'items' => $it->fetchAll(PDO::FETCH_ASSOC)];
}

/** Název souboru přílohy: Faktura_2026001.pdf / Dobropis_D2026001.pdf (bez diakritiky a mezer). */
function crmInvoicePdfFilename(array $invoice): string {
    $isCredit = (string)($invoice['invoice_type'] ?? 'invoice') === 'credit_note';
    $num = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)($invoice['invoice_number'] ?? ''));
    return ($isCredit ? 'Dobropis_' : 'Faktura_') . trim($num, '-') . '.pdf';
}

/**
 * Tělo e-mailu k faktuře v PDF příloze: krátký průvodní dopis v jazyce klienta
 * (cs / en), shrnutí částky a splatnosti, blok „Platba převodem" s QR (už hotové HTML)
 * a u upomínky upozornění nahoře.
 */
function crmInvoiceCoverEmailHtml(array $invoice, string $lang, string $supplierName, string $payBlock = '', string $notice = ''): string {
    $en = $lang === 'en';
    $isCredit = (string)($invoice['invoice_type'] ?? 'invoice') === 'credit_note';
    $num = (string)$invoice['invoice_number'];
    $paid = (string)$invoice['status'] === 'paid';
    $total = formatMoney((float)$invoice['total_amount']);
    $due = !empty($invoice['date_due']) ? date('d.m.Y', strtotime((string)$invoice['date_due'])) : '';
    $method = (string)($invoice['payment_method'] ?? '');

    if ($en) {
        $hello = 'Hello,';
        $lead = $isCredit
            ? 'please find attached credit note <strong>' . e($num) . '</strong> (PDF).'
            : 'please find attached invoice <strong>' . e($num) . '</strong> (PDF).';
        $rows = [($isCredit ? 'Amount to be refunded' : 'Amount') => $total];
        if (!$isCredit && !$paid && $due !== '' && !in_array($method, ['cash', 'card'], true)) { $rows['Due date'] = $due; }
        if (!$isCredit && $paid) { $rows['Status'] = 'Paid — thank you'; }
        $thanks = 'Thank you,';
    } else {
        $hello = 'Dobrý den,';
        $lead = $isCredit
            ? 'v příloze vám zasíláme dobropis č. <strong>' . e($num) . '</strong> ve formátu PDF.'
            : 'v příloze vám zasíláme fakturu č. <strong>' . e($num) . '</strong> ve formátu PDF.';
        $rows = [($isCredit ? 'Částka k vrácení' : 'Částka') => $total];
        if (!$isCredit && !$paid && $due !== '' && !in_array($method, ['cash', 'card'], true)) { $rows['Splatnost'] = $due; }
        if (!$isCredit && $paid) { $rows['Stav'] = 'Uhrazeno — děkujeme'; }
        $thanks = 'Děkujeme,';
    }
    // upomínka má vlastní oslovení v upozornění nahoře — podruhé „Dobrý den" ne
    if ($notice !== '') {
        $hello = '';
        $lead = $en
            ? 'The invoice <strong>' . e($num) . '</strong> is attached again (PDF).'
            : 'Fakturu č. <strong>' . e($num) . '</strong> vám pro jistotu posíláme znovu v příloze (PDF).';
    }

    $rowsHtml = '';
    foreach ($rows as $k => $v) {
        // „Částka: 3 480 Kč" — dvojtečka a mezera, ať i textová verze mailu (crmHtmlToPlainText) dává smysl
        $rowsHtml .= '<tr><td style="padding:4px 18px 4px 0;color:#6e6e73;font-size:14px;">' . e($k) . ': </td>'
            . '<td style="padding:4px 0;font-size:14px;font-weight:700;color:#1d1d1f;">' . e($v) . '</td></tr>';
    }
    $font = 'font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Arial,sans-serif;';
    // bez <title>: textová verze mailu by ho slepila s pozdravem
    return '<!DOCTYPE html><html lang="' . ($en ? 'en' : 'cs') . '"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        . '<body style="margin:0;padding:24px 12px;background:#f5f5f7;' . $font . '">'
        . $notice
        . '<div style="max-width:840px;margin:0 auto;background:#fff;border:1px solid #e8ebf0;border-radius:14px;padding:22px 24px;' . $font . 'color:#1d1d1f;">'
        . '<div style="font-size:15px;line-height:1.6;">' . ($hello !== '' ? $hello . '<br>' : '') . $lead . '</div>'
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-top:14px;">' . $rowsHtml . '</table>'
        . '<div style="font-size:14px;line-height:1.6;padding-top:16px;">' . $thanks . '<br><strong>' . e($supplierName) . '</strong></div>'
        . '</div>'
        . $payBlock
        . '</body></html>';
}

/**
 * Vykreslí fakturu do PDF.
 * @param string|null $lang  jazyk dokladu (null = jazyk klienta)
 * @return array{0:bool,1:string,2:string}  [ok, PDF bajty | chybová hláška, název souboru]
 */
function crmInvoicePdfRender(int $invoiceId, ?string $lang = null): array {
    global $pdo, $target_lang;
    if (!crmInvoicePdfAvailable()) { return [false, 'PDF knihovna není k dispozici.', '']; }
    $loaded = crmInvoiceLoadForDoc($invoiceId);
    if (!$loaded) { return [false, 'Faktura nenalezena.', '']; }
    $invoice = $loaded['invoice'];
    $items = $loaded['items'];
    $is_vat_payer = $invoice['is_vat_payer'];

    $prevLang = $target_lang ?? null;
    $target_lang = $lang ?: crmCustomerDocLang((string)($invoice['preferred_language'] ?? 'cs'));

    // Šablona v PDF režimu: bez tlačítek, QR jako obrázek, tabulkové rozložení (Dompdf neumí flex).
    if (!defined('INVOICE_DOC_EMBED')) { define('INVOICE_DOC_EMBED', true); }
    $GLOBALS['__afxInvoicePdf'] = true;
    try {
        ob_start();
        include __DIR__ . '/../print_invoice.php';
        $html = (string)ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        $GLOBALS['__afxInvoicePdf'] = false;
        $target_lang = $prevLang;
        return [false, 'Šablonu faktury nešlo vykreslit: ' . $e->getMessage(), ''];
    }
    $GLOBALS['__afxInvoicePdf'] = false;
    $target_lang = $prevLang;

    try {
        $tmp = rtrim(sys_get_temp_dir(), '/') . '/afx_dompdf';
        if (!is_dir($tmp)) { @mkdir($tmp, 0700, true); }
        $options = new \Dompdf\Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('defaultMediaType', 'print');
        $options->set('isRemoteEnabled', false);      // nic se nestahuje z internetu
        $options->set('isPhpEnabled', false);
        $options->set('isFontSubsettingEnabled', true); // menší soubor
        $options->set('tempDir', $tmp);
        $options->set('fontCache', $tmp);
        $options->set('chroot', [realpath(__DIR__ . '/..')]);
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $title = ((string)($invoice['invoice_type'] ?? 'invoice') === 'credit_note' ? 'Dobropis ' : 'Faktura ')
            . (string)$invoice['invoice_number'];
        $dompdf->addInfo('Title', $title);
        $dompdf->addInfo('Creator', 'AppleFix CRM');
        $pdf = (string)$dompdf->output();
    } catch (Throwable $e) {
        error_log('crmInvoicePdfRender #' . $invoiceId . ': ' . $e->getMessage());
        return [false, 'PDF se nepodařilo vytvořit: ' . $e->getMessage(), ''];
    }
    if (strncmp($pdf, '%PDF', 4) !== 0) { return [false, 'PDF se nepodařilo vytvořit.', '']; }
    return [true, $pdf, crmInvoicePdfFilename($invoice)];
}

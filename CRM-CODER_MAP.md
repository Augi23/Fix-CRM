# CRM-CODER_MAP.md

Rychlá orientace v projektu `repair-crm` pro efektivní zásahy.

## 1) Architektura

- Stack: **PHP 8.x + MySQL/MariaDB**, server-rendered stránky, bez frameworku.
- UI: Bootstrap + jQuery + vlastní JS/CSS (`assets/js/main.js`, `assets/css/style.css`).
- Lokalizace: `includes/lang.php` + override `includes/lang_custom.php`, helper `__()`.
- Auth/session/DB/CSRF: `includes/config.php`.
- Sdílená business logika: `includes/functions.php`.

## 2) Klíčové vstupní body

- Dashboard: `index.php`
- Zakázky (list): `orders.php`
- Detail zakázky: `view_order.php`
- Zákazníci: `customers.php`
- Sklad: `inventory.php`
- Nákup/procurement: `procurement.php`
- Reporty: `reports.php`
- Nastavení: `settings.php`
- Login: `login.php`

Klientský portál (odděleně): `klient/*` (zejména `klient/dashboard.php`).

## 3) API endpointy podle domén

### Zakázky
- `api/add_order.php`
- `api/get_order_details.php`
- `api/update_order_full.php`
- `api/update_order_status.php`
- `api/search_orders.php`
- `api/upload_media.php`, `api/delete_media.php`

### Položky zakázky / díly
- `api/add_order_item.php`
- `api/update_order_item.php`
- `api/delete_order_item.php`

### Zákazníci
- `api/add_customer.php`
- `api/delete_customer.php`
- `api/search_customers.php`

### Sklad / procurement
- `api/add_inventory.php`
- `api/delete_inventory.php`
- `api/procurement_request.php`
- `api/search_catalog_items.php`

### Faktury
- `api/create_invoice.php`
- `api/get_invoice_data.php`
- `api/pos_invoice_after.php`
- `api/invoice_email.php`
- (ruční faktury, editace, dobropis: `accounting_actions.php` → `models/InvoiceManager.php`)

### Řazení seznamů (v4.6.0)
- `assets/js/table-sort.js` — klik na záhlaví: server režim (`data-sort-url="1"`, `?sort=&dir=`) pro stránkované seznamy, jinak řazení v prohlížeči (localStorage); vypnutí `data-nosort`
- `includes/functions.php`: `crmListSort($allowed, $defaultSql)`, `crmSortTableAttrs()`, `crmSortTh()`, `crmSortQueryParams()` — bílý seznam klíčů → SQL, nikdy nic z URL napřímo do ORDER BY

### Pokladna (kasa)
- `api/pos_checkout.php` — dokončení prodeje (jediné místo vzniku `pos_sales`); od 4.2.0 hned po commitu
  `afxReceiptAutoPrint()` → účtenka do tiskové fronty pobočky obsluhy, odpověď nese `receipt` (mode queue|client, job_id)
- `api/print_receipt_server.php` — bajty účtenky / fronta (`enqueue`) / `job_status` / `mark_printed` / `skip` (prodej bez účtenky → audit)
- `api/print_poll.php` — poller agenta na pokladním Macu (token pobočky); převzatá úloha = `pos_sales.receipt_printed_at`
- `api/pos_cash_move.php` — vklad/výběr, počáteční zůstatek, storno dokladu, `action=transfer` (přesun mezi pokladnami, jen vedení — `crmCanTransferCash()`)
- `includes/receipt58.php` (`afxReceiptDataForSale`, `afxEnsurePosReceiptColumns`), `includes/receipt_escpos.php` (`afxReceiptBytesForSale`, `afxReceiptAutoPrint`), `includes/cash_book.php`
- `api/staff_advance.php` + `includes/staff_advances.php` — zálohy na výplaty zaměstnancům (pay / settle / storno / list; tabulka `staff_advances`, pohyb `zaloha`, VPD); přehled v `reports.php` (staff_stats, individual_stats), sestava `zalohy_zamestnanci` v `ucetni_sestavy.php`
- Sklad produktů (`products.php`): naskladňovací formulář má tři režimy — `product` / `accessory` / `component` (JS `MODE`, přepínač `#pcModeSwitch`). Kolonky PC komponent řídí definice v `includes/product_catalog.php` (`afxProductComponentTypes()` → `fields`), skladbu názvu `afxProductAssembleComponent()`; ukládá `api/product_create.php` (`catalog_mode`, `comp[klíč]`, sloupec `products.catalog_kind`). Záložka Komponenty = `?cat=komponenty`.
- Detail produktu (klik na název): `api/product_detail.php` (GET detail, POST `action=pcr_check`) + modal `#prodPreviewModal` v `products.php`; historie kontrol PČR v tabulce `product_pcr_checks` (`includes/pcr.php`: `afxPcrLogCheck`, `afxPcrHistory`).
- Výdej zakázky vyžaduje podpis `vydej` (`crmOrderPickupSignatureRequired`, `crmOrderHasSignature`) — hlídá `update_order_status.php` i `update_order_full.php`

### Integrace
- Telegram bot: odstraněn 16.10.2026 (v3.93.2)
- IMEI check: `api/check_imei.php`
- Aktualizace přes git: `api/check_updates.php`, `api/run_update.php`

## 4) Permission model (důležité pro každou úpravu)

- `hasPermission()` a `getCurrentStaffRole()` jsou v `includes/functions.php`.
- Admin má vše.
- Technician/manager mají granular permissions (`tech_permissions`).
- Většina stránek používá guard v `includes/header.php`.
- API endpointy mají vlastní guardy, je nutné je při změnách zachovat.

## 5) DB a migrace

- Základ schématu: `migrations/001_bootstrap.sql`
- Dodatečné změny: `migrations/00x_*.sql`
- Runner: `run_migrations.php`
- Runtime schema helpers (fallback): např. `ensureProcurementSchema()`, `ensureOrderWorkTrackingSchema()`.

## 6) Jak dělat změny bezpečně

1. Najít page + API + helpery + překlady pro daný use-case.
2. Držet CSRF (`validateCsrfToken`, `csrfField`) a permission guard.
3. Zachovat lokalizace (`__('key')`) nebo doplnit klíče do `lang_custom.php`/`lang.php`.
4. Po změně lint: `php -l` nad dotčenými soubory.
5. Ověřit flow na `https://admin.applefix.cloud`.

## 7) Kde co typicky upravit

- Nové pole v zakázce: `migrations/*` + `orders.php` + `view_order.php` + `api/add_order.php` + `api/update_order_full.php`
- Nové oprávnění: `includes/functions.php` (`getAvailablePermissions`, implicit perms) + UI v `settings.php`
- Změna status flow: `view_order.php` (next status map), `api/update_order_full.php`, helpery status labelů v `includes/functions.php`
- Úprava notifikací: `includes/functions.php` (crmNotifyOrderLifecycleEvent — e-maily, popupy; push v includes/push.php)
- Chytrá upozornění (rozpis směn, pokladna, lhůty, sklad…): `upozorneni/lib.php` (pravidla `afxNotifyRules()`, doručení `afxNotifyDeliver()`, plánovač `afxNotifyRun()`), UI `upozorneni.php`, akce `upozorneni/api.php`, tik `upozorneni/cron.php` (CLI) a `upozorneni/tick.php?key=` (externí cron). Nové pravidlo = položka v `afxNotifyRules()` + funkce `afxNotifyRule…()` + řádek v `afxNotifyRun()`. Test: `php scripts/upozorneni_test.php`. Zvuky (`afx_shift|info|warn|urgent|done|cash`) generuje `scripts/generate_notify_sounds.py` → web `assets/sounds/notify/*.m4a`, iOS appka `*.caf` v bundlu, Android `res/raw/*.ogg`. Android appka si bere `api/notify_poll.php?app=android&smart_since=<id>` (položky + plán připomínek).

## 8) Aktuální provozní poznámky

- Projekt je live dostupný z této složky na: `https://admin.applefix.cloud`
- Pracujeme přímo v tomto adresáři bez čekání na commit.
- Pokud bude úkol velký, lze rozdělit na subagenty, ale finální kontrola a integrace zůstává v hlavním vlákně.

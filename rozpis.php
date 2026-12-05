<?php
/**
 * ROZPIS SLUŽEB NA PRODEJNĚ — přehled tří týdnů (aktuální + dva dopředu), do kterého se zaměstnanci
 * zapisují sami (dva týdny dopředu, uzávěrka týdne v sobotu před ním).
 * Pravidla a oprávnění drží rozpis/lib.php.
 */
require_once 'includes/config.php';
require_once 'includes/functions.php';
require_once 'rozpis/lib.php';
$afxPageTitle = 'Rozpis služeb';
require_once 'includes/header.php';

afxShiftEnsureSchema();

$branches = afxShiftVisibleBranches();
if (!$branches) {
    echo '<div class="container py-5"><div class="glass-panel border-secondary p-4 text-center">'
       . '<i class="fas fa-store-slash fa-2x text-white-50 mb-3 d-block"></i>'
       . 'Tvůj účet nemá přidělenou pobočku, takže rozpis není co ukázat. Ozvi se vedení.'
       . '</div></div>';
    require_once 'includes/footer.php';
    return;
}

// vybraná pobočka — z URL jen když na ni přihlášený vidí, jinak ta první jeho
$branchId = (int)($_GET['b'] ?? 0);
if (!$branchId || !afxShiftCanSeeBranch($branchId)) { $branchId = (int)$branches[0]['id']; }

// Bez výběru začíná rozpis AKTUÁLNÍM týdnem (v4.9.4, přání majitele): zapisovat se do něj
// už nedá, ale musí být vidět, kdo má dnes a tento týden službu. Za ním dva další týdny,
// na které se zapisuje. Šipky posouvají o týden, tlačítko „Tento týden“ vrací sem.
$monday   = afxShiftMonday((string)($_GET['t'] ?? date('Y-m-d')));
$weeks    = [];
for ($w = 0; $w < 3; $w++) {
    $weeks[] = afxShiftWeekDays((new DateTimeImmutable($monday))->modify('+' . (7 * $w) . ' day')->format('Y-m-d'));
}
$lastDay  = $weeks[count($weeks) - 1][6];
$entries  = afxShiftEntries($branchId, $weeks[0][0], $lastDay);
$staff    = afxShiftStaff($branchId);
$hours    = afxShiftOpeningHours($branchId);
$meTech   = afxShiftCurrentTechId();
$canOther = afxShiftCanEditOthers();
$today    = date('Y-m-d');

$prev = (new DateTimeImmutable($monday))->modify('-7 day')->format('Y-m-d');
$next = (new DateTimeImmutable($monday))->modify('+7 day')->format('Y-m-d');
$link = static fn(array $q): string => 'rozpis.php?' . http_build_query($q);

$dayNames  = ['Pondělí', 'Úterý', 'Středa', 'Čtvrtek', 'Pátek', 'Sobota', 'Neděle'];
$dayShort  = ['Po', 'Út', 'St', 'Čt', 'Pá', 'So', 'Ne'];

/** Odpracované minuty za týden podle člověka — souhrn pod každým týdnem. */
$weekMinutesOf = static function (array $days) use ($entries): array {
    $out = [];
    foreach ($days as $d) {
        foreach ($entries[$d] ?? [] as $e) {
            $m = (strtotime((string)$e['time_to']) - strtotime((string)$e['time_from'])) / 60;
            $k = (int)$e['tech_id'];
            $out[$k] = ($out[$k] ?? 0) + max(0, (int)$m);
        }
    }
    arsort($out);
    return $out;
};
?>

<div class="container-fluid px-3 px-md-4 py-4 rz">

    <!-- ── Hlavička: pobočka, týden ──────────────────────────────────────── -->
    <div class="glass-panel border-secondary p-3 p-md-4 mb-4">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <div class="me-auto">
                <h4 class="mb-1"><i class="fas fa-calendar-days me-2 text-info"></i>Rozpis služeb</h4>
                <div class="small text-white-50">
                    Kdo kdy stojí na prodejně. Zapiš se sám — stačí den a od kolika do kolika.
                </div>
            </div>

            <?php if (count($branches) > 1): ?>
            <div class="btn-group btn-group-sm" role="group" aria-label="Pobočka">
                <?php foreach ($branches as $b): ?>
                    <a class="btn rz-branch<?php echo (int)$b['id'] === $branchId ? ' is-active' : ''; ?>"
                       <?php echo (int)$b['id'] === $branchId ? 'aria-current="page"' : ''; ?>
                       href="<?php echo e($link(['b' => (int)$b['id'], 't' => $monday])); ?>">
                        <?php echo e(crmBranchShortLabel((int)$b['id'])); ?>
                    </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <div class="d-flex align-items-center gap-2">
                <a class="btn btn-sm btn-outline-light" href="<?php echo e($link(['b' => $branchId, 't' => $prev])); ?>"
                   aria-label="Předchozí týden"><i class="fas fa-chevron-left"></i></a>
                <a class="btn btn-sm btn-outline-light" href="<?php echo e($link(['b' => $branchId, 't' => date('Y-m-d')])); ?>">Tento týden</a>
                <a class="btn btn-sm btn-outline-info" href="<?php echo e($link(['b' => $branchId, 't' => afxShiftFirstOpenMonday()])); ?>" title="Od prvního týdne, na který se ještě dá zapsat">K zápisu</a>
                <a class="btn btn-sm btn-outline-light" href="<?php echo e($link(['b' => $branchId, 't' => $next])); ?>"
                   aria-label="Další týden"><i class="fas fa-chevron-right"></i></a>
            </div>
        </div>

        <div class="small text-white-50 mt-3 d-flex flex-wrap gap-3">
            <span><i class="fas fa-calendar me-1"></i>
                <?php echo date('j. n.', strtotime($weeks[0][0])) . ' – ' . date('j. n. Y', strtotime($lastDay)); ?></span>
            <span><i class="fas fa-lock me-1"></i>Na týden se zapisuj nejpozději do <b>soboty předchozího týdne</b>. Zapsat se jde až dva týdny dopředu.</span>
            <?php if ($canOther): ?><span class="text-info"><i class="fas fa-user-shield me-1"></i>Jako vedení můžeš zapisovat i za ostatní a po uzávěrce.</span><?php endif; ?>
        </div>
    </div>

    <?php foreach ($weeks as $days):
        $weekMinutes = $weekMinutesOf($days);
        [$weekOpen] = afxShiftDayOpen($days[0]);
        $deadlineSat = afxShiftDeadlineSaturday($days[0]);
        $isNowWeek = ($today >= $days[0] && $today <= $days[6]);
    ?>
    <!-- ── Týden ─────────────────────────────────────────────────────────── -->
    <div class="rz-weekhead d-flex flex-wrap align-items-baseline gap-2 mt-2">
        <h5 class="mb-0"><?php echo $isNowWeek ? 'Tento týden' : 'Týden'; ?> <?php echo date('j. n.', strtotime($days[0])) . ' – ' . date('j. n.', strtotime($days[6])); ?></h5>
        <?php if ($weekOpen): ?>
            <span class="rz-deadline is-open"><i class="fas fa-pen-to-square me-1"></i>zápis otevřený do soboty <?php echo date('j. n.', strtotime($deadlineSat)); ?></span>
        <?php else: ?>
            <span class="rz-deadline"><i class="fas fa-lock me-1"></i>zápis uzavřen v sobotu <?php echo date('j. n.', strtotime($deadlineSat)); ?></span>
        <?php endif; ?>
    </div>
    <div class="rz-week mb-4">
        <?php foreach ($days as $i => $d):
            $list = $entries[$d] ?? [];
            [$open, $why] = afxShiftDayOpen($d);
            $canAdd  = $open || $canOther;
            $isToday = ($d === $today);
            $isPast  = ($d < $today);
            $mine    = null;
            foreach ($list as $e) { if ((int)$e['tech_id'] === $meTech) { $mine = $e; break; } }
        ?>
        <section class="rz-day<?php echo $isToday ? ' is-today' : ''; ?><?php echo $isPast ? ' is-past' : ''; ?>" data-label="<?php echo e($dayNames[$i] . ' ' . date('j. n.', strtotime($d))); ?>">
            <header class="rz-day-head">
                <div class="rz-dow"><?php echo $dayShort[$i]; ?><span class="d-none d-xl-inline"><?php echo mb_substr($dayNames[$i], 2); ?></span><?php if ($isToday): ?> <span class="rz-today-pill">dnes</span><?php endif; ?></div>
                <div class="rz-date"><?php echo date('j. n.', strtotime($d)); ?></div>
            </header>

            <?php if (!empty($hours[$i])): ?>
                <div class="rz-hours" title="Otvírací doba"><i class="fas fa-store"></i><?php echo e($hours[$i]); ?></div>
            <?php endif; ?>

            <ul class="rz-list">
                <?php foreach ($list as $e):
                    $isMine = ((int)$e['tech_id'] === $meTech);
                    $canEdit = ($isMine && $open) || $canOther;
                    $role = AFX_SHIFT_ROLE_LABEL[(string)$e['tech_role']] ?? (string)$e['tech_role'];
                ?>
                <li class="rz-chip<?php echo $isMine ? ' is-mine' : ''; ?>" style="--c:<?php echo e(afxShiftColor((int)$e['tech_id'])); ?>">
                    <span class="rz-dot" aria-hidden="true"></span>
                    <div class="rz-chip-body">
                        <div class="rz-name"><?php echo e((string)($e['tech_name'] ?? '—')); ?><?php if ($isMine): ?> <span class="rz-you">ty</span><?php endif; ?></div>
                        <div class="rz-time"><?php echo substr((string)$e['time_from'], 0, 5); ?>–<?php echo substr((string)$e['time_to'], 0, 5); ?>
                            <span class="rz-role"><?php echo e($role); ?></span></div>
                        <?php if (trim((string)$e['note']) !== ''): ?>
                            <div class="rz-note"><?php echo e((string)$e['note']); ?></div>
                        <?php endif; ?>
                    </div>
                    <?php if ($canEdit): ?>
                    <div class="rz-acts">
                        <button type="button" class="rz-ico rz-edit" title="Upravit"
                                data-id="<?php echo (int)$e['id']; ?>" data-date="<?php echo e($d); ?>"
                                data-tech="<?php echo (int)$e['tech_id']; ?>"
                                data-from="<?php echo substr((string)$e['time_from'], 0, 5); ?>"
                                data-to="<?php echo substr((string)$e['time_to'], 0, 5); ?>"
                                data-note="<?php echo e((string)$e['note']); ?>"><i class="fas fa-pen"></i></button>
                        <button type="button" class="rz-ico rz-del" title="Smazat"
                                data-id="<?php echo (int)$e['id']; ?>"
                                data-who="<?php echo e((string)($e['tech_name'] ?? '')); ?>"><i class="fas fa-xmark"></i></button>
                    </div>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>

            <?php if (!$list): ?>
                <div class="rz-empty"><?php echo $isPast ? 'Nikdo zapsán' : 'Zatím nikdo'; ?></div>
            <?php endif; ?>

            <?php if ($canAdd): ?>
                <button type="button" class="rz-add<?php echo $mine ? ' is-set' : ''; ?>"
                        data-date="<?php echo e($d); ?>" data-day="<?php echo e($dayNames[$i] . ' ' . date('j. n.', strtotime($d))); ?>"
                        data-hours="<?php echo e($hours[$i] ?? ''); ?>"
                        data-id="<?php echo $mine ? (int)$mine['id'] : 0; ?>"
                        data-from="<?php echo $mine ? substr((string)$mine['time_from'], 0, 5) : ''; ?>"
                        data-to="<?php echo $mine ? substr((string)$mine['time_to'], 0, 5) : ''; ?>"
                        data-note="<?php echo $mine ? e((string)$mine['note']) : ''; ?>">
                    <i class="fas <?php echo $mine ? 'fa-pen' : 'fa-plus'; ?>"></i>
                    <?php echo $mine ? 'Upravit svůj čas' : 'Zapsat se'; ?>
                </button>
            <?php else: ?>
                <div class="rz-locked" title="<?php echo e($why); ?>"><i class="fas fa-lock"></i>Uzavřeno</div>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
    </div>

    <!-- ── Souhrn týdne ──────────────────────────────────────────────────── -->
    <?php if ($weekMinutes): ?>
    <div class="glass-panel border-secondary p-3 p-md-4 mb-5">
        <div class="small text-white-50 mb-3"><i class="fas fa-chart-simple me-2"></i>Hodiny v týdnu <?php echo date('j. n.', strtotime($days[0])) . ' – ' . date('j. n.', strtotime($days[6])); ?></div>
        <div class="d-flex flex-wrap gap-2">
            <?php foreach ($weekMinutes as $tid => $min):
                $nm = '';
                foreach ($staff as $s) { if ((int)$s['id'] === (int)$tid) { $nm = (string)$s['name']; break; } }
                if ($nm === '') { foreach ($entries as $l) { foreach ($l as $e) { if ((int)$e['tech_id'] === (int)$tid) { $nm = (string)$e['tech_name']; break 2; } } } }
            ?>
                <span class="rz-sum" style="--c:<?php echo e(afxShiftColor((int)$tid)); ?>">
                    <span class="rz-dot" aria-hidden="true"></span><?php echo e($nm ?: '—'); ?>
                    <b><?php echo number_format($min / 60, ($min % 60 ? 1 : 0), ',', ' '); ?> h</b>
                </span>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php endforeach; ?>
</div>

<!-- ── Dialog zápisu ─────────────────────────────────────────────────────── -->
<div class="modal fade" id="rzModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content glass-panel border-secondary" id="rzForm" autocomplete="off">
            <div class="modal-header border-secondary">
                <h5 class="modal-title"><i class="fas fa-calendar-check me-2 text-info"></i><span id="rzDay">Zapsat se</span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="work_date" id="rzDate">
                <input type="hidden" name="entry_id" id="rzEntryId" value="0">

                <?php if ($canOther && $staff): ?>
                <div class="mb-3">
                    <label class="form-label small" for="rzTech">Zaměstnanec</label>
                    <select class="form-select" name="tech_id" id="rzTech">
                        <?php foreach ($staff as $s): ?>
                            <option value="<?php echo (int)$s['id']; ?>" <?php echo (int)$s['id'] === $meTech ? 'selected' : ''; ?>>
                                <?php echo e((string)$s['name']); ?><?php echo (int)$s['id'] === $meTech ? ' (ty)' : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <div class="row g-3">
                    <div class="col-6">
                        <label class="form-label small" for="rzFrom">Od</label>
                        <input type="time" class="form-control" name="time_from" id="rzFrom" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small" for="rzTo">Do</label>
                        <input type="time" class="form-control" name="time_to" id="rzTo" required>
                    </div>
                </div>
                <div class="form-text small mt-2" id="rzHint"></div>

                <div class="mt-3">
                    <label class="form-label small" for="rzNote">Poznámka <span class="text-white-50">(nepovinné)</span></label>
                    <input type="text" class="form-control" name="note" id="rzNote" maxlength="120"
                           placeholder="např. dopoledne na výdeji">
                </div>
            </div>
            <div class="modal-footer border-secondary">
                <button type="button" class="btn btn-outline-danger me-auto d-none" id="rzDelete"><i class="fas fa-trash me-1"></i>Smazat zápis</button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Zrušit</button>
                <button type="submit" class="btn btn-info" data-busy="Ukládám…"><i class="fas fa-check me-1"></i>Uložit</button>
            </div>
        </form>
    </div>
</div>

<style>
/* fix-crm-v2.css nastavuje p, span, label… na 18px !important pro celé CRM.
   V kompaktní kartě rozpisu by to rozbilo řádek (odznak „ty" i role přetekly),
   proto si tyhle drobné texty drží velikost samy. */
.rz .rz-you { font-size: 11px !important; }
.rz .rz-role { font-size: 12.5px !important; }
.rz .rz-dow span { font-size: inherit !important; }
.rz .rz-dow .rz-today-pill { font-size: 12px !important; vertical-align: 2px; margin-left: 4px; }
.rz .rz-sum { font-size: 12.5px !important; }
.rz-weekhead h5 { font-weight: 700; }
.rz .rz-deadline { font-size: 13px !important; color: rgba(255,255,255,.55); }
.rz .rz-deadline.is-open { color: #43D667; }
.rz-branch { border: 1px solid rgba(13,202,240,.35); color: rgba(255,255,255,.7); background: transparent; }
.rz-branch:hover { color: #fff; border-color: #0dcaf0; background: rgba(13,202,240,.1); }
.rz-branch.is-active { background: #0dcaf0; border-color: #0dcaf0; color: #04222a; font-weight: 700; }
/* světlý vzhled: bílý text přepínače poboček a uzávěrky na světlém panelu nebyl vidět */
html[data-lg-theme="light"] .rz-branch { color: #0a5a6e; border-color: rgba(10,120,150,.45); }
html[data-lg-theme="light"] .rz-branch:hover { color: #063f4d; border-color: #0a8fb0; background: rgba(13,202,240,.14); }
html[data-lg-theme="light"] .rz-branch.is-active { color: #04222a; border-color: #0dcaf0; }
html[data-lg-theme="light"] .rz .rz-deadline { color: rgba(0,0,0,.58); }
html[data-lg-theme="light"] .rz .rz-deadline.is-open { color: #156c30; }
/* Počet sloupců podle šířky, kterou rozpis SKUTEČNĚ má (container query), ne
   podle okna: lupa CRM (crmUiScale) zvětšuje přes zoom na <html>, takže media
   queries se při ní nemění a při 150–200 % bylo pořád 7 úzkých karet, ze kterých
   datum přetékalo do vedlejšího dne. Prahy drží kartu aspoň ~145 px a při 100 %
   na 1440–1920 dál vychází celý týden v jedné řadě. */
.rz { container-type: inline-size; }
.rz-week { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; margin-top: 16px; }
@container (min-width: 440px)  { .rz-week { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@container (min-width: 640px)  { .rz-week { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
@container (min-width: 1300px) { .rz-week { grid-template-columns: repeat(7, minmax(0, 1fr)); } }
@supports not (container-type: inline-size) {
    .rz-week { grid-template-columns: repeat(7, minmax(0, 1fr)); }
    @media (max-width: 1400px) { .rz-week { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
    @media (max-width: 992px)  { .rz-week { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 560px)  { .rz-week { grid-template-columns: minmax(0, 1fr); } }
}

.rz-day { display: flex; flex-direction: column; min-height: 190px; padding: 12px; min-width: 0;
    border: 1px solid rgba(255,255,255,.10); border-radius: 16px;
    /* plný tmavý podklad — tečkované pozadí CRM přes něj neprosvítá */
    background: rgba(28,28,30,.94); transition: border-color .2s ease, background .2s ease; }
.rz-day:hover { border-color: rgba(255,255,255,.2); }
/* Minulé dny: tmavší plocha + mírné ztlumení. Dřív opacity .5, se kterou role,
   poznámka i „Nikdo zapsán" spadly pod 2 : 1; teď texty drží ≥ 4,5 : 1. */
.rz-day.is-past { background: rgba(14,14,16,.94); border-color: rgba(255,255,255,.07); }
.rz-day.is-past > * { opacity: .8; }
.rz-day.is-today { border-color: rgba(13,202,240,.55); background: rgb(22,34,38);
    box-shadow: 0 0 0 1px rgba(13,202,240,.25) inset; }

/* flex-wrap: když se den a datum nevejdou vedle sebe, datum spadne pod den
   místo aby přeteklo kartu a překrylo sousední den */
.rz-day-head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; column-gap: 6px; row-gap: 0; margin-bottom: 8px; }
.rz-dow { font-weight: 700; font-size: 17px; letter-spacing: -.01em; min-width: 0; }
.rz-dow span { font-weight: 600; opacity: .85; }
.rz-date { font-size: 17px; font-weight: 700; letter-spacing: -.01em; white-space: nowrap; font-variant-numeric: tabular-nums; }
.rz-today-pill { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em;
    padding: 2px 7px; border-radius: 999px; background: #0dcaf0; color: #04222a; }

.rz-hours { display: flex; align-items: center; justify-content: center; gap: 7px;
    font-size: 15px; font-weight: 700; letter-spacing: -.01em; font-variant-numeric: tabular-nums;
    color: rgba(255,255,255,.78); margin: 2px 0 12px; }
.rz-hours i { font-size: 13px; color: rgba(255,255,255,.6); }

.rz-list { list-style: none; margin: 0 0 8px; padding: 0; display: flex; flex-direction: column; gap: 6px; }
.rz-chip { position: relative; display: flex; align-items: flex-start; gap: 8px; padding: 7px 8px;
    border-radius: 11px; background: color-mix(in srgb, var(--c) 16%, transparent);
    border: 1px solid color-mix(in srgb, var(--c) 34%, transparent); }
.rz-chip.is-mine { border-color: color-mix(in srgb, var(--c) 70%, transparent);
    box-shadow: 0 0 0 1px color-mix(in srgb, var(--c) 30%, transparent); }
.rz-dot { width: 10px; height: 10px; border-radius: 999px; background: var(--c); flex: none; margin-top: 4px; }
.rz-chip-body { min-width: 0; flex: 1; }
.rz-name { font-size: 15px; font-weight: 600; line-height: 1.25;
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.rz-you { font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em;
    padding: 1px 5px; border-radius: 999px; background: rgba(255,255,255,.16); vertical-align: 1px; }
.rz-time { font-size: 14.5px; font-variant-numeric: tabular-nums; color: rgba(255,255,255,.78); }
.rz-role { font-size: 12.5px; color: rgba(255,255,255,.7); margin-left: 4px; }
.rz-note { font-size: 13px; color: rgba(255,255,255,.74); margin-top: 2px; word-break: break-word; }

/* pilulka akcí: nízká (line-height 1), aby na desktopu nesahala do řádku s časem */
.rz-acts { position: absolute; top: 3px; right: 4px; display: flex; gap: 2px; opacity: 0;
    padding: 1px; border-radius: 8px; background: rgba(20,20,22,.85); transition: opacity .15s ease; }
.rz-chip:hover .rz-acts, .rz-chip:focus-within .rz-acts { opacity: 1; }
@media (hover: none) { .rz-acts { opacity: 1; } }
/* Desktop: plovoucí akce (tužka, křížek) dřív při najetí překryly konec jména i odznak
   „ty". Když jsou akce vidět, jméno si vpravo nechá místo a zkrátí se třemi tečkami.
   Na dotyku / úzkém displeji jsou akce v řádku vedle textu (viz níž), tam rezerva není. */
@media (hover: hover) and (pointer: fine) and (min-width: 561px) {
    .rz-chip:has(.rz-acts):hover .rz-name,
    .rz-chip:has(.rz-acts):focus-within .rz-name { padding-right: var(--rz-acts-w, 58px); }
}
@media (hover: none) and (pointer: fine) and (min-width: 561px) {
    .rz-chip:has(.rz-acts) .rz-name { padding-right: var(--rz-acts-w, 58px); }
}
.rz-ico { background: none; border: 0; padding: 5px 7px; line-height: 1; border-radius: 7px; font-size: 13px;
    color: rgba(255,255,255,.75); cursor: pointer; }
.rz-ico:hover { background: rgba(255,255,255,.12); color: #fff; }
.rz-del:hover { background: rgba(255,69,58,.22); color: #ff7b72; }

.rz-empty { font-size: 14px; color: rgba(255,255,255,.62); padding: 6px 0 10px; }
.rz-add { margin-top: auto; width: 100%; display: inline-flex; align-items: center; justify-content: center;
    gap: 7px; padding: 9px; font-size: 15px; font-weight: 600; cursor: pointer;
    border-radius: 10px; border: 1px dashed rgba(255,255,255,.22);
    background: transparent; color: rgba(255,255,255,.72); transition: all .18s ease; }
.rz-add:hover { border-color: #0dcaf0; color: #0dcaf0; background: rgba(13,202,240,.09); }
.rz-add.is-set { border-style: solid; border-color: rgba(255,255,255,.16); background: rgba(255,255,255,.05); }
.rz-locked { margin-top: auto; display: flex; align-items: center; justify-content: center; gap: 6px;
    padding: 9px; font-size: 14px; color: rgba(255,255,255,.62); }

.rz-sum { display: inline-flex; align-items: center; gap: 7px; padding: 6px 12px; border-radius: 999px;
    font-size: 12.5px; background: color-mix(in srgb, var(--c) 14%, transparent);
    border: 1px solid color-mix(in srgb, var(--c) 30%, transparent); }
.rz-sum b { font-variant-numeric: tabular-nums; }
@media (prefers-reduced-motion: reduce) { .rz-day, .rz-add, .rz-acts { transition: none; } }

/* Tlačítko „Smazat zápis" se u nového zápisu skrývá třídou d-none, jenže
   globální .btn { display: inline-flex !important } (fix-crm-v2.css) ji přebíjí
   a tlačítko bylo vidět i u nového zápisu. Id má vyšší specificitu. */
#rzDelete.d-none { display: none !important; }
/* Otvírací doba pod časy měla v okně 4,1 : 1 (tmavý) a 3,4 : 1 (světlý) — globální
   .form-text { color: var(--fg3) !important } (fix-crm-v2.css), proto !important i tady. */
#rzModal #rzHint { color: rgba(255,255,255,.7) !important; }
html[data-lg-theme="light"] #rzModal #rzHint { color: rgba(0,0,0,.64) !important; }

/* Dotykové cíle na telefonu / dotykovém displeji: aspoň 40 px. Akce na jmenovce
   tam nejsou plovoucí přes text (hover neexistuje), ale v řádku vedle něj. */
@media (pointer: coarse), (max-width: 560px) {
    .rz .rz-branch, .rz .glass-panel .btn-sm { min-height: 40px !important; }
    .rz-acts { position: static; opacity: 1; align-self: center; flex: none; background: transparent; padding: 0; }
    .rz-ico { min-width: 40px; min-height: 40px; display: inline-flex; align-items: center; justify-content: center; font-size: 15px; }
    .rz-add { min-height: 44px; }
    #rzModal .modal-footer .btn { min-height: 44px !important; }
    #rzModal .btn-close { width: 40px; height: 40px; padding: 0; background-size: 14px; }
}

/* světlý vzhled: karty dnů byly tmavé, ale den a datum braly tmavou barvu
   světlého vzhledu (1,15 : 1). Teď jsou karty světlé a všechny texty v nich
   tmavé (≥ 4,5 : 1). Minulé dny odlišuje šedá plocha místo silného ztlumení. */
html[data-lg-theme="light"] .rz-day { background: #fff; border-color: rgba(0,0,0,.10); box-shadow: 0 1px 3px rgba(0,0,0,.05); }
html[data-lg-theme="light"] .rz-day:hover { border-color: rgba(0,0,0,.22); }
html[data-lg-theme="light"] .rz-day.is-today { background: #ebf9fd; border-color: rgba(8,145,178,.6); box-shadow: 0 0 0 1px rgba(8,145,178,.22) inset; }
html[data-lg-theme="light"] .rz-day.is-past { background: #f2f2f4; }
html[data-lg-theme="light"] .rz-day.is-past > * { opacity: .9; }
html[data-lg-theme="light"] .rz-dow,
html[data-lg-theme="light"] .rz-date { color: #1d1d1f; }
html[data-lg-theme="light"] .rz-hours { color: rgba(0,0,0,.75); }
html[data-lg-theme="light"] .rz-hours i { color: rgba(0,0,0,.5); }
html[data-lg-theme="light"] .rz-time { color: rgba(0,0,0,.75); }
html[data-lg-theme="light"] .rz-role { color: rgba(0,0,0,.68); }
html[data-lg-theme="light"] .rz-note { color: rgba(0,0,0,.68); }
html[data-lg-theme="light"] .rz-you { background: rgba(0,0,0,.08); }
html[data-lg-theme="light"] .rz-empty { color: rgba(0,0,0,.66); }
html[data-lg-theme="light"] .rz-add { border-color: rgba(0,0,0,.26); color: rgba(0,0,0,.74); }
html[data-lg-theme="light"] .rz-add:hover { border-color: #0a8fb0; color: #0a5a6e; background: rgba(13,202,240,.10); }
html[data-lg-theme="light"] .rz-add.is-set { border-color: rgba(0,0,0,.14); background: rgba(0,0,0,.035); }
html[data-lg-theme="light"] .rz-locked { color: rgba(0,0,0,.62); }
/* akce na jmenovce: světlá pilulka s tmavými ikonami (na dotyku jsou v řádku bez pilulky) */
html[data-lg-theme="light"] .rz-acts { background: rgba(255,255,255,.94); box-shadow: 0 0 0 1px rgba(0,0,0,.08); }
html[data-lg-theme="light"] .rz-ico { color: rgba(0,0,0,.68); }
html[data-lg-theme="light"] .rz-ico:hover { background: rgba(0,0,0,.07); color: #1d1d1f; }
html[data-lg-theme="light"] .rz-del:hover { background: rgba(215,0,21,.10); color: #b3001b; }
@media (pointer: coarse), (max-width: 560px) {
    html[data-lg-theme="light"] .rz-acts { background: transparent; box-shadow: none; }
}
</style>

<script>
(function () {
    var CSRF = '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>';
    var esc = function (v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
    var BRANCH = <?php echo (int)$branchId; ?>;
    var form = document.getElementById('rzForm');
    var modalEl = document.getElementById('rzModal');
    var modal = function () { return bootstrap.Modal.getOrCreateInstance(modalEl); };

    var post = function (data, done, btn) {
        data.csrf_token = CSRF;
        var html = btn ? btn.innerHTML : '';
        if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + (btn.dataset.busy || 'Pracuji…'); }
        $.post('rozpis/api.php', data, function (r) { done(r || {}); })
            .fail(function () { done({ success: false, message: 'Server neodpověděl — zkus to znovu.' }); })
            .always(function () { if (btn) { btn.disabled = false; btn.innerHTML = html; } });
    };

    /** „10:00 – 20:00" z otvírací doby → předvyplněné časy, ať se nemusí psát. */
    var fromHours = function (txt) {
        var m = (txt || '').match(/(\d{1,2}:\d{2})\s*[–-]\s*(\d{1,2}:\d{2})/);
        if (!m) { return null; }
        var pad = function (t) { return t.length === 4 ? '0' + t : t; };
        return [pad(m[1]), pad(m[2])];
    };

    var open = function (o) {
        form.reset();
        document.getElementById('rzDate').value = o.date;
        document.getElementById('rzEntryId').value = o.id || 0;
        document.getElementById('rzDay').textContent = o.day || 'Zapsat se';
        var def = fromHours(o.hours);
        document.getElementById('rzFrom').value = o.from || (def ? def[0] : '10:00');
        document.getElementById('rzTo').value = o.to || (def ? def[1] : '18:00');
        document.getElementById('rzNote').value = o.note || '';
        document.getElementById('rzHint').textContent = o.hours ? ('Otevřeno ' + o.hours) : '';
        var tech = document.getElementById('rzTech');
        if (tech) {
            if (o.tech) { tech.value = String(o.tech); }
            tech.dataset.orig = tech.value;
        }
        var del = document.getElementById('rzDelete');
        del.classList.toggle('d-none', !(Number(o.id) > 0));
        del.dataset.id = o.id || 0;
        modal().show();
    };

    document.querySelectorAll('.rz-add').forEach(function (b) {
        b.addEventListener('click', function () {
            open({ date: b.dataset.date, day: b.dataset.day, hours: b.dataset.hours,
                   id: b.dataset.id, from: b.dataset.from, to: b.dataset.to, note: b.dataset.note });
        });
    });
    document.querySelectorAll('.rz-edit').forEach(function (b) {
        b.addEventListener('click', function () {
            var day = b.closest('.rz-day');
            open({ date: b.dataset.date, id: b.dataset.id, tech: b.dataset.tech,
                   day: day ? day.dataset.label : '',
                   from: b.dataset.from, to: b.dataset.to, note: b.dataset.note,
                   hours: (day && day.querySelector('.rz-hours')) ? day.querySelector('.rz-hours').textContent : '' });
        });
    });
    document.querySelectorAll('.rz-del').forEach(function (b) {
        b.addEventListener('click', function () {
            showConfirm('Smazat zápis — ' + esc(b.dataset.who) + '?', function () {
                post({ action: 'delete', id: b.dataset.id }, function (r) {
                    if (r.success) { location.reload(); } else { showAlert(esc(r.message)); }
                });
            });
        });
    });

    var techSel = document.getElementById('rzTech');
    if (techSel) {
        techSel.addEventListener('change', function () {
            var del = document.getElementById('rzDelete');
            if (techSel.value !== techSel.dataset.orig) { del.classList.add('d-none'); }
            else if (Number(del.dataset.id) > 0) { del.classList.remove('d-none'); }
        });
    }
    document.getElementById('rzDelete').addEventListener('click', function () {
        var b = this;
        showConfirm('Smazat tenhle zápis?', function () {
            post({ action: 'delete', id: b.dataset.id }, function (r) {
                if (r.success) { location.reload(); } else { showAlert(esc(r.message)); }
            });
        });
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var tech = document.getElementById('rzTech');
        post({
            action: 'save', branch_id: BRANCH,
            tech_id: tech ? tech.value : 0,
            work_date: document.getElementById('rzDate').value,
            time_from: document.getElementById('rzFrom').value,
            time_to: document.getElementById('rzTo').value,
            note: document.getElementById('rzNote').value
        }, function (r) {
            if (r.success) { location.reload(); } else { showAlert(esc(r.message)); }
        }, form.querySelector('button[type=submit]'));
    });
}());
</script>

<?php require_once 'includes/footer.php'; ?>

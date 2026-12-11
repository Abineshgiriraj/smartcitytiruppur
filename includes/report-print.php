<?php
declare(strict_types=1);

/**
 * Shared, standalone printable report. Call only after the originating
 * controller has applied its existing permissions and filters.
 * All values are escaped, and no SQL is run here.
 */
function report_print_filter_label(array $options, int $id, string $field, string $all): string
{
    if ($id <= 0) return $all;
    foreach ($options as $item) {
        if ((int)($item['id'] ?? 0) === $id) return (string)($item[$field] ?? $id);
    }
    return 'ID ' . $id;
}

function report_print_link(array $changes = []): string
{
    $query = array_merge($_GET, $changes);
    $query['export'] = 'print';
    return '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function render_print_report(string $title, array $columns, iterable $rows, array $meta = [],
    string $note = '', array $totals = [], array $numeric = [], string $orientation = 'landscape', bool $showSerial = true, string $totalLabel = 'Total (shown rows)', bool $structuredRows=false): never
{
    $orientation = $orientation === 'portrait' ? 'portrait' : 'landscape';
    $backQuery = $_GET;
    unset($backQuery['export']);
    $backUrl = '?' . http_build_query($backQuery, '', '&', PHP_QUERY_RFC3986);
    $fields = array_keys($columns);
    $n = count($fields) + ($showSerial?1:0);
    $escape = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $weights = [];
    foreach ($fields as $field) {
        $weights[$field] = match (true) {
            in_array($field, $numeric, true) => 1.0,
            preg_match('/category|description|ladder|group_name|label/i', (string)$field) === 1 => 3.0,
            preg_match('/officer|department|citizen_name/i', (string)$field) === 1 => 2.3,
            preg_match('/mobile|_at|date|first_seen|last_seen/i', (string)$field) === 1 => 1.65,
            default => 1.25,
        };
    }
    if(!$showSerial && count($fields)>=15)$weights[$fields[0]]=1.55;
    $sum = array_sum($weights) + ($showSerial?0.65:0);
    $font = !$showSerial && count($fields)>=15?'7.5pt':(count($fields)>10?'8.5pt':'9.5pt');
    $generated = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('d M Y, h:i A') . ' IST';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= $escape($title) ?> | Tiruppur City Municipal Corporation</title>
<style>
@page { size: A4 <?= $orientation ?>; margin: 11mm 10mm 15mm;
    @bottom-left { content: "Smart City Tiruppur - Official Report"; font: 8pt Arial,sans-serif; color:#334155; }
    @bottom-right { content: "Page " counter(page) " of " counter(pages); font: 8pt Arial,sans-serif; color:#334155; }
}
*{box-sizing:border-box}
body{margin:0;color:#182c40;background:#eef3f7;font:<?= $font ?> / 1.4 Arial,"Noto Sans Tamil","Nirmala UI",sans-serif}
.print-tools{max-width:<?= $orientation==='portrait'?'190':'277' ?>mm;margin:16px auto;display:flex;gap:10px;align-items:center;padding:0 10px}
.print-tools button{background:#175d91;color:#fff;border:0;border-radius:6px;padding:10px 18px;cursor:pointer;font:600 14px Arial}
.print-tools{flex-wrap:wrap}
.print-tools .back-link{display:inline-flex;align-items:center;gap:6px;color:#175d91;background:#fff;border:1px solid #a7c0d5;border-radius:6px;padding:9px 14px;text-decoration:none;font:600 14px Arial}
.print-tools .back-link:hover{background:#eaf3fa}
.print-tools span{color:#41566b;font-size:12px}
.sheet{width:100%;max-width:<?= $orientation==='portrait'?'190':'277' ?>mm;margin:0 auto 20px;background:white;padding:8mm;box-shadow:0 4px 18px #1a35551a}
.report-table{border-collapse:collapse;width:100%;table-layout:fixed}
.report-table th,.report-table td{border:1px solid #b6c3cf;padding:5px 5px;vertical-align:top;white-space:normal;overflow-wrap:anywhere;word-break:normal}
.report-table th{font-weight:700;text-align:left;background:#145785;color:#fff}
.report-table th.num,.report-table td.num{text-align:right;font-variant-numeric:tabular-nums}
.report-table th.serial,.report-table td.serial{text-align:center}
.report-table tbody tr:nth-child(even){background:#f2f6fa}
.report-table .brand-cell{border:0;background:#fff;color:#153c5f;padding:0 0 5mm;text-align:center}
.brand{display:flex;align-items:center;justify-content:space-between;gap:5mm;padding:0 0 3mm;border-bottom:2px solid #145785}
.brand img{width:18mm;height:18mm;object-fit:contain;flex:none}
.brand-text{flex:1;min-width:0;text-align:center}
.brand-text strong{display:block;font-size:14pt;line-height:1.2}
.brand-text .tamil{font-size:11pt;font-weight:700;margin-bottom:2px}
.brand-text small{display:block;font-size:9pt;color:#4b6177;margin-top:3px}
h1{margin:4mm 0 3mm;text-align:center;font-size:15pt;line-height:1.25}
.metadata{display:flex;flex-wrap:wrap;gap:2mm 5mm;text-align:left;font-size:8.5pt;font-weight:400;line-height:1.4;padding:2mm 3mm;background:#eaf3fa;border:1px solid #c8d8e4}
.metadata span{overflow-wrap:anywhere}
.metadata b{color:#183b58}
.report-table .group-row th{background:#e8f1f8;color:#153c5f;break-after:avoid}.report-table .totals td{font-weight:700;background:#dbeaf5;border-top:2px solid #145785}
.report-note{font-size:8pt;color:#40566b;margin-top:4mm}
.report-table thead{display:table-header-group}
.report-table tr{break-inside:avoid;page-break-inside:avoid}
@media print{
    html,body{background:white!important;margin:0!important;padding:0!important}
    body{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .print-tools{display:none!important}
    .sheet{width:100%;max-width:none;margin:0;padding:0;box-shadow:none}
    .report-table{width:100%;max-width:100%;overflow:visible}
    .report-table thead{display:table-header-group}
    .report-table tbody{display:table-row-group}
    .report-table th,.report-table td{padding:4px}
    .report-table .brand-cell{padding:0 0 4mm}
}
@media screen and (max-width:760px){.sheet{padding:12px}.brand img{width:12mm;height:12mm}.brand-text strong{font-size:11pt}.report-table{font-size:8pt}}
</style>
</head>
<body>
<div class="print-tools">
<a class="back-link" href="<?= $escape($backUrl) ?>">&#8592; Back to Reports</a>
<button type="button" onclick="window.print()">Print / Save PDF</button>
<span>Recommended: A4 <?= $escape($orientation) ?>. Turn off browser headers and footers if they duplicate the report footer.</span>
</div>
<main class="sheet">
<table class="report-table">
<colgroup>
<?php if($showSerial):?><col style="width:<?= 100*0.65/$sum ?>%"><?php endif;?>
<?php foreach ($fields as $field): ?><col style="width:<?= 100*$weights[$field]/$sum ?>%"><?php endforeach; ?>
</colgroup>
<thead>
<tr><th colspan="<?= $n ?>" class="brand-cell">
<div class="brand">
<img src="<?= $escape(url('assets/images/trippurlogo.png')) ?>" alt="Tiruppur Corporation">
<div class="brand-text">
<div class="tamil">திருப்பூர் மாநகராட்சி</div>
<strong>TIRUPPUR CITY MUNICIPAL CORPORATION</strong>
<small>Government of Tamil Nadu · Smart City Tiruppur</small>
</div>
<img src="<?= $escape(url('assets/images/tamilnadulogo.png')) ?>" alt="Government of Tamil Nadu">
</div>
<h1><?= $escape($title) ?></h1>
<div class="metadata">
<?php foreach ($meta as $key => $value): ?><span><b><?= $escape($key) ?>:</b> <?= $escape($value) ?></span><?php endforeach; ?>
<span><b>Generated on:</b> <?= $escape($generated) ?></span>
</div>
</th></tr>
<tr><?php if($showSerial):?><th class="serial" scope="col">S.No</th><?php endif;?>
<?php foreach ($columns as $field => $label): ?><th scope="col" class="<?= in_array($field,$numeric,true)?'num':'' ?>"><?= $escape($label) ?></th><?php endforeach; ?></tr>
</thead>
<tbody>
<?php $serial=0; foreach ($rows as $row):
$kind=$structuredRows?($row['_kind']??'data'):'data';
if($kind==='group'):?><tr class="group-row"><th colspan="<?= $n ?>"><?= $escape($row['label']) ?></th></tr><?php continue;endif;
if($kind==='data')$serial++; ?>
<tr<?= $kind==='data'?'':' class="totals"' ?>><?php if($showSerial):?><td class="serial"><?= $kind==='data'?$serial:'' ?></td><?php endif;?>
<?php foreach ($fields as $field): ?><td class="<?= in_array($field,$numeric,true)?'num':'' ?>"><?= $escape($row[$field] ?? '—') ?></td><?php endforeach; ?></tr>
<?php endforeach; if (!$serial && !$structuredRows): ?><tr><td colspan="<?= $n ?>">No records match the selected filters.</td></tr><?php endif; ?>
<?php if ($serial && $totals): ?><tr class="totals"><?php if($showSerial):?><td></td><?php endif;?>
<?php foreach ($fields as $i=>$field): ?><td class="<?= in_array($field,$numeric,true)?'num':'' ?>"><?= $escape($i===0 ? $totalLabel : ($totals[$field] ?? '—')) ?></td><?php endforeach; ?></tr><?php endif; ?>
</tbody>
</table>
<p class="report-note"><?= $serial ?> row(s) printed. <?= $escape($note) ?></p>
</main>
</body>
</html>
<?php
    exit;
}

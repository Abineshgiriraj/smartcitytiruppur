<?php
declare(strict_types=1);

/** Zone-source presentation only. All input rows must already be permission/date scoped. */
function icts_zone_source_fields(): array {
    return ['received'=>'Received','resolved'=>'Resolved','pending'=>'Pending','overdue'=>'SLA Overdue','escalated'=>'Ever Escalated','reopened'=>'Reopened'];
}
function icts_zone_source_label(string $raw): string {
    return preg_match('/[0-9]+/', $raw, $m) ? 'Zone '.(int)$m[0] : (trim($raw) !== '' ? trim($raw) : 'Unknown zone');
}
function icts_zone_source_name($raw): string {
    $name=trim((string)$raw);
    if ($name==='') return 'Unknown';
    return match (strtolower($name)) {
        'whatsapp' => 'WhatsApp',
        'collectorate whatsapp' => 'Collectorate WhatsApp',
        default => $name,
    };
}
function icts_zone_source_data(array $rows, array $emptyZones=[]): array {
    $zero=array_fill_keys(array_keys(icts_zone_source_fields()),0);
    $groups=[]; $grand=$zero;
    $addZone=static function(int $id,string $label) use (&$groups,$zero): void {
        if (!isset($groups[$id])) $groups[$id]=['id'=>$id,'label'=>icts_zone_source_label($label),'rows'=>[],'total'=>$zero];
    };
    foreach ($emptyZones as $z) $addZone((int)$z['id'],(string)$z['zone_no']);
    foreach ($rows as $row) {
        $id=(int)$row['report_zone_id']; $addZone($id,(string)$row['report_zone_no']);
        $name=icts_zone_source_name($row['report_source']??null);
        if (!isset($groups[$id]['rows'][$name])) $groups[$id]['rows'][$name]=['label'=>$name]+$zero;
        foreach ($zero as $key=>$unused) {
            $n=(int)($row[$key]??0);
            $groups[$id]['rows'][$name][$key]+=$n;
            $groups[$id]['total'][$key]+=$n;
            $grand[$key]+=$n;
        }
    }
    uasort($groups,static function(array $a,array $b): int {
        return strnatcasecmp($a['label'],$b['label']) ?: ($a['id']<=>$b['id']);
    });
    $flat=[];
    foreach ($groups as &$g) {
        uksort($g['rows'],'strnatcasecmp');
        $g['rows']=array_values($g['rows']);
        foreach ($g['rows'] as $row) $flat[]=array_replace($row,['label'=>$g['label'].' / '.$row['label']]);
    }
    unset($g);
    return ['groups'=>array_values($groups),'grand'=>$grand,'flat'=>$flat];
}
function icts_zone_source_escape($value): string {
    return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}
function icts_zone_source_tables(array $data,?array $customFields=null,bool $showSerial=true): void {
    $fields=$customFields??icts_zone_source_fields(); $esc='icts_zone_source_escape';
    $number=static function(array $r) use ($fields,$esc): void {
        foreach ($fields as $key=>$label) echo '<td class="zs-num">'.$esc((int)($r[$key]??0)).'</td>';
    };
    ?>
    <div class="zs-report">
    <?php foreach ($data['groups'] as $g): ?>
      <section class="zs-section">
        <h3 class="zs-heading"><?= $esc($g['label']) ?></h3>
        <div class="zs-scroll"><table class="zs-table">
          <thead><tr><?php if($showSerial):?><th class="zs-serial" scope="col">S.No</th><?php endif;?><th class="zs-source" scope="col">Complaint Source</th>
            <?php foreach ($fields as $label): ?><th class="zs-num" scope="col"><?= $esc($label) ?></th><?php endforeach; ?></tr></thead>
          <tbody>
          <?php foreach ($g['rows'] as $i=>$row): ?>
            <tr><?php if($showSerial):?><td class="zs-serial"><?= $i+1 ?></td><?php endif;?><td><?= $esc($row['label']) ?></td><?php $number($row); ?></tr>
          <?php endforeach; ?>
          <?php if (!$g['rows']): ?><tr><td colspan="<?= count($fields)+($showSerial?2:1) ?>">No complaints match the selected filters for this zone.</td></tr><?php endif; ?>
          <tr class="zs-total"><th scope="row" colspan="<?= $showSerial?2:1 ?>"><?= $esc($g['label']) ?> Total</th><?php $number($g['total']); ?></tr>
          </tbody>
        </table></div>
      </section>
    <?php endforeach; ?>
    <?php if (!$data['groups']): ?><p>No complaints match the selected filters.</p><?php endif; ?>
    <section class="zs-section">
      <h3 class="zs-heading">Overall Zone-wise Summary</h3>
      <div class="zs-scroll"><table class="zs-table">
        <thead><tr><th class="zs-summary-zone" scope="col">Zone</th>
        <?php foreach ($fields as $label): ?><th class="zs-num" scope="col"><?= $esc($label) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($data['groups'] as $g): ?><tr><th scope="row"><?= $esc($g['label']) ?></th><?php $number($g['total']); ?></tr><?php endforeach; ?>
        <tr class="zs-total zs-grand"><th scope="row">Grand Total</th><?php $number($data['grand']); ?></tr>
        </tbody>
      </table></div>
    </section>
    </div>
    <?php
}
function icts_zone_source_styles(): void {
    ?>
    <style>
    .zs-report{color:#182c40;font-size:inherit}
    .zs-section{margin:0 0 5mm}
    .zs-heading{font-size:1.08em;font-weight:700;margin:0;padding:7px 9px;background:#145785;color:#fff;border-radius:3px 3px 0 0}
    .zs-scroll{overflow-x:auto}
    .zs-table{width:100%;border-collapse:collapse;table-layout:fixed;background:#fff;color:#182c40}
    .zs-table th,.zs-table td{border:1px solid #b6c3cf;padding:5px;vertical-align:middle;overflow-wrap:anywhere;text-align:left}
    .zs-table thead th{background:#145785;color:#fff;font-weight:700}
    .zs-table tbody tr:nth-child(even){background:#f2f6fa}
    .zs-table .zs-serial{width:6%;text-align:center}
    .zs-table .zs-source{width:28%}
    .zs-table .zs-summary-zone{width:34%}
    .zs-table .zs-num{text-align:right;font-variant-numeric:tabular-nums}
    .zs-total th,.zs-total td{font-weight:700;background:#dbeaf5;border-top:2px solid #145785}
    .zs-grand th,.zs-grand td{background:#c8e0f1}
    @media screen and (max-width:1000px){.zs-table{min-width:680px}}
    @media print{
      .zs-section{break-inside:avoid;page-break-inside:avoid}
      .zs-heading{break-after:avoid;page-break-after:avoid}
      .zs-scroll{overflow:visible}
      .zs-table{min-width:0}
      .zs-table thead{display:table-header-group}
      .zs-table tr{break-inside:avoid;page-break-inside:avoid}
      .zs-table th,.zs-table td{padding:4px}
      .zs-report{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    }
    </style>
    <?php
}
function icts_zone_source_print(string $title,array $data,array $meta,?array $customFields=null,?string $note=null,bool $showSerial=true): never {
    $esc='icts_zone_source_escape';
    $back=$_GET; unset($back['export']);
    $backUrl='?'.http_build_query($back,'','&',PHP_QUERY_RFC3986);
    $generated=(new DateTimeImmutable('now',new DateTimeZone('Asia/Kolkata')))->format('d M Y, h:i A').' IST';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
    <title><?= $esc($title) ?> | Tiruppur City Municipal Corporation</title>
    <style>
    @page{size:A4 landscape;margin:11mm 10mm 15mm;
      @bottom-left{content:"Smart City Tiruppur - Official Report";font:8pt Arial,sans-serif;color:#334155}
      @bottom-right{content:"Page " counter(page) " of " counter(pages);font:8pt Arial,sans-serif;color:#334155}}
    *{box-sizing:border-box}body{margin:0;color:#182c40;background:#eef3f7;font:9.5pt/1.4 Arial,"Noto Sans Tamil","Nirmala UI",sans-serif}
    .print-tools{max-width:277mm;margin:16px auto;display:flex;gap:10px;align-items:center;padding:0 10px;flex-wrap:wrap}
    .print-tools button,.print-tools a{background:#175d91;color:#fff;border:1px solid #175d91;border-radius:6px;padding:9px 14px;text-decoration:none;cursor:pointer;font:600 14px Arial}
    .print-tools a{color:#175d91;background:#fff;border-color:#a7c0d5}
    .print-tools span{color:#41566b;font-size:12px}
    .sheet{width:100%;max-width:277mm;margin:0 auto 20px;background:white;padding:8mm;box-shadow:0 4px 18px #1a35551a}
    .brand{display:flex;align-items:center;justify-content:space-between;gap:5mm;padding:0 0 3mm;border-bottom:2px solid #145785}
    .brand img{width:18mm;height:18mm;object-fit:contain;flex:none}.brand-text{flex:1;text-align:center}
    .brand-text strong{display:block;font-size:14pt;line-height:1.2}.brand-text .tamil{font-size:11pt;font-weight:700}
    .brand-text small{display:block;font-size:9pt;color:#4b6177;margin-top:3px}h1{margin:4mm 0 3mm;text-align:center;font-size:15pt}
    .metadata{display:flex;flex-wrap:wrap;gap:2mm 5mm;font-size:8.5pt;padding:2mm 3mm;background:#eaf3fa;border:1px solid #c8d8e4;margin-bottom:5mm}
    .metadata span{overflow-wrap:anywhere}.report-note{font-size:8pt;color:#40566b}
    @media print{html,body{background:white!important;margin:0!important;padding:0!important}body{-webkit-print-color-adjust:exact;print-color-adjust:exact}.print-tools{display:none!important}.sheet{max-width:none;margin:0;padding:0;box-shadow:none}}
    </style>
    <?php icts_zone_source_styles(); ?>
    </head><body>
    <div class="print-tools"><a href="<?= $esc($backUrl) ?>">&#8592; Back to Reports</a><button type="button" onclick="window.print()">Print / Save PDF</button><span>Recommended: A4 landscape. Turn off browser headers and footers if they duplicate the report footer.</span></div>
    <main class="sheet">
      <div class="brand"><img src="<?= $esc(url('assets/images/trippurlogo.png')) ?>" alt="Tiruppur Corporation">
      <div class="brand-text"><div class="tamil">திருப்பூர் மாநகராட்சி</div><strong>TIRUPPUR CITY MUNICIPAL CORPORATION</strong><small>Government of Tamil Nadu · Smart City Tiruppur</small></div>
      <img src="<?= $esc(url('assets/images/tamilnadulogo.png')) ?>" alt="Government of Tamil Nadu"></div>
      <h1><?= $esc($title) ?></h1>
      <div class="metadata"><?php foreach ($meta as $key=>$value): ?><span><b><?= $esc($key) ?>:</b> <?= $esc($value) ?></span><?php endforeach; ?><span><b>Generated on:</b> <?= $esc($generated) ?></span></div>
      <?php icts_zone_source_tables($data,$customFields,$showSerial); ?>
      <p class="report-note"><?= $esc($note??"Current complaint status for registration dates. Reopened is a recorded event; Ever Escalated counts complaints with an escalation record. Zone totals and Grand Total include all matching groups. Rejected complaints are included in Received, but not in Pending or Resolved.") ?></p>
    </main></body></html>
    <?php exit;
}

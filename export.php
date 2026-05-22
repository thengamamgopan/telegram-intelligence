<?php
// frontend/export.php
require_once __DIR__ . '/includes/config.php';

$format     = $_GET['format']     ?? 'csv';
$date_from  = $_GET['date_from']  ?? '';
$date_to    = $_GET['date_to']    ?? '';
$keyword    = trim($_GET['keyword'] ?? '');
$channel    = $_GET['channel']    ?? '';
$media_type = $_GET['media_type'] ?? '';
$ids        = $_GET['ids']        ?? '';   // comma-separated message IDs for selected export

$pdo = get_pdo();

// ── Build WHERE ───────────────────────────────────────────────
$where = []; $params = [];

if ($ids) {
    $idArr = array_filter(array_map('intval', explode(',', $ids)));
    if ($idArr) {
        $ph = implode(',', array_fill(0, count($idArr), '?'));
        $where[] = "id IN ($ph)";
        $params  = array_merge($params, $idArr);
    }
} else {
    if ($date_from) { $where[] = 'message_date >= ?'; $params[] = $date_from.' 00:00:00'; }
    if ($date_to)   { $where[] = 'message_date <= ?'; $params[] = $date_to.' 23:59:59'; }
    if ($keyword)   {
        $where[] = '(message_text LIKE ? OR sender_username LIKE ? OR channel_title LIKE ?)';
        $kw = "%$keyword%"; $params = array_merge($params, [$kw,$kw,$kw]);
    }
    if ($channel)    { $where[] = 'channel_id = ?'; $params[] = $channel; }
    if ($media_type) {
        if ($media_type === 'text') $where[] = 'media_type IS NULL';
        else { $where[] = 'media_type = ?'; $params[] = $media_type; }
    }
}

$whereSQL = $where ? 'WHERE '.implode(' AND ', $where) : '';
$sql = "SELECT message_id, channel_id, channel_title, sender_id,
               sender_username, sender_name, message_text,
               media_type, media_url, views, forwards, replies,
               is_pinned, matched_keywords, message_date, scraped_at
        FROM messages $whereSQL ORDER BY message_date DESC LIMIT 20000";

$st = $pdo->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll();

// ── Fetch channel usernames for TG links ─────────────────────
$chMap = [];
foreach ($pdo->query("SELECT channel_id, username FROM channels") as $c) {
    if ($c['username']) $chMap[$c['channel_id']] = $c['username'];
}

// ════════════════════════════════════════════════
//  CSV EXPORT
// ════════════════════════════════════════════════
if ($format === 'csv') {
    $filename = 'telegram_messages_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-cache, no-store');
    echo "\xEF\xBB\xBF"; // UTF-8 BOM for Excel

    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'No.', 'Message ID', 'Date & Time', 'Channel', 'Channel ID',
        'Sender Name', 'Sender Username', 'Full Message Text',
        'Media Type', 'Media URL', 'Views', 'Forwards', 'Replies',
        'Pinned', 'Matched Keywords', 'Scraped At', 'Telegram Link'
    ]);

    foreach ($rows as $i => $r) {
        $tgLink = '';
        if (isset($chMap[$r['channel_id']])) {
            $tgLink = 'https://t.me/' . $chMap[$r['channel_id']] . '/' . $r['message_id'];
        }
        fputcsv($out, [
            $i + 1,
            $r['message_id'],
            $r['message_date'],
            $r['channel_title'],
            $r['channel_id'],
            $r['sender_name']     ?? '',
            $r['sender_username'] ?? '',
            $r['message_text']    ?? '',      // FULL TEXT — no truncation
            $r['media_type']      ?? 'text',
            $r['media_url']       ?? '',
            $r['views'],
            $r['forwards'],
            $r['replies'],
            $r['is_pinned'] ? 'Yes' : 'No',
            $r['matched_keywords'] ?? '',
            $r['scraped_at'],
            $tgLink,
        ]);
    }
    fclose($out);
    exit;
}

// ════════════════════════════════════════════════
//  PRINT-READY HTML
// ════════════════════════════════════════════════
if ($format === 'print') {
    header('Content-Type: text/html; charset=UTF-8');
    $total = count($rows);
    echo '<!DOCTYPE html><html lang="en"><head>
<meta charset="UTF-8">
<title>Telegram Export — '.h(APP_TITLE).'</title>
<style>
  @import url("https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600&family=DM+Mono:wght@400;500&display=swap");
  *{box-sizing:border-box;margin:0;padding:0}
  body{font-family:"DM Sans",sans-serif;font-size:11px;color:#1e293b;background:#fff;padding:14mm 10mm}
  .header{display:flex;justify-content:space-between;align-items:flex-end;margin-bottom:16px;padding-bottom:10px;border-bottom:2px solid #e2e8f0}
  .brand{font-size:20px;font-weight:600;color:#0f172a;letter-spacing:-.5px}
  .brand span{color:#6366f1}
  .meta{font-size:10px;color:#64748b;text-align:right;line-height:1.6}
  table{width:100%;border-collapse:collapse;margin-top:4px}
  thead tr{background:#f1f5f9}
  th{padding:7px 8px;text-align:left;font-size:9px;letter-spacing:.8px;text-transform:uppercase;color:#64748b;border-bottom:1px solid #e2e8f0;white-space:nowrap}
  td{padding:8px 8px;vertical-align:top;border-bottom:1px solid #f1f5f9;font-size:10.5px;line-height:1.55}
  tr:nth-child(even) td{background:#fafafa}
  .msg-full{color:#1e293b;max-width:360px;word-break:break-word}
  .ch{color:#6366f1;font-weight:500}
  .sender{color:#0891b2;font-size:10px}
  .tglink{color:#6366f1;text-decoration:none;font-size:10px}
  .mbadge{display:inline-block;padding:1px 6px;border-radius:3px;font-size:9px;font-weight:500}
  .mb-text{background:#ede9fe;color:#6d28d9}.mb-photo{background:#fce7f3;color:#be185d}
  .mb-video{background:#fef3c7;color:#b45309}.mb-audio{background:#dcfce7;color:#15803d}
  .mb-doc{background:#fee2e2;color:#b91c1c}
  .kw{display:inline-block;background:#fef3c7;color:#92400e;padding:1px 5px;border-radius:3px;font-size:9px;margin:1px}
  .pin{color:#f59e0b;font-size:10px}
  .num{color:#94a3b8;font-size:10px}
  .date-col{font-size:10px;color:#475569;white-space:nowrap}
  .stats-row{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:16px}
  .stat-box{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px}
  .stat-val{font-size:18px;font-weight:600;color:#0f172a}
  .stat-lbl{font-size:9px;color:#94a3b8;text-transform:uppercase;letter-spacing:.8px;margin-top:2px}
  @media print{button{display:none}.no-print{display:none}}
  .print-btn{position:fixed;top:14px;right:14px;background:#6366f1;color:#fff;border:none;
    padding:8px 20px;border-radius:8px;cursor:pointer;font-size:12px;font-weight:500;z-index:99}
</style>
</head><body>
<button class="print-btn no-print" onclick="window.print()">🖨 Print / Save PDF</button>
<div class="header">
  <div class="brand">'.h(APP_TITLE).' <span>Report</span></div>
  <div class="meta">
    Generated: '.date('Y-m-d H:i:s').'<br>
    Records: <strong>'.$total.'</strong><br>
    Filters: '.(($date_from||$date_to) ? h($date_from).'→'.h($date_to) : 'All dates').' / '.($keyword ? h($keyword) : 'No keyword').'
  </div>
</div>
<div class="stats-row">
  <div class="stat-box"><div class="stat-val">'.number_format($total).'</div><div class="stat-lbl">Messages Exported</div></div>
  <div class="stat-box"><div class="stat-val">'.number_format(array_sum(array_column($rows,'views'))).'</div><div class="stat-lbl">Total Views</div></div>
  <div class="stat-box"><div class="stat-val">'.number_format(array_sum(array_column($rows,'forwards'))).'</div><div class="stat-lbl">Total Forwards</div></div>
</div>
<table>
<thead><tr>
  <th>#</th><th>Date</th><th>Channel</th><th>Sender</th>
  <th>Full Message</th><th>Type</th><th>Views</th><th>Fwds</th><th>Keywords</th><th>Telegram</th>
</tr></thead><tbody>';

    foreach ($rows as $i => $r) {
        $tgLink = '';
        if (isset($chMap[$r['channel_id']])) {
            $tgLink = 'https://t.me/' . $chMap[$r['channel_id']] . '/' . $r['message_id'];
        }
        $mt = $r['media_type'] ?? 'text';
        $mbCls = ['text'=>'mb-text','photo'=>'mb-photo','video'=>'mb-video','audio'=>'mb-audio','document'=>'mb-doc'][$mt] ?? 'mb-text';
        $kws = '';
        if ($r['matched_keywords']) {
            foreach (explode(',', $r['matched_keywords']) as $kw)
                $kws .= '<span class="kw">'.h(trim($kw)).'</span>';
        }
        $msgFull = nl2br(h($r['message_text'] ?? '(no text)'));
        echo '<tr>
          <td class="num">'.($i+1).'</td>
          <td class="date-col">'.h(substr($r['message_date'],0,16)).'</td>
          <td><span class="ch">'.h(mb_substr($r['channel_title']??'',0,24)).'</span></td>
          <td class="sender">'.h($r['sender_username'] ? '@'.$r['sender_username'] : ($r['sender_name']??'—')).'</td>
          <td class="msg-full">'.$msgFull.'</td>
          <td><span class="mbadge '.$mbCls.'">'.h($mt).'</span></td>
          <td>'.number_format($r['views']).'</td>
          <td>'.number_format($r['forwards']).'</td>
          <td>'.$kws.'</td>
          <td>'.($tgLink ? '<a class="tglink" href="'.h($tgLink).'" target="_blank">✈ Open</a>' : '<span style="color:#cbd5e1">—</span>').'</td>
        </tr>';
    }
    echo '</tbody></table></body></html>';
    exit;
}

// ════════════════════════════════════════════════
//  PDF via mPDF
// ════════════════════════════════════════════════
if ($format === 'pdf') {
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!file_exists($autoload)) {
        die('<h2 style="font-family:sans-serif;color:#dc2626;padding:40px">
            PDF requires mPDF. Run in the frontend folder:<br><br>
            <code>composer require mpdf/mpdf</code>
        </h2>');
    }
    require_once $autoload;

    ob_start();
    $total = count($rows);
    echo '
<style>
  body{font-family:dejavusans,sans-serif;font-size:8.5pt;color:#1e293b}
  h1{font-size:14pt;color:#1e293b;margin-bottom:3pt;font-weight:600}
  .meta{font-size:8pt;color:#64748b;margin-bottom:10pt}
  .stats{display:table;width:100%;margin-bottom:10pt}
  .stat{display:table-cell;width:33%;background:#f8fafc;border:0.5pt solid #e2e8f0;padding:7pt;text-align:center}
  .sv{font-size:14pt;font-weight:600;color:#0f172a}
  .sl{font-size:7pt;color:#94a3b8;text-transform:uppercase;letter-spacing:0.5pt}
  table{width:100%;border-collapse:collapse;margin-top:4pt}
  th{background:#f1f5f9;padding:5pt 6pt;font-size:7.5pt;text-align:left;color:#475569;
     border-bottom:0.5pt solid #cbd5e1;font-weight:600}
  td{padding:6pt 6pt;vertical-align:top;border-bottom:0.3pt solid #f1f5f9;font-size:8pt;line-height:1.4}
  tr:nth-child(even) td{background:#fafafa}
  .ch{color:#6366f1;font-weight:500}
  .sn{color:#0891b2}
  .tgl{color:#6366f1}
  .pin{color:#f59e0b}
  .kw{background:#fef3c7;color:#92400e;padding:0pt 3pt;border-radius:2pt;font-size:7pt}
  .mb{padding:1pt 4pt;border-radius:2pt;font-size:7pt;font-weight:500}
  .mb-text{background:#ede9fe;color:#6d28d9}.mb-photo{background:#fce7f3;color:#be185d}
  .mb-video{background:#fef3c7;color:#b45309}.mb-doc{background:#fee2e2;color:#b91c1c}
  .mb-audio{background:#dcfce7;color:#15803d}
  .num{color:#94a3b8}
</style>
<h1>'.h(APP_TITLE).' — Export Report</h1>
<div class="meta">
  Generated: '.date('Y-m-d H:i:s').' &nbsp;|&nbsp; Records: <strong>'.$total.'</strong>
  &nbsp;|&nbsp; '.($date_from ? h($date_from).'→'.h($date_to) : 'All dates').'
  '.($keyword ? '&nbsp;|&nbsp; Keyword: <strong>'.h($keyword).'</strong>' : '').'
</div>
<table class="stats"><tr>
  <td class="stat"><div class="sv">'.number_format($total).'</div><div class="sl">Messages</div></td>
  <td class="stat"><div class="sv">'.number_format(array_sum(array_column($rows,'views'))).'</div><div class="sl">Total Views</div></td>
  <td class="stat"><div class="sv">'.number_format(array_sum(array_column($rows,'forwards'))).'</div><div class="sl">Total Forwards</div></td>
</tr></table>
<table>
<thead><tr>
  <th>#</th><th>Date / Time</th><th>Channel</th><th>Sender</th>
  <th>Full Message</th><th>Type</th><th>Views</th><th>Fwds</th><th>Keywords</th><th>TG Link</th>
</tr></thead><tbody>';

    foreach ($rows as $i => $r) {
        $tgLink = '';
        if (isset($chMap[$r['channel_id']])) {
            $tgLink = 'https://t.me/'.$chMap[$r['channel_id']].'/'.$r['message_id'];
        }
        $mt = $r['media_type'] ?? 'text';
        $mbCls = ['text'=>'mb-text','photo'=>'mb-photo','video'=>'mb-video','audio'=>'mb-audio','document'=>'mb-doc'][$mt] ?? 'mb-text';
        $kws = '';
        if ($r['matched_keywords']) {
            foreach (explode(',', $r['matched_keywords']) as $kw)
                $kws .= '<span class="kw">'.h(trim($kw)).'</span> ';
        }
        $msgFull = nl2br(h(mb_substr($r['message_text'] ?? '', 0, 500)));
        if (mb_strlen($r['message_text'] ?? '') > 500) $msgFull .= '…';

        echo '<tr>
          <td class="num">'.($i+1).'</td>
          <td style="white-space:nowrap;font-size:7.5pt">'.h(substr($r['message_date'],0,16)).'</td>
          <td style="min-width:80pt"><span class="ch">'.h(mb_substr($r['channel_title']??'',0,20)).'</span></td>
          <td style="white-space:nowrap;font-size:7.5pt" class="sn">'.h($r['sender_username'] ? '@'.$r['sender_username'] : ($r['sender_name']??'—')).'</td>
          <td style="min-width:160pt">'.$msgFull.'</td>
          <td><span class="mb '.$mbCls.'">'.h($mt).'</span></td>
          <td class="num">'.number_format($r['views']).'</td>
          <td class="num">'.number_format($r['forwards']).'</td>
          <td>'.$kws.'</td>
          <td>'.($tgLink ? '<a class="tgl" href="'.h($tgLink).'">✈ Open</a>' : '—').'</td>
        </tr>';
    }
    echo '</tbody></table>';
    $html = ob_get_clean();

    $mpdf = new \Mpdf\Mpdf([
        'mode'         => 'utf-8',
        'format'       => 'A4-L',
        'margin_top'   => 12,
        'margin_bottom'=> 12,
        'margin_left'  => 10,
        'margin_right' => 10,
        'default_font' => 'dejavusans',
    ]);
    $mpdf->SetTitle(APP_TITLE . ' Export');
    $mpdf->SetAuthor('Telegram Intelligence Dashboard');
    $mpdf->WriteHTML($html);
    $mpdf->Output('telegram_export_'.date('Ymd_His').'.pdf', 'D');
    exit;
}

http_response_code(400); echo 'Unknown format';

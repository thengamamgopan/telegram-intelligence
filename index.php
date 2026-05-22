<?php
// ════════════════════════════════════════════════════════════
//  Telegram Intelligence Dashboard — index.php (complete)
// ════════════════════════════════════════════════════════════
require_once __DIR__ . '/includes/config.php';
$pdo = get_pdo();

// ── URL inputs ───────────────────────────────────────────────
$date_from  = trim($_GET['date_from']  ?? '');
$date_to    = trim($_GET['date_to']    ?? '');
$keyword    = trim($_GET['keyword']    ?? '');
$channel    = trim($_GET['channel']    ?? '');
$media_type = trim($_GET['media_type'] ?? '');
$tab        = trim($_GET['tab']        ?? 'dashboard');
$page       = max(1, intval($_GET['page'] ?? 1));

// ── WHERE builder ────────────────────────────────────────────
$where = []; $params = [];
if ($date_from) { $where[] = 'message_date >= :df'; $params[':df'] = $date_from . ' 00:00:00'; }
if ($date_to)   { $where[] = 'message_date <= :dt'; $params[':dt'] = $date_to   . ' 23:59:59'; }
if ($keyword !== '') {
    $where[] = '(message_text LIKE :kw OR sender_username LIKE :kw2 OR sender_name LIKE :kw3 OR channel_title LIKE :kw4)';
    $params[':kw'] = $params[':kw2'] = $params[':kw3'] = $params[':kw4'] = "%$keyword%";
}
if ($channel)    { $where[] = 'channel_id = :ch'; $params[':ch'] = $channel; }
if ($media_type) {
    if ($media_type === 'text') $where[] = 'media_type IS NULL';
    else { $where[] = 'media_type = :mt'; $params[':mt'] = $media_type; }
}
$wsql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// ── Pagination ───────────────────────────────────────────────
$cs = $pdo->prepare("SELECT COUNT(*) FROM messages $wsql");
$cs->execute($params);
$total      = (int) $cs->fetchColumn();
$totalPages = max(1, ceil($total / PAGE_SIZE));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * PAGE_SIZE;

// ── Fetch rows ───────────────────────────────────────────────
$ds = $pdo->prepare("SELECT * FROM messages $wsql ORDER BY message_date DESC LIMIT :lim OFFSET :off");
foreach ($params as $k => $v) $ds->bindValue($k, $v);
$ds->bindValue(':lim', PAGE_SIZE, PDO::PARAM_INT);
$ds->bindValue(':off', $offset,   PDO::PARAM_INT);
$ds->execute();
$rows = $ds->fetchAll();

// ── Support data ─────────────────────────────────────────────
$channels   = $pdo->query("SELECT * FROM channels  ORDER BY title")->fetchAll();
$watchwords = $pdo->query("SELECT * FROM watchwords ORDER BY match_count DESC, word ASC")->fetchAll();
$stats      = $pdo->query(
    "SELECT COUNT(*) AS tm, COUNT(DISTINCT channel_id) AS tc,
     COALESCE(SUM(views),0) AS tv, COALESCE(SUM(forwards),0) AS tf,
     MAX(scraped_at) AS ls FROM messages"
)->fetch();

// channel_id → username map for TG links
$chMap = [];
foreach ($channels as $c) {
    if ($c['username']) $chMap[$c['channel_id']] = $c['username'];
}

// export query string (no page)
$exportQS = http_build_query(array_filter([
    'date_from'  => $date_from,
    'date_to'    => $date_to,
    'keyword'    => $keyword,
    'channel'    => $channel,
    'media_type' => $media_type,
]));

function plink(int $p): string {
    $q = array_merge($_GET, ['page' => $p]);
    unset($q['tab']);
    return '?' . http_build_query(array_filter($q, fn($v) => $v !== ''));
}

function media_badge(string $type): string {
    $map = [
        'text'     => ['badge-text',  '💬 Text'],
        'photo'    => ['badge-photo', '🖼 Photo'],
        'video'    => ['badge-video', '🎬 Video'],
        'audio'    => ['badge-audio', '🎵 Audio'],
        'document' => ['badge-doc',   '📄 Doc'],
    ];
    [$cls, $label] = $map[$type] ?? ['badge-other', '📎 Other'];
    return "<span class=\"badge $cls\">$label</span>";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h(APP_TITLE) ?> <?= APP_VERSION ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,300;0,9..40,400;0,9..40,500;0,9..40,600;1,9..40,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
/* ════════════════════════════════
   DESIGN TOKENS
════════════════════════════════ */
:root {
  --bg:       #f8f7f4;
  --bg2:      #ffffff;
  --bg3:      #f1efe9;
  --bg4:      #e8e5dd;
  --border:   #e4e1d8;
  --border2:  #ccc9be;
  --txt:      #1a1917;
  --txt2:     #5c5850;
  --txt3:     #948f84;
  --ink:      #2d2b28;

  --indigo:   #5b5bd6;
  --indigo-d: #4545b8;
  --indigo-l: #eeeefd;
  --indigo-m: #c7c7f8;
  --sage:     #3a7d5c;
  --sage-l:   #e8f4ee;
  --sage-m:   #a8d5bc;
  --amber:    #b45309;
  --amber-l:  #fef3c7;
  --amber-m:  #fcd34d;
  --rose:     #be185d;
  --rose-l:   #fce7f3;
  --sky:      #0369a1;
  --sky-l:    #e0f2fe;
  --sky-m:    #7dd3fc;
  --red:      #dc2626;
  --red-l:    #fee2e2;
  --red-m:    #fca5a5;

  --sh-sm: 0 1px 3px rgba(0,0,0,.06), 0 1px 2px rgba(0,0,0,.04);
  --sh:    0 4px 12px rgba(0,0,0,.07), 0 1px 3px rgba(0,0,0,.04);
  --sh-lg: 0 12px 32px rgba(0,0,0,.1), 0 4px 8px rgba(0,0,0,.05);
  --r:     10px;
  --rl:    14px;
  --font:  'DM Sans', sans-serif;
  --mono:  'DM Mono', monospace;
}

/* ════════════════════════════════
   RESET & BASE
════════════════════════════════ */
*,*::before,*::after { box-sizing:border-box; margin:0; padding:0; }
html { scroll-behavior:smooth; }
body { font-family:var(--font); background:var(--bg); color:var(--txt); font-size:14px; line-height:1.5; min-height:100vh; }
a { color:inherit; text-decoration:none; }
button { font-family:var(--font); cursor:pointer; }
input, select { font-family:var(--font); }
::-webkit-scrollbar { width:5px; height:5px; }
::-webkit-scrollbar-track { background:var(--bg); }
::-webkit-scrollbar-thumb { background:var(--border2); border-radius:3px; }

/* ════════════════════════════════
   LAYOUT
════════════════════════════════ */
.shell { display:flex; flex-direction:column; min-height:100vh; }
.main  { flex:1; padding:22px 24px; max-width:1600px; width:100%; margin:0 auto; }

/* ════════════════════════════════
   TOPBAR
════════════════════════════════ */
.topbar {
  background:var(--bg2); border-bottom:1px solid var(--border);
  padding:0 24px; height:58px;
  display:flex; align-items:center; gap:16px;
  position:sticky; top:0; z-index:200;
}
.brand { display:flex; align-items:center; gap:9px; }
.brand-mark {
  width:34px; height:34px; border-radius:9px;
  background:var(--indigo);
  display:flex; align-items:center; justify-content:center;
  font-size:16px; color:#fff; flex-shrink:0;
}
.brand-name { font-size:16px; font-weight:600; color:var(--ink); letter-spacing:-.3px; }
.brand-ver  {
  font-size:10px; color:var(--txt3); font-family:var(--mono);
  background:var(--bg3); border:1px solid var(--border);
  padding:1px 6px; border-radius:4px; margin-left:5px;
}
.topnav { display:flex; gap:2px; margin-left:20px; }
.tnav {
  padding:6px 13px; border-radius:7px; border:none; background:transparent;
  font-size:13px; color:var(--txt2); font-weight:500;
  display:flex; align-items:center; gap:6px; transition:all .15s;
}
.tnav:hover  { background:var(--bg3); color:var(--txt); }
.tnav.active { background:var(--indigo-l); color:var(--indigo); font-weight:600; }
.topbar-r { margin-left:auto; display:flex; align-items:center; gap:12px; }
.sync-txt { font-size:11px; color:var(--txt3); font-family:var(--mono); }
.live-dot {
  width:7px; height:7px; border-radius:50%; background:var(--sage);
  display:inline-block; margin-right:5px;
  animation:blink 2.5s ease-in-out infinite;
}
@keyframes blink { 0%,100%{opacity:1} 50%{opacity:.25} }

/* ════════════════════════════════
   TAB PANELS
════════════════════════════════ */
.tab-panel { display:none; animation:fadeUp .2s ease; }
.tab-panel.active { display:block; }
@keyframes fadeUp { from{opacity:0;transform:translateY(5px)} to{opacity:1;transform:none} }

/* ════════════════════════════════
   STATS ROW
════════════════════════════════ */
.stats-row { display:grid; grid-template-columns:repeat(4,1fr); gap:14px; margin-bottom:20px; }
@media(max-width:900px){ .stats-row{ grid-template-columns:1fr 1fr; } }
.stat-card {
  background:var(--bg2); border:1px solid var(--border); border-radius:var(--rl);
  padding:18px 20px; box-shadow:var(--sh-sm); position:relative; overflow:hidden;
  transition:box-shadow .2s, transform .2s;
}
.stat-card:hover { box-shadow:var(--sh); transform:translateY(-1px); }
.stat-card::after {
  content:''; position:absolute; bottom:0; left:0; right:0; height:3px;
  background:var(--acc, var(--indigo)); opacity:.6;
  border-radius:0 0 var(--rl) var(--rl);
}
.stat-card[data-a="indigo"] { --acc:var(--indigo); }
.stat-card[data-a="sage"]   { --acc:var(--sage);   }
.stat-card[data-a="amber"]  { --acc:var(--amber-m); }
.stat-card[data-a="sky"]    { --acc:var(--sky);    }
.stat-lbl { font-size:10px; letter-spacing:1.2px; text-transform:uppercase; color:var(--txt3); margin-bottom:8px; font-family:var(--mono); }
.stat-val { font-size:26px; font-weight:600; color:var(--ink); line-height:1; letter-spacing:-.5px; }
.stat-sub { font-size:11px; color:var(--txt3); margin-top:5px; }
.stat-ico { position:absolute; top:16px; right:16px; font-size:20px; opacity:.14; }

/* ════════════════════════════════
   FILTER CARD
════════════════════════════════ */
.filter-card {
  background:var(--bg2); border:1px solid var(--border); border-radius:var(--rl);
  padding:18px 22px; margin-bottom:18px; box-shadow:var(--sh-sm);
}
.card-ttl {
  font-size:10px; font-weight:600; letter-spacing:1px; text-transform:uppercase;
  color:var(--txt3); margin-bottom:14px; display:flex; align-items:center; gap:7px;
}
.card-ttl::before { content:''; width:3px; height:12px; border-radius:2px; background:var(--indigo); }
.filter-row { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; }
.fg { display:flex; flex-direction:column; gap:4px; }
.fg label { font-size:9px; color:var(--txt3); letter-spacing:.8px; text-transform:uppercase; font-family:var(--mono); }
.fi, .fs {
  background:var(--bg); border:1px solid var(--border); border-radius:8px;
  color:var(--txt); padding:8px 11px; font-size:13px;
  outline:none; transition:border-color .15s, box-shadow .15s; min-width:128px;
}
.fi:focus, .fs:focus { border-color:var(--indigo); box-shadow:0 0 0 3px rgba(91,91,214,.1); }
.fi::placeholder { color:var(--txt3); }
.fg.wide .fi { min-width:240px; }
.fs option { background:#fff; }

/* ════════════════════════════════
   BUTTONS
════════════════════════════════ */
.btn {
  display:inline-flex; align-items:center; gap:6px;
  padding:8px 16px; border-radius:8px; border:none;
  font-size:13px; font-weight:500; font-family:var(--font);
  cursor:pointer; transition:all .15s; white-space:nowrap;
}
.btn-primary { background:var(--indigo); color:#fff; }
.btn-primary:hover { background:var(--indigo-d); box-shadow:0 2px 8px rgba(91,91,214,.3); }
.btn-ghost { background:var(--bg3); color:var(--txt2); border:1px solid var(--border); }
.btn-ghost:hover { border-color:var(--border2); color:var(--txt); }
.btn-sage  { background:var(--sage-l); color:var(--sage); border:1px solid var(--sage-m); }
.btn-sage:hover  { background:#d4eedd; }
.btn-amber { background:var(--amber-l); color:var(--amber); border:1px solid var(--amber-m); }
.btn-amber:hover { background:#fde68a; }
.btn-rose  { background:var(--rose-l); color:var(--rose); border:1px solid #f9a8d4; }
.btn-rose:hover  { background:#fbcfe8; }
.btn-danger { background:var(--red-l); color:var(--red); border:1px solid var(--red-m); }
.btn-danger:hover { background:#fecaca; }
.btn-sm { padding:5px 12px; font-size:12px; }
.btn-xs { padding:3px 9px; font-size:11px; }

/* ════════════════════════════════
   ACTION BAR
════════════════════════════════ */
.action-bar { display:flex; flex-wrap:wrap; align-items:center; gap:8px; margin-bottom:14px; }
.result-count { margin-left:auto; font-size:12px; color:var(--txt3); font-family:var(--mono); }
.result-count strong { color:var(--indigo); }
.sel-badge {
  background:var(--indigo-l); color:var(--indigo);
  border:1px solid var(--indigo-m); border-radius:6px;
  padding:4px 12px; font-size:12px; font-weight:500; display:none;
}
.sel-badge.show { display:inline-flex; align-items:center; gap:5px; }

/* ════════════════════════════════
   MESSAGE TABLE
════════════════════════════════ */
.table-card {
  background:var(--bg2); border:1px solid var(--border); border-radius:var(--rl);
  overflow:hidden; box-shadow:var(--sh-sm);
}
.thead {
  display:grid;
  grid-template-columns: 42px 28px 128px 148px 1fr 118px 68px 76px 90px;
  background:var(--bg3); border-bottom:1px solid var(--border); padding:0 16px;
}
.th {
  padding:10px 8px; font-size:9px; font-family:var(--mono);
  letter-spacing:1.5px; text-transform:uppercase; color:var(--txt3);
  border-right:1px solid var(--border);
}
.th:last-child { border-right:none; }
.mrow {
  display:grid;
  grid-template-columns: 42px 28px 128px 148px 1fr 118px 68px 76px 90px;
  padding:0 16px; border-bottom:1px solid var(--bg3);
  transition:background .1s; animation:rowIn .25s ease both;
}
@keyframes rowIn { from{opacity:0;transform:translateY(4px)} to{opacity:1;transform:none} }
.mrow:last-child  { border-bottom:none; }
.mrow:hover       { background:#faf9f7; }
.mrow.row-sel     { background:var(--indigo-l); }
.td {
  padding:12px 8px; font-size:12px; color:var(--txt);
  border-right:1px solid var(--bg3);
  display:flex; align-items:flex-start; overflow:hidden;
}
.td:last-child { border-right:none; }
.td.c { align-items:center; justify-content:center; }
.td.top { align-items:flex-start; }
input[type=checkbox] { accent-color:var(--indigo); cursor:pointer; }

.rn  { font-size:10px; color:var(--txt3); font-family:var(--mono); }
.dcl { flex-direction:column; gap:1px; }
.dd  { font-size:11px; color:var(--txt); font-weight:500; font-family:var(--mono); }
.dt  { font-size:10px; color:var(--txt3); font-family:var(--mono); }
.ccl { flex-direction:column; gap:2px; overflow:hidden; }
.cn  { font-size:11px; font-weight:500; color:var(--indigo); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.cid { font-size:9px; color:var(--txt3); font-family:var(--mono); }
.scl { flex-direction:column; gap:2px; overflow:hidden; }
.sn  { font-size:11px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.sh  { font-size:10px; color:var(--sky); }
.mcl { flex-direction:column; gap:5px; cursor:pointer; }
.me  {
  font-size:12px; line-height:1.5; color:var(--txt);
  display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical;
  overflow:hidden; word-break:break-word;
}
.me.empty { color:var(--txt3); font-style:italic; }
.mmr { display:flex; gap:5px; flex-wrap:wrap; align-items:center; }

/* badges */
.badge { display:inline-flex; align-items:center; gap:3px; padding:2px 7px; border-radius:4px; font-size:10px; font-weight:500; }
.badge-text  { background:var(--indigo-l); color:var(--indigo); }
.badge-photo { background:var(--rose-l);   color:var(--rose);   }
.badge-video { background:var(--amber-l);  color:var(--amber);  }
.badge-audio { background:var(--sage-l);   color:var(--sage);   }
.badge-doc   { background:var(--sky-l);    color:var(--sky);    }
.badge-other { background:var(--bg3);      color:var(--txt2);   }
.badge-pin   { background:var(--amber-l);  color:var(--amber);  }
.badge-kw    { background:var(--amber-l);  color:var(--amber);  font-size:9px; }

.snum { font-size:12px; color:var(--txt2); font-family:var(--mono); }
.tg-btn {
  display:inline-flex; align-items:center; gap:4px;
  padding:4px 10px; border-radius:6px;
  background:var(--indigo-l); border:1px solid var(--indigo-m);
  color:var(--indigo); font-size:10px; font-weight:500; font-family:var(--mono);
  cursor:pointer; transition:all .15s; opacity:.65; white-space:nowrap;
}
.mrow:hover .tg-btn { opacity:1; }
.tg-btn:hover { background:var(--indigo-m); box-shadow:0 2px 6px rgba(91,91,214,.2); }
.tg-none { font-size:10px; color:var(--txt3); }

.empty-state { padding:72px 20px; text-align:center; }
.empty-state .ei { font-size:44px; margin-bottom:12px; opacity:.4; }
.empty-state .et { font-size:16px; font-weight:500; color:var(--txt2); margin-bottom:6px; }
.empty-state .es { font-size:12px; color:var(--txt3); }

/* ════════════════════════════════
   PAGINATION
════════════════════════════════ */
.pager { display:flex; justify-content:center; gap:5px; margin-top:18px; flex-wrap:wrap; }
.pager a, .pager span {
  min-width:34px; height:34px;
  display:inline-flex; align-items:center; justify-content:center;
  border-radius:7px; font-size:12px; font-family:var(--mono);
  background:var(--bg2); border:1px solid var(--border); color:var(--txt2);
  transition:all .12s;
}
.pager a:hover { border-color:var(--indigo); color:var(--indigo); }
.pager .cur    { background:var(--indigo); color:#fff; border-color:var(--indigo); font-weight:600; }
.pager .dis    { opacity:.3; pointer-events:none; }

/* ════════════════════════════════
   CONFIG CARDS
════════════════════════════════ */
.cfg-grid { display:grid; grid-template-columns:1fr 1fr; gap:18px; margin-bottom:18px; }
@media(max-width:820px){ .cfg-grid{ grid-template-columns:1fr; } }

.cfg-card { background:var(--bg2); border:1px solid var(--border); border-radius:var(--rl); overflow:hidden; box-shadow:var(--sh-sm); }
.cfg-head {
  padding:14px 20px; border-bottom:1px solid var(--border);
  background:var(--bg3); display:flex; align-items:center; justify-content:space-between;
}
.cfg-title { font-size:13px; font-weight:600; color:var(--ink); }
.cfg-badge { font-size:10px; color:var(--txt3); font-family:var(--mono); background:var(--bg4); padding:2px 8px; border-radius:10px; }
.cfg-body  { padding:18px 20px; }

/* add-item row */
.add-row {
  display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap;
  padding-bottom:14px; border-bottom:1px solid var(--border); margin-bottom:0;
}
.ig { display:flex; flex-direction:column; gap:4px; flex:1; min-width:0; }
.ig label { font-size:9px; color:var(--txt3); letter-spacing:.8px; text-transform:uppercase; font-family:var(--mono); }
.ig input, .ig select {
  background:var(--bg); border:1px solid var(--border); border-radius:8px;
  color:var(--txt); padding:8px 10px; font-size:12px; outline:none; width:100%;
}
.ig input:focus, .ig select:focus { border-color:var(--indigo); box-shadow:0 0 0 3px rgba(91,91,214,.1); }
.ig input::placeholder { color:var(--txt3); }
.color-pick { width:38px; height:36px; padding:2px; border-radius:8px; border:1px solid var(--border); cursor:pointer; background:var(--bg); }

/* ── Multi-select checkbox ── */
.cb-wrap { position:relative; width:16px; height:16px; flex-shrink:0; }
.cb-wrap input[type=checkbox] { position:absolute; inset:0; opacity:0; cursor:pointer; width:100%; height:100%; margin:0; z-index:2; }
.cb-box  { position:absolute; inset:0; border-radius:4px; border:1.5px solid var(--border2); background:var(--bg); transition:all .12s; }
.cb-wrap input:checked~.cb-box,
.cb-wrap input:indeterminate~.cb-box { background:var(--indigo); border-color:var(--indigo); }
.cb-wrap:hover .cb-box { border-color:var(--indigo); }
.cb-chk { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; pointer-events:none; opacity:0; z-index:1; }
.cb-chk svg { width:10px; height:10px; stroke:#fff; stroke-width:2.5; fill:none; }
.cb-wrap input:checked~.cb-chk,
.cb-wrap input:indeterminate~.cb-chk { opacity:1; }

/* ── Select-all / quick-select row ── */
.sel-all-row {
  display:flex; align-items:center; gap:8px; flex-wrap:wrap;
  padding:8px 4px; margin-bottom:4px; border-bottom:1px solid var(--border);
}
.sel-all-row > label {
  font-size:11px; color:var(--txt2);
  display:flex; align-items:center; gap:7px;
  cursor:pointer; user-select:none;
}
.sel-divider { width:1px; height:14px; background:var(--border); margin:0 2px; }
.quick-btns  { display:flex; gap:4px; flex-wrap:wrap; }
.qbtn {
  padding:2px 8px; border-radius:5px; border:1px solid var(--border);
  background:var(--bg3); font-size:10px; color:var(--txt2);
  cursor:pointer; font-family:var(--mono); transition:all .12s;
}
.qbtn:hover { border-color:var(--border2); color:var(--ink); background:var(--bg4); }

/* ── Bulk action bar ── */
.bulk-bar {
  display:flex; align-items:center; gap:7px; flex-wrap:wrap;
  padding:8px 12px; border-radius:8px;
  background:var(--indigo-l); border:1px solid var(--indigo-m);
  margin-bottom:10px; transition:all .15s;
}
.bulk-bar.hidden { display:none; }
.bulk-lbl { font-size:11px; color:var(--indigo); font-weight:600; font-family:var(--mono); flex:1; }
.bulk-lbl .sel-n { background:var(--indigo); color:#fff; border-radius:4px; padding:1px 6px; font-size:10px; margin-right:4px; }

/* ── List items ── */
.list-section { max-height:300px; overflow-y:auto; margin:4px -4px 0; padding:0 4px; }
.list-item {
  display:flex; align-items:center; gap:10px;
  padding:9px 6px; border-radius:7px; transition:background .1s; cursor:pointer;
}
.list-item:hover   { background:var(--bg3); }
.list-item.li-sel  { background:var(--indigo-l); }
.li-info { flex:1; min-width:0; }
.li-name {
  font-size:12px; font-weight:500; color:var(--ink);
  display:flex; align-items:center; gap:5px; overflow:hidden;
}
.li-name-t  { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.li-handle  { font-size:10px; color:var(--sky); flex-shrink:0; }
.li-sub     { font-size:10px; color:var(--txt3); margin-top:2px; display:flex; align-items:center; gap:5px; flex-wrap:wrap; }
.li-actions { display:flex; align-items:center; gap:5px; flex-shrink:0; opacity:0; transition:opacity .12s; }
.list-item:hover .li-actions { opacity:1; }
.li-disabled-tag { font-size:9px; color:var(--amber); font-family:var(--mono); }
.li-inactive-tag { font-size:9px; color:var(--amber); font-family:var(--mono); }

/* toggle switch */
.toggle-wrap  { position:relative; width:34px; height:19px; flex-shrink:0; }
.toggle-input { position:absolute; opacity:0; width:100%; height:100%; cursor:pointer; z-index:3; margin:0; }
.toggle-track { position:absolute; inset:0; border-radius:10px; background:var(--border2); transition:background .2s; }
.toggle-input:checked ~ .toggle-track { background:var(--sage); }
.toggle-thumb {
  position:absolute; top:2px; left:2px; width:15px; height:15px;
  border-radius:50%; background:#fff; box-shadow:0 1px 3px rgba(0,0,0,.15);
  transition:left .2s; pointer-events:none; z-index:1;
}
.toggle-input:checked ~ .toggle-thumb { left:17px; }

.kw-dot  { width:9px; height:9px; border-radius:50%; flex-shrink:0; }
.kw-cat  { font-size:9px; padding:1px 6px; border-radius:10px; background:var(--bg3); color:var(--txt3); border:1px solid var(--border); font-family:var(--mono); }
.kw-hits { font-size:9px; color:var(--txt3); font-family:var(--mono); background:var(--bg4); padding:1px 5px; border-radius:3px; }

/* ════════════════════════════════
   SETTINGS / LOG
════════════════════════════════ */
.settings-grid { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
@media(max-width:600px){ .settings-grid{ grid-template-columns:1fr; } }
.setting-item { display:flex; flex-direction:column; gap:5px; }
.setting-item label { font-size:11px; color:var(--txt2); font-weight:500; }
.setting-item select,
.setting-item input[type=number] {
  background:var(--bg); border:1px solid var(--border); border-radius:8px;
  color:var(--txt); padding:8px 11px; font-size:13px; outline:none;
  transition:border-color .15s, box-shadow .15s;
}
.setting-item select:focus,
.setting-item input:focus { border-color:var(--indigo); box-shadow:0 0 0 3px rgba(91,91,214,.1); }
.setting-item select.changed,
.setting-item input.changed { border-color:var(--amber); box-shadow:0 0 0 3px rgba(180,83,9,.08); background:var(--amber-l); }
.setting-hint { font-size:10px; color:var(--txt3); }
.save-bar { margin-top:18px; padding-top:14px; border-top:1px solid var(--border); display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
.save-fb  { font-size:12px; color:var(--sage); display:none; }
.save-fb.show { display:block; }
.unsaved-badge { display:none; font-size:11px; font-weight:500; font-family:var(--mono); background:var(--amber-l); color:var(--amber); border:1px solid var(--amber-m); padding:3px 10px; border-radius:5px; }
.unsaved-badge.show { display:inline-flex; align-items:center; gap:5px; }
.cfg-save-banner { display:none; background:var(--amber-l); border:1px solid var(--amber-m); border-radius:var(--r); padding:12px 18px; margin-bottom:18px; align-items:center; gap:12px; flex-wrap:wrap; }
.cfg-save-banner.show { display:flex; }
.cfg-save-banner .csb-msg { font-size:13px; color:var(--amber); flex:1; font-weight:500; }
.cfg-saved-flash { display:none; background:var(--sage-l); border:1px solid var(--sage-m); border-radius:var(--r); padding:12px 18px; margin-bottom:18px; align-items:center; gap:10px; }
.cfg-saved-flash.show { display:flex; }
.cfg-saved-flash .csf-msg { font-size:13px; color:var(--sage); font-weight:500; flex:1; }

.log-table { width:100%; border-collapse:collapse; font-size:12px; }
.log-table th { padding:8px 10px; text-align:left; font-size:10px; letter-spacing:1px; text-transform:uppercase; color:var(--txt3); border-bottom:1px solid var(--border); font-family:var(--mono); white-space:nowrap; }
.log-table td { padding:9px 10px; border-bottom:1px solid var(--bg3); color:var(--txt); vertical-align:middle; }
.log-table tr:last-child td { border-bottom:none; }
.log-table tr:hover td { background:var(--bg3); }
.log-ok  { color:var(--sage); font-weight:500; }
.log-err { color:var(--red);  font-weight:500; }

/* ════════════════════════════════
   TOAST
════════════════════════════════ */
.toast {
  position:fixed; bottom:24px; right:24px; z-index:999;
  background:var(--ink); color:#fff; padding:11px 18px; border-radius:10px;
  font-size:13px; box-shadow:var(--sh-lg);
  transform:translateY(80px); opacity:0; transition:all .25s ease;
  pointer-events:none;
}
.toast.show { transform:none; opacity:1; }

/* ════════════════════════════════
   MODAL
════════════════════════════════ */
.modal-bg {
  display:none; position:fixed; inset:0;
  background:rgba(15,12,8,.52); backdrop-filter:blur(6px);
  z-index:500; align-items:center; justify-content:center; padding:20px;
}
.modal-bg.open { display:flex; }
.modal {
  background:var(--bg2); border:1px solid var(--border); border-radius:var(--rl);
  max-width:660px; width:100%; max-height:86vh; overflow-y:auto;
  box-shadow:var(--sh-lg); animation:mIn .2s ease;
}
@keyframes mIn { from{opacity:0;transform:scale(.97)} to{opacity:1;transform:none} }
.modal-hd {
  padding:20px 22px 14px; border-bottom:1px solid var(--border);
  display:flex; align-items:flex-start; gap:12px;
}
.modal-ttl { font-size:16px; font-weight:600; color:var(--ink); word-break:break-word; }
.modal-sub { font-size:12px; color:var(--indigo); margin-top:3px; }
.modal-x   { width:30px; height:30px; border-radius:7px; background:var(--bg3); border:1px solid var(--border); color:var(--txt2); font-size:14px; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.modal-x:hover { border-color:var(--border2); color:var(--txt); }
.modal-meta { display:flex; flex-wrap:wrap; gap:10px; padding:12px 22px; border-bottom:1px solid var(--border); background:var(--bg3); }
.mm-item { display:flex; align-items:center; gap:5px; font-size:11px; color:var(--txt2); }
.mm-item strong { color:var(--txt); }
.modal-body { padding:18px 22px; }
.modal-text { white-space:pre-wrap; word-break:break-word; font-size:13px; line-height:1.7; color:var(--txt); }
.modal-foot { padding:14px 22px; border-top:1px solid var(--border); display:flex; gap:8px; align-items:center; }
</style>
</head>
<body>
<div class="shell">

<!-- ══════════════════════════════════
     TOP BAR
══════════════════════════════════ -->
<header class="topbar">
  <div class="brand">
    <div class="brand-mark">📡</div>
    <span class="brand-name"><?= h(APP_TITLE) ?></span>
    <span class="brand-ver">v<?= APP_VERSION ?></span>
  </div>

  <nav class="topnav">
    <button class="tnav <?= $tab==='dashboard'?'active':'' ?>" onclick="switchTab('dashboard')">📊 Dashboard</button>
    <button class="tnav <?= $tab==='config'   ?'active':'' ?>" onclick="switchTab('config')">⚙️ Configuration</button>
    <button class="tnav <?= $tab==='log'      ?'active':'' ?>" onclick="switchTab('log')">📋 Scrape Log</button>
  </nav>

  <div class="topbar-r">
    <?php if (!empty($stats['ls'])): ?>
    <span class="sync-txt"><span class="live-dot"></span>synced <?= h(substr($stats['ls'],0,16)) ?></span>
    <?php endif; ?>
  </div>
</header>

<div class="main">

<!-- ══════════════════════════════════
     DASHBOARD TAB
══════════════════════════════════ -->
<div class="tab-panel <?= $tab==='dashboard'?'active':'' ?>" id="tab-dashboard">

  <!-- Stats -->
  <div class="stats-row">
    <div class="stat-card" data-a="indigo">
      <div class="stat-ico">💬</div>
      <div class="stat-lbl">Messages</div>
      <div class="stat-val"><?= number_format($stats['tm'] ?? 0) ?></div>
      <div class="stat-sub">total scraped</div>
    </div>
    <div class="stat-card" data-a="sage">
      <div class="stat-ico">📡</div>
      <div class="stat-lbl">Channels</div>
      <div class="stat-val"><?= number_format($stats['tc'] ?? 0) ?></div>
      <div class="stat-sub">monitored</div>
    </div>
    <div class="stat-card" data-a="amber">
      <div class="stat-ico">👁</div>
      <div class="stat-lbl">Views</div>
      <div class="stat-val"><?php
        $tv = $stats['tv'] ?? 0;
        echo $tv > 999999 ? number_format($tv / 1000000, 1) . 'M' : number_format($tv);
      ?></div>
      <div class="stat-sub">cumulative</div>
    </div>
    <div class="stat-card" data-a="sky">
      <div class="stat-ico">🔍</div>
      <div class="stat-lbl">Results</div>
      <div class="stat-val"><?= number_format($total) ?></div>
      <div class="stat-sub">current filter</div>
    </div>
  </div>

  <!-- Filters -->
  <div class="filter-card">
    <div class="card-ttl">Filters</div>
    <form method="GET" action="">
      <input type="hidden" name="tab" value="dashboard">
      <div class="filter-row">
        <div class="fg">
          <label>From date</label>
          <input class="fi" type="date" name="date_from" value="<?= h($date_from) ?>">
        </div>
        <div class="fg">
          <label>To date</label>
          <input class="fi" type="date" name="date_to" value="<?= h($date_to) ?>">
        </div>
        <div class="fg wide">
          <label>Keyword / phrase</label>
          <input class="fi" type="text" name="keyword"
            placeholder="Search messages, senders, channels…" value="<?= h($keyword) ?>">
        </div>
        <div class="fg">
          <label>Channel</label>
          <select class="fs" name="channel">
            <option value="">All channels</option>
            <?php foreach ($channels as $c): ?>
            <option value="<?= h($c['channel_id']) ?>" <?= $channel == $c['channel_id'] ? 'selected' : '' ?>>
              <?= h($c['title'] ?? $c['username']) ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="fg">
          <label>Media type</label>
          <select class="fs" name="media_type">
            <option value="">All types</option>
            <option value="text"     <?= $media_type==='text'    ?'selected':'' ?>>💬 Text</option>
            <option value="photo"    <?= $media_type==='photo'   ?'selected':'' ?>>🖼 Photo</option>
            <option value="video"    <?= $media_type==='video'   ?'selected':'' ?>>🎬 Video</option>
            <option value="audio"    <?= $media_type==='audio'   ?'selected':'' ?>>🎵 Audio</option>
            <option value="document" <?= $media_type==='document'?'selected':'' ?>>📄 Doc</option>
          </select>
        </div>
        <div style="display:flex;gap:7px;align-items:flex-end">
          <button type="submit" class="btn btn-primary">Filter</button>
          <a href="?tab=dashboard" class="btn btn-ghost">Clear</a>
        </div>
      </div>
    </form>
  </div>

  <!-- Action bar -->
  <div class="action-bar">
    <button class="btn btn-sage btn-sm" onclick="exportSelected('csv')">⬇ CSV Export</button>
    <button class="btn btn-amber btn-sm" onclick="exportSelected('print')">🖨 Print</button>
    <button class="btn btn-rose btn-sm" onclick="exportSelected('pdf')">📄 PDF</button>
    <button class="btn btn-ghost btn-sm" onclick="selectAllRows()">☑ Select all</button>
    <button class="btn btn-ghost btn-sm" onclick="clearSelRows()">☐ Clear</button>
    <span class="sel-badge" id="sel-badge">0 selected</span>
    <div class="result-count">
      <strong><?= number_format($total) ?></strong> record<?= $total !== 1 ? 's' : '' ?>
      &nbsp;·&nbsp; page <?= $page ?> / <?= $totalPages ?>
    </div>
  </div>

  <!-- Table -->
  <div class="table-card">
    <div class="thead">
      <div class="th">#</div>
      <div class="th" style="text-align:center">
        <input type="checkbox" id="chk-all" onchange="toggleAllRows(this)" title="Select all" style="width:13px;height:13px">
      </div>
      <div class="th">Date / Time</div>
      <div class="th">Channel</div>
      <div class="th">Message</div>
      <div class="th">Sender</div>
      <div class="th" style="text-align:center">Views</div>
      <div class="th" style="text-align:center">Fwds</div>
      <div class="th" style="text-align:center">Open TG</div>
    </div>

    <?php if (empty($rows)): ?>
    <div class="empty-state">
      <div class="ei">📭</div>
      <div class="et">No messages found</div>
      <div class="es">Adjust your filters, or add channels in Configuration and run the scraper.</div>
    </div>
    <?php endif; ?>

    <?php foreach ($rows as $i => $r):
      $tgUrl = '';
      if (isset($chMap[$r['channel_id']])) {
          $tgUrl = 'https://t.me/' . $chMap[$r['channel_id']] . '/' . $r['message_id'];
      }
      $mt      = $r['media_type'] ?? 'text';
      $excerpt = mb_substr($r['message_text'] ?? '', 0, 130);
      $hasMore = mb_strlen($r['message_text'] ?? '') > 130;
      $d       = $r['message_date'];
      $delay   = min($i * 20, 300);
      $rowData = json_encode([
          'id'              => $r['id'],
          'message_id'      => $r['message_id'],
          'channel_title'   => $r['channel_title'],
          'channel_id'      => $r['channel_id'],
          'sender_username' => $r['sender_username'],
          'sender_name'     => $r['sender_name'],
          'message_text'    => $r['message_text'],
          'media_type'      => $r['media_type'],
          'views'           => $r['views'],
          'forwards'        => $r['forwards'],
          'replies'         => $r['replies'],
          'is_pinned'       => $r['is_pinned'],
          'matched_keywords'=> $r['matched_keywords'],
          'message_date'    => $r['message_date'],
          'tg_url'          => $tgUrl,
      ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    ?>
    <div class="mrow" id="row-<?= $r['id'] ?>" style="animation-delay:<?= $delay ?>ms">

      <div class="td c">
        <span class="rn"><?= $offset + $i + 1 ?></span>
      </div>

      <div class="td c">
        <input type="checkbox" class="row-chk" value="<?= $r['id'] ?>"
          style="width:13px;height:13px" onchange="updateRowSel()">
      </div>

      <div class="td dcl">
        <span class="dd"><?= h(substr($d, 0, 10)) ?></span>
        <span class="dt"><?= h(substr($d, 11, 8)) ?></span>
      </div>

      <div class="td ccl">
        <span class="cn"><?= h(mb_substr($r['channel_title'] ?? '—', 0, 22)) ?></span>
        <span class="cid"><?= h($r['channel_id']) ?></span>
      </div>

      <div class="td mcl top" onclick="openModal(<?= $r['id'] ?>, <?= $rowData ?>)">
        <div class="me <?= ($excerpt === '') ? 'empty' : '' ?>">
          <?= ($excerpt !== '') ? nl2br(h($excerpt)) . ($hasMore ? '…' : '') : '(media / no text)' ?>
        </div>
        <div class="mmr">
          <?= media_badge($mt) ?>
          <?php if ($r['is_pinned']): ?>
          <span class="badge badge-pin">📌 pinned</span>
          <?php endif; ?>
          <?php if ($r['matched_keywords']): ?>
            <?php foreach (array_slice(explode(',', $r['matched_keywords']), 0, 3) as $kw): ?>
            <span class="badge badge-kw">🔍 <?= h(trim($kw)) ?></span>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

      <div class="td scl">
        <?php if ($r['sender_name']): ?>
        <span class="sn"><?= h(mb_substr($r['sender_name'], 0, 20)) ?></span>
        <?php endif; ?>
        <?php if ($r['sender_username']): ?>
        <span class="sh">@<?= h($r['sender_username']) ?></span>
        <?php endif; ?>
        <?php if (!$r['sender_name'] && !$r['sender_username']): ?>
        <span style="color:var(--txt3)">—</span>
        <?php endif; ?>
      </div>

      <div class="td c">
        <span class="snum"><?= number_format($r['views'] ?? 0) ?></span>
      </div>

      <div class="td c">
        <span class="snum"><?= number_format($r['forwards'] ?? 0) ?></span>
      </div>

      <div class="td c">
        <?php if ($tgUrl): ?>
        <a href="<?= h($tgUrl) ?>" target="_blank" rel="noopener"
           class="tg-btn" onclick="event.stopPropagation()">✈ View</a>
        <?php else: ?>
        <span class="tg-none">private</span>
        <?php endif; ?>
      </div>

    </div>
    <?php endforeach; ?>
  </div><!-- /table-card -->

  <!-- Pagination -->
  <?php if ($totalPages > 1): ?>
  <div class="pager">
    <?php if ($page > 1): ?>
      <a href="<?= plink(1) ?>">«</a>
      <a href="<?= plink($page - 1) ?>">‹</a>
    <?php else: ?>
      <span class="dis">«</span><span class="dis">‹</span>
    <?php endif; ?>
    <?php
    $s = max(1, $page - 3); $e = min($totalPages, $page + 3);
    if ($s > 1) echo '<span class="dis">…</span>';
    for ($p = $s; $p <= $e; $p++)
        echo '<a href="' . plink($p) . '" class="' . ($p === $page ? 'cur' : '') . '">' . $p . '</a>';
    if ($e < $totalPages) echo '<span class="dis">…</span>';
    ?>
    <?php if ($page < $totalPages): ?>
      <a href="<?= plink($page + 1) ?>">›</a>
      <a href="<?= plink($totalPages) ?>">»</a>
    <?php else: ?>
      <span class="dis">›</span><span class="dis">»</span>
    <?php endif; ?>
  </div>
  <?php endif; ?>

</div><!-- /dashboard tab -->


<!-- ══════════════════════════════════
     CONFIGURATION TAB
══════════════════════════════════ -->
<div class="tab-panel <?= $tab==='config'?'active':'' ?>" id="tab-config">

  <div class="cfg-grid">

    <!-- ── CHANNELS ──────────────────────────────────────── -->
    <div class="cfg-card">
      <div class="cfg-head">
        <div class="cfg-title">📡 Channels to Monitor</div>
        <span class="cfg-badge" id="ch-count"><?= count($channels) ?> channels</span>
      </div>
      <div class="cfg-body">

        <!-- Add channel -->
        <div class="add-row">
          <div class="ig">
            <label>Username (without @)</label>
            <input type="text" id="new-ch-user" placeholder="e.g. technewspk">
          </div>
          <div class="ig">
            <label>Display name</label>
            <input type="text" id="new-ch-title" placeholder="TechNews PK">
          </div>
          <button class="btn btn-primary btn-sm" onclick="addChannel()">+ Add</button>
        </div>

        <!-- Select-all row -->
        <div class="sel-all-row">
          <label>
            <div class="cb-wrap" id="ch-master-wrap">
              <input type="checkbox" id="ch-master" onchange="chMasterToggle(this)">
              <div class="cb-box"></div>
              <div class="cb-chk">
                <svg viewBox="0 0 12 12"><polyline points="2,6 5,9 10,3"/></svg>
              </div>
            </div>
            Select all
          </label>
          <div class="sel-divider"></div>
          <div class="quick-btns">
            <button class="qbtn" onclick="chSelectAll()">All</button>
            <button class="qbtn" onclick="chSelectNone()">None</button>
            <button class="qbtn" onclick="chSelectEnabled()">Enabled</button>
            <button class="qbtn" onclick="chSelectDisabled()">Disabled</button>
          </div>
        </div>

        <!-- Bulk action bar -->
        <div class="bulk-bar hidden" id="ch-bulk">
          <div class="bulk-lbl">
            <span class="sel-n" id="ch-sel-n">0</span> channels selected
          </div>
          <button class="btn btn-sage btn-xs"   onclick="chBulkEnable()">✓ Enable</button>
          <button class="btn btn-amber btn-xs"  onclick="chBulkDisable()">⊘ Disable</button>
          <button class="btn btn-danger btn-xs" onclick="chBulkDelete()">✕ Delete</button>
          <button class="btn btn-ghost btn-xs"  onclick="chSelectNone()">Cancel</button>
        </div>

        <!-- Channel list -->
        <div class="list-section" id="channel-list">
          <?php foreach ($channels as $c): ?>
          <div class="list-item" id="chitem-<?= $c['id'] ?>"
               data-id="<?= $c['id'] ?>"
               data-enabled="<?= $c['scrape_enabled'] ? 1 : 0 ?>"
               onclick="chRowClick(<?= $c['id'] ?>, event)">
            <!-- checkbox -->
            <div class="cb-wrap">
              <input type="checkbox" class="ch-chk" data-id="<?= $c['id'] ?>"
                onclick="event.stopPropagation()" onchange="chCheckChange()">
              <div class="cb-box"></div>
              <div class="cb-chk"><svg viewBox="0 0 12 12"><polyline points="2,6 5,9 10,3"/></svg></div>
            </div>
            <!-- enable toggle -->
            <label class="toggle-wrap" onclick="event.stopPropagation()">
              <input type="checkbox" class="toggle-input ch-tog" data-id="<?= $c['id'] ?>"
                <?= $c['scrape_enabled'] ? 'checked' : '' ?>
                onchange="toggleChannel(<?= $c['id'] ?>, this.checked)">
              <div class="toggle-track"></div>
              <div class="toggle-thumb"></div>
            </label>
            <!-- info -->
            <div class="li-info">
              <div class="li-name">
                <span class="li-name-t"><?= h($c['title'] ?? $c['username']) ?></span>
                <?php if ($c['username']): ?>
                <span class="li-handle">@<?= h($c['username']) ?></span>
                <?php endif; ?>
              </div>
              <div class="li-sub">
                <span>ID: <?= h($c['channel_id']) ?></span>
                <?php if ($c['member_count'] > 0): ?>
                <span>· <?= number_format($c['member_count']) ?> members</span>
                <?php endif; ?>
                <?php if (!$c['scrape_enabled']): ?>
                <span class="li-disabled-tag">disabled</span>
                <?php endif; ?>
              </div>
            </div>
            <!-- delete -->
            <div class="li-actions">
              <button class="btn btn-danger btn-xs"
                onclick="event.stopPropagation(); deleteChannel(<?= $c['id'] ?>)">✕</button>
            </div>
          </div>
          <?php endforeach; ?>
          <?php if (empty($channels)): ?>
          <div id="ch-empty" style="text-align:center;padding:28px;color:var(--txt3);font-size:13px">
            No channels added yet
          </div>
          <?php endif; ?>
        </div>

      </div>
    </div><!-- /channels card -->


    <!-- ── WATCHWORDS ────────────────────────────────────── -->
    <div class="cfg-card">
      <div class="cfg-head">
        <div class="cfg-title">🔍 Watchwords</div>
        <span class="cfg-badge" id="kw-count"><?= count($watchwords) ?> words</span>
      </div>
      <div class="cfg-body">

        <!-- Add watchword -->
        <div class="add-row">
          <div class="ig">
            <label>Keyword / phrase</label>
            <input type="text" id="new-kw-word" placeholder="e.g. breaking news">
          </div>
          <div class="ig" style="max-width:110px">
            <label>Category</label>
            <input type="text" id="new-kw-cat" value="general" placeholder="general">
          </div>
          <div>
            <label style="font-size:9px;color:var(--txt3);display:block;margin-bottom:4px;text-transform:uppercase;letter-spacing:.8px;font-family:var(--mono)">Color</label>
            <input type="color" class="color-pick" id="new-kw-color" value="#5b5bd6">
          </div>
          <button class="btn btn-primary btn-sm" onclick="addWatchword()">+ Add</button>
        </div>

        <!-- Select-all row -->
        <div class="sel-all-row">
          <label>
            <div class="cb-wrap" id="kw-master-wrap">
              <input type="checkbox" id="kw-master" onchange="kwMasterToggle(this)">
              <div class="cb-box"></div>
              <div class="cb-chk"><svg viewBox="0 0 12 12"><polyline points="2,6 5,9 10,3"/></svg></div>
            </div>
            Select all
          </label>
          <div class="sel-divider"></div>
          <div class="quick-btns">
            <button class="qbtn" onclick="kwSelectAll()">All</button>
            <button class="qbtn" onclick="kwSelectNone()">None</button>
            <button class="qbtn" onclick="kwSelectActive()">Active</button>
            <button class="qbtn" onclick="kwSelectInactive()">Inactive</button>
            <button class="qbtn" onclick="kwSelectByCategory()">By category…</button>
          </div>
        </div>

        <!-- Bulk action bar -->
        <div class="bulk-bar hidden" id="kw-bulk">
          <div class="bulk-lbl">
            <span class="sel-n" id="kw-sel-n">0</span> words selected
          </div>
          <button class="btn btn-sage btn-xs"   onclick="kwBulkEnable()">✓ Activate</button>
          <button class="btn btn-amber btn-xs"  onclick="kwBulkDisable()">⊘ Deactivate</button>
          <button class="btn btn-danger btn-xs" onclick="kwBulkDelete()">✕ Delete</button>
          <button class="btn btn-ghost btn-xs"  onclick="kwSelectNone()">Cancel</button>
        </div>

        <!-- Watchword list -->
        <div class="list-section" id="watchword-list">
          <?php foreach ($watchwords as $w): ?>
          <div class="list-item" id="kwitem-<?= $w['id'] ?>"
               data-id="<?= $w['id'] ?>"
               data-active="<?= $w['is_active'] ? 1 : 0 ?>"
               data-cat="<?= h(strtolower($w['category'])) ?>"
               onclick="kwRowClick(<?= $w['id'] ?>, event)">
            <!-- checkbox -->
            <div class="cb-wrap">
              <input type="checkbox" class="kw-chk" data-id="<?= $w['id'] ?>"
                onclick="event.stopPropagation()" onchange="kwCheckChange()">
              <div class="cb-box"></div>
              <div class="cb-chk"><svg viewBox="0 0 12 12"><polyline points="2,6 5,9 10,3"/></svg></div>
            </div>
            <!-- color dot -->
            <div class="kw-dot" style="background:<?= h($w['color']) ?>"></div>
            <!-- enable toggle -->
            <label class="toggle-wrap" onclick="event.stopPropagation()">
              <input type="checkbox" class="toggle-input kw-tog" data-id="<?= $w['id'] ?>"
                <?= $w['is_active'] ? 'checked' : '' ?>
                onchange="toggleWatchword(<?= $w['id'] ?>, this.checked)">
              <div class="toggle-track"></div>
              <div class="toggle-thumb"></div>
            </label>
            <!-- info -->
            <div class="li-info">
              <div class="li-name">
                <span class="li-name-t"><?= h($w['word']) ?></span>
              </div>
              <div class="li-sub">
                <span class="kw-cat"><?= h($w['category']) ?></span>
                <span class="kw-hits"><?= number_format($w['match_count']) ?> hits</span>
                <?php if (!$w['is_active']): ?>
                <span class="li-inactive-tag">inactive</span>
                <?php endif; ?>
              </div>
            </div>
            <!-- delete -->
            <div class="li-actions">
              <button class="btn btn-danger btn-xs"
                onclick="event.stopPropagation(); deleteWatchword(<?= $w['id'] ?>)">✕</button>
            </div>
          </div>
          <?php endforeach; ?>
          <?php if (empty($watchwords)): ?>
          <div id="kw-empty" style="text-align:center;padding:28px;color:var(--txt3);font-size:13px">
            No watchwords added yet
          </div>
          <?php endif; ?>
        </div>

      </div>
    </div><!-- /watchwords card -->

  </div><!-- /cfg-grid -->


  <!-- ── SCRAPER SETTINGS ──────────────────────────────────────────────── -->
  <div class="cfg-card" id="settings-card">
    <div class="cfg-head">
      <div class="cfg-title">⚙️ Scraper Settings</div>
      <span class="unsaved-badge" id="unsaved-badge">● Unsaved changes</span>
    </div>
    <div class="cfg-body">
      <div class="settings-grid">
        <div class="setting-item">
          <label>Channel Mode</label>
          <select id="s-scrape_mode" onchange="markChanged(this)">
            <option value="all_channels"  <?= get_setting('scrape_mode')==='all_channels' ?'selected':'' ?>>Scrape all added channels</option>
            <option value="selected_only" <?= get_setting('scrape_mode')==='selected_only'?'selected':'' ?>>Scrape only enabled channels</option>
          </select>
          <div class="setting-hint">Controls which channels the Python scraper fetches on each run</div>
        </div>
        <div class="setting-item">
          <label>Keyword Mode</label>
          <select id="s-keyword_mode" onchange="markChanged(this)">
            <option value="disabled"  <?= get_setting('keyword_mode')==='disabled' ?'selected':'' ?>>Disabled — save all messages</option>
            <option value="highlight" <?= get_setting('keyword_mode')==='highlight'?'selected':'' ?>>Highlight — tag matching messages</option>
            <option value="filter"    <?= get_setting('keyword_mode')==='filter'   ?'selected':'' ?>>Filter — only save keyword matches</option>
          </select>
          <div class="setting-hint">How active watchwords affect what gets stored in the database</div>
        </div>
        <div class="setting-item">
          <label>Scrape interval (minutes)</label>
          <input type="number" id="s-scrape_interval_minutes"
            min="5" max="1440" value="<?= h(get_setting('scrape_interval_minutes','15')) ?>"
            onchange="markChanged(this)" oninput="markChanged(this)">
          <div class="setting-hint">How often the Python scraper runs automatically (5–1440 min)</div>
        </div>
        <div class="setting-item">
          <label>History limit (messages per run)</label>
          <input type="number" id="s-history_limit"
            min="10" max="5000" value="<?= h(get_setting('history_limit','500')) ?>"
            onchange="markChanged(this)" oninput="markChanged(this)">
          <div class="setting-hint">Max messages fetched per channel per scrape run</div>
        </div>
      </div>
      <div class="save-bar">
        <button class="btn btn-primary" id="save-btn" onclick="saveSettings()">💾 Save Settings</button>
        <button class="btn btn-ghost" id="reset-btn" onclick="resetSettings()" style="display:none">↩ Discard</button>
        <span class="save-fb" id="save-ok">✓ Settings saved to database</span>
      </div>
    </div>
  </div>

</div><!-- /config tab -->


<!-- ══════════════════════════════════
     SCRAPE LOG TAB
══════════════════════════════════ -->
<div class="tab-panel <?= $tab==='log'?'active':'' ?>" id="tab-log">
  <div class="cfg-card">
    <div class="cfg-head">
      <div class="cfg-title">📋 Scrape Job Log</div>
      <button class="btn btn-ghost btn-sm" onclick="loadLog()">↻ Refresh</button>
    </div>
    <div class="cfg-body" style="padding:0">
      <table class="log-table">
        <thead>
          <tr>
            <th>Finished</th>
            <th>Channel</th>
            <th>Status</th>
            <th>New msgs</th>
            <th>Total</th>
            <th>Duration</th>
            <th>Error</th>
          </tr>
        </thead>
        <tbody id="log-tbody">
          <tr><td colspan="7" style="text-align:center;padding:30px;color:var(--txt3)">Loading…</td></tr>
        </tbody>
      </table>
    </div>
  </div>
</div>

</div><!-- /main -->
</div><!-- /shell -->


<!-- ══════════════════════════════════
     FULL MESSAGE MODAL
══════════════════════════════════ -->
<div class="modal-bg" id="modal" onclick="if(event.target===this)closeModal()">
  <div class="modal">
    <div class="modal-hd">
      <div style="flex:1;min-width:0">
        <div class="modal-ttl" id="m-title">Message</div>
        <div class="modal-sub" id="m-ch"></div>
      </div>
      <button class="modal-x" onclick="closeModal()">✕</button>
    </div>
    <div class="modal-meta" id="m-meta"></div>
    <div class="modal-body">
      <div class="modal-text" id="m-body"></div>
    </div>
    <div class="modal-foot" id="m-foot"></div>
  </div>
</div>

<!-- Toast -->
<div class="toast" id="toast"></div>


<!-- ══════════════════════════════════
     JAVASCRIPT
══════════════════════════════════ -->
<script>
const API_URL = 'api/handler.php';

/* ────────────────────────────────────────────────────────────
   HELPERS
──────────────────────────────────────────────────────────── */
function h(s) {
  return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function toast(msg, ok = true) {
  const t = document.getElementById('toast');
  t.textContent = (ok ? '✓ ' : '✗ ') + msg;
  t.style.background = ok ? '#2d2b28' : '#dc2626';
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 2800);
}

async function api(data) {
  const fd = new FormData();
  Object.entries(data).forEach(([k, v]) => fd.append(k, v));
  const res = await fetch(API_URL, { method: 'POST', body: fd });
  return res.json();
}

/* ────────────────────────────────────────────────────────────
   TAB SWITCHING
──────────────────────────────────────────────────────────── */
function switchTab(name) {
  // Warn about unsaved settings if leaving config tab
  if (name !== 'config') {
    const anyUnsaved = _settingKeys.some(k => {
      const el = document.getElementById('s-' + k);
      return el && el.value !== _savedVals[k];
    });
    if (anyUnsaved) {
      const go = confirm('You have unsaved settings changes. Leave without saving?');
      if (!go) return;
      resetSettings(); // discard
    }
  }
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.tnav').forEach(b => b.classList.remove('active'));
  document.getElementById('tab-' + name)?.classList.add('active');
  document.querySelectorAll('.tnav').forEach(b => {
    const txt = b.textContent.toLowerCase();
    if ((name === 'dashboard' && txt.includes('dashboard')) ||
        (name === 'config'    && txt.includes('config'))    ||
        (name === 'log'       && txt.includes('log')))
      b.classList.add('active');
  });
  if (name === 'log') loadLog();
}

/* ────────────────────────────────────────────────────────────
   DASHBOARD — row selection & export
──────────────────────────────────────────────────────────── */
function updateRowSel() {
  const sel = document.querySelectorAll('.row-chk:checked');
  const badge = document.getElementById('sel-badge');
  badge.textContent = sel.length + ' selected';
  badge.classList.toggle('show', sel.length > 0);
  document.querySelectorAll('.mrow').forEach(row => {
    const chk = row.querySelector('.row-chk');
    row.classList.toggle('row-sel', !!(chk && chk.checked));
  });
  document.getElementById('chk-all').checked = sel.length > 0 &&
    sel.length === document.querySelectorAll('.row-chk').length;
}

function toggleAllRows(master) {
  document.querySelectorAll('.row-chk').forEach(c => { c.checked = master.checked; });
  updateRowSel();
}

function selectAllRows() {
  document.querySelectorAll('.row-chk').forEach(c => { c.checked = true; });
  document.getElementById('chk-all').checked = true;
  updateRowSel();
}

function clearSelRows() {
  document.querySelectorAll('.row-chk').forEach(c => { c.checked = false; });
  document.getElementById('chk-all').checked = false;
  updateRowSel();
}

function exportSelected(fmt) {
  const selected = [...document.querySelectorAll('.row-chk:checked')].map(c => c.value);
  const qs = new URLSearchParams(window.location.search);
  qs.delete('tab'); qs.delete('page');
  qs.set('format', fmt);
  if (selected.length > 0) {
    qs.set('ids', selected.join(','));
    ['date_from','date_to','keyword','channel','media_type'].forEach(k => qs.delete(k));
  }
  window.open('export.php?' + qs.toString(), '_blank');
}

/* ────────────────────────────────────────────────────────────
   MODAL
──────────────────────────────────────────────────────────── */
function openModal(id, r) {
  document.getElementById('m-title').textContent = 'Message #' + r.message_id;
  document.getElementById('m-ch').textContent    = '📡 ' + (r.channel_title || '');

  const kws = r.matched_keywords
    ? r.matched_keywords.split(',')
        .map(k => `<span class="badge badge-kw">🔍 ${h(k.trim())}</span>`).join(' ')
    : '';

  document.getElementById('m-meta').innerHTML = [
    `<div class="mm-item">📅 <strong>${h(r.message_date)}</strong></div>`,
    `<div class="mm-item">👤 <strong>${r.sender_username ? '@' + h(r.sender_username) : h(r.sender_name || '—')}</strong></div>`,
    `<div class="mm-item">👁 <strong>${Number(r.views||0).toLocaleString()}</strong> views</div>`,
    `<div class="mm-item">↗ <strong>${Number(r.forwards||0).toLocaleString()}</strong> fwds</div>`,
    `<div class="mm-item">💬 <strong>${Number(r.replies||0).toLocaleString()}</strong> replies</div>`,
    r.media_type ? `<div class="mm-item">📎 <strong>${h(r.media_type)}</strong></div>` : '',
    r.is_pinned  ? `<div class="mm-item">📌 <strong>pinned</strong></div>` : '',
    kws          ? `<div class="mm-item">${kws}</div>` : '',
  ].join('');

  document.getElementById('m-body').textContent = r.message_text || '(no text content)';

  const foot = document.getElementById('m-foot');
  foot.innerHTML = '';

  if (r.tg_url) {
    const a = document.createElement('a');
    a.href = r.tg_url; a.target = '_blank'; a.rel = 'noopener';
    a.className = 'btn btn-primary'; a.textContent = '✈ Open in Telegram';
    foot.appendChild(a);
  }

  ['csv', 'pdf'].forEach(fmt => {
    const b = document.createElement('button');
    b.className   = fmt === 'csv' ? 'btn btn-sage' : 'btn btn-rose';
    b.textContent = fmt === 'csv' ? '⬇ CSV' : '📄 PDF';
    b.onclick     = () => window.open('export.php?format=' + fmt + '&ids=' + r.id, '_blank');
    foot.appendChild(b);
  });

  const cl = document.createElement('button');
  cl.className = 'btn btn-ghost'; cl.textContent = 'Close'; cl.onclick = closeModal;
  foot.appendChild(cl);

  document.getElementById('modal').classList.add('open');
}

function closeModal() { document.getElementById('modal').classList.remove('open'); }
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });

/* ────────────────────────────────────────────────────────────
   CHANNELS — multi-select
──────────────────────────────────────────────────────────── */
function getChChecked() { return [...document.querySelectorAll('.ch-chk:checked')]; }
function getChAll()     { return [...document.querySelectorAll('.ch-chk')]; }

function chCheckChange() {
  const all = getChAll(), checked = getChChecked();
  const master = document.getElementById('ch-master');
  master.indeterminate = checked.length > 0 && checked.length < all.length;
  master.checked = all.length > 0 && checked.length === all.length;
  all.forEach(c => {
    document.getElementById('chitem-' + c.dataset.id)?.classList.toggle('li-sel', c.checked);
  });
  updateChBulk();
}

function chMasterToggle(m) {
  getChAll().forEach(c => { c.checked = m.checked; });
  document.querySelectorAll('#channel-list .list-item').forEach(r =>
    r.classList.toggle('li-sel', m.checked));
  updateChBulk();
}

function updateChBulk() {
  const n = getChChecked().length;
  document.getElementById('ch-sel-n').textContent = n;
  document.getElementById('ch-bulk').classList.toggle('hidden', n === 0);
}

function chRowClick(id, ev) {
  if (ev.target.closest('label.toggle-wrap') || ev.target.closest('.li-actions')) return;
  const chk = document.querySelector('.ch-chk[data-id="' + id + '"]');
  if (chk) { chk.checked = !chk.checked; chCheckChange(); }
}

function chSelectAll() {
  getChAll().forEach(c => { c.checked = true; });
  document.querySelectorAll('#channel-list .list-item').forEach(r => r.classList.add('li-sel'));
  const m = document.getElementById('ch-master');
  m.checked = true; m.indeterminate = false;
  updateChBulk();
}
function chSelectNone() {
  getChAll().forEach(c => { c.checked = false; });
  document.querySelectorAll('#channel-list .list-item').forEach(r => r.classList.remove('li-sel'));
  const m = document.getElementById('ch-master');
  m.checked = false; m.indeterminate = false;
  updateChBulk();
}
function chSelectEnabled()  { getChAll().forEach(c => { c.checked = document.getElementById('chitem-' + c.dataset.id)?.dataset.enabled === '1'; }); chCheckChange(); }
function chSelectDisabled() { getChAll().forEach(c => { c.checked = document.getElementById('chitem-' + c.dataset.id)?.dataset.enabled === '0'; }); chCheckChange(); }

function chBulkEnable() {
  const ids = getChChecked().map(c => c.dataset.id);
  ids.forEach(id => {
    const tog = document.querySelector('.ch-tog[data-id="' + id + '"]');
    if (tog) { tog.checked = true; document.getElementById('chitem-' + id)?.setAttribute('data-enabled', '1'); }
    api({ action: 'toggle_channel', id, enabled: 1 });
  });
  toast(ids.length + ' channel(s) enabled');
  chSelectNone();
}
function chBulkDisable() {
  const ids = getChChecked().map(c => c.dataset.id);
  ids.forEach(id => {
    const tog = document.querySelector('.ch-tog[data-id="' + id + '"]');
    if (tog) { tog.checked = false; document.getElementById('chitem-' + id)?.setAttribute('data-enabled', '0'); }
    api({ action: 'toggle_channel', id, enabled: 0 });
  });
  toast(ids.length + ' channel(s) disabled');
  chSelectNone();
}
function chBulkDelete() {
  const ids = getChChecked().map(c => c.dataset.id);
  if (!confirm('Delete ' + ids.length + ' channel(s)? This cannot be undone.')) return;
  ids.forEach(id => {
    document.getElementById('chitem-' + id)?.remove();
    api({ action: 'delete_channel', id });
  });
  toast(ids.length + ' channel(s) deleted');
  chSelectNone();
  updateCfgCounts();
}

async function addChannel() {
  const user  = document.getElementById('new-ch-user').value.trim().replace('@', '');
  const title = document.getElementById('new-ch-title').value.trim();
  if (!user) { toast('Please enter a username', false); return; }

  const r = await api({ action: 'add_channel', username: user, title: title || user });
  if (!r.ok) { toast(r.error || 'Failed to add channel', false); return; }

  document.getElementById('new-ch-user').value  = '';
  document.getElementById('new-ch-title').value = '';
  toast('Channel "' + (title || user) + '" added');

  const list = document.getElementById('channel-list');
  document.getElementById('ch-empty')?.remove();

  const nid = r.id || ('new' + Date.now());
  const div = document.createElement('div');
  div.className = 'list-item'; div.id = 'chitem-' + nid;
  div.setAttribute('data-id', nid); div.setAttribute('data-enabled', '1');
  div.onclick = ev => chRowClick(nid, ev);
  div.innerHTML = `
    <div class="cb-wrap">
      <input type="checkbox" class="ch-chk" data-id="${nid}"
        onclick="event.stopPropagation()" onchange="chCheckChange()">
      <div class="cb-box"></div>
      <div class="cb-chk"><svg viewBox="0 0 12 12"><polyline points="2,6 5,9 10,3"/></svg></div>
    </div>
    <label class="toggle-wrap" onclick="event.stopPropagation()">
      <input type="checkbox" class="toggle-input ch-tog" data-id="${nid}" checked
        onchange="toggleChannel('${nid}', this.checked)">
      <div class="toggle-track"></div><div class="toggle-thumb"></div>
    </label>
    <div class="li-info">
      <div class="li-name">
        <span class="li-name-t">${h(title || user)}</span>
        <span class="li-handle">@${h(user)}</span>
      </div>
      <div class="li-sub"><span>Pending — real ID assigned by scraper</span></div>
    </div>
    <div class="li-actions">
      <button class="btn btn-danger btn-xs"
        onclick="event.stopPropagation(); deleteChannel('${nid}')">✕</button>
    </div>`;
  list.appendChild(div);
  updateCfgCounts();
}

async function toggleChannel(id, enabled) {
  await api({ action: 'toggle_channel', id, enabled: enabled ? 1 : 0 });
  document.getElementById('chitem-' + id)?.setAttribute('data-enabled', enabled ? '1' : '0');
  toast(enabled ? 'Channel enabled' : 'Channel disabled');
}

async function deleteChannel(id) {
  if (!confirm('Remove this channel?')) return;
  const r = await api({ action: 'delete_channel', id });
  if (r.ok) {
    document.getElementById('chitem-' + id)?.remove();
    toast('Channel removed');
    updateCfgCounts();
  } else {
    toast(r.error || 'Delete failed', false);
  }
}

/* ────────────────────────────────────────────────────────────
   WATCHWORDS — multi-select
──────────────────────────────────────────────────────────── */
function getKwChecked() { return [...document.querySelectorAll('.kw-chk:checked')]; }
function getKwAll()     { return [...document.querySelectorAll('.kw-chk')]; }

function kwCheckChange() {
  const all = getKwAll(), checked = getKwChecked();
  const master = document.getElementById('kw-master');
  master.indeterminate = checked.length > 0 && checked.length < all.length;
  master.checked = all.length > 0 && checked.length === all.length;
  all.forEach(c => {
    document.getElementById('kwitem-' + c.dataset.id)?.classList.toggle('li-sel', c.checked);
  });
  updateKwBulk();
}

function kwMasterToggle(m) {
  getKwAll().forEach(c => { c.checked = m.checked; });
  document.querySelectorAll('#watchword-list .list-item').forEach(r =>
    r.classList.toggle('li-sel', m.checked));
  updateKwBulk();
}

function updateKwBulk() {
  const n = getKwChecked().length;
  document.getElementById('kw-sel-n').textContent = n;
  document.getElementById('kw-bulk').classList.toggle('hidden', n === 0);
}

function kwRowClick(id, ev) {
  if (ev.target.closest('label.toggle-wrap') || ev.target.closest('.li-actions')) return;
  const chk = document.querySelector('.kw-chk[data-id="' + id + '"]');
  if (chk) { chk.checked = !chk.checked; kwCheckChange(); }
}

function kwSelectAll() {
  getKwAll().forEach(c => { c.checked = true; });
  document.querySelectorAll('#watchword-list .list-item').forEach(r => r.classList.add('li-sel'));
  const m = document.getElementById('kw-master');
  m.checked = true; m.indeterminate = false;
  updateKwBulk();
}
function kwSelectNone() {
  getKwAll().forEach(c => { c.checked = false; });
  document.querySelectorAll('#watchword-list .list-item').forEach(r => r.classList.remove('li-sel'));
  const m = document.getElementById('kw-master');
  m.checked = false; m.indeterminate = false;
  updateKwBulk();
}
function kwSelectActive()   { getKwAll().forEach(c => { c.checked = document.getElementById('kwitem-' + c.dataset.id)?.dataset.active === '1'; }); kwCheckChange(); }
function kwSelectInactive() { getKwAll().forEach(c => { c.checked = document.getElementById('kwitem-' + c.dataset.id)?.dataset.active === '0'; }); kwCheckChange(); }
function kwSelectByCategory() {
  const cat = prompt('Enter category name to select (e.g. news, crypto, government):');
  if (!cat) return;
  const lcat = cat.trim().toLowerCase();
  getKwAll().forEach(c => {
    c.checked = document.getElementById('kwitem-' + c.dataset.id)?.dataset.cat === lcat;
  });
  kwCheckChange();
  const n = getKwChecked().length;
  toast(n > 0 ? n + ' "' + cat + '" word(s) selected' : 'No words found in category "' + cat + '"', n > 0);
}

function kwBulkEnable() {
  const ids = getKwChecked().map(c => c.dataset.id);
  ids.forEach(id => {
    const tog = document.querySelector('.kw-tog[data-id="' + id + '"]');
    if (tog) { tog.checked = true; document.getElementById('kwitem-' + id)?.setAttribute('data-active', '1'); }
    api({ action: 'toggle_watchword', id, enabled: 1 });
  });
  toast(ids.length + ' watchword(s) activated');
  kwSelectNone();
}
function kwBulkDisable() {
  const ids = getKwChecked().map(c => c.dataset.id);
  ids.forEach(id => {
    const tog = document.querySelector('.kw-tog[data-id="' + id + '"]');
    if (tog) { tog.checked = false; document.getElementById('kwitem-' + id)?.setAttribute('data-active', '0'); }
    api({ action: 'toggle_watchword', id, enabled: 0 });
  });
  toast(ids.length + ' watchword(s) deactivated');
  kwSelectNone();
}
function kwBulkDelete() {
  const ids = getKwChecked().map(c => c.dataset.id);
  if (!confirm('Delete ' + ids.length + ' watchword(s)? This cannot be undone.')) return;
  ids.forEach(id => {
    document.getElementById('kwitem-' + id)?.remove();
    api({ action: 'delete_watchword', id });
  });
  toast(ids.length + ' watchword(s) deleted');
  kwSelectNone();
  updateCfgCounts();
}

async function addWatchword() {
  const word  = document.getElementById('new-kw-word').value.trim();
  const cat   = document.getElementById('new-kw-cat').value.trim()  || 'general';
  const color = document.getElementById('new-kw-color').value;
  if (!word) { toast('Please enter a keyword', false); return; }

  const r = await api({ action: 'add_watchword', word, category: cat, color });
  if (!r.ok) { toast(r.error || 'Failed to add watchword', false); return; }

  document.getElementById('new-kw-word').value = '';
  toast('Watchword "' + word + '" added');

  const list = document.getElementById('watchword-list');
  document.getElementById('kw-empty')?.remove();

  const nid = r.id || ('kw' + Date.now());
  const div = document.createElement('div');
  div.className = 'list-item'; div.id = 'kwitem-' + nid;
  div.setAttribute('data-id', nid); div.setAttribute('data-active', '1');
  div.setAttribute('data-cat', cat.toLowerCase());
  div.onclick = ev => kwRowClick(nid, ev);
  div.innerHTML = `
    <div class="cb-wrap">
      <input type="checkbox" class="kw-chk" data-id="${nid}"
        onclick="event.stopPropagation()" onchange="kwCheckChange()">
      <div class="cb-box"></div>
      <div class="cb-chk"><svg viewBox="0 0 12 12"><polyline points="2,6 5,9 10,3"/></svg></div>
    </div>
    <div class="kw-dot" style="background:${h(color)}"></div>
    <label class="toggle-wrap" onclick="event.stopPropagation()">
      <input type="checkbox" class="toggle-input kw-tog" data-id="${nid}" checked
        onchange="toggleWatchword('${nid}', this.checked)">
      <div class="toggle-track"></div><div class="toggle-thumb"></div>
    </label>
    <div class="li-info">
      <div class="li-name"><span class="li-name-t">${h(word)}</span></div>
      <div class="li-sub">
        <span class="kw-cat">${h(cat)}</span>
        <span class="kw-hits">0 hits</span>
      </div>
    </div>
    <div class="li-actions">
      <button class="btn btn-danger btn-xs"
        onclick="event.stopPropagation(); deleteWatchword('${nid}')">✕</button>
    </div>`;
  list.appendChild(div);
  updateCfgCounts();
}

async function toggleWatchword(id, enabled) {
  await api({ action: 'toggle_watchword', id, enabled: enabled ? 1 : 0 });
  document.getElementById('kwitem-' + id)?.setAttribute('data-active', enabled ? '1' : '0');
  toast(enabled ? 'Watchword activated' : 'Watchword deactivated');
}

async function deleteWatchword(id) {
  if (!confirm('Remove this watchword?')) return;
  const r = await api({ action: 'delete_watchword', id });
  if (r.ok) {
    document.getElementById('kwitem-' + id)?.remove();
    toast('Watchword removed');
    updateCfgCounts();
  } else {
    toast(r.error || 'Delete failed', false);
  }
}

/* ────────────────────────────────────────────────────────────
   SETTINGS — save, change-tracking, discard
──────────────────────────────────────────────────────────── */

// Original (saved) values — populated on page load
const _savedVals = {};
const _settingKeys = ['scrape_mode', 'keyword_mode', 'scrape_interval_minutes', 'history_limit'];

function initSettingsTracking() {
  _settingKeys.forEach(k => {
    const el = document.getElementById('s-' + k);
    if (el) _savedVals[k] = el.value;
  });
}

function markChanged(el) {
  const k = el.id.replace('s-', '');
  const changed = el.value !== _savedVals[k];
  el.classList.toggle('changed', changed);
  updateSettingsUnsavedState();
}

function updateSettingsUnsavedState() {
  const anyChanged = _settingKeys.some(k => {
    const el = document.getElementById('s-' + k);
    return el && el.value !== _savedVals[k];
  });
  document.getElementById('unsaved-badge')?.classList.toggle('show', anyChanged);
  const rb = document.getElementById('reset-btn');
  if (rb) rb.style.display = anyChanged ? '' : 'none';
  // Hide saved feedback if new changes pending
  if (anyChanged) {
    document.getElementById('save-ok')?.classList.remove('show');
  }
}

async function saveSettings() {
  const btn = document.getElementById('save-btn');
  const originalText = btn.textContent;
  btn.textContent = 'Saving…';
  btn.disabled = true;

  const data = { action: 'save_settings' };
  _settingKeys.forEach(k => {
    const el = document.getElementById('s-' + k);
    if (el) data[k] = el.value;
  });

  const r = await api(data);

  btn.textContent = originalText;
  btn.disabled = false;

  if (r.ok) {
    // Update saved baseline
    _settingKeys.forEach(k => {
      const el = document.getElementById('s-' + k);
      if (el) {
        _savedVals[k] = el.value;
        el.classList.remove('changed');
      }
    });
    updateSettingsUnsavedState();

    const fb = document.getElementById('save-ok');
    fb.classList.add('show');
    setTimeout(() => fb.classList.remove('show'), 3000);
    toast('Settings saved to database');
  } else {
    toast('Save failed: ' + (r.error || 'unknown error'), false);
  }
}

function resetSettings() {
  _settingKeys.forEach(k => {
    const el = document.getElementById('s-' + k);
    if (el) {
      el.value = _savedVals[k];
      el.classList.remove('changed');
    }
  });
  updateSettingsUnsavedState();
  toast('Changes discarded');
}

/* ────────────────────────────────────────────────────────────
   SCRAPE LOG
──────────────────────────────────────────────────────────── */
async function loadLog() {
  const tbody = document.getElementById('log-tbody');
  tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:30px;color:var(--txt3)">Loading…</td></tr>';
  const r = await api({ action: 'scrape_log' });
  if (!r.ok || !r.log || r.log.length === 0) {
    tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:36px;color:var(--txt3)">No log entries yet. Run the scraper to see results here.</td></tr>';
    return;
  }
  tbody.innerHTML = r.log.map(l => `
    <tr>
      <td style="font-size:11px;font-family:var(--mono);white-space:nowrap">${h(l.finished_at?.substring(0,16) || '')}</td>
      <td>${h(l.channel_title || '—')}</td>
      <td class="${l.status === 'success' ? 'log-ok' : 'log-err'}">${h(l.status)}</td>
      <td style="font-family:var(--mono);font-size:12px;color:var(--sage)">+${Number(l.messages_new||0).toLocaleString()}</td>
      <td style="font-family:var(--mono);font-size:12px">${Number(l.messages_total||0).toLocaleString()}</td>
      <td style="font-family:var(--mono);font-size:11px">${l.duration_sec ? Number(l.duration_sec).toFixed(1) + 's' : '—'}</td>
      <td style="font-size:11px;color:var(--red)">${h(l.error_msg || '')}</td>
    </tr>`).join('');
}

/* ────────────────────────────────────────────────────────────
   COUNTS
──────────────────────────────────────────────────────────── */
function updateCfgCounts() {
  const chN  = document.querySelectorAll('#channel-list .list-item').length;
  const kwN  = document.querySelectorAll('#watchword-list .list-item').length;
  document.getElementById('ch-count').textContent = chN + ' channels';
  document.getElementById('kw-count').textContent = kwN + ' words';
}

/* ────────────────────────────────────────────────────────────
   INIT
──────────────────────────────────────────────────────────── */
initSettingsTracking();
<?php if ($tab === 'log'): ?>
loadLog();
<?php endif; ?>
</script>
</body>
</html>

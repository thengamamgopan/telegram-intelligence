<?php
// frontend/api/handler.php — AJAX endpoint for config operations
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../includes/config.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$pdo    = get_pdo();

function json_ok($data = [])  { echo json_encode(['ok' => true]  + $data); exit; }
function json_err(string $msg){ echo json_encode(['ok' => false, 'error' => $msg]); exit; }

try { switch ($action) {

// ── CHANNELS ─────────────────────────────────────────────────
case 'add_channel': {
    $username = trim($_POST['username'] ?? '');
    $title    = trim($_POST['title']    ?? '');
    if (!$username) json_err('Username required');
    $username = ltrim($username, '@');
    // Use a placeholder channel_id (negative of crc32 until scraper fills the real one)
    $fake_id  = -abs(crc32($username));
    $pdo->prepare("INSERT INTO channels (channel_id, username, title, scrape_enabled)
                   VALUES (?, ?, ?, 1)
                   ON DUPLICATE KEY UPDATE title=VALUES(title), username=VALUES(username)")
        ->execute([$fake_id, $username, $title ?: $username]);
    json_ok(['id' => $pdo->lastInsertId()]);
}

case 'toggle_channel': {
    $id  = intval($_POST['id'] ?? 0);
    $val = intval($_POST['enabled'] ?? 0) ? 1 : 0;
    $pdo->prepare("UPDATE channels SET scrape_enabled=? WHERE id=?")
        ->execute([$val, $id]);
    json_ok();
}

case 'delete_channel': {
    $id = intval($_POST['id'] ?? 0);
    $pdo->prepare("DELETE FROM channels WHERE id=?")->execute([$id]);
    json_ok();
}

case 'list_channels': {
    $rows = $pdo->query("SELECT id, channel_id, username, title,
                         member_count, scrape_enabled, created_at
                         FROM channels ORDER BY created_at DESC")->fetchAll();
    json_ok(['channels' => $rows]);
}

// ── WATCHWORDS ────────────────────────────────────────────────
case 'add_watchword': {
    $word     = trim($_POST['word']     ?? '');
    $category = trim($_POST['category'] ?? 'general');
    $color    = trim($_POST['color']    ?? '#3b82f6');
    if (!$word) json_err('Word required');
    $pdo->prepare("INSERT IGNORE INTO watchwords (word, category, color)
                   VALUES (?, ?, ?)")
        ->execute([strtolower($word), $category, $color]);
    json_ok(['id' => $pdo->lastInsertId()]);
}

case 'toggle_watchword': {
    $id  = intval($_POST['id']      ?? 0);
    $val = intval($_POST['enabled'] ?? 0) ? 1 : 0;
    $pdo->prepare("UPDATE watchwords SET is_active=? WHERE id=?")->execute([$val, $id]);
    json_ok();
}

case 'delete_watchword': {
    $id = intval($_POST['id'] ?? 0);
    $pdo->prepare("DELETE FROM watchwords WHERE id=?")->execute([$id]);
    json_ok();
}

case 'list_watchwords': {
    $rows = $pdo->query("SELECT id, word, category, color, is_active, match_count
                         FROM watchwords ORDER BY match_count DESC, word ASC")->fetchAll();
    json_ok(['words' => $rows]);
}

// ── SETTINGS ─────────────────────────────────────────────────
case 'save_settings': {
    $allowed = ['scrape_interval_minutes','history_limit','scrape_mode','keyword_mode'];
    $saved = [];
    foreach ($allowed as $k) {
        if (isset($_POST[$k])) {
            set_setting($k, $_POST[$k]);
            $saved[$k] = $_POST[$k];
        }
    }
    // Return saved values so frontend can confirm what was stored
    json_ok(['saved' => $saved, 'timestamp' => date('Y-m-d H:i:s')]);
}

case 'get_settings': {
    $st   = $pdo->query("SELECT `key`, `value` FROM settings");
    $data = [];
    foreach ($st->fetchAll() as $r) $data[$r['key']] = $r['value'];
    json_ok(['settings' => $data]);
}

// ── SCRAPE LOG ────────────────────────────────────────────────
case 'scrape_log': {
    $rows = $pdo->query("SELECT * FROM scrape_log ORDER BY finished_at DESC LIMIT 30")->fetchAll();
    json_ok(['log' => $rows]);
}

default: json_err('Unknown action');

}} catch (Exception $e) {
    json_err($e->getMessage());
}

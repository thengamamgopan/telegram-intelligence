<?php
// frontend/includes/config.php
define('DB_HOST',    'localhost');
define('DB_PORT',    3306);
define('DB_NAME',    'telegram_scraper');
define('DB_USER',    'root');
define('DB_PASS',    '');
define('DB_CHARSET', 'utf8mb4');
define('PAGE_SIZE',  50);
define('APP_TITLE',  'Telegram Intelligence');
define('APP_VERSION','2.0');

function get_pdo(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
            DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function h($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function get_setting(string $key, string $default = ''): string {
    try {
        $st = get_pdo()->prepare("SELECT `value` FROM settings WHERE `key`=?");
        $st->execute([$key]);
        $row = $st->fetch();
        return $row ? (string)$row['value'] : $default;
    } catch (Exception $e) { return $default; }
}

function set_setting(string $key, string $value): void {
    get_pdo()->prepare("INSERT INTO settings (`key`,`value`) VALUES (?,?)
        ON DUPLICATE KEY UPDATE `value`=VALUES(`value`), updated_at=NOW()")
        ->execute([$key, $value]);
}

function tg_url(string $username, int $msg_id): string {
    if (!$username) return '';
    return 'https://t.me/' . ltrim($username, '@') . '/' . $msg_id;
}

function media_badge_html(string $type): string {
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

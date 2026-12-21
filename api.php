<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

/* ---------- Config ---------- */
const K = 32;
const START_RATING = 0;

// Seed data. Add more celebrities here (new ids are inserted automatically)
// or insert rows directly into the `celebrities` table.
const SEED = [
    [1, 'Margot Robbie', 'Margot_Robbie'],
    [2, 'Ana de Armas', 'Ana_de_Armas'],
    [3, 'Zendaya', 'Zendaya'],
    [4, 'Sydney Sweeney', 'Sydney_Sweeney'],
    [5, 'Gal Gadot', 'Gal_Gadot'],
    [6, 'Scarlett Johansson', 'Scarlett_Johansson'],
    [7, 'Emma Watson', 'Emma_Watson'],
    [8, 'Megan Fox', 'Megan_Fox'],
    [9, 'Monica Bellucci', 'Monica_Bellucci'],
    [10, 'Jenna Ortega', 'Jenna_Ortega'],
];

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']),
]);
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
if (!empty($_SERVER['HTTPS'])) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' https: data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'");
header('Cache-Control: no-store');

/* ---------- Helpers ---------- */
function out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $code = 400): never
{
    out(['error' => $msg], $code);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    // Keep the database outside the web root so it can never be downloaded.
    $dir = dirname(dirname(__DIR__)) . '/facesmash-data';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $pdo = new PDO('sqlite:' . $dir . '/beautysmash.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    init_schema($pdo);
    return $pdo;
}

function init_schema(PDO $pdo): void
{
    $pdo->exec('
    CREATE TABLE IF NOT EXISTS users (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        username      TEXT NOT NULL UNIQUE COLLATE NOCASE,
        phone         TEXT,
        password_hash TEXT NOT NULL,
        unlocked      INTEGER NOT NULL DEFAULT 0,
        is_admin      INTEGER NOT NULL DEFAULT 0,
        created_at    TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_login    TEXT
    );
    CREATE TABLE IF NOT EXISTS celebrities (
        id     INTEGER PRIMARY KEY,
        name   TEXT NOT NULL,
        wiki   TEXT,
        img    TEXT,
        rating REAL NOT NULL DEFAULT ' . START_RATING . ',
        votes  INTEGER NOT NULL DEFAULT 0,
        wins   INTEGER NOT NULL DEFAULT 0,
        losses INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE IF NOT EXISTS votes (
        id                  INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id             INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        winner_id           INTEGER NOT NULL REFERENCES celebrities(id),
        loser_id            INTEGER NOT NULL REFERENCES celebrities(id),
        winner_rating_after REAL NOT NULL,
        loser_rating_after  REAL NOT NULL,
        created_at          TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE INDEX IF NOT EXISTS idx_votes_user ON votes(user_id);
    CREATE TABLE IF NOT EXISTS eliminated (
        user_id   INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        celeb_id  INTEGER NOT NULL REFERENCES celebrities(id),
        PRIMARY KEY (user_id, celeb_id)
    );
    CREATE TABLE IF NOT EXISTS settings (
        k TEXT PRIMARY KEY,
        v TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS rate_limits (
        key TEXT PRIMARY KEY,
        count INTEGER NOT NULL DEFAULT 0,
        window_start INTEGER NOT NULL
    );');
    // Upgrade databases created before admin support.
    $cols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if (!in_array('is_admin', $cols, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN is_admin INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('phone', $cols, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN phone TEXT');
    }
    if (in_array('email', $cols, true)) {
        $pdo->exec('ALTER TABLE users DROP COLUMN email');
    }
    $ins = $pdo->prepare('INSERT OR IGNORE INTO celebrities (id, name, wiki) VALUES (?, ?, ?)');
    foreach (SEED as $row) {
        $ins->execute($row);
    }
}

function get_settings(PDO $pdo): array
{
    $s = ['theme' => 'gta', 'bg' => 'pattern', 'font' => 'default', 'mode' => 'light'];
    foreach ($pdo->query('SELECT k, v FROM settings')->fetchAll() as $r) {
        if (array_key_exists($r['k'], $s)) {
            $s[$r['k']] = (string) $r['v'];
        }
    }
    return $s;
}

function input(): array
{
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($type, 'application/json') !== 0) {
        fail('Content-Type must be application/json.', 415);
    }
    $data = json_decode((string) file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function require_user(): int
{
    $id = (int) ($_SESSION['uid'] ?? 0);
    if ($id <= 0) {
        fail('Please log in.', 401);
    }
    return $id;
}

function require_admin(PDO $pdo): int
{
    $uid = require_user();
    $st = $pdo->prepare('SELECT is_admin FROM users WHERE id = ?');
    $st->execute([$uid]);
    if (!(int) $st->fetchColumn()) {
        fail('Admin only.', 403);
    }
    return $uid;
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function rate_limit(PDO $pdo, string $key, int $max, int $window): void
{
    $now = time();
    $st = $pdo->prepare('SELECT count, window_start FROM rate_limits WHERE key = ?');
    $st->execute([$key]);
    $row = $st->fetch();
    if ($row && ($now - (int) $row['window_start']) < $window) {
        if ((int) $row['count'] >= $max) {
            fail('Too many requests. Please try again later.', 429);
        }
        $pdo->prepare('UPDATE rate_limits SET count = count + 1 WHERE key = ?')->execute([$key]);
    } else {
        $pdo->prepare('INSERT INTO rate_limits (key, count, window_start) VALUES (?, 1, ?)
            ON CONFLICT(key) DO UPDATE SET count = 1, window_start = excluded.window_start')
            ->execute([$key, $now]);
    }
}

function clean_celeb(array $in): array
{
    $name = trim((string) ($in['name'] ?? ''));
    if ($name === '' || !preg_match('/^.{1,60}$/us', $name) || strpbrk($name, '<>') !== false) {
        fail('Name is required (max 60 characters).');
    }
    $wiki = trim((string) ($in['wiki'] ?? ''));
    if ($wiki !== '' && (strpbrk($wiki, '<>') !== false || !preg_match('/^[A-Za-z0-9_().,%\'\-\p{L}]{1,100}$/u', $wiki))) {
        fail('Wikipedia title is not valid.');
    }
    $img = trim((string) ($in['img'] ?? ''));
    if ($img !== '' && (strlen($img) > 500 || !preg_match('#^(https?://|images/)#i', $img))) {
        fail('Image must be an http(s) URL or a path starting with images/.');
    }
    return [$name, $wiki !== '' ? $wiki : null, $img !== '' ? $img : null];
}

function elo(float $w, float $l): array
{
    $expected = 1 / (1 + 10 ** (($l - $w) / 400));
    return [$w + K * (1 - $expected), $l - K * (1 - $expected)];
}

function build_state(PDO $pdo, int $uid): array
{
    $st = $pdo->prepare('SELECT id, username, unlocked, is_admin FROM users WHERE id = ?');
    $st->execute([$uid]);
    $user = $st->fetch();
    if (!$user) {
        session_destroy();
        fail('Please log in.', 401);
    }
    $isAdmin = (bool) $user['is_admin'];
    $unlocked = (bool) $user['unlocked'] || $isAdmin; // admins always see results

    $rows = $pdo->query('SELECT id, name, wiki, img, rating, votes, wins, losses FROM celebrities ORDER BY id')->fetchAll();
    $st = $pdo->prepare('SELECT celeb_id FROM eliminated WHERE user_id = ?');
    $st->execute([$uid]);
    $gone = array_map('intval', array_column($st->fetchAll(), 'celeb_id'));

    $celebs = [];
    $pool = [];
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        if (!in_array($id, $gone, true)) {
            $pool[] = $id;
        }
        $c = ['id' => $id, 'name' => $r['name'], 'wiki' => $r['wiki'], 'img' => $r['img']];
        if ($unlocked) { // results stay hidden on the server until the user has finished
            $c += [
                'rating' => (float) $r['rating'],
                'votes'  => (int) $r['votes'],
                'wins'   => (int) $r['wins'],
                'losses' => (int) $r['losses'],
            ];
        }
        $celebs[] = $c;
    }

    $st = $pdo->prepare('SELECT COUNT(*) FROM votes WHERE user_id = ?');
    $st->execute([$uid]);
    $totals = ['mine' => (int) $st->fetchColumn()];
    if ($unlocked) {
        $totals['total'] = (int) $pdo->query('SELECT COUNT(*) FROM votes')->fetchColumn();
    }

    return [
        'user'     => ['id' => (int) $user['id'], 'username' => $user['username'], 'is_admin' => $isAdmin],
        'celebs'   => $celebs,
        'pool'     => $pool,
        'unlocked' => $unlocked,
        'totals'   => $totals,
    ];
}

/* ---------- Basic CSRF defence: same-origin only ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!empty($_SERVER['HTTP_ORIGIN'])) {
        $originHost = parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST);
        $originPort = parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_PORT);
        $origin = $originHost . ($originPort ? ':' . $originPort : '');
        if ($origin !== ($_SERVER['HTTP_HOST'] ?? '')) {
            fail('Cross-origin request blocked.', 403);
        }
    }
    $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($token === '' || !isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        fail('Invalid CSRF token.', 403);
    }
}

/* ---------- Routes ---------- */
try {
    $pdo = db();
    $action = $_GET['action'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    switch ($action) {
        case 'csrf':
            if ($method !== 'GET') fail('Method not allowed.', 405);
            out(['csrf' => $_SESSION['csrf'] ?? '']);

        case 'state':
            if ($method !== 'GET') fail('Method not allowed.', 405);
            out(build_state($pdo, require_user()));

        case 'register':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            rate_limit($pdo, 'register:' . client_ip(), 5, 900);
            $in = input();
            $username = trim((string) ($in['username'] ?? ''));
            $password = (string) ($in['password'] ?? '');
            $phone = trim((string) ($in['phone'] ?? ''));
            if (!preg_match('/^[\p{L}\p{N}_]{3,20}$/u', $username)) {
                fail('Username must be 3-20 letters, numbers or underscores.');
            }
            if (strlen($password) < 8 || strlen($password) > 200) {
                fail('Password must be at least 8 characters.');
            }
            if (!preg_match('/^[0-9]{11}$/', $phone)) {
                fail('Phone number must be exactly 11 digits.');
            }
            $st = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
            $st->execute([$username]);
            if ($st->fetch()) fail('Username is already taken.', 409);
            try {
                $st = $pdo->prepare('INSERT INTO users (username, phone, password_hash, last_login) VALUES (?, ?, ?, CURRENT_TIMESTAMP)');
                $st->execute([$username, $phone, password_hash($password, PASSWORD_DEFAULT)]);
            } catch (PDOException $e) {
                fail('Username is already taken.', 409);
            }
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $pdo->lastInsertId();
            out(build_state($pdo, $_SESSION['uid']), 201);

        case 'login':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            rate_limit($pdo, 'login:' . client_ip(), 10, 900);
            $in = input();
            $st = $pdo->prepare('SELECT id, password_hash FROM users WHERE username = ?');
            $st->execute([trim((string) ($in['username'] ?? ''))]);
            $u = $st->fetch();
            $hash = $u['password_hash'] ?? '$2y$10$usesomesillystringforsalt.usesomesillystringforsaltuu';
            $ok = password_verify((string) ($in['password'] ?? ''), $hash);
            if (!$u || !$ok) {
                usleep(400000);
                fail('Invalid username or password.', 401);
            }
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $u['id'];
            $pdo->prepare('UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE id = ?')->execute([$u['id']]);
            out(build_state($pdo, (int) $u['id']));

        case 'logout':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            $_SESSION = [];
            session_destroy();
            out(['ok' => true]);

        case 'vote':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            $uid = require_user();
            $in = input();
            $w = (int) ($in['winner'] ?? 0);
            $l = (int) ($in['loser'] ?? 0);
            if ($w <= 0 || $l <= 0 || $w === $l) fail('Invalid matchup.');

            $st = $pdo->prepare('SELECT unlocked, is_admin FROM users WHERE id = ?');
            $st->execute([$uid]);
            $u = $st->fetch();
            if (!$u) fail('Please log in.', 401);
            if (!(int) $u['is_admin'] && (int) $u['unlocked']) {
                fail('You have already finished your round.', 409);
            }

            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $st = $pdo->prepare('SELECT celeb_id FROM eliminated WHERE user_id = ?');
                $st->execute([$uid]);
                $gone = array_map('intval', array_column($st->fetchAll(), 'celeb_id'));
                if (in_array($w, $gone, true) || in_array($l, $gone, true)) {
                    throw new RuntimeException('That matchup is not part of your round.');
                }
                $st = $pdo->prepare('SELECT id, rating FROM celebrities WHERE id IN (?, ?)');
                $st->execute([$w, $l]);
                $rat = [];
                foreach ($st->fetchAll() as $r) $rat[(int) $r['id']] = (float) $r['rating'];
                if (count($rat) !== 2) throw new RuntimeException('Unknown celebrity.');

                [$nw, $nl] = elo($rat[$w], $rat[$l]);
                $pdo->prepare('UPDATE celebrities SET rating = ?, votes = votes + 1, wins = wins + 1 WHERE id = ?')->execute([$nw, $w]);
                $pdo->prepare('UPDATE celebrities SET rating = ?, votes = votes + 1, losses = losses + 1 WHERE id = ?')->execute([$nl, $l]);
                $pdo->prepare('INSERT INTO votes (user_id, winner_id, loser_id, winner_rating_after, loser_rating_after) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$uid, $w, $l, $nw, $nl]);
                $pdo->prepare('INSERT INTO eliminated (user_id, celeb_id) VALUES (?, ?)')->execute([$uid, $l]);

                $total = (int) $pdo->query('SELECT COUNT(*) FROM celebrities')->fetchColumn();
                if ($total - (count($gone) + 1) < 2) {
                    $pdo->prepare('UPDATE users SET unlocked = 1 WHERE id = ?')->execute([$uid]);
                }
                $pdo->exec('COMMIT');
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK');
                if ($e instanceof RuntimeException) fail($e->getMessage(), 409);
                throw $e;
            }
            out(build_state($pdo, $uid));

        case 'admin_users':
            if ($method !== 'GET') fail('Method not allowed.', 405);
            require_admin($pdo);
            $total = (int) $pdo->query('SELECT COUNT(*) FROM celebrities')->fetchColumn();
            $rows = $pdo->query('SELECT u.id, u.username, u.phone, u.created_at, u.last_login, u.unlocked, u.is_admin,
                (SELECT COUNT(*) FROM votes v WHERE v.user_id = u.id) AS votes,
                (SELECT COUNT(*) FROM eliminated e WHERE e.user_id = u.id) AS gone
                FROM users u ORDER BY u.id')->fetchAll();
            $users = array_map(fn($r) => [
                'id' => (int) $r['id'], 'username' => $r['username'], 'phone' => $r['phone'],
                'created_at' => $r['created_at'], 'last_login' => $r['last_login'],
                'unlocked' => (bool) $r['unlocked'], 'is_admin' => (bool) $r['is_admin'],
                'votes' => (int) $r['votes'], 'remaining' => $total - (int) $r['gone'],
            ], $rows);
            out(['users' => $users]);

        case 'admin_votes':
            if ($method !== 'GET') fail('Method not allowed.', 405);
            require_admin($pdo);
            $rows = $pdo->query('SELECT v.id, u.username, w.name AS winner, l.name AS loser, v.created_at
                FROM votes v JOIN users u ON u.id = v.user_id
                JOIN celebrities w ON w.id = v.winner_id JOIN celebrities l ON l.id = v.loser_id
                ORDER BY v.id DESC LIMIT 200')->fetchAll();
            out(['votes' => $rows]);

        case 'admin_reset_user':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            require_admin($pdo);
            $id = (int) (input()['id'] ?? 0);
            if ($id <= 0) fail('Invalid user.');
            $pdo->prepare('DELETE FROM eliminated WHERE user_id = ?')->execute([$id]);
            $pdo->prepare('UPDATE users SET unlocked = 0 WHERE id = ?')->execute([$id]);
            out(['ok' => true]);

        case 'admin_set_admin':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            $me = require_admin($pdo);
            $in = input();
            $id = (int) ($in['id'] ?? 0);
            if ($id === $me) fail('You cannot change your own admin status.', 409);
            $pdo->prepare('UPDATE users SET is_admin = ? WHERE id = ?')->execute([!empty($in['is_admin']) ? 1 : 0, $id]);
            out(['ok' => true]);

        case 'admin_delete_user':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            $me = require_admin($pdo);
            $id = (int) (input()['id'] ?? 0);
            if ($id === $me) fail('You cannot delete your own account here.', 409);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]); // also removes their votes and round data
            out(['ok' => true]);

        case 'admin_save_celeb':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            require_admin($pdo);
            $in = input();
            [$name, $wiki, $img] = clean_celeb($in);
            $id = (int) ($in['id'] ?? 0);
            if ($id > 0) {
                $st = $pdo->prepare('UPDATE celebrities SET name = ?, wiki = ?, img = ? WHERE id = ?');
                $st->execute([$name, $wiki, $img, $id]);
                if ($st->rowCount() === 0) fail('Celebrity not found.', 404);
            } else {
                $next = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM celebrities')->fetchColumn();
                $pdo->prepare('INSERT INTO celebrities (id, name, wiki, img) VALUES (?, ?, ?, ?)')->execute([$next, $name, $wiki, $img]);
            }
            out(['ok' => true]);

        case 'settings':
            if ($method !== 'GET') fail('Method not allowed.', 405);
            out(['settings' => get_settings($pdo)]);

        case 'admin_set_settings':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            require_admin($pdo);
            $in = input();
            $cur = get_settings($pdo);
            $theme = (string) ($in['theme'] ?? $cur['theme']);
            $bg = (string) ($in['bg'] ?? $cur['bg']);
            $font = (string) ($in['font'] ?? $cur['font']);
            $mode = (string) ($in['mode'] ?? $cur['mode']);
            if (!in_array($theme, ['gta', 'classic'], true)) fail('Unknown theme.');
            if (!in_array($bg, ['pattern', 'plain'], true)) fail('Unknown background.');
            if (!in_array($font, ['default', 'gta'], true)) fail('Unknown font.');
            if (!in_array($mode, ['light', 'dark'], true)) fail('Unknown mode.');
            $st = $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
            $st->execute(['theme', $theme]);
            $st->execute(['bg', $bg]);
            $st->execute(['font', $font]);
            $st->execute(['mode', $mode]);
            out(['ok' => true, 'settings' => get_settings($pdo)]);

        case 'admin_reset_stats':
            if ($method !== 'POST') fail('Method not allowed.', 405);
            require_admin($pdo);
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $st = $pdo->prepare('UPDATE celebrities SET rating = ?, votes = 0, wins = 0, losses = 0');
                $st->execute([START_RATING]);
                $pdo->exec('DELETE FROM votes');
                $pdo->exec('DELETE FROM eliminated');
                $pdo->exec('UPDATE users SET unlocked = 0');
                $pdo->exec('COMMIT');
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK');
                throw $e;
            }
            out(['ok' => true]);

        default:
            fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    error_log($e->getMessage());
    fail('Server error.', 500);
}

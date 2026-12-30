<?php
declare(strict_types=1);

// =====================================================================
//  手机管理器 (单文件 PHP + SQLite 版)
//
//  部署要求：
//   1. PHP >= 7.4，需启用 pdo_sqlite 扩展（常见 PHP 环境默认自带）
//   2. 后台管理入口：/admin 或 /index.php?admin（无需伪静态也可直接访问）
//      设置后台账号密码（环境变量优先，也可直接修改下方常量）：
//        ADMIN_USERNAME  后台账号（不设置则默认 admin）
//        ADMIN_PASSWORD  后台密码（必须设置，否则后台登录被禁用）
//   3. 确保 index.php 所在目录（或自定义 DB_PATH 目录）对 PHP 进程可写
//   4. 安全建议：如使用 Nginx，请禁止外网访问数据库文件，或将 DB_PATH 设在网站根目录之外：
//        location ~* \.(sqlite|sqlite3|db|db-wal|db-shm)$ { deny all; }
// =====================================================================

// --- 可调整的基础配置（优先读取环境变量，未设置则使用这里的默认值） ---
const DEFAULT_ADMIN_USERNAME = 'admin';
const DEFAULT_ADMIN_PASSWORD = '';                                     // 请务必设置强密码，或通过环境变量 ADMIN_PASSWORD 设置
const DEFAULT_DB_PATH        = __DIR__ . '/data/phone_manager.sqlite'; // 建议按需改为网站根目录外的路径
const DEFAULT_TRUST_PROXY_IP = false;                               // 如经 Cloudflare / Nginx 反代，可改为 true

// --- 业务参数配置（与原 Cloudflare Worker 保持一致） ---
const USER_COOKIE       = 'sid';
const ADMIN_COOKIE      = 'asid';
const USER_SESSION_TTL  = 14 * 24 * 3600 * 1000; // 用户登录有效期：14 天（有访问就续期）
const ADMIN_SESSION_TTL = 24 * 3600 * 1000;      // 后台登录有效期：1 天（有访问就续期）
const RENEW_INTERVAL    = 3600 * 1000;           // 续期节流：距上次续期超过 1 小时才写库
const MIGRATE_TTL       = 15 * 60 * 1000;        // 单次迁移会话有效期：15 分钟
const MAX_FAILS         = 5;                     // 连续输错密码次数上限
const FAIL_WINDOW       = 15 * 60 * 1000;        // 超限后锁定 / 统计窗口：15 分钟
const MIN_PASSWORD_LEN  = 6;
const MAX_PASSWORD_LEN  = 64;
const MAX_NOTE_LEN      = 200;
const MAX_DURATION      = 1000000;               // 单次操作最大分钟数
const MAX_BALANCE       = 100000000;             // 后台可设置的最大总分钟数

const SCHEMA = [
    "CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE NOT NULL, password TEXT NOT NULL, balance_minutes INTEGER DEFAULT 0)",
    "CREATE TABLE IF NOT EXISTS logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, created_at INTEGER NOT NULL, operation TEXT NOT NULL, duration INTEGER NOT NULL, note TEXT, FOREIGN KEY (user_id) REFERENCES users(id))",
    "CREATE INDEX IF NOT EXISTS idx_logs_user_time ON logs (user_id, created_at DESC)",
    "CREATE TABLE IF NOT EXISTS sessions (token TEXT PRIMARY KEY, user_id INTEGER NOT NULL, role TEXT NOT NULL, expires_at INTEGER NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_sessions_user ON sessions (user_id)",
    "CREATE TABLE IF NOT EXISTS login_attempts (k TEXT PRIMARY KEY, fails INTEGER NOT NULL, first_at INTEGER NOT NULL)",
];

class HttpError extends RuntimeException {
    public int $status;
    public function __construct(int $status, string $message) {
        parent::__construct($message);
        $this->status = $status;
    }
}

// --- 配置与环境读取 ---
function envStr(string $key, string $default = ''): string {
    $v = getenv($key);
    if ($v !== false && $v !== '') return $v;
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') return (string)$_ENV[$key];
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') return (string)$_SERVER[$key];
    return $default;
}

function getAdminUsername(): string {
    return envStr('ADMIN_USERNAME', DEFAULT_ADMIN_USERNAME);
}

function getAdminPassword(): string {
    return envStr('ADMIN_PASSWORD', DEFAULT_ADMIN_PASSWORD);
}

function getDbPath(): string {
    return envStr('DB_PATH', DEFAULT_DB_PATH);
}

function trustProxyIp(): bool {
    $v = getenv('TRUST_PROXY_IP');
    if ($v !== false && $v !== '') {
        return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }
    return DEFAULT_TRUST_PROXY_IP;
}

function isHttps(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) return true;
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') return true;
    if (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos((string)$_SERVER['HTTP_CF_VISITOR'], '"https"') !== false) return true;
    return false;
}

function nowMs(): int {
    return (int)floor(microtime(true) * 1000);
}

function uLen(string $s): int {
    if (function_exists('mb_strlen')) return mb_strlen($s, 'UTF-8');
    $m = preg_match_all('/./us', $s);
    return $m === false ? strlen($s) : $m;
}

function uSlice(string $s, int $max): string {
    if (function_exists('mb_substr')) return mb_substr($s, 0, $max, 'UTF-8');
    return substr($s, 0, $max);
}

// --- 响应输出 ---
function sendJson(array $data, int $status = 200, array $cookies = []): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($cookies as $c) {
        header('Set-Cookie: ' . $c, false);
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sendHtml(string $body): void {
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    echo $body;
    exit;
}

// --- 路由解析（兼容伪静态、PATH_INFO 与无伪静态 ?_r= / ?admin） ---
function resolveRoute(): string {
    if (isset($_GET['_r']) && is_string($_GET['_r']) && $_GET['_r'] !== '') {
        $path = $_GET['_r'];
    } elseif (isset($_GET['admin'])) {
        $path = '/admin';
    } elseif (!empty($_SERVER['PATH_INFO']) && is_string($_SERVER['PATH_INFO'])) {
        $path = $_SERVER['PATH_INFO'];
    } else {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $qPos = strpos($uri, '?');
        $path = $qPos === false ? $uri : substr($uri, 0, $qPos);

        $scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        if ($scriptName !== '' && strpos($path, $scriptName) === 0) {
            $path = substr($path, strlen($scriptName));
        } else {
            $baseDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
            if ($baseDir !== '' && $baseDir !== '/' && strpos($path, $baseDir . '/') === 0) {
                $path = substr($path, strlen($baseDir));
            } elseif ($baseDir !== '' && $baseDir !== '/' && $path === $baseDir) {
                $path = '/';
            }
        }
    }

    if ($path === '' || $path[0] !== '/') $path = '/' . $path;
    if (strlen($path) > 1) $path = rtrim($path, '/');
    return $path;
}

// --- 数据库连接与初始化 ---
function getDb(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    if (!extension_loaded('pdo_sqlite')) {
        throw new HttpError(500, '服务器未启用 pdo_sqlite 扩展，请在 PHP 配置中开启 pdo_sqlite');
    }

    $dbPath = getDbPath();
    $dir = dirname($dbPath);
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new HttpError(500, '无法创建数据库目录，请检查目录写权限：' . $dir);
        }
    }
    // 如果数据库位于默认的同级 data 目录，自动生成 Apache 拒绝访问规则与空白索引页
    $defaultDataDir = realpath(__DIR__ . '/data');
    $realDir = realpath($dir);
    if ($defaultDataDir !== false && $realDir === $defaultDataDir) {
        $ht = $dir . '/.htaccess';
        if (!file_exists($ht)) {
            @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
        }
        $idx = $dir . '/index.html';
        if (!file_exists($idx)) {
            @file_put_contents($idx, '');
        }
    }

    try {
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');
        foreach (SCHEMA as $sql) {
            $pdo->exec($sql);
        }
    } catch (PDOException $e) {
        throw new HttpError(500, '数据库初始化失败，请检查数据库文件及目录权限');
    }

    return $pdo;
}

function isUniqueError(PDOException $e): bool {
    return stripos($e->getMessage(), 'UNIQUE') !== false;
}

// --- 通用校验与工具函数 ---
function readJson(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        throw new HttpError(400, '请求格式错误');
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new HttpError(400, '请求格式错误');
    }
    return $data;
}

function strValSafe($v): string {
    return is_string($v) ? $v : '';
}

function toId($v): int {
    if (is_int($v)) {
        $n = $v;
    } elseif (is_string($v) && preg_match('/^\d+$/', trim($v))) {
        $n = (int)trim($v);
    } elseif (is_float($v) && floor($v) === $v) {
        $n = (int)$v;
    } else {
        throw new HttpError(400, '参数错误');
    }
    if ($n <= 0) throw new HttpError(400, '参数错误');
    return $n;
}

function toIntStrict($v): ?int {
    if (is_int($v)) return $v;
    if (is_float($v) && is_finite($v) && floor($v) === $v) return (int)$v;
    if (is_string($v) && preg_match('/^-?\d+$/', trim($v))) return (int)trim($v);
    return null;
}

function safeEqual(string $a, string $b): bool {
    return hash_equals($a, $b);
}

function cleanUsername($u): string {
    $n = is_string($u) ? trim($u) : '';
    $len = uLen($n);
    if ($len < 2 || $len > 32) {
        throw new HttpError(400, '用户名长度需为 2–32 个字符');
    }
    return $n;
}

function checkPassword($p): void {
    if (!is_string($p)) {
        throw new HttpError(400, '密码长度需为 ' . MIN_PASSWORD_LEN . '–' . MAX_PASSWORD_LEN . ' 个字符');
    }
    $len = uLen($p);
    if ($len < MIN_PASSWORD_LEN || $len > MAX_PASSWORD_LEN) {
        throw new HttpError(400, '密码长度需为 ' . MIN_PASSWORD_LEN . '–' . MAX_PASSWORD_LEN . ' 个字符');
    }
}

function normalizeNote($note): string {
    if ($note === null) return '';
    if (!is_string($note)) throw new HttpError(400, '备注格式错误');
    $n = trim($note);
    if (uLen($n) > MAX_NOTE_LEN) {
        throw new HttpError(400, '备注不能超过' . MAX_NOTE_LEN . '字');
    }
    return $n;
}

function escapeLike(string $s): string {
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
}

function pageParams(int $defSize = 10): array {
    $size = isset($_GET['size']) ? (int)$_GET['size'] : $defSize;
    if ($size < 1) $size = $defSize;
    $size = min($size, 100);

    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    if ($page < 1) $page = 1;
    $page = min($page, 100000);

    return ['size' => $size, 'page' => $page, 'offset' => ($page - 1) * $size];
}

function clientIp(): string {
    if (trustProxyIp()) {
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            return trim((string)$_SERVER['HTTP_CF_CONNECTING_IP']);
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
            $first = trim($parts[0]);
            if ($first !== '') return $first;
        }
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            return trim((string)$_SERVER['HTTP_X_REAL_IP']);
        }
    }
    return !empty($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : 'local';
}

// --- 会话（存数据库，随机 token，不可伪造） ---
function getCookieVal(string $name): ?string {
    if (isset($_COOKIE[$name]) && is_string($_COOKIE[$name])) {
        return trim($_COOKIE[$name]);
    }
    return null;
}

function makeCookie(string $name, string $value, int $maxAgeSec, bool $secure): string {
    return $name . '=' . $value . '; Path=/; HttpOnly; SameSite=Lax; Max-Age=' . $maxAgeSec . ($secure ? '; Secure' : '');
}

function randomToken(): string {
    return bin2hex(random_bytes(32));
}

function sessionConf(string $role): array {
    return $role === 'admin'
        ? ['cookie' => ADMIN_COOKIE, 'ttl' => ADMIN_SESSION_TTL]
        : ['cookie' => USER_COOKIE, 'ttl' => USER_SESSION_TTL];
}

function getRequestToken(string $cookieName, string $role): ?string {
    if ($role === 'user') {
        $hdr = '';
        if (!empty($_SERVER['HTTP_X_AUTH_TOKEN'])) {
            $hdr = trim((string)$_SERVER['HTTP_X_AUTH_TOKEN']);
        } elseif (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
            $hdr = trim((string)$_SERVER['HTTP_AUTHORIZATION']);
        } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $hdr = trim((string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        } elseif (function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                $lk = strtolower((string)$k);
                if ($lk === 'x-auth-token' || $lk === 'authorization') {
                    $hdr = trim((string)$v);
                    break;
                }
            }
        }
        if ($hdr !== '') {
            if (stripos($hdr, 'Bearer ') === 0) $hdr = trim(substr($hdr, 7));
            if ($hdr !== '') return $hdr;
        }
    }
    return getCookieVal($cookieName);
}

function createSession(array &$ctx, string $role, int $userId): string {
    $conf = sessionConf($role);
    $token = randomToken();
    $now = nowMs();
    $db = $ctx['db'];
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('DELETE FROM sessions WHERE expires_at < ?');
        $stmt->execute([$now]);
        $stmt = $db->prepare('INSERT INTO sessions (token, user_id, role, expires_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$token, $userId, $role, $now + $conf['ttl']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $ctx['cookies'][] = makeCookie($conf['cookie'], $token, intdiv($conf['ttl'], 1000), $ctx['secure']);
    return $token;
}

function getAuth(array &$ctx, string $role): ?array {
    $conf = sessionConf($role);
    $token = getRequestToken($conf['cookie'], $role);
    if ($token === null || !preg_match('/^[0-9a-f]{64}$/', $token)) return null;

    $db = $ctx['db'];
    $stmt = $db->prepare('SELECT user_id, expires_at FROM sessions WHERE token = ? AND role = ?');
    $stmt->execute([$token, $role]);
    $row = $stmt->fetch();
    if (!$row) return null;

    $now = nowMs();
    $expiresAt = (int)$row['expires_at'];
    if ($expiresAt <= $now) {
        $del = $db->prepare('DELETE FROM sessions WHERE token = ?');
        $del->execute([$token]);
        return null;
    }

    if ($now - ($expiresAt - $conf['ttl']) > RENEW_INTERVAL) {
        $upd = $db->prepare('UPDATE sessions SET expires_at = ? WHERE token = ?');
        $upd->execute([$now + $conf['ttl'], $token]);
        $ctx['cookies'][] = makeCookie($conf['cookie'], $token, intdiv($conf['ttl'], 1000), $ctx['secure']);
    }

    return ['token' => $token, 'userId' => (int)$row['user_id']];
}

function requireUser(array &$ctx): array {
    $auth = getAuth($ctx, 'user');
    if (!$auth) throw new HttpError(401, '未登录或登录已过期');
    return $auth;
}

function requireAdmin(array &$ctx): array {
    $auth = getAuth($ctx, 'admin');
    if (!$auth) throw new HttpError(401, '后台未登录或登录已过期');
    return $auth;
}

function destroySession(array &$ctx, string $role): void {
    $conf = sessionConf($role);
    $token = getRequestToken($conf['cookie'], $role);
    if ($token !== null && $token !== '') {
        $stmt = $ctx['db']->prepare('DELETE FROM sessions WHERE token = ?');
        $stmt->execute([$token]);
    }
    $ctx['cookies'][] = makeCookie($conf['cookie'], '', 0, $ctx['secure']);
}

// --- 防暴力破解 ---
function assertNotLocked(PDO $db, string $key): void {
    $stmt = $db->prepare('SELECT fails, first_at FROM login_attempts WHERE k = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if (!$row) return;
    $elapsed = nowMs() - (int)$row['first_at'];
    if ($elapsed < FAIL_WINDOW && (int)$row['fails'] >= MAX_FAILS) {
        $mins = (int)ceil((FAIL_WINDOW - $elapsed) / 60000);
        throw new HttpError(429, '尝试次数过多，请 ' . $mins . ' 分钟后再试');
    }
}

function recordFail(PDO $db, string $key): void {
    $now = nowMs();
    $stmt = $db->prepare('SELECT fails, first_at FROM login_attempts WHERE k = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if (!$row || ($now - (int)$row['first_at']) >= FAIL_WINDOW) {
        $db->beginTransaction();
        try {
            $del = $db->prepare('DELETE FROM login_attempts WHERE first_at < ?');
            $del->execute([$now - FAIL_WINDOW]);
            $ins = $db->prepare('INSERT OR REPLACE INTO login_attempts (k, fails, first_at) VALUES (?, 1, ?)');
            $ins->execute([$key, $now]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    } else {
        $upd = $db->prepare('UPDATE login_attempts SET fails = fails + 1 WHERE k = ?');
        $upd->execute([$key]);
    }
}

function clearFails(PDO $db, string $key): void {
    $stmt = $db->prepare('DELETE FROM login_attempts WHERE k = ?');
    $stmt->execute([$key]);
}

function verifyAdminCredentials(PDO $db, string $username, string $password): void {
    $adminPass = getAdminPassword();
    if ($adminPass === '') {
        throw new HttpError(503, '后台未启用：请先在 index.php 顶部或环境变量中设置 ADMIN_PASSWORD（可选 ADMIN_USERNAME）');
    }
    $key = 'a:' . clientIp();
    assertNotLocked($db, $key);

    $okUser = safeEqual($username, getAdminUsername());
    $okPass = safeEqual($password, $adminPass);
    if (!($okUser && $okPass)) {
        recordFail($db, $key);
        throw new HttpError(401, '后台账号或密码错误');
    }
    clearFails($db, $key);
}

// --- 用户 API ---
function handleRegister(array &$ctx): array {
    $body = readJson();
    $name = cleanUsername($body['username'] ?? null);
    $password = $body['password'] ?? null;
    checkPassword($password);

    $db = $ctx['db'];
    try {
        $stmt = $db->prepare('INSERT INTO users (username, password, balance_minutes) VALUES (?, ?, 0)');
        $stmt->execute([$name, $password]);
        $userId = (int)$db->lastInsertId();
    } catch (PDOException $e) {
        if (isUniqueError($e)) throw new HttpError(400, '用户名已存在');
        throw $e;
    }
    $token = createSession($ctx, 'user', $userId);
    return ['success' => true, 'token' => $token];
}

function handleLogin(array &$ctx): array {
    $body = readJson();
    $name = trim(strValSafe($body['username'] ?? ''));
    $pass = strValSafe($body['password'] ?? '');
    if ($name === '' || $pass === '') throw new HttpError(400, '账号密码不能为空');

    $db = $ctx['db'];
    $key = 'u:' . clientIp() . ':' . strtolower($name);
    assertNotLocked($db, $key);

    $stmt = $db->prepare('SELECT id, password FROM users WHERE username = ?');
    $stmt->execute([$name]);
    $user = $stmt->fetch();
    if (!$user || !safeEqual((string)$user['password'], $pass)) {
        recordFail($db, $key);
        throw new HttpError(401, '账号或密码错误');
    }
    clearFails($db, $key);
    $token = createSession($ctx, 'user', (int)$user['id']);
    return ['success' => true, 'token' => $token];
}

function handleLogout(array &$ctx): array {
    destroySession($ctx, 'user');
    return ['success' => true];
}

function handleProfile(array &$ctx): array {
    $auth = requireUser($ctx);
    $db = $ctx['db'];
    $stmt = $db->prepare('SELECT username, balance_minutes FROM users WHERE id = ?');
    $stmt->execute([$auth['userId']]);
    $user = $stmt->fetch();
    if (!$user) {
        destroySession($ctx, 'user');
        throw new HttpError(401, '用户不存在，请重新登录');
    }

    $todayStart = toIntStrict($_GET['today_start'] ?? null);
    if ($todayStart === null || $todayStart < 0) {
        $todayStart = (int)strtotime('today') * 1000;
    }
    $statStmt = $db->prepare(
        "SELECT COUNT(*) AS total_logs, " .
        "COALESCE(SUM(CASE WHEN operation = 'add' AND created_at >= ? THEN duration ELSE 0 END), 0) AS today_add, " .
        "COALESCE(SUM(CASE WHEN operation = 'sub' AND created_at >= ? THEN duration ELSE 0 END), 0) AS today_sub, " .
        "COALESCE(SUM(CASE WHEN operation = 'add' THEN duration ELSE 0 END), 0) AS total_add, " .
        "COALESCE(SUM(CASE WHEN operation = 'sub' THEN duration ELSE 0 END), 0) AS total_sub " .
        "FROM logs WHERE user_id = ?"
    );
    $statStmt->execute([$todayStart, $todayStart, $auth['userId']]);
    $stat = $statStmt->fetch();

    return [
        'username'        => (string)$user['username'],
        'balance_minutes' => (int)$user['balance_minutes'],
        'total_logs'      => (int)($stat['total_logs'] ?? 0),
        'today_add'       => (int)($stat['today_add'] ?? 0),
        'today_sub'       => (int)($stat['today_sub'] ?? 0),
        'total_add'       => (int)($stat['total_add'] ?? 0),
        'total_sub'       => (int)($stat['total_sub'] ?? 0),
    ];
}

function handleModify(array &$ctx): array {
    $auth = requireUser($ctx);
    $body = readJson();
    $operation = $body['operation'] ?? '';
    $dur = toIntStrict($body['duration'] ?? null);

    if ($dur === null || $dur <= 0) throw new HttpError(400, '时间必须是大于0的整数（分钟）');
    if ($dur > MAX_DURATION) throw new HttpError(400, '单次操作时间过大');
    $cleanNote = normalizeNote($body['note'] ?? null);
    if ($operation !== 'add' && $operation !== 'sub') throw new HttpError(400, '无效操作');

    $db = $ctx['db'];
    $now = nowMs();
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($operation === 'add') {
            $upd = $db->prepare('UPDATE users SET balance_minutes = balance_minutes + ? WHERE id = ?');
            $upd->execute([$dur, $auth['userId']]);
            $changed = $upd->rowCount();
        } else {
            $upd = $db->prepare('UPDATE users SET balance_minutes = balance_minutes - ? WHERE id = ? AND balance_minutes >= ?');
            $upd->execute([$dur, $auth['userId'], $dur]);
            $changed = $upd->rowCount();
        }

        if ($changed === 0) {
            $chk = $db->prepare('SELECT 1 AS ok FROM users WHERE id = ?');
            $chk->execute([$auth['userId']]);
            $exists = (bool)$chk->fetch();
            $db->exec('ROLLBACK');
            if (!$exists) throw new HttpError(404, '用户不存在');
            throw new HttpError(400, '剩余时间不足，无法扣除');
        }

        $ins = $db->prepare('INSERT INTO logs (user_id, created_at, operation, duration, note) VALUES (?, ?, ?, ?, ?)');
        $ins->execute([$auth['userId'], $now, $operation, $dur, $cleanNote]);

        $bal = $db->prepare('SELECT balance_minutes FROM users WHERE id = ?');
        $bal->execute([$auth['userId']]);
        $user = $bal->fetch();
        $db->exec('COMMIT');
    } catch (HttpError $e) {
        throw $e;
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $_) {}
        throw $e;
    }

    return ['success' => true, 'newBalance' => (int)$user['balance_minutes']];
}

function queryLogs(PDO $db, int $userId): array {
    $pp = pageParams(10);
    $search = uSlice(trim((string)($_GET['search'] ?? '')), 100);

    $where = ' WHERE user_id = ?';
    $params = [$userId];
    if ($search !== '') {
        $where .= " AND note LIKE ? ESCAPE '\\'";
        $params[] = '%' . escapeLike($search) . '%';
    }

    $sql = 'SELECT id, created_at, operation, duration, note FROM logs' . $where . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?';
    $stmt = $db->prepare($sql);
    $stmt->execute(array_merge($params, [$pp['size'], $pp['offset']]));
    $rows = $stmt->fetchAll();

    $logs = [];
    foreach ($rows as $r) {
        $logs[] = [
            'id'         => (int)$r['id'],
            'created_at' => (int)$r['created_at'],
            'operation'  => (string)$r['operation'],
            'duration'   => (int)$r['duration'],
            'note'       => $r['note'] === null ? '' : (string)$r['note'],
        ];
    }

    $cnt = $db->prepare('SELECT COUNT(*) AS total FROM logs' . $where);
    $cnt->execute($params);
    $totalRes = $cnt->fetch();

    return ['logs' => $logs, 'total' => (int)$totalRes['total']];
}

function handleLogs(array &$ctx): array {
    $auth = requireUser($ctx);
    return queryLogs($ctx['db'], $auth['userId']);
}

function handleLogNote(array &$ctx): array {
    $auth = requireUser($ctx);
    $body = readJson();
    $logId = toId($body['id'] ?? null);
    $cleanNote = normalizeNote($body['note'] ?? null);

    $stmt = $ctx['db']->prepare('UPDATE logs SET note = ? WHERE id = ? AND user_id = ?');
    $stmt->execute([$cleanNote, $logId, $auth['userId']]);
    if ($stmt->rowCount() === 0) throw new HttpError(404, '记录不存在');
    return ['success' => true, 'note' => $cleanNote];
}

function handleSettings(array &$ctx): array {
    $auth = requireUser($ctx);
    $body = readJson();
    $db = $ctx['db'];

    $stmt = $db->prepare('SELECT id, username, password FROM users WHERE id = ?');
    $stmt->execute([$auth['userId']]);
    $user = $stmt->fetch();
    if (!$user) throw new HttpError(404, '用户不存在');

    $key = 'pw:' . $auth['userId'];
    assertNotLocked($db, $key);
    if (!safeEqual((string)$user['password'], strValSafe($body['currentPassword'] ?? ''))) {
        recordFail($db, $key);
        throw new HttpError(400, '旧密码错误');
    }
    clearFails($db, $key);

    $username = (string)$user['username'];
    $password = (string)$user['password'];
    $wantName = trim(strValSafe($body['newUsername'] ?? ''));
    if ($wantName !== '' && $wantName !== $username) {
        $username = cleanUsername($wantName);
    }
    $wantPass = strValSafe($body['newPassword'] ?? '');
    if ($wantPass !== '') {
        checkPassword($wantPass);
        $password = $wantPass;
    }
    if ($username === (string)$user['username'] && $password === (string)$user['password']) {
        throw new HttpError(400, '没有需要修改的内容');
    }

    try {
        $upd = $db->prepare('UPDATE users SET username = ?, password = ? WHERE id = ?');
        $upd->execute([$username, $password, $auth['userId']]);
    } catch (PDOException $e) {
        if (isUniqueError($e)) throw new HttpError(400, '用户名已存在');
        throw $e;
    }

    $del = $db->prepare("DELETE FROM sessions WHERE user_id = ? AND role = 'user'");
    $del->execute([$auth['userId']]);
    $ctx['cookies'][] = makeCookie(USER_COOKIE, '', 0, $ctx['secure']);
    return ['success' => true];
}

// --- 后台管理 API ---
function handleAdminLogin(array &$ctx): array {
    $body = readJson();
    verifyAdminCredentials(
        $ctx['db'],
        strValSafe($body['username'] ?? ''),
        strValSafe($body['password'] ?? '')
    );
    createSession($ctx, 'admin', 0);
    return ['success' => true];
}

function handleAdminLogout(array &$ctx): array {
    destroySession($ctx, 'admin');
    return ['success' => true];
}

function handleAdminMe(array &$ctx): array {
    requireAdmin($ctx);
    return ['success' => true];
}

function handleAdminUsers(array &$ctx): array {
    requireAdmin($ctx);
    $pp = pageParams(20);
    $search = uSlice(trim((string)($_GET['search'] ?? '')), 64);
    $like = '%' . escapeLike($search) . '%';
    $db = $ctx['db'];

    $stmt = $db->prepare(
        "SELECT u.id, u.username, u.password, u.balance_minutes, (SELECT COUNT(*) FROM logs l WHERE l.user_id = u.id) AS log_count " .
        "FROM users u WHERE u.username LIKE ? ESCAPE '\\' ORDER BY u.id DESC LIMIT ? OFFSET ?"
    );
    $stmt->execute([$like, $pp['size'], $pp['offset']]);
    $rows = $stmt->fetchAll();

    $users = [];
    foreach ($rows as $u) {
        $users[] = [
            'id'              => (int)$u['id'],
            'username'        => (string)$u['username'],
            'password'        => (string)$u['password'],
            'balance_minutes' => (int)$u['balance_minutes'],
            'log_count'       => (int)$u['log_count'],
        ];
    }

    $aggStmt = $db->prepare(
        "SELECT COUNT(*) AS total, COALESCE(SUM(balance_minutes), 0) AS sum_minutes FROM users WHERE username LIKE ? ESCAPE '\\'"
    );
    $aggStmt->execute([$like]);
    $agg = $aggStmt->fetch();

    return [
        'users'       => $users,
        'total'       => (int)$agg['total'],
        'sum_minutes' => (int)$agg['sum_minutes'],
    ];
}

function handleAdminUpdateUser(array &$ctx): array {
    requireAdmin($ctx);
    $body = readJson();
    $id = toId($body['id'] ?? null);
    $db = $ctx['db'];

    $stmt = $db->prepare('SELECT id, username, password, balance_minutes FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch();
    if (!$user) throw new HttpError(404, '用户不存在');

    $oldUser = (string)$user['username'];
    $oldPass = (string)$user['password'];
    $oldBalance = (int)$user['balance_minutes'];

    $username = $oldUser;
    if (isset($body['username']) && is_string($body['username']) && trim($body['username']) !== $oldUser) {
        $username = cleanUsername($body['username']);
    }
    $password = $oldPass;
    if (isset($body['password']) && is_string($body['password']) && $body['password'] !== $oldPass) {
        checkPassword($body['password']);
        $password = $body['password'];
    }
    $newBalance = $oldBalance;
    if (array_key_exists('balance_minutes', $body) && $body['balance_minutes'] !== null && $body['balance_minutes'] !== '') {
        $n = toIntStrict($body['balance_minutes']);
        if ($n === null || $n < 0 || $n > MAX_BALANCE) {
            throw new HttpError(400, '总时长必须是 0 到 ' . MAX_BALANCE . ' 之间的整数（分钟）');
        }
        $newBalance = $n;
    }
    $adjustNote = normalizeNote($body['adjust_note'] ?? null);
    $diff = $newBalance - $oldBalance;

    if ($username === $oldUser && $password === $oldPass && $diff === 0) {
        return ['success' => true, 'unchanged' => true];
    }

    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($diff !== 0) {
            $upd = $db->prepare('UPDATE users SET username = ?, password = ?, balance_minutes = ? WHERE id = ? AND balance_minutes = ?');
            $upd->execute([$username, $password, $newBalance, $id, $oldBalance]);
            if ($upd->rowCount() === 0) {
                $db->exec('ROLLBACK');
                throw new HttpError(409, '该用户的时长刚刚发生了变化，请刷新列表后重试');
            }
            $op = $diff > 0 ? 'add' : 'sub';
            $logNote = '[管理员调整]' . ($adjustNote !== '' ? ' ' . $adjustNote : '');
            $ins = $db->prepare('INSERT INTO logs (user_id, created_at, operation, duration, note) VALUES (?, ?, ?, ?, ?)');
            $ins->execute([$id, nowMs(), $op, abs($diff), $logNote]);
        } else {
            $upd = $db->prepare('UPDATE users SET username = ?, password = ? WHERE id = ?');
            $upd->execute([$username, $password, $id]);
        }
        $db->exec('COMMIT');
    } catch (PDOException $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $_) {}
        if (isUniqueError($e)) throw new HttpError(400, '用户名已存在');
        throw $e;
    } catch (HttpError $e) {
        throw $e;
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $_) {}
        throw $e;
    }

    if ($password !== $oldPass || $username !== $oldUser) {
        $del = $db->prepare("DELETE FROM sessions WHERE user_id = ? AND role = 'user'");
        $del->execute([$id]);
    }
    return ['success' => true];
}

function handleAdminLogs(array &$ctx): array {
    requireAdmin($ctx);
    $userId = toId($_GET['user_id'] ?? null);
    $db = $ctx['db'];
    $stmt = $db->prepare('SELECT username, balance_minutes FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user) throw new HttpError(404, '用户不存在');

    $data = queryLogs($db, $userId);
    $data['user'] = [
        'username'        => (string)$user['username'],
        'balance_minutes' => (int)$user['balance_minutes'],
    ];
    return $data;
}

function handleAdminLogNote(array &$ctx): array {
    requireAdmin($ctx);
    $body = readJson();
    $logId = toId($body['id'] ?? null);
    $cleanNote = normalizeNote($body['note'] ?? null);

    $stmt = $ctx['db']->prepare('UPDATE logs SET note = ? WHERE id = ?');
    $stmt->execute([$cleanNote, $logId]);
    if ($stmt->rowCount() === 0) throw new HttpError(404, '记录不存在');
    return ['success' => true, 'note' => $cleanNote];
}

// --- 后台数据导出 API（支持分批游标导出，避免大数据量超限） ---
function handleAdminExport(array &$ctx): array {
    requireAdmin($ctx);
    $db = $ctx['db'];
    $table = (string)($_GET['table'] ?? 'meta');
    $now = nowMs();

    if ($table === 'meta') {
        $uCnt = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $lCnt = (int)$db->query('SELECT COUNT(*) FROM logs')->fetchColumn();
        $sStmt = $db->prepare("SELECT COUNT(*) FROM sessions WHERE role = 'user' AND expires_at > ?");
        $sStmt->execute([$now]);
        $sCnt = (int)$sStmt->fetchColumn();
        return ['users' => $uCnt, 'logs' => $lCnt, 'sessions' => $sCnt, 'exported_at' => $now];
    }

    if ($table === 'users') {
        $afterId = max(0, (int)($_GET['after_id'] ?? 0));
        $limit = min(max((int)($_GET['limit'] ?? 500), 1), 2000);
        $stmt = $db->prepare('SELECT id, username, password, balance_minutes FROM users WHERE id > ? ORDER BY id ASC LIMIT ?');
        $stmt->execute([$afterId, $limit + 1]);
        $rows = $stmt->fetchAll();
        $hasMore = count($rows) > $limit;
        if ($hasMore) array_pop($rows);
        $out = [];
        $lastId = $afterId;
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $lastId = $id;
            $out[] = [
                'id'              => $id,
                'username'        => (string)$r['username'],
                'password'        => (string)$r['password'],
                'balance_minutes' => (int)$r['balance_minutes'],
            ];
        }
        return ['rows' => $out, 'has_more' => $hasMore, 'last_id' => $lastId];
    }

    if ($table === 'logs') {
        $afterId = max(0, (int)($_GET['after_id'] ?? 0));
        $limit = min(max((int)($_GET['limit'] ?? 1000), 1), 3000);
        $stmt = $db->prepare('SELECT id, user_id, created_at, operation, duration, note FROM logs WHERE id > ? ORDER BY id ASC LIMIT ?');
        $stmt->execute([$afterId, $limit + 1]);
        $rows = $stmt->fetchAll();
        $hasMore = count($rows) > $limit;
        if ($hasMore) array_pop($rows);
        $out = [];
        $lastId = $afterId;
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $lastId = $id;
            $out[] = [
                'id'         => $id,
                'user_id'    => (int)$r['user_id'],
                'created_at' => (int)$r['created_at'],
                'operation'  => (string)$r['operation'],
                'duration'   => (int)$r['duration'],
                'note'       => $r['note'] === null ? '' : (string)$r['note'],
            ];
        }
        return ['rows' => $out, 'has_more' => $hasMore, 'last_id' => $lastId];
    }

    if ($table === 'sessions') {
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $limit = min(max((int)($_GET['limit'] ?? 500), 1), 2000);
        $stmt = $db->prepare("SELECT token, user_id, role, expires_at FROM sessions WHERE role = 'user' AND expires_at > ? ORDER BY token ASC LIMIT ? OFFSET ?");
        $stmt->execute([$now, $limit + 1, $offset]);
        $rows = $stmt->fetchAll();
        $hasMore = count($rows) > $limit;
        if ($hasMore) array_pop($rows);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'token'      => (string)$r['token'],
                'user_id'    => (int)$r['user_id'],
                'role'       => 'user',
                'expires_at' => (int)$r['expires_at'],
            ];
        }
        return ['rows' => $out, 'has_more' => $hasMore, 'next_offset' => $offset + count($out)];
    }

    throw new HttpError(400, '无效的导出表参数');
}

// --- 后台数据迁移 / 导入接收 API（支持旧 Worker 远程一键推送 + 本地 JSON 分批导入） ---
function dropMigrateTables(PDO $db): void {
    $db->exec('DROP TABLE IF EXISTS _mig_logs');
    $db->exec('DROP TABLE IF EXISTS _mig_sessions');
    $db->exec('DROP TABLE IF EXISTS _mig_users');
    $db->exec('DROP TABLE IF EXISTS _mig_meta');
}

function loadMigrateMeta(PDO $db, string $token): array {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
        throw new HttpError(401, '迁移令牌无效，请重新开始迁移');
    }
    $exists = $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='_mig_meta'")->fetchColumn();
    if (!$exists) {
        throw new HttpError(400, '迁移会话不存在或已结束，请重新开始');
    }
    $meta = [];
    foreach ($db->query('SELECT k, v FROM _mig_meta')->fetchAll() as $row) {
        $meta[$row['k']] = (string)$row['v'];
    }
    if (!isset($meta['token']) || !safeEqual($meta['token'], $token)) {
        throw new HttpError(401, '迁移令牌不匹配或已被新的迁移任务覆盖');
    }
    $startedAt = (int)($meta['started_at'] ?? 0);
    if (nowMs() - $startedAt > MIGRATE_TTL) {
        dropMigrateTables($db);
        throw new HttpError(400, '迁移会话已超时，请重新开始');
    }
    return $meta;
}

function initMigrateStaging(PDO $db, string $mode, bool $includeSessions): string {
    if ($mode !== 'replace' && $mode !== 'merge') {
        throw new HttpError(400, '无效的迁移模式');
    }
    $migToken = randomToken();

    $db->exec('BEGIN IMMEDIATE');
    try {
        dropMigrateTables($db);
        $db->exec('CREATE TABLE _mig_meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
        $db->exec('CREATE TABLE _mig_users (id INTEGER PRIMARY KEY, username TEXT NOT NULL, password TEXT NOT NULL, balance_minutes INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE _mig_logs (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, created_at INTEGER NOT NULL, operation TEXT NOT NULL, duration INTEGER NOT NULL, note TEXT)');
        $db->exec('CREATE TABLE _mig_sessions (token TEXT PRIMARY KEY, user_id INTEGER NOT NULL, role TEXT NOT NULL, expires_at INTEGER NOT NULL)');

        $ins = $db->prepare('INSERT INTO _mig_meta (k, v) VALUES (?, ?)');
        $ins->execute(['token', $migToken]);
        $ins->execute(['mode', $mode]);
        $ins->execute(['include_sessions', $includeSessions ? '1' : '0']);
        $ins->execute(['started_at', (string)nowMs()]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $_) {}
        throw $e;
    }

    return $migToken;
}

function stageMigrateRows(PDO $db, string $table, array $rows): int {
    $accepted = 0;
    $now = nowMs();

    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($table === 'users') {
            $stmt = $db->prepare('INSERT OR REPLACE INTO _mig_users (id, username, password, balance_minutes) VALUES (?, ?, ?, ?)');
            foreach ($rows as $r) {
                if (!is_array($r)) continue;
                $id = toIntStrict($r['id'] ?? null);
                $username = trim(strValSafe($r['username'] ?? ''));
                $password = strValSafe($r['password'] ?? '');
                $bal = toIntStrict($r['balance_minutes'] ?? 0);
                if ($id === null || $id <= 0 || $username === '' || $password === '' || $bal === null || $bal < 0) {
                    continue;
                }
                $stmt->execute([$id, $username, $password, $bal]);
                $accepted++;
            }
        } elseif ($table === 'logs') {
            $stmt = $db->prepare('INSERT OR REPLACE INTO _mig_logs (id, user_id, created_at, operation, duration, note) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($rows as $r) {
                if (!is_array($r)) continue;
                $id = toIntStrict($r['id'] ?? null);
                $uid = toIntStrict($r['user_id'] ?? null);
                $createdAt = toIntStrict($r['created_at'] ?? null);
                $op = strValSafe($r['operation'] ?? '');
                $dur = toIntStrict($r['duration'] ?? null);
                $note = isset($r['note']) && is_string($r['note']) ? $r['note'] : '';
                if ($id === null || $id <= 0 || $uid === null || $uid <= 0 || $createdAt === null || $createdAt < 0 || ($op !== 'add' && $op !== 'sub') || $dur === null || $dur <= 0) {
                    continue;
                }
                $stmt->execute([$id, $uid, $createdAt, $op, $dur, $note]);
                $accepted++;
            }
        } elseif ($table === 'sessions') {
            $stmt = $db->prepare('INSERT OR REPLACE INTO _mig_sessions (token, user_id, role, expires_at) VALUES (?, ?, ?, ?)');
            foreach ($rows as $r) {
                if (!is_array($r)) continue;
                $tok = strValSafe($r['token'] ?? '');
                $uid = toIntStrict($r['user_id'] ?? null);
                $role = strValSafe($r['role'] ?? 'user');
                $exp = toIntStrict($r['expires_at'] ?? null);
                if (!preg_match('/^[0-9a-f]{64}$/', $tok) || $uid === null || $uid <= 0 || $role !== 'user' || $exp === null || $exp <= $now) {
                    continue;
                }
                $stmt->execute([$tok, $uid, 'user', $exp]);
                $accepted++;
            }
        } else {
            $db->exec('ROLLBACK');
            throw new HttpError(400, '无效的数据表名');
        }
        $db->exec('COMMIT');
    } catch (HttpError $e) {
        throw $e;
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $_) {}
        throw $e;
    }

    return $accepted;
}

function commitMigrateStaging(PDO $db, string $mode, bool $includeSessions): array {
    $now = nowMs();
    $importedUsers = 0;
    $skippedUsers = 0;
    $importedLogs = 0;
    $importedSessions = 0;

    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($mode === 'replace') {
            // 先删子表 logs，再删父表 users，满足外键约束；保留后台 admin 会话避免管理员掉线
            $db->exec('DELETE FROM logs');
            $db->exec('DELETE FROM users');
            $db->exec("DELETE FROM sessions WHERE role = 'user'");

            $hasSeq = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='sqlite_sequence'")->fetchColumn();
            if ($hasSeq) {
                $db->exec("DELETE FROM sqlite_sequence WHERE name IN ('users', 'logs')");
            }

            $insU = $db->prepare('INSERT INTO users (id, username, password, balance_minutes) SELECT id, username, password, balance_minutes FROM _mig_users ORDER BY id ASC');
            $insU->execute();
            $importedUsers = $insU->rowCount();

            $insL = $db->prepare('INSERT INTO logs (id, user_id, created_at, operation, duration, note) SELECT l.id, l.user_id, l.created_at, l.operation, l.duration, l.note FROM _mig_logs l WHERE EXISTS (SELECT 1 FROM users u WHERE u.id = l.user_id) ORDER BY l.id ASC');
            $insL->execute();
            $importedLogs = $insL->rowCount();

            if ($includeSessions) {
                $insS = $db->prepare("INSERT OR IGNORE INTO sessions (token, user_id, role, expires_at) SELECT s.token, s.user_id, 'user', s.expires_at FROM _mig_sessions s WHERE s.expires_at > ? AND EXISTS (SELECT 1 FROM users u WHERE u.id = s.user_id)");
                $insS->execute([$now]);
                $importedSessions = $insS->rowCount();
            }
        } else {
            // merge：仅导入目标库中尚不存在的新用户及其日志（按用户名去重，不覆盖已有用户）
            $existMap = [];
            foreach ($db->query('SELECT username FROM users')->fetchAll() as $row) {
                $existMap[(string)$row['username']] = true;
            }

            $idMap = [];
            $insU = $db->prepare('INSERT INTO users (username, password, balance_minutes) VALUES (?, ?, ?)');
            foreach ($db->query('SELECT id, username, password, balance_minutes FROM _mig_users ORDER BY id ASC')->fetchAll() as $u) {
                $uname = (string)$u['username'];
                if (isset($existMap[$uname])) {
                    $skippedUsers++;
                    continue;
                }
                $insU->execute([$uname, (string)$u['password'], (int)$u['balance_minutes']]);
                $newId = (int)$db->lastInsertId();
                $idMap[(int)$u['id']] = $newId;
                $existMap[$uname] = true;
                $importedUsers++;
            }

            if (!empty($idMap)) {
                $insL = $db->prepare('INSERT INTO logs (user_id, created_at, operation, duration, note) VALUES (?, ?, ?, ?, ?)');
                foreach ($db->query('SELECT user_id, created_at, operation, duration, note FROM _mig_logs ORDER BY id ASC')->fetchAll() as $l) {
                    $oldUid = (int)$l['user_id'];
                    if (!isset($idMap[$oldUid])) continue;
                    $insL->execute([
                        $idMap[$oldUid],
                        (int)$l['created_at'],
                        (string)$l['operation'],
                        (int)$l['duration'],
                        $l['note'] === null ? '' : (string)$l['note'],
                    ]);
                    $importedLogs++;
                }

                if ($includeSessions) {
                    $insS = $db->prepare("INSERT OR IGNORE INTO sessions (token, user_id, role, expires_at) VALUES (?, ?, 'user', ?)");
                    $sStmt = $db->prepare('SELECT token, user_id, expires_at FROM _mig_sessions WHERE expires_at > ?');
                    $sStmt->execute([$now]);
                    foreach ($sStmt->fetchAll() as $s) {
                        $oldUid = (int)$s['user_id'];
                        if (!isset($idMap[$oldUid])) continue;
                        $insS->execute([(string)$s['token'], $idMap[$oldUid], (int)$s['expires_at']]);
                        $importedSessions += $insS->rowCount();
                    }
                }
            }
        }

        dropMigrateTables($db);
        $db->exec('COMMIT');
    } catch (PDOException $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $_) {}
        if (isUniqueError($e)) throw new HttpError(400, '导入数据中存在重复用户名，已回滚');
        throw $e;
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $_) {}
        throw $e;
    }

    return [
        'success'           => true,
        'mode'              => $mode,
        'imported_users'    => $importedUsers,
        'skipped_users'     => $skippedUsers,
        'imported_logs'     => $importedLogs,
        'imported_sessions' => $importedSessions,
    ];
}

function handleAdminMigrate(array &$ctx): array {
    $body = readJson();
    $action = strValSafe($body['action'] ?? '');
    $db = $ctx['db'];

    if ($action === 'init') {
        // 允许已登录的 PHP 后台管理员直接导入，或由旧 Worker 携带 PHP 后台账密远程认证
        $authedAdmin = getAuth($ctx, 'admin');
        if (!$authedAdmin) {
            verifyAdminCredentials(
                $db,
                strValSafe($body['admin_username'] ?? ''),
                strValSafe($body['admin_password'] ?? '')
            );
        }

        $mode = strValSafe($body['mode'] ?? 'replace');
        $includeSessions = !empty($body['include_sessions']);
        $migToken = initMigrateStaging($db, $mode, $includeSessions);
        return ['success' => true, 'token' => $migToken];
    }

    if ($action === 'abort') {
        $token = strValSafe($body['token'] ?? '');
        $authedAdmin = getAuth($ctx, 'admin');
        if (!$authedAdmin) {
            loadMigrateMeta($db, $token);
        }
        dropMigrateTables($db);
        return ['success' => true];
    }

    if ($action === 'chunk') {
        $token = strValSafe($body['token'] ?? '');
        loadMigrateMeta($db, $token);

        $table = strValSafe($body['table'] ?? '');
        $rows = $body['rows'] ?? null;
        if (!is_array($rows)) throw new HttpError(400, '分片数据格式错误');
        if (count($rows) > 5000) throw new HttpError(400, '单次分片条数过多');

        $accepted = stageMigrateRows($db, $table, $rows);
        return ['success' => true, 'accepted' => $accepted];
    }

    if ($action === 'commit') {
        $token = strValSafe($body['token'] ?? '');
        $meta = loadMigrateMeta($db, $token);
        $mode = $meta['mode'] ?? 'replace';
        $includeSessions = ($meta['include_sessions'] ?? '0') === '1';
        return commitMigrateStaging($db, $mode, $includeSessions);
    }

    throw new HttpError(400, '无效的迁移操作');
}

// --- 直连 Cloudflare D1 REST API 拉取（完全绕开 Worker 请求限额） ---
function cfD1Query(string $accountId, string $databaseId, string $apiToken, string $sql): array {
    $apiBase = rtrim(envStr('CF_API_BASE', 'https://api.cloudflare.com/client/v4'), '/');
    $url = $apiBase . '/accounts/' . rawurlencode($accountId) . '/d1/database/' . rawurlencode($databaseId) . '/query';
    $payload = json_encode(['sql' => $sql], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $status = 0;
    $respBody = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $apiToken,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ]);
        $res = curl_exec($ch);
        if ($res === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new HttpError(502, '无法连接 Cloudflare API：' . $err);
        }
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $respBody = (string)$res;
        curl_close($ch);
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Authorization: Bearer {$apiToken}\r\nContent-Type: application/json\r\nAccept: application/json\r\n",
                'content'       => $payload,
                'timeout'       => 30,
                'ignore_errors' => true,
            ],
        ]);
        $res = @file_get_contents($url, false, $ctx);
        if ($res === false) {
            throw new HttpError(502, '无法连接 Cloudflare API（请确认服务器开启了 curl 扩展或 allow_url_fopen 与 openssl）');
        }
        $respBody = (string)$res;
        if (isset($http_response_header[0]) && preg_match('/HTTP\/\S+\s+(\d{3})/', $http_response_header[0], $m)) {
            $status = (int)$m[1];
        }
    }

    $data = json_decode($respBody, true);
    if (!is_array($data)) {
        throw new HttpError(502, 'Cloudflare API 返回了非 JSON 响应 (HTTP ' . $status . ')');
    }
    if (empty($data['success'])) {
        $errMsg = 'HTTP ' . $status;
        if (!empty($data['errors'][0]['message'])) {
            $errMsg = (string)$data['errors'][0]['message'];
        }
        throw new HttpError($status >= 400 && $status < 500 ? $status : 502, 'Cloudflare D1 API 错误：' . $errMsg);
    }
    $first = $data['result'][0] ?? null;
    if (!is_array($first) || !isset($first['results']) || !is_array($first['results'])) {
        return [];
    }
    return $first['results'];
}

function validateCfD1Creds(array $body): array {
    $accountId = trim(strValSafe($body['account_id'] ?? ''));
    $databaseId = trim(strValSafe($body['database_id'] ?? ''));
    $apiToken = trim(strValSafe($body['api_token'] ?? ''));

    if (!preg_match('/^[0-9a-fA-F]{32}$/', $accountId)) {
        throw new HttpError(400, 'Account ID 格式错误（应为 32 位十六进制字符串）');
    }
    if (!preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $databaseId)) {
        throw new HttpError(400, 'Database ID 格式错误（应为 UUID 格式，如 xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx）');
    }
    if ($apiToken === '' || strlen($apiToken) > 256 || preg_match('/[\r\n]/', $apiToken)) {
        throw new HttpError(400, '请填写有效的 Cloudflare API Token');
    }
    return [$accountId, $databaseId, $apiToken];
}

function handleAdminD1Pull(array &$ctx): array {
    requireAdmin($ctx);
    $body = readJson();
    $step = strValSafe($body['step'] ?? '');
    [$accountId, $databaseId, $apiToken] = validateCfD1Creds($body);
    $db = $ctx['db'];
    $now = nowMs();

    if ($step === 'init') {
        $mode = strValSafe($body['mode'] ?? 'replace');
        $includeSessions = !empty($body['include_sessions']);

        // 统计远程 D1 数据量（同时验证 Token / Account ID / Database ID 是否有效）
        $uRows = cfD1Query($accountId, $databaseId, $apiToken, 'SELECT COUNT(*) AS c FROM users');
        $lRows = cfD1Query($accountId, $databaseId, $apiToken, 'SELECT COUNT(*) AS c FROM logs');
        $sCnt = 0;
        if ($includeSessions) {
            try {
                $sRows = cfD1Query($accountId, $databaseId, $apiToken, "SELECT COUNT(*) AS c FROM sessions WHERE role = 'user' AND expires_at > " . $now);
                $sCnt = (int)($sRows[0]['c'] ?? 0);
            } catch (HttpError $e) {
                $sCnt = 0;
            }
        }

        $migToken = initMigrateStaging($db, $mode, $includeSessions);
        return [
            'success' => true,
            'token'   => $migToken,
            'counts'  => [
                'users'    => (int)($uRows[0]['c'] ?? 0),
                'logs'     => (int)($lRows[0]['c'] ?? 0),
                'sessions' => $sCnt,
            ],
        ];
    }

    if ($step === 'pull') {
        $token = strValSafe($body['token'] ?? '');
        loadMigrateMeta($db, $token);
        $table = strValSafe($body['table'] ?? '');

        if ($table === 'users') {
            $afterId = max(0, (int)($body['after_id'] ?? 0));
            $limit = 500;
            $rows = cfD1Query($accountId, $databaseId, $apiToken, 'SELECT id, username, password, balance_minutes FROM users WHERE id > ' . $afterId . ' ORDER BY id ASC LIMIT ' . ($limit + 1));
            $hasMore = count($rows) > $limit;
            if ($hasMore) array_pop($rows);
            $lastId = $afterId;
            if (!empty($rows)) {
                $lastRow = $rows[count($rows) - 1];
                $lastId = (int)($lastRow['id'] ?? $afterId);
                stageMigrateRows($db, 'users', $rows);
            }
            return ['success' => true, 'pulled' => count($rows), 'has_more' => $hasMore, 'last_id' => $lastId];
        }

        if ($table === 'logs') {
            $afterId = max(0, (int)($body['after_id'] ?? 0));
            $limit = 1000;
            $rows = cfD1Query($accountId, $databaseId, $apiToken, 'SELECT id, user_id, created_at, operation, duration, note FROM logs WHERE id > ' . $afterId . ' ORDER BY id ASC LIMIT ' . ($limit + 1));
            $hasMore = count($rows) > $limit;
            if ($hasMore) array_pop($rows);
            $lastId = $afterId;
            if (!empty($rows)) {
                $lastRow = $rows[count($rows) - 1];
                $lastId = (int)($lastRow['id'] ?? $afterId);
                stageMigrateRows($db, 'logs', $rows);
            }
            return ['success' => true, 'pulled' => count($rows), 'has_more' => $hasMore, 'last_id' => $lastId];
        }

        if ($table === 'sessions') {
            $offset = max(0, (int)($body['offset'] ?? 0));
            $limit = 500;
            $rows = cfD1Query($accountId, $databaseId, $apiToken, "SELECT token, user_id, role, expires_at FROM sessions WHERE role = 'user' AND expires_at > " . $now . ' ORDER BY token ASC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset);
            $hasMore = count($rows) > $limit;
            if ($hasMore) array_pop($rows);
            if (!empty($rows)) {
                stageMigrateRows($db, 'sessions', $rows);
            }
            return ['success' => true, 'pulled' => count($rows), 'has_more' => $hasMore, 'next_offset' => $offset + count($rows)];
        }

        throw new HttpError(400, '无效的数据表名');
    }

    throw new HttpError(400, '无效的拉取步骤');
}

// --- 导入 wrangler d1 export / Cloudflare 控制台导出的 .sql 文件 ---
function handleAdminImportSql(array &$ctx): array {
    requireAdmin($ctx);
    $body = readJson();
    $sql = strValSafe($body['sql'] ?? '');
    if (trim($sql) === '') throw new HttpError(400, 'SQL 内容不能为空');

    $mode = strValSafe($body['mode'] ?? 'replace');
    $includeSessions = !empty($body['include_sessions']);
    $db = $ctx['db'];

    // 在独立的内存 SQLite 中解析 D1 导出的 .sql，自动忽略 _cf_KV / d1_migrations 等无关表
    try {
        $mem = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $mem->exec('PRAGMA foreign_keys = OFF');
        $mem->exec($sql);
    } catch (PDOException $e) {
        throw new HttpError(400, 'SQL 文件解析失败：' . $e->getMessage());
    }

    $hasTable = function (string $name) use ($mem): bool {
        $st = $mem->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $st->execute([$name]);
        return (bool)$st->fetchColumn();
    };

    if (!$hasTable('users')) {
        throw new HttpError(400, 'SQL 文件中未找到 users 表，请确认是手机管理器的 D1 导出文件');
    }

    $users = $mem->query('SELECT id, username, password, balance_minutes FROM users ORDER BY id ASC')->fetchAll();
    $logs = $hasTable('logs')
        ? $mem->query('SELECT id, user_id, created_at, operation, duration, note FROM logs ORDER BY id ASC')->fetchAll()
        : [];
    $sessions = ($includeSessions && $hasTable('sessions'))
        ? $mem->query("SELECT token, user_id, role, expires_at FROM sessions WHERE role = 'user' AND expires_at > " . nowMs())->fetchAll()
        : [];
    $mem = null;

    initMigrateStaging($db, $mode, $includeSessions);
    try {
        foreach (array_chunk($users, 1000) as $chunk) stageMigrateRows($db, 'users', $chunk);
        foreach (array_chunk($logs, 2000) as $chunk) stageMigrateRows($db, 'logs', $chunk);
        if ($includeSessions) {
            foreach (array_chunk($sessions, 1000) as $chunk) stageMigrateRows($db, 'sessions', $chunk);
        }
        return commitMigrateStaging($db, $mode, $includeSessions);
    } catch (Throwable $e) {
        try { dropMigrateTables($db); } catch (Throwable $_) {}
        throw $e;
    }
}

// --- 主入口分发 ---
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$route = resolveRoute();

if (strpos($route, '/api/') !== 0) {
    if ($route === '/admin') {
        sendHtml(renderAdminHtml());
    }
    sendHtml(renderUserHtml());
}

$routes = [
    'POST /api/register'           => 'handleRegister',
    'POST /api/login'              => 'handleLogin',
    'POST /api/logout'             => 'handleLogout',
    'GET /api/profile'             => 'handleProfile',
    'POST /api/modify'             => 'handleModify',
    'GET /api/logs'                => 'handleLogs',
    'POST /api/logs/note'          => 'handleLogNote',
    'POST /api/settings'           => 'handleSettings',

    'POST /api/admin/login'        => 'handleAdminLogin',
    'POST /api/admin/logout'       => 'handleAdminLogout',
    'GET /api/admin/me'            => 'handleAdminMe',
    'GET /api/admin/users'         => 'handleAdminUsers',
    'POST /api/admin/users/update' => 'handleAdminUpdateUser',
    'GET /api/admin/logs'          => 'handleAdminLogs',
    'POST /api/admin/logs/note'    => 'handleAdminLogNote',
    'GET /api/admin/export'        => 'handleAdminExport',
    'POST /api/admin/migrate'      => 'handleAdminMigrate',
    'POST /api/admin/d1-pull'      => 'handleAdminD1Pull',
    'POST /api/admin/import-sql'   => 'handleAdminImportSql',
];

try {
    $key = $method . ' ' . $route;
    if (!isset($routes[$key])) {
        throw new HttpError(404, '接口不存在');
    }
    $ctx = [
        'db'      => getDb(),
        'secure'  => isHttps(),
        'cookies' => [],
    ];
    $handler = $routes[$key];
    $res = $handler($ctx);
    sendJson($res, 200, $ctx['cookies']);
} catch (HttpError $e) {
    sendJson(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log('[phone-manager] ' . $e->getMessage());
    sendJson(['error' => '服务器内部错误，请稍后重试'], 500);
}

// --- 前端 HTML 模板（用户端） ---
function renderUserHtml(): string {
    return <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>手机管理器</title>
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, sans-serif; }
    body { background-color: #f5f7fa; color: #333; padding-bottom: 50px; }
    .header { display: flex; justify-content: space-between; align-items: center; padding: 20px; background: #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.05); position: sticky; top: 0; z-index: 100; }
    .header h1 { font-size: 20px; color: #333; }
    .header-right { display: flex; align-items: center; gap: 8px; }
    .header-user { font-size: 13px; color: #666; max-width: 120px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .btn { padding: 8px 16px; border: none; border-radius: 6px; cursor: pointer; font-size: 14px; transition: 0.2s; }
    .btn:disabled { opacity: 0.6; cursor: not-allowed; }
    .btn-primary { background: #007bff; color: #fff; }
    .btn-primary:hover:not(:disabled) { background: #0056b3; }
    .btn-secondary { background: #e9ecef; color: #333; }
    .btn-link { background: none; border: none; color: #007bff; cursor: pointer; font-size: 13px; padding: 2px 0; white-space: nowrap; }
    .container { max-width: 800px; margin: 20px auto; padding: 0 15px; }
    .card { background: #fff; border-radius: 12px; padding: 20px; box-shadow: 0 2px 8px rgba(0,0,0,0.05); margin-bottom: 20px; }
    .time-display { text-align: center; padding: 30px 0 20px; }
    .time-display .time { font-size: 48px; color: #007bff; font-weight: bold; }
    .time-display span { font-size: 16px; color: #666; margin-left: 5px; }
    .stats-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; max-width: 480px; margin: 18px auto 0; }
    .stat-item { background: #f8f9fa; border: 1px solid #eef1f5; border-radius: 10px; padding: 10px 12px; text-align: center; }
    .stat-label { font-size: 12px; color: #888; margin-bottom: 4px; }
    .stat-value { font-size: 15px; font-weight: 600; color: #333; }
    .stat-value.add { color: #28a745; }
    .stat-value.sub { color: #dc3545; }
    @media (min-width: 560px) { .stats-grid { grid-template-columns: repeat(4, 1fr); max-width: 640px; } }
    .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); justify-content: center; align-items: center; z-index: 200; }
    .modal.active { display: flex; }
    .modal-content { background: #fff; padding: 20px; border-radius: 12px; width: 90%; max-width: 400px; max-height: 90vh; overflow-y: auto; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-size: 14px; color: #666; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 6px; font-size: 14px; }
    .form-group textarea { resize: vertical; height: 80px; }
    .radio-group { display: flex; gap: 15px; }
    .radio-group label { display: flex; align-items: center; gap: 5px; }
    .radio-group input { width: auto; }
    .modal-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }
    .log-item { padding: 15px 0; border-bottom: 1px solid #eee; }
    .log-item:last-child { border-bottom: none; }
    .log-meta { font-size: 12px; color: #999; margin-bottom: 5px; display: flex; justify-content: space-between; }
    .log-duration { font-weight: bold; color: #333; }
    .log-duration.sub { color: #dc3545; }
    .log-duration.add { color: #28a745; }
    .log-note-row { display: flex; align-items: flex-start; gap: 10px; margin-top: 5px; }
    .log-note { flex: 1; font-size: 14px; color: #555; background: #f8f9fa; padding: 8px; border-radius: 4px; white-space: pre-wrap; word-break: break-word; }
    .log-note.empty { color: #aaa; }
    .toolbar { display: flex; gap: 10px; margin-bottom: 15px; flex-wrap: wrap; align-items: center; }
    .toolbar input { flex: 1; min-width: 150px; padding: 8px; border: 1px solid #ddd; border-radius: 6px; }
    .toolbar select { padding: 8px; border: 1px solid #ddd; border-radius: 6px; }
    .pagination { display: flex; justify-content: center; gap: 10px; margin-top: 20px; align-items: center; }
    .auth-container { max-width: 400px; margin: 50px auto; padding: 0 15px; }
  </style>
</head>
<body>

  <!-- 认证界面 -->
  <div id="authView" class="auth-container">
    <div class="card">
      <h2 style="text-align:center; margin-bottom:20px;" id="authTitle">登录</h2>
      <div class="form-group">
        <label>账号</label>
        <input type="text" id="authUsername" placeholder="请输入账号" autocomplete="username">
      </div>
      <div class="form-group">
        <label>密码</label>
        <input type="password" id="authPassword" placeholder="请输入密码" autocomplete="current-password">
      </div>
      <button class="btn btn-primary" id="authBtn" style="width:100%" onclick="handleAuth()">登录</button>
      <p id="authToggle" style="text-align:center; margin-top:15px; color:#007bff; cursor:pointer;" onclick="toggleAuthMode()">没有账号？去注册</p>
    </div>
  </div>

  <!-- 主界面 -->
  <div id="appView" style="display:none;">
    <div class="header">
      <h1>手机管理器</h1>
      <div class="header-right">
        <span class="header-user" id="headerUser"></span>
        <button class="btn btn-secondary" onclick="showSettings()">设置</button>
        <button class="btn btn-secondary" onclick="logout()">退出</button>
      </div>
    </div>

    <div class="container">
      <div class="card">
        <div class="time-display">
          <span class="time" id="hours">0</span><span>小时</span>
          <span class="time" id="minutes" style="margin-left:15px;">0</span><span>分钟</span>
          <div class="stats-grid">
            <div class="stat-item">
              <div class="stat-label">累计赚取</div>
              <div class="stat-value add" id="statTotalAdd">0分</div>
            </div>
            <div class="stat-item">
              <div class="stat-label">累计花费</div>
              <div class="stat-value sub" id="statTotalSub">0分</div>
            </div>
            <div class="stat-item">
              <div class="stat-label">今日增加</div>
              <div class="stat-value add" id="statTodayAdd">0分</div>
            </div>
            <div class="stat-item">
              <div class="stat-label">今日消耗</div>
              <div class="stat-value sub" id="statTodaySub">0分</div>
            </div>
          </div>
          <div style="margin-top:20px;">
            <button class="btn btn-primary" onclick="openModal()">操作时间</button>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="toolbar">
          <input type="text" id="searchInput" placeholder="搜索备注..." onkeyup="if(event.key==='Enter') doSearch()">
          <button class="btn btn-secondary" onclick="doSearch()">搜索</button>
        </div>
        <div class="toolbar">
          <select id="viewMode" onchange="resetLogs()">
            <option value="pagination">分页模式</option>
            <option value="loadmore">加载更多模式</option>
          </select>
          <select id="pageSize" onchange="resetLogs()">
            <option value="10">每页 10 条</option>
            <option value="20">每页 20 条</option>
            <option value="50">每页 50 条</option>
            <option value="100">每页 100 条</option>
          </select>
        </div>
        <div id="logsList"></div>
        <div id="pagination" class="pagination" style="display:none;">
          <button class="btn btn-secondary" id="prevBtn" onclick="changePage(-1)">上一页</button>
          <span id="pageInfo">1/1</span>
          <button class="btn btn-secondary" id="nextBtn" onclick="changePage(1)">下一页</button>
        </div>
        <div id="loadMore" style="text-align:center; margin-top:15px; display:none;">
          <button class="btn btn-secondary" onclick="loadMoreLogs()">加载更多</button>
        </div>
      </div>
    </div>
  </div>

  <!-- 操作时间弹窗 -->
  <div class="modal" id="timeModal">
    <div class="modal-content">
      <h3 style="margin-bottom:15px;">修改使用时间</h3>
      <div class="form-group">
        <label>操作</label>
        <div class="radio-group">
          <label><input type="radio" name="op" value="add" checked> 增加</label>
          <label><input type="radio" name="op" value="sub"> 减少</label>
        </div>
      </div>
      <div class="form-group">
        <label>时间 (小时)</label>
        <input type="number" id="modalHours" value="0" min="0">
      </div>
      <div class="form-group">
        <label>时间 (分钟)</label>
        <input type="number" id="modalMins" value="0" min="0">
      </div>
      <div class="form-group">
        <label>备注 (选填，低于200字)</label>
        <textarea id="modalNote" maxlength="200"></textarea>
      </div>
      <div class="modal-actions">
        <button class="btn btn-secondary" id="timeCancelBtn" onclick="closeModal('timeModal')">取消</button>
        <button class="btn btn-primary" id="submitBtn" onclick="submitTime()">添加</button>
      </div>
    </div>
  </div>

  <!-- 编辑备注弹窗 -->
  <div class="modal" id="noteModal">
    <div class="modal-content">
      <h3 style="margin-bottom:15px;">编辑备注</h3>
      <div class="form-group">
        <label>备注 (低于200字，留空则清除备注)</label>
        <textarea id="noteText" maxlength="200"></textarea>
      </div>
      <div class="modal-actions">
        <button class="btn btn-secondary" onclick="closeModal('noteModal')">取消</button>
        <button class="btn btn-primary" id="noteSaveBtn" onclick="saveNote()">保存</button>
      </div>
    </div>
  </div>

  <!-- 设置弹窗 -->
  <div class="modal" id="settingsModal">
    <div class="modal-content">
      <h3 style="margin-bottom:15px;">修改账号密码</h3>
      <div class="form-group">
        <label>旧密码 (验证身份)</label>
        <input type="password" id="currentPass" placeholder="必填" autocomplete="current-password">
      </div>
      <div class="form-group">
        <label>新账号 (不修改留空)</label>
        <input type="text" id="newUsername" placeholder="留空则不修改" autocomplete="off">
      </div>
      <div class="form-group">
        <label>新密码 (不修改留空，至少6位)</label>
        <input type="password" id="newPassword" placeholder="留空则不修改" autocomplete="new-password">
      </div>
      <div class="form-group">
        <label>确认新密码</label>
        <input type="password" id="confirmPassword" placeholder="再输入一次新密码" autocomplete="new-password">
      </div>
      <div class="modal-actions">
        <button class="btn btn-secondary" onclick="closeModal('settingsModal')">取消</button>
        <button class="btn btn-primary" id="settingsSaveBtn" onclick="saveSettings()">保存</button>
      </div>
    </div>
  </div>

  <script>
    var isLoginMode = true;
    var currentPage = 1;
    var totalLogs = 0;
    var logsReqSeq = 0;
    var logCache = {};
    var editingLogId = null;
    var authBusy = false;
    var submitting = false;
    var noteSaving = false;
    var settingsSaving = false;

    function $(id) { return document.getElementById(id); }

    function apiUrl(path) {
      var qIdx = path.indexOf('?');
      var route = qIdx >= 0 ? path.slice(0, qIdx) : path;
      var qs = qIdx >= 0 ? '&' + path.slice(qIdx + 1) : '';
      return '?_r=' + encodeURIComponent(route) + qs;
    }

    function esc(s) {
      return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
      });
    }

    function fmtDuration(min) {
      var h = Math.floor(min / 60);
      var m = min % 60;
      if (h > 0 && m > 0) return h + '时' + m + '分';
      if (h > 0) return h + '时';
      return m + '分';
    }

    // 统一请求：登录过期时自动回到登录页
    async function api(url, opts) {
      opts = opts || {};
      var init = { method: 'GET', headers: {} };
      if (opts.body !== undefined) {
        init.method = 'POST';
        init.headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(opts.body);
      }
      var res;
      try {
        res = await fetch(apiUrl(url), init);
      } catch (e) {
        throw new Error('网络异常，请稍后重试');
      }
      var data = null;
      try { data = await res.json(); } catch (e) {}
      if (res.status === 401 && $('appView').style.display !== 'none') {
        showAuth();
        throw new Error((data && data.error) || '登录已过期，请重新登录');
      }
      if (!res.ok) throw new Error((data && data.error) || ('请求失败 (' + res.status + ')'));
      return data;
    }

    function showAuth() {
      $('appView').style.display = 'none';
      $('authView').style.display = 'block';
      ['timeModal', 'noteModal', 'settingsModal'].forEach(function (id) { closeModal(id); });
    }

    function todayStartMs() {
      var d = new Date();
      d.setHours(0, 0, 0, 0);
      return d.getTime();
    }

    function updateStats(profile) {
      var totalAdd = Number(profile.total_add) || 0;
      var totalSub = Number(profile.total_sub) || 0;
      var todayAdd = Number(profile.today_add) || 0;
      var todaySub = Number(profile.today_sub) || 0;
      $('statTotalAdd').textContent = totalAdd > 0 ? '+' + fmtDuration(totalAdd) : '0分';
      $('statTotalSub').textContent = totalSub > 0 ? '-' + fmtDuration(totalSub) : '0分';
      $('statTodayAdd').textContent = todayAdd > 0 ? '+' + fmtDuration(todayAdd) : '0分';
      $('statTodaySub').textContent = todaySub > 0 ? '-' + fmtDuration(todaySub) : '0分';
    }

    function showApp(profile) {
      $('authView').style.display = 'none';
      $('appView').style.display = 'block';
      $('headerUser').textContent = profile.username;
      updateBalance(profile.balance_minutes);
      updateStats(profile);
      resetLogs();
    }

    async function refreshProfile() {
      try {
        var data = await api('/api/profile?today_start=' + todayStartMs());
        updateBalance(data.balance_minutes);
        updateStats(data);
      } catch (e) {}
    }

    // 检查登录状态
    async function init() {
      try {
        var data = await api('/api/profile?today_start=' + todayStartMs());
        showApp(data);
      } catch (e) {
        $('appView').style.display = 'none';
        $('authView').style.display = 'block';
      }
    }

    function toggleAuthMode() {
      isLoginMode = !isLoginMode;
      $('authTitle').innerText = isLoginMode ? '登录' : '注册';
      $('authBtn').innerText = isLoginMode ? '登录' : '注册';
      $('authToggle').innerText = isLoginMode ? '没有账号？去注册' : '已有账号？去登录';
      $('authPassword').setAttribute('autocomplete', isLoginMode ? 'current-password' : 'new-password');
    }

    async function handleAuth() {
      if (authBusy) return;
      var username = $('authUsername').value.trim();
      var password = $('authPassword').value;
      if (!username || !password) return alert('请填写完整');

      authBusy = true;
      var btn = $('authBtn');
      btn.disabled = true;
      try {
        await api(isLoginMode ? '/api/login' : '/api/register', { body: { username: username, password: password } });
        $('authPassword').value = '';
        await init();
      } catch (e) {
        alert(e.message);
      } finally {
        authBusy = false;
        btn.disabled = false;
      }
    }

    async function logout() {
      try { await api('/api/logout', { body: {} }); } catch (e) {}
      location.reload();
    }

    function updateBalance(minutes) {
      $('hours').innerText = Math.floor(minutes / 60);
      $('minutes').innerText = minutes % 60;
    }

    function openModal() {
      $('timeModal').classList.add('active');
    }

    function closeModal(id) {
      $(id).classList.remove('active');
    }

    async function submitTime() {
      if (submitting) return;
      var operation = document.querySelector('input[name="op"]:checked').value;
      var hours = parseInt($('modalHours').value, 10) || 0;
      var mins = parseInt($('modalMins').value, 10) || 0;
      if (hours < 0 || mins < 0) return alert('时间不能为负数');
      var duration = hours * 60 + mins;
      if (duration === 0) return alert('时间不能为0');
      var note = $('modalNote').value.trim();

      submitting = true;
      var btn = $('submitBtn');
      btn.disabled = true;
      btn.textContent = '正在添加…';
      $('timeCancelBtn').disabled = true;
      try {
        var data = await api('/api/modify', { body: { operation: operation, duration: duration, note: note } });
        updateBalance(data.newBalance);
        closeModal('timeModal');
        $('modalNote').value = '';
        $('modalHours').value = '0';
        $('modalMins').value = '0';
        resetLogs();
        refreshProfile();
      } catch (e) {
        alert(e.message);
      } finally {
        submitting = false;
        btn.disabled = false;
        btn.textContent = '添加';
        $('timeCancelBtn').disabled = false;
      }
    }

    // --- 历史记录 ---
    function doSearch() {
      currentPage = 1;
      fetchLogs();
    }

    function resetLogs() {
      currentPage = 1;
      fetchLogs();
    }

    function fillLogItem(div, log) {
      var isAdd = log.operation === 'add';
      var opText = isAdd ? '增加' : '减少';
      var opClass = isAdd ? 'add' : 'sub';
      div.innerHTML =
        '<div class="log-meta">' +
          '<span>' + esc(new Date(log.created_at).toLocaleString()) + '</span>' +
          '<span class="log-duration ' + opClass + '">' + opText + ' ' + fmtDuration(log.duration) + '</span>' +
        '</div>' +
        '<div class="log-note-row">' +
          (log.note ? '<div class="log-note">' + esc(log.note) + '</div>' : '<div class="log-note empty">无备注</div>') +
          '<button class="btn-link" data-edit="' + esc(log.id) + '">' + (log.note ? '编辑备注' : '添加备注') + '</button>' +
        '</div>';
    }

    async function fetchLogs() {
      var mode = $('viewMode').value;
      var size = parseInt($('pageSize').value, 10);
      var search = $('searchInput').value.trim();
      var seq = ++logsReqSeq;

      var data;
      try {
        data = await api('/api/logs?size=' + size + '&page=' + currentPage + '&search=' + encodeURIComponent(search));
      } catch (e) {
        return;
      }
      if (seq !== logsReqSeq) return;

      totalLogs = data.total;
      var totalPages = Math.ceil(totalLogs / size) || 1;
      if (currentPage > totalPages) {
        currentPage = totalPages;
        return fetchLogs();
      }

      var list = $('logsList');
      if (mode === 'pagination' || currentPage === 1) {
        list.innerHTML = '';
        logCache = {};
      }

      if (data.logs.length === 0 && currentPage === 1) {
        list.innerHTML = '<div style="text-align:center;color:#999;padding:20px;">' + (search ? '没有匹配的记录' : '暂无记录') + '</div>';
      } else {
        data.logs.forEach(function (log) {
          logCache[log.id] = log;
          var div = document.createElement('div');
          div.className = 'log-item';
          div.id = 'log-' + log.id;
          fillLogItem(div, log);
          list.appendChild(div);
        });
      }

      if (mode === 'pagination') {
        $('pagination').style.display = 'flex';
        $('loadMore').style.display = 'none';
        $('pageInfo').innerText = currentPage + '/' + totalPages;
        $('prevBtn').disabled = currentPage <= 1;
        $('nextBtn').disabled = currentPage >= totalPages;
      } else {
        $('pagination').style.display = 'none';
        $('loadMore').style.display = totalLogs > currentPage * size ? 'block' : 'none';
      }
    }

    function changePage(dir) {
      var size = parseInt($('pageSize').value, 10);
      var totalPages = Math.ceil(totalLogs / size) || 1;
      var next = currentPage + dir;
      if (next < 1) next = 1;
      if (next > totalPages) next = totalPages;
      if (next !== currentPage) {
        currentPage = next;
        fetchLogs();
      }
    }

    function loadMoreLogs() {
      currentPage++;
      fetchLogs();
    }

    // --- 编辑备注 ---
    $('logsList').addEventListener('click', function (e) {
      var btn = e.target.closest('[data-edit]');
      if (!btn) return;
      var log = logCache[btn.getAttribute('data-edit')];
      if (!log) return;
      editingLogId = log.id;
      $('noteText').value = log.note || '';
      $('noteModal').classList.add('active');
    });

    async function saveNote() {
      if (noteSaving || editingLogId === null) return;
      var note = $('noteText').value.trim();
      noteSaving = true;
      var btn = $('noteSaveBtn');
      btn.disabled = true;
      btn.textContent = '保存中…';
      try {
        var data = await api('/api/logs/note', { body: { id: editingLogId, note: note } });
        var log = logCache[editingLogId];
        if (log) {
          log.note = data.note;
          var div = $('log-' + editingLogId);
          if (div) fillLogItem(div, log);
        }
        closeModal('noteModal');
      } catch (e) {
        alert(e.message);
      } finally {
        noteSaving = false;
        btn.disabled = false;
        btn.textContent = '保存';
      }
    }

    // --- 设置 ---
    function showSettings() {
      $('currentPass').value = '';
      $('newUsername').value = '';
      $('newPassword').value = '';
      $('confirmPassword').value = '';
      $('settingsModal').classList.add('active');
    }

    async function saveSettings() {
      if (settingsSaving) return;
      var currentPassword = $('currentPass').value;
      var newUsername = $('newUsername').value.trim();
      var newPassword = $('newPassword').value;
      var confirmPassword = $('confirmPassword').value;

      if (!currentPassword) return alert('请输入旧密码验证');
      if (!newUsername && !newPassword) return alert('请填写新账号或新密码');
      if (newPassword && newPassword !== confirmPassword) return alert('两次输入的新密码不一致');

      settingsSaving = true;
      var btn = $('settingsSaveBtn');
      btn.disabled = true;
      try {
        await api('/api/settings', { body: { currentPassword: currentPassword, newUsername: newUsername, newPassword: newPassword } });
        alert('修改成功，请重新登录');
        location.reload();
      } catch (e) {
        alert(e.message);
      } finally {
        settingsSaving = false;
        btn.disabled = false;
      }
    }

    $('authUsername').addEventListener('keydown', function (e) { if (e.key === 'Enter') handleAuth(); });
    $('authPassword').addEventListener('keydown', function (e) { if (e.key === 'Enter') handleAuth(); });

    init();
  </script>
</body>
</html>
HTML;
}

// --- 前端 HTML 模板（后台管理 /admin 或 ?admin） ---
function renderAdminHtml(): string {
    return <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex,nofollow">
  <title>手机管理器 - 后台</title>
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, sans-serif; }
    body { background-color: #f5f7fa; color: #333; padding-bottom: 50px; }
    .header { display: flex; justify-content: space-between; align-items: center; padding: 16px 20px; background: #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.05); position: sticky; top: 0; z-index: 100; }
    .header h1 { font-size: 18px; }
    .header-actions { display: flex; gap: 8px; align-items: center; }
    .btn { padding: 8px 14px; border: none; border-radius: 6px; cursor: pointer; font-size: 14px; transition: 0.2s; }
    .btn:disabled { opacity: 0.6; cursor: not-allowed; }
    .btn-primary { background: #007bff; color: #fff; }
    .btn-primary:hover:not(:disabled) { background: #0056b3; }
    .btn-secondary { background: #e9ecef; color: #333; }
    .btn-sm { padding: 4px 10px; font-size: 13px; }
    .btn-link { background: none; border: none; color: #007bff; cursor: pointer; font-size: 13px; padding: 2px 0; white-space: nowrap; }
    .container { max-width: 1000px; margin: 20px auto; padding: 0 15px; }
    .card { background: #fff; border-radius: 12px; padding: 20px; box-shadow: 0 2px 8px rgba(0,0,0,0.05); margin-bottom: 20px; }
    .login-box { max-width: 380px; margin: 60px auto; padding: 0 15px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-size: 14px; color: #666; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 6px; font-size: 14px; }
    .form-group textarea { resize: vertical; height: 80px; }
    .check-row { display: flex; align-items: center; gap: 6px; font-size: 14px; color: #555; cursor: pointer; margin-bottom: 12px; }
    .check-row input { width: auto; }
    .row { display: flex; gap: 10px; }
    .row > * { flex: 1; }
    .toolbar { display: flex; gap: 10px; margin-bottom: 15px; flex-wrap: wrap; align-items: center; }
    .toolbar input[type=text] { flex: 1; min-width: 150px; padding: 8px; border: 1px solid #ddd; border-radius: 6px; }
    .toolbar label { font-size: 14px; color: #555; display: flex; align-items: center; gap: 5px; cursor: pointer; }
    .summary { font-size: 13px; color: #888; margin-bottom: 10px; }
    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font-size: 14px; }
    th, td { padding: 10px 8px; text-align: left; border-bottom: 1px solid #eee; white-space: nowrap; }
    th { color: #888; font-weight: 500; font-size: 13px; }
    td.pw { font-family: ui-monospace, Menlo, Consolas, monospace; }
    .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); justify-content: center; align-items: center; z-index: 200; }
    .modal.top { z-index: 300; }
    .modal.active { display: flex; }
    .modal-content { background: #fff; padding: 20px; border-radius: 12px; width: 92%; max-width: 440px; max-height: 90vh; overflow-y: auto; }
    .modal-content.wide { max-width: 640px; }
    .modal-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }
    .hint { font-size: 12px; color: #999; margin-top: 4px; line-height: 1.5; }
    .status-box { background: #f8f9fa; border: 1px solid #e9ecef; border-radius: 6px; padding: 10px 12px; font-size: 13px; color: #444; margin-top: 12px; white-space: pre-wrap; line-height: 1.5; display: none; }
    .status-box.err { background: #fff5f5; border-color: #f5c2c7; color: #b02a37; }
    .status-box.ok { background: #f0fff4; border-color: #badbcc; color: #146c43; }
    .divider { border: none; border-top: 1px solid #eee; margin: 18px 0; }
    .tabs { display: flex; gap: 6px; margin-bottom: 16px; border-bottom: 1px solid #eee; padding-bottom: 8px; }
    .tab-btn { flex: 1; padding: 7px 8px; border: 1px solid #dee2e6; background: #f8f9fa; color: #555; border-radius: 6px; cursor: pointer; font-size: 13px; transition: 0.15s; }
    .tab-btn.active { background: #007bff; border-color: #007bff; color: #fff; font-weight: 500; }
    .tab-panel { display: none; }
    .tab-panel.active { display: block; }
    .pagination { display: flex; justify-content: center; gap: 10px; margin-top: 16px; align-items: center; }
    .log-item { padding: 12px 0; border-bottom: 1px solid #eee; }
    .log-item:last-child { border-bottom: none; }
    .log-meta { font-size: 12px; color: #999; margin-bottom: 5px; display: flex; justify-content: space-between; }
    .log-duration { font-weight: bold; }
    .log-duration.sub { color: #dc3545; }
    .log-duration.add { color: #28a745; }
    .log-note-row { display: flex; align-items: flex-start; gap: 10px; }
    .log-note { flex: 1; font-size: 14px; color: #555; background: #f8f9fa; padding: 8px; border-radius: 4px; white-space: pre-wrap; word-break: break-word; }
    .log-note.empty { color: #aaa; }
  </style>
</head>
<body>

  <!-- 后台登录 -->
  <div id="loginView" class="login-box">
    <div class="card">
      <h2 style="text-align:center; margin-bottom:20px;">后台管理登录</h2>
      <div class="form-group">
        <label>后台账号</label>
        <input type="text" id="adminUser" autocomplete="username">
      </div>
      <div class="form-group">
        <label>后台密码</label>
        <input type="password" id="adminPass" autocomplete="current-password">
      </div>
      <button class="btn btn-primary" id="loginBtn" style="width:100%" onclick="adminLogin()">登录</button>
    </div>
  </div>

  <!-- 后台主界面 -->
  <div id="mainView" style="display:none;">
    <div class="header">
      <h1>手机管理器 · 后台管理</h1>
      <div class="header-actions">
        <button class="btn btn-secondary" onclick="openBackupModal()">数据导入/备份</button>
        <button class="btn btn-secondary" onclick="adminLogout()">退出</button>
      </div>
    </div>
    <div class="container">
      <div class="card">
        <div class="toolbar">
          <input type="text" id="userSearch" placeholder="按用户名搜索..." onkeyup="if(event.key==='Enter') searchUsers()">
          <button class="btn btn-secondary" onclick="searchUsers()">搜索</button>
          <label><input type="checkbox" id="showPw" onchange="renderUsers()"> 显示密码</label>
        </div>
        <div class="summary" id="summary"></div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>ID</th><th>用户名</th><th>密码</th><th>总使用时长</th><th>记录数</th><th>操作</th></tr>
            </thead>
            <tbody id="userRows"></tbody>
          </table>
        </div>
        <div class="pagination">
          <button class="btn btn-secondary" id="uPrev" onclick="userPage(-1)">上一页</button>
          <span id="uPageInfo">1/1</span>
          <button class="btn btn-secondary" id="uNext" onclick="userPage(1)">下一页</button>
        </div>
      </div>
    </div>
  </div>

  <!-- 编辑用户弹窗 -->
  <div class="modal" id="userModal">
    <div class="modal-content">
      <h3 style="margin-bottom:15px;">编辑用户</h3>
      <div class="form-group">
        <label>用户名</label>
        <input type="text" id="editUsername" autocomplete="off">
      </div>
      <div class="form-group">
        <label>密码（明文，至少6位）</label>
        <input type="text" id="editPassword" autocomplete="off">
        <div class="hint">修改用户名或密码后，该用户已登录的设备需要重新登录</div>
      </div>
      <div class="form-group">
        <label>总使用时长</label>
        <div class="row">
          <input type="number" id="editHours" min="0" placeholder="小时">
          <input type="number" id="editMins" min="0" placeholder="分钟">
        </div>
        <div class="hint">修改时长会自动在该用户的历史记录里新增一条“[管理员调整]”记录</div>
      </div>
      <div class="form-group">
        <label>调整备注（选填，仅在修改时长时写入记录）</label>
        <textarea id="editAdjustNote" maxlength="200"></textarea>
      </div>
      <div class="modal-actions">
        <button class="btn btn-secondary" onclick="closeModal('userModal')">取消</button>
        <button class="btn btn-primary" id="userSaveBtn" onclick="saveUser()">保存</button>
      </div>
    </div>
  </div>

  <!-- 使用记录弹窗 -->
  <div class="modal" id="logsModal">
    <div class="modal-content wide">
      <h3 id="logsTitle" style="margin-bottom:12px;">使用记录</h3>
      <div class="toolbar">
        <input type="text" id="logSearch" placeholder="搜索备注..." onkeyup="if(event.key==='Enter') searchLogs()">
        <button class="btn btn-secondary" onclick="searchLogs()">搜索</button>
      </div>
      <div id="logsList"></div>
      <div class="pagination">
        <button class="btn btn-secondary" id="lPrev" onclick="logPage(-1)">上一页</button>
        <span id="lPageInfo">1/1</span>
        <button class="btn btn-secondary" id="lNext" onclick="logPage(1)">下一页</button>
      </div>
      <div class="modal-actions">
        <button class="btn btn-secondary" onclick="closeModal('logsModal')">关闭</button>
      </div>
    </div>
  </div>

  <!-- 编辑备注弹窗 -->
  <div class="modal top" id="noteModal">
    <div class="modal-content">
      <h3 style="margin-bottom:15px;">编辑备注</h3>
      <div class="form-group">
        <label>备注 (低于200字，留空则清除备注)</label>
        <textarea id="noteText" maxlength="200"></textarea>
      </div>
      <div class="modal-actions">
        <button class="btn btn-secondary" onclick="closeModal('noteModal')">取消</button>
        <button class="btn btn-primary" id="noteSaveBtn" onclick="saveNote()">保存</button>
      </div>
    </div>
  </div>

  <!-- 数据迁移 / 导入 / 备份弹窗 -->
  <div class="modal" id="backupModal">
    <div class="modal-content">
      <h3 style="margin-bottom:14px;">数据迁移 / 导入 / 备份</h3>

      <div class="tabs">
        <button class="tab-btn active" id="tabBtnD1" onclick="switchBackupTab('d1')">直连 CF D1 拉取</button>
        <button class="tab-btn" id="tabBtnFile" onclick="switchBackupTab('file')">导入 JSON / SQL</button>
        <button class="tab-btn" id="tabBtnExport" onclick="switchBackupTab('export')">导出备份</button>
      </div>

      <!-- Tab 1: 直连 Cloudflare D1 REST API（绕开 Worker 限额） -->
      <div class="tab-panel active" id="tabPanelD1">
        <div class="hint" style="margin-bottom:12px;">
          直接通过 Cloudflare D1 官方 API 拉取数据，<strong>完全不经过 Worker（不受 Worker 限额影响）</strong>。Token 仅在本次拉取时使用，不会被保存到服务器。
        </div>
        <div class="form-group">
          <label>Cloudflare Account ID（32 位，可在 CF 控制台网址中找到）</label>
          <input type="text" id="cfAccountId" placeholder="例如 023e105f4ecef8ad9ca31a8372d0c353" autocomplete="off">
        </div>
        <div class="form-group">
          <label>D1 Database ID（UUID，在 D1 数据库页面复制）</label>
          <input type="text" id="cfDatabaseId" placeholder="例如 xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" autocomplete="off">
        </div>
        <div class="form-group">
          <label>Cloudflare API Token（只需 Account → D1 → Read 权限）</label>
          <input type="password" id="cfApiToken" placeholder="粘贴 API Token，迁移完成后可在 CF 删除" autocomplete="off">
        </div>
        <div class="form-group">
          <label>导入模式</label>
          <select id="d1Mode">
            <option value="replace">完全覆盖导入（清空当前数据，保留原始 ID，推荐迁移使用）</option>
            <option value="merge">仅导入新增用户（跳过已存在的同名用户，不覆盖当前数据）</option>
          </select>
        </div>
        <label class="check-row">
          <input type="checkbox" id="d1Sessions" checked>
          同时拉取未过期的用户登录状态（sessions）
        </label>
        <button class="btn btn-primary" id="d1PullBtn" style="width:100%" onclick="runD1Pull()">从 Cloudflare D1 一键拉取</button>
      </div>

      <!-- Tab 2: 上传 JSON 或 SQL 文件导入 -->
      <div class="tab-panel" id="tabPanelFile">
        <div class="form-group">
          <label>选择备份文件（支持 .json 备份，或 wrangler d1 export / CF 控制台导出的 .sql 文件）</label>
          <input type="file" id="importFile" accept=".json,.sql,application/json,text/plain">
        </div>
        <div class="form-group">
          <label>导入模式</label>
          <select id="importMode">
            <option value="replace">完全覆盖导入（清空当前数据，保留原始 ID，推荐迁移使用）</option>
            <option value="merge">仅导入新增用户（跳过已存在的同名用户，不覆盖当前数据）</option>
          </select>
        </div>
        <label class="check-row">
          <input type="checkbox" id="importSessions" checked>
          同时导入未过期的用户登录状态（sessions）
        </label>
        <button class="btn btn-primary" id="importBtn" style="width:100%" onclick="runFileImport()">开始导入文件</button>
      </div>

      <!-- Tab 3: 导出 JSON 备份 -->
      <div class="tab-panel" id="tabPanelExport">
        <div class="form-group" style="margin-bottom:12px;">
          <label>导出当前全部数据为 JSON 备份</label>
          <div class="hint">包含所有用户、历史记录及未过期的用户会话，可用于日常备份或跨站迁移。</div>
        </div>
        <button class="btn btn-primary" id="exportBtn" style="width:100%" onclick="runJsonExport()">导出 JSON 备份</button>
      </div>

      <div id="backupStatus" class="status-box"></div>

      <div class="modal-actions">
        <button class="btn btn-secondary" id="backupCloseBtn" onclick="closeModal('backupModal')">关闭</button>
      </div>
    </div>
  </div>

  <script>
    var USER_SIZE = 20;
    var LOG_SIZE = 10;
    var usersCache = {};
    var usersPageNo = 1;
    var usersTotal = 0;
    var editingUserId = null;
    var logsUserId = null;
    var logsPageNo = 1;
    var logsTotal = 0;
    var logCache = {};
    var editingLogId = null;
    var busy = { login: false, user: false, note: false, backup: false };

    function $(id) { return document.getElementById(id); }

    function apiUrl(path) {
      var qIdx = path.indexOf('?');
      var route = qIdx >= 0 ? path.slice(0, qIdx) : path;
      var qs = qIdx >= 0 ? '&' + path.slice(qIdx + 1) : '';
      return '?_r=' + encodeURIComponent(route) + qs;
    }

    function esc(s) {
      return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
      });
    }

    function fmtMinutes(min) {
      return Math.floor(min / 60) + ' 小时 ' + (min % 60) + ' 分钟';
    }

    async function api(url, opts) {
      opts = opts || {};
      var init = { method: 'GET', headers: {} };
      if (opts.body !== undefined) {
        init.method = 'POST';
        init.headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(opts.body);
      }
      var res;
      try {
        res = await fetch(apiUrl(url), init);
      } catch (e) {
        throw new Error('网络异常，请稍后重试');
      }
      var data = null;
      try { data = await res.json(); } catch (e) {}
      if (res.status === 401 && $('mainView').style.display !== 'none') {
        showLogin();
        throw new Error((data && data.error) || '登录已过期，请重新登录');
      }
      if (!res.ok) throw new Error((data && data.error) || ('请求失败 (' + res.status + ')'));
      return data;
    }

    function closeModal(id) { $(id).classList.remove('active'); }

    function showLogin() {
      $('mainView').style.display = 'none';
      $('loginView').style.display = 'block';
      ['userModal', 'logsModal', 'noteModal', 'backupModal'].forEach(closeModal);
    }

    async function init() {
      try {
        await api('/api/admin/me');
        $('loginView').style.display = 'none';
        $('mainView').style.display = 'block';
        usersPageNo = 1;
        loadUsers();
      } catch (e) {
        $('mainView').style.display = 'none';
        $('loginView').style.display = 'block';
      }
    }

    async function adminLogin() {
      if (busy.login) return;
      var username = $('adminUser').value.trim();
      var password = $('adminPass').value;
      if (!username || !password) return alert('请填写完整');
      busy.login = true;
      $('loginBtn').disabled = true;
      try {
        await api('/api/admin/login', { body: { username: username, password: password } });
        $('adminPass').value = '';
        await init();
      } catch (e) {
        alert(e.message);
      } finally {
        busy.login = false;
        $('loginBtn').disabled = false;
      }
    }

    async function adminLogout() {
      try { await api('/api/admin/logout', { body: {} }); } catch (e) {}
      location.reload();
    }

    // --- 用户列表 ---
    function searchUsers() {
      usersPageNo = 1;
      loadUsers();
    }

    async function loadUsers() {
      var search = $('userSearch').value.trim();
      var data;
      try {
        data = await api('/api/admin/users?page=' + usersPageNo + '&size=' + USER_SIZE + '&search=' + encodeURIComponent(search));
      } catch (e) {
        return alert(e.message);
      }
      usersTotal = data.total;
      var totalPages = Math.ceil(usersTotal / USER_SIZE) || 1;
      if (usersPageNo > totalPages) {
        usersPageNo = totalPages;
        return loadUsers();
      }
      usersCache = {};
      data.users.forEach(function (u) { usersCache[u.id] = u; });
      $('summary').textContent = '共 ' + data.total + ' 位用户，总计 ' + fmtMinutes(data.sum_minutes);
      $('uPageInfo').textContent = usersPageNo + '/' + totalPages;
      $('uPrev').disabled = usersPageNo <= 1;
      $('uNext').disabled = usersPageNo >= totalPages;
      renderUsers(data.users);
    }

    var lastUsers = [];
    function renderUsers(users) {
      if (Array.isArray(users)) lastUsers = users;
      var show = $('showPw').checked;
      var rows = lastUsers.map(function (u) {
        return '<tr>' +
          '<td>' + esc(u.id) + '</td>' +
          '<td>' + esc(u.username) + '</td>' +
          '<td class="pw">' + (show ? esc(u.password) : '••••••') + '</td>' +
          '<td>' + esc(fmtMinutes(u.balance_minutes)) + '</td>' +
          '<td>' + esc(u.log_count) + '</td>' +
          '<td>' +
            '<button class="btn btn-secondary btn-sm" data-act="edit" data-id="' + esc(u.id) + '">编辑</button> ' +
            '<button class="btn btn-secondary btn-sm" data-act="logs" data-id="' + esc(u.id) + '">查看记录</button>' +
          '</td>' +
        '</tr>';
      });
      $('userRows').innerHTML = rows.length ? rows.join('') : '<tr><td colspan="6" style="text-align:center;color:#999;padding:20px;">暂无用户</td></tr>';
    }

    function userPage(dir) {
      var totalPages = Math.ceil(usersTotal / USER_SIZE) || 1;
      var next = Math.min(Math.max(usersPageNo + dir, 1), totalPages);
      if (next !== usersPageNo) {
        usersPageNo = next;
        loadUsers();
      }
    }

    $('userRows').addEventListener('click', function (e) {
      var btn = e.target.closest('[data-act]');
      if (!btn) return;
      var id = btn.getAttribute('data-id');
      if (btn.getAttribute('data-act') === 'edit') openEditUser(id);
      else openLogs(id);
    });

    // --- 编辑用户 ---
    function openEditUser(id) {
      var u = usersCache[id];
      if (!u) return;
      editingUserId = u.id;
      $('editUsername').value = u.username;
      $('editPassword').value = u.password;
      $('editHours').value = Math.floor(u.balance_minutes / 60);
      $('editMins').value = u.balance_minutes % 60;
      $('editAdjustNote').value = '';
      $('userModal').classList.add('active');
    }

    async function saveUser() {
      if (busy.user || editingUserId === null) return;
      var hours = parseInt($('editHours').value, 10) || 0;
      var mins = parseInt($('editMins').value, 10) || 0;
      if (hours < 0 || mins < 0) return alert('时间不能为负数');
      var body = {
        id: editingUserId,
        username: $('editUsername').value,
        password: $('editPassword').value,
        balance_minutes: hours * 60 + mins,
        adjust_note: $('editAdjustNote').value
      };
      busy.user = true;
      $('userSaveBtn').disabled = true;
      $('userSaveBtn').textContent = '保存中…';
      try {
        await api('/api/admin/users/update', { body: body });
        closeModal('userModal');
        loadUsers();
      } catch (e) {
        alert(e.message);
      } finally {
        busy.user = false;
        $('userSaveBtn').disabled = false;
        $('userSaveBtn').textContent = '保存';
      }
    }

    // --- 查看 / 编辑使用记录 ---
    function openLogs(id) {
      logsUserId = id;
      logsPageNo = 1;
      $('logSearch').value = '';
      $('logsList').innerHTML = '';
      $('logsModal').classList.add('active');
      loadLogs();
    }

    function searchLogs() {
      logsPageNo = 1;
      loadLogs();
    }

    async function loadLogs() {
      var search = $('logSearch').value.trim();
      var data;
      try {
        data = await api('/api/admin/logs?user_id=' + logsUserId + '&page=' + logsPageNo + '&size=' + LOG_SIZE + '&search=' + encodeURIComponent(search));
      } catch (e) {
        return alert(e.message);
      }
      logsTotal = data.total;
      var totalPages = Math.ceil(logsTotal / LOG_SIZE) || 1;
      if (logsPageNo > totalPages) {
        logsPageNo = totalPages;
        return loadLogs();
      }
      $('logsTitle').textContent = data.user.username + ' 的使用记录（总时长 ' + fmtMinutes(data.user.balance_minutes) + '）';
      logCache = {};
      var list = $('logsList');
      if (data.logs.length === 0) {
        list.innerHTML = '<div style="text-align:center;color:#999;padding:20px;">' + (search ? '没有匹配的记录' : '暂无记录') + '</div>';
      } else {
        list.innerHTML = data.logs.map(function (log) {
          logCache[log.id] = log;
          var isAdd = log.operation === 'add';
          return '<div class="log-item">' +
            '<div class="log-meta">' +
              '<span>' + esc(new Date(log.created_at).toLocaleString()) + '</span>' +
              '<span class="log-duration ' + (isAdd ? 'add' : 'sub') + '">' + (isAdd ? '增加 ' : '减少 ') + esc(fmtMinutes(log.duration)) + '</span>' +
            '</div>' +
            '<div class="log-note-row">' +
              (log.note ? '<div class="log-note">' + esc(log.note) + '</div>' : '<div class="log-note empty">无备注</div>') +
              '<button class="btn-link" data-edit="' + esc(log.id) + '">' + (log.note ? '编辑备注' : '添加备注') + '</button>' +
            '</div>' +
          '</div>';
        }).join('');
      }
      $('lPageInfo').textContent = logsPageNo + '/' + totalPages;
      $('lPrev').disabled = logsPageNo <= 1;
      $('lNext').disabled = logsPageNo >= totalPages;
    }

    function logPage(dir) {
      var totalPages = Math.ceil(logsTotal / LOG_SIZE) || 1;
      var next = Math.min(Math.max(logsPageNo + dir, 1), totalPages);
      if (next !== logsPageNo) {
        logsPageNo = next;
        loadLogs();
      }
    }

    $('logsList').addEventListener('click', function (e) {
      var btn = e.target.closest('[data-edit]');
      if (!btn) return;
      var log = logCache[btn.getAttribute('data-edit')];
      if (!log) return;
      editingLogId = log.id;
      $('noteText').value = log.note || '';
      $('noteModal').classList.add('active');
    });

    async function saveNote() {
      if (busy.note || editingLogId === null) return;
      busy.note = true;
      $('noteSaveBtn').disabled = true;
      $('noteSaveBtn').textContent = '保存中…';
      try {
        await api('/api/admin/logs/note', { body: { id: editingLogId, note: $('noteText').value.trim() } });
        closeModal('noteModal');
        loadLogs();
      } catch (e) {
        alert(e.message);
      } finally {
        busy.note = false;
        $('noteSaveBtn').disabled = false;
        $('noteSaveBtn').textContent = '保存';
      }
    }

    // --- 数据迁移 / 导入 / 备份 ---
    function switchBackupTab(tab) {
      if (busy.backup) return;
      var map = { d1: ['tabBtnD1', 'tabPanelD1'], file: ['tabBtnFile', 'tabPanelFile'], export: ['tabBtnExport', 'tabPanelExport'] };
      Object.keys(map).forEach(function (k) {
        $(map[k][0]).classList.toggle('active', k === tab);
        $(map[k][1]).classList.toggle('active', k === tab);
      });
      setBackupStatus('', '');
    }

    function setBackupStatus(msg, cls) {
      var box = $('backupStatus');
      box.className = 'status-box' + (cls ? ' ' + cls : '');
      box.textContent = msg;
      box.style.display = msg ? 'block' : 'none';
    }

    function openBackupModal() {
      if (busy.backup) return;
      $('importFile').value = '';
      setBackupStatus('', '');
      $('backupModal').classList.add('active');
    }

    function setBackupBusy(flag) {
      busy.backup = flag;
      $('d1PullBtn').disabled = flag;
      $('importBtn').disabled = flag;
      $('exportBtn').disabled = flag;
      $('backupCloseBtn').disabled = flag;
      ['tabBtnD1', 'tabBtnFile', 'tabBtnExport'].forEach(function (id) { $(id).disabled = flag; });
    }

    function fmtImportResult(title, res, includeSessions) {
      return title + '\n' +
        '导入用户：' + res.imported_users + ' 位' + (res.skipped_users ? '（跳过已有 ' + res.skipped_users + ' 位）' : '') + '\n' +
        '导入记录：' + res.imported_logs + ' 条' +
        (includeSessions ? '\n导入会话：' + res.imported_sessions + ' 条' : '');
    }

    async function runD1Pull() {
      if (busy.backup) return;
      var accountId = $('cfAccountId').value.trim();
      var databaseId = $('cfDatabaseId').value.trim();
      var apiToken = $('cfApiToken').value.trim();
      var mode = $('d1Mode').value;
      var includeSessions = $('d1Sessions').checked;

      if (!accountId || !databaseId || !apiToken) {
        return alert('请完整填写 Account ID、Database ID 和 API Token');
      }
      if (mode === 'replace' && !confirm('确定要从 Cloudflare D1 拉取并完全覆盖当前 PHP 数据库吗？此操作不可撤销。')) {
        return;
      }

      setBackupBusy(true);
      var token = null;
      var creds = { account_id: accountId, database_id: databaseId, api_token: apiToken };
      try {
        setBackupStatus('正在直连 Cloudflare D1 API 验证并统计数据…', '');
        var initRes = await api('/api/admin/d1-pull', {
          body: Object.assign({ step: 'init', mode: mode, include_sessions: includeSessions }, creds)
        });
        token = initRes.token;
        var counts = initRes.counts || { users: 0, logs: 0, sessions: 0 };

        var pulledUsers = 0;
        var afterId = 0;
        while (true) {
          setBackupStatus('正在从 D1 拉取用户 ' + pulledUsers + ' / ' + counts.users + '…', '');
          var uRes = await api('/api/admin/d1-pull', {
            body: Object.assign({ step: 'pull', token: token, table: 'users', after_id: afterId }, creds)
          });
          pulledUsers += uRes.pulled || 0;
          if (!uRes.has_more) break;
          afterId = uRes.last_id;
        }

        var pulledLogs = 0;
        afterId = 0;
        while (true) {
          setBackupStatus('正在从 D1 拉取历史记录 ' + pulledLogs + ' / ' + counts.logs + '…', '');
          var lRes = await api('/api/admin/d1-pull', {
            body: Object.assign({ step: 'pull', token: token, table: 'logs', after_id: afterId }, creds)
          });
          pulledLogs += lRes.pulled || 0;
          if (!lRes.has_more) break;
          afterId = lRes.last_id;
        }

        if (includeSessions && counts.sessions > 0) {
          var pulledSessions = 0;
          var offset = 0;
          while (true) {
            setBackupStatus('正在从 D1 拉取登录会话 ' + pulledSessions + ' / ' + counts.sessions + '…', '');
            var sRes = await api('/api/admin/d1-pull', {
              body: Object.assign({ step: 'pull', token: token, table: 'sessions', offset: offset }, creds)
            });
            pulledSessions += sRes.pulled || 0;
            if (!sRes.has_more) break;
            offset = sRes.next_offset;
          }
        }

        setBackupStatus('拉取完成，正在原子提交写入本地 SQLite…', '');
        var res = await api('/api/admin/migrate', { body: { action: 'commit', token: token } });
        token = null;
        $('cfApiToken').value = '';

        setBackupStatus(fmtImportResult('从 Cloudflare D1 拉取迁移成功！', res, includeSessions), 'ok');
        usersPageNo = 1;
        loadUsers();
      } catch (e) {
        if (token) {
          try { await api('/api/admin/migrate', { body: { action: 'abort', token: token } }); } catch (_) {}
        }
        setBackupStatus('拉取失败：' + e.message, 'err');
      } finally {
        setBackupBusy(false);
      }
    }

    async function runFileImport() {
      if (busy.backup) return;
      var file = $('importFile').files && $('importFile').files[0];
      if (!file) return alert('请先选择 .json 或 .sql 备份文件');

      var mode = $('importMode').value;
      var includeSessions = $('importSessions').checked;
      if (mode === 'replace' && !confirm('确定要清空当前数据库并完全覆盖导入吗？此操作不可撤销。')) {
        return;
      }

      setBackupBusy(true);
      var token = null;
      try {
        setBackupStatus('正在读取备份文件…', '');
        var text = await file.text();
        var trimmed = text.trim();
        var isSql = /\.sql$/i.test(file.name) || (trimmed.charAt(0) !== '{' && trimmed.charAt(0) !== '[');

        if (isSql) {
          setBackupStatus('检测到 SQL 导出文件，正在解析并原子导入…', '');
          var sqlRes = await api('/api/admin/import-sql', {
            body: { sql: text, mode: mode, include_sessions: includeSessions }
          });
          setBackupStatus(fmtImportResult('SQL 文件导入成功！', sqlRes, includeSessions), 'ok');
          usersPageNo = 1;
          loadUsers();
          return;
        }

        var payload = JSON.parse(text);
        if (!payload || !Array.isArray(payload.users) || !Array.isArray(payload.logs)) {
          throw new Error('备份文件格式不正确：缺少 users 或 logs 数组');
        }
        var users = payload.users;
        var logs = payload.logs;
        var sessions = Array.isArray(payload.sessions) ? payload.sessions : [];

        setBackupStatus('正在初始化导入任务…', '');
        var initRes = await api('/api/admin/migrate', {
          body: { action: 'init', mode: mode, include_sessions: includeSessions }
        });
        token = initRes.token;

        for (var i = 0; i < users.length; i += 500) {
          var chunk = users.slice(i, i + 500);
          setBackupStatus('正在上传用户数据 ' + Math.min(i + chunk.length, users.length) + ' / ' + users.length + '…', '');
          await api('/api/admin/migrate', { body: { action: 'chunk', token: token, table: 'users', rows: chunk } });
        }

        for (var j = 0; j < logs.length; j += 1000) {
          var lChunk = logs.slice(j, j + 1000);
          setBackupStatus('正在上传历史记录 ' + Math.min(j + lChunk.length, logs.length) + ' / ' + logs.length + '…', '');
          await api('/api/admin/migrate', { body: { action: 'chunk', token: token, table: 'logs', rows: lChunk } });
        }

        if (includeSessions && sessions.length > 0) {
          for (var k = 0; k < sessions.length; k += 500) {
            var sChunk = sessions.slice(k, k + 500);
            setBackupStatus('正在上传登录状态 ' + Math.min(k + sChunk.length, sessions.length) + ' / ' + sessions.length + '…', '');
            await api('/api/admin/migrate', { body: { action: 'chunk', token: token, table: 'sessions', rows: sChunk } });
          }
        }

        setBackupStatus('正在原子提交写入数据库…', '');
        var res = await api('/api/admin/migrate', { body: { action: 'commit', token: token } });
        token = null;

        setBackupStatus(fmtImportResult('JSON 文件导入成功！', res, includeSessions), 'ok');
        usersPageNo = 1;
        loadUsers();
      } catch (e) {
        if (token) {
          try { await api('/api/admin/migrate', { body: { action: 'abort', token: token } }); } catch (_) {}
        }
        setBackupStatus('导入失败：' + e.message, 'err');
      } finally {
        setBackupBusy(false);
      }
    }

    async function runJsonExport() {
      if (busy.backup) return;
      setBackupBusy(true);
      try {
        setBackupStatus('正在统计数据…', '');
        var meta = await api('/api/admin/export?table=meta');
        var users = [];
        var afterId = 0;
        while (true) {
          var uRes = await api('/api/admin/export?table=users&after_id=' + afterId + '&limit=500');
          users = users.concat(uRes.rows);
          setBackupStatus('正在导出用户 ' + users.length + ' / ' + meta.users + '…', '');
          if (!uRes.has_more) break;
          afterId = uRes.last_id;
        }

        var logs = [];
        afterId = 0;
        while (true) {
          var lRes = await api('/api/admin/export?table=logs&after_id=' + afterId + '&limit=1000');
          logs = logs.concat(lRes.rows);
          setBackupStatus('正在导出记录 ' + logs.length + ' / ' + meta.logs + '…', '');
          if (!lRes.has_more) break;
          afterId = lRes.last_id;
        }

        var sessions = [];
        var offset = 0;
        while (true) {
          var sRes = await api('/api/admin/export?table=sessions&offset=' + offset + '&limit=500');
          sessions = sessions.concat(sRes.rows);
          if (!sRes.has_more) break;
          offset = sRes.next_offset;
        }

        var backup = {
          format: 'phone-manager-backup',
          version: 1,
          exported_at: Date.now(),
          source: 'php-sqlite',
          users: users,
          logs: logs,
          sessions: sessions
        };
        var blob = new Blob([JSON.stringify(backup, null, 2)], { type: 'application/json;charset=utf-8' });
        var a = document.createElement('a');
        var d = new Date();
        var stamp = d.getFullYear() + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0') + '-' +
          String(d.getHours()).padStart(2, '0') + String(d.getMinutes()).padStart(2, '0') + String(d.getSeconds()).padStart(2, '0');
        a.href = URL.createObjectURL(blob);
        a.download = 'phone-manager-backup-' + stamp + '.json';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 5000);

        setBackupStatus('导出成功！共导出 ' + users.length + ' 位用户、' + logs.length + ' 条记录、' + sessions.length + ' 条有效会话。', 'ok');
      } catch (e) {
        setBackupStatus('导出失败：' + e.message, 'err');
      } finally {
        setBackupBusy(false);
      }
    }

    $('adminUser').addEventListener('keydown', function (e) { if (e.key === 'Enter') adminLogin(); });
    $('adminPass').addEventListener('keydown', function (e) { if (e.key === 'Enter') adminLogin(); });

    init();
  </script>
</body>
</html>
HTML;
}

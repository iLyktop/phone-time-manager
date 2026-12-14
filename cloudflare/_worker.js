// =====================================================================
//  手机管理器  (Cloudflare Pages _worker.js + D1)
//
//  部署要求：
//   1. D1 数据库绑定，变量名：DB
//   2. 后台管理（/admin）需要设置环境变量：
//        ADMIN_USERNAME  后台账号（不设置则默认 admin）
//        ADMIN_PASSWORD  后台密码（必须设置，否则后台登录被禁用）
// =====================================================================

// --- 可调整的配置 ---
const USER_COOKIE = 'sid';
const ADMIN_COOKIE = 'asid';
const USER_SESSION_TTL = 14 * 24 * 3600 * 1000;   // 用户登录有效期：14 天（有访问就续期）
const ADMIN_SESSION_TTL = 24 * 3600 * 1000;       // 后台登录有效期：1 天（有访问就续期）
const RENEW_INTERVAL = 3600 * 1000;               // 续期节流：距上次续期超过 1 小时才写库
const MAX_FAILS = 5;                              // 连续输错密码次数上限
const FAIL_WINDOW = 15 * 60 * 1000;               // 超限后锁定 / 统计窗口：15 分钟
const MIN_PASSWORD_LEN = 6;
const MAX_PASSWORD_LEN = 64;
const MAX_NOTE_LEN = 200;
const MAX_DURATION = 1000000;                     // 单次操作最大分钟数
const MAX_BALANCE = 100000000;                    // 后台可设置的最大总分钟数

const SCHEMA = [
  "CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE NOT NULL, password TEXT NOT NULL, balance_minutes INTEGER DEFAULT 0)",
  "CREATE TABLE IF NOT EXISTS logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, created_at INTEGER NOT NULL, operation TEXT NOT NULL, duration INTEGER NOT NULL, note TEXT, FOREIGN KEY (user_id) REFERENCES users(id))",
  "CREATE INDEX IF NOT EXISTS idx_logs_user_time ON logs (user_id, created_at DESC)",
  "CREATE TABLE IF NOT EXISTS sessions (token TEXT PRIMARY KEY, user_id INTEGER NOT NULL, role TEXT NOT NULL, expires_at INTEGER NOT NULL)",
  "CREATE INDEX IF NOT EXISTS idx_sessions_user ON sessions (user_id)",
  "CREATE TABLE IF NOT EXISTS login_attempts (k TEXT PRIMARY KEY, fails INTEGER NOT NULL, first_at INTEGER NOT NULL)"
];

let dbReady = false; // 每个 isolate 只建一次表，避免每个请求都执行建表语句

class HttpError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

const ROUTES = {
  'POST /api/register': handleRegister,
  'POST /api/login': handleLogin,
  'POST /api/logout': handleLogout,
  'GET /api/profile': handleProfile,
  'POST /api/modify': handleModify,
  'GET /api/logs': handleLogs,
  'POST /api/logs/note': handleLogNote,
  'POST /api/settings': handleSettings,

  'POST /api/admin/login': handleAdminLogin,
  'POST /api/admin/logout': handleAdminLogout,
  'GET /api/admin/me': handleAdminMe,
  'GET /api/admin/users': handleAdminUsers,
  'POST /api/admin/users/update': handleAdminUpdateUser,
  'GET /api/admin/logs': handleAdminLogs,
  'POST /api/admin/logs/note': handleAdminLogNote,
  'GET /api/admin/export': handleAdminExport,
  'POST /api/admin/migrate/step': handleAdminMigrateStep
};

export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const path = url.pathname;

    // 页面
    if (!path.startsWith('/api/')) {
      if (path === '/admin' || path === '/admin/') return html(ADMIN_TEMPLATE);
      return html(HTML_TEMPLATE);
    }

    try {
      if (!env.DB) throw new HttpError(500, '未绑定 D1 数据库：请在 Pages 设置里绑定变量名 DB');
      if (!dbReady) {
        await env.DB.batch(SCHEMA.map(sql => env.DB.prepare(sql)));
        dbReady = true;
      }

      const handler = ROUTES[request.method + ' ' + path];
      if (!handler) throw new HttpError(404, '接口不存在');

      const ctx = { request, env, url, secure: url.protocol === 'https:', cookies: [] };
      const res = await handler(ctx);
      for (const c of ctx.cookies) res.headers.append('Set-Cookie', c);
      return res;
    } catch (e) {
      if (e instanceof HttpError) return json({ error: e.message }, e.status);
      console.error(e);
      return json({ error: '服务器内部错误，请稍后重试' }, 500);
    }
  }
};

// --- 工具函数 ---
function json(data, status = 200) {
  return new Response(JSON.stringify(data), {
    status,
    headers: { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store' }
  });
}

function html(body) {
  return new Response(body, {
    headers: {
      'Content-Type': 'text/html; charset=utf-8',
      'Cache-Control': 'no-store',
      'X-Content-Type-Options': 'nosniff',
      'X-Frame-Options': 'DENY'
    }
  });
}

async function readJson(request) {
  try {
    const body = await request.json();
    if (body && typeof body === 'object') return body;
  } catch (e) { /* fallthrough */ }
  throw new HttpError(400, '请求格式错误');
}

function str(v) {
  return typeof v === 'string' ? v : '';
}

function toId(v) {
  const n = Number(v);
  if (!Number.isInteger(n) || n <= 0) throw new HttpError(400, '参数错误');
  return n;
}

// 常量时间比较，避免通过响应时间猜密码
function safeEqual(a, b) {
  a = String(a);
  b = String(b);
  const len = Math.max(a.length, b.length);
  let diff = a.length ^ b.length;
  for (let i = 0; i < len; i++) diff |= (a.charCodeAt(i) || 0) ^ (b.charCodeAt(i) || 0);
  return diff === 0;
}

function cleanUsername(u) {
  const n = typeof u === 'string' ? u.trim() : '';
  if (n.length < 2 || n.length > 32) throw new HttpError(400, '用户名长度需为 2–32 个字符');
  return n;
}

function checkPassword(p) {
  if (typeof p !== 'string' || p.length < MIN_PASSWORD_LEN || p.length > MAX_PASSWORD_LEN) {
    throw new HttpError(400, '密码长度需为 ' + MIN_PASSWORD_LEN + '–' + MAX_PASSWORD_LEN + ' 个字符');
  }
}

function normalizeNote(note) {
  if (note === undefined || note === null) return '';
  if (typeof note !== 'string') throw new HttpError(400, '备注格式错误');
  const n = note.trim();
  if ([...n].length > MAX_NOTE_LEN) throw new HttpError(400, '备注不能超过' + MAX_NOTE_LEN + '字');
  return n;
}

function escapeLike(s) {
  return s.replace(/[\\%_]/g, '\\$&');
}

function pageParams(url, defSize = 10) {
  let size = parseInt(url.searchParams.get('size'), 10);
  if (!(size >= 1)) size = defSize;
  size = Math.min(size, 100);
  let page = parseInt(url.searchParams.get('page'), 10);
  if (!(page >= 1)) page = 1;
  page = Math.min(page, 100000);
  return { size, page, offset: (page - 1) * size };
}

function clientIp(request) {
  return request.headers.get('CF-Connecting-IP') || 'local';
}

// --- 会话（存数据库，随机 token，不可伪造） ---
function getCookie(request, name) {
  const cookie = request.headers.get('Cookie') || '';
  for (const part of cookie.split(';')) {
    const i = part.indexOf('=');
    if (i < 0) continue;
    if (part.slice(0, i).trim() === name) return part.slice(i + 1).trim();
  }
  return null;
}

function makeCookie(name, value, maxAgeSec, secure) {
  return name + '=' + value + '; Path=/; HttpOnly; SameSite=Lax; Max-Age=' + maxAgeSec + (secure ? '; Secure' : '');
}

function randomToken() {
  const bytes = new Uint8Array(32);
  crypto.getRandomValues(bytes);
  return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
}

function sessionConf(role) {
  return role === 'admin' ? { cookie: ADMIN_COOKIE, ttl: ADMIN_SESSION_TTL } : { cookie: USER_COOKIE, ttl: USER_SESSION_TTL };
}

async function createSession(ctx, role, userId) {
  const { cookie, ttl } = sessionConf(role);
  const token = randomToken();
  const now = Date.now();
  await ctx.env.DB.batch([
    ctx.env.DB.prepare('DELETE FROM sessions WHERE expires_at < ?').bind(now),
    ctx.env.DB.prepare('INSERT INTO sessions (token, user_id, role, expires_at) VALUES (?, ?, ?, ?)').bind(token, userId, role, now + ttl)
  ]);
  ctx.cookies.push(makeCookie(cookie, token, Math.floor(ttl / 1000), ctx.secure));
}

// 读取并校验会话；有效则自动续期（滑动过期）
async function getAuth(ctx, role) {
  const { cookie, ttl } = sessionConf(role);
  const token = getCookie(ctx.request, cookie);
  if (!token || !/^[0-9a-f]{64}$/.test(token)) return null;

  const row = await ctx.env.DB.prepare('SELECT user_id, expires_at FROM sessions WHERE token = ? AND role = ?').bind(token, role).first();
  if (!row) return null;

  const now = Date.now();
  if (row.expires_at <= now) {
    await ctx.env.DB.prepare('DELETE FROM sessions WHERE token = ?').bind(token).run();
    return null;
  }

  // 距上次续期超过 RENEW_INTERVAL 才真正续期，减少写库
  if (now - (row.expires_at - ttl) > RENEW_INTERVAL) {
    await ctx.env.DB.prepare('UPDATE sessions SET expires_at = ? WHERE token = ?').bind(now + ttl, token).run();
    ctx.cookies.push(makeCookie(cookie, token, Math.floor(ttl / 1000), ctx.secure));
  }
  return { token, userId: row.user_id };
}

async function requireUser(ctx) {
  const auth = await getAuth(ctx, 'user');
  if (!auth) throw new HttpError(401, '未登录或登录已过期');
  return auth;
}

async function requireAdmin(ctx) {
  const auth = await getAuth(ctx, 'admin');
  if (!auth) throw new HttpError(401, '后台未登录或登录已过期');
  return auth;
}

async function destroySession(ctx, role) {
  const { cookie } = sessionConf(role);
  const token = getCookie(ctx.request, cookie);
  if (token) await ctx.env.DB.prepare('DELETE FROM sessions WHERE token = ?').bind(token).run();
  ctx.cookies.push(makeCookie(cookie, '', 0, ctx.secure));
}

// --- 防暴力破解 ---
async function assertNotLocked(env, key) {
  const row = await env.DB.prepare('SELECT fails, first_at FROM login_attempts WHERE k = ?').bind(key).first();
  if (!row) return;
  const elapsed = Date.now() - row.first_at;
  if (elapsed < FAIL_WINDOW && row.fails >= MAX_FAILS) {
    const mins = Math.ceil((FAIL_WINDOW - elapsed) / 60000);
    throw new HttpError(429, '尝试次数过多，请 ' + mins + ' 分钟后再试');
  }
}

async function recordFail(env, key) {
  const now = Date.now();
  const row = await env.DB.prepare('SELECT fails, first_at FROM login_attempts WHERE k = ?').bind(key).first();
  if (!row || now - row.first_at >= FAIL_WINDOW) {
    await env.DB.batch([
      env.DB.prepare('DELETE FROM login_attempts WHERE first_at < ?').bind(now - FAIL_WINDOW),
      env.DB.prepare('INSERT OR REPLACE INTO login_attempts (k, fails, first_at) VALUES (?, 1, ?)').bind(key, now)
    ]);
  } else {
    await env.DB.prepare('UPDATE login_attempts SET fails = fails + 1 WHERE k = ?').bind(key).run();
  }
}

async function clearFails(env, key) {
  await env.DB.prepare('DELETE FROM login_attempts WHERE k = ?').bind(key).run();
}

// --- 用户 API ---
async function handleRegister(ctx) {
  const { username, password } = await readJson(ctx.request);
  const name = cleanUsername(username);
  checkPassword(password);
  let userId;
  try {
    const r = await ctx.env.DB.prepare('INSERT INTO users (username, password, balance_minutes) VALUES (?, ?, 0)').bind(name, password).run();
    userId = r.meta.last_row_id;
  } catch (e) {
    if (/UNIQUE/i.test(String(e && e.message))) throw new HttpError(400, '用户名已存在');
    throw e;
  }
  await createSession(ctx, 'user', userId); // 注册后直接登录
  return json({ success: true });
}

async function handleLogin(ctx) {
  const { username, password } = await readJson(ctx.request);
  const name = str(username).trim();
  const pass = str(password);
  if (!name || !pass) throw new HttpError(400, '账号密码不能为空');

  const key = 'u:' + clientIp(ctx.request) + ':' + name.toLowerCase();
  await assertNotLocked(ctx.env, key);

  const user = await ctx.env.DB.prepare('SELECT id, password FROM users WHERE username = ?').bind(name).first();
  if (!user || !safeEqual(user.password, pass)) {
    await recordFail(ctx.env, key);
    throw new HttpError(401, '账号或密码错误');
  }
  await clearFails(ctx.env, key);
  await createSession(ctx, 'user', user.id);
  return json({ success: true });
}

async function handleLogout(ctx) {
  await destroySession(ctx, 'user');
  return json({ success: true });
}

async function handleProfile(ctx) {
  const auth = await requireUser(ctx);
  const user = await ctx.env.DB.prepare('SELECT username, balance_minutes FROM users WHERE id = ?').bind(auth.userId).first();
  if (!user) {
    await destroySession(ctx, 'user');
    throw new HttpError(401, '用户不存在，请重新登录');
  }
  return json({ username: user.username, balance_minutes: user.balance_minutes });
}

async function handleModify(ctx) {
  const auth = await requireUser(ctx);
  const { operation, duration, note } = await readJson(ctx.request);

  const dur = Number(duration);
  if (!Number.isInteger(dur) || dur <= 0) throw new HttpError(400, '时间必须是大于0的整数（分钟）');
  if (dur > MAX_DURATION) throw new HttpError(400, '单次操作时间过大');
  const cleanNote = normalizeNote(note);
  if (operation !== 'add' && operation !== 'sub') throw new HttpError(400, '无效操作');

  const now = Date.now();
  const insertLog = 'INSERT INTO logs (user_id, created_at, operation, duration, note) SELECT ?, ?, ?, ?, ? WHERE EXISTS ';
  let stmts;
  if (operation === 'add') {
    stmts = [
      ctx.env.DB.prepare(insertLog + '(SELECT 1 FROM users WHERE id = ?)')
        .bind(auth.userId, now, operation, dur, cleanNote, auth.userId),
      ctx.env.DB.prepare('UPDATE users SET balance_minutes = balance_minutes + ? WHERE id = ?')
        .bind(dur, auth.userId)
    ];
  } else {
    // 余额判断与扣减放在同一个原子事务里，避免并发请求把余额扣成负数
    stmts = [
      ctx.env.DB.prepare(insertLog + '(SELECT 1 FROM users WHERE id = ? AND balance_minutes >= ?)')
        .bind(auth.userId, now, operation, dur, cleanNote, auth.userId, dur),
      ctx.env.DB.prepare('UPDATE users SET balance_minutes = balance_minutes - ? WHERE id = ? AND balance_minutes >= ?')
        .bind(dur, auth.userId, dur)
    ];
  }
  const results = await ctx.env.DB.batch(stmts);
  if (results[1].meta.changes === 0) {
    const exists = await ctx.env.DB.prepare('SELECT 1 AS ok FROM users WHERE id = ?').bind(auth.userId).first();
    if (!exists) throw new HttpError(404, '用户不存在');
    throw new HttpError(400, '剩余时间不足，无法扣除');
  }

  const user = await ctx.env.DB.prepare('SELECT balance_minutes FROM users WHERE id = ?').bind(auth.userId).first();
  return json({ success: true, newBalance: user.balance_minutes });
}

async function queryLogs(env, userId, url) {
  const { size, offset } = pageParams(url);
  const search = (url.searchParams.get('search') || '').trim().slice(0, 100);

  let where = ' WHERE user_id = ?';
  const params = [userId];
  if (search) {
    where += " AND note LIKE ? ESCAPE '\\'";
    params.push('%' + escapeLike(search) + '%');
  }
  const logs = await env.DB.prepare('SELECT id, created_at, operation, duration, note FROM logs' + where + ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?')
    .bind(...params, size, offset).all();
  const totalRes = await env.DB.prepare('SELECT COUNT(*) AS total FROM logs' + where).bind(...params).first();
  return { logs: logs.results, total: totalRes.total };
}

async function handleLogs(ctx) {
  const auth = await requireUser(ctx);
  return json(await queryLogs(ctx.env, auth.userId, ctx.url));
}

async function handleLogNote(ctx) {
  const auth = await requireUser(ctx);
  const { id, note } = await readJson(ctx.request);
  const logId = toId(id);
  const cleanNote = normalizeNote(note);
  const r = await ctx.env.DB.prepare('UPDATE logs SET note = ? WHERE id = ? AND user_id = ?').bind(cleanNote, logId, auth.userId).run();
  if (r.meta.changes === 0) throw new HttpError(404, '记录不存在');
  return json({ success: true, note: cleanNote });
}

async function handleSettings(ctx) {
  const auth = await requireUser(ctx);
  const { newUsername, newPassword, currentPassword } = await readJson(ctx.request);

  const user = await ctx.env.DB.prepare('SELECT id, username, password FROM users WHERE id = ?').bind(auth.userId).first();
  if (!user) throw new HttpError(404, '用户不存在');

  const key = 'pw:' + auth.userId;
  await assertNotLocked(ctx.env, key);
  if (!safeEqual(user.password, str(currentPassword))) {
    await recordFail(ctx.env, key);
    throw new HttpError(400, '旧密码错误');
  }
  await clearFails(ctx.env, key);

  let username = user.username;
  let password = user.password;
  const wantName = str(newUsername).trim();
  if (wantName && wantName !== user.username) username = cleanUsername(wantName);
  if (str(newPassword)) {
    checkPassword(newPassword);
    password = newPassword;
  }
  if (username === user.username && password === user.password) throw new HttpError(400, '没有需要修改的内容');

  try {
    // 用户名和密码一条语句一起改，要么都成功要么都失败
    await ctx.env.DB.prepare('UPDATE users SET username = ?, password = ? WHERE id = ?').bind(username, password, auth.userId).run();
  } catch (e) {
    if (/UNIQUE/i.test(String(e && e.message))) throw new HttpError(400, '用户名已存在');
    throw e;
  }

  // 账号信息变更后，让该用户所有设备重新登录
  await ctx.env.DB.prepare("DELETE FROM sessions WHERE user_id = ? AND role = 'user'").bind(auth.userId).run();
  ctx.cookies.push(makeCookie(USER_COOKIE, '', 0, ctx.secure));
  return json({ success: true });
}

// --- 后台管理 API ---
async function handleAdminLogin(ctx) {
  const { env } = ctx;
  if (!env.ADMIN_PASSWORD) {
    throw new HttpError(503, '后台未启用：请先在环境变量中设置 ADMIN_PASSWORD（可选 ADMIN_USERNAME）');
  }
  const { username, password } = await readJson(ctx.request);

  const key = 'a:' + clientIp(ctx.request);
  await assertNotLocked(env, key);

  const okUser = safeEqual(str(username), env.ADMIN_USERNAME || 'admin');
  const okPass = safeEqual(str(password), env.ADMIN_PASSWORD);
  if (!(okUser && okPass)) {
    await recordFail(env, key);
    throw new HttpError(401, '后台账号或密码错误');
  }
  await clearFails(env, key);
  await createSession(ctx, 'admin', 0);
  return json({ success: true });
}

async function handleAdminLogout(ctx) {
  await destroySession(ctx, 'admin');
  return json({ success: true });
}

async function handleAdminMe(ctx) {
  await requireAdmin(ctx);
  return json({ success: true });
}

async function handleAdminUsers(ctx) {
  await requireAdmin(ctx);
  const { size, offset } = pageParams(ctx.url, 20);
  const search = (ctx.url.searchParams.get('search') || '').trim().slice(0, 64);
  const like = '%' + escapeLike(search) + '%';

  const users = await ctx.env.DB.prepare(
    "SELECT u.id, u.username, u.password, u.balance_minutes, (SELECT COUNT(*) FROM logs l WHERE l.user_id = u.id) AS log_count " +
    "FROM users u WHERE u.username LIKE ? ESCAPE '\\' ORDER BY u.id DESC LIMIT ? OFFSET ?"
  ).bind(like, size, offset).all();
  const agg = await ctx.env.DB.prepare(
    "SELECT COUNT(*) AS total, COALESCE(SUM(balance_minutes), 0) AS sum_minutes FROM users WHERE username LIKE ? ESCAPE '\\'"
  ).bind(like).first();

  return json({ users: users.results, total: agg.total, sum_minutes: agg.sum_minutes });
}

async function handleAdminUpdateUser(ctx) {
  await requireAdmin(ctx);
  const body = await readJson(ctx.request);
  const id = toId(body.id);

  const user = await ctx.env.DB.prepare('SELECT id, username, password, balance_minutes FROM users WHERE id = ?').bind(id).first();
  if (!user) throw new HttpError(404, '用户不存在');

  let username = user.username;
  if (typeof body.username === 'string' && body.username.trim() !== user.username) {
    username = cleanUsername(body.username);
  }
  let password = user.password;
  if (typeof body.password === 'string' && body.password !== user.password) {
    checkPassword(body.password);
    password = body.password;
  }
  let newBalance = user.balance_minutes;
  if (body.balance_minutes !== undefined && body.balance_minutes !== null && body.balance_minutes !== '') {
    const n = Number(body.balance_minutes);
    if (!Number.isInteger(n) || n < 0 || n > MAX_BALANCE) throw new HttpError(400, '总时长必须是 0 到 ' + MAX_BALANCE + ' 之间的整数（分钟）');
    newBalance = n;
  }
  const adjustNote = normalizeNote(body.adjust_note);
  const diff = newBalance - user.balance_minutes;

  if (username === user.username && password === user.password && diff === 0) {
    return json({ success: true, unchanged: true });
  }

  let stmts;
  if (diff !== 0) {
    // 总时长被修改：同时写一条历史记录，保证“记录合计”与“总时长”对得上；
    // 并以旧余额为条件更新，防止管理员改动的同时用户刚好也在操作
    const op = diff > 0 ? 'add' : 'sub';
    const logNote = '[管理员调整]' + (adjustNote ? ' ' + adjustNote : '');
    stmts = [
      ctx.env.DB.prepare('INSERT INTO logs (user_id, created_at, operation, duration, note) SELECT ?, ?, ?, ?, ? WHERE EXISTS (SELECT 1 FROM users WHERE id = ? AND balance_minutes = ?)')
        .bind(id, Date.now(), op, Math.abs(diff), logNote, id, user.balance_minutes),
      ctx.env.DB.prepare('UPDATE users SET username = ?, password = ?, balance_minutes = ? WHERE id = ? AND balance_minutes = ?')
        .bind(username, password, newBalance, id, user.balance_minutes)
    ];
  } else {
    stmts = [
      ctx.env.DB.prepare('UPDATE users SET username = ?, password = ? WHERE id = ?').bind(username, password, id)
    ];
  }

  let results;
  try {
    results = await ctx.env.DB.batch(stmts);
  } catch (e) {
    if (/UNIQUE/i.test(String(e && e.message))) throw new HttpError(400, '用户名已存在');
    throw e;
  }
  if (results[results.length - 1].meta.changes === 0) {
    throw new HttpError(409, '该用户的时长刚刚发生了变化，请刷新列表后重试');
  }

  // 改了密码/用户名：让该用户已登录的设备重新登录
  if (password !== user.password || username !== user.username) {
    await ctx.env.DB.prepare("DELETE FROM sessions WHERE user_id = ? AND role = 'user'").bind(id).run();
  }
  return json({ success: true });
}

async function handleAdminLogs(ctx) {
  await requireAdmin(ctx);
  const userId = toId(ctx.url.searchParams.get('user_id'));
  const user = await ctx.env.DB.prepare('SELECT username, balance_minutes FROM users WHERE id = ?').bind(userId).first();
  if (!user) throw new HttpError(404, '用户不存在');
  const data = await queryLogs(ctx.env, userId, ctx.url);
  return json({ ...data, user });
}

async function handleAdminLogNote(ctx) {
  await requireAdmin(ctx);
  const { id, note } = await readJson(ctx.request);
  const logId = toId(id);
  const cleanNote = normalizeNote(note);
  const r = await ctx.env.DB.prepare('UPDATE logs SET note = ? WHERE id = ?').bind(cleanNote, logId).run();
  if (r.meta.changes === 0) throw new HttpError(404, '记录不存在');
  return json({ success: true, note: cleanNote });
}

// --- 后台数据导出（分批游标读取 D1，供下载 JSON 备份或迁移使用） ---
async function queryExportMeta(db) {
  const now = Date.now();
  const [u, l, s] = await db.batch([
    db.prepare('SELECT COUNT(*) AS c FROM users'),
    db.prepare('SELECT COUNT(*) AS c FROM logs'),
    db.prepare("SELECT COUNT(*) AS c FROM sessions WHERE role = 'user' AND expires_at > ?").bind(now)
  ]);
  return {
    users: (u.results[0] && u.results[0].c) || 0,
    logs: (l.results[0] && l.results[0].c) || 0,
    sessions: (s.results[0] && s.results[0].c) || 0,
    exported_at: now
  };
}

async function queryExportChunk(db, table, afterId, offset, limit) {
  const now = Date.now();
  if (table === 'users') {
    const lim = Math.min(Math.max(limit || 500, 1), 2000);
    const res = await db.prepare('SELECT id, username, password, balance_minutes FROM users WHERE id > ? ORDER BY id ASC LIMIT ?')
      .bind(afterId, lim + 1).all();
    const rows = res.results || [];
    const hasMore = rows.length > lim;
    if (hasMore) rows.pop();
    const lastId = rows.length ? rows[rows.length - 1].id : afterId;
    return { rows, has_more: hasMore, last_id: lastId };
  }
  if (table === 'logs') {
    const lim = Math.min(Math.max(limit || 1000, 1), 3000);
    const res = await db.prepare('SELECT id, user_id, created_at, operation, duration, note FROM logs WHERE id > ? ORDER BY id ASC LIMIT ?')
      .bind(afterId, lim + 1).all();
    const rows = res.results || [];
    const hasMore = rows.length > lim;
    if (hasMore) rows.pop();
    const lastId = rows.length ? rows[rows.length - 1].id : afterId;
    return { rows, has_more: hasMore, last_id: lastId };
  }
  if (table === 'sessions') {
    const lim = Math.min(Math.max(limit || 500, 1), 2000);
    const res = await db.prepare("SELECT token, user_id, role, expires_at FROM sessions WHERE role = 'user' AND expires_at > ? ORDER BY token ASC LIMIT ? OFFSET ?")
      .bind(now, lim + 1, offset).all();
    const rows = res.results || [];
    const hasMore = rows.length > lim;
    if (hasMore) rows.pop();
    return { rows, has_more: hasMore, next_offset: offset + rows.length };
  }
  throw new HttpError(400, '无效的导出表参数');
}

async function handleAdminExport(ctx) {
  await requireAdmin(ctx);
  const table = (ctx.url.searchParams.get('table') || 'meta').trim();
  if (table === 'meta') {
    return json(await queryExportMeta(ctx.env.DB));
  }
  const afterId = Math.max(0, parseInt(ctx.url.searchParams.get('after_id'), 10) || 0);
  const offset = Math.max(0, parseInt(ctx.url.searchParams.get('offset'), 10) || 0);
  const limit = parseInt(ctx.url.searchParams.get('limit'), 10) || 0;
  return json(await queryExportChunk(ctx.env.DB, table, afterId, offset, limit));
}

// --- 后台一键迁移到新 PHP（由 Worker 服务端分批推送至目标 PHP 的 ?_r=/api/admin/migrate） ---
function buildPhpMigrateUrl(rawUrl) {
  const s = str(rawUrl).trim();
  if (!s) throw new HttpError(400, '请输入新 PHP 站点地址');
  let u;
  try {
    u = new URL(s);
  } catch (e) {
    throw new HttpError(400, '新 PHP 站点地址格式不正确，请包含 http:// 或 https://');
  }
  if (u.protocol !== 'http:' && u.protocol !== 'https:') {
    throw new HttpError(400, '站点地址必须以 http:// 或 https:// 开头');
  }
  u.hash = '';
  u.searchParams.delete('admin');
  if (/\/admin\/?$/i.test(u.pathname)) {
    u.pathname = u.pathname.replace(/\/admin\/?$/i, '/');
  }
  u.searchParams.set('_r', '/api/admin/migrate');
  return u.toString();
}

async function postPhpMigrate(targetUrl, payload) {
  const endpoint = buildPhpMigrateUrl(targetUrl);
  let res;
  try {
    res = await fetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(payload)
    });
  } catch (e) {
    throw new HttpError(502, '无法连接到新 PHP 站点（' + (e && e.message ? e.message : '网络异常') + '）。若目标站点在内网或被防火墙拦截，请改用下方“导出 JSON 备份”并在新 PHP 后台导入');
  }

  const text = await res.text();
  let data = null;
  try { data = JSON.parse(text); } catch (e) {}

  if (!res.ok) {
    const msg = (data && data.error) ? data.error : ('HTTP ' + res.status);
    throw new HttpError(res.status >= 400 && res.status < 500 ? res.status : 502, '新 PHP 站点返回错误：' + msg);
  }
  if (!data || typeof data !== 'object') {
    throw new HttpError(502, '新 PHP 站点未返回有效 JSON，请确认地址指向已部署的 index.php');
  }
  return data;
}

async function handleAdminMigrateStep(ctx) {
  await requireAdmin(ctx);
  const body = await readJson(ctx.request);
  const step = str(body.step);
  const targetUrl = str(body.targetUrl);

  if (step === 'init') {
    const mode = body.mode === 'merge' ? 'merge' : 'replace';
    const includeSessions = Boolean(body.includeSessions);
    const adminUsername = str(body.adminUsername).trim() || 'admin';
    const adminPassword = str(body.adminPassword);
    if (!adminPassword) throw new HttpError(400, '请输入新 PHP 站点的后台密码');

    const initRes = await postPhpMigrate(targetUrl, {
      action: 'init',
      admin_username: adminUsername,
      admin_password: adminPassword,
      mode,
      include_sessions: includeSessions
    });
    const counts = await queryExportMeta(ctx.env.DB);
    return json({ success: true, token: initRes.token, counts });
  }

  const token = str(body.token);
  if (!token) throw new HttpError(400, '缺少迁移令牌');

  if (step === 'users' || step === 'logs' || step === 'sessions') {
    const afterId = Math.max(0, Number(body.afterId) || 0);
    const offset = Math.max(0, Number(body.offset) || 0);
    const limit = step === 'logs' ? 1000 : 500;
    const chunk = await queryExportChunk(ctx.env.DB, step, afterId, offset, limit);
    let accepted = 0;
    if (chunk.rows.length > 0) {
      const pushRes = await postPhpMigrate(targetUrl, {
        action: 'chunk',
        token,
        table: step,
        rows: chunk.rows
      });
      accepted = pushRes.accepted || chunk.rows.length;
    }
    return json({
      success: true,
      pushed: chunk.rows.length,
      accepted,
      has_more: chunk.has_more,
      last_id: chunk.last_id || 0,
      next_offset: chunk.next_offset || 0
    });
  }

  if (step === 'commit') {
    const commitRes = await postPhpMigrate(targetUrl, { action: 'commit', token });
    return json(commitRes);
  }

  if (step === 'abort') {
    try {
      await postPhpMigrate(targetUrl, { action: 'abort', token });
    } catch (e) { /* ignore cleanup error */ }
    return json({ success: true });
  }

  throw new HttpError(400, '无效的迁移步骤');
}

// --- 前端 HTML 模板（用户端） ---
// 注意：此处位于模板字符串内，前端脚本里不要使用反引号、${ 和反斜杠
const HTML_TEMPLATE = `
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
    .time-display { text-align: center; padding: 30px 0; }
    .time-display .time { font-size: 48px; color: #007bff; font-weight: bold; }
    .time-display span { font-size: 16px; color: #666; margin-left: 5px; }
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
        res = await fetch(url, init);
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

    function showApp(profile) {
      $('authView').style.display = 'none';
      $('appView').style.display = 'block';
      $('headerUser').textContent = profile.username;
      updateBalance(profile.balance_minutes);
      resetLogs();
    }

    // 检查登录状态
    async function init() {
      try {
        var data = await api('/api/profile');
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
      if (submitting) return; // 防止网慢时重复点击导致重复添加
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
      if (seq !== logsReqSeq) return; // 丢弃过期响应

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

      // 控制分页/加载更多UI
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
`;

// --- 前端 HTML 模板（后台管理 /admin） ---
const ADMIN_TEMPLATE = `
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
        <button class="btn btn-primary" onclick="openMigrateModal()">迁移到 PHP / 导出</button>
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

  <!-- 数据迁移与导出弹窗 -->
  <div class="modal" id="migrateModal">
    <div class="modal-content">
      <h3 style="margin-bottom:14px;">一键迁移到新 PHP / 导出备份</h3>

      <div class="form-group">
        <label>新 PHP 站点地址</label>
        <input type="text" id="migTargetUrl" placeholder="例如 https://new.example.com 或 https://new.example.com/index.php" autocomplete="off">
      </div>
      <div class="row">
        <div class="form-group">
          <label>新 PHP 后台账号</label>
          <input type="text" id="migAdminUser" value="admin" autocomplete="off">
        </div>
        <div class="form-group">
          <label>新 PHP 后台密码</label>
          <input type="password" id="migAdminPass" placeholder="必填" autocomplete="off">
        </div>
      </div>
      <div class="form-group">
        <label>迁移模式</label>
        <select id="migMode">
          <option value="replace">完全覆盖迁移（清空新 PHP 原数据，保留原 ID，推荐）</option>
          <option value="merge">仅导入新增用户（跳过新 PHP 中已有的同名用户）</option>
        </select>
      </div>
      <label class="check-row">
        <input type="checkbox" id="migSessions" checked>
        同时迁移未过期的用户登录状态（sessions）
      </label>
      <button class="btn btn-primary" id="migPushBtn" style="width:100%" onclick="runPushMigrate()">一键迁移到 PHP</button>
      <div class="hint">迁移采用分批上传 + 事务提交，如中途失败会自动回滚，不会破坏新站点已有数据。</div>

      <hr class="divider">

      <div class="form-group" style="margin-bottom:8px;">
        <label>离线备份方案：导出 D1 全部数据为 JSON</label>
        <div class="hint">若新 PHP 站点位于内网或无法直连，可先导出 JSON 文件，再登录新 PHP 后台点击「数据导入/备份」上传导入。</div>
      </div>
      <button class="btn btn-secondary" id="migExportBtn" style="width:100%" onclick="runExportJson()">导出全部数据 (JSON)</button>

      <div id="migStatus" class="status-box"></div>

      <div class="modal-actions">
        <button class="btn btn-secondary" id="migCloseBtn" onclick="closeModal('migrateModal')">关闭</button>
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
    var busy = { login: false, user: false, note: false, migrate: false };

    function $(id) { return document.getElementById(id); }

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
        res = await fetch(url, init);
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
      ['userModal', 'logsModal', 'noteModal', 'migrateModal'].forEach(closeModal);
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

    // --- 数据迁移到 PHP 与 JSON 导出 ---
    function setMigStatus(msg, cls) {
      var box = $('migStatus');
      box.className = 'status-box' + (cls ? ' ' + cls : '');
      box.textContent = msg;
      box.style.display = msg ? 'block' : 'none';
    }

    function setMigBusy(flag) {
      busy.migrate = flag;
      $('migPushBtn').disabled = flag;
      $('migExportBtn').disabled = flag;
      $('migCloseBtn').disabled = flag;
    }

    function openMigrateModal() {
      if (busy.migrate) return;
      setMigStatus('', '');
      $('migrateModal').classList.add('active');
    }

    async function runPushMigrate() {
      if (busy.migrate) return;
      var targetUrl = $('migTargetUrl').value.trim();
      var adminUsername = $('migAdminUser').value.trim() || 'admin';
      var adminPassword = $('migAdminPass').value;
      var mode = $('migMode').value;
      var includeSessions = $('migSessions').checked;

      if (!targetUrl) return alert('请填写新 PHP 站点地址');
      if (!adminPassword) return alert('请填写新 PHP 后台密码');
      if (mode === 'replace' && !confirm('确定要将全部数据覆盖迁移到 ' + targetUrl + ' 吗？新站点的原有用户和记录将被清空并替换。')) {
        return;
      }

      var NL = String.fromCharCode(10);
      setMigBusy(true);
      var token = null;
      try {
        setMigStatus('正在连接新 PHP 站点并验证后台账号密码…', '');
        var initRes = await api('/api/admin/migrate/step', {
          body: {
            step: 'init',
            targetUrl: targetUrl,
            adminUsername: adminUsername,
            adminPassword: adminPassword,
            mode: mode,
            includeSessions: includeSessions
          }
        });
        token = initRes.token;
        var counts = initRes.counts || { users: 0, logs: 0, sessions: 0 };

        var pushedUsers = 0;
        var afterId = 0;
        while (true) {
          setMigStatus('正在迁移用户数据 ' + pushedUsers + ' / ' + counts.users + '…', '');
          var uRes = await api('/api/admin/migrate/step', {
            body: { step: 'users', targetUrl: targetUrl, token: token, afterId: afterId }
          });
          pushedUsers += uRes.pushed || 0;
          if (!uRes.has_more) break;
          afterId = uRes.last_id;
        }

        var pushedLogs = 0;
        afterId = 0;
        while (true) {
          setMigStatus('正在迁移历史记录 ' + pushedLogs + ' / ' + counts.logs + '…', '');
          var lRes = await api('/api/admin/migrate/step', {
            body: { step: 'logs', targetUrl: targetUrl, token: token, afterId: afterId }
          });
          pushedLogs += lRes.pushed || 0;
          if (!lRes.has_more) break;
          afterId = lRes.last_id;
        }

        if (includeSessions && counts.sessions > 0) {
          var pushedSessions = 0;
          var offset = 0;
          while (true) {
            setMigStatus('正在迁移用户会话 ' + pushedSessions + ' / ' + counts.sessions + '…', '');
            var sRes = await api('/api/admin/migrate/step', {
              body: { step: 'sessions', targetUrl: targetUrl, token: token, offset: offset }
            });
            pushedSessions += sRes.pushed || 0;
            if (!sRes.has_more) break;
            offset = sRes.next_offset;
          }
        }

        setMigStatus('数据上传完成，正在原子提交写入新 PHP 数据库…', '');
        var res = await api('/api/admin/migrate/step', {
          body: { step: 'commit', targetUrl: targetUrl, token: token }
        });
        token = null;

        var msg = '一键迁移成功！' + NL +
          '导入用户：' + res.imported_users + ' 位' + (res.skipped_users ? '（跳过已有 ' + res.skipped_users + ' 位）' : '') + NL +
          '导入记录：' + res.imported_logs + ' 条' +
          (includeSessions ? (NL + '导入会话：' + res.imported_sessions + ' 条') : '');
        setMigStatus(msg, 'ok');
      } catch (e) {
        if (token) {
          try {
            await api('/api/admin/migrate/step', { body: { step: 'abort', targetUrl: targetUrl, token: token } });
          } catch (_) {}
        }
        setMigStatus('迁移失败：' + e.message, 'err');
      } finally {
        setMigBusy(false);
      }
    }

    async function runExportJson() {
      if (busy.migrate) return;
      setMigBusy(true);
      try {
        setMigStatus('正在统计 D1 数据量…', '');
        var meta = await api('/api/admin/export?table=meta');
        var users = [];
        var afterId = 0;
        while (true) {
          var uRes = await api('/api/admin/export?table=users&after_id=' + afterId + '&limit=500');
          users = users.concat(uRes.rows);
          setMigStatus('正在导出用户 ' + users.length + ' / ' + meta.users + '…', '');
          if (!uRes.has_more) break;
          afterId = uRes.last_id;
        }

        var logs = [];
        afterId = 0;
        while (true) {
          var lRes = await api('/api/admin/export?table=logs&after_id=' + afterId + '&limit=1000');
          logs = logs.concat(lRes.rows);
          setMigStatus('正在导出历史记录 ' + logs.length + ' / ' + meta.logs + '…', '');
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
          source: 'cloudflare-d1',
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
        a.download = 'phone-manager-d1-backup-' + stamp + '.json';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 5000);

        setMigStatus('导出成功！共导出 ' + users.length + ' 位用户、' + logs.length + ' 条记录、' + sessions.length + ' 条有效会话。请在新 PHP 后台点击「数据导入/备份」上传导入。', 'ok');
      } catch (e) {
        setMigStatus('导出失败：' + e.message, 'err');
      } finally {
        setMigBusy(false);
      }
    }

    $('adminUser').addEventListener('keydown', function (e) { if (e.key === 'Enter') adminLogin(); });
    $('adminPass').addEventListener('keydown', function (e) { if (e.key === 'Enter') adminLogin(); });

    init();
  </script>
</body>
</html>
`;

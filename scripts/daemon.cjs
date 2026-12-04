// Демон e-disclosure-core: ОДНО постоянное CDP-соединение с Chrome на всю сессию работы.
//
// Зачем: Chrome с включённой отладкой (chrome://inspect/#remote-debugging) спрашивает у
// пользователя подтверждение на каждое новое CDP-соединение. Разовый browser.cjs на каждый
// вызов PHP-скрипта = новый запрос подтверждения (наблюдение 04.12.2026: >5 диалогов за
// сессию из ~11 вызовов). Демон подключается один раз (одно подтверждение), держит соединение
// и обслуживает PHP-скрипты через локальный unix-сокет; повторных диалогов нет.
//
//   node daemon.cjs --ws ws://127.0.0.1:<port>/devtools/browser/<id> --sock <path> [--idle 1800] [--worker <targetId>] [--timeout 45000]
//   node daemon.cjs --port <port> --sock <path>          # запасное окно (подтверждений там нет)
//
// Протокол (NDJSON через unix-сокет): запрос {id, op, ...} → ответ {id, ok, ...}.
//   op=ping                          → {ok, pid, uptime_s, worker_target_id}
//   op=fetch {url, form, mode, wait, out, worker} → метаданные как у browser.cjs; тело в out
//   op=window-state | shrink         → команды окна
//   op=detach                        → закрыть рабочую вкладку
//   op=shutdown                      → остановить демон
// Запросы обслуживаются по очереди (одна рабочая вкладка). Простой --idle секунд → выход.
// Обрыв CDP (Chrome закрыт, отладка выключена) → выход; сокет удаляется. PHP поднимает демон
// заново при следующем вызове — это новое соединение и одно новое подтверждение.
const fs = require('fs');
const net = require('net');
const path = require('path');
const lib = require('./cdp-lib.cjs');

const argv = process.argv.slice(2);
const opt = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 && argv[i + 1] !== undefined && !argv[i + 1].startsWith('--') ? argv[i + 1] : d; };
const ws = opt('ws', '');
const port = opt('port', '');
const sock = opt('sock', '');
const idleSec = Number(opt('idle', 1800));
const workerOpt = opt('worker', '');
const connTimeout = Number(opt('timeout', 45000));
if (!sock || (!ws && !port)) { console.error('нужны --sock и (--ws или --port)'); process.exit(2); }

const t0 = Date.now();
let browser = null, cdpState = null, active = 0, idleTimer = null, stopping = false;

function cleanup(code) {
  if (stopping) return;
  stopping = true;
  clearTimeout(idleTimer);
  try { fs.unlinkSync(sock); } catch (e) { /* уже нет */ }
  if (browser) browser.close().catch(() => {});
  process.exit(code);
}
function touch() {
  clearTimeout(idleTimer);
  idleTimer = setTimeout(() => { if (active === 0) cleanup(0); else touch(); }, idleSec * 1000);
}

(async () => {
  // живой демон на этом сокете уже есть?
  if (fs.existsSync(sock)) {
    const alive = await new Promise(res => {
      const c = net.connect(sock, () => { c.end(); res(true); });
      c.on('error', () => res(false));
      setTimeout(() => { c.destroy(); res(false); }, 1500);
    });
    if (alive) { console.error('демон уже запущен на ' + sock); process.exit(0); }
    try { fs.unlinkSync(sock); } catch (e) { /* гонка — не критично */ }
  }
  fs.mkdirSync(path.dirname(sock), { recursive: true, mode: 0o700 });

  try {
    ({ browser } = await lib.connect({ ws, port, timeout: connTimeout }));
  } catch (e) {
    console.log(JSON.stringify({ ok: false, state: 'no-browser', error: ws ? 'Chrome не отвечает на отладку (включи chrome://inspect/#remote-debugging и разреши подключение)' : 'Chrome с портом ' + port + ' не отвечает' }));
    process.exit(1);
  }
  browser.on('disconnected', () => { console.error('CDP-соединение оборвано (Chrome закрыт или отладка выключена)'); cleanup(1); });

  // рабочая вкладка создаётся один раз при старте; дальше переиспользуется
  try {
    cdpState = await lib.prepareWorker({ browser, workerOpt, realChrome: Boolean(ws) });
  } catch (e) {
    console.log(JSON.stringify({ ok: false, state: e.state || 'no-worker', error: String(e.message || e), worker_target_id: e.workerId || null }));
    cleanup(1);
  }
  console.error('демон подключён к Chrome (одно соединение), рабочая вкладка ' + cdpState.workerId);

  const handle = async (req) => {
    const wid = req.worker || cdpState.workerId || workerOpt;
    switch (req.op) {
      case 'ping':
        return { ok: true, pid: process.pid, uptime_s: Math.round((Date.now() - t0) / 1000), worker_target_id: cdpState.workerId };
      case 'fetch': {
        // вкладка могла закрыться — пересоздаём на том же соединении (без нового диалога)
        let st = cdpState;
        try {
          if (!st.page || st.page.isClosed()) st = cdpState = await lib.prepareWorker({ browser, workerOpt: wid, realChrome: Boolean(ws) });
        } catch (e) { return { ok: false, state: e.state || 'no-worker', error: String(e.message || e) }; }
        const { toFront } = lib.helpers(st.cdp, st.workerId);
        const r = await lib.runRequest({ page: st.page, workerId: st.workerId, toFront, url: req.url, form: req.form || {}, mode: req.mode || 'page', waitSec: Number(req.wait ?? 120), out: req.out || null });
        cdpState = st;
        return r;
      }
      case 'window-state':
      case 'shrink':
        return lib.windowCommand({ browser, workerOpt: wid, command: req.op });
      case 'detach': {
        const r = await lib.closeWorker({ browser, workerOpt: wid });
        cdpState = { ...cdpState, page: null, workerId: null };
        return { ok: true, ...r };
      }
      case 'shutdown':
        setTimeout(() => cleanup(0), 50);
        return { ok: true, stopping: true };
      default:
        return { ok: false, error: 'неизвестный op: ' + req.op };
    }
  };

  let chain = Promise.resolve();
  const server = net.createServer(conn => {
    let buf = '';
    conn.on('data', d => {
      buf += d.toString('utf8');
      let i;
      while ((i = buf.indexOf('\n')) >= 0) {
        const line = buf.slice(0, i); buf = buf.slice(i + 1);
        if (!line.trim()) continue;
        let req; try { req = JSON.parse(line); } catch (e) { conn.write(JSON.stringify({ ok: false, error: 'bad json' }) + '\n'); continue; }
        active++; touch();
        const job = chain.then(() => handle(req), () => handle(req));
        chain = job.catch(() => {});
        job.then(r => {
          active--; touch();
          try { conn.write(JSON.stringify({ id: req.id ?? null, ...r }) + '\n'); } catch (e) { /* клиент ушёл */ }
        }, e => {
          active--; touch();
          try { conn.write(JSON.stringify({ id: req.id ?? null, ok: false, state: 'error', error: String(e).split('\n')[0] }) + '\n'); } catch (e2) { /* клиент ушёл */ }
        });
      }
    });
    conn.on('error', () => { /* клиент отвалился — не роняем демон */ });
  });
  server.on('error', e => { console.error('сокет: ' + String(e).split('\n')[0]); cleanup(1); });
  server.listen(sock, () => {
    try { fs.chmodSync(sock, 0o600); } catch (e) { /* не критично */ }
    console.log(JSON.stringify({ ok: true, pid: process.pid, sock, worker_target_id: cdpState.workerId, idle_s: idleSec }));
    touch();
  });
  process.on('SIGTERM', () => cleanup(0));
  process.on('SIGINT', () => cleanup(0));
})().catch(e => { console.error(String(e).split('\n')[0]); cleanup(1); });
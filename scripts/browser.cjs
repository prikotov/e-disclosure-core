// Разовое чтение e-disclosure.ru через Chrome по CDP (запасной путь и запасное окно).
// ОСНОВНОЙ путь для настоящего Chrome пользователя — scripts/daemon.cjs: Chrome с
// chrome://inspect/#remote-debugging спрашивает подтверждение на каждое новое соединение,
// поэтому PHP-скрипты ходят через демон с одним постоянным соединением (EDClient::browserFetch).
// Этот CLI оставлен для запасного окна (--port, там подтверждений нет) и отладки.
//
//   node browser.cjs --ws ws://127.0.0.1:9222/devtools/browser/<id> --url <url> --out <file> [--form k=v ...] [--wait 120]
//   node browser.cjs --port 9335 --url <url> --out <file>            # запасной режим: отдельное окно
//   node browser.cjs --port 9335 --url <api-url> --out <file> --api [--form k=v ...]
//   node browser.cjs --port 9335 --url <file-url> --out <file> --download
//   node browser.cjs --port 9335 --shrink              # уменьшить окно навыка (не сворачивать)
//   node browser.cjs --port 9335 --window-state        # {windowState, width, height}
//
// stdout: JSON {ok, state, status, bytes, url, title, elapsed_ms}; прогресс — в stderr.
// state: content | challenge | captcha | forbidden | empty | short | http_N | no-browser.
const lib = require('./cdp-lib.cjs');

const argv = process.argv.slice(2);
const opt = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 && argv[i + 1] !== undefined && !argv[i + 1].startsWith('--') ? argv[i + 1] : d; };
const port = opt('port', '9335');
const ws = opt('ws', '');
const url = opt('url');
const out = opt('out');
const waitSec = Number(opt('wait', 120));
const isApi = argv.includes('--api');
const isDownload = argv.includes('--download');
const doShrink = argv.includes('--shrink');
const doState = argv.includes('--window-state');
const doSevents = argv.includes('--sevents');
const workerOpt = opt('worker', '');
const form = {};
for (let i = 0; i < argv.length - 1; i++) if (argv[i] === '--form') { const kv = argv[i + 1]; const j = kv.indexOf('='); if (j > 0) form[kv.slice(0, j)] = kv.slice(j + 1); }
if (!url && !doShrink && !doState && !doSevents) { console.error('нужен --url'); process.exit(2); }
const emit = (r, code) => { console.log(JSON.stringify(r)); process.exit(code); };

(async () => {
  let browser;
  try {
    ({ browser } = await lib.connect({ ws, port }));
  } catch (e) {
    emit({ ok: false, state: 'no-browser', error: ws ? 'Chrome не отвечает на отладку (включи chrome://inspect/#remote-debugging и разреши подключение)' : 'Chrome с портом ' + port + ' не отвечает' }, 1);
  }
  try {
    if (doState || doShrink) {
      const r = await lib.windowCommand({ browser, workerOpt, command: doState ? 'window-state' : 'shrink' });
      await browser.close().catch(() => {});
      emit(r, r.ok ? 0 : 1);
    }
    const { page, workerId, cdp } = await lib.prepareWorker({ browser, workerOpt, realChrome: Boolean(ws) });
    const { toFront } = lib.helpers(cdp, workerId);
    if (doSevents) {
      const sr = await lib.runSeventsSearch({ page, query: opt('query', ''), company: opt('company', ''), dateStart: opt('from', ''), dateFinish: opt('to', ''), size: Number(opt('size', '20')), pageNum: Number(opt('page', '1')), waitSec });
      if (out && sr.json) require('fs').writeFileSync(out, JSON.stringify(sr.json));
      await browser.close().catch(() => {});
      emit({ ok: sr.ok, state: sr.state, status: sr.status, worker_target_id: workerId, bytes: sr.json ? JSON.stringify(sr.json).length : 0 }, sr.ok ? 0 : 1);
    }
    const r = await lib.runRequest({ page, workerId, toFront, url, form, mode: isDownload ? 'download' : (isApi ? 'api' : 'page'), waitSec, out });
    await browser.close().catch(() => {}); // только отключение: Chrome остаётся открытым
    emit(r, r.ok ? 0 : 1);
  } catch (e) {
    await browser.close().catch(() => {});
    emit({ ok: false, state: e.state || 'no-worker', error: String(e.message || e).split('\n')[0], worker_target_id: e.workerId || null }, 1);
  }
})().catch(e => { console.error(String(e).split('\n')[0]); process.exit(1); });
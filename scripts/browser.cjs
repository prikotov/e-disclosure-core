// Чтение e-disclosure.ru через Chrome по CDP. Основной режим — настоящий Chrome пользователя
// с включённой отладкой (chrome://inspect/#remote-debugging; адрес — в файле DevToolsActivePort
// профиля): антибот доверяет обычному профилю, проверки нет, рабочая вкладка фоновая — фокус
// не забирается. Запасной режим — отдельное окно Chrome с --remote-debugging-port (session.php --login).
//
// Антибот сайта требует прохождения проверки («разверните картинку») при каждом запуске
// браузера; cookies сессии вне браузера не работают (curl получает challenge), а запросы
// мимо сетевого стека страницы (Playwright request, Node fetch) получают 403. Поэтому все
// запросы навык делает внутри открытого окна — из одной «рабочей» вкладки, и никогда
// не открывает новых: окно не поднимается и фокус у пользователя не забирает. Рабочая
// вкладка должна оставаться видимой (окно можно уменьшить или убрать за другие окна, но не
// сворачивать): в скрытой вкладке JS-challenge антибота зависает — не тикает rAF.
// Если появляется проверка — вкладка выводится на передний план, скрипт ждёт, пока человек
// пройдёт её (--wait, секунды).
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
const fs = require('fs');
const { chromium } = require('playwright');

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
const WORKER_URL = 'https://e-disclosure.ru/poisk-po-kompaniyam#ed-worker';
const workerOpt = opt('worker', ''); // targetId рабочей вкладки из конфига (надёжнее URL: вкладка меняет адрес)
const form = {};
for (let i = 0; i < argv.length - 1; i++) if (argv[i] === '--form') { const kv = argv[i + 1]; const j = kv.indexOf('='); if (j > 0) form[kv.slice(0, j)] = kv.slice(j + 1); }
if (!url && !doShrink && !doState) { console.error('нужен --url'); process.exit(2); }

const isStub = (h) => /id_spinner|\/exhkqyad/.test(h);
const isCaptcha = (h) => /sp_rotated_captcha|Разверните картинку|id_captcha_frame_div/.test(h);
const state = (h, status) => {
  if (!h) return 'empty';
  if (/<h1>Forbidden<\/h1>|REQUEST-ID:/.test(h)) return 'forbidden';
  if (isStub(h)) return 'challenge';
  if (isCaptcha(h)) return 'captcha';
  if (status && status >= 400) return 'http_' + status;
  return h.length > 1500 && /<title>|<body/i.test(h) ? 'content' : 'short';
};
const sleep = (ms) => new Promise(r => setTimeout(r, ms));
const emit = (r, code) => { console.log(JSON.stringify(r)); process.exit(code); };

(async () => {
  let browser;
  try {
    browser = ws ? await chromium.connectOverCDP(ws, { timeout: 45000 }) : await chromium.connectOverCDP('http://127.0.0.1:' + port, { timeout: 8000 });
  } catch (e) {
    emit({ ok: false, state: 'no-browser', error: ws ? 'Chrome не отвечает на отладку (включи chrome://inspect/#remote-debugging и разреши подключение)' : 'Chrome с портом ' + port + ' не отвечает' }, 1);
  }
  const realChrome = Boolean(ws);
  const cdp = await browser.newBrowserCDPSession();
  const ctx = browser.contexts()[0] || (await browser.newContext());

  // --- служебные команды: окно ---
  const targets = await cdp.send('Target.getTargets');
  const pages0 = targets.targetInfos.filter(t => t.type === 'page' && /^https:\/\/(www\.)?e-disclosure\.ru/.test(t.url));
  const workerTarget = targets.targetInfos.find(t => t.type === 'page' && (workerOpt && t.targetId === workerOpt))
    || targets.targetInfos.find(t => t.type === 'page' && t.url.includes('#ed-worker'))
    || (pages0.length === 1 ? pages0[0] : null); // единственная вкладка сайта — и есть рабочая (окно входа)
  let workerId = workerTarget ? workerTarget.targetId : null;
  if (doState || doShrink) {
    if (!workerTarget) { emit({ ok: false, state: 'no-worker', error: 'рабочая вкладка не найдена — окно закрыто или ещё не создано' }, 1); }
    const { windowId, bounds } = await cdp.send('Browser.getWindowForTarget', { targetId: workerTarget.targetId });
    if (doState) { emit({ ok: true, windowState: bounds.windowState || 'normal', width: bounds.width, height: bounds.height }, 0); }
    await cdp.send('Browser.setWindowBounds', { windowId, bounds: { windowState: 'normal', width: 900, height: 700 } });
    const after = await cdp.send('Browser.getWindowForTarget', { targetId: workerTarget.targetId });
    emit({ ok: true, windowState: after.bounds.windowState || 'normal', width: after.bounds.width, height: after.bounds.height, worker_target_id: workerTarget.targetId }, 0);
  }

  // --- рабочая вкладка: одна на окно, фоновая; ищем по targetId, создаём при отсутствии ---
  const findByUrl = () => ctx.pages().find(p => p.url().includes('#ed-worker')) || null;
  let page = findByUrl() || null;
  if (!page && workerId) {
    // вкладка есть в Chrome, но Playwright о ней ещё не знает — подождём (URL мог измениться)
    for (let i = 0; i < 20 && !page; i++) { await sleep(100); page = ctx.pages().find(p => p.url().includes('#ed-worker')) || null; }
    if (!page) { // найдём среди страниц по targetId через CDP: Playwright отдаёт страницы контекста, сопоставим по URL из targetInfos
      const info = targets.targetInfos.find(t => t.targetId === workerId);
      if (info) page = ctx.pages().find(p => p.url() === info.url) || null;
    }
  }
  if (!page) {
    // настоящий Chrome: фоновая вкладка проходит без проверки (профиль доверенный);
    // отдельное окно: видимое окно (скрытая вкладка не проходит JS-challenge)
    const created = realChrome
      ? await cdp.send('Target.createTarget', { url: WORKER_URL, background: true })
      : await cdp.send('Target.createTarget', { url: WORKER_URL, newWindow: true, width: 900, height: 700 });
    workerId = created.targetId;
    console.error('Рабочая вкладка создана заново.');
    for (let i = 0; i < 50 && !page; i++) { await sleep(100); page = findByUrl(); }
    if (!page) { await browser.close().catch(() => {}); emit({ ok: false, state: 'no-worker', error: 'не удалось создать рабочую вкладку', worker_target_id: workerId }, 1); }
    for (let i = 0; i < 40; i++) { const h = await page.content().catch(() => ''); if (!isStub(h) && h.length > 1500) break; await sleep(250); }
  }
  const workerPage = page;

  /** Вывести вкладку на передний план (для проверки) — единственное место, где трогаем фокус. */
  const toFront = async () => {
    try {
      if (!workerId) return;
      await cdp.send('Browser.setWindowBounds', { windowId: (await cdp.send('Browser.getWindowForTarget', { targetId: workerId })).windowId, bounds: { windowState: 'normal' } });
      await cdp.send('Target.activateTarget', { targetId: workerId });
    } catch (e) { /* не критично */ }
  };
  const minimize = async () => {
    try {
      if (!workerId) return;
      const { windowId } = await cdp.send('Browser.getWindowForTarget', { targetId: workerId });
      await cdp.send('Browser.setWindowBounds', { windowId, bounds: { windowState: 'minimized' } });
    } catch (e) { /* не критично */ }
  };

  const t0 = Date.now();
  const deadline = t0 + waitSec * 1000;
  // запрос изнутри рабочей вкладки (тот же origin → сетевой стек браузера)
  const request = async (u, frm, download) => page.evaluate(async ({ u, frm, download, accept }) => {
    const resp = await fetch(u, { method: Object.keys(frm).length ? 'POST' : 'GET', body: Object.keys(frm).length ? new URLSearchParams(frm) : undefined, headers: { Accept: download ? '*/*' : accept, 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'include' });
    const ct = resp.headers.get('content-type') || '';
    if (download) {
      const buf = new Uint8Array(await resp.arrayBuffer());
      let bin = ''; for (let i = 0; i < buf.length; i += 0x8000) bin += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000));
      return { status: resp.status, ct, url: resp.url, b64: btoa(bin), len: buf.length };
    }
    return { status: resp.status, ct, url: resp.url, text: await resp.text() };
  }, { u, frm, download, accept: isApi ? 'application/json' : 'text/html,application/xhtml+xml,*/*;q=0.8' });

  let st = 'empty', html = '', status = null, finalUrl = url, bytes = 0, title = '', ct = '', told = false, broughtToFront = false, navigated = false;
  try {
    if (!isApi && !isDownload) {
      // HTML-страница: навигация фоновой вкладки (fetch к HTML антибот встречает captcha); вкладка не активируется
      for (;;) {
        status = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 }).then(r => r && r.status()).catch(() => null);
        let s2 = 'empty';
        for (let i = 0; i < Math.round(waitSec * 2); i++) {
          try { html = await page.content(); } catch (e) { await sleep(500); continue; }
          s2 = state(html, status);
          if (s2 !== 'challenge' && s2 !== 'empty') break;
          if (Date.now() > deadline) break;
          await sleep(500);
        }
        st = s2;
        if (st === 'captcha' && !told) { await toFront(); broughtToFront = true; told = true; console.error('Проверка антибота в окне Chrome: пройди её (разверни картинку). Жду до ' + Math.max(0, Math.round((deadline - Date.now()) / 1000)) + ' с.'); }
        if (st === 'challenge' && !told && Date.now() - t0 > 15000) { await toFront(); told = true; console.error('JS-challenge не проходит в скрытой вкладке: окно выведено вперёд (не сворачивай его — можно уменьшить или убрать за другие окна).'); }
        if ((st === 'captcha' || st === 'challenge') && Date.now() < deadline) { await sleep(1000); continue; }
        break;
      }
      finalUrl = page.url();
      if (st === 'content') status = status ?? 200;
      if (st !== 'content') { /* ответ уже оценён */ }
    } else for (;;) {
      let r;
      try { r = await request(url, form, isDownload); } catch (e) { r = { status: 0, ct: '', url, text: '' }; }
      status = r.status; ct = r.ct; finalUrl = r.url || url;
      if (isDownload) {
        const buf = Buffer.from(r.b64 || '', 'base64');
        bytes = buf.length;
        st = r.status >= 400 ? 'http_' + r.status : (/json|text\/html/.test(r.ct) && buf.length < 20000 ? state(buf.toString('utf8'), r.status) === 'content' ? 'not_a_file' : state(buf.toString('utf8'), r.status) : (buf.length > 0 ? 'content' : 'empty'));
        if (st === 'content' && out) fs.writeFileSync(out, buf);
        emit({ ok: st === 'content', state: st, status, bytes, url: finalUrl, content_type: ct, elapsed_ms: Date.now() - t0, worker_target_id: workerId }, st === 'content' ? 0 : 1);
      }
      html = r.text || '';
      st = r.status >= 400 ? 'http_' + r.status : (/json/.test(r.ct) && /^[\[{]/.test(html.trim()) ? 'content' : state(html, r.status));
      if (st === 'content' || st === 'forbidden' || st.startsWith('http_')) break;
      if (st === 'captcha' || st === 'challenge') {
        // проверка антибота: нужен человек — выводим вкладку вперёд и ждём; в rest — перезапрос
        if (!told) { if (!broughtToFront) { await toFront(); broughtToFront = true; } console.error('Проверка антибота в окне Chrome: пройди её (разверни картинку). Жду до ' + Math.max(0, Math.round((deadline - Date.now()) / 1000)) + ' с.'); told = true; }
        if (Date.now() > deadline) break;
        // challenge-заглушка в ответе API: страница-контекст перезагружается по адресу запроса (в фоне)
        if (st === 'challenge' && !navigated) {
          navigated = true;
          try { await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30000 }); } catch (e) { /* перезагрузка после challenge — норма */ }
          for (let i = 0; i < Math.max(1, Math.round(waitSec * 2)); i++) {
            await sleep(500);
            let h = ''; try { h = await page.content(); } catch (e) { continue; }
            const s2 = state(h, status);
            if (s2 === 'captcha' || s2 === 'forbidden') { st = s2; html = h; break; }
            if (s2 === 'content') { html = h; st = 'content'; status = 200; finalUrl = page.url(); break; }
            if (Date.now() > deadline) { st = state(h, status); html = h; break; }
          }
          if (st === 'content') { try { await page.goto(WORKER_URL, { waitUntil: 'domcontentloaded', timeout: 30000 }); } catch (e) { /* фон */ } }
          break;
        }
        await sleep(1000);
        continue;
      }
      if (Date.now() > deadline) break;
      await sleep(400);
    }
  } catch (e) { console.error(String(e).split('\n')[0]); }
  const m = /<title>([^<]*)/i.exec(html);
  title = m ? m[1].trim() : '';
  bytes = html.length;
  if (st === 'content' && out) fs.writeFileSync(out, html);
  await browser.close().catch(() => {}); // только отключение: Chrome остаётся открытым
  emit({ ok: st === 'content', state: st, status, bytes, url: finalUrl, title, elapsed_ms: Date.now() - t0, worker_target_id: workerId }, st === 'content' ? 0 : 1);
})().catch(e => { console.error(String(e).split('\n')[0]); process.exit(1); });

// Общая CDP-логика e-disclosure-core: подключение, рабочая вкладка, запросы, команды окна.
// Используют scripts/browser.cjs (разовый вызов, запасной путь) и scripts/daemon.cjs
// (постоянное соединение: Chrome с chrome://inspect/#remote-debugging спрашивает
// подтверждение на КАЖДОЕ новое CDP-соединение, поэтому соединение держим одно).
//
// Антибот сайта требует прохождения проверки («разверните картинку») при каждом запуске
// браузера; cookies вне браузера не работают, запросы мимо сетевого стека страницы — 403.
// Все запросы — из одной «рабочей» вкладки; новых вкладок не открываем, фокус не забираем.
// Вкладка должна оставаться видимой (окно можно уменьшить, но не сворачивать): в скрытой
// вкладке JS-challenge зависает (нет rAF). Проверка — вкладка выводится вперёд, ждём человека.
const fs = require('fs');
const { chromium } = require('playwright');

const WORKER_URL = 'https://e-disclosure.ru/poisk-po-kompaniyam#ed-worker';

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

/** Одно CDP-соединение. ws — настоящий Chrome пользователя, port — запасное окно. */
async function connect({ ws, port, timeout = 45000 }) {
  const browser = ws
    ? await chromium.connectOverCDP(ws, { timeout })
    : await chromium.connectOverCDP('http://127.0.0.1:' + port, { timeout: 8000 });
  return { browser, realChrome: Boolean(ws) };
}

/** Найти (или создать) рабочую вкладку; вернуть cdp-сессию, page и targetId. */
async function prepareWorker({ browser, workerOpt = '', realChrome }) {
  const cdp = await browser.newBrowserCDPSession();
  const ctx = browser.contexts()[0] || (await browser.newContext());
  const targets = await cdp.send('Target.getTargets');
  const pages0 = targets.targetInfos.filter(t => t.type === 'page' && /^https:\/\/(www\.)?e-disclosure\.ru/.test(t.url));
  // Окно навыка: все e-disclosure вкладки наши — берём любую существующую, окон не плодим.
  // Chrome пользователя: только явный worker/#ed-worker (чужие вкладки не трогаем).
  const workerTarget = targets.targetInfos.find(t => t.type === 'page' && (workerOpt && t.targetId === workerOpt))
    || targets.targetInfos.find(t => t.type === 'page' && t.url.includes('#ed-worker'))
    || (!realChrome ? (pages0[0] || null) : (pages0.length === 1 ? pages0[0] : null));
  let workerId = workerTarget ? workerTarget.targetId : null;

  const findByUrl = () => ctx.pages().find(p => p.url().includes('#ed-worker')) || null;
  let page = findByUrl() || null;
  if (!page && workerId) {
    const info = targets.targetInfos.find(t => t.targetId === workerId);
    for (let i = 0; i < 20 && !page; i++) {
      await sleep(100);
      page = ctx.pages().find(p => p.url().includes('#ed-worker') || (info && p.url() === info.url)) || null;
    }
  }
  if (!page) {
    // ОДНА вкладка в существующем окне (не новое окно!): в окне навыка видима,
    // в Chrome пользователя — фоновая (доверенный профиль). Новое окно/вкладка = свежий challenge антибота.
    const created = realChrome
      ? await cdp.send('Target.createTarget', { url: WORKER_URL, background: true })
      : await cdp.send('Target.createTarget', { url: WORKER_URL, newWindow: false });
    workerId = created.targetId;
    console.error('Рабочая вкладка создана заново.');
    for (let i = 0; i < 50 && !page; i++) { await sleep(100); page = findByUrl() || ctx.pages().find(p => p.url() === WORKER_URL) || null; }
    if (!page) { const e = new Error('не удалось создать рабочую вкладку'); e.state = 'no-worker'; e.workerId = workerId; throw e; }
    for (let i = 0; i < 40; i++) { const h = await page.content().catch(() => ''); if (!isStub(h) && h.length > 1500) break; await sleep(250); }
  }
  return { cdp, page, workerId };
}

/** Вывод вкладки вперёд — единственное место, где трогаем фокус (только для проверки). */
function helpers(cdp, workerId) {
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
  return { toFront, minimize };
}

/**
 * Запрос изнутри рабочей вкладки. mode: page (навигация) | api (fetch JSON) | download (fetch файл).
 * Тело/файл пишутся в out; результат — метаданные (как stdout browser.cjs).
 */
async function runRequest({ page, workerId, toFront, url, form = {}, mode = 'page', waitSec = 120, out = null }) {
  const isApi = mode === 'api', isDownload = mode === 'download';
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

  const t0 = Date.now();
  const deadline = t0 + waitSec * 1000;
  let st = 'empty', html = '', status = null, finalUrl = url, bytes = 0, title = '', ct = '', told = false, broughtToFront = false, navigated = false;
  try {
    if (!isApi && !isDownload) {
      // HTML-страница: навигация ОДИН раз (fetch к HTML антибот встречает captcha).
      // Дальше ждём контент поллингом БЕЗ повторного goto: перезагрузка сбрасывает капчу,
      // которую решает человек, — отсюда был бесконечный refresh и повторные просьбы (04.12).
      status = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 }).then(r => r && r.status()).catch(() => null);
      for (;;) {
        try { html = await page.content(); } catch (e) { html = ''; }
        st = state(html, status);
        if (st !== 'challenge' && st !== 'captcha' && st !== 'empty') break;
        if (Date.now() > deadline) break;
        if (st === 'captcha' && !told) { await toFront(); broughtToFront = true; told = true; console.error('Проверка антибота в окне Chrome: пройди её (разверни картинку). Жду до ' + Math.max(0, Math.round((deadline - Date.now()) / 1000)) + ' с; страницу не перезагружаю.'); }
        if (st === 'challenge' && !told && Date.now() - t0 > 15000) { await toFront(); broughtToFront = true; told = true; console.error('JS-challenge не проходит в скрытой вкладке: окно выведено вперёд (не сворачивай его — можно уменьшить или убрать за другие окна).'); }
        await sleep(700);
      }
      finalUrl = page.url();
      if (st === 'content') status = status ?? 200;
    } else for (;;) {
      let r;
      try { r = await request(url, form, isDownload); } catch (e) { r = { status: 0, ct: '', url, text: '' }; }
      status = r.status; ct = r.ct; finalUrl = r.url || url;
      if (isDownload) {
        const buf = Buffer.from(r.b64 || '', 'base64');
        bytes = buf.length;
        st = r.status >= 400 ? 'http_' + r.status : (/json|text\/html/.test(r.ct) && buf.length < 20000 ? state(buf.toString('utf8'), r.status) === 'content' ? 'not_a_file' : state(buf.toString('utf8'), r.status) : (buf.length > 0 ? 'content' : 'empty'));
        if (st === 'content' && out) fs.writeFileSync(out, buf);
        return { ok: st === 'content', state: st, status, bytes, url: finalUrl, content_type: ct, elapsed_ms: Date.now() - t0, worker_target_id: workerId };
      }
      html = r.text || '';
      st = r.status >= 400 ? 'http_' + r.status : (/json/.test(r.ct) && /^[\[{]/.test(html.trim()) ? 'content' : state(html, r.status));
      if (st === 'content' || st === 'forbidden' || st.startsWith('http_')) break;
      if (st === 'captcha' || st === 'challenge') {
        if (!told) { if (!broughtToFront) { await toFront(); broughtToFront = true; } console.error('Проверка антибота в окне Chrome: пройди её (разверни картинку). Жду до ' + Math.max(0, Math.round((deadline - Date.now()) / 1000)) + ' с.'); told = true; }
        if (Date.now() > deadline) break;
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
  return { ok: st === 'content', state: st, status, bytes, url: finalUrl, title, elapsed_ms: Date.now() - t0, worker_target_id: workerId };
}

/** Команды окна: window-state | shrink. workerOpt — targetId рабочей вкладки. */
async function windowCommand({ browser, workerOpt = '', command }) {
  const cdp = await browser.newBrowserCDPSession();
  const targets = await cdp.send('Target.getTargets');
  const workerTarget = targets.targetInfos.find(t => t.type === 'page' && (workerOpt && t.targetId === workerOpt))
    || targets.targetInfos.find(t => t.type === 'page' && t.url.includes('#ed-worker'));
  if (!workerTarget) return { ok: false, state: 'no-worker', error: 'рабочая вкладка не найдена — окно закрыто или ещё не создано' };
  const { windowId, bounds } = await cdp.send('Browser.getWindowForTarget', { targetId: workerTarget.targetId });
  if (command === 'window-state') return { ok: true, windowState: bounds.windowState || 'normal', width: bounds.width, height: bounds.height };
  await cdp.send('Browser.setWindowBounds', { windowId, bounds: { windowState: 'normal', width: 900, height: 700 } });
  const after = await cdp.send('Browser.getWindowForTarget', { targetId: workerTarget.targetId });
  return { ok: true, windowState: after.bounds.windowState || 'normal', width: after.bounds.width, height: after.bounds.height, worker_target_id: workerTarget.targetId };
}

/** Закрыть рабочую вкладку (detach) без новых соединений. */
async function closeWorker({ browser, workerOpt = '' }) {
  const cdp = await browser.newBrowserCDPSession();
  const targets = await cdp.send('Target.getTargets');
  const t = targets.targetInfos.find(x => x.type === 'page' && ((workerOpt && x.targetId === workerOpt) || x.url.includes('#ed-worker')));
  if (!t) return { closed: false, absent: true };
  await cdp.send('Target.closeTarget', { targetId: t.targetId });
  return { closed: true, worker_target_id: t.targetId };
}

// Поиск по сообщениям всех эмитентов: UI-автоматизация страницы /poisk-po-soobshheniyam.
// Заполняет форму, кликает #sendButton, перехватывает AJAX /api/search/sevents (foundEventsList).
// Прямой POST формы даёт 400 E001 — рабочий путь именно клик (виджеты селекторов + сессия).
async function runSeventsSearch({ page, query = '', company = '', dateStart = '', dateFinish = '', size = 20, pageNum = 1, waitSec = 90 }) {
  const url = 'https://www.e-disclosure.ru/poisk-po-soobshheniyam';
  const deadline = Date.now() + waitSec * 1000;
  await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 }).catch(() => null);
  let st = 'empty';
  for (;;) {
    let html = ''; try { html = await page.content(); } catch (e) { html = ''; }
    st = state(html, 200);
    if (st !== 'challenge' && st !== 'captcha' && st !== 'empty') break;
    if (Date.now() > deadline) break;
    await sleep(700);
  }
  if (st !== 'content') return { ok: false, state: st };
  return await page.evaluate(async ({ query, company, dateStart, dateFinish, size, pageNum }) => {
    const $ = window.jQuery;
    if (!$) return { ok: false, state: 'no-jquery' };
    let respJson = null, respStatus = null;
    const orig = $.ajax;
    $.ajax = function (opts) {
      const p = orig.apply(this, arguments);
      if (String(opts.url).includes('/search/sevents')) {
        p.done(d => { respJson = d; respStatus = 200; }).fail(x => { respStatus = x.status; respJson = x.responseJSON || null; });
      }
      return p;
    };
    $('#textfieldEvent').val(query);
    $('#textfieldCompany').val(company);
    if (dateStart) $('input[name=dateStart]').val(dateStart);
    if (dateFinish) $('input[name=dateFinish]').val(dateFinish);
    $('#lastPageSize').val(String(size));
    $('#lastPageNumber').val(String(pageNum));
    $('#sendButton').click();
    const t0 = Date.now();
    while (respStatus === null && Date.now() - t0 < 30000) await new Promise(r => setTimeout(r, 300));
    $.ajax = orig;
    return { ok: respStatus === 200, status: respStatus, state: respStatus === 200 ? 'content' : 'http_' + respStatus, json: respJson };
  }, { query, company, dateStart, dateFinish, size, pageNum });
}

module.exports = { WORKER_URL, state, sleep, connect, prepareWorker, helpers, runRequest, runSeventsSearch, windowCommand, closeWorker };
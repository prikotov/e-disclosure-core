// Чтение e-disclosure.ru через Chrome, открытый session.php --login (CDP, remote-debugging-port).
//
// Антибот сайта требует прохождения проверки («разверните картинку») при каждом запуске
// браузера; cookies сессии вне браузера не работают (curl получает challenge), а запросы
// мимо сетевого стека страницы (Playwright request, Node fetch) получают 403. Поэтому все
// запросы навык делает внутри открытого окна: вкладка открывается, страница или API
// читается, вкладка закрывается. Если появляется проверка — скрипт ждёт, пока человек
// пройдёт её (--wait, секунды), и продолжает.
//
//   node browser.cjs --port 9335 --url <url> --out <file> [--form k=v ...] [--wait 120]
//   node browser.cjs --port 9335 --url <api-url> --out <file> --api [--form k=v ...]
//   node browser.cjs --port 9335 --url <file-url> --out <file> --download
//
// stdout: JSON {ok, state, status, bytes, url, title, elapsed_ms}; прогресс — в stderr.
// state: content | challenge | captcha | forbidden | empty | short | http_N | no-browser.
const fs = require('fs');
const { chromium } = require('playwright');

const argv = process.argv.slice(2);
const opt = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 && argv[i + 1] !== undefined && !argv[i + 1].startsWith('--') ? argv[i + 1] : d; };
const port = opt('port', '9335');
const url = opt('url');
const out = opt('out');
const waitSec = Number(opt('wait', 120));
const isApi = argv.includes('--api');
const isDownload = argv.includes('--download');
const CONTEXT_PAGE = 'https://e-disclosure.ru/poisk-po-kompaniyam';
const form = {};
for (let i = 0; i < argv.length - 1; i++) if (argv[i] === '--form') { const kv = argv[i + 1]; const j = kv.indexOf('='); if (j > 0) form[kv.slice(0, j)] = kv.slice(j + 1); }
if (!url) { console.error('нужен --url'); process.exit(2); }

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

/** Ждать, пока страница станет содержанием или проверкой закончится ожидание. */
async function settle(page, deadline, status) {
  let st = 'empty', html = '', told = false;
  for (;;) {
    try { html = await page.content(); } catch (e) { html = ''; }
    st = state(html, status);
    if (st === 'content' || st === 'forbidden' || st.startsWith('http_')) break;
    if (st === 'captcha' || st === 'challenge') {
      if (!told) { console.error('Проверка антибота в окне Chrome: пройди её (разверни картинку). Жду до ' + Math.round((deadline - Date.now()) / 1000) + ' с.'); told = true; }
      if (Date.now() > deadline) break;
      await page.bringToFront().catch(() => {});
      await sleep(1000);
      continue;
    }
    if (Date.now() > deadline) break;
    await sleep(400);
  }
  return { st, html };
}

(async () => {
  let browser;
  try {
    browser = await chromium.connectOverCDP('http://127.0.0.1:' + port, { timeout: 8000 });
  } catch (e) {
    console.log(JSON.stringify({ ok: false, state: 'no-browser', error: 'Chrome с портом ' + port + ' не отвечает' }));
    process.exit(1);
  }
  const ctx = browser.contexts()[0] || (await browser.newContext());
  const page = await ctx.newPage();
  const t0 = Date.now();
  const deadline = t0 + waitSec * 1000;
  let st = 'empty', html = '', status = null, bytes = 0, title = '';
  try {
    if (isDownload || isApi) {
      // контекстная страница того же origin: запрос пойдёт через сетевой стек браузера
      status = await page.goto(CONTEXT_PAGE, { waitUntil: 'domcontentloaded', timeout: 45000 }).then(r => r && r.status()).catch(() => null);
      const s = await settle(page, deadline, status);
      if (s.st === 'content') {
        const r = await page.evaluate(async ({ url, form, download, method }) => {
          const resp = await fetch(url, { method, body: Object.keys(form).length ? new URLSearchParams(form) : undefined, headers: { Accept: download ? '*/*' : 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'include' });
          const ct = resp.headers.get('content-type') || '';
          if (download) {
            const buf = new Uint8Array(await resp.arrayBuffer());
            let bin = ''; for (let i = 0; i < buf.length; i += 0x8000) bin += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000));
            return { status: resp.status, ct, b64: btoa(bin), len: buf.length };
          }
          return { status: resp.status, ct, text: await resp.text() };
        }, { url, form, download: isDownload, method: Object.keys(form).length ? 'POST' : 'GET' });
        status = r.status;
        if (isDownload) {
          const buf = Buffer.from(r.b64 || '', 'base64');
          bytes = buf.length;
          st = r.ct.includes('json') || r.ct.includes('text/html') ? 'http_' + r.status : (buf.length > 0 ? 'content' : 'empty');
          if (st === 'content' && out) fs.writeFileSync(out, buf);
          console.log(JSON.stringify({ ok: st === 'content', state: st, status, bytes, url, content_type: r.ct, elapsed_ms: Date.now() - t0 }));
          process.exit(st === 'content' ? 0 : 1);
        }
        html = r.text || '';
        st = r.status >= 400 ? 'http_' + r.status : (/json/.test(r.ct) && /^[\[{]/.test(html.trim()) ? 'content' : state(html, r.status));
        if (st === 'content' && out) fs.writeFileSync(out, html);
        console.log(JSON.stringify({ ok: st === 'content', state: st, status, bytes: html.length, url, content_type: r.ct, elapsed_ms: Date.now() - t0 }));
        process.exit(st === 'content' ? 0 : 1);
      }
      st = s.st; html = s.html;
    } else {
      try {
        if (Object.keys(form).length) status = await page.post(url, { form, waitUntil: 'domcontentloaded', timeout: 45000 }).then(r => r && r.status()).catch(() => null);
        else status = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 }).then(r => r && r.status()).catch(() => null);
      } catch (e) { /* навигация после challenge — норма */ }
      const s = await settle(page, deadline, status);
      st = s.st; html = s.html;
    }
  } catch (e) { console.error(String(e).split('\n')[0]); }
  const m = /<title>([^<]*)/i.exec(html);
  title = m ? m[1].trim() : '';
  bytes = html.length;
  if (st === 'content' && out) fs.writeFileSync(out, html);
  await page.close().catch(() => {});
  await browser.close().catch(() => {}); // только отключение: Chrome остаётся открытым
  console.log(JSON.stringify({ ok: st === 'content', state: st, status, bytes, url: page.url(), title, elapsed_ms: Date.now() - t0 }));
  process.exit(st === 'content' ? 0 : 1);
})().catch(e => { console.error(String(e).split('\n')[0]); process.exit(1); });

// Логин-сессия e-disclosure.ru: реальный Chrome в окне на рабочем столе пользователя.
// Антибот сайта распознаёт headless/автоматизированные браузеры и показывает captcha;
// человек проходит проверку один раз — cookies сохраняются и переиспользуются curl'ом.
//
//   node login.cjs --url https://e-disclosure.ru/ --out /tmp/cookies.json --profile <dir> --timeout 300
//
// stdout: JSON {ok, state, bytes, user_agent, cookies:[{name,value,domain,expires}]}; прогресс — в stderr.
const fs = require('fs');
const { chromium } = require('playwright');

const argv = process.argv.slice(2);
const opt = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 && argv[i + 1] !== undefined ? argv[i + 1] : d; };
const url = opt('url', 'https://e-disclosure.ru/');
const out = opt('out');
const profile = opt('profile');
const timeoutSec = Number(opt('timeout', 300));
const domain = opt('domain', 'e-disclosure.ru');
if (!out || !profile) { console.error('нужны --out и --profile'); process.exit(2); }

const isStub = (h) => /id_spinner|\/exhkqyad/.test(h);
const isCaptcha = (h) => /sp_rotated_captcha|Разверните картинку|id_captcha_frame_div/.test(h);
const state = (h) => (h.length < 500 ? 'empty' : isStub(h) ? 'challenge' : isCaptcha(h) ? 'captcha' : (h.length > 5000 && /<title>|<body/i.test(h)) ? 'content' : 'short');

(async () => {
  const t0 = Date.now();
  const ctx = await chromium.launchPersistentContext(profile, {
    channel: 'chrome', headless: false, viewport: null, locale: 'ru-RU',
    ignoreDefaultArgs: ['--enable-automation'],
    args: ['--no-first-run', '--no-default-browser-check', '--disable-dev-shm-usage', '--window-size=1400,950', `--window-position=${200 + Math.round(Math.random() * 200)},${100 + Math.round(Math.random() * 100)}`],
  });
  const page = ctx.pages()[0] || (await ctx.newPage());
  let last = 'unknown';
  try {
    await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 });
  } catch (e) { /* навигация после challenge — норма */ }
  const deadline = Date.now() + timeoutSec * 1000;
  let told = false;
  while (Date.now() < deadline) {
    let h = '';
    try { h = await page.content(); } catch (e) { await new Promise(r => setTimeout(r, 500)); continue; }
    last = state(h);
    if (last === 'content') break;
    if ((last === 'captcha' || last === 'challenge') && !told) {
      console.error('Окно Chrome открыто: пройди проверку («разверните картинку») в окне — скрипт ждёт до ' + timeoutSec + ' с');
      told = true;
    }
    await new Promise(r => setTimeout(r, 700));
  }
  const html = last === 'content' ? await page.content() : '';
  const ua = await page.evaluate(() => navigator.userAgent).catch(() => '');
  const title = (/<title>([^<]*)/i.exec(html) || [])[1] || '';
  const cookies = (await ctx.cookies().catch(() => [])).filter(c => c.domain.endsWith(domain)).map(c => ({ name: c.name, value: c.value, domain: c.domain, expires: c.expires }));
  fs.writeFileSync(out, JSON.stringify({ ok: last === 'content', state: last, bytes: html.length, title, user_agent: ua, cookies, elapsed_ms: Date.now() - t0 }, null, 1));
  console.log(JSON.stringify({ ok: last === 'content', state: last, bytes: html.length, cookies: cookies.map(c => c.name) }));
  await ctx.close();
  process.exit(last === 'content' ? 0 : 1);
})().catch(e => { console.error(String(e).split('\n')[0]); process.exit(1); });

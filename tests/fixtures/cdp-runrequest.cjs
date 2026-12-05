// Регрессия (05.12.2026): ожидание капчи не перезагружает страницу.
// Мок-страница отдаёт captcha первые 4 опроса, затем контент. runRequest в режиме
// page должен navigate (goto) РОВНО ОДИН раз и вывести вкладку вперёд один раз,
// дождаться content поллингом без повторного goto (старый код перезагружал капчу
// каждую итерацию — человек не мог её решить, навык просил снова и снова).
const fs = require('fs');
const path = require('path');
const lib = require(path.join(__dirname, '../../scripts/cdp-lib.cjs'));
const captcha = fs.readFileSync(path.join(__dirname, 'captcha.html'), 'utf8');
const content = fs.readFileSync(path.join(__dirname, 'event-1.html'), 'utf8');
const URL = 'https://e-disclosure.ru/portal/event.aspx?EventId=-test-B-B';
let gotoCount = 0, contentCalls = 0, toFrontCount = 0;
const page = {
  async goto() { gotoCount++; return { status: () => 200 }; },
  async content() { contentCalls++; return contentCalls <= 4 ? captcha : content; },
  url() { return URL; },
};
const toFront = async () => { toFrontCount++; };
(async () => {
  const r = await lib.runRequest({ page, workerId: 'W', toFront, url: URL, mode: 'page', waitSec: 15 });
  console.log(JSON.stringify({ gotoCount, toFrontCount, contentCalls, state: r.state, ok: r.ok }));
})().catch(e => { console.log(JSON.stringify({ error: String(e && e.message || e) })); process.exit(1); });

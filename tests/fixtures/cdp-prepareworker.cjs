// Регрессия (05.12.2026): prepareWorker не плодит окна/вкладки.
// Случай 1 (окно навыка, realChrome=false): есть существующая e-disclosure вкладка →
//   переиспользуем её, Target.createTarget НЕ вызывается (новое окно = свежий challenge антибота).
// Случай 2: вкладок нет → создаём ОДНУ вкладку в существующем окне (newWindow:false), не новое окно.
const path = require('path');
const lib = require(path.join(__dirname, '../../scripts/cdp-lib.cjs'));

function mockBrowser(initial) {
  const pages = [...initial];
  const createCalls = [];
  const cdp = {
    async send(method, params) {
      if (method === 'Target.getTargets') return { targetInfos: pages.map(p => ({ type: 'page', targetId: p.id, url: p.url })) };
      if (method === 'Target.createTarget') { createCalls.push(params); pages.push({ id: 'NEW', url: params.url }); return { targetId: 'NEW' }; }
      return {};
    },
  };
  const ctx = { pages: () => pages.map(p => ({ url: () => p.url, content: async () => '<html><body>' + 'x'.repeat(2000) + '</body></html>' })) };
  const browser = { newBrowserCDPSession: async () => cdp, contexts: () => [ctx] };
  return { browser, createCalls };
}

(async () => {
  const m1 = mockBrowser([{ id: 'A', url: 'https://e-disclosure.ru/' }]);
  const r1 = await lib.prepareWorker({ browser: m1.browser, workerOpt: '', realChrome: false });
  const m2 = mockBrowser([]);
  const r2 = await lib.prepareWorker({ browser: m2.browser, workerOpt: '', realChrome: false });
  console.log(JSON.stringify({
    case1_workerId: r1.workerId, case1_createCalls: m1.createCalls.length,
    case2_workerId: r2.workerId, case2_createCalls: m2.createCalls.length,
    case2_newWindow: m2.createCalls[0] ? m2.createCalls[0].newWindow : null,
  }));
})().catch(e => { console.log(JSON.stringify({ error: String(e && e.message || e) })); process.exit(1); });

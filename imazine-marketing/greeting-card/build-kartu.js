// Render kartu-dua-sisi.html to a 2-page A6 PDF (front, back) plus PNG previews, with Playwright from imazine-handover.
// Usage: node build-kartu.js        (PNG_DIR=… to choose where previews go)
// Six Caps is loaded from Google Fonts, so rendering needs a connection.
const path = require('path');
const { chromium } = require(path.join(__dirname, '../../imazine-handover/node_modules/playwright'));

(async () => {
  const src = path.join(__dirname, 'kartu-dua-sisi.html');
  const out = path.join(__dirname, 'Imazine-kartu-dua-sisi-A6.pdf');
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1000, height: 700 }, deviceScaleFactor: 2 });
  await page.goto('file://' + src, { waitUntil: 'networkidle' });
  await page.evaluate(() => document.fonts.ready);
  const six = await page.evaluate(() => document.fonts.check('40px "Six Caps"'));
  if (!six) { console.error('Six Caps did not load; check the connection.'); process.exit(1); }
  const dir = process.env.PNG_DIR || __dirname;
  const cards = await page.$$('.k');
  const names = ['kartu-depan.png', 'kartu-belakang.png'];
  for (let i = 0; i < cards.length; i++) await cards[i].screenshot({ path: path.join(dir, names[i]) });
  await page.pdf({ path: out, width: '105mm', height: '148mm', printBackground: true, preferCSSPageSize: true });
  await browser.close();
  console.log('PDF:', out);
})();

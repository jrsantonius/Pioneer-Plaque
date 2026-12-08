// Render the Imazine greeting card deck to PDF (and PNG previews) with Playwright from imazine-handover.
// Usage: node build-pdf.js [--png]       (PNG_DIR=… to choose where previews go)
// Six Caps is loaded from Google Fonts, so rendering needs a connection.
const path = require('path');
const { chromium } = require(path.join(__dirname, '../../imazine-handover/node_modules/playwright'));

(async () => {
  const src = path.join(__dirname, 'deck-greeting-card.html');
  const out = path.join(__dirname, 'Imazine-greeting-card-deck.pdf');
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1210, height: 680 }, deviceScaleFactor: 2 });
  await page.goto('file://' + src, { waitUntil: 'networkidle' });
  await page.evaluate(() => document.fonts.ready);
  const six = await page.evaluate(() => document.fonts.check('40px "Six Caps"'));
  if (!six) { console.error('Six Caps did not load; check the connection.'); process.exit(1); }
  await page.pdf({ path: out, width: '320mm', height: '180mm', printBackground: true, preferCSSPageSize: true });
  if (process.argv.includes('--png')) {
    const dir = process.env.PNG_DIR || __dirname;
    const slides = await page.$$('.s');
    for (let i = 0; i < slides.length; i++) await slides[i].screenshot({ path: path.join(dir, 's' + String(i + 1).padStart(2, '0') + '.png') });
  }
  await browser.close();
  console.log('PDF:', out);
})();

// Render story-share-your-imazine.html to one 1080x1920 PNG per slide (plus the highlight cover), with Playwright from imazine-handover.
// Usage: node build-story.js           draft: undecided values keep a red dashed box
//        FINAL=1 node build-story.js   final: boxes removed, ready to post
// OUT_DIR=… picks the output folder (default: ./png). Six Caps comes from Google Fonts, so rendering needs a connection.
const fs = require('fs');
const path = require('path');
const { chromium } = require(path.join(__dirname, '../../imazine-handover/node_modules/playwright'));

(async () => {
  const out = process.env.OUT_DIR || path.join(__dirname, 'png');
  fs.mkdirSync(out, { recursive: true });
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1200, height: 2100 }, deviceScaleFactor: 1 });
  await page.goto('file://' + path.join(__dirname, 'story-share-your-imazine.html'), { waitUntil: 'networkidle' });
  await page.evaluate(() => document.fonts.ready);
  if (!(await page.evaluate(() => document.fonts.check('40px "Six Caps"')))) { console.error('Six Caps did not load; check the connection.'); process.exit(1); }
  if (process.env.FINAL) await page.evaluate(() => document.body.classList.add('final'));
  for (const s of await page.$$('.s')) {
    const name = await s.getAttribute('data-name');
    await s.screenshot({ path: path.join(out, `imazine-story-${name}.png`) });
    console.log(name);
  }
  // All slides in one PDF, one 1080x1920 page each (same order as the PNGs).
  const pdf = path.join(__dirname, process.env.FINAL ? 'Imazine-story-ShareYourImazine.pdf' : 'Imazine-story-ShareYourImazine-DRAF.pdf');
  await page.pdf({ path: pdf, width: '1080px', height: '1920px', printBackground: true, preferCSSPageSize: true });
  console.log('PDF:', pdf);
  // Flag any slide whose content spills past its frame.
  const over = await page.$$eval('.s', els => els.filter(e => e.scrollHeight > e.clientHeight).map(e => e.dataset.name));
  if (over.length) console.warn('Overflow:', over.join(', '));
  await browser.close();
})();

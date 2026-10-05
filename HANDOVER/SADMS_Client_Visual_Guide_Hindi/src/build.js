// Build: SADMS_Client_Visual_Guide_Hindi.pdf
//   node src/build.js            (needs: playwright + mermaid@11; set PW_PATH / MERMAID_JS if not resolvable)
// Steps: assemble sections → render Mermaid + swimlane diagrams to SVG with the embedded Hindi font →
// save every SVG into diagrams/svg → layout checks (overflow, tiny labels, raw Mermaid) → print once to
// find heading pages → fill the table of contents → print the final PDF.
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { chromium } = require(process.env.PW_PATH || 'playwright');

const ROOT = path.resolve(__dirname, '..');
const SRC = path.join(ROOT, 'src');
const DIAG = path.join(ROOT, 'diagrams');
const OUT = path.join(ROOT, 'output', 'SADMS_Client_Visual_Guide_Hindi.pdf');
const TMP = process.env.BUILD_TMP || path.join(require('os').tmpdir(), 'sadms_vguide_build');
const MERMAID_JS = process.env.MERMAID_JS || require.resolve('mermaid/dist/mermaid.min.js');
fs.mkdirSync(TMP, { recursive: true });

const sections = fs.readdirSync(path.join(SRC, 'sections')).filter((f) => f.endsWith('.html')).sort();
const body = sections.map((f) => fs.readFileSync(path.join(SRC, 'sections', f), 'utf8')).join('\n');
const html = `<!doctype html><html lang="hi"><head><meta charset="utf-8"><title>SADMS — Application Flow &amp; Module Guide</title>
<base href="file://${SRC}/"><link rel="stylesheet" href="style.css"></head><body>${body}</body></html>`;
const htmlPath = path.join(SRC, '_assembled.html');
fs.writeFileSync(htmlPath, html);

const mmd = {};
for (const f of fs.readdirSync(DIAG)) if (f.endsWith('.mmd')) mmd[f.replace(/\.mmd$/, '')] = fs.readFileSync(path.join(DIAG, f), 'utf8');
const swim = {};
for (const f of fs.readdirSync(DIAG)) if (/^18_swimlane.*\.json$/.test(f)) swim[f.replace(/\.json$/, '')] = JSON.parse(fs.readFileSync(path.join(DIAG, f), 'utf8'));

const FOOTER = '<div style="width:100%;font-size:7.5px;font-family:Arial,sans-serif;color:#667;padding:0 14mm;display:flex;justify-content:space-between">'
  + '<span>SADMS &#8212; Application Flow &amp; Module Guide &#183; Prepared by Turning Point Infotech Pvt. Ltd. &#183; Inspection date 05 Oct 2026</span>'
  + '<span>Page <span class="pageNumber"></span> / <span class="totalPages"></span></span></div>';
const pdfOpts = (p) => ({ path: p, format: 'A4', preferCSSPageSize: true, printBackground: true, outline: true, tagged: true,
  displayHeaderFooter: true, headerTemplate: '<div></div>', footerTemplate: FOOTER,
  margin: { top: '13mm', bottom: '15mm', left: '14mm', right: '14mm' } });

function pagesOf(pdf) {
  const txt = execFileSync('pdftotext', ['-enc', 'UTF-8', pdf, '-'], { maxBuffer: 64 << 20 }).toString('utf8');
  return txt.split('\f');
}

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 688, height: 1000 } });
  page.on('console', (m) => { if (m.type() === 'error') console.log('[page error]', m.text()); });
  await page.goto('file://' + htmlPath, { waitUntil: 'load' });
  await page.emulateMedia({ media: 'print' });
  await page.addScriptTag({ path: MERMAID_JS });
  await page.addScriptTag({ path: path.join(SRC, 'swimlane.js') });
  await page.evaluate(async () => {
    for (const w of ['400', '500', '700']) await document.fonts.load(`${w} 16px DocHindi`, 'कखग अआ');
    await document.fonts.ready;
  });

  // 1. diagrams
  const missing = await page.evaluate(async ({ mmd, swim }) => {
    mermaid.initialize({ startOnLoad: false, securityLevel: 'loose', theme: 'base',
      flowchart: { htmlLabels: true, curve: 'basis', nodeSpacing: 34, rankSpacing: 44, padding: 10, wrappingWidth: 260 },
      themeVariables: { fontFamily: 'DocHindi, Arial, sans-serif', fontSize: '15px', primaryColor: '#eef3fb', primaryBorderColor: '#1f4e8c',
        primaryTextColor: '#1c2330', nodeTextColor: '#1c2330', textColor: '#1c2330', titleColor: '#1c2330', lineColor: '#4a5568', secondaryColor: '#f3f5f8', tertiaryColor: '#ffffff',
        edgeLabelBackground: '#ffffff', clusterBkg: '#f7f9fc', clusterBorder: '#8d9ab0' } });
    const miss = [];
    let n = 0;
    for (const fig of document.querySelectorAll('figure[data-mmd]')) {
      const key = fig.dataset.mmd;
      if (!mmd[key]) { miss.push(key); continue; }
      const { svg } = await mermaid.render('mmd' + (n++) + '_' + key.replace(/\W/g, ''), mmd[key]);
      fig.insertAdjacentHTML('afterbegin', svg);
    }
    for (const fig of document.querySelectorAll('figure[data-swim]')) {
      const key = fig.dataset.swim;
      if (!swim[key]) { miss.push(key); continue; }
      fig.prepend(window.renderSwimlane(swim[key], 1000));
    }
    return miss;
  }, { mmd, swim });
  if (missing.length) throw new Error('Missing diagram sources: ' + missing.join(', '));

  // save SVGs (font-family stays DocHindi; open them in a browser with Noto Sans Devanagari installed, or edit the .mmd/.json)
  const svgs = await page.evaluate(() => [...document.querySelectorAll('figure[data-mmd], figure[data-swim]')].map((f) => ({
    key: f.dataset.mmd || f.dataset.swim, svg: f.querySelector('svg').outerHTML })));
  fs.mkdirSync(path.join(DIAG, 'svg'), { recursive: true });
  for (const s of svgs) {
    const fontCss = `<style>@font-face{font-family:'DocHindi';src:local('Noto Sans Devanagari'),url('../../src/fonts/NotoSansDevanagari-Regular.ttf');font-weight:400}@font-face{font-family:'DocHindi';src:url('../../src/fonts/NotoSansDevanagari-Bold.ttf');font-weight:700}</style>`;
    let out = s.svg.includes('xmlns=') ? s.svg : s.svg.replace('<svg', '<svg xmlns="http://www.w3.org/2000/svg"');
    out = out.replace(/(<svg[^>]*>)/, `$1${fontCss}`);
    fs.writeFileSync(path.join(DIAG, 'svg', s.key + '.svg'), '<?xml version="1.0" encoding="UTF-8"?>\n' + out);
  }

  // 2. layout checks (in print layout at A4 content width)
  const report = await page.evaluate(() => {
    const issues = [];
    const PX_PER_PT = 96 / 72;
    for (const fig of document.querySelectorAll('figure[data-mmd], figure[data-swim]')) {
      const svg = fig.querySelector('svg');
      const vb = svg.viewBox.baseVal;
      const r = svg.getBoundingClientRect();
      const scale = Math.min(r.width / vb.width, r.height / vb.height);
      const base = fig.dataset.swim ? 12 : 15; // smallest label px used in source
      const pt = (base * scale) / PX_PER_PT;
      fig.dataset.minpt = pt.toFixed(1) + `(${Math.round(vb.width)}x${Math.round(vb.height)})`;
      if (pt < 8) issues.push(`tiny labels in ${fig.dataset.mmd || fig.dataset.swim}: ~${pt.toFixed(1)}pt (scale ${scale.toFixed(2)})`);
      if (r.width > fig.parentElement.getBoundingClientRect().width + 1) issues.push('diagram wider than page: ' + (fig.dataset.mmd || fig.dataset.swim));
    }
    for (const el of document.querySelectorAll('table, .card, .scn, .box, .strip, .cols2, .cols3')) {
      if (el.scrollWidth > el.clientWidth + 2) issues.push('horizontal overflow: ' + el.className + ' ' + (el.id || el.textContent.slice(0, 40)));
    }
    if (/flowchart (LR|TD)|-->|classDef/.test(document.body.innerText)) issues.push('raw Mermaid text visible');
    const ids = new Set([...document.querySelectorAll('[id]')].map((e) => e.id));
    for (const a of document.querySelectorAll('a[href^="#"]')) if (!ids.has(a.getAttribute('href').slice(1))) issues.push('broken link ' + a.getAttribute('href'));
    const sizes = [...document.querySelectorAll('figure')].map((f) => `${f.dataset.mmd || f.dataset.swim}:${f.dataset.minpt}pt`);
    return { issues, sizes };
  });
  console.log('diagram minimum label size:', report.sizes.join('  '));
  if (report.issues.length) console.log('LAYOUT ISSUES:\n  ' + report.issues.join('\n  '));

  // 3. TOC pass: build the list from h1/h2, add a marker per heading → find its page
  await page.evaluate(() => {
    const ol = document.querySelector('nav.toc ol');
    if (!ol || ol.children.length) return;
    for (const h of document.querySelectorAll('h1[id], h2[id]')) {
      if (h.id === 'toc') continue;
      const li = document.createElement('li');
      li.className = h.tagName === 'H1' ? 'l1' : 'l2';
      const label = h.textContent.replace(/\s+/g, ' ').trim();
      li.innerHTML = `<a href="#${h.id}"><span class="t"></span><span class="dots"></span><span class="pg">0</span></a>`;
      li.querySelector('.t').textContent = label;
      ol.appendChild(li);
    }
  });
  const n = await page.evaluate(() => {
    const hs = [...document.querySelectorAll('h1[id], h2[id]')].filter((h) => document.querySelector(`nav.toc a[href="#${h.id}"]`));
    hs.forEach((h, i) => h.insertAdjacentHTML('beforeend', `<span class="zq">ZQ${String(i).padStart(3, '0')}Q</span>`));
    return hs.length;
  });
  const pass1 = path.join(TMP, 'pass1.pdf');
  await page.pdf(pdfOpts(pass1));
  const pages = pagesOf(pass1);
  const map = {};
  pages.forEach((t, i) => { for (const m of t.matchAll(/ZQ(\d{3})Q/g)) if (!(m[1] in map)) map[m[1]] = i + 1; });
  await page.evaluate((map) => {
    const hs = [...document.querySelectorAll('h1[id], h2[id]')].filter((h) => h.querySelector('.zq'));
    hs.forEach((h, i) => {
      const p = map[String(i).padStart(3, '0')];
      const a = document.querySelector(`nav.toc a[href="#${h.id}"] .pg`);
      if (a) a.textContent = p || '?';
      h.querySelector('.zq').remove();
    });
  }, map);
  console.log(`TOC: ${Object.keys(map).length}/${n} headings located`);
  await page.pdf(pdfOpts(OUT));
  const finalPages = pagesOf(OUT).length - 1;
  console.log(`PDF written: ${OUT} (${finalPages} pages; pass1 ${pages.length - 1})`);
  await browser.close();
  fs.unlinkSync(htmlPath);
})().catch((e) => { console.error(e); process.exit(1); });

// Swimlane generator: turns diagrams/18_swimlane_*.json into an SVG (runs inside the browser during the build,
// so card heights are measured with the real Hindi font). Edit the JSON, not the generated SVG.
window.renderSwimlane = function renderSwimlane(data, width) {
  const NS = 'http://www.w3.org/2000/svg';
  const laneW = 116, headH = 34, pad = 10, gap = 9, cardInset = 13;
  const cols = data.columns.length;
  const colW = (width - laneW) / cols;
  const cardW = colW - 2 * cardInset;
  const KIND = {
    manual: { fill: '#eef3fb', stroke: '#1f4e8c', dash: '' },
    auto: { fill: '#f6f7f9', stroke: '#5b6474', dash: '5 3' },
    branch: { fill: '#fff5e0', stroke: '#b7791f', dash: '' },
    ok: { fill: '#e9f6ef', stroke: '#1d6b3a', dash: '' },
    limit: { fill: '#fdecec', stroke: '#a3262a', dash: '' },
  };
  // measure
  const probe = document.createElement('div');
  probe.style.cssText = 'position:absolute;left:-9999px;top:0;font-family:DocHindi,Arial,sans-serif;font-size:12.5px;line-height:1.38;padding:5px 7px;box-sizing:border-box;width:' + cardW + 'px';
  document.body.appendChild(probe);
  const cards = data.cards.map((c) => {
    probe.innerHTML = c.text;
    return Object.assign({}, c, { h: Math.ceil(probe.getBoundingClientRect().height) + 2 });
  });
  probe.remove();
  const laneIdx = Object.fromEntries(data.lanes.map((l, i) => [l.id, i]));
  // lane heights
  const laneH = data.lanes.map((l) => {
    let max = 0;
    for (let c = 0; c < cols; c++) {
      const stack = cards.filter((k) => k.lane === l.id && k.col === c);
      const h = stack.reduce((s, k) => s + k.h, 0) + Math.max(0, stack.length - 1) * gap;
      max = Math.max(max, h);
    }
    return Math.max(70, max + 2 * pad + 6);
  });
  const laneY = [];
  let y = headH;
  laneH.forEach((h) => { laneY.push(y); y += h; });
  const H = y;
  // positions: vertically centre each cell stack in its lane
  const pos = {};
  data.lanes.forEach((l, li) => {
    for (let c = 0; c < cols; c++) {
      const stack = cards.filter((k) => k.lane === l.id && k.col === c);
      const h = stack.reduce((s, k) => s + k.h, 0) + Math.max(0, stack.length - 1) * gap;
      let cy = laneY[li] + (laneH[li] - h) / 2;
      stack.forEach((k) => {
        pos[k.id] = { x: laneW + c * colW + cardInset, y: cy, w: cardW, h: k.h, k };
        cy += k.h + gap;
      });
    }
  });
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('xmlns', NS);
  svg.setAttribute('viewBox', `0 0 ${width} ${H + 2}`);
  svg.setAttribute('width', width);
  svg.setAttribute('height', H + 2);
  svg.setAttribute('font-family', 'DocHindi, Arial, sans-serif');
  const el = (tag, attrs, parent = svg) => { const e = document.createElementNS(NS, tag); for (const k in attrs) e.setAttribute(k, attrs[k]); parent.appendChild(e); return e; };
  const defs = el('defs', {});
  const mk = el('marker', { id: 'swarr-' + data.id, viewBox: '0 0 10 10', refX: 9, refY: 5, markerWidth: 7, markerHeight: 7, orient: 'auto-start-reverse' }, defs);
  el('path', { d: 'M0,0 L10,5 L0,10 z', fill: '#3d4656' }, mk);
  const fo = (x, yy, w, h, html, style) => {
    const f = el('foreignObject', { x, y: yy, width: w, height: h });
    const d = document.createElement('div');
    d.setAttribute('xmlns', 'http://www.w3.org/1999/xhtml');
    d.style.cssText = style;
    d.innerHTML = html;
    f.appendChild(d);
    return f;
  };
  // header
  el('rect', { x: 0, y: 0, width, height: headH, fill: '#24406b' });
  fo(0, 0, laneW, headH, 'भूमिका ↓ / चरण →', 'color:#fff;font:700 11.5px DocHindi,Arial;display:flex;align-items:center;justify-content:center;height:' + headH + 'px');
  data.columns.forEach((t, c) => {
    fo(laneW + c * colW, 0, colW, headH, t, 'color:#fff;font:700 12.5px DocHindi,Arial;display:flex;align-items:center;justify-content:center;text-align:center;height:' + headH + 'px');
    if (c > 0) el('line', { x1: laneW + c * colW, y1: headH, x2: laneW + c * colW, y2: H, stroke: '#c9cfd9', 'stroke-dasharray': '3 3' });
  });
  // lanes
  data.lanes.forEach((l, i) => {
    el('rect', { x: 0, y: laneY[i], width, height: laneH[i], fill: i % 2 ? '#ffffff' : '#f7f9fc', stroke: '#c9cfd9' });
    el('rect', { x: 0, y: laneY[i], width: laneW, height: laneH[i], fill: '#e4eaf3', stroke: '#c9cfd9' });
    fo(4, laneY[i], laneW - 8, laneH[i], l.label, 'font:700 12.5px DocHindi,Arial;color:#243a5e;display:flex;align-items:center;justify-content:center;text-align:center;line-height:1.35;height:' + laneH[i] + 'px');
  });
  el('rect', { x: 0.5, y: 0.5, width: width - 1, height: H, fill: 'none', stroke: '#8d9ab0' });
  // edges (drawn before cards so cards sit on top)
  const g = el('g', {});
  const lbls = [];
  (data.edges || []).forEach((e) => {
    const a = pos[e.from], b = pos[e.to];
    if (!a || !b) throw new Error('swimlane edge refers to unknown card ' + e.from + '→' + e.to);
    let d, lx, ly;
    if (e.route === 'side') {
      const xr = Math.max(a.x + a.w, b.x + b.w) + 7;
      const ay = a.y + a.h / 2, by = b.y + b.h / 2;
      d = `M${a.x + a.w},${ay} H${xr} V${by} H${b.x + b.w}`; lx = xr + 44; ly = (ay + by) / 2;
    } else if (a.k.col === b.k.col) {
      const x = a.x + a.w / 2;
      if (b.y > a.y) { d = `M${x},${a.y + a.h} V${b.y}`; ly = (a.y + a.h + b.y) / 2; }
      else { d = `M${x},${a.y} V${b.y + b.h}`; ly = (a.y + b.y + b.h) / 2; }
      lx = x;
    } else {
      const ay = a.y + Math.min(a.h / 2, 18), by = b.y + Math.min(b.h / 2, 18);
      const mx = b.x - cardInset + 2;
      d = `M${a.x + a.w},${ay} H${mx} V${by} H${b.x}`; lx = (a.x + a.w + mx) / 2; ly = ay;
    }
    el('path', { d, fill: 'none', stroke: '#3d4656', 'stroke-width': 1.4, 'stroke-dasharray': e.dashed ? '5 3' : '', 'marker-end': `url(#swarr-${data.id})` }, g);
    if (e.label) lbls.push({ lx, ly, t: e.label });
  });
  // cards
  cards.forEach((k) => {
    const p = pos[k.id], s = KIND[k.kind] || KIND.manual;
    el('rect', { x: p.x, y: p.y, width: p.w, height: p.h, rx: 5, fill: s.fill, stroke: s.stroke, 'stroke-width': 1.3, 'stroke-dasharray': s.dash });
    fo(p.x, p.y, p.w, p.h, k.text, 'font:400 12.5px DocHindi,Arial;color:#1c2330;line-height:1.38;padding:5px 7px;box-sizing:border-box;width:' + p.w + 'px');
  });
  lbls.forEach((l) => {
    fo(l.lx - 40, l.ly - 9, 80, 18, `<span style="background:#fff;border:1px solid #8d9ab0;border-radius:3px;padding:0 4px">${l.t}</span>`,
      'font:700 12px DocHindi,Arial;color:#243a5e;text-align:center;line-height:16px;');
  });
  return svg;
};

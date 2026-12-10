// Schichtenbild der Bereiche (#127): liest bereiche.json (php bin/bereiche.php update) und zeichnet Kästen je Schicht
// mit Pfeilen für die Abhängigkeiten. Pfeile zu Bereichen, die fast alle nutzen, und Pfeile aus «einstieg» sind
// ausgeblendet, damit das Bild lesbar bleibt. Rot: Rückbezug (Verweis nach oben oder Kreis).
(function () {
  'use strict';
  const host = document.getElementById('schichtenbild');
  if (!host) return;

  const W = 1600;
  const BAND = {
    einstieg: { titel: 'Einstieg & Querschnitt', text: 'bündeln Teile aller Bausteine; nutzen fast alle Bereiche darunter', farbe: '#e9edf1', rand: '#6b7c8d' },
    fach: { titel: 'Fach-Bausteine', text: 'Funktionen, die ein Modul gezielt nutzt', farbe: '#e3edf6', rand: '#0b3d63' },
    dienste: { titel: 'Betriebsdienste', text: 'Zugang, Protokolle, Einstellungen', farbe: '#e2f0ec', rand: '#2f7d6d' },
    basis: { titel: 'Basis', text: 'ohne oder mit wenigen Abhängigkeiten', farbe: '#f6efdc', rand: '#b98900' },
  };
  // Reihenfolge innerhalb der Schichten (wenige Kreuzungen); unbekannte Bereiche hinten an
  const REIHE = ['Http', 'CoreServiceProvider', 'Console', 'Testing', 'Service', 'Access', 'Platform', 'Events', 'Mail',
    'Archive', 'Auth', 'Settings', 'Security', 'Logging', 'Kern', 'Data', 'Database', 'Problem', 'Eloquent', 'Spec', 'Codes'];
  const Y = { einstieg: 40, fach: 260, dienste: 520, basis: 800 };
  const BAND_Y = { einstieg: [0, 150], fach: [195, 200], dienste: [455, 200], basis: [735, 180] };

  function el(tag, attrs, parent) {
    const e = tag.startsWith('svg:') ? document.createElementNS('http://www.w3.org/2000/svg', tag.slice(4)) : document.createElement(tag);
    for (const k in attrs || {}) {
      if (k === 'text') e.textContent = attrs[k]; else if (k === 'style') e.style.cssText = attrs[k]; else e.setAttribute(k, attrs[k]);
    }
    if (parent) parent.appendChild(e);
    return e;
  }

  function zeichnen(data) {
    host.textContent = '';
    const canvas = el('div', { style: `position:relative;width:${W}px;height:1100px;transform-origin:0 0;font:15px/1.35 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#13202b;background:#f7f9fb;border-radius:12px` }, host);
    const namen = Object.keys(data.bereiche).sort((a, b) => (REIHE.indexOf(a) + 1 || 99) - (REIHE.indexOf(b) + 1 || 99));

    // Wie oft wird ein Bereich genutzt? Sehr oft genutzte (Data, Kern) ohne Pfeile
    const rein = {};
    data.abhaengigkeiten.forEach((k) => { rein[k.nach] = (rein[k.nach] || 0) + 1; });
    const ausgeblendet = namen.filter((n) => (rein[n] || 0) >= 8);

    for (const s of ['einstieg', 'fach', 'dienste', 'basis']) {
      const b = BAND[s];
      const band = el('div', { style: `position:absolute;left:0;top:${BAND_Y[s][0]}px;width:${W}px;height:${BAND_Y[s][1]}px;background:${b.farbe};border-radius:14px` }, canvas);
      el('div', { text: b.titel, style: 'position:absolute;left:16px;top:10px;font-weight:700;font-size:13px;letter-spacing:.06em;text-transform:uppercase;color:#526170' }, band);
      const t = s === 'basis' && ausgeblendet.length ? `${b.text}. ${ausgeblendet.join(' und ')} nutzen fast alle Bereiche – diese Pfeile sind weggelassen.` : b.text;
      el('div', { text: t, style: 'position:absolute;left:16px;top:28px;width:160px;font-size:12.5px;color:#526170' }, band);
    }

    const svg = el('svg:svg', { width: W, height: 1100, style: 'position:absolute;left:0;top:0;z-index:1;overflow:visible' }, canvas);
    const defs = el('svg:defs', {}, svg);
    for (const [id, farbe] of [['sb-a', '#8a99a8'], ['sb-r', '#c62828']]) {
      const m = el('svg:marker', { id, viewBox: '0 0 10 10', refX: 9, refY: 5, markerWidth: 7, markerHeight: 7, orient: 'auto-start-reverse' }, defs);
      el('svg:path', { d: 'M0 0L10 5L0 10z', fill: farbe }, m);
    }

    const box = {};
    const ausgehend = {};
    data.abhaengigkeiten.forEach((k) => { ausgehend[k.von] = (ausgehend[k.von] || 0) + 1; });
    for (const s of ['einstieg', 'fach', 'dienste', 'basis']) {
      const reihe = namen.filter((n) => data.bereiche[n].schicht === s);
      const x0 = 200, breite = W - 220;
      reihe.forEach((n, i) => {
        const allein = !ausgehend[n] && s === 'basis';
        const x = x0 + (breite / reihe.length) * (i + 0.5) - 92;
        const k = el('div', { style: `position:absolute;left:${x}px;top:${Y[s]}px;width:184px;box-sizing:border-box;padding:9px 11px;border-radius:10px;background:#fff;border:2px ${allein ? 'dashed' : 'solid'} ${BAND[s].rand};box-shadow:0 1px 3px rgba(0,0,0,.08);z-index:2` }, canvas);
        el('b', { text: n, style: 'display:block;font-size:16px' }, k);
        el('span', { text: data.bereiche[n].kurz || '', style: 'display:block;font-size:12.5px;color:#526170' }, k);
        box[n] = k;
      });
    }

    const pos = (n) => ({ x: box[n].offsetLeft, y: box[n].offsetTop, w: box[n].offsetWidth, h: box[n].offsetHeight });
    const rang = { basis: 1, dienste: 2, fach: 3, einstieg: 4 };
    const kanten = data.abhaengigkeiten.filter((k) => k.rueckbezug || (!ausgeblendet.includes(k.nach) && data.bereiche[k.von].schicht !== 'einstieg'));
    const aus = {}, ein = {};
    kanten.forEach((k) => { (aus[k.von] = aus[k.von] || []).push(k.nach); (ein[k.nach] = ein[k.nach] || []).push(k.von); });
    const off = (liste, n, x, w) => { const l = liste[n]; const i = l.indexOf(x); return (i - (l.length - 1) / 2) * Math.min(18, (w - 30) / Math.max(1, l.length)); };

    for (const k of kanten) {
      const A = pos(k.von), B = pos(k.nach), ra = rang[data.bereiche[k.von].schicht], rb = rang[data.bereiche[k.nach].schicht];
      let p;
      if (rb < ra) {
        const x1 = A.x + A.w / 2 + off(aus, k.von, k.nach, A.w), y1 = A.y + A.h, x2 = B.x + B.w / 2 + off(ein, k.nach, k.von, B.w), y2 = B.y - 2, m = (y2 - y1) * 0.5;
        p = `M${x1} ${y1}C${x1} ${y1 + m} ${x2} ${y2 - m} ${x2} ${y2}`;
      } else if (rb === ra) {
        const x1 = A.x + A.w / 2 + (B.x > A.x ? 30 : -30), x2 = B.x + B.w / 2 + (B.x > A.x ? -30 : 30), y1 = A.y + A.h, y2 = B.y + B.h + 2, l = 35 + Math.abs(x2 - x1) * 0.08;
        p = `M${x1} ${y1}C${x1} ${y1 + l} ${x2} ${y2 + l} ${x2} ${y2}`;
      } else {
        const x1 = A.x + A.w / 2 + off(aus, k.von, k.nach, A.w), y1 = A.y, x2 = B.x + B.w / 2 + off(ein, k.nach, k.von, B.w), y2 = B.y + B.h + 2, m = (y1 - y2) * 0.5;
        p = `M${x1} ${y1}C${x1} ${y1 - m} ${x2} ${y2 + m} ${x2} ${y2}`;
      }
      const rot = k.rueckbezug;
      el('svg:path', { d: p, fill: 'none', stroke: rot ? '#c62828' : '#8a99a8', 'stroke-width': rot ? 2.5 : 1.6, 'stroke-dasharray': rot ? '7 5' : 'none', 'marker-end': `url(#${rot ? 'sb-r' : 'sb-a'})` }, svg);
    }

    const fuss = el('div', { style: `position:absolute;left:0;top:935px;width:${W}px;box-sizing:border-box;padding:12px 18px;background:#fff;border:1px solid #dde4ea;border-radius:10px;font-size:14px;border-left:6px solid ${data.verstoesse.length ? '#c62828' : '#2f7d6d'}` }, canvas);
    el('div', { text: 'Pfeil A → B: A verwendet Klassen aus B. Gestrichelter Kasten: Bereich steht ganz für sich.', style: 'color:#526170;margin-bottom:6px' }, fuss);
    if (data.verstoesse.length) {
      el('b', { text: 'Rückbezüge (rot):', style: 'color:#c62828' }, fuss);
      const ul = el('ul', { style: 'margin:4px 0 0;padding-left:18px' }, fuss);
      data.verstoesse.forEach((v) => el('li', { text: v }, ul));
    } else {
      el('b', { text: 'Keine Rückbezüge: jeder Bereich verweist nur auf gleiche oder tiefere Schichten, nie im Kreis.', style: 'color:#2f7d6d' }, fuss);
    }
    canvas.style.height = (fuss.offsetTop + fuss.offsetHeight + 10) + 'px';

    const skalieren = () => {
      const f = host.dataset.voll ? 1 : Math.min(1, host.clientWidth / W);
      canvas.style.transform = `scale(${f})`;
      host.style.height = (canvas.offsetHeight * f) + 'px';
    };
    skalieren();
    window.addEventListener('resize', skalieren);
  }

  fetch('bereiche.json')
    .then((r) => { if (!r.ok) throw new Error(r.status); return r.json(); })
    .then(zeichnen)
    .catch(() => { host.textContent = 'Das Schichtenbild konnte nicht geladen werden (bereiche.json fehlt – php bin/bereiche.php update).'; });
})();

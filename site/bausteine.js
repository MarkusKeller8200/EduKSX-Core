// Seite «Was Core mitbringt» (#613): baut die Karten aus bereiche.json (php bin/bereiche.php update). Texte und Labels
// stehen in tests/bausteine.php («angebot»), die Vorschauen als <template data-vorschau="Bereich"> in bausteine.html.
(function () {
  'use strict';
  const host = document.getElementById('bausteine');
  const leiste = document.querySelector('.bar');
  if (!host || !leiste) return;

  const GRUPPEN = [
    ['zugang', 'Zugang', 'Wer kommt hinein und wer darf was'],
    ['betrieb', 'Betrieb', 'Läuft alles, und wo stelle ich es ein'],
    ['nachweis', 'Nachweis und Datenschutz', 'Was ist passiert, und was wird gelöscht'],
    ['schnittstellen', 'Daten und Schnittstellen', 'Was Module und andere Systeme davon sehen'],
    ['hintergrund', 'Im Hintergrund', 'ohne eigene Oberfläche'],
  ];
  const LABEL = { pflicht: 'Pflicht', bedingt: 'Pflicht, wenn', freiwillig: 'Freiwillig', automatisch: 'Automatisch dabei' };
  /** Testseite von EduKSX-UI: bedienbare Beispiele mit erfundenen Daten */
  const TEST_UI = 'https://markuskeller8200.github.io/EduKSX-UI/#/';
  const RANG = Object.keys(LABEL);

  function el(tag, klasse, text, parent) {
    const e = document.createElement(tag);
    if (klasse) e.className = klasse;
    if (text) e.textContent = text;
    if (parent) parent.appendChild(e);
    return e;
  }

  function karte(name, angebot, bereiche, parent) {
    const a = el('article', '', '', el('li', '', '', parent));
    a.parentNode.dataset.pflicht = angebot.pflicht;
    const vorlage = document.querySelector(`template[data-vorschau="${name}"]`);
    if (vorlage) {
      const v = el('div', 'pv', '', a);
      v.setAttribute('aria-hidden', 'true');
      v.appendChild(vorlage.content.cloneNode(true));
    }
    const t = el('div', 'tx', '', a);
    el('h3', '', angebot.titel, t);
    const l = el('div', 'lb', '', t);
    el('span', `k ${angebot.pflicht}`, LABEL[angebot.pflicht], l);
    if (angebot.wenn) el('span', 'wn', angebot.wenn, l);
    el('p', '', angebot.text, t);
    if (angebot.test_ui) {
      const link = el('a', 'tu', 'Ausprobieren', t);
      link.href = `${TEST_UI}${angebot.test_ui}`;
      el('span', 'sr', `: ${angebot.titel} in der Test-UI`, link);
    }
    const f = el('div', 'ft', '', t);
    const teile = Object.keys(bereiche).filter((b) => (bereiche[b].angebot || {}).teil_von === name);
    el('span', '', [name, ...teile].join(' · '), f);
    if (angebot.grundlage) el('span', '', angebot.grundlage, f);
  }

  function filtern(wert) {
    let anzahl = 0;
    leiste.querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.filter === wert)));
    host.querySelectorAll('section').forEach((s) => {
      let sichtbar = 0;
      s.querySelectorAll('li[data-pflicht]').forEach((k) => {
        k.hidden = wert !== '' && k.dataset.pflicht !== wert;
        if (!k.hidden) sichtbar++;
      });
      s.hidden = sichtbar === 0;
      anzahl += sichtbar;
    });
    document.getElementById('anzahl').textContent = `${anzahl} Bausteine`;
  }

  fetch('bereiche.json')
    .then((r) => { if (!r.ok) throw new Error(String(r.status)); return r.json(); })
    .then(({ bereiche }) => {
      host.textContent = '';
      GRUPPEN.forEach(([gruppe, titel, text]) => {
        const s = el('section', '', '', host);
        el('small', '', text, el('h2', '', titel, s));
        const liste = el('ul', 'grid', '', s);
        Object.entries(bereiche)
          .filter(([, b]) => b.angebot && b.angebot.gruppe === gruppe)
          .sort(([, a], [, b]) => gruppe === 'hintergrund' ? RANG.indexOf(a.angebot.pflicht) - RANG.indexOf(b.angebot.pflicht) : 0)
          .forEach(([name, b]) => karte(name, b.angebot, bereiche, liste));
      });
      leiste.addEventListener('click', (e) => { if (e.target.dataset.filter !== undefined) filtern(e.target.dataset.filter); });
      leiste.hidden = false;
      filtern('');
    })
    .catch(() => { host.textContent = 'Die Bausteine konnten nicht geladen werden. Bitte die Seite neu laden.'; });
})();

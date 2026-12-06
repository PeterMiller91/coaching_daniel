(() => {
  'use strict';

  const csrf = document.querySelector('meta[name="csrf"]').content;
  const $ = (s, el = document) => el.querySelector(s);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const view = $('#view');
  const FLAME = window.KOMPASS_FLAME || '';
  const MILESTONES = [3, 7, 14, 21, 30, 50, 75, 100, 150, 200, 300, 365];

  let S = null;          // app state from the server
  let areaSel = null;    // selected life area
  let ci = null;         // check-in draft
  let gw = null;         // goal wizard draft
  let editGoal = null;   // goal id being edited
  let pending = {};      // spinners and in-flight flags
  const cal = { month: null, sel: null, data: null, forS: null, loading: false, scroll: false };

  const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  const isIOS = /iphone|ipad|ipod/i.test(navigator.userAgent);
  let installEvt = null;
  const store = {
    get: (k) => { try { return localStorage.getItem(k); } catch { return null; } },
    set: (k, v) => { try { localStorage.setItem(k, v); } catch { /* private mode */ } },
  };

  // ---------- server ----------
  async function api(action, body) {
    const opt = body === undefined ? {} : {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf },
      body: JSON.stringify(body),
    };
    const r = await fetch('api.php?a=' + encodeURIComponent(action), opt);
    if (r.status === 401) { location.reload(); throw new Error('Bitte neu anmelden.'); }
    let j;
    try { j = await r.json(); } catch { throw new Error('Der Server hat nicht richtig geantwortet.'); }
    if (!r.ok) throw new Error(j.error || 'Das hat nicht geklappt.');
    if (j.state) S = j.state;
    return j;
  }

  async function act(action, body, msg) {
    try {
      const j = await api(action, body);
      render();
      if (msg) toast(msg);
      return j;
    } catch (e) {
      toast(e.message);
      return null;
    }
  }

  function toast(text) {
    const t = $('#toast');
    t.textContent = text;
    t.classList.add('show');
    clearTimeout(toast.h);
    toast.h = setTimeout(() => t.classList.remove('show'), 2800);
  }

  const cheer = () => ['Erledigt. Genau so.', 'Ein Haken mehr. Das zählt.', 'Stark. Weiter oder Pause, beides ist okay.', 'Geschafft. Gönn dir einen Atemzug.'][Math.floor(Math.random() * 4)];

  // ---------- helpers ----------
  const area = (id) => S.areas.find((a) => a.id === id) || { name: '', color: '#999' };
  const greet = () => { const h = new Date().getHours(); return h < 11 ? 'Guten Morgen' : h < 18 ? 'Hallo' : 'Guten Abend'; };
  const dt = (d) => new Date(d + 'T12:00:00');
  const ymd = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  const addDays = (d, n) => { const x = dt(d); x.setDate(x.getDate() + n); return ymd(x); };
  const diffDays = (a, b) => Math.round((dt(b) - dt(a)) / 86400000);
  const longDate = (d) => dt(d).toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' });
  const shortDate = (d) => dt(d).toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric' });
  const pct = (a) => Math.min(100, Math.round(a.done_week / Math.max(1, a.weekly_target) * 100));
  const areaOptions = (sel) => S.areas.map((a) => `<option value="${a.id}"${a.id === sel ? ' selected' : ''}>${esc(a.name)}</option>`).join('');
  const minOptions = (sel, list = [2, 5, 10, 15, 20, 30, 45, 60]) => list.map((m) => `<option value="${m}"${m === sel ? ' selected' : ''}>${m} Min.</option>`).join('');
  const energyColor = (e) => ['#e0577a', '#e8a23a', '#d2bb2e', '#7cc08f', '#2fa36b'][Math.max(1, Math.min(5, e)) - 1];
  const byDue = (a, b) => (a.due || '9999').localeCompare(b.due || '9999') || (b.must - a.must) || (a.id - b.id);
  const tage = (n) => n === 1 ? '1 Tag' : n + ' Tage';

  function dayLabel(d) {
    const n = diffDays(S.today, d);
    if (n === 0) return 'Heute';
    if (n === 1) return 'Morgen';
    if (n === -1) return 'Gestern';
    return shortDate(d);
  }
  function dueLabel(d) {
    if (!d) return 'ohne Datum';
    const n = diffDays(S.today, d);
    return n < 0 ? `überfällig seit ${shortDate(d)}` : dayLabel(d);
  }
  function deadlineText(d) {
    if (!d) return 'ohne Frist';
    const n = diffDays(S.today, d);
    const date = dt(d).toLocaleDateString('de-DE', { day: 'numeric', month: 'short', year: 'numeric' });
    if (n > 1) return `noch ${n} Tage · bis ${date}`;
    if (n === 1) return 'Frist morgen';
    if (n === 0) return 'Frist heute';
    return `Frist vor ${-n} ${-n === 1 ? 'Tag' : 'Tagen'} · neu planen?`;
  }
  const goalActions = (g) => S.actions.filter((a) => a.goal_id === g.id);
  const nextStep = (g) => goalActions(g).filter((a) => a.status === 'open').sort(byDue)[0];
  const goalPct = (g) => g.total ? Math.round(g.done / g.total * 100) : 0;

  function route() {
    const [n, p] = (location.hash || '#heute').slice(1).split('/');
    const name = n === 'rueckblick' ? 'kalender' : n;
    return { name: ['heute', 'ziele', 'kalender', 'bereiche', 'coach', 'konto'].includes(name) ? name : 'heute', param: p };
  }

  // ---------- views: today ----------
  function vCheckin() {
    if (!ci) ci = { energy: 3, mood: '', sleep: 7, must: '', must_area: S.areas[0]?.id, must_minutes: 15 };
    const moods = ['klar', 'motiviert', 'unruhig', 'müde', 'überfordert', 'traurig'];
    return `<section class="card checkin" aria-labelledby="ciH">
      <div><h2 id="ciH" style="margin:0">Check-in · 30 Sekunden</h2><p class="muted small" style="margin:4px 0 0">Danach schlägt dir die App 3 Dinge vor, die zu deiner Energie passen.</p></div>
      <div><label>Wie viel Energie hast du gerade?</label>
        <div class="scale" role="group" aria-label="Energie">${[1, 2, 3, 4, 5].map((n) => `<button type="button" data-energy="${n}" aria-pressed="${ci.energy === n}">${n}</button>`).join('')}</div>
        <div class="ends"><span>leer</span><span>voll da</span></div></div>
      <div><label>Wie fühlt sich dein Kopf an?</label>
        <div class="pills" role="group" aria-label="Stimmung">${moods.map((m) => `<button type="button" data-mood="${m}" aria-pressed="${ci.mood === m}">${m}</button>`).join('')}</div></div>
      <div><label for="ciSleep">Geschlafen (Stunden)</label><select id="ciSleep" style="max-width:160px">${Array.from({ length: 21 }, (_, i) => 3 + i * 0.5).map((h) => `<option value="${h}"${h === ci.sleep ? ' selected' : ''}>${String(h).replace('.', ',')}</option>`).join('')}</select></div>
      <div><label for="ciMust">Was muss heute auf jeden Fall passieren? (optional)</label>
        <input id="ciMust" value="${esc(ci.must)}" placeholder="z. B. Kontoauszüge sortieren" maxlength="255">
        <div class="inline" style="margin-top:8px"><select id="ciArea" aria-label="Lebensbereich">${areaOptions(ci.must_area)}</select>
        <select id="ciMin" aria-label="Minuten" style="max-width:120px">${minOptions(ci.must_minutes, [5, 10, 15, 20, 30, 45, 60])}</select></div></div>
      <button class="btn pri" id="ciSave" style="min-height:52px">Meinen Tag planen</button>
    </section>`;
  }

  function vPlan() {
    const open = S.actions.filter((a) => a.status === 'open' && !S.plan.some((p) => p.id === a.id) && (!a.due || a.due <= S.today));
    const firstOpen = S.plan.find((a) => a.status === 'open');
    const total = S.plan.reduce((s, a) => s + a.minutes, 0);
    const goalName = (id) => (S.goals.find((g) => g.id === id) || {}).result;
    const tasks = S.plan.map((a) => {
      const ar = area(a.area_id), done = a.status === 'done';
      const meta = [ar.name, a.must ? 'Must' : '', a.goal_id ? 'Ziel: ' + (goalName(a.goal_id) || '') : ''].filter(Boolean).join(' · ');
      return `<div class="task${done ? ' done' : ''}${a === firstOpen ? ' first' : ''}">
        <input type="checkbox" class="chk" data-toggle="${a.id}" ${done ? 'checked' : ''} aria-label="Erledigt: ${esc(a.title)}">
        <span class="bar" style="background:${esc(ar.color)}"></span>
        <div class="t"><small>${esc(meta)}</small><span>${esc(a.title)}</span></div>
        <div class="ctl"><span class="min">${a.minutes} Min.</span>
          ${done ? '' : `<button class="btn sm pl${a === firstOpen ? ' acc' : ''}" data-focus="${a.id}">Starten</button>`}
          <button class="btn sm ghost" data-unplan="${a.id}" aria-label="Aus dem Plan nehmen" title="Aus dem Plan nehmen" style="color:var(--pl-mute)">×</button></div>
      </div>`;
    }).join('');
    return `<section class="plan span2" aria-labelledby="planH">
      <div class="row" style="justify-content:space-between"><h2 id="planH" style="margin:0">Deine ${S.plan.length || 3} für heute</h2><span class="muted small">${total} Min. gesamt</span></div>
      ${tasks || '<p class="muted">Keine passende Aufgabe gefunden. Leg unter Ziele oder Bereiche ein paar kleine Aktionen an.</p>'}
      <div class="row" style="justify-content:space-between">
        <span class="muted small" style="flex:1 1 220px">Alles andere ist geparkt. Mehr schaffen ist Bonus, keine Pflicht.</span>
        <button class="btn sm pl" id="regen">Neu vorschlagen</button>
      </div>
      ${open.length ? `<div class="inline"><select id="addPlan" aria-label="Weitere Aufgabe">${open.map((a) => `<option value="${a.id}">${esc(a.title)} (${a.minutes} Min.)</option>`).join('')}</select><button class="btn sm pl" id="addPlanBtn">Dazu</button></div>` : ''}
    </section>`;
  }

  function vCoachCard() {
    if (!S.coach.enabled) {
      return `<section class="card coach"><div class="row"><span class="avatar">K</span><h2 style="margin:0">Dein Coach</h2></div>
      <p style="margin:0">${coachSetupText()}</p></section>`;
    }
    const body = pending.daily ? '<p style="margin:0"><span class="spin"></span> Dein Coach denkt nach …</p>'
      : S.coach.daily ? `<p style="margin:0;white-space:pre-wrap">${esc(S.coach.daily)}</p>`
        : `<p style="margin:0">Noch kein Impuls für heute.</p>${S.checkin ? '<button class="btn sm" id="daily">Impuls holen</button>' : ''}`;
    return `<section class="card coach"><div class="row"><span class="avatar">K</span><h2 style="margin:0">Dein Coach</h2></div>${body}
      <form id="coachQuick"><label for="cq" class="small" style="color:var(--acc-ink)">Antworten</label><input id="cq" placeholder="Was beschäftigt dich?" maxlength="2000"></form></section>`;
  }

  function vAreasGrid() {
    return `<h2 style="margin:6px 0 0">Deine Lebensbereiche diese Woche</h2><div class="grid4">${S.areas.map((a) => `
      <button class="card area" data-area="${a.id}">
        <span class="n" style="color:${esc(a.color)}">${esc(a.name)}</span>
        <span class="big">${a.done_week} von ${a.weekly_target}</span>
        <span class="meter"><i style="width:${pct(a)}%;background:${esc(a.color)}"></i></span>
        <span class="muted small">${a.open} offen</span>
      </button>`).join('')}</div>`;
  }

  function vRoutines(list = S.routines) {
    if (!list.length) return '<p class="muted small">Noch keine Routinen.</p>';
    return `<ul class="list">${list.map((r) => `<li class="${r.done ? 'done' : ''}"><input type="checkbox" class="chk" data-routine="${r.id}" ${r.done ? 'checked' : ''} aria-label="${esc(r.title)}"><span class="t">${esc(r.title)}</span><span class="dot" style="background:${esc(area(r.area_id).color)}" title="${esc(area(r.area_id).name)}"></span></li>`).join('')}</ul>`;
  }

  function vInbox() {
    return `<section class="card"><h2>Gedanken-Parkplatz</h2>
      <form class="inline" id="parkForm"><label for="parkIn" class="sr">Gedanke parken</label><input id="parkIn" placeholder="Einfall? Hier ablegen." maxlength="255"><button class="btn pri">Parken</button></form>
      ${S.inbox.length ? `<ul class="list" style="margin-top:10px">${S.inbox.map((i) => `<li><span class="t">${esc(i.text)}</span>
        <span class="ctl"><select data-assign="${i.id}" aria-label="Lebensbereich zuordnen" style="max-width:150px;min-height:36px;padding:4px 8px;font-size:14px"><option value="">Zuordnen …</option>${areaOptions()}</select>
        <button class="x" data-inboxdel="${i.id}" aria-label="Löschen">×</button></span></li>`).join('')}</ul>
        ${S.coach.enabled ? `<button class="btn sm" id="inboxSort" style="margin-top:10px">${pending.sort ? '<span class="spin"></span> Sortiert …' : 'Mit Coach sortieren'}</button>` : ''}` : '<p class="muted small" style="margin:10px 0 0">Leer. Dein Kopf ist frei.</p>'}
    </section>`;
  }

  function vReflectionCard() {
    const r = S.reflection;
    return `<section class="card soft"><h2>Kurzer Tagesrückblick</h2>
      <p class="muted small" style="margin:-6px 0 10px">Eine Frage, eine Minute: Was lief heute gut?</p>
      <form id="reflForm" class="form">
        <div class="pills" role="group" aria-label="Wie war der Tag">${[1, 2, 3, 4, 5].map((n) => `<button type="button" data-rating="${n}" aria-pressed="${(pending.rating ?? r?.rating) == n}">${['zäh', 'naja', 'okay', 'gut', 'super'][n - 1]}</button>`).join('')}</div>
        <label for="reflText" class="sr">Was lief gut</label><textarea id="reflText" placeholder="Heute war gut, dass …">${esc(r?.text || '')}</textarea>
        <div><button class="btn pri">Speichern</button></div>
      </form></section>`;
  }

  function vInstallCard() {
    if (standalone || store.get('kompass-install-hide') || !(installEvt || isIOS)) return '';
    return `<section class="card soft row" style="justify-content:space-between">
      <div style="flex:1 1 240px"><h3>Kompass als App</h3><p class="muted small" style="margin:4px 0 0">${installEvt ? 'Ein Tipp auf dem Startbildschirm. Kein Browser, keine Anmeldung.' : 'Tippe unten auf das Teilen-Symbol und dann auf „Zum Home-Bildschirm“.'}</p></div>
      <div class="row">${installEvt ? '<button class="btn pri sm" data-install>Installieren</button>' : ''}<button class="btn sm ghost" id="installHide">Später</button></div>
    </section>`;
  }

  function vHeute() {
    const c = S.checkin;
    const chips = c ? `<div class="row">
      <span class="chip ok">Energie ${c.energy} von 5</span>
      ${c.mood ? `<span class="chip acc">Kopf: ${esc(c.mood)}</span>` : ''}
      <button class="btn sm ghost" id="redoCheckin">Check-in ändern</button></div>` : '';
    const head = `<header class="head"><div><p class="muted" style="margin:0">${esc(longDate(S.today))}</p>
      <h1>${greet()}, ${esc(S.user_name)}. ${c ? 'Heute reichen drei Dinge.' : 'Wie geht es dir?'}</h1></div>${chips}</header>`;
    if (!c || pending.redo) {
      return head + vInstallCard() + vCheckin() + `<div class="grid2"><section class="card"><h2>Routinen heute</h2>${vRoutines()}</section>${vInbox()}</div>`;
    }
    const evening = new Date().getHours() >= 17;
    return head + vInstallCard()
      + `<div class="grid3">${vPlan()}${vCoachCard()}</div>`
      + (evening ? vReflectionCard() : '')
      + vAreasGrid()
      + `<div class="grid2"><section class="card"><h2>Routinen heute</h2>${vRoutines()}</section>${vInbox()}</div>`;
  }

  // ---------- views: goals ----------
  function vZiele(param) {
    if (gw) return vWizard();
    if (param) return vGoal(+param);
    const cards = S.goals.map((g) => {
      const ar = area(g.area_id), nx = nextStep(g), p = goalPct(g);
      return `<article class="card goalcard" style="--c:${esc(ar.color)}">
        <div class="row" style="justify-content:space-between;align-items:flex-start;flex-wrap:nowrap">
          <div><span class="small" style="color:${esc(ar.color)};font-weight:600">${esc(ar.name)}</span>
            <h3><a href="#ziele/${g.id}">${esc(g.result)}</a></h3>
            <span class="muted small">${esc(deadlineText(g.deadline))} · ${g.done} von ${g.total} Schritten</span></div>
          <div class="ringsm" style="--p:${p};--c:${esc(ar.color)}"><span>${p}%</span></div>
        </div>
        ${nx ? `<div class="next"><div class="t"><small>Nächster Schritt · ${esc(dueLabel(nx.due))}</small>${esc(nx.title)}</div>
          <button class="btn sm acc" data-focus="${nx.id}">Starten · ${nx.minutes} Min.</button></div>`
          : `<div class="next"><div class="t">Noch kein nächster Schritt.</div><a class="btn sm" href="#ziele/${g.id}">Planen</a></div>`}
      </article>`;
    }).join('');
    const doneGoals = S.goals_done.length ? `<details class="card soft"><summary><b>${S.goals_done.length} ${S.goals_done.length === 1 ? 'Ziel' : 'Ziele'} erreicht</b></summary>
      <ul class="list" style="margin-top:10px">${S.goals_done.map((g) => `<li><span class="dot" style="background:${esc(area(g.area_id).color)}"></span><span class="t">${esc(g.result)}</span><span class="m">${g.done_at ? esc(shortDate(g.done_at.slice(0, 10))) : ''}</span></li>`).join('')}</ul></details>` : '';
    return `<header class="head"><div><h1>Ziele</h1><p class="muted" style="margin:6px 0 0">Ergebnis, Warum, kleine Schritte. Ein Ziel nach dem anderen.</p></div>
        <button class="btn pri" id="newGoal">Neues Ziel</button></header>
      ${cards ? `<div class="grid2">${cards}</div>` : `<section class="card soft wizard"><h2 style="margin:0">Noch kein Ziel</h2>
        <p style="margin:0">In 4 kurzen Fragen planst du dein erstes Ziel: was du willst, warum es dir wichtig ist, bis wann – und den ersten kleinen Schritt.</p>
        <div><button class="btn pri" id="newGoal">Erstes Ziel planen</button></div></section>`}
      ${doneGoals}`;
  }

  function startWizard(areaId) {
    gw = { step: 1, area_id: areaId || S.areas[0]?.id, result: '', purpose: '', deadline: '', pick: null, mode: S.coach.enabled ? 'coach' : 'self', steps: ['', '', ''] };
    if (route().name !== 'ziele' || route().param) location.hash = 'ziele';
    else render();
  }

  function vWizard() {
    const st = gw.step;
    const bar = `<div class="steps" aria-hidden="true">${[1, 2, 3, 4].map((i) => `<i class="${i <= st ? 'on' : ''}"></i>`).join('')}</div>`;
    let body = '';
    if (st === 1) {
      body = `<div><p class="L" style="margin:0">Schritt 1 von 4 · Ergebnis</p><h2 style="margin:4px 0 0">Was willst du erreichen?</h2>
          <p class="muted small" style="margin:4px 0 0">Konkret und sichtbar. Zum Beispiel „Keller ist entrümpelt“ statt „ordentlicher werden“.</p></div>
        <div><label>Lebensbereich</label><div class="pills" role="group" aria-label="Lebensbereich">${S.areas.map((a) => `<button type="button" data-gwarea="${a.id}" aria-pressed="${gw.area_id === a.id}"><span class="dot" style="background:${esc(a.color)};margin-right:6px"></span>${esc(a.name)}</button>`).join('')}</div></div>
        <div><label for="gwRes">Dein Ergebnis</label><textarea id="gwRes" data-gw="result" rows="2" maxlength="255" style="min-height:70px">${esc(gw.result)}</textarea></div>`;
    } else if (st === 2) {
      body = `<div><p class="L" style="margin:0">Schritt 2 von 4 · Warum</p><h2 style="margin:4px 0 0">Warum ist dir das wichtig?</h2>
          <p class="muted small" style="margin:4px 0 0">Je persönlicher, desto mehr zieht es dich, wenn die erste Euphorie weg ist. Eine Zeile pro Grund.</p></div>
        <div><label for="gwPur" class="sr">Gründe</label><textarea id="gwPur" data-gw="purpose" rows="4" placeholder="Ich will mich in meiner Wohnung wohlfühlen.\nIch will Freunde einladen können.">${esc(gw.purpose)}</textarea></div>`;
    } else if (st === 3) {
      const picks = [[14, '2 Wochen'], [30, '1 Monat'], [90, '3 Monate'], [180, '6 Monate'], [0, 'Ohne Frist']];
      body = `<div><p class="L" style="margin:0">Schritt 3 von 4 · Frist</p><h2 style="margin:4px 0 0">Bis wann?</h2>
          <p class="muted small" style="margin:4px 0 0">Eine Frist macht es echt. Lieber realistisch als ehrgeizig.</p></div>
        <div class="pills" role="group" aria-label="Frist">${picks.map(([n, l]) => `<button type="button" data-gwdl="${n}" aria-pressed="${gw.pick === n}">${l}</button>`).join('')}</div>
        <div><label for="gwDl">Oder ein Datum wählen</label><input id="gwDl" type="date" data-gw="deadline" value="${esc(gw.deadline)}" min="${S.today}" style="max-width:220px"></div>`;
    } else {
      body = `<div><p class="L" style="margin:0">Schritt 4 von 4 · Plan</p><h2 style="margin:4px 0 0">Wie willst du planen?</h2></div>
        <div class="choice" role="group" aria-label="Planung">
          ${S.coach.enabled ? `<button type="button" data-gwmode="coach" aria-pressed="${gw.mode === 'coach'}"><b>Der Coach plant mit mir</b><span>Schärft Ergebnis und Warum und verteilt 6–10 kleine Schritte bis zur Frist in deinen Kalender.</span></button>` : ''}
          <button type="button" data-gwmode="self" aria-pressed="${gw.mode === 'self'}"><b>Ich plane selbst</b><span>Du schreibst die ersten 3 Schritte auf. Der erste landet direkt in deinem Tag.</span></button>
        </div>
        ${gw.mode === 'self' ? `<div class="form">${['Erster Schritt, lächerlich leicht (5 Min.)', 'Zweiter Schritt', 'Dritter Schritt'].map((p, i) => `<div><label for="gws${i}" class="sr">${p}</label><input id="gws${i}" data-gwstep="${i}" value="${esc(gw.steps[i])}" placeholder="${p}" maxlength="255"></div>`).join('')}</div>` : ''}`;
    }
    return `<header class="head"><div><a href="#ziele" class="muted small" id="gwCancel">‹ Abbrechen</a><h1>Neues Ziel</h1></div></header>
      <section class="card wizard">${bar}${body}
        <div class="row" style="justify-content:space-between">
          ${st > 1 ? '<button class="btn" id="gwBack">Zurück</button>' : '<span></span>'}
          ${st < 4 ? `<button class="btn pri" id="gwNext">${st === 2 && !gw.purpose.trim() ? 'Überspringen' : 'Weiter'}</button>`
            : `<button class="btn pri" id="gwSave" ${pending.wsave ? 'disabled' : ''}>${pending.wsave ? '<span class="spin"></span> Speichert …' : 'Ziel anlegen'}</button>`}
        </div></section>`;
  }

  async function saveWizard() {
    const mode = gw.mode;
    const body = {
      area_id: gw.area_id, result: gw.result, purpose: gw.purpose, deadline: gw.deadline, role: '',
      actions: mode === 'self' ? gw.steps.map((t) => t.trim()).filter(Boolean).map((t, i) => ({ title: t, minutes: i ? 15 : 5, due: i ? null : S.today })) : [],
    };
    pending.wsave = true; render();
    const r = await act('goal.save', body, mode === 'self' ? 'Ziel angelegt. Fang mit dem ersten Schritt an.' : null);
    pending.wsave = false;
    if (!r) { render(); return; }
    gw = null;
    location.hash = 'ziele/' + r.id;
    if (mode === 'coach') await planGoal(r.id, 'Dein Aktionsplan steht – im Kalender verteilt.');
  }

  async function planGoal(id, msg) {
    pending['g' + id] = true; render();
    await act('goal.plan', { id }, msg);
    pending['g' + id] = false; render();
  }

  function vGoal(id) {
    const g = S.goals.find((x) => x.id === id);
    if (!g) return '<header class="head"><h1>Ziel nicht gefunden</h1></header><p><a href="#ziele">Zu deinen Zielen</a></p>';
    const ar = area(g.area_id), acts = goalActions(g);
    const open = acts.filter((a) => a.status === 'open').sort(byDue);
    const done = acts.filter((a) => a.status === 'done');
    const p = goalPct(g);
    const planning = pending['g' + g.id];
    const editForm = editGoal === g.id ? `<section class="card"><h2>Ziel bearbeiten</h2><form id="goalEdit" class="form">
        <div><label for="eRes">Ergebnis</label><input id="eRes" value="${esc(g.result)}" maxlength="255" required></div>
        <div><label for="ePur">Warum (eine Zeile pro Grund)</label><textarea id="ePur">${esc(g.purpose.join('\n'))}</textarea></div>
        <div class="grid2"><div><label for="eDl">Frist</label><input id="eDl" type="date" value="${esc(g.deadline || '')}"></div><div><label for="eArea">Lebensbereich</label><select id="eArea">${areaOptions(g.area_id)}</select></div></div>
        <div><label for="eRole">Deine Rolle (optional)</label><input id="eRole" value="${esc(g.role || '')}" maxlength="120" placeholder="z. B. jemand, der Dinge erledigt"></div>
        <div class="row"><button class="btn pri">Speichern</button><button class="btn ghost" type="button" id="editCancel">Abbrechen</button></div></form></section>` : '';
    return `<header class="head"><div><a href="#ziele" class="muted small">‹ Alle Ziele</a>
        <p style="margin:6px 0 0;color:${esc(ar.color)};font-weight:600" class="small">${esc(ar.name)}</p><h1>${esc(g.result)}</h1>
        <div class="row" style="margin-top:10px"><span class="chip">${esc(deadlineText(g.deadline))}</span><span class="chip ok">${g.done} von ${g.total} Schritten</span></div></div>
        <div class="ringsm" style="--p:${p};--c:${esc(ar.color)};width:84px;height:84px"><span style="width:64px;height:64px;font-size:17px">${p}%</span></div></header>
      ${editForm}
      <div class="grid3">
        <section class="card span2"><div class="row" style="justify-content:space-between;margin-bottom:8px"><h2 style="margin:0">Aktionsplan</h2>
          ${S.coach.enabled ? `<button class="btn sm" data-goalplan="${g.id}" ${planning ? 'disabled' : ''}>${planning ? '<span class="spin"></span> Coach plant …' : open.length ? 'Mehr Schritte planen' : 'Mit Coach planen'}</button>` : ''}</div>
          <ul class="list">${open.map((a) => `<li><input type="checkbox" class="chk" data-toggle="${a.id}" aria-label="Erledigt: ${esc(a.title)}">
            <span class="t">${a.must ? '<span class="must" title="Must">★ </span>' : ''}${esc(a.title)}<br><span class="small ${a.due && a.due < S.today ? 'err' : 'muted'}">${esc(dueLabel(a.due))} · ${a.minutes} Min.</span></span>
            <span class="ctl"><label class="sr" for="due${a.id}">Datum</label><input type="date" id="due${a.id}" data-due="${a.id}" value="${esc(a.due || '')}">
              <button class="btn sm" data-focus="${a.id}">Starten</button><button class="x" data-del="${a.id}" aria-label="Löschen">×</button></span></li>`).join('') || '<li class="muted small">Noch keine Schritte. Leg unten den ersten an – so klein, dass er fast lächerlich ist.</li>'}</ul>
          <form id="goalAct" class="form" style="margin-top:12px;border-top:1px solid var(--line);padding-top:12px" data-goal="${g.id}">
            <div><label for="gaT">Neuer Schritt</label><input id="gaT" maxlength="255" placeholder="Mit einem Verb beginnen" required></div>
            <div class="grid2"><div><label for="gaM">Dauer</label><select id="gaM">${minOptions(10)}</select></div><div><label for="gaD">Wann?</label><input id="gaD" type="date" value="${S.today}"></div></div>
            <div><button class="btn pri">Hinzufügen</button></div>
          </form>
          ${done.length ? `<details style="margin-top:12px"><summary class="muted small">${done.length} erledigt</summary><ul class="list">${done.map((a) => `<li class="done"><input type="checkbox" class="chk" data-toggle="${a.id}" checked aria-label="Wieder öffnen: ${esc(a.title)}"><span class="t">${esc(a.title)}</span></li>`).join('')}</ul></details>` : ''}
        </section>
        <div class="stack">
          <section class="card"><p class="L" style="margin:0 0 6px">Warum</p>
            ${g.purpose.length ? `<ul style="margin:0;padding-left:18px">${g.purpose.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : '<p class="muted small" style="margin:0">Noch kein Warum. Es hilft, wenn die Motivation nachlässt.</p>'}
            ${g.role ? `<p class="L" style="margin:14px 0 4px">Deine Rolle</p><p style="margin:0">${esc(g.role)}</p>` : ''}</section>
          <section class="card stack" style="gap:8px">
            <button class="btn ok" data-goaldone="${g.id}">Ziel erreicht!</button>
            <button class="btn" data-goaledit="${g.id}">Bearbeiten</button>
            <button class="btn ghost" data-goalarchive="${g.id}">Archivieren</button>
          </section>
        </div>
      </div>`;
  }

  // ---------- views: calendar ----------
  async function loadCal() {
    cal.loading = true;
    const want = cal.month;
    try {
      const r = await fetch('api.php?a=calendar&m=' + encodeURIComponent(want));
      const j = await r.json();
      if (!r.ok) throw new Error(j.error || 'Der Kalender konnte nicht laden.');
      if (want === cal.month) cal.data = j.calendar;
    } catch (e) { toast(e.message); }
    cal.forS = S;
    cal.loading = false;
    if (route().name === 'kalender') render();
  }

  function vStreakCard() {
    const st = S.streak;
    const next = MILESTONES.find((m) => m > st.days) || st.days + 100;
    const prev = [...MILESTONES].reverse().find((m) => m <= st.days) || 0;
    const wd = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    const mark = { done: '✓', joker: 'J', miss: '', today: '', none: '', future: '' };
    return `<section class="card streakcard"><h2 style="margin:0">Deine Serie</h2>
      <div class="streakbig">${FLAME}<div><b>${st.days}</b><div class="muted small">${st.days === 1 ? 'Tag' : 'Tage'} in Folge eingecheckt</div></div></div>
      <div class="weekdots">${st.week.map((d, i) => `<div class="${d.s}" title="${esc(shortDate(d.day))}">${wd[i]}<i>${mark[d.s]}</i></div>`).join('')}</div>
      <div><div class="row small" style="justify-content:space-between"><span>Nächster Meilenstein: ${tage(next)}</span><span class="muted">noch ${next - st.days}</span></div>
        <div class="meter" style="margin-top:6px"><i style="width:${Math.round((st.days - prev) / (next - prev) * 100)}%;background:var(--acc)"></i></div></div>
      <div class="row"><span class="chip">Rekord: ${tage(st.best)}</span><span class="chip acc">${st.jokers_left} von 2 Jokern frei</span></div>
      <p class="muted small" style="margin:0">Ein Joker rettet die Serie, wenn du mal einen Tag nicht eincheckst. 2 pro Woche, ohne schlechtes Gewissen.</p>
    </section>`;
  }

  function vDay(key) {
    const D = cal.data && cal.data.days[key];
    if (!D) return `<section class="card" id="dayCard"><p class="muted" style="margin:0">${cal.loading ? '<span class="spin"></span> Lädt …' : 'Wähle einen Tag.'}</p></section>`;
    const c = D.checkin, future = key > S.today, canPlan = key >= S.today;
    const parts = [];
    if (c) parts.push(`<div class="row"><span class="chip" style="background:${energyColor(c.energy)}26">Energie ${c.energy} von 5</span>${c.mood ? `<span class="chip acc">Kopf: ${esc(c.mood)}</span>` : ''}<span class="chip">${String(c.sleep).replace('.', ',')} Std. Schlaf</span></div>`);
    else if (!future) parts.push(`<p class="muted small" style="margin:0">${key === S.today ? 'Noch kein Check-in heute.' : 'Kein Check-in an diesem Tag.'}</p>`);
    if (D.deadlines.length) parts.push(D.deadlines.map((g) => `<p style="margin:0"><span class="must">⚑ Frist:</span> <a href="#ziele/${g.id}">${esc(g.result)}</a></p>`).join(''));
    if (D.due.length) {
      parts.push(`<div><p class="L" style="margin:0 0 4px">Geplant</p><ul class="list">${D.due.map((a) => `<li><input type="checkbox" class="chk" data-toggle="${a.id}" aria-label="Erledigt: ${esc(a.title)}">
        <span class="t"><span class="dot" style="background:${esc(area(a.area_id).color)};margin-right:6px"></span>${esc(a.title)} <span class="muted small">${a.minutes} Min.</span></span>
        <span class="ctl"><label class="sr" for="cd${a.id}">Verschieben</label><input type="date" id="cd${a.id}" data-due="${a.id}" value="${esc(a.due)}"><button class="x" data-del="${a.id}" aria-label="Löschen">×</button></span></li>`).join('')}</ul></div>`);
    }
    if (D.done.length) {
      parts.push(`<div><p class="L" style="margin:0 0 4px">Erledigt · ${D.done.length}</p><ul class="list">${D.done.map((a) => `<li><span class="dot" style="background:${esc(area(a.area_id).color)}"></span><span class="t">${esc(a.title)}</span></li>`).join('')}</ul></div>`);
    }
    if (D.routines) parts.push(`<p class="small" style="margin:0">${D.routines} ${D.routines === 1 ? 'Routine' : 'Routinen'} abgehakt</p>`);
    if (D.reflection && (D.reflection.text || D.reflection.rating)) {
      parts.push(`<div class="card soft" style="padding:12px 14px"><p class="L" style="margin:0 0 4px">Rückblick · ${['zäh', 'naja', 'okay', 'gut', 'super'][(D.reflection.rating || 3) - 1]}</p>${D.reflection.text ? `<p style="margin:0">${esc(D.reflection.text)}</p>` : ''}</div>`);
    }
    if (!parts.length) parts.push('<p class="muted small" style="margin:0">Noch nichts geplant.</p>');
    const form = canPlan ? `<form id="calAdd" class="form" style="border-top:1px solid var(--line);padding-top:12px">
        <div><label for="caT">${key === S.today ? 'Etwas für heute einplanen' : 'Etwas für diesen Tag planen'}</label><input id="caT" maxlength="255" placeholder="z. B. Zahnarzt anrufen" required></div>
        <div class="inline"><select id="caA" aria-label="Lebensbereich">${areaOptions(areaSel || S.areas[0]?.id)}</select><select id="caM" aria-label="Dauer" style="max-width:110px">${minOptions(10)}</select></div>
        <div><button class="btn pri">Einplanen</button></div></form>` : '';
    return `<section class="card stack" id="dayCard" style="gap:14px"><h2 style="margin:0">${esc(dayLabel(key) === shortDate(key) ? longDate(key) : dayLabel(key) + ', ' + dt(key).toLocaleDateString('de-DE', { day: 'numeric', month: 'long' }))}</h2>${parts.join('')}${form}</section>`;
  }

  function vKalender() {
    if (!cal.month) { cal.month = S.today.slice(0, 7); cal.sel = S.today; }
    if ((cal.forS !== S || !cal.data || cal.data.month !== cal.month) && !cal.loading) loadCal();
    const data = cal.data && cal.data.month === cal.month ? cal.data : null;
    const [y, m] = cal.month.split('-').map(Number);
    const first = new Date(y, m - 1, 1);
    const lead = (first.getDay() + 6) % 7;
    const n = new Date(y, m, 0).getDate();
    const cells = [];
    for (let i = 0; i < lead; i++) cells.push('<span></span>');
    for (let d = 1; d <= n; d++) {
      const key = `${cal.month}-${String(d).padStart(2, '0')}`;
      const D = data && data.days[key];
      const c = D && D.checkin;
      const label = [longDate(key), c ? `Energie ${c.energy}` : '', D && D.done.length ? `${D.done.length} erledigt` : '', D && D.due.length ? `${D.due.length} geplant` : ''].filter(Boolean).join(', ');
      cells.push(`<button type="button" data-day="${key}" class="${key === S.today ? 'today' : ''}" aria-pressed="${key === cal.sel}" aria-label="${esc(label)}">
        ${D && D.deadlines.length ? '<span class="flag">⚑</span>' : ''}${D && D.due.length ? '<span class="due"></span>' : ''}
        <b>${d}</b>${c ? `<span class="e" style="background:${energyColor(c.energy)}"></span>` : ''}${D && D.done.length ? `<small>${D.done.length} ✓</small>` : ''}</button>`);
    }
    const days = [];
    for (let i = 13; i >= 0; i--) { const key = addDays(S.today, -i); days.push({ key, h: S.history.find((x) => x.day === key) }); }
    return `<header class="head"><div><h1>Kalender</h1><p class="muted" style="margin:6px 0 0">Was war, was kommt. Muster erkennen, ohne dich zu bewerten.</p></div></header>
      <div class="grid3">
        <section class="card span2">
          <div class="calhead"><button class="iconbtn" data-calnav="-1" aria-label="Voriger Monat">‹</button>
            <h2>${esc(first.toLocaleDateString('de-DE', { month: 'long', year: 'numeric' }))}${cal.loading ? ' <span class="spin"></span>' : ''}</h2>
            <div class="row" style="gap:4px">${cal.month !== S.today.slice(0, 7) ? '<button class="btn sm" data-calnav="0">Heute</button>' : ''}<button class="iconbtn" data-calnav="1" aria-label="Nächster Monat">›</button></div></div>
          <div class="cal">${['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'].map((w) => `<span class="wd">${w}</span>`).join('')}${cells.join('')}</div>
          <div class="legend"><span><i style="background:${energyColor(1)}"></i><i style="background:${energyColor(3)}"></i><i style="background:${energyColor(5)}"></i>Energie</span><span><span class="dot" style="background:var(--acc);width:7px;height:7px"></span> geplant</span><span>✓ erledigt</span><span class="must">⚑ Frist</span></div>
        </section>
        ${vDay(cal.sel)}
      </div>
      <div class="grid2">
        ${vStreakCard()}
        <section class="card"><h2>Energie der letzten 14 Tage</h2>
          <div class="bars">${days.map((d) => `<div title="${esc(shortDate(d.key))}${d.h ? ': Energie ' + d.h.energy + (d.h.mood ? ', ' + esc(d.h.mood) : '') : ': kein Check-in'}"><i style="height:${d.h ? d.h.energy * 20 : 3}%;${d.h ? 'background:' + energyColor(+d.h.energy) : 'background:var(--line)'}"></i>${dt(d.key).getDate()}</div>`).join('')}</div>
          <ul class="list" style="margin-top:12px">${S.areas.map((a) => `<li><span class="dot" style="background:${esc(a.color)}"></span><span class="t">${esc(a.name)}</span><span class="m">${a.done_week} von ${a.weekly_target} diese Woche</span></li>`).join('')}</ul></section>
      </div>
      ${vReflectionCard()}
      ${S.reflections.length ? `<section class="card"><h2>Was gut lief</h2><ul class="list">${S.reflections.map((r) => `<li><span class="m" style="min-width:90px">${esc(shortDate(r.day))}</span><span class="t">${esc(r.text)}</span></li>`).join('')}</ul></section>` : ''}`;
  }

  // ---------- views: areas ----------
  function vBereiche() {
    if (!areaSel || !S.areas.some((a) => a.id === areaSel)) areaSel = S.areas[0]?.id;
    const a = area(areaSel);
    const goals = S.goals.filter((g) => g.area_id === a.id);
    const acts = S.actions.filter((x) => x.area_id === a.id);
    const open = acts.filter((x) => x.status === 'open');
    const done = acts.filter((x) => x.status === 'done' && x.done_at >= S.week_start);
    const goalName = (id) => (S.goals.find((g) => g.id === id) || {}).result;
    return `<header class="head"><div><p class="muted" style="margin:0">Lebensbereiche</p><h1>${esc(a.name)}</h1></div>
      <div class="row"><label for="target" class="small" style="margin:0">Wochenziel</label><select id="target" style="width:auto">${Array.from({ length: 14 }, (_, i) => i + 1).map((n) => `<option${n === a.weekly_target ? ' selected' : ''}>${n}</option>`).join('')}</select><span class="muted small">Haken pro Woche</span></div></header>
      <div class="tabs" role="group" aria-label="Bereich wählen">${S.areas.map((x) => `<button data-areatab="${x.id}" aria-pressed="${x.id === a.id}"><span class="dot" style="background:${esc(x.color)}"></span>${esc(x.name)} <span class="small" style="opacity:.7">${x.done_week}/${x.weekly_target}</span></button>`).join('')}</div>

      <div class="grid2">
        <section class="card"><div class="row" style="justify-content:space-between;margin-bottom:8px"><h2 style="margin:0">Ziele</h2><button class="btn sm" id="newGoalArea">Neues Ziel</button></div>
          <ul class="list">${goals.map((g) => `<li><span class="t"><a href="#ziele/${g.id}" style="font-weight:600">${esc(g.result)}</a><br><span class="muted small">${esc(deadlineText(g.deadline))}</span></span>
            <span class="ctl"><span class="m">${g.done}/${g.total}</span></span>
            <span class="meter" style="flex-basis:100%"><i style="width:${goalPct(g)}%;background:${esc(a.color)}"></i></span></li>`).join('') || '<li class="muted small">Noch kein Ziel in diesem Bereich.</li>'}</ul>
        </section>

        <section class="card"><h2>Offene Aktionen</h2>
          <ul class="list">${open.map((x) => `<li><input type="checkbox" class="chk" data-toggle="${x.id}" aria-label="Erledigt: ${esc(x.title)}">
            <span class="t">${x.must ? '<span class="must" title="Must">★ </span>' : ''}${esc(x.title)}${x.goal_id || x.due ? `<br><span class="muted small">${esc([x.due ? dueLabel(x.due) : '', goalName(x.goal_id) || ''].filter(Boolean).join(' · '))}</span>` : ''}</span>
            <span class="ctl"><span class="m">${x.minutes} Min.</span>
            <button class="btn sm" data-plan="${x.id}" title="Für heute einplanen">Heute</button>
            <button class="x" data-mustt="${x.id}" aria-label="Must umschalten" title="Must: die wenigen Aktionen, die am meisten bewirken" style="color:${x.must ? 'var(--must)' : 'var(--mute)'}">★</button>
            <button class="x" data-del="${x.id}" aria-label="Löschen">×</button></span></li>`).join('') || '<li class="muted small">Keine offenen Aktionen.</li>'}</ul>
          <form id="actForm" class="form" style="margin-top:12px;border-top:1px solid var(--line);padding-top:12px">
            <div class="two"><div><label for="aT">Neue Aktion</label><input id="aT" maxlength="255" placeholder="Mit einem Verb beginnen" required></div>
            <div><label for="aM">Dauer</label><select id="aM">${minOptions(10)}</select></div></div>
            ${goals.length ? `<div><label for="aG">Gehört zu Ziel</label><select id="aG"><option value="">kein Ziel</option>${goals.map((g) => `<option value="${g.id}">${esc(g.result)}</option>`).join('')}</select></div>` : ''}
            <div class="row"><label style="display:flex;gap:8px;align-items:center;font-weight:500;margin:0"><input type="checkbox" id="aMust" style="width:20px;min-height:20px"> Must</label><button class="btn pri">Hinzufügen</button></div>
          </form>
          ${done.length ? `<details style="margin-top:12px"><summary class="muted small">${done.length} diese Woche erledigt</summary><ul class="list">${done.map((x) => `<li class="done"><input type="checkbox" class="chk" data-toggle="${x.id}" checked aria-label="Wieder öffnen: ${esc(x.title)}"><span class="t">${esc(x.title)}</span></li>`).join('')}</ul></details>` : ''}
        </section>
      </div>

      <section class="card"><h2>Routinen in ${esc(a.name)}</h2>
        <ul class="list">${S.routines.filter((r) => r.area_id === a.id).map((r) => `<li class="${r.done ? 'done' : ''}"><input type="checkbox" class="chk" data-routine="${r.id}" ${r.done ? 'checked' : ''} aria-label="${esc(r.title)}"><span class="t">${esc(r.title)}</span><button class="x" data-routinedel="${r.id}" aria-label="Routine entfernen">×</button></li>`).join('') || '<li class="muted small">Noch keine Routinen.</li>'}</ul>
        <form id="routForm" class="inline" style="margin-top:10px"><label for="rT" class="sr">Neue Routine</label><input id="rT" maxlength="160" placeholder="z. B. Vitamin D nehmen"><button class="btn pri">Dazu</button></form>
      </section>`;
  }

  // ---------- views: coach ----------
  function vCoach() {
    if (!S.coach.enabled) {
      return `<header class="head"><h1>Dein Coach</h1></header><section class="card coach"><p style="margin:0">${coachSetupText()}</p></section>`;
    }
    const msgs = S.coach.chat.map((m) => `<div class="msg ${m.role === 'user' ? 'user' : 'assistant'}">${esc(m.content)}</div>`).join('');
    return `<header class="head"><div><h1>Dein Coach</h1><p class="muted" style="margin:6px 0 0">Kennt deinen Check-in, deinen Plan und deine Ziele. Ersetzt keine Ärztin und keine Therapie.</p></div></header>
      <div class="chat" id="chat">${msgs || '<div class="msg assistant">Hi! Was beschäftigt dich gerade? Du kannst mir auch einfach sagen, dass du nicht anfangen kannst. Dann finden wir zusammen den kleinsten Schritt.</div>'}
      ${pending.chat ? `<div class="msg user">${esc(pending.chat)}</div><div class="msg assistant"><span class="spin"></span></div>` : ''}</div>
      <form class="composer" id="chatForm"><label for="chatIn" class="sr">Nachricht</label><textarea id="chatIn" placeholder="Schreib deinem Coach …" maxlength="2000"></textarea><button class="btn pri" ${pending.chat ? 'disabled' : ''}>Senden</button></form>
      <div class="row">${['Ich kann nicht anfangen.', 'Ich bin überfordert.', 'Was ist heute das Wichtigste?', 'Hilf mir, ein Ziel zu planen.'].map((t) => `<button class="btn sm" data-prompt="${esc(t)}">${esc(t)}</button>`).join('')}</div>`;
  }

  function coachSetupText() {
    if (S.coach.status === 'no_vendor') {
      return 'Der API-Schlüssel ist da. Es fehlt noch der Ordner <code>vendor/</code>: Führe auf dem Server im App-Ordner einmal <code>composer install --no-dev</code> aus, dann ist der Coach sofort aktiv.';
    }
    return 'Der Coach ist noch nicht eingerichtet. Trag deinen API-Schlüssel in <code>config.php</code> bei <code>anthropic_api_key</code> ein.';
  }

  // ---------- views: account ----------
  const kmsg = (k) => pending.k && pending.k.sec === k ? `<p class="small" role="status" style="margin:0;${pending.k.err ? 'color:var(--err)' : ''}">${esc(pending.k.text)}</p>${pending.k.link ? `<div class="inline"><input readonly value="${esc(pending.k.link)}" id="linkOut" aria-label="Link"><button class="btn sm" id="copyLink" type="button">Kopieren</button></div>` : ''}` : '';
  const toggle = (id, on, label) => `<label style="display:flex;gap:10px;align-items:center;font-weight:500;margin:0;flex:1 1 220px"><input type="checkbox" class="chk" data-pref="${id}" ${on ? 'checked' : ''}> ${label}</label>`;

  function vKonto() {
    const me = S.me, p = me.prefs, th = theme();
    const users = S.users.map((u) => {
      const status = !u.active ? 'deaktiviert' : u.invited ? 'eingeladen' : u.last_seen ? 'zuletzt ' + shortDate(u.last_seen.slice(0, 10)) : 'aktiv';
      const self = u.id === me.id;
      return `<li><span class="t"><b>${esc(u.name)}</b>${u.role === 'admin' ? ' <span class="chip" style="padding:2px 8px;font-size:12px">Admin</span>' : ''}${self ? ' <span class="muted small">(du)</span>' : ''}<br><span class="muted small">${esc(u.email || 'keine E-Mail')} · ${esc(status)}</span></span>
        ${self ? '' : `<span class="ctl"><button class="btn sm" data-ulink="${u.id}">${u.invited ? 'Einladung' : 'Passwort-Link'}</button>
          <button class="btn sm ghost" data-urole="${u.id}" data-to="${u.role === 'admin' ? 'user' : 'admin'}">${u.role === 'admin' ? 'Kein Admin' : 'Zum Admin'}</button>
          <button class="btn sm ghost" data-uactive="${u.id}" data-to="${u.active ? 0 : 1}">${u.active ? 'Sperren' : 'Entsperren'}</button>
          <button class="x" data-udel="${u.id}" aria-label="${esc(u.name)} löschen">×</button></span>`}</li>`;
    }).join('');
    const cron = S.mail.last_cron ? `Letzter Lauf: ${esc(S.mail.last_cron.slice(0, 16).replace('T', ' '))}` : 'Der Server-Job für E-Mails ist noch nicht eingerichtet (siehe README → E-Mails).';
    return `<header class="head"><div><h1>Konto &amp; Einstellungen</h1><p class="muted" style="margin:6px 0 0">Angemeldet als ${esc(me.name)}${me.role === 'admin' ? ' · Admin' : ''}</p></div></header>
      <div class="grid2">
        <section class="card"><h2>Profil</h2><form id="meForm" class="form">
          <div><label for="meN">Name</label><input id="meN" value="${esc(me.name)}" maxlength="80" required></div>
          <div><label for="meE">E-Mail (für Motivations-Mails und Passwort vergessen)</label><input id="meE" type="email" value="${esc(me.email || '')}"></div>
          <div><button class="btn pri">Speichern</button></div>${kmsg('me')}</form></section>

        <section class="card stack" style="gap:12px"><h2 style="margin:0">Motivations-E-Mails</h2>
          ${me.email ? '' : '<p class="small" style="margin:0;color:var(--acc-ink)">Trag links deine E-Mail-Adresse ein, dann kommen die Mails.</p>'}
          <div class="row">${toggle('mail_morning', p.mail_morning, 'Morgens: Plan, Serie, Impuls')}<input type="time" data-pref="morning_time" value="${esc(p.morning_time)}" style="width:auto" aria-label="Uhrzeit morgens"></div>
          <div class="row">${toggle('mail_evening', p.mail_evening, 'Abends: Serie retten oder Rückblick')}<input type="time" data-pref="evening_time" value="${esc(p.evening_time)}" style="width:auto" aria-label="Uhrzeit abends"></div>
          <div class="row">${toggle('mail_weekly', p.mail_weekly, 'Sonntags 18 Uhr: Wochenrückblick')}</div>
          <div class="inline"><select id="mailKind" aria-label="Welche Mail"><option value="morning">Morgen-Mail</option><option value="evening">Abend-Mail</option><option value="weekly">Wochenrückblick</option></select><button class="btn" id="mailTest" ${me.email ? '' : 'disabled'}>${pending.mailTest ? '<span class="spin"></span>' : 'Test senden'}</button></div>
          ${kmsg('mail')}
          ${me.role === 'admin' ? `<p class="muted small" style="margin:0">${cron}</p>` : ''}</section>

        <section class="card stack" style="gap:12px"><h2 style="margin:0">Coach</h2>
          ${S.coach.enabled ? '<p style="margin:0">Eingerichtet. Teste hier, ob die Verbindung steht.</p>' : `<p style="margin:0">${coachSetupText()}</p>`}
          <div><button class="btn" id="coachTest">${pending.coachTest ? '<span class="spin"></span> Teste …' : 'Verbindung testen'}</button></div>${kmsg('coach')}</section>

        <section class="card stack" style="gap:12px"><h2 style="margin:0">Darstellung &amp; App</h2>
          <div class="seg" role="group" aria-label="Darstellung">${[['light', 'Hell'], ['system', 'Wie System'], ['dark', 'Dunkel']].map(([k, l]) => `<button type="button" data-theme-set="${k}" aria-pressed="${th === k}">${l}</button>`).join('')}</div>
          ${standalone ? '<p style="margin:0">Kompass läuft als App. ✓</p>' : installEvt ? '<div><button class="btn pri" data-install>Als App installieren</button></div>'
            : isIOS ? '<p class="small" style="margin:0">In Safari: Teilen-Symbol antippen, dann „Zum Home-Bildschirm“.</p>' : '<p class="small" style="margin:0">Im Browser-Menü (⋮) „App installieren“ oder „Zum Startbildschirm hinzufügen“ wählen.</p>'}</section>

        <section class="card"><h2>Passwort ändern</h2><form id="pwForm" class="form">
          <div><label for="pwC">Aktuelles Passwort</label><input id="pwC" type="password" autocomplete="current-password" required></div>
          <div><label for="pwN">Neues Passwort (mind. 10 Zeichen)</label><input id="pwN" type="password" autocomplete="new-password" minlength="10" required></div>
          <div><button class="btn pri">Ändern</button></div>${kmsg('pw')}</form></section>

        <section class="card stack" style="gap:12px"><h2 style="margin:0">Abmelden</h2>
          <p class="muted small" style="margin:0">Du bleibst auf diesem Gerät angemeldet, bis du dich hier abmeldest.</p>
          <form method="post" action="./"><input type="hidden" name="csrf" value="${esc(csrf)}"><button name="do" value="logout" class="btn">Abmelden</button></form></section>
      </div>
      ${me.role === 'admin' ? `<section class="card"><h2>Personen</h2>
        <p class="muted small" style="margin:-6px 0 10px">Jede Person hat eigene Ziele, Aufgaben und Check-ins. Niemand sieht die Daten der anderen.</p>
        <ul class="list">${users}</ul>
        <form id="inviteForm" class="form" style="margin-top:12px;border-top:1px solid var(--line);padding-top:12px">
          <div class="grid2"><div><label for="iN">Name</label><input id="iN" maxlength="80" required></div><div><label for="iE">E-Mail</label><input id="iE" type="email" placeholder="für die Einladung"></div></div>
          <div class="row"><label style="display:flex;gap:8px;align-items:center;font-weight:500;margin:0"><input type="checkbox" class="chk" id="iA"> Admin</label><button class="btn pri">Einladen</button></div>
          ${kmsg('users')}</form></section>` : ''}`;
  }

  async function kAct(sec, action, body, okText) {
    try {
      const j = await api(action, body);
      pending.k = { sec, text: j.message || okText, link: j.link || null };
    } catch (e) {
      pending.k = { sec, text: e.message, err: true };
    }
    render();
  }

  // ---------- render ----------
  let lastRoute = '';
  function render() {
    if (!S) return;
    const r = route();
    const key = r.name + '/' + (r.param || '');
    document.querySelectorAll('[data-nav]').forEach((a) => { if (a.dataset.nav === r.name) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
    const st = S.streak;
    $('#streak').innerHTML = `<b>${FLAME}${tage(st.days)}</b>in Folge eingecheckt · ${st.jokers_left} Joker frei`;
    $('#streakM').innerHTML = `${FLAME}${st.days}`;
    $('#streakM').setAttribute('aria-label', `Serie: ${tage(st.days)}`);
    const keepScroll = key === lastRoute ? window.scrollY : 0;
    const kl = $('#kontoLink'); if (r.name === 'konto') kl.setAttribute('aria-current', 'page'); else kl.removeAttribute('aria-current');
    if (key !== lastRoute) pending.k = null;
    view.innerHTML = r.name === 'konto' ? vKonto() : r.name === 'bereiche' ? vBereiche() : r.name === 'coach' ? vCoach() : r.name === 'kalender' ? vKalender() : r.name === 'ziele' ? vZiele(r.param) : vHeute();
    if (r.name === 'coach') { const c = $('#chat'); if (c) c.lastElementChild?.scrollIntoView({ block: 'end' }); }
    else window.scrollTo(0, keepScroll);
    if (cal.scroll) { cal.scroll = false; if (window.innerWidth <= 960) $('#dayCard')?.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    lastRoute = key;
    document.title = S.app_name;
  }

  // ---------- events ----------
  view.addEventListener('click', async (e) => {
    const b = e.target.closest('button, [data-area]');
    if (!b) {
      if (e.target.closest('#gwCancel')) { gw = null; if (route().name === 'ziele' && !route().param) { e.preventDefault(); render(); } }
      return;
    }
    const d = b.dataset;
    if (d.energy) { ci.energy = +d.energy; render(); }
    else if (d.mood) { ci.mood = ci.mood === d.mood ? '' : d.mood; render(); }
    else if (b.id === 'ciSave') {
      b.disabled = true;
      const before = S.streak.days;
      const r = await act('checkin.save', ci, 'Dein Tag steht.');
      if (r) {
        ci = null; pending.redo = false;
        if (S.streak.days > before && MILESTONES.includes(S.streak.days)) setTimeout(() => toast(`${S.streak.days} Tage in Folge. Das ist echte Beständigkeit!`), 1500);
        if (S.coach.enabled) { pending.daily = true; render(); await act('coach.daily', {}); pending.daily = false; render(); }
      } else b.disabled = false;
    }
    else if (b.id === 'redoCheckin') { const c = S.checkin; ci = { energy: +c.energy, mood: c.mood || '', sleep: +c.sleep, must: '', must_area: S.areas[0]?.id, must_minutes: 15 }; pending.redo = true; render(); }
    else if (b.id === 'regen') act('plan.regen', {}, 'Neuer Vorschlag.');
    else if (b.id === 'addPlanBtn') act('plan.add', { id: +$('#addPlan').value });
    else if (d.unplan) act('plan.remove', { id: +d.unplan });
    else if (d.plan) act('plan.add', { id: +d.plan }, 'Für heute eingeplant.');
    else if (d.focus) openFocus(+d.focus);
    else if (b.id === 'daily') { pending.daily = true; render(); await act('coach.daily', {}); pending.daily = false; render(); }
    else if (d.area) { areaSel = +d.area; location.hash = 'bereiche'; }
    else if (d.areatab) { areaSel = +d.areatab; render(); }
    else if (d.mustt) { const x = S.actions.find((a) => a.id === +d.mustt); act('action.update', { id: x.id, must: !x.must }); }
    else if (d.del) act('action.delete', { id: +d.del });
    else if (d.routinedel) act('routine.delete', { id: +d.routinedel });
    else if (d.inboxdel) act('inbox.delete', { id: +d.inboxdel });
    else if (b.id === 'inboxSort') { pending.sort = true; render(); const r = await act('inbox.sort', {}); pending.sort = false; render(); if (r) toast(r.sorted ? `${r.sorted} Notizen als Aktionen einsortiert.` : 'Nichts davon ist eine Aufgabe.'); }
    else if (d.rating) { pending.rating = +d.rating; render(); }
    else if (d.prompt) sendChat(d.prompt);
    // install
    else if (d.install !== undefined) promptInstall();
    else if (b.id === 'installHide') { store.set('kompass-install-hide', '1'); render(); }
    // goals
    else if (b.id === 'newGoal') startWizard();
    else if (b.id === 'newGoalArea') startWizard(areaSel);
    else if (d.gwarea) { gw.area_id = +d.gwarea; render(); }
    else if (d.gwdl !== undefined) { const n = +d.gwdl; gw.pick = n; gw.deadline = n ? addDays(S.today, n) : ''; render(); }
    else if (d.gwmode) { gw.mode = d.gwmode; render(); }
    else if (b.id === 'gwBack') { gw.step--; render(); }
    else if (b.id === 'gwNext') {
      if (gw.step === 1 && !gw.result.trim()) { toast('Beschreib kurz, was du erreichen willst.'); $('#gwRes')?.focus(); return; }
      gw.step++; render(); $('.wizard textarea, .wizard input')?.focus();
    }
    else if (b.id === 'gwSave') saveWizard();
    else if (d.goalplan) planGoal(+d.goalplan, 'Neue Schritte stehen in deinem Kalender.');
    else if (d.goaledit) { editGoal = +d.goaledit; render(); window.scrollTo(0, 0); }
    else if (b.id === 'editCancel') { editGoal = null; render(); }
    else if (d.goaldone) { const r = await act('goal.done', { id: +d.goaldone }); if (r) { location.hash = 'ziele'; toast('Ziel erreicht! Nimm dir einen Moment und feier das.'); } }
    else if (d.goalarchive) { const r = await act('goal.archive', { id: +d.goalarchive }, 'Ziel archiviert.'); if (r) location.hash = 'ziele'; }
    // account
    else if (b.id === 'mailTest') { pending.mailTest = true; render(); await kAct('mail', 'mail.test', { kind: $('#mailKind').value }); pending.mailTest = false; render(); }
    else if (b.id === 'coachTest') { pending.coachTest = true; render(); await kAct('coach', 'coach.test', {}); pending.coachTest = false; render(); }
    else if (b.id === 'copyLink') { const i = $('#linkOut'); i.select(); try { await navigator.clipboard.writeText(i.value); toast('Link kopiert.'); } catch { document.execCommand('copy'); toast('Link kopiert.'); } }
    else if (d.ulink) kAct('users', 'user.link', { id: +d.ulink });
    else if (d.urole) kAct('users', 'user.update', { id: +d.urole, role: d.to }, 'Gespeichert.');
    else if (d.uactive) kAct('users', 'user.update', { id: +d.uactive, active: d.to === '1' }, d.to === '1' ? 'Entsperrt.' : 'Gesperrt. Die Person ist überall abgemeldet.');
    else if (d.udel) { const u = S.users.find((x) => x.id === +d.udel); if (u && confirm(`${u.name} und alle Daten dieser Person endgültig löschen?`)) kAct('users', 'user.delete', { id: u.id }, 'Gelöscht.'); }
    // calendar
    else if (d.day) { cal.sel = d.day; cal.scroll = true; render(); }
    else if (d.calnav !== undefined) {
      const n = +d.calnav;
      if (n === 0) { cal.month = S.today.slice(0, 7); cal.sel = S.today; }
      else { const [y, m] = cal.month.split('-').map(Number); const x = new Date(y, m - 1 + n, 1); cal.month = ymd(x).slice(0, 7); cal.sel = cal.month === S.today.slice(0, 7) ? S.today : cal.month + '-01'; }
      cal.data = null; render();
    }
  });

  view.addEventListener('change', (e) => {
    const t = e.target, d = t.dataset;
    if (d.toggle) {
      const x = S.actions.find((a) => a.id === +d.toggle) || S.plan.find((a) => a.id === +d.toggle);
      act(x && x.status === 'done' ? 'action.undo' : 'action.done', { id: +d.toggle }, x && x.status === 'done' ? 'Wieder offen.' : cheer());
    }
    else if (d.due) act('action.update', { id: +d.due, due: t.value || null }, t.value ? `Geplant: ${dayLabel(t.value)}` : 'Datum entfernt.');
    else if (d.routine) act('routine.toggle', { id: +d.routine });
    else if (d.assign && t.value) act('inbox.assign', { id: +d.assign, area_id: +t.value }, 'Als Aktion angelegt.');
    else if (d.pref) act('me.prefs', { [d.pref]: t.type === 'checkbox' ? t.checked : t.value }, 'Gespeichert.');
    else if (t.id === 'target') act('area.update', { id: areaSel, weekly_target: +t.value });
    else if (t.id === 'ciSleep') ci.sleep = +t.value;
    else if (t.id === 'ciArea') ci.must_area = +t.value;
    else if (t.id === 'ciMin') ci.must_minutes = +t.value;
  });

  view.addEventListener('input', (e) => {
    const t = e.target;
    if (t.id === 'ciMust') ci.must = t.value;
    else if (gw && t.dataset.gw) {
      gw[t.dataset.gw] = t.value;
      if (t.dataset.gw === 'deadline') gw.pick = null;
      if (t.dataset.gw === 'purpose') { const n = $('#gwNext'); if (n) n.textContent = t.value.trim() ? 'Weiter' : 'Überspringen'; }
    }
    else if (gw && t.dataset.gwstep) gw.steps[+t.dataset.gwstep] = t.value;
  });

  view.addEventListener('keydown', (e) => {
    if (e.target.id === 'chatIn' && e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); $('#chatForm').requestSubmit(); }
  });

  view.addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target;
    if (f.id === 'parkForm') { const v = $('#parkIn').value.trim(); if (v) act('inbox.add', { text: v }, 'Geparkt. Zurück zum Plan.'); }
    else if (f.id === 'coachQuick') { const v = $('#cq').value.trim(); if (v) { location.hash = 'coach'; sendChat(v); } }
    else if (f.id === 'chatForm') { const v = $('#chatIn').value.trim(); if (v) sendChat(v); }
    else if (f.id === 'actForm') {
      act('action.add', { area_id: areaSel, title: $('#aT').value, minutes: +$('#aM').value, must: $('#aMust').checked, goal_id: $('#aG') ? +$('#aG').value || null : null }, 'Aktion angelegt.');
    }
    else if (f.id === 'goalAct') {
      const g = S.goals.find((x) => x.id === +f.dataset.goal);
      const due = $('#gaD').value || null;
      act('action.add', { area_id: g.area_id, goal_id: g.id, title: $('#gaT').value, minutes: +$('#gaM').value, due }, due ? `Geplant: ${dayLabel(due)}` : 'Schritt angelegt.');
    }
    else if (f.id === 'goalEdit') {
      const r = await act('goal.save', { id: editGoal, area_id: +$('#eArea').value, result: $('#eRes').value, purpose: $('#ePur').value, deadline: $('#eDl').value, role: $('#eRole').value }, 'Ziel gespeichert.');
      if (r) { editGoal = null; render(); }
    }
    else if (f.id === 'calAdd') {
      act('action.add', { area_id: +$('#caA').value, title: $('#caT').value, minutes: +$('#caM').value, due: cal.sel }, `Geplant: ${dayLabel(cal.sel)}`);
    }
    else if (f.id === 'meForm') kAct('me', 'me.update', { name: $('#meN').value, email: $('#meE').value }, 'Gespeichert.');
    else if (f.id === 'pwForm') kAct('pw', 'me.password', { current: $('#pwC').value, password: $('#pwN').value }, 'Passwort geändert.');
    else if (f.id === 'inviteForm') kAct('users', 'user.invite', { name: $('#iN').value, email: $('#iE').value, role: $('#iA').checked ? 'admin' : 'user' });
    else if (f.id === 'routForm') { const v = $('#rT').value.trim(); if (v) act('routine.add', { area_id: areaSel, title: v }); }
    else if (f.id === 'reflForm') {
      const r = await act('reflection.save', { rating: pending.rating ?? S.reflection?.rating ?? 3, text: $('#reflText').value }, 'Gespeichert. Gut gemacht heute.');
      if (r) pending.rating = undefined;
    }
  });

  async function sendChat(text) {
    pending.chat = text;
    render();
    await act('coach.chat', { text });
    pending.chat = null;
    render();
  }

  // ---------- focus mode ----------
  const F = { el: $('#focus'), id: null, total: 0, end: 0, left: 0, paused: false, timer: null, audio: null, rang: false };

  function openFocus(id) {
    const a = S.actions.find((x) => x.id === id) || S.plan.find((x) => x.id === id);
    if (!a) return;
    Object.assign(F, { id, total: a.minutes * 60, left: a.minutes * 60, end: Date.now() + a.minutes * 60000, paused: false, rang: false });
    try { F.audio = F.audio || new (window.AudioContext || window.webkitAudioContext)(); } catch { F.audio = null; }
    drawFocus(a);
    F.el.hidden = false;
    document.body.style.overflow = 'hidden';
    clearInterval(F.timer);
    F.timer = setInterval(tick, 500);
    tick();
    $('#fDone').focus();
  }

  function drawFocus(a) {
    const ar = area(a.area_id);
    const idx = S.plan.findIndex((x) => x.id === a.id);
    F.el.innerHTML = `<div class="in">
      <div class="top"><button class="link" id="fClose" style="color:inherit">‹ Zurück</button><span>${idx >= 0 ? `Schritt ${idx + 1} von ${S.plan.length}` : 'Fokus'}</span></div>
      <div><div style="color:${esc(ar.color)};font-weight:600;font-size:14px">${esc(ar.name)}${a.must ? ' · Must' : ''}</div><h1>${esc(a.title)}</h1></div>
      <div class="ring"><svg viewBox="0 0 240 240" aria-hidden="true"><circle cx="120" cy="120" r="104" fill="none" stroke="var(--pl-line)" stroke-width="16"/><circle id="fArc" cx="120" cy="120" r="104" fill="none" stroke="#ff6b4a" stroke-width="16" stroke-linecap="round" stroke-dasharray="653.5" stroke-dashoffset="0"/></svg>
        <div class="c"><b id="fClock">0:00</b><span id="fSub" style="color:var(--pl-mute);font-size:14px">von ${a.minutes} Min.</span></div></div>
      <div class="acts"><button class="btn ok" id="fDone">Erledigt</button><button class="btn" id="fSplit">Zu groß</button><button class="btn" id="fPause">Pausieren</button></div>
      <p id="fHint" style="margin:0;text-align:center;color:var(--pl-mute)">Nur dieser eine Schritt. Alles andere wartet.</p>
      <form class="park" id="fPark"><label for="fParkIn" class="sr">Gedanke parken</label><input id="fParkIn" placeholder="Abgelenkt? Gedanke hier parken" maxlength="255"><button class="btn">Parken</button></form>
    </div>`;
  }

  function tick() {
    if (F.el.hidden) return;
    const left = F.paused ? F.left : Math.max(0, Math.round((F.end - Date.now()) / 1000));
    const m = Math.floor(left / 60), s = left % 60;
    $('#fClock').textContent = m + ':' + String(s).padStart(2, '0');
    $('#fArc').setAttribute('stroke-dashoffset', String(653.5 * (1 - left / Math.max(1, F.total))));
    if (left === 0 && !F.rang) {
      F.rang = true;
      beep();
      $('#fHint').innerHTML = 'Zeit um. Fertig? Dann „Erledigt“. Noch nicht? <button class="link" id="fMore" style="color:inherit">5 Minuten mehr</button>';
    }
  }

  function beep() {
    if (!F.audio) return;
    try {
      const o = F.audio.createOscillator(), g = F.audio.createGain();
      o.frequency.value = 660; g.gain.setValueAtTime(0.2, F.audio.currentTime);
      g.gain.exponentialRampToValueAtTime(0.001, F.audio.currentTime + 1.2);
      o.connect(g).connect(F.audio.destination); o.start(); o.stop(F.audio.currentTime + 1.2);
    } catch { /* sound is optional */ }
    if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
  }

  function closeFocus() {
    clearInterval(F.timer);
    F.el.hidden = true;
    document.body.style.overflow = '';
  }

  F.el.addEventListener('click', async (e) => {
    const b = e.target.closest('button');
    if (!b) return;
    if (b.id === 'fClose') closeFocus();
    else if (b.id === 'fDone') {
      closeFocus();
      await act('action.done', { id: F.id }, cheer());
      const next = S.plan.find((x) => x.status === 'open');
      if (next) setTimeout(() => toast(`Als Nächstes: ${next.title}. Oder erst Pause.`), 2000);
    }
    else if (b.id === 'fPause') {
      if (F.paused) { F.end = Date.now() + F.left * 1000; F.paused = false; b.textContent = 'Pausieren'; }
      else { F.left = Math.max(0, Math.round((F.end - Date.now()) / 1000)); F.paused = true; b.textContent = 'Weiter'; }
    }
    else if (b.id === 'fMore') { F.end = Date.now() + 300000; F.total = 300; F.rang = false; F.paused = false; $('#fHint').textContent = 'Noch 5 Minuten. Du bist fast da.'; }
    else if (b.id === 'fSplit') {
      b.disabled = true; b.innerHTML = '<span class="spin"></span>';
      try {
        const j = await api('action.split', { id: F.id });
        render();
        if (j.first) openFocus(j.first);
        toast('Kleiner gemacht. Fang mit diesem Schritt an.');
      } catch (err) { toast(err.message); b.disabled = false; b.textContent = 'Zu groß'; }
    }
  });

  F.el.addEventListener('submit', (e) => {
    e.preventDefault();
    const v = $('#fParkIn').value.trim();
    if (!v) return;
    api('inbox.add', { text: v }).then(() => { $('#fParkIn').value = ''; toast('Geparkt. Weiter im Fokus.'); }).catch((err) => toast(err.message));
  });

  // ---------- theme and install ----------
  const mq = window.matchMedia('(prefers-color-scheme: dark)');
  const theme = () => store.get('kompass-theme') || 'light';
  function applyTheme(t) {
    document.documentElement.setAttribute('data-theme', t);
    const dark = t === 'dark' || (t === 'system' && mq.matches);
    $('meta[name="theme-color"]').setAttribute('content', dark ? '#0e1513' : '#ffffff');
  }
  mq.addEventListener?.('change', () => applyTheme(theme()));

  async function promptInstall() {
    if (!installEvt) return;
    installEvt.prompt();
    const choice = await installEvt.userChoice.catch(() => null);
    installEvt = null;
    if (choice && choice.outcome === 'accepted') toast('Installiert. Du findest Kompass jetzt auf deinem Startbildschirm.');
    render();
  }

  document.addEventListener('click', (e) => {
    const tb = e.target.closest('[data-theme-set]');
    if (tb) { store.set('kompass-theme', tb.dataset.themeSet); applyTheme(tb.dataset.themeSet); render(); }
  });

  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); installEvt = e; render(); });
  window.addEventListener('appinstalled', () => { installEvt = null; render(); });
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => { /* app works without it */ });

  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !F.el.hidden) closeFocus(); });
  window.addEventListener('hashchange', () => {
    const r = route();
    if (r.name !== 'ziele') gw = null;
    if (!r.param) editGoal = null;
    render();
    view.focus({ preventScroll: true });
  });

  // Reload the state when the app comes back to the foreground (a new day may have started).
  let lastLoad = Date.now();
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && Date.now() - lastLoad > 60000 && F.el.hidden) load();
  });

  async function load() {
    try { await api('state'); lastLoad = Date.now(); render(); }
    catch (e) { view.innerHTML = `<p class="err">${esc(e.message)}</p><button class="btn" id="reload">Neu laden</button>`; $('#reload').addEventListener('click', () => location.reload()); }
  }
  load();
})();

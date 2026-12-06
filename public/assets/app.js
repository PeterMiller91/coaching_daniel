(() => {
  'use strict';

  const csrf = document.querySelector('meta[name="csrf"]').content;
  const $ = (s, el = document) => el.querySelector(s);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const view = $('#view');

  let S = null;
  let areaSel = null;
  let ci = null;
  let pending = {};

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
      toast(e.message, true);
      return null;
    }
  }

  function toast(text) {
    const t = $('#toast');
    t.textContent = text;
    t.classList.add('show');
    clearTimeout(toast.h);
    toast.h = setTimeout(() => t.classList.remove('show'), 2600);
  }

  const cheer = () => ['Erledigt. Genau so.', 'Ein Haken mehr. Das zählt.', 'Stark. Weiter oder Pause, beides ist okay.', 'Geschafft. Gönn dir einen Atemzug.'][Math.floor(Math.random() * 4)];

  // ---------- helpers ----------
  const area = (id) => S.areas.find((a) => a.id === id) || { name: '', color: '#999' };
  const greet = () => { const h = new Date().getHours(); return h < 11 ? 'Guten Morgen' : h < 18 ? 'Hallo' : 'Guten Abend'; };
  const longDate = (d) => new Date(d + 'T12:00:00').toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' });
  const shortDate = (d) => new Date(d + 'T12:00:00').toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric' });
  const pct = (a) => Math.min(100, Math.round(a.done_week / Math.max(1, a.weekly_target) * 100));
  const areaOptions = (sel) => S.areas.map((a) => `<option value="${a.id}"${a.id === sel ? ' selected' : ''}>${esc(a.name)}</option>`).join('');

  // ---------- views ----------
  function vCheckin() {
    if (!ci) ci = { energy: 3, mood: '', sleep: 7, meds: 'ja', must: '', must_area: S.areas[0]?.id, must_minutes: 15 };
    const moods = ['klar', 'motiviert', 'unruhig', 'müde', 'überfordert', 'traurig'];
    return `<section class="card checkin" aria-labelledby="ciH">
      <div><h2 id="ciH" style="margin:0">Check-in · 30 Sekunden</h2><p class="muted small" style="margin:4px 0 0">Danach schlägt dir die App 3 Dinge vor, die zu deiner Energie passen.</p></div>
      <div><label>Wie viel Energie hast du gerade?</label>
        <div class="scale" role="group" aria-label="Energie">${[1, 2, 3, 4, 5].map((n) => `<button type="button" data-energy="${n}" aria-pressed="${ci.energy === n}">${n}</button>`).join('')}</div>
        <div class="ends"><span>leer</span><span>voll da</span></div></div>
      <div><label>Wie fühlt sich dein Kopf an?</label>
        <div class="pills" role="group" aria-label="Stimmung">${moods.map((m) => `<button type="button" data-mood="${m}" aria-pressed="${ci.mood === m}">${m}</button>`).join('')}</div></div>
      <div class="grid2">
        <div><label for="ciSleep">Geschlafen (Stunden)</label><select id="ciSleep">${Array.from({ length: 21 }, (_, i) => 3 + i * 0.5).map((h) => `<option value="${h}"${h === ci.sleep ? ' selected' : ''}>${String(h).replace('.', ',')}</option>`).join('')}</select></div>
        <div><label>Medikament</label><div class="pills" role="group" aria-label="Medikament">${['ja', 'nein', 'entfällt'].map((m) => `<button type="button" data-meds="${m}" aria-pressed="${ci.meds === m}">${m}</button>`).join('')}</div></div>
      </div>
      <div><label for="ciMust">Was muss heute auf jeden Fall passieren? (optional)</label>
        <input id="ciMust" value="${esc(ci.must)}" placeholder="z. B. Kontoauszüge sortieren" maxlength="255">
        <div class="inline" style="margin-top:8px"><select id="ciArea" aria-label="Lebensbereich">${areaOptions(ci.must_area)}</select>
        <select id="ciMin" aria-label="Minuten" style="max-width:130px">${[5, 10, 15, 20, 30, 45, 60].map((m) => `<option value="${m}"${m === ci.must_minutes ? ' selected' : ''}>${m} Min.</option>`).join('')}</select></div></div>
      <button class="btn pri" id="ciSave" style="min-height:52px">Meinen Tag planen</button>
    </section>`;
  }

  function vPlan() {
    const open = S.actions.filter((a) => a.status === 'open' && !S.plan.some((p) => p.id === a.id));
    const firstOpen = S.plan.find((a) => a.status === 'open');
    const total = S.plan.reduce((s, a) => s + a.minutes, 0);
    const tasks = S.plan.map((a) => {
      const ar = area(a.area_id), done = a.status === 'done';
      return `<div class="task${done ? ' done' : ''}${a === firstOpen ? ' first' : ''}">
        <input type="checkbox" class="chk" data-toggle="${a.id}" ${done ? 'checked' : ''} aria-label="Erledigt: ${esc(a.title)}">
        <span class="bar" style="background:${esc(ar.color)}"></span>
        <div class="t"><small>${esc(ar.name)}${a.must ? ' · Must' : ''}</small><span>${esc(a.title)}</span></div>
        <span class="min">${a.minutes} Min.</span>
        ${done ? '' : `<button class="btn sm${a === firstOpen ? ' acc' : ''}" data-focus="${a.id}">Starten</button>`}
        <button class="btn sm ghost" data-unplan="${a.id}" aria-label="Aus dem Plan nehmen" title="Aus dem Plan nehmen" style="color:var(--dark-mute)">×</button>
      </div>`;
    }).join('');
    return `<section class="plan span2" aria-labelledby="planH">
      <div class="row" style="justify-content:space-between"><h2 id="planH" style="margin:0">Deine ${S.plan.length || 3} für heute</h2><span class="muted small">${total} Min. gesamt</span></div>
      ${tasks || '<p class="muted">Keine passende Aufgabe gefunden. Leg unter Lebensbereiche ein paar kleine Aktionen an.</p>'}
      <div class="row" style="justify-content:space-between">
        <span class="muted small">Alles andere ist geparkt. Mehr schaffen ist Bonus, keine Pflicht.</span>
        <button class="btn sm" id="regen" style="background:transparent;color:#fff;border-color:#ffffff40">Neu vorschlagen</button>
      </div>
      ${open.length ? `<div class="inline"><select id="addPlan" aria-label="Weitere Aufgabe" style="background:transparent;color:#fff;border-color:#ffffff40">${open.map((a) => `<option value="${a.id}">${esc(a.title)} (${a.minutes} Min.)</option>`).join('')}</select><button class="btn sm" id="addPlanBtn" style="background:transparent;color:#fff;border-color:#ffffff40">Dazu</button></div>` : ''}
    </section>`;
  }

  function vCoachCard() {
    if (!S.coach.enabled) {
      return `<section class="card coach"><div class="row"><span class="avatar">K</span><h2 style="margin:0">Dein Coach</h2></div>
      <p style="margin:0">Der Coach ist noch nicht eingerichtet. Trag deinen API-Schlüssel in <code>config.php</code> ein, dann bekommst du hier jeden Morgen einen Impuls.</p></section>`;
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
    return `<ul class="list">${list.map((r) => `<li class="${r.done ? 'done' : ''}"><input type="checkbox" class="chk" data-routine="${r.id}" ${r.done ? 'checked' : ''} aria-label="${esc(r.title)}" style="color:var(--ink)"><span class="t">${esc(r.title)}</span><span class="dot" style="background:${esc(area(r.area_id).color)}" title="${esc(area(r.area_id).name)}"></span></li>`).join('')}</ul>`;
  }

  function vInbox() {
    return `<section class="card"><h2>Gedanken-Parkplatz</h2>
      <form class="inline" id="parkForm"><label for="parkIn" class="sr">Gedanke parken</label><input id="parkIn" placeholder="Einfall? Hier ablegen, weitermachen." maxlength="255"><button class="btn pri">Parken</button></form>
      ${S.inbox.length ? `<ul class="list" style="margin-top:10px">${S.inbox.map((i) => `<li><span class="t">${esc(i.text)}</span>
        <select data-assign="${i.id}" aria-label="Lebensbereich zuordnen" style="max-width:150px;min-height:36px;padding:4px 8px;font-size:14px"><option value="">Zuordnen …</option>${areaOptions()}</select>
        <button class="x" data-inboxdel="${i.id}" aria-label="Löschen">×</button></li>`).join('')}</ul>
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

  function vHeute() {
    const c = S.checkin;
    const chips = c ? `<div class="row">
      <span class="chip ok">Energie ${c.energy} von 5</span>
      ${c.mood ? `<span class="chip acc">Kopf: ${esc(c.mood)}</span>` : ''}
      ${c.meds === 'ja' ? '<span class="chip">Medikament genommen</span>' : ''}
      <button class="btn sm ghost" id="redoCheckin">Check-in ändern</button></div>` : '';
    const head = `<header class="head"><div><p class="muted" style="margin:0">${esc(longDate(S.today))}</p>
      <h1>${greet()}, ${esc(S.user_name)}. ${c ? 'Heute reichen drei Dinge.' : 'Wie geht es dir?'}</h1></div>${chips}</header>`;
    if (!c || pending.redo) {
      return head + vCheckin() + `<div class="grid2"><section class="card"><h2>Routinen heute</h2>${vRoutines()}</section>${vInbox()}</div>`;
    }
    const evening = new Date().getHours() >= 17;
    return head
      + `<div class="grid3">${vPlan()}${vCoachCard()}</div>`
      + (evening ? vReflectionCard() : '')
      + vAreasGrid()
      + `<div class="grid2"><section class="card"><h2>Routinen heute</h2>${vRoutines()}</section>${vInbox()}</div>`;
  }

  function vBereiche() {
    if (!areaSel || !S.areas.some((a) => a.id === areaSel)) areaSel = S.areas[0]?.id;
    const a = area(areaSel);
    const goals = S.goals.filter((g) => g.area_id === a.id);
    const acts = S.actions.filter((x) => x.area_id === a.id);
    const open = acts.filter((x) => x.status === 'open');
    const done = acts.filter((x) => x.status === 'done');
    const goalName = (id) => (S.goals.find((g) => g.id === id) || {}).result;
    return `<header class="head"><div><p class="muted" style="margin:0">Lebensbereiche</p><h1>${esc(a.name)}</h1></div>
      <div class="row"><label for="target" class="small" style="margin:0">Wochenziel</label><select id="target" style="width:auto">${Array.from({ length: 14 }, (_, i) => i + 1).map((n) => `<option${n === a.weekly_target ? ' selected' : ''}>${n}</option>`).join('')}</select><span class="muted small">Haken pro Woche</span></div></header>
      <div class="tabs" role="group" aria-label="Bereich wählen">${S.areas.map((x) => `<button data-areatab="${x.id}" aria-pressed="${x.id === a.id}"><span class="dot" style="background:${esc(x.color)}"></span>${esc(x.name)} <span class="muted small">${x.done_week}/${x.weekly_target}</span></button>`).join('')}</div>

      <div class="grid2">
        <section class="card"><h2>Ziele nach RPM</h2>
          <div style="display:grid;gap:12px">${goals.map((g) => `<div class="goal">
            <div class="L">R · Ergebnis${g.deadline ? ' · bis ' + esc(new Date(g.deadline + 'T12:00:00').toLocaleDateString('de-DE')) : ''}</div>
            <h3>${esc(g.result)}</h3>
            ${g.role ? `<div class="small muted">Rolle: ${esc(g.role)}</div>` : ''}
            ${g.purpose.length ? `<div class="L">P · Warum</div><ul>${g.purpose.map((p) => `<li>${esc(p)}</li>`).join('')}</ul>` : ''}
            <div class="L">M · Aktionsplan: ${g.done} von ${g.total} erledigt</div>
            <div class="meter"><i style="width:${g.total ? g.done / g.total * 100 : 0}%;background:${esc(a.color)}"></i></div>
            <div class="row">${S.coach.enabled ? `<button class="btn sm" data-goalplan="${g.id}">${pending['g' + g.id] ? '<span class="spin"></span> Coach plant …' : 'Mit Coach planen'}</button>` : ''}<button class="btn sm ghost" data-goalarchive="${g.id}">Archivieren</button></div>
          </div>`).join('') || '<p class="muted small" style="margin:0">Noch kein Ziel in diesem Bereich.</p>'}</div>
          <details style="margin-top:14px"><summary class="btn sm" style="list-style:none;display:inline-flex">Neues Ziel</summary>
            <form id="goalForm" class="form" style="margin-top:12px">
              <div><label for="gRes">R · Welches Ergebnis willst du?</label><input id="gRes" required maxlength="255" placeholder="z. B. Steuererklärung 2025 abgegeben"></div>
              <div><label for="gPur">P · Warum ist dir das wichtig? (eine Zeile pro Grund)</label><textarea id="gPur" placeholder="Ich will den Kopf frei haben"></textarea></div>
              <div class="grid2"><div><label for="gDl">Bis wann?</label><input id="gDl" type="date"></div><div><label for="gRole">Deine Rolle (optional)</label><input id="gRole" maxlength="120" placeholder="z. B. jemand, der Dinge erledigt"></div></div>
              ${S.coach.enabled ? '<label style="display:flex;gap:8px;align-items:center;font-weight:500"><input type="checkbox" id="gCoach" checked style="width:20px;min-height:20px"> Coach erstellt den Aktionsplan (M)</label>' : ''}
              <div><button class="btn pri">Ziel speichern</button></div>
            </form></details>
        </section>

        <section class="card"><h2>Offene Aktionen</h2>
          <ul class="list">${open.map((x) => `<li><input type="checkbox" class="chk" data-toggle="${x.id}" aria-label="Erledigt: ${esc(x.title)}" style="color:var(--ink)">
            <span class="t">${x.must ? '<span class="must" title="Must">★ </span>' : ''}${esc(x.title)}${x.goal_id ? `<br><span class="muted small">${esc(goalName(x.goal_id) || '')}</span>` : ''}</span>
            <span class="m">${x.minutes} Min.</span>
            <button class="btn sm" data-plan="${x.id}" title="Für heute einplanen">Heute</button>
            <button class="x" data-mustt="${x.id}" aria-label="Must umschalten" title="Must: die wenigen Aktionen, die am meisten bewirken" style="color:${x.must ? '#b86e00' : 'var(--mute)'}">★</button>
            <button class="x" data-del="${x.id}" aria-label="Löschen">×</button></li>`).join('') || '<li class="muted small">Keine offenen Aktionen.</li>'}</ul>
          <form id="actForm" class="form" style="margin-top:12px;border-top:1px solid var(--line);padding-top:12px">
            <div class="two"><div><label for="aT">Neue Aktion</label><input id="aT" maxlength="255" placeholder="Mit einem Verb beginnen" required></div>
            <div><label for="aM">Minuten</label><select id="aM">${[2, 5, 10, 15, 20, 30, 45, 60].map((m) => `<option${m === 10 ? ' selected' : ''}>${m}</option>`).join('')}</select></div></div>
            ${goals.length ? `<div><label for="aG">Gehört zu Ziel</label><select id="aG"><option value="">kein Ziel</option>${goals.map((g) => `<option value="${g.id}">${esc(g.result)}</option>`).join('')}</select></div>` : ''}
            <div class="row"><label style="display:flex;gap:8px;align-items:center;font-weight:500;margin:0"><input type="checkbox" id="aMust" style="width:20px;min-height:20px"> Must</label><button class="btn pri">Hinzufügen</button></div>
          </form>
          ${done.length ? `<details style="margin-top:12px"><summary class="muted small">${done.length} diese Woche erledigt</summary><ul class="list">${done.map((x) => `<li class="done"><input type="checkbox" class="chk" data-toggle="${x.id}" checked aria-label="Wieder öffnen: ${esc(x.title)}" style="color:var(--ink)"><span class="t">${esc(x.title)}</span></li>`).join('')}</ul></details>` : ''}
        </section>
      </div>

      <section class="card"><h2>Routinen in ${esc(a.name)}</h2>
        <ul class="list">${S.routines.filter((r) => r.area_id === a.id).map((r) => `<li class="${r.done ? 'done' : ''}"><input type="checkbox" class="chk" data-routine="${r.id}" ${r.done ? 'checked' : ''} aria-label="${esc(r.title)}" style="color:var(--ink)"><span class="t">${esc(r.title)}</span><button class="x" data-routinedel="${r.id}" aria-label="Routine entfernen">×</button></li>`).join('') || '<li class="muted small">Noch keine Routinen.</li>'}</ul>
        <form id="routForm" class="inline" style="margin-top:10px"><label for="rT" class="sr">Neue Routine</label><input id="rT" maxlength="160" placeholder="z. B. Vitamin D nehmen"><button class="btn pri">Dazu</button></form>
      </section>`;
  }

  function vCoach() {
    if (!S.coach.enabled) {
      return `<header class="head"><h1>Dein Coach</h1></header><section class="card coach"><p style="margin:0">Der Coach ist noch nicht eingerichtet.</p>
        <ol style="margin:0;padding-left:20px"><li>Hol dir einen API-Schlüssel in der Claude Console (platform.claude.com).</li><li>Trag ihn in <code>config.php</code> bei <code>anthropic_api_key</code> ein.</li><li>Führe auf dem Server einmal <code>composer install --no-dev</code> aus.</li></ol></section>`;
    }
    const msgs = S.coach.chat.map((m) => `<div class="msg ${m.role === 'user' ? 'user' : 'assistant'}">${esc(m.content)}</div>`).join('');
    return `<header class="head"><div><h1>Dein Coach</h1><p class="muted" style="margin:6px 0 0">Kennt deinen Check-in, deinen Plan und deine Ziele. Ersetzt keine Ärztin und keine Therapie.</p></div></header>
      <div class="chat" id="chat">${msgs || '<div class="msg assistant">Hi! Was beschäftigt dich gerade? Du kannst mir auch einfach sagen, dass du nicht anfangen kannst. Dann finden wir zusammen den kleinsten Schritt.</div>'}
      ${pending.chat ? `<div class="msg user">${esc(pending.chat)}</div><div class="msg assistant"><span class="spin"></span></div>` : ''}</div>
      <form class="composer" id="chatForm"><label for="chatIn" class="sr">Nachricht</label><textarea id="chatIn" placeholder="Schreib deinem Coach …" maxlength="2000"></textarea><button class="btn pri" ${pending.chat ? 'disabled' : ''}>Senden</button></form>
      <div class="row">${['Ich kann nicht anfangen.', 'Ich bin überfordert.', 'Was ist heute das Wichtigste?', 'Hilf mir, ein Ziel zu planen.'].map((t) => `<button class="btn sm" data-prompt="${esc(t)}">${esc(t)}</button>`).join('')}</div>`;
  }

  function vRueckblick() {
    const days = [];
    for (let i = 13; i >= 0; i--) {
      const d = new Date(); d.setDate(d.getDate() - i);
      const key = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
      days.push({ key, h: S.history.find((x) => x.day === key) });
    }
    return `<header class="head"><div><h1>Rückblick</h1><p class="muted" style="margin:6px 0 0">Muster erkennen, ohne dich zu bewerten.</p></div></header>
      <div class="grid2">
        <section class="card"><h2>Energie der letzten 14 Tage</h2>
          <div class="bars">${days.map((d) => `<div title="${esc(shortDate(d.key))}${d.h ? ': Energie ' + d.h.energy + (d.h.mood ? ', ' + esc(d.h.mood) : '') : ': kein Check-in'}"><i style="height:${d.h ? d.h.energy * 20 : 3}%;${d.h ? '' : 'background:var(--line)'}"></i>${new Date(d.key + 'T12:00:00').getDate()}</div>`).join('')}</div>
          <p class="muted small">Graue Tage: kein Check-in. Das ist okay, die Serie verzeiht bis zu 2 Tage pro Woche.</p></section>
        <section class="card"><h2>Diese Woche</h2>
          <ul class="list">${S.areas.map((a) => `<li><span class="dot" style="background:${esc(a.color)}"></span><span class="t">${esc(a.name)}</span><span class="m">${a.done_week} von ${a.weekly_target}</span></li>`).join('')}</ul>
          <p class="muted small">Bereich hinten dran? Nimm dir dort morgen nur eine 5-Minuten-Aktion vor.</p></section>
      </div>
      ${vReflectionCard()}
      ${S.reflections.length ? `<section class="card"><h2>Was gut lief</h2><ul class="list">${S.reflections.map((r) => `<li><span class="m" style="min-width:90px">${esc(shortDate(r.day))}</span><span class="t">${esc(r.text)}</span></li>`).join('')}</ul></section>` : ''}`;
  }

  // ---------- render ----------
  function render() {
    if (!S) return;
    const route = (location.hash || '#heute').slice(1);
    const name = ['heute', 'bereiche', 'coach', 'rueckblick'].includes(route) ? route : 'heute';
    document.querySelectorAll('[data-nav]').forEach((a) => { if (a.dataset.nav === name) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
    $('#streak').innerHTML = `<b>${S.streak.days} ${S.streak.days === 1 ? 'Tag' : 'Tage'}</b>in Folge eingecheckt · ${S.streak.jokers_left} Joker frei`;
    const keepScroll = window.scrollY;
    view.innerHTML = name === 'bereiche' ? vBereiche() : name === 'coach' ? vCoach() : name === 'rueckblick' ? vRueckblick() : vHeute();
    if (name === 'coach') { const c = $('#chat'); if (c) c.lastElementChild?.scrollIntoView({ block: 'end' }); } else window.scrollTo(0, keepScroll);
    document.title = S.app_name;
  }

  // ---------- events ----------
  view.addEventListener('click', async (e) => {
    const b = e.target.closest('button, [data-area]');
    if (!b) return;
    const d = b.dataset;
    if (d.energy) { ci.energy = +d.energy; render(); }
    else if (d.mood) { ci.mood = ci.mood === d.mood ? '' : d.mood; render(); }
    else if (d.meds) { ci.meds = d.meds; render(); }
    else if (b.id === 'ciSave') {
      b.disabled = true;
      const r = await act('checkin.save', ci, 'Dein Tag steht.');
      if (r) {
        ci = null; pending.redo = false;
        if (S.coach.enabled) { pending.daily = true; render(); await act('coach.daily', {}); pending.daily = false; render(); }
      } else b.disabled = false;
    }
    else if (b.id === 'redoCheckin') { const c = S.checkin; ci = { energy: +c.energy, mood: c.mood || '', sleep: +c.sleep, meds: c.meds, must: '', must_area: S.areas[0]?.id, must_minutes: 15 }; pending.redo = true; render(); }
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
    else if (d.goalplan) { pending['g' + d.goalplan] = true; render(); await act('goal.plan', { id: +d.goalplan }, 'Dein Aktionsplan steht.'); pending['g' + d.goalplan] = false; render(); }
    else if (d.goalarchive) act('goal.archive', { id: +d.goalarchive }, 'Ziel archiviert.');
    else if (d.routinedel) act('routine.delete', { id: +d.routinedel });
    else if (d.inboxdel) act('inbox.delete', { id: +d.inboxdel });
    else if (b.id === 'inboxSort') { pending.sort = true; render(); const r = await act('inbox.sort', {}); pending.sort = false; render(); if (r) toast(r.sorted ? `${r.sorted} Notizen als Aktionen einsortiert.` : 'Nichts davon ist eine Aufgabe.'); }
    else if (d.rating) { pending.rating = +d.rating; render(); }
    else if (d.prompt) sendChat(d.prompt);
  });

  view.addEventListener('change', (e) => {
    const t = e.target, d = t.dataset;
    if (d.toggle) {
      const x = S.actions.find((a) => a.id === +d.toggle) || S.plan.find((a) => a.id === +d.toggle);
      act(x && x.status === 'done' ? 'action.undo' : 'action.done', { id: +d.toggle }, x && x.status === 'done' ? 'Wieder offen.' : cheer());
    }
    else if (d.routine) act('routine.toggle', { id: +d.routine });
    else if (d.assign && t.value) act('inbox.assign', { id: +d.assign, area_id: +t.value }, 'Als Aktion angelegt.');
    else if (t.id === 'target') act('area.update', { id: areaSel, weekly_target: +t.value });
    else if (t.id === 'ciSleep') ci.sleep = +t.value;
    else if (t.id === 'ciArea') ci.must_area = +t.value;
    else if (t.id === 'ciMin') ci.must_minutes = +t.value;
  });

  view.addEventListener('input', (e) => { if (e.target.id === 'ciMust') ci.must = e.target.value; });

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
    else if (f.id === 'routForm') { const v = $('#rT').value.trim(); if (v) act('routine.add', { area_id: areaSel, title: v }); }
    else if (f.id === 'reflForm') {
      const r = await act('reflection.save', { rating: pending.rating ?? S.reflection?.rating ?? 3, text: $('#reflText').value }, 'Gespeichert. Gut gemacht heute.');
      if (r) pending.rating = undefined;
    }
    else if (f.id === 'goalForm') {
      const withCoach = $('#gCoach')?.checked;
      const before = new Set(S.goals.map((g) => g.id));
      const r = await act('goal.save', { area_id: areaSel, result: $('#gRes').value, purpose: $('#gPur').value, deadline: $('#gDl').value, role: $('#gRole').value }, withCoach ? null : 'Ziel gespeichert.');
      const g = r && S.goals.find((x) => !before.has(x.id));
      if (g && withCoach) { pending['g' + g.id] = true; render(); await act('goal.plan', { id: g.id }, 'Ziel und Aktionsplan stehen.'); pending['g' + g.id] = false; render(); }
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
      <div class="ring"><svg viewBox="0 0 240 240" aria-hidden="true"><circle cx="120" cy="120" r="104" fill="none" stroke="#ffffff1f" stroke-width="16"/><circle id="fArc" cx="120" cy="120" r="104" fill="none" stroke="#ff6b4a" stroke-width="16" stroke-linecap="round" stroke-dasharray="653.5" stroke-dashoffset="0"/></svg>
        <div class="c"><b id="fClock">0:00</b><span id="fSub" style="color:var(--dark-mute);font-size:14px">von ${a.minutes} Min.</span></div></div>
      <div class="acts"><button class="btn ok" id="fDone">Erledigt</button><button class="btn" id="fSplit">Zu groß</button><button class="btn" id="fPause">Pausieren</button></div>
      <p id="fHint" style="margin:0;text-align:center;color:var(--dark-mute)">Nur dieser eine Schritt. Alles andere wartet.</p>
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
      $('#fHint').innerHTML = 'Zeit um. Fertig? Dann „Erledigt“. Noch nicht? <button class="link" id="fMore" style="color:#fff">5 Minuten mehr</button>';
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
      if (next) toast(`Geschafft. Als Nächstes: ${next.title}. Oder erst Pause.`);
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

  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !F.el.hidden) closeFocus(); });
  window.addEventListener('hashchange', () => { render(); view.focus({ preventScroll: true }); });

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

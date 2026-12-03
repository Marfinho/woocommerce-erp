/*
 * Geführte Touren durch die ERP-Oberfläche.
 *
 * Die Touren kommen vom Server (GET erp/touren, Definition in
 * includes/Erp/Tours.php). Jeder Schritt zeigt auf einen festen Anker
 * `data-tour="…"` auf der echten Seite: Ein Overlay dunkelt alles andere ab,
 * eine Sprechblase erklärt. Arten:
 *   zeigen – weiter mit „Weiter“,
 *   tun    – die Person klickt selbst auf das Markierte, dann geht es weiter,
 *   sperre – nur gezeigt; ein Klick darauf ist während der Tour gesperrt.
 *
 * Die laufende Tour steht im sessionStorage, damit sie Seitenwechsel und
 * Neuladen übersteht. Den Abschluss (fertig, abgebrochen, ausgeblendet)
 * meldet sie an den Server – der Stand gilt je Person auf jedem Gerät.
 *
 * Start: #/tour/<kennung>, Profil → „Geführte Touren“, die Seite
 * „Anleitungen“ oder der Vorschlag, der beim ersten Besuch einer Seite mit
 * Tour unten rechts erscheint.
 *
 * Alle Texte gelangen über textContent in die Seite.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};
	UI.routes = UI.routes || {};

	var KEY = 'lw16erp-tour';
	var WAIT = 2500; // so lange auf ein Element warten, bevor der Schritt ohne Markierung erklärt

	var data = null;
	var loading = null;
	var run = null; // { id, i, hash, at }
	var shown = { key: '', el: null, missing: false };
	var nodes = null;
	var ticker = 0;
	var hint = null;

	/* ---------- Daten ---------- */

	function load() {
		if (data) { return Promise.resolve(data); }
		if (!loading) {
			loading = UI.api('touren').then(function (d) { data = d; data.stand = d.stand || {}; loading = null; return d; })
				.catch(function (e) { loading = null; throw e; });
		}
		return loading;
	}

	function tourOf(id) {
		return data ? data.touren.filter(function (t) { return t.id === id; })[0] || null : null;
	}

	function allowed(t) {
		return !t.recht_seite || !!(UI.findItem && UI.findItem(t.recht_seite));
	}

	function report(id, status, step) {
		return UI.api('touren/' + id, { method: 'POST', body: { status: status, schritt: step || 0 } })
			.then(function (r) { if (data) { data.stand = r.stand || {}; } return r; });
	}

	function save() {
		try {
			if (run) { window.sessionStorage.setItem(KEY, JSON.stringify(run)); } else { window.sessionStorage.removeItem(KEY); }
		} catch (e) { /* gesperrt: die Tour läuft trotzdem bis zum Neuladen */ }
	}

	function restore() {
		try { var raw = window.sessionStorage.getItem(KEY); return raw ? JSON.parse(raw) : null; } catch (e) { return null; }
	}

	/* ---------- Adressen ---------- */

	function here() {
		return (location.hash || '#/start').replace(/^#\/?/, '') || 'start';
	}

	function routeOf(t, i) {
		for (var k = i; k >= 0; k--) { if (t.schritte[k].seite) { return t.schritte[k].seite; } }
		return t.start;
	}

	function matches(route, hash) {
		if (route === hash) { return true; }
		return route.slice(-2) === '/*' && hash.indexOf(route.slice(0, -1)) === 0 && hash.length > route.length - 1;
	}

	/* ---------- Elemente finden ---------- */

	function visible(n) {
		if (!n || !n.isConnected) { return false; }
		var r = n.getBoundingClientRect();
		if (r.width < 2 || r.height < 2) { return false; }
		var cs = window.getComputedStyle(n);
		return cs.visibility !== 'hidden' && cs.display !== 'none';
	}

	function target(step) {
		var list = step.ziel || [];
		for (var a = 0; a < list.length; a++) {
			var sel = '[data-tour="' + (window.CSS && CSS.escape ? CSS.escape(list[a]) : list[a]) + '"]';
			var found = document.querySelectorAll(sel);
			for (var k = 0; k < found.length; k++) { if (visible(found[k])) { return found[k]; } }
		}
		return null;
	}

	/* ---------- Overlay ---------- */

	function build() {
		if (nodes) { return nodes; }
		var h = UI.h;
		nodes = {
			spot: h('div', { class: 'tour-spot', hidden: true, 'aria-hidden': 'true' }),
			shade: h('div', { class: 'tour-shade', hidden: true, 'aria-hidden': 'true' }),
			tip: h('div', { class: 'tour-tip', role: 'dialog', 'aria-live': 'polite', hidden: true }),
			bar: h('div', { class: 'tour-bar', hidden: true, role: 'status' })
		};
		document.body.appendChild(nodes.shade);
		document.body.appendChild(nodes.spot);
		document.body.appendChild(nodes.tip);
		document.body.appendChild(nodes.bar);
		return nodes;
	}

	function teardown() {
		if (!nodes) { return; }
		Object.keys(nodes).forEach(function (k) { nodes[k].remove(); });
		nodes = null;
		shown = { key: '', el: null, missing: false };
	}

	function btn(label, cls, onclick, attrs) {
		return UI.h('button', Object.assign({ class: 'btn' + (cls ? ' ' + cls : ''), type: 'button', onclick: onclick }, attrs || {}), label);
	}

	function paintTip(t, step, el, waiting, none) {
		var h = UI.h;
		var n = build();
		var last = run.i === t.schritte.length - 1;
		var art = step.art || 'zeigen';
		var missing = !el && !waiting && !none;
		var prevSame = run.i > 0 && routeOf(t, run.i - 1) === routeOf(t, run.i);

		n.tip.textContent = '';
		n.tip.setAttribute('aria-label', t.titel);

		var text = missing && step.fehlt ? step.fehlt : step.text;
		var foot = h('div', { class: 'tour-foot' });
		var dots = h('div', { class: 'tour-dots', 'aria-hidden': 'true' });
		t.schritte.forEach(function (s, k) { dots.appendChild(h('i', { class: k < run.i ? 'on' : (k === run.i ? 'now' : '') })); });
		foot.appendChild(dots);

		var actions = h('div', { class: 'tour-actions' });
		if (prevSame) { actions.appendChild(btn('Zurück', '', back)); }
		if (art === 'tun' && el) {
			actions.appendChild(h('span', { class: 'tour-wait' }, 'Warte auf deinen Klick …'));
			actions.appendChild(btn('Überspringen', 'tour-link', next));
		} else {
			actions.appendChild(btn(last ? 'Fertig' : 'Weiter', 'primary', next, { 'data-tour-weiter': '1' }));
		}
		foot.appendChild(actions);

		n.tip.appendChild(h('div', { class: 'tour-head' },
			h('small', null, 'Schritt ' + (run.i + 1) + ' von ' + t.schritte.length + ' · ' + t.titel),
			h('button', { class: 'icon-btn tour-x', type: 'button', 'aria-label': 'Tour beenden', onclick: function () { end('abgebrochen'); } }, UI.ico('x'))));
		n.tip.appendChild(h('h4', null, step.titel));
		n.tip.appendChild(h('p', null, text));
		if (waiting) { n.tip.appendChild(h('p', { class: 'tour-note' }, 'Die Seite lädt noch …')); }
		else if (missing && !step.fehlt) { n.tip.appendChild(h('p', { class: 'tour-note' }, 'Auf dieser Seite gerade nicht zu sehen.')); }
		if (art === 'sperre' && el) { n.tip.appendChild(h('p', { class: 'tour-note lock' }, UI.ico('lock'), 'In der Tour nur gezeigt.')); }
		n.tip.appendChild(foot);
		n.tip.hidden = false;
		n.bar.hidden = true;

		var go = n.tip.querySelector('[data-tour-weiter]');
		if (go && !shown.focused) { shown.focused = true; go.focus({ preventScroll: true }); }
	}

	function place(el) {
		var n = nodes;
		if (!n) { return; }
		var vw = window.innerWidth, vh = window.innerHeight;
		var bottom = vw < 900 ? 76 : 12; // Reiterleiste am Handy
		var tw = n.tip.offsetWidth, th = n.tip.offsetHeight;
		var top, left;

		if (!el) {
			n.spot.hidden = true;
			n.shade.hidden = false;
			top = Math.max(12, (vh - th) / 2);
			left = (vw - tw) / 2;
		} else {
			var r = el.getBoundingClientRect(), pad = 6;
			n.shade.hidden = true;
			n.spot.hidden = false;
			n.spot.style.left = (r.left - pad) + 'px';
			n.spot.style.top = (r.top - pad) + 'px';
			n.spot.style.width = (r.width + pad * 2) + 'px';
			n.spot.style.height = (r.height + pad * 2) + 'px';

			if (r.bottom + 16 + th < vh - bottom) { top = r.bottom + 16; }
			else if (r.top - 16 - th > 12) { top = r.top - 16 - th; }
			else { top = vh - bottom - th; }
			left = r.left + r.width / 2 - tw / 2;
			// Schmale Ziele am linken Rand (Seitenleiste): Sprechblase daneben.
			if (r.right < 140 && vw >= 900) { left = r.right + 18; top = Math.min(Math.max(12, r.top), vh - th - 12); }
		}

		n.tip.style.left = Math.max(12, Math.min(left, vw - tw - 12)) + 'px';
		n.tip.style.top = Math.max(12, Math.min(top, vh - th - bottom)) + 'px';
	}

	function paused(t) {
		var h = UI.h;
		var n = build();
		n.tip.hidden = true;
		n.spot.hidden = true;
		n.shade.hidden = true;
		shown = { key: '', el: null, missing: false };
		if (n.bar.getAttribute('data-for') === t.id + ':' + run.i) { n.bar.hidden = false; return; }
		n.bar.textContent = '';
		n.bar.setAttribute('data-for', t.id + ':' + run.i);
		n.bar.appendChild(h('span', null, 'Tour „' + t.titel + '“ pausiert'));
		n.bar.appendChild(btn('Weitermachen', 'primary', resume));
		n.bar.appendChild(btn('Beenden', '', function () { end('abgebrochen'); }));
		n.bar.hidden = false;
	}

	/* ---------- Ablauf ---------- */

	function tick() {
		if (!run) { return; }
		var t = tourOf(run.id);
		if (!t) { stop(); return; }
		var step = t.schritte[run.i];
		var route = routeOf(t, run.i);
		var hash = here();

		if (!matches(route, hash)) {
			// Bei „tun“ führt der Klick oft auf die nächste Seite – auch über einen
			// anderen Weg als den markierten Knopf (z. B. die Karte statt des Knopfs).
			if ((step.art || 'zeigen') === 'tun' && run.i < t.schritte.length - 1 && matches(routeOf(t, run.i + 1), hash)) { next(); return; }
			paused(t);
			return;
		}
		if (run.hash !== hash) { run.hash = hash; save(); }

		var key = run.id + ':' + run.i;
		if (shown.key !== key) { shown = { key: key, el: null, missing: false, since: Date.now() }; }

		var el = target(step);
		var none = !(step.ziel || []).length; // Schritt ohne Ziel: Sprechblase in der Mitte
		var waiting = !el && !none && Date.now() - shown.since < WAIT;

		if (!el && !waiting && step.optional) { next(); return; }

		var state = el ? 'el' : (waiting ? 'wait' : 'miss');
		if (el !== shown.el || state !== shown.state) {
			if (el && el !== shown.el && !shown.el) { el.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }); }
			shown.el = el;
			shown.state = state;
			paintTip(t, step, el, waiting, none);
		}
		place(el);
	}

	function loop() {
		window.clearInterval(ticker);
		ticker = window.setInterval(tick, 250);
		tick();
	}

	function next() {
		if (!run) { return; }
		var t = tourOf(run.id);
		if (run.i >= t.schritte.length - 1) { end('fertig'); return; }
		run.i++;
		save();
		tick();
	}

	function back() {
		if (!run || run.i === 0) { return; }
		run.i--;
		save();
		tick();
	}

	// Zurück auf die Seite des aktuellen Schritts. Eine Adresse mit * (z. B. jede
	// Bestellung) kennt die Tour nur, wenn sie schon dort war – sonst zurück zum
	// letzten Schritt mit fester Adresse.
	function resume() {
		var t = tourOf(run.id);
		var route = routeOf(t, run.i);
		if (route.slice(-2) !== '/*') { location.hash = '#/' + route; return; }
		if (run.hash && matches(route, run.hash)) { location.hash = '#/' + run.hash; return; }
		for (var k = run.i - 1; k >= 0; k--) {
			if (routeOf(t, k).slice(-2) !== '/*') { run.i = k; save(); location.hash = '#/' + routeOf(t, k); return; }
		}
	}

	function start(id) {
		return load().then(function () {
			var t = tourOf(id);
			if (!t || !allowed(t)) { UI.toast('Diese Tour gibt es nicht oder die Seite ist für dich nicht freigegeben.', true); return; }
			hideHint();
			run = { id: id, i: 0, hash: '' };
			save();
			if (!matches(t.start, here())) { location.hash = '#/' + t.start; }
			loop();
		}).catch(function (e) { UI.toast(e.message, true); });
	}

	function stop() {
		run = null;
		save();
		window.clearInterval(ticker);
		teardown();
	}

	function end(status) {
		if (!run) { return; }
		var t = tourOf(run.id);
		var i = run.i;
		stop();
		report(t.id, status, i).catch(function () { /* Stand bleibt lokal unberührt */ });
		if (status === 'fertig') { UI.toast('Tour „' + t.titel + '“ erledigt. Neu starten kannst du sie über dein Profil → Geführte Touren.'); }
	}

	/* ---------- Klicks während der Tour ---------- */

	function onClick(e) {
		if (!run || !shown.el || !shown.el.contains(e.target)) { return; }
		var t = tourOf(run.id);
		var art = t.schritte[run.i].art || 'zeigen';
		if (art === 'sperre') {
			e.preventDefault();
			e.stopImmediatePropagation();
			UI.toast('In der Tour nur gezeigt – außerhalb der Tour funktioniert der Knopf wie gewohnt.');
			return;
		}
		if (art === 'tun') { window.setTimeout(next, 0); }
	}

	function onSubmit(e) {
		if (!run || !shown.el || !shown.el.contains(e.target)) { return; }
		var t = tourOf(run.id);
		if ((t.schritte[run.i].art || 'zeigen') === 'sperre') { e.preventDefault(); e.stopImmediatePropagation(); }
	}

	function onKey(e) {
		if (!run || !nodes || nodes.tip.hidden) { return; }
		var typing = /^(INPUT|TEXTAREA|SELECT)$/.test((document.activeElement || {}).tagName || '');
		if (e.key === 'Escape' && !document.querySelector('dialog[open]')) { end('abgebrochen'); return; }
		if (typing) { return; }
		var art = tourOf(run.id).schritte[run.i].art || 'zeigen';
		if (e.key === 'ArrowRight' && (art !== 'tun' || !shown.el)) { e.preventDefault(); next(); }
		if (e.key === 'ArrowLeft' && run.i > 0 && routeOf(tourOf(run.id), run.i - 1) === routeOf(tourOf(run.id), run.i)) { e.preventDefault(); back(); }
	}

	document.addEventListener('click', onClick, true);
	document.addEventListener('submit', onSubmit, true);
	document.addEventListener('keydown', onKey);
	window.addEventListener('resize', function () { if (run && nodes && !nodes.tip.hidden) { place(shown.el); } });
	window.addEventListener('scroll', function () { if (run && nodes && !nodes.tip.hidden) { place(shown.el); } }, true);

	/* ---------- Vorschlag beim ersten Besuch ---------- */

	function hideHint() {
		if (hint) { hint.remove(); hint = null; }
	}

	function suggest() {
		hideHint();
		if (run || document.querySelector('.erp.kiosk')) { return; }
		load().then(function () {
			if (run) { return; }
			var hash = here();
			var t = data.touren.filter(function (x) { return allowed(x) && !data.stand[x.id] && matches(x.start, hash); })[0];
			if (!t) { return; }
			var h = UI.h;
			hideHint();
			hint = h('aside', { class: 'tour-hint', 'aria-label': 'Tour-Vorschlag' },
				h('div', null, h('small', null, 'Neu hier? · ' + t.minuten + ' Min.'), h('b', null, t.titel), h('span', null, t.kurz)),
				h('div', { class: 'tour-actions' },
					btn('Zeig’s mir', 'primary', function () { start(t.id); }),
					btn('Nicht mehr zeigen', 'tour-link', function () { hideHint(); report(t.id, 'ausgeblendet', 0).catch(function () {}); })));
			document.body.appendChild(hint);
		}).catch(function () { /* ohne Touren keine Vorschläge */ });
	}

	/* ---------- Liste aller Touren (Profil, Anleitungen) ---------- */

	function statusText(st, t) {
		if (!st) { return ['neu', 'Neu']; }
		var day = st.at ? new Date(st.at * 1000).toLocaleDateString('de-DE') : '';
		if (st.status === 'fertig') { return ['ok', 'Erledigt ' + day]; }
		if (st.status === 'abgebrochen') { return ['', 'Abgebrochen bei Schritt ' + (st.schritt + 1) + ' von ' + t.schritte.length]; }
		return ['', 'Ausgeblendet'];
	}

	function list(onStart) {
		var h = UI.h;
		var box = h('div', { class: 'tour-list' }, h('p', { class: 'muted' }, 'Wird geladen …'));
		load().then(function () {
			box.textContent = '';
			var mine = data.touren.filter(allowed);
			if (!mine.length) { box.appendChild(h('p', { class: 'muted' }, 'Für deine Seiten gibt es noch keine Tour.')); return; }
			mine.forEach(function (t) {
				var st = statusText(data.stand[t.id], t);
				box.appendChild(h('div', { class: 'tour-row' },
					h('div', { class: 'tour-row-txt' },
						h('b', null, t.titel),
						h('span', null, t.kurz),
						h('small', null, h('span', { class: 'tag' + (st[0] === 'ok' ? ' now' : '') }, st[1]), ' · ' + t.minuten + ' Min. · ' + t.schritte.length + ' Schritte')),
					btn(data.stand[t.id] && data.stand[t.id].status === 'fertig' ? 'Nochmal' : 'Starten', 'primary', function () { if (onStart) { onStart(); } start(t.id); })));
			});
		}).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		return box;
	}

	UI.tourDialog = function () {
		var d = UI.dlg('Geführte Touren', UI.h('div', null,
			UI.h('p', { class: 'muted', style: 'margin-top:0' }, 'Eine Tour führt dich auf den echten Seiten Schritt für Schritt durch einen Ablauf. Du kannst jederzeit mit Esc abbrechen.'),
			list(function () { d.close(); })));
	};

	UI.touren = { start: start, list: list };

	// #/tour/<kennung> startet eine Tour (Verweise aus Anleitung und Nachrichten).
	UI.routes.tour = function (r) {
		var id = r.id;
		location.replace('#/start');
		start(id);
	};

	/* ---------- Start ---------- */

	function boot() {
		if (!UI.boot || !UI.boot()) { window.setTimeout(boot, 200); return; }
		window.addEventListener('hashchange', function () { window.setTimeout(function () { if (!run) { suggest(); } }, 400); });
		var saved = restore();
		if (saved && saved.id) {
			load().then(function () {
				if (!tourOf(saved.id)) { run = null; save(); suggest(); return; }
				run = saved;
				loop();
			}).catch(function () {});
		} else {
			window.setTimeout(suggest, 600);
		}
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();

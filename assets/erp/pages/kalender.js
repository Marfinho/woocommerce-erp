/*
 * ERP-Seite „Kalender“: eigene To-dos, Wiedervorlagen und Druckplatten mit Wechselzeit.
 * Schnittstelle: includes/Erp/Pages/Kalender.php. Kein innerHTML mit Daten.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	var MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
	var DAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
	var KINDS = {
		todo: 'To-do',
		nachfassen: 'Wiedervorlage',
		druck: 'Druck',
		wechsel: 'Plattenwechsel',
		wartung: 'Wartung'
	};

	function pad(n) { return ('0' + n).slice(-2); }
	function iso(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
	function parse(s) { var p = s.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
	function hm(ts) { var d = new Date(ts * 1000); return pad(d.getHours()) + ':' + pad(d.getMinutes()); }
	function longDay(s) {
		var d = parse(s);
		return ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][d.getDay()] + ', ' + d.getDate() + '. ' + MONTHS[d.getMonth()];
	}

	UI.pages['kalender'] = function (item, ui) {
		var h = ui.h;
		var k = UI.kit(ui);
		var body = h('div', { class: 'kal' });
		var today = new Date();
		var state = { month: new Date(today.getFullYear(), today.getMonth(), 1), selected: iso(today), data: null };

		ui.pageHead('Kalender', 'Deine To-dos, Wiedervorlagen und die geplanten Druckplatten mit der Zeit zum Plattenwechsel.',
			h('button', { class: 'btn primary', type: 'button', onclick: function () { todoDialog(null); } }, 'Neues To-do'));
		ui.view().appendChild(body);

		function range() {
			var first = new Date(state.month.getFullYear(), state.month.getMonth(), 1);
			var lead = (first.getDay() + 6) % 7;
			var from = new Date(first.getFullYear(), first.getMonth(), 1 - lead);
			var to = new Date(from.getFullYear(), from.getMonth(), from.getDate() + 41);
			return { from: from, to: to };
		}

		function load() {
			var r = range();
			ui.api('kalender?von=' + iso(r.from) + '&bis=' + iso(r.to)).then(function (d) { state.data = d; paint(); }).catch(function (e) { k.fail(body, e); });
		}

		function byDay() {
			var map = {};
			((state.data && state.data.events) || []).forEach(function (e) { (map[e.date] = map[e.date] || []).push(e); });
			return map;
		}

		function save(path, payload, done) {
			ui.api(path, { method: 'POST', body: payload }).then(function (r) { if (r && r.message) { ui.toast(r.message); } if (done) { done(); } load(); }).catch(function (e) { ui.toast(e.message, true); });
		}

		function todoDialog(t) {
			var title = k.input(t ? t.title : '', { required: 'required', maxlength: 140 });
			var due = k.input(t ? t.due : iso(parse(state.selected)), { type: 'date' });
			var time = k.input(t ? t.time : '', { type: 'time' });
			var note = k.area(t ? t.note : '', { maxlength: 1000 });
			var people = (state.data.people || []).map(function (p) { return [p.id, p.id === state.data.me ? p.name + ' (ich)' : p.name]; });
			var who = k.select(people, t ? t.user : state.data.me);
			var btn = h('button', { class: 'btn primary', type: 'submit' }, 'Speichern');
			var form = h('form', null,
				k.field('Was ist zu tun?', title),
				h('div', { class: 'kt-grid kt-gap' }, k.field('Datum', due, 'Leer lassen für ein To-do ohne Termin.'), k.field('Uhrzeit', time, 'Leer lassen für ganztägig.')),
				people.length > 1 ? k.field('Zuständig', who, 'Die Person sieht das To-do in ihrem Kalender.') : null,
				k.field('Notiz', note),
				h('div', { class: 'kt-actions' }, btn));
			var d = ui.dlg(t ? 'To-do ändern' : 'Neues To-do', form);
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				btn.disabled = true;
				ui.api(t ? 'kalender/todos/' + t.id : 'kalender/todos', { method: 'POST', body: { title: title.value, due: due.value, time: time.value, note: note.value, user: who.value } })
					.then(function (r) { ui.toast(r.message); d.close(); load(); })
					.catch(function (e2) { ui.toast(e2.message, true); btn.disabled = false; });
			});
		}

		function removeTodo(t) {
			if (!window.confirm('To-do „' + t.title + '“ löschen?')) { return; }
			save('kalender/todos/' + t.id + '/loeschen', {});
		}

		function todoById(id) {
			var found = null;
			((state.data && state.data.todos) || []).forEach(function (t) { if (t.id === id) { found = t; } });
			return found;
		}

		function eventRow(e) {
			var when = e.all_day ? 'ganztägig' : hm(e.start) + (e.kind === 'druck' ? '–' + hm(e.end) : '');
			var t = e.kind === 'todo' ? todoById(e.id) : null;
			var main = h('div', { class: 'row-main' },
				h('b', { class: e.done ? 'kal-done' : null }, e.title),
				h('small', { class: 'muted' }, when + (e.sub ? ' · ' + e.sub : '')),
				h('div', { class: 'row-tags' }, h('span', { class: 'tag kal-k-' + e.kind }, KINDS[e.kind] || e.kind)));
			var btns = h('div', { class: 'kt-btns' });
			if (t) {
				btns.appendChild(h('button', { class: 'btn', type: 'button', onclick: function () { save('kalender/todos/' + t.id, { erledigt: t.done ? 0 : 1 }); } }, t.done ? 'Wieder öffnen' : 'Erledigt'));
			} else if (e.href) {
				btns.appendChild(h('a', { class: 'btn', href: e.href }, 'Öffnen'));
			}
			return h('article', { class: 'row-card kal-ev kal-' + e.kind }, main, btns);
		}

		function grid(map) {
			var r = range();
			var el = h('div', { class: 'kal-grid', role: 'grid' });
			DAYS.forEach(function (n) { el.appendChild(h('div', { class: 'kal-dow', role: 'columnheader' }, n)); });
			for (var i = 0; i < 42; i++) {
				var d = new Date(r.from.getFullYear(), r.from.getMonth(), r.from.getDate() + i);
				var key = iso(d);
				var evs = map[key] || [];
				var kinds = {};
				evs.forEach(function (e) { if (!e.done) { kinds[e.kind] = true; } });
				var dots = h('span', { class: 'kal-dots' }, Object.keys(kinds).map(function (kd) { return h('i', { class: 'kal-dot kal-k-' + kd }); }));
				el.appendChild(h('button', {
					type: 'button',
					class: 'kal-day' + (d.getMonth() !== state.month.getMonth() ? ' off' : '') + (key === state.data.heute ? ' today' : '') + (key === state.selected ? ' sel' : ''),
					'aria-pressed': key === state.selected ? 'true' : 'false',
					'aria-label': longDay(key) + ', ' + evs.length + ' Termine',
					onclick: (function (kk) { return function () { state.selected = kk; paint(); }; })(key)
				}, h('span', { class: 'kal-n' }, String(d.getDate())), dots));
			}
			return el;
		}

		function dayCard(map) {
			var evs = map[state.selected] || [];
			var card = h('section', { class: 'card kal-card' }, h('h3', null, longDay(state.selected)));
			if (!evs.length) {
				card.appendChild(h('p', { class: 'muted' }, 'Nichts eingetragen.'));
			} else {
				card.appendChild(h('div', { class: 'rows' }, evs.map(eventRow)));
			}
			return card;
		}

		function todoList() {
			var list = (state.data.todos || []);
			var card = h('section', { class: 'card kal-card' }, h('h3', null, 'To-dos'));
			if (!list.length) { card.appendChild(h('p', { class: 'muted' }, 'Keine To-dos. Lege oben eins an.')); return card; }
			var rows = h('div', { class: 'rows' });
			list.forEach(function (t) {
				var late = !t.done && t.due && t.due < state.data.heute;
				rows.appendChild(h('article', { class: 'row-card' },
					h('div', { class: 'row-main' },
						h('b', { class: t.done ? 'kal-done' : null }, t.title),
						h('small', { class: late ? 'kal-late' : 'muted' }, (t.due ? longDay(t.due) + (t.time ? ', ' + t.time + ' Uhr' : '') : 'ohne Termin') + (t.user_name && !t.mine ? ' · für ' + t.user_name : '') + (late ? ' · überfällig' : '')),
						t.note ? h('small', { class: 'muted' }, t.note) : null),
					h('div', { class: 'kt-btns' },
						h('button', { class: 'btn', type: 'button', onclick: function () { save('kalender/todos/' + t.id, { erledigt: t.done ? 0 : 1 }); } }, t.done ? 'Wieder öffnen' : 'Erledigt'),
						h('button', { class: 'btn', type: 'button', onclick: function () { todoDialog(t); } }, 'Ändern'),
						h('button', { class: 'btn', type: 'button', onclick: function () { removeTodo(t); } }, 'Löschen'))));
			});
			card.appendChild(rows);
			return card;
		}

		function dutyCard() {
			var d = state.data;
			if (!d.can_assign || !(d.duties || []).length) { return null; }
			var people = [[0, 'Alle sehen es']].concat((d.people || []).map(function (p) { return [p.id, p.name]; }));
			var selects = {};
			var btn = h('button', { class: 'btn primary', type: 'submit' }, 'Speichern');
			var form = h('form', null,
				d.duties.map(function (a) { selects[a.key] = k.select(people, a.user); return k.field(a.label, selects[a.key]); }),
				h('div', { class: 'kt-actions' }, btn));
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				var map = {};
				Object.keys(selects).forEach(function (key) { map[key] = selects[key].value; });
				btn.disabled = true;
				ui.api('kalender/zustaendigkeiten', { method: 'POST', body: { zustaendig: map } })
					.then(function (r) { ui.toast(r.message); btn.disabled = false; load(); })
					.catch(function (e2) { ui.toast(e2.message, true); btn.disabled = false; });
			});
			return h('details', { class: 'card kal-card' },
				h('summary', null, 'Wer ist wofür zuständig?'),
				h('p', { class: 'muted' }, 'Wähle je Bereich die Person, die diese Termine im Kalender und im Handy-Abo bekommt. „Alle sehen es“ zeigt den Termin jeder Person mit Kalender-Zugang.'),
				form);
		}

		function feedCard() {
			var link = h('input', { class: 'field', type: 'text', readonly: 'readonly', value: state.data.feed, 'aria-label': 'Kalender-Link' });
			link.addEventListener('focus', function () { link.select(); });
			var copy = h('button', { class: 'btn', type: 'button', onclick: function () {
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(state.data.feed).then(function () { ui.toast('Kopiert'); }, function () { ui.toast('Kopieren ging nicht. Markiere den Link von Hand.', true); });
				} else { link.select(); ui.toast('Markiert. Kopiere den Link von Hand.'); }
			} }, 'Link kopieren');
			var renew = h('button', { class: 'btn', type: 'button', onclick: function () {
				if (!window.confirm('Neuen Link erzeugen? Der alte Link hört auf zu funktionieren. Du musst den neuen im Handy eintragen.')) { return; }
				save('kalender/link-erneuern', {});
			} }, 'Neuen Link erzeugen');
			return h('details', { class: 'card kal-card' },
				h('summary', null, 'Kalender aufs Handy (Abo)'),
				h('p', { class: 'muted' }, 'Das ist dein persönlicher Link. Trage ihn in deiner Kalender-App als Abo ein (iPhone: Einstellungen → Kalender → Accounts → Kalenderabo; Google: Weitere Kalender → Per URL). Wer den Link kennt, sieht deine Termine. Gib ihn nicht weiter.'),
				link, h('div', { class: 'kt-actions' }, copy, renew));
		}

		function paint() {
			if (!state.data) { return; }
			var map = byDay();
			var prev = h('button', { class: 'btn', type: 'button', 'aria-label': 'Vorheriger Monat', onclick: function () { state.month = new Date(state.month.getFullYear(), state.month.getMonth() - 1, 1); load(); } }, '‹');
			var next = h('button', { class: 'btn', type: 'button', 'aria-label': 'Nächster Monat', onclick: function () { state.month = new Date(state.month.getFullYear(), state.month.getMonth() + 1, 1); load(); } }, '›');
			var now = h('button', { class: 'btn', type: 'button', onclick: function () { state.month = new Date(today.getFullYear(), today.getMonth(), 1); state.selected = iso(today); load(); } }, 'Heute');
			var legend = h('div', { class: 'kal-legend' }, Object.keys(KINDS).map(function (kd) { return h('span', null, h('i', { class: 'kal-dot kal-k-' + kd }), ' ' + KINDS[kd]); }));
			body.textContent = '';
			body.appendChild(h('section', { class: 'card kal-card' },
				h('div', { class: 'kal-nav' }, prev, h('h3', null, MONTHS[state.month.getMonth()] + ' ' + state.month.getFullYear()), next, now),
				grid(map), legend));
			body.appendChild(dayCard(map));
			body.appendChild(todoList());
			body.appendChild(dutyCard());
			body.appendChild(feedCard());
		}

		k.loading(body);
		load();
		ui.every(load, 300000);
	};

	// Karte für die Startseite: heute, bald, nächster Plattenwechsel. Aufruf aus erp.js (viewStart).
	UI.widgets = UI.widgets || {};
	UI.widgets.kalender = function (card, ui) {
		var h = ui.h;

		function line(e) {
			var when = e.all_day ? 'ganztägig' : hm(e.start);
			return h('li', null, h('b', null, e.all_day ? '' : when + ' '), e.title, e.all_day ? h('small', { class: 'muted' }, ' · ganztägig') : null);
		}

		function paint(d) {
			card.textContent = '';
			card.appendChild(h('div', { class: 'sec-head' }, h('h3', null, 'Kalender'), h('a', { class: 'btn small', href: '#/seite/kalender' }, 'Zum Kalender')));
			var lead = [];
			if (d.wechsel) {
				var w = new Date(d.wechsel.start * 1000);
				var same = iso(w) === iso(new Date());
				lead.push(h('p', { class: 'kal-lead' }, h('b', null, 'Nächster Plattenwechsel: '), (same ? 'heute ' : longDay(iso(w)) + ', ') + hm(d.wechsel.start) + ' Uhr', d.wechsel.sub ? h('small', { class: 'muted' }, ' · ' + d.wechsel.sub) : null));
			}
			if (d.wartung > 0) {
				lead.push(h('p', { class: 'kal-lead kal-late' }, d.wartung + (d.wartung === 1 ? ' Wartung fällig' : ' Wartungen fällig')));
			}
			if (d.ueberfaellig > 0) {
				lead.push(h('p', { class: 'kal-lead kal-late' }, d.ueberfaellig + (d.ueberfaellig === 1 ? ' To-do überfällig' : ' To-dos überfällig')));
			}
			lead.forEach(function (p) { card.appendChild(p); });
			if (d.heute.length) {
				card.appendChild(h('h4', { class: 'kal-sub' }, 'Heute'));
				card.appendChild(h('ul', { class: 'kal-list' }, d.heute.map(line)));
			}
			if (d.bald.length) {
				card.appendChild(h('h4', { class: 'kal-sub' }, 'Als Nächstes'));
				card.appendChild(h('ul', { class: 'kal-list' }, d.bald.map(function (e) {
					return h('li', null, h('b', null, longDay(e.date) + (e.all_day ? '' : ', ' + hm(e.start)) + ' '), e.title);
				})));
			}
			if (!lead.length && !d.heute.length && !d.bald.length) {
				card.appendChild(h('p', { class: 'muted' }, 'Nichts eingetragen. Bis in 14 Tagen steht nichts an.'));
			}
		}

		card.appendChild(h('div', { class: 'sec-head' }, h('h3', null, 'Kalender')));
		card.appendChild(h('p', { class: 'muted' }, 'Wird geladen …'));
		ui.api('kalender/heute').then(paint).catch(function () { card.remove(); });
		ui.every(function () { ui.api('kalender/heute').then(paint).catch(function () {}); }, 300000);
	};
})();

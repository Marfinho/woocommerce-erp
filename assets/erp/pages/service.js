/**
 * Verkauf → Service: alles, was auf eine Antwort wartet, in einer Liste.
 * Reklamationen, Kontaktanfragen und Support-Tickets; bearbeitet wird auf der
 * jeweiligen Seite.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	UI.pages['service'] = function (item, ui) {
		var h = ui.h;
		var box = h('div', null, h('p', { class: 'muted' }, 'Wird geladen …'));
		ui.view().appendChild(box);
		var failed = [];

		function source(perm, path, label, map) {
			if (!ui.can(perm)) { return Promise.resolve([]); }
			return ui.api(path).then(map).catch(function () { failed.push(label); return []; });
		}

		Promise.all([
			source('verkauf.reklamationen', 'reklamationen', 'Reklamationen', function (d) {
				return d.rows.filter(function (r) { return r.status !== 'erledigt'; }).map(function (r) {
					return { ts: r.created, title: 'Reklamation ' + r.number + ' · ' + r.customer, sub: [r.status_label, r.article, r.reason_label], page: 'reklamationen' };
				});
			}),
			source('verkauf.kontaktanfragen', 'kontaktanfragen', 'Kontaktanfragen', function (d) {
				return d.anfragen.filter(function (r) { return r.status === 'neu'; }).map(function (r) {
					return { ts: Date.parse(String(r.erstellt).replace(' ', 'T')) / 1000 || 0, title: 'Anfrage · ' + r.name, sub: [r.nachricht.slice(0, 90)], page: 'kontaktanfragen' };
				});
			}),
			source('verwaltung.support', 'support', 'Support', function (d) {
				return d.tickets.map(function (r) {
					return { ts: r.ts, title: 'Ticket · ' + r.customer, sub: [r.label, r.subject], page: 'support' };
				});
			})
		]).then(function (lists) {
			// Am längsten wartend zuerst.
			var rows = [].concat.apply([], lists).sort(function (a, b) { return a.ts - b.ts; });
			box.textContent = '';
			if (failed.length) { box.appendChild(h('div', { class: 'notice warn' }, 'Nicht geladen: ' + failed.join(', ') + '.')); }
			if (!rows.length && !failed.length) { box.appendChild(h('p', { class: 'muted' }, 'Nichts offen.')); }
			rows.forEach(function (r) {
				box.appendChild(h('div', { class: 'today-row' },
					h('div', { class: 'grow' }, h('b', null, r.title), h('small', null, r.sub.filter(Boolean).join(' · '))),
					h('a', { class: 'btn small', href: '#/seite/' + r.page }, 'Öffnen')));
			});
		});
	};
}());

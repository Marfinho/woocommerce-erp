/**
 * Geld → Bank: was zu klären ist, in einer Liste. Umsätze ohne Zuordnung und
 * fällige Mahnschreiben; bearbeitet wird auf der jeweiligen Seite.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	UI.pages['geldstand'] = function (item, ui) {
		var h = ui.h;
		var box = h('div', null, h('p', { class: 'muted' }, 'Wird geladen …'));
		ui.view().appendChild(box);
		var failed = [];

		function source(perm, path, label, map) {
			if (!ui.can(perm)) { return Promise.resolve([]); }
			return ui.api(path).then(map).catch(function () { failed.push(label); return []; });
		}

		Promise.all([
			source('finanzen.mahnwesen', 'mahnwesen', 'Offene Posten', function (d) {
				return d.rows.filter(function (r) { return r.overdue > 0; }).map(function (r) {
					return { tone: 'bad', title: r.number + ' · ' + (r.company || r.person || ''), sub: ui.money(r.value, 'EUR') + ' · ' + r.overdue + ' Tage überfällig' + (r.next_due ? ' · ' + r.next_label + ' fällig' : ''), page: 'mahnwesen' };
				});
			}),
			source('finanzen.bank', 'bank?status=offen', 'Bankumsätze', function (d) {
				var rows = d.rows.map(function (r) {
					return { tone: '', title: ui.money(r.amount, 'EUR') + ' · ' + (r.counterparty || 'ohne Namen'), sub: r.date.split('-').reverse().join('.') + ' · ' + r.purpose.slice(0, 90), page: 'bank' };
				});
				if (d.total > d.rows.length) {
					rows.push({ tone: '', title: (d.total - d.rows.length) + ' weitere Umsätze', sub: '', page: 'bank' });
				}
				return rows;
			})
		]).then(function (lists) {
			var rows = [].concat.apply([], lists);
			box.textContent = '';
			if (failed.length) { box.appendChild(h('div', { class: 'notice warn' }, 'Nicht geladen: ' + failed.join(', ') + '.')); }
			if (!rows.length && !failed.length) { box.appendChild(h('p', { class: 'muted' }, 'Nichts zu klären.')); }
			rows.forEach(function (r) {
				box.appendChild(h('div', { class: 'today-row' },
					h('i', { class: 'dot ' + r.tone, 'aria-hidden': 'true' }),
					h('div', { class: 'grow' }, h('b', null, r.title), h('small', null, r.sub)),
					h('a', { class: 'btn small', href: '#/seite/' + r.page }, 'Öffnen')));
			});
		});
	};
}());

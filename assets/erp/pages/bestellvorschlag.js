/**
 * Werkstatt → Einkauf → Bestellvorschlag: was nachbestellt werden sollte, je
 * Lieferant vorbereitet. Nichts wird von selbst verschickt oder gebucht.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	UI.pages['bestellvorschlag'] = function (item, ui) {
		var h = ui.h;
		var box = h('div', null, h('p', { class: 'muted' }, 'Wird geladen …'));
		ui.view().appendChild(box);

		function amount(r) { return String(r.qty).replace('.', ',') + ' ' + r.unit; }

		function mail(rows) {
			return 'Guten Tag,\n\nwir bestellen:\n\n' + rows.map(function (r) { return '- ' + amount(r) + ' ' + r.label; }).join('\n') +
				'\n\nBitte bestätigen Sie Preis und Liefertermin.\n\nViele Grüße';
		}

		function mark(r, button) {
			button.disabled = true;
			ui.api('einkauf/bestellt', { method: 'POST', body: { type: r.type, item_id: r.item_id, item_ref: r.item_ref || '', qty: String(r.qty), price: String(r.price || 0), supplier: r.supplier, order_ids: r.order_ids || [] } })
				.then(function (res) { ui.toast(res.message); load(); })
				.catch(function (e) { button.disabled = false; ui.toast(e.message, true); });
		}

		function group(name, rows) {
			var section = h('section', { class: 'today-group' }, h('h3', null, name, h('span', null, String(rows.length))));
			rows.forEach(function (r) {
				var button = h('button', { type: 'button', class: 'btn small' }, 'Als bestellt vermerken');
				button.addEventListener('click', function () { mark(r, button); });
				section.appendChild(h('div', { class: 'today-row' },
					h('div', { class: 'grow' }, h('b', null, amount(r) + ' ' + r.label), h('small', null, [r.kind, r.bezug, r.price ? 'zuletzt ' + ui.money(r.price, 'EUR') : ''].filter(Boolean).join(' · '))),
					/^https:/.test(r.order_url || '') ? h('a', { class: 'btn small', href: r.order_url, target: '_blank', rel: 'noopener' }, 'Shop') : null,
					button));
			});
			var copy = h('button', { type: 'button', class: 'btn small' }, 'Bestelltext kopieren');
			copy.addEventListener('click', function () {
				navigator.clipboard.writeText(mail(rows))
					.then(function () { ui.toast('Text kopiert.'); })
					.catch(function () { ui.toast('Kopieren ging nicht.', true); });
			});
			section.appendChild(h('div', { class: 'today-row' }, h('div', { class: 'grow' }), copy));
			return section;
		}

		function load() {
			return ui.api('einkauf').then(function (d) {
				var by = {};
				d.order.forEach(function (r) {
					var name = r.supplier || 'ohne Lieferant';
					(by[name] = by[name] || []).push(r);
				});
				box.textContent = '';
				if (!d.order.length) { box.appendChild(h('p', { class: 'muted' }, 'Nichts nachzubestellen.')); }
				Object.keys(by).sort().forEach(function (name) { box.appendChild(group(name, by[name])); });
			}).catch(function (e) {
				box.textContent = '';
				box.appendChild(h('div', { class: 'notice warn' }, e.message));
			});
		}

		load();
	};
}());

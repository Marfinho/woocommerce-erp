/**
 * Mehr → Automatik: die Schalter der automatischen Abläufe an einem Ort.
 * Sie gehören zu den Workflow-Einstellungen; hier stehen nur die, die das ERP
 * selbst etwas tun lassen.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	var FLOWS = [
		{ key: 'auto_plan', label: 'Nächste Platten planen und slicen', hint: 'Aus dem Bedarf entstehen von selbst Platten.' },
		{ key: 'auto_start', label: 'Druck starten, wenn die Platte frei ist', hint: 'Fehler, Pause und überfällige Wartung sperren den Start.' },
		{ key: 'label_auto', label: 'Plattenetikett von selbst drucken', hint: 'Braucht einen Etikettendrucker.' }
	];

	UI.pages['automatik'] = function (item, ui) {
		var h = ui.h;
		var box = h('div', null, h('p', { class: 'muted' }, 'Wird geladen …'));
		ui.view().appendChild(box);

		var SENDS = [
			{ key: 'mahnungen', label: 'Erinnerung und 1. Mahnung verschicken', hint: 'Höchstens 10 am Tag. Nur mit Bankdaten, die höchstens 3 Tage alt sind.' },
			{ key: 'etiketten', label: 'DHL-Etikett für versandbereite Aufträge kaufen', hint: 'Kostet Porto. Höchstens 10 je Stunde.' }
		];
		var more = h('div');
		ui.view().appendChild(more);

		function paintSends(settings) {
			more.textContent = '';
			SENDS.forEach(function (f) {
				if (settings[f.key] === undefined) { return; }
				more.appendChild(row(f, !!settings[f.key], function (value) {
					var body = {};
					body[f.key] = value ? 1 : 0;
					ui.api('automatik', { method: 'POST', body: body })
						.then(function (r) { paintSends(r.settings); ui.toast('Gespeichert.'); })
						.catch(function (e) { ui.toast(e.message, true); });
				}));
			});
		}

		function row(f, on, set) {
			return h('div', { class: 'today-row' },
				h('div', { class: 'grow' }, h('b', null, f.label), h('small', null, f.hint)),
				h('div', { class: 'seg', role: 'group', 'aria-label': f.label },
					h('button', { type: 'button', 'aria-pressed': on ? 'true' : 'false', onclick: function () { set(true); } }, 'Von selbst'),
					h('button', { type: 'button', 'aria-pressed': on ? 'false' : 'true', onclick: function () { set(false); } }, 'Ich selbst')));
		}

		function paint(settings) {
			box.textContent = '';
			FLOWS.forEach(function (f) {
				var on = !!settings[f.key];
				function set(value) {
					var body = {};
					body[f.key] = value ? 1 : 0;
					ui.api('workflow/einstellungen', { method: 'POST', body: body })
						.then(function (r) { paint(r.settings); ui.toast('Gespeichert.'); })
						.catch(function (e) { ui.toast(e.message, true); });
				}
				box.appendChild(row(f, on, set));
			});
			if (ui.can('finanzen.bank')) {
				box.appendChild(h('div', { class: 'today-row' },
					h('div', { class: 'grow' }, h('b', null, 'Zahlungen den Rechnungen zuordnen'), h('small', null, 'Der Schalter steht beim Bankabgleich unter den Regeln.')),
					h('a', { class: 'btn small', href: '#/seite/bank' }, 'Öffnen')));
			}
		}

		ui.api('automatik').then(function (r) { paintSends(r.settings); }).catch(function () {});
		ui.api('workflow/einstellungen').then(function (r) { paint(r.settings); }).catch(function (e) {
			box.textContent = '';
			box.appendChild(h('div', { class: 'notice warn' }, e.message));
		});
	};
}());

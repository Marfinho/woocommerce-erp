/*
 * Versandmonitor im ERP: Labels, Sendungsstatus aus dem Cache und Auffälligkeiten.
 * Nur Anzeige. Ab 1000 px links die Sendungen, rechts Verlauf und Angaben der gewählten.
 *
 * Server: includes/Erp/Pages/Versandmonitor.php. Alle Texte gelangen über h() in die Seite,
 * nie über innerHTML.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	var FILTERS = [['', 'Alle'], ['auffaellig', 'Auffällig'], ['aktiv', 'Aktiv'], ['storniert', 'Storniert']];

	UI.pages['versandmonitor'] = function (item, ui) {
		var h = ui.h;
		var filter = '';
		var sel = '';
		var data = null;
		var wideMq = window.matchMedia('(min-width: 1000px)');

		ui.pageHead('Versandmonitor', 'Erzeugte DHL-Labels, Sendungsstatus aus dem Cache und Auffälligkeiten.', ui.classicBtn(item));

		var info = h('p', { class: 'muted' });
		var kpis = h('div', { class: 'vm-kpis' });
		var chips = h('div', { class: 'presets' });
		var box = h('div');
		ui.view().classList.add('broad');
		[info, kpis, chips, box].forEach(function (n) { ui.view().appendChild(n); });

		function load() {
			box.textContent = '';
			box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
			return ui.api('versandmonitor').then(function (d) { data = d; paintTop(d); paint(); })
				.catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		function paintTop(d) {
			info.textContent = 'Trackingstatus zuletzt abgerufen: ' + (d.latest || 'noch nie') + '. Der Status stammt aus dem Tracking-Cache (Abruf alle drei Stunden), nicht live von DHL.';
			kpis.textContent = '';
			var k = d.kpi;
			[['Aktive Labels', String(k.aktiv)], ['Stornierte Labels', String(k.storniert)], ['Aktiv mit Status', String(k.mit_status)],
				['Aktiv ohne Status', String(k.ohne_status), k.ohne_status > 0], ['Nettokosten aktiver Labels', ui.money(k.kosten_netto, 'EUR')],
				['Auffälligkeiten', String(k.auffaellig), k.auffaellig > 0]].forEach(function (t) {
				kpis.appendChild(h('div', { class: 'tile' + (t[2] ? ' warn' : '') }, h('div', { class: 'lab' }, t[0]), h('div', { class: 'val' }, t[1])));
			});
			chips.textContent = '';
			FILTERS.forEach(function (f) {
				chips.appendChild(h('button', { class: 'chip', type: 'button', 'aria-pressed': filter === f[0] ? 'true' : 'false', onclick: function () { filter = f[0]; paintTop(d); paint(); } }, f[1]));
			});
		}

		function shown() {
			return data.items.filter(function (i) {
				if (filter === 'auffaellig') { return i.hinweise.length > 0 || i.status.fehler; }
				if (filter === 'aktiv') { return i.aktiv !== false; }
				if (filter === 'storniert') { return i.aktiv === false; }
				return true;
			});
		}

		function tag(text, cls) { return h('span', { class: 'tag' + (cls ? ' ' + cls : '') }, text); }

		function statusText(i) {
			if (i.status.leer) { return i.aktiv === false ? '—' : 'kein Status'; }
			return i.status.text + (i.status.kuerzel ? ' (' + i.status.kuerzel + ')' : '');
		}

		function copy(text) {
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(function () { ui.toast('Sendungsnummer kopiert'); }, function () { ui.toast('Kopieren nicht möglich', true); });
			} else {
				ui.toast('Kopieren nicht möglich', true);
			}
		}

		function detail(i, pane) {
			pane.textContent = '';
			var acts = [];
			if (i.order_id) { acts.push(['O', 'Bestellung', function () { location.hash = '#/shop/' + i.order_id; }, true]); }
			acts.push(['C', 'Nummer kopieren', function () { copy(i.nummer); }]);
			if (i.nummer) { acts.push(['D', 'Bei DHL verfolgen', function () { window.open('https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html?piececode=' + encodeURIComponent(i.nummer), '_blank', 'noopener'); }]); }
			if (i.refresh) { acts.push(['R', 'Status jetzt abrufen', function () { window.open(i.refresh, '_blank', 'noopener'); }]); }
			pane.appendChild(ui.actionKeys(pane, acts));

			pane.appendChild(h('div', { class: 'page-head' },
				h('div', null, h('h2', { style: 'font-family:var(--font-mono);font-size:22px' }, i.nummer || 'ohne Nummer'),
					h('p', { class: 'muted', style: 'margin:4px 0 0' }, i.order_id ? 'Bestellung #' + i.order_id : 'Ohne Bestellung')),
				h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap;align-items:center' },
					i.aktiv === null ? null : tag(i.aktiv ? 'Label aktiv' : 'Label storniert', i.aktiv ? 'now' : ''),
					tag(statusText(i), i.status.fehler ? 'later' : ''))));

			if (i.hinweise.length) {
				pane.appendChild(h('div', { class: 'notice warn', style: 'margin-bottom:14px' }, h('b', null, 'Auffällig'),
					i.hinweise.map(function (t) { return h('p', { style: 'margin:6px 0 0' }, t); })));
			}

			var kv = [['Voraussichtlich zugestellt', i.eta || '—'], ['Zuletzt abgerufen', i.abruf || '—']];
			if (i.label) {
				kv.push(['Gewicht', i.label.gewicht_g ? i.label.gewicht_g.toLocaleString('de-DE') + ' g' : '—'],
					['Kosten netto', i.label.kosten === null ? '—' : ui.money(i.label.kosten, 'EUR')],
					['Label erstellt', i.label.erstellt || '—']);
				if (i.label.storniert) { kv.push(['Label storniert', i.label.storniert]); }
			}
			var kvBox = h('div', { class: 'kv' });
			kv.forEach(function (r) { kvBox.appendChild(h('span', null, r[0])); kvBox.appendChild(h('b', null, r[1])); });
			pane.appendChild(h('div', { class: 'card', style: 'margin-bottom:14px' }, kvBox));

			var ev = h('div', { class: 'card' }, h('h3', null, 'Ereignisverlauf'));
			if (!i.events) { ev.appendChild(h('p', { class: 'muted' }, 'Zu dieser Nummer gibt es keinen Eintrag im Tracking-Cache.')); }
			else if (!i.events.ok) { ev.appendChild(h('p', { class: 'muted' }, 'Die gespeicherten Ereignisse sind kein gültiges JSON und lassen sich nicht anzeigen.')); }
			else if (!i.events.list.length) { ev.appendChild(h('p', { class: 'muted' }, 'Keine Ereignisse gespeichert.')); }
			else {
				var tb = h('tbody');
				i.events.list.forEach(function (e) {
					tb.appendChild(h('tr', null, h('td', { class: 'num' }, e.zeit || '—'), h('td', null, e.status || '—'), h('td', { class: 'muted' }, e.ort || '—')));
				});
				ev.appendChild(h('div', { style: 'overflow-x:auto' }, h('table', { class: 'list' }, h('thead', null, h('tr', null, h('th', null, 'Zeitpunkt'), h('th', null, 'Status'), h('th', null, 'Ort'))), tb)));
			}
			pane.appendChild(ev);
		}

		function rowOf(i) {
			var warn = i.hinweise.length > 0 || i.status.fehler;
			return h('div', { class: 'row-card vk-c' + (i.key === sel ? ' kb-sel' : ''), 'data-key': i.key, tabindex: '0', role: 'button', 'aria-label': 'Sendung ' + i.nummer + ' öffnen' },
				h('div', { class: 'row-main' }, h('b', { style: 'font-family:var(--font-mono);font-size:13px' }, i.nummer || 'ohne Nummer'),
					h('small', null, (i.order_id ? '#' + i.order_id + ' · ' : '') + statusText(i))),
				h('div', { class: 'row-num' }, warn ? h('span', { class: 'tag later' }, 'auffällig') : (i.aktiv === false ? h('span', { class: 'tag' }, 'storniert') : null)));
		}

		function paint() {
			box.textContent = '';
			var list = shown();
			if (!list.length) { box.appendChild(h('div', { class: 'notice' }, filter ? 'Keine Sendung passt zu dieser Auswahl.' : 'Noch keine Labels erzeugt und der Tracking-Cache ist leer.')); paintShipments(); return; }

			if (wideMq.matches) {
				if (!list.some(function (i) { return i.key === sel; })) { sel = list[0].key; }
				var pane = h('div', { class: 'vk-split-detail' });
				var rowsEl = h('div', { class: 'rows' });
				list.forEach(function (i) {
					var r = rowOf(i);
					function choose() {
						sel = i.key;
						Array.prototype.forEach.call(rowsEl.children, function (n) { n.classList.toggle('kb-sel', n === r); });
						detail(i, pane);
					}
					r.addEventListener('click', choose);
					r.addEventListener('kbsel', choose);
					r.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); choose(); } });
					rowsEl.appendChild(r);
				});
				box.appendChild(h('div', { class: 'vk-split' }, h('div', { class: 'vk-split-list' }, h('p', { class: 'muted vk-count' }, list.length + (list.length === 1 ? ' Sendung' : ' Sendungen')), rowsEl), pane));
				detail(list.filter(function (i) { return i.key === sel; })[0], pane);
			} else {
				// Schmal: Zeile antippen klappt die Sendung darunter auf.
				var rows = h('div', { class: 'rows' });
				list.forEach(function (i) {
					var r = rowOf(i);
					var pane2 = null;
					r.addEventListener('click', function () {
						if (pane2) { pane2.remove(); pane2 = null; return; }
						pane2 = h('div', { class: 'vk-split-detail', style: 'margin:8px 0 14px' });
						detail(i, pane2);
						r.after(pane2);
					});
					rows.appendChild(r);
				});
				box.appendChild(rows);
			}
			paintShipments();
		}

		function paintShipments() {
			if (!data.shiptastic || !data.shipments.length) { return; }
			var tb = h('tbody');
			data.shipments.forEach(function (s) {
				tb.appendChild(h('tr', null, h('td', { class: 'num' }, '#' + s.id), h('td', null, s.order_id ? '#' + s.order_id : '—'), h('td', null, s.bestell), h('td', null, s.status), h('td', null, s.art),
					h('td', { class: 'num' }, s.nummer || '—'), h('td', null, s.dienst), h('td', null, s.land), h('td', { class: 'num' }, s.angelegt || '—'), h('td', { class: 'num' }, s.versendet || '—')));
			});
			box.appendChild(h('details', { class: 'card', style: 'margin-top:14px' }, h('summary', null, h('b', null, 'Shiptastic-Sendungen'), ' (' + data.shipments.length + ')'),
				h('div', { style: 'overflow-x:auto;margin-top:10px' }, h('table', { class: 'list' },
					h('thead', null, h('tr', null, ['Sendung', 'Bestellung', 'Bestellstatus', 'Sendungsstatus', 'Art', 'Trackingnummer', 'Versanddienst', 'Land', 'Angelegt', 'Versendet'].map(function (t) { return h('th', null, t); }))), tb))));
		}

		wideMq.addEventListener('change', function () { if (data && document.contains(box)) { paint(); } });
		load();
	};
})();

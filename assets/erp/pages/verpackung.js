/*
 * ERP-Seite „Verpackungsetiketten“ (nativ): A6-Etiketten für Modulkartons
 * und Set-Boxen, vier je A4-Bogen. Stückzahl je Produkt, Startfeld auf dem
 * ersten Bogen, dann PDF speichern oder an den A4-Drucker schicken.
 * Texte und EAN je Produkt sind änderbar. Kein innerHTML mit Daten.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};
	UI.routes = UI.routes || {};

	UI.pages['verpackung'] = function (item, ui) {
		var h = ui.h;
		var k = UI.kit(ui);
		ui.pageHead('Verpackungsetiketten', 'A6-Etiketten für Modulkartons und Set-Boxen. Vier Etiketten je A4-Bogen (105 × 148 mm, z. B. Avery 3483), nur Schwarz.');

		var box = h('div');
		ui.view().appendChild(box);
		k.loading(box);

		function paint(d) {
			box.textContent = '';
			var qty = {};
			var start = '1';
			var sum = h('b', null, '0');
			var sheets = h('b', null, '0');

			function recount() {
				var n = 0;
				Object.keys(qty).forEach(function (sku) { n += Math.max(0, parseInt(qty[sku].value, 10) || 0); });
				sum.textContent = String(n);
				sheets.textContent = String(n ? Math.ceil((n + parseInt(start, 10) - 1) / 4) : 0);
			}

			function selection() {
				var items = [];
				Object.keys(qty).forEach(function (sku) {
					var n = parseInt(qty[sku].value, 10) || 0;
					if (n > 0) { items.push({ sku: sku, qty: n }); }
				});
				return { items: items, start: parseInt(start, 10) };
			}

			// Startfeld: kleiner Bogen mit vier Feldern zum Antippen.
			var grid = h('div', { class: 'vp-grid', role: 'radiogroup', 'aria-label': 'Startfeld auf dem ersten Bogen' });
			function paintGrid() {
				grid.textContent = '';
				['1', '2', '3', '4'].forEach(function (n) {
					var used = parseInt(n, 10) < parseInt(start, 10);
					grid.appendChild(h('button', {
						type: 'button', role: 'radio', 'aria-checked': n === start ? 'true' : 'false',
						class: 'vp-cell' + (n === start ? ' on' : '') + (used ? ' used' : ''),
						title: used ? 'Feld ' + n + ' ist schon verbraucht' : 'Feld ' + n,
						onclick: function () { start = n; paintGrid(); recount(); }
					}, used ? '—' : n));
				});
			}
			paintGrid();

			var tbl = h('table', { class: 'list' });
			tbl.appendChild(h('thead', null, h('tr', null,
				h('th', null, 'Nr.'), h('th', null, 'Etikett'), h('th', null, 'EAN'), h('th', { class: 'num' }, 'Stück'), h('th', null, ''))));
			var tb = h('tbody');

			d.rows.forEach(function (r) {
				var input = h('input', { class: 'field', type: 'number', min: '0', max: String(d.max), step: '1', value: '0', style: 'max-width:6em;text-align:right', 'aria-label': 'Stück ' + r.label.name });
				input.addEventListener('input', recount);
				qty[r.sku] = input;
				var l = r.label;
				var name = h('div', null, h('b', null, l.name), ' ', k.tag(kindLabel(d, l.kind)),
					r.status !== 'aktiv' ? k.tag(r.status, 'warn') : null, l.custom ? k.tag('geändert') : null);
				var line = l.line ? h('div', { class: 'muted' }, l.line) : null;
				var edit = d.can_edit ? h('button', { class: 'btn', type: 'button', onclick: function () { editDialog(d, r, function () { load(); }); } }, 'Texte ändern') : null;
				tb.appendChild(h('tr', null,
					h('td', null, h('code', null, r.sku)),
					h('td', null, name, line),
					h('td', null, l.ean ? h('code', null, l.ean) : h('span', { class: 'muted' }, 'keine')),
					h('td', { class: 'num' }, input),
					h('td', null, edit)));
			});
			tbl.appendChild(tb);

			var printBtn = h('button', { class: 'btn primary', type: 'button', onclick: function () { printDialog(d, selection()); } }, 'Am ERP-Drucker drucken');
			var pdfBtn = h('button', { class: 'btn', type: 'button' }, ui.ico ? ui.ico('download') : null, 'PDF speichern');
			pdfBtn.addEventListener('click', function () {
				pdfBtn.disabled = true;
				ui.api('verpackungsetiketten/pdf', { method: 'POST', body: selection() })
					.then(function (r) { pdfBtn.disabled = false; k.download(r); })
					.catch(function (e) { pdfBtn.disabled = false; ui.toast(e.message, true); });
			});

			box.appendChild(h('div', { class: 'card' }, h('div', { class: 'kt-scroll' }, tbl)));
			box.appendChild(h('div', { class: 'card vp-foot' },
				h('div', null, h('div', { class: 'kt-l' }, 'Startfeld auf dem ersten Bogen'), grid,
					h('small', { class: 'muted' }, 'Bei einem angebrochenen Bogen: das erste freie Feld antippen. Reihenfolge: oben links, oben rechts, unten links, unten rechts.')),
				h('div', null, h('p', null, sum, ' Etiketten auf ', sheets, ' Bogen'),
					h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap' }, printBtn, pdfBtn),
					h('small', { class: 'muted' }, 'Lege die Bögen so ein, dass oben links Feld 1 liegt. Drucke ohne Skalierung (100 %).'))));
			recount();
		}

		function kindLabel(d, kind) {
			var hit = d.kinds.filter(function (x) { return x.value === kind; })[0];
			return hit ? hit.label : kind;
		}

		function printDialog(d, sel) {
			if (!sel.items.length) { ui.toast('Bitte gib bei mindestens einem Produkt eine Stückzahl ein.', true); return; }
			if (!d.printers.length) { ui.toast('Es ist kein ERP-Drucker angelegt. Lege ihn im Profilmenü unter Etikettendrucker an.', true); return; }
			var printer = h('select', { class: 'field', name: 'printer' }, d.printers.map(function (p) {
				return h('option', { value: p.id }, p.name + ' (' + p.id + ')' + (p.online ? '' : ' – offline'));
			}));
			k.formDialog('Verpackungsetiketten drucken', [k.field('Drucker', printer, 'Die Bögen gehen als A4 in die Druckwarteschlange.')], 'Drucken', function () {
				return ui.api('verpackungsetiketten/drucken', { method: 'POST', body: Object.assign({ printer: printer.value }, sel) });
			});
		}

		function editDialog(d, r, done) {
			var l = r.label;
			var name = k.input(l.name, { required: '', maxlength: '160' });
			var kind = k.select(d.kinds.map(function (x) { return [x.value, x.label]; }), l.kind);
			var line = k.input(l.line, { maxlength: '160' });
			var load = k.input(l.load, { maxlength: '160' });
			var content = k.area(l.content, { rows: 2, maxlength: '160' });
			var ean = k.input(l.ean, { inputmode: 'numeric', maxlength: '17', placeholder: '13 Ziffern' });
			var fields = [
				k.field('Name', name, 'Steht groß auf dem Etikett und auf dem Siegelstreifen.'),
				k.field('Art', kind, 'Bei Modulen druckt das ERP zusätzlich „Passt an: Haster-Haken-Leiste, Rundstab Ø 20 mm“.'),
				k.field('Satz', line),
				k.field('Last', load),
				k.field('Inhalt', content),
				k.field('EAN', ean, 'Leer lassen, wenn es noch keine gibt. Mit 12 Ziffern rechnet das ERP die Prüfziffer selbst aus.')
			];
			if (l.custom) {
				fields.push(h('button', { class: 'btn', type: 'button', onclick: function () {
					ui.api('verpackungsetiketten/texte/zuruecksetzen', { method: 'POST', body: { sku: r.sku } })
						.then(function (res) { ui.toast(res.message); dlg.close(); done(); })
						.catch(function (e) { ui.toast(e.message, true); });
				} }, 'Auf Vorgabe zurücksetzen'));
			}
			var dlg = k.formDialog('Etikett ' + r.sku, fields, 'Speichern', function () {
				return ui.api('verpackungsetiketten/texte', { method: 'POST', body: {
					sku: r.sku, name: name.value, kind: kind.value, line: line.value, load: load.value, content: content.value, ean: ean.value
				} });
			}, done, true);
		}

		function load() {
			ui.api('verpackungsetiketten').then(paint).catch(function (e) { k.fail(box, e); });
		}

		load();
	};
})();

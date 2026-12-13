/*
 * Rechnung zu einem ERP-Auftrag: Verkaufen (Angebot → Auftrag → Rechnung),
 * Rechnung nachholen, PDF und Mail. Genutzt von angebote.js und der
 * Auftragsliste in erp.js. Schnittstelle: includes/Erp/Pages/AuftragRechnung.php.
 * Kein innerHTML mit Daten.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};

	UI.rechnung = function (ui) {
		var h = ui.h;
		var k = UI.kit(ui);

		function today() {
			var d = new Date();
			return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
		}

		// Zahlungsart, Rechnungsdatum, Zahlungsziel (nur bei Überweisung sichtbar).
		function payFields() {
			var method = k.select([['bar', 'Bar'], ['paypal', 'PayPal'], ['ueberweisung', 'Überweisung']], 'bar', { 'aria-label': 'Zahlungsart' });
			var date = k.input(today(), { type: 'date', max: today() });
			var terms = k.input('14', { inputmode: 'numeric', 'aria-label': 'Zahlungsziel in Tagen' });
			var termsField = k.field('Zahlungsziel (Tage)', terms, 'Danach steht die Rechnung als überfällig im Mahnwesen.');
			function toggle() { termsField.style.display = method.value === 'ueberweisung' ? '' : 'none'; }
			method.addEventListener('change', toggle);
			toggle();
			return {
				fields: [k.field('Zahlungsart', method, 'Bar und PayPal gelten sofort als bezahlt.'), k.field('Rechnungsdatum', date), termsField],
				value: function () { return { payment_method: method.value, date: date.value, terms: terms.value }; }
			};
		}

		function mailDialog(orderId, done) {
			ui.api('auftraege/' + orderId + '/rechnung/mail').then(function (m) {
				var to = k.input(m.to, { type: 'email', required: '' });
				var subject = k.input(m.subject, { required: '' });
				var text = k.area(m.body, { rows: 8 });
				k.formDialog('Rechnung ' + m.number + ' senden', [k.field('An', to), k.field('Betreff', subject), k.field('Text', text, 'Das PDF hängt an.')], 'Senden', function () {
					return ui.api('auftraege/' + orderId + '/rechnung/senden', { method: 'POST', body: { to: to.value, subject: subject.value, body: text.value } });
				}, done, true);
			}).catch(function (e) { ui.toast(e.message, true); });
		}

		// Rechnung am ERP-Drucker (A4) drucken.
		function printDialog(orderId) {
			ui.api('auftraege/drucker').then(function (d) {
				if (!d.printers.length) { ui.toast('Es ist kein ERP-Drucker angelegt. Lege ihn im Profilmenü unter Etikettendrucker an.', true); return; }
				var sel = h('select', { class: 'field', name: 'printer' }, d.printers.map(function (p) {
					return h('option', { value: p.id }, p.name + (p.online ? '' : ' (offline)'));
				}));
				k.formDialog('Rechnung drucken', [k.field('Drucker', sel, 'Die Rechnung geht als A4-Blatt in die Druckwarteschlange.')], 'Drucken', function () {
					return ui.api('auftraege/' + orderId + '/rechnung/drucken', { method: 'POST', body: { printer: sel.value } });
				});
			}).catch(function (e) { ui.toast(e.message, true); });
		}

		// Knöpfe zu einer vorhandenen Rechnung.
		function buttons(orderId) {
			return h('div', { class: 'kt-actions' },
				h('button', { class: 'btn primary', type: 'button', onclick: function () { printDialog(orderId); } }, 'Drucken'),
				k.fileBtn('Rechnung PDF', 'auftraege/' + orderId + '/rechnung/pdf'),
				h('button', { class: 'btn', type: 'button', onclick: function () { mailDialog(orderId); } }, 'Per Mail senden'),
				h('button', { class: 'btn', type: 'button', onclick: function () {
					k.confirmDo('PDF neu erstellen', 'Das PDF der Rechnung entsteht neu mit den aktuellen Firmendaten (z. B. Bankverbindung). Nummer, Datum und Betrag bleiben gleich. Das bisherige PDF bleibt als Kopie im Archiv.', 'Neu erstellen', function () {
						return ui.api('auftraege/' + orderId + '/rechnung/neu', { method: 'POST', body: {} });
					});
				} }, 'PDF neu erstellen'));
		}

		function afterDialog(orderId, inv) {
			ui.dlg('Rechnung ' + inv.number, h('div', { class: 'sheet-body' },
				h('p', null, 'Gesamt ' + k.eur(inv.total) + (inv.paid ? ' · bezahlt' : ' · offen, steht im Mahnwesen')),
				buttons(orderId)));
		}

		// Angebot verkaufen: Auftrag und Rechnung in einem Schritt.
		function sellDialog(q, done) {
			var p = payFields();
			k.formDialog('Verkaufen: ' + q.number, [h('p', null, q.recipient + ' · ' + k.eur(q.total) + '. Es entstehen Auftrag und Rechnung, die Artikel werden aus dem Lager ausgebucht.')].concat(p.fields), 'Verkaufen + Rechnung', function () {
				return ui.api('angebote/' + q.id + '/verkauf', { method: 'POST', body: p.value() });
			}, function (r) {
				if (done) { done(r); }
				if (r && r.invoice) { afterDialog(r.order_op_id, r.invoice); }
			});
		}

		// Rechnung zu einem bestehenden Auftrag nachholen.
		function invoiceDialog(orderId, label, done) {
			var p = payFields();
			k.formDialog('Rechnung schreiben', [h('p', null, label + '. Die Rechnung bekommt die nächste Rechnungsnummer und wird als Einnahme gebucht.')].concat(p.fields), 'Rechnung schreiben', function () {
				return ui.api('auftraege/' + orderId + '/rechnung', { method: 'POST', body: p.value() });
			}, function (r) {
				if (done) { done(r); }
				if (r && r.number) { afterDialog(orderId, r); }
			});
		}

		return { sellDialog: sellDialog, invoiceDialog: invoiceDialog, buttons: buttons, mailDialog: mailDialog, printDialog: printDialog };
	};
})();

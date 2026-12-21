/*
 * ERP-Seite „Shop-Mails“: Versand aller Shop-Mails über ein ERP-Postfach.
 * Daten über /lw16/v1/erp/mailversand (siehe includes/Erp/Pages/Mailversand.php).
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	function when(s) {
		if (!s) { return '–'; }
		var d = new Date(s.replace(' ', 'T'));
		return isNaN(d) ? s : d.toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
	}

	UI.pages['mailversand'] = function (item, ui) {
		var h = ui.h;
		ui.pageHead('Shop-Mails', 'Über welches Postfach der Shop seine Mails sendet: Bestellmails, Passwort-Reset, Rechnungen, Kontaktformular. WP Mail SMTP ist dann nicht mehr nötig.', null);
		var box = h('div');
		ui.view().appendChild(box);

		function post(body) {
			return ui.api('mailversand', { method: 'POST', body: body });
		}

		function paint(d) {
			box.textContent = '';
			var s = d.settings;

			if (d.wpmailsmtp) {
				box.appendChild(h('div', { class: 'notice warn', style: 'margin-bottom:14px' },
					'WP Mail SMTP ist noch aktiv. Mit eingeschaltetem ERP-Versand gewinnt das ERP; WP Mail SMTP kannst du nach einer Woche ohne Fehler deaktivieren.'));
			}
			if (s.enabled && !d.usable) {
				box.appendChild(h('div', { class: 'notice warn', style: 'margin-bottom:14px' },
					'Der ERP-Versand ist eingeschaltet, aber das Postfach ist nicht nutzbar. Die Mails gehen über den bisherigen Weg. Prüfe das Postfach unter Postfächer.'));
			}

			var sel = h('select', { class: 'field' }, [h('option', { value: '0' }, '– bitte wählen –')].concat(d.accounts.map(function (a) {
				return h('option', { value: String(a.id), selected: a.id === s.account_id },
					a.label + ' (' + a.email + ', ' + a.smtp + ')' + (a.active ? (a.readable ? '' : ' – Passwort nicht lesbar') : ' – aus'));
			})));
			var on = h('input', { type: 'checkbox', checked: !!s.enabled });
			var save = h('button', { class: 'btn primary', type: 'button' }, 'Speichern');
			var test = h('button', { class: 'btn', type: 'button' }, 'Verbindung testen');
			var to = h('input', { class: 'field', type: 'email', value: d.user_email || '', style: 'max-width:22em' });
			var mail = h('button', { class: 'btn', type: 'button' }, 'Testmail senden');

			function run(btn, body, reload) {
				btn.addEventListener('click', function () {
					[save, test, mail].forEach(function (b) { b.disabled = true; });
					post(body()).then(function (r) {
						ui.toast(r.message, !r.ok);
						if (r.ok && reload) { return load(); }
					}).catch(function (e) { ui.toast(e.message, true); }).then(function () {
						[save, test, mail].forEach(function (b) { b.disabled = false; });
					});
				});
			}
			run(save, function () { return { aktion: 'speichern', enabled: on.checked, account_id: Number(sel.value) }; }, true);
			run(test, function () { return { aktion: 'testen', account_id: Number(sel.value) }; }, false);
			run(mail, function () { return { aktion: 'testmail', to: to.value }; }, true);

			box.appendChild(h('div', { class: 'card', style: 'margin-bottom:14px' },
				h('h3', null, 'Versand über das ERP'),
				h('label', { style: 'display:block;margin-bottom:12px' }, h('span', null, 'Postfach'), sel,
					h('small', { class: 'muted', style: 'display:block' }, 'Zugangsdaten stehen nur im Postfach (Verkauf → Postfächer), nicht doppelt.')),
				h('label', { style: 'display:flex;gap:8px;align-items:flex-start;margin-bottom:12px' }, on,
					h('span', null, 'Alle Shop-Mails über dieses Postfach senden. Ausgeschaltet gilt der bisherige Weg.')),
				h('p', { style: 'display:flex;gap:8px;flex-wrap:wrap' }, save, test)));

			box.appendChild(h('div', { class: 'card', style: 'margin-bottom:14px' },
				h('h3', null, 'Testmail'),
				h('label', { style: 'display:block;margin-bottom:12px' }, h('span', null, 'Empfänger'), to,
					h('small', { class: 'muted', style: 'display:block' }, 'Sendet eine echte Mail wie der Shop. Gespeichert wird zuerst, dann testen.')),
				h('p', null, mail)));

			var rows = d.log.map(function (l) {
				return h('tr', null,
					h('td', null, when(l.time)),
					h('td', null, l.ok ? 'gesendet' : 'Fehler'),
					h('td', null, l.route === 'erp' ? 'ERP' : 'bisher'),
					h('td', null, l.to),
					h('td', null, l.subject),
					h('td', null, l.message));
			});
			box.appendChild(h('div', { class: 'card' }, h('h3', null, 'Letzte 50 Mails'),
				rows.length
					? h('table', { class: 'table' }, h('thead', null, h('tr', null, ['Zeit', 'Ergebnis', 'Weg', 'An', 'Betreff', 'Meldung'].map(function (t) { return h('th', null, t); }))), h('tbody', null, rows))
					: h('p', { class: 'muted' }, 'Noch keine Mails seit dem Einschalten dieser Seite.')));
		}

		function load() {
			return ui.api('mailversand').then(paint).catch(function (e) {
				box.textContent = '';
				box.appendChild(h('div', { class: 'notice warn' }, e.message || 'Laden fehlgeschlagen.'));
			});
		}
		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		load();
	};
})();

/*
 * ERP-Seite „Kontaktanfragen“: Nachrichten aus dem Kontaktformular.
 * Daten über /lw16/v1/erp/kontaktanfragen (siehe includes/Erp/Pages/Kontaktanfragen.php).
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	function when(s) {
		var d = new Date(String(s || '').replace(' ', 'T'));
		return isNaN(d) ? (s || '–') : d.toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
	}

	UI.pages['kontaktanfragen'] = function (item, ui) {
		var h = ui.h;
		ui.pageHead('Kontaktanfragen', 'Nachrichten aus dem Kontaktformular der Website. Die Mail an dich kommt zusätzlich; antworte direkt darauf oder über den Link.', null);
		var box = h('div');
		ui.view().appendChild(box);

		function act(body) {
			return ui.api('kontaktanfragen', { method: 'POST', body: body }).then(function (r) { ui.toast(r.message, !r.ok); return load(); })
				.catch(function (e) { ui.toast(e.message, true); });
		}

		function paint(d) {
			box.textContent = '';
			if (!d.anfragen.length) {
				box.appendChild(h('div', { class: 'card' }, 'Noch keine Anfragen.'));
				return;
			}
			var rows = d.anfragen.map(function (a) {
				var neu = a.status === 'neu';
				var toggle = h('button', { class: 'btn', type: 'button' }, neu ? 'Erledigt' : 'Wieder öffnen');
				toggle.addEventListener('click', function () { act({ id: a.id, status: neu ? 'erledigt' : 'neu' }); });
				var del = h('button', { class: 'btn', type: 'button' }, 'Löschen');
				del.addEventListener('click', function () {
					if (window.confirm('Diese Anfrage endgültig löschen?')) { act({ aktion: 'loeschen', id: a.id }); }
				});
				return h('tr', null,
					h('td', null, when(a.erstellt)),
					h('td', null, h('strong', null, a.name), h('br'), h('a', { href: 'mailto:' + a.email + '?subject=' + encodeURIComponent('Deine Nachricht an Lindenweg16') }, a.email)),
					h('td', { style: 'white-space:pre-wrap;max-width:36em' }, a.nachricht),
					h('td', null, neu ? 'neu' : 'erledigt', a.mail_ok ? '' : h('div', { class: 'muted' }, 'Mail an dich fehlgeschlagen')),
					h('td', { style: 'white-space:nowrap' }, toggle, ' ', del));
			});
			box.appendChild(h('div', { class: 'card' },
				h('table', { class: 'table' },
					h('thead', null, h('tr', null, ['Eingang', 'Von', 'Nachricht', 'Status', ''].map(function (t) { return h('th', null, t); }))),
					h('tbody', null, rows))));
		}

		function load() {
			return ui.api('kontaktanfragen').then(paint).catch(function (e) {
				box.textContent = '';
				box.appendChild(h('div', { class: 'notice warn' }, e.message || 'Laden fehlgeschlagen.'));
			});
		}
		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		load();
	};
})();

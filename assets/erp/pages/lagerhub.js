/*
 * ERP-Seite „Lager-Hub“ (nativ): Picklisten für das Lager mit LED-Regal,
 * Sammelpicklisten, Druckansicht und Einstellungen der Schnittstelle.
 * Das ERP ruft den Hub nie selbst auf – Links öffnen ihn im neuen Tab.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	var STATUS = { '': 'Alle', offen: 'Offen', in_arbeit: 'In Arbeit', fehlmenge: 'Fehlmenge', fertig: 'Fertig', storniert: 'Storniert' };

	UI.pages['lagerhub'] = function (item, ui) {
		var h = ui.h;
		var filter = '';
		ui.pageHead('Lager-Hub', 'Picklisten für das Lager mit LED-Regal und Waage. Der Hub im Heimnetz holt sie ab und meldet zurück.');

		var box = h('div');
		ui.view().appendChild(box);

		function card(titel) {
			var c = h('div', { class: 'card', style: 'margin-bottom:14px' }, h('h3', null, titel));
			box.appendChild(c);
			return c;
		}

		function zeit(unix, jetzt) {
			return unix ? ui.when(unix) + ' (' + ui.ago(unix, jetzt) + ')' : 'noch nie';
		}

		// Karton-Aufkleber der Liste in Pickreihenfolge (nach-)drucken.
		function aufkleberKnopf(id) {
			var b = h('button', { class: 'btn', type: 'button' }, 'Aufkleber drucken');
			b.addEventListener('click', function () {
				b.disabled = true;
				ui.api('lagerhub/liste/' + id + '/aufkleber', { method: 'POST' })
					.then(function (r) { ui.toast(r.message); })
					.catch(function (err) { ui.toast(err.message, true); })
					.then(function () { b.disabled = false; });
			});
			return b;
		}

		function details(id) {
			ui.api('lagerhub/liste/' + id).then(function (l) {
				var t = h('table', { class: 'list' });
				t.appendChild(h('thead', null, h('tr', null, h('th', null, 'SKU'), h('th', null, 'Artikel'), h('th', null, 'Farbe'),
					h('th', { class: 'num' }, 'Soll'), h('th', { class: 'num' }, 'Ist'), h('th', null, 'Lagerort'), h('th', null, 'Herkunft'))));
				var tb = h('tbody');
				l.positionen.forEach(function (p) {
					tb.appendChild(h('tr', null, h('td', null, h('code', null, p.sku)), h('td', null, p.bezeichnung), h('td', null, p.farbe),
						h('td', { class: 'num' }, ui.qty(p.menge_soll)), h('td', { class: 'num' }, p.menge_ist === null ? '–' : ui.qty(p.menge_ist)),
						h('td', null, p.lagerort || 'noch unbekannt'), h('td', null, p.herkunft_text)));
				});
				t.appendChild(tb);
				ui.dlg('Pickliste ' + l.code + ' · ' + (STATUS[l.status] || l.status) + ' · v' + l.version, h('div', null,
					l.hinweis_text ? h('div', { class: 'notice warn' }, l.hinweis_text) : null,
					h('p', null, 'Bestellungen: ' + l.bestellungen.map(function (b) { return '#' + b.nummer + (b.kunde ? ' (' + b.kunde + ')' : ''); }).join(', ')),
					h('div', { style: 'overflow-x:auto' }, t),
					h('p', null,
						h('a', { class: 'btn primary', href: l.hub_link, target: '_blank', rel: 'noopener' }, 'Im Lager picken'), ' ',
						h('a', { class: 'btn', href: l.druck_url, target: '_blank', rel: 'noopener' }, 'Druckansicht'), ' ',
						aufkleberKnopf(l.id))
				), true);
			}).catch(function (e) { ui.toast(e.message, true); });
		}

		function paint(d) {
			box.textContent = '';
			var e = d.einstellungen;

			// Zustand.
			var st = card('Verbindung');
			if (!d.installiert) {
				st.appendChild(h('div', { class: 'notice warn' }, 'Das Modul ist zurückgebaut. Beim Einschalten werden die Tabellen neu angelegt.'));
			}
			st.appendChild(h('div', { class: 'kv' },
				h('span', null, 'Modul'), h('b', null, e.aktiv ? 'eingeschaltet' : 'ausgeschaltet'),
				h('span', null, 'Letzter Kontakt des Hubs'), h('span', null, zeit(d.letzter_kontakt, d.jetzt)),
				h('span', null, 'Letzte Buchung vom Hub'), h('span', null, zeit(d.letzter_sync, d.jetzt)),
				h('span', null, 'Schnittstelle'), h('code', null, d.api_basis),
				h('span', null, 'Hub'), h('a', { href: e.hub_url, target: '_blank', rel: 'noopener' }, e.hub_url)));
			var test = h('button', { class: 'btn', type: 'button' }, 'Testverbindung');
			test.addEventListener('click', function () {
				load().then(function () { ui.toast('Stand neu geladen. Das ERP ruft den Hub nicht selbst an – angezeigt wird, wann er sich zuletzt gemeldet hat.'); });
			});
			st.appendChild(h('p', { class: 'muted' }, 'Das ERP ruft den Hub nie selbst auf. „Testverbindung“ zeigt deshalb, wann sich der Hub zuletzt gemeldet hat.'));
			st.appendChild(test);

			// Picklisten.
			var pl = card('Picklisten');
			var chips = h('div', { class: 'presets', style: 'margin-bottom:10px' });
			Object.keys(STATUS).forEach(function (k) {
				chips.appendChild(h('button', { class: 'chip', type: 'button', 'aria-pressed': filter === k ? 'true' : 'false', onclick: function () { filter = k; load(); } }, STATUS[k]));
			});
			pl.appendChild(chips);
			var t = h('table', { class: 'list' });
			t.appendChild(h('thead', null, h('tr', null, h('th', null, 'Liste'), h('th', null, 'Bestellung'), h('th', null, 'Status'),
				h('th', { class: 'num' }, 'Positionen'), h('th', null, 'Geändert'), h('th', null, ''))));
			var tb = h('tbody');
			if (!d.listen.length) { tb.appendChild(h('tr', null, h('td', { colspan: '6' }, 'Keine Picklisten in dieser Auswahl.'))); }
			d.listen.forEach(function (l) {
				var info = h('td', null, h('b', null, l.code), h('div', { class: 'muted' }, (l.typ === 'sammel' ? 'Sammelliste' : 'Auftragsliste') + ' · v' + l.version));
				if (l.hinweis) { info.appendChild(h('div', { class: 'tag later' }, 'Hinweis')); }
				var detail = h('button', { class: 'btn', type: 'button' }, 'Ansehen');
				detail.addEventListener('click', function () { details(l.id); });
				tb.appendChild(h('tr', null, info,
					h('td', null, l.order_id ? '#' + l.order_id : 'mehrere'),
					h('td', null, h('span', { class: 'tag' + (l.status === 'offen' || l.status === 'in_arbeit' ? ' now' : '') }, STATUS[l.status] || l.status)),
					h('td', { class: 'num' }, String(l.positionen)),
					h('td', null, l.geaendert ? ui.when(Date.parse(l.geaendert) / 1000) : ''),
					h('td', null, detail, ' ',
						h('a', { class: 'btn primary', href: l.hub_link, target: '_blank', rel: 'noopener' }, 'Im Lager picken'), ' ',
						h('a', { class: 'btn', href: l.druck_url, target: '_blank', rel: 'noopener' }, 'Drucken'), ' ',
						aufkleberKnopf(l.id))));
			});
			t.appendChild(tb);
			pl.appendChild(h('div', { style: 'overflow-x:auto' }, t));

			// Bestellungen → Sammelliste.
			if (e.aktiv) {
				var sb = card('Sammelpickliste');
				var marks = [];
				var ot = h('table', { class: 'list' });
				var obody = h('tbody');
				if (!d.bestellungen.length) { obody.appendChild(h('tr', null, h('td', { colspan: '4' }, 'Keine Bestellungen im auslösenden Status.'))); }
				d.bestellungen.forEach(function (o) {
					var frei = !o.liste || (o.liste.typ === 'auftrag' && o.liste.status === 'offen');
					var cb = h('input', { type: 'checkbox', disabled: !frei, 'aria-label': 'Bestellung #' + o.nummer + ' markieren' });
					marks.push({ id: o.id, cb: cb });
					obody.appendChild(h('tr', null, h('td', null, cb), h('td', null, '#' + o.nummer), h('td', null, o.name + ' · ' + o.datum),
						h('td', null, o.liste ? ('Liste #' + o.liste.id + ' · ' + (o.liste.typ === 'sammel' ? 'Sammelliste' : 'Auftragsliste') + ' · ' + (STATUS[o.liste.status] || o.liste.status)) : 'noch keine Liste')));
				});
				ot.appendChild(obody);
				var mk = h('button', { class: 'btn primary', type: 'button' }, 'Sammelpickliste erstellen');
				mk.addEventListener('click', function () {
					var ids = marks.filter(function (m) { return m.cb.checked; }).map(function (m) { return m.id; });
					mk.disabled = true;
					ui.api('lagerhub/sammel', { method: 'POST', body: { bestellungen: ids } }).then(function (r) {
						ui.toast(r.message); return load();
					}).catch(function (err) { ui.toast(err.message, true); }).then(function () { mk.disabled = false; });
				});
				var nach = h('button', { class: 'btn', type: 'button' }, 'Fehlende Listen nachholen');
				nach.addEventListener('click', function () {
					nach.disabled = true;
					ui.api('lagerhub/nachholen', { method: 'POST', body: {} }).then(function (r) {
						ui.toast(r.message); return load();
					}).catch(function (err) { ui.toast(err.message, true); }).then(function () { nach.disabled = false; });
				});
				sb.appendChild(h('p', { class: 'muted' }, 'Markierte Bestellungen werden zu einer Liste mit summierten Mengen. Ihre offenen Auftragslisten gehen darin auf. Bestellungen, deren Liste schon gepickt wird, lassen sich nicht markieren.'));
				sb.appendChild(h('div', { style: 'overflow-x:auto' }, ot));
				sb.appendChild(h('p', null, mk, ' ', nach));
			}

			if (d.darf_einrichten) { einstellungen(d); }
		}

		function checks(liste, gewaehlt) {
			var wrap = h('div', { class: 'label-area' });
			var boxes = [];
			Object.keys(liste).forEach(function (k) {
				var cb = h('input', { type: 'checkbox', checked: gewaehlt.indexOf(k) >= 0 });
				boxes.push({ k: k, cb: cb });
				wrap.appendChild(h('label', { style: 'display:block;min-height:44px' }, cb, ' ', liste[k]));
			});
			return { el: wrap, werte: function () { return boxes.filter(function (b) { return b.cb.checked; }).map(function (b) { return b.k; }); } };
		}

		function einstellungen(d) {
			var e = d.einstellungen;
			var c = card('Einstellungen');
			var aktiv = h('input', { type: 'checkbox', checked: !!e.aktiv });
			var url = h('input', { class: 'field', type: 'url', value: e.hub_url, placeholder: 'http://lager.local' });
			var aus = checks(d.statuses, e.ausloeser);
			var typen = checks(d.typen, e.typen);
			var arten = checks(d.arten, e.bestand_arten);
			var aufkleber = h('input', { type: 'checkbox', checked: !!e.aufkleber_auto });

			c.appendChild(h('label', { style: 'display:block;min-height:44px' }, aktiv, ' Modul eingeschaltet'));
			c.appendChild(h('label', null, 'Adresse des Hubs (für die Links „Im Lager picken“ und „Im Regal zeigen“)', url));
			c.appendChild(h('h4', null, 'Pickliste entsteht beim Wechsel in'));
			c.appendChild(aus.el);
			c.appendChild(h('label', { style: 'display:block;min-height:44px' }, aufkleber, ' Karton-Aufkleber automatisch drucken, sobald eine Auftrags-Pickliste entsteht (in Pickreihenfolge, an den Etikettendrucker aus Profilmenü → Etikettendrucker)'));
			c.appendChild(h('h4', null, 'Lagergeführt sind'));
			c.appendChild(typen.el);
			c.appendChild(h('h4', null, 'Diese Hub-Buchungen ändern den Bestand'));
			c.appendChild(arten.el);
			c.appendChild(h('p', { class: 'muted' }, '„Pick“ und alles mit Bestellnummer ändern den Bestand nie: Den Abgang einer Bestellung bucht das ERP genau einmal beim Kommissionieren bzw. Abschließen.'));

			var save = h('button', { class: 'btn primary', type: 'button' }, 'Speichern');
			save.addEventListener('click', function () {
				save.disabled = true;
				ui.api('lagerhub/einstellungen', { method: 'POST', body: { aktiv: aktiv.checked, hub_url: url.value, ausloeser: aus.werte(), typen: typen.werte(), bestand_arten: arten.werte(), aufkleber_auto: aufkleber.checked } })
					.then(function (r) { ui.toast(r.message); return load(); })
					.catch(function (err) { ui.toast(err.message, true); })
					.then(function () { save.disabled = false; });
			});
			c.appendChild(save);

			// Zugang.
			var z = card('Zugang des Hubs');
			z.appendChild(h('p', { class: 'muted' }, 'Der Hub meldet sich als Benutzer „lagerhub“ mit eigener Rolle und genau einem Recht an (Anwendungspasswort, Basic Auth über HTTPS). Ein neues Passwort ersetzt das alte nicht – alte bei Bedarf im Benutzerprofil widerrufen.'));
			var out = h('div');
			var neu = h('button', { class: 'btn', type: 'button' }, 'Anwendungspasswort erstellen');
			neu.addEventListener('click', function () {
				neu.disabled = true;
				ui.api('lagerhub/zugang', { method: 'POST', body: {} }).then(function (r) {
					out.textContent = '';
					out.appendChild(h('div', { class: 'notice' }, r.message, h('div', null, 'Benutzer: ', h('code', null, r.user)), h('div', null, 'Passwort: ', h('code', null, r.passwort))));
				}).catch(function (err) { ui.toast(err.message, true); }).then(function () { neu.disabled = false; });
			});
			z.appendChild(neu);
			z.appendChild(out);

			// Rückbau.
			if (!e.aktiv && d.installiert) {
				var r = card('Rückbau');
				var best = h('input', { class: 'field', type: 'text', placeholder: 'RUECKBAU', style: 'max-width:12em' });
				var go = h('button', { class: 'btn', type: 'button' }, 'Tabellen und Spalten entfernen');
				go.addEventListener('click', function () {
					ui.api('lagerhub/rueckbau', { method: 'POST', body: { bestaetigung: best.value } }).then(function (res) {
						ui.toast(res.message); return load();
					}).catch(function (err) { ui.toast(err.message, true); });
				});
				r.appendChild(h('p', { class: 'muted' }, 'Entfernt die Tabellen des Lager-Hubs (Orte, Buchungsjournal, Änderungsmarken, Zuordnung), die zusätzlichen Spalten der Picklisten, die Rolle und die Einstellungen. Bestandsbewegungen und die Picklisten selbst bleiben.'));
				r.appendChild(h('p', null, best, ' ', go));
			}
		}

		function load() {
			return ui.api('lagerhub' + (filter ? '?status=' + filter : '')).then(paint).catch(function (err) {
				box.textContent = '';
				box.appendChild(h('div', { class: 'notice warn' }, err.message));
			});
		}

		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		load();
	};
})();

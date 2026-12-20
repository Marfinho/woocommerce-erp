/*
 * ERP-Seite „Bankabgleich“: Kontoauszug (CAMT/CSV) einlesen, Umsätze zuordnen.
 * Schnittstelle: includes/Erp/Pages/Bank.php. Kein innerHTML mit Daten.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	// Datei als Text lesen: UTF-8, sonst Windows-1252 (ältere Bank-CSVs).
	function readText(file) {
		return new Promise(function (resolve, reject) {
			var r = new FileReader();
			r.onload = function () {
				var buf = new Uint8Array(r.result);
				try { resolve(new TextDecoder('utf-8', { fatal: true }).decode(buf)); }
				catch (e) { resolve(new TextDecoder('windows-1252').decode(buf)); }
			};
			r.onerror = function () { reject(new Error('Die Datei ließ sich nicht lesen.')); };
			r.readAsArrayBuffer(file);
		});
	}

	UI.pages['bank'] = function (item, ui) {
		var h = ui.h;
		var k = UI.kit(ui);
		var state = { status: 'offen', q: '', page: 1, konto: '' };
		var last = null;
		var head = h('div');
		var body = h('div');
		var timer = null;

		var fileIn = h('input', { type: 'file', accept: '.xml,.csv,.txt,.sta', hidden: true });
		var importBtn = h('button', { class: 'btn primary', type: 'button', onclick: function () { fileIn.click(); } }, ui.ico ? ui.ico('upload') : null, 'Kontoauszug einlesen');
		fileIn.addEventListener('change', function () {
			var f = fileIn.files && fileIn.files[0];
			if (!f) { return; }
			importBtn.disabled = true;
			readText(f).then(function (text) {
				return ui.api('bank/import', { method: 'POST', body: { name: f.name, content: text } });
			}).then(function (r) {
				ui.toast(r.message);
				state.status = 'offen'; state.page = 1;
				load();
			}).catch(function (e) { ui.toast(e.message, true); })
				.then(function () { importBtn.disabled = false; fileIn.value = ''; });
		});

		var syncBtn = h('button', { class: 'btn', type: 'button', hidden: true, onclick: function () {
			syncBtn.disabled = true;
			ui.api('bank/vivid/abrufen', { method: 'POST', body: {} }).then(function (r) { ui.toast(r.message); load(); })
				.catch(function (e) { ui.toast(e.message, true); }).then(function () { syncBtn.disabled = false; });
		} }, 'Vivid abrufen');
		ui.pageHead('Bankabgleich', 'Umsätze von Vivid automatisch abrufen oder Kontoauszug einlesen – und jede Zahlung einer Rechnung, Shop-Bestellung oder einem Beleg zuordnen.', [syncBtn, importBtn, fileIn]);
		ui.view().appendChild(head);
		ui.view().appendChild(body);

		function money(n) {
			return h('span', { class: 'row-num ' + (n < 0 ? 'kt-neg' : 'kt-pos') }, (n > 0 ? '+' : '') + k.eur(n));
		}

		function assign(t, c) {
			ui.api('bank/' + t.id + '/zuordnen', { method: 'POST', body: { type: c.type, target_id: c.id } })
				.then(function (r) { ui.toast(r.message); load(); })
				.catch(function (e) { ui.toast(e.message, true); });
		}

		function pickDialog(t) {
			var box = h('div', { class: 'sheet-body' }, h('p', { class: 'muted' }, 'Wird geladen …'));
			var d = ui.dlg('Zuordnen: ' + k.eur(t.amount), box, true);
			ui.api('bank/' + t.id + '/kandidaten').then(function (r) {
				box.textContent = '';
				var search = k.input('', { type: 'search', placeholder: 'Nummer, Name oder Betrag …', 'aria-label': 'Suchen' });
				var list = h('div', { class: 'rows' });
				function paint() {
					var q = search.value.trim().toLowerCase();
					list.textContent = '';
					var rows = r.all.filter(function (c) { return !q || (c.label + ' ' + c.amount + ' ' + (c.refs || []).join(' ')).toLowerCase().indexOf(q) > -1; }).slice(0, 80);
					if (!rows.length) { list.appendChild(h('div', { class: 'card muted' }, r.all.length ? 'Nichts gefunden.' : (t.amount > 0 ? 'Keine offene Rechnung und keine wartende Shop-Bestellung.' : 'Kein Beleg der letzten 120 Tage offen.'))); }
					rows.forEach(function (c) {
						list.appendChild(h('article', { class: 'row-card kt-row' },
							h('div', { class: 'row-main' }, h('b', null, c.label), h('small', null, k.dmy(c.date))),
							h('div', { class: 'kt-num' }, k.eur(c.amount)),
							h('div', { class: 'kt-btns' }, h('button', { class: 'btn primary', type: 'button', onclick: function () { d.close(); assign(t, c); } }, 'Zuordnen'))));
					});
				}
				search.addEventListener('input', paint);
				box.appendChild(h('p', null, h('b', null, t.counterparty || '—'), ' · ', t.purpose || ''));
				box.appendChild(search);
				box.appendChild(list);
				paint();
				search.focus();
			}).catch(function (e) { k.fail(box, e); });
		}

		// Kartengutschrift: ein oder mehrere Kassentage. Bei Tagen vor der
		// Zahlungsart trägt man den Kartenanteil hier nach.
		function cardDaysDialog(t) {
			var box = h('div', { class: 'sheet-body' }, h('p', { class: 'muted' }, 'Wird geladen …'));
			var d = ui.dlg('Kassentage (Karte): ' + k.eur(t.amount), box, true);
			ui.api('bank/' + t.id + '/kassentage').then(function (r) {
				box.textContent = '';
				if (!r.tage.length) { box.appendChild(h('p', { class: 'muted' }, 'Kein abgeschlossener Kassentag mit Kartenumsatz offen.')); return; }
				var wahl = {};
				var fremd = k.input('', { inputmode: 'decimal', placeholder: '0,00', 'aria-label': 'davon Fremdgeld' });
				var sumEl = h('p', { class: 'muted' });
				var ok = h('button', { class: 'btn primary', type: 'button', disabled: true }, 'Zuordnen');
				// Wie Kit::amount auf dem Server: letztes Trennzeichen ist das Dezimalzeichen.
				function betrag(v) {
					var t = String(v).replace(/[\s\u00a0€]/g, '');
					var c = t.lastIndexOf(','), p = t.lastIndexOf('.');
					if (c >= 0 && c > p) { t = t.replace(/\./g, '').replace(',', '.'); }
					else if (p >= 0 && c >= 0) { t = t.replace(/,/g, ''); }
					else if (p >= 0 && /^[+-]?\d{1,3}(\.\d{3})+$/.test(t)) { t = t.replace(/\./g, ''); }
					return parseFloat(t) || 0;
				}
				function karteVon(x) { return x.karte !== null ? x.karte : betrag(wahl[x.id].input.value); }
				function paint() {
					var sum = 0, n = 0;
					r.tage.forEach(function (x) { if (wahl[x.id].box.checked) { sum += karteVon(x); n++; } });
					sum = Math.round(sum * 100) / 100;
					var fr = betrag(fremd.value);
					var fee = Math.round((sum + fr - t.amount) * 100) / 100;
					ok.disabled = !n || fee < 0;
					sumEl.textContent = !n ? 'Bitte Tage wählen.' : ('Kartenumsatz ' + k.eur(sum) + (fr ? ' + Fremdgeld ' + k.eur(fr) : '') + ' · Gutschrift ' + k.eur(t.amount) + (fee < 0 ? ' · Gutschrift ist höher als Kartenumsätze plus Fremdgeld.' : (fee > 0 ? ' · Gebühr ' + k.eur(fee) + ' wird als Eigenbeleg auf 4970 gebucht.' : ' · keine Gebühr.')));
				}
				var list = h('div', { class: 'rows' });
				r.tage.forEach(function (x) {
					var cb = h('input', { type: 'checkbox', 'aria-label': 'Kassentag ' + k.dmy(x.datum) });
					var inp = x.karte === null ? k.input('', { inputmode: 'decimal', placeholder: 'Kartenanteil', 'aria-label': 'Kartenanteil ' + k.dmy(x.datum) }) : null;
					wahl[x.id] = { box: cb, input: inp };
					cb.addEventListener('change', paint);
					if (inp) { inp.addEventListener('input', function () { if (inp.value.trim()) { cb.checked = true; } paint(); }); }
					list.appendChild(h('label', { class: 'row-card kt-row' },
						h('div', { class: 'row-main' }, h('b', null, cb, ' ', x.markt), h('small', null, k.dmy(x.datum) + ' · Umsatz ' + k.eur(x.umsatz) + (x.karte === null ? ' · ohne Zahlungsart: Kartenanteil eintragen' : ''))),
						h('div', { class: 'kt-num' }, inp || k.eur(x.karte))));
				});
				ok.addEventListener('click', function () {
					var tage = r.tage.filter(function (x) { return wahl[x.id].box.checked; }).map(function (x) { return { id: x.id, karte: x.karte === null ? wahl[x.id].input.value : '' }; });
					ok.disabled = true;
					ui.api('bank/' + t.id + '/kassentage', { method: 'POST', body: { tage: tage, fremdgeld: fremd.value } })
						.then(function (res) { d.close(); ui.toast(res.message); load(); })
						.catch(function (e) { ui.toast(e.message, true); ok.disabled = false; });
				});
				box.appendChild(h('p', null, h('b', null, t.counterparty || '—'), ' · ', t.purpose || ''));
				box.appendChild(list);
				fremd.addEventListener('input', paint);
				box.appendChild(k.field('davon Fremdgeld (brutto)', fremd, 'Kartenzahlungen, die jemand anderes über dein Gerät angenommen hat. Keine Einnahme, keine Ausgabe. Die Bargeldübergabe trägst du im Kassenbuch als Ausgabe ein.'));
				box.appendChild(sumEl);
				box.appendChild(h('p', { class: 'muted' }, 'Die Einnahme steht schon über den Kassentag in den Büchern. Hier wird nur die Gutschrift zugeordnet. Bei Tagen ohne Zahlungsart nimmt das ERP den Kartenanteil zusätzlich aus dem Kassenbuch, weil er nie Bargeld war.'));
				box.appendChild(h('div', { class: 'kt-btns' }, ok));
				paint();
			}).catch(function (e) { k.fail(box, e); });
		}

		function ignoreDialog(t) {
			var note = k.input('', { placeholder: 'z. B. Privatentnahme, Umbuchung Tagesgeld', required: '' });
			k.formDialog('Ohne Zuordnung erledigen', [
				h('p', null, k.eur(t.amount), ' · ', t.counterparty || ''),
				k.field('Was ist das?', note, 'Steht im Protokoll und in der Liste „erledigt“.')
			], 'Erledigt', function () {
				return ui.api('bank/' + t.id + '/ignorieren', { method: 'POST', body: { note: note.value } });
			}, load);
			note.focus();
		}

		function rowCard(t) {
			var main = h('div', { class: 'row-main' },
				h('b', null, t.counterparty || (t.source === 'vivid' && t.ext_type === 'transfer' ? 'Überweisung (Name kommt mit dem Kontoauszug)' : 'ohne Namen')),
				h('small', null, k.dmy(t.date) + (t.iban ? ' · ' + t.iban : '') + (t.source === 'vivid' ? ' · Vivid' : (t.source === 'fints' ? ' · FinTS' : '')) + (t.enriched ? ' + Auszug' : '')),
				t.purpose ? h('small', null, t.purpose) : null,
				t.pending ? h('div', { class: 'row-tags' }, k.tag('vorgemerkt – Betrag kann sich noch ändern', 'later')) : null);
			var btns = h('div', { class: 'kt-btns' });

			if (t.status === 'offen') {
				var sug = h('div', { class: 'row-tags' });
				t.suggestions.forEach(function (c) {
					sug.appendChild(h('button', { class: 'btn' + (c.score >= 90 ? ' primary' : ''), type: 'button', title: (c.why || []).join(', '), onclick: function () { assign(t, c); } }, '→ ' + c.label + ' (' + k.eur(c.amount) + ')'));
				});
				if (!t.suggestions.length) { sug.appendChild(h('small', { class: 'muted' }, 'Kein eindeutiger Vorschlag.')); }
				main.appendChild(sug);
				btns.appendChild(h('button', { class: 'btn', type: 'button', onclick: function () { pickDialog(t); } }, 'Andere wählen'));
				if (t.amount > 0) { btns.appendChild(h('button', { class: 'btn', type: 'button', onclick: function () { cardDaysDialog(t); } }, 'Kassentage (Karte)')); }
				btns.appendChild(h('button', { class: 'btn', type: 'button', onclick: function () { ignoreDialog(t); } }, 'Ohne Zuordnung'));
				if (t.amount < 0 && !t.suggestions.length && ui.findItem('buchhaltung')) { btns.appendChild(h('a', { class: 'btn', href: '#/seite/buchhaltung', title: 'Beleg hochladen, danach hier zuordnen' }, 'Beleg erfassen')); }
			} else {
				main.appendChild(h('div', { class: 'row-tags' },
					k.tag(t.status === 'zugeordnet' ? 'zugeordnet' : 'ohne Zuordnung', t.status === 'zugeordnet' ? 'now' : ''),
					h('small', { class: 'muted' }, ' ' + t.match_note + (t.matched_by ? ' · ' + t.matched_by : ''))));
				btns.appendChild(h('button', { class: 'btn', type: 'button', onclick: function () {
					k.confirmDo('Zuordnung lösen', 'Der Umsatz kommt zurück in „offen“. Eine schon bezahlt markierte Rechnung bleibt bezahlt.', 'Lösen', function () {
						return ui.api('bank/' + t.id + '/loesen', { method: 'POST', body: {} });
					}, load);
				} }, 'Lösen'));
			}

			return h('article', { class: 'row-card kt-row' + (t.status === 'offen' ? '' : ' kt-dim') }, main, h('div', { class: 'kt-num' }, money(t.amount)), btns);
		}

		function vividBox(d) {
			var v = d.vivid;
			var box = h('div', { class: 'card kt-gap' });
			if (v.connected) {
				var warn = v.expires_in !== null && v.expires_in <= 14;
				box.appendChild(h('div', { class: 'kt-bar' },
					h('div', null, h('b', null, 'Vivid verbunden'), ' ', k.tag('Schlüssel ' + v.key_hint, 'now'),
						h('div', null, h('small', { class: 'muted' }, 'Letzter Abruf: ' + (v.last_sync ? ui.when(v.last_sync) : 'noch keiner') + ' · stündlich automatisch' + (v.expires ? ' · Schlüssel gültig bis ' + k.dmy(v.expires) : '')))),
					d.can_connect ? h('div', { class: 'kt-btns' },
						h('button', { class: 'btn', type: 'button', onclick: function () { connectDialog(d); } }, 'Schlüssel erneuern'),
						h('button', { class: 'btn', type: 'button', onclick: function () {
							k.confirmDo('Vivid trennen', 'Der gespeicherte Schlüssel wird gelöscht. Bereits abgerufene Umsätze bleiben.', 'Trennen', function () {
								return ui.api('bank/vivid', { method: 'POST', body: { disconnect: 1 } });
							}, load);
						} }, 'Trennen')) : null));
				if (warn) { box.appendChild(h('div', { class: 'notice warn' }, v.expires_in < 0 ? 'Der Vivid-Schlüssel ist abgelaufen. Bitte in Vivid Business → API einen neuen anlegen und hier eintragen.' : 'Der Vivid-Schlüssel läuft in ' + v.expires_in + ' Tagen ab. Rechtzeitig einen neuen anlegen.')); }
				if (v.last_error) { box.appendChild(h('div', { class: 'notice warn' }, 'Letzter Abruf fehlgeschlagen (' + ui.when(v.last_error_at) + '): ' + v.last_error)); }
			} else {
				box.appendChild(h('div', { class: 'kt-bar' },
					h('div', null, h('b', null, 'Vivid Business verbinden'), h('div', null, h('small', { class: 'muted' }, 'Umsätze und Kontostand kommen dann stündlich von selbst. Nur lesend – das ERP kann kein Geld bewegen.'))),
					d.can_connect ? h('button', { class: 'btn primary', type: 'button', onclick: function () { connectDialog(d); } }, 'Verbinden') : h('small', { class: 'muted' }, 'Verbinden darf, wer die Einstellungen ändern darf.')));
			}
			return box;
		}

		function connectDialog(d) {
			var key = k.input('', { type: 'password', autocomplete: 'off', placeholder: 'vivid_sk_v1_…', required: '' });
			var exp = k.input(d.vivid.expires || '', { type: 'date' });
			k.formDialog('Vivid Business verbinden', [
				h('ol', { class: 'lg-content' },
					h('li', null, 'In Vivid Business im Browser anmelden (business.vivid.money) → „API“ → „API-Token hinzufügen“.'),
					h('li', null, 'Rechte ankreuzen: „accounts:read“ und „transactions:read“. Gültigkeit wählen (höchstens 180 Tage).'),
					h('li', null, 'Optional auf die IP-Adresse dieses Servers beschränken.'),
					h('li', null, 'Den Schlüssel kopieren – er wird nur einmal angezeigt – und hier einfügen.')),
				k.field('API-Schlüssel', key, 'Wird verschlüsselt gespeichert und nie wieder angezeigt.'),
				k.field('Gültig bis', exp, 'Das Datum aus Vivid. Rechtzeitig vorher kommt eine Erinnerung.'),
				h('p', { class: 'muted' }, 'Hinweis: Vivid gibt bei Überweisungen weder Namen noch Verwendungszweck heraus und nur 90 Tage rückwirkend. Für die Zuordnung nach Rechnungsnummer zusätzlich ab und zu den Umsatz-Export aus Vivid einlesen (CAMT/XML oder CSV) – gleiche Umsätze werden zusammengeführt, nicht doppelt angelegt.')
			], 'Prüfen und verbinden', function () {
				return ui.api('bank/vivid', { method: 'POST', body: { key: key.value, expires: exp.value } });
			}, load, true);
			key.focus();
		}

		// FinTS: Zugang eintragen, Abruf starten, auf Freigabe in der App warten.
		function fintsBox(d) {
			var f = d.fints;
			var box = h('div', { class: 'card kt-gap' });
			if (f.configured) {
				box.appendChild(h('div', { class: 'kt-bar' },
					h('div', null, h('b', null, 'FinTS eingerichtet'), ' ', k.tag(f.user_hint, 'now'),
						h('div', null, h('small', { class: 'muted' }, 'Letzter Abruf: ' + (f.last_sync ? ui.when(f.last_sync) : 'noch keiner') + ' · nur auf Knopfdruck, mit Freigabe in der App' + (f.has_pin ? ' · PIN verschlüsselt gespeichert' : ' · PIN bei jedem Abruf')))),
					h('div', { class: 'kt-btns' },
						h('button', { class: 'btn primary', type: 'button', onclick: function () { fintsRun(d); } }, 'Über FinTS abrufen'),
						f.can_transfer ? h('button', { class: 'btn', type: 'button', onclick: function () { transfersDialog(d); } }, 'Überweisungen') : null,
						d.can_connect ? h('button', { class: 'btn', type: 'button', onclick: function () { fintsDialog(d); } }, 'Zugang ändern') : null,
						d.can_connect ? h('button', { class: 'btn', type: 'button', onclick: function () {
							k.confirmDo('FinTS-Zugang löschen', 'Kennung, PIN und Produkt-ID werden gelöscht. Abgerufene Umsätze bleiben. Lösche die PIN danach auch in der Vivid-App.', 'Löschen', function () {
								return ui.api('bank/fints', { method: 'POST', body: { disconnect: 1 } });
							}, load);
						} }, 'Löschen') : null)));
				if (f.last_error) { box.appendChild(h('div', { class: 'notice warn' }, 'Letzter Abruf fehlgeschlagen (' + ui.when(f.last_error_at) + '): ' + f.last_error)); }
			} else {
				box.appendChild(h('div', { class: 'kt-bar' },
					h('div', null, h('b', null, 'Bankkonto per FinTS verbinden'), h('div', null, h('small', { class: 'muted' }, 'Holt Konten, Salden und Umsätze mit Name, IBAN und Verwendungszweck. Jeder Abruf wird in der Bank-App freigegeben. Nur lesend.'))),
					d.can_connect ? h('button', { class: 'btn', type: 'button', onclick: function () { fintsDialog(d); } }, 'FinTS einrichten') : h('small', { class: 'muted' }, 'Einrichten darf, wer die Einstellungen ändern darf.')));
			}
			if (f.missing) { box.appendChild(h('div', { class: 'notice warn' }, f.missing)); }
			return box;
		}

		function fintsDialog(d) {
			var f = d.fints;
			var url = k.input(f.url, { type: 'url', required: '' });
			var blz = k.input(f.blz, { inputmode: 'numeric', maxlength: 8, required: '' });
			var user = k.input('', { autocomplete: 'off', placeholder: f.has_user ? f.user_hint + ' (leer lassen = unverändert)' : '+49…' });
			var product = k.input('', { autocomplete: 'off', placeholder: f.has_product ? 'eingetragen (leer lassen = unverändert)' : 'Registrierungsnummer der DK' });
			var pin = k.input('', { type: 'password', autocomplete: 'new-password', placeholder: f.has_pin ? 'gespeichert (leer lassen = unverändert)' : 'FinTS-PIN aus der App' });
			var save = h('input', { type: 'checkbox', checked: f.configured ? f.save_pin : true });
			var holder = k.input(f.holder || '', { maxlength: 70, placeholder: 'Name des Kontoinhabers' });
			k.formDialog('FinTS einrichten', [
				h('ol', { class: 'lg-content' },
					h('li', null, 'In der Vivid-App: Transaktionen → Buchhaltung → Buchhaltungssoftware → „PIN erstellen“. Vivid zeigt die PIN nur einmal.'),
					h('li', null, 'Server und Bankleitzahl sind für Vivid schon eingetragen. Andere Bank: Werte der Bank eintragen.'),
					h('li', null, 'Benutzerkennung bei Vivid: deine Handynummer mit +49.'),
					h('li', null, 'Produkt-ID: kommt von der Deutschen Kreditwirtschaft nach der Registrierung auf fints.org.')),
				k.field('Server', url),
				k.field('Bankleitzahl', blz),
				k.field('Benutzerkennung', user),
				k.field('Produkt-ID', product),
				k.field('FinTS-PIN', pin, 'Wird verschlüsselt gespeichert und nie wieder angezeigt. Nach 5 falschen PINs sperrt Vivid den Zugang.'),
				h('label', { class: 'lg-chk' }, save, ' PIN speichern (sonst bei jedem Abruf eingeben)'),
				k.field('Kontoinhaber', holder, 'Steht bei Überweisungen als Absender.')
			], 'Speichern', function () {
				return ui.api('bank/fints', { method: 'POST', body: { url: url.value, blz: blz.value, user: user.value, product_id: product.value, pin: pin.value, save_pin: save.checked ? 1 : 0, holder: holder.value } });
			}, load, true);
		}

		// Ein FinTS-Vorgang (Abruf oder Überweisung): starten, auf Freigabe warten, Empfängerprüfung bestätigen.
		function fintsRun(d, opts) {
			opts = opts || { url: 'bank/fints/abrufen', title: 'Über FinTS abrufen', label: 'Abruf starten' };
			var info = h('p', null, 'Verbindung wird aufgebaut …');
			var hint = h('p', { class: 'muted' }, '');
			var pinIn = k.input('', { type: 'password', autocomplete: 'off', placeholder: 'FinTS-PIN' });
			var done = false;
			var waitT = null;
			var startBtn = h('button', { class: 'btn primary', type: 'button', onclick: function () { start(); } }, opts.label);
			var checkBtn = h('button', { class: 'btn', type: 'button', hidden: true, onclick: function () { poll(); } }, 'Ich habe freigegeben');
			var vopBtn = h('button', { class: 'btn primary', type: 'button', hidden: true, onclick: function () { confirmPayee(); } }, 'Trotzdem senden');
			var cancelBtn = h('button', { class: 'btn', type: 'button', onclick: function () { dialog.close(); } }, 'Abbrechen');
			var body = h('div', { class: 'sheet-body' }, opts.intro || null, info, hint, d.fints.has_pin ? null : k.field('FinTS-PIN', pinIn, 'Nur für diesen Vorgang, wird nicht gespeichert.'), h('div', { class: 'kt-btns' }, startBtn, vopBtn, checkBtn, cancelBtn));
			var dialog = ui.dlg(opts.title, body);
			dialog.addEventListener('close', function () {
				clearTimeout(waitT);
				if (!done) {
					ui.api('bank/fints/abbrechen', { method: 'POST', body: {} }).then(function (r) { if (r && r.message && r.message !== 'Abgebrochen.') { ui.toast(r.message, true); } }).catch(function () {});
				}
				if (opts.after) { opts.after(); } else { load(); }
			});

			function show(r) {
				if (r.status === 'fertig') {
					done = true;
					ui.toast(r.message);
					dialog.close();
					return;
				}
				startBtn.hidden = true;
				if (r.status === 'bestaetigen') {
					info.textContent = '';
					info.appendChild(h('div', { class: 'notice' + (r.level === 'ok' ? '' : ' warn') }, r.message));
					hint.textContent = (r.info ? r.info + ' ' : '') + (r.level === 'ok' ? 'Tippe auf „Senden“, danach gibst du die Überweisung in der App frei.' : 'Prüfe Name und IBAN. Sendest du trotzdem, trägst du das Risiko.');
					vopBtn.textContent = r.level === 'ok' ? 'Senden' : 'Trotzdem senden';
					vopBtn.hidden = false;
					vopBtn.disabled = false;
					checkBtn.hidden = true;
					return;
				}
				vopBtn.hidden = true;
				info.textContent = r.message;
				hint.textContent = 'Öffne die Vivid-App und gib frei. ' + (r.manual ? 'Tippe danach auf „Ich habe freigegeben“.' : 'Das ERP fragt alle ' + r.poll_after + ' Sekunden nach.');
				checkBtn.hidden = false;
				if (!r.manual) { waitT = setTimeout(poll, (r.poll_after || 3) * 1000); }
			}
			function fail(e) {
				done = true;
				info.textContent = '';
				info.appendChild(h('div', { class: 'notice warn' }, e.message));
				hint.textContent = '';
				checkBtn.hidden = true;
				startBtn.hidden = true;
				vopBtn.hidden = true;
				cancelBtn.textContent = 'Schließen';
			}
			function start() {
				startBtn.disabled = true;
				info.textContent = 'Verbindung wird aufgebaut …';
				ui.api(opts.url, { method: 'POST', body: { pin: pinIn.value } }).then(show).catch(fail);
				pinIn.value = '';
			}
			function poll() {
				clearTimeout(waitT);
				checkBtn.disabled = true;
				ui.api('bank/fints/status', { method: 'POST', body: {} }).then(show).catch(fail)
					.then(function () { checkBtn.disabled = false; });
			}
			function confirmPayee() {
				vopBtn.disabled = true;
				info.textContent = 'Wird an die Bank gegeben …';
				ui.api('bank/fints/bestaetigen', { method: 'POST', body: {} }).then(show).catch(fail);
			}

			if (d.fints.has_pin) { start(); } else { info.textContent = 'Gib die FinTS-PIN ein und starte.'; pinIn.focus(); }
		}

		var TSTATUS = {
			entwurf: ['Entwurf', ''], pruefung: ['Empfängerprüfung offen', 'later'], wird_gesendet: ['bei der Bank, Freigabe offen', 'later'],
			gesendet: ['gesendet', 'now'], fehler: ['abgelehnt, nicht gesendet', ''], unklar: ['unklar – in der App prüfen', 'later']
		};
		var TSOURCE = { frei: 'frei', beleg: 'Beleg', erstattung: 'Erstattung', affiliate: 'Affiliate' };

		// Überweisungen: Liste, neue anlegen, senden.
		function transfersDialog(d) {
			var box = h('div', { class: 'sheet-body' }, h('p', { class: 'muted' }, 'Wird geladen …'));
			var dlg = ui.dlg('Überweisungen', box, true);
			function reload() {
				ui.api('bank/ueberweisungen').then(function (r) { paintT(r); }).catch(function (e) { k.fail(box, e); });
			}
			function send(t) {
				dlg.close();
				fintsRun(d, {
					url: 'bank/ueberweisungen/' + t.id + '/senden', title: 'Überweisung senden', label: 'An die Bank geben',
					intro: h('p', null, h('b', null, k.eur(t.amount)), ' an ', h('b', null, t.payee_name), h('br'), t.payee_iban, h('br'), t.purpose),
					after: function () { load(); transfersDialog(d); }
				});
			}
			function paintT(r) {
				box.textContent = '';
				box.appendChild(h('div', { class: 'notice' }, 'Jede Überweisung gibst du zusätzlich in der Vivid-App frei. Vorher prüft die Bank, ob Name und IBAN zusammenpassen.'));
				box.appendChild(h('div', { class: 'kt-btns' }, h('button', { class: 'btn primary', type: 'button', onclick: function () { newForm(r); } }, '+ Neue Überweisung')));
				var list = h('div', { class: 'rows' });
				if (!r.transfers.length) { list.appendChild(h('div', { class: 'card muted' }, 'Noch keine Überweisung.')); }
				r.transfers.forEach(function (t) {
					var st = TSTATUS[t.status] || [t.status, ''];
					var btns = h('div', { class: 'kt-btns' });
					if (t.status === 'entwurf' || t.status === 'fehler') {
						btns.appendChild(h('button', { class: 'btn primary', type: 'button', onclick: function () { send(t); } }, t.status === 'fehler' ? 'Erneut senden' : 'Senden'));
						btns.appendChild(h('button', { class: 'btn', type: 'button', onclick: function () {
							ui.api('bank/ueberweisungen/' + t.id + '/verwerfen', { method: 'POST', body: {} }).then(function (x) { ui.toast(x.message); reload(); }).catch(function (e) { ui.toast(e.message, true); });
						} }, 'Verwerfen'));
					}
					if (t.status === 'unklar') {
						[[1, 'In der App ausgeführt'], [0, 'Nicht ausgeführt']].forEach(function (o) {
							btns.appendChild(h('button', { class: 'btn', type: 'button', onclick: function () {
								ui.api('bank/ueberweisungen/' + t.id + '/klaeren', { method: 'POST', body: { sent: o[0] } }).then(function (x) { ui.toast(x.message); reload(); }).catch(function (e) { ui.toast(e.message, true); });
							} }, o[1]));
						});
					}
					list.appendChild(h('article', { class: 'row-card kt-row' },
						h('div', { class: 'row-main' }, h('b', null, t.payee_name), h('small', null, t.payee_iban + ' · ' + t.purpose),
							h('div', { class: 'row-tags' }, k.tag(st[0], st[1]), ' ', k.tag(TSOURCE[t.source] || t.source, ''), t.note ? h('small', { class: 'muted' }, ' ' + t.note) : null),
							h('small', { class: 'muted' }, (t.sent_at ? 'gesendet ' + ui.when(t.sent_at) : 'angelegt ' + ui.when(t.created_at)) + ' · Referenz ' + t.reference)),
						h('div', { class: 'kt-num' }, money(-t.amount)), btns));
				});
				box.appendChild(list);
			}
			function newForm(r) {
				var src = k.select([['frei', 'Frei'], ['beleg', 'Aus Beleg'], ['erstattung', 'Erstattung an Kunden'], ['affiliate', 'Auszahlung an Affiliate']], 'frei');
				var beleg = k.select([['', '– Beleg wählen –']].concat(r.belege.map(function (b) { return [b.id, b.label + ' · ' + k.eur(b.amount)]; })), '');
				var order = k.input('', { placeholder: 'Bestellnummer', inputmode: 'numeric' });
				var orderBtn = h('button', { class: 'btn', type: 'button', onclick: function () { fill('erstattung', order.value); } }, 'Laden');
				var aff = k.select([['', '– Affiliate wählen –']].concat(r.affiliates.map(function (a) { return [a.id, a.label + ' · auszahlbar ' + k.eur(a.amount) + (a.requested ? ' · angefordert' : '')]; })), '');
				var name = k.input('', { required: '', maxlength: 70 });
				var iban = k.input('', { required: '', autocomplete: 'off', placeholder: 'DE…' });
				var bic = k.input('', { autocomplete: 'off', placeholder: 'leer lassen geht' });
				var amount = k.input('', { required: '', inputmode: 'decimal', placeholder: '0,00' });
				var purpose = k.input('', { required: '', maxlength: 140 });
				var sourceId = 0;
				var pickB = k.field('Beleg', beleg), pickO = k.field('Bestellung', h('div', { class: 'kt-btns' }, order, orderBtn)), pickA = k.field('Affiliate', aff);
				function vis() {
					pickB.hidden = src.value !== 'beleg'; pickO.hidden = src.value !== 'erstattung'; pickA.hidden = src.value !== 'affiliate';
					if (src.value === 'frei') { sourceId = 0; }
				}
				function fill(q, ref) {
					if (!ref) { return; }
					ui.api('bank/ueberweisungen/vorlage?' + k.qs({ quelle: q, ref: ref })).then(function (x) {
						var t = x.template;
						sourceId = t.source_id;
						name.value = t.payee_name; iban.value = t.payee_iban; bic.value = t.payee_bic || '';
						amount.value = String(t.amount).replace('.', ','); purpose.value = t.purpose;
						if (!t.payee_iban) { iban.focus(); }
					}).catch(function (e) { ui.toast(e.message, true); });
				}
				src.addEventListener('change', vis);
				beleg.addEventListener('change', function () { fill('beleg', beleg.value); });
				aff.addEventListener('change', function () { fill('affiliate', aff.value); });
				vis();
				k.formDialog('Neue Überweisung', [
					k.field('Wozu?', src), pickB, pickO, pickA,
					k.field('Empfänger', name, 'Genau wie auf dem Konto des Empfängers. Die Bank prüft den Namen gegen die IBAN.'),
					k.field('IBAN', iban), k.field('BIC', bic),
					k.field('Betrag (€)', amount),
					k.field('Verwendungszweck', purpose, 'Zum Beispiel die Rechnungsnummer des Lieferanten.'),
					h('p', { class: 'muted' }, 'Angelegt wird ein Entwurf. Gesendet wird erst, wenn du auf „Senden“ tippst und in der App freigibst.')
				], 'Anlegen', function () {
					return ui.api('bank/ueberweisungen', { method: 'POST', body: { source: src.value, source_id: sourceId, payee_name: name.value, payee_iban: iban.value, payee_bic: bic.value, amount: amount.value, purpose: purpose.value } });
				}, function (x) {
					ui.api('bank/ueberweisungen').then(function (rr) {
						paintT(rr);
						var t = rr.transfers.filter(function (y) { return y.id === x.id; })[0];
						if (t) { send(t); }
					});
				}, true);
			}
			reload();
		}

		function rulesDialog(d) {
			var rows = h('div', { class: 'kt-lines' });
			var list = (d.rules || []).slice();
			function line(r) {
				r = r || { text: '', field: 'beide', direction: 'alle', note: '' };
				var text = k.input(r.text, { placeholder: 'enthält …' });
				var field = k.select([['beide', 'Name oder Zweck'], ['name', 'Name'], ['zweck', 'Verwendungszweck']], r.field);
				var dir = k.select([['alle', 'Ein- und Ausgang'], ['ein', 'nur Eingang'], ['aus', 'nur Ausgang']], r.direction);
				var note = k.input(r.note, { placeholder: 'erledigt als …' });
				var el = h('div', { class: 'card kt-grid' }, k.field('Wenn', text), k.field('in', field), k.field('bei', dir), k.field('dann ohne Zuordnung mit Notiz', note),
					h('button', { class: 'btn', type: 'button', onclick: function () { el.remove(); } }, 'Entfernen'));
				el._get = function () { return { text: text.value, field: field.value, direction: dir.value, note: note.value }; };
				rows.appendChild(el);
			}
			list.forEach(line);
			if (!list.length) { line(null); }
			var auto = h('input', { type: 'checkbox', checked: !!d.settings.auto_zuordnen });
			var thr = k.select([[100, 'nur ganz sicher (Betrag + Nummer)'], [120, 'sehr streng'], [65, 'auch Betrag + Name']], d.settings.auto_schwelle);
			var apply = h('input', { type: 'checkbox', checked: true });
			k.formDialog('Regeln und automatische Zuordnung', [
				h('label', { class: 'lg-chk' }, auto, ' Eindeutige Treffer automatisch zuordnen'),
				k.field('Wie sicher?', thr, 'Automatisch nur, wenn kein zweiter Vorschlag nahe dran ist. Vorgemerkte Umsätze nie.'),
				h('b', null, 'Regeln'), h('p', { class: 'muted' }, 'Für wiederkehrende Umsätze ohne Gegenstück im ERP, z. B. Finanzamt, Privatentnahme, Umbuchung aufs Tagesgeld, Vivid-Gebühren.'),
				rows,
				h('button', { class: 'btn', type: 'button', onclick: function () { line(null); } }, '+ Regel'),
				h('label', { class: 'lg-chk' }, apply, ' Gleich auf alle offenen Umsätze anwenden')
			], 'Speichern', function () {
				var rules = Array.prototype.map.call(rows.children, function (el) { return el._get(); });
				return ui.api('bank/regeln', { method: 'POST', body: { rules: rules, auto_zuordnen: auto.checked ? 1 : 0, auto_schwelle: thr.value, apply: apply.checked ? 1 : 0 } });
			}, load, true);
		}

		function paint(d) {
			last = d;
			syncBtn.hidden = !d.vivid.connected;
			head.textContent = '';
			var bal = d.balance;
			head.appendChild(h('div', { class: 'grid tiles' },
				k.tile('Kontostand', bal ? k.eur(bal.amount) : '—', bal ? (bal.source === 'vivid' ? 'live von Vivid, ' + k.dmy(bal.date) : (bal.source === 'fints' ? 'per FinTS, ' + k.dmy(bal.date) : 'laut Auszug vom ' + k.dmy(bal.date))) : 'mit Vivid oder dem ersten CAMT-Auszug'),
				k.tile('Offen', d.counts.offen || 0),
				k.tile('Zugeordnet', d.counts.zugeordnet || 0),
				k.tile('Ohne Zuordnung', d.counts.ignoriert || 0)));
			head.appendChild(vividBox(d));
			head.appendChild(fintsBox(d));
			if (d.accounts.length > 1 || (d.accounts.length && d.accounts[0].pending)) {
				head.appendChild(h('div', { class: 'grid tiles kt-gap' }, d.accounts.map(function (a) {
					return k.tile(a.name + (a.provider === 'vivid' ? ' (Vivid)' : (a.provider === 'fints' ? ' (FinTS)' : '')), a.available !== null ? k.eur(a.available) : '—', (a.iban ? a.iban : '') + (a.pending ? ' · eingehend ' + k.eur(a.pending) : ''));
				})));
			}

			var search = k.input(state.q, { type: 'search', placeholder: 'Name, Verwendungszweck oder Betrag …', 'aria-label': 'Suchen' });
			search.addEventListener('input', function () {
				clearTimeout(timer);
				timer = setTimeout(function () { state.q = search.value.trim(); state.page = 1; load(); }, 350);
			});
			var acctSel = d.accounts.length > 1 ? k.select([['', 'Alle Konten']].concat(d.accounts.map(function (a) { return [a.id, a.name]; })), state.konto, { 'aria-label': 'Konto' }) : null;
			if (acctSel) { acctSel.addEventListener('change', function () { state.konto = acctSel.value; state.page = 1; load(); }); }
			head.appendChild(h('div', { class: 'kt-bar' },
				k.pills([['offen', 'Offen'], ['ohne_beleg', 'Ausgaben ohne Beleg' + (d.counts.ohne_beleg ? ' (' + d.counts.ohne_beleg + ')' : '')], ['zugeordnet', 'Zugeordnet'], ['ignoriert', 'Ohne Zuordnung'], ['alle', 'Alle']], state.status, function (s) { state.status = s; state.page = 1; load(); }),
				h('div', { class: 'kt-btns', style: 'flex:1 1 320px;max-width:560px' }, acctSel, search,
					h('button', { class: 'btn', type: 'button', onclick: function () { rulesDialog(d); } }, 'Regeln'))));

			body.textContent = '';
			if (!d.rows.length) {
				body.appendChild(h('div', { class: 'card muted' }, d.total || state.q ? 'Nichts gefunden.' : (state.status === 'offen' ? 'Alles zugeordnet. Neue Umsätze kommen mit dem nächsten Kontoauszug.' : 'Hier ist noch nichts.')));
			}
			var list = ui.splitHost ? ui.splitHost() : null;
			if (list) { d.rows.forEach(function (t) { list.appendChild(rowCard(t)); }); body.appendChild(list.el()); }
			else { list = h('div', { class: 'rows' }); d.rows.forEach(function (t) { list.appendChild(rowCard(t)); }); body.appendChild(list); }

			if (d.pages > 1) {
				body.appendChild(h('div', { class: 'kt-bar' },
					h('button', { class: 'btn', type: 'button', disabled: d.page <= 1 ? true : null, onclick: function () { state.page--; load(); } }, '← Neuere'),
					h('span', { class: 'muted' }, 'Seite ' + d.page + ' von ' + d.pages),
					h('button', { class: 'btn', type: 'button', disabled: d.page >= d.pages ? true : null, onclick: function () { state.page++; load(); } }, 'Ältere →')));
			}

			body.appendChild(h('details', { class: 'card kt-gap' },
				h('summary', null, 'Kontoauszug einlesen – wann und wie'),
				h('p', null, 'Mit Vivid: Umsätze kommen automatisch, aber ohne Name und Verwendungszweck bei Überweisungen. Lies dafür ab und zu den Umsatz-Export aus Vivid ein (CAMT/XML oder CSV mit Kopfzeile, je nachdem, was Vivid anbietet): Gleiche Umsätze werden ergänzt, nicht doppelt angelegt. Andere Banken: im Online-Banking unter Umsätze → Export „CAMT.053“/„XML“ oder CSV mit Kopfzeile. Denselben Zeitraum zweimal einlesen schadet nicht.'),
				d.imports && d.imports.length ? k.table(['Datei', 'Format', 'Zeilen', 'neu', 'Kontostand'], d.imports.map(function (i) {
					return [i.file_name, i.format.toUpperCase(), String(i.rows_total), String(i.rows_new), i.closing_balance !== null ? k.eur(i.closing_balance) + ' (' + k.dmy(i.closing_date) + ')' : '—'];
				}), [2, 3, 4]) : null));
		}

		function load() {
			ui.api('bank?' + k.qs({ status: state.status, q: state.q, page: state.page, konto: state.konto }))
				.then(paint).catch(function (e) { k.fail(body, e); });
		}

		k.loading(body);
		load();
	};
})();

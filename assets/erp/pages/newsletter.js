/*
 * ERP-Platz „Newsletter“ (nativ): Sendungen, Neue Sendung, Empfänger, Auswertung, Einstellungen.
 * Alle Daten kommen über /lw16/v1/erp/newsletter/… (siehe includes/Erp/Pages/Newsletter.php).
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	var DRAFT_KEY = 'lw16-nl-draft';
	var STATUS = { entwurf: 'Entwurf', laeuft: 'Läuft', fertig: 'Fertig' };

	function fmt(n) { return new Intl.NumberFormat('de-DE').format(n); }
	function eur(n) { return new Intl.NumberFormat('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n) + ' €'; }
	function day(s) {
		if (!s) { return '–'; }
		var d = new Date(s.replace(' ', 'T') + 'Z');
		return isNaN(d) ? s : d.toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
	}
	function dayTs(ts) { return ts ? new Date(ts * 1000).toLocaleDateString('de-DE') : '–'; }
	function segName(seg) { return { alle: 'Alle', haendler: 'Händler', endkunden: 'Endkunden' }[seg] || seg; }

	function openDraft(id) {
		try { sessionStorage.setItem(DRAFT_KEY, String(id || 0)); } catch (e) { /* ohne Speicher: neue Sendung */ }
		if (location.hash === '#/seite/newsletter-neu') { UI.reload(); } else { location.hash = '#/seite/newsletter-neu'; }
	}

	function failBox(box, e) {
		box.textContent = '';
		box.appendChild(UI.h('div', { class: 'notice warn' }, e.message));
	}

	/* ---------- Sendungen ---------- */
	UI.pages['newsletter'] = function (item, ui) {
		var h = ui.h;
		ui.pageHead('Sendungen', 'Alle Newsletter mit Status und Fortschritt. Der Versand läuft in Paketen, auch wenn du die Seite schließt.',
			[ui.can('verkauf.newsletter.neu') ? h('button', { class: 'btn primary', type: 'button', onclick: function () { openDraft(0); } }, 'Neue Sendung') : null, ui.classicBtn(item)]);

		var box = h('div');
		ui.view().appendChild(box);

		function paint(d) {
			box.textContent = '';

			if (!d.smtp) {
				box.appendChild(h('div', { class: 'notice warn', style: 'margin-bottom:14px' },
					'Noch kein Mailserver eingetragen. Ohne ihn lässt sich nichts senden. ', h('a', { href: '#/seite/newsletter-einstellungen' }, 'Zu den Einstellungen')));
			}

			var tbl = h('table', { class: 'list' });
			tbl.appendChild(h('thead', null, h('tr', null,
				h('th', null, 'Betreff'), h('th', null, 'Segment'), h('th', null, 'Status'),
				h('th', { class: 'num' }, 'Gesendet'), h('th', { class: 'num' }, 'Fehler'), h('th', null, 'Gestartet'), h('th', null, ''))));
			var tb = h('tbody');
			if (!d.sendungen.length) { tb.appendChild(h('tr', null, h('td', { colspan: '7' }, 'Noch keine Sendung. Lege mit „Neue Sendung“ die erste an.'))); }

			d.sendungen.forEach(function (s) {
				var state = h('td', null, h('span', { class: 'pill' }, STATUS[s.status] || s.status));
				if (s.status === 'laeuft') {
					var pct = s.total ? Math.round((s.sent + s.failed) / s.total * 100) : 0;
					state.appendChild(h('div', { class: 'bar', role: 'progressbar', 'aria-valuenow': pct, 'aria-valuemin': 0, 'aria-valuemax': 100, 'aria-label': 'Fortschritt' }, h('i', { style: 'width:' + pct + '%' })));
					state.appendChild(h('small', { class: 'muted' }, 'noch ' + fmt(s.left) + ' Mails, ' + s.pakete + ' Pakete'));
				}
				tb.appendChild(h('tr', null,
					h('td', null, h('b', null, s.betreff)), h('td', null, segName(s.segment)), state,
					h('td', { class: 'num' }, fmt(s.sent) + (s.total ? ' / ' + fmt(s.total) : '')),
					h('td', { class: 'num' }, fmt(s.failed)),
					h('td', null, s.status === 'entwurf' ? '–' : day(s.started)),
					h('td', null, s.status === 'entwurf' ? h('button', { class: 'btn', type: 'button', onclick: function () { openDraft(s.id); } }, 'Bearbeiten') : '')));
			});
			tbl.appendChild(tb);
			box.appendChild(h('div', { class: 'card' }, h('div', { style: 'overflow-x:auto' }, tbl)));

			if (d.laufend) {
				var go = h('button', { class: 'btn', type: 'button' }, 'Nächstes Paket jetzt senden');
				go.addEventListener('click', function () {
					go.disabled = true;
					ui.api('newsletter/sendungen', { method: 'POST', body: {} }).then(function (r) { ui.toast(r.message, !r.ok); return load(); })
						.catch(function (e) { ui.toast(e.message, true); go.disabled = false; });
				});
				box.appendChild(h('p', { style: 'margin-top:14px' }, go, ' ', h('span', { class: 'muted' }, 'Sonst geht es automatisch alle 5 Minuten weiter (' + d.batch + ' Mails je Paket).')));
			}
		}

		function load() {
			return ui.api('newsletter/sendungen').then(paint).catch(function (e) { failBox(box, e); });
		}
		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		load();
	};

	/* ---------- Neue Sendung ---------- */
	UI.pages['newsletter-neu'] = function (item, ui) {
		var h = ui.h;
		var id = 0;
		try { id = parseInt(sessionStorage.getItem(DRAFT_KEY), 10) || 0; } catch (e) { id = 0; }

		ui.pageHead(id ? 'Sendung bearbeiten' : 'Neue Sendung', 'Text schreiben, Vorschau prüfen, Testmail senden, dann den Versand starten.', null);

		var box = h('div');
		ui.view().appendChild(box);

		function paint(d) {
			var s = d.sendung;
			id = s ? s.id : 0;
			box.textContent = '';

			var seg = h('select', { class: 'field' });
			Object.keys(d.segmente).forEach(function (k) {
				seg.appendChild(h('option', { value: k, selected: s ? s.segment === k : k === 'alle' }, d.segmente[k] + ' (' + fmt(d.zahlen[k]) + ')'));
			});
			var betreff = h('input', { class: 'field', type: 'text', maxlength: '190', value: s ? s.betreff : '', placeholder: 'Betreff' });
			var text = h('textarea', { class: 'field', rows: '16', placeholder: 'Text. Leerzeile = neuer Absatz. Einfaches HTML ist erlaubt.' });
			text.value = s ? s.inhalt : '';
			var testTo = h('input', { class: 'field', type: 'email', value: d.test_to, style: 'max-width:20em' });

			var frame = h('iframe', { class: 'nl-vorschau', title: 'Vorschau der Mail', sandbox: '', style: 'width:100%;height:520px;border:1px solid var(--line);border-radius:8px;background:#fff' });
			var timer = null;
			function preview() {
				ui.api('newsletter/vorschau', { method: 'POST', body: { betreff: betreff.value, inhalt: text.value } })
					.then(function (r) { frame.setAttribute('srcdoc', r.html); }).catch(function () { /* Vorschau ist nur Komfort */ });
			}
			function later() { clearTimeout(timer); timer = setTimeout(preview, 600); }
			text.addEventListener('input', later);
			betreff.addEventListener('input', later);

			function payload(aktion) {
				return { aktion: aktion, id: id, betreff: betreff.value, inhalt: text.value, segment: seg.value, test_to: testTo.value };
			}
			var buttons = [];
			function act(aktion, ask) {
				return function () {
					if (ask && !window.confirm(ask)) { return; }
					buttons.forEach(function (b) { b.disabled = true; });
					ui.api('newsletter/sendung', { method: 'POST', body: payload(aktion) }).then(function (r) {
						ui.toast(r.message, !r.ok);
						if (r.id) { id = r.id; try { sessionStorage.setItem(DRAFT_KEY, String(id)); } catch (e) { /* egal */ } }
						if (r.ok && (aktion === 'start' || aktion === 'loeschen')) { location.hash = '#/seite/newsletter'; return; }
					}).catch(function (e) { ui.toast(e.message, true); }).then(function () { buttons.forEach(function (b) { b.disabled = false; }); });
				};
			}
			function btn(label, cls, fn) { var b = h('button', { class: 'btn' + (cls ? ' ' + cls : ''), type: 'button', onclick: fn }, label); buttons.push(b); return b; }

			var left = h('div', { class: 'card' },
				h('h3', null, 'Text'),
				h('label', null, 'Empfänger', seg),
				h('p', { class: 'muted' }, 'Nur Adressen, die ihre Anmeldung per Link bestätigt haben. Händler bekommen den Newsletter nur, wenn sie sich selbst angemeldet haben.'),
				h('label', null, 'Betreff', betreff),
				h('label', null, 'Text', text),
				h('p', { class: 'muted' }, 'Links auf deine Website bekommen automatisch UTM-Angaben. Abmeldelink und Fußzeile hängt das ERP selbst an.'),
				h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap' }, btn('Entwurf speichern', '', act('speichern'))),
				h('hr'),
				h('label', null, 'Testmail an', testTo),
				h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap;margin-top:8px' }, btn('Testmail senden', '', act('test'))),
				h('hr'),
				h('p', { class: 'muted' }, 'Der Versand läuft in Paketen zu ' + d.batch + ' Mails alle 5 Minuten. Du kannst die Seite danach schließen.'),
				h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap' },
					btn('Speichern und Versand starten', 'primary', act('start', 'Newsletter jetzt an alle Empfänger des Segments senden? Das lässt sich nicht zurücknehmen.')),
					id ? btn('Entwurf löschen', '', act('loeschen', 'Diesen Entwurf wirklich löschen?')) : null));

			var right = h('div', { class: 'card' }, h('h3', null, 'Vorschau'), frame,
				h('p', { class: 'muted' }, 'So sieht die Mail aus. Der Abmeldelink ist in der echten Mail persönlich.'));

			box.appendChild(h('div', { class: 'grid', style: 'grid-template-columns:repeat(auto-fit,minmax(340px,1fr));align-items:start' }, left, right));
			if (!d.smtp) {
				box.insertBefore(h('div', { class: 'notice warn', style: 'margin-bottom:14px' }, 'Noch kein Mailserver eingetragen. Testmail und Versand gehen erst danach. ', h('a', { href: '#/seite/newsletter-einstellungen' }, 'Zu den Einstellungen')), box.firstChild);
			}
			preview();
		}

		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		ui.api('newsletter/sendung?id=' + id).then(paint).catch(function (e) { failBox(box, e); });
	};

	/* ---------- Empfänger ---------- */
	UI.pages['newsletter-empfaenger'] = function (item, ui) {
		var h = ui.h;
		var csv = h('button', { class: 'btn', type: 'button' }, 'Als CSV herunterladen');
		ui.pageHead('Empfänger', 'Alle Abonnenten, die ihre Anmeldung per Link bestätigt haben (Double-Opt-in). Das Datum ist der Nachweis der Einwilligung.', csv);

		var box = h('div');
		ui.view().appendChild(box);
		var data = null;

		function paint() {
			box.textContent = '';
			var z = data.zahlen;
			box.appendChild(h('p', null, 'Abonnenten: ', h('b', null, fmt(z.alle)), ' · Händler: ', h('b', null, fmt(z.haendler)), ' · Endkunden: ', h('b', null, fmt(z.endkunden))));

			var q = h('input', { class: 'field', type: 'search', placeholder: 'Adresse suchen', style: 'max-width:22em;margin-bottom:10px' });
			var tbl = h('table', { class: 'list' });
			tbl.appendChild(h('thead', null, h('tr', null, h('th', null, 'Adresse'), h('th', null, 'Segment'), h('th', null, 'Bestätigt am'), h('th', null, ''))));
			var tb = h('tbody');
			tbl.appendChild(tb);

			function rows() {
				tb.textContent = '';
				var term = q.value.trim().toLowerCase();
				var shown = data.empfaenger.filter(function (r) { return !term || r.email.indexOf(term) !== -1; });
				if (!shown.length) { tb.appendChild(h('tr', null, h('td', { colspan: '4' }, 'Keine Adresse gefunden.'))); }
				shown.forEach(function (r) {
					tb.appendChild(h('tr', null, h('td', null, r.email), h('td', null, segName(r.segment)), h('td', null, dayTs(r.confirmed)),
						h('td', null, h('button', { class: 'btn', type: 'button', onclick: function () {
							if (!window.confirm(r.email + ' abmelden? Die Adresse bekommt danach nichts mehr.')) { return; }
							ui.api('newsletter/empfaenger', { method: 'POST', body: { aktion: 'abmelden', email: r.email } })
								.then(function (res) { ui.toast(res.message, !res.ok); return load(); }).catch(function (e) { ui.toast(e.message, true); });
						} }, 'Abmelden'))));
				});
			}
			q.addEventListener('input', rows);
			rows();
			box.appendChild(h('div', { class: 'card' }, q, h('div', { style: 'overflow-x:auto' }, tbl),
				h('p', { class: 'muted' }, 'Händler sind Adressen, die bei den B2B-Kontakten stehen. Alle anderen zählen als Endkunden. Gespeichert werden nur Adresse und Datum der Bestätigung, keine IP-Adresse.')));
		}

		csv.addEventListener('click', function () {
			if (!data) { return; }
			var lines = ['email;segment;bestaetigt'].concat(data.empfaenger.map(function (r) {
				return [r.email, r.segment, r.confirmed ? new Date(r.confirmed * 1000).toISOString() : ''].join(';');
			}));
			var a = h('a', { href: URL.createObjectURL(new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8' })), download: 'newsletter-empfaenger.csv' });
			document.body.appendChild(a);
			a.click();
			a.remove();
		});

		function load() {
			return ui.api('newsletter/empfaenger').then(function (d) { data = d; paint(); }).catch(function (e) { failBox(box, e); });
		}
		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		load();
	};

	/* ---------- Auswertung ---------- */
	UI.pages['newsletter-auswertung'] = function (item, ui) {
		var h = ui.h;
		ui.pageHead('Auswertung', 'Versand und Umsatz je Sendung. Der Umsatz kommt über die UTM-Kennung, die WooCommerce bei der Bestellung als Herkunft speichert.', null);
		var box = h('div');
		ui.view().appendChild(box);

		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		ui.api('newsletter/auswertung').then(function (d) {
			box.textContent = '';
			var tbl = h('table', { class: 'list' });
			tbl.appendChild(h('thead', null, h('tr', null,
				h('th', null, 'Sendung'), h('th', { class: 'num' }, 'Gesendet'), h('th', { class: 'num' }, 'Fehler'), h('th', { class: 'num' }, 'Abgemeldet seither'),
				h('th', { class: 'num' }, 'Bestellungen'), h('th', { class: 'num' }, 'Umsatz'), h('th', { class: 'num' }, 'Umsatz je 100 Mails'))));
			var tb = h('tbody');
			if (!d.sendungen.length) { tb.appendChild(h('tr', null, h('td', { colspan: '7' }, 'Noch keine Sendung gestartet.'))); }
			var sumN = 0, sumU = 0;
			d.sendungen.forEach(function (s) {
				sumN += s.bestellungen; sumU += s.umsatz;
				tb.appendChild(h('tr', null,
					h('td', null, h('b', null, s.betreff), h('div', { class: 'muted' }, segName(s.segment) + ' · ' + day(s.started)), h('code', null, 'utm_campaign=' + s.campaign)),
					h('td', { class: 'num' }, fmt(s.sent) + (s.total ? ' / ' + fmt(s.total) : '')), h('td', { class: 'num' }, fmt(s.failed)), h('td', { class: 'num' }, fmt(s.abgemeldet)),
					h('td', { class: 'num' }, fmt(s.bestellungen)), h('td', { class: 'num' }, eur(s.umsatz)), h('td', { class: 'num' }, eur(s.je_100))));
			});
			if (d.sendungen.length) {
				tb.appendChild(h('tr', null, h('td', null, h('b', null, 'Summe')), h('td'), h('td'), h('td'), h('td', { class: 'num' }, h('b', null, fmt(sumN))), h('td', { class: 'num' }, h('b', null, eur(sumU))), h('td')));
			}
			tbl.appendChild(tb);
			box.appendChild(h('div', { class: 'card' }, h('div', { style: 'overflow-x:auto' }, tbl),
				h('p', { class: 'muted' }, 'Umsatz = bezahlte Bestellungen (in Bearbeitung, abgeschlossen) nach Erstattungen, bei denen die Kampagne der Sendung als Herkunft steht. Ohne Cookie-Einwilligung erfasst WooCommerce keine Herkunft, deshalb ist der Umsatz eher zu niedrig als zu hoch. „Abgemeldet seither“ zählt Empfänger, die inzwischen nicht mehr auf der Liste stehen. Öffnungen und Klicks werden bewusst nicht verfolgt.')));
		}).catch(function (e) { failBox(box, e); });
	};

	/* ---------- Einstellungen ---------- */
	UI.pages['newsletter-einstellungen'] = function (item, ui) {
		var h = ui.h;
		ui.pageHead('Einstellungen', 'Absender, Rücklaufadresse und Mailserver. Ein Zusatz-Plugin wie WP Mail SMTP ist nicht nötig.', null);
		var box = h('div');
		ui.view().appendChild(box);

		function paint(d) {
			var c = d.config;
			box.textContent = '';
			var f = {};
			function inp(key, type, extra) { f[key] = h('input', Object.assign({ class: 'field', type: type || 'text', value: c[key] === undefined ? '' : String(c[key]) }, extra || {})); return f[key]; }
			function row(label, field, hint) { return h('label', { style: 'display:block;margin-bottom:12px' }, h('span', null, label), field, hint ? h('small', { class: 'muted', style: 'display:block' }, hint) : null); }

			f.smtp_secure = h('select', { class: 'field', style: 'max-width:12em' },
				['tls', 'ssl', 'none'].map(function (k) { return h('option', { value: k, selected: c.smtp_secure === k }, { tls: 'STARTTLS', ssl: 'SSL/TLS', none: 'ohne' }[k]); }));
			f.footer = h('textarea', { class: 'field', rows: '4' });
			f.footer.value = c.footer || '';
			f.global_smtp = h('input', { type: 'checkbox', checked: !!c.global_smtp });

			function body() {
				var o = {};
				['from_name', 'from_email', 'reply_to', 'bounce', 'smtp_host', 'smtp_port', 'smtp_user', 'smtp_pass', 'batch'].forEach(function (k) { o[k] = f[k].value; });
				o.smtp_secure = f.smtp_secure.value;
				o.footer = f.footer.value;
				o.global_smtp = f.global_smtp.checked;
				return o;
			}

			var save = h('button', { class: 'btn primary', type: 'button' }, 'Speichern');
			var test = h('button', { class: 'btn', type: 'button' }, 'Verbindung zum Mailserver testen');
			function send(b, extra, reloadAfter) {
				return function () {
					save.disabled = test.disabled = true;
					ui.api('newsletter/einstellungen', { method: 'POST', body: Object.assign(b(), extra) }).then(function (r) {
						ui.toast(r.message, !r.ok);
						if (r.ok && reloadAfter) { return load(); }
					}).catch(function (e) { ui.toast(e.message, true); }).then(function () { save.disabled = test.disabled = false; });
				};
			}
			save.addEventListener('click', send(body, { aktion: 'speichern' }, true));
			test.addEventListener('click', send(function () { return {}; }, { aktion: 'testen' }, false));

			if (d.wpmailsmtp) {
				box.appendChild(h('div', { class: 'notice warn', style: 'margin-bottom:14px' }, 'WP Mail SMTP ist noch aktiv. Schalte „Auch für alle anderen Mails nutzen“ erst ein, wenn du das Plugin deaktiviert hast, sonst entscheidet WP Mail SMTP über den Versand.'));
			}

			box.appendChild(h('div', { class: 'grid', style: 'grid-template-columns:repeat(auto-fit,minmax(340px,1fr));align-items:start' },
				h('div', { class: 'card' }, h('h3', null, 'Absender'),
					row('Absendername', inp('from_name')),
					row('Absenderadresse', inp('from_email', 'email'), 'Sie sollte zur Domain deines Mailservers gehören, sonst landen Mails eher im Spam.'),
					row('Antwortadresse', inp('reply_to', 'email'), 'Optional. Leer = Antworten gehen an die Absenderadresse.'),
					row('Rücklaufadresse (Return-Path)', inp('bounce', 'email'), 'Dorthin gehen Meldungen über nicht zustellbare Mails, zum Beispiel bounces@lindenweg16.de. Leer = Absenderadresse.'),
					row('Fußzeile', f.footer, 'Name und Anschrift wie im Impressum. Steht unter jeder Mail, mit dem Abmeldelink.')),
				h('div', { class: 'card' }, h('h3', null, 'Mailserver (SMTP)'),
					row('Server', inp('smtp_host'), 'IONOS: smtp.ionos.de, Port 587 mit STARTTLS.'),
					h('div', { style: 'display:flex;gap:12px;flex-wrap:wrap' }, row('Port', inp('smtp_port', 'number', { style: 'max-width:7em' })), row('Verschlüsselung', f.smtp_secure)),
					row('Benutzer', inp('smtp_user', 'text', { autocomplete: 'off' })),
					row('Passwort', inp('smtp_pass', 'password', { autocomplete: 'new-password', value: '', placeholder: d.config.smtp_pass_gesetzt ? 'gespeichert – leer lassen, um es zu behalten' : '' }), 'Wird verschlüsselt gespeichert.'),
					row('Mails je Paket', inp('batch', 'number', { min: '1', max: String(d.max_batch), style: 'max-width:7em' }), 'Alle 5 Minuten. Kleine Pakete schonen das Versandlimit des Hosters; prüfe es bei IONOS, bevor du die Zahl erhöhst.'),
					h('label', { style: 'display:flex;gap:8px;align-items:flex-start' }, f.global_smtp, h('span', null, 'Auch für alle anderen Mails nutzen (Bestellmails, Anmeldebestätigung …). Ersetzt WP Mail SMTP. Teste erst mit einer Testmail, dann deaktiviere das Plugin.')))
			));
			box.appendChild(h('p', { style: 'margin-top:14px;display:flex;gap:8px;flex-wrap:wrap' }, save, test));
		}

		function load() {
			return ui.api('newsletter/einstellungen').then(paint).catch(function (e) { failBox(box, e); });
		}
		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		load();
	};
})();

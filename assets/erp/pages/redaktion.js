/*
 * ERP-Seite „Redaktionsplan“: Beiträge für Instagram planen und freigeben.
 * Schnittstelle: includes/Erp/Pages/Redaktion.php. Kein innerHTML mit Daten.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};

	var STATUS = {
		entwurf: 'Wartet auf Freigabe',
		freigegeben: 'Freigegeben',
		laeuft: 'Wird hochgeladen',
		sendet: 'Wird veröffentlicht',
		veroeffentlicht: 'Veröffentlicht',
		fehler: 'Fehler'
	};
	var ZAHLEN = { views: 'Aufrufe', reach: 'Erreicht', likes: 'Likes', comments: 'Kommentare', shares: 'Geteilt', saved: 'Gespeichert' };

	function wann(s) {
		if (!s) { return 'ohne Termin'; }
		var d = s.slice(0, 10).split('-');
		return d[2] + '.' + d[1] + '.' + d[0] + ', ' + s.slice(11, 16) + ' Uhr';
	}

	UI.pages['redaktion'] = function (item, ui) {
		var h = ui.h;
		var k = UI.kit(ui);
		var body = h('div');
		var data = null;

		ui.pageHead('Redaktionsplan', 'Beiträge für Instagram. Veröffentlicht wird nur, was du freigegeben hast.',
			h('button', { class: 'btn primary', type: 'button', onclick: function () { dialog(null); } }, 'Neuer Beitrag'));
		ui.view().appendChild(body);

		function load() {
			ui.api('redaktion').then(function (d) { data = d; paint(); }).catch(function (e) { k.fail(body, e); });
		}

		function send(path, payload) {
			return ui.api(path, { method: 'POST', body: payload || {} }).then(function (r) { ui.toast(r.message); load(); })
				.catch(function (e) { ui.toast(e.message, true); });
		}

		// Dateien gehen als Formular, nicht als JSON.
		function upload(file) {
			var form = new FormData();
			form.append('datei', file);
			return fetch(ui.config.rest + 'redaktion/medien', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': ui.config.nonce }, body: form })
				.then(function (res) {
					return res.json().catch(function () { return null; }).then(function (json) {
						if (!res.ok || !json) { throw new Error((json && json.message) || 'Die Datei „' + file.name + '“ kam nicht an. Ist sie zu groß?'); }
						return json.id;
					});
				});
		}

		function dialog(b) {
			var arten = Object.keys(data.arten).map(function (a) { return [a, data.arten[a]]; });
			var titel = k.input(b ? b.titel : '', { required: 'required', maxlength: 190 });
			var art = k.select(arten, b ? b.art : 'reel');
			var termin = k.input(b ? b.termin : '', { type: 'datetime-local' });
			var text = k.area(b ? b.text : '', { maxlength: 2200, rows: 6 });
			var file = h('input', { type: 'file', accept: 'image/jpeg,video/mp4,video/quicktime', multiple: 'multiple' });
			var has = b && b.medien.length ? 'Jetzt: ' + b.medien.map(function (m) { return m.name; }).join(', ') + '. Neue Auswahl ersetzt sie.' : 'JPEG, MP4 oder MOV. Höchstens ' + data.max_upload + ' je Datei.';
			var btn = h('button', { class: 'btn primary', type: 'submit' }, 'Speichern');
			var form = h('form', null,
				k.field('Titel (nur für dich)', titel),
				h('div', { class: 'kt-grid kt-gap' }, k.field('Art', art), k.field('Termin', termin)),
				k.field('Datei', file, has),
				k.field('Bildunterschrift', text, 'Höchstens 5 Hashtags.'),
				h('div', { class: 'kt-actions' }, btn));
			var d = ui.dlg(b ? 'Beitrag ändern' : 'Neuer Beitrag', form);
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				btn.disabled = true;
				btn.textContent = 'Lädt …';
				var ids = [];
				var chain = Array.prototype.slice.call(file.files).reduce(function (p, f) {
					return p.then(function () { return upload(f); }).then(function (id) { ids.push(id); });
				}, Promise.resolve());
				chain.then(function () {
					var payload = { titel: titel.value, art: art.value, termin: termin.value, text: text.value };
					if (ids.length) { payload.medien = ids; }
					return ui.api(b ? 'redaktion/' + b.id : 'redaktion', { method: 'POST', body: payload });
				}).then(function (r) { ui.toast(r.message); d.close(); load(); })
					.catch(function (err) { ui.toast(err.message, true); btn.disabled = false; btn.textContent = 'Speichern'; });
			});
		}

		function connectCard() {
			var v = data.verbindung;
			if (v.verbunden) {
				return h('div', { class: v.fehler ? 'notice warn' : 'card' },
					h('p', null, 'Instagram: ' + (v.name ? '@' + v.name : 'verbunden') + (v.fehler ? '. ' + v.fehler : '')),
					h('button', { class: 'btn', type: 'button', onclick: function () { if (window.confirm('Instagram trennen?')) { send('redaktion/verbindung', { trennen: 1 }); } } }, 'Trennen'));
			}
			var token = k.input('', { type: 'password', autocomplete: 'off' });
			return h('div', { class: 'card' },
				h('h3', null, 'Instagram verbinden'),
				h('p', { class: 'muted' }, 'Den Zugangsschlüssel erzeugst du in deiner Meta-App unter „Instagram“, „API setup with Instagram business login“, „Generate token“.'),
				k.field('Zugangsschlüssel', token),
				h('button', { class: 'btn primary', type: 'button', onclick: function () { send('redaktion/verbindung', { token: token.value }); } }, 'Verbinden'));
		}

		function row(b) {
			var main = h('div', { class: 'row-main' },
				h('b', null, b.titel),
				h('small', { class: 'muted' }, (data.arten[b.art] || b.art) + ' · ' + wann(b.veroeffentlicht || b.termin) + ' · ' + (b.medien.length ? b.medien.length + (b.medien.length === 1 ? ' Datei' : ' Dateien') : 'Datei fehlt')),
				b.text ? h('small', null, b.text) : null,
				h('div', { class: 'row-tags' }, h('span', { class: 'tag' + (b.status === 'entwurf' || b.status === 'fehler' ? ' now' : '') }, STATUS[b.status] || b.status)),
				b.fehler ? h('small', null, b.fehler) : null,
				b.zahlen ? h('small', { class: 'muted' }, Object.keys(ZAHLEN).filter(function (n) { return b.zahlen[n] !== undefined; }).map(function (n) { return ZAHLEN[n] + ' ' + ui.num(b.zahlen[n]); }).join(' · ')) : null);
			var btns = h('div', { class: 'kt-btns' });
			function add(label, fn, primary) { btns.appendChild(h('button', { class: 'btn' + (primary ? ' primary' : ''), type: 'button', onclick: fn }, label)); }
			b.medien.slice(0, 1).forEach(function (m) { btns.appendChild(h('a', { class: 'btn', href: m.url, target: '_blank', rel: 'noopener' }, 'Ansehen')); });
			if (b.status === 'entwurf' || b.status === 'fehler') { add('Freigeben', function () { send('redaktion/' + b.id + '/freigeben'); }, true); }
			if (b.status === 'freigegeben') { add('Zurücknehmen', function () { send('redaktion/' + b.id + '/zurueck'); }); }
			if (b.status === 'entwurf' || b.status === 'fehler' || b.status === 'freigegeben') { add('Ändern', function () { dialog(b); }); }
			if (b.status !== 'laeuft' && b.status !== 'sendet') { add('Löschen', function () { if (window.confirm('„' + b.titel + '“ aus dem Plan löschen?')) { send('redaktion/' + b.id + '/loeschen'); } }); }
			return h('article', { class: 'row-card' }, main, btns);
		}

		function paint() {
			while (body.firstChild) { body.removeChild(body.firstChild); }
			body.appendChild(connectCard());
			var rows = h('div', { class: 'rows' });
			data.beitraege.forEach(function (b) { rows.appendChild(row(b)); });
			body.appendChild(data.beitraege.length ? rows : h('div', { class: 'card' }, 'Noch keine Beiträge.'));
		}

		load();
	};
})();

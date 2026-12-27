/*
 * ERP-Seite „Chat“: Posteingang des Kunden-Chats.
 * Daten über /lw16/v1/erp/chat (siehe includes/Erp/Pages/Chat.php).
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};
	var timer = null;

	function when(s) {
		var d = new Date(String(s || '').replace(' ', 'T'));
		return isNaN(d) ? (s || '') : d.toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
	}

	UI.pages['chat'] = function (item, ui) {
		var h = ui.h, status = 'offen', current = 0, sig = '', listSig = '', settings = null, draft = '';
		clearTimeout(timer);
		ui.pageHead('Chat', 'Nachrichten aus dem Chat der Website.', null);
		var box = h('div'), tabs = h('div'), list = h('div'), thread = h('div'), config = h('div');
		[tabs, list, thread, config].forEach(function (n) { box.appendChild(n); });
		ui.view().appendChild(box);

		function error(e) { ui.toast(e.message || 'Laden fehlgeschlagen.', true); }
		function button(label, fn) {
			var b = h('button', { class: 'btn', type: 'button' }, label);
			b.addEventListener('click', fn);
			return b;
		}
		function act(body) {
			return ui.api('chat', { method: 'POST', body: body }).then(function (r) {
				ui.toast(r.message, !r.ok);
				sig = ''; listSig = '';
				return refresh().then(function () { return r; });
			}).catch(error);
		}

		function paintTabs() {
			tabs.textContent = '';
			['offen', 'erledigt'].forEach(function (s) {
				var b = button(s === 'offen' ? 'Offen' : 'Erledigt', function () { status = s; current = 0; thread.textContent = ''; listSig = ''; paintTabs(); refresh(); });
				if (s === status) { b.classList.add('primary'); }
				tabs.appendChild(b);
				tabs.appendChild(document.createTextNode(' '));
			});
		}

		function paintList(d) {
			var next = JSON.stringify(d.chats) + current;
			if (next === listSig) { return; }
			listSig = next;
			list.textContent = '';
			var rows = d.chats.map(function (c) {
				var neu = Number(c.neu) && Number(c.id) !== current;
				return h('tr', null,
					h('td', null, when(c.geaendert_am)),
					h('td', null, h('strong', null, c.name || c.email || 'Besucher #' + c.id), neu ? h('div', null, c.neu + ' neu') : ''),
					h('td', null, (c.von === 'team' ? 'Du: ' : (c.von === 'bot' ? 'Bot: ' : '')) + String(c.text || '').slice(0, 90)),
					h('td', null, button('Öffnen', function () { current = Number(c.id); sig = ''; listSig = ''; draft = ''; refresh(); })));
			});
			list.appendChild(h('div', { class: 'card' }, rows.length
				? h('table', { class: 'table' }, h('tbody', null, rows))
				: (status === 'offen' ? 'Keine offenen Chats.' : 'Noch keine erledigten Chats.')));
		}

		function paintThread(d) {
			var next = JSON.stringify([d.nachrichten, d.chat.status, d.chat.kunde_gelesen]);
			if (next === sig) { return; }
			sig = next;
			var old = thread.querySelector('textarea');
			var focused = old && document.activeElement === old;
			if (old) { draft = old.value; }
			thread.textContent = '';
			var c = d.chat;
			var msgs = d.nachrichten.map(function (m) {
				var wer = m.von === 'team' ? 'Du' : (m.von === 'notiz' ? 'Interne Notiz' : (m.von === 'bot' ? 'Chatbot' : (c.name || 'Besucher')));
				var gelesen = m.von === 'team' && Number(c.kunde_gelesen) >= Number(m.id) ? ' · gelesen' : '';
				return h('div', { style: 'margin:0 0 10px' },
					h('div', { class: 'muted' }, wer + ' · ' + when(m.erstellt_am) + gelesen),
					h('div', { style: 'white-space:pre-wrap;overflow-wrap:anywhere' + (m.von === 'notiz' ? ';font-style:italic' : '') }, m.text));
			});
			var text = h('textarea', { rows: '3', maxlength: '2000', style: 'width:100%', 'aria-label': 'Antwort' });
			text.value = draft;
			function post(aktion) {
				if (!text.value.trim()) { return; }
				var value = text.value;
				text.value = ''; draft = '';
				act({ aktion: aktion, id: c.id, text: value }).then(function (r) { if (!r || !r.ok) { draft = value; var t = thread.querySelector('textarea'); if (t) { t.value = value; } } });
			}
			var select = h('select', { 'aria-label': 'Textbaustein' }, h('option', { value: '' }, 'Textbaustein einfügen …'),
				(settings.bausteine || []).map(function (b, i) { return h('option', { value: String(i) }, b.slice(0, 60)); }));
			select.addEventListener('change', function () {
				if (select.value !== '') { text.value += (text.value ? '\n' : '') + settings.bausteine[Number(select.value)]; select.value = ''; text.focus(); }
			});
			var orders = d.bestellungen.length
				? h('div', { class: 'muted' }, 'Bestellungen zu dieser Adresse (Angabe nicht geprüft): ' + d.bestellungen.map(function (o) { return '#' + o.nummer + ' vom ' + o.datum + ', ' + o.status + ', ' + o.summe.toFixed(2).replace('.', ',') + ' €'; }).join(' · '))
				: '';
			thread.appendChild(h('div', { class: 'card' },
				h('h3', null, c.name || 'Besucher #' + c.id),
				h('div', { class: 'muted' }, [c.email || 'keine E-Mail: Antwort nur im Chat sichtbar', c.seite].filter(Boolean).join(' · ')),
				orders,
				h('div', { style: 'max-height:50vh;overflow:auto;margin:12px 0' }, msgs),
				settings.bausteine.length ? select : '',
				text,
				h('div', null,
					button('Senden', function () { post('antwort'); }), ' ',
					button('Als Notiz speichern', function () { post('notiz'); }), ' ',
					button(c.status === 'offen' ? 'Erledigt' : 'Wieder öffnen', function () { act({ aktion: 'status', id: c.id, status: c.status === 'offen' ? 'erledigt' : 'offen' }); }), ' ',
					button('Löschen', function () {
						if (window.confirm('Diesen Chat endgültig löschen?')) { current = 0; thread.textContent = ''; act({ aktion: 'loeschen', id: c.id }); }
					}))));
			if (focused) { text.focus(); }
		}

		function paintConfig(d) {
			if (config.firstChild) { return; }
			var s = d.einstellungen;
			var aktiv = h('input', { type: 'checkbox' }); aktiv.checked = !!s.aktiv;
			var begruessung = h('input', { type: 'text', style: 'width:100%' }); begruessung.value = s.begruessung;
			var abwesend = h('input', { type: 'text', style: 'width:100%' }); abwesend.value = s.abwesend;
			var von = h('input', { type: 'time' }); von.value = s.von;
			var bis = h('input', { type: 'time' }); bis.value = s.bis;
			var days = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'].map(function (label, i) {
				var c = h('input', { type: 'checkbox' }); c.checked = s.tage.indexOf(i + 1) !== -1;
				return { n: i + 1, input: c, node: h('label', { style: 'margin-right:10px' }, c, ' ' + label) };
			});
			var blocks = h('textarea', { rows: '4', style: 'width:100%' }); blocks.value = s.bausteine.join('\n');
			var bot = h('input', { type: 'checkbox' }); bot.checked = !!s.bot;
			var themen = h('textarea', { rows: '6', style: 'width:100%' });
			themen.value = s.themen.map(function (t) { return [t.titel, t.stichworte, t.antwort].join(' | '); }).join('\n');
			config.appendChild(h('details', { class: 'card' }, h('summary', null, 'Einstellungen' + (s.aktiv ? '' : ' (Chat ist ausgeschaltet)')),
				h('p', null, h('label', null, aktiv, ' Chat auf der Website anzeigen')),
				h('p', null, 'Begrüßung', begruessung),
				h('p', null, 'Text außerhalb der Zeiten', abwesend),
				h('p', null, days.map(function (x) { return x.node; })),
				h('p', null, 'Von ', von, ' bis ', bis),
				h('p', null, 'Textbausteine, einer je Zeile', blocks),
				h('p', null, h('label', null, bot, ' Chatbot mit festen Antworten (Themen unten und Bestellstatus)')),
				h('p', null, 'Themen, eins je Zeile: Titel | Stichworte, mit Komma | Antwort', themen),
				button('Speichern', function () {
					act({ aktion: 'einstellungen', einstellungen: {
						aktiv: aktiv.checked, begruessung: begruessung.value, abwesend: abwesend.value, von: von.value, bis: bis.value,
						tage: days.filter(function (x) { return x.input.checked; }).map(function (x) { return x.n; }),
						bausteine: blocks.value.split('\n'), bot: bot.checked,
						themen: themen.value.split('\n').map(function (l) { var p = l.split('|'); return { titel: p[0], stichworte: p[1] || '', antwort: p.slice(2).join('|') }; })
					} }).then(function () { config.textContent = ''; return refresh(); });
				})));
		}

		function refresh() {
			return ui.api('chat?status=' + status).then(function (d) {
				settings = d.einstellungen;
				paintList(d);
				paintConfig(d);
				if (!current) { return null; }
				var id = current;
				return ui.api('chat/' + id).then(function (t) { if (id === current) { paintThread(t); } });
			}).catch(error);
		}

		function loop() {
			timer = setTimeout(function () {
				if (!box.isConnected) { return; }
				(document.hidden ? Promise.resolve() : refresh()).then(loop);
			}, 6000);
		}

		paintTabs();
		refresh().then(loop);
	};
})();

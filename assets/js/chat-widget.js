/* Kunden-Chat auf der Website. Spricht mit /lw16/v1/chat/ (Modules/Chat/ChatModule.php). */
(function () {
	'use strict';
	var C = window.LW16Chat;
	if (!C || !window.fetch) { return; }

	var KEY = 'lw16_chat_token', token = '', last = 0, unread = 0, open = false, timer = null, busy = false, info = null;
	try { token = localStorage.getItem(KEY) || ''; } catch (e) {}

	function el(tag, attrs, children) {
		var n = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
		[].concat(children || []).forEach(function (c) { n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
		return n;
	}
	function call(path, body) {
		var url = C.url + path;
		var headers = {};
		if (token) { headers['X-LW16-Chat'] = token; }
		if (body) { headers['Content-Type'] = 'application/json'; }
		return fetch(url, { method: body ? 'POST' : 'GET', headers: headers, body: body ? JSON.stringify(body) : undefined, cache: 'no-store', credentials: 'omit' })
			.then(function (r) {
				return r.json().then(function (j) {
					if (!r.ok) { var e = new Error(j.message || 'Fehler'); e.status = r.status; throw e; }
					return j;
				});
			});
	}

	var badge = el('span', { class: 'lw16-chat__zahl', hidden: '' });
	var bubble = el('button', { type: 'button', class: 'lw16-chat__knopf', 'aria-expanded': 'false', 'aria-label': 'Chat öffnen' }, ['Chat', badge]);
	var close = el('button', { type: 'button', class: 'lw16-chat__zu', 'aria-label': 'Chat schließen' }, '×');
	var intro = el('p', { class: 'lw16-chat__info' });
	var log = el('div', { class: 'lw16-chat__verlauf', 'aria-live': 'polite' });
	var topics = el('div', { class: 'lw16-chat__themen', hidden: '' });
	var error = el('p', { class: 'lw16-chat__fehler', role: 'alert', hidden: '' });
	var name = el('input', { type: 'text', placeholder: 'Name', maxlength: '100', autocomplete: 'name', 'aria-label': 'Name' });
	var mail = el('input', { type: 'email', placeholder: 'E-Mail', maxlength: '190', autocomplete: 'email', 'aria-label': 'E-Mail' });
	var trap = el('input', { type: 'text', class: 'lw16-chat__falle', tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true' });
	var consent = el('input', { type: 'checkbox' });
	var privacy = C.datenschutz ? el('a', { href: C.datenschutz, target: '_blank', rel: 'noopener' }, 'Datenschutz') : document.createTextNode('');
	var start = el('div', { class: 'lw16-chat__start' }, [name, mail, trap,
		el('label', {}, [consent, ' Meine Angaben dürfen zur Beantwortung gespeichert werden. ', privacy])]);
	var input = el('textarea', { rows: '2', maxlength: '2000', placeholder: 'Deine Nachricht', 'aria-label': 'Deine Nachricht' });
	var send = el('button', { type: 'submit' }, 'Senden');
	var form = el('form', { novalidate: '' }, [topics, start, error, input, send]);
	var panel = el('div', { class: 'lw16-chat__fenster', role: 'dialog', 'aria-label': 'Chat', hidden: '' },
		[el('div', { class: 'lw16-chat__kopf' }, [el('strong', {}, 'Chat'), close]), intro, log, form]);
	document.body.appendChild(el('div', { class: 'lw16-chat' }, [panel, bubble]));

	function fail(msg) { error.textContent = msg || ''; error.hidden = !msg; }
	function count() { badge.textContent = String(unread); badge.hidden = !unread; }
	function reset() {
		token = ''; last = 0; unread = 0; count(); log.textContent = ''; start.hidden = false;
		try { localStorage.removeItem(KEY); } catch (e) {}
	}
	function hint() {
		if (!info) { return; }
		intro.textContent = info.online ? info.begruessung : info.abwesend;
		topics.textContent = '';
		(info.themen || []).forEach(function (t) {
			var b = el('button', { type: 'button' }, t);
			// Füllt das Feld und sendet; vor dem Start gelten die Pflichtangaben wie sonst.
			b.addEventListener('click', function () { input.value = t; form.requestSubmit(); });
			topics.appendChild(b);
		});
		topics.hidden = !topics.firstChild;
	}

	function load() {
		if (!token || busy) { return Promise.resolve(); }
		busy = true;
		var read = open && !document.hidden;
		var from = last;
		return call('verlauf?nach=' + from + (read ? '&gelesen=1' : '')).then(function (d) {
			// Fenster inzwischen neu geöffnet: verwerfen, der nächste Abruf holt alles.
			if (from !== last || (open && !read)) { return; }
			var fresh = 0;
			d.nachrichten.forEach(function (m) {
				var id = Number(m.id);
				log.appendChild(el('div', { class: 'lw16-chat__msg lw16-chat__msg--' + (m.von === 'kunde' ? 'kunde' : 'team') }, m.text));
				if (m.von !== 'kunde' && id > d.gelesen) { fresh++; }
				last = id;
			});
			// Geschlossen: nur zählen und beim Öffnen erneut laden, damit „gelesen“ ankommt.
			if (!read) { unread += fresh; count(); }
			if (d.nachrichten.length) { log.scrollTop = log.scrollHeight; }
		}).catch(function (e) {
			if (e.status === 404) { reset(); }
		}).then(function () { busy = false; });
	}
	function schedule() {
		clearTimeout(timer);
		if (!token) { return; }
		timer = setTimeout(function () {
			(document.hidden ? Promise.resolve() : load()).then(schedule);
		}, open ? 5000 : 30000);
	}

	function toggle(show) {
		open = show;
		panel.hidden = !show;
		bubble.setAttribute('aria-expanded', show ? 'true' : 'false');
		if (show) {
			unread = 0; count(); fail('');
			last = 0; log.textContent = '';
			start.hidden = !!token;
			call('status').then(function (d) { info = d; hint(); }).catch(function () {});
			load().then(schedule);
			input.focus();
		} else {
			schedule();
		}
	}
	bubble.addEventListener('click', function () { toggle(!open); });
	close.addEventListener('click', function () { toggle(false); bubble.focus(); });
	panel.addEventListener('keydown', function (e) { if (e.key === 'Escape') { toggle(false); bubble.focus(); } });
	input.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); form.requestSubmit(); }
	});
	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var text = input.value.trim();
		if (!text || send.disabled) { return; }
		send.disabled = true; fail('');
		var req = token
			? call('nachricht', { text: text })
			: call('start', { text: text, name: name.value, email: mail.value.trim(), einwilligung: consent.checked, website: trap.value, seite: location.href.split(/[?#]/)[0] })
				.then(function (d) {
					token = d.token; start.hidden = true;
					try { localStorage.setItem(KEY, token); } catch (err) {}
				});
		req.then(function () { input.value = ''; return load(); }).then(schedule)
			.catch(function (err) { if (err.status === 404) { reset(); } fail(err.message); })
			.then(function () { send.disabled = false; });
	});

	load().then(schedule);
})();

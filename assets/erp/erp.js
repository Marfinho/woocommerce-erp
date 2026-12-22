/*
 * ERP-Oberfläche (/erp): kleine Einzelseiten-Anwendung ohne Build-Schritt.
 *
 * Navigation, Kennzahlen und Rechte kommen über die REST-Schnittstelle
 * (lw16/v1/erp/*); der Seitenwechsel läuft ohne Neuladen über die
 * Adresse nach dem # (z. B. #/seite/lager). Bestehende wp-admin-Seiten
 * erscheinen eingebettet, bis es native Fassungen gibt.
 *
 * Alle Texte aus dem Server gelangen über textContent in die Seite,
 * nie über innerHTML.
 */
(function () {
	'use strict';

	var C = window.LW16ERP || {};
	var root = document.getElementById('app');

	var S = {
		boot: null,
		dash: null,
		rights: null,
		sel: 0,
		draft: null,
		filter: 'all',
		q: '',
		open: {},
		lastHash: '#/start'
	};

	var el = {}; // Gerüst-Elemente

	/*
	 * Eigene Dateien für Seiten (assets/erp/pages/*.js): Sie melden sich mit
	 * LW16ERP_UI.pages[<Seitenkennung>] = function (item, ui) { … } für eine
	 * Seite der Navigation bzw. mit LW16ERP_UI.routes[<Name>] für eine eigene
	 * Adresse #/<Name>/<id>/<unter>. Die Hilfen (h, api, …) hängen unten an.
	 */
	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.pages = UI.pages || {};
	UI.routes = UI.routes || {};
	UI.productTabs = UI.productTabs || {};
	var timers = [];
	var camera = null;

	/* ---------- Hintergrundabfragen ---------- */

	// Jede Abfrage im Hintergrund ist auf dem Webspace eine eigene Anfrage, die
	// einen der knappen PHP-Prozesse belegt. Deshalb (seit 0.111.0) für alle
	// wiederkehrenden Abfragen: mindestens 60 Sekunden Abstand – nur Seiten, an
	// denen live gearbeitet wird (Kommissionierung, Packplatz), dürfen bis auf
	// 20 Sekunden herunter –, und solange der Tab verborgen ist, läuft gar nichts.
	// Wird der Tab wieder sichtbar und ist eine Abfrage überfällig, kommt sie sofort.
	var POLL_MIN = 60000;
	var POLL_MIN_LIVE = 20000;

	function poll(fn, ms, live) {
		var every = Math.max(ms || 0, live ? POLL_MIN_LIVE : POLL_MIN);
		var last = Date.now();
		var t = null;
		var stopped = false;

		function arm(delay) { clearTimeout(t); t = setTimeout(run, Math.max(0, delay)); }
		function run() {
			t = null;
			if (stopped || document.hidden) { return; }
			last = Date.now();
			try { fn(); } catch (e) { /* nächster Durchlauf versucht es wieder */ }
			arm(every);
		}
		function vis() {
			if (stopped) { return; }
			if (document.hidden) { clearTimeout(t); t = null; return; }
			if (!t) { arm(every - (Date.now() - last)); }
		}

		document.addEventListener('visibilitychange', vis);
		arm(every);
		return { every: every, stop: function () { stopped = true; clearTimeout(t); document.removeEventListener('visibilitychange', vis); } };
	}

	// Reine Anzeige im Browser (Uhr, Zähler) – keine Anfrage an den Server, daher
	// ohne Mindestabstand; im verborgenen Tab wird nicht gezeichnet.
	function tickEvery(fn, ms) {
		return setInterval(function () { if (!document.hidden) { fn(); } }, ms);
	}

	/* ---------- Hilfen ---------- */

	function add(parent, child) {
		if (child === null || child === undefined || child === false) { return; }
		if (Array.isArray(child)) { child.forEach(function (c) { add(parent, c); }); return; }
		parent.appendChild(child.nodeType ? child : document.createTextNode(String(child)));
	}

	function h(tag, attrs) {
		var node = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				var v = attrs[k];
				if (v === null || v === undefined || v === false) { return; }
				if (k === 'class') { node.className = v; }
				else if (k.slice(0, 2) === 'on') { node.addEventListener(k.slice(2), v); }
				else if (k === 'checked' || k === 'disabled' || k === 'value' || k === 'hidden') { node[k] = v; }
				else { node.setAttribute(k, v === true ? '' : v); }
			});
		}
		for (var i = 2; i < arguments.length; i++) { add(node, arguments[i]); }
		return node;
	}

	var ICONS = {
		x: '<path d="M6 6l12 12M18 6L6 18"/>',
		send: '<path d="M22 2L11 13"/><path d="M22 2l-7 20-4-9-9-4z"/>',
		bell: '<path d="M6 17V11a6 6 0 0 1 12 0v6l1.5 2h-15z"/><path d="M10 21h4"/>',
		camera: '<path d="M4 8h3l2-3h6l2 3h3a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z"/><circle cx="12" cy="13" r="3.5"/>',
		upload: '<path d="M12 16V4M7 9l5-5 5 5M4 20h16"/>',
		home: '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/>',
		cart: '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.7 12.4a2 2 0 0 0 2 1.6h7.7a2 2 0 0 0 2-1.5L21 8H6"/>',
		hammer: '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
		box: '<path d="M21 16V8a2 2 0 0 0-1-1.7l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.7l7 4a2 2 0 0 0 2 0l7-4a2 2 0 0 0 1-1.7z"/><path d="M3.3 7L12 12l8.7-5M12 22V12"/>',
		euro: '<path d="M18 7a7 7 0 1 0 0 10"/><path d="M4 10h9M4 14h9"/>',
		cog: '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
		search: '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>',
		menu: '<path d="M3 6h18M3 12h18M3 18h18"/>',
		sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
		moon: '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
		ext: '<path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>',
		lock: '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
		check: '<path d="M5 12l5 5L20 7"/>',
		chev: '<path d="M9 6l6 6-6 6"/>',
		users: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6.5 6.5 0 0 1 3.5 6"/>',
		refresh: '<path d="M20 11a8 8 0 0 0-14.5-4M4 4v4h4M4 13a8 8 0 0 0 14.5 4M20 20v-4h-4"/>',
		logout: '<path d="M9 4H5a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h4M16 8l4 4-4 4M20 12H9"/>',
		flow: '<circle cx="5" cy="6" r="2"/><circle cx="19" cy="12" r="2"/><circle cx="5" cy="18" r="2"/><path d="M7 6h6a4 4 0 0 1 4 4M7 18h6a4 4 0 0 0 4-4"/>',
		book: '<path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2z"/><path d="M4 21V5M9 7h6"/>',
		mail: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
		dots: '<circle cx="5" cy="12" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="19" cy="12" r="1.4"/>',
		clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		download: '<path d="M12 3v12M7 11l5 5 5-5M4 20h16"/>',
		shop: '<path d="M4 9l1.5-5h13L20 9"/><path d="M4 9a2.7 2.7 0 0 0 5.3 0 2.7 2.7 0 0 0 5.4 0A2.7 2.7 0 0 0 20 9v11H4z"/>'
	};

	function ico(name, cls) {
		var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('class', 'ico' + (cls ? ' ' + cls : ''));
		svg.setAttribute('aria-hidden', 'true');
		svg.innerHTML = ICONS[name] || ''; // feste Zeichenketten aus ICONS
		return svg;
	}

	function store(key, value) {
		try {
			if (value === undefined) { return window.localStorage.getItem(key); }
			window.localStorage.setItem(key, value);
		} catch (e) { return null; }
		return null;
	}

	/* ---------- Schnittstelle, Zwischenspeicher, Warteschlange ---------- */

	var QUEUE_KEY = 'lw16erp-queue';
	var queueBusy = false;
	var stale = false;

	function readJson(key, fallback) {
		try { var raw = window.localStorage.getItem(key); return raw ? JSON.parse(raw) : fallback; } catch (e) { return fallback; }
	}

	function writeJson(key, value) {
		try { window.localStorage.setItem(key, JSON.stringify(value)); } catch (e) { /* voll oder gesperrt */ }
	}

	function cacheKey(root, path) { return 'lw16erp-c:' + (root ? 'api:' : 'erp:') + path; }
	function cacheSet(root, path, data) { writeJson(cacheKey(root, path), { at: Date.now(), data: data }); }
	function cacheGet(root, path) { return readJson(cacheKey(root, path), null); }

	function queue() { return readJson(QUEUE_KEY, []); }

	function uid() {
		return (window.crypto && window.crypto.randomUUID) ? window.crypto.randomUUID() : 'r' + Date.now().toString(36) + Math.random().toString(36).slice(2);
	}

	// Eine Beschreibung statt einer Nummer, falls der Server keine mitgibt.
	function httpText(status) {
		if (status === 401) { return 'Du bist nicht mehr angemeldet – bitte neu anmelden.'; }
		if (status === 403) { return 'Dafür fehlt dir die Berechtigung.'; }
		if (status === 404) { return 'Das gibt es nicht (mehr) – bitte die Seite neu laden.'; }
		if (status === 409) { return 'Das geht gerade nicht, weil sich der Stand inzwischen geändert hat.'; }
		if (status === 413) { return 'Die Datei ist zu groß.'; }
		if (status === 422) { return 'Die Eingaben sind unvollständig oder passen nicht zusammen.'; }
		if (status >= 500) { return 'Auf dem Server ist etwas schiefgegangen. Bitte gleich noch einmal versuchen.'; }
		return 'Das hat nicht geklappt.';
	}

	// Das Token der Seite gilt nur 12 bis 24 Stunden, auch bei gültiger
	// Anmeldung. Wird es abgelehnt, holt die Seite ein neues und versucht es
	// einmal erneut – sonst bliebe ein dauernd offener Bildschirm hängen.
	function request(path, opts) {
		return send(path, opts).catch(function (err) {
			if (err.code !== 'rest_cookie_invalid_nonce') { throw err; }
			return refreshNonce().then(function () { return send(path, opts); }, function () { throw err; });
		});
	}

	function send(path, opts) {
		opts = opts || {};
		var headers = { 'X-WP-Nonce': C.nonce };
		if (opts.body) { headers['Content-Type'] = 'application/json'; }

		return fetch((opts.root ? C.api : C.rest) + path, {
			method: opts.method || 'GET',
			credentials: 'same-origin',
			headers: headers,
			body: opts.body ? JSON.stringify(opts.body) : undefined
		}).then(function (res) {
			return res.json().catch(function () { return null; }).then(function (json) {
				if (!res.ok) {
					var msg = json && json.code === 'rest_cookie_invalid_nonce'
						? 'Die Sitzung ist abgelaufen – bitte die Seite neu laden.'
						: (json && (json.message || json.error)) || httpText(res.status);
					var err = new Error(msg);
					err.status = res.status;
					err.code = json && json.code;
					throw err;
				}
				return json;
			});
		});
	}

	/*
	 * opts.cache  – GET: letzte Antwort merken und bei fehlender Verbindung zeigen.
	 * opts.queue  – POST: bei fehlender Verbindung vormerken und später senden.
	 * Eine Antwort des Servers (auch ein Fehler) ist nie „offline“; nur wenn
	 * gar keine Antwort kommt, greifen Zwischenspeicher und Warteschlange.
	 */
	function api(path, opts) {
		opts = opts || {};
		var method = opts.method || 'GET';

		return request(path, opts).then(function (json) {
			if (method === 'GET' && opts.cache) { cacheSet(opts.root, path, json); }
			if (stale) { stale = false; syncNet(); }
			return json;
		}).catch(function (err) {
			if (err.status) { throw err; }

			if (method === 'GET' && opts.cache) {
				var hit = cacheGet(opts.root, path);
				if (hit) { stale = true; syncNet(); return hit.data; }
			}

			if (method === 'POST' && opts.queue) {
				var body = Object.assign({}, opts.body, { client_ref: (opts.body && opts.body.client_ref) || uid() });
				var list = queue();
				list.push({ id: body.client_ref, path: path, root: !!opts.root, body: body, ts: Date.now() });
				writeJson(QUEUE_KEY, list);
				syncNet();
				return { queued: true };
			}

			throw new Error('Keine Verbindung zum Server.');
		});
	}

	function refreshNonce() {
		return fetch(C.erpUrl, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
			var m = html.match(/"nonce":"([a-f0-9]+)"/);
			if (!m) { throw new Error('Neue Sitzung nötig.'); }
			C.nonce = m[1];
		});
	}

	// Vorgemerktes der Reihe nach senden. Antwortet der Server mit einem
	// Fehler, wird der Eintrag verworfen und gemeldet (er würde nie
	// gelingen); fehlt die Verbindung, bleibt alles stehen.
	function flush() {
		if (queueBusy || !queue().length) { return Promise.resolve(); }
		queueBusy = true;

		function next() {
			var list = queue();
			if (!list.length) { return Promise.resolve(); }
			var item = list[0];
			var done = function () { writeJson(QUEUE_KEY, queue().filter(function (x) { return x.id !== item.id; })); syncNet(); return next(); };

			return request(item.path, { root: item.root, method: 'POST', body: item.body }).then(done).catch(function (err) {
				if (err.code === 'rest_cookie_invalid_nonce') {
					return refreshNonce().then(function () {
						return request(item.path, { root: item.root, method: 'POST', body: item.body }).then(done);
					});
				}
				if (err.status && err.status < 500) {
					toast('Vorgemerkte Buchung abgelehnt: ' + err.message, true);
					return done();
				}
				throw err;
			});
		}

		return next().then(function () { toast('Vorgemerktes gesendet'); }).catch(function () { /* später erneut */ }).then(function () { queueBusy = false; syncNet(); });
	}

	function syncNet() {
		if (!el.net) { return; }
		var n = queue().length;
		var off = !navigator.onLine || stale;
		el.net.hidden = !off && !n;
		el.net.textContent = (off ? 'Offline' : '') + (off && n ? ' · ' : '') + (n ? n + ' vorgemerkt' : '');
		el.net.className = 'net-pill' + (off ? ' off' : '');
	}

	function toast(msg, isErr) {
		var t = h('div', { class: 'toast' + (isErr ? ' err' : ''), role: 'status' }, msg);
		document.body.appendChild(t);
		setTimeout(function () { t.remove(); }, isErr ? 6000 : 2600);
	}

	function money(v, cur) {
		try { return new Intl.NumberFormat('de-DE', { style: 'currency', currency: cur || 'EUR' }).format(v); }
		catch (e) { return String(v); }
	}

	function when(ts) {
		if (!ts) { return ''; }
		return new Date(ts * 1000).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
	}

	function areaOf(id) {
		return (S.boot.nav.filter(function (a) { return a.id === id; })[0]) || null;
	}

	function findItem(id) {
		for (var i = 0; i < S.boot.nav.length; i++) {
			var items = S.boot.nav[i].items;
			for (var j = 0; j < items.length; j++) {
				if (items[j].id === id) { return { item: items[j], area: S.boot.nav[i] }; }
			}
		}
		return null;
	}

	function route() {
		var parts = (location.hash || '#/start').replace(/^#\/?/, '').split('/');
		return { name: parts[0] || 'start', id: parts[1] || '', sub: parts[2] || '' };
	}

	/*
	 * Menüführung: links die Bereiche, oben die Reiter, darunter bei Bedarf
	 * die Auswahl innerhalb eines Reiters. Zuletzt besuchte Seiten werden
	 * gemerkt, damit ein Klick auf den Bereich dort weitermacht.
	 */
	var LAST_KEY = 'lw16erp-last';

	function lastSeen() { return readJson(LAST_KEY, {}); }

	function remember(section, tab, id) {
		var last = lastSeen();
		last[section] = id;
		last[section + ':' + tab] = id;
		writeJson(LAST_KEY, last);
	}

	function hasItem(items, id) {
		return items.some(function (i) { return i.id === id; });
	}

	function sectionTarget(sec) {
		var last = lastSeen();
		if (last[sec.id] && hasItem(sec.items, last[sec.id])) { return last[sec.id]; }
		return sec.items.length ? sec.items[0].id : '';
	}

	function tabTarget(sec, tab) {
		var last = lastSeen();
		var id = last[sec.id + ':' + tab.label];
		return id && hasItem(tab.items, id) ? id : tab.items[0].id;
	}

	/* ---------- Tastatur ---------- */

	// G, dann ein Buchstabe, springt in einen Bereich. Fertigung = F, Finanzen = Z (Zahlen).
	var AREA_KEYS = { start: 'H', verkauf: 'V', fertigung: 'F', lager: 'L', finanzen: 'Z', verwaltung: 'W', mail: 'M' };

	function railAreas() {
		return S.boot.nav.filter(function (s) { return s.rail; });
	}

	/* ---------- Gerüst ---------- */

	function buildShell() {
		var boot = S.boot;
		var theme = store('lw16erp-theme');
		if (theme) { document.documentElement.setAttribute('data-theme', theme); }

		var rail = h('nav', { class: 'nav', 'aria-label': 'Bereiche', 'data-tour': 'navigation' });
		el.nav = rail;
		rail.appendChild(h('a', { class: 'rail-link', href: '#/start', 'data-r': 'start', 'data-key': AREA_KEYS.start, title: 'Heute (G dann ' + AREA_KEYS.start + ')' }, ico('home'), h('span', null, 'Heute')));
		railAreas().forEach(function (area) {
			rail.appendChild(h('a', { class: 'rail-link', href: '#/bereich/' + area.id, 'data-area': area.id, 'data-key': AREA_KEYS[area.id], title: area.title + (AREA_KEYS[area.id] ? ' (G dann ' + AREA_KEYS[area.id] + ')' : '') }, ico(area.icon), h('span', null, area.title)));
		});

		var mail = areaOf('mail');
		el.mailBtn = mail ? h('a', { class: 'rail-mini', href: '#/bereich/mail', 'data-area': 'mail', 'aria-label': 'Mailbox' }, ico('mail'), h('b', { class: 'badge', hidden: true })) : null;
		el.avatarBtn = h('button', { class: 'avatar-btn', type: 'button', 'data-tour': 'profil', 'aria-label': 'Profil und Einstellungen', 'aria-haspopup': 'true', onclick: function (e) { e.stopPropagation(); toggleProfile(); } },
			h('img', { src: boot.user.avatar, alt: '', width: 40, height: 40 }));

		var side = h('aside', { class: 'side rail', id: 'side' },
			h('div', { class: 'brand' }, h('div', { class: 'brand-mark', 'aria-hidden': 'true' }, 'L')),
			rail,
			h('div', { class: 'rail-foot' }, el.mailBtn, el.avatarBtn)
		);

		el.net = h('button', { class: 'net-pill', type: 'button', hidden: true, title: 'Jetzt senden', onclick: flush });
		el.title = h('h1', null, '');
		el.crumb = h('span', { class: 'crumb' }, '');
		el.themeBtn = h('button', { class: 'pop-item', type: 'button', onclick: toggleTheme }, ico('moon'), h('span', null, 'Hell/Dunkel'));

		var time = findItem('zeit');
		var top = h('header', { class: 'top' },
			h('div', { class: 'top-title' }, el.crumb, el.title),
			el.net,
			h('button', { class: 'search-btn', type: 'button', 'data-tour': 'suche', onclick: openPalette }, ico('search'), 'Gehe zu … Seite', h('kbd', null, navigator.platform.indexOf('Mac') > -1 ? '⌘K' : 'Strg K')),
			h('button', { class: 'icon-btn', type: 'button', 'aria-label': 'Suchen', id: 'search-icon', 'data-tour': 'suche', onclick: openPalette }, ico('search')),
			h('a', { class: 'live-link', href: '#/live', title: 'Live-Dashboard für den Vollbildschirm' }, '● Live'),
			time ? h('a', { class: 'clock-pill', href: '#/seite/zeit', id: 'clock-pill', 'data-tour': 'stempeluhr', 'aria-haspopup': 'dialog', 'aria-expanded': 'false', title: 'Stempeluhr', onclick: function (e) { if (UI.clockBubble) { e.preventDefault(); UI.clockBubble(e.currentTarget); } } }, ico('clock'), el.clockLabel = h('span', null, 'Zeit')) : null,
			el.mailBtn ? h('a', { class: 'icon-btn mobile-only', href: '#/bereich/mail', 'aria-label': 'Mailbox' }, ico('mail')) : null
		);

		el.sub = h('div', { class: 'subnav', hidden: true });
		el.view = h('main', { class: 'view', id: 'view', tabindex: '-1' });

		var tabs = h('nav', { class: 'tabbar', 'aria-label': 'Bereiche', 'data-tour': 'navigation' },
			h('a', { class: 'tab', href: '#/start', 'data-r': 'start' }, ico('home'), 'Heute')
		);
		var rails = railAreas();
		rails.slice(0, 3).forEach(function (area) {
			tabs.appendChild(h('a', { class: 'tab', href: '#/bereich/' + area.id, 'data-area': area.id }, ico(area.icon), area.title));
		});
		tabs.appendChild(h('button', { class: 'tab', type: 'button', 'data-more': '1', onclick: openMore }, ico('dots'), 'Mehr'));

		el.pop = h('div', { class: 'pop', hidden: true, role: 'menu' });

		el.app = h('div', { class: 'erp' },
			side,
			h('div', { class: 'main' }, top, el.sub, el.view),
			tabs,
			el.pop
		);

		root.textContent = '';
		root.className = '';
		root.appendChild(el.app);
		el.tabs = tabs;
		el.moreAreas = rails.slice(3);
		syncTheme();

		document.addEventListener('click', function (e) {
			if (!el.pop.hidden && !el.pop.contains(e.target)) { el.pop.hidden = true; }
		});

		// Auf dem Desktop zeigt das große Suchfeld, auf dem Handy nur das Symbol.
		var mq = window.matchMedia('(min-width: 900px)');
		var iconBtn = document.getElementById('search-icon');
		function mqSync() { iconBtn.style.display = mq.matches ? 'none' : 'inline-grid'; }
		mqSync();
		if (mq.addEventListener) { mq.addEventListener('change', mqSync); }

		// Bildschirmtastatur: Solange ein Eingabefeld den Fokus hat und der sichtbare
		// Bereich deutlich kleiner ist, die Leiste unten ausblenden (Klasse kb-open).
		function editable(t) {
			if (!t || !t.tagName) { return false; }
			if (t.isContentEditable) { return true; }
			if (t.tagName === 'TEXTAREA' || t.tagName === 'SELECT') { return true; }
			return t.tagName === 'INPUT' && !/^(button|submit|reset|checkbox|radio|range|color|file|image|hidden)$/i.test(t.type || '');
		}
		function kbSync() {
			var vv = window.visualViewport;
			var small = vv ? (window.innerHeight - vv.height * (vv.scale || 1)) > 120 : true;
			var open = !mq.matches && editable(document.activeElement) && small;
			el.app.classList.toggle('kb-open', open);
		}
		document.addEventListener('focusin', function () { setTimeout(kbSync, 300); });
		document.addEventListener('focusout', function () { setTimeout(kbSync, 50); });
		if (window.visualViewport) { window.visualViewport.addEventListener('resize', kbSync); }
	}

	function profileItems() {
		var sec = areaOf('profil');
		return sec ? sec.items : [];
	}

	function toggleProfile() {
		var boot = S.boot;
		if (!el.pop.hidden) { el.pop.hidden = true; return; }

		el.pop.textContent = '';
		el.pop.appendChild(h('div', { class: 'pop-head' },
			h('img', { src: boot.user.avatar, alt: '', width: 40, height: 40 }),
			h('div', { style: 'min-width:0' }, h('b', null, boot.user.name), h('small', null, boot.user.full ? 'Vollzugriff' : 'ERP-Zugang'))
		));
		profileItems().forEach(function (i) {
			el.pop.appendChild(h('a', { class: 'pop-item', href: '#/seite/' + i.id, role: 'menuitem', onclick: function () { el.pop.hidden = true; } }, ico(i.locked ? 'lock' : 'cog'), h('span', null, i.title)));
		});
		el.pop.appendChild(h('hr'));
		el.pop.appendChild(h('button', { class: 'pop-item', type: 'button', onclick: function () { el.pop.hidden = true; if (UI.pushDialog) { UI.pushDialog(); } } }, ico('bell'), h('span', null, 'Benachrichtigungen')));
		el.pop.appendChild(h('button', { class: 'pop-item', type: 'button', onclick: function () { el.pop.hidden = true; if (UI.tourDialog) { UI.tourDialog(); } } }, ico('flow'), h('span', null, 'Geführte Touren')));
		el.pop.appendChild(h('button', { class: 'pop-item', type: 'button', onclick: function () { el.pop.hidden = true; if (UI.sessionsDialog) { UI.sessionsDialog(); } } }, ico('lock'), h('span', null, 'Angemeldete Geräte')));
		el.pop.appendChild(el.themeBtn);
		el.pop.appendChild(h('a', { class: 'pop-item', href: boot.shop.url }, ico('shop'), h('span', null, 'Zum Shop')));
		if (boot.user.full) { el.pop.appendChild(h('a', { class: 'pop-item', href: C.adminUrl }, ico('ext'), h('span', null, 'WordPress-Verwaltung'))); }
		el.pop.appendChild(h('a', { class: 'pop-item', href: C.logout }, ico('logout'), h('span', null, 'Abmelden')));
		el.pop.hidden = false;
	}

	// Handy: alles, was nicht in die untere Leiste passt.
	function openMore() {
		var body = h('div', { class: 'more' });
		el.moreAreas.forEach(function (a) {
			body.appendChild(h('a', { class: 'more-item', href: '#/bereich/' + a.id, onclick: closeDlg }, ico(a.icon), h('span', null, a.title)));
		});
		if (areaOf('mail')) { body.appendChild(h('a', { class: 'more-item', href: '#/bereich/mail', onclick: closeDlg }, ico('mail'), h('span', null, 'Mailbox'))); }
		profileItems().forEach(function (i) {
			body.appendChild(h('a', { class: 'more-item', href: '#/seite/' + i.id, onclick: closeDlg }, ico('cog'), h('span', null, i.title)));
		});
		body.appendChild(h('button', { class: 'more-item', type: 'button', onclick: function () { closeDlg(); if (UI.pushDialog) { UI.pushDialog(); } } }, ico('bell'), h('span', null, 'Benachrichtigungen')));
		body.appendChild(h('button', { class: 'more-item', type: 'button', onclick: function () { closeDlg(); if (UI.tourDialog) { UI.tourDialog(); } } }, ico('flow'), h('span', null, 'Geführte Touren')));
		body.appendChild(h('button', { class: 'more-item', type: 'button', onclick: function () { closeDlg(); if (UI.sessionsDialog) { UI.sessionsDialog(); } } }, ico('lock'), h('span', null, 'Angemeldete Geräte')));
		body.appendChild(h('a', { class: 'more-item', href: S.boot.shop.url }, ico('shop'), h('span', null, 'Zum Shop')));
		body.appendChild(h('a', { class: 'more-item', href: C.logout }, ico('logout'), h('span', null, 'Abmelden')));
		dlg('Mehr', body);

		function closeDlg() { var d = document.querySelector('dialog.sheet[open]'); if (d) { d.close(); } }
	}

	function isDark() {
		var t = document.documentElement.getAttribute('data-theme');
		return t !== 'light';
	}

	function syncTheme() {
		el.themeBtn.textContent = '';
		el.themeBtn.appendChild(ico(isDark() ? 'sun' : 'moon'));
		el.themeBtn.appendChild(h('span', null, isDark() ? 'Helle Ansicht' : 'Dunkle Ansicht'));
	}

	function toggleTheme() {
		var next = isDark() ? 'light' : 'dark';
		document.documentElement.setAttribute('data-theme', next);
		store('lw16erp-theme', next);
		syncTheme();
	}

	function syncNav() {
		var r = route();
		var activeArea = '';

		if (r.name === 'bereich') { activeArea = r.id; }
		if (r.name === 'seite') {
			var f = findItem(r.id);
			activeArea = f ? f.area.id : '';
		}
		if (r.name === 'drucker') { activeArea = 'produktion'; }
		if (r.name === 'produkt') { activeArea = 'katalog'; }
		if (r.name === 'bestellung') { activeArea = 'verkauf'; }

		Array.prototype.forEach.call(el.app.querySelectorAll('[data-r]'), function (a) {
			a.classList.toggle('active', a.getAttribute('data-r') === r.name);
		});
		Array.prototype.forEach.call(el.app.querySelectorAll('[data-area]'), function (a) {
			a.classList.toggle('active', activeArea === a.getAttribute('data-area'));
		});
		var more = el.tabs.querySelector('[data-more]');
		var inRail = railAreas().slice(0, 3).some(function (a) { return a.id === activeArea; });
		if (more) { more.classList.toggle('active', !!activeArea && !inRail); }
	}

	// Reiter des Bereichs und, wenn ein Reiter mehrere Seiten hat, deren Auswahl.
	function renderSub(f) {
		el.sub.textContent = '';
		var sec = f ? f.area : null;

		if (!sec || sec.id === 'profil' || !sec.tabs) {
			el.sub.hidden = true;
			el.app.classList.remove('has-sub');
			document.documentElement.style.setProperty('--sub', '0px');
			return;
		}

		var active = null;
		var strip = h('div', { class: 'tabs', role: 'tablist' });

		sec.tabs.forEach(function (t) {
			var on = hasItem(t.items, f.item.id);
			if (on) { active = t; }
			strip.appendChild(h('a', { class: 'tabx' + (on ? ' on' : ''), role: 'tab', 'aria-selected': on ? 'true' : 'false', href: '#/seite/' + tabTarget(sec, t) }, t.label));
		});

		el.sub.appendChild(h('div', { class: 'sec-title' }, h('h2', null, sec.title), h('span', null, sec.hint)));
		if (sec.tabs.length > 1) { el.sub.appendChild(strip); }

		if (active && active.items.length > 1) {
			var pills = h('div', { class: 'pills' });
			active.items.forEach(function (i) {
				pills.appendChild(h('a', { class: 'pill' + (i.id === f.item.id ? ' on' : ''), href: '#/seite/' + i.id }, i.title));
			});
			el.sub.appendChild(pills);
		}

		el.sub.hidden = false;
		el.app.classList.add('has-sub');
		if (active) { remember(sec.id, active.label, f.item.id); }
		window.requestAnimationFrame(function () {
			document.documentElement.style.setProperty('--sub', el.sub.offsetHeight + 'px');
		});
	}

	function setHead(title, crumb) {
		el.title.textContent = title;
		el.crumb.textContent = crumb || '';
		document.title = title + ' · ERP · ' + S.boot.shop.name;
	}

	/* ---------- Seiten ---------- */

	function render() {
		// Ungespeicherte Rechte nicht stillschweigend verwerfen.
		if (S.draft && S.rights && isDirty() && location.hash !== S.lastHash) {
			if (!window.confirm('Es gibt ungespeicherte Änderungen an den Rechten. Seite trotzdem verlassen?')) {
				location.hash = S.lastHash;
				return;
			}
			S.draft = null;
		}

		S.lastHash = location.hash || '#/start';
		timers.forEach(function (t) { if (t && t.stop) { t.stop(); } else { clearInterval(t); } });
		timers = [];
		stopCamera();
		el.app.classList.remove('drawer-open', 'kiosk');
		syncNav();

		var r = route();
		// Seiten hängen eigene Klassen an (lg, wide, broad) – beim Wechsel alle weg,
		// sonst gelten z. B. die Lager-Regeln auf dem Board weiter.
		el.view.className = 'view';
		el.view.textContent = '';

		el.sub.hidden = true;
		el.app.classList.remove('has-sub');
		document.documentElement.style.setProperty('--sub', '0px');

		if (r.name === 'bereich' && areaOf(r.id)) {
			var target = sectionTarget(areaOf(r.id));
			if (target) { location.replace('#/seite/' + target); return; }
			return viewArea(areaOf(r.id));
		}
		if (r.name === 'seite') { return viewPage(r.id); }
		if (r.name === 'prozess' && /^(order|run|purchase)$/.test(r.id) && /^\d+$/.test(r.sub)) { return viewProcess(r.id, r.sub); }
		if (UI.routes[r.name]) { return UI.routes[r.name](r, UI); }
		if (r.name === 'platte') { return viewRun(parseInt(r.id, 10) || 0); }
		if (r.name === 'drucker') { return viewPrinterFile(r.id); }
		if (r.name === 'produkt') { return viewProduct(parseInt(r.id, 10) || 0, r.sub); }
		if (r.name === 'bestellung') { return viewShipOrder(parseInt(r.id, 10) || 0); }
		return viewStart();
	}

	function viewStart() {
		var boot = S.boot;
		var hour = new Date().getHours();
		var hello = hour < 11 ? 'Guten Morgen' : (hour < 18 ? 'Guten Tag' : 'Guten Abend');
		setHead('Heute', boot.shop.name);

		el.view.appendChild(h('div', { class: 'page-head today-head' },
			h('div', null,
				h('p', { class: 'muted', style: 'margin:0' }, new Date().toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' })),
				h('h2', null, hello + ', ' + boot.user.name.split(' ')[0]))
		));

		// Reihenfolge von oben nach unten: Kennzahlen, Aufträge, Drucker, Montage,
		// Kalender, Hinweise. Jeder Bereich ist eine Karte: Titel, Knopf rechts, wenige Zeilen.
		var pills = h('div', { class: 'pills' });
		var ordersSec = h('div', { class: 'card sec', 'data-tour': 'arbeitslisten' });
		var printerSec = h('div', { class: 'card sec', 'data-tour': 'naechstes' });
		var montageSec = h('div', { class: 'card sec' });
		var calCard = can('fertigung.kalender') ? h('div', { class: 'card sec' }) : null;
		var hintsSec = h('div', { class: 'card sec' });
		var worklists = null;
		var taskData = null;
		var dashData = null;

		el.view.appendChild(h('div', { class: 'today' }, pills, ordersSec, printerSec, montageSec, calCard, hintsSec,
			h('a', { class: 'muted', href: '#/ueberblick', style: 'display:inline-block;margin-top:2px' }, 'Alle offenen Punkte im Überblick (Mahnungen, Angebote, Reklamationen …) →')));

		// Kalender-Karte nur mit Recht; sie lädt selbst und entfernt sich bei einem Fehler.
		if (calCard && UI.widgets && UI.widgets.kalender) { UI.widgets.kalender(calCard, UI); }

		// Welche Aufgabe in welchen Bereich gehört.
		var PRINTER_KINDS = ['melden', 'ruesten', 'platte_raeumen'];
		var ORDER_KINDS = ['auftrag', 'kommissionieren', 'packen', 'bestellen', 'lieferung', 'rechnung', 'nachfassen'];

		function secHead(title, count, href, label) {
			return h('div', { class: 'sec-head' },
				h('h3', null, title, count ? ' ' : null, count ? h('span', { class: 'wl-count' }, String(count)) : null),
				href ? h('a', { class: 'btn small', href: href }, label) : null);
		}

		function taskRow(t) {
			return h('a', { class: 'task t-' + t.kind, href: t.href },
				h('div', { class: 'task-main' }, h('b', null, t.title), h('small', null, t.sub)),
				h('span', { class: 'task-cta' }, t.cta, ico('chev')));
		}

		function tasksOf(kinds, inverse) {
			return ((taskData && taskData.tasks) || []).filter(function (t) { return (kinds.indexOf(t.kind) > -1) !== !!inverse; });
		}

		function worklistTable(title, data, cols, rowFn) {
			var head = h('tr');
			cols.forEach(function (c) { head.appendChild(h('th', null, c)); });
			var body = h('tbody');
			data.rows.forEach(function (r) { body.appendChild(rowFn(r)); });
			return h('div', { class: 'tbl-scroll' }, h('table', { class: 'tbl' }, h('thead', null, head), body));
		}

		function paintOrders() {
			ordersSec.textContent = '';
			var a = worklists && worklists.auftraege;
			var openTasks = tasksOf(ORDER_KINDS);
			ordersSec.appendChild(secHead('Aufträge', a ? a.total : 0, '#/seite/auftraege', 'Alle Aufträge'));
			if (a && a.rows.length) {
				ordersSec.appendChild(worklistTable('Aufträge', a, ['Auftrag', 'Nächster Schritt', 'Zuständig', 'Blockade', 'Termin'], function (r) {
					return h('tr', { class: r.ueberfaellig ? 'late' : '' },
						h('td', null, h('a', { href: r.href }, '#' + r.number), r.vorgezogen ? ' ↑' : ''),
						h('td', null, r.schritt || r.label),
						h('td', null, r.wer),
						h('td', null, r.blockade),
						h('td', null, r.termin + (r.ueberfaellig ? ' · überfällig' : '')));
				}));
			} else if (!openTasks.length) {
				ordersSec.appendChild(h('p', { class: 'muted sec-empty' }, 'Nichts offen.'));
			}
			if (openTasks.length) { ordersSec.appendChild(h('div', { class: 'tasks' }, openTasks.map(taskRow))); }

			var d = dashData;
			if (d && d.orders && d.orders.length) {
				ordersSec.appendChild(h('h4', { class: 'sec-sub' }, 'Letzte Bestellungen'));
				var tb = h('tbody');
				d.orders.forEach(function (o) {
					tb.appendChild(h('tr', null,
						h('td', null, h('b', null, '#' + o.number), h('div', { class: 'muted', style: 'font-size:12px' }, when(o.ts))),
						h('td', null, o.name, h('div', { class: 'muted', style: 'font-size:12px' }, o.status)),
						h('td', { class: 'num' }, money(o.total, d.currency))
					));
				});
				ordersSec.appendChild(h('table', { class: 'list' }, tb));
			} else if (d) {
				ordersSec.appendChild(h('h4', { class: 'sec-sub' }, 'Letzte Bestellungen'));
				ordersSec.appendChild(h('p', { class: 'muted sec-empty' }, d.tiles.length || d.shop ? 'Keine Bestellungen oder keine Berechtigung.' : 'Keine Bestellungen.'));
			}
		}

		// Drucker: Platte mit Inhalt, Zustand als Etikett, Fortschritt als Balken,
		// nächster Schritt rechts. Der laufende Druck ist hinterlegt. Blockade und
		// Termin erscheinen nur, wenn mindestens eine Zeile etwas darin hat.
		function printerTable(data) {
			var hasBlock = data.rows.some(function (r) { return !!r.blockade; });
			var hasDate = data.rows.some(function (r) { return !!r.termin; });
			var cols = ['Platte / Inhalt', 'Zustand', 'Fortschritt', 'Nächster Schritt'];
			if (hasBlock) { cols.push('Blockade'); }
			if (hasDate) { cols.push('Termin'); }

			var head = h('tr');
			cols.forEach(function (c, i) { head.appendChild(h('th', i === 3 ? { class: 'num' } : null, c)); });
			var body = h('tbody');

			data.rows.forEach(function (r) {
				var state = r.state || '';
				var running = state === 'druckt';
				var problem = !!r.blockade || state === 'unklar' || state === 'slice_fehler' || state === 'fehlgeschlagen' || state === 'blockiert';
				var tone = running ? 'run' : (problem ? 'bad' : (state === 'bereit' || state === 'abraeumen' ? 'ready' : 'idle'));
				var title = r.id ? 'Platte ' + r.id : r.job;
				var sub = [r.inhalt, r.prioritaet].filter(Boolean).join(' · ');
				var hasProg = running && r.fortschritt !== null && r.fortschritt !== undefined;

				var next;
				if (hasProg && r.rest) {
					next = [h('b', { class: 'mono' }, 'noch ' + r.rest), r.fertig_um ? h('div', { class: 'muted small' }, 'fertig ca. ' + r.fertig_um) : null];
				} else if (running) {
					next = h('span', { class: 'muted' }, r.schritt_kurz || r.schritt);
				} else if (r.klaeren) {
					next = h('a', { class: 'btn small', href: r.klaeren }, 'Klären');
				} else if (r.href && (r.schritt_kurz || r.schritt)) {
					next = h('a', { class: 'btn small', href: r.href }, r.schritt_kurz || r.schritt);
				} else {
					next = r.schritt_kurz || r.schritt || '';
				}

				var tr = h('tr', { class: 'pw-' + tone },
					h('td', null,
						r.href ? h('a', { class: 'pw-plate', href: r.href }, title) : h('b', null, title),
						r.auto ? h('span', { class: 'pw-tag' }, 'automatisch') : null,
						sub ? h('span', { class: 'pw-sub' }, sub) : null),
					h('td', null, h('span', { class: 'pw-state pw-' + tone }, h('i'), r.zustand || r.label)),
					h('td', null, hasProg
						? h('div', { class: 'pw-prog' }, h('div', { class: 'pw-bar', role: 'progressbar', 'aria-valuenow': String(r.fortschritt), 'aria-valuemin': '0', 'aria-valuemax': '100' }, h('i', { style: 'width:' + r.fortschritt + '%' })), h('span', { class: 'mono small' }, r.fortschritt + ' %'))
						: h('span', { class: 'muted' }, '–')),
					h('td', { class: 'num' }, next));
				if (hasBlock) { tr.appendChild(h('td', { class: 'pw-block' }, r.blockade || '')); }
				if (hasDate) { tr.appendChild(h('td', null, r.termin || '')); }
				body.appendChild(tr);
			});
			return h('div', { class: 'tbl-scroll' }, h('table', { class: 'pw-tbl' }, h('thead', null, head), body));
		}

		function paintPrinter() {
			printerSec.textContent = '';
			var p = worklists && worklists.produktion;
			var mine = tasksOf(PRINTER_KINDS);
			printerSec.appendChild(secHead('Drucker', p ? p.total : 0, '#/seite/druckfarm', 'Zur Druckfarm'));
			var auto = (worklists && worklists.druck_auto) || [];
			if (auto.length) {
				printerSec.appendChild(h('div', { class: 'tasks' }, auto.map(function (a) {
					return h('div', { class: 'muted small', style: a.ton === 'warn' ? 'color:#b45309' : null }, h('b', null, a.drucker + ': '), a.text);
				})));
			}
			if (mine.length) {
				var first = mine[0];
				printerSec.appendChild(h('div', { class: 'next' },
					h('small', null, 'Dein Nächstes'),
					h('b', null, first.title),
					h('span', null, first.sub),
					h('a', { class: 'next-go', href: first.href }, first.cta)));
				if (mine.length > 1) { printerSec.appendChild(h('div', { class: 'tasks' }, mine.slice(1).map(taskRow))); }
			}
			if (p && p.rows.length) {
				printerSec.appendChild(printerTable(p));
			} else if (!mine.length) {
				printerSec.appendChild(h('p', { class: 'muted sec-empty' }, 'Nichts offen.'));
			}
		}

		function paintMontage() {
			montageSec.textContent = '';
			var m = tasksOf(['montage']);
			montageSec.hidden = !taskData;
			montageSec.appendChild(secHead('Montage', m.length, '#/seite/workflow', 'Zum Workflow'));
			if (!m.length) {
				montageSec.appendChild(h('p', { class: 'muted sec-empty' }, 'Nichts offen.'));
				return;
			}
			montageSec.appendChild(h('div', { class: 'tasks' }, m.slice(0, 3).map(taskRow)));
			if (m.length > 3) {
				montageSec.appendChild(h('a', { class: 'muted sec-more', href: '#/seite/workflow' }, '+ ' + (m.length - 3) + ' weitere'));
			}
		}

		function paintHints() {
			hintsSec.textContent = '';
			var rest = tasksOf(PRINTER_KINDS.concat(ORDER_KINDS, ['montage']), true);
			hintsSec.hidden = !rest.length;
			if (!rest.length) { return; }
			hintsSec.appendChild(secHead('Hinweise', rest.length));
			hintsSec.appendChild(h('div', { class: 'tasks' }, rest.map(taskRow)));
		}

		function paintAll() { paintOrders(); paintPrinter(); paintMontage(); paintHints(); }

		function paintWorklists(d) { worklists = d; paintAll(); }

		function paintTasks(d) {
			taskData = d;
			if (el.mailBtn) {
				var badge = el.mailBtn.querySelector('.badge');
				badge.textContent = String(d.mail || 0);
				badge.hidden = !d.mail;
			}
			paintAll();
		}

		var skel = ['a', 'b', 'c', 'd', 'e'].map(function () { return h('div', { class: 'pill skeleton' }, h('span', { class: 'lab' }, ' '), h('span', { class: 'val' })); });
		skel.forEach(function (s) { pills.appendChild(s); });
		paintAll();

		function load() {
			return Promise.all([
				api('arbeitslisten').then(paintWorklists).catch(function () { worklists = null; paintAll(); }),
				api('aufgaben').then(paintTasks).catch(function (e) { montageSec.textContent = ''; montageSec.appendChild(h('div', { class: 'notice warn' }, e.message)); }),
				api('dashboard').then(paint)
			]);
		}

		function paint(d) {
			S.dash = d;
			dashData = d;
			pills.textContent = '';
			d.tiles.forEach(function (t) {
				var tag = t.go ? 'a' : 'div';
				pills.appendChild(h(tag, { class: 'pill', href: t.go ? '#/seite/' + t.go : null },
					h('span', { class: 'lab' }, t.label),
					h('span', { class: 'val' }, t.type === 'money' ? money(t.value, d.currency) : String(t.value)),
					t.note ? h('span', { class: 'note' }, t.note) : null
				));
			});
			if (!d.tiles.length) {
				pills.appendChild(h('div', { class: 'notice' }, d.shop ? 'Für dein Profil gibt es keine Kennzahlen.' : 'WooCommerce ist nicht aktiv – keine Shop-Kennzahlen.'));
			}
			paintOrders();
		}

		function fail(e) {
			pills.textContent = '';
			pills.appendChild(h('div', { class: 'notice warn' }, e.message));
		}

		// Erst die zuletzt bekannten Zahlen zeigen, dann frisch laden und
		// danach jede Minute – ein Monitor in der Werkstatt soll nicht
		// veralten. Im Hintergrund-Tab wird nicht nachgeladen.
		if (S.dash) { paint(S.dash); }
		load().catch(fail);
		timers.push(poll(function () { load().catch(function () {}); }, 60000));
	}

	function viewArea(area) {
		setHead(area.title, 'Bereich');
		el.view.appendChild(h('div', { class: 'page-head' }, h('div', null, h('h2', null, area.title), h('p', { class: 'muted', style: 'margin:4px 0 0' }, area.hint))));
		var grid = h('div', { class: 'grid cards area-' + area.id });
		area.items.forEach(function (item) {
			grid.appendChild(h('a', { class: 'link-card' + (item.locked ? ' locked' : ''), href: '#/seite/' + item.id },
				h('div', { class: 'badge-ico' }, ico(item.locked ? 'lock' : area.icon)),
				h('div', null, h('b', null, item.title), h('span', { class: 'sub' }, item.hint || ''))
			));
		});
		el.view.appendChild(grid);
	}

	function viewPage(id) {
		var f = findItem(id);

		if (!f) {
			setHead('Nicht gefunden');
			el.view.appendChild(h('div', { class: 'notice warn' }, 'Diese Seite gibt es nicht oder du hast dafür kein Recht.'));
			return;
		}

		setHead(f.item.title, f.area.title);
		renderSub(f);

		if (f.item.kind === 'native') {
			if (UI.pages[f.item.id]) { return UI.pages[f.item.id](f.item, UI); }
			if (f.item.id === 'rechte') { return viewRights(); }
			if (f.item.id === 'scannen') { return viewScan(); }
			if (f.item.id === 'picken') { return viewPick(); }
			if (f.item.id === 'workflow') { return viewWorkflow(); }
			if (f.item.id === 'druckfarm') { return viewFarm(f.item); }
			if (f.item.id === 'auftraege') { return viewOrders(f.item); }
			if (f.item.id === 'versand') { return viewShipping(f.item, route().sub); }
			if (f.item.id === 'einkauf') { return viewProcurement(); }
			if (f.item.id === 'material') { return viewMaterial(f.item); }
			if (f.item.id === 'artikel') { return viewProducts(f.item); }
			if (f.item.id === 'sollist') { return viewVariance(); }
		}

		if (f.item.locked) {
			el.view.appendChild(h('div', { class: 'notice warn' }, h('b', null, f.item.title), h('p', { style: 'margin:6px 0 0' }, f.item.locked)));
			return;
		}

		el.view.classList.add('wide');

		var path = f.item.path;
		var src = C.adminUrl + path + (path.indexOf('?') > -1 ? '&' : '?') + 'lw16_embed=1';
		var loading = h('div', { class: 'frame-loading' }, 'Wird geladen …');
		var frame = h('iframe', { src: src, title: f.item.title, loading: 'eager', onload: function () { loading.classList.add('hide'); } });

		el.view.appendChild(h('div', { class: 'frame-wrap' },
			h('div', { class: 'frame-bar' },
				h('span', { class: 'grow' }, f.item.hint || f.item.title),
				h('button', { class: 'btn', type: 'button', onclick: function () { loading.classList.remove('hide'); frame.src = src; } }, ico('refresh'), 'Neu laden'),
				h('a', { class: 'btn', href: C.adminUrl + path, target: '_blank', rel: 'noopener' }, ico('ext'), 'Eigener Tab')
			),
			h('div', { class: 'frame-box' }, frame, loading)
		));
	}

	/* ---------- Rechte ---------- */

	function permIndex() {
		var idx = {};
		S.rights.groups.forEach(function (g) { g.perms.forEach(function (p) { p.group = g.id; idx[p.key] = p; }); });
		return idx;
	}

	function person() {
		return S.rights.people.filter(function (p) { return p.id === S.sel; })[0] || null;
	}

	function isDirty() {
		var p = person();
		if (!p || !S.draft) { return false; }
		var a = p.keys.slice().sort().join('|');
		var b = Array.from(S.draft).sort().join('|');
		return a !== b;
	}

	function selectPerson(id) {
		if (S.sel && S.sel !== id && isDirty() && !window.confirm('Ungespeicherte Änderungen verwerfen?')) { return; }
		S.sel = id;
		var p = person();
		S.draft = new Set(p ? p.keys : []);
		paintRights();
	}

	function touchable(p, key, idx) {
		var def = idx[key];
		return !p.full && def.scope !== 'full' && def.mine && !(p.self && key === 'verwaltung.rechte');
	}

	function setKey(key, on, idx) {
		if (on) {
			var addKey = function (k) {
				if (S.draft.has(k) || !idx[k] || idx[k].scope === 'full') { return; }
				S.draft.add(k);
				idx[k].requires.forEach(addKey);
			};
			addKey(key);
		} else {
			var drop = function (k) {
				if (!S.draft.has(k)) { return; }
				S.draft.delete(k);
				Object.keys(idx).forEach(function (o) { if (idx[o].requires.indexOf(k) > -1) { drop(o); } });
			};
			drop(key);
		}
	}

	function applyTarget(keys, idx) {
		var p = person();
		var target = new Set(keys);
		Object.keys(idx).forEach(function (k) {
			if (touchable(p, k, idx)) { if (target.has(k)) { setKey(k, true, idx); } else { setKey(k, false, idx); } }
		});
	}

	function viewRights() {
		el.view.appendChild(h('div', { class: 'page-head' }, h('div', null,
			h('h2', null, 'Benutzer & Rechte'),
			h('p', { class: 'muted', style: 'margin:4px 0 0' }, 'Konten kommen aus WordPress. Hier bestimmst du pro Person, was sie im ERP sieht und darf.'))));

		var box = h('div', { class: 'rights' });
		el.view.appendChild(box);
		el.rights = box;

		if (S.rights) { return paintRights(); }

		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		api('users').then(function (d) {
			S.rights = d;
			var first = d.people.filter(function (p) { return !p.full; })[0] || d.people[0];
			S.sel = first ? first.id : 0;
			S.draft = new Set(first ? first.keys : []);
			if (route().id === 'rechte') { paintRights(); }
		}).catch(function (e) {
			box.textContent = '';
			box.appendChild(h('div', { class: 'notice warn' }, e.message));
		});
	}

	function paintRights() {
		if (!el.rights || !el.rights.isConnected) { return; }
		var box = el.rights;
		box.textContent = '';

		var listCard = h('aside', { class: 'card people' });
		box.appendChild(listCard);
		var editor = h('section', { 'aria-live': 'polite' });
		box.appendChild(editor);
		el.people = listCard;
		el.editor = editor;

		paintPeople();
		paintEditor();
	}

	function paintPeople() {
		var d = S.rights;
		var card = el.people;
		card.textContent = '';

		var search = h('input', {
			type: 'search', placeholder: 'Person suchen …', 'aria-label': 'Person suchen', value: S.q,
			oninput: function (e) { S.q = e.target.value; paintPeopleList(); }
		});
		var filters = h('div', { class: 'filters' });
		[['all', 'Alle'], ['erp', 'Mit ERP-Zugriff'], ['none', 'Ohne']].forEach(function (f) {
			filters.appendChild(h('button', { class: 'chip', type: 'button', 'aria-pressed': S.filter === f[0] ? 'true' : 'false', onclick: function () { S.filter = f[0]; paintPeople(); } }, f[1]));
		});

		card.appendChild(search);
		card.appendChild(filters);
		el.peopleList = h('ul');
		card.appendChild(el.peopleList);
		card.appendChild(h('p', { class: 'muted', style: 'font-size:12.5px;margin:12px 0 0' }, 'Neue Person? ', h('a', { href: d.newUser, target: '_blank', rel: 'noopener' }, 'Konto in WordPress anlegen'), ' – danach hier erscheint sie sofort.'));
		paintPeopleList();
	}

	function paintPeopleList() {
		var q = S.q.trim().toLowerCase();
		el.peopleList.textContent = '';
		S.rights.people.filter(function (p) {
			var has = p.full || p.keys.length > 0;
			if (S.filter === 'erp' && !has) { return false; }
			if (S.filter === 'none' && has) { return false; }
			return !q || (p.name + ' ' + p.email).toLowerCase().indexOf(q) > -1;
		}).forEach(function (p) {
			var label = p.full ? 'Vollzugriff' : (p.keys.length ? (presetLabel(p.preset) || 'Individuell') : 'Kein Zugriff');
			el.peopleList.appendChild(h('li', null,
				h('button', { class: 'person', type: 'button', 'aria-current': p.id === S.sel ? 'true' : 'false', onclick: function () { selectPerson(p.id); } },
					h('img', { src: p.avatar, alt: '', width: 38, height: 38 }),
					h('div', { class: 'who' }, h('b', null, p.name + (p.self ? ' (du)' : '')), h('small', null, label))
				)
			));
		});
		if (!el.peopleList.children.length) { el.peopleList.appendChild(h('li', { class: 'muted', style: 'padding:8px' }, 'Niemand gefunden.')); }
	}

	function presetLabel(id) {
		var p = S.rights.presets.filter(function (x) { return x.id === id; })[0];
		return p ? p.label : '';
	}

	function currentPreset() {
		var have = Array.from(S.draft).sort().join('|');
		var hit = S.rights.presets.filter(function (p) { return p.keys.slice().sort().join('|') === have; })[0];
		return hit ? hit.id : '';
	}

	function paintEditor() {
		var d = S.rights;
		var p = person();
		var ed = el.editor;
		ed.textContent = '';

		if (!p) { ed.appendChild(h('div', { class: 'card' }, 'Keine Person gewählt.')); return; }

		if (!S.draft) { S.draft = new Set(p.keys); }

		var idx = permIndex();
		var cur = p.full ? 'vollzugriff' : currentPreset();

		ed.appendChild(h('div', { class: 'card' },
			h('div', { class: 'editor-head' },
				h('img', { src: p.avatar, alt: '', width: 56, height: 56 }),
				h('div', { style: 'flex:1;min-width:0' },
					h('h3', null, p.name),
					h('div', { class: 'muted', style: 'font-size:13px' }, p.email),
					h('div', { style: 'display:flex;gap:6px;margin-top:6px;flex-wrap:wrap' },
						p.roles.map(function (r) { return h('span', { class: 'tag' }, 'WP: ' + r); }),
						p.shop ? h('span', { class: 'tag now' }, 'Shop-Rolle') : null,
						p.stored ? null : (p.full ? null : h('span', { class: 'tag', title: 'Noch nie in dieser Oberfläche eingerichtet – die Rechte stammen aus dem bisherigen Backend.' }, 'aus altem Backend'))
					)
				)
			),
			p.full
				? h('div', { class: 'notice warn', style: 'margin-top:14px' }, h('b', null, 'Vollzugriff. '), 'Diese Person darf alles, auch die Module hinter „Nur Vollzugriff“. Das lässt sich hier nicht beschneiden – so kann sich niemand aussperren.')
				: [
					h('div', { class: 'presets', role: 'group', 'aria-label': 'Vorlagen' },
						d.presets.map(function (pr) {
							return h('button', {
								class: 'chip', type: 'button', 'aria-pressed': cur === pr.id ? 'true' : 'false', title: pr.hint,
								onclick: function () { applyTarget(pr.keys, idx); paintEditor(); }
							}, pr.label);
						})
					),
					h('div', { class: 'preset-hint' },
						cur ? 'Vorlage „' + presetLabel(cur) + '“: ' + d.presets.filter(function (x) { return x.id === cur; })[0].hint
							: 'Individuell – weicht von allen Vorlagen ab. Vorlagen sind nur ein Startpunkt, alles bleibt einzeln änderbar.')
				]
		));

		// Erst das Ergebnis („So sieht … das ERP“), dann die Einzelrechte: Wer eine Vorlage wählt,
		// muss die rund 50 Schalter nicht ansehen. Weicht die Person von allen Vorlagen ab,
		// sind die Einzelrechte gleich offen.
		ed.appendChild(previewCard(p, idx));

		var total = 0;
		d.groups.forEach(function (g) { total += g.perms.filter(function (x) { return x.scope !== 'full'; }).length; });

		var adv = h('details', { class: 'adv' }, h('summary', null, 'Einzelrechte anpassen (' + total + ')'));
		if (S.adv || (!cur && !p.full)) { adv.setAttribute('open', ''); }
		adv.addEventListener('toggle', function () { S.adv = adv.open; });
		d.groups.forEach(function (g) { adv.appendChild(groupCard(g, p, idx)); });
		ed.appendChild(adv);

		if (!p.full) {
			var dirty = isDirty();
			var n = changeCount(p);
			var bar = h('div', { class: 'savebar', hidden: !dirty },
				h('div', { class: 'grow' }, n + (n === 1 ? ' Änderung' : ' Änderungen') + ' für ' + p.name.split(' ')[0] + ' – noch nicht gespeichert'),
				h('button', { class: 'btn', type: 'button', onclick: function () { S.draft = new Set(p.keys); paintEditor(); } }, 'Zurücksetzen'),
				h('button', { class: 'btn primary', type: 'button', id: 'save-rights', onclick: function (e) { save(p, e.target); } }, 'Speichern')
			);
			ed.appendChild(bar);
		}
	}

	function changeCount(p) {
		var a = new Set(p.keys);
		var n = 0;
		S.draft.forEach(function (k) { if (!a.has(k)) { n++; } });
		a.forEach(function (k) { if (!S.draft.has(k)) { n++; } });
		return n;
	}

	function scopeTag(def) {
		if (def.scope === 'page') { return h('span', { class: 'tag now', title: 'Schaltet die Seite frei; wird beim Öffnen geprüft.' }, 'Seite'); }
		if (def.scope === 'cap') { return h('span', { class: 'tag now', title: 'Wirkt auch innerhalb der Seiten (z. B. blendet Preise aus).' }, 'Wirkt in den Seiten'); }
		if (def.scope === 'phase2') { return h('span', { class: 'tag later', title: 'Wird gespeichert, aber erst von nativen ERP-Seiten durchgesetzt. Das bisherige Backend kann das nicht trennen.' }, 'Folgt'); }
		return h('span', { class: 'tag', title: 'Dieses Modul prüft noch das Sammelrecht. Nur Administratoren; wird in einer späteren Stufe aufgeteilt.' }, 'Nur Vollzugriff');
	}

	function groupCard(g, p, idx) {
		var grantable = g.perms.filter(function (x) { return x.scope !== 'full'; });
		var on = grantable.filter(function (x) { return p.full || S.draft.has(x.key); }).length;
		var movable = g.perms.filter(function (x) { return touchable(p, x.key, idx); });

		var head = h('header', { class: 'area-' + g.id },
			ico(g.icon), h('h3', null, g.title), h('span', { class: 'muted', style: 'font-size:13px' }, on + ' von ' + grantable.length)
		);

		if (movable.length) {
			head.appendChild(h('button', { class: 'chip', type: 'button', onclick: function () { movable.forEach(function (x) { setKey(x.key, true, idx); }); paintEditor(); } }, 'Alle'));
			head.appendChild(h('button', { class: 'chip', type: 'button', onclick: function () { movable.forEach(function (x) { setKey(x.key, false, idx); }); paintEditor(); } }, 'Keine'));
		}

		var card = h('div', { class: 'card pgroup area-' + g.id }, head);

		g.perms.forEach(function (def) {
			var can = touchable(p, def.key, idx);
			var checked = p.full || (def.scope !== 'full' && S.draft.has(def.key));
			var id = 'perm-' + def.key.replace(/\W/g, '-');
			var tags = [scopeTag(def)];

			if (def.scope !== 'full' && !def.mine && !p.full) { tags.push(h('span', { class: 'tag', title: 'Du hast dieses Recht selbst nicht und kannst es daher nicht vergeben.' }, 'Nicht vergebbar für dich')); }
			if (p.self && def.key === 'verwaltung.rechte') { tags.push(h('span', { class: 'tag', title: 'Du kannst dir das Recht nicht selbst entziehen.' }, 'Gesperrt für dich selbst')); }
			if (def.requires.length) {
				tags.push(h('span', { class: 'tag', title: 'Schaltet automatisch mit: ' + def.requires.map(function (k) { return idx[k].label; }).join(', ') }, 'braucht ' + def.requires.map(function (k) { return idx[k].label; }).join(', ')));
			}

			card.appendChild(h('div', { class: 'prow' + (def.requires.length ? ' dep' : '') + (!can && !p.full ? ' off' : '') },
				h('label', { class: 'switch', for: id },
					h('input', {
						type: 'checkbox', id: id, checked: checked, disabled: !can,
						onchange: function (e) { setKey(def.key, e.target.checked, idx); paintEditor(); var again = document.getElementById(id); if (again) { again.focus(); } }
					}),
					h('i')
				),
				h('div', { class: 'txt' }, h('label', { for: id }, h('b', null, def.label)), h('small', null, def.hint), h('div', { class: 'tags' }, tags))
			));
		});

		return card;
	}

	function previewCard(p, idx) {
		var has = function (perm) { return p.full || S.draft.has(perm); };
		var nav = S.rights.nav;
		var card = h('div', { class: 'card preview' }, h('h3', null, 'So sieht ' + p.name.split(' ')[0] + ' das ERP'));
		var shown = 0;

		S.rights.groups.forEach(function (g) {
			var items = nav.filter(function (n) { return n.area === g.id && has(n.perm); });
			if (!items.length) { return; }
			shown += items.length;
			card.appendChild(h('h4', null, g.title));
			card.appendChild(h('ul', null, items.map(function (n) { return h('li', null, h('span', { class: 'chip on' }, n.title)); })));
		});

		var actions = Object.keys(idx).filter(function (k) {
			return idx[k].scope !== 'page' && idx[k].scope !== 'full' && has(k);
		}).length;

		if (!shown) { card.appendChild(h('p', { class: 'muted' }, 'Kein Zugriff – ' + p.name.split(' ')[0] + ' sieht beim Öffnen von /erp nur einen Hinweis.')); }
		else {
			card.appendChild(h('p', { class: 'muted', style: 'font-size:13px;margin:12px 0 0' }, shown + (shown === 1 ? ' Seite' : ' Seiten') + (actions ? ', dazu ' + actions + ' Aktions- und Datenrechte' : '') + '.'));
		}

		return card;
	}

	function save(p, btn) {
		btn.disabled = true;
		api('users/' + p.id + '/permissions', { method: 'POST', body: { keys: Array.from(S.draft) } }).then(function (res) {
			p.keys = res.keys;
			p.preset = res.preset;
			p.stored = true;
			S.draft = new Set(res.keys);
			paintPeopleList();
			paintEditor();
			toast('Gespeichert');
		}).catch(function (e) {
			btn.disabled = false;
			toast(e.message, true);
		});
	}

	/* ---------- Scannen ---------- */

	var TYPES = { bin: 'Lagerplatz', article: 'Artikel', batch: 'Charge', component: 'Komponente', roll: 'Filamentrolle' };

	function can(key) {
		return S.boot.user.full || S.boot.perms.indexOf(key) > -1;
	}

	function stopCamera() {
		if (!camera) { return; }
		camera.stop = true;
		if (camera.stream) { camera.stream.getTracks().forEach(function (t) { t.stop(); }); }
		if (camera.box) { camera.box.remove(); }
		camera = null;
	}

	function loadScript(src) {
		return new Promise(function (resolve, reject) {
			if (window.jsQR) { return resolve(); }
			var s = document.createElement('script');
			s.src = src;
			s.onload = resolve;
			s.onerror = function () { reject(new Error('Scanner konnte nicht geladen werden.')); };
			document.head.appendChild(s);
		});
	}

	// Kamera starten; ruft onCode genau einmal mit dem gelesenen Code auf.
	function startCamera(host, onCode) {
		stopCamera();

		if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
			toast('Die Kamera ist hier nicht verfügbar (nur über https und mit Erlaubnis).', true);
			return;
		}

		var video = h('video', { class: 'cam', playsinline: '', muted: '' });
		var box = h('div', { class: 'cam-box' }, video,
			h('button', { class: 'btn', type: 'button', onclick: stopCamera }, 'Kamera aus'));
		host.appendChild(box);
		camera = { box: box, stop: false, stream: null };
		var mine = camera;

		var detector = 'BarcodeDetector' in window ? new window.BarcodeDetector() : null;
		var canvas = document.createElement('canvas');
		var ctx = canvas.getContext('2d', { willReadFrequently: true });

		navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false }).then(function (stream) {
			if (mine.stop) { stream.getTracks().forEach(function (t) { t.stop(); }); return null; }
			mine.stream = stream;
			video.srcObject = stream;
			return video.play().then(function () { return detector ? null : loadScript(C.jsqr); });
		}).then(function () {
			function tick() {
				if (mine.stop || camera !== mine) { return; }
				if (video.readyState < 2) { return requestAnimationFrame(tick); }

				var done = function (code) { stopCamera(); onCode(code); };

				if (detector) {
					detector.detect(video).then(function (found) {
						if (found.length) { done(found[0].rawValue); } else { requestAnimationFrame(tick); }
					}).catch(function () { requestAnimationFrame(tick); });
					return;
				}

				canvas.width = video.videoWidth;
				canvas.height = video.videoHeight;
				ctx.drawImage(video, 0, 0);
				var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
				var hit = window.jsQR(img.data, img.width, img.height);
				if (hit && hit.data) { done(hit.data); } else { requestAnimationFrame(tick); }
			}
			tick();
		}).catch(function (e) {
			stopCamera();
			toast(e && e.name === 'NotAllowedError' ? 'Kamerazugriff wurde nicht erlaubt.' : (e.message || 'Kamera nicht startbar.'), true);
		});
	}

	function viewScan() {
		el.view.appendChild(h('div', { class: 'page-head' }, h('div', null,
			h('h2', null, 'Scannen'),
			h('p', { class: 'muted', style: 'margin:4px 0 0' }, 'Etikett scannen oder Nummer eintippen – ein Handscanner schreibt direkt ins Feld.'))));

		var out = h('div', { 'aria-live': 'polite' });
		var camHost = h('div');
		var input = h('input', { class: 'field scan-input', type: 'text', placeholder: 'Code scannen oder eintippen …', 'aria-label': 'Code', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' });

		function scan(code) {
			code = String(code || '').trim();
			if (!code) { return; }
			input.value = '';
			out.textContent = '';

			// Etikett einer Platte: direkt zur Platte.
			var plate = code.match(/\/p\/(\d+)\/?$/) || code.match(/^LW16P:(\d+)$/i);
			if (plate) { location.hash = '#/platte/' + plate[1]; return; }
			out.appendChild(h('div', { class: 'card' }, 'Suche nach „' + code + '“ …'));

			api('scan?code=' + encodeURIComponent(code), { root: true, cache: true }).then(function (r) {
				showScan(out, r, scan);
			}).catch(function (e) {
				out.textContent = '';
				out.appendChild(h('div', { class: 'notice warn' }, e.status === 404 ? 'Zu „' + code + '“ gibt es nichts – weder Lagerplatz noch Artikel, Charge, Filamentrolle oder Komponente.' : e.message));
			}).then(function () { input.focus(); });
		}

		var form = h('form', { class: 'scan-form', onsubmit: function (e) { e.preventDefault(); scan(input.value); } },
			input,
			h('button', { class: 'btn primary', type: 'submit' }, 'Suchen'),
			h('button', { class: 'btn', type: 'button', onclick: function () { startCamera(camHost, scan); } }, 'Kamera')
		);

		el.view.appendChild(h('div', { class: 'card' }, form, camHost));
		el.view.appendChild(h('div', { style: 'margin-top:14px' }, out));
		input.focus();
	}

	function qty(n) {
		return new Intl.NumberFormat('de-DE', { maximumFractionDigits: 3 }).format(n);
	}

	// Filamentrolle: einsetzen, wiegen, leer melden. Ein Scan genügt, um sie aus dem Bestand zu nehmen.
	var ROLL_STATUS = { neu: 'Neu, ungeöffnet', in_benutzung: 'In Benutzung', leer: 'Leer' };

	function rollAction(roll, body, done) {
		return api('filament/rolle', { root: true, method: 'POST', body: Object.assign({ code: roll.code }, body) }).then(function (r) {
			toast(r.message);
			if (done) { done(r); }
		}).catch(function (e) { toast(e.message, true); });
	}

	// Spule öffnen und einem AMS-Fach zuordnen: Drucker und Fach wählen, ein Tippen genügt.
	function rollFach(roll, reload) {
		var box = h('div', { class: 'roll-fach' }, h('p', { class: 'muted small', style: 'margin:8px 0' }, 'AMS-Fächer werden geladen …'));
		api('material/ams').then(function (d) {
			box.textContent = '';
			var opts = [];
			d.printers.forEach(function (p) {
				p.slots.forEach(function (s) {
					opts.push({ p: p, s: s, text: p.name + ' · ' + s.label + ' · ' + (s.material ? s.material : 'leer') + (s.roll && s.roll.id !== roll.id ? ' (belegt: ' + s.roll.code + ')' : '') });
				});
			});
			if (!opts.length) { box.appendChild(h('p', { class: 'muted small' }, 'Kein AMS gemeldet – Fach lässt sich noch nicht zuordnen.')); return; }
			var sel = h('select', { class: 'field', 'aria-label': 'AMS-Fach für Spule ' + roll.code });
			var pick = -1;
			opts.forEach(function (o, i) {
				sel.appendChild(h('option', { value: String(i) }, o.text));
				if (roll.ams_printer && o.p.printer_id === roll.ams_printer && o.s.tray === roll.ams_tray_id) { pick = i; }
			});
			if (pick < 0) { opts.some(function (o, i) { if (!o.s.roll) { pick = i; return true; } return false; }); }
			sel.value = String(Math.max(pick, 0));
			var btn = h('button', { class: 'btn primary', type: 'button', onclick: function () {
				var o = opts[parseInt(sel.value, 10)];
				btn.disabled = true;
				api('material/spule-einlegen', { method: 'POST', body: { code: roll.code, printer_id: o.p.printer_id, tray: o.s.tray } }).then(function (r) {
					toast(r.message);
					reload(r);
				}).catch(function (e) { toast(e.message, true); btn.disabled = false; });
			} }, roll.status === 'neu' ? 'Spule öffnen und einsetzen' : 'In dieses Fach setzen');
			box.appendChild(h('div', { class: 'roll-weigh' }, sel, btn));
		}).catch(function (e) { box.textContent = ''; box.appendChild(h('p', { class: 'roll-rest warn' }, e.message)); });
		return box;
	}

	function rollPanel(roll, reload) {
		var info = h('div', { class: 'roll-info' },
			h('span', { class: 'tag' + (roll.status === 'in_benutzung' ? ' now' : (roll.status === 'leer' ? ' later' : '')) }, ROLL_STATUS[roll.status] || roll.status),
			roll.active ? h('span', { class: 'tag now' }, 'Aktiv') : null,
			h('span', null, [roll.color_label, roll.material].filter(Boolean).join(' ')),
			h('span', { class: 'muted' }, roll.code + (roll.location ? ' · ' + roll.location : '')));
		var bar = h('div', { class: 'roll-bar', role: 'img', 'aria-label': roll.percent + ' % übrig' }, h('i', { style: 'width:' + Math.max(0, Math.min(100, roll.percent)) + '%' }));
		var panel = h('div', { class: 'roll' }, info,
			h('p', { class: 'roll-rest' }, roll.status === 'leer' ? 'Aus dem Bestand genommen' + (roll.written_off_g !== null && roll.written_off_g !== undefined ? ' · Schwund ' + qty(roll.written_off_g) + ' g gegenüber den Druckjobs' : '') : [h('b', null, qty(roll.remaining_g) + ' g'), ' von ' + qty(roll.start_g) + ' g übrig (rechnerisch)']),
			roll.over_g > 0 ? h('p', { class: 'roll-rest warn' }, 'Mehr verbraucht als die Rolle hatte: ' + qty(roll.over_g) + ' g Differenz – bitte wiegen.') : null,
			roll.ams && roll.ams.warn ? h('p', { class: 'roll-rest warn' }, 'AMS zeigt ' + roll.ams.ams_pct + ' % (ca. ' + qty(roll.ams.ams_g) + ' g), rechnerisch ' + roll.ams.computed_pct + ' % – Abweichung ' + Math.abs(roll.ams.diff_pct) + ' Punkte. Bitte wiegen.') : null,
			roll.status === 'leer' ? null : bar);

		if (roll.status === 'leer') {
			panel.appendChild(h('div', { class: 'roll-actions' }, h('button', { class: 'btn', type: 'button', onclick: function (e) {
				e.target.disabled = true; rollAction(roll, { aktion: 'rueckgaengig' }, reload);
			} }, 'Rückgängig – Rolle ist doch nicht leer')));
			return panel;
		}

		var empty = h('button', { class: 'btn primary roll-empty', type: 'button', onclick: function (e) {
			if (!window.confirm('Rolle ' + roll.code + ' (' + roll.color_label + ') ist leer? Sie wird aus dem Bestand genommen.')) { return; }
			e.target.disabled = true;
			rollAction(roll, { aktion: 'leer' }, reload);
		} }, 'Rolle ist leer');
		var use = roll.status === 'neu' ? h('button', { class: 'btn', type: 'button', onclick: function (e) { e.target.disabled = true; rollAction(roll, { aktion: 'einsetzen' }, reload); } }, 'In Benutzung nehmen') : null;

		var gross = h('input', { class: 'field', type: 'number', min: '1', step: '1', inputmode: 'numeric', placeholder: 'Gewicht samt Spule (g)', 'aria-label': 'Gewicht in Gramm', style: 'max-width:200px' });
		var tare = h('input', { class: 'field', type: 'number', min: '0', step: '1', inputmode: 'numeric', value: String(roll.tare_g), 'aria-label': 'Gewicht der leeren Spule in Gramm', style: 'max-width:90px' });
		var weigh = h('form', { class: 'roll-weigh', onsubmit: function (e) {
			e.preventDefault();
			var g = parseFloat(gross.value);
			if (!(g > 0)) { toast('Bitte das Gewicht in Gramm eintragen.', true); return; }
			// Erst ein Vorschlag aus der Abweichung, gebucht wird nur nach Bestätigung.
			var body = { aktion: 'wiegen', gross_g: g, tare_g: parseFloat(tare.value) || 0 };
			api('filament/rolle', { root: true, method: 'POST', body: Object.assign({ code: roll.code }, body) }).then(function (r) {
				if (r.booked || !r.suggestion) { toast(r.message); reload(r); return; }
				if (!window.confirm(r.message)) { return; }
				rollAction(roll, Object.assign({ bestaetigen: 1 }, body), reload);
			}).catch(function (e2) { toast(e2.message, true); });
		} }, gross, h('label', { class: 'roll-tare' }, 'abzüglich leere Spule (g)', tare), h('button', { class: 'btn', type: 'submit' }, 'Wiegen'));

		var act = h('button', { class: 'btn', type: 'button', onclick: function (e) { e.target.disabled = true; rollAction(roll, { aktion: roll.active ? 'inaktiv' : 'aktiv' }, reload); } }, roll.active ? 'Nicht mehr aktiv' : 'Als aktiv setzen');
		panel.appendChild(h('div', { class: 'roll-actions' }, empty, use, act));
		panel.appendChild(h('h4', { style: 'margin:14px 0 4px;font-size:13px' }, 'AMS-Fach'));
		if (can('lager.material') && can('lager.buchen')) { panel.appendChild(rollFach(roll, reload)); }
		panel.appendChild(weigh);
		return panel;
	}

	function showScan(out, r, rescan) {
		out.textContent = '';
		var card = h('div', { class: 'card result' },
			h('span', { class: 'tag now' }, TYPES[r.type] || r.type),
			h('h3', { style: 'margin:6px 0 2px;font-size:20px' }, r.label || r.code),
			h('div', { class: 'muted', style: 'font-family:var(--font-mono);font-size:13px' }, r.code)
		);
		out.appendChild(card);

		var st = r.stock;
		var articleId = r.type === 'article' ? r.id : (r.type === 'batch' && r.extra ? r.extra.article_id : 0);

		if (r.type === 'bin' && st) {
			card.appendChild(st.length ? h('table', { class: 'list', style: 'margin-top:12px' },
				h('thead', null, h('tr', null, h('th', null, 'Artikel'), h('th', null, 'Farbe'), h('th', { class: 'num' }, 'Menge'))),
				h('tbody', null, st.map(function (x) { return h('tr', null, h('td', null, h('b', null, x.sku), h('div', { class: 'muted', style: 'font-size:12px' }, x.name)), h('td', null, x.color || '–'), h('td', { class: 'num' }, qty(x.qty))); }))
			) : h('p', { class: 'muted' }, 'Dieser Platz ist leer.'));
		}

		if (articleId && st) {
			card.appendChild(h('p', { style: 'margin:12px 0 4px' }, 'Gesamtbestand: ', h('b', null, qty(st.gesamt)), st.ohne_platz ? h('span', { class: 'muted' }, ' · davon ohne Platz: ' + qty(st.ohne_platz)) : null));
			if (st.bins.length) {
				card.appendChild(h('table', { class: 'list' },
					h('thead', null, h('tr', null, h('th', null, 'Platz'), h('th', null, 'Farbe'), h('th', { class: 'num' }, 'Menge'))),
					h('tbody', null, st.bins.map(function (x) { return h('tr', null, h('td', null, x.bin || '–'), h('td', null, x.color || '–'), h('td', { class: 'num' }, qty(x.qty))); }))
				));
			}
			card.appendChild(bookForm(articleId, st, r.code, rescan));
		}

		if (r.type === 'component') { card.appendChild(h('p', { class: 'muted' }, 'Komponenten werden unter „Material“ gepflegt.')); }

		if (r.type === 'roll' && r.extra) { card.appendChild(rollPanel(r.extra, function () { rescan(r.code); })); }

		// Wareneingang: Liegt zu diesem Teil eine offene Bestellung, genügt ein Tippen.
		if ((r.type === 'article' || r.type === 'component') && can('lager.einkauf')) {
			var incoming = h('div');
			card.appendChild(incoming);
			api('einkauf/offen?type=' + r.type + '&id=' + r.id).then(function (d) {
				if (!d.open.length) { return; }
				incoming.appendChild(h('h4', { style: 'margin:16px 0 8px;font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted)' }, 'Wareneingang'));
				d.open.forEach(function (p) {
					incoming.appendChild(h('div', { class: 'incoming', style: 'margin-bottom:8px' },
						h('b', null, 'Bestellt: ' + num(p.qty) + ' ' + p.unit + (p.supplier ? ' bei ' + p.supplier : '')),
						h('small', { class: p.late ? 'tag later' : 'muted' }, p.expected_on ? (p.late ? p.late + ' Tage überfällig' : 'erwartet ' + p.expected_on) : 'bestellt ' + p.ordered_on),
						d.receive ? receiveForm(p, function () { rescan(r.code); }) : h('small', { class: 'muted' }, 'Buchen darfst du nicht.')));
				});
			}).catch(function () { /* ohne Verbindung oder Recht: kein Wareneingang an dieser Stelle */ });
		}
	}

	function bookForm(articleId, st, code, rescan) {
		if (!can('lager.buchen')) {
			return h('p', { class: 'muted', style: 'font-size:13px;margin-top:12px' }, h('span', { class: 'tag' }, 'Nur ansehen'), ' Bestand buchen darfst du nicht.');
		}

		var amount = h('input', { class: 'field', type: 'number', step: 'any', inputmode: 'decimal', required: '', placeholder: 'z. B. 5 oder -2', 'aria-label': 'Menge' });
		var kind = h('select', { class: 'field', 'aria-label': 'Grund' },
			[['korrektur', 'Korrektur'], ['produktion', 'Produktion'], ['ausschuss', 'Ausschuss'], ['muster', 'Muster abgegeben'], ['retoure', 'Retoure']].map(function (o) { return h('option', { value: o[0] }, o[1]); }));
		var where = h('select', { class: 'field', 'aria-label': 'Platz' },
			st.bins.map(function (b) { return h('option', { value: b.bin_id + '|' + b.color }, (b.bin || 'Platz') + (b.color ? ' · ' + b.color : '') + ' (' + qty(b.qty) + ')'); }),
			h('option', { value: '0|' }, 'ohne Platz'));
		var note = h('input', { class: 'field', type: 'text', placeholder: 'Notiz (optional)', 'aria-label': 'Notiz' });

		return h('form', {
			class: 'book', onsubmit: function (e) {
				e.preventDefault();
				var q = parseFloat(String(amount.value).replace(',', '.'));
				if (!q) { toast('Bitte eine Menge ungleich 0 eintragen.', true); return; }
				var w = where.value.split('|');
				var btn = e.target.querySelector('button');
				btn.disabled = true;
				api('lager/bewegung', { root: true, method: 'POST', queue: true, body: { article_id: articleId, qty: q, movement_type: kind.value, bin_id: parseInt(w[0], 10) || 0, color: w[1] || '', note: note.value } }).then(function () {
					toast('Gebucht');
					rescan(code);
				}).catch(function (err) {
					btn.disabled = false;
					toast(err.message, true);
				});
			}
		},
		h('h4', { style: 'margin:16px 0 8px;font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted)' }, 'Bestand buchen'),
		h('div', { class: 'book-grid' }, amount, kind, where, note, h('button', { class: 'btn primary', type: 'submit' }, 'Buchen')),
		h('p', { class: 'muted', style: 'font-size:12.5px;margin:6px 0 0' }, 'Plus = Zugang, Minus = Abgang. Jede Buchung steht einzeln im Lagerjournal.'));
	}

	/* ---------- Picklisten ---------- */

	function viewPick() {
		el.view.appendChild(h('div', { class: 'page-head' }, h('div', null,
			h('h2', null, 'Picklisten'),
			h('p', { class: 'muted', style: 'margin:4px 0 0' }, 'Offene Listen abarbeiten: Position entnehmen oder den Artikel scannen.'))));

		var make = h('div');
		el.view.appendChild(make);
		var box = h('div');
		el.view.appendChild(box);
		var open = S.pickOpen || 0;

		function load() {
			return api('picklisten', { root: true, cache: true }).then(function (lists) { paint(lists); });
		}

		// Pickliste aus den offenen Bestellungen: nur für Personen mit dem Recht
		// (sonst antwortet die Vorschau mit 403 und der Block bleibt weg).
		function loadMake() {
			return api('picklisten/bestellungen').then(function (d) {
				make.textContent = '';
				// Listen entstehen je Bestellung von selbst. Der Block erscheint nur, wenn
				// eine offene Bestellung noch keine Liste hat (z. B. älter als die Automatik).
				if (!d.lines) { return; }
				var go = h('button', { class: 'btn primary', type: 'button' }, 'Fehlende Pickliste anlegen');
				go.addEventListener('click', function () {
					go.disabled = true;
					api('picklisten/erzeugen', { method: 'POST', body: {} }).then(function (r) {
						toast(r.message);
						S.pickOpen = r.id; open = r.id;
						return load().then(loadMake);
					}).catch(function (e) { go.disabled = false; toast(e.message, true); });
				});
				make.appendChild(h('div', { class: 'card', style: 'margin-bottom:14px' },
					h('h3', null, 'Bestellungen ohne Pickliste'),
					h('p', { class: 'muted' }, d.orders + ' offene Bestellung(en) mit ' + d.lines + ' Position(en) haben noch keine Liste. Neue Bestellungen bekommen ihre Liste automatisch, sobald sie bezahlt sind.'),
					go));
			}).catch(function () { make.textContent = ''; });
		}
		loadMake();

		var current = [];

		function pick(item, scanned) {
			return api('picklisten/position', { root: true, method: 'POST', queue: true, body: { item_id: item.id, qty: 0, scanned: scanned || '' } }).then(function (r) {
				if (r && r.queued) {
					// Ohne Verbindung: sofort in der Anzeige und im Zwischenspeicher abhaken.
					item.qty_picked = item.qty_required;
					item.done = true;
					current.forEach(function (l) { l.open = l.items.filter(function (i) { return !i.done; }).length; });
					cacheSet(true, 'picklisten', current);
					toast('Offline vorgemerkt');
					return paint(current);
				}
				toast(r.done ? 'Position vollständig' : 'Entnommen');
				return load();
			}).catch(function (e) { toast(e.message, true); });
		}

		// Eine Pickliste mit Scanfeld und Positionen. wide: Zweispalten-Ansicht (ohne „Alle Listen“, mit Tasten E, S, C).
		function drawList(list, host, wide) {
			var scanIn = h('input', { class: 'field scan-input', type: 'text', placeholder: 'Artikel scannen …', 'aria-label': 'Artikel scannen', autocomplete: 'off' });
			var camHost = h('div');

			function byScan(code) {
				code = String(code || '').trim();
				if (!code) { return; }
				scanIn.value = '';
				var value = code.replace(/^LW16A:/i, '').toUpperCase();
				var todo = list.items.filter(function (i) { return !i.done; });
				var hit = todo.filter(function (i) { return i.sku.toUpperCase() === value; })[0];

				if (hit) { return pick(hit, code); }

				// Fremde Barcodes (EAN) kennt nur der Server: Artikel auflösen.
				api('scan?code=' + encodeURIComponent(code), { root: true, cache: true }).then(function (r) {
					var match = todo.filter(function (i) { return i.item_type !== 'komponente' && r.type === 'article' && i.article_id === r.id; })[0];
					if (match) { return pick(match, code); }
					toast('„' + (r.label || code) + '“ gehört zu keiner offenen Position dieser Liste.', true);
				}).catch(function () { toast('Code nicht erkannt.', true); });
			}

			host.appendChild(h('div', { class: 'card' },
				h('div', { style: 'display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px' },
					wide ? null : h('button', { class: 'btn', type: 'button', 'data-tour': 'pick-zurueck', onclick: function () { open = 0; S.pickOpen = 0; paint(current); } }, '← Alle Listen'),
					h('h3', { style: 'margin:0' }, list.code),
					h('span', { class: 'muted' }, list.open + ' offen')
				),
				h('form', { class: 'scan-form', 'data-tour': 'pick-scan', onsubmit: function (e) { e.preventDefault(); byScan(scanIn.value); } },
					scanIn,
					h('button', { class: 'btn primary', type: 'submit' }, 'Abhaken'),
					h('button', { class: 'btn', type: 'button', onclick: function () { startCamera(camHost, byScan); } }, 'Kamera')
				),
				camHost
			));

			var items = list.items.slice().sort(function (a, b) { return (a.done - b.done) || a.bin.localeCompare(b.bin); });
			var rows = h('div', { class: 'picks' });
			items.forEach(function (i) {
				rows.appendChild(h('div', { class: 'pick' + (i.done ? ' done' : '') },
					h('div', { class: 'pick-bin', 'data-tour': i.done ? null : 'pick-platz' }, i.bin || '–'),
					h('div', { class: 'pick-txt' }, h('b', null, i.name || i.sku), h('small', null, i.sku + (i.color ? ' · ' + i.color : '') + (i.wc_order_id ? ' · Bestellung #' + i.wc_order_id : ''))),
					h('div', { class: 'pick-qty' }, qty(i.qty_picked) + ' / ' + qty(i.qty_required)),
					i.done ? h('span', { class: 'tag now' }, 'erledigt') : h('button', { class: 'btn primary', type: 'button', 'data-tour': 'pick-entnommen', onclick: function (e) { e.target.disabled = true; pick(i, ''); } }, 'Entnommen')
				));
			});
			host.appendChild(rows);

			if (wide) {
				var next = items.filter(function (i) { return !i.done; })[0];
				var acts = [];
				if (next) { acts.push(['E', 'Nächste entnommen', function () { pick(next, ''); }, true]); }
				acts.push(['S', 'Scannen', function () { scanIn.focus(); }]);
				acts.push(['C', 'Kamera', function () { startCamera(camHost, byScan); }]);
				host.insertBefore(actionKeys(host, acts), host.firstChild);
			}
		}

		var wideMq = window.matchMedia('(min-width: 1000px)');

		function paint(lists) {
			current = lists;
			box.textContent = '';

			if (!lists.length) {
				box.appendChild(h('div', { class: 'notice' }, 'Keine offenen Picklisten. Oben erzeugst du eine aus den offenen Bestellungen; Fertigungsaufträge legen ihre Liste selbst an.'));
				return;
			}

			// Ab 1000 px: links alle Listen, rechts die gewählte (J/K wählt; E entnimmt die nächste Position).
			if (wideMq.matches) {
				if (!lists.some(function (l) { return l.id === open; })) { open = lists[0].id; S.pickOpen = open; }
				var pane = h('div', { class: 'vk-split-detail' });
				var rowsEl = h('div', { class: 'rows' });
				lists.forEach(function (l) {
					var r = h('div', { class: 'row-card vk-c' + (l.id === open ? ' kb-sel' : ''), tabindex: '0', role: 'button', 'aria-label': 'Pickliste ' + l.code + ' öffnen' },
						h('div', { class: 'row-main' }, h('b', null, l.code), h('small', null, l.note || (l.items.length + ' Positionen'))),
						h('div', { class: 'row-num' }, l.open + ' / ' + l.items.length, h('small', { class: 'vk-st' }, l.open ? 'offen' : 'fertig')));
					function choose() {
						open = l.id; S.pickOpen = l.id;
						Array.prototype.forEach.call(r.parentNode.children, function (n) { n.classList.toggle('kb-sel', n === r); });
						pane.textContent = '';
						drawList(l, pane, true);
					}
					r.addEventListener('click', choose);
					r.addEventListener('kbsel', choose);
					r.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); choose(); } });
					rowsEl.appendChild(r);
				});
				box.appendChild(h('div', { class: 'vk-split' }, h('div', { class: 'vk-split-list' }, h('p', { class: 'muted vk-count' }, lists.length + (lists.length === 1 ? ' Pickliste' : ' Picklisten')), rowsEl), pane));
				drawList(lists.filter(function (l) { return l.id === open; })[0], pane, true);
				return;
			}

			var list = lists.filter(function (l) { return l.id === open; })[0];

			if (!list) {
				var grid = h('div', { class: 'grid cards', 'data-tour': 'pick-listen' });
				lists.forEach(function (l) {
					grid.appendChild(h('button', { class: 'link-card area-verkauf', type: 'button', 'data-tour': 'pick-liste', style: 'text-align:left;font:inherit;color:inherit;width:100%', onclick: function () { open = l.id; S.pickOpen = l.id; paint(lists); } },
						h('div', { class: 'badge-ico' }, ico('box')),
						h('div', null, h('b', null, l.code), h('span', { class: 'sub' }, l.open + ' von ' + l.items.length + ' Positionen offen' + (l.note ? ' · ' + l.note : '')))
					));
				});
				box.appendChild(grid);
				return;
			}

			drawList(list, box, false);
		}

		wideMq.addEventListener('change', function () { if (current.length && document.contains(box)) { paint(current); } });

		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		load().catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });

		// Mehrere Personen packen gleichzeitig: Stand alle 30 Sekunden auffrischen
		// (Live-Seite: Mindestabstand 20 statt 60 Sekunden).
		timers.push(poll(function () { load().catch(function () {}); }, 30000, true));
	}

	/* ---------- Druckfarm, Aufträge, Versand ---------- */

	function classicBtn(item) {
		return item.path ? h('a', { class: 'btn', href: C.adminUrl + item.path, target: '_blank', rel: 'noopener' }, ico('ext'), 'Klassische Ansicht') : null;
	}

	function pageHead(title, sub, right) {
		el.view.appendChild(h('div', { class: 'page-head' },
			h('div', null, h('h2', null, title), h('p', { class: 'muted', style: 'margin:4px 0 0' }, sub)),
			h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap' }, right)
		));
	}

	function ago(ts, now) {
		if (!ts) { return 'nie'; }
		var s = Math.max(0, (now || Math.floor(Date.now() / 1000)) - ts);
		if (s < 90) { return 'vor ' + s + ' s'; }
		if (s < 5400) { return 'vor ' + Math.round(s / 60) + ' min'; }
		return 'vor ' + Math.round(s / 3600) + ' h';
	}

	function farmCard(p, now, withLink) {
		var card = h('article', { class: 'printer st-' + p.status },
			h('header', null, h('h3', null, p.name), h('span', { class: 'pill st-' + p.status }, p.text)),
			p.model ? h('div', { class: 'muted', style: 'font-size:12.5px' }, p.model) : null
		);

		if (p.progress !== null) {
			card.appendChild(h('div', { class: 'bar', role: 'progressbar', 'aria-valuenow': p.progress, 'aria-valuemin': 0, 'aria-valuemax': 100, 'aria-label': 'Fortschritt ' + p.name }, h('i', { style: 'width:' + p.progress + '%' })));
			card.appendChild(h('div', { class: 'bar-txt' }, h('b', null, p.progress + ' %'), p.remaining !== null ? h('span', { class: 'muted' }, 'noch ' + p.remaining + ' min') : null));
		}

		if (p.nozzle !== null || p.bed !== null) {
			card.appendChild(h('div', { class: 'temps' }, 'Düse ' + (p.nozzle !== null ? Math.round(p.nozzle) : '–') + ' °C · Bett ' + (p.bed !== null ? Math.round(p.bed) : '–') + ' °C'));
		}

		if (p.trays.length) {
			card.appendChild(h('div', { class: 'trays' }, p.trays.map(function (tr) {
				return h('span', { class: 'tray', title: tr.material + (tr.remain !== null ? ' · ' + tr.remain + ' %' : '') },
					h('i', { style: 'background:' + tr.color }), tr.material, tr.remain !== null ? h('small', null, tr.remain + ' %') : null);
			})));
		}

		if (p.snapshot) { card.appendChild(h('img', { class: 'snap', src: p.snapshot, alt: 'Kamera-Standbild ' + p.name, loading: 'lazy' })); }
		if (p.error) { card.appendChild(h('div', { class: 'err' }, p.error)); }
		if (p.service && p.service.length) { card.appendChild(h('div', { class: 'svc' }, ico('refresh'), p.service.length === 1 ? p.service[0] : p.service.length + ' Wartungen fällig')); }

		card.appendChild(h('footer', null,
			h('span', null, p.queue + ' wartend'),
			h('span', { class: 'muted' }, 'Kontakt ' + ago(p.seen, now)),
			withLink ? h('a', { class: 'more-link', href: '#/drucker/' + encodeURIComponent(p.id) }, 'Akte', ico('chev')) : null
		));

		return card;
	}

	function viewFarm(item) {
		var kiosk = h('button', { class: 'btn', type: 'button', onclick: function () { el.app.classList.add('kiosk'); } }, 'Vollbild-Anzeige');
		pageHead('Drucker', 'Live-Stand aller Bambu-Drucker. Ein Klick auf „Akte“ zeigt Verlauf, Wartung und Verbindung.', [kiosk, classicBtn(item)]);

		var grid = h('div', { class: 'farm' });
		el.view.appendChild(grid);
		el.view.appendChild(h('button', { class: 'kiosk-exit btn', type: 'button', onclick: function () { el.app.classList.remove('kiosk'); } }, 'Anzeige beenden (Esc)'));

		function paint(d) {
			grid.textContent = '';
			if (!d.printers.length) { grid.appendChild(h('div', { class: 'notice' }, 'Noch kein Bambu-Drucker angelegt.')); return; }
			d.printers.forEach(function (p) { grid.appendChild(farmCard(p, d.now, true)); });
		}

		function load() { return api('druckfarm').then(paint); }
		load().catch(function (e) { grid.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		// Werkstatt-Monitor: jede Minute (bis 0.110.0 alle 5 Sekunden).
		timers.push(poll(function () { load().catch(function () {}); }, 60000));
	}

	var RUN_TEXT = { freigegeben: 'bereit', ruesten: 'rüsten', druckt: 'im Druck', zu_melden: 'zu melden', erledigt: 'erledigt', abgebrochen: 'abgebrochen' };

	function viewPrinterFile(id) {
		var f = findItem('druckfarm');
		setHead('Drucker', 'Produktion');
		if (f) { renderSub(f); }

		var box = h('div');
		el.view.appendChild(h('a', { class: 'btn back', href: '#/seite/druckfarm' }, ico('chev', 'flip'), 'Alle Drucker'));
		el.view.appendChild(box);

		function load() {
			return api('drucker/' + encodeURIComponent(id)).then(paint).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		function stat(label, value, sub) {
			return h('div', { class: 'tile' }, h('div', { class: 'lab' }, label), h('div', { class: 'val' }, value), sub ? h('div', { class: 'muted', style: 'font-size:12px' }, sub) : null);
		}

		function paint(d) {
			box.textContent = '';
			setHead(d.name, 'Drucker');

			var stats = h('div', { class: 'grid tiles', style: 'margin:14px 0' },
				stat('Diese Woche', d.week_h + ' h', 'Druckzeit gestempelt'),
				stat('Aktuell', d.current ? 'Platte ' + d.current.id : 'frei', d.current ? d.current.text : 'nichts eingeplant'),
				stat('Betriebsstunden', d.device ? d.device.hours + ' h' : '–', d.device ? 'Gerät ' + d.device.code : 'kein Gerät verknüpft'),
				stat('Wartung', d.service.length ? d.service.length + ' fällig' : 'in Ordnung', d.service.length ? '' : 'nichts überfällig')
			);

			var left = h('div', { class: 'file-col' });
			if (d.live && d.live.id) { left.appendChild(farmCard(d.live, d.now, false)); }
			if (d.current) { left.appendChild(h('a', { class: 'btn primary', href: '#/platte/' + d.current.id }, 'Platte ' + d.current.id + ' öffnen')); }

			var right = h('div', { class: 'file-col' });

			var service = h('div', { class: 'card' }, h('h3', null, 'Wartung'));
			if (d.service.length) {
				service.appendChild(h('ul', { class: 'bullets warn' }, d.service.map(function (s) { return h('li', null, s); })));
			} else {
				service.appendChild(h('p', { class: 'muted' }, 'Nichts überfällig.'));
			}
			if (d.log.length) {
				service.appendChild(h('table', { class: 'list' }, h('tbody', null, d.log.map(function (l) {
					return h('tr', null, h('td', null, l.on), h('td', null, l.type), h('td', null, l.part || l.note || ''));
				}))));
			}
			if (findItem('drucker')) { service.appendChild(h('a', { class: 'btn', href: '#/seite/drucker', style: 'margin-top:10px' }, 'Wartung erfassen')); }
			right.appendChild(service);

			var hist = h('div', { class: 'card' }, h('h3', null, 'Verlauf'));
			if (!d.history.length) { hist.appendChild(h('p', { class: 'muted' }, 'Noch keine Platte auf diesem Drucker.')); }
			else {
				hist.appendChild(h('table', { class: 'list' },
					h('thead', null, h('tr', null, h('th', null, 'Platte'), h('th', null, 'Inhalt'), h('th', { class: 'num' }, 'Soll'), h('th', { class: 'num' }, 'Ist'), h('th', null, ''))),
					h('tbody', null, d.history.map(function (r) {
						return h('tr', null,
							h('td', null, h('a', { href: '#/platte/' + r.id }, '#' + r.id), h('div', { class: 'muted', style: 'font-size:12px' }, r.when ? when(r.when) : '')),
							h('td', null, r.text),
							h('td', { class: 'num' }, r.plan ? minTxt(r.plan) : '–'),
							h('td', { class: 'num' }, r.actual !== null ? minTxt(r.actual) : '–'),
							h('td', null, h('span', { class: 'tag' + (r.status === 'erledigt' ? ' now' : '') }, RUN_TEXT[r.status] || r.status))
						);
					}))
				));
			}
			right.appendChild(hist);

			var free = h('div', { class: 'card' }, h('h3', null, 'Drucke ohne Auftrag'));
			if (!d.free || !d.free.length) {
				free.appendChild(h('p', { class: 'muted' }, 'Keine. Hier stehen Drucke aus Bambu-App oder Bambu Studio, zu denen keine Platte lief. Ihre Laufzeit zählt zu den Betriebsstunden.'));
			} else {
				free.appendChild(h('p', { class: 'muted small' }, 'Von der App oder von Hand gestartet, keine Platte dazu. Die Laufzeit zählt zu den Betriebsstunden.'));
				free.appendChild(h('table', { class: 'list' },
					h('thead', null, h('tr', null, h('th', null, 'Wann'), h('th', null, 'Datei'), h('th', { class: 'num' }, 'Dauer'), h('th', null, 'Ende'))),
					h('tbody', null, d.free.map(function (f) {
						return h('tr', null, h('td', null, when(f.ended)), h('td', null, f.file || '–'), h('td', { class: 'num' }, minTxt(f.minutes)), h('td', null, f.state === 'finish' ? 'fertig' : (f.state === 'failed' ? 'fehlgeschlagen' : f.state)));
					}))
				));
			}
			right.appendChild(free);

			var conn = h('div', { class: 'card' }, h('h3', null, 'Verbindung'));
			conn.appendChild(h('p', { class: d.linked ? 'muted' : '' }, d.linked ? 'Mit Gerät ' + d.device.code + ' verknüpft: Druckzeiten und Meldungen landen im Druckjournal.' : 'Mit keinem Gerät verknüpft. Ohne Verknüpfung lässt sich nichts ins Druckjournal buchen.'));
			if (findItem('bambu')) { conn.appendChild(h('a', { class: 'btn', href: '#/seite/bambu' }, 'Verbindung bearbeiten')); }
			right.appendChild(conn);

			box.appendChild(stats);
			box.appendChild(h('div', { class: 'file' }, left, right));
		}

		load();
		timers.push(poll(function () { load().catch(function () {}); }, 60000));
	}

	var ORDER_FILTERS = [['', 'Alle'], ['entwurf', 'Entwürfe'], ['bestaetigt', 'Bestätigt'], ['storniert', 'Storniert']];

	function viewOrders(item) {
		pageHead('Aufträge', 'Bestellungen im Betrieb – aus dem Shop und von Hand.', classicBtn(item));
		var filter = S.orderFilter || '';
		var chips = h('div', { class: 'presets' });
		var box = h('div');
		el.view.appendChild(chips);
		el.view.appendChild(box);

		function drawChips() {
			chips.textContent = '';
			ORDER_FILTERS.forEach(function (f) {
				chips.appendChild(h('button', { class: 'chip', type: 'button', 'aria-pressed': filter === f[0] ? 'true' : 'false', onclick: function () { filter = f[0]; S.orderFilter = f[0]; drawChips(); load(); } }, f[1]));
			});
		}

		function load() {
			box.textContent = '';
			box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
			return api('auftraege' + (filter ? '?status=' + filter : '')).then(function (d) { paint(d); }).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		function confirmOrder(o, btn) {
			if (!window.confirm('Entwurf bestätigen? Erst dadurch entstehen Lagerabgang und offener Posten.')) { return; }
			if (btn) { btn.disabled = true; }
			api('auftraege/' + o.id + '/bestaetigen', { method: 'POST' }).then(function (r) { toast(r.message); load(); }).catch(function (er) { if (btn) { btn.disabled = false; } toast(er.message, true); });
		}

		function cancelOrder(o, btn) {
			var why = window.prompt('Auftrag stornieren? Die Lagerabgänge werden zurückgebucht, bei Sets „aus Modulen“ die Module. Grund:');
			if (why === null) { return; }
			if (!why.trim()) { toast('Bitte einen Grund angeben.', true); return; }
			if (btn) { btn.disabled = true; }
			api('auftraege/' + o.id + '/stornieren', { method: 'POST', body: { reason: why } }).then(function (r) { toast(r.message); load(); }).catch(function (er) { if (btn) { btn.disabled = false; } toast(er.message, true); });
		}

		function invoiceNew(o) { UI.rechnung(UI).invoiceDialog(o.id, (o.contact || 'Auftrag #' + o.id) + ' · ' + money(o.value, 'EUR'), load); }

		// Was sich mit diesem Auftrag tun lässt (gilt für Zeile und Detail).
		function can(o, d) {
			return {
				confirm: o.status === 'entwurf' && d.confirm,
				cancel: o.manual && o.status !== 'storniert' && !o.invoice_number && d.confirm,
				invoice: o.manual && o.status === 'bestaetigt' && !!UI.rechnung
			};
		}

		function titleOf(o) { return o.contact || (o.wc ? 'Shop-Bestellung #' + o.wc : 'Auftrag #' + o.id); }

		function row(o, d) {
			var chip = o.status === 'entwurf' ? 'later' : (o.status === 'storniert' ? '' : 'now');
			var c = can(o, d);
			return h('div', { class: 'row-card' },
				h('div', { class: 'row-main' },
					h('b', null, titleOf(o)),
					h('small', null, '#' + o.id + (o.wc ? ' · Shop #' + o.wc : ' · manuell') + ' · ' + o.date)
				),
				h('div', { class: 'row-num' }, money(o.value, 'EUR')),
				h('div', { class: 'row-tags' },
					h('span', { class: 'tag ' + chip }, o.status),
					h('span', { class: 'tag' + (o.overdue ? ' later' : '') }, o.overdue ? 'Rechnung überfällig' : 'Rechnung ' + o.invoice)
				),
				o.manual && o.status === 'bestaetigt' && o.invoice_number ? h('span', { class: 'tag' }, 'Rechnung ' + o.invoice_number) : null,
				c.invoice ? (o.invoice_number
					? UI.rechnung(UI).buttons(o.id)
					: h('button', { class: 'btn', type: 'button', onclick: function () { invoiceNew(o); } }, 'Rechnung schreiben')) : null,
				c.cancel ? h('button', { class: 'btn', type: 'button', onclick: function (e) { cancelOrder(o, e.target); } }, 'Stornieren') : null,
				c.confirm ? h('button', { class: 'btn primary', type: 'button', onclick: function (e) { confirmOrder(o, e.target); } }, 'Bestätigen') : null
			);
		}

		// Ab 1000 px: links die Liste, rechts der gewählte Auftrag. J/K wählt; B, S, R, O handeln.
		var wideMq = window.matchMedia('(min-width: 1000px)');
		var lastData = null;
		var selId = 0;

		function detail(o, d, pane) {
			var c = can(o, d);
			var chip = o.status === 'entwurf' ? 'later' : (o.status === 'storniert' ? '' : 'now');
			pane.textContent = '';
			var acts = [];
			if (c.confirm) { acts.push(['B', 'Bestätigen', function () { confirmOrder(o); }, true]); }
			if (c.invoice && !o.invoice_number) { acts.push(['R', 'Rechnung schreiben', function () { invoiceNew(o); }]); }
			if (c.cancel) { acts.push(['S', 'Stornieren', function () { cancelOrder(o); }]); }
			if (o.wc) { acts.push(['O', 'Shop-Bestellung', function () { location.hash = '#/shop/' + o.wc; }]); }
			if (acts.length) { pane.appendChild(UI.actionKeys(pane, acts)); } else { pane._vkKeys = {}; }

			pane.appendChild(h('div', { class: 'page-head' },
				h('div', null, h('h2', null, titleOf(o)), h('p', { class: 'muted', style: 'margin:4px 0 0' }, 'Auftrag #' + o.id + (o.wc ? ' · Shop #' + o.wc : ' · manuell') + ' · ' + o.date)),
				h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap;align-items:center' },
					h('span', { class: 'tag ' + chip }, o.status),
					h('span', { class: 'tag' + (o.overdue ? ' later' : '') }, o.overdue ? 'Rechnung überfällig' : 'Rechnung ' + o.invoice))));

			var inv = c.invoice && o.invoice_number ? UI.rechnung(UI).buttons(o.id) : null;
			pane.appendChild(h('div', { class: 'card', style: 'margin-bottom:14px' },
				h('div', { class: 'kv' },
					h('span', null, 'Wert'), h('b', null, money(o.value, 'EUR')),
					h('span', null, 'Herkunft'), h('b', null, o.wc ? 'Shop-Bestellung #' + o.wc : 'von Hand erfasst'),
					h('span', null, 'Datum'), h('b', null, o.date),
					o.invoice_number ? h('span', null, 'Rechnung') : null, o.invoice_number ? h('b', null, o.invoice_number) : null),
				inv ? h('div', { style: 'margin-top:12px' }, inv) : null));

			// Shop-Aufträge: die Bestellung dazu (Positionen, Adressen, Erstatten) gleich mit.
			if (o.wc && UI.shopOrder) {
				var sub = h('div');
				pane.appendChild(sub);
				UI.shopOrder(UI, sub, o.wc, {});
			}
		}

		function crow(o, d, pane) {
			var chip = o.status === 'entwurf' ? 'later' : (o.status === 'storniert' ? '' : 'now');
			var r = h('div', { class: 'row-card vk-c' + (o.id === selId ? ' kb-sel' : ''), tabindex: '0', role: 'button', 'aria-label': titleOf(o) + ' öffnen' },
				h('div', { class: 'row-main' }, h('b', null, titleOf(o)), h('small', { class: 'tnum' }, '#' + o.id + ' · ' + o.date)),
				h('div', { class: 'row-num' }, money(o.value, 'EUR'), h('small', { class: 'vk-st' }, o.status + (o.overdue ? ' · überfällig' : ''))));
			function pick() {
				selId = o.id;
				Array.prototype.forEach.call(r.parentNode.children, function (n) { n.classList.toggle('kb-sel', n === r); });
				detail(o, d, pane);
			}
			r.addEventListener('click', pick);
			r.addEventListener('kbsel', pick);
			r.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); pick(); } });
			return r;
		}

		function paint(d) {
			lastData = d;
			box.textContent = '';
			if (!d.orders.length) { box.appendChild(h('div', { class: 'notice' }, 'Keine Aufträge in dieser Ansicht.')); return; }

			if (wideMq.matches) {
				var pane = h('div', { class: 'vk-split-detail' });
				var rowsEl = h('div', { class: 'rows' });
				if (!d.orders.some(function (o) { return o.id === selId; })) { selId = d.orders[0].id; }
				d.orders.forEach(function (o) { rowsEl.appendChild(crow(o, d, pane)); });
				box.appendChild(h('div', { class: 'vk-split' }, h('div', { class: 'vk-split-list' }, h('p', { class: 'muted vk-count' }, d.orders.length + ' Aufträge'), rowsEl), pane));
				detail(d.orders.filter(function (o) { return o.id === selId; })[0], d, pane);
				return;
			}

			box.appendChild(h('div', { class: 'rows' }, d.orders.map(function (o) { return row(o, d); })));
		}

		wideMq.addEventListener('change', function () { if (lastData && document.contains(box)) { paint(lastData); } });

		drawChips();
		load();
	}

	function shipDone(o, d, reload, btn) {
		if (!window.confirm('Als versendet melden?')) { return; }
		if (btn) { btn.disabled = true; }
		api('versand/' + o.id + '/versendet', { method: 'POST' })
			.then(function (r) { toast(r.message); reload(); })
			.catch(function (er) { if (btn) { btn.disabled = false; } toast(er.message, true); });
	}

	// Labels einer Bestellung: je Paket „Label öffnen“ und „Stornieren“ (eine Bestellung kann in mehreren Paketen gehen).
	function shipLabels(o, canLabel, reload) {
		var box = h('div', { class: 'ship-labels', style: 'display:grid;gap:6px;width:100%' });
		(o.labels || []).forEach(function (l, i) {
			var line = h('div', { class: 'label-area' },
				h('span', { style: 'font-family:var(--font-mono);font-size:13px' }, l.number),
				h('small', { class: 'muted' }, l.product + (l.weight ? ' · ' + l.weight + ' g' : '')),
				l.cost !== null && l.cost !== undefined ? h('small', { title: l.cost_note || '', style: 'font-weight:600' }, 'Porto ca. ' + money(l.cost, 'EUR') + ' netto') : (l.cost_note ? h('small', { class: 'muted', title: l.cost_note }, 'Porto: ' + l.cost_note) : null),
				h('a', { class: 'btn', href: l.pdf, target: '_blank', rel: 'noopener' }, 'Label ' + (o.labels.length > 1 ? (i + 1) + ' ' : '') + 'öffnen'));
			if (canLabel) { line.appendChild(shipVoid({ label: l }, reload)); }
			box.appendChild(line);
		});
		if ((o.labels || []).length > 1 && o.cost_total !== null && o.cost_total !== undefined) {
			box.appendChild(h('small', { style: 'font-weight:600' }, 'Porto gesamt ca. ' + money(o.cost_total, 'EUR') + ' netto'));
		}
		return box;
	}

	function shipLabelForm(o, dhl, canLabel, reload, extra) {
		if (!dhl.configured) { return null; }
		if (!canLabel) { return h('small', { class: 'muted' }, 'Label erzeugen darfst du nicht.'); }
		if (!o.suggested) { return null; }

		var product = h('select', { class: 'field', 'aria-label': 'Produkt' }, dhl.products.map(function (p) { return h('option', { value: p.id, selected: p.id === o.suggested.product }, p.label); }));
		var weight = h('input', { class: 'field', type: 'number', min: '1', step: '1', value: extra ? '' : String(o.suggested.weight || ''), placeholder: extra ? 'Gewicht' : '', 'aria-label': 'Gewicht in Gramm', style: 'max-width:110px' });
		var bulky = h('input', { type: 'checkbox', id: 'bulky-' + o.id + (extra ? '-2' : '') });

		return h('form', {
			class: 'label-area', 'data-tour': extra ? null : 'versand-label', onsubmit: function (e) {
				e.preventDefault();
				var btn = e.target.querySelector('button[type=submit]');
				btn.disabled = true;
				if (extra && !(parseFloat(weight.value) > 0)) { btn.disabled = false; toast('Bitte das Gewicht dieses Pakets in Gramm angeben.', true); return; }
				api('versand/' + o.id + '/label', { method: 'POST', body: { product: product.value, weight_g: parseFloat(weight.value) || 0, bulky: bulky.checked, weiteres: !!extra } })
					.then(function (r) { toast(r.message); reload(); })
					.catch(function (er) { btn.disabled = false; toast(er.message, true); });
			}
		}, product, weight, h('small', null, 'g'), h('label', { class: 'chk', for: 'bulky-' + o.id + (extra ? '-2' : '') }, bulky, ' sperrig'), h('button', { class: 'btn' + (extra ? '' : ' primary'), type: 'submit' }, extra ? 'Weiteres Label erzeugen' : 'Label erzeugen'));
	}

	// Kommissionieren: Positionen per Scan abgleichen; erst wenn alles da ist, geht „Kommissioniert“.
	function pickPanel(o, reload) {
		var card = h('div', { class: 'card' }, h('h3', null, 'Kommissionieren'),
			h('p', { class: 'muted', style: 'margin:4px 0 10px' }, 'Artikelcode jeder Position scannen oder eintippen – ein Handscanner schreibt direkt ins Feld. Positionen ohne Code hakst du von Hand ab. Danach die Beileger abhaken.'));
		var out = h('div', { 'aria-live': 'polite', style: 'margin:8px 0' });
		var camHost = h('div');
		var input = h('input', { class: 'field scan-input', type: 'text', 'data-tour': 'kommi-scan', placeholder: 'Code scannen oder eintippen …', 'aria-label': 'Code', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' });
		var list = h('div', { class: 'pick-list' });
		var ins = h('div', { class: 'pick-list', style: 'margin-top:12px', 'data-tour': 'kommi-beileger' });
		var done = h('button', { class: 'bigbtn go', type: 'button', 'data-tour': 'kommi-fertig', disabled: !o.picked, onclick: function (e) {
			e.target.disabled = true;
			api('versand/' + o.id + '/kommissioniert', { method: 'POST' })
				.then(function (r) { toast(r.message); reload(); })
				.catch(function (er) { e.target.disabled = false; toast(er.message, true); });
		} }, 'Kommissioniert ✓');

		function paintList() {
			list.textContent = '';
			o.items.forEach(function (it) {
				var full = it.scanned >= it.qty;
				var line = h('div', { class: 'pick-line' + (full ? ' done' : '') },
					h('span', { class: 'pick-qty' }, it.scanned + ' / ' + it.qty),
					h('div', { class: 'pick-txt', style: 'flex:1;min-width:0' }, h('b', null, it.name), it.sku ? h('small', null, it.sku) : null));
				if (full) { line.appendChild(h('span', { class: 'tag now' }, 'ok')); }
				else if (!it.scannable) {
					line.appendChild(h('button', { class: 'btn', type: 'button', onclick: function () { send({ item_id: it.id }); } }, 'Abhaken'));
				}
				list.appendChild(line);
			});
			done.disabled = !o.picked;
		}

		// Beileger: Pflicht-Zeilen müssen abgehakt sein, sonst geht „Kommissioniert“ nicht.
		function paintIns() {
			ins.textContent = '';
			if (!(o.beilagen || []).length) { return; }
			ins.appendChild(h('h4', { style: 'margin:0 0 6px' }, 'Beileger'));
			o.beilagen.forEach(function (b) {
				var cb = h('input', { type: 'checkbox', checked: !!b.checked, id: 'bl-' + b.id, style: 'width:22px;height:22px' });
				cb.onchange = function () {
					cb.disabled = true;
					api('versand/' + o.id + '/beilage', { method: 'POST', body: { id_beilage: b.id, checked: cb.checked } })
						.then(function (r) { o.beilagen = r.beilagen; o.picked = r.picked; paintIns(); done.disabled = !o.picked; })
						.catch(function (er) { cb.disabled = false; cb.checked = !cb.checked; toast(er.message, true); });
				};
				var txt = h('div', { class: 'pick-txt', style: 'flex:1;min-width:0' },
					h('b', null, (b.qty > 1 ? b.qty + '× ' : '') + b.name + (b.required ? '' : ' (freiwillig)')));
				if (b.code) {
					txt.appendChild(o.code
						? h('small', null, 'Freunde-werben-Freunde-Code: ', h('b', { style: 'font-family:var(--font-mono);font-size:18px;letter-spacing:.06em' }, o.code))
						: h('small', null, 'Keine E-Mail-Adresse an der Bestellung: kein Freunde-werben-Freunde-Code'));
				}
				ins.appendChild(h('label', { class: 'pick-line' + (b.checked ? ' done' : ''), for: 'bl-' + b.id, style: 'cursor:pointer' }, cb, txt));
			});
		}

		function send(body) {
			return api('versand/' + o.id + '/scan', { method: 'POST', body: body }).then(function (r) {
				r.items.forEach(function (n) { o.items.forEach(function (it) { if (it.id === n.id) { it.scanned = n.scanned; } }); });
				o.picked = r.picked;
				out.textContent = '';
				out.appendChild(h('div', { class: 'notice' + (r.result === 'ok' ? '' : ' warn') }, r.message));
				paintList();
			}).catch(function (er) { toast(er.message, true); }).then(function () { input.value = ''; input.focus(); });
		}

		function scan(code) {
			code = String(code || '').trim();
			if (code) { send({ code: code }); }
		}

		card.appendChild(h('form', { class: 'scan-form', onsubmit: function (e) { e.preventDefault(); scan(input.value); } },
			input,
			h('button', { class: 'btn primary', type: 'submit' }, 'Prüfen'),
			h('button', { class: 'btn', type: 'button', onclick: function () { startCamera(camHost, function (c) { scan(c); }); } }, 'Kamera')));
		card.appendChild(camHost);
		card.appendChild(out);
		card.appendChild(list);
		card.appendChild(ins);
		card.appendChild(h('div', { class: 'ship-actions', style: 'margin-top:12px' }, done));
		paintList();
		paintIns();
		setTimeout(function () { input.focus(); }, 0);
		return card;
	}

	// Label woanders gekauft (zum Beispiel im Portal): Sendungsnummer von Hand eintragen.
	function shipManualNumber(o, reload) {
		var input = h('input', { class: 'field', type: 'text', placeholder: 'Sendungsnummer', 'aria-label': 'Sendungsnummer eines anderswo gekauften Labels', autocomplete: 'off', style: 'max-width:240px' });
		return h('form', { class: 'label-area', onsubmit: function (e) {
			e.preventDefault();
			var btn = e.target.querySelector('button[type=submit]');
			btn.disabled = true;
			api('versand/' + o.id + '/sendungsnummer', { method: 'POST', body: { nummer: input.value } })
				.then(function (r) { toast(r.message); reload(); })
				.catch(function (er) { btn.disabled = false; toast(er.message, true); });
		} }, h('small', { class: 'muted', style: 'width:100%' }, 'Label woanders gekauft? Nummer eintragen, der Kunde sieht sie im Konto:'), input, h('button', { class: 'btn', type: 'submit' }, 'Eintragen'));
	}

	function shipVoid(o, reload) {
		return h('button', {
			class: 'btn', type: 'button', style: 'color:var(--error)',
			onclick: function (e) {
				if (!window.confirm('Label stornieren? Die Frankierung wird dann nicht berechnet.')) { return; }
				var btn = e.target;
				btn.disabled = true;
				api('versand/label/' + o.label.id + '/storno', { method: 'POST' }).then(function (r) { toast(r.message); reload(); }).catch(function (er) {
					btn.disabled = false;
					toast(er.message, true);
					// Bei der DHL nicht stornierbar: das Label nur im ERP ausblenden, damit ein neues entstehen kann.
					if (!btn.parentNode.querySelector('.hide-label')) {
						btn.parentNode.insertBefore(h('button', {
							class: 'btn hide-label', type: 'button',
							onclick: function (e2) {
								if (!window.confirm('Label nur im ERP ausblenden? Bei der DHL bleibt es gültig und wird dort NICHT storniert. Nur ausblenden, wenn das Paket nicht mit diesem Label verschickt wird oder schon ein neues Label entsteht.')) { return; }
								e2.target.disabled = true;
								api('versand/label/' + o.label.id + '/ausblenden', { method: 'POST' }).then(function (r) { toast(r.message); reload(); }).catch(function (er2) { e2.target.disabled = false; toast(er2.message, true); });
							}
						}, 'Im ERP ausblenden'), btn.nextSibling);
					}
				});
			}
		}, 'Stornieren');
	}

	var SHIP_COLS = [['pick', 'Zu kommissionieren'], ['pack', 'Zu packen'], ['send', 'Gepackt – zu versenden'], ['done', 'Heute versendet']];

	// Stapel: Labels in „Zu packen“ bzw. alle Karten „Gepackt“ als versendet – je Bestellung derselbe Weg wie der Einzelknopf.
	function shipBatchButton(stage, list, d, reload) {
		var n, text, ask, path;
		if (stage === 'pack') {
			if (!d.dhl.configured || !d.label) { return null; }
			n = list.filter(function (o) { return o.suggested && o.suggested.weight > 0; }).length;
			if (n < 2) { return null; }
			text = 'Alle ' + n + ' Labels erzeugen';
			ask = n + ' DHL-Labels mit dem vorgeschlagenen Produkt und Gewicht erzeugen? Jedes Label kostet Porto.';
			path = 'versand/stapel/labels';
		} else if (stage === 'send') {
			n = list.length;
			if (n < 2) { return null; }
			text = 'Alle ' + n + ' versendet ✓';
			ask = n + ' Bestellungen als versendet melden? Der Lagerabgang wird gebucht, die Kunden bekommen ihre Sendungsnummer per Mail.';
			path = 'versand/stapel/versendet';
		} else {
			return null;
		}
		return h('button', {
			class: 'btn primary', type: 'button', style: 'width:100%;margin:0 0 8px',
			onclick: function (e) {
				if (!window.confirm(ask)) { return; }
				e.target.disabled = true;
				e.target.textContent = 'Läuft …';
				api(path, { method: 'POST' })
					.then(function (r) { toast(r.message, !!(r.fehler && r.fehler.length)); reload(); })
					.catch(function (er) { toast(er.message, true); reload(); });
			}
		}, text);
	}

	function viewPickingRoute(host, ids, close) {
		var path = 'versand/lagergang?orders=' + ids.join(',');
		var panel = h('div', { class: 'card', style: 'margin-bottom:14px' });
		host.prepend(panel);

		function refresh() {
			return api(path).then(paint).catch(function (e) {
				panel.textContent = '';
				panel.appendChild(h('button', { class: 'btn', type: 'button', onclick: refresh }, 'Erneut laden'));
				panel.appendChild(h('button', { class: 'btn', type: 'button', onclick: close }, 'Zum Versand'));
				panel.appendChild(h('p', { class: 'notice warn' }, e.message));
			});
		}

		function paint(route) {
			panel.textContent = '';
			panel.appendChild(h('button', { class: 'btn', type: 'button', onclick: close }, 'Zum Versand'));
			panel.appendChild(h('h3', null, 'Gemeinsamer Lagergang'));
			var current = route.rows[0];
			if (current) {
				var input = h('input', { class: 'field scan-input', autocomplete: 'off', placeholder: 'Artikel scannen', 'aria-label': 'Artikel scannen' });
				var button = h('button', { class: 'btn primary', type: 'submit' }, current.codes.length ? 'Scan bestätigen' : 'Entnahme bestätigen');
				var message = h('p', { role: 'status' });
				panel.appendChild(h('p', { class: 'muted' }, 'Ware je Bestellung in einen eigenen Behälter legen.'));
				panel.appendChild(h('p', null, h('b', null, current.bin || 'Lagerplatz prüfen'), ' · ' + current.name + (current.color ? ' · ' + current.color : '') + ' · Bestellung #' + current.order_number + ' · ' + current.scanned + ' / ' + current.qty));
				panel.appendChild(h('form', { class: 'scan-form', onsubmit: function (e) {
					e.preventDefault();
					if (button.disabled || (current.codes.length && !input.value.trim())) { return; }
					button.disabled = true;
					var body = current.codes.length ? { code: input.value, target: current.id } : { item_id: current.id };
					api('versand/' + current.order_id + '/scan', { method: 'POST', body: body })
						.then(function (r) {
							if (r.result !== 'ok') { throw new Error(r.message); }
							return refresh();
						}).catch(function (error) {
							message.textContent = error.message;
							button.disabled = false;
							if (current.codes.length) { input.select(); }
						});
				} }, current.codes.length ? input : null, button));
				panel.appendChild(message);
				if (route.rows.length > 1) {
					var rest = h('details', null, h('summary', null, (route.rows.length - 1) + ' weitere Positionen'));
					route.rows.slice(1).forEach(function (row) {
						rest.appendChild(h('p', null, (row.bin || 'Lagerplatz prüfen') + ' · ' + row.name + (row.color ? ' · ' + row.color : '') + ' · #' + row.order_number + ' · ' + (row.qty - row.scanned) + ' offen'));
					});
					panel.appendChild(rest);
				}
				if (current.codes.length) { input.focus(); }
			} else {
				panel.appendChild(h('p', null, 'Keine weiteren Positionen für diesen Lagergang.'));
			}
			route.orders.forEach(function (order) {
				var text = order.short ? 'Fehlbestand klären' : (order.remaining ? (order.individual ? 'Im Auftrag weiter prüfen' : '') : 'Beileger prüfen und abschließen');
				if (!text) { return; }
				panel.appendChild(h('p', null, h('a', { class: 'btn', href: (order.short ? '#/prozess/order/' : '#/bestellung/') + order.id }, '#' + order.number + ' · ' + text)));
			});
		}

		refresh();
	}

	function viewShipping(item, focus) {
		var beilBtn = h('button', { class: 'btn', type: 'button', onclick: function () { if (UI.beilagenEditor) { UI.beilagenEditor(UI, load); } } }, 'Beileger');
		var priceBtn = can('finanzen.kosten') ? h('button', { class: 'btn', type: 'button', onclick: function () { if (UI.versandpreise) { UI.versandpreise(UI, load); } } }, 'Versandpreise') : null;
		var testBtn = h('button', { class: 'btn', type: 'button', onclick: function (e) {
			e.target.disabled = true;
			api('versand/dhl-test', { method: 'POST' })
				.then(function (r) { e.target.disabled = false; toast(r.message); })
				.catch(function (er) { e.target.disabled = false; toast(er.message, true); });
		} }, 'DHL-Zugang prüfen');
		pageHead('Versand', 'Kommissionieren, Packen, Label, Versendet – beim Kommissionieren geht der Bestand ab.', h('div', { class: 'label-area' }, testBtn, priceBtn, beilBtn, classicBtn(item)));
		el.view.classList.add('broad');
		var box = h('div');
		el.view.appendChild(box);

		var shipPage = 1;

		function load() {
			return api('versand?page=' + shipPage).then(paint).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		var selected = new Set();

		function card(o, d) {
			var actions = h('div', { class: 'ship-actions' });

			if (o.stage === 'pick') {
				var select = h('input', { type: 'checkbox', checked: selected.has(o.id) ? 'checked' : null, onchange: function (e) {
					if (e.target.checked && selected.size >= 30) {
						e.target.checked = false;
						toast('Pro Lagergang sind bis zu 30 Bestellungen möglich.', true);
						return;
					}
					if (e.target.checked) { selected.add(o.id); } else { selected.delete(o.id); }
				} });
				actions.appendChild(h('label', null, select, ' Für Lagergang'));
				actions.appendChild(h('a', { class: 'btn primary', href: '#/bestellung/' + o.id, 'data-tour': 'versand-kommissionieren' }, 'Kommissionieren ▶'));
			} else if (o.stage === 'pack') {
				var form = shipLabelForm(o, d.dhl, d.label, load);
				if (form) { actions.appendChild(form); }
				if (o.label) { actions.appendChild(shipLabels(o, d.label, load)); }
				actions.appendChild(h('a', { class: 'btn primary', href: '#/bestellung/' + o.id }, 'Packliste öffnen'));
			} else if (o.stage === 'send') {
				actions.appendChild(h('button', { class: 'btn primary', type: 'button', 'data-tour': 'versand-fertig', onclick: function (e) { shipDone(o, d, load, e.target); } }, 'Versendet ✓'));
				actions.appendChild(shipLabels(o, d.label, load));
				var more = shipLabelForm(o, d.dhl, d.label, load, !!o.label);
				if (!o.label) { actions.appendChild(shipManualNumber(o, load)); }
				if (more) { actions.appendChild(more); }
			}

			if (o.stage !== 'done') { actions.appendChild(h('a', { class: 'btn', href: o.slip, target: '_blank', rel: 'noopener', 'data-tour': 'versand-lieferschein' }, 'Lieferschein')); }

			return h('div', { class: 'row-card ship' },
				h('a', { class: 'row-main', href: '#/bestellung/' + o.id, style: 'color:inherit;text-decoration:none' },
					h('b', null, '#' + o.number + ' · ' + o.name),
					h('small', null, o.place + (o.ts ? ' · ' + new Date(o.ts * 1000).toLocaleDateString('de-DE') : '')),
					h('small', null, o.content)
				),
				o.tracking ? h('div', { class: 'ship-track' }, h('span', { style: 'font-family:var(--font-mono);font-size:13px' }, [o.tracking].concat(o.tracking_more || []).join(' · ')), o.tstatus ? h('small', { class: 'muted' }, ' ' + o.tstatus) : null) : null,
				actions
			);
		}

		function shipCols() {
			return SHIP_COLS.filter(function (c) { return focus === 'pick' ? c[0] === 'pick' : (focus === 'packen' ? c[0] === 'pack' || c[0] === 'send' : true); });
		}

		function routeBtn(list) {
			return h('button', { class: 'btn primary', type: 'button', onclick: function () {
				var ids = list.filter(function (order) { return selected.has(order.id); }).map(function (order) { return order.id; });
				if (!ids.length) { toast('Wähle die Bestellungen für den Lagergang aus.', true); return; }
				box.textContent = '';
				viewPickingRoute(box, ids, load);
			} }, 'Lagergang starten');
		}

		// Ab 1000 px: links alle Bestellungen nach Schritt, rechts die gewählte mit ihren Aktionen.
		var wideMq = window.matchMedia('(min-width: 1000px)');
		var lastShip = null;
		var selShip = 0;

		function shipDetail(o, d, pane, group) {
			pane.textContent = '';
			var acts = [];
			if (o.stage === 'pick') {
				acts.push(['K', 'Kommissionieren', function () { location.hash = '#/bestellung/' + o.id; }, true]);
				acts.push(['M', selected.has(o.id) ? 'Aus Lagergang nehmen' : 'Für Lagergang', function () {
					if (selected.has(o.id)) { selected.delete(o.id); }
					else if (selected.size >= 30) { toast('Pro Lagergang sind bis zu 30 Bestellungen möglich.', true); return; }
					else { selected.add(o.id); }
					shipDetail(o, d, pane, group);
					var mark = box.querySelector('.vk-c[data-id="' + o.id + '"] .vk-st');
					if (mark) { mark.textContent = selected.has(o.id) ? 'Lagergang' : ''; }
				}]);
				acts.push(['R', 'Lagergang starten', function () { routeBtn(group).click(); }]);
			} else if (o.stage === 'pack') {
				acts.push(['P', 'Packliste öffnen', function () { location.hash = '#/bestellung/' + o.id; }, true]);
			} else if (o.stage === 'send') {
				acts.push(['V', 'Versendet', function () { shipDone(o, d, load, null); }, true]);
			}
			if (o.stage !== 'done' && o.slip) { acts.push(['D', 'Lieferschein', function () { window.open(o.slip, '_blank', 'noopener'); }]); }
			if (acts.length) { pane.appendChild(actionKeys(pane, acts)); } else { pane._vkKeys = {}; }
			pane.appendChild(card(o, d));
		}

		function paintSplit(d) {
			var cols = shipCols();
			var all = [];
			cols.forEach(function (c) { d.orders.forEach(function (o) { if (o.stage === c[0]) { all.push(o); } }); });
			if (!all.some(function (o) { return o.id === selShip; })) { selShip = all.length ? all[0].id : 0; }

			var pane = h('div', { class: 'vk-split-detail' });
			var listEl = h('div', { class: 'vk-split-list' });
			var groups = {};
			cols.forEach(function (c) {
				var list = d.orders.filter(function (o) { return o.stage === c[0]; });
				groups[c[0]] = list;
				listEl.appendChild(h('h3', { class: 'vk-grp' }, c[1], ' ', h('span', { class: 'count' }, String(list.length))));
				if (c[0] === 'pick' && list.length) { listEl.appendChild(h('div', { class: 'vk-grp-act' }, routeBtn(list))); }
				var batch = shipBatchButton(c[0], list, d, load);
				if (batch) { listEl.appendChild(h('div', { class: 'vk-grp-act' }, batch)); }
				if (!list.length) { listEl.appendChild(h('div', { class: 'muted vk-empty' }, c[0] === 'done' ? 'Noch nichts versendet.' : 'Nichts offen.')); }
				var rowsEl = h('div', { class: 'rows' });
				list.forEach(function (o) {
					var r = h('div', { class: 'row-card vk-c' + (o.id === selShip ? ' kb-sel' : ''), 'data-id': o.id, tabindex: '0', role: 'button', 'aria-label': 'Bestellung ' + o.number + ' öffnen' },
						h('div', { class: 'row-main' }, h('b', null, '#' + o.number + ' · ' + o.name), h('small', null, o.place || o.content || '')),
						h('div', { class: 'row-num' }, h('small', { class: 'vk-st' }, selected.has(o.id) ? 'Lagergang' : '')));
					function choose() {
						selShip = o.id;
						Array.prototype.forEach.call(listEl.querySelectorAll('.vk-c'), function (n) { n.classList.toggle('kb-sel', n === r); });
						shipDetail(o, d, pane, groups[o.stage]);
					}
					r.addEventListener('click', choose);
					r.addEventListener('kbsel', choose);
					r.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); choose(); } });
					rowsEl.appendChild(r);
				});
				listEl.appendChild(rowsEl);
			});
			box.appendChild(h('div', { class: 'vk-split' }, listEl, pane));
			var cur = all.filter(function (o) { return o.id === selShip; })[0];
			if (cur) { shipDetail(cur, d, pane, groups[cur.stage]); }
		}

		wideMq.addEventListener('change', function () { if (lastShip && document.contains(box)) { paint(lastShip); } });

		function paint(d) {
			lastShip = d;
			box.textContent = '';
			if (d.dhl.sandbox) { box.appendChild(h('div', { class: 'notice warn', style: 'margin-bottom:12px' }, 'DHL-Sandbox aktiv: Die Labels sehen echt aus, sind aber keine gültige Frankierung.')); }

			if (d.kpi && d.kpi.open > 0) {
				box.appendChild(h('p', { class: 'muted', style: 'margin-bottom:12px' },
					d.kpi.open + ' offen' + (d.kpi.oldest_ts ? ' · ältester wartet ' + d.kpi.oldest_days + ' Tage' : '') + (d.kpi.overdue ? ' · ' + d.kpi.overdue + ' überfällig' : '')));
			}
			if (d.paging && d.paging.pages > 1) {
				box.appendChild(h('p', null,
					h('button', { class: 'btn', type: 'button', disabled: shipPage <= 1 ? 'disabled' : null, onclick: function () { shipPage--; load(); } }, '‹ Zurück'),
					' Seite ' + d.paging.page + ' von ' + d.paging.pages + ' ',
					h('button', { class: 'btn', type: 'button', disabled: shipPage >= d.paging.pages ? 'disabled' : null, onclick: function () { shipPage++; load(); } }, 'Weiter ›')));
			}

			if (wideMq.matches) { paintSplit(d); return; }

			var board = h('div', { class: 'board ship-board', 'data-tour': 'versand-board' });
			if (focus) { box.appendChild(h('a', { class: 'btn', href: '#/seite/versand' }, 'Alle Versandschritte')); }
			SHIP_COLS.filter(function (c) { return focus === 'pick' ? c[0] === 'pick' : (focus === 'packen' ? c[0] === 'pack' || c[0] === 'send' : true); }).forEach(function (c) {
				var list = d.orders.filter(function (o) { return o.stage === c[0]; });
				var col = h('section', { class: 'col' }, h('h3', null, c[1], ' ', h('span', { class: 'count' }, String(list.length))));
				if (c[0] === 'pick' && list.length) { col.appendChild(routeBtn(list)); }
				var batch = shipBatchButton(c[0], list, d, load);
				if (batch) { col.appendChild(batch); }
				if (!list.length) { col.appendChild(h('div', { class: 'muted', style: 'padding:8px 2px' }, c[0] === 'done' ? 'Noch nichts versendet.' : 'Nichts offen.')); }
				list.forEach(function (o) { col.appendChild(card(o, d)); });
				board.appendChild(col);
			});
			box.appendChild(board);
		}

		load();
	}

	function viewProcess(kind, id) {
		setHead('Vorgang', 'Arbeitsablauf');
		var box = h('div');
		var path = 'prozess/' + kind + '/' + id;
		var labels = { pick: 'Zu kommissionieren', pack: 'Zu packen', send: 'Gepackt', done: 'Versendet', blocked: 'Zurzeit gesperrt' };
		var cases = { offen: 'Offen', in_arbeit: 'In Arbeit', erledigt: 'Erledigt' };
		el.view.appendChild(box);

		function submit(button, data, message) {
			button.disabled = true;
			api(path, { method: 'POST', body: data }).then(function () { toast(message); load(); })
				.catch(function (error) { button.disabled = false; toast(error.message, true); });
		}

		function load() {
			api(path).then(paint).catch(function (error) {
				box.textContent = '';
				box.appendChild(h('div', { class: 'notice warn' }, error.message));
			});
		}

		function paint(data) {
			box.textContent = '';
			setHead(data.context.title, 'Arbeitsablauf');
			var next = data.order && data.order.action ? data.order.action : 'Zum Vorgang';
			if (data.order && data.order.shortages.length) { next = 'Bestellung prüfen'; }
			box.appendChild(h('div', { class: 'card' }, h('h2', null, data.context.title),
				data.order ? h('p', { class: 'muted' }, (data.order.state_label || labels[data.order.stage]) + (data.order.assigned_to ? ' · ' + data.order.assigned_to + (data.order.assigned_at ? ' seit ' + data.order.assigned_at : '') : '')) : null,
				data.order && data.order.next_step ? h('p', null, 'Nächster Schritt: ' + data.order.next_step) : null,
				h('a', { class: 'btn primary', href: data.context.href }, next)));

			if (data.order) {
				var o = data.order;
				var act = function (verb, body, message) {
					return function (e) {
						e.currentTarget.disabled = true;
						api('auftrag/' + id + '/' + verb, { method: 'POST', body: body || {} })
							.then(function () { toast(message); load(); })
							.catch(function (error) { e.currentTarget.disabled = false; toast(error.message, true); });
					};
				};
				var flowCard = h('div', { class: 'card' }, h('h3', null, 'Ablauf'));
				if (o.can_claim) {
					flowCard.appendChild(h('button', { type: 'button', class: 'btn primary', onclick: act('uebernehmen', {}, 'Auftrag übernommen') }, 'Übernehmen'));
				}
				if (o.assigned_to && (o.assigned_me || can('verkauf.versand'))) {
					flowCard.appendChild(h('button', { type: 'button', class: 'btn', onclick: act('freigeben', {}, 'Zurückgegeben') }, 'Zurückgeben'));
				}
				if (o.state === 'wartet_teile' && o.teile && o.teile.length) {
					flowCard.appendChild(h('p', null, 'Dieser Auftrag wartet auf Teile. Nichts zu tun, bis sie eintreffen; dann wird er automatisch pickbereit.'));
					var tt = h('tbody');
					o.teile.forEach(function (t) {
						tt.appendChild(h('tr', { class: t.quelle === 'keine' ? 'warn' : '' }, h('td', null, qty(t.missing) + ' × ' + t.name + (t.color ? ' ' + t.color : '')), h('td', null, t.text), h('td', { class: 'muted' }, t.label || '')));
					});
					flowCard.appendChild(h('table', { class: 'tbl' }, tt));
				}
				if (o.state === 'klaeren') {
					flowCard.appendChild(h('div', { class: 'notice warn' }, o.klaeren || 'Unbezahlte Vorkasse abgelaufen'));
					if (o.klaeren) {
						flowCard.appendChild(h('button', { type: 'button', class: 'btn primary', onclick: act('geklaert', {}, 'Erledigt') }, o.state_label === 'Klären' && /zurücklegen/i.test(o.klaeren) ? 'Ware zurückgelegt' : 'Geklärt'));
					}
				}
				if (o.state === 'montage') {
					flowCard.appendChild(h('p', null, 'Montage und Prüfung vor dem Versand.'));
					flowCard.appendChild(h('button', { type: 'button', class: 'btn primary', onclick: act('montage', { aktion: 'erledigt' }, 'Montage bestätigt') }, 'Montage/Prüfung erledigt'));
					flowCard.appendChild(h('button', { type: 'button', class: 'btn', onclick: act('montage', { aktion: 'abschalten' }, 'Für diesen Auftrag abgeschaltet') }, 'Für diesen Auftrag abschalten'));
				}
				if (o.label_fehler && o.state === 'label_fehler') {
					flowCard.appendChild(h('div', { class: 'notice warn' }, 'DHL: ' + o.label_fehler));
				}
				if (o.versand && (o.state === 'versandbereit' || o.state === 'label_fehler')) {
					var vs = o.versand;
					var selArt = h('select', null);
					Object.keys(vs.produkte).forEach(function (k) { selArt.appendChild(h('option', { value: k, selected: k === vs.versandart }, vs.produkte[k])); });
					var selKarton = h('select', null, h('option', { value: '' }, 'ohne Karton'));
					vs.kartons.forEach(function (k) { selKarton.appendChild(h('option', { value: k, selected: k === vs.karton }, k)); });
					var gew = h('input', { type: 'number', min: '1', value: String(vs.gewicht_g) });
					flowCard.appendChild(h('p', { class: 'muted small' }, 'Versandart, Karton und Gewicht sind vorbelegt und änderbar.'));
					flowCard.appendChild(h('label', null, 'Versandart ', selArt));
					flowCard.appendChild(h('label', null, ' Karton ', selKarton));
					flowCard.appendChild(h('label', null, ' Gewicht (g) ', gew));
					flowCard.appendChild(h('button', { type: 'button', class: 'btn primary', onclick: function (e) {
						e.currentTarget.disabled = true;
						api('auftrag/' + id + '/versand-vorbereiten', { method: 'POST', body: { versandart: selArt.value, karton: selKarton.value, gewicht_g: parseInt(gew.value, 10) || 0 } })
							.then(function (r) { toast(r.message); load(); })
							.catch(function (error) { toast(error.message, true); load(); });
					} }, 'Versand vorbereiten (Label erzeugen)'));
				}
				if (o.state === 'label_unklar') {
					flowCard.appendChild(h('p', null, 'Die Antwort der DHL fehlte. Neues Label ist gesperrt, bis abgeglichen ist.'));
					flowCard.appendChild(h('button', { type: 'button', class: 'btn primary', onclick: function (e) {
						e.currentTarget.disabled = true;
						api('auftrag/' + id + '/abgleichen', { method: 'POST', body: {} })
							.then(function (r) { toast(r.message); load(); })
							.catch(function (error) { toast(error.message, true); load(); });
					} }, 'Mit DHL abgleichen'));
				}
				if (o.state === 'wartet_uebergabe') {
					flowCard.appendChild(h('button', { type: 'button', class: 'btn primary', onclick: act('versendet', {}, 'Als versendet markiert') }, 'Als versendet markieren'));
				}
				if (o.montage_off) {
					flowCard.appendChild(h('button', { type: 'button', class: 'btn', onclick: act('montage', { aktion: 'einschalten' }, 'Montage wieder verlangt') }, 'Montage wieder verlangen'));
				}
				if (['wartet_teile', 'neu', 'pickbereit', 'wartet_zahlung'].indexOf(o.state) >= 0) {
					flowCard.appendChild(h('button', { type: 'button', class: 'btn', onclick: act('vorziehen', { an: !o.pull }, o.pull ? 'Wieder eingereiht' : 'Vorgezogen') }, o.pull ? 'Nicht mehr vorziehen' : 'Vorziehen'));
				}
				box.appendChild(flowCard);

				// Zukauf: welche Bestellung, welcher Termin, welche Teilmengen kamen.
				if (o.bestellungen && o.bestellungen.length) {
					var bc = h('div', { class: 'card' }, h('h3', null, 'Lieferantenbestellungen für diesen Auftrag'));
					o.bestellungen.forEach(function (b) {
						var kopf = '#' + b.id + ' · ' + b.label + (b.supplier ? ' · ' + b.supplier : '') + ' · bestellt ' + qty(b.qty) + ', da ' + qty(b.received) + (b.remaining ? ', offen ' + qty(b.remaining) : '');
						bc.appendChild(h('p', null, kopf));
						if (b.status === 'bestellt') {
							bc.appendChild(h('p', { class: b.late ? 'notice warn' : 'muted small' }, b.expected_on ? (b.late ? 'Seit ' + b.late + ' Tag(en) überfällig – erwartet war ' + b.expected_on : 'Erwartet am ' + b.expected_on) : 'Noch kein Liefertermin eingetragen'));
						}
						b.eingaenge.forEach(function (e) { bc.appendChild(h('p', { class: 'muted small' }, 'Teileingang ' + e.received_on + ': ' + qty(e.qty))); });
					});
					box.appendChild(bc);
				}

				// Teillieferung (Ausnahme): zweites Label, Lagerabgang nur für das Versendete.
				var tv = o.teilversand;
				if (tv && (tv.moeglich || tv.sendungen.length)) {
					var tc = h('details', { class: 'card' }, h('summary', null, 'Teilweise versenden'));
					tc.appendChild(h('p', { class: 'muted small' }, 'Nur als Ausnahme. Gewählte Positionen gehen mit eigenem Label hinaus; der Rest bleibt reserviert und offen. Der Auftrag ist erst abgeschlossen, wenn alles versendet ist; die Rechnung kommt dann einmal für den ganzen Auftrag.'));
					tv.sendungen.forEach(function (sd) { tc.appendChild(h('p', null, sd.am + ': ' + sd.positionen + (sd.sendung ? ' · Sendung ' + sd.sendung : '') + ' · ' + sd.gewicht_g + ' g')); });
					if (tv.moeglich) {
						var felder = {};
						var tt2 = h('tbody');
						tv.zeilen.forEach(function (z) {
							if (!z.rest) { return; }
							felder[z.id] = h('input', { type: 'number', min: '0', max: String(z.rest), step: '1', value: '0', style: 'width:4.5em', 'aria-label': 'Menge ' + z.name });
							tt2.appendChild(h('tr', null, h('td', null, z.name), h('td', null, 'offen ' + qty(z.rest)), h('td', null, felder[z.id])));
						});
						tc.appendChild(h('table', { class: 'tbl' }, tt2));
						var tg = h('input', { type: 'number', min: '1', placeholder: 'g', style: 'width:6em', 'aria-label': 'Gewicht dieses Pakets in Gramm' });
						tc.appendChild(h('label', null, 'Gewicht dieses Pakets (g) ', tg));
						tc.appendChild(h('button', { type: 'button', class: 'btn', onclick: function (e) {
							var pos = {};
							Object.keys(felder).forEach(function (k) { pos[k] = felder[k].value; });
							if (!window.confirm('Die gewählten Positionen jetzt teilweise versenden (Label wird erzeugt, Lagerabgang gebucht)?')) { return; }
							e.currentTarget.disabled = true;
							api('auftrag/' + id + '/teilversand', { method: 'POST', body: { positionen: pos, gewicht_g: parseInt(tg.value, 10) || 0 } })
								.then(function (r) { toast(r.message); load(); })
								.catch(function (error) { e.target.disabled = false; toast(error.message, true); });
						} }, 'Teilweise versenden'));
					}
					box.appendChild(tc);
				}

				// Retoure: je Position prüfen, zurück ins Lager oder Ausschuss.
				var rt = o.retoure;
				if (rt && (rt.moeglich || rt.faelle.length)) {
					var rc = h('details', { class: 'card' }, h('summary', null, 'Retoure erfassen'));
					rt.faelle.forEach(function (f) { rc.appendChild(h('p', { class: 'muted small' }, f.nummer + ' · ' + f.text)); });
					if (rt.moeglich) {
						var rf = {};
						var rb = h('tbody');
						rt.zeilen.forEach(function (z) {
							var q = h('input', { type: 'number', min: '0', max: String(z.max), step: '1', value: '0', style: 'width:4.5em', 'aria-label': 'Menge ' + z.name });
							var bf = h('select', null, Object.keys(rt.befunde).map(function (k) { return h('option', { value: k }, rt.befunde[k]); }));
							rf[z.id] = { q: q, bf: bf };
							rb.appendChild(h('tr', null, h('td', null, z.name), h('td', null, 'max. ' + qty(z.max)), h('td', null, q), h('td', null, bf)));
						});
						rc.appendChild(h('table', { class: 'tbl' }, rb));
						var grund = h('select', null, Object.keys(rt.gruende).map(function (k) { return h('option', { value: k }, rt.gruende[k]); }));
						var rn = h('input', { class: 'field', maxlength: 500, placeholder: 'Anmerkung', 'aria-label': 'Anmerkung' });
						rc.appendChild(h('label', null, 'Grund ', grund));
						rc.appendChild(rn);
						rc.appendChild(h('button', { type: 'button', class: 'btn', onclick: function (e) {
							var pos = {};
							Object.keys(rf).forEach(function (k) { pos[k] = { qty: rf[k].q.value, befund: rf[k].bf.value }; });
							e.currentTarget.disabled = true;
							api('auftrag/' + id + '/retoure', { method: 'POST', body: { positionen: pos, grund: grund.value, note: rn.value } })
								.then(function (r) { toast(r.message); load(); })
								.catch(function (error) { e.target.disabled = false; toast(error.message, true); });
						} }, 'Retoure buchen'));
					}
					box.appendChild(rc);
				}

				if (o.pickliste && o.pickliste.length) {
					var pl = h('div', { class: 'card' }, h('h3', null, 'Pickliste'),
						h('p', { class: 'muted small' }, 'Soll, gepickt und Rest je Position. Gescannt wird im Versand oder am Handy.'));
					var tb = h('tbody');
					var istFelder = {};
					o.pickliste.forEach(function (z) {
						var cells = [h('td', null, z.name), h('td', null, 'Soll ' + z.soll), h('td', null, 'gepickt ' + z.gepickt), h('td', null, z.fertig ? 'fertig' : 'Rest ' + z.rest)];
						if (o.can_fehlmenge) {
							istFelder[z.id] = h('input', { type: 'number', min: '0', max: String(z.soll), value: String(z.soll), style: 'width:4.5em', title: 'Gefunden (Ist)' });
							cells.push(h('td', null, h('label', { class: 'small' }, 'Ist ', istFelder[z.id])));
						}
						tb.appendChild(h('tr', null, cells));
					});
					pl.appendChild(h('table', { class: 'tbl' }, tb));
					if (o.can_fehlmenge) {
						pl.appendChild(h('button', { type: 'button', class: 'btn', onclick: function (e) {
							var ist = {};
							o.pickliste.forEach(function (z) { ist[z.id] = parseFloat(istFelder[z.id].value); });
							e.currentTarget.disabled = true;
							api('auftrag/' + id + '/fehlmenge', { method: 'POST', body: { ist: ist } })
								.then(function (r) { toast(r.message); load(); })
								.catch(function (error) { e.target.disabled = false; toast(error.message, true); });
						} }, 'Fehlmenge melden (Ist kleiner als Soll)'));
					}
					box.appendChild(pl);
				}
			}

			if (data.order) {
				var order = data.order;
				var parts = h('div', { class: 'card' }, h('h3', null, 'Bestellte Positionen'));
				order.items.forEach(function (item) { parts.appendChild(h('p', null, qty(item.qty) + ' × ' + item.name)); });
				box.appendChild(parts);
				if (order.assessed) {
					var shortages = h('div', { class: 'card' }, h('h3', null, 'Bestandslage'),
						h('p', { class: 'muted small' }, 'Reservierte Mengen bleiben diesem Auftrag zugeordnet. Neue Ware deckt offene Mengen nach Bestellreihenfolge.'));
					order.shortages.forEach(function (item) {
						var row = h('div', null, h('p', null, qty(item.missing) + ' × ' + item.name + ' fehlen' + (item.color ? ' · ' + item.color : '') + ' · physisch ' + qty(item.physical) + ' / reserviert ' + qty(item.reserved) + ' / frei ' + qty(item.free)));
						item.links.forEach(function (link) { row.appendChild(h('a', { class: 'btn', href: link.href }, link.title)); });
						shortages.appendChild(row);
					});
					order.available.forEach(function (item) { shortages.appendChild(h('p', { class: 'muted' }, qty(item.qty) + ' × ' + item.name + ' reserviert' + (item.color ? ' · ' + item.color : '') + ' · physisch ' + qty(item.physical) + ' / reserviert ' + qty(item.reserved) + ' / frei ' + qty(item.free))); });
					order.unmapped.forEach(function (name) { shortages.appendChild(h('p', { class: 'muted' }, 'Zuordnung prüfen: ' + name)); });
					if (!order.shortages.length && !order.unmapped.length) { shortages.appendChild(h('p', null, 'Für diese Bestellung ist aktuell kein Fehlbestand erkennbar.')); }
					box.appendChild(shortages);
				} else if (order.stage === 'pick') {
					box.appendChild(h('p', { class: 'muted' }, 'Der ERP-Bestand ist für diese Bestellung nicht als Grundlage eingerichtet.'));
				}
			}
			if (data.purchase) {
				box.appendChild(h('div', { class: 'card' }, h('h3', null, 'Lieferstand'),
					h('p', null, 'Bestellt ' + qty(data.purchase.qty) + ' · Eingegangen ' + qty(data.purchase.received) + ' · Offen ' + qty(data.purchase.remaining)),
					data.purchase.expected ? h('p', { class: 'muted' }, 'Erwartet: ' + data.purchase.expected) : null));
			}

			var panel = h('div', { class: 'card' }, h('h3', null, 'Klärfälle'));
			if (!data.cases.length) { panel.appendChild(h('p', { class: 'muted' }, 'Zu diesem Vorgang gibt es noch keinen Klärfall.')); }
			data.cases.forEach(function (entry) {
				var row = h('div', { class: 'row-card' },
					h('b', null, data.reasons[entry.reason] || entry.reason),
					h('p', { class: 'muted small' }, (cases[entry.status] || entry.status) + ' · ' + (entry.owner || 'Ohne Zuständigkeit')),
					h('p', null, entry.note),
					entry.resolution ? h('p', null, 'Lösung: ' + entry.resolution) : null);
				if (entry.editable) {
					if (entry.status === 'erledigt') {
						row.appendChild(h('button', { type: 'button', class: 'btn', onclick: function (e) {
							submit(e.currentTarget, { action: 'reopen', case_id: entry.id }, 'Klärfall wieder geöffnet');
						} }, 'Wieder öffnen'));
					} else {
						if (entry.status === 'offen') {
							row.appendChild(h('button', { type: 'button', class: 'btn', onclick: function (e) {
								submit(e.currentTarget, { action: 'claim', case_id: entry.id }, 'Klärfall übernommen');
							} }, 'Übernehmen'));
						}
						var resolution = h('input', { class: 'field', maxlength: 1500, 'aria-label': 'Lösung', placeholder: 'Was wurde geklärt?' });
						row.appendChild(h('div', { class: 'label-area' }, resolution, h('button', { type: 'button', class: 'btn', onclick: function (e) {
							if (!resolution.value.trim()) { toast('Bitte die Lösung festhalten.', true); return; }
							submit(e.currentTarget, { action: 'resolve', case_id: entry.id, note: resolution.value }, 'Klärfall erledigt');
						} }, 'Erledigen')));
					}
				}
				panel.appendChild(row);
			});
			var reason = h('select', { class: 'field', 'aria-label': 'Grund des Klärfalls' }, Object.keys(data.reasons).map(function (key) {
				return h('option', { value: key }, data.reasons[key]);
			}));
			var note = h('textarea', { class: 'field', maxlength: 1500, 'aria-label': 'Was muss geklärt werden?', placeholder: 'Was muss geklärt werden?' });
			panel.appendChild(h('div', { class: 'label-area' }, reason, note, h('button', { type: 'button', class: 'btn primary', onclick: function (e) {
				if (!note.value.trim()) { toast('Bitte kurz beschreiben, was fehlt.', true); return; }
				submit(e.currentTarget, { action: 'add', reason: reason.value, note: note.value }, 'Klärfall angelegt');
			} }, 'Klärfall anlegen')));
			box.appendChild(panel);
		}
		load();
	}

	function viewShipOrder(id) {
		setHead('Bestellung', 'Verkauf');
		var sf = findItem('versand');
		if (sf) { renderSub(sf); }
		var box = h('div', { class: 'run' });
		el.view.appendChild(box);

		function load() {
			return api('versand/' + id).then(paint).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		// Geschäftskunde: zur Akte springen, zuordnen oder lösen.
		function contactLink(cu) {
			if (!can('verkauf.kontakte')) { return null; }
			var box = h('div', { style: 'margin-top:10px;display:grid;gap:8px' });
			function link(contactId) {
				return api('versand/' + id + '/kontakt', { method: 'POST', body: { contact_id: contactId } })
					.then(function (r) { toast(r.message); load(); })
					.catch(function (er) { toast(er.message, true); });
			}
			if (cu.contact) {
				box.appendChild(h('div', { class: 'label-area' },
					h('a', { class: 'btn primary', href: '#/kontakt/' + cu.contact.id }, 'Zur Akte: ' + cu.contact.company),
					h('button', { class: 'btn', type: 'button', onclick: function () { if (window.confirm('Zuordnung lösen? Die Bestellung zählt dann nicht mehr in der Akte.')) { link(0); } } }, 'Zuordnung lösen')));
				return box;
			}
			(cu.suggest || []).forEach(function (s) {
				box.appendChild(h('button', { class: 'btn', type: 'button', onclick: function (e) { e.target.disabled = true; link(s.id); } },
					'Zu „' + s.company + '“ zuordnen (' + (s.why === 'email' ? 'gleiche E-Mail' : 'gleiche Firma') + ')'));
			});
			if (!(cu.suggest || []).length) { box.appendChild(h('small', { class: 'muted' }, 'Kein Kontakt mit dieser E-Mail oder Firma gefunden. Lege den Kontakt unter Verkauf → Kunden an, danach lässt sich die Bestellung zuordnen.')); }
			return box;
		}

		function paint(o) {
			box.textContent = '';
			box.appendChild(h('div', { class: 'card' },
				h('h2', null, '#' + o.number + ' · ' + o.name),
				h('div', null, o.address.map(function (l) { return h('div', null, l); })),
				o.note ? h('div', { class: 'notice', style: 'margin-top:10px' }, 'Kundenhinweis: ' + o.note) : null
			));

			if (o.stage === 'pick') {
				box.appendChild(pickPanel(o, load));
			} else if (o.stage === 'pack') {
				var list = h('div', { class: 'card' }, h('h3', null, 'Packliste'));
				o.items.forEach(function (it, i) {
					var cb = h('input', { type: 'checkbox', id: 'pk-' + i });
					list.appendChild(h('label', { class: 'chk', for: 'pk-' + i, style: 'display:flex;gap:12px;padding:10px 0' },
						cb, h('b', null, it.qty + '×'), it.name, it.sku ? h('small', { class: 'muted' }, it.sku) : null));
				});
				var confirmPacked = h('button', { class: 'btn primary', type: 'button', disabled: o.items.length > 0, onclick: function () {
					confirmPacked.disabled = true;
					api('versand/' + o.id + '/gepackt', { method: 'POST' }).then(function (r) { toast(r.message); load(); })
						.catch(function (error) { confirmPacked.disabled = false; toast(error.message, true); });
				} }, 'Gepackt bestätigen');
				list.addEventListener('change', function () { confirmPacked.disabled = !!list.querySelector('input:not(:checked)'); });
				list.appendChild(confirmPacked);
				box.appendChild(list);
			} else if (o.stage === 'send') {
				box.appendChild(h('div', { class: 'notice' }, 'Packliste geprüft · Paket gepackt'));
				box.appendChild(h('button', { class: 'btn', type: 'button', onclick: function (e) {
					var button = e.currentTarget;
					button.disabled = true;
					api('versand/' + o.id + '/gepackt', { method: 'POST', body: { reopen: true } }).then(function (r) { toast(r.message); load(); })
						.catch(function (error) { button.disabled = false; toast(error.message, true); });
				} }, 'Packliste erneut prüfen'));
			}

			var act = h('div', { class: 'card ship-actions' });
			if (o.stage === 'pick') {
				act = null;
			} else if (o.stage === 'pack') {
				var form = shipLabelForm(o, o.dhl, o.can_label, load);
				if (form) { act.appendChild(form); }
				if (o.label) { act.appendChild(shipLabels(o, o.can_label, load)); }
				act.appendChild(shipManualNumber(o, load));
			} else if (o.stage === 'send') {
				act.appendChild(shipLabels(o, o.can_label, load));
				var more2 = shipLabelForm(o, o.dhl, o.can_label, load, !!o.label);
				if (!o.label) { act.appendChild(shipManualNumber(o, load)); }
				if (more2) { act.appendChild(more2); }
				act.appendChild(h('button', { class: 'bigbtn go', type: 'button', 'data-tour': 'versand-fertig', onclick: function (e) { shipDone(o, null, function () { load(); }, e.target); } }, 'Versendet ✓'));
			} else {
				act.appendChild(h('div', { class: 'notice' }, o.stage === 'done' ? 'Versendet.' : 'Diese Bestellung ist zurzeit nicht versandbereit.'));
			}
			if (act) {
				if (o.stage === 'pack' || o.stage === 'send') {
					act.appendChild(h('button', { class: 'btn', type: 'button', onclick: function (e) {
						if (!window.confirm('Kommissionieren zurücknehmen? Der Lagerabgang wird zurückgebucht.')) { return; }
						e.target.disabled = true;
						api('versand/' + o.id + '/zurueck', { method: 'POST' }).then(function (r) { toast(r.message); load(); }).catch(function (er) { e.target.disabled = false; toast(er.message, true); });
					} }, 'Zurücknehmen'));
				}
				act.appendChild(h('a', { class: 'btn', href: o.slip, target: '_blank', rel: 'noopener', 'data-tour': 'versand-lieferschein' }, 'Lieferschein'));
				box.appendChild(act);
			}

			if (o.customer) {
				var cu = o.customer;
				box.appendChild(h('div', { class: 'card' }, h('h3', null, 'Kunde'),
					h('div', { class: 'kv' },
						h('span', null, 'Name'), h('b', null, cu.name || o.name),
						cu.email ? h('span', null, 'E-Mail') : null, cu.email ? h('b', null, cu.email) : null,
						cu.phone ? h('span', null, 'Telefon') : null, cu.phone ? h('b', null, cu.phone) : null,
						cu.company ? h('span', null, 'Firma') : null, cu.company ? h('b', null, cu.company) : null,
						h('span', null, 'Bestellungen'), h('b', null, cu.orders ? cu.orders + (cu.orders === 1 ? ' (die erste)' : ' insgesamt') : '–')),
					contactLink(cu)));
			}

			if (o.timeline && o.timeline.length) {
				box.appendChild(h('div', { class: 'card' }, h('h3', null, 'Verlauf'),
					h('ol', { class: 'timeline' }, o.timeline.map(function (ev) {
						return h('li', { class: 'ev-' + ev.kind }, h('small', { class: 'muted' }, ev.ts ? when(ev.ts) : ''), h('span', null, ev.text));
					}))));
			}

			box.appendChild(h('div', { class: 'label-area' }, h('a', { class: 'btn', href: '#/prozess/order/' + id }, 'Auftragsakte und Klärfälle'), h('a', { class: 'btn', href: '#/seite/versand' }, '← Zurück zum Versand')));
		}

		load();
	}

	function num(v) { return String(Math.round(v * 100) / 100).replace('.', ','); }

	// Bestellformular für eine Position (Einkauf und Material nutzen es gemeinsam).
	function orderForm(o, reload) {
		var qtyIn = h('input', { class: 'field', type: 'text', inputmode: 'decimal', value: num(o.qty), 'aria-label': 'Menge in ' + o.unit, style: 'max-width:90px' });
		var sup = h('input', { class: 'field', type: 'text', value: o.supplier, placeholder: 'Lieferant', 'aria-label': 'Lieferant' });
		var price = h('input', { class: 'field', type: 'text', inputmode: 'decimal', value: o.price ? num(o.price) : '', placeholder: '€ netto je ' + o.unit, 'aria-label': 'Preis netto', style: 'max-width:120px' });
		var due = h('input', { class: 'field', type: 'date', 'aria-label': 'Erwartet am' });

		return h('form', {
			class: 'label-area', onsubmit: function (e) {
				e.preventDefault();
				var btn = e.target.querySelector('button[type=submit]');
				btn.disabled = true;
				api('einkauf/bestellt', { method: 'POST', body: { type: o.type, item_id: o.item_id, item_ref: o.item_ref, qty: qtyIn.value, price: price.value, supplier: sup.value, expected_on: due.value, order_ids: o.order_ids || [] } })
					.then(function (r) { toast(r.message); reload(); })
					.catch(function (er) { btn.disabled = false; toast(er.message, true); });
			}
		}, o.order_url ? h('a', { class: 'btn', href: o.order_url, target: '_blank', rel: 'noopener' }, 'Zum Lieferanten ↗') : null,
		qtyIn, h('small', null, o.unit), sup, price, due, h('button', { class: 'btn primary', type: 'submit' }, 'Bestellt ✓'));
	}

	// Wareneingang zu einer offenen Bestellung.
	function receiveForm(p, reload) {
		var qtyIn = h('input', { class: 'field', type: 'text', inputmode: 'decimal', value: num(p.remaining), 'aria-label': 'Gelieferte Menge in ' + p.unit, style: 'max-width:90px' });
		var close = h('input', { type: 'checkbox' });
		var mat = p.type === 'filament' ? h('select', { class: 'field', 'aria-label': 'Material' }, ['PETG', 'PLA', 'ASA', 'ABS', 'TPU'].map(function (m) { return h('option', { value: m }, m); })) : null;

		return h('form', {
			class: 'label-area', onsubmit: function (e) {
				e.preventDefault();
				var btn = e.target.querySelector('button[type=submit]');
				btn.disabled = true;
				api('einkauf/' + p.id + '/eingang', { method: 'POST', body: { qty: qtyIn.value, material: mat ? mat.value : '', expected_received: p.received || 0, close_remainder: close.checked } })
					.then(function (r) { toast(r.message); reload(); })
					.catch(function (er) { btn.disabled = false; toast(er.message, true); });
			}
		}, qtyIn, h('small', null, p.unit + ' · offen: ' + num(p.remaining)), mat, h('label', null, close, ' Ausstehenden Rest schließen'), h('button', { class: 'btn primary', type: 'submit' }, 'Eingegangen ✓'));
	}

	function viewProcurement() {
		pageHead('Einkauf', 'Bestellen, unterwegs, eingegangen – der Eingang bucht den Bestand.', null);
		el.view.classList.add('broad');
		var box = h('div');
		el.view.appendChild(box);

		function load() {
			return api('einkauf').then(paint).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		function orderCard(o) {
			return h('div', { class: 'row-card ship' },
				h('div', { class: 'row-main' },
					h('b', null, o.label),
					h('small', null, o.kind + ' · Bestand ' + num(o.stock) + ' ' + o.unit + (o.coverage === null ? '' : ' · reicht noch ' + Math.floor(o.coverage) + ' Tage (Grenze ' + o.threshold + ')') + (o.bezug ? ' · ' + o.bezug : ''))
				),
				orderForm(o, load)
			);
		}

		// Liefertermin pflegen: Der Auftrag zeigt ihn als erwartete Verfügbarkeit.
		function dueForm(p) {
			var d = h('input', { class: 'field', type: 'date', value: p.expected_on || '', 'aria-label': 'Liefertermin' });
			return h('div', { class: 'label-area' }, h('small', null, 'Liefertermin'), d, h('button', { class: 'btn', type: 'button', onclick: function (e) {
				var b = e.currentTarget; b.disabled = true;
				api('einkauf/' + p.id + '/termin', { method: 'POST', body: { expected_on: d.value } })
					.then(function (r) { toast(r.message); load(); })
					.catch(function (er) { b.disabled = false; toast(er.message, true); });
			} }, 'Termin speichern'));
		}

		function openCard(p) {
			return h('div', { class: 'row-card ship' },
				h('div', { class: 'row-main' },
					h('b', null, p.label),
					h('small', null, num(p.qty) + ' ' + p.unit + (p.supplier ? ' · ' + p.supplier : '') + ' · bestellt ' + p.ordered_on + (p.bezug ? ' · ' + p.bezug : '') + (p.received ? ' · schon da: ' + num(p.received) : '')),
					p.expected_on ? h('small', { class: p.late ? 'tag later' : 'muted' }, p.late ? p.late + ' Tage überfällig (erwartet ' + p.expected_on + ')' : 'erwartet ' + p.expected_on) : null
				),
				h('div', null, receiveForm(p, load), dueForm(p), h('a', { class: 'btn', href: '#/prozess/purchase/' + p.id }, 'Lieferstand und Klärfälle'))
			);
		}

		function doneCard(p) {
			return h('div', { class: 'row-card ship' },
				h('div', { class: 'row-main' },
					h('b', null, p.label),
					h('small', null, num(p.received === null ? p.qty : p.received) + ' ' + p.unit + ' · eingegangen ' + p.received_on + (p.supplier ? ' · ' + p.supplier : ''))
				)
			);
		}

		// Von Hand als bestellt vermerken - auch wenn der Meldebestand noch nicht erreicht ist.
		function manualOrder(items) {
			var holder = h('div');
			var sel = h('select', { class: 'field', 'aria-label': 'Teil auswählen' }, h('option', { value: '' }, '– Teil wählen –'),
				items.map(function (x, i) { return h('option', { value: String(i) }, x.label + ' (Bestand ' + num(x.stock) + ' ' + x.unit + ')'); }));
			sel.addEventListener('change', function () {
				holder.textContent = '';
				if (sel.value === '') { return; }
				var x = items[parseInt(sel.value, 10)];
				holder.appendChild(orderForm({ type: x.type, item_id: x.item_id, item_ref: '', unit: x.unit, qty: x.qty, supplier: x.supplier, price: x.price, order_url: x.order_url, order_ids: x.order_ids }, load));
			});
			return h('details', { class: 'card', style: 'margin-bottom:12px' },
				h('summary', null, 'Bestellung vermerken – auch ohne Meldebestand'),
				h('p', { class: 'muted' }, 'Kleinteil oder Verbrauchsmaterial wählen, das du schon bestellt hast, obwohl der Bedarf noch nicht erreicht war. Es wartet dann unter „Unterwegs“ auf den Wareneingang.'),
				sel, holder);
		}

		function paint(d) {
			box.textContent = '';
			box.appendChild(manualOrder(d.items || []));
			var board = h('div', { class: 'board ship-board' });
			[['Bestellen', d.order, orderCard, 'Nichts zu bestellen.'], ['Unterwegs', d.open, openCard, 'Nichts unterwegs.'], ['Eingegangen (14 Tage)', d.done, doneCard, 'Noch nichts eingegangen.']].forEach(function (c) {
				var col = h('section', { class: 'col' }, h('h3', null, c[0], ' ', h('span', { class: 'count' }, String(c[1].length))));
				if (!c[1].length) { col.appendChild(h('div', { class: 'muted', style: 'padding:8px 2px' }, c[3])); }
				c[1].forEach(function (x) { col.appendChild(c[2](x)); });
				board.appendChild(col);
			});
			box.appendChild(board);
		}

		load();
	}

	var LEVEL_TEXT = { ok: 'reicht', bald: 'bald nachbestellen', knapp: 'jetzt nachbestellen', leer: 'leer' };

	// Rollen einer Farbe: Etikett, Rest, Leermelden. Alter Bestand ohne einzelne Rollen wird auf Knopfdruck aufgeteilt.
	function colorRolls(c, reload) {
		var box = h('div', { class: 'rolls' });

		c.legacy.forEach(function (l) {
			var grams = h('input', { class: 'field', type: 'number', min: '100', step: '50', value: String(l.roll_g), 'aria-label': 'Gewicht je Rolle in Gramm', style: 'max-width:110px' });
			box.appendChild(h('div', { class: 'roll-create' },
				h('small', { class: 'muted' }, num(l.remaining) + ' kg ohne einzelne Rollen – Gewicht je Rolle (g): '), grams,
				h('button', { class: 'btn', type: 'button', onclick: function (e) {
					e.target.disabled = true;
					api('filament/charge/rollen', { root: true, method: 'POST', body: { lot_id: l.id, roll_g: parseInt(grams.value, 10) || 0 } }).then(function (r) { toast(r.message); reload(); }).catch(function (er) { e.target.disabled = false; toast(er.message, true); });
				} }, 'In Rollen aufteilen')));
		});

		if (c.label_url) { box.appendChild(h('a', { class: 'btn', href: c.label_url, target: '_blank', rel: 'noopener' }, 'Etiketten dieser Farbe drucken')); }

		c.rolls.forEach(function (r) {
			box.appendChild(h('div', { class: 'roll-row' },
				h('b', null, r.code),
				h('span', null, r.material),
				h('span', { class: 'tag' + (r.status === 'in_benutzung' ? ' now' : '') }, ROLL_STATUS[r.status] || r.status),
				r.active ? h('span', { class: 'tag now' }, 'Aktiv') : null,
				h('span', { class: 'roll-bar small', role: 'img', 'aria-label': r.percent + ' % übrig' }, h('i', { style: 'width:' + Math.max(0, Math.min(100, r.percent)) + '%' })),
				h('span', null, qty(r.remaining_g) + ' g'),
				r.label_url ? h('button', { class: 'btn', type: 'button', onclick: function (e) {
					e.target.disabled = true;
					api('material/spule/etikett', { method: 'POST', body: { code: r.code } }).then(function (x) { toast(x.message); e.target.disabled = false; }).catch(function (er) { e.target.disabled = false; toast(er.message, true); });
				} }, 'Etikett drucken') : null,
				h('button', { class: 'btn', type: 'button', onclick: function (e) {
					if (!window.confirm('Rolle ' + r.code + ' ist leer? Sie wird aus dem Bestand genommen.')) { return; }
					e.target.disabled = true;
					rollAction(r, { aktion: 'leer' }, reload);
				} }, 'Leer')));
		});

		return box;
	}

	// Einstellungen der Rollen: Standardgewicht einer Rolle und der leeren Spule.
	function rollSettings(rolls, reload) {
		var roll = h('input', { class: 'field', type: 'number', min: '100', step: '50', value: String(rolls.roll_g), 'aria-label': 'Gewicht je Rolle in Gramm', style: 'max-width:110px' });
		var tare = h('input', { class: 'field', type: 'number', min: '0', step: '1', value: String(rolls.tare_g), 'aria-label': 'Gewicht der leeren Spule in Gramm', style: 'max-width:110px' });
		var amsLimit = h('input', { class: 'field', type: 'number', min: '1', max: '100', step: '1', value: String(rolls.ams_threshold || 20), 'aria-label': 'Warnschwelle AMS-Abweichung in Prozent', style: 'max-width:110px' });
		return h('form', { class: 'card roll-settings', onsubmit: function (e) {
			e.preventDefault();
			api('material/rollen', { method: 'POST', body: { roll_g: parseInt(roll.value, 10), tare_g: parseInt(tare.value, 10), ams_threshold: parseInt(amsLimit.value, 10) } }).then(function (r) { toast(r.message); reload(); }).catch(function (er) { toast(er.message, true); });
		} },
		h('h3', { style: 'margin-top:0' }, 'Rollen'),
		h('label', { class: 'roll-f' }, h('span', null, 'Filament je Rolle (g)'), roll),
		h('label', { class: 'roll-f' }, h('span', null, 'Leere Spule (g)'), tare,
			h('small', { class: 'muted' }, 'Vorgabe 37 g: der Pappkern einer Bambu-Lab-Refill-Rolle (Nutzer wiegen 35 bis 38 g, Bambu nennt keinen offiziellen Wert). Mit Kunststoffspule sind es etwa 215 bis 260 g. Am besten einmal einen leeren Kern wiegen. Beim Wiegen einer Rolle lässt sich der Wert auch einzeln ändern.')),
		h('label', { class: 'roll-f' }, h('span', null, 'Warnung bei AMS-Abweichung ab (%)'), amsLimit,
			h('small', { class: 'muted' }, 'Weicht der rechnerische Rest einer Rolle um mehr Prozentpunkte von der AMS-Anzeige ab, erscheint an der Rolle ein Hinweis. Gebucht wird dabei nichts.')),
		h('button', { class: 'btn primary', type: 'submit' }, 'Speichern'));
	}

	// Spule erfassen: Material, Farbe, Menge – neu oder angebrochen (dann wird gewogen). Ein Etikett je Spule.
	function spoolDialog(d, reload) {
		var sp = d.spule;
		var mode = h('select', { class: 'field', 'aria-label': 'Zustand' }, h('option', { value: 'neu' }, 'Neue, ungeöffnete Rolle'), h('option', { value: 'angebrochen' }, 'Angebrochene Rolle (wird gewogen)'));
		var mat = h('select', { class: 'field', 'aria-label': 'Material' }, sp.materials.map(function (m) { return h('option', { value: m }, m); }));
		var color = h('select', { class: 'field', 'aria-label': 'Farbe' }, sp.colors.map(function (c) { return h('option', { value: c.slug }, c.label); }));
		var grams = h('input', { class: 'field', type: 'text', inputmode: 'decimal', value: String(d.rolls.roll_g), 'aria-label': 'Menge in Gramm' });
		var gross = h('input', { class: 'field', type: 'text', inputmode: 'decimal', placeholder: 'Gewicht samt Spule (g)', 'aria-label': 'Gewicht samt Spule in Gramm' });
		var tare = h('input', { class: 'field', type: 'text', inputmode: 'decimal', value: String(d.rolls.tare_g), 'aria-label': 'Gewicht der leeren Spule in Gramm' });
		var print = h('input', { type: 'checkbox', checked: sp.can_label, disabled: !sp.can_label });
		var err = h('div', { 'aria-live': 'polite' });
		var save = h('button', { class: 'btn primary', type: 'submit' }, 'Spule anlegen');
		var rNew = h('label', { class: 'roll-f' }, h('span', null, 'Filament auf der Rolle (g)'), grams);
		var rOld = h('div', { hidden: true },
			h('label', { class: 'roll-f' }, h('span', null, 'Gewicht der Rolle auf der Waage (g)'), gross),
			h('label', { class: 'roll-f' }, h('span', null, 'abzüglich leere Spule (g)'), tare));
		mode.addEventListener('change', function () { var old = mode.value === 'angebrochen'; rNew.hidden = old; rOld.hidden = !old; });

		var form = h('form', { class: 'lg-form' },
			h('label', { class: 'roll-f' }, h('span', null, 'Zustand'), mode),
			h('label', { class: 'roll-f' }, h('span', null, 'Material'), mat),
			h('label', { class: 'roll-f' }, h('span', null, 'Farbe'), color),
			rNew, rOld,
			sp.can_label ? h('label', { class: 'chk' }, print, ' Etikett gleich drucken') : null,
			err, h('div', { class: 'lg-actions' }, save));
		var dialog = dlg('Spule erfassen', h('div', { class: 'sheet-body' }, form));
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			save.disabled = true;
			err.textContent = '';
			api('material/spule', { method: 'POST', body: { mode: mode.value, material: mat.value, color: color.value, grams: grams.value, gross_g: gross.value, tare_g: tare.value, print: print.checked } })
				.then(function (r) { toast(r.message); dialog.close(); reload(); })
				.catch(function (er) { save.disabled = false; err.appendChild(h('div', { class: 'notice warn', role: 'alert' }, er.message)); });
		});
	}

	// Material: eine Karte je Filamentfarbe, mit Rollen, Bestellungen und Bestellformular.
	// Rolle zu AMS-Fach je Drucker: Ohne Zuordnung kennt ein Druckjob seine Rolle nicht und es gibt keine AMS-Warnung.
	function amsMapping(reloadMaterial) {
		var card = h('div', { class: 'card ams-map' }, h('h3', { style: 'margin:0 0 4px' }, 'Rolle im AMS-Fach'),
			h('p', { class: 'muted small', style: 'margin:0 0 10px' }, 'Welche Rolle steckt in welchem Fach? Der Druckjob bucht auf diese Rolle, und die AMS-Restmenge wird gegen den Rechenwert geprüft.'));
		var body = h('div');
		card.appendChild(body);

		function save(printer, slot, rollId, sel) {
			sel.disabled = true;
			api('material/ams', { method: 'POST', body: { printer_id: printer.printer_id, tray: slot.tray, roll_id: rollId } }).then(function (r) {
				toast(r.message);
				return load();
			}).catch(function (e) { toast(e.message, true); sel.disabled = false; });
		}

		function rollText(r) { return r.code + ' · ' + [r.color_label, r.material].filter(Boolean).join(' ') + ' · ' + qty(r.remaining_g) + ' g'; }

		function paint(d) {
			body.textContent = '';
			if (!d.printers.length) { body.appendChild(h('p', { class: 'muted' }, 'Noch kein Bambu-Drucker angelegt.')); return; }
			d.printers.forEach(function (p) {
				body.appendChild(h('h4', { style: 'margin:12px 0 6px' }, p.name));
				if (!p.slots.length) { body.appendChild(h('p', { class: 'muted small' }, 'Der Drucker hat noch kein AMS gemeldet.')); return; }
				body.appendChild(h('table', { class: 'list' },
					h('thead', null, h('tr', null, h('th', null, 'Fach'), h('th', null, 'Laut AMS'), h('th', null, 'Rolle'))),
					h('tbody', null, p.slots.map(function (s) {
						var sel = h('select', { class: 'field', 'aria-label': 'Rolle für ' + s.label + ' an ' + p.name, onchange: function () { save(p, s, parseInt(sel.value, 10) || 0, sel); } },
							h('option', { value: '0' }, '– keine Rolle –'));
						d.rolls.forEach(function (r) {
							var elsewhere = r.ams_printer && !(r.ams_printer === p.printer_id && r.ams_tray_id === s.tray);
							var o = h('option', { value: String(r.id) }, rollText(r) + (elsewhere ? ' (steckt schon woanders)' : ''));
							if (s.roll && s.roll.id === r.id) { o.selected = true; }
							sel.appendChild(o);
						});
						return h('tr', null,
							h('td', null, h('b', null, s.label)),
							h('td', null, s.material ? [h('span', { class: 'swatch', style: 'display:inline-block;width:12px;height:12px;border-radius:50%;margin-right:6px;background:#' + (s.color || 'ccc') }), s.material + (s.remain !== null ? ' · ' + s.remain + ' %' : '')] : h('span', { class: 'muted' }, 'leer')),
							h('td', null, sel,
								s.hint ? h('div', { class: 'roll-rest warn' }, s.hint) : null,
								s.roll && s.roll.ams && s.roll.ams.warn ? h('div', { class: 'roll-rest warn' }, 'AMS zeigt ' + s.roll.ams.ams_pct + ' %, rechnerisch ' + s.roll.ams.computed_pct + ' %.') : null,
								!s.roll && s.material ? h('div', { class: 'muted small' }, 'Ohne Rolle gibt es keine AMS-Warnung.') : null));
					}))));
			});
		}

		function load() {
			return api('material/ams').then(paint).catch(function (e) { body.textContent = ''; body.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		load();
		return card;
	}

	// Spulen-Etikett scannen: Spule gilt als geöffnet, danach das AMS-Fach wählen.
	function spuleScan() {
		var card = h('div', { class: 'card' }, h('h3', { style: 'margin:0 0 4px' }, 'Spule scannen'),
			h('p', { class: 'muted small', style: 'margin:0 0 10px' }, 'Etikett der Spule scannen, dann das AMS-Fach wählen. Die Spule gilt damit als geöffnet.'));
		var out = h('div');
		var camHost = h('div');
		var input = h('input', { class: 'field scan-input', type: 'text', placeholder: 'Spulen-Code scannen oder eintippen …', 'aria-label': 'Spulen-Code', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' });

		function scan(code) {
			code = String(code || '').trim();
			if (!code) { return; }
			input.value = '';
			out.textContent = '';
			api('scan?code=' + encodeURIComponent(code), { root: true }).then(function (r) {
				if (r.type !== 'roll' || !r.extra) { out.appendChild(h('div', { class: 'notice warn' }, 'Das ist keine Spule. Bitte das Etikett einer Filament-Spule scannen.')); return; }
				var show = function (roll) {
					out.textContent = '';
					out.appendChild(h('div', { class: 'card result' }, h('h3', { style: 'margin:0 0 2px' }, [roll.color_label, roll.material].filter(Boolean).join(' ')), rollPanel(roll, function () { scan(roll.code); })));
				};
				show(r.extra);
			}).catch(function (e) { out.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		card.appendChild(h('form', { class: 'scan-form', onsubmit: function (e) { e.preventDefault(); scan(input.value); } },
			input,
			h('button', { class: 'btn primary', type: 'submit' }, 'Suchen'),
			h('button', { class: 'btn', type: 'button', onclick: function () { startCamera(camHost, scan); } }, 'Kamera')));
		card.appendChild(camHost);
		card.appendChild(out);
		return card;
	}

	function viewMaterial(item) {
		pageHead('Material', 'Filament nach Farbe: Spulen, was da ist, wie lange es reicht, was unterwegs ist.', classicBtn(item));
		el.view.classList.add('broad');
		var box = h('div', { class: 'mat-grid' });
		el.view.appendChild(box);

		function load() {
			return api('material').then(paint).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		function paint(d) {
			box.textContent = '';
			if (d.spule && d.spule.can) {
				box.appendChild(h('div', { class: 'card', style: 'display:flex;gap:12px;align-items:center;flex-wrap:wrap' },
					h('button', { class: 'btn primary', type: 'button', onclick: function () { spoolDialog(d, load); } }, 'Spule erfassen'),
					h('small', { class: 'muted' }, 'Material, Farbe, Menge – mit Etikett. Leer melden: Code auf der Spule scannen.')));
			}
			if (!d.colors.length) { box.appendChild(h('div', { class: 'notice' }, 'Noch keine Spule im Lager. „Spule erfassen“ legt die erste an.')); return; }

			box.appendChild(rollSettings(d.rolls, load));
			if (d.spule && d.spule.can) { box.appendChild(spuleScan()); box.appendChild(amsMapping(load)); }
			d.colors.forEach(function (c) {
				var pct = c.coverage === null ? 100 : Math.max(4, Math.min(100, Math.round(c.coverage / (c.threshold * 2) * 100)));
				var card = h('article', { class: 'card mat lv-' + c.level },
					h('header', null, h('h3', null, c.label), h('span', { class: 'lvl' }, LEVEL_TEXT[c.level])),
					h('div', { class: 'mat-kg' }, h('b', null, num(c.stock)), ' kg'),
					h('div', { class: 'bar', 'aria-hidden': 'true' }, h('i', { style: 'width:' + pct + '%' })),
					h('div', { class: 'muted', style: 'font-size:13px' }, c.coverage === null ? 'Kein Verbrauch in den letzten 4 Wochen.' : 'reicht noch ' + Math.floor(c.coverage) + ' Tage · Grenze ' + c.threshold + ' · ' + num(c.daily * 1000) + ' g pro Tag')
				);

				card.appendChild(h('div', { class: 'muted', style: 'font-size:13px' }, (c.materials.length ? c.materials.join(' / ') : 'Material unbekannt') + (c.needs_drying ? ' · ' : ''), c.needs_drying ? h('span', { class: 'tag later' }, 'trocknen') : null));
				if (c.rolls.length || c.legacy.length) { card.appendChild(colorRolls(c, load)); }

				c.open.forEach(function (p) {
					card.appendChild(h('div', { class: 'incoming' },
						h('b', null, 'Unterwegs: ' + num(p.qty) + ' kg'),
						h('small', { class: p.late ? 'tag later' : 'muted' }, (p.supplier ? p.supplier + ' · ' : '') + (p.expected_on ? (p.late ? p.late + ' Tage überfällig' : 'erwartet ' + p.expected_on) : 'bestellt ' + p.ordered_on)),
						d.receive ? receiveForm(p, load) : null));
				});

				if (d.order && !c.open.length) {
					var form = h('div', { hidden: true }, orderForm({ type: 'filament', item_id: 0, item_ref: c.color, unit: 'kg', qty: c.qty, supplier: c.supplier, price: c.price }, load));
					var open = h('button', { class: 'btn' + (c.level === 'knapp' || c.level === 'leer' ? ' primary' : ''), type: 'button', onclick: function (e) { form.hidden = !form.hidden; e.target.blur(); } }, 'Nachbestellen');
					card.appendChild(open);
					card.appendChild(form);
				}

				box.appendChild(card);
			});
		}

		load();
	}

	function viewVariance() {
		pageHead('Soll gegen Ist', 'Rüsten, Druck und Warten getrennt gemessen – damit Plan und Kalkulation der Wirklichkeit folgen.', null);
		el.view.classList.add('broad');
		var box = h('div');
		el.view.appendChild(box);

		function load() {
			return api('sollist').then(paint).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		function pct(f) { var p = Math.round((f - 1) * 100); return (p > 0 ? '+' : '') + p + ' %'; }
		function pc(x) { return Math.round(x * 100) + ' %'; }

		function paint(d) {
			box.textContent = '';
			var q = d.quality;

			if (!q.runs) {
				box.appendChild(h('div', { class: 'notice' }, 'Noch keine Messwerte: Sobald Platten mit Druckstart und Meldung erledigt sind, erscheinen sie hier (letzte ' + d.days + ' Tage).'));
				return;
			}

			function min1(v) { return v === null || v === undefined ? '–' : minTxt(v); }

			// Datenqualität: Woher kommen die Zeiten, und was fließt nicht ein?
			var src = [];
			if (q.drucker) { src.push(q.drucker + ' vom Drucker'); }
			if (q.abfrage) { src.push(q.abfrage + ' per Abfrage'); }
			if (q.hand) { src.push(q.hand + ' von Hand'); }
			box.appendChild(h('div', { class: 'card', style: 'margin-bottom:14px' },
				h('b', null, q.runs + ' erledigte Platten in ' + d.days + ' Tagen'),
				h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Druckzeit: ' + (src.join(' · ') || 'keine') + (q.ohne_druckzeit ? ' · ' + q.ohne_druckzeit + ' ohne Druckzeit (nicht gewertet)' : '') + (q.fehlgeschlagen ? ' · ' + q.fehlgeschlagen + ' fehlgeschlagen (nicht gewertet)' : '')),
				h('div', { class: 'muted small' }, 'Rüsten: ' + q.ruesten_hand + ' gemessen (von Hand) · ' + q.ruesten_ohne + ' nicht gemessen')
			));

			// Rüsten und Warten
			var st = d.setup;
			var stTags = h('div', { class: 'row-tags' });
			if (st.factor !== null) { stTags.appendChild(h('span', { class: 'tag' + (st.factor > 1.1 ? ' later' : '') }, pct(st.factor) + ' · ' + st.n + ' Platten')); }
			var perPrinter = st.by_printer.map(function (x) { return x.printer + ' ' + min1(x.median_min) + ' (' + x.n + ')'; }).join(' · ');
			box.appendChild(h('div', { class: 'row-card', style: 'margin-bottom:14px' },
				h('div', { class: 'row-main' },
					h('b', null, 'Rüsten (Handarbeit)'),
					h('small', null, 'Soll ' + min1(st.plan_min) + ' · Ist ' + (st.n ? min1(st.actual_min) + ' (Median)' : 'noch nicht gemessen – „Rüsten starten“ auf der Platte tippen')),
					perPrinter ? h('small', { class: 'muted' }, 'Je Drucker: ' + perPrinter) : null,
					h('small', { class: 'muted' }, 'Warten: Platte freigegeben bis Rüsten ' + min1(d.wait.before_min) + ' · Druck fertig bis gemeldet ' + min1(d.wait.after_min) + ' (jeweils Median)')
				),
				stTags
			));

			if (!d.articles.length) {
				box.appendChild(h('div', { class: 'notice' }, 'Noch keine auswertbare Druckzeit je Artikel.'));
				return;
			}

			var worse = d.articles.filter(function (a) { return a.adjust && a.factor > 1; }).length;
			var risky = d.articles.filter(function (a) { return a.margin && a.margin.state; }).length;
			box.appendChild(h('div', { class: 'muted small', style: 'margin-bottom:8px' }, 'Druckzeit je Teil · ' + worse + ' Artikel brauchen deutlich länger als geplant' + (d.money ? ' · ' + risky + ' mit kritischer Marge' : '')));

			var rows = h('div', { class: 'rows' });
			d.articles.forEach(function (a) {
				var m = a.margin;
				var tags = h('div', { class: 'row-tags' });
				tags.appendChild(h('span', { class: 'tag' + (a.adjust && a.factor > 1 ? ' later' : '') }, pct(a.factor) + ' · ' + (a.estimated ? a.runs + ' Platten, geschätzt' : a.runs + ' reine Platten')));
				if (m && m.state === 'verlust') { tags.appendChild(h('span', { class: 'tag later' }, 'Verlust: DB II ' + m.actual_db2.toFixed(2).replace('.', ',') + ' €')); }
				else if (m && m.state === 'sinkt') { tags.appendChild(h('span', { class: 'tag later' }, 'Marge ' + pc(m.plan_pct) + ' → ' + pc(m.actual_pct))); }

				rows.appendChild(h('div', { class: 'row-card' },
					h('div', { class: 'row-main' },
						h('b', null, a.sku + ' – ' + a.name),
						h('small', null, 'Je Teil: Soll ' + num(a.part_plan) + ' min · Ist ' + num(a.part_actual) + ' min · Plattenzeit ' + String(a.plate_h).replace('.', ',') + ' h' + (a.adjust ? ' → ' + String(a.new_h).replace('.', ',') + ' h' : '')),
						a.estimated ? h('small', { class: 'muted' }, 'Nur gemischte Platten gemessen: Die Zeit ist anteilig verteilt. Eine reine Platte mit diesem Artikel macht den Wert exakt.') : null
					),
					tags,
					a.adjust && d.edit ? h('button', {
						class: 'btn primary', type: 'button',
						onclick: function (e) {
							if (!window.confirm('Plattenzeit auf ' + a.new_h + ' h setzen? Planung und Kalkulation rechnen danach damit.')) { return; }
							e.target.disabled = true;
							api('sollist/' + a.article_id + '/uebernehmen', { method: 'POST' }).then(function (r) { toast(r.message); load(); }).catch(function (er) { e.target.disabled = false; toast(er.message, true); });
						}
					}, 'Planzeit übernehmen') : null
				));
			});
			box.appendChild(rows);
		}

		load();
	}

	/* ---------- Produkte ---------- */

	var PRODUCT_FILTERS = [['alle', 'Alle'], ['ohne_3mf', 'Ohne 3MF'], ['marge', 'Marge kritisch'], ['nicht_im_shop', 'Nicht im Shop'], ['kein_preis', 'Ohne Preis']];

	function viewProducts(item) {
		pageHead('Produkte', 'Alles, woran ein Produkt hängt, in einer Liste. Probleme stehen direkt am Produkt.', [can('fertigung.stammdaten.edit') ? h('a', { class: 'btn primary', href: '#/produkt-neu' }, 'Neues Produkt') : null, classicBtn(item)]);
		var filter = S.prodFilter || 'alle';
		var q = '';
		var chips = h('div', { class: 'presets' });
		var search = h('input', { class: 'field', type: 'search', placeholder: 'Nummer oder Name suchen …', 'aria-label': 'Produkte suchen', style: 'max-width:340px;margin-bottom:10px', oninput: function (e) { q = e.target.value.trim().toLowerCase(); paintList(); } });
		var box = h('div');
		var data = null;
		el.view.appendChild(chips);
		el.view.appendChild(search);
		el.view.appendChild(box);

		function drawChips() {
			chips.textContent = '';
			PRODUCT_FILTERS.forEach(function (f) {
				var n = data ? data.counts[f[0]] : null;
				chips.appendChild(h('button', { class: 'chip', type: 'button', 'aria-pressed': filter === f[0] ? 'true' : 'false', onclick: function () { filter = f[0]; S.prodFilter = f[0]; drawChips(); paintList(); } }, f[1] + (n !== null && f[0] !== 'alle' ? ' · ' + n : '')));
			});
		}

		function paintList() {
			box.textContent = '';
			if (!data) { return; }
			var rows = data.rows.filter(function (r) {
				return (filter === 'alle' || r.flags.indexOf(filter) > -1) && (!q || (r.sku + ' ' + r.name).toLowerCase().indexOf(q) > -1);
			});
			if (!rows.length) { box.appendChild(h('div', { class: 'notice' }, filter === 'alle' ? 'Keine Produkte gefunden.' : 'Hier ist nichts auffällig.')); return; }

			if (data.label_sheet) { box.appendChild(h('p', null, h('a', { class: 'btn', href: data.label_sheet, target: '_blank', rel: 'noopener' }, 'Etiketten aller Shop-Produkte als PDF'))); }
			var list = h('div', { class: 'rows' });
			rows.forEach(function (r) {
				var tags = h('div', { class: 'row-tags' });
				r.flags.forEach(function (fl) { tags.appendChild(h('span', { class: 'tag later' }, data.flags[fl][0])); });
				if (!r.flags.length) { tags.appendChild(h('span', { class: 'tag now' }, 'in Ordnung')); }

				list.appendChild(h('a', { class: 'row-card prod', href: '#/produkt/' + r.id },
					h('div', { class: 'row-main' }, h('b', null, r.sku + ' – ' + r.name), h('small', null, r.sourcing + ' · ' + r.status)),
					h('div', { class: 'row-num' }, r.price === null ? '–' : money(r.price, 'EUR')),
					h('div', { class: 'row-num muted' }, num(r.stock) + ' im Lager'),
					data.money ? h('div', { class: 'row-num muted' }, r.margin === null ? '' : Math.round(r.margin * 100) + ' % Marge') : null,
					tags
				));
			});
			box.appendChild(list);
		}

		drawChips();
		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
		api('produkte').then(function (d) { data = d; drawChips(); paintList(); }).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });
	}

	var PRODUCT_TABS = [['', 'Übersicht'], ['stamm', 'Stammdaten'], ['rev', '3MF und Revisionen'], ['bom', 'Stückliste'], ['calc', 'Kalkulation'], ['beschaffung', 'Beschaffung'], ['fotos', 'Fotos & Texte'], ['shop', 'Shop']];

	function viewProduct(id, sub) {
		var f = findItem('artikel');
		if (f) { renderSub(f); }
		setHead('Produkt', 'Katalog');

		var box = h('div');
		el.view.appendChild(h('a', { class: 'btn back', href: '#/seite/artikel' }, ico('chev', 'flip'), 'Alle Produkte'));
		el.view.appendChild(box);

		api('produkte/' + id).then(paint).catch(function (e) { box.textContent = ''; box.appendChild(h('div', { class: 'notice warn' }, e.message)); });

		function stat(label, value, sub2) {
			return h('div', { class: 'tile' }, h('div', { class: 'lab' }, label), h('div', { class: 'val' }, value), sub2 ? h('div', { class: 'muted', style: 'font-size:12px' }, sub2) : null);
		}

		function paint(d) {
			box.textContent = '';
			setHead(d.sku + ' – ' + d.name, 'Produkt');

			box.appendChild(h('div', { class: 'page-head', style: 'margin-top:10px' }, h('div', null, h('h2', null, d.sku + ' – ' + d.name), h('p', { class: 'muted', style: 'margin:4px 0 0' }, d.sourcing + ' · ' + d.status))));

			var pills = h('div', { class: 'pills', style: 'padding-top:0' });
			PRODUCT_TABS.forEach(function (t) {
				if (t[0] === 'shop' && !d.shop_edit) { return; }
				if (t[0] === 'beschaffung' && ['zukauf', 'hybrid'].indexOf(d.sourcing) < 0) { return; }
				if ((t[0] === 'stamm' || t[0] === 'fotos') && !d.edit) { return; }
				pills.appendChild(h('a', { class: 'pill' + ((sub || '') === t[0] ? ' on' : ''), href: '#/produkt/' + d.id + (t[0] ? '/' + t[0] : '') }, t[1]));
			});
			box.appendChild(pills);

			// Reiter, die in assets/erp/pages/ nativ gebaut sind, haben Vorrang vor der eingebetteten Seite.
			if (sub && UI.productTabs && UI.productTabs[sub]) {
				UI.productTabs[sub](d, box, UI);
				return;
			}

			if (sub && d.paths[sub] || sub === 'shop' && d.shop) {
				var path = sub === 'shop' ? d.shop.path : d.paths[sub];
				var src = C.adminUrl + path + (path.indexOf('?') > -1 ? '&' : '?') + 'lw16_embed=1';
				var loading = h('div', { class: 'frame-loading' }, 'Wird geladen …');
				var frame = h('iframe', { src: src, title: sub, loading: 'eager', onload: function () { loading.classList.add('hide'); } });
				box.appendChild(h('div', { class: 'frame-wrap in-file' }, h('div', { class: 'frame-box' }, frame, loading)));
				return;
			}

			d.problems.forEach(function (p) {
				box.appendChild(h('div', { class: 'notice warn', style: 'margin-bottom:10px' }, h('b', null, p.label + ': '), p.text));
			});

			var stats = h('div', { class: 'grid tiles', style: 'margin:12px 0' },
				stat('Verkaufspreis', d.price === null ? '–' : money(d.price, 'EUR'), d.sellable ? 'verkäuflich' : 'nicht verkäuflich'),
				stat('Lagerbestand', num(d.stock), 'Stück im Lager')
			);
			if (d.calc) {
				stats.appendChild(stat('Herstellkosten', money(d.calc.cost, 'EUR'), 'je Stück'));
				stats.appendChild(stat('Marge', Math.round(d.calc.margin * 100) + ' %', 'DB II ' + money(d.calc.db2, 'EUR') + ' je Stück'));
			}
			box.appendChild(stats);

			var cards = h('div', { class: 'two', style: 'margin-top:6px' });
			var rev = h('div', { class: 'card' }, h('h3', null, 'Druckdaten'));
			if (d.revision) {
				rev.appendChild(h('div', { class: 'kv' },
					h('span', null, 'Revision'), h('b', null, d.revision.version),
					h('span', null, 'Material'), h('b', null, d.revision.material + (d.revision.color ? ' · ' + d.revision.color : '')),
					h('span', null, 'Projektdatei'), h('b', null, d.revision.kind === 'modell' ? (d.revision.model || 'vorhanden') : (d.revision.model ? d.revision.model + ' (schon geslict)' : 'fehlt')),
					h('span', null, 'Platte'), h('b', null, d.revision.parts + ' Stück · ' + String(d.revision.plate_h).replace('.', ',') + ' h'),
					h('span', null, 'Gewicht'), h('b', null, num(d.revision.weight_g) + ' g')
				));
			} else {
				rev.appendChild(h('p', { class: 'muted' }, 'Noch keine aktive Revision.'));
			}
			if (d.druck) {
				rev.appendChild(h('div', { class: 'kv' },
					h('span', null, 'Kompatible Drucker'), h('b', null, d.druck.printers.length ? d.druck.printers.join(', ') : 'keiner')
				));
				d.druck.blockers.forEach(function (t) { rev.appendChild(h('div', { class: 'notice warn', style: 'margin-top:8px' }, 'Nicht automatisch planbar: ' + t)); });
				d.druck.demand.forEach(function (z) {
					if (z.gross > 0 || z.planned > 0 || z.running > 0) {
						rev.appendChild(h('p', { class: 'muted small', style: 'margin:6px 0 0' }, (z.color || 'ohne Farbe') + ': Aufträge ' + num(z.order_need) + ' · Lager ' + num(z.stock_need) + ' · brutto ' + num(z.gross) + ' · geplant ' + num(z.planned) + ' · laufend ' + num(z.running) + ' · netto ' + num(z.net)));
					}
				});
			}
			cards.appendChild(rev);

			var tz = h('div', { class: 'card' }, h('h3', null, 'Soll gegen Ist'));
			if (d.variance) {
				var p = Math.round((d.variance.factor - 1) * 100);
				tz.appendChild(h('p', null, 'Gemessen über ' + d.variance.runs + ' Platten: ', h('b', null, (p > 0 ? '+' : '') + p + ' % gegenüber der Planzeit.')));
				if (d.variance.adjust) { tz.appendChild(h('p', { class: 'muted' }, 'Vorschlag: Plattenzeit ' + String(d.variance.plate_h).replace('.', ',') + ' h → ' + String(d.variance.new_h).replace('.', ',') + ' h.')); }
				if (findItem('sollist')) { tz.appendChild(h('a', { class: 'btn', href: '#/seite/sollist' }, 'Zu Soll gegen Ist')); }
			} else {
				tz.appendChild(h('p', { class: 'muted' }, 'Noch keine gemessenen Platten.'));
			}
			cards.appendChild(tz);

			if (d.label && d.label.pdf) {
				var lc = h('div', { class: 'card' }, h('h3', null, 'Etikett'),
					h('p', { class: 'muted' }, 'Produktname, Foto des Moduls und Artikel-Nr. ' + d.sku + ' auf einem Etikett.'));
				var count = h('input', { type: 'number', min: '1', max: '50', value: '1', 'aria-label': 'Anzahl Etiketten', style: 'width:70px' });
				var actions = h('div', { class: 'pf-actions' },
					h('a', { class: 'btn', href: d.label.pdf, target: '_blank', rel: 'noopener' }, 'Als PDF öffnen'));
				if (d.label.printer) {
					actions.appendChild(count);
					actions.appendChild(h('button', { class: 'btn primary', type: 'button', onclick: function (e) {
						var btn = e.target;
						btn.disabled = true;
						api('produkte/' + d.id + '/etikett', { method: 'POST', body: { anzahl: parseInt(count.value, 10) || 1 } })
							.then(function (x) { btn.disabled = false; toast(x.message); })
							.catch(function (er) { btn.disabled = false; toast(er.message, true); });
					} }, 'Etikett drucken'));
				} else {
					lc.appendChild(h('p', { class: 'muted' }, 'Zum direkten Drucken fehlt ein Etikettendrucker in den Einstellungen.'));
				}
				lc.appendChild(actions);
				cards.appendChild(lc);
			}
			box.appendChild(cards);
		}
	}

	/* ---------- Workflow ---------- */

	function dlg(title, body, wide) {
		var d = h('dialog', { class: 'sheet' + (wide ? ' wide' : ''), 'aria-label': title });
		var close = function () { d.close(); };
		d.appendChild(h('header', null, h('h3', null, title), h('button', { class: 'icon-btn', type: 'button', 'aria-label': 'Schließen', onclick: close }, ico('x'))));
		d.appendChild(body);
		d.addEventListener('close', function () { d.remove(); });
		d.addEventListener('click', function (e) { if (e.target === d) { d.close(); } });
		document.body.appendChild(d);
		d.showModal();
		return d;
	}

	function minTxt(m) {
		m = Math.max(0, Math.round(m));
		return m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + ('0' + (m % 60)).slice(-2);
	}

	// Geplanter Zeitpunkt aus dem Plan der Druck-Warteschlange: „Di 06:22“.
	function planTime(ts) {
		var d = new Date(ts * 1000);
		return ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][d.getDay()] + ' ' + ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2);
	}

	function slotChips(slot) {
		if (!slot) { return []; }
		var out = ['Nr. ' + slot.pos + ' im Plan · fertig ca. ' + planTime(slot.end)];
		if (slot.pinned) { out.push('als Nächstes (von Hand)'); }
		else if (slot.order) { out.push('für Bestellung'); }
		return out;
	}

	function clock(sec) {
		sec = Math.max(0, Math.floor(sec));
		var hh = Math.floor(sec / 3600), mm = Math.floor((sec % 3600) / 60);
		return hh + ':' + ('0' + mm).slice(-2);
	}

	function kgTxt(kg) {
		kg = Number(kg) || 0;
		return kg < 1 ? Math.round(kg * 1000) + ' g' : kg.toFixed(2).replace('.', ',') + ' kg';
	}

	function materialRows(rows) {
		return h('div', { class: 'matrows' }, rows.map(function (m) {
			return h('div', { class: 'matrow' + (m.ok ? '' : ' bad') },
				h('b', null, m.label),
				h('span', null, kgTxt(m.needed_kg) + ' nötig'),
				h('span', { class: 'muted' }, m.ok
					? 'im Lager ' + kgTxt(m.available_kg)
					: (m.available_kg > 0 ? 'nur ' + kgTxt(m.available_kg) + ' im Lager – es fehlen ' + kgTxt(m.missing_kg) : 'keine Rolle in dieser Farbe im Lager'))
			);
		}));
	}

	function itemsLine(run) {
		return run.items.map(function (i) { return qty(i.qty) + '× ' + i.name; }).join(', ');
	}

	var PRIMARY = {
		freigegeben: { action: 'ruesten', label: 'Rüsten starten' },
		ruesten: { action: 'druckstart', label: 'Druck gestartet' },
		druckt: { action: 'druckende', label: 'Druck fertig' },
		zu_melden: { action: 'melden', label: 'Ist-Menge melden' }
	};

	// Ohne Verbindung geht die Platte lokal weiter, damit die Werkstatt nicht stehen bleibt.
	function localAdvance(run, action) {
		var now = Math.floor(Date.now() / 1000);
		var next = { ruesten: 'ruesten', druckstart: 'druckt', druckende: 'zu_melden', melden: 'erledigt' }[action];
		if (!next) { return; }
		if (action === 'ruesten') { run.setup = now; }
		if (action === 'druckstart') { run.setup = run.setup || now; run.print = now; }
		if (action === 'druckende') { run.print_end = now; }
		run.status = next;
		run.primary = PRIMARY[next] || {};
	}

	// Rüstzeit in Sekunden bis jetzt (oder bis zum Ende): von Hand gesetzt, sonst gestoppt abzüglich Pausen.
	function setupSeconds(run, now, end) {
		if (run.setup_min !== null && run.setup_min !== undefined) { return run.setup_min * 60; }
		var stop = end || now;
		var paused = (run.setup_paused || 0) + (run.setup_pause_at && !end ? Math.max(0, now - run.setup_pause_at) : 0);
		return Math.max(0, stop - (run.setup || stop) - paused);
	}

	// Druckzeit in Sekunden ohne Pausen des Druckers (Pause, Fehler); eine offene Pause zählt bis jetzt nicht mit.
	function printSeconds(run, now, end) {
		var stop = end || now;
		var paused = (run.print_paused || 0) + (run.print_pause_at ? Math.max(0, stop - run.print_pause_at) : 0);
		return Math.max(0, stop - (run.print || stop) - paused);
	}

	function setupNote(run) {
		if (run.setup_min !== null && run.setup_min !== undefined) { return 'von Hand'; }
		if (run.setup_src !== 'hand') { return run.status === 'ruesten' ? 'Datei wird zum Drucker gebracht – zählt nicht als Arbeitszeit' : 'nicht gemessen'; }
		return run.status === 'ruesten' ? (run.setup_pause_at ? 'pausiert' : 'läuft') : 'beendet';
	}

	function runAct(id, action, body) {
		return api('runs/' + id + '/' + action, { method: 'POST', queue: true, body: body || {} });
	}

	function runCard(run, reload, plan) {
		var live = run.live;
		var progress = null;

		if (run.status === 'druckt') {
			progress = live && live.progress !== null ? live.progress : (run.print && run.est_minutes ? Math.min(99, Math.round(((printSeconds(run, Date.now() / 1000 + (S.skew || 0))) / 60) / run.est_minutes * 100)) : null);
		}

		var meta = [run.printer, run.est_minutes ? 'ca. ' + minTxt(run.est_minutes) : ''].filter(Boolean).join(' · ');
		// Serverzeit: Die Uhr eines Handys geht selten genau.
		var nowSec = Date.now() / 1000 + (S.skew || 0);
		var line = run.status === 'ruesten' ? (run.setup_src === 'hand' ? 'Rüstzeit ' + clock(setupSeconds(run, nowSec)) + (run.setup_pause_at ? ' (Pause)' : '') : 'Vorbereitung ' + clock(nowSec - run.setup)) : (run.status === 'druckt' ? 'Druckzeit ' + clock(printSeconds(run, nowSec)) + (run.print_pause_at ? ' (pausiert)' : '') : itemsLine(run));

		var chips = [];
		if (run.batch) { chips.push('Plan ' + run.batch); }
		if (run.queue && run.queue.state !== 'none' && run.queue.text && (run.status === 'freigegeben' || run.status === 'ruesten')) { chips.push(QUEUE_CHIP[run.queue.state] || run.queue.text); }
		else if (run.file) { chips.push('3MF bereit'); }
		if (live && live.matched && (run.status === 'ruesten' || run.status === 'druckt')) { chips.push('Datei am Drucker erkannt'); }
		else if (live && live.file && run.file && (run.status === 'freigegeben' || run.status === 'ruesten')) { chips.push('wartet auf ' + run.file.name); }
		if (live && run.status === 'druckt' && live.remaining !== null) { chips.push('noch ' + minTxt(live.remaining)); }
		if (run.status === 'zu_melden') { chips.push('wartet auf Meldung'); }
		slotChips(run.slot).forEach(function (c) { chips.push(c); });
		if (run.slot) { /* Der Plan ersetzt die Hinweise nach Tageszeit. */ }
		else if (run.status === 'freigegeben' && run.hint === 'night_now') { chips.push('jetzt starten – läuft über Nacht'); }
		else if (run.status === 'freigegeben' && run.hint === 'night_later') { chips.push('Nachtplatte – am besten kurz vor Feierabend starten'); }

		var primary = run.primary && run.primary.action ? h('button', {
			class: 'btn primary wide', type: 'button',
			onclick: function (e) {
				if (run.primary.action === 'melden') { location.hash = '#/platte/' + run.id; return; }
				e.target.disabled = true;
				runAct(run.id, run.primary.action).then(function (r) {
					if (r && r.queued) { toast('Offline vorgemerkt'); }
					reload();
				}).catch(function (err) { e.target.disabled = false; toast(err.message, true); });
			}
		}, run.primary.label) : null;

		return h('article', { class: 'run-card st-' + run.status },
			h('div', { class: 'row-top' },
				h('a', { class: 'run-title', href: '#/platte/' + run.id }, 'Platte ' + run.id),
				h('span', { class: 'muted small' }, meta)
			),
			h('div', { class: 'muted', style: 'font-size:13px;margin-top:3px' }, line),
			run.status === 'ruesten' || run.status === 'druckt' ? h('div', { class: 'muted small', style: 'margin-top:2px' }, itemsLine(run)) : null,
			progress !== null ? h('div', null, h('div', { class: 'bar', role: 'progressbar', 'aria-valuenow': progress, 'aria-valuemin': 0, 'aria-valuemax': 100, 'aria-label': 'Fortschritt Platte ' + run.id, style: 'margin-top:9px;height:9px' }, h('i', { style: 'width:' + progress + '%' })), h('small', { class: 'muted' }, progress + ' % · ' + (live && live.progress !== null ? 'vom Drucker' : 'nach Zeit geschätzt'))) : null,
			chips.length ? h('div', { class: 'chips' }, chips.map(function (c) { return h('span', { class: 'chip' }, c); })) : null,
			h('div', { style: 'display:flex;gap:8px;margin-top:11px;flex-wrap:wrap' },
				primary,
				run.status === 'ruesten' && (run.setup_min === null || run.setup_min === undefined) ? h('button', { class: 'btn', type: 'button', onclick: function (e) {
					var action = run.setup_src !== 'hand' ? 'ruesten' : (run.setup_pause_at ? 'weiter' : 'pause');
					e.target.disabled = true;
					runAct(run.id, action).then(function () { reload(); }).catch(function (err) { e.target.disabled = false; toast(err.message, true); });
				} }, run.setup_src !== 'hand' ? 'Rüstzeit selbst messen' : (run.setup_pause_at ? 'Weiter' : 'Pause')) : null,
				run.file && (run.status === 'freigegeben' || run.status === 'ruesten' || run.status === 'druckt') ? h('a', { class: 'btn', href: run.file.url }, ico('download'), '3MF') : null
			)
		);
	}

	function viewWorkflow() {
		var plan = can('fertigung.workflow.plan');
		var view = 'werkstatt';
		var data = null;
		var demand = null;
		pageHead('Produktion', 'Die nächsten Schritte für deine Werkstatt.', null);
		var tabs = h('div', { class: 'label-area', style: 'margin-bottom:16px' });
		var body = h('div');
		el.view.appendChild(tabs);
		el.view.appendChild(body);

		function select(name) {
			view = name;
			paint();
		}
		function paint() {
			tabs.textContent = '';
			[['werkstatt', 'Werkstatt'], ['auftraege', 'Kundenaufträge'], ['planung', 'Planung']].forEach(function (item) {
				if (item[0] !== 'werkstatt' && !plan) { return; }
				tabs.appendChild(h('button', { type: 'button', class: 'btn' + (view === item[0] ? ' primary' : ''), 'aria-pressed': view === item[0] ? 'true' : 'false', onclick: function () { select(item[0]); } }, item[1]));
			});
			body.textContent = '';
			if (!data) { paintSkeleton(body); return; }
			if (view === 'planung') {
				el.view.textContent = '';
				viewWorkflowPlanning();
				return;
			}
			if (view === 'auftraege') {
				body.appendChild(h('h3', null, 'Kundenaufträge mit Fertigungsbedarf'));
				body.appendChild(h('p', { class: 'muted small' }, 'Bedarf aus offenen Bestellungen. Mengen werden zusammengefasst; der Bestand ist nicht je Auftrag reserviert.'));
				if (!demand) { body.appendChild(h('p', { class: 'muted' }, 'Bedarf wird geladen …')); return; }
				var cards = demand.cards.filter(function (c) { return c.order_count > 0; });
				if (!cards.length) { body.appendChild(h('p', { class: 'muted' }, 'Kein offener Druckbedarf aus Bestellungen.')); }
				cards.forEach(function (c) {
					body.appendChild(h('div', { class: 'row-card' },
						h('div', { class: 'row-main' }, h('b', null, c.name), h('small', { class: 'muted' }, qty(c.qty) + ' Stück Druckbedarf · ' + c.order_count + (c.order_count === 1 ? ' Bestellung' : ' Bestellungen') + ' · Lager ' + qty(c.stock) + (c.order_labels.length ? ' · ' + c.order_labels.join(', ') : ''))),
						h('button', { class: 'btn', type: 'button', onclick: function () { el.view.textContent = ''; viewWorkflowPlanning(); } }, 'In Planung öffnen')));
				});
				return;
			}
			var cols = data.columns;
			var pending = cols.zu_melden.concat(cols.freigegeben);
			body.appendChild(h('h3', null, 'Jetzt in der Werkstatt'));
			if (!pending.length && !cols.im_druck.length) { body.appendChild(h('p', { class: 'muted' }, 'Gerade wartet keine Platte.')); }
			pending.forEach(function (run) { body.appendChild(runCard(run, load, plan)); });
			cols.im_druck.forEach(function (run) { body.appendChild(runCard(run, load, plan)); });
			if (data.assembly && UI.assemblyLane) {
				var assembly = h('div');
				body.appendChild(assembly);
				UI.assemblyLane(assembly, { board: data.assembly, cards: [], plan: false, demandLoaded: false, reload: load });
			}
		}
		function load() {
			return api('workflow', { cache: true }).then(function (d) { data = d; S.wf = d; S.skew = d.now - Date.now() / 1000; paint(); }).catch(function (e) { body.textContent = ''; body.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}
		paint();
		load();
		if (plan) { api('workflow/bedarf').then(function (d) { demand = d; paint(); }).catch(function (e) { toast(e.message, true); }); }
		timers.push(poll(load, 60000));
	}

	function viewWorkflowPlanning() {
		var data = null;
		var demand = null;
		var selected = {};

		var plan = can('fertigung.workflow.plan');

		var actions = [];
		if (plan) {
			actions.push(h('button', { class: 'btn', type: 'button', onclick: openSettings }, ico('cog'), 'Einstellungen'));
			actions.push(h('button', { class: 'btn primary', type: 'button', onclick: function (e) {
				var button = e.currentTarget;
				button.disabled = true;
				api('workflow/bedarf').then(function (latest) {
					if (button.isConnected) { openPlan(latest, selected, load); }
				}).catch(function (err) { toast(err.message, true); }).finally(function () { button.disabled = false; });
			} }, 'Plan freigeben ▸'));
		}
		actions.unshift(h('button', { class: 'btn', type: 'button', onclick: function () { el.view.textContent = ''; viewWorkflow(); } }, '← Werkstatt'));
		pageHead('Planung', 'Bedarf und Platten planen.', actions);

		var alertBox = h('div');
		var steps = h('ol', { class: 'steps' });
		var board = h('div', { class: 'board' });
		var done = h('section', { class: 'done-strip' });
		var asmBox = h('div');
		el.view.appendChild(alertBox);
		el.view.appendChild(steps);
		el.view.appendChild(board);
		el.view.appendChild(done);
		el.view.appendChild(asmBox);

		function column(title, count, cards, empty) {
			return h('section', { class: 'col' },
				h('header', null, h('h3', null, title), h('span', { class: 'count' }, String(count))),
				h('div', { class: 'col-cards' }, cards.length ? cards : h('div', { class: 'empty muted' }, empty))
			);
		}

		function demandCard(c) {
			var on = !!selected[c.article_id];
			return h('article', { class: 'run-card demand' + (on ? ' on' : '') },
				h('div', { class: 'row-top' }, h('b', { class: 'run-title' }, c.name), h('span', { class: 'muted small' }, qty(c.qty) + ' Stk')),
				h('div', { class: 'muted', style: 'font-size:13px;margin-top:3px' }, c.sku + ' · Lager ' + qty(c.stock)),
				h('div', { class: 'chips' }, c.chips.map(function (x) { return h('span', { class: 'chip' }, x); }).concat(c.has_model ? [] : [h('a', { class: 'chip warn', href: '#/produkt/' + c.article_id + '/rev', title: 'Für diesen Artikel ist keine ungeslicte Projekt-3MF hinterlegt. Klicken, um sie hochzuladen.' }, 'keine 3MF – hochladen')])),
				plan ? h('button', { class: 'btn' + (on ? ' primary' : ''), type: 'button', style: 'margin-top:11px;width:100%', 'aria-pressed': on ? 'true' : 'false', onclick: function () { if (on) { delete selected[c.article_id]; } else { selected[c.article_id] = c.qty; } paint(); } }, on ? 'Im Plan ✓' : 'In Plan aufnehmen') : null
			);
		}

		function paint() {
			if (!data) { return; }
			var cols = data.columns;
			var dc = demand ? demand.cards : [];

			alertBox.textContent = '';
			(data.alerts || []).forEach(function (a) {
				alertBox.appendChild(h('div', { class: 'notice warn', style: 'margin-bottom:8px' },
					h('b', null, a.label + ' wird knapp. '),
					(a.coverage === null ? 'Reichweite unbekannt' : 'Reicht noch ' + Math.round(a.coverage) + ' Tage') + ' – Meldegrenze ' + a.threshold + ' Tage (Lieferzeit plus Puffer). Bestellen: ca. ' + Math.round(a.order_kg) + ' kg.'
				));
			});

			steps.textContent = '';
			[['1', 'Bedarf', dc.length], ['2', 'Freigegeben', cols.freigegeben.length], ['3', 'Im Druck', cols.im_druck.length], ['4', 'Ist melden', cols.zu_melden.length], ['5', 'Eingelagert', cols.erledigt.length]].forEach(function (s) {
				steps.appendChild(h('li', null, h('small', null, s[0]), h('b', null, s[1]), h('span', null, plan || s[0] !== '1' ? String(s[2]) : '–')));
			});

			board.textContent = '';
			board.appendChild(column('Bedarf', plan ? dc.length : 0, dc.map(demandCard), plan ? (demand ? 'Alles gedeckt.' : 'Wird berechnet …') : 'Den Bedarf sieht, wer Pläne freigeben darf.'));
			var reload = function () { load(); };
			board.appendChild(column('Freigegeben', cols.freigegeben.length, cols.freigegeben.map(function (r) { return runCard(r, reload, plan); }), 'Keine Platte wartet.'));
			board.appendChild(column('Im Druck', cols.im_druck.length, cols.im_druck.map(function (r) { return runCard(r, reload, plan); }), 'Nichts im Druck.'));
			board.appendChild(column('Ist melden', cols.zu_melden.length, cols.zu_melden.map(function (r) { return runCard(r, reload, plan); }), 'Nichts zu melden.'));

			done.textContent = '';
			done.appendChild(h('b', null, 'Heute eingelagert'));
			if (!cols.erledigt.length) { done.appendChild(h('span', { class: 'muted' }, 'noch nichts')); }
			cols.erledigt.forEach(function (r) {
				done.appendChild(h('a', { class: 'muted', href: '#/platte/' + r.id }, 'Platte ' + r.id + ' · ' + itemsLine(r)));
			});

			// Montage: Rohlinge und Kleinteile zu Halbzeugen und Modulen (pages/montage.js).
			if (UI.assemblyLane) {
				UI.assemblyLane(asmBox, { board: data.assembly, cards: demand ? demand.assembly : [], plan: plan, demandLoaded: !!demand, reload: function () { load(); loadDemand(); } });
			}
		}

		function load() {
			return api('workflow', { cache: true }).then(function (d) { data = d; S.wf = d; S.skew = d.now - Date.now() / 1000; paint(); }).catch(function (e) { board.textContent = ''; board.appendChild(h('div', { class: 'notice warn' }, e.message)); });
		}

		function loadDemand() {
			if (!plan) { return; }
			api('workflow/bedarf').then(function (d) { demand = d; paint(); }).catch(function (e) { toast(e.message, true); });
		}

		paintSkeleton(board);
		load();
		loadDemand();
		timers.push(poll(load, 60000));
	}

	function paintSkeleton(box) {
		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));
	}

	function openPlan(demand, selected, reload) {
		var cards = demand ? demand.cards : [];
		var body = h('div', { class: 'sheet-body' });
		var d;

		if (!cards.length) {
			body.appendChild(h('p', null, 'Es gibt gerade keinen Bedarf, der gedruckt werden müsste.'));
			dlg('Plan freigeben', body);
			return;
		}

		var picks = {};
		var chosen = Object.keys(selected).length ? selected : null;
		cards.forEach(function (c) { picks[c.article_id] = { on: chosen ? !!chosen[c.article_id] : c.has_model, qty: chosen && chosen[c.article_id] ? chosen[c.article_id] : c.qty }; });

		function readTilt(pick) {
			var invalid = !pick.tilt_x.validity.valid ? pick.tilt_x : (!pick.tilt_y.validity.valid ? pick.tilt_y : null);
			if (invalid) {
				invalid.closest('details').open = true;
				invalid.reportValidity();
				return null;
			}
			return { tilt_x: pick.tilt_x.valueAsNumber, tilt_y: pick.tilt_y.valueAsNumber };
		}

		var list = h('div', { class: 'pick-list' });
		cards.forEach(function (c) {
			var pick = picks[c.article_id];
			var cb = h('input', { type: 'checkbox', id: 'pl-' + c.article_id, checked: pick.on, disabled: !c.has_model, onchange: function (e) { pick.on = e.target.checked; } });
			var num = h('input', { class: 'field', type: 'number', min: '1', step: '1', value: String(pick.qty), 'aria-label': 'Menge ' + c.name, style: 'width:90px', oninput: function (e) { pick.qty = parseInt(e.target.value, 10) || 0; } });
			function tiltField(axis) {
				var label = axis.toUpperCase() + ' (°)';
				var field = h('input', { class: 'field', type: 'number', min: '-180', max: '180', step: 'any', required: true, value: String(c.print_tilt ? c.print_tilt['tilt_' + axis] : 0), 'aria-label': 'Kippwinkel ' + axis.toUpperCase() + ' für ' + c.name });
				pick['tilt_' + axis] = field;
				return h('label', null, label, field);
			}
			var note = h('small', { class: 'muted', role: 'status' }, c.print_tilt ? 'Gespeicherte Orientierung geladen.' : '');
			function saveTilt(angles) {
				return api('workflow/modell/' + c.article_id + '/orientierung', {
					method: 'POST',
					body: Object.assign({ model_key: c.model_key }, angles)
				}).then(function (saved) {
					pick.tilt_x.value = String(saved.tilt_x);
					pick.tilt_y.value = String(saved.tilt_y);
					note.textContent = 'Druckorientierung gespeichert.';
					clearPreview();
				});
			}
			var choose = h('button', { class: 'btn', type: 'button', style: 'margin-top:8px', onclick: function () {
				UI.choosePrintFace(c, function (tilt) {
					return saveTilt({ tilt_x: tilt.x, tilt_y: tilt.y });
				});
			} }, 'Auflagefläche im 3D-Modell wählen');
			var save = h('button', { class: 'btn', type: 'button', onclick: function () {
				var angles = readTilt(pick);
				if (!angles) { return; }
				[save, choose, pick.tilt_x, pick.tilt_y].forEach(function (control) { control.disabled = true; });
				saveTilt(angles).catch(function (err) { note.textContent = err.message; }).finally(function () {
					[save, choose, pick.tilt_x, pick.tilt_y].forEach(function (control) { control.disabled = false; });
				});
			} }, 'Kippwinkel speichern');
			list.appendChild(h('div', { class: 'pick-line plan-pick' },
				cb,
				h('label', { for: 'pl-' + c.article_id }, h('b', null, c.name), h('small', { class: 'muted' }, ' ' + c.sku + (c.has_model ? '' : ' · keine 3MF hinterlegt'))),
				num,
				c.has_model ? h('details', { class: 'plan-tilt' },
					h('summary', null, 'Teil kippen'),
					choose,
					h('div', { class: 'plan-tilt-fields' }, tiltField('x'), tiltField('y')),
					h('div', { class: 'label-area' }, save, note),
					h('small', { class: 'muted' }, 'Erst um X kippen, dann um Y. X und Y auf 0° stellt die ursprüngliche Drucklage wieder her.')
				) : null
			));
		});

		var printers = (S.wf && S.wf.printers) || [];
		var printerSel = h('select', { class: 'field', id: 'pl-printer', 'aria-label': 'Drucker' }, printers.map(function (p) { return h('option', { value: p.id }, p.name + (p.online ? '' : ' (offline)')); }));
		var out = h('div', { 'aria-live': 'polite', style: 'margin-top:14px' });
		var revision = 0;
		function clearPreview() {
			revision++;
			out.textContent = '';
		}
		list.addEventListener('input', clearPreview);
		printerSel.addEventListener('change', clearPreview);

		var previewBtn = h('button', { class: 'btn primary', type: 'button' }, 'Platten berechnen');
		previewBtn.addEventListener('click', function () {
			var items = [];
			for (var i = 0; i < cards.length; i++) {
				var c = cards[i], pick = picks[c.article_id];
				if (!pick.on || !c.has_model || pick.qty <= 0) { continue; }
				var angles = readTilt(pick);
				if (!angles) { return; }
				items.push(Object.assign({ article_id: c.article_id, qty: pick.qty, model_key: c.model_key }, angles));
			}
			if (!items.length) { toast('Bitte mindestens eine Position wählen.', true); return; }
			if (!printerSel.value) { toast('Kein Bambu-Drucker angelegt.', true); return; }
			var requestedRevision = revision;
			previewBtn.disabled = true;
			out.textContent = 'Platten werden angeordnet …';
			api('workflow/vorschau', { method: 'POST', body: { items: items, printer: printerSel.value } }).then(function (r) {
				previewBtn.disabled = false;
				if (requestedRevision === revision) { showPreview(out, r, d, reload); }
			}).catch(function (e) {
				previewBtn.disabled = false;
				if (requestedRevision !== revision) { return; }
				out.textContent = '';
				out.appendChild(h('div', { class: 'notice warn' }, e.message));
			});
		});

		body.appendChild(h('p', { class: 'muted', style: 'margin-top:0' }, 'Wähle, was gebaut werden soll. Die Platten werden angeordnet; beim Freigeben lassen sie sich gleich automatisch slicen und an den Drucker schicken – oder später von der Plattenseite aus.'));
		body.appendChild(list);
		body.appendChild(h('div', { style: 'display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:12px' }, h('label', { for: 'pl-printer', class: 'muted' }, 'Drucker'), printerSel, previewBtn));
		body.appendChild(out);
		d = dlg('Plan freigeben', body, true);
	}

	// Anordnung auf dem Bett als aufklappbarer Block; die Zeichnung liefert die Bambu-Seite.
	function layoutBlock(layout, open) {
		if (!layout || !layout.items || !layout.items.length || !UI.plateView) { return null; }
		return h('details', { class: 'adv', open: !!open, style: 'margin-top:12px' },
			h('summary', null, 'Anordnung auf dem Bett (' + layout.items.length + ' Teile)'),
			UI.plateView(layout));
	}

	function showPreview(out, r, d, reload) {
		out.textContent = '';
		(r.warnings || []).forEach(function (w) { out.appendChild(h('div', { class: 'notice warn', style: 'margin-bottom:8px' }, w)); });

		var total = 0;
		var rows = h('tbody');
		r.plates.forEach(function (p, i) {
			total += p.est_minutes;
			rows.appendChild(h('tr', null,
				h('td', null, h('b', null, 'Platte ' + (i + 1))),
				h('td', null, p.printer),
				h('td', null, p.items.map(function (x) { return qty(x.qty) + '× ' + x.name; }).join(', ')),
				h('td', { class: 'num' }, p.est_minutes ? 'ca. ' + minTxt(p.est_minutes) : '–'),
				h('td', null, h('span', { class: 'tag now' }, '3MF erzeugt'))
			));
		});

		out.appendChild(h('div', { class: 'card', style: 'padding:0;overflow:auto' }, h('table', { class: 'list' },
			h('thead', null, h('tr', null, h('th', null, 'Platte'), h('th', null, 'Drucker'), h('th', null, 'Inhalt'), h('th', { class: 'num' }, 'Dauer'), h('th', null, 'Datei'))),
			rows
		)));

		r.plates.forEach(function (p, i) {
			var block = layoutBlock(p.layout, r.plates.length === 1);
			if (block) { block.querySelector('summary').textContent = 'Platte ' + (i + 1) + ': Anordnung auf dem Bett (' + p.layout.items.length + ' Teile)'; out.appendChild(block); }
		});

		if (r.material && r.material.length) {
			out.appendChild(h('div', { class: 'card', style: 'margin-top:12px' }, h('b', null, 'Filament'), materialRows(r.material)));
		}

		var lbl = h('input', { type: 'checkbox', id: 'pl-label', checked: true });
		var slc = h('input', { type: 'checkbox', id: 'pl-slice', checked: true });
		var release = h('button', { class: 'btn primary', type: 'button' }, 'Freigeben');
		release.addEventListener('click', function () {
			release.disabled = true;
			api('workflow/freigeben', { method: 'POST', body: { plate_ids: r.plates.map(function (p) { return p.plate_id; }), labels: lbl.checked, slice: slc.checked } }).then(function (res) {
				var msg = res.runs.length + (res.runs.length === 1 ? ' Platte freigegeben' : ' Platten freigegeben');
				if (res.label) { msg += ' · ' + res.label.message; }
				if (res.slice) { msg += ' · ' + res.slice.message; }
				toast(msg, !!(res.label && !res.label.ok) || !!(res.slice && !res.slice.ok));
				d.close();
				reload();
			}).catch(function (e) { release.disabled = false; toast(e.message, true); });
		});

		out.appendChild(h('div', { style: 'display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-top:12px' },
			h('span', { class: 'muted' }, r.plates.length + ' Platten · Druckzeit gesamt ca. ' + minTxt(total)),
			h('label', { class: 'chk', for: 'pl-label' }, lbl, ' Etiketten drucken'),
			h('label', { class: 'chk', for: 'pl-slice', title: 'Der Slicing-Worker slict jede Platte und legt sie in die Warteschlange des Druckers. Gedruckt wird erst, wenn die Platte am Drucker als frei bestätigt ist.' }, slc, ' Automatisch slicen und an den Drucker'),
			release
		));
	}

	function openSettings() {
		var body = h('div', { class: 'sheet-body' }, 'Wird geladen …');
		var d = dlg('Workflow-Einstellungen', body, true);

		api('workflow/einstellungen').then(function (r) {
			var s = r.settings;
			body.textContent = '';

			var printer = h('select', { class: 'field', id: 'ws-printer' }, [h('option', { value: '' }, '– keiner –')].concat(r.queue_printers.map(function (p) { return h('option', { value: p.id, selected: p.id === s.label_printer }, p.name + (p.online ? '' : ' (offline)')); })));
			var roll = h('select', { class: 'field', id: 'ws-roll' }, r.rolls.map(function (x) { return h('option', { value: x.id, selected: x.id === s.label_roll }, x.label); }));
			var rollHint = h('small', { class: 'muted' }, '');
			function hint() { var cur = r.rolls.filter(function (x) { return x.id === roll.value; })[0]; rollHint.textContent = cur ? cur.hint : ''; }
			roll.addEventListener('change', hint); hint();
			var copies = h('select', { class: 'field', id: 'ws-copies' }, [1, 2, 3].map(function (n) { return h('option', { value: String(n), selected: n === s.label_copies }, String(n)); }));
			var auto = h('input', { type: 'checkbox', id: 'ws-auto', checked: !!s.label_auto });
			var hide = h('input', { type: 'checkbox', id: 'ws-hide', checked: !!s.hide_wpadmin });
			var lock = h('input', { type: 'checkbox', id: 'ws-lock', checked: !!s.lock_wpadmin, disabled: !r.webmaster });
			var fLead = h('input', { class: 'field', type: 'number', id: 'ws-flead', min: '0', max: '120', value: String(s.filament_lead_days) });
			var fSafe = h('input', { class: 'field', type: 'number', id: 'ws-fsafe', min: '0', max: '60', value: String(s.filament_safety_days) });
			var shiftEnd = h('input', { class: 'field', type: 'time', id: 'ws-shift-end', value: s.shift_end });
			var shiftLead = h('input', { class: 'field', type: 'number', id: 'ws-shift-lead', min: '0', max: '8', step: '0.5', value: String(s.shift_lead_h) });
			var longH = h('input', { class: 'field', type: 'number', id: 'ws-long-h', min: '0.5', max: '48', step: '0.5', value: String(s.long_h) });
			var weeks = h('input', { class: 'field', type: 'number', id: 'ws-weeks', min: '1', max: '26', value: String(s.weeks) });
			var setupPlan = h('input', { class: 'field', type: 'number', id: 'ws-setup-plan', min: '0', max: '240', step: '0.5', value: String(s.setup_plan_min) });
			var cover = h('input', { class: 'field', type: 'number', id: 'ws-cover', min: '0', max: '12', step: '0.5', value: String(s.cover_weeks) });
			var skipPos = h('input', { type: 'checkbox', id: 'ws-skip-pos', checked: !!s.skip_pos });
			var autoPlan = h('input', { type: 'checkbox', id: 'ws-auto-plan', checked: !!s.auto_plan });
			var autoCap = h('input', { class: 'field', type: 'number', id: 'ws-auto-cap', min: '0', max: '50', value: String(s.auto_plan_cap) });
			var autoJit = h('input', { type: 'checkbox', id: 'ws-auto-jit', checked: s.auto_plan_jit === undefined ? true : !!s.auto_plan_jit });
			var autoLead = h('input', { class: 'field', type: 'number', id: 'ws-auto-lead', min: '0', max: '240', value: String(s.auto_slice_lead_min === undefined ? 15 : s.auto_slice_lead_min) });
			var autoInt = h('input', { class: 'field', type: 'number', id: 'ws-auto-int', min: '0', max: '168', value: String(s.auto_plan_interval_h === undefined ? 24 : s.auto_plan_interval_h) });
			var autoStart = h('input', { type: 'checkbox', id: 'ws-auto-start', checked: s.auto_start === undefined ? true : !!s.auto_start });
			var autoAge = h('input', { class: 'field', type: 'number', id: 'ws-auto-age', min: '0', max: '720', value: String(s.auto_start_max_age_h === undefined ? 24 : s.auto_start_max_age_h) });
			var dayNames = ['', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
			var winInputs = {};
			var winGrid = h('div', { class: 'form-grid' });
			for (var wd = 1; wd <= 7; wd++) {
				winInputs[wd] = h('input', { class: 'field', type: 'text', id: 'ws-win-' + wd, placeholder: 'z. B. 06:00-07:00, 17:00-23:00', value: (s.print_windows && s.print_windows[wd]) || '' });
				winGrid.appendChild(h('div', null, h('label', { for: 'ws-win-' + wd }, dayNames[wd]), winInputs[wd]));
			}
			var winBuffer = h('input', { class: 'field', type: 'number', id: 'ws-win-buffer', min: '0', max: '120', value: String(s.window_buffer_min) });
			winGrid.appendChild(h('div', null, h('label', { for: 'ws-win-buffer' }, 'Fertig spätestens vor Fensterende (Minuten)'), winBuffer));

			var fields = h('fieldset', { class: 'fieldset' }, h('legend', null, 'Was auf dem Etikett steht'));
			var boxes = {};
			r.fields.forEach(function (f) {
				boxes[f.id] = h('input', { type: 'checkbox', id: 'ws-f-' + f.id, checked: s.label_fields.indexOf(f.id) > -1 });
				fields.appendChild(h('label', { class: 'chk', for: 'ws-f-' + f.id }, boxes[f.id], ' ' + f.label));
			});

			body.appendChild(h('h4', { class: 'sec' }, 'Etikett'));
			body.appendChild(h('div', { class: 'form-grid' },
				h('div', null, h('label', { for: 'ws-printer' }, 'Etikettendrucker'), printer, r.queue_printers.length ? null : h('small', { class: 'muted' }, 'Noch keiner angelegt: unter Verwaltung → Etikettendrucker.')),
				h('div', null, h('label', { for: 'ws-roll' }, 'Rolle / Größe'), roll, rollHint),
				h('div', null, h('label', { for: 'ws-copies' }, 'Kopien je Platte'), copies)
			));
			body.appendChild(fields);
			body.appendChild(h('label', { class: 'chk', for: 'ws-auto', style: 'margin-top:10px' }, auto, ' Beim Freigeben des Plans automatisch drucken'));
			body.appendChild(h('h4', { class: 'sec' }, 'Plattenwechsel (Zeitfenster)'));
			body.appendChild(winGrid);
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Wann du Platten am Drucker wechseln kannst. Ist eine Platte frei, wählt das ERP die nächste: zuerst Platten für offene Bestellungen, dann die Reihenfolge, mit der alles am frühesten fertig ist. Leer lassen heißt: an diesem Tag kein Wechsel. Sind alle Tage leer, gilt: Wechsel jederzeit.'));
			body.appendChild(h('h4', { class: 'sec' }, 'Platten über Nacht (ohne Warteschlange)'));
			body.appendChild(h('div', { class: 'form-grid' },
				h('div', null, h('label', { for: 'ws-shift-end' }, 'Feierabend'), shiftEnd),
				h('div', null, h('label', { for: 'ws-shift-lead' }, 'Lange Platten vorn ab (Stunden vor Feierabend)'), shiftLead),
				h('div', null, h('label', { for: 'ws-long-h' }, 'Als lang gilt ab (Stunden Druck)'), longH)
			));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Tagsüber kommen die kurzen Platten zuerst, damit du sie wechseln kannst. Ab der Vorlaufzeit vor Feierabend steht die längste vorn: Sie wird gestartet und läuft über Nacht.'));
			body.appendChild(h('h4', { class: 'sec' }, 'Rüsten'));
			body.appendChild(h('div', { class: 'form-grid' },
				h('div', null, h('label', { for: 'ws-setup-plan' }, 'Geplante Rüstzeit je Platte (Minuten)'), setupPlan)
			));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Das ist das Soll für „Soll gegen Ist“. Gemessen wird die Handarbeit: Platte räumen, Filament und Düse prüfen, Datei laden – nicht die Zeit, in der die Datei zum Drucker hochgeladen wird.'));
			body.appendChild(h('h4', { class: 'sec' }, 'Hochrechnung'));
			body.appendChild(h('div', { class: 'form-grid' },
				h('div', null, h('label', { for: 'ws-weeks' }, 'Verkaufsverlauf (Wochen)'), weeks),
				h('div', null, h('label', { for: 'ws-cover' }, 'Bestand soll reichen für (Wochen)'), cover)
			));
			body.appendChild(h('label', { class: 'chk', for: 'ws-skip-pos', style: 'margin-top:10px' }, skipPos, ' In der Kasse angelegte Produkte ausklammern'));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Sie erzeugen dann keinen Bedarf, keine Karte „Platte planen“ auf „Heute“ und keinen Nachbestell-Alarm im Einkauf – auch wenn ihr Bestand unter dem Soll liegt.'));

			body.appendChild(h('h4', { class: 'sec' }, 'Nachproduktion'));
			body.appendChild(h('label', { class: 'chk', for: 'ws-auto-plan' }, autoPlan, ' Automatisch planen (Platten anordnen und slicen)'));
			body.appendChild(h('div', { class: 'form-grid' },
				h('div', null, h('label', { for: 'ws-auto-cap' }, 'Höchstens so viele offene automatische Platten (0 = unbegrenzt)'), autoCap)
			));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Aus dem Netto-Bedarf je Artikel entstehen Platten, sobald Aufträge oder der Mindestbestand es verlangen. Platten für Aufträge kommen vor Platten fürs Lager. Ist die Obergrenze erreicht, wartet der Rest, bis Platten fertig sind.'));

			body.appendChild(h('div', { class: 'form-grid' },
				h('div', null, h('label', { for: 'ws-auto-int' }, 'Bedarf prüfen alle … Stunden (0 = laufend)'), autoInt)
			));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Neue Platten entstehen nur aus dem Bedarf der letzten Prüfung. Neuer Bedarf dazwischen wartet auf die nächste Prüfung. ' + (r.auto_plan_last ? 'Letzte Prüfung: ' + new Date(r.auto_plan_last * 1000).toLocaleString('de-DE') + '.' : 'Die erste Prüfung steht noch aus.') + ' Beim Ändern des Werts prüft das ERP sofort neu.'));

			body.appendChild(h('label', { class: 'chk', for: 'ws-auto-jit' }, autoJit, ' Erst slicen, wenn der Drucker druckbereit ist (nicht auf Vorrat)'));
			body.appendChild(h('div', { class: 'form-grid' },
				h('div', null, h('label', { for: 'ws-auto-lead' }, 'Nächste Platte so viele Minuten vor Druckende slicen'), autoLead)
			));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Der Bedarf wird unmittelbar vor dem Slicen neu gerechnet, damit die Platte voll wird. Es liegt höchstens eine Platte je Drucker bereit.'));

			body.appendChild(h('h4', { class: 'sec' }, 'Automatischer Start'));
			body.appendChild(h('label', { class: 'chk', for: 'ws-auto-start' }, autoStart, ' Nach „Platte frei“ automatisch starten'));
			body.appendChild(h('div', { class: 'form-grid' },
				h('div', null, h('label', { for: 'ws-auto-age' }, 'Wartende Jobs starten nicht mehr nach … Stunden (0 = kein Limit)'), autoAge)
			));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Der Start bleibt gesperrt, solange der Drucker offline ist, pausiert, einen Fehlercode meldet oder eine Wartung überfällig ist.'));

			body.appendChild(h('h4', { class: 'sec' }, 'Filament nachbestellen'));
			body.appendChild(h('div', { class: 'form-grid' },
				h('div', null, h('label', { for: 'ws-flead' }, 'Lieferzeit (Tage)'), fLead),
				h('div', null, h('label', { for: 'ws-fsafe' }, 'Sicherheitspuffer (Tage)'), fSafe)
			));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Der Alarm kommt, wenn der Bestand einer Farbe bei dem Verbrauch der letzten 4 Wochen kürzer reicht als Lieferzeit plus Puffer.'));
			body.appendChild(h('h4', { class: 'sec' }, 'WordPress-Admin'));
			body.appendChild(h('label', { class: 'chk', for: 'ws-hide' }, hide, ' wp-admin nur für die Website: ERP-Menüs ausblenden, ERP-Nutzer ohne Websiteverwaltung nach der Anmeldung ins ERP leiten'));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Das wp-admin zeigt dann nur noch die Website. Die Seiten bleiben erreichbar und werden im ERP weiter eingebettet angezeigt.'));
			body.appendChild(h('label', { class: 'chk', for: 'ws-lock', style: 'margin-top:10px' }, lock, ' wp-admin sperren: nur der Webmaster (Website-Verwaltung) kommt hinein, alle anderen landen im ERP'));
			body.appendChild(h('div', { class: 'muted small', style: 'margin-top:4px' }, r.webmaster ? 'Offen bleiben nur das eigene Profil (Passwort) und die zwei eingebetteten Shop-Seiten im ERP. Teste vorher mit einem zweiten Konto, dass du selbst nicht ausgesperrt wirst – der Webmaster ist nie betroffen.' : 'Das ändert nur der Webmaster.'));

			var save = h('button', { class: 'btn primary', type: 'button', style: 'margin-top:16px' }, 'Speichern');
			save.addEventListener('click', function () {
				save.disabled = true;
				api('workflow/einstellungen', { method: 'POST', body: {
					label_printer: printer.value, label_roll: roll.value, label_copies: parseInt(copies.value, 10), label_auto: auto.checked ? 1 : 0,
					label_fields: Object.keys(boxes).filter(function (k) { return boxes[k].checked; }),
					weeks: parseInt(weeks.value, 10), cover_weeks: parseFloat(cover.value), hide_wpadmin: hide.checked ? 1 : 0, lock_wpadmin: lock.checked ? 1 : 0,
					filament_lead_days: parseInt(fLead.value, 10), filament_safety_days: parseInt(fSafe.value, 10),
					shift_end: shiftEnd.value, shift_lead_h: parseFloat(shiftLead.value), long_h: parseFloat(longH.value), setup_plan_min: parseFloat(setupPlan.value) || 0,
					skip_pos: skipPos.checked ? 1 : 0,
					auto_plan: autoPlan.checked ? 1 : 0,
					auto_plan_cap: parseInt(autoCap.value, 10) || 0,
					auto_start: autoStart.checked ? 1 : 0,
					auto_plan_jit: autoJit.checked ? 1 : 0,
					auto_slice_lead_min: parseInt(autoLead.value, 10) || 0,
					auto_plan_interval_h: parseInt(autoInt.value, 10) || 0,
					auto_start_max_age_h: parseInt(autoAge.value, 10) || 0,
					print_windows: Object.keys(winInputs).reduce(function (o, k) { o[k] = winInputs[k].value; return o; }, {}),
					window_buffer_min: parseInt(winBuffer.value, 10) || 0
				} }).then(function () { toast('Gespeichert'); d.close(); }).catch(function (e) { save.disabled = false; toast(e.message, true); });
			});
			body.appendChild(save);
		}).catch(function (e) { body.textContent = ''; body.appendChild(h('div', { class: 'notice warn' }, e.message)); });
	}

	/* ---------- Platte (mobile Seite hinter dem QR-Code) ---------- */

	function viewRun(id) {
		var box = h('div', { class: 'runpage' });
		el.view.appendChild(box);
		setHead('Platte ' + id, 'Workflow');

		var run = null;
		var reasons = [];
		var canPlan = false;
		var reportPending = false;
		var reportDraft = null;

		function reloadFromServer() {
			return api('runs/' + id, { cache: true }).then(function (r) {
				run = r.run; run.fetched = Math.floor(Date.now() / 1000);
				reasons = r.reasons; canPlan = r.plan;
				paint();
			}).catch(function (e) {
				box.textContent = '';
				box.appendChild(h('div', { class: 'notice warn' }, e.message));
			});
		}

		function act(action) {
			return runAct(id, action).then(function (r) {
				if (r && r.queued) { localAdvance(run, action); toast('Offline vorgemerkt'); paint(); return; }
				run = r.run; run.fetched = Math.floor(Date.now() / 1000); paint();
			}).catch(function (e) { toast(e.message, true); });
		}

		function nowTs() { return run.now + (Date.now() / 1000 - run.fetched); }

		function bigButton(label, onClick, kind) {
			return h('button', { class: 'bigbtn' + (kind ? ' ' + kind : ''), type: 'button', onclick: function (e) { e.target.disabled = true; onClick(); } }, label);
		}

		function paint() {
			box.textContent = '';
			if (!run) { return; }
			setHead('Platte ' + run.id, run.printer || 'Workflow');

			box.appendChild(h('div', { class: 'run-head' },
				h('div', { class: 'eyebrow' }, [run.printer, RUN_STATUS[run.status] || run.status].filter(Boolean).join(' · ')),
				h('h2', null, 'Platte ' + run.id),
				h('div', { class: 'run-items' }, itemsLine(run)),
				h('div', { class: 'muted' }, [run.est_minutes ? 'ca. ' + minTxt(run.est_minutes) : '', run.batch ? 'Plan ' + run.batch : ''].filter(Boolean).join(' · '))
			));

			if (run.status === 'freigegeben' || run.status === 'ruesten') {
				var lay = layoutBlock(run.layout, false);
				if (lay) { box.appendChild(lay); }
				// Ohne bestätigt leere Platte schickt die Warteschlange keinen Druck an den Drucker.
				if (run.bed && !run.bed.clear) {
					var freeBtn = h('button', { class: 'btn primary', type: 'button', onclick: function () {
						freeBtn.disabled = true;
						api('runs/' + id + '/platte-frei', { method: 'POST' }).then(function (r) { toast(r.message); if (r.run) { run = r.run; run.fetched = Math.floor(Date.now() / 1000); } paint(); }).catch(function (e) { freeBtn.disabled = false; toast(e.message, true); });
					} }, 'Platte ist frei');
					box.appendChild(h('div', { class: 'card' }, h('b', null, 'Platte am Drucker räumen'), h('div', { class: 'muted small', style: 'margin:4px 0 8px' }, 'Der letzte Druck liegt womöglich noch auf dem Bett. Erst nach dem Bestätigen startet ein Auftrag aus der Warteschlange.'), freeBtn));
				}
			}

			if (run.status === 'freigegeben') {
				box.appendChild(h('div', { class: 'card stepcard' }, h('div', { class: 'stepno' }, '1'), h('div', null, h('b', null, 'Datei an den Drucker'), h('div', { class: 'muted small' }, run.file ? 'Automatisch slicen lassen – oder die Projekt-3MF von Hand im Slicer öffnen' : 'Keine Datei hinterlegt'))));
				var qc = queueCard(run.queue);
				if (qc) { box.appendChild(qc); }
				var sc = slotCard();
				if (sc) { box.appendChild(sc); }
				if (run.file) { box.appendChild(h('a', { class: 'btn wide', href: run.file.url, style: 'margin-bottom:12px;min-height:52px' }, ico('download'), '3MF herunterladen')); }
				box.appendChild(h('div', { class: 'card' },
					h('div', { class: 'stepcard' }, h('div', { class: 'stepno alt' }, '2'), h('div', null, h('b', null, 'Material bereit?'), h('div', { class: 'muted small' }, 'Die Rolle wird beim Melden abgezogen'))),
					run.material && run.material.length ? materialRows(run.material) : h('div', { class: 'muted small', style: 'margin-top:8px' }, 'Für diese Artikel ist kein Gewicht hinterlegt.')
				));
				box.appendChild(setupEditButton());
				box.appendChild(h('div', { class: 'run-foot' }, bigButton('Rüsten starten ▶', function () { act('ruesten'); }), h('div', { class: 'muted small center' }, 'Die Rüstzeit läuft ab dem Tippen – mit „Pause“ hältst du sie an')));
			} else if (run.status === 'ruesten') {
				box.appendChild(timeCard([['Rüstzeit', clock(run.setup_src === 'hand' || (run.setup_min !== null && run.setup_min !== undefined) ? setupSeconds(run, nowTs()) : nowTs() - run.setup), setupNote(run)]]));
				if (run.setup_min === null || run.setup_min === undefined) {
					box.appendChild(h('button', { class: 'btn wide', type: 'button', onclick: function (e) {
						e.target.disabled = true;
						act(run.setup_src !== 'hand' ? 'ruesten' : (run.setup_pause_at ? 'weiter' : 'pause'));
					} }, run.setup_src !== 'hand' ? 'Rüstzeit selbst messen' : (run.setup_pause_at ? 'Weiter' : 'Pause')));
				}
				box.appendChild(setupEditButton());
				var qc2 = queueCard(run.queue);
				if (qc2) { box.appendChild(qc2); }
				var sc2 = slotCard();
				if (sc2) { box.appendChild(sc2); }
				if (run.file) { box.appendChild(h('a', { class: 'btn wide', href: run.file.url, style: 'margin-bottom:12px' }, ico('download'), '3MF herunterladen')); }
				box.appendChild(h('div', { class: 'run-foot' }, bigButton('Druck gestartet ▶', function () { act('druckstart'); }), h('div', { class: 'muted small center' }, 'Wird automatisch erkannt, wenn der Drucker verbunden ist')));
			} else if (run.status === 'druckt') {
				var live = run.live;
				var est = run.est_minutes ? Math.min(99, Math.round((printSeconds(run, nowTs()) / 60) / run.est_minutes * 100)) : null;
				var pct = live && live.progress !== null ? live.progress : est;

				box.appendChild(h('div', { class: 'card' },
					h('div', { class: 'row-top' }, h('b', null, 'druckt'), h('span', { class: 'muted' }, live && live.remaining !== null ? 'noch ' + minTxt(live.remaining) : '')),
					pct !== null ? h('div', { class: 'bar big', role: 'progressbar', 'aria-valuenow': pct, 'aria-valuemin': 0, 'aria-valuemax': 100, 'aria-label': 'Fortschritt' }, h('i', { style: 'width:' + pct + '%' })) : null,
					h('div', { class: 'row-top muted small', style: 'margin-top:8px' }, h('span', null, pct !== null ? pct + ' %' : ''), live && live.nozzle !== null ? h('span', null, 'Düse ' + Math.round(live.nozzle) + ' °C · Bett ' + Math.round(live.bed) + ' °C') : null),
					h('div', { class: 'muted small' }, live ? 'Live vom Drucker (Bambu)' : 'Schätzung nach Zeit – der Drucker meldet nichts')
				));
				box.appendChild(timeCard([['Rüstzeit', clock(setupSeconds(run, nowTs(), run.print)), setupNote(run)], ['Druckzeit', clock(printSeconds(run, nowTs())), (run.print_pause_at ? 'pausiert' : 'läuft') + (run.print_src === 'drucker' ? ' · Zeit vom Drucker' : '')]]));
				box.appendChild(setupEditButton());
				if (run.file) { box.appendChild(h('a', { class: 'btn wide', href: run.file.url, style: 'margin-bottom:12px' }, ico('download'), '3MF herunterladen')); }
				box.appendChild(h('div', { class: 'run-foot' }, bigButton('Druck fertig ▶', function () { act('druckende'); }), h('button', { class: 'btn wide', type: 'button', onclick: function () { run.status = 'zu_melden'; paint(); } }, 'Direkt Ist-Menge melden')));
			} else if (run.status === 'zu_melden') {
				box.appendChild(timeCard([['Rüstzeit', clock(setupSeconds(run, nowTs(), run.print || run.print_end || nowTs())), setupNote(run)], ['Druckzeit', clock(printSeconds(run, nowTs(), run.print_end || nowTs())), (run.print_failed ? 'Druck fehlgeschlagen' : 'beendet') + (run.print_src === 'drucker' ? ' · Zeit vom Drucker' : '')]]));
				box.appendChild(setupEditButton());
				reportDraft = reportDraft || reportForm();
				box.appendChild(reportDraft);
			} else if (run.status === 'erledigt') {
				// Nach dem Einlagern direkt weiterarbeiten: Die Platte kann hier
				// freigegeben werden, ohne zurück zur Druckerübersicht zu springen.
				if (!reportPending && run.bed && !run.bed.clear) {
					var clearDoneBtn = h('button', { class: 'btn primary', type: 'button', onclick: function () {
						clearDoneBtn.disabled = true;
						api('runs/' + id + '/platte-frei', { method: 'POST' }).then(function (r) {
							toast(r.message);
							if (r.run) { run = r.run; run.fetched = Math.floor(Date.now() / 1000); }
							paint();
						}).catch(function (e) { clearDoneBtn.disabled = false; toast(e.message, true); });
					} }, 'Platte ist leer geräumt – freigeben');
					box.appendChild(h('div', { class: 'card' },
						h('b', null, 'Nächster Schritt am Drucker'),
						h('div', { class: 'muted small', style: 'margin:4px 0 8px' }, 'Nach dem Abnehmen der Teile kannst du die Platte hier freigeben. Danach kann die Warteschlange den nächsten Druck starten.'),
						clearDoneBtn
					));
				}
				box.appendChild(doneCard());
			} else {
				box.appendChild(h('div', { class: 'notice warn' }, 'Diese Platte wurde abgebrochen.'));
			}

			box.appendChild(h('a', { class: 'btn', href: '#/prozess/run/' + id }, 'Klärfälle zur Platte'));

			if (canPlan && (run.status === 'freigegeben' || run.status === 'ruesten' || run.status === 'druckt' || run.status === 'zu_melden')) {
				box.appendChild(h('div', { class: 'run-more' },
					h('button', { class: 'btn', type: 'button', onclick: function () { api('runs/' + id + '/etikett', { method: 'POST' }).then(function (r) { toast(r.message); }).catch(function (e) { toast(e.message, true); }); } }, 'Etikett nochmal drucken'),
					h('button', { class: 'btn', type: 'button', style: 'color:var(--error)', onclick: function () { if (window.confirm('Platte abbrechen? Es wird nichts gebucht.')) { act('abbrechen'); } } }, 'Abbrechen')
				));
			}
		}

		// Platz im Plan der Druck-Warteschlange (Zeitfenster zum Plattenwechsel).
		function slotCard() {
			var slot = run.slot;
			if (!slot) { return null; }
			var src = slot.source === 'gcode' ? 'Dauer aus dem G-Code' : (slot.source === 'schaetzung' ? 'Dauer geschätzt aus den Artikeldaten' : 'Dauer unbekannt, mit 1 h gerechnet');
			var card = h('div', { class: 'card', style: 'margin-bottom:12px' },
				h('b', null, 'Nr. ' + slot.pos + ' im Druckplan'),
				h('div', { class: 'muted small', style: 'margin-top:4px' }, 'Start ca. ' + planTime(slot.start) + ' · fertig ca. ' + planTime(slot.end) + ' · ' + minTxt(slot.minutes) + ' (' + src + ')'),
				h('div', { class: 'muted small' }, slot.pinned ? 'Von Hand als Nächstes gewählt.' : (slot.order ? 'Enthält Teile für offene Bestellungen – kommt vor den Lagerplatten.' : 'Platte fürs Lager.'))
			);
			if (canPlan) {
				var b = h('button', { class: 'btn', type: 'button', style: 'margin-top:8px', onclick: function () {
					b.disabled = true;
					api('runs/' + id + '/als-naechstes', { method: 'POST' }).then(function (r) { toast(r.message); if (r.run) { run = r.run; run.fetched = Math.floor(Date.now() / 1000); } paint(); }).catch(function (e) { b.disabled = false; toast(e.message, true); });
				} }, slot.pinned ? 'Wahl „als Nächstes“ aufheben' : 'Als Nächstes drucken');
				card.appendChild(b);
			}
			return card;
		}

		// Stand von Slicen und Druck-Warteschlange, mit dem passenden nächsten Schritt.
		function queueCard(q) {
			if (!q) { return null; }
			var tone = q.state === 'slice_failed' || q.state === 'print_failed' || q.state === 'unclear' ? 'notice warn' : 'card';
			var card = h('div', { class: tone, style: 'margin-bottom:12px' });
			if (q.state === 'none') {
				if (!q.can_slice) { return null; }
				card.appendChild(h('b', null, 'Automatisch slicen'));
				card.appendChild(h('div', { class: 'muted small', style: 'margin:4px 0 8px' }, 'Der Slicing-Worker slict die Platte und legt sie in die Warteschlange des Druckers. Gedruckt wird, sobald der Drucker frei und die Platte als frei bestätigt ist.'));
			} else {
				card.appendChild(h('b', null, q.text));
				if (q.error) { card.appendChild(h('div', { class: 'small', style: 'margin-top:4px' }, q.error)); }
			}
			var row = h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap;margin-top:8px' });
			function button(label, action) {
				var b = h('button', { class: 'btn primary', type: 'button', onclick: function () {
					b.disabled = true;
					api('runs/' + id + '/' + action, { method: 'POST' }).then(function (r) { toast(r.message); if (r.run) { run = r.run; run.fetched = Math.floor(Date.now() / 1000); } paint(); }).catch(function (e) { b.disabled = false; toast(e.message, true); });
				} }, label);
				return b;
			}
			if (q.can_slice) { row.appendChild(button(q.state === 'slice_failed' ? 'Erneut slicen' : 'Automatisch slicen und an den Drucker', 'slicen')); }
			if (q.can_requeue) { row.appendChild(button('Erneut in die Warteschlange', 'erneut')); }
			if (q.state === 'unclear') { row.appendChild(h('a', { class: 'btn', href: '#/bambu' }, 'Zu den Aufträgen')); }
			if (row.childNodes.length) { card.appendChild(row); }
			return card;
		}

		function setupEditButton() {
			return h('button', { class: 'btn wide', type: 'button', onclick: function () {
				var cur = run.setup_min !== null && run.setup_min !== undefined ? String(run.setup_min).replace('.', ',') : '';
				var v = window.prompt('Rüstzeit in Minuten (leer lassen = gestoppte Zeit nehmen):', cur);
				if (v === null) { return; }
				runAct(id, 'ruestzeit', { minutes: v }).then(function (r) {
					if (r && r.queued) { toast('Offline vorgemerkt'); return; }
					run = r.run; run.fetched = Math.floor(Date.now() / 1000); toast(r.message); paint();
				}).catch(function (e) { toast(e.message, true); });
			} }, 'Rüstzeit ändern' + (run.setup_min !== null && run.setup_min !== undefined ? ' (von Hand: ' + minTxt(run.setup_min) + ')' : ''));
		}

		function timeCard(rows) {
			return h('div', { class: 'timegrid' }, rows.map(function (r) {
				return h('div', { class: 'card time' }, h('div', { class: 'eyebrow' }, r[0]), h('div', { class: 'tnum' }, r[1]), h('div', { class: 'muted small' }, r[2]));
			}));
		}

		function reportForm() {
			var ok = {};
			var lotPick = {};
			var rollPick = {};
			var binPick = {};
			run.items.forEach(function (i) { ok[i.article_id + '|' + i.color] = i.qty; });
			var form = h('form', { class: 'card reportform' });
			var reasonWrap = h('div', { hidden: true }, h('label', { for: 'rf-reason' }, 'Fehlerursache'));
			var reason = h('select', { class: 'field', id: 'rf-reason' }, [h('option', { value: '' }, '– bitte wählen –')].concat(reasons.map(function (r) { return h('option', { value: r.id }, r.label); })));
			reasonWrap.appendChild(reason);
			var counters = [];

			function sync() {
				var any = false;
				counters.forEach(function (c) {
					var key = c.item.article_id + '|' + c.item.color;
					c.good.textContent = qty(ok[key]);
					c.scrap.textContent = qty(c.item.qty - ok[key]);
					if (ok[key] < c.item.qty) { any = true; }
				});
				reasonWrap.hidden = !any;
			}

			run.items.forEach(function (item) {
				var key = item.article_id + '|' + item.color;
				var good = h('div', { class: 'big-n' }, '');
				var scrap = h('div', { class: 'big-n' }, '');
				counters.push({ item: item, good: good, scrap: scrap });
				var step = function (d) { ok[key] = Math.max(0, Math.min(item.qty, ok[key] + d)); sync(); };
				var stepper = function (label, node, minus, plus) {
					return h('div', null, h('div', { class: 'eyebrow' }, label), h('div', { class: 'stepper' },
						h('button', { type: 'button', 'aria-label': 'Eins weniger (' + label + ')', onclick: minus }, '−'), node,
						h('button', { type: 'button', 'aria-label': 'Eins mehr (' + label + ')', onclick: plus }, '+')));
				};
				var mrow = (run.material || []).filter(function (m) { return m.color === item.ckey; })[0];
				var rollBox = null;
				if (item.kg) {
					rollBox = mrow && mrow.available_kg > 0
						? rollPicker(key, item, mrow)
						: h('div', { class: 'notice warn small' }, 'Kein Filament in dieser Farbe im Lager – der Verbrauch (ca. ' + kgTxt(item.kg) + ') wird nicht abgezogen.');
				}
				var binBox = binPicker(key, item);

				form.appendChild(h('div', { class: 'rf-item' },
					h('div', { class: 'row-top' }, h('b', null, item.name), h('span', { class: 'muted' }, 'Soll ' + qty(item.qty))),
					stepper('Gut', good, function () { step(-1); }, function () { step(1); }),
					stepper('Ausschuss', scrap, function () { step(1); }, function () { step(-1); }),
					rollBox,
					binBox
				));
			});
			sync();

			form.appendChild(reasonWrap);
			// Fehldruck: Filament wird anteilig nach Fortschritt gebucht (vom Drucker, hier überschreibbar).
			var failBox = h('input', { type: 'checkbox', id: 'rf-fail' });
			failBox.checked = !!run.print_failed;
			var failReason = h('select', { class: 'field', id: 'rf-fail-reason', 'aria-label': 'Grund des Fehldrucks' }, [['erste_schicht', 'Erste Schicht hält nicht'], ['spaghetti', 'Spaghetti (Teil gelöst)'], ['abbruch_manuell', 'Von Hand abgebrochen'], ['sonstiges', 'Sonstiges']].map(function (o) { return h('option', { value: o[0] }, o[1]); }));
			var failProgress = h('input', { class: 'field', type: 'number', min: '0', max: '100', step: '1', inputmode: 'numeric', id: 'rf-fail-progress', placeholder: 'vom Drucker', style: 'max-width:120px' });
			var failWrap = h('div', { style: 'margin-top:6px' }, h('label', { for: 'rf-fail-reason' }, 'Grund'), failReason, h('label', { for: 'rf-fail-progress' }, 'Fortschritt beim Abbruch (%)'), failProgress);
			failWrap.hidden = !failBox.checked;
			failBox.addEventListener('change', function () { failWrap.hidden = !failBox.checked; });
			form.appendChild(h('div', { style: 'margin-top:8px' }, h('label', { for: 'rf-fail' }, failBox, ' Fehldruck – Filament anteilig nach Fortschritt buchen'), failWrap));
			var noteField = h('textarea', { class: 'field', id: 'rf-note', rows: 2, style: 'padding:8px 12px', placeholder: 'z. B. Haftung schlecht, Filament gewechselt' });
			form.appendChild(h('div', { style: 'margin-top:8px' }, h('label', { for: 'rf-note' }, 'Notiz (optional)'), noteField));
			var submit = h('button', { class: 'bigbtn go', type: 'submit' }, 'Melden und einlagern ✓');
			form.appendChild(submit);
			form.appendChild(h('div', { class: 'muted small center' }, 'Fehlmengen gehen als Bedarf zurück in den Plan.'));

			form.addEventListener('submit', function (e) {
				e.preventDefault();
				var items = run.items.map(function (i) { return { article_id: i.article_id, color: i.color, ok: ok[i.article_id + '|' + i.color] }; });
				var short = run.items.some(function (i) { return ok[i.article_id + '|' + i.color] < i.qty; });
				if (short && !reason.value) { toast('Bitte die Fehlerursache wählen.', true); return; }
				submit.disabled = true;
				runAct(id, 'melden', { items: items, lots: lotPick, rolls: rollPick, bins: binPick, note: noteField.value, failure_reason: short ? reason.value : 'keine', booking_type: failBox.checked ? 'fehldruck' : 'normal', fail_reason: failBox.checked ? failReason.value : '', progress: failBox.checked ? failProgress.value : '' }).then(function (r) {
					if (r && r.queued) { reportPending = true; localAdvance(run, 'melden'); run.items = run.items.map(function (i) { return Object.assign({}, i, { ok: ok[i.article_id + '|' + i.color], scrap: i.qty - ok[i.article_id + '|' + i.color] }); }); toast('Offline vorgemerkt – wird gebucht, sobald die Verbindung zurück ist.'); paint(); return; }
					run = r.run; run.fetched = Math.floor(Date.now() / 1000); run.summary = r.summary; paint();
				}).catch(function (er) { submit.disabled = false; toast(er.message, true); });
			});

			return form;

			// Rolle: Vorschlag des Systems, oder gewählt bzw. per Etikett gescannt.
			function rollPicker(key, item, mrow) {
				var opts = [h('option', { value: '' }, 'automatisch (älteste mit genug Rest)')];
				var codes = {};
				(mrow.lots || []).forEach(function (lot) {
					if (lot.rolls && lot.rolls.length) {
						lot.rolls.forEach(function (r) { opts.push(h('option', { value: 'r:' + r.id }, 'Spule ' + r.code + ' · Charge ' + lot.code)); codes[String(r.code).toUpperCase()] = 'r:' + r.id; });
					} else {
						opts.push(h('option', { value: 'l:' + lot.id }, 'Charge ' + lot.code + ' · ' + kgTxt(lot.remaining_kg)));
					}
					codes[String(lot.code).toUpperCase()] = codes[String(lot.code).toUpperCase()] || (lot.rolls && lot.rolls.length ? 'r:' + lot.rolls[0].id : 'l:' + lot.id);
				});
				var sel = h('select', { class: 'field', 'aria-label': 'Rolle für ' + item.name });
				opts.forEach(function (o) { sel.appendChild(o); });
				function apply() {
					delete rollPick[key]; delete lotPick[key];
					if (sel.value.indexOf('r:') === 0) { rollPick[key] = parseInt(sel.value.slice(2), 10); }
					if (sel.value.indexOf('l:') === 0) { lotPick[key] = parseInt(sel.value.slice(2), 10); }
				}
				sel.addEventListener('change', apply);
				var scan = h('input', { class: 'field', type: 'text', placeholder: 'Rollen-Etikett scannen', autocapitalize: 'characters', 'aria-label': 'Rollen-Etikett scannen für ' + item.name });
				function take() {
					var code = scan.value.trim().toUpperCase().replace(/^.*[:\/]/, '');
					if (!code) { return; }
					if (codes[code]) { sel.value = codes[code]; apply(); toast('Rolle ' + code + ' gewählt'); }
					else { toast('Rolle ' + code + ' passt nicht zu dieser Farbe oder ist leer gemeldet.', true); }
					scan.value = '';
				}
				scan.addEventListener('change', take);
				scan.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); take(); } });
				return h('div', { class: 'small', style: 'margin-top:8px' },
					h('div', { class: 'muted' }, 'Filament · Verbrauch ca. ' + kgTxt(item.kg) + ' (im Lager ' + kgTxt(mrow.available_kg) + ')'),
					h('div', { style: 'display:flex;gap:8px;flex-wrap:wrap;margin-top:4px' }, sel, scan));
			}

			// Lagerplatz: Standardplatz des Artikels vorbelegt, änderbar.
			function binPicker(key, item) {
				var bins = run.bins || [];
				if (!bins.length) { return null; }
				var sel = h('select', { class: 'field', 'aria-label': 'Lagerplatz für ' + item.name }, [h('option', { value: '' }, '– ohne Lagerplatz –')].concat(bins.map(function (b) { return h('option', { value: String(b.id) }, b.code + (b.name ? ' – ' + b.name : '')); })));
				if (item.bin && bins.some(function (b) { return b.id === item.bin; })) { sel.value = String(item.bin); binPick[key] = item.bin; }
				sel.addEventListener('change', function () { if (sel.value) { binPick[key] = parseInt(sel.value, 10); } else { delete binPick[key]; } });
				return h('div', { class: 'small', style: 'margin-top:8px' }, h('div', { class: 'muted' }, 'Einlagern in'), sel);
			}
		}

		function doneCard() {
			var wrap = h('div');
			var rows = h('div', { class: 'card summary' }, run.items.map(function (i) {
				var good = i.ok !== undefined ? i.ok : i.qty;
				return h('div', { class: 'row-top' }, h('span', null, i.name), h('b', null, '+' + qty(good) + (i.bin ? ' → ' + i.bin : '') + (i.scrap ? ' · Ausschuss ' + qty(i.scrap) : '')));
			}));
			var times = h('div', { class: 'muted small' }, 'Rüsten ' + clock(setupSeconds(run, run.print || run.setup || 0, run.print || run.setup || 0)) + ' · Druck ' + clock(printSeconds(run, 0, run.print_end || 0)));

			wrap.appendChild(h('div', { class: 'okmark' }, ico('check'), h('div', null, h('b', null, 'Platte ' + run.id + ' erledigt'), h('div', { class: 'muted' }, reportPending ? 'Offline vorgemerkt – Buchung steht noch aus' : 'Im Lager eingebucht'))));
			wrap.appendChild(rows);
			if (run.summary && run.summary.material && run.summary.material.length) {
				wrap.appendChild(h('div', { class: 'card summary' }, run.summary.material.map(function (m) {
					return h('div', { class: 'row-top' }, h('span', null, m.label), h('b', null, m.lot ? '−' + kgTxt(m.kg) + ' · Rolle ' + m.lot + (m.remaining !== null ? ' (Rest ' + kgTxt(m.remaining) + ')' : '') : 'keine Rolle – nicht abgezogen'));
				})));
			}
			wrap.appendChild(times);

			if (reportPending || (run.bed && !run.bed.clear)) { return wrap; }
			var next = h('div', { style: 'margin-top:14px' });
			wrap.appendChild(next);
			api('workflow', { cache: true }).then(function (d) {
				var n = d.columns.freigegeben.filter(function (r) { return run.printer_key && r.id !== run.id && r.printer_key === run.printer_key; })[0];
				if (!n) { return; }
				next.appendChild(h('div', { class: 'card dark' }, h('div', { class: 'eyebrow' }, 'Dein Nächstes'), h('div', { class: 'big-title' }, 'Platte ' + n.id), h('div', null, itemsLine(n))));
				next.appendChild(h('a', { class: 'bigbtn', href: '#/platte/' + n.id, style: 'text-decoration:none;display:block;text-align:center;margin-top:12px' }, 'Platte ' + n.id + ' vorbereiten ▶'));
			}).catch(function () { /* ohne Liste kein Vorschlag */ });
			return wrap;
		}

		reloadFromServer();
		timers.push(poll(function () {
			if (!run) { return; }
			if (reportPending && navigator.onLine) {
				api('runs/' + id).then(function (r) {
					if (!r.run || r.run.status !== 'erledigt') { return; }
					reportPending = false;
					run = r.run;
					run.fetched = Math.floor(Date.now() / 1000);
					paint();
				}).catch(function () {});
			} else if (run.status === 'ruesten' || run.status === 'druckt') { reloadFromServer(); } else if (run.status === 'zu_melden') { /* Eingabe nicht überschreiben */ } else { paint(); }
		}, 60000));
	}

	var QUEUE_CHIP = { slicing: 'wird geslict', slice_failed: 'Slicen fehlgeschlagen', queued: 'in der Warteschlange', sending: 'wird übertragen', printing: 'druckt', unclear: 'unklar – klären', done: 'Drucker: fertig', print_failed: 'Druck fehlgeschlagen' };
	var RUN_STATUS = { freigegeben: 'bereit', ruesten: 'rüstet', druckt: 'druckt', zu_melden: 'Ist melden', erledigt: 'erledigt', abgebrochen: 'abgebrochen' };

	/* ---------- Suche ---------- */

	function openPalette() {
		var all = [{ title: 'Start', area: '', href: '#/start', k: ['G', AREA_KEYS.start] }];
		S.boot.nav.forEach(function (a) {
			all.push({ title: a.title, area: 'Bereich', href: '#/bereich/' + a.id, k: AREA_KEYS[a.id] ? ['G', AREA_KEYS[a.id]] : null });
			a.items.forEach(function (i) { all.push({ title: i.title, area: a.title, href: '#/seite/' + i.id }); });
		});

		var dlg = h('dialog', { class: 'palette', 'aria-label': 'Suche' });
		var input = h('input', { type: 'search', placeholder: 'Seite suchen …', 'aria-label': 'Seite suchen', autocomplete: 'off' });
		var ul = h('ul');
		var sel = 0;
		var shown = [];

		function paint() {
			var q = input.value.trim().toLowerCase();
			shown = all.filter(function (x) { return !q || (x.title + ' ' + x.area).toLowerCase().indexOf(q) > -1; }).slice(0, 12);
			sel = Math.min(sel, Math.max(0, shown.length - 1));
			ul.textContent = '';
			shown.forEach(function (x, i) {
				ul.appendChild(h('li', null, h('a', { href: x.href, class: i === sel ? 'sel' : '', onclick: function () { dlg.close(); } }, x.title, x.k ? h('span', { class: 'k' }, h('kbd', null, x.k[0]), h('kbd', null, x.k[1])) : '', h('small', null, x.area))));
			});
			if (!shown.length) { ul.appendChild(h('li', { class: 'muted', style: 'padding:12px' }, 'Nichts gefunden.')); }
		}

		input.addEventListener('input', function () { sel = 0; paint(); });
		input.addEventListener('keydown', function (e) {
			if (e.key === 'ArrowDown') { sel = Math.min(sel + 1, shown.length - 1); paint(); e.preventDefault(); }
			if (e.key === 'ArrowUp') { sel = Math.max(sel - 1, 0); paint(); e.preventDefault(); }
			if (e.key === 'Enter' && shown[sel]) { location.hash = shown[sel].href; dlg.close(); }
		});
		dlg.addEventListener('close', function () { dlg.remove(); });
		dlg.addEventListener('click', function (e) { if (e.target === dlg) { dlg.close(); } });

		dlg.appendChild(input);
		dlg.appendChild(ul);
		document.body.appendChild(dlg);
		paint();
		dlg.showModal();
		input.focus();
	}

	/* ---------- Start ---------- */

	// Zeilen einer Liste: J = nächste, K = vorige, Enter = öffnen.
	function kbRows() {
		if (!el.view) { return []; }
		return Array.prototype.slice.call(el.view.querySelectorAll('.row-card, table tbody tr, [data-kb]')).filter(function (n) { return n.offsetParent !== null && !n.closest('.vk-split-detail'); });
	}

	function kbMove(dir) {
		var rows = kbRows();
		if (!rows.length) { return; }
		var cur = rows.findIndex(function (n) { return n.classList.contains('kb-sel'); });
		rows.forEach(function (n) { n.classList.remove('kb-sel'); });
		var next = cur < 0 ? (dir > 0 ? 0 : rows.length - 1) : Math.max(0, Math.min(rows.length - 1, cur + dir));
		rows[next].classList.add('kb-sel');
		rows[next].scrollIntoView({ block: 'nearest' });
		rows[next].dispatchEvent(new CustomEvent('kbsel', { bubbles: true }));
	}

	function kbOpen() {
		var row = el.view && el.view.querySelector('.kb-sel');
		if (!row) { return false; }
		var target = row.matches('a[href]') ? row : row.querySelector('a[href], button');
		(target || row).click();
		return true;
	}

	function openKeyHelp() {
		var rows = [['Allgemein'], [['Strg', 'K'], 'Suche und Befehle'], [['/'], 'Suche öffnen'], [['?'], 'Diese Hilfe'], [['Esc'], 'Schließen'],
			['Bereiche'], [['G', 'H'], 'Heute']];
		railAreas().forEach(function (a) { if (AREA_KEYS[a.id]) { rows.push([['G', AREA_KEYS[a.id]], a.title]); } });
		rows.push(['Listen'], [['J'], 'Nächste Zeile'], [['K'], 'Vorige Zeile'], [['Enter'], 'Zeile öffnen']);
		var dl = h('dl');
		rows.forEach(function (r) {
			if (r.length === 1) { dl.appendChild(h('h3', null, r[0])); return; }
			var dt = h('dt');
			r[0].forEach(function (k) { dt.appendChild(h('kbd', null, k)); });
			dl.appendChild(dt);
			dl.appendChild(h('dd', null, r[1]));
		});
		var d = h('dialog', { class: 'keyhelp', 'aria-label': 'Tastatur-Kürzel' }, h('h2', null, 'Tastatur-Kürzel'), dl);
		d.addEventListener('close', function () { d.remove(); });
		d.addEventListener('click', function (e) { if (e.target === d) { d.close(); } });
		document.body.appendChild(d);
		d.showModal();
	}

	// Aktionsleiste mit Tasten für eine Seite mit Zweispalten-Ansicht. acts: [[Taste, Beschriftung, Funktion, hervorgehoben?]].
	// Die Tasten gelten, solange `pane` im Dokument steht und kein Eingabefeld den Fokus hat.
	function actionKeys(pane, acts) {
		var keymap = {};
		pane._vkKeys = keymap;
		var bar = h('div', { class: 'vk-bar', role: 'toolbar', 'aria-label': 'Aktionen' });
		acts.forEach(function (x) {
			keymap[x[0].toLowerCase()] = x[2];
			bar.appendChild(h('button', { class: 'btn' + (x[3] ? ' primary' : ''), type: 'button', onclick: x[2] }, h('kbd', null, x[0]), x[1]));
		});
		if (!pane._vkBound) {
			pane._vkBound = true;
			var lastKey = 0;
			document.addEventListener('keydown', function onKey(e) {
				if (!document.contains(pane)) { document.removeEventListener('keydown', onKey); return; }
				// Scanner tippen sehr schnell: Tasten dicht hintereinander zählen nicht als Kürzel.
				var now = Date.now();
				var burst = now - lastKey < 40;
				lastKey = now;
				if (burst) { return; }
				var a = document.activeElement || {};
				if (/^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName || '') || a.isContentEditable || document.querySelector('dialog[open]')) { return; }
				if (e.ctrlKey || e.metaKey || e.altKey || e.isComposing) { return; }
				var fn = (pane._vkKeys || {})[String(e.key).toLowerCase()];
				if (fn) { e.preventDefault(); fn(); }
			});
		}
		return bar;
	}

	/*
	 * Automatische Zweispalten-Ansicht für Listen, deren Zeilen auf eine eigene Adresse mit Detailseite
	 * zeigen (#/kontakt/<id>, #/shop/<id>, #/kampagne/<id>, #/montage/<id>): ab 1000 px Breite steht die
	 * Liste links und die Detailseite rechts, statt die Seite zu verlassen. J/K und Enter wirken wie
	 * sonst (Zeile wählen, öffnen). Eigene Zweispalten-Ansichten der Seiten (.vk-split) bleiben unberührt.
	 */
	var SPLIT_ROUTES = { kontakt: 1, shop: 1, woo: 1, kampagne: 1, montage: 1 };
	var splitMq = window.matchMedia('(min-width: 1000px)');
	var HREF = /^#\/([a-z-]+)\/([^/]+)(?:\/([^/]*))?\/?$/;

	// Die Seite der Detail-Adresse in den rechten Bereich zeichnen: Kopf und Bereichswahl gehören der Liste.
	function paneUi(pane) {
		var u = Object.create(UI);
		u.view = function () { return pane; };
		u.section = function () {};
		u.setHead = function () {};
		u.pageHead = function () { pageHead.apply(null, arguments); pane.appendChild(el.view.lastChild); };
		return u;
	}

	function autoSplit() {
		if (!splitMq.matches || !el.view) { return; }
		Array.prototype.forEach.call(el.view.querySelectorAll('.rows'), function (rows) {
			if (rows.dataset.split || rows.closest('.card, details, .vk-split, dialog')) { return; }
			var first = rows.querySelector(':scope > a.row-card[href^="#/"]');
			var m = first && HREF.exec(first.getAttribute('href'));
			if (!m || !SPLIT_ROUTES[m[1]] || !UI.routes[m[1]]) { return; }

			rows.dataset.split = '1';
			var wrap = h('div', { class: 'vk-split' });
			var list = h('div', { class: 'vk-split-list' });
			var pane = h('div', { class: 'vk-split-detail' });
			rows.parentNode.insertBefore(wrap, rows);
			list.appendChild(rows);
			wrap.appendChild(list);
			wrap.appendChild(pane);

			function open(a) {
				var mm = HREF.exec(a.getAttribute('href'));
				if (!mm || !UI.routes[mm[1]]) { return; }
				Array.prototype.forEach.call(rows.children, function (n) { n.classList.toggle('kb-sel', n === a); });
				pane.textContent = '';
				UI.routes[mm[1]]({ name: mm[1], id: mm[2], sub: mm[3] || '' }, paneUi(pane));
			}

			rows.addEventListener('click', function (e) {
				var a = e.target.closest('a.row-card');
				if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button) { return; }
				e.preventDefault();
				open(a);
			});
			rows.addEventListener('kbsel', function (e) { var a = e.target.closest('a.row-card'); if (a) { open(a); } });
			open(first);
		});
	}

	var gWait = 0;
	var gHint = null;
	var lastGlobalKey = 0;

	function gEnd() {
		clearTimeout(gWait);
		gWait = 0;
		if (gHint) { gHint.remove(); gHint = null; }
	}

	document.addEventListener('keydown', function (e) {
		var a = document.activeElement || {};
		var typing = /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName || '') || a.isContentEditable;
		if (!S.boot) { return; }
		var dlgOpen = !!document.querySelector('dialog[open]');
		if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); if (!dlgOpen) { openPalette(); } return; }
		if (e.key === 'Escape' && el.app) { el.app.classList.remove('drawer-open', 'kiosk'); }
		var nowKey = Date.now();
		var burstKey = nowKey - lastGlobalKey < 40; // Scanner tippen schnell: dann keine Kürzel
		lastGlobalKey = nowKey;
		if (typing || dlgOpen || burstKey || e.ctrlKey || e.metaKey || e.altKey || e.isComposing) { return; }
		var k = e.key.length === 1 ? e.key.toLowerCase() : e.key;
		if (gWait) {
			gEnd();
			e.stopImmediatePropagation();
			var hit = Object.keys(AREA_KEYS).filter(function (id) { return AREA_KEYS[id].toLowerCase() === k; })[0];
			if (hit) { e.preventDefault(); location.hash = hit === 'start' ? '#/start' : '#/bereich/' + hit; }
			return;
		}
		if (k === '/') { e.preventDefault(); openPalette(); }
		else if (k === '?') { e.preventDefault(); openKeyHelp(); }
		else if (k === 'g') {
			gHint = h('div', { class: 'key-hint', role: 'status' }, 'G … Bereich wählen: H V F L Z W M');
			document.body.appendChild(gHint);
			gWait = setTimeout(gEnd, 1500);
		}
		else if (k === 'j') { e.preventDefault(); kbMove(1); }
		else if (k === 'k') { e.preventDefault(); kbMove(-1); }
		else if (k === 'Enter' && a === document.body && kbOpen()) { e.preventDefault(); }
	});

	window.addEventListener('beforeunload', function (e) {
		if (S.draft && S.rights && isDirty()) { e.preventDefault(); e.returnValue = ''; }
	});

	// QR-Code am Drucker: /erp/p/<nummer>. Der Server liefert dafür die
	// Oberfläche; hier wird daraus die Platten-Seite.
	(function () {
		var base = C.erpPath || '/';
		var rest = location.pathname.indexOf(base) === 0 ? location.pathname.slice(base.length) : location.pathname.replace(/^\//, '');
		var m = rest.match(/^p\/(\d+)\/?$/);
		if (m) { history.replaceState(null, '', base + '#/platte/' + m[1]); }
	})();

	Object.assign(UI, {
		h: h, api: api, toast: toast, ico: ico, money: money, when: when, ago: ago, qty: qty, num: num, minTxt: minTxt,
		actionKeys: actionKeys, dlg: dlg, pageHead: pageHead, classicBtn: classicBtn, setHead: setHead, can: can, findItem: findItem,
		store: store, config: C,
		view: function () { return el.view; },
		app: function () { return el.app; },
		boot: function () { return S.boot; },
		// Reiter des Bereichs zu einer Seite zeigen (für Seiten mit eigener Adresse).
		section: function (itemId) { var f = findItem(itemId); if (f) { renderSub(f); } },
		// Wiederkehrende Abfrage beim Server, die beim Seitenwechsel endet:
		// mindestens 60 s Abstand (live = true: 20 s), Pause im verborgenen Tab.
		every: function (fn, ms, live) { var p = poll(fn, ms, live); timers.push(p); return p.every; },
		// Wiederkehrende Anzeige ohne Serverabfrage (Uhr, Zähler), endet beim Seitenwechsel.
		tick: function (fn, ms) { timers.push(tickEvery(fn, ms)); },
		// Zum Seitenkopf der Akte: Seitentitel setzen und Reiter halten.
		reload: function () { render(); },
		clockSync: function () { clockSync(); }
	});

	// Laufende Stempeluhr in der Kopfzeile: holt den Stand selten, zählt selbst weiter.
	var uhr = { running: false, paused: false, base: 0, at: 0 };

	function clockText() {
		if (!uhr.running) { return 'Zeit'; }
		var s = Math.max(0, Math.floor(uhr.base + (uhr.paused ? 0 : (Date.now() - uhr.at) / 1000)));
		var t = ('0' + Math.floor(s / 3600)).slice(-2) + ':' + ('0' + Math.floor((s % 3600) / 60)).slice(-2) + ':' + ('0' + (s % 60)).slice(-2);
		return uhr.paused ? 'Pause ' + t : t;
	}

	function clockPaint() {
		if (!el.clockLabel) { return; }
		el.clockLabel.textContent = clockText();
		var pill = document.getElementById('clock-pill');
		if (pill) { pill.classList.toggle('on', uhr.running && !uhr.paused); }
	}

	function clockSync() {
		if (!el.clockLabel) { return; }
		api('zeit/uhr').then(function (d) {
			uhr.running = !!d.clock;
			uhr.paused = !!(d.clock && d.clock.paused);
			uhr.base = d.clock ? d.clock.seconds : 0;
			uhr.at = Date.now();
			clockPaint();
		}).catch(function () {});
	}

	// Ungelesene Mails als Zähler an der Mailbox, auf jeder Seite.
	function mailBadge() {
		if (!el.mailBtn) { return; }
		api('aufgaben').then(function (d) {
			var badge = el.mailBtn.querySelector('.badge');
			badge.textContent = String(d.mail || 0);
			badge.hidden = !d.mail;
		}).catch(function () {});
	}

	api('bootstrap', { cache: true }).then(function (boot) {
		S.boot = boot;
		buildShell();
		new MutationObserver(function () { setTimeout(autoSplit, 0); }).observe(el.view, { childList: true, subtree: true });
		mailBadge();
		clockSync();
		poll(function () { mailBadge(); clockSync(); }, 120000);
		tickEvery(clockPaint, 1000);
		window.addEventListener('hashchange', render);
		window.addEventListener('online', function () { stale = false; syncNet(); flush(); });
		window.addEventListener('offline', syncNet);
		// Offline gesammelte Buchungen nachreichen (ohne Warteschlange keine Anfrage);
		// beim Wiederverbinden sofort über das Ereignis „online“.
		poll(flush, 60000);
		syncNet();
		flush();
		if ('serviceWorker' in navigator && C.sw) { navigator.serviceWorker.register(C.sw, { scope: C.swScope || '/' }).catch(function () {}); }
		render();
	}).catch(function (e) {
		root.textContent = '';
		root.className = '';
		root.appendChild(h('div', { style: 'max-width:30rem;margin:15vh auto;padding:0 16px' },
			h('h1', null, 'ERP nicht erreichbar'),
			h('p', null, e.message),
			h('p', null, h('a', { href: C.erpUrl }, 'Neu laden'), ' · ', h('a', { href: C.shopUrl }, 'Zum Shop'))
		));
	});
})();

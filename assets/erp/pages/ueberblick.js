/*
 * Seite „Überblick“ (#/ueberblick): alle offenen Punkte, wie sie morgens als
 * Benachrichtigung kommen – ein Tipp auf die Benachrichtigung landet hier.
 * Server: includes/Erp/Pages/Ueberblick.php (GET erp/ueberblick).
 * Alle Texte gelangen über textContent in die Seite, nie als HTML.
 */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};
	UI.routes = UI.routes || {};

	UI.routes['ueberblick'] = function (r, ui) {
		var h = ui.h;
		ui.setHead('Überblick', ui.boot().shop.name);
		var head = h('div');
		var box = h('div', { class: 'ub' });
		ui.view().appendChild(head);
		ui.view().appendChild(box);
		box.appendChild(h('div', { class: 'card' }, 'Wird geladen …'));

		function pushHint(d) {
			var z = d.zustellung;
			if (!z.aktiv) {
				return h('div', { class: 'notice' }, 'Der tägliche Überblick ist ausgeschaltet' + (z.darf ? ' (Finanzen → Liquidität → Startwert und Annahmen).' : '.'));
			}
			if (z.kanal === 'mail') {
				return h('div', { class: 'notice' }, 'Der Überblick kommt ab ' + z.stunde + ' Uhr per Mail.' + (z.darf ? ' Umstellen auf Benachrichtigung: Finanzen → Liquidität → Startwert und Annahmen.' : ''));
			}
			if (!d.push.geraete || !d.push.an) {
				return h('div', { class: 'notice' },
					d.push.geraete ? 'Auf deinen Geräten ist „Tagesüberblick“ ausgeschaltet. ' : 'Auf diesem Konto ist noch kein Gerät für Benachrichtigungen angemeldet. ',
					'Dann kommt der Überblick jeden Morgen ab ' + z.stunde + ' Uhr aufs Handy. ',
					UI.pushDialog ? h('button', { class: 'btn', type: 'button', onclick: function () { UI.pushDialog(); } }, 'Benachrichtigungen einrichten') : null);
			}
			return h('p', { class: 'muted', style: 'margin:0 0 12px' }, 'Kommt jeden Morgen ab ' + z.stunde + ' Uhr als Benachrichtigung auf ' + (d.push.geraete === 1 ? 'dein Gerät' : 'deine ' + d.push.geraete + ' Geräte') + '. ',
				h('button', { class: 'btn', type: 'button', onclick: function (e) {
					e.target.disabled = true;
					ui.api('ueberblick/senden', { method: 'POST' }).then(function (res) { ui.toast(res.message); }).catch(function (err) { ui.toast(err.message, true); }).then(function () { e.target.disabled = false; });
				} }, 'Jetzt schicken'));
		}

		function section(s) {
			var list = h('ul', { class: 'ub-list' });
			s.lines.forEach(function (l) {
				list.appendChild(h('li', null, l.href ? h('a', { href: l.href }, l.text) : l.text));
			});
			return h('section', { class: 'card ub-sec' + (s.info ? ' ub-info' : '') },
				h('div', { class: 'ub-h' },
					h('h3', null, s.title, s.info ? null : h('span', { class: 'ub-n' }, String(s.lines.length))),
					s.href ? h('a', { href: s.href, class: 'muted' }, 'Öffnen') : null),
				list);
		}

		function paint(d) {
			head.textContent = '';
			box.textContent = '';
			head.appendChild(h('div', { class: 'page-head' }, h('div', null, h('h2', null, 'Überblick'),
				h('p', { class: 'muted', style: 'margin:4px 0 0' }, d.count ? (d.count === 1 ? '1 offener Punkt' : d.count + ' offene Punkte') + ' – quer durch alle Bereiche, die du bearbeiten darfst.' : 'Gerade ist nichts offen.'))));
			head.appendChild(pushHint(d));
			var todo = d.sections.filter(function (s) { return !s.info; });
			var info = d.sections.filter(function (s) { return s.info; });
			if (!todo.length) {
				box.appendChild(h('div', { class: 'next calm' }, h('small', null, 'Heute'), h('b', null, 'Alles erledigt'), h('span', null, 'Gerade wartet nichts auf dich.')));
			}
			todo.forEach(function (s) { box.appendChild(section(s)); });
			if (info.length) {
				box.appendChild(h('h3', { class: 'ub-sub' }, 'Zur Einordnung'));
				info.forEach(function (s) { box.appendChild(section(s)); });
			}
		}

		ui.api('ueberblick').then(paint).catch(function (e) {
			box.textContent = '';
			box.appendChild(h('div', { class: 'notice warn' }, e.message));
		});
	};
})();

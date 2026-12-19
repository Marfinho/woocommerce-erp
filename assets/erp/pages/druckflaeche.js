/* Auflagefläche aus dem Mesh der Projekt-3MF auswählen. */
(function () {
	'use strict';

	var UI = window.LW16ERP_UI = window.LW16ERP_UI || {};

	UI.choosePrintFace = function (article, apply) {
		var h = UI.h;
		var viewport = h('div', { class: 'print-face-view' });
		var note = h('p', { class: 'muted small', role: 'status' }, '3D-Modell wird geladen …');
		var selected;
		var saving = false;
		var save = h('button', { type: 'button', class: 'btn primary', disabled: true, onclick: function () {
			saving = true;
			save.disabled = true;
			note.textContent = 'Auflagefläche wird gespeichert …';
			apply(selected).then(function () {
				if (dialog.open) { dialog.close(); }
			}).catch(function (err) {
				saving = false;
				save.disabled = false;
				note.textContent = err.message;
			});
		} }, 'Auflagefläche speichern');
		var body = h('div', { class: 'sheet-body' },
			h('p', { class: 'muted small' }, 'Ziehe, um das Modell zu drehen. Klicke oder tippe auf die Fläche, die auf dem Druckbett liegen soll.'),
			viewport,
			note,
			save
		);
		var dialog = UI.dlg('Auflagefläche · ' + article.name, body, true);
		var dispose;
		dialog.addEventListener('close', function () { if (dispose) { dispose(); } });

		Promise.all([import(UI.config.three), UI.api('workflow/modell/' + article.article_id)]).then(function (parts) {
			if (!dialog.open) { return; }
			if (parts[1].model_key !== article.model_key) {
				note.textContent = 'Die Projekt-3MF hat sich geändert. Öffne den Druckplan neu.';
				return;
			}
			dispose = render(parts[0], parts[1], viewport, function (normal, touchesBed) {
				if (saving) { return; }
				if (!touchesBed) {
					save.disabled = true;
					note.textContent = 'Auf dieser Fläche kann das Teil nicht aufliegen. Ein anderer Teil des Modells ragt darunter.';
					return;
				}

				var deg = 180 / Math.PI;
				var r = Math.hypot(normal.y, normal.z);
				selected = {
					x: r < 1e-12 ? 0 : (Math.atan2(-normal.y, -normal.z) * deg),
					y: Math.atan2(normal.x, r) * deg
				};
				save.disabled = false;
				note.textContent = 'Auflagefläche ausgewählt.';
			});
			note.textContent = 'Wähle die Auflagefläche direkt am Modell.';
		}).catch(function (err) {
			if (!dialog.open) { return; }
			note.textContent = err.status ? err.message : 'Das 3D-Modell konnte nicht angezeigt werden. Du kannst die Kippwinkel von Hand eingeben.';
		});
	};

	function render(T, mesh, viewport, onFace) {
		var renderer = new T.WebGLRenderer({ antialias: true, alpha: true });
		renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
		var canvas = renderer.domElement;
		canvas.setAttribute('aria-label', '3D-Modell zur Auswahl der Auflagefläche');
		viewport.appendChild(canvas);

		var geometry = new T.BufferGeometry();
		var pos = new Float32Array(mesh.vertices.length * 3);
		mesh.vertices.forEach(function (vertex, i) { pos.set(vertex, i * 3); });
		geometry.setAttribute('position', new T.BufferAttribute(pos, 3));
		var indices = new Uint32Array(mesh.triangles.length * 3);
		mesh.triangles.forEach(function (tri, i) { indices.set(tri, i * 3); });
		geometry.setIndex(new T.BufferAttribute(indices, 1));
		geometry.center();
		geometry.computeBoundingSphere();

		var radius = geometry.boundingSphere.radius || 1;
		var material = new T.MeshStandardMaterial({ color: 0x929fae, roughness: 0.8, flatShading: true });
		var object = new T.Mesh(geometry, material);
		var highlight = new T.Mesh(new T.BufferGeometry(), new T.MeshBasicMaterial({
			color: 0x00a992, polygonOffset: true, polygonOffsetFactor: -1, polygonOffsetUnits: -1
		}));
		var scene = new T.Scene();
		var camera = new T.PerspectiveCamera(42, 1, radius / 100, radius * 30);
		camera.up.set(0, 0, 1);
		var light = new T.DirectionalLight(0xffffff, 2.4);
		scene.add(object, highlight, light, new T.HemisphereLight(0xffffff, 0x86909b, 1.65));

		var az = -0.75, el = 0.48;
		var down;
		var raycaster = new T.Raycaster();
		var point = new T.Vector2();
		var vertex = new T.Vector3();
		var tolerance = Math.min(0.01, radius * 0.00001);
		function draw() {
			var distance = radius * 1.15 / Math.sin(Math.atan(Math.tan(Math.PI * camera.fov / 360) * Math.min(camera.aspect, 1)));
			camera.position.set(Math.cos(az) * Math.cos(el), Math.sin(az) * Math.cos(el), Math.sin(el)).multiplyScalar(distance);
			camera.lookAt(0, 0, 0);
			light.position.copy(camera.position);
			renderer.render(scene, camera);
		}
		function resize() {
			var width = Math.max(1, viewport.clientWidth);
			var height = Math.max(1, viewport.clientHeight);
			renderer.setSize(width, height, false);
			camera.aspect = width / height;
			camera.updateProjectionMatrix();
			draw();
		}
		function pick(event) {
			var rect = canvas.getBoundingClientRect();
			point.set((event.clientX - rect.left) / rect.width * 2 - 1, 1 - (event.clientY - rect.top) / rect.height * 2);
			raycaster.setFromCamera(point, camera);
			var hit = raycaster.intersectObject(object, false)[0];
			if (!hit) { return; }
			var normal = hit.face.normal;
			vertex.fromArray(pos, hit.face.a * 3);
			var plane = normal.dot(vertex);
			var supports = true;
			for (var i = 0; i < pos.length; i += 3) {
				if (normal.dot(vertex.fromArray(pos, i)) > plane + tolerance) {
					supports = false;
					break;
				}
			}

			var overlay = [];
			if (supports) {
				for (var j = 0; j < indices.length; j += 3) {
					var a = indices[j] * 3, b = indices[j + 1] * 3, c = indices[j + 2] * 3;
					if (Math.abs(normal.dot(vertex.fromArray(pos, a)) - plane) <= tolerance &&
						Math.abs(normal.dot(vertex.fromArray(pos, b)) - plane) <= tolerance &&
						Math.abs(normal.dot(vertex.fromArray(pos, c)) - plane) <= tolerance) {
						overlay.push(pos[a], pos[a + 1], pos[a + 2], pos[b], pos[b + 1], pos[b + 2], pos[c], pos[c + 1], pos[c + 2]);
					}
				}
			}
			highlight.geometry.dispose();
			highlight.geometry = new T.BufferGeometry();
			highlight.geometry.setAttribute('position', new T.Float32BufferAttribute(overlay, 3));
			highlight.visible = supports;
			draw();
			onFace(normal, supports);
		}
		canvas.addEventListener('pointerdown', function (event) {
			if (!event.isPrimary || event.button !== 0) { return; }
			down = { x: event.clientX, y: event.clientY, az: az, el: el, dragging: false };
			canvas.setPointerCapture(event.pointerId);
		});
		canvas.addEventListener('pointermove', function (event) {
			if (!down || !event.isPrimary) { return; }
			var dx = event.clientX - down.x, dy = event.clientY - down.y;
			if (!down.dragging && dx * dx + dy * dy < 25) { return; }
			down.dragging = true;
			az = down.az - dx / 115;
			el = Math.max(-1.55, Math.min(1.55, down.el + dy / 115));
			draw();
		});
		canvas.addEventListener('pointerup', function (event) {
			if (!down || !event.isPrimary) { return; }
			if (!down.dragging) { pick(event); }
			down = null;
		});
		canvas.addEventListener('lostpointercapture', function () { down = null; });
		var observer = new ResizeObserver(resize);
		observer.observe(viewport);
		resize();

		return function () {
			observer.disconnect();
			geometry.dispose();
			material.dispose();
			highlight.geometry.dispose();
			highlight.material.dispose();
			renderer.dispose();
			renderer.forceContextLoss();
		};
	}
})();

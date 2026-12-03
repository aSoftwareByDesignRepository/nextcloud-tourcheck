/* TourCheck operations board — map, alerts, tasks, logbook, KPIs.
 * Vanilla JS, no build step. Leaflet is vendored (js/vendor/leaflet). */
(function () {
	'use strict';
	if (!document.querySelector('[data-tck-page="ops"]')) { return; }

	function t(key) {
		try { return OC.L10N.translate('tourcheck', key) || key; } catch (e) { return key; }
	}
	/* OC.L10N.translate does not sprintf — positional %d/%s in a translated
	 * string must be substituted here or users read raw placeholders, and
	 * the catalog's vsprintf '%%' escape must collapse to a single '%'
	 * (transfer.js convention). */
	function tf(key, vars) {
		var list = vars || [];
		var i = 0;
		return t(key).replace(/%%|%(?:\d+\$)?[sd]/g, function (m) {
			if (m === '%%') { return '%'; }
			var idx = /^%(\d+)\$/.exec(m);
			var v = idx ? list[+idx[1] - 1] : list[i++];
			return (v === null || v === undefined) ? '—' : String(v);
		});
	}
	/* Plural-aware translate — window.n resolves the _sg_::_pl_ combined
	 * catalog key and substitutes %n. Singular msgids carry the literal '1'
	 * (catalog convention), plurals carry %n. Never '(s)'-hack a count into a
	 * single msgid — lazy_plural_paren class. */
	function n(singular, plural, count) {
		var c = Number(count);
		if (!isFinite(c)) { c = 0; }
		if (typeof window.n === 'function') { return window.n('tourcheck', singular, plural, c); }
		return String(c === 1 ? singular : plural).replace('%n', String(c));
	}
	function badge(label, variant) {
		return '<span class="tck-badge' + (variant ? ' tck-badge--' + variant : '') + '">' +
			'<span class="tck-badge__dot" aria-hidden="true"></span>' + esc(label) + '</span>';
	}
	var ROUND_BADGE = { scheduled: '', active: 'info', missed: 'danger', completed: 'success', partial: 'warning', skipped: 'warning' };
	function route(p) { return OC.generateUrl('/apps/tourcheck' + p); }
	function api(method, path, body) {
		/* No OCS-APIRequest — session mutations ride requesttoken (CSRF). */
		var h = { 'Content-Type': 'application/json' };
		if (OC.requestToken) { h.requesttoken = OC.requestToken; }
		return fetch(route(path), { method: method, headers: h, credentials: 'same-origin', body: body === undefined ? undefined : JSON.stringify(body) })
			/* statusText stays out of `message` — always-English text must
			   never reach a toast; renderers fall back to t('Error'). */
			.then(function (res) { return res.json().catch(function () { return { success: false, message: '', _httpText: res.statusText }; }).then(function (j) { j._status = res.status; return j; }); });
	}

	/* Toast contract identical to app.js (dedup on kind+text, timer reset). */
	var toastBox = null, toastTimers = {};
	function toast(kind, text) {
		if (!toastBox) { toastBox = document.createElement('div'); toastBox.className = 'tck-toasts'; document.body.appendChild(toastBox); }
		var ttl = kind === 'error' ? 0 : 4000, key = kind + '|' + text;
		var existing = toastBox.querySelector('[data-tck-toast-key="' + CSS.escape(key) + '"]');
		if (existing && toastTimers[key]) { clearTimeout(toastTimers[key]); if (ttl) { toastTimers[key] = setTimeout(function () { existing.remove(); delete toastTimers[key]; }, ttl); } return; }
		var el = document.createElement('div');
		el.className = 'tck-toast' + (kind === 'error' ? ' tck-toast--error' : '');
		el.setAttribute('role', kind === 'error' ? 'alert' : 'status');
		el.setAttribute('data-tck-toast-key', key);
		/* __content carries the wrap fix (min-width:0 + overflow-wrap) — a
		   bare span can push the close button out on long unbreakable text. */
		var content = document.createElement('span'); content.className = 'tck-toast__content';
		var txt = document.createElement('span'); txt.className = 'tck-toast__text'; txt.textContent = String(text);
		content.appendChild(txt);
		var close = document.createElement('button'); close.type = 'button'; close.className = 'tck-toast__close'; close.setAttribute('aria-label', t('Dismiss')); close.textContent = '✕';
		close.addEventListener('click', function () { clearTimeout(toastTimers[key]); delete toastTimers[key]; el.remove(); });
		el.appendChild(content); el.appendChild(close); toastBox.appendChild(el);
		if (ttl) { toastTimers[key] = setTimeout(function () { el.remove(); delete toastTimers[key]; }, ttl); }
	}
	/* Failed load must offer a way forward (same convention as app.js
	   corrLoadError): inline error + retry when the surface is empty; a
	   toast keeps last-good data honest on refresh failures. */
	function loadFail(container, hasContentSel, retryFn) {
		if (!container) { toast('error', t('Could not load data.')); return; }
		if (hasContentSel && container.querySelector(hasContentSel)) { toast('error', t('Could not load data.')); return; }
		container.querySelectorAll('.tck-load-fail').forEach(function (n) { n.remove(); });
		var inList = container.tagName === 'UL' || container.tagName === 'OL';
		var host = inList ? document.createElement('li') : container;
		if (inList) { host.className = 'tck-load-fail'; container.appendChild(host); }
		var err = document.createElement('p');
		err.className = 'tck-field-error' + (inList ? '' : ' tck-load-fail');
		err.textContent = t('Could not load data.');
		var retry = document.createElement('button');
		retry.type = 'button'; retry.className = 'tck-btn' + (inList ? '' : ' tck-load-fail'); retry.textContent = t('Retry');
		retry.addEventListener('click', function () {
			container.querySelectorAll('.tck-load-fail').forEach(function (n) { n.remove(); });
			retryFn();
		});
		host.appendChild(err); host.appendChild(retry);
	}
	function announce(txt) { var r = document.getElementById('tck-live-region'); if (r) { r.textContent = txt; } }
	function esc(s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML; }
	// ISO → locale datetime (de: 18.10.2026, 11:30); falls back to ISO slice
	// Local calendar day as YYYY-MM-DD — toISOString().slice(0,10) is UTC
	// and lands on the wrong day for negative-offset timezones.
	function ymdLocal(d) {
		return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0')
			+ '-' + String(d.getDate()).padStart(2, '0');
	}
	function fmtTs(ts) {
		var d = new Date(ts);
		return isNaN(d) ? String(ts || '').slice(0, 16).replace('T', ' ')
			: d.toLocaleString(undefined, { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
	}

	var siteSel = document.getElementById('tck-site-select');
	function currentSite() { return siteSel ? parseInt(siteSel.value, 10) : parseInt((document.getElementById('tck-alerts') || {}).dataset.siteId || '0', 10); }
	// Lazily fetched site client_contact for the send dialog prefill.
	var siteContacts = {};

	/* ── Alerts ─────────────────────────────────────────────────────── */
	function loadAlerts() {
		var siteId = currentSite();
		if (!siteId) { return; }
		api('GET', '/api/sites/' + siteId + '/alerts').then(function (j) {
			var box = document.getElementById('tck-alerts');
			var empty = document.getElementById('tck-alerts-empty');
			var count = document.getElementById('tck-alert-count');
			if (!j.success) { loadFail(box, '.tck-alert-card', loadAlerts); return; }
			var open = (j.data.alerts || []).filter(function (a) { return a.state !== 'resolved' && a.state !== 'resolved_false_alarm'; });
			if (count) { count.textContent = open.length === 0 ? '' : String(open.length); }
			box.querySelectorAll('.tck-alert-card, .tck-load-fail').forEach(function (n) { n.remove(); });
			if (empty) { empty.hidden = open.length !== 0; }
			open.forEach(function (a) {
				var card = document.createElement('div');
				card.className = 'tck-alert-card tck-alert-card--' + (a.severity === 'critical' ? 'critical' : 'high');
				var typeLabel = { mandown: t('Man-down'), sos: t('SOS'), zone_violation: t('Zone violation'), coverage_gap: t('Coverage gap') }[a.type] || a.type;
				card.innerHTML =
					'<div class="tck-alert-card__main"><strong>' + esc(typeLabel) + '</strong>' +
					'<span class="tck-alert-card__meta">' + esc(a.workerName || a.workerUid || '—') + ' · ' + esc(fmtTs(a.firedAt)) + '</span></div>' +
					'<div class="tck-alert-card__actions"></div>';
				var actions = card.querySelector('.tck-alert-card__actions');
				if (a.state === 'fired' || a.state === 'escalating') {
					var ack = document.createElement('button');
					ack.type = 'button'; ack.className = 'tck-btn'; ack.textContent = t('Acknowledge');
					ack.addEventListener('click', function () {
						ack.disabled = true;
						api('POST', '/api/alerts/' + a.id + '/ack').then(function (j2) {
							if (j2.success) { toast('ok', t('Acknowledged')); loadAlerts(); } else { ack.disabled = false; toast('error', j2.message || t('Error')); }
						});
					});
					actions.appendChild(ack);
				}
				var res = document.createElement('button');
				res.type = 'button'; res.className = 'tck-btn tck-btn--danger'; res.textContent = t('Resolve');
				res.addEventListener('click', function () {
					TCK.note({
						title: t('Resolve alert'),
						label: t('Resolution note (required, min. 10 characters)'),
						minLength: 10,
						submitLabel: t('Resolve'),
					}).then(function (note) {
						if (note === null) { return; }
						res.disabled = true;
						api('POST', '/api/alerts/' + a.id + '/resolve', { note: note }).then(function (j2) {
							if (j2.success) { toast('ok', t('Resolved')); loadAlerts(); } else { res.disabled = false; toast('error', j2.message || t('Error')); }
						});
					});
				});
				actions.appendChild(res);
				box.appendChild(card);
			});
		});
	}

	/* ── Board ──────────────────────────────────────────────────────── */
	var STATUS_LABEL = { scheduled: 'Scheduled', active: 'Active', missed: 'Missed', completed: 'Done', partial: 'Partial', skipped: 'Skipped' };
	function loadBoard() {
		api('GET', '/api/ops').then(function (j) {
			var board = document.getElementById('tck-board');
			var empty = document.getElementById('tck-board-empty');
			if (!j.success) { loadFail(board, '.tck-ops-card', loadBoard); return; }
			board.querySelectorAll('.tck-ops-card, .tck-load-fail').forEach(function (n) { n.remove(); });
			var sites = j.data.sites || [];
			if (empty) { empty.hidden = sites.length !== 0; }
			sites.forEach(function (s) {
				var card = document.createElement('article');
				card.className = 'tck-ops-card tck-ops-card--' + s.severity;
				var sev = { ok: [t('OK'), 'success'], attention: [t('Needs attention'), 'warning'], critical: [t('Critical'), 'danger'] }[s.severity] || [t('OK'), 'success'];
				var rounds = s.rounds.map(function (r) {
					var extra = r.overdueCheckpoints > 0 ? ' · ' + tf('%d overdue', [r.overdueCheckpoints]) : '';
					return '<li class="tck-ops-round">' + badge(t(STATUS_LABEL[r.status] || r.status), ROUND_BADGE[r.status] || '') +
						' <span>' + esc((r.scheduledStart || '').slice(11, 16)) + '–' + esc((r.windowEnd || '').slice(11, 16)) + '</span>' +
						(r.worker ? ' <span>' + esc(r.worker) + '</span>' : '') + esc(extra) + '</li>';
				}).join('');
				card.innerHTML =
					'<header class="tck-ops-card__head"><h3>' + esc(s.site.name) + '</h3>' + badge(sev[0], sev[1]) + '</header>' +
					(rounds !== '' ? '<ul class="tck-ops-rounds">' + rounds + '</ul>' : '<p class="tck-hint">' + esc(t('No rounds in the window.')) + '</p>') +
					'<footer class="tck-ops-card__foot"><span>' + esc(tf('%s, %s', [n('1 open alert', '%n open alerts', s.alerts.length), n('1 open task', '%n open tasks', s.openTasks)])) + '</span>' +
					'<button type="button" class="tck-btn" data-ops-map="' + s.site.id + '">' + esc(t('Map')) + '</button></footer>';
				card.querySelector('[data-ops-map]').addEventListener('click', function () {
					if (siteSel) { siteSel.value = String(s.site.id); siteSel.dispatchEvent(new Event('change')); }
					document.getElementById('tck-sec-map').scrollIntoView({ behavior: 'smooth', block: 'start' });
				});
				board.appendChild(card);
			});
		});
	}

	/* ── Map + geofences + trail ────────────────────────────────────── */
	var map = null, mapLayers = { tile: null, degraded: false, gf: [], cp: [], pos: [], trail: null };
	function ensureMap() {
		if (map || typeof L === 'undefined') { return; }
		var el = document.getElementById('tck-map');
		if (!el) { return; }
		map = L.map(el, { zoomControl: true, attributionControl: true });
		map.setView([51.0, 10.0], 5);
		map.on('click', function (e) {
			var form = document.getElementById('tck-gf-form');
			if (form && !form.classList.contains('tck-hidden')) {
				form.querySelector('[name="center_lat"]').value = e.latlng.lat.toFixed(6);
				form.querySelector('[name="center_lon"]').value = e.latlng.lng.toFixed(6);
			}
		});
	}
	function clearLayers(key) { (mapLayers[key] || []).forEach(function (l) { map.removeLayer(l); }); mapLayers[key] = []; }

	/* Schematic states: 'tiles' = provider basemap live; 'configured' =
	   admin picked no provider; 'degraded' = provider unreachable so the
	   local grid took over (SPEC AC-4: degrade, never blank). */
	var schematicHint = document.getElementById('tck-map-schematic');
	var schematicHintText = schematicHint ? schematicHint.textContent : '';
	function setSchematic(mode) {
		var el = document.getElementById('tck-map');
		if (el) { el.classList.toggle('tck-map--schematic', mode !== 'tiles'); }
		if (schematicHint) {
			schematicHint.hidden = mode === 'tiles';
			if (mode !== 'tiles') {
				schematicHint.textContent = mode === 'degraded'
					? t('Basemap unavailable — showing the built-in schematic view.')
					: schematicHintText;
			}
		}
	}
	function createTileLayer(tileUrl, attribution) {
		/* referrerPolicy: the page ships Referrer-Policy: no-referrer, but a
		   public tile policy (e.g. OSM's) requires a valid Referer — the
		   element attribute relaxes tile requests to origin-only, nothing
		   beyond what the provider sees anyway. */
		var layer = L.tileLayer(tileUrl, {
			maxZoom: 19,
			attribution: attribution,
			referrerPolicy: 'strict-origin-when-cross-origin',
		});
		var stats = { ok: 0, err: 0 };
		layer.on('tileload', function () {
			stats.ok++;
			if (mapLayers.degraded) { mapLayers.degraded = false; setSchematic('tiles'); }
		});
		layer.on('tileerror', function () {
			stats.err++;
			/* Degrade only when the provider never delivered a single tile —
			   transient 404s on a working provider must not flap the view. */
			if (stats.ok === 0 && stats.err >= 4 && mapLayers.tile === layer) {
				map.removeLayer(layer);
				mapLayers.tile = null;
				mapLayers.degraded = true;
				setSchematic('degraded');
				toast('error', t('Basemap unavailable — showing the built-in schematic view.'));
			}
		});
		return layer;
	}
	function loadMap() {
		var siteId = currentSite();
		var mapEl = document.getElementById('tck-map');
		if (!siteId || !mapEl) { return; }
		/* Without Leaflet the whole surface is dead — say so + offer retry
		   instead of a silent empty canvas. */
		if (typeof L === 'undefined') { loadFail(mapEl, null, loadMap); return; }
		ensureMap();
		api('GET', '/api/ops/' + siteId + '/map').then(function (j) {
			if (!j.success) { toast('error', t('Could not load data.')); return; }
			var tileUrl = j.data.tileUrl || '';
			if (mapLayers.tile && mapLayers.tile._url !== tileUrl) {
				map.removeLayer(mapLayers.tile);
				mapLayers.tile = null;
				mapLayers.degraded = false;
			}
			if (tileUrl !== '' && !mapLayers.tile) {
				mapLayers.tile = createTileLayer(tileUrl, j.data.tileAttribution || '').addTo(map);
			}
			if (mapLayers.tile && !mapLayers.degraded) { setSchematic('tiles'); }
			else { setSchematic(mapLayers.degraded ? 'degraded' : 'configured'); }
			var bounds = [];
			clearLayers('gf'); clearLayers('cp'); clearLayers('pos');
			(j.data.geofences || []).forEach(function (g) {
				var color = g.kind === 'restricted' ? '#b91c1c' : '#1d4ed8';
				if (g.shape === 'circle' && g.centerLat !== null) {
					var c = L.circle([g.centerLat, g.centerLon], { radius: g.radiusM, color: color, weight: 2, fillOpacity: 0.08 }).addTo(map);
					c.bindTooltip(g.kind === 'restricted' ? t('Restricted zone') : t('Site perimeter'));
					mapLayers.gf.push(c); bounds.push([g.centerLat, g.centerLon]);
				} else if (g.shape === 'polygon' && g.polygon) {
					var p = L.polygon(g.polygon, { color: color, weight: 2, fillOpacity: 0.08 }).addTo(map);
					mapLayers.gf.push(p);
					g.polygon.forEach(function (pt) { bounds.push(pt); });
				}
			});
			(j.data.checkpoints || []).forEach(function (c) {
				var m = L.circleMarker([parseFloat(c.geo_lat), parseFloat(c.geo_lon)], { radius: 7, color: '#0f766e', fillOpacity: 0.9 }).addTo(map);
				m.bindTooltip(c.name + (c.cp_kind === 'geo' ? ' · ' + t('GPS') : c.cp_kind === 'beacon' ? ' · ' + t('Beacon') : ''));
				mapLayers.cp.push(m); bounds.push([parseFloat(c.geo_lat), parseFloat(c.geo_lon)]);
			});
			(j.data.positions || []).forEach(function (p) {
				var m = L.marker([p.lat, p.lon]).addTo(map);
				m.bindTooltip((p.worker || '') + ' · ' + (p.at || ''));
				mapLayers.pos.push(m); bounds.push([p.lat, p.lon]);
			});
			if (bounds.length) { map.fitBounds(bounds, { padding: [30, 30], maxZoom: 17 }); }
			// populate the trail picker
			var sel = document.getElementById('tck-map-round');
			var play = document.getElementById('tck-trail-play');
			if (sel) {
				var prev = sel.value;
				var seen = {}, opts = '';
				(j.data.positions || []).forEach(function (p) {
					if (seen[p.roundId]) { return; }
					seen[p.roundId] = true;
					opts += '<option value="' + p.roundId + '">' + esc(tf('Round #%d', [p.roundId]) + ' · ' + (p.worker || '')) + '</option>';
				});
				sel.innerHTML = '<option value="">' + esc(t('Round…')) + '</option>' + opts;
				sel.value = prev; sel.hidden = opts === '';
				if (play) { play.hidden = opts === ''; }
			}
		});
	}
	// click-to-set-center for the geofence form
	document.addEventListener('DOMContentLoaded', function () {
		var gfBtn = document.getElementById('tck-gf-new');
		var gfForm = document.getElementById('tck-gf-form');
		if (gfBtn && gfForm) {
			gfBtn.addEventListener('click', function () {
				ensureMap();
				gfForm.classList.remove('tck-hidden');
				var lat = gfForm.querySelector('[name="center_lat"]');
				if (lat) { lat.focus(); }
			});
			gfForm.addEventListener('submit', function (ev) {
				ev.preventDefault();
				var fd = new FormData(gfForm);
				api('POST', '/api/sites/' + gfForm.dataset.siteId + '/geofences', {
					kind: fd.get('kind'), shape: 'circle',
					center_lat: fd.get('center_lat'), center_lon: fd.get('center_lon'), radius_m: fd.get('radius_m')
				}).then(function (j) {
					if (j.success) { toast('ok', t('Geofence saved')); gfForm.classList.add('tck-hidden'); loadMap(); loadGeofences(); }
					else { toast('error', j.message || t('Error')); }
				});
			});
		}
	});
	function loadGeofences() {
		var siteId = currentSite();
		if (!siteId) { return; }
		api('GET', '/api/sites/' + siteId + '/geofences').then(function (j) {
			var list = document.getElementById('tck-gf-list');
			if (!j.success || !list) { loadFail(list, '.tck-ops-gfrow', loadGeofences); return; }
			list.innerHTML = '';
			(j.data.geofences || []).forEach(function (g) {
				var row = document.createElement('div');
				row.className = 'tck-ops-gfrow';
				row.innerHTML = '<span>' + esc(g.kind === 'restricted' ? t('Restricted zone') : t('Perimeter')) + ' · ' + (g.shape === 'circle' ? 'r=' + g.radiusM + ' m' : t('polygon')) + '</span>';
				var del = document.createElement('button');
				del.type = 'button'; del.className = 'tck-btn'; del.textContent = t('Delete');
				del.addEventListener('click', function () {
					TCK.confirm(t('Delete this geofence?')).then(function (ok) {
						if (!ok) { return; }
						api('DELETE', '/api/geofences/' + g.id).then(function (j2) {
							if (j2.success) { toast('ok', t('Deleted')); loadGeofences(); loadMap(); }
						});
					});
				});
				row.appendChild(del); list.appendChild(row);
			});
		});
	}
	// trail replay
	var trailPlay = document.getElementById('tck-trail-play');
	var roundSel = document.getElementById('tck-map-round');
	if (trailPlay && roundSel) {
		trailPlay.addEventListener('click', function () {
			var rid = roundSel.value;
			if (!rid) { toast('error', t('Pick a round first.')); return; }
			api('GET', '/api/rounds/' + rid + '/trail').then(function (j) {
				if (!j.success) { toast('error', j.message || t('Error')); return; }
				var pts = (j.data.trail || []).map(function (p) { return [p.lat, p.lon]; });
				if (!pts.length) { toast('error', t('No positions recorded for this round.')); return; }
				if (mapLayers.trail) { map.removeLayer(mapLayers.trail); }
				mapLayers.trail = L.polyline(pts, { color: '#7c3aed', weight: 3 }).addTo(map);
				map.fitBounds(mapLayers.trail.getBounds(), { padding: [30, 30] });
				announce(tf('Trail loaded — %d points.', [pts.length]));
			});
		});
	}


	/* ── Tasks ──────────────────────────────────────────────────────── */
	function loadMembers() {
		var siteId = currentSite();
		var sel = document.getElementById('tck-task-assignee');
		if (!siteId || !sel) { return; }
		api('GET', '/api/sites/' + siteId + '/members').then(function (j) {
			if (!j.success) { toast('error', t('Could not load data.')); return; }
			var cur = sel.value;
			sel.innerHTML = '<option value="">' + esc(t('Unassigned')) + '</option>';
			(j.data.members || []).forEach(function (m) {
				var o = document.createElement('option');
				o.value = m.uid; o.textContent = m.displayName || m.uid;
				sel.appendChild(o);
			});
			sel.value = cur;
		});
	}
	function loadTasks() {
		var siteId = currentSite();
		var ul = document.getElementById('tck-tasks');
		var empty = document.getElementById('tck-tasks-empty');
		if (!siteId || !ul) { return; }
		api('GET', '/api/sites/' + siteId + '/tasks').then(function (j) {
			if (!j.success) { loadFail(ul, '.tck-list__row', loadTasks); return; }
			ul.innerHTML = '';
			var tasks = j.data.tasks || [];
			if (empty) { empty.hidden = tasks.length !== 0; }
			tasks.forEach(function (tk) {
				var li = document.createElement('li');
				li.className = 'tck-list__row';
				li.innerHTML = '<div class="tck-list__main"><span class="tck-list__title">' + esc(tk.title) + '</span>' +
					'<span class="tck-list__sub">' + esc(tk.assigneeName || tk.assigneeUid || t('Unassigned')) + (tk.dueAt ? ' · ' + esc(tf('due %s', [fmtTs(tk.dueAt)])) : '') + '</span></div>';
				var aside = document.createElement('div');
				aside.className = 'tck-list__aside';
				var TASK_BADGE = { open: 'warning', done: 'success', cancelled: 'info' };
				aside.insertAdjacentHTML('beforeend', badge(tk.status === 'open' ? t('Open') : tk.status === 'done' ? t('Done') : t('Cancelled'), TASK_BADGE[tk.status] || ''));
				if (tk.status === 'open') {
					var done = document.createElement('button');
					done.type = 'button'; done.className = 'tck-btn'; done.textContent = t('Complete');
					done.addEventListener('click', function () {
						done.disabled = true;
						api('POST', '/api/tasks/' + tk.id + '/complete', {}).then(function (j2) {
							if (j2.success) { toast('ok', t('Task completed')); loadTasks(); } else { done.disabled = false; toast('error', j2.message || t('Error')); }
						});
					});
					aside.appendChild(done);
				}
				li.appendChild(aside);
				ul.appendChild(li);
			});
		});
	}

	/* ── Logbook ────────────────────────────────────────────────────── */
	function loadLogbook() {
		var siteId = currentSite();
		var ul = document.getElementById('tck-logbook');
		var empty = document.getElementById('tck-log-empty');
		if (!siteId || !ul) { return; }
		api('GET', '/api/sites/' + siteId + '/logbook').then(function (j) {
			if (!j.success) { loadFail(ul, '.tck-list__row', loadLogbook); return; }
			ul.innerHTML = '';
			var rows = j.data.entries || [];
			if (empty) { empty.hidden = rows.length !== 0; }
			rows.forEach(function (e) {
				var li = document.createElement('li');
				li.className = 'tck-list__row';
				var kindLabel = { note: t('Note'), handover: t('Handover'), hazard: t('Hazard') }[e.kind] || e.kind;
				li.innerHTML = '<div class="tck-list__main"><span class="tck-list__title">' +
					(e.pinned ? '📌 ' : '') + (e.important ? '★ ' : '') + esc(kindLabel) + ' — ' + esc(e.body.slice(0, 140)) + (e.body.length > 140 ? '…' : '') + '</span>' +
					'<span class="tck-list__sub">' + esc(e.authorName || e.authorUid) + ' · ' + esc(fmtTs(e.createdAt)) +
					' · ' + esc(tf('%d acked', [(e.ackedBy || []).length])) + '</span></div>';
				var aside = document.createElement('div');
				aside.className = 'tck-list__aside';
				var ack = document.createElement('button');
				ack.type = 'button'; ack.className = 'tck-btn'; ack.textContent = t('Acknowledge');
				ack.addEventListener('click', function () {
					ack.disabled = true;
					api('POST', '/api/logbook/' + e.id + '/ack').then(function (j2) {
						if (j2.success) { toast('ok', t('Acknowledged')); loadLogbook(); } else { ack.disabled = false; toast('error', j2.message || t('Error')); }
					});
				});
				aside.appendChild(ack);
				var lf = document.getElementById('tck-log-form');
				if (lf && lf.dataset.canManage === '1') {
					var send = document.createElement('button');
					send.type = 'button'; send.className = 'tck-btn'; send.textContent = t('Send to customer');
					send.addEventListener('click', function () {
						send.disabled = true;
						var open = function (contact) {
							send.disabled = false;
							window.TCK.sendEntry({
								title: t('Send to customer'),
								text: t('Mails this logbook entry to the recipient.'),
								endpoint: '/api/logbook/' + e.id + '/send',
								recipient: contact || '',
							});
						};
						var sid = currentSite();
						if (siteContacts[sid] !== undefined) { open(siteContacts[sid]); return; }
						api('GET', '/api/sites/' + sid).then(function (sj) {
							siteContacts[sid] = (sj.success && sj.data && sj.data.clientContact) || '';
							open(siteContacts[sid]);
						}).catch(function () { open(''); });
					});
					aside.appendChild(send);
				}
				li.appendChild(aside); ul.appendChild(li);
			});
		});
	}

	/* ── KPIs ───────────────────────────────────────────────────────── */
	function loadKpis() {
		var siteId = currentSite();
		var grid = document.getElementById('tck-kpis');
		if (!siteId || !grid) { return; }
		var from = document.getElementById('tck-kpi-from').value;
		var to = document.getElementById('tck-kpi-to').value;
		api('GET', '/api/sites/' + siteId + '/kpis' + (from && to ? '?from=' + from + '&to=' + to : '')).then(function (j) {
			if (!j.success) { loadFail(grid, '.tck-kpi', loadKpis); return; }
			var d = j.data;
			var cards = [
				[t('Checkpoint hit rate'), d.hit_rate_pct === null ? '—' : d.hit_rate_pct + '%', tf('Target: %d percent', [d.sla_hit_target_pct])],
				[t('Punctuality'), d.punctuality_pct === null ? '—' : d.punctuality_pct + '%', tf('within %d min', [d.sla_punctuality_min])],
				[t('Coverage'), d.coverage_pct === null ? '—' : d.coverage_pct + '%', t('rounds not missed')],
				[t('Open incidents'), String(d.open_incidents), d.oldest_open_incident_h !== null ? tf('oldest %d h', [d.oldest_open_incident_h]) : ''],
			];
			grid.innerHTML = '';
			if (d.insufficient) {
				var note = document.createElement('p');
				note.className = 'tck-hint';
				note.textContent = t('Too few rounds in this period for meaningful rates.');
				grid.appendChild(note);
			}
			cards.forEach(function (c) {
				var el = document.createElement('div');
				el.className = 'tck-kpi';
				el.innerHTML = '<span class="tck-kpi__value">' + esc(c[1]) + '</span><span class="tck-kpi__label">' + esc(c[0]) + '</span>' + (c[2] ? '<span class="tck-kpi__sub">' + esc(c[2]) + '</span>' : '');
				grid.appendChild(el);
			});
		});
	}

	/* ── form toggles + submit ──────────────────────────────────────── */
	function bindToggle(btnId, formId) {
		var b = document.getElementById(btnId), f = document.getElementById(formId);
		if (b && f) { b.addEventListener('click', function () { f.classList.toggle('tck-hidden'); var i = f.querySelector('input,textarea,select'); if (i && !f.classList.contains('tck-hidden')) { i.focus(); } }); }
	}
	document.querySelectorAll('[data-tck-cancel]').forEach(function (btn) {
		btn.addEventListener('click', function () { var f = document.getElementById(btn.getAttribute('data-tck-cancel')); if (f) { f.classList.add('tck-hidden'); } });
	});
	bindToggle('tck-task-new', 'tck-task-form');
	bindToggle('tck-log-new', 'tck-log-form');

	var taskForm = document.getElementById('tck-task-form');
	if (taskForm) {
		taskForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var fd = new FormData(taskForm);
			api('POST', '/api/sites/' + taskForm.dataset.siteId + '/tasks', {
				title: fd.get('title'), assignee_uid: fd.get('assignee_uid') || null,
				due_at: fd.get('due_at') || null, body: fd.get('body') || null
			}).then(function (j) {
				if (j.success) { toast('ok', t('Task created')); taskForm.reset(); taskForm.classList.add('tck-hidden'); loadTasks(); }
				else { toast('error', j.message || t('Error')); }
			});
		});
	}
	var logForm = document.getElementById('tck-log-form');
	if (logForm) {
		logForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var fd = new FormData(logForm);
			api('POST', '/api/sites/' + logForm.dataset.siteId + '/logbook', {
				kind: fd.get('kind'), body: fd.get('body'), pinned: fd.get('pinned') === '1',
				important: fd.get('important') === '1'
			}).then(function (j) {
				if (j.success) { toast('ok', t('Entry added')); logForm.reset(); logForm.classList.add('tck-hidden'); loadLogbook(); }
				else { toast('error', j.message || t('Error')); }
			});
		});
	}
	var kpiLoad = document.getElementById('tck-kpi-load');
	if (kpiLoad) { kpiLoad.addEventListener('click', loadKpis); }
	// default range: last 30 days
	var kf = document.getElementById('tck-kpi-from'), kt = document.getElementById('tck-kpi-to');
	if (kf && kt) {
		var d = new Date(); kt.value = ymdLocal(d);
		d.setDate(d.getDate() - 30); kf.value = ymdLocal(d);
	}

	/* ── boot + site switch + light polling ─────────────────────────── */
	function boot() {
		loadBoard(); loadAlerts(); loadTasks(); loadLogbook(); loadKpis(); loadGeofences();
		if (currentSite()) { loadMap(); loadMembers(); }
	}
	if (siteSel) {
		siteSel.addEventListener('change', function () {
			loadAlerts(); loadTasks(); loadLogbook(); loadKpis(); loadGeofences(); loadMap(); loadMembers();
		});
	}
	boot();
	setInterval(function () { loadBoard(); loadAlerts(); }, 30000); // ops freshness — board+alerts only, not the map
	setInterval(loadMap, 45000);
})();

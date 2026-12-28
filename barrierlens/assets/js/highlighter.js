/**
 * BarrierLens Logged-In Admin On-Page Highlighter & Keyboard Tab-Order Overlay.
 * Loaded ONLY when a logged-in editor/admin clicks "BarrierLens Inspector" in WP Admin Bar.
 * Never loaded for anonymous visitors.
 */
(function () {
	'use strict';

	if (!window.BarrierLensAuditEngine) return;

	var FOCUSABLE_SELECTOR = [
		'a[href]',
		'area[href]',
		'button:not([disabled])',
		'input:not([disabled]):not([type="hidden"])',
		'select:not([disabled])',
		'textarea:not([disabled])',
		'summary',
		'iframe',
		'[contenteditable]:not([contenteditable="false"])',
		'[tabindex]'
	].join(', ');

	function makeEl(tag, cls, text) {
		var el = document.createElement(tag);
		if (cls) el.className = cls;
		if (text !== undefined) el.textContent = text;
		return el;
	}

	function makeSvgEl(tag, attrs) {
		var el = document.createElementNS('http://www.w3.org/2000/svg', tag);
		Object.keys(attrs || {}).forEach(function (k) {
			el.setAttribute(k, String(attrs[k]));
		});
		return el;
	}

	function isVisibleFocusable(el) {
		if (!el || el.nodeType !== 1) return false;
		if (el.closest('#barrierlens-highlighter-root') || el.closest('#wpadminbar')) return false;
		if (el.disabled || el.getAttribute('aria-hidden') === 'true') return false;
		if (el.hasAttribute('tabindex')) {
			var ti = parseInt(el.getAttribute('tabindex'), 10);
			if (!isNaN(ti) && ti < 0) return false;
		}
		var cs = window.getComputedStyle(el);
		if (cs.display === 'none' || cs.visibility === 'hidden' || parseFloat(cs.opacity) === 0) return false;
		var rect = el.getBoundingClientRect();
		return rect.width > 0 && rect.height > 0;
	}

	function getStickyOverlays() {
		var list = [];
		var all = document.querySelectorAll('header, nav, footer, div, section, aside');
		for (var i = 0; i < Math.min(all.length, 300); i++) {
			var el = all[i];
			if (el.closest('#wpadminbar') || el.closest('#barrierlens-highlighter-root')) continue;
			var cs = window.getComputedStyle(el);
			if (cs.position !== 'fixed' && cs.position !== 'sticky') continue;
			if (cs.display === 'none' || cs.visibility === 'hidden' || parseFloat(cs.opacity) === 0) continue;
			var r = el.getBoundingClientRect();
			if (r.width >= 40 && r.height >= 20) {
				list.push({ el: el, rect: r });
			}
		}
		return list;
	}

	function computeTabStops() {
		var raw = Array.prototype.slice.call(document.querySelectorAll(FOCUSABLE_SELECTOR));
		var positive = [];
		var normal = [];

		raw.forEach(function (el, domIdx) {
			if (!isVisibleFocusable(el)) return;
			var rawTi = el.getAttribute('tabindex');
			var ti = rawTi !== null ? parseInt(rawTi, 10) : 0;
			if (isNaN(ti)) ti = 0;
			var entry = { el: el, domIdx: domIdx, tabindex: ti };
			if (ti > 0) {
				positive.push(entry);
			} else {
				normal.push(entry);
			}
		});

		positive.sort(function (a, b) {
			if (a.tabindex !== b.tabindex) return a.tabindex - b.tabindex;
			return a.domIdx - b.domIdx;
		});

		var ordered = positive.concat(normal);
		var overlays = getStickyOverlays();
		var jumpThreshold = Math.max((window.innerWidth || 1280) * 0.75, 700);
		var prevCenter = null;

		return ordered.map(function (entry, idx) {
			var r = entry.el.getBoundingClientRect();
			var cx = r.left + r.width / 2 + window.scrollX;
			var cy = r.top + r.height / 2 + window.scrollY;
			var anomalies = [];

			if (entry.tabindex > 0) {
				anomalies.push('positive-tabindex');
			}
			if (prevCenter) {
				var dist = Math.sqrt(Math.pow(cx - prevCenter.x, 2) + Math.pow(cy - prevCenter.y, 2));
				if (dist > jumpThreshold || (cy < prevCenter.y - 400)) {
					anomalies.push('large-jump');
				}
			}
			for (var o = 0; o < overlays.length; o++) {
				var ov = overlays[o];
				if (ov.el.contains(entry.el) || entry.el.contains(ov.el)) continue;
				var vr = ov.rect;
				if (
					(r.left + r.width / 2) >= vr.left &&
					(r.left + r.width / 2) <= vr.right &&
					(r.top + r.height / 2) >= vr.top &&
					(r.top + r.height / 2) <= vr.bottom
				) {
					anomalies.push('obscured');
					break;
				}
			}

			prevCenter = { x: cx, y: cy };
			var label = (entry.el.getAttribute('aria-label') || entry.el.textContent || entry.el.getAttribute('placeholder') || entry.el.tagName).trim().replace(/\s+/g, ' ').slice(0, 48);

			return {
				order: idx + 1,
				el: entry.el,
				rect: r,
				cx: cx,
				cy: cy,
				tabindex: entry.tabindex,
				anomalies: anomalies,
				label: label || entry.el.tagName.toLowerCase(),
				tag: entry.el.tagName.toLowerCase()
			};
		});
	}

	function renderOverlay(result) {
		var existing = document.getElementById('barrierlens-highlighter-root');
		if (existing) existing.remove();

		var root = makeEl('div', 'barrierlens-highlighter bl-hl-root');
		root.id = 'barrierlens-highlighter-root';
		root.setAttribute('role', 'region');
		root.setAttribute('aria-label', 'BarrierLens On-Page Accessibility Inspector');

		var issuesLayer = makeEl('div', 'bl-hl-layer');
		issuesLayer.id = 'bl-hl-issues-layer';
		var tabLayer = makeEl('div', 'bl-hl-layer');
		tabLayer.id = 'bl-hl-tab-layer';
		tabLayer.hidden = true;

		var panel = makeEl('aside', 'bl-hl-panel');
		panel.setAttribute('tabindex', '-1');

		var header = makeEl('div', 'bl-hl-header');
		var titleWrap = makeEl('div', 'bl-hl-title-wrap');
		var title = makeEl('strong', '', 'BarrierLens (' + result.issues.length + ' findings)');
		titleWrap.appendChild(title);

		var modeNav = makeEl('div', 'bl-hl-mode-switch');
		modeNav.setAttribute('role', 'group');
		modeNav.setAttribute('aria-label', 'Inspector View');
		var issuesModeBtn = makeEl('button', 'bl-hl-mode-btn is-active', 'Issues');
		issuesModeBtn.type = 'button';
		issuesModeBtn.id = 'bl-hl-mode-issues';
		issuesModeBtn.setAttribute('aria-pressed', 'true');
		var tabModeBtn = makeEl('button', 'bl-hl-mode-btn', 'Tab Order');
		tabModeBtn.type = 'button';
		tabModeBtn.id = 'bl-hl-mode-taborder';
		tabModeBtn.setAttribute('aria-pressed', 'false');
		modeNav.appendChild(issuesModeBtn);
		modeNav.appendChild(tabModeBtn);

		var closeBtn = makeEl('button', 'bl-hl-close', 'Close');
		closeBtn.type = 'button';
		closeBtn.setAttribute('aria-label', 'Close BarrierLens inspector');

		header.appendChild(titleWrap);
		header.appendChild(modeNav);
		header.appendChild(closeBtn);
		panel.appendChild(header);

		var note = makeEl('p', 'bl-hl-note', 'Automated checks catch ~30–50% of WCAG issues. Admin-only overlay — visitors never see this.');
		panel.appendChild(note);

		var issuesList = makeEl('ul', 'bl-hl-list');
		var tabList = makeEl('ul', 'bl-hl-list');
		tabList.hidden = true;

		var selected;
		var flashTarget;
		var flashTimer;
		function clearFlash() {
			clearTimeout(flashTimer);
			if (flashTarget) {
				flashTarget.removeAttribute('data-bl-focus-flash');
				flashTarget.classList.remove('barrierlens-focus-flash');
			}
		}

		function focusAndFlash(btn, targetEl) {
			if (selected) selected.removeAttribute('aria-current');
			selected = btn;
			btn.setAttribute('aria-current', 'true');
			clearFlash();
			if (targetEl) {
				var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
				targetEl.scrollIntoView({ behavior: reduced ? 'instant' : 'smooth', block: 'center' });
				flashTarget = targetEl;
				targetEl.classList.add('barrierlens-focus-flash');
				targetEl.setAttribute('data-bl-focus-flash', '1');
				flashTimer = setTimeout(clearFlash, 1800);
			}
		}

		result.issues.slice(0, 60).forEach(function (issue, idx) {
			var num = idx + 1;
			var item = makeEl('li', 'bl-hl-item bl-hl-impact-' + (issue.impact || 'moderate'));
			var btn = makeEl('button', 'bl-hl-item-btn');
			btn.type = 'button';
			btn.appendChild(makeEl('span', 'bl-hl-num', String(num)));
			btn.appendChild(makeEl('span', 'bl-hl-rule', (issue.wcag_sc ? issue.wcag_sc + ' · ' : '') + issue.rule_id));
			btn.appendChild(makeEl('span', 'bl-hl-msg', issue.message));

			var targetEl = null;
			try {
				if (issue.selector) targetEl = document.querySelector(issue.selector);
			} catch (e) {
				targetEl = null;
			}

			if (targetEl) {
				var rect = targetEl.getBoundingClientRect();
				if (rect.width > 0 && rect.height > 0) {
					var badge = makeEl('div', 'bl-hl-box bl-hl-impact-' + (issue.impact || 'moderate'));
					badge.style.top = (rect.top + window.scrollY) + 'px';
					badge.style.left = (rect.left + window.scrollX) + 'px';
					badge.style.width = Math.max(rect.width, 16) + 'px';
					badge.style.height = Math.max(rect.height, 16) + 'px';
					badge.appendChild(makeEl('span', 'bl-hl-box-tag', String(num)));
					issuesLayer.appendChild(badge);
				}
			}

			btn.addEventListener('click', function () {
				focusAndFlash(btn, targetEl);
			});

			item.appendChild(btn);
			issuesList.appendChild(item);
		});

		if (result.issues.length === 0) {
			issuesList.appendChild(makeEl('li', 'bl-hl-empty', 'No automated issues found on this page. Continue with manual keyboard and screen-reader testing.'));
		}

		var tabRendered = false;
		function ensureTabOrderRendered() {
			if (tabRendered) return;
			tabRendered = true;
			var stops = computeTabStops();

			var docW = Math.max(document.documentElement.scrollWidth, document.body.scrollWidth, window.innerWidth || 1280);
			var docH = Math.max(document.documentElement.scrollHeight, document.body.scrollHeight, window.innerHeight || 800);
			var svg = makeSvgEl('svg', {
				'class': 'bl-tab-svg',
				width: docW,
				height: docH,
				viewBox: '0 0 ' + docW + ' ' + docH,
				'aria-hidden': 'true'
			});
			var defs = makeSvgEl('defs', {});
			var marker = makeSvgEl('marker', {
				id: 'bl-tab-arrow',
				markerWidth: 8,
				markerHeight: 8,
				refX: 6,
				refY: 3,
				orient: 'auto'
			});
			marker.appendChild(makeSvgEl('path', { d: 'M0,0 L0,6 L6,3 z', fill: '#0b5d56' }));
			defs.appendChild(marker);
			svg.appendChild(defs);

			for (var i = 0; i < stops.length - 1; i++) {
				var a = stops[i];
				var b = stops[i + 1];
				var hasJump = b.anomalies.indexOf('large-jump') !== -1 || b.anomalies.indexOf('positive-tabindex') !== -1;
				var path = makeSvgEl('path', {
					'class': hasJump ? 'bl-tab-line bl-tab-line-warn' : 'bl-tab-line',
					d: 'M' + Math.round(a.cx) + ',' + Math.round(a.cy) + ' L' + Math.round(b.cx) + ',' + Math.round(b.cy),
					'marker-end': 'url(#bl-tab-arrow)'
				});
				svg.appendChild(path);
			}
			tabLayer.appendChild(svg);

			var anomalyCount = 0;
			stops.forEach(function (stop) {
				var hasAnomaly = stop.anomalies.length > 0;
				if (hasAnomaly) anomalyCount++;

				var dot = makeEl('div', 'bl-tab-stop' + (hasAnomaly ? ' is-anomaly' : ''), String(stop.order));
				dot.style.left = Math.round(stop.rect.left + window.scrollX) + 'px';
				dot.style.top = Math.round(stop.rect.top + window.scrollY) + 'px';
				dot.setAttribute('data-stop-order', String(stop.order));
				if (hasAnomaly) {
					dot.setAttribute('data-anomalies', stop.anomalies.join(','));
				}
				tabLayer.appendChild(dot);

				var li = makeEl('li', 'bl-hl-item' + (hasAnomaly ? ' bl-hl-impact-serious' : ''));
				var btn = makeEl('button', 'bl-hl-item-btn');
				btn.type = 'button';
				btn.appendChild(makeEl('span', 'bl-hl-num', String(stop.order)));
				btn.appendChild(makeEl('span', 'bl-hl-rule', stop.tag + (stop.tabindex > 0 ? ' [tabindex=' + stop.tabindex + ']' : '') + (hasAnomaly ? ' · ' + stop.anomalies.join(', ') : '')));
				btn.appendChild(makeEl('span', 'bl-hl-msg', stop.label));
				btn.addEventListener('click', function () {
					focusAndFlash(btn, stop.el);
				});
				li.appendChild(btn);
				tabList.appendChild(li);
			});

			if (stops.length === 0) {
				tabList.appendChild(makeEl('li', 'bl-hl-empty', 'No visible focusable controls detected.'));
			} else {
				note.textContent = 'Tab Order: ' + stops.length + ' focusable stop(s), ' + anomalyCount + ' anomaly flag(s) (positive-tabindex / large-jump / obscured).';
			}
		}

		function setMode(mode) {
			var showTab = (mode === 'taborder');
			issuesLayer.hidden = showTab;
			issuesList.hidden = showTab;
			tabLayer.hidden = !showTab;
			tabList.hidden = !showTab;
			issuesModeBtn.classList.toggle('is-active', !showTab);
			issuesModeBtn.setAttribute('aria-pressed', showTab ? 'false' : 'true');
			tabModeBtn.classList.toggle('is-active', showTab);
			tabModeBtn.setAttribute('aria-pressed', showTab ? 'true' : 'false');
			if (showTab) {
				ensureTabOrderRendered();
			} else {
				note.textContent = 'Automated checks catch ~30–50% of WCAG issues. Admin-only overlay — visitors never see this.';
			}
		}

		issuesModeBtn.addEventListener('click', function () { setMode('issues'); });
		tabModeBtn.addEventListener('click', function () { setMode('taborder'); });

		panel.appendChild(issuesList);
		panel.appendChild(tabList);
		root.appendChild(issuesLayer);
		root.appendChild(tabLayer);
		root.appendChild(panel);
		document.body.appendChild(root);

		function onKey(ev) {
			if (ev.key === 'Escape') close();
		}
		function close() {
			clearFlash();
			document.removeEventListener('keydown', onKey);
			root.remove();
			var trigger = document.querySelector('#wp-admin-bar-barrierlens-highlighter a');
			if (trigger) trigger.focus({ preventScroll: true });
		}
		closeBtn.addEventListener('click', close);
		document.addEventListener('keydown', onKey);
		panel.focus({ preventScroll: true });
	}

	function startHighlighter() {
		setTimeout(function () {
			window.BarrierLensAuditEngine.runAudit().then(renderOverlay);
		}, 250);
	}

	if (document.readyState === 'complete') {
		startHighlighter();
	} else {
		window.addEventListener('load', startHighlighter);
	}
})();

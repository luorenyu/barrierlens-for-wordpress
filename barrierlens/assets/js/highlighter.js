/**
 * BarrierLens Logged-In Admin On-Page Highlighter.
 * Loaded ONLY when a logged-in editor/admin clicks "BarrierLens Inspector" in WP Admin Bar.
 * Never loaded for anonymous visitors.
 */
(function () {
	'use strict';

	if (!window.BarrierLensAuditEngine) return;

	function makeEl(tag, cls, text) {
		var el = document.createElement(tag);
		if (cls) el.className = cls;
		if (text !== undefined) el.textContent = text;
		return el;
	}

	function renderOverlay(result) {
		var existing = document.getElementById('barrierlens-highlighter-root');
		if (existing) existing.remove();

		var root = makeEl('div', 'bl-hl-root');
		root.id = 'barrierlens-highlighter-root';
		root.setAttribute('role', 'region');
		root.setAttribute('aria-label', 'BarrierLens On-Page Accessibility Inspector');

		var panel = makeEl('aside', 'bl-hl-panel');
		panel.setAttribute('tabindex', '-1');

		var header = makeEl('div', 'bl-hl-header');
		var title = makeEl('strong', '', 'BarrierLens (' + result.issues.length + ' findings)');
		var closeBtn = makeEl('button', 'bl-hl-close', 'Close');
		closeBtn.type = 'button';
		closeBtn.setAttribute('aria-label', 'Close BarrierLens inspector');
		header.appendChild(title);
		header.appendChild(closeBtn);
		panel.appendChild(header);

		var note = makeEl('p', 'bl-hl-note', 'Automated checks catch ~30–50% of WCAG issues. Admin-only overlay — visitors never see this.');
		panel.appendChild(note);

		var list = makeEl('ul', 'bl-hl-list');
		var badges = [];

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
					var tag = makeEl('span', 'bl-hl-box-tag', String(num));
					badge.appendChild(tag);
					root.appendChild(badge);
					badges.push(badge);
				}
			}

			btn.addEventListener('click', function () {
				if (targetEl) {
					targetEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
					targetEl.setAttribute('data-bl-focus-flash', '1');
					setTimeout(function () {
						targetEl.removeAttribute('data-bl-focus-flash');
					}, 1800);
				}
			});

			item.appendChild(btn);
			list.appendChild(item);
		});

		if (result.issues.length === 0) {
			list.appendChild(makeEl('li', 'bl-hl-empty', 'No automated issues found on this page. Continue with manual keyboard and screen-reader testing.'));
		}

		panel.appendChild(list);
		root.appendChild(panel);
		document.body.appendChild(root);

		function close() {
			root.remove();
		}
		closeBtn.addEventListener('click', close);
		document.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape') close();
		});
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

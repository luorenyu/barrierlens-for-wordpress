/**
 * BarrierLens Opt-In Safe Fixes JS (enqueued ONLY when a JS-assisted toggle is enabled).
 * Never renders any floating toolbar or overlay widget.
 */
(function () {
	'use strict';

	var cfg = window.barrierlensSafeFixes || {};

	function runFixes() {
		// 1. Skip link target fallback (#main -> main, [role="main"], #content, article, h1).
		if (cfg.skipLink) {
			var skip = document.querySelector('.barrierlens-skip-link');
			if (skip && !document.getElementById('main')) {
				var target = document.querySelector('main, [role="main"], #content, article, h1');
				if (target) {
					if (!target.id) {
						target.id = 'barrierlens-main-target';
					}
					skip.setAttribute('href', '#' + target.id);
					if (!target.hasAttribute('tabindex')) {
						target.setAttribute('tabindex', '-1');
					}
				}
			}
		}

		// 2. Viewport pinch-zoom unlock (WCAG 1.4.4).
		if (cfg.preventZoomLock) {
			var metas = document.querySelectorAll('meta[name="viewport"]');
			metas.forEach(function (meta) {
				var content = meta.getAttribute('content') || '';
				if (!content) return;
				var parts = content.split(',').map(function (p) { return p.trim(); }).filter(Boolean);
				var filtered = parts.filter(function (part) {
					var low = part.toLowerCase();
					if (low === 'user-scalable=no' || low === 'user-scalable=0') {
						return false;
					}
					var ms = low.match(/^maximum-scale\s*=\s*([0-9.]+)/);
					if (ms && parseFloat(ms[1]) < 2) {
						return false;
					}
					return true;
				});
				var updated = filtered.join(', ');
				if (updated && updated !== content) {
					meta.setAttribute('content', updated);
				}
			});
		}

		// 3. DOM fallback labeling for search & comment inputs.
		if (cfg.labelForms) {
			var searchInputs = document.querySelectorAll('input[type="search"], form[role="search"] input[name="s"]');
			searchInputs.forEach(function (el) {
				if (el.id && document.querySelector('label[for="' + el.id + '"]')) return;
				if (el.closest('label')) return;
				if ((el.getAttribute('aria-label') || '').trim()) return;
				if ((el.getAttribute('aria-labelledby') || '').trim()) return;
				el.setAttribute('aria-label', cfg.searchLabel || 'Search');
			});
			var commentBox = document.querySelector('textarea#comment, textarea[name="comment"]');
			if (commentBox) {
				var hasLbl = (commentBox.id && document.querySelector('label[for="' + commentBox.id + '"]'))
					|| commentBox.closest('label')
					|| (commentBox.getAttribute('aria-label') || '').trim()
					|| (commentBox.getAttribute('aria-labelledby') || '').trim();
				if (!hasLbl) {
					commentBox.setAttribute('aria-label', cfg.commentLabel || 'Comment');
				}
			}
		}

		// 4. Normalize positive tabindex (>0 -> 0) and strip redundant title attributes.
		if (cfg.removePositiveTabindex) {
			var pos = document.querySelectorAll('[tabindex]');
			pos.forEach(function (el) {
				if (el.closest('#wpadminbar') || el.closest('#barrierlens-highlighter-root')) return;
				var raw = parseInt(el.getAttribute('tabindex'), 10);
				if (!isNaN(raw) && raw > 0) {
					el.setAttribute('tabindex', '0');
				}
			});
			var titled = document.querySelectorAll('a[title], button[title]');
			titled.forEach(function (el) {
				if (el.closest('#wpadminbar') || el.closest('#barrierlens-highlighter-root')) return;
				var titleVal = (el.getAttribute('title') || '').trim().toLowerCase();
				var textVal = (el.textContent || '').trim().toLowerCase();
				var ariaVal = (el.getAttribute('aria-label') || '').trim().toLowerCase();
				if (titleVal && (titleVal === textVal || titleVal === ariaVal)) {
					el.removeAttribute('title');
				}
			});
		}

		// 5. External target="_blank" hardening (noopener noreferrer + idempotent SR hint).
		if (cfg.externalLinkIndicator) {
			var newTabText = cfg.newTabText || '(opens in a new tab)';
			var blanks = document.querySelectorAll('a[target="_blank"]');
			blanks.forEach(function (a) {
				if (a.closest('#wpadminbar') || a.closest('#barrierlens-highlighter-root')) return;
				var relTokens = (a.getAttribute('rel') || '').toLowerCase().split(/\s+/).filter(Boolean);
				if (relTokens.indexOf('noopener') === -1) relTokens.push('noopener');
				if (relTokens.indexOf('noreferrer') === -1) relTokens.push('noreferrer');
				a.setAttribute('rel', relTokens.join(' '));

				if (a.getAttribute('data-bl-ext-done') === '1') return;
				var existing = (a.textContent || '').toLowerCase() + ' ' + (a.getAttribute('aria-label') || '').toLowerCase();
				if (existing.indexOf('new tab') === -1 && existing.indexOf('new window') === -1) {
					var sr = document.createElement('span');
					sr.className = 'barrierlens-sr-only';
					sr.textContent = ' ' + newTabText;
					a.appendChild(sr);
				}
				a.setAttribute('data-bl-ext-done', '1');
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', runFixes);
	} else {
		runFixes();
	}
})();

/**
 * BarrierLens Gutenberg & Classic Editor Pre-Publish Accessibility Check.
 * Runs locally on editor HTML content with zero build step and zero external calls.
 */
(function () {
	'use strict';

	function checkHtmlContent(html) {
		var issues = [];
		var parser = new DOMParser();
		var doc = parser.parseFromString('<body>' + (html || '') + '</body>', 'text/html');

		var imgs = doc.querySelectorAll('img');
		imgs.forEach(function (img, idx) {
			if (!img.hasAttribute('alt')) {
				issues.push({ severity: 'critical', rule: 'image-alt', text: 'Image #' + (idx + 1) + ' is missing an alt attribute.' });
			}
		});

		var links = doc.querySelectorAll('a[href]');
		links.forEach(function (a, idx) {
			var txt = (a.textContent || '').trim();
			var aria = (a.getAttribute('aria-label') || '').trim();
			var imgAlt = a.querySelector('img[alt]:not([alt=""])');
			if (!txt && !aria && !imgAlt) {
				issues.push({ severity: 'serious', rule: 'link-name', text: 'Link #' + (idx + 1) + ' has no descriptive text.' });
			}
		});

		var buttons = doc.querySelectorAll('button');
		buttons.forEach(function (b, idx) {
			var txt = (b.textContent || '').trim();
			var aria = (b.getAttribute('aria-label') || '').trim();
			if (!txt && !aria) {
				issues.push({ severity: 'critical', rule: 'button-name', text: 'Button #' + (idx + 1) + ' has no accessible name.' });
			}
		});

		var prevLevel = 0;
		doc.querySelectorAll('h1, h2, h3, h4, h5, h6').forEach(function (h) {
			var lvl = parseInt(h.tagName.slice(1), 10);
			if (prevLevel > 0 && lvl > prevLevel + 1) {
				issues.push({ severity: 'moderate', rule: 'heading-order', text: 'Heading skips from H' + prevLevel + ' to H' + lvl + ' ("' + (h.textContent || '').trim().slice(0, 40) + '").' });
			}
			prevLevel = lvl;
		});

		doc.querySelectorAll('iframe').forEach(function (iframe, idx) {
			if (!(iframe.getAttribute('title') || '').trim() && !(iframe.getAttribute('aria-label') || '').trim()) {
				issues.push({ severity: 'serious', rule: 'frame-title', text: 'Embedded iframe #' + (idx + 1) + ' is missing a title attribute.' });
			}
		});

		return issues;
	}

	function renderIssuesInto(container, issues) {
		container.innerHTML = '';
		if (issues.length === 0) {
			var ok = document.createElement('p');
			ok.className = 'barrierlens-ok';
			ok.textContent = 'No static pre-publish issues detected in post content. Remember to verify live contrast and keyboard navigation after publishing.';
			container.appendChild(ok);
			return;
		}
		var ul = document.createElement('ul');
		ul.style.margin = '8px 0 0 18px';
		ul.style.listStyle = 'disc';
		issues.forEach(function (iss) {
			var li = document.createElement('li');
			li.textContent = '[' + iss.severity.toUpperCase() + '] ' + iss.text;
			ul.appendChild(li);
		});
		container.appendChild(ul);
	}

	// Classic Editor metabox binding.
	document.addEventListener('DOMContentLoaded', function () {
		var btn = document.getElementById('barrierlens-metabox-check-btn');
		var out = document.getElementById('barrierlens-metabox-results');
		if (btn && out) {
			btn.addEventListener('click', function () {
				var html = '';
				if (window.wp && window.wp.data && window.wp.data.select('core/editor')) {
					html = window.wp.data.select('core/editor').getEditedPostContent() || '';
				} else if (window.tinymce && window.tinymce.activeEditor && !window.tinymce.activeEditor.isHidden()) {
					html = window.tinymce.activeEditor.getContent();
				} else {
					var ta = document.getElementById('content');
					html = ta ? ta.value : '';
				}
				renderIssuesInto(out, checkHtmlContent(html));
			});
		}
	});

	// Gutenberg Pre-Publish Panel (native wp.plugins + wp.editPost, zero JSX/build needed).
	if (window.wp && window.wp.plugins && window.wp.editPost && window.wp.element && window.wp.data) {
		var el = window.wp.element.createElement;
		var registerPlugin = window.wp.plugins.registerPlugin;
		var PluginPrePublishPanel = window.wp.editPost.PluginPrePublishPanel;
		var useSelect = window.wp.data.useSelect;

		if (registerPlugin && PluginPrePublishPanel && useSelect) {
			function PrePublishPanel() {
				var content = useSelect(function (select) {
					var ed = select('core/editor');
					return ed ? ed.getEditedPostContent() : '';
				}, []);
				var issues = checkHtmlContent(content);
				var cfg = window.barrierlensEditorConfig || {};

				return el(
					PluginPrePublishPanel,
					{
						title: 'BarrierLens Accessibility (' + issues.length + ')',
						initialOpen: true
					},
					el('p', { style: { fontSize: '12px', color: '#475569', marginTop: 0 } }, 'Static content check (does not compute live CSS contrast or JS states). Automated checks catch ~30–50% of WCAG issues.'),
					issues.length === 0
						? el('p', { style: { color: '#0f766e', fontWeight: 600 } }, 'No static issues found in block content.')
						: el(
							'ul',
							{ style: { margin: '0 0 10px 16px', listStyle: 'disc', fontSize: '12px' } },
							issues.map(function (iss, idx) {
								return el('li', { key: idx }, '[' + iss.severity.toUpperCase() + '] ' + iss.text);
							})
						),
					cfg.dashboardUrl
						? el('a', { href: cfg.dashboardUrl, className: 'components-button is-secondary is-small', target: '_blank', rel: 'noopener noreferrer' }, 'Open Full Rendered-DOM Auditor')
						: null
				);
			}

			registerPlugin('barrierlens-prepublish-check', {
				render: PrePublishPanel
			});
		}
	}
})();

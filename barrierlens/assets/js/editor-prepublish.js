/**
 * BarrierLens Gutenberg & Classic Editor Pre-Publish Accessibility Check,
 * WCAG 3.1.5 Multi-Language Readability Analyzer, and Optional Publish-Block Gate.
 * Runs locally with zero build step and zero external calls.
 */
(function () {
	'use strict';

	var LOCK_NAME = 'barrierlens-critical-a11y';
	var overrideUnlocked = false;

	function countSyllables(word) {
		var w = String(word || '').toLowerCase().replace(/[^a-z]/g, '');
		if (!w) return 0;
		if (w.length <= 3) return 1;
		w = w.replace(/(?:[^laeiouy]es|ed|[^laeiouy]e)$/, '');
		w = w.replace(/^y/, '');
		var m = w.match(/[aeiouy]{1,2}/g);
		return m ? Math.max(1, m.length) : 1;
	}

	function analyzeReadability(html, langCode) {
		var parser = new DOMParser();
		var doc = parser.parseFromString('<body>' + (html || '') + '</body>', 'text/html');
		doc.querySelectorAll('script, style, code, pre').forEach(function (n) { n.remove(); });
		var text = (doc.body ? doc.body.textContent : '') || '';
		text = text.replace(/\s+/g, ' ').trim();
		if (!text) return null;

		var words = text.split(/\s+/).filter(function (w) { return /[A-Za-zÀ-ÿ]/.test(w); });
		if (words.length < 30) return null;

		var sentences = text.split(/[.!?]+/).map(function (s) { return s.trim(); }).filter(function (s) { return s.length > 0; });
		var sentenceCount = Math.max(1, sentences.length);
		var lang = String(langCode || (document.documentElement.lang || 'en')).slice(0, 2).toLowerCase();

		if (lang === 'en') {
			var totalSyllables = 0;
			words.forEach(function (w) { totalSyllables += countSyllables(w); });
			var fkGrade = 0.39 * (words.length / sentenceCount) + 11.8 * (totalSyllables / words.length) - 15.59;
			var ease = 206.835 - 1.015 * (words.length / sentenceCount) - 84.6 * (totalSyllables / words.length);
			var grade = Math.max(0, Number(fkGrade.toFixed(1)));
			var easeRounded = Number(ease.toFixed(1));
			var complex = grade > 10.0;
			return {
				metric: 'FK Grade',
				lang: 'en',
				score: grade,
				ease: easeRounded,
				words: words.length,
				sentences: sentenceCount,
				complexWords: words.filter(function (w) { return countSyllables(w) >= 3; }).length,
				advisory: complex,
				label: 'FK Grade ' + grade + ' (Ease ' + easeRounded + ')'
			};
		}

		var longWords = words.filter(function (w) {
			return w.replace(/[^A-Za-zÀ-ÿ]/g, '').length > 6;
		}).length;
		var lix = (words.length / sentenceCount) + ((longWords * 100) / words.length);
		var lixRounded = Number(lix.toFixed(1));
		return {
			metric: 'LIX',
			lang: lang,
			score: lixRounded,
			ease: null,
			words: words.length,
			sentences: sentenceCount,
			complexWords: longWords,
			advisory: lixRounded > 50,
			label: 'LIX ' + lixRounded + ' (' + lang.toUpperCase() + ')'
		};
	}

	function checkHtmlContent(html) {
		var issues = [];
		var parser = new DOMParser();
		var doc = parser.parseFromString('<body>' + (html || '') + '</body>', 'text/html');

		doc.querySelectorAll('img').forEach(function (img, idx) {
			if (!img.hasAttribute('alt')) {
				issues.push({ severity: 'critical', rule: 'image-alt', text: 'Image #' + (idx + 1) + ' is missing an alt attribute.' });
			}
		});

		doc.querySelectorAll('a[href]').forEach(function (a, idx) {
			var txt = (a.textContent || '').trim();
			var aria = (a.getAttribute('aria-label') || '').trim();
			var imgAlt = a.querySelector('img[alt]:not([alt=""])');
			if (!txt && !aria && !imgAlt) {
				issues.push({ severity: 'serious', rule: 'link-name', text: 'Link #' + (idx + 1) + ' has no descriptive text.' });
			}
		});

		doc.querySelectorAll('button').forEach(function (b, idx) {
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

	function getClassicEditorHtml() {
		if (window.wp && window.wp.data && window.wp.data.select('core/editor')) {
			return window.wp.data.select('core/editor').getEditedPostContent() || '';
		}
		if (window.tinymce && window.tinymce.activeEditor && !window.tinymce.activeEditor.isHidden()) {
			return window.tinymce.activeEditor.getContent();
		}
		var ta = document.getElementById('content');
		return ta ? ta.value : '';
	}

	function renderIssuesInto(container, issues, readability) {
		container.innerHTML = '';

		if (readability) {
			var badge = document.createElement('p');
			badge.className = 'barrierlens-readability-badge' + (readability.advisory ? ' is-complex' : '');
			badge.textContent = 'WCAG 3.1.5 Readability: ' + readability.label + ' — ' + readability.words + ' words, ' + readability.sentences + ' sentences, ' + readability.complexWords + ' complex words' + (readability.advisory ? ' (advisory: consider simpler phrasing).' : '.');
			container.appendChild(badge);
		}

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

	// Classic Editor metabox + optional critical publish-block gate.
	function initMetaboxHandler() {
		var cfg = window.barrierlensEditorConfig || {};
		var btn = document.getElementById('barrierlens-metabox-check-btn');
		var out = document.getElementById('barrierlens-metabox-results');
		if (btn && out && !btn.getAttribute('data-bl-bound')) {
			btn.setAttribute('data-bl-bound', '1');
			btn.addEventListener('click', function () {
				var html = getClassicEditorHtml();
				renderIssuesInto(out, checkHtmlContent(html), analyzeReadability(html, cfg.siteLang));
			});
		}

		var postForm = document.getElementById('post');
		if (postForm && cfg.blockPublishOnCritical && !postForm.getAttribute('data-bl-bound')) {
			postForm.setAttribute('data-bl-bound', '1');
			postForm.addEventListener('submit', function (ev) {
				var issues = checkHtmlContent(getClassicEditorHtml());
				var critCount = issues.filter(function (i) { return i.severity === 'critical'; }).length;
				var overrideBox = document.getElementById('barrierlens-override-publish');
				var isOverridden = Boolean(cfg.canOverridePublishBlock && overrideBox && overrideBox.checked);
				if (critCount > 0 && !isOverridden) {
					ev.preventDefault();
					if (out) {
						renderIssuesInto(out, issues, analyzeReadability(getClassicEditorHtml(), cfg.siteLang));
						var alertDiv = document.createElement('div');
						alertDiv.setAttribute('role', 'alert');
						alertDiv.style.marginTop = '8px';
						alertDiv.style.color = '#b91c1c';
						alertDiv.style.fontWeight = '600';
						alertDiv.textContent = 'Publish blocked: ' + critCount + ' critical accessibility error(s) detected. Fix them or use the administrator override checkbox.';
						out.prepend(alertDiv);
					}
				}
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initMetaboxHandler);
	} else {
		initMetaboxHandler();
	}

	// Gutenberg Pre-Publish Panel + optional lockPostSaving gate (native wp.* APIs, zero build step).
	if (window.wp && window.wp.plugins && (window.wp.editor || window.wp.editPost) && window.wp.element && window.wp.data) {
		var el = window.wp.element.createElement;
		var useEffect = window.wp.element.useEffect;
		var useState = window.wp.element.useState;
		var registerPlugin = window.wp.plugins.registerPlugin;
		var PluginPrePublishPanel = (window.wp.editor && window.wp.editor.PluginPrePublishPanel) || (window.wp.editPost && window.wp.editPost.PluginPrePublishPanel);
		var useSelect = window.wp.data.useSelect;

		if (registerPlugin && PluginPrePublishPanel && useSelect) {
			function PrePublishPanel() {
				var cfg = window.barrierlensEditorConfig || {};
				var stateArr = useState(overrideUnlocked);
				var overridden = stateArr[0];
				var setOverridden = stateArr[1];

				var content = useSelect(function (select) {
					var ed = select('core/editor');
					return ed ? ed.getEditedPostContent() : '';
				}, []);

				var issues = checkHtmlContent(content);
				var critCount = issues.filter(function (i) { return i.severity === 'critical'; }).length;
				var readability = analyzeReadability(content, cfg.siteLang);
				var shouldLock = Boolean(cfg.blockPublishOnCritical && critCount > 0 && !overridden);

				useEffect(function () {
					var dispatch = window.wp.data.dispatch && window.wp.data.dispatch('core/editor');
					if (!dispatch || !dispatch.lockPostSaving || !dispatch.unlockPostSaving) return;
					if (shouldLock) {
						dispatch.lockPostSaving(LOCK_NAME);
					} else {
						dispatch.unlockPostSaving(LOCK_NAME);
					}
				}, [shouldLock]);

				return el(
					PluginPrePublishPanel,
					{
						title: 'BarrierLens Accessibility (' + issues.length + ')',
						initialOpen: true
					},
					el('p', { style: { fontSize: '12px', color: '#475569', marginTop: 0 } }, 'Static content check (does not compute live CSS contrast or JS states). Automated checks catch ~30–50% of WCAG issues.'),
					readability
						? el(
							'div',
							{
								className: 'barrierlens-readability-badge' + (readability.advisory ? ' is-complex' : ''),
								style: { fontSize: '12px', padding: '6px 8px', borderRadius: '4px', marginBottom: '8px', background: readability.advisory ? '#fefce8' : '#ecfdf5', color: readability.advisory ? '#854d0e' : '#065f46', border: '1px solid ' + (readability.advisory ? '#fde047' : '#a7f3d0') }
							},
							'WCAG 3.1.5 Readability: ' + readability.label + ' (' + readability.words + ' words, ' + readability.sentences + ' sentences, ' + readability.complexWords + ' complex)'
						)
						: null,
					shouldLock
						? el(
							'div',
							{ role: 'alert', style: { padding: '8px', marginBottom: '8px', background: '#fef2f2', border: '1px solid #fecaca', borderRadius: '4px', fontSize: '12px', color: '#991b1b' } },
							el('strong', null, 'Publish locked: '),
							critCount + ' critical issue(s) found. Fix them to unlock publishing.',
							cfg.canOverridePublishBlock
								? el(
									'div',
									{ style: { marginTop: '6px' } },
									el(
										'button',
										{
											type: 'button',
											className: 'components-button is-secondary is-small',
											onClick: function () {
												overrideUnlocked = true;
												setOverridden(true);
											}
										},
										'Override & Unlock Publish'
									)
								)
								: null
						)
						: null,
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

	window.BarrierLensReadability = {
		analyze: analyzeReadability,
		checkHtmlContent: checkHtmlContent
	};
})();

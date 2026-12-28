/**
 * BarrierLens Local Browser Audit Engine (runs ONLY inside WP Admin audit frames/tabs
 * or logged-in admin highlighter — never loaded for anonymous visitors).
 *
 * Combines locally bundled axe-core with custom WCAG 2.2 checks (Gate A verified):
 *   - SC 2.5.8 Target Size (Minimum) < 24x24px with inline & spacing-circle exceptions
 *   - SC 2.4.11 Focus Not Obscured sticky/fixed overlay check with Chromium 147 hit-test fallback
 *   - Effective RGBA contrast + CSS linear-gradient stops + nearest-passing hex suggestion
 *   - SC 3.3.2 Placeholder-only / missing visible label check (closes axe-core 4.14.1 gap)
 *   - Dual-transport reporting (BroadcastChannel + window.opener/parent postMessage)
 */
(function () {
	'use strict';

	var INTERACTIVE_SELECTOR = [
		'a[href]',
		'button',
		'input:not([type="hidden"])',
		'select',
		'textarea',
		'[role="button"]',
		'[role="link"]',
		'[role="checkbox"]',
		'[role="radio"]',
		'[tabindex]:not([tabindex="-1"])'
	].join(', ');

	function clamp(v, min, max) {
		return Math.max(min, Math.min(max, v));
	}

	function parseRgba(str) {
		if (!str || typeof str !== 'string') {
			return null;
		}
		var m = str.match(/rgba?\(\s*(\d+(?:\.\d+)?)\s*[,\s]\s*(\d+(?:\.\d+)?)\s*[,\s]\s*(\d+(?:\.\d+)?)(?:\s*[,/]\s*(\d+(?:\.\d+)?))?\s*\)/i);
		if (m) {
			return {
				r: clamp(parseFloat(m[1]), 0, 255),
				g: clamp(parseFloat(m[2]), 0, 255),
				b: clamp(parseFloat(m[3]), 0, 255),
				a: m[4] === undefined ? 1 : clamp(parseFloat(m[4]), 0, 1)
			};
		}
		var hex = str.trim().match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/i);
		if (hex) {
			var h = hex[1];
			if (h.length === 3) h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2];
			return {
				r: parseInt(h.slice(0, 2), 16),
				g: parseInt(h.slice(2, 4), 16),
				b: parseInt(h.slice(4, 6), 16),
				a: 1
			};
		}
		if (str.toLowerCase() === 'transparent') {
			return { r: 0, g: 0, b: 0, a: 0 };
		}
		return null;
	}

	function extractGradientStops(bgImage) {
		if (!bgImage || !/linear-gradient/i.test(bgImage)) {
			return [];
		}
		var matches = bgImage.match(/rgba?\([^)]+\)|#[0-9a-f]{3,6}/gi) || [];
		return matches.map(parseRgba).filter(Boolean);
	}

	function blendRgba(top, bottom) {
		var a = top.a + bottom.a * (1 - top.a);
		if (a <= 0) {
			return { r: 255, g: 255, b: 255, a: 1 };
		}
		return {
			r: (top.r * top.a + bottom.r * bottom.a * (1 - top.a)) / a,
			g: (top.g * top.a + bottom.g * bottom.a * (1 - top.a)) / a,
			b: (top.b * top.a + bottom.b * bottom.a * (1 - top.a)) / a,
			a: a
		};
	}

	function resolveBackgroundCandidates(el) {
		var layers = [];
		var baseCandidates = [{ r: 255, g: 255, b: 255, a: 1 }];
		var cur = el;
		var sawGradient = false;

		while (cur && cur.nodeType === 1) {
			var cs = window.getComputedStyle(cur);
			var bg = parseRgba(cs.backgroundColor);
			var stops = extractGradientStops(cs.backgroundImage);

			if (bg && bg.a > 0) {
				if (bg.a < 0.99) {
					layers.push(bg);
				} else {
					baseCandidates = [bg];
					break;
				}
			}
			if (stops.length > 0) {
				baseCandidates = stops;
				sawGradient = true;
				break;
			}
			cur = cur.parentElement;
		}

		var resolvedList = baseCandidates.map(function (base) {
			var res = base;
			for (var i = layers.length - 1; i >= 0; i--) {
				res = blendRgba(layers[i], res);
			}
			return res;
		});

		return { backgrounds: resolvedList, sawGradient: sawGradient };
	}

	function toLinear(channel) {
		var c = channel / 255;
		return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
	}

	function relativeLuminance(rgb) {
		return 0.2126 * toLinear(rgb.r) + 0.7152 * toLinear(rgb.g) + 0.0722 * toLinear(rgb.b);
	}

	function contrastRatio(c1, c2) {
		var l1 = relativeLuminance(c1);
		var l2 = relativeLuminance(c2);
		var hi = Math.max(l1, l2);
		var lo = Math.min(l1, l2);
		return (hi + 0.05) / (lo + 0.05);
	}

	function rgbToHex(rgb) {
		function h(n) {
			var s = clamp(Math.round(n), 0, 255).toString(16);
			return s.length === 1 ? '0' + s : s;
		}
		return '#' + h(rgb.r) + h(rgb.g) + h(rgb.b);
	}

	function rgbToHsl(rgb) {
		var r = rgb.r / 255;
		var g = rgb.g / 255;
		var b = rgb.b / 255;
		var max = Math.max(r, g, b);
		var min = Math.min(r, g, b);
		var h = 0;
		var s = 0;
		var l = (max + min) / 2;
		if (max !== min) {
			var d = max - min;
			s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
			if (max === r) {
				h = (g - b) / d + (g < b ? 6 : 0);
			} else if (max === g) {
				h = (b - r) / d + 2;
			} else {
				h = (r - g) / d + 4;
			}
			h /= 6;
		}
		return { h: h, s: s, l: l };
	}

	function hslToRgb(hsl) {
		var h = hsl.h;
		var s = hsl.s;
		var l = hsl.l;
		if (s === 0) {
			var v = l * 255;
			return { r: v, g: v, b: v, a: 1 };
		}
		function hue2rgb(p, q, t) {
			if (t < 0) t += 1;
			if (t > 1) t -= 1;
			if (t < 1 / 6) return p + (q - p) * 6 * t;
			if (t < 1 / 2) return q;
			if (t < 2 / 3) return p + (q - p) * (2 / 3 - t) * 6;
			return p;
		}
		var q = l < 0.5 ? l * (1 + s) : l + s - l * s;
		var p = 2 * l - q;
		return {
			r: hue2rgb(p, q, h + 1 / 3) * 255,
			g: hue2rgb(p, q, h) * 255,
			b: hue2rgb(p, q, h - 1 / 3) * 255,
			a: 1
		};
	}

	function suggestNearestPassingColor(fg, bg, requiredRatio) {
		var hsl = rgbToHsl(fg);
		var dLo = 0;
		var dHi = hsl.l;
		var darkerCandidate = null;
		for (var i = 0; i < 16; i++) {
			var mid = (dLo + dHi) / 2;
			var c = hslToRgb({ h: hsl.h, s: hsl.s, l: mid });
			var r = contrastRatio(c, bg);
			if (r >= requiredRatio) {
				darkerCandidate = { rgb: c, ratio: r, dist: Math.abs(mid - hsl.l) };
				dLo = mid;
			} else {
				dHi = mid;
			}
		}

		var lLo = hsl.l;
		var lHi = 1;
		var lighterCandidate = null;
		for (var j = 0; j < 16; j++) {
			var lMid = (lLo + lHi) / 2;
			var lc = hslToRgb({ h: hsl.h, s: hsl.s, l: lMid });
			var lr = contrastRatio(lc, bg);
			if (lr >= requiredRatio) {
				lighterCandidate = { rgb: lc, ratio: lr, dist: Math.abs(lMid - hsl.l) };
				lHi = lMid;
			} else {
				lLo = lMid;
			}
		}

		var best = null;
		if (darkerCandidate && lighterCandidate) {
			best = darkerCandidate.dist <= lighterCandidate.dist ? darkerCandidate : lighterCandidate;
		} else {
			best = darkerCandidate || lighterCandidate;
		}

		if (!best) {
			var fb = contrastRatio({ r: 0, g: 0, b: 0, a: 1 }, bg);
			var fw = contrastRatio({ r: 255, g: 255, b: 255, a: 1 }, bg);
			return fb >= fw
				? { hex: '#000000', ratio: Number(fb.toFixed(2)) }
				: { hex: '#ffffff', ratio: Number(fw.toFixed(2)) };
		}
		return { hex: rgbToHex(best.rgb), ratio: Number(best.ratio.toFixed(2)) };
	}

	function buildSelector(el) {
		if (!el || el.nodeType !== 1) return '';
		if (el.id) return '#' + el.id;
		var parts = [];
		var cur = el;
		var depth = 0;
		while (cur && cur.nodeType === 1 && depth < 5) {
			var part = cur.tagName.toLowerCase();
			if (cur.id) {
				part += '#' + cur.id;
				parts.unshift(part);
				break;
			}
			if (cur.className && typeof cur.className === 'string') {
				var cls = cur.className.trim().split(/\s+/).filter(Boolean).slice(0, 2);
				if (cls.length) {
					part += '.' + cls.join('.');
				}
			}
			var parent = cur.parentElement;
			if (parent) {
				var siblings = Array.prototype.filter.call(parent.children, function (c) {
					return c.tagName === cur.tagName;
				});
				if (siblings.length > 1) {
					part += ':nth-of-type(' + (siblings.indexOf(cur) + 1) + ')';
				}
			}
			parts.unshift(part);
			cur = parent;
			depth++;
		}
		return parts.join(' > ').slice(0, 480);
	}

	function collectAncestorsHint(el) {
		var tokens = [];
		var cur = el;
		var depth = 0;
		while (cur && cur.nodeType === 1 && cur !== document.body && cur !== document.documentElement && depth < 8) {
			var seg = cur.tagName.toLowerCase();
			if (cur.id) seg += '#' + cur.id;
			if (cur.className && typeof cur.className === 'string') {
				seg += '.' + cur.className.trim().split(/\s+/).filter(Boolean).slice(0, 4).join('.');
			}
			tokens.push(seg);
			cur = cur.parentElement;
			depth++;
		}
		return tokens.join(' ').slice(0, 500);
	}

	function findLandmark(el) {
		var cur = el;
		while (cur && cur.nodeType === 1) {
			var role = (cur.getAttribute('role') || '').toLowerCase();
			if (['banner', 'navigation', 'main', 'contentinfo', 'complementary'].indexOf(role) !== -1) {
				return role;
			}
			var tag = cur.tagName.toLowerCase();
			if (tag === 'header') return 'banner';
			if (tag === 'nav') return 'navigation';
			if (tag === 'main') return 'main';
			if (tag === 'footer') return 'contentinfo';
			if (tag === 'aside') return 'complementary';
			cur = cur.parentElement;
		}
		return '';
	}

	function getElementAssetHint(el) {
		if (!el || el.nodeType !== 1) return '';
		var attrs = ['src', 'href', 'data-src', 'poster', 'style'];
		var re = /\/wp-content\/(?:plugins|themes)\/[a-z0-9_-]+[^\s"')>]*/i;
		var cur = el;
		var depth = 0;
		while (cur && cur.nodeType === 1 && cur !== document.body && cur !== document.documentElement && depth < 5) {
			for (var i = 0; i < attrs.length; i++) {
				var val = cur.getAttribute(attrs[i]) || '';
				if (val) {
					var m = val.match(re);
					if (m) {
						return m[0].slice(0, 300);
					}
				}
			}
			cur = cur.parentElement;
			depth++;
		}
		return '';
	}

	function isVisible(el) {
		if (!el || el.nodeType !== 1) return false;
		if (el.disabled || el.getAttribute('aria-hidden') === 'true') return false;
		if (el.closest('#wpadminbar') || el.closest('#barrierlens-highlighter-root')) return false;
		var cs = window.getComputedStyle(el);
		if (cs.display === 'none' || cs.visibility === 'hidden' || parseFloat(cs.opacity) === 0) {
			return false;
		}
		var rect = el.getBoundingClientRect();
		return rect.width > 0 && rect.height > 0;
	}

	function isInlineTextLink(el) {
		if (el.tagName.toLowerCase() !== 'a') return false;
		if ((el.getAttribute('role') || '').toLowerCase() === 'button') return false;
		var cs = window.getComputedStyle(el);
		if (cs.display !== 'inline') return false;
		var parent = el.closest('p, li, td, th, dd, blockquote, figcaption');
		if (!parent) return false;
		var parentText = (parent.textContent || '').trim();
		var ownText = (el.textContent || '').trim();
		return ownText.length > 0 && parentText.length > ownText.length;
	}

	function circlesIntersectRect(cx, cy, radius, rect) {
		var closestX = Math.max(rect.left, Math.min(cx, rect.right));
		var closestY = Math.max(rect.top, Math.min(cy, rect.bottom));
		var dx = cx - closestX;
		var dy = cy - closestY;
		return (dx * dx + dy * dy) < (radius * radius);
	}

	function analyzeElementContrast(el) {
		var cs = window.getComputedStyle(el);
		var fg = parseRgba(cs.color);
		if (!fg) return null;
		var bgInfo = resolveBackgroundCandidates(el);
		var fontSize = parseFloat(cs.fontSize) || 16;
		var fontWeight = parseInt(cs.fontWeight, 10) || 400;
		var isLarge = fontSize >= 24 || (fontSize >= 18.66 && fontWeight >= 700);
		var required = isLarge ? 3.0 : 4.5;

		var worstRatio = Infinity;
		var worstBg = bgInfo.backgrounds[0];
		var worstFg = fg;
		for (var i = 0; i < bgInfo.backgrounds.length; i++) {
			var bg = bgInfo.backgrounds[i];
			var effFg = fg.a < 1 ? blendRgba(fg, bg) : fg;
			var r = contrastRatio(effFg, bg);
			if (r < worstRatio) {
				worstRatio = r;
				worstBg = bg;
				worstFg = effFg;
			}
		}

		var rounded = Number(worstRatio.toFixed(2));
		if (rounded >= required) {
			return {
				passing: true,
				ratio: rounded,
				requiredRatio: required,
				fgHex: rgbToHex(worstFg),
				bgHex: rgbToHex(worstBg),
				gradient: bgInfo.sawGradient
			};
		}

		var suggestion = suggestNearestPassingColor(worstFg, worstBg, required);
		return {
			passing: false,
			ratio: rounded,
			requiredRatio: required,
			fgHex: rgbToHex(worstFg),
			bgHex: rgbToHex(worstBg),
			suggestedFgHex: suggestion.hex,
			suggestedRatio: suggestion.ratio,
			gradient: bgInfo.sawGradient
		};
	}

	/**
	 * WCAG 2.2 SC 2.5.8 Target Size (Minimum) — 24x24 CSS px + spacing circle exception.
	 */
	function runTargetSizeCheck() {
		var findings = [];
		var els = Array.prototype.slice.call(document.querySelectorAll(INTERACTIVE_SELECTOR))
			.filter(function (el) { return isVisible(el) && !isInlineTextLink(el); });
		var rects = els.map(function (el) { return el.getBoundingClientRect(); });

		for (var i = 0; i < els.length; i++) {
			var el = els[i];
			var r = rects[i];
			if (r.width >= 24 && r.height >= 24) continue;

			var cx = r.left + r.width / 2;
			var cy = r.top + r.height / 2;
			var spacingBlocked = false;

			for (var j = 0; j < els.length; j++) {
				if (i === j) continue;
				var other = rects[j];
				if (circlesIntersectRect(cx, cy, 12, other)) {
					spacingBlocked = true;
					break;
				}
				if (other.width < 24 || other.height < 24) {
					var ox = other.left + other.width / 2;
					var oy = other.top + other.height / 2;
					var dist = Math.sqrt(Math.pow(cx - ox, 2) + Math.pow(cy - oy, 2));
					if (dist < 24) {
						spacingBlocked = true;
						break;
					}
				}
			}

			if (spacingBlocked || r.width < 16 || r.height < 16) {
				findings.push({
					rule_id: 'barrierlens-target-size-258',
					wcag_sc: '2.5.8 Target Size (Minimum) (AA)',
					impact: 'serious',
					selector: buildSelector(el),
					html_snippet: (el.outerHTML || '').slice(0, 300),
					message: 'Interactive target measures ' + Math.round(r.width) + 'x' + Math.round(r.height) + 'px (minimum 24x24px recommended).',
					ancestors: collectAncestorsHint(el),
					landmark: findLandmark(el),
					extra: {
						width: Math.round(r.width),
						height: Math.round(r.height),
						spacingOverlap: spacingBlocked
					}
				});
			}
		}
		return findings;
	}

	/**
	 * WCAG 2.2 SC 2.4.11 Focus Not Obscured (Minimum) with Chromium 147 hit-test fallback.
	 */
	function runFocusNotObscuredCheck() {
		var findings = [];
		var all = document.querySelectorAll('*');
		var overlays = [];

		for (var i = 0; i < Math.min(all.length, 600); i++) {
			var el = all[i];
			if (el.closest('#wpadminbar') || el.closest('#barrierlens-highlighter-root')) continue;
			var cs = window.getComputedStyle(el);
			if (cs.position !== 'fixed' && cs.position !== 'sticky') continue;
			if (cs.display === 'none' || cs.visibility === 'hidden' || parseFloat(cs.opacity) === 0) continue;
			if (cs.pointerEvents === 'none') continue;
			var rect = el.getBoundingClientRect();
			if (rect.width >= 40 && rect.height >= 20) {
				overlays.push(el);
			}
		}

		if (overlays.length === 0) return findings;

		var origX = window.scrollX;
		var origY = window.scrollY;
		var focusables = Array.prototype.slice.call(document.querySelectorAll(INTERACTIVE_SELECTOR))
			.filter(isVisible)
			.slice(0, 60);

		for (var f = 0; f < focusables.length; f++) {
			var target = focusables[f];
			try {
				target.scrollIntoView({ block: 'start', inline: 'nearest', behavior: 'instant' });
				target.focus({ preventScroll: true });
			} catch (err) {
				continue;
			}

			var tr = target.getBoundingClientRect();
			if (tr.width < 2 || tr.height < 2) continue;
			if (tr.bottom <= 0 || tr.top >= window.innerHeight || tr.right <= 0 || tr.left >= window.innerWidth) continue;

			var insetX = Math.min(3, tr.width / 4);
			var insetY = Math.min(3, tr.height / 4);
			var points = [
				[tr.left + tr.width / 2, tr.top + tr.height / 2],
				[tr.left + insetX, tr.top + insetY],
				[tr.right - insetX, tr.top + insetY],
				[tr.left + insetX, tr.bottom - insetY],
				[tr.right - insetX, tr.bottom - insetY]
			];

			var overlayBoxes = overlays
				.filter(function (ov) { return !ov.contains(target) && !target.contains(ov); })
				.map(function (ov) { return { ov: ov, rect: ov.getBoundingClientRect() }; });

			var coveredCount = 0;
			var validSamples = 0;
			var coveringOverlay = null;

			for (var p = 0; p < points.length; p++) {
				var px = points[p][0];
				var py = points[p][1];
				if (px < 0 || py < 0 || px >= window.innerWidth || py >= window.innerHeight) continue;
				validSamples++;

				var stack = document.elementsFromPoint(px, py);
				var hitTestUsable = stack.length > 1 || (stack.length === 1 && stack[0] !== document.documentElement);

				if (hitTestUsable) {
					for (var s = 0; s < stack.length; s++) {
						var topEl = stack[s];
						if (topEl === target || target.contains(topEl)) break;
						var matched = null;
						for (var o = 0; o < overlays.length; o++) {
							var ov = overlays[o];
							if (ov === topEl || (ov.contains(topEl) && !ov.contains(target))) {
								matched = ov;
								break;
							}
						}
						if (matched) {
							coveredCount++;
							coveringOverlay = matched;
							break;
						}
					}
				} else {
					// Fallback geometry check when Chromium reused/hidden iframe returns [HTML] only.
					for (var b = 0; b < overlayBoxes.length; b++) {
						var br = overlayBoxes[b].rect;
						if (px >= br.left && px <= br.right && py >= br.top && py <= br.bottom) {
							coveredCount++;
							coveringOverlay = overlayBoxes[b].ov;
							break;
						}
					}
				}
			}

			if (validSamples > 0 && coveredCount === validSamples) {
				findings.push({
					rule_id: 'barrierlens-focus-not-obscured-2411',
					wcag_sc: '2.4.11 Focus Not Obscured (Minimum) (AA)',
					impact: 'serious',
					selector: buildSelector(target),
					html_snippet: (target.outerHTML || '').slice(0, 300),
					message: 'Focused element is fully covered (' + coveredCount + '/' + validSamples + ' sampled points) by sticky/fixed overlay ' + buildSelector(coveringOverlay) + '.',
					ancestors: collectAncestorsHint(coveringOverlay || target),
					landmark: findLandmark(target),
					extra: {
						coveredPoints: coveredCount,
						sampledPoints: validSamples,
						overlay: buildSelector(coveringOverlay)
					}
				});
			}
		}

		try {
			if (document.activeElement && typeof document.activeElement.blur === 'function') {
				document.activeElement.blur();
			}
			window.scrollTo(origX, origY);
		} catch (e) {
			// Ignore scroll restore errors.
		}

		return findings;
	}

	/**
	 * WCAG 2.2 SC 3.3.2 custom check: flag inputs relying solely on placeholder
	 * (or lacking any visible label / aria-label / aria-labelledby).
	 * Closes the axe-core 4.14.1 AccName 1.2 placeholder fallback gap.
	 */
	function runMissingVisibleLabelCheck() {
		var findings = [];
		var selector = 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="reset"]):not([type="image"]), select, textarea';
		var fields = Array.prototype.slice.call(document.querySelectorAll(selector)).filter(isVisible);

		for (var i = 0; i < fields.length; i++) {
			var el = fields[i];
			var id = el.id || '';
			var hasForLabel = false;
			if (id) {
				var escId = (window.CSS && window.CSS.escape) ? window.CSS.escape(id) : id.replace(/"/g, '\\"');
				hasForLabel = Boolean(document.querySelector('label[for="' + escId + '"]'));
			}
			var hasWrappingLabel = Boolean(el.closest('label'));
			var hasAriaLabel = Boolean((el.getAttribute('aria-label') || '').trim());
			var hasAriaLabelledBy = Boolean((el.getAttribute('aria-labelledby') || '').trim());
			if (hasForLabel || hasWrappingLabel || hasAriaLabel || hasAriaLabelledBy) {
				continue;
			}

			var placeholder = (el.getAttribute('placeholder') || '').trim();
			var msg = placeholder
				? 'Form input relies on placeholder="' + placeholder.slice(0, 60) + '" instead of a visible <label>.'
				: 'Form control is missing an associated visible <label> or ARIA label.';

			findings.push({
				rule_id: 'barrierlens-placeholder-label-332',
				wcag_sc: '3.3.2 Labels or Instructions (A)',
				impact: 'serious',
				selector: buildSelector(el),
				html_snippet: (el.outerHTML || '').slice(0, 300),
				message: msg,
				ancestors: collectAncestorsHint(el),
				landmark: findLandmark(el),
				extra: {
					placeholder: placeholder || null
				}
			});
		}
		return findings;
	}

	function runContrastScan(existingSelectors) {
		var findings = [];
		var candidates = document.querySelectorAll('p, a, button, h1, h2, h3, h4, h5, h6, li, label, span');
		var maxCheck = Math.min(candidates.length, 200);

		for (var i = 0; i < maxCheck; i++) {
			var el = candidates[i];
			if (!isVisible(el)) continue;
			var hasDirectText = false;
			for (var c = 0; c < el.childNodes.length; c++) {
				if (el.childNodes[c].nodeType === 3 && el.childNodes[c].nodeValue.trim().length > 0) {
					hasDirectText = true;
					break;
				}
			}
			if (!hasDirectText) continue;

			var sel = buildSelector(el);
			if (existingSelectors[sel]) continue;

			var res = analyzeElementContrast(el);
			if (res && !res.passing) {
				existingSelectors[sel] = true;
				findings.push({
					rule_id: 'barrierlens-contrast-suggest',
					wcag_sc: '1.4.3 Contrast (Minimum) (AA)',
					impact: 'serious',
					selector: sel,
					html_snippet: (el.outerHTML || '').slice(0, 300),
					message: 'Contrast ' + res.ratio + ':1 on ' + res.bgHex + (res.gradient ? ' (gradient worst stop)' : '') + ' (needs ' + res.requiredRatio + ':1). Nearest passing text color: ' + res.suggestedFgHex + ' (' + res.suggestedRatio + ':1).',
					ancestors: collectAncestorsHint(el),
					landmark: findLandmark(el),
					extra: res
				});
			}
		}
		return findings;
	}

	function extractWcagScFromTags(tags) {
		if (!Array.isArray(tags)) return '';
		for (var i = 0; i < tags.length; i++) {
			var m = String(tags[i]).match(/^wcag(\d)(\d)(\d+)$/);
			if (m) {
				return m[1] + '.' + m[2] + '.' + m[3];
			}
		}
		return '';
	}

	function runAudit() {
		var axePromise = (window.axe && typeof window.axe.run === 'function')
			? window.axe.run(document, {
				runOnly: {
					type: 'tag',
					values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']
				},
				exclude: [['#wpadminbar'], ['#barrierlens-highlighter-root']]
			})
			: Promise.resolve({ violations: [], passes: [] });

		return axePromise.then(function (axeResults) {
			var issues = [];
			var contrastSeen = {};
			var violations = (axeResults && Array.isArray(axeResults.violations)) ? axeResults.violations : [];

			for (var i = 0; i < violations.length; i++) {
				var v = violations[i];
				var wcagSc = extractWcagScFromTags(v.tags);
				var nodes = Array.isArray(v.nodes) ? v.nodes : [];

				for (var n = 0; n < nodes.length; n++) {
					var node = nodes[n];
					var sel = Array.isArray(node.target) ? node.target.join(' ') : '';
					var el = null;
					try {
						if (sel) el = document.querySelector(sel);
					} catch (err) {
						el = null;
					}

					var extra = {};
					var message = v.help || v.description || v.id;

					if (v.id === 'color-contrast' && el) {
						contrastSeen[sel] = true;
						var cRes = analyzeElementContrast(el);
						if (cRes && !cRes.passing) {
							extra = cRes;
							message += ' Measured ' + cRes.ratio + ':1 (' + cRes.fgHex + ' on ' + cRes.bgHex + '). Try ' + cRes.suggestedFgHex + ' (' + cRes.suggestedRatio + ':1).';
						}
					}

					issues.push({
						rule_id: v.id,
						wcag_sc: wcagSc || 'WCAG 2.2',
						impact: node.impact || v.impact || 'moderate',
						selector: sel.slice(0, 480),
						html_snippet: (node.html || '').slice(0, 300),
						message: message,
						help_text: v.help || '',
						ancestors: el ? collectAncestorsHint(el) : '',
						landmark: el ? findLandmark(el) : '',
						asset_hint: el ? getElementAssetHint(el) : '',
						extra: extra
					});
				}
			}

			var targetIssues = runTargetSizeCheck();
			var stickyIssues = runFocusNotObscuredCheck();
			var labelIssues = runMissingVisibleLabelCheck();
			var contrastIssues = runContrastScan(contrastSeen);
			var readabilityIssues = runReadabilityCheck();

			issues = issues.concat(targetIssues, stickyIssues, labelIssues, contrastIssues, readabilityIssues);

			return {
				url: window.location.href.replace(/[?&](barrierlens_audit|_blnonce|_bltoken|_blchannel|barrierlens_highlight)=[^&]*/g, '').replace(/[?&]$/, ''),
				issues: issues,
				stats: {
					axeViolations: violations.length,
					targetSizeIssues: targetIssues.length,
					focusObscuredIssues: stickyIssues.length,
					placeholderLabelIssues: labelIssues.length,
					contrastSuggestions: contrastIssues.length,
					readabilityAdvisories: readabilityIssues.length,
					total: issues.length
				}
			};
		});
	}

	function countSyllablesSimple(word) {
		var w = String(word || '').toLowerCase().replace(/[^a-z]/g, '');
		if (!w) return 0;
		if (w.length <= 3) return 1;
		w = w.replace(/(?:[^laeiouy]es|ed|[^laeiouy]e)$/, '').replace(/^y/, '');
		var m = w.match(/[aeiouy]{1,2}/g);
		return m ? Math.max(1, m.length) : 1;
	}

	/**
	 * WCAG 3.1.5 Reading Level (AAA Advisory) — non-blocking minor finding only.
	 */
	function runReadabilityCheck() {
		var mainEl = document.querySelector('main, [role="main"], article, .entry-content') || document.body;
		if (!mainEl) return [];
		var clone = mainEl.cloneNode(true);
		clone.querySelectorAll('script, style, nav, header, footer, code, pre, #wpadminbar, #barrierlens-highlighter-root').forEach(function (n) { n.remove(); });
		var text = (clone.textContent || '').replace(/\s+/g, ' ').trim();
		var words = text.split(/\s+/).filter(function (w) { return /[A-Za-zÀ-ÿ]/.test(w); });
		if (words.length < 30) return [];
		var sentences = text.split(/[.!?]+/).map(function (s) { return s.trim(); }).filter(Boolean);
		var sCount = Math.max(1, sentences.length);
		var lang = String(document.documentElement.lang || 'en').slice(0, 2).toLowerCase();

		if (lang === 'en') {
			var syl = 0;
			words.forEach(function (w) { syl += countSyllablesSimple(w); });
			var fkGrade = Math.max(0, Number((0.39 * (words.length / sCount) + 11.8 * (syl / words.length) - 15.59).toFixed(1)));
			if (fkGrade <= 10.0) return [];
			return [{
				rule_id: 'barrierlens-readability-315',
				wcag_sc: '3.1.5 Reading Level (AAA Advisory)',
				impact: 'minor',
				selector: buildSelector(mainEl),
				html_snippet: '',
				message: 'Advisory: Flesch-Kincaid Grade Level is ' + fkGrade + ' (' + words.length + ' words across ' + sCount + ' sentences). Consider plainer wording or a short summary.',
				help_text: 'Shorten sentences and substitute simpler vocabulary where possible.',
				ancestors: '',
				landmark: 'main',
				extra: { metric: 'fk_grade', lang: 'en', score: fkGrade, words: words.length, sentences: sCount }
			}];
		}

		var longWords = words.filter(function (w) { return w.replace(/[^A-Za-zÀ-ÿ]/g, '').length > 6; }).length;
		var lix = Number(((words.length / sCount) + ((longWords * 100) / words.length)).toFixed(1));
		if (lix <= 50) return [];
		return [{
			rule_id: 'barrierlens-readability-315',
			wcag_sc: '3.1.5 Reading Level (AAA Advisory)',
			impact: 'minor',
			selector: buildSelector(mainEl),
			html_snippet: '',
			message: 'Advisory: LIX readability index (' + lang.toUpperCase() + ') is ' + lix + ' (' + words.length + ' words, ' + longWords + ' long words). Consider plainer wording or a summary.',
			help_text: 'Shorten sentences and reduce complex words where possible.',
			ancestors: '',
			landmark: 'main',
			extra: { metric: 'lix', lang: lang, score: lix, words: words.length, longWords: longWords }
		}];
	}

	function emitDualTransport(payload, channelName) {
		if (channelName && typeof BroadcastChannel !== 'undefined') {
			try {
				var bc = new BroadcastChannel(channelName);
				bc.postMessage(payload);
				bc.close();
			} catch (e) {
				// Ignore BroadcastChannel restriction errors and still emit postMessage.
			}
		}
		var target = window.opener || window.parent;
		if (target && target !== window) {
			try {
				target.postMessage(payload, window.location.origin);
			} catch (err) {
				// Ignore cross-origin postMessage errors.
			}
		}
	}

	window.BarrierLensAuditEngine = {
		runAudit: runAudit,
		suggestNearestPassingColor: suggestNearestPassingColor,
		analyzeElementContrast: analyzeElementContrast,
		runMissingVisibleLabelCheck: runMissingVisibleLabelCheck
	};

	// Auto-run and emit over BroadcastChannel + postMessage when loaded inside an authorized same-origin audit iframe/tab.
	var cfg = window.barrierlensAuditConfig || null;
	if (cfg && cfg.mode === 'frame') {
		var send = function () {
			runAudit().then(function (result) {
				emitDualTransport(
					{
						type: 'barrierlens_audit_result',
						token: cfg.token || '',
						postId: cfg.postId || 0,
						url: cfg.cleanUrl || result.url,
						issues: result.issues,
						stats: result.stats
					},
					cfg.channel || ''
				);
			}).catch(function (err) {
				emitDualTransport(
					{
						type: 'barrierlens_audit_error',
						token: cfg.token || '',
						message: err && err.message ? err.message : 'Audit failed'
					},
					cfg.channel || ''
				);
			});
		};

		if (document.readyState === 'complete') {
			setTimeout(send, 200);
		} else {
			window.addEventListener('load', function () {
				setTimeout(send, 200);
			});
		}
	}
})();

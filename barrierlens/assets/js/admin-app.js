/**
 * BarrierLens WP Admin Controller JS (Gate A hardened).
 * - Recreates/replaces hidden 1280x900 iframe node per page (fixes Chromium 147 elementsFromPoint staleness).
 * - 3-signal upstream framing block detection (load access error, header probe, timeout).
 * - Verified 1-tab window.open() fallback communicating via BroadcastChannel + postMessage.
 * - Chunked PDF/UA scans, Ignore Ledger, Studio+ vendor bug drafts, Statement page creation, License actions.
 */
(function () {
	'use strict';

	var cfg = window.barrierlensAdmin || {};
	var activeCrawl = {
		scanId: 0,
		paused: false,
		token: '',
		channelName: '',
		bc: null,
		mode: 'iframe',
		iframe: null,
		popup: null,
		tabsOpened: 0,
		timer: null,
		handledTokens: {},
		pendingFallbackUrl: ''
	};

	function postAjax(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg.nonce || '');
		Object.keys(data || {}).forEach(function (k) {
			if (data[k] !== undefined && data[k] !== null) {
				body.append(k, String(data[k]));
			}
		});
		return fetch(cfg.ajaxUrl || '/wp-admin/admin-ajax.php', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (r) {
			return r.json();
		});
	}

	function setStatus(id, msg, isError) {
		var el = document.getElementById(id);
		if (!el) return;
		el.textContent = msg;
		el.classList.remove('bl-status-ok', 'bl-status-err');
		el.classList.add(isError ? 'bl-status-err' : 'bl-status-ok');
	}

	function showProxyDiagnostic(show, detail) {
		var box = document.getElementById('bl-proxy-diagnostic');
		if (!box) return;
		box.hidden = !show;
		if (show && detail) {
			var detailEl = document.getElementById('bl-proxy-diagnostic-detail');
			if (detailEl) detailEl.textContent = detail;
		}
	}

	function appendQueryParam(rawUrl, key, value) {
		var u = new URL(rawUrl, window.location.origin);
		u.searchParams.set(key, String(value));
		return u.toString();
	}

	function headerBlocksSameOriginIframe(headers) {
		if (!headers) return false;
		var xfo = (headers.get('x-frame-options') || '').toLowerCase();
		if (xfo.indexOf('deny') !== -1) return true;
		var csp = (headers.get('content-security-policy') || '').toLowerCase();
		if (csp) {
			var m = csp.match(/frame-ancestors\s+([^;]+)/);
			if (m) {
				var val = m[1].trim();
				if (val.indexOf("'none'") !== -1) return true;
				if (val.indexOf("'self'") === -1 && val.indexOf(window.location.origin.toLowerCase()) === -1) {
					return true;
				}
			}
		}
		return false;
	}

	function ensureBroadcastChannel() {
		if (activeCrawl.bc) return activeCrawl.bc;
		if (!activeCrawl.channelName) {
			activeCrawl.channelName = 'bl_ch_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);
		}
		if (typeof BroadcastChannel !== 'undefined') {
			activeCrawl.bc = new BroadcastChannel(activeCrawl.channelName);
			activeCrawl.bc.onmessage = function (ev) {
				handleIncomingAuditMessage(ev.data, 'BroadcastChannel');
			};
		}
		return activeCrawl.bc;
	}

	function clearTimer() {
		if (activeCrawl.timer) {
			clearTimeout(activeCrawl.timer);
			activeCrawl.timer = null;
		}
	}

	function removeIframeOnly() {
		if (activeCrawl.iframe) {
			try { activeCrawl.iframe.src = 'about:blank'; } catch (e) {}
			if (activeCrawl.iframe.parentNode) {
				activeCrawl.iframe.parentNode.removeChild(activeCrawl.iframe);
			}
			activeCrawl.iframe = null;
		}
	}

	function cleanupAllHandles() {
		clearTimer();
		removeIframeOnly();
		if (activeCrawl.popup && !activeCrawl.popup.closed) {
			try { activeCrawl.popup.close(); } catch (e) {}
		}
		activeCrawl.popup = null;
		if (activeCrawl.bc) {
			try { activeCrawl.bc.close(); } catch (e) {}
			activeCrawl.bc = null;
		}
		activeCrawl.channelName = '';
	}

	function triggerTabFallback(auditUrl, token, reasonText) {
		clearTimer();
		removeIframeOnly();
		activeCrawl.mode = 'popup';
		ensureBroadcastChannel();
		var tabUrl = appendQueryParam(auditUrl, '_blchannel', activeCrawl.channelName);
		activeCrawl.pendingFallbackUrl = tabUrl;

		var diagText = 'Diagnostic [IFRAME_BLOCKED_UPSTREAM]: ' + reasonText +
			' Upstream proxy or server rules (Nginx add_header X-Frame-Options / Content-Security-Policy frame-ancestors, Apache Header always set, or Cloudflare Transform Rules) cannot be overridden by PHP send_headers hooks. Switched automatically to 1 reused same-origin scanner tab using BroadcastChannel + postMessage.';
		showProxyDiagnostic(true, diagText);
		setStatus('bl-scan-status', 'Iframe framing blocked upstream — running in same-origin fallback scanner tab...', false);

		if (!activeCrawl.popup || activeCrawl.popup.closed) {
			var opened = window.open(tabUrl, 'barrierlens_audit_tab');
			if (!opened) {
				setStatus('bl-scan-status', 'Browser blocked the fallback scanner tab. Click "Open Fallback Scanner Tab" below or allow popups.', true);
				var manualBtn = document.getElementById('bl-open-fallback-tab-btn');
				if (manualBtn) manualBtn.hidden = false;
				return;
			}
			activeCrawl.popup = opened;
			activeCrawl.tabsOpened += 1;
		} else {
			activeCrawl.popup.location.href = tabUrl;
		}

		activeCrawl.timer = setTimeout(function () {
			if (!activeCrawl.handledTokens[token]) {
				setStatus('bl-scan-status', 'Fallback scanner tab timed out. Verify you are logged in and the page loads normally.', true);
			}
		}, 18000);
	}

	function launchAuditPage(auditUrl, token) {
		clearTimer();
		removeIframeOnly(); // Always recreate/replace the hidden iframe per page (Chromium 147 elementsFromPoint fix).
		activeCrawl.token = token;
		ensureBroadcastChannel();
		var fullUrl = appendQueryParam(auditUrl, '_blchannel', activeCrawl.channelName);

		if (activeCrawl.mode === 'popup') {
			triggerTabFallback(auditUrl, token, 'Reusing fallback tab for crawl queue.');
			return;
		}

		var iframe = document.createElement('iframe');
		iframe.setAttribute('aria-hidden', 'true');
		iframe.setAttribute('title', 'BarrierLens same-origin scanner');
		iframe.style.cssText = 'position:fixed;top:0;left:0;width:1280px;height:900px;opacity:0.001;pointer-events:none;z-index:-1;border:0;background:#fff;';
		document.body.appendChild(iframe);
		activeCrawl.iframe = iframe;

		// Signal 1: iframe load check for SecurityError / chrome-error / null contentDocument.
		iframe.addEventListener('load', function () {
			if (activeCrawl.token !== token || activeCrawl.handledTokens[token]) return;
			var accessErr = null;
			var doc = null;
			var href = '';
			try {
				doc = iframe.contentDocument;
				href = iframe.contentWindow ? iframe.contentWindow.location.href : '';
			} catch (err) {
				accessErr = String(err && err.message ? err.message : err);
			}
			if (accessErr || !doc || href.indexOf('chrome-error://') === 0 || href === 'about:blank') {
				triggerTabFallback(auditUrl, token, 'Iframe blocked (' + (accessErr || href || 'null document') + ').');
			}
		}, { once: true });

		// Signal 2: Same-origin fetch() header probe (also detects redirects that strip audit query params).
		fetch(fullUrl, { method: 'GET', credentials: 'same-origin', cache: 'no-store' })
			.then(function (resp) {
				if (activeCrawl.token !== token || activeCrawl.handledTokens[token] || activeCrawl.mode === 'popup') return;
				if (headerBlocksSameOriginIframe(resp.headers)) {
					triggerTabFallback(auditUrl, token, 'Header probe detected X-Frame-Options: DENY or CSP frame-ancestors restriction.');
					return;
				}
				if (resp.redirected && resp.url.indexOf('barrierlens_audit=1') === -1) {
					handleIncomingAuditMessage(
						{ type: 'barrierlens_audit_result', token: token, url: auditUrl.split('?')[0], postId: 0, issues: [] },
						'redirect-skip'
					);
				}
			})
			.catch(function () {
				// Ignore transient probe failures; Signal 1 and Signal 3 still apply.
			});

		iframe.src = fullUrl;

		// Signal 3: Timeout guard.
		activeCrawl.timer = setTimeout(function () {
			if (activeCrawl.token === token && !activeCrawl.handledTokens[token] && activeCrawl.mode !== 'popup') {
				triggerTabFallback(auditUrl, token, 'Iframe audit timed out.');
			}
		}, 6000);
	}

	function renderIssuesTable(issues) {
		var tbody = document.getElementById('bl-issues-tbody');
		if (!tbody) return;
		tbody.innerHTML = '';

		var loadedCount = document.getElementById('bl-loaded-count');
		if (loadedCount) loadedCount.textContent = String((issues || []).length);
		// Count only active records in the loaded list, independent of table filters.
		document.querySelectorAll('.barrierlens-wrap [data-bl-source]').forEach(function (counter) {
			var count = (issues || []).filter(function (row) {
				return !Number(row.is_ignored) && row.bucket === counter.dataset.blSource;
			}).length;
			counter.textContent = String(count);
		});

		var bucketFilter = (document.getElementById('bl-filter-bucket') || {}).value || '';
		var impactFilter = (document.getElementById('bl-filter-impact') || {}).value || '';

		var filtered = (issues || []).filter(function (row) {
			if (bucketFilter && row.bucket !== bucketFilter) return false;
			if (impactFilter && row.impact !== impactFilter) return false;
			return true;
		});

		if (filtered.length === 0) {
			var emptyTr = document.createElement('tr');
			var emptyTd = document.createElement('td');
			emptyTd.colSpan = 6;
			emptyTd.textContent = 'No findings match the current filter.';
			emptyTr.appendChild(emptyTd);
			tbody.appendChild(emptyTr);
			return;
		}

		filtered.forEach(function (row) {
			var tr = document.createElement('tr');
			tr.setAttribute('data-bucket', row.bucket || '');
			tr.setAttribute('data-impact', row.impact || '');

			var tdImp = document.createElement('td');
			var badge = document.createElement('span');
			badge.className = 'bl-badge bl-badge-' + (row.impact || 'moderate');
			badge.textContent = (row.impact || 'moderate').toUpperCase();
			tdImp.appendChild(badge);
			if (Number(row.is_ignored)) {
				var ign = document.createElement('span');
				ign.className = 'bl-badge bl-badge-ignored';
				ign.textContent = 'IGNORED';
				tdImp.appendChild(document.createTextNode(' '));
				tdImp.appendChild(ign);
			}

			var tdRule = document.createElement('td');
			var strong = document.createElement('strong');
			strong.textContent = row.wcag_sc || row.rule_id;
			tdRule.appendChild(strong);
			tdRule.appendChild(document.createElement('br'));
			var codeRule = document.createElement('code');
			codeRule.textContent = row.rule_id || '';
			tdRule.appendChild(codeRule);

			var tdSrc = document.createElement('td');
			tdSrc.textContent = (row.bucket || 'content') + ' — ' + (row.source_name || '');

			var tdTarget = document.createElement('td');
			var urlDiv = document.createElement('div');
			urlDiv.className = 'bl-cell-url';
			urlDiv.textContent = row.page_url || '';
			var selCode = document.createElement('code');
			selCode.textContent = row.selector || '';
			tdTarget.appendChild(urlDiv);
			tdTarget.appendChild(selCode);

			var tdMsg = document.createElement('td');
			tdMsg.textContent = row.message || '';
			if (row.help_text) {
				var fix = document.createElement('div');
				fix.className = 'bl-cell-fix';
				fix.textContent = 'Fix: ' + row.help_text;
				tdMsg.appendChild(fix);
			}

			var tdAct = document.createElement('td');
			if (cfg.canIgnore && !Number(row.is_ignored)) {
				var ignBtn = document.createElement('button');
				ignBtn.type = 'button';
				ignBtn.className = 'button button-small bl-ignore-btn';
				ignBtn.textContent = 'Ignore';
				ignBtn.setAttribute('data-fingerprint', row.fingerprint || '');
				ignBtn.setAttribute('data-rule', row.rule_id || '');
				ignBtn.setAttribute('data-url', row.page_url || '');
				ignBtn.setAttribute('data-selector', row.selector || '');
				ignBtn.setAttribute('data-scan-id', row.scan_id || '');
				tdAct.appendChild(ignBtn);
				tdAct.appendChild(document.createTextNode(' '));
			}
			if (cfg.canVendorDraft) {
				var bugBtn = document.createElement('button');
				bugBtn.type = 'button';
				bugBtn.className = 'button button-small bl-bug-draft-btn';
				bugBtn.textContent = 'Bug Draft';
				bugBtn.setAttribute('data-issue-id', row.id || '');
				tdAct.appendChild(bugBtn);
			}

			tr.appendChild(tdImp);
			tr.appendChild(tdRule);
			tr.appendChild(tdSrc);
			tr.appendChild(tdTarget);
			tr.appendChild(tdMsg);
			tr.appendChild(tdAct);
			tbody.appendChild(tr);
		});
	}

	function updateScanKpis(scan) {
		if (!scan) return;
		var map = {
			'bl-kpi-critical': scan.issues_critical,
			'bl-kpi-serious': scan.issues_serious,
			'bl-kpi-moderate': Number(scan.issues_moderate || 0) + Number(scan.issues_minor || 0),
			'bl-kpi-score': (scan.score !== undefined ? scan.score : 100) + '/100',
			'bl-kpi-pages': (scan.pages_scanned || 0) + '/' + (scan.pages_total || 0)
		};
		Object.keys(map).forEach(function (id) {
			var el = document.getElementById(id);
			if (el) el.textContent = String(map[id]);
		});
		var bar = document.getElementById('bl-crawl-progress');
		if (bar) {
			var pct = scan.pages_total > 0 ? Math.min(100, Math.round((scan.pages_scanned / scan.pages_total) * 100)) : 0;
			bar.style.width = pct + '%';
			bar.setAttribute('aria-valuenow', String(pct));
		}
	}

	function handleIncomingAuditMessage(msg, transport) {
		if (!msg || (msg.type !== 'barrierlens_audit_result' && msg.type !== 'barrierlens_audit_error')) return;
		if (!activeCrawl.token || msg.token !== activeCrawl.token) return;
		if (activeCrawl.handledTokens[msg.token]) return;
		activeCrawl.handledTokens[msg.token] = true;

		clearTimer();
		removeIframeOnly();

		if (msg.type === 'barrierlens_audit_error') {
			cleanupAllHandles();
			setStatus('bl-scan-status', 'Audit error: ' + (msg.message || 'Unknown error'), true);
			return;
		}

		postAjax('barrierlens_save_page_results', {
			scan_id: activeCrawl.scanId,
			page_url: msg.url || '',
			post_id: msg.postId || 0,
			issues_json: JSON.stringify(msg.issues || [])
		}).then(function (res) {
			if (!res || !res.success) {
				cleanupAllHandles();
				setStatus('bl-scan-status', (res && res.data && res.data.message) ? res.data.message : 'Failed to save audit results.', true);
				return;
			}
			var d = res.data;
			updateScanKpis(d.scan);
			window.barrierlensCurrentIssues = d.issues || [];
			renderIssuesTable(window.barrierlensCurrentIssues);

			if (!d.done && !activeCrawl.paused && d.next && d.next.signed) {
				setStatus('bl-scan-status', 'Audited ' + d.scan.pages_scanned + '/' + d.scan.pages_total + ' pages via ' + activeCrawl.mode + ' (' + transport + '). Next: ' + d.next.url, false);
				launchAuditPage(d.next.signed, d.next.token);
			} else if (d.done) {
				var modeLabel = activeCrawl.mode === 'popup' ? ('tab fallback (' + activeCrawl.tabsOpened + ' tab reused)') : 'iframe';
				cleanupAllHandles();
				setStatus('bl-scan-status', 'Scan complete via ' + modeLabel + '. Audited ' + d.scan.pages_scanned + (Number(d.scan.pages_scanned) === 1 ? ' page.' : ' pages.'), false);
			}
		});
	}

	window.addEventListener('message', function (ev) {
		if (ev.origin !== window.location.origin) return;
		handleIncomingAuditMessage(ev.data, 'postMessage');
	});

	document.addEventListener('DOMContentLoaded', function () {
		if (Array.isArray(cfg.initialIssues)) {
			window.barrierlensCurrentIssues = cfg.initialIssues;
		}

		// Manual popup launcher button if browser blocked automatic window.open().
		var manualTabBtn = document.getElementById('bl-open-fallback-tab-btn');
		if (manualTabBtn) {
			manualTabBtn.addEventListener('click', function () {
				if (!activeCrawl.pendingFallbackUrl) return;
				var win = window.open(activeCrawl.pendingFallbackUrl, 'barrierlens_audit_tab');
				if (win) {
					activeCrawl.popup = win;
					activeCrawl.tabsOpened += 1;
					manualTabBtn.hidden = true;
				}
			});
		}

		// Single-page audit button.
		var singleBtn = document.getElementById('bl-single-scan-btn');
		if (singleBtn) {
			singleBtn.addEventListener('click', function () {
				var input = document.getElementById('bl-single-url');
				var url = input ? input.value.trim() : '';
				cleanupAllHandles();
				activeCrawl.paused = false;
				activeCrawl.mode = 'iframe';
				activeCrawl.tabsOpened = 0;
				activeCrawl.handledTokens = {};
				showProxyDiagnostic(false);
				setStatus('bl-scan-status', 'Starting local browser audit...', false);

				postAjax('barrierlens_start_single_scan', { url: url }).then(function (res) {
					if (!res || !res.success) {
						setStatus('bl-scan-status', (res && res.data && res.data.message) || 'Could not start audit.', true);
						return;
					}
					activeCrawl.scanId = res.data.scan_id;
					launchAuditPage(res.data.audit_url, res.data.token);
				});
			});
		}

		// Whole-site crawl buttons (Solo+).
		var startCrawlBtn = document.getElementById('bl-start-crawl-btn');
		if (startCrawlBtn) {
			startCrawlBtn.addEventListener('click', function () {
				cleanupAllHandles();
				activeCrawl.paused = false;
				activeCrawl.mode = 'iframe';
				activeCrawl.tabsOpened = 0;
				activeCrawl.handledTokens = {};
				showProxyDiagnostic(false);
				setStatus('bl-scan-status', 'Building same-origin crawl queue...', false);
				postAjax('barrierlens_start_crawl', {}).then(function (res) {
					if (!res || !res.success) {
						setStatus('bl-scan-status', (res && res.data && res.data.message) || 'Could not start crawl.', true);
						return;
					}
					activeCrawl.scanId = res.data.scan_id;
					setStatus('bl-scan-status', 'Crawling 0/' + res.data.pages_total + ' pages...', false);
					launchAuditPage(res.data.audit_url, res.data.token);
				});
			});
		}

		var resumeBtn = document.getElementById('bl-resume-crawl-btn');
		if (resumeBtn) {
			resumeBtn.addEventListener('click', function () {
				activeCrawl.paused = false;
				var sid = resumeBtn.getAttribute('data-scan-id') || activeCrawl.scanId || 0;
				postAjax('barrierlens_resume_crawl', { scan_id: sid }).then(function (res) {
					if (!res || !res.success) {
						setStatus('bl-scan-status', (res && res.data && res.data.message) || 'Could not resume crawl.', true);
						return;
					}
					if (res.data.done) {
						setStatus('bl-scan-status', 'Crawl already completed.', false);
						return;
					}
					activeCrawl.scanId = res.data.scan_id;
					launchAuditPage(res.data.audit_url, res.data.token);
				});
			});
		}

		var pauseBtn = document.getElementById('bl-pause-crawl-btn');
		if (pauseBtn) {
			pauseBtn.addEventListener('click', function () {
				activeCrawl.paused = true;
				cleanupAllHandles();
				postAjax('barrierlens_pause_crawl', { scan_id: activeCrawl.scanId }).then(function () {
					setStatus('bl-scan-status', 'Crawl paused. Click Resume Crawl to continue.', false);
				});
			});
		}

		// Filters.
		['bl-filter-bucket', 'bl-filter-impact'].forEach(function (fid) {
			var sel = document.getElementById(fid);
			if (sel) {
				sel.addEventListener('change', function () {
					renderIssuesTable(window.barrierlensCurrentIssues || []);
				});
			}
		});

		// Delegated Ignore / Bug Draft / Remove Ignore handlers.
		document.body.addEventListener('click', function (ev) {
			var target = ev.target;
			if (!target) return;

			if (target.classList.contains('bl-ignore-btn')) {
				var reason = window.prompt('Enter justification for ignoring this finding (recorded in Ignore Ledger):');
				if (!reason || !reason.trim()) return;
				postAjax('barrierlens_add_ignore', {
					fingerprint: target.getAttribute('data-fingerprint'),
					rule_id: target.getAttribute('data-rule'),
					page_url: target.getAttribute('data-url'),
					selector: target.getAttribute('data-selector'),
					scan_id: target.getAttribute('data-scan-id'),
					reason: reason.trim()
				}).then(function (res) {
					if (res && res.success) {
						window.location.reload();
					} else {
						setStatus('bl-scan-status', (res && res.data && res.data.message) || 'Could not ignore finding.', true);
					}
				});
			}

			if (target.classList.contains('bl-remove-ignore-btn')) {
				postAjax('barrierlens_remove_ignore', { ignore_id: target.getAttribute('data-ignore-id') }).then(function (res) {
					if (res && res.success) window.location.reload();
				});
			}

			if (target.classList.contains('bl-bug-draft-btn')) {
				draftTrigger = target;
				var issueId = target.getAttribute('data-issue-id');
				postAjax('barrierlens_vendor_bug_draft', { issue_id: issueId }).then(function (res) {
					if (!res || !res.success) {
						setStatus('bl-scan-status', (res && res.data && res.data.message) || 'Could not generate bug draft.', true);
						return;
					}
					var modal = document.getElementById('bl-draft-modal');
					var area = document.getElementById('bl-draft-textarea');
					if (modal && area) {
						area.value = res.data.draft || '';
						modal.hidden = false;
						area.focus();
					}
				});
			}
		});

		var draftTrigger;
		var draftDialog = document.getElementById('bl-draft-modal');
		var copyDraftBtn = document.getElementById('bl-copy-draft-btn');
		var closeModalBtn = document.getElementById('bl-close-draft-btn');
		var draftText = document.getElementById('bl-draft-textarea');
		if (draftDialog && copyDraftBtn && closeModalBtn && draftText) {
			var copyTimer;
			copyDraftBtn.addEventListener('click', async function () {
				draftText.select();
				clearTimeout(copyTimer);
				try {
					await navigator.clipboard.writeText(draftText.value);
					copyDraftBtn.textContent = 'Copied';
				} catch (error) {
					copyDraftBtn.textContent = 'Text selected. Copy manually.';
				}
				copyTimer = setTimeout(function () { copyDraftBtn.textContent = 'Copy Markdown'; }, 2000);
			});
			closeModalBtn.addEventListener('click', function () {
				draftDialog.hidden = true;
				if (draftTrigger) draftTrigger.focus();
			});
			draftDialog.addEventListener('keydown', function (event) {
				if (event.key === 'Escape') closeModalBtn.click();
				if (event.key !== 'Tab') return;
				if (event.shiftKey && event.target === draftText) {
					event.preventDefault();
					closeModalBtn.focus();
				} else if (!event.shiftKey && event.target === closeModalBtn) {
					event.preventDefault();
					draftText.focus();
				}
			});
		}

		// Chunked PDF/UA Media Library inspection.
		var pdfBtn = document.getElementById('bl-pdf-scan-btn');
		if (pdfBtn) {
			pdfBtn.addEventListener('click', function () {
				pdfBtn.disabled = true;
				var runBatch = function (offset) {
					setStatus('bl-pdf-status', 'Inspecting Media Library PDFs (offset ' + offset + ')...', false);
					postAjax('barrierlens_scan_pdf_batch', { offset: offset, limit: 5 }).then(function (res) {
						if (!res || !res.success) {
							pdfBtn.disabled = false;
							setStatus('bl-pdf-status', (res && res.data && res.data.message) || 'PDF scan failed.', true);
							return;
						}
						var d = res.data;
						if (!d.done && d.scanned_now > 0) {
							runBatch(d.next_offset);
						} else {
							pdfBtn.disabled = false;
							var msg = 'Inspected ' + d.next_offset + ' of ' + d.total_pdfs + ' PDF(s).';
							if (d.capped_free) {
								msg += ' Free tier checks the first 10 PDFs — upgrade to Solo for unlimited inspection.';
							}
							setStatus('bl-pdf-status', msg, false);
							setTimeout(function () { window.location.reload(); }, 900);
						}
					});
				};
				runBatch(0);
			});
		}

		// Create Accessibility Statement page.
		var stmtBtn = document.getElementById('bl-create-stmt-page-btn');
		if (stmtBtn) {
			stmtBtn.addEventListener('click', function () {
				var stSel = document.getElementById('bl-stmt-page-status');
				postAjax('barrierlens_create_statement_page', { post_status: stSel ? stSel.value : 'draft' }).then(function (res) {
					if (!res || !res.success) {
						setStatus('bl-stmt-status', (res && res.data && res.data.message) || 'Could not create page.', true);
						return;
					}
					setStatus('bl-stmt-status', 'Statement page created (ID #' + res.data.post_id + '). Reloading...', false);
					setTimeout(function () { window.location.reload(); }, 800);
				});
			});
		}

		// Manual Static Check trigger (Solo+).
		var staticBtn = document.getElementById('bl-run-static-btn');
		if (staticBtn) {
			staticBtn.addEventListener('click', function () {
				staticBtn.disabled = true;
				setStatus('bl-digest-status', 'Running static HTML regression check...', false);
				postAjax('barrierlens_run_static_check', { send_mail: '1' }).then(function (res) {
					staticBtn.disabled = false;
					if (!res || !res.success) {
						setStatus('bl-digest-status', (res && res.data && res.data.message) || 'Static check failed.', true);
						return;
					}
					var d = res.data;
					setStatus('bl-digest-status', 'Checked ' + d.pages + ' page(s), ' + d.issues + ' static finding(s) (delta: ' + d.delta.net_delta + '). Email sent: ' + (d.mail_sent ? 'Yes' : 'No') + '.', false);
				});
			});
		}

		// Feedback status dropdown.
		document.querySelectorAll('.bl-feedback-status-select').forEach(function (sel) {
			sel.addEventListener('change', function () {
				postAjax('barrierlens_update_feedback_status', {
					feedback_id: sel.getAttribute('data-id'),
					status: sel.value
				});
			});
		});

		// License actions.
		var actBtn = document.getElementById('bl-license-activate-btn');
		if (actBtn) {
			actBtn.addEventListener('click', function () {
				var input = document.getElementById('bl-license-key-input');
				setStatus('bl-license-status', 'Validating license...', false);
				postAjax('barrierlens_activate_license', { license_key: input ? input.value.trim() : '' }).then(function (res) {
					if (!res || !res.success) {
						setStatus('bl-license-status', (res && res.data && res.data.message) || 'Activation failed.', true);
						return;
					}
					setStatus('bl-license-status', res.data.message || 'License activated.', false);
					setTimeout(function () { window.location.reload(); }, 800);
				});
			});
		}

		var revalBtn = document.getElementById('bl-license-revalidate-btn');
		if (revalBtn) {
			revalBtn.addEventListener('click', function () {
				postAjax('barrierlens_revalidate_license', {}).then(function (res) {
					setStatus('bl-license-status', res && res.success ? 'Revalidated. Active tier: ' + res.data.state.tier : 'Revalidation failed.', !(res && res.success));
					if (res && res.success) setTimeout(function () { window.location.reload(); }, 700);
				});
			});
		}

		var deactBtn = document.getElementById('bl-license-deactivate-btn');
		if (deactBtn) {
			deactBtn.addEventListener('click', function () {
				postAjax('barrierlens_deactivate_license', {}).then(function () {
					window.location.reload();
				});
			});
		}

		// Read-Only Active Theme PHP/CSS Source Scanner (Solo+).
		var themeScanBtn = document.getElementById('bl-scan-theme-btn');
		if (themeScanBtn) {
			themeScanBtn.addEventListener('click', function () {
				themeScanBtn.disabled = true;
				setStatus('bl-theme-scan-status', 'Scanning active theme PHP/CSS templates (read-only)...', false);
				postAjax('barrierlens_scan_theme_source', {}).then(function (res) {
					themeScanBtn.disabled = false;
					if (!res || !res.success) {
						setStatus('bl-theme-scan-status', (res && res.data && res.data.message) || 'Theme source scan failed.', true);
						return;
					}
					var d = res.data;
					var count = Array.isArray(d.findings) ? d.findings.length : 0;
					setStatus(
						'bl-theme-scan-status',
						'Theme scan complete (' + (d.theme_name || 'Active Theme') + '): scanned ' + (d.files_scanned || 0) + ' file(s), found ' + count + ' static theme finding(s).',
						false
					);
					if (Array.isArray(d.issues)) {
						window.barrierlensCurrentIssues = d.issues;
						renderIssuesTable(window.barrierlensCurrentIssues);
					}
				}).catch(function () {
					themeScanBtn.disabled = false;
					setStatus('bl-theme-scan-status', 'Theme source scan request failed.', true);
				});
			});
		}

		// Centralized Media Library Bulk Alt-Text Editor.
		var altTbody = document.getElementById('bl-alt-tbody');
		if (altTbody) {
			var altState = { page: 1, totalPages: 1 };
			var altFilter = document.getElementById('bl-alt-filter');
			var altSearch = document.getElementById('bl-alt-search');
			var altRefreshBtn = document.getElementById('bl-alt-refresh-btn');
			var altPrevBtn = document.getElementById('bl-alt-prev-btn');
			var altNextBtn = document.getElementById('bl-alt-next-btn');
			var altBulkBtn = document.getElementById('bl-alt-bulk-save-btn');
			var altSyncCb = document.getElementById('bl-alt-sync-content');
			var altPageLabel = document.getElementById('bl-alt-page-label');
			var altStatusTimer = null;

			var setAltStatus = function (msg, isError, autoDismissMs) {
				clearTimeout(altStatusTimer);
				setStatus('bl-alt-status', msg, isError);
				if (autoDismissMs > 0) {
					altStatusTimer = setTimeout(function () {
						var el = document.getElementById('bl-alt-status');
						if (el) {
							el.textContent = '';
							el.classList.remove('bl-status-ok', 'bl-status-err');
						}
					}, autoDismissMs);
				}
			};

			var renderAltRows = function (items) {
				altTbody.innerHTML = '';
				if (!Array.isArray(items) || !items.length) {
					var emptyTr = document.createElement('tr');
					var emptyTd = document.createElement('td');
					emptyTd.colSpan = 6;
					emptyTd.textContent = 'No images match the selected filter.';
					emptyTr.appendChild(emptyTd);
					altTbody.appendChild(emptyTr);
					return;
				}
				items.forEach(function (item) {
					var tr = document.createElement('tr');
					tr.setAttribute('data-att-id', String(item.id));

					// Thumbnail cell.
					var tdImg = document.createElement('td');
					if (item.thumb) {
						var img = document.createElement('img');
						img.src = item.thumb;
						img.alt = item.alt || item.title || item.file_name || '';
						img.width = 56;
						img.height = 56;
						img.style.objectFit = 'cover';
						img.style.borderRadius = '6px';
						img.style.border = '1px solid #d1d5db';
						tdImg.appendChild(img);
					} else {
						tdImg.textContent = '—';
					}
					tr.appendChild(tdImg);

					// File & parent post cell.
					var tdMeta = document.createElement('td');
					var strongName = document.createElement('strong');
					strongName.textContent = item.file_name || ('#' + item.id);
					tdMeta.appendChild(strongName);
					if (item.title && item.title !== item.file_name) {
						var titleDiv = document.createElement('div');
						titleDiv.className = 'barrierlens-muted';
						titleDiv.textContent = item.title;
						tdMeta.appendChild(titleDiv);
					}
					if (item.parent_id > 0) {
						var parentDiv = document.createElement('div');
						parentDiv.className = 'barrierlens-muted';
						parentDiv.appendChild(document.createTextNode('Parent: '));
						if (item.parent_edit) {
							var pLink = document.createElement('a');
							pLink.href = item.parent_edit;
							pLink.textContent = item.parent_title || ('Post #' + item.parent_id);
							parentDiv.appendChild(pLink);
						} else {
							parentDiv.appendChild(document.createTextNode(item.parent_title || ('Post #' + item.parent_id)));
						}
						tdMeta.appendChild(parentDiv);
					}
					tr.appendChild(tdMeta);

					// Inline Alt text input cell.
					var tdAlt = document.createElement('td');
					var altInput = document.createElement('input');
					altInput.type = 'text';
					altInput.className = 'regular-text bl-alt-input';
					altInput.value = item.alt || '';
					altInput.disabled = !!item.decorative;
					altInput.placeholder = item.decorative ? 'Decorative (empty alt="")' : 'Describe image meaning...';
					altInput.setAttribute('aria-label', 'Alt text for ' + (item.file_name || ('image ' + item.id)));
					tdAlt.appendChild(altInput);
					tr.appendChild(tdAlt);

					// Decorative checkbox cell.
					var tdDec = document.createElement('td');
					var decCb = document.createElement('input');
					decCb.type = 'checkbox';
					decCb.className = 'bl-alt-dec-cb';
					decCb.checked = !!item.decorative;
					decCb.setAttribute('aria-label', 'Mark ' + (item.file_name || ('image ' + item.id)) + ' as decorative');
					decCb.addEventListener('change', function () {
						if (decCb.checked) {
							altInput.value = '';
							altInput.disabled = true;
							altInput.placeholder = 'Decorative (empty alt="")';
						} else {
							altInput.disabled = false;
							altInput.placeholder = 'Describe image meaning...';
						}
					});
					tdDec.appendChild(decCb);
					tr.appendChild(tdDec);

					// Scan hits cell.
					var tdHits = document.createElement('td');
					var badge = document.createElement('span');
					var hits = Number(item.scan_issues || 0);
					badge.className = 'bl-badge ' + (hits > 0 ? 'bl-badge-critical' : 'bl-badge-pass');
					badge.textContent = hits > 0 ? (hits + ' hit' + (hits === 1 ? '' : 's')) : '0';
					tdHits.appendChild(badge);
					tr.appendChild(tdHits);

					// Single Save button cell.
					var tdAct = document.createElement('td');
					var saveBtn = document.createElement('button');
					saveBtn.type = 'button';
					saveBtn.className = 'button button-small bl-alt-save-single';
					saveBtn.textContent = 'Save';
					saveBtn.addEventListener('click', function () {
						saveBtn.disabled = true;
						postAjax('barrierlens_alt_save_single', {
							attachment_id: item.id,
							alt: decCb.checked ? '' : altInput.value,
							decorative: decCb.checked ? '1' : ''
						}).then(function (res) {
							saveBtn.disabled = false;
							if (!res || !res.success) {
								setAltStatus((res && res.data && res.data.message) || 'Could not save alt text.', true, 5000);
								return;
							}
							setAltStatus('Saved alt metadata for ' + (item.file_name || ('#' + item.id)) + '.', false, 5000);
							loadAltList(altState.page);
						}).catch(function () {
							saveBtn.disabled = false;
							setAltStatus('Network error while saving alt text.', true, 5000);
						});
					});
					tdAct.appendChild(saveBtn);
					tr.appendChild(tdAct);

					altTbody.appendChild(tr);
				});
			};

			var loadAltList = function (pageNum) {
				altState.page = Math.max(1, pageNum || 1);
				postAjax('barrierlens_alt_list', {
					filter: altFilter ? altFilter.value : 'missing',
					search: altSearch ? altSearch.value.trim() : '',
					page: altState.page,
					per_page: 25
				}).then(function (res) {
					if (!res || !res.success) {
						setAltStatus((res && res.data && res.data.message) || 'Could not load Media Library images.', true, 5000);
						return;
					}
					var d = res.data;
					altState.page = d.page || 1;
					altState.totalPages = d.total_pages || 1;
					if (d.kpis) {
						var kMap = {
							'bl-alt-kpi-total': d.kpis.total,
							'bl-alt-kpi-missing': d.kpis.missing,
							'bl-alt-kpi-decorative': d.kpis.decorative,
							'bl-alt-kpi-with-alt': d.kpis.with_alt
						};
						Object.keys(kMap).forEach(function (kid) {
							var kEl = document.getElementById(kid);
							if (kEl) kEl.textContent = String(kMap[kid] || 0);
						});
					}
					renderAltRows(d.items || []);
					if (altPageLabel) {
						altPageLabel.textContent = 'Page ' + altState.page + ' of ' + altState.totalPages + ' (' + (d.total || 0) + ' matching)';
					}
					if (altPrevBtn) altPrevBtn.disabled = altState.page <= 1;
					if (altNextBtn) altNextBtn.disabled = altState.page >= altState.totalPages;
				}).catch(function () {
					setAltStatus('Failed to load Media Library images.', true, 5000);
				});
			};

			if (altRefreshBtn) altRefreshBtn.addEventListener('click', function () { loadAltList(1); });
			if (altFilter) altFilter.addEventListener('change', function () { loadAltList(1); });
			if (altSearch) {
				altSearch.addEventListener('keydown', function (ev) {
					if (ev.key === 'Enter') {
						ev.preventDefault();
						loadAltList(1);
					}
				});
			}
			if (altPrevBtn) altPrevBtn.addEventListener('click', function () { loadAltList(altState.page - 1); });
			if (altNextBtn) altNextBtn.addEventListener('click', function () { loadAltList(altState.page + 1); });

			if (altBulkBtn) {
				altBulkBtn.addEventListener('click', function () {
					var rows = [];
					altTbody.querySelectorAll('tr[data-att-id]').forEach(function (tr) {
						var attId = parseInt(tr.getAttribute('data-att-id'), 10);
						var inp = tr.querySelector('.bl-alt-input');
						var cb = tr.querySelector('.bl-alt-dec-cb');
						if (attId > 0) {
							rows.push({
								id: attId,
								alt: (cb && cb.checked) ? '' : (inp ? inp.value : ''),
								decorative: !!(cb && cb.checked)
							});
						}
					});
					if (!rows.length) {
						setAltStatus('No rows to save on this page.', true, 5000);
						return;
					}
					var origText = altBulkBtn.textContent;
					altBulkBtn.disabled = true;
					altBulkBtn.textContent = 'Saving...';
					setAltStatus('Saving ' + rows.length + ' image(s)...', false, 0);
					postAjax('barrierlens_alt_save_bulk', {
						items_json: JSON.stringify(rows),
						sync_post_content: (altSyncCb && altSyncCb.checked) ? '1' : ''
					}).then(function (res) {
						altBulkBtn.disabled = false;
						altBulkBtn.textContent = origText;
						if (!res || !res.success) {
							setAltStatus((res && res.data && res.data.message) || 'Bulk save failed.', true, 5000);
							return;
						}
						var d = res.data;
						setAltStatus('Saved ' + d.saved_count + ' image(s) and synced ' + d.synced_posts + ' post(s).', false, 5000);
						loadAltList(altState.page);
					}).catch(function () {
						altBulkBtn.disabled = false;
						altBulkBtn.textContent = origText;
						setAltStatus('Network error during bulk save.', true, 5000);
					});
				});
			}

			loadAltList(1);
		}
	});
})();

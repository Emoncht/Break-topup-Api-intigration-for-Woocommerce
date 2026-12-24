/**
 * BreakTopup Admin JS — settings page tools and order meta-box actions.
 *
 * Shared handles: "breaktopup-admin" (CSS/JS).
 * Vanilla JS only, no jQuery dependency. Works on both the BreakTopup settings
 * screen and WooCommerce order edit screens; every feature degrades safely when
 * its markup or localized object is absent.
 *
 * Settings page localized object (from Breaktopup_Settings):
 *   window.BreaktopupSettings = { ajaxUrl, nonce, adminUrl, webhookUrl }
 * Order screens localized object (from Breaktopup_Admin):
 *   window.BreaktopupOrderAdmin = { ajaxUrl, nonce }
 *
 * Name Check selectors documented here:
 *   .breaktopup-nc-status
 *   .breaktopup-nc-games
 *   .breaktopup-nc-fields        -> #breaktopup-nc-fields-game
 *   .breaktopup-nc-servers       -> #breaktopup-nc-servers-game
 *   .breaktopup-nc-validate      -> #breaktopup-nc-game, #breaktopup-nc-validate-userid,
 *                                   #breaktopup-nc-validate-zoneid, #breaktopup-nc-validate-charname
 *   .breaktopup-nc-mlbb-region   -> #breaktopup-nc-mlbb-region-userid, #breaktopup-nc-mlbb-region-zoneid
 *   .breaktopup-nc-mlbb-double   -> #breaktopup-nc-mlbb-double-userid, #breaktopup-nc-mlbb-double-zoneid
 *   .breaktopup-nc-roblox        -> #breaktopup-nc-roblox-username
 *   .breaktopup-nc-buy           -> #breaktopup-nc-buy-level (requires user confirmation; sends confirm=1)
 *   Results are rendered in #breaktopup-namecheck-result.
 */
(function () {
	'use strict';

	if (window.__breaktopupAdminJsLoaded) {
		return;
	}
	window.__breaktopupAdminJsLoaded = true;

	var initialized = false;
	var copyResetTimers = typeof WeakMap === 'function' ? new WeakMap() : null;
	var ncBusy = false;
	var localProductMap = Object.create(null);
	var localGameMap = Object.create(null);
	var liveRate = 0;
	var modalToken = 0;

	function getSettings() {
		return (window.BreaktopupSettings && typeof window.BreaktopupSettings === 'object')
			? window.BreaktopupSettings
			: null;
	}

	function getOrderAdmin() {
		return (window.BreaktopupOrderAdmin && typeof window.BreaktopupOrderAdmin === 'object')
			? window.BreaktopupOrderAdmin
			: null;
	}

	function hasOwn(obj, key) {
		return !!obj && Object.prototype.hasOwnProperty.call(obj, key);
	}

	function esc(value) {
		var str = (value === null || typeof value === 'undefined') ? '' : String(value);
		return str
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function trimValue(value) {
		return (value === null || typeof value === 'undefined') ? '' : String(value).trim();
	}

	function inputValue(id) {
		var el = document.getElementById(id);
		return el ? trimValue(el.value) : '';
	}

	function formatDecimal(value, maxDecimals) {
		var decimals = (typeof maxDecimals === 'number') ? maxDecimals : 4;
		var num = Number(value);
		if (!isFinite(num)) {
			return (value === null || typeof value === 'undefined') ? '' : String(value);
		}
		var out = num.toFixed(decimals);
		out = out.replace(/\.?0+$/, '');
		return out === '' || out === '-0' ? '0' : out;
	}

	function formatMoney(value) {
		if (value === null || typeof value === 'undefined' || value === '') {
			return '—';
		}
		var num = Number(value);
		if (!isFinite(num)) {
			return '$' + String(value);
		}
		return '$' + formatDecimal(num, 4);
	}

	function formatScalar(value) {
		if (value === null || typeof value === 'undefined') {
			return '—';
		}
		if (typeof value === 'boolean') {
			return value ? 'Yes' : 'No';
		}
		if (typeof value === 'object') {
			try {
				return JSON.stringify(value);
			} catch (e) {
				return String(value);
			}
		}
		return String(value);
	}

	function safeJson(value) {
		try {
			return JSON.stringify(value, null, 2);
		} catch (e) {
			return String(value);
		}
	}

	function badgeHtml(label, status) {
		var allowed = ['success', 'partial', 'failed', 'pending', 'review', 'repriced_needs_review', 'repriced', 'unknown', 'awaiting_balance', 'awaiting'];
		var safeStatus = allowed.indexOf(status) !== -1 ? status : 'unknown';
		return '<span class="breaktopup-badge breaktopup-badge-' + safeStatus + '">' + esc(label) + '</span>';
	}

	function summaryCard(label, valueHtml, hint) {
		return '<div class="breaktopup-stat-card">' +
			'<span class="breaktopup-stat-label">' + esc(label) + '</span>' +
			'<strong class="breaktopup-stat-value">' + valueHtml + '</strong>' +
			(hint ? '<span class="breaktopup-stat-hint">' + esc(hint) + '</span>' : '') +
			'</div>';
	}

	function isHttpUrl(value) {
		return typeof value === 'string' && /^https?:\/\//i.test(value);
	}

	function editLink(productId, label) {
		var id = parseInt(productId, 10);
		if (!id || id <= 0) {
			return '';
		}
		var cfg = getSettings();
		var adminUrl = (cfg && cfg.adminUrl) ? String(cfg.adminUrl) : '';
		var url = adminUrl + 'post.php?post=' + encodeURIComponent(String(id)) + '&action=edit';
		return '<a class="button button-small breaktopup-edit-link" href="' + esc(url) + '">' +
			esc(label || ('Edit product #' + id)) + '</a>';
	}

	function loadingHtml(text) {
		return '<p class="breaktopup-loading"><span class="spinner is-active"></span>' + esc(text || 'Loading…') + '</p>';
	}

	function parseWpResponse(text, httpStatus) {
		var parsed = null;
		try {
			parsed = JSON.parse(text);
		} catch (e) {
			parsed = null;
		}
		if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
			if (typeof parsed.success === 'undefined') {
				parsed.success = false;
				if (!parsed.data || typeof parsed.data !== 'object') {
					parsed.data = { message: 'Unexpected response from server.' };
				}
			}
			parsed._httpStatus = httpStatus;
			return parsed;
		}
		var msg = 'Unexpected response from server.';
		if (httpStatus === 401 || httpStatus === 403) {
			msg = 'Unauthorized. Reload the page and try again.';
		} else if (httpStatus === 400) {
			msg = 'Bad request. Please check the inputs and try again.';
		} else if (httpStatus === 404) {
			msg = 'Endpoint not found (HTTP 404).';
		} else if (httpStatus === 429) {
			msg = 'Too many requests. Please wait a moment and try again.';
		} else if (httpStatus >= 500) {
			msg = 'Server error (HTTP ' + httpStatus + '). Please try again.';
		} else if (httpStatus && httpStatus !== 200) {
			msg = 'Request failed (HTTP ' + httpStatus + ').';
		}
		return {
			success: false,
			data: { message: msg },
			_httpStatus: httpStatus
		};
	}

	function postFormData(url, formData) {
		return fetch(url, {
			method: 'POST',
			body: formData,
			credentials: 'same-origin'
		}).then(function (response) {
			return response.text().then(function (text) {
				return parseWpResponse(text, response.status);
			});
		}).catch(function () {
			return {
				success: false,
				data: { message: 'Request failed. Check your connection and try again.' }
			};
		});
	}

	function appendFormData(fd, data) {
		if (!data || typeof data !== 'object') {
			return;
		}
		Object.keys(data).forEach(function (key) {
			var value = data[key];
			if (value === null || typeof value === 'undefined') {
				return;
			}
			if (Array.isArray(value)) {
				value.forEach(function (item) {
					if (item === null || typeof item === 'undefined') {
						return;
					}
					if (typeof item === 'object') {
						fd.append(key + '[]', safeJson(item));
					} else {
						fd.append(key + '[]', String(item));
					}
				});
			} else if (typeof value === 'object') {
				fd.append(key, safeJson(value));
			} else {
				fd.append(key, String(value));
			}
		});
	}

	function ajax(action, data) {
		var cfg = getSettings();
		if (!cfg || !cfg.ajaxUrl) {
			return Promise.resolve({
				success: false,
				data: { message: 'Settings endpoint is not configured. Reload the page and try again.' }
			});
		}
		var fd = new FormData();
		fd.append('action', action);
		var nonce = (action === 'breaktopup_namecheck_buy' && cfg.buyNonce) ? cfg.buyNonce : (cfg.nonce || '');
		fd.append('nonce', nonce);
		appendFormData(fd, data);
		return postFormData(cfg.ajaxUrl, fd);
	}

	function extractMessage(resp, fallback) {
		var d = resp && typeof resp === 'object' ? resp.data : null;
		if (typeof d === 'string' && d.trim() !== '') {
			return d;
		}
		if (d && typeof d === 'object') {
			if (typeof d.message === 'string' && d.message.trim() !== '') {
				return d.message;
			}
			if (d.data && typeof d.data === 'object' && typeof d.data.message === 'string' && d.data.message.trim() !== '') {
				return d.data.message;
			}
		}
		return fallback || 'Request failed.';
	}

	function renderErrorHtml(resp, fallback) {
		var d = (resp && resp.data && typeof resp.data === 'object') ? resp.data : {};
		var msg = extractMessage(resp, fallback || 'Request failed.');
		var meta = [];
		if (hasOwn(d, 'code') && d.code !== null && d.code !== '') {
			meta.push('Code: ' + String(d.code));
		}
		if (hasOwn(d, 'status') && d.status !== null && d.status !== 0 && d.status !== '') {
			meta.push('HTTP status: ' + String(d.status));
		}
		if (hasOwn(d, 'retry_after') && d.retry_after !== null && typeof d.retry_after !== 'undefined' && d.retry_after !== 0 && d.retry_after !== '') {
			meta.push('Retry after: ' + String(d.retry_after) + 's');
		}
		return '<div class="notice notice-error inline breaktopup-inline-notice breaktopup-error-notice">' +
			'<p><strong>' + esc(msg) + '</strong></p>' +
			(meta.length ? '<p class="breaktopup-error-meta">' + esc(meta.join(' · ')) + '</p>' : '') +
			'</div>';
	}

	function setBusy(btn, label) {
		if (!btn) {
			return;
		}
		if (typeof btn.dataset.originalLabel === 'undefined') {
			btn.dataset.originalLabel = btn.textContent;
		}
		btn.disabled = true;
		btn.textContent = label;
		btn.setAttribute('aria-busy', 'true');
	}

	function clearBusy(btn) {
		if (!btn) {
			return;
		}
		if (typeof btn.dataset.originalLabel !== 'undefined') {
			btn.textContent = btn.dataset.originalLabel;
			delete btn.dataset.originalLabel;
		}
		btn.disabled = false;
		btn.removeAttribute('aria-busy');
	}

	function setAllByClass(className, html) {
		var nodes = document.querySelectorAll('.' + className);
		if (!nodes.length) {
			return;
		}
		Array.prototype.forEach.call(nodes, function (node) {
			node.innerHTML = html;
		});
	}

	function setById(id, html) {
		var el = document.getElementById(id);
		if (el) {
			el.innerHTML = html;
		}
		return el;
	}

	function summaryCardsFrom(data, defs) {
		if (!data || typeof data !== 'object') {
			return '';
		}
		var cards = '';
		defs.forEach(function (def) {
			var key = def[0];
			var label = def[1];
			if (!hasOwn(data, key) || typeof data[key] === 'undefined') {
				return;
			}
			var value = data[key];
			var text;
			if (typeof value === 'boolean') {
				text = value ? 'Yes' : 'No';
			} else if (value === null || value === '') {
				text = '—';
			} else if (typeof value === 'object') {
				text = safeJson(value);
			} else {
				text = String(value);
			}
			cards += summaryCard(label, esc(text));
		});
		return cards ? '<div class="breaktopup-summary-grid">' + cards + '</div>' : '';
	}

	/* ---------------------------------------------------------------------
	 * Tabs
	 * ------------------------------------------------------------------ */

	function activateTab(tabName) {
		var panels = document.querySelectorAll('.breaktopup-panel[data-panel]');
		var hasPanel = false;
		Array.prototype.forEach.call(panels, function (panel) {
			if (panel.getAttribute('data-panel') === tabName) {
				hasPanel = true;
			}
		});
		if (!hasPanel) {
			return;
		}
		var tabs = document.querySelectorAll('[data-tab]');
		Array.prototype.forEach.call(tabs, function (tab) {
			var active = tab.getAttribute('data-tab') === tabName;
			tab.classList.toggle('is-active', active);
			tab.setAttribute('aria-selected', active ? 'true' : 'false');
		});
		Array.prototype.forEach.call(panels, function (panel) {
			var active = panel.getAttribute('data-panel') === tabName;
			panel.classList.toggle('is-active', active);
			if (active) {
				panel.removeAttribute('hidden');
			} else {
				panel.setAttribute('hidden', 'hidden');
			}
		});
		var hiddenInput = document.getElementById('breaktopup-active-tab');
		if (hiddenInput) {
			hiddenInput.value = tabName;
		}
	}

	function initTabs() {
		if (!document.querySelector('.breaktopup-panel[data-panel]')) {
			return;
		}
		var activeTab = document.querySelector('.breaktopup-tab.is-active[data-tab]');
		var hiddenInput = document.getElementById('breaktopup-active-tab');
		var initial = activeTab ? activeTab.getAttribute('data-tab') : (hiddenInput ? hiddenInput.value : '');
		if (initial) {
			activateTab(initial);
		}
	}

	function handleTabClick(event, tab) {
		if (!tab || !tab.getAttribute) {
			return false;
		}
		var name = tab.getAttribute('data-tab');
		if (!name) {
			return false;
		}
		// Only treat it as a settings tab when a matching panel exists.
		var match = document.querySelector('.breaktopup-panel[data-panel]');
		if (!match) {
			return false;
		}
		event.preventDefault();
		activateTab(name);
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Copy buttons
	 * ------------------------------------------------------------------ */

	function legacyCopy(text) {
		try {
			var ta = document.createElement('textarea');
			ta.value = text;
			ta.setAttribute('readonly', 'readonly');
			ta.style.position = 'fixed';
			ta.style.top = '-1000px';
			ta.style.left = '-1000px';
			ta.style.opacity = '0';
			document.body.appendChild(ta);
			ta.focus();
			ta.select();
			ta.setSelectionRange(0, ta.value.length);
			var ok = false;
			try {
				ok = document.execCommand('copy');
			} catch (e) {
				ok = false;
			}
			document.body.removeChild(ta);
			return !!ok;
		} catch (e) {
			return false;
		}
	}

	function copyToClipboard(text) {
		if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function' && window.isSecureContext) {
			return navigator.clipboard.writeText(text).then(function () {
				return true;
			}).catch(function () {
				return legacyCopy(text);
			});
		}
		return Promise.resolve(legacyCopy(text));
	}

	function setCopyFeedback(btn, text) {
		if (!btn) {
			return;
		}
		if (typeof btn.dataset.originalLabel === 'undefined') {
			btn.dataset.originalLabel = btn.textContent;
		}
		btn.textContent = text;
		if (copyResetTimers) {
			var existing = copyResetTimers.get(btn);
			if (existing) {
				window.clearTimeout(existing);
			}
		}
		var timer = window.setTimeout(function () {
			if (typeof btn.dataset.originalLabel !== 'undefined') {
				btn.textContent = btn.dataset.originalLabel;
				delete btn.dataset.originalLabel;
			}
			if (copyResetTimers) {
				copyResetTimers.delete(btn);
			}
		}, 1600);
		if (copyResetTimers) {
			copyResetTimers.set(btn, timer);
		}
	}

	function handleCopyClick(event, btn) {
		event.preventDefault();
		var text = '';
		if (btn.hasAttribute('data-copy')) {
			text = btn.getAttribute('data-copy') || '';
		}
		if (text === '' && btn.hasAttribute('data-copy-target')) {
			var selector = btn.getAttribute('data-copy-target') || '';
			if (selector) {
				try {
					var target = document.querySelector(selector);
					if (target) {
						text = (typeof target.value === 'string' && target.tagName && /INPUT|TEXTAREA/.test(target.tagName))
							? target.value
							: (target.textContent || '');
					}
				} catch (e) {
					text = '';
				}
			}
		}
		text = trimValue(text);
		if (text === '') {
			setCopyFeedback(btn, 'Nothing to copy');
			return true;
		}
		copyToClipboard(text).then(function (ok) {
			setCopyFeedback(btn, ok ? 'Copied!' : 'Copy failed');
		});
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Connection test
	 * ------------------------------------------------------------------ */

	function handleTestConnection(btn) {
		setBusy(btn, 'Testing…');
		setAllByClass('breaktopup-connection-result', loadingHtml('Testing connection…'));

		ajax('breaktopup_test_connection', {}).then(function (resp) {
			clearBusy(btn);
			var html;
			if (resp && resp.success) {
				var d = (resp.data && typeof resp.data === 'object') ? resp.data : {};
				var diag = (d.diagnostics && typeof d.diagnostics === 'object') ? d.diagnostics : {};
				var currency = d.currency ? String(d.currency) : 'USD';
				html = '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' +
					esc(d.message || 'Connected.') + '</strong></p></div>';
				html += '<div class="breaktopup-summary-grid">';
				html += summaryCard('Wallet balance', '$' + esc(formatDecimal(d.balance, 4)) + ' ' + esc(currency));
				html += summaryCard('Server public IP', d.public_ip ? '<code>' + esc(d.public_ip) + '</code>' : 'Unknown', 'Whitelist this IP with BreakTopup if required.');
				html += summaryCard('API key', badgeHtml(diag.api_key_set ? 'Set' : 'Not set', diag.api_key_set ? 'success' : 'failed'));
				html += summaryCard('Webhook secret', badgeHtml(diag.webhook_secret_set ? 'Set' : 'Not set', diag.webhook_secret_set ? 'success' : 'failed'));
				html += summaryCard('Action Scheduler', badgeHtml(diag.action_scheduler ? 'Available' : 'Not detected', diag.action_scheduler ? 'success' : 'failed'));
				html += summaryCard('WP-Cron', badgeHtml(diag.cron_disabled ? 'Disabled (DISABLE_WP_CRON)' : 'Enabled', diag.cron_disabled ? 'awaiting' : 'success'));
				html += '</div>';
			} else {
				html = renderErrorHtml(resp, 'Connection test failed.');
			}
			setAllByClass('breaktopup-connection-result', html);
		});
	}

	/* ---------------------------------------------------------------------
	 * Sync prices / recalculate prices
	 * ------------------------------------------------------------------ */

	var SYNC_SUMMARY_DEFS = [
		['updated', 'Updated'],
		['manual_skipped', 'Manual-price skipped'],
		['new_variations', 'New variations'],
		['skipped', 'Skipped'],
		['out_of_stock', 'Out of stock'],
		['restored', 'Restored'],
		['errors', 'Errors'],
		['stale', 'Stale'],
		['prices_at', 'Prices at'],
		['status', 'Status']
	];

	function renderSyncTargets(html) {
		var syncEl = document.getElementById('breaktopup-sync-result');
		var importEl = document.getElementById('breaktopup-import-result');
		var pricingEl = document.getElementById('breaktopup-pricing-result');
		if (syncEl) {
			syncEl.innerHTML = html;
		} else if (importEl) {
			importEl.innerHTML = html;
		}
		if (pricingEl) {
			pricingEl.innerHTML = html;
		}
	}

	function handleSyncAction(btn, action, busyLabel) {
		setBusy(btn, busyLabel);
		renderSyncTargets(loadingHtml(busyLabel));

		ajax(action, {}).then(function (resp) {
			clearBusy(btn);
			var d = (resp && resp.data && typeof resp.data === 'object') ? resp.data : {};
			var html;
			if (resp && resp.success) {
				html = '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' +
					esc(extractMessage(resp, 'Completed.')) + '</strong></p></div>' +
					summaryCardsFrom(d, SYNC_SUMMARY_DEFS);
			} else {
				html = renderErrorHtml(resp, 'Operation failed.') + summaryCardsFrom(d, SYNC_SUMMARY_DEFS);
			}
			renderSyncTargets(html);
		});
	}

	/* ---------------------------------------------------------------------
	 * Games table / bulk import
	 * ------------------------------------------------------------------ */

	function renderGamesTable(data) {
		var games = (data && Array.isArray(data.games)) ? data.games : [];
		if (data && data.local_map && typeof data.local_map === 'object') {
			localGameMap = data.local_map;
		}
		var head = '';
		if (data && data.message) {
			head += '<p class="breaktopup-result-meta">' + esc(data.message) + '</p>';
		}
		if (!games.length) {
			return head + '<p class="breaktopup-muted">No games returned by the API.</p>';
		}
		var html = head +
			'<div class="breaktopup-filter-bar"><input type="search" class="regular-text breaktopup-table-filter" data-table-target="breaktopup-games-table" placeholder="Filter games by name or ID…" /></div>' +
			'<div class="breaktopup-table-wrap">' +
			'<table class="widefat striped breaktopup-data-table breaktopup-games-table">' +
			'<thead><tr>' +
			'<th class="breaktopup-col-check"><input type="checkbox" class="breaktopup-games-select-all" aria-label="Select all games" /></th>' +
			'<th>Name</th><th>Game ID</th><th>Region</th><th>From Price (USD)</th><th>Delivery</th><th>Store Status</th><th>Actions</th>' +
			'</tr></thead><tbody>';

		games.forEach(function (rawGame) {
			var game = (rawGame && typeof rawGame === 'object') ? rawGame : {};
			var id = (game.id !== null && typeof game.id !== 'undefined') ? String(game.id) : '';
			var name = (game.name !== null && typeof game.name !== 'undefined' && String(game.name) !== '') ? String(game.name) : '(unnamed)';
			var tag = (game.tag !== null && typeof game.tag !== 'undefined') ? String(game.tag).trim() : '';
			var region = (game.region !== null && typeof game.region !== 'undefined' && String(game.region) !== '') ? String(game.region) : '—';
			var delivery = (game.delivery !== null && typeof game.delivery !== 'undefined' && String(game.delivery) !== '') ? String(game.delivery) : '—';
			var fromPrice = (game.fromPrice !== null && typeof game.fromPrice !== 'undefined') ? '$' + formatDecimal(game.fromPrice, 4) : '—';
			var disabled = id === '' ? ' disabled' : '';
			var mapped = (id && hasOwn(localGameMap, id)) ? localGameMap[id] : null;
			var storeCell = mapped
				? badgeHtml('Linked #' + mapped.wc_id + ' (' + mapped.mapped_packs + ' packs)', 'success') + ' ' + editLink(mapped.wc_id, 'Edit')
				: badgeHtml('Unmapped', 'unknown');

			html += '<tr data-filter-text="' + esc((name + ' ' + id + ' ' + region).toLowerCase()) + '">' +
				'<td class="breaktopup-col-check"><input type="checkbox" class="breaktopup-game-check" value="' + esc(id) + '" aria-label="' + esc('Select ' + name) + '" /></td>' +
				'<td><strong>' + esc(name) + '</strong>' + (tag !== '' ? ' ' + badgeHtml(tag, 'review') : '') + '</td>' +
				'<td><code>' + esc(id || '—') + '</code></td>' +
				'<td>' + esc(region) + '</td>' +
				'<td>' + esc(fromPrice) + '</td>' +
				'<td>' + esc(delivery) + '</td>' +
				'<td class="breaktopup-store-status-cell">' + storeCell + '</td>' +
				'<td class="breaktopup-row-actions">' +
					'<button type="button" class="button button-small breaktopup-game-detail" data-game-id="' + esc(id) + '"' + disabled + '>Detail</button> ' +
					'<button type="button" class="button button-small button-primary breaktopup-import-game" data-game-id="' + esc(id) + '" data-game-name="' + esc(name) + '"' + disabled + '>' + (mapped ? 'Setup / Relink' : 'Import / Setup') + '</button>' +
				'</td>' +
				'</tr>';
		});

		html += '</tbody></table></div>';
		return html;
	}

	function handleLoadGames(btn) {
		var target = document.getElementById('breaktopup-games-result');
		setBusy(btn, 'Loading…');
		if (target) {
			target.innerHTML = loadingHtml('Loading games…');
		}
		ajax('breaktopup_list_games', {}).then(function (resp) {
			clearBusy(btn);
			if (!target) {
				return;
			}
			if (resp && resp.success) {
				target.innerHTML = renderGamesTable((resp.data && typeof resp.data === 'object') ? resp.data : {});
			} else {
				target.innerHTML = renderErrorHtml(resp, 'Could not load games.');
			}
		});
	}

	function renderBulkImportResult(data) {
		data = (data && typeof data === 'object') ? data : {};
		var summary = (data.summary && typeof data.summary === 'object') ? data.summary : {};
		var imported = Array.isArray(data.imported) ? data.imported : [];
		var skipped = Array.isArray(data.skipped) ? data.skipped : [];
		var failed = Array.isArray(data.failed) ? data.failed : [];

		var html = '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' +
			esc(data.message || 'Bulk import completed.') + '</strong></p></div>';

		var defs = [
			['games', 'Games processed'],
			['imported', 'Imported'],
			['skipped', 'Skipped'],
			['failed', 'Failed'],
			['packs_created', 'Packs created']
		];
		var cards = summaryCardsFrom(summary, defs);
		if (!cards) {
			cards = summaryCardsFrom({
				imported: imported.length,
				skipped: skipped.length,
				failed: failed.length
			}, [['imported', 'Imported'], ['skipped', 'Skipped'], ['failed', 'Failed']]);
		}
		html += cards;

		// Imported list.
		html += '<h3 class="breaktopup-result-section-title">Imported games (' + imported.length + ')</h3>';
		if (imported.length) {
			html += '<div class="breaktopup-table-wrap"><table class="widefat striped breaktopup-data-table"><thead><tr>' +
				'<th>Game ID</th><th>WooCommerce product</th><th>Packs created</th></tr></thead><tbody>';
			imported.forEach(function (row) {
				row = (row && typeof row === 'object') ? row : {};
				var gameId = hasOwn(row, 'game_id') ? String(row.game_id) : '';
				var productId = hasOwn(row, 'product_id') ? parseInt(row.product_id, 10) : 0;
				var created = hasOwn(row, 'created') ? parseInt(row.created, 10) : 0;
				var link = editLink(productId, productId > 0 ? ('Edit product #' + productId) : '');
				html += '<tr><td><code>' + esc(gameId || '—') + '</code></td><td>' +
					(link || (productId > 0 ? '#' + esc(String(productId)) : '<span class="breaktopup-muted">—</span>')) +
					'</td><td>' + esc(isFinite(created) ? String(created) : String(row.created || '—')) + '</td></tr>';
			});
			html += '</tbody></table></div>';
		} else {
			html += '<p class="breaktopup-muted">No games were imported.</p>';
		}

		// Skipped list.
		html += '<h3 class="breaktopup-result-section-title">Skipped games (' + skipped.length + ')</h3>';
		if (skipped.length) {
			html += '<div class="breaktopup-table-wrap"><table class="widefat striped breaktopup-data-table"><thead><tr>' +
				'<th>Game ID</th><th>Existing product</th></tr></thead><tbody>';
			skipped.forEach(function (row) {
				row = (row && typeof row === 'object') ? row : {};
				var gameId = hasOwn(row, 'game_id') ? String(row.game_id) : '';
				var productId = hasOwn(row, 'product_id') ? parseInt(row.product_id, 10) : 0;
				var link = editLink(productId, productId > 0 ? ('Edit existing product #' + productId) : '');
				html += '<tr><td><code>' + esc(gameId || '—') + '</code></td><td>' +
					(link || '<span class="breaktopup-muted">Already mapped</span>') + '</td></tr>';
			});
			html += '</tbody></table></div>';
		} else {
			html += '<p class="breaktopup-muted">No games were skipped.</p>';
		}

		// Failed list.
		html += '<h3 class="breaktopup-result-section-title">Failed games (' + failed.length + ')</h3>';
		if (failed.length) {
			html += '<div class="breaktopup-table-wrap"><table class="widefat striped breaktopup-data-table"><thead><tr>' +
				'<th>Game ID</th><th>Error</th></tr></thead><tbody>';
			failed.forEach(function (row) {
				row = (row && typeof row === 'object') ? row : {};
				var gameId = hasOwn(row, 'game_id') ? String(row.game_id) : '';
				var msg = hasOwn(row, 'message') ? String(row.message) : 'Import failed.';
				html += '<tr><td><code>' + esc(gameId || '—') + '</code></td><td>' + esc(msg) + '</td></tr>';
			});
			html += '</tbody></table></div>';
		} else {
			html += '<p class="breaktopup-muted">No games failed.</p>';
		}

		return html;
	}

	function handleBulkImport(btn) {
		var target = document.getElementById('breaktopup-import-result');
		var checks = document.querySelectorAll('.breaktopup-game-check:checked');
		var gameIds = [];
		Array.prototype.forEach.call(checks, function (check) {
			var id = trimValue(check.value);
			if (id !== '') {
				gameIds.push(id);
			}
		});

		if (!gameIds.length) {
			if (target) {
				target.innerHTML = '<div class="notice notice-error inline breaktopup-inline-notice"><p><strong>' +
					esc('Select at least one game to import. Load games first, then tick the games you want.') +
					'</strong></p></div>';
			}
			return;
		}

		setBusy(btn, 'Importing…');
		if (target) {
			target.innerHTML = loadingHtml('Importing ' + gameIds.length + ' selected game(s)…');
		}

		ajax('breaktopup_bulk_import_games', { games: gameIds }).then(function (resp) {
			clearBusy(btn);
			if (!target) {
				return;
			}
			if (resp && resp.success) {
				target.innerHTML = renderBulkImportResult((resp.data && typeof resp.data === 'object') ? resp.data : {});
			} else {
				target.innerHTML = renderErrorHtml(resp, 'Bulk import failed.');
			}
		});
	}

	/* ---------------------------------------------------------------------
	 * Products table / single import
	 * ------------------------------------------------------------------ */

	function renderProductsTable(data) {
		var products = (data && Array.isArray(data.products)) ? data.products : [];
		if (data && data.local_map && typeof data.local_map === 'object') {
			localProductMap = data.local_map;
		}
		if (data && typeof data.rate === 'number' && isFinite(data.rate)) {
			liveRate = data.rate;
		}
		var head = '';
		if (data && data.message) {
			head += '<p class="breaktopup-result-meta">' + esc(data.message) + '</p>';
		}
		if (!products.length) {
			return head + '<p class="breaktopup-muted">No products returned by the API.</p>';
		}
		var html = head +
			'<div class="breaktopup-filter-bar"><input type="search" class="regular-text breaktopup-table-filter" data-table-target="breaktopup-products-table" placeholder="Filter packs by name, productId, or game…" /></div>' +
			'<div class="breaktopup-table-wrap">' +
			'<table class="widefat striped breaktopup-data-table breaktopup-products-table">' +
			'<thead><tr>' +
			'<th>Product ID</th><th>Game</th><th>Name</th><th>Price (USD)</th><th>Store Status</th><th>Action</th>' +
			'</tr></thead><tbody>';

		products.forEach(function (rawProduct) {
			var p = (rawProduct && typeof rawProduct === 'object') ? rawProduct : {};
			var productId = (p.productId !== null && typeof p.productId !== 'undefined') ? String(p.productId) : '';
			var gameLabel = '';
			if (p.game !== null && typeof p.game !== 'undefined' && String(p.game) !== '') {
				gameLabel = String(p.game);
			} else if (p.gameId !== null && typeof p.gameId !== 'undefined') {
				gameLabel = String(p.gameId);
			}
			var gameIdVal = (p.gameId !== null && typeof p.gameId !== 'undefined') ? String(p.gameId) : '';
			var gameIdSuffix = (gameIdVal !== '' && gameIdVal !== gameLabel)
				? ' <span class="breaktopup-muted"><code>' + esc(gameIdVal) + '</code></span>'
				: '';
			var name = (p.name !== null && typeof p.name !== 'undefined' && String(p.name) !== '') ? String(p.name) : '(unnamed pack)';
			var price = formatMoney(p.price);
			var bdtEst = (liveRate > 0 && isFinite(Number(p.price))) ? ' <span class="breaktopup-muted">(~৳' + esc(formatDecimal(Math.ceil(Number(p.price) * liveRate), 0)) + ')</span>' : '';
			var delivery = (p.delivery !== null && typeof p.delivery !== 'undefined' && String(p.delivery) !== '') ? String(p.delivery) : '—';
			var disabled = productId === '' ? ' disabled' : '';
			var pidKey = productId.toLowerCase();
			var mapped = (pidKey && hasOwn(localProductMap, pidKey)) ? localProductMap[pidKey] : null;
			var storeCell = mapped
				? badgeHtml('Linked #' + mapped.wc_id, 'success') + ' ' + editLink(mapped.parent_id || mapped.wc_id, 'Edit')
				: badgeHtml('Unmapped', 'unknown') + ' <span class="breaktopup-muted">' + esc(delivery) + '</span>';

			html += '<tr data-filter-text="' + esc((productId + ' ' + gameLabel + ' ' + gameIdVal + ' ' + name).toLowerCase()) + '">' +
				'<td><code>' + esc(productId || '—') + '</code></td>' +
				'<td>' + (gameLabel ? esc(gameLabel) + gameIdSuffix : '—') + '</td>' +
				'<td><strong>' + esc(name) + '</strong></td>' +
				'<td>' + esc(price) + bdtEst + '</td>' +
				'<td class="breaktopup-store-status-cell">' + storeCell + '</td>' +
				'<td><button type="button" class="button button-small button-primary breaktopup-import-product" data-product-id="' + esc(productId) + '" data-product-name="' + esc(name) + '" data-game-id="' + esc(gameIdVal) + '" data-usd-price="' + esc(p.price != null ? String(p.price) : '') + '"' + disabled + '>' + (mapped ? 'Relink Pack' : 'Import / Link Pack') + '</button></td>' +
				'</tr>';
		});

		html += '</tbody></table></div>';
		return html;
	}

	function handleLoadProducts(btn) {
		var target = document.getElementById('breaktopup-products-result');
		setBusy(btn, 'Loading…');
		if (target) {
			target.innerHTML = loadingHtml('Loading products…');
		}
		ajax('breaktopup_list_products', {}).then(function (resp) {
			clearBusy(btn);
			if (!target) {
				return;
			}
			if (resp && resp.success) {
				target.innerHTML = renderProductsTable((resp.data && typeof resp.data === 'object') ? resp.data : {});
			} else {
				target.innerHTML = renderErrorHtml(resp, 'Could not load products.');
			}
		});
	}

	function showTableBanner(containerId, html) {
		var container = document.getElementById(containerId);
		if (!container) {
			return;
		}
		var existing = null;
		for (var i = 0; i < container.children.length; i++) {
			if (container.children[i].classList && container.children[i].classList.contains('breaktopup-table-banner')) {
				existing = container.children[i];
				break;
			}
		}
		if (!existing) {
			existing = document.createElement('div');
			existing.className = 'breaktopup-table-banner';
			container.insertBefore(existing, container.firstChild);
		}
		existing.innerHTML = html;
	}

	/* ---------------------------------------------------------------------
	 * One-Click Pack & Game Setup Modals (Prompt Existing vs Create New)
	 * ------------------------------------------------------------------ */

	function ensureModal() {
		var backdrop = document.getElementById('breaktopup-modal-backdrop');
		if (backdrop) {
			return backdrop;
		}
		backdrop = document.createElement('div');
		backdrop.id = 'breaktopup-modal-backdrop';
		backdrop.className = 'breaktopup-modal-backdrop';
		backdrop.setAttribute('hidden', 'hidden');
		backdrop.innerHTML =
			'<div class="breaktopup-modal" role="dialog" aria-modal="true" aria-labelledby="breaktopup-modal-title">' +
				'<div class="breaktopup-modal-header">' +
					'<h2 id="breaktopup-modal-title" class="breaktopup-modal-title"></h2>' +
					'<button type="button" class="breaktopup-modal-close" aria-label="Close modal">&times;</button>' +
				'</div>' +
				'<div id="breaktopup-modal-body" class="breaktopup-modal-body"></div>' +
			'</div>';
		document.body.appendChild(backdrop);

		backdrop.addEventListener('click', function (e) {
			if (e.target === backdrop || (e.target.closest && e.target.closest('.breaktopup-modal-close'))) {
				closeModal();
			}
		});
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && !backdrop.hasAttribute('hidden')) {
				closeModal();
			}
		});
		return backdrop;
	}

	function openModal(title, bodyHtml) {
		modalToken += 1;
		var backdrop = ensureModal();
		var titleEl = document.getElementById('breaktopup-modal-title');
		var bodyEl = document.getElementById('breaktopup-modal-body');
		if (titleEl) {
			titleEl.textContent = title;
		}
		if (bodyEl) {
			bodyEl.innerHTML = bodyHtml;
		}
		backdrop.removeAttribute('hidden');
	}

	function closeModal() {
		modalToken += 1;
		var backdrop = document.getElementById('breaktopup-modal-backdrop');
		if (backdrop) {
			backdrop.setAttribute('hidden', 'hidden');
		}
	}

	function buildCategoryOptions(cats) {
		var html = '<option value="0">— No category —</option>';
		(Array.isArray(cats) ? cats : []).forEach(function (c) {
			html += '<option value="' + esc(String(c.id)) + '">' + esc(c.name) + '</option>';
		});
		return html;
	}

	function openPackSetupModal(btn) {
		var btProductId = trimValue(btn.getAttribute('data-product-id'));
		var btName = trimValue(btn.getAttribute('data-product-name')) || btProductId;
		var usdPrice = trimValue(btn.getAttribute('data-usd-price'));
		var sourceResult = btn.closest('.breaktopup-result');
		var containerId = (sourceResult && sourceResult.id) ? sourceResult.id : 'breaktopup-products-result';

		if (!btProductId) {
			showTableBanner(containerId, '<div class="notice notice-error inline breaktopup-inline-notice"><p><strong>Missing product ID.</strong></p></div>');
			return;
		}

		openModal(
			'Setup Pack: ' + btName + ' (' + btProductId + (usdPrice ? ' · $' + usdPrice : '') + ')',
			'<div class="breaktopup-pack-modal-wrap">' +
			'<p class="breaktopup-modal-prompt"><strong>Do you already have this product in your WooCommerce store?</strong></p>' +
			'<div class="breaktopup-modal-tabs" role="tablist">' +
				'<button type="button" class="button button-primary breaktopup-modal-tab-btn is-active" data-modal-tab="attach">Yes — Attach to Existing Product</button>' +
				'<button type="button" class="button breaktopup-modal-tab-btn" data-modal-tab="create">No — Create New Product</button>' +
			'</div>' +
			'<div class="breaktopup-modal-pane is-active" data-modal-pane="attach">' +
				'<div class="breaktopup-inline-field">' +
					'<input type="search" id="bt-attach-search" class="regular-text" placeholder="Search WooCommerce product by name or ID…" />' +
					'<button type="button" class="button" id="bt-attach-search-btn">Search Store</button>' +
				'</div>' +
				'<div class="breaktopup-modal-field">' +
					'<label for="bt-attach-product-select"><strong>1. Select WooCommerce Product</strong></label>' +
					'<select id="bt-attach-product-select" class="widefat"><option value="">Loading store products…</option></select>' +
				'</div>' +
				'<div class="breaktopup-modal-field" id="bt-attach-variation-wrap" hidden>' +
					'<label for="bt-attach-variation-select"><strong>2. Select Variation</strong></label>' +
					'<select id="bt-attach-variation-select" class="widefat"></select>' +
				'</div>' +
				'<div class="breaktopup-modal-checks">' +
					'<label class="breaktopup-inline-check"><input type="checkbox" id="bt-attach-sync-meta" checked /> Sync game player fields &amp; servers onto product</label>' +
					'<label class="breaktopup-inline-check"><input type="checkbox" id="bt-attach-keep-price" /> Keep existing store price (do not auto-adjust from USD rate)</label>' +
				'</div>' +
				'<div class="breaktopup-modal-actions">' +
					'<button type="button" class="button button-primary" id="bt-attach-submit-btn">Attach &amp; Adjust Price</button>' +
				'</div>' +
			'</div>' +
			'<div class="breaktopup-modal-pane" data-modal-pane="create" hidden>' +
				'<div class="breaktopup-modal-field">' +
					'<label for="bt-new-pack-title"><strong>Product Title</strong></label>' +
					'<input type="text" id="bt-new-pack-title" class="widefat" value="' + esc(btName) + '" />' +
				'</div>' +
				'<div class="breaktopup-modal-grid-2">' +
					'<div class="breaktopup-modal-field">' +
						'<label for="bt-new-pack-status"><strong>Status</strong></label>' +
						'<select id="bt-new-pack-status" class="widefat"><option value="publish">Published</option><option value="draft">Draft</option></select>' +
					'</div>' +
					'<div class="breaktopup-modal-field">' +
						'<label for="bt-new-pack-cat"><strong>Category</strong></label>' +
						'<select id="bt-new-pack-cat" class="widefat"><option value="0">— Loading… —</option></select>' +
					'</div>' +
				'</div>' +
				'<div class="breaktopup-modal-checks">' +
					'<label class="breaktopup-inline-check"><input type="checkbox" id="bt-new-pack-img" /> Import game image to Media Library</label>' +
				'</div>' +
				'<div class="breaktopup-modal-actions">' +
					'<button type="button" class="button button-primary" id="bt-create-pack-btn">Create Product</button>' +
				'</div>' +
			'</div>' +
			'<div id="breaktopup-modal-status" class="breaktopup-result" aria-live="polite"></div>' +
			'</div>'
		);

		var token = modalToken;
		var bodyEl = document.getElementById('breaktopup-modal-body');
		var wrapEl = (bodyEl && bodyEl.querySelector('.breaktopup-pack-modal-wrap')) || bodyEl;
		var statusEl = document.getElementById('breaktopup-modal-status');
		var prodSelect = document.getElementById('bt-attach-product-select');
		var varWrap = document.getElementById('bt-attach-variation-wrap');
		var varSelect = document.getElementById('bt-attach-variation-select');
		var catSelect = document.getElementById('bt-new-pack-cat');
		var statusSelect = document.getElementById('bt-new-pack-status');
		var productTypes = {};

		function loadStoreProducts(term) {
			if (prodSelect) {
				prodSelect.innerHTML = '<option value="">Searching store…</option>';
			}
			ajax('breaktopup_search_wc_products', { term: term || '' }).then(function (resp) {
				if (token !== modalToken) {
					return;
				}
				if (!resp || !resp.success) {
					if (prodSelect) {
						prodSelect.innerHTML = '<option value="">Failed to load store products</option>';
					}
					return;
				}
				var list = (resp.data && Array.isArray(resp.data.products)) ? resp.data.products : [];
				if (catSelect && resp.data && Array.isArray(resp.data.categories)) {
					catSelect.innerHTML = buildCategoryOptions(resp.data.categories);
				}
				if (statusSelect && resp.data && resp.data.default_status) {
					statusSelect.value = resp.data.default_status;
				}
				if (!list.length) {
					prodSelect.innerHTML = '<option value="">No WooCommerce products found — switch to Create New</option>';
					if (varWrap) varWrap.setAttribute('hidden', 'hidden');
					return;
				}
				var opts = '<option value="">— Select a store product —</option>';
				list.forEach(function (p) {
					productTypes[String(p.id)] = p.type;
					var tag = p.type === 'variable' ? 'Variable' : 'Simple';
					var linkNote = p.bt_product_id ? (' [Linked: ' + p.bt_product_id + ']') : (p.bt_game_id ? (' [Game: ' + p.bt_game_id + ']') : '');
					opts += '<option value="' + esc(String(p.id)) + '">#' + esc(String(p.id)) + ' · ' + esc(p.name) + ' (' + tag + (p.price ? ', ৳' + esc(p.price) : '') + ')' + esc(linkNote) + '</option>';
				});
				prodSelect.innerHTML = opts;
			});
		}

		loadStoreProducts('');

		wrapEl.addEventListener('click', function (e) {
			var tabBtn = e.target && e.target.closest ? e.target.closest('.breaktopup-modal-tab-btn') : null;
			if (tabBtn) {
				var targetTab = tabBtn.getAttribute('data-modal-tab');
				Array.prototype.forEach.call(bodyEl.querySelectorAll('.breaktopup-modal-tab-btn'), function (b) {
					var active = b.getAttribute('data-modal-tab') === targetTab;
					b.classList.toggle('is-active', active);
					b.classList.toggle('button-primary', active);
				});
				Array.prototype.forEach.call(bodyEl.querySelectorAll('.breaktopup-modal-pane'), function (pane) {
					var active = pane.getAttribute('data-modal-pane') === targetTab;
					pane.classList.toggle('is-active', active);
					if (active) pane.removeAttribute('hidden');
					else pane.setAttribute('hidden', 'hidden');
				});
				return;
			}
			if (e.target && e.target.id === 'bt-attach-search-btn') {
				loadStoreProducts(inputValue('bt-attach-search'));
				return;
			}
			if (e.target && e.target.id === 'bt-attach-submit-btn') {
				var selProd = prodSelect ? trimValue(prodSelect.value) : '';
				var selType = productTypes[selProd] || 'simple';
				var targetId = selType === 'variable' ? (varSelect ? trimValue(varSelect.value) : '') : selProd;
				if (!selProd || (selType === 'variable' && !targetId)) {
					statusEl.innerHTML = '<div class="notice notice-error inline breaktopup-inline-notice"><p><strong>Select a WooCommerce product' + (selType === 'variable' ? ' and variation' : '') + ' first.</strong></p></div>';
					return;
				}
				var submitBtn = e.target;
				setBusy(submitBtn, 'Attaching…');
				statusEl.innerHTML = loadingHtml('Attaching & adjusting price…');
				ajax('breaktopup_attach_product', {
					bt_product_id: btProductId,
					wc_target_id: targetId,
					keep_price: document.getElementById('bt-attach-keep-price').checked ? '1' : '',
					sync_game_meta: document.getElementById('bt-attach-sync-meta').checked ? '1' : ''
				}).then(function (resp) {
					clearBusy(submitBtn);
					if (resp && resp.success) {
						var d = resp.data || {};
						var msg = extractMessage(resp, 'Attached.');
						var link = d.product_id ? editLink(d.product_id, 'Edit product #' + d.product_id) : '';
						statusEl.innerHTML = '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' + esc(msg) + '</strong> ' + link + '</p></div>';
						showTableBanner(containerId, '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' + esc(msg) + '</strong> ' + link + '</p></div>');
						localProductMap[btProductId.toLowerCase()] = { wc_id: Number(targetId), parent_id: Number(d.product_id || targetId) };
						btn.textContent = 'Linked #' + targetId;
					} else {
						statusEl.innerHTML = renderErrorHtml(resp, 'Attach failed.');
					}
				});
				return;
			}
			if (e.target && e.target.id === 'bt-create-pack-btn') {
				var cBtn = e.target;
				setBusy(cBtn, 'Creating…');
				statusEl.innerHTML = loadingHtml('Creating WooCommerce product…');
				ajax('breaktopup_import_product', {
					product_id: btProductId,
					title: inputValue('bt-new-pack-title'),
					status: statusSelect ? statusSelect.value : 'publish',
					category_id: catSelect ? catSelect.value : '0',
					sideload_image: document.getElementById('bt-new-pack-img').checked ? '1' : ''
				}).then(function (resp) {
					clearBusy(cBtn);
					if (resp && resp.success) {
						var d = resp.data || {};
						var msg = extractMessage(resp, 'Created.');
						var link = d.product_id ? editLink(d.product_id, 'Edit product #' + d.product_id) : '';
						statusEl.innerHTML = '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' + esc(msg) + '</strong> ' + link + '</p></div>';
						showTableBanner(containerId, '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' + esc(msg) + '</strong> ' + link + '</p></div>');
						btn.textContent = 'Imported';
					} else {
						statusEl.innerHTML = renderErrorHtml(resp, 'Product import failed.');
					}
				});
			}
		});

		if (prodSelect) {
			prodSelect.addEventListener('change', function () {
				var id = trimValue(prodSelect.value);
				if (!id || productTypes[id] !== 'variable') {
					if (varWrap) varWrap.setAttribute('hidden', 'hidden');
					return;
				}
				if (varWrap) varWrap.removeAttribute('hidden');
				varSelect.innerHTML = '<option value="">Loading variations…</option>';
				ajax('breaktopup_get_wc_variations', { wc_product_id: id }).then(function (resp) {
					if (token !== modalToken) {
						return;
					}
					if (!resp || !resp.success) {
						varSelect.innerHTML = '<option value="">Could not load variations</option>';
						return;
					}
					var vars = (resp.data && Array.isArray(resp.data.variations)) ? resp.data.variations : [];
					if (!vars.length) {
						varSelect.innerHTML = '<option value="">This variable product has no variations yet</option>';
						return;
					}
					var vopts = '<option value="">— Select variation —</option>';
					vars.forEach(function (v) {
						var linked = v.bt_product_id ? (' [Linked: ' + v.bt_product_id + ']') : '';
						vopts += '<option value="' + esc(String(v.id)) + '">' + esc(v.label) + ' (#' + esc(String(v.id)) + (v.price ? ', ৳' + esc(v.price) : '') + ')' + esc(linked) + '</option>';
					});
					varSelect.innerHTML = vopts;
				});
			});
		}
	}

	function openGameSetupModal(btn) {
		var gameId = trimValue(btn.getAttribute('data-game-id'));
		var gameName = trimValue(btn.getAttribute('data-game-name')) || gameId;
		var sourceResult = btn.closest('.breaktopup-result');
		var containerId = (sourceResult && sourceResult.id) ? sourceResult.id : 'breaktopup-games-result';

		if (!gameId) {
			return;
		}

		openModal(
			'One-Click Game Setup: ' + gameName + ' (' + gameId + ')',
			'<div id="bt-game-modal-loading">' + loadingHtml('Loading packs & store products…') + '</div>' +
			'<div id="bt-game-modal-content" hidden></div>' +
			'<div id="breaktopup-modal-status" class="breaktopup-result" aria-live="polite"></div>'
		);

		var token = modalToken;
		var autoMatchSeq = 0;

		Promise.all([
			ajax('breaktopup_preview_game_match', { game_id: gameId }),
			ajax('breaktopup_search_wc_products', { type: 'variable' })
		]).then(function (results) {
			if (token !== modalToken) {
				return;
			}
			var previewResp = results[0];
			var wcResp = results[1];
			var loadEl = document.getElementById('bt-game-modal-loading');
			var contentEl = document.getElementById('bt-game-modal-content');
			var statusEl = document.getElementById('breaktopup-modal-status');
			if (loadEl) loadEl.setAttribute('hidden', 'hidden');

			if (!previewResp || !previewResp.success) {
				if (statusEl) statusEl.innerHTML = renderErrorHtml(previewResp, 'Could not load game packs.');
				return;
			}

			var gData = previewResp.data || {};
			var packs = Array.isArray(gData.packs) ? gData.packs : [];
			var gameInfo = gData.game || {};
			var existingWcId = gData.existing_wc_id ? Number(gData.existing_wc_id) : 0;
			var wcList = (wcResp && wcResp.success && wcResp.data && Array.isArray(wcResp.data.products)) ? wcResp.data.products : [];
			var cats = (wcResp && wcResp.success && wcResp.data && Array.isArray(wcResp.data.categories)) ? wcResp.data.categories : [];
			var defStatus = (wcResp && wcResp.success && wcResp.data && wcResp.data.default_status) ? wcResp.data.default_status : 'publish';

			var packRowsHtml = '';
			packs.forEach(function (p) {
				packRowsHtml += '<tr>' +
					'<td><input type="checkbox" class="bt-game-pack-check" value="' + esc(p.productId) + '" checked /></td>' +
					'<td><code>' + esc(p.productId) + '</code></td>' +
					'<td><strong>' + esc(p.name) + '</strong></td>' +
					'<td>' + esc(formatMoney(p.price)) + '</td>' +
					'<td>' + (p.sell_price_bdt > 0 ? '৳' + esc(formatDecimal(p.sell_price_bdt, 2)) : '—') + '</td>' +
					'</tr>';
			});

			var wcOptions = '<option value="">— Select existing WooCommerce variable product —</option>';
			wcList.forEach(function (wp) {
				var sel = (existingWcId > 0 && Number(wp.id) === existingWcId) ? ' selected' : '';
				wcOptions += '<option value="' + esc(String(wp.id)) + '"' + sel + '>#' + esc(String(wp.id)) + ' · ' + esc(wp.name) + (wp.bt_game_id ? ' [Game: ' + esc(wp.bt_game_id) + ']' : '') + '</option>';
			});

			var startAttach = existingWcId > 0;
			contentEl.innerHTML =
				'<div class="breaktopup-modal-tabs" role="tablist">' +
					'<button type="button" class="button breaktopup-modal-tab-btn' + (!startAttach ? ' button-primary is-active' : '') + '" data-modal-tab="new">Create New Variable Product (Select Packs)</button>' +
					'<button type="button" class="button breaktopup-modal-tab-btn' + (startAttach ? ' button-primary is-active' : '') + '" data-modal-tab="attach">Attach to Existing Store Product (Auto-Match)</button>' +
				'</div>' +
				'<div class="breaktopup-modal-pane' + (!startAttach ? ' is-active' : '') + '" data-modal-pane="new"' + (startAttach ? ' hidden' : '') + '>' +
					'<div class="breaktopup-modal-grid-2">' +
						'<div class="breaktopup-modal-field"><label for="bt-game-title"><strong>Product Title</strong></label><input type="text" id="bt-game-title" class="widefat" value="' + esc(gameInfo.name || gameName) + '" /></div>' +
						'<div class="breaktopup-modal-field"><label for="bt-game-attr"><strong>Attribute Name</strong></label><input type="text" id="bt-game-attr" class="widefat" value="Pack" /></div>' +
						'<div class="breaktopup-modal-field"><label for="bt-game-status"><strong>Status</strong></label><select id="bt-game-status" class="widefat"><option value="publish"' + (defStatus === 'publish' ? ' selected' : '') + '>Published</option><option value="draft"' + (defStatus === 'draft' ? ' selected' : '') + '>Draft</option></select></div>' +
						'<div class="breaktopup-modal-field"><label for="bt-game-cat"><strong>Category</strong></label><select id="bt-game-cat" class="widefat">' + buildCategoryOptions(cats) + '</select></div>' +
					'</div>' +
					'<div class="breaktopup-modal-checks">' +
						'<label class="breaktopup-inline-check"><input type="checkbox" id="bt-game-img" /> Import game image to Media Library</label>' +
						'<label class="breaktopup-inline-check"><input type="checkbox" id="bt-game-select-all-packs" checked /> Select / deselect all packs (' + packs.length + ')</label>' +
					'</div>' +
					'<div class="breaktopup-table-wrap breaktopup-modal-scroll">' +
						'<table class="widefat striped breaktopup-data-table"><thead><tr><th></th><th>ID</th><th>Pack</th><th>USD</th><th>BDT</th></tr></thead><tbody>' + packRowsHtml + '</tbody></table>' +
					'</div>' +
					'<div class="breaktopup-modal-actions"><button type="button" class="button button-primary" id="bt-game-create-btn">Import Selected Packs</button></div>' +
				'</div>' +
				'<div class="breaktopup-modal-pane' + (startAttach ? ' is-active' : '') + '" data-modal-pane="attach"' + (!startAttach ? ' hidden' : '') + '>' +
					'<div class="breaktopup-modal-field">' +
						'<label for="bt-game-existing-wc"><strong>Select Existing WooCommerce Variable Product</strong></label>' +
						'<select id="bt-game-existing-wc" class="widefat">' + wcOptions + '</select>' +
					'</div>' +
					'<div id="bt-game-automatch-wrap"></div>' +
					'<div class="breaktopup-modal-checks">' +
						'<label class="breaktopup-inline-check"><input type="checkbox" id="bt-game-create-missing" checked /> Auto-create missing variations for unmatched BreakTopup packs</label>' +
						'<label class="breaktopup-inline-check"><input type="checkbox" id="bt-game-keep-prices" /> Keep existing variation prices (do not auto-adjust)</label>' +
					'</div>' +
					'<div class="breaktopup-modal-actions"><button type="button" class="button button-primary" id="bt-game-attach-btn">Attach All &amp; Adjust Prices</button></div>' +
				'</div>';
			contentEl.removeAttribute('hidden');

			var existingSelect = document.getElementById('bt-game-existing-wc');
			var matchWrap = document.getElementById('bt-game-automatch-wrap');

			function renderAutoMatch(wcId) {
				var seq = ++autoMatchSeq;
				if (!wcId) {
					matchWrap.innerHTML = '<p class="breaktopup-muted">Choose a variable product above to auto-match variations.</p>';
					return;
				}
				matchWrap.innerHTML = loadingHtml('Auto-matching variations…');
				ajax('breaktopup_preview_game_match', { game_id: gameId, wc_parent_id: wcId }).then(function (mResp) {
					if (token !== modalToken || seq !== autoMatchSeq) {
						return;
					}
					if (!mResp || !mResp.success) {
						matchWrap.innerHTML = renderErrorHtml(mResp, 'Auto-match failed.');
						return;
					}
					var vars = (mResp.data && Array.isArray(mResp.data.variations)) ? mResp.data.variations : [];
					if (!vars.length) {
						matchWrap.innerHTML = '<p class="breaktopup-muted">No variations on this product yet — enable auto-create below to add all packs.</p>';
						return;
					}
					var rows = '';
					vars.forEach(function (v) {
						var confBadge = v.confidence === 'exact' ? badgeHtml('Exact match', 'success')
							: (v.confidence === 'number' ? badgeHtml('Number match', 'review')
							: (v.confidence === 'partial' ? badgeHtml('Partial', 'awaiting') : badgeHtml('Unmatched', 'unknown')));
						var pOpts = '<option value="">— Skip / Unmapped —</option>';
						packs.forEach(function (p) {
							var sel = (v.matched_product_id && p.productId === v.matched_product_id) ? ' selected' : '';
							pOpts += '<option value="' + esc(p.productId) + '"' + sel + '>' + esc(p.name) + ' (' + esc(p.productId) + ' · $' + esc(formatDecimal(p.price, 4)) + (p.sell_price_bdt > 0 ? ' → ৳' + esc(formatDecimal(p.sell_price_bdt, 2)) : '') + ')</option>';
						});
						rows += '<tr>' +
							'<td><strong>' + esc(v.label) + '</strong> <span class="breaktopup-muted">#' + esc(String(v.variation_id)) + '</span><br><small>' + (v.current_price ? 'Now: ৳' + esc(v.current_price) : 'No price') + '</small></td>' +
							'<td>' + confBadge + '</td>' +
							'<td><select class="widefat bt-var-pack-map" data-variation-id="' + esc(String(v.variation_id)) + '">' + pOpts + '</select></td>' +
							'</tr>';
					});
					matchWrap.innerHTML = '<div class="breaktopup-table-wrap breaktopup-modal-scroll"><table class="widefat striped breaktopup-data-table"><thead><tr><th>WC Variation</th><th>Match</th><th>BreakTopup Pack (auto-adjusts ID &amp; BDT price)</th></tr></thead><tbody>' + rows + '</tbody></table></div>';
				});
			}

			if (existingSelect && existingSelect.value) {
				renderAutoMatch(existingSelect.value);
			} else if (matchWrap) {
				renderAutoMatch('');
			}
			if (existingSelect) {
				existingSelect.addEventListener('change', function () {
					renderAutoMatch(existingSelect.value);
				});
			}

			contentEl.addEventListener('change', function (e) {
				if (e.target && e.target.id === 'bt-game-select-all-packs') {
					var cks = contentEl.querySelectorAll('.bt-game-pack-check');
					Array.prototype.forEach.call(cks, function (ck) { ck.checked = !!e.target.checked; });
				}
			});

			contentEl.addEventListener('click', function (e) {
				var tabBtn = e.target && e.target.closest ? e.target.closest('.breaktopup-modal-tab-btn') : null;
				if (tabBtn) {
					var tTab = tabBtn.getAttribute('data-modal-tab');
					Array.prototype.forEach.call(contentEl.querySelectorAll('.breaktopup-modal-tab-btn'), function (b) {
						var active = b.getAttribute('data-modal-tab') === tTab;
						b.classList.toggle('is-active', active);
						b.classList.toggle('button-primary', active);
					});
					Array.prototype.forEach.call(contentEl.querySelectorAll('.breaktopup-modal-pane'), function (pane) {
						var active = pane.getAttribute('data-modal-pane') === tTab;
						pane.classList.toggle('is-active', active);
						if (active) pane.removeAttribute('hidden');
						else pane.setAttribute('hidden', 'hidden');
					});
					return;
				}
				if (e.target && e.target.id === 'bt-game-create-btn') {
					var selectedPids = [];
					Array.prototype.forEach.call(contentEl.querySelectorAll('.bt-game-pack-check:checked'), function (ck) {
						selectedPids.push(ck.value);
					});
					if (!selectedPids.length) {
						statusEl.innerHTML = '<div class="notice notice-error inline breaktopup-inline-notice"><p><strong>Select at least one pack to import.</strong></p></div>';
						return;
					}
					var cBtn = e.target;
					setBusy(cBtn, 'Importing…');
					statusEl.innerHTML = loadingHtml('Importing selected packs…');
					ajax('breaktopup_import_or_attach_game', {
						game_id: gameId,
						mode: 'new',
						pack_ids: selectedPids,
						title: inputValue('bt-game-title'),
						attribute_name: inputValue('bt-game-attr') || 'Pack',
						status: document.getElementById('bt-game-status').value,
						category_id: document.getElementById('bt-game-cat').value,
						sideload_image: document.getElementById('bt-game-img').checked ? '1' : ''
					}).then(function (resp) {
						clearBusy(cBtn);
						if (resp && resp.success) {
							var d = resp.data || {};
							var msg = extractMessage(resp, 'Imported.');
							var link = d.product_id ? editLink(d.product_id, 'Edit product #' + d.product_id) : '';
							statusEl.innerHTML = '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' + esc(msg) + '</strong> ' + link + '</p></div>';
							showTableBanner(containerId, '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' + esc(msg) + '</strong> ' + link + '</p></div>');
							btn.textContent = 'Imported';
						} else {
							statusEl.innerHTML = renderErrorHtml(resp, 'Game import failed.');
						}
					});
					return;
				}
				if (e.target && e.target.id === 'bt-game-attach-btn') {
					var wcId = existingSelect ? trimValue(existingSelect.value) : '';
					if (!wcId) {
						statusEl.innerHTML = '<div class="notice notice-error inline breaktopup-inline-notice"><p><strong>Select a WooCommerce variable product first.</strong></p></div>';
						return;
					}
					var mappings = [];
					Array.prototype.forEach.call(contentEl.querySelectorAll('.bt-var-pack-map'), function (sel) {
						var vid = trimValue(sel.getAttribute('data-variation-id'));
						var bpid = trimValue(sel.value);
						if (vid && bpid) {
							mappings.push({ variation_id: Number(vid), bt_product_id: bpid });
						}
					});
					var aBtn = e.target;
					setBusy(aBtn, 'Applying…');
					statusEl.innerHTML = loadingHtml('Adjusting variation IDs, pack IDs & prices…');
					ajax('breaktopup_import_or_attach_game', {
						game_id: gameId,
						mode: 'attach',
						wc_parent_id: wcId,
						mappings_json: JSON.stringify(mappings),
						create_missing: document.getElementById('bt-game-create-missing').checked ? '1' : '',
						keep_prices: document.getElementById('bt-game-keep-prices').checked ? '1' : ''
					}).then(function (resp) {
						clearBusy(aBtn);
						if (resp && resp.success) {
							var d = resp.data || {};
							var msg = extractMessage(resp, 'Attached.');
							var link = d.product_id ? editLink(d.product_id, 'Edit product #' + d.product_id) : '';
							statusEl.innerHTML = '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' + esc(msg) + '</strong> ' + link + '</p></div>';
							showTableBanner(containerId, '<div class="notice notice-success inline breaktopup-inline-notice"><p><strong>' + esc(msg) + '</strong> ' + link + '</p></div>');
							btn.textContent = 'Linked #' + wcId;
						} else {
							statusEl.innerHTML = renderErrorHtml(resp, 'Game attach failed.');
						}
					});
				}
			});
		});
	}

	function handleImportAction(btn, kind) {
		if (kind === 'game') {
			openGameSetupModal(btn);
		} else {
			openPackSetupModal(btn);
		}
	}

	/* ---------------------------------------------------------------------
	 * Game detail
	 * ------------------------------------------------------------------ */

	function renderGameDetail(data) {
		var game = (data && data.game && typeof data.game === 'object') ? data.game : null;
		if (!game) {
			return '<div class="notice notice-error inline breaktopup-inline-notice"><p><strong>' +
				esc('Game detail was not returned by the API.') + '</strong></p></div>';
		}

		var id = (game.id !== null && typeof game.id !== 'undefined') ? String(game.id) : '';
		var name = (game.name !== null && typeof game.name !== 'undefined' && String(game.name) !== '') ? String(game.name) : (id || '(unnamed game)');
		var tag = (game.tag !== null && typeof game.tag !== 'undefined') ? String(game.tag).trim() : '';
		var region = (game.region !== null && typeof game.region !== 'undefined' && String(game.region) !== '') ? String(game.region) : '—';
		var delivery = (game.delivery !== null && typeof game.delivery !== 'undefined' && String(game.delivery) !== '') ? String(game.delivery) : '—';
		var userIdLabel = (game.userIdLabel !== null && typeof game.userIdLabel !== 'undefined' && String(game.userIdLabel) !== '') ? String(game.userIdLabel) : 'User ID';
		var maxQuantity = (game.maxQuantity !== null && typeof game.maxQuantity !== 'undefined') ? String(game.maxQuantity) : '—';
		var pricesAt = (game.pricesAt !== null && typeof game.pricesAt !== 'undefined' && String(game.pricesAt) !== '') ? String(game.pricesAt) : '—';
		var isStale = game.stale === true || game.stale === 1 || game.stale === '1' || game.stale === 'yes';
		var imageUrl = (typeof game.image === 'string' && isHttpUrl(game.image)) ? game.image : '';

		var html = '<div class="breaktopup-detail-header">' +
			'<h3>' + esc(name) + '</h3>' +
			(tag !== '' ? badgeHtml(tag, 'review') : '') +
			(isStale ? badgeHtml('Prices stale', 'awaiting') : badgeHtml('Prices fresh', 'success')) +
			' <button type="button" class="button button-small button-primary breaktopup-import-game" data-game-id="' + esc(id) + '" data-game-name="' + esc(name) + '"' + (id === '' ? ' disabled' : '') + '>Setup / Import Game</button>' +
			'</div>';

		html += '<div class="breaktopup-summary-grid">' +
			summaryCard('Game ID', '<code>' + esc(id || '—') + '</code>') +
			summaryCard('Region', esc(region)) +
			summaryCard('Delivery', esc(delivery)) +
			summaryCard('Max quantity', esc(maxQuantity)) +
			summaryCard('pricesAt', esc(pricesAt)) +
			summaryCard('stale', isStale ? badgeHtml('true', 'awaiting') : badgeHtml('false', 'success')) +
			'</div>';

		html += '<div class="breaktopup-detail-section"><h4>Player fields &amp; flags</h4><div class="breaktopup-flag-grid">' +
			summaryCard('Requires User ID', badgeHtml(game.requiresUserId ? 'Yes' : 'No', game.requiresUserId ? 'success' : 'unknown')) +
			summaryCard('Requires Zone / Server', badgeHtml(game.requiresZoneId ? 'Yes' : 'No', game.requiresZoneId ? 'success' : 'unknown')) +
			summaryCard('Requires Character Name', badgeHtml(game.requiresCharName ? 'Yes' : 'No', game.requiresCharName ? 'success' : 'unknown')) +
			summaryCard('Requires Player Email', badgeHtml(game.requiresPlayerEmail ? 'Yes' : 'No', game.requiresPlayerEmail ? 'success' : 'unknown')) +
			summaryCard('User ID label', esc(userIdLabel)) +
			(imageUrl ? summaryCard('Image URL', '<a href="' + esc(imageUrl) + '" target="_blank" rel="noopener noreferrer">Open image</a>') : '') +
			'</div></div>';

		// Packs table.
		var packs = Array.isArray(game.packs) ? game.packs : [];
		html += '<div class="breaktopup-detail-section"><h4>Packs (' + packs.length + ')</h4>';
		if (packs.length) {
			html += '<div class="breaktopup-table-wrap"><table class="widefat striped breaktopup-data-table breaktopup-packs-table"><thead><tr>' +
				'<th>Product ID</th><th>Pack ID</th><th>Name</th><th>Price (USD)</th><th>Action</th>' +
				'</tr></thead><tbody>';
			packs.forEach(function (rawPack) {
				var pack = (rawPack && typeof rawPack === 'object') ? rawPack : {};
				var productId = (pack.productId !== null && typeof pack.productId !== 'undefined') ? String(pack.productId) : '';
				var packId = (pack.id !== null && typeof pack.id !== 'undefined') ? String(pack.id) : '';
				var packName = (pack.name !== null && typeof pack.name !== 'undefined' && String(pack.name) !== '') ? String(pack.name) : '(unnamed pack)';
				var packTag = (pack.tag !== null && typeof pack.tag !== 'undefined') ? String(pack.tag).trim() : '';
				var price = formatMoney(pack.price);
				var disabled = productId === '' ? ' disabled' : '';
				html += '<tr>' +
					'<td><code>' + esc(productId || '—') + '</code></td>' +
					'<td><code>' + esc(packId || '—') + '</code></td>' +
					'<td><strong>' + esc(packName) + '</strong>' + (packTag !== '' ? ' ' + badgeHtml(packTag, 'review') : '') + '</td>' +
					'<td>' + esc(price) + '</td>' +
					'<td><button type="button" class="button button-small button-primary breaktopup-import-product" data-product-id="' + esc(productId) + '" data-product-name="' + esc(packName) + '" data-game-id="' + esc(id) + '" data-usd-price="' + esc(pack.price != null ? String(pack.price) : '') + '"' + disabled + '>Import / Link Pack</button></td>' +
					'</tr>';
			});
			html += '</tbody></table></div>';
		} else {
			html += '<p class="breaktopup-muted">No packs listed for this game.</p>';
		}
		html += '</div>';

		// Servers.
		var servers = Array.isArray(game.servers) ? game.servers : [];
		html += '<div class="breaktopup-detail-section"><h4>Servers (' + servers.length + ')</h4>';
		if (servers.length) {
			html += '<ul class="breaktopup-chip-list">';
			servers.forEach(function (rawServer) {
				var server = (rawServer && typeof rawServer === 'object') ? rawServer : { value: rawServer };
				var sValue = hasOwn(server, 'value') ? String(server.value) : '';
				var sLabel = hasOwn(server, 'label') ? String(server.label) : sValue;
				html += '<li><code>' + esc(sValue) + '</code> <span>' + esc(sLabel) + '</span></li>';
			});
			html += '</ul>';
		} else {
			html += '<p class="breaktopup-muted">No server choices returned for this game.</p>';
		}
		html += '</div>';

		return html;
	}

	function handleGameDetail(btn) {
		var target = document.getElementById('breaktopup-game-detail-result');
		var gameId = trimValue(btn.getAttribute('data-game-id'));
		if (gameId === '') {
			gameId = inputValue('breaktopup-game-id-input');
		} else {
			var input = document.getElementById('breaktopup-game-id-input');
			if (input) {
				input.value = gameId;
			}
		}
		if (gameId === '') {
			if (target) {
				target.innerHTML = '<div class="notice notice-error inline breaktopup-inline-notice"><p><strong>' +
					esc('Enter a Game ID or choose Detail from the loaded games table.') + '</strong></p></div>';
			}
			return;
		}

		setBusy(btn, 'Loading…');
		if (target) {
			target.innerHTML = loadingHtml('Loading game detail…');
		}
		ajax('breaktopup_game_detail', { game_id: gameId }).then(function (resp) {
			clearBusy(btn);
			if (!target) {
				return;
			}
			if (resp && resp.success) {
				target.innerHTML = renderGameDetail((resp.data && typeof resp.data === 'object') ? resp.data : {});
			} else {
				target.innerHTML = renderErrorHtml(resp, 'Could not load game detail.');
			}
		});
	}

	/* ---------------------------------------------------------------------
	 * Name Check tools
	 * ------------------------------------------------------------------ */

	function renderQuota(quota) {
		if (!quota || typeof quota !== 'object') {
			return '';
		}
		var items = '';
		if (hasOwn(quota, 'levelName') && String(quota.levelName) !== '') {
			items += '<span class="breaktopup-quota-item"><span class="breaktopup-quota-label">Level</span> <strong>' + esc(quota.levelName) + '</strong></span>';
		} else if (hasOwn(quota, 'level')) {
			items += '<span class="breaktopup-quota-item"><span class="breaktopup-quota-label">Level</span> <strong>' + esc(quota.level) + '</strong></span>';
		}
		if (hasOwn(quota, 'dailyLimit')) {
			items += '<span class="breaktopup-quota-item"><span class="breaktopup-quota-label">Daily limit</span> <strong>' + esc(formatScalar(quota.dailyLimit)) + '</strong></span>';
		}
		if (hasOwn(quota, 'usedToday')) {
			items += '<span class="breaktopup-quota-item"><span class="breaktopup-quota-label">Used today</span> <strong>' + esc(formatScalar(quota.usedToday)) + '</strong></span>';
		}
		if (hasOwn(quota, 'remainingToday')) {
			items += '<span class="breaktopup-quota-item"><span class="breaktopup-quota-label">Remaining today</span> <strong>' + esc(formatScalar(quota.remainingToday)) + '</strong></span>';
		}
		if (items === '') {
			return '';
		}
		return '<div class="breaktopup-quota"><span class="breaktopup-quota-title">Daily quota</span><div class="breaktopup-quota-items">' + items + '</div></div>';
	}

	function renderNamecheckResult(data) {
		if (!data || typeof data !== 'object' || Array.isArray(data)) {
			return '<div class="breaktopup-result-card"><pre class="breaktopup-json">' + esc(safeJson(data)) + '</pre></div>';
		}

		var hasFound = hasOwn(data, 'found') && typeof data.found === 'boolean';
		var found = hasFound ? data.found : null;
		var username = (hasOwn(data, 'username') && data.username !== null && typeof data.username !== 'undefined')
			? String(data.username)
			: '';
		var unavailable = data.unavailable === true;
		var warningTone = unavailable || found === false || data.success === false;
		var tone = warningTone ? 'warning' : 'success';
		var fallbackMessage = found === true
			? 'Player found.'
			: (found === false ? 'Player not found.' : 'Name-check result');

		var html = '<div class="breaktopup-result-card breaktopup-result-card--' + tone + '">';
		html += '<div class="breaktopup-result-head">' +
			'<div class="breaktopup-result-title">' + esc(data.message ? String(data.message) : fallbackMessage) + '</div>' +
			'<div class="breaktopup-result-badges">';
		if (found === true) {
			html += badgeHtml('Found', 'success');
		} else if (found === false) {
			html += badgeHtml('Not found', 'failed');
		}
		if (unavailable) {
			html += badgeHtml('Lookup unavailable', 'awaiting');
		}
		html += '</div></div>';

		if (username !== '') {
			html += '<div class="breaktopup-nc-username' + (found === true ? ' breaktopup-nc-found' : '') + '">' +
				'<span class="breaktopup-nc-label">Username</span>' +
				'<strong class="breaktopup-nc-username-value">' + esc(username) + '</strong>' +
				'</div>';
		} else if (found === true) {
			html += '<div class="breaktopup-nc-username breaktopup-nc-found">' +
				'<span class="breaktopup-nc-label">Result</span>' +
				'<strong class="breaktopup-nc-username-value">Player found</strong>' +
				'</div>';
		}

		html += renderQuota(data.quota);

		var handled = {
			message: true, success: true, found: true, username: true, unavailable: true,
			quota: true, fields: true, games: true, servers: true, products: true, levels: true
		};

		// Required fields array.
		if (Array.isArray(data.fields)) {
			html += '<div class="breaktopup-detail-section"><h4>Required fields</h4>';
			if (data.fields.length) {
				html += '<div class="breaktopup-chip-list">';
				data.fields.forEach(function (field) {
					if (field !== null && typeof field === 'object') {
						html += '<span class="breaktopup-chip"><code>' + esc(safeJson(field)) + '</code></span>';
					} else {
						html += '<span class="breaktopup-chip"><code>' + esc(formatScalar(field)) + '</code></span>';
					}
				});
				html += '</div>';
			} else {
				html += '<p class="breaktopup-muted">No required fields listed.</p>';
			}
			html += '</div>';
		}

		// Games list.
		if (Array.isArray(data.games)) {
			html += '<div class="breaktopup-detail-section"><h4>Games (' + data.games.length + ')</h4>';
			if (data.games.length) {
				html += '<div class="breaktopup-table-wrap"><table class="widefat striped breaktopup-data-table"><thead><tr><th>Game ID</th><th>Name</th></tr></thead><tbody>';
				data.games.forEach(function (rawGame) {
					var game = (rawGame && typeof rawGame === 'object') ? rawGame : { id: rawGame };
					html += '<tr><td><code>' + esc(hasOwn(game, 'id') ? game.id : '—') + '</code></td><td>' + esc(hasOwn(game, 'name') ? game.name : '—') + '</td></tr>';
				});
				html += '</tbody></table></div>';
			} else {
				html += '<p class="breaktopup-muted">No games returned.</p>';
			}
			html += '</div>';
		}

		// Servers list.
		if (Array.isArray(data.servers)) {
			html += '<div class="breaktopup-detail-section"><h4>Servers (' + data.servers.length + ')</h4>';
			if (data.servers.length) {
				html += '<div class="breaktopup-table-wrap"><table class="widefat striped breaktopup-data-table"><thead><tr><th>Value</th><th>Label</th></tr></thead><tbody>';
				data.servers.forEach(function (rawServer) {
					var server = (rawServer && typeof rawServer === 'object') ? rawServer : { value: rawServer, label: rawServer };
					html += '<tr><td><code>' + esc(hasOwn(server, 'value') ? server.value : '—') + '</code></td><td>' + esc(hasOwn(server, 'label') ? server.label : '—') + '</td></tr>';
				});
				html += '</tbody></table></div>';
			} else {
				html += '<p class="breaktopup-muted">No server choices returned.</p>';
			}
			html += '</div>';
		}

		// MLBB double-diamonds products.
		if (Array.isArray(data.products)) {
			html += '<div class="breaktopup-detail-section"><h4>First-top-up bonus packs (' + data.products.length + ')</h4>';
			if (data.products.length) {
				html += '<div class="breaktopup-table-wrap"><table class="widefat striped breaktopup-data-table"><thead><tr><th>Pack</th><th>SKU</th><th>Available</th></tr></thead><tbody>';
				data.products.forEach(function (rawProduct) {
					var product = (rawProduct && typeof rawProduct === 'object') ? rawProduct : {};
					var title = hasOwn(product, 'title') ? product.title : (hasOwn(product, 'name') ? product.name : '—');
					var sku = hasOwn(product, 'sku') ? product.sku : '—';
					var available = product.available === true;
					var badge = hasOwn(product, 'available')
						? badgeHtml(available ? 'Available' : 'Not available', available ? 'success' : 'failed')
						: badgeHtml('Unknown', 'unknown');
					html += '<tr><td><strong>' + esc(title) + '</strong></td><td><code>' + esc(sku) + '</code></td><td>' + badge + '</td></tr>';
				});
				html += '</tbody></table></div>';
			} else {
				html += '<p class="breaktopup-muted">No product availability returned.</p>';
			}
			html += '</div>';
		}

		// Levels list (status response).
		if (Array.isArray(data.levels)) {
			html += '<div class="breaktopup-detail-section"><h4>Available levels (' + data.levels.length + ')</h4>';
			if (data.levels.length) {
				html += '<div class="breaktopup-table-wrap"><table class="widefat striped breaktopup-data-table"><thead><tr><th>Level</th><th>Name</th><th>Daily limit</th><th>Price (USD)</th><th>Days</th></tr></thead><tbody>';
				data.levels.forEach(function (rawLevel) {
					var level = (rawLevel && typeof rawLevel === 'object') ? rawLevel : {};
					html += '<tr>' +
						'<td><code>' + esc(hasOwn(level, 'level') ? level.level : '—') + '</code></td>' +
						'<td>' + esc(hasOwn(level, 'name') ? level.name : '—') + '</td>' +
						'<td>' + esc(hasOwn(level, 'dailyLimit') ? formatScalar(level.dailyLimit) : '—') + '</td>' +
						'<td>' + esc(hasOwn(level, 'price') ? formatMoney(level.price) : '—') + '</td>' +
						'<td>' + esc(hasOwn(level, 'days') ? formatScalar(level.days) : '—') + '</td>' +
						'</tr>';
				});
				html += '</tbody></table></div>';
			} else {
				html += '<p class="breaktopup-muted">No levels returned.</p>';
			}
			html += '</div>';
		}

		// Remaining scalar fields.
		var scalarRows = '';
		Object.keys(data).forEach(function (key) {
			if (handled[key]) {
				return;
			}
			var value = data[key];
			if (value !== null && typeof value === 'object') {
				return;
			}
			scalarRows += '<tr><th scope="row"><code>' + esc(key) + '</code></th><td>' + esc(formatScalar(value)) + '</td></tr>';
		});
		if (scalarRows !== '') {
			html += '<table class="widefat striped breaktopup-status-table breaktopup-nc-summary"><tbody>' + scalarRows + '</tbody></table>';
		}

		html += '<details class="breaktopup-json-details"><summary>Raw JSON response</summary><pre class="breaktopup-json">' + esc(safeJson(data)) + '</pre></details>';
		html += '</div>';
		return html;
	}

	function showNamecheckError(message) {
		setById('breaktopup-namecheck-result',
			'<div class="notice notice-error inline breaktopup-inline-notice"><p><strong>' + esc(message) + '</strong></p></div>');
	}

	function handleNamecheckClick(btn) {
		if (ncBusy || !btn) {
			return;
		}

		var action = '';
		var data = {};
		var busyLabel = 'Checking…';
		var missing = '';

		if (btn.classList.contains('breaktopup-nc-status')) {
			action = 'breaktopup_namecheck_status';
		} else if (btn.classList.contains('breaktopup-nc-games')) {
			action = 'breaktopup_namecheck_games';
		} else if (btn.classList.contains('breaktopup-nc-fields')) {
			action = 'breaktopup_namecheck_fields';
			var fieldsGame = inputValue('breaktopup-nc-fields-game');
			if (fieldsGame === '') {
				missing = 'Enter a Game ID to look up its required fields.';
			} else {
				data = { game: fieldsGame };
			}
		} else if (btn.classList.contains('breaktopup-nc-servers')) {
			action = 'breaktopup_namecheck_servers';
			var serversGame = inputValue('breaktopup-nc-servers-game');
			if (serversGame === '') {
				missing = 'Enter a Game ID to look up its servers.';
			} else {
				data = { game: serversGame };
			}
		} else if (btn.classList.contains('breaktopup-nc-validate')) {
			action = 'breaktopup_namecheck_validate';
			var vGame = inputValue('breaktopup-nc-game');
			var vUser = inputValue('breaktopup-nc-validate-userid');
			if (vGame === '' || vUser === '') {
				missing = 'Enter both Game ID and User ID to validate a player.';
			} else {
				data = {
					game: vGame,
					userid: vUser,
					zoneid: inputValue('breaktopup-nc-validate-zoneid'),
					charname: inputValue('breaktopup-nc-validate-charname')
				};
			}
		} else if (btn.classList.contains('breaktopup-nc-mlbb-region')) {
			action = 'breaktopup_namecheck_mlbb_region';
			var rUser = inputValue('breaktopup-nc-mlbb-region-userid');
			var rZone = inputValue('breaktopup-nc-mlbb-region-zoneid');
			if (rUser === '' || rZone === '') {
				missing = 'Enter both User ID and Zone ID for MLBB region lookup.';
			} else {
				data = { userid: rUser, zoneid: rZone };
			}
		} else if (btn.classList.contains('breaktopup-nc-mlbb-double')) {
			action = 'breaktopup_namecheck_mlbb_double_diamonds';
			var dUser = inputValue('breaktopup-nc-mlbb-double-userid');
			var dZone = inputValue('breaktopup-nc-mlbb-double-zoneid');
			if (dUser === '' || dZone === '') {
				missing = 'Enter both User ID and Zone ID for MLBB double-diamonds lookup.';
			} else {
				data = { userid: dUser, zoneid: dZone };
			}
		} else if (btn.classList.contains('breaktopup-nc-roblox')) {
			action = 'breaktopup_namecheck_roblox';
			var robloxUser = inputValue('breaktopup-nc-roblox-username');
			if (robloxUser === '') {
				missing = 'Enter a Roblox username.';
			} else {
				data = { username: robloxUser };
			}
		} else if (btn.classList.contains('breaktopup-nc-buy')) {
			var levelEl = document.getElementById('breaktopup-nc-buy-level');
			var level = levelEl ? trimValue(levelEl.value) : '2';
			if (!level) {
				level = '2';
			}
			if (!window.confirm('Buy name-check level ' + level + '? This spends wallet balance from your BreakTopup wallet.')) {
				return;
			}
			action = 'breaktopup_namecheck_buy';
			data = { level: level, confirm: '1' };
			busyLabel = 'Buying…';
		} else {
			return;
		}

		if (missing !== '') {
			showNamecheckError(missing);
			return;
		}

		ncBusy = true;
		setBusy(btn, busyLabel);
		setById('breaktopup-namecheck-result', loadingHtml(busyLabel));

		ajax(action, data).then(function (resp) {
			ncBusy = false;
			clearBusy(btn);
			if (resp && resp.success) {
				setById('breaktopup-namecheck-result', renderNamecheckResult(resp.data));
			} else {
				setById('breaktopup-namecheck-result', renderErrorHtml(resp, 'Name-check request failed.'));
			}
		}).catch(function () {
			ncBusy = false;
			clearBusy(btn);
			setById('breaktopup-namecheck-result',
				'<div class="notice notice-error inline breaktopup-inline-notice"><p><strong>Name-check request failed. Please try again.</strong></p></div>');
		});
	}

	/* ---------------------------------------------------------------------
	 * Order meta box actions
	 * ------------------------------------------------------------------ */

	var ORDER_ACTIONS = {
		check: {
			action: 'breaktopup_check_item_status',
			label: 'Working…',
			confirm: null
		},
		retry: {
			action: 'breaktopup_retry_item',
			label: 'Working…',
			confirm: 'Retry this BreakTopup item? This may spend wallet balance if a new orderid is issued.'
		},
		submit: {
			action: 'breaktopup_submit_item_now',
			label: 'Working…',
			confirm: 'Submit this order item to BreakTopup now? This can spend wallet balance.'
		},
		approve: {
			action: 'breaktopup_approve_repriced',
			label: 'Working…',
			confirm: 'Approve the updated price and retry this item? This can spend wallet balance.'
		},
		mark_failed: {
			action: 'breaktopup_mark_failed',
			label: 'Working…',
			confirm: 'Mark this item as failed? This does not automatically refund the customer.'
		}
	};

	function findOrderStatusSpan(btn) {
		var node = btn.parentElement;
		for (var depth = 0; node && node !== document.body && depth < 6; depth++, node = node.parentElement) {
			var candidate = node.querySelector('.breaktopup-order-action-status');
			if (candidate) {
				return candidate;
			}
		}
		var span = document.createElement('span');
		span.className = 'breaktopup-order-action-status';
		span.setAttribute('role', 'status');
		if (btn.parentNode) {
			btn.parentNode.insertBefore(span, btn.nextSibling);
		}
		return span;
	}

	function setOrderStatus(span, message, state) {
		if (!span) {
			return;
		}
		span.classList.remove('is-working', 'is-success', 'is-error');
		if (state) {
			span.classList.add('is-' + state);
		}
		span.textContent = message || '';
	}

	function handleOrderAction(btn) {
		if (!btn || btn.disabled) {
			return;
		}
		var actionKey = trimValue(btn.getAttribute('data-action'));
		var cfg = hasOwn(ORDER_ACTIONS, actionKey) ? ORDER_ACTIONS[actionKey] : null;
		var statusSpan = findOrderStatusSpan(btn);

		if (!cfg) {
			setOrderStatus(statusSpan, 'Unknown order action.', 'error');
			return;
		}

		if (cfg.confirm && !window.confirm(cfg.confirm)) {
			return;
		}

		var admin = getOrderAdmin();
		if (!admin || !admin.ajaxUrl || !admin.nonce) {
			setOrderStatus(statusSpan, 'Order action endpoint is not configured. Reload the order screen and try again.', 'error');
			return;
		}

		var orderId = trimValue(btn.getAttribute('data-order-id'));
		var itemId = trimValue(btn.getAttribute('data-item-id'));
		if (orderId === '' || itemId === '') {
			setOrderStatus(statusSpan, 'Missing order ID or item ID for this action.', 'error');
			return;
		}

		setBusy(btn, cfg.label);
		setOrderStatus(statusSpan, 'Working…', 'working');

		var fd = new FormData();
		fd.append('action', cfg.action);
		fd.append('nonce', admin.nonce);
		fd.append('order_id', orderId);
		fd.append('item_id', itemId);

		postFormData(admin.ajaxUrl, fd).then(function (resp) {
			if (resp && resp.success) {
				var msg = extractMessage(resp, 'Done.');
				setOrderStatus(statusSpan, msg, 'success');
				btn.textContent = 'Done';
				btn.disabled = true;
				btn.removeAttribute('aria-busy');
				window.setTimeout(function () {
					window.location.reload();
				}, 600);
			} else {
				var errMsg = extractMessage(resp, 'Order action failed.');
				clearBusy(btn);
				setOrderStatus(statusSpan, errMsg, 'error');
			}
		}).catch(function () {
			clearBusy(btn);
			setOrderStatus(statusSpan, 'Request failed. Please try again.', 'error');
		});
	}

	function init() {
		if (initialized) {
			return;
		}
		initialized = true;

		initTabs();

		document.addEventListener('click', function (event) {
			var target = event.target;
			if (!target || !target.closest) {
				return;
			}

			var tab = target.closest('[data-tab]');
			if (tab && handleTabClick(event, tab)) {
				return;
			}

			var copyBtn = target.closest('.breaktopup-copy');
			if (copyBtn) {
				handleCopyClick(event, copyBtn);
				return;
			}

			var testBtn = target.closest('.breaktopup-test-connection');
			if (testBtn) {
				event.preventDefault();
				handleTestConnection(testBtn);
				return;
			}

			var loadGamesBtn = target.closest('.breaktopup-load-games');
			if (loadGamesBtn) {
				event.preventDefault();
				handleLoadGames(loadGamesBtn);
				return;
			}

			var bulkBtn = target.closest('.breaktopup-bulk-import');
			if (bulkBtn) {
				event.preventDefault();
				handleBulkImport(bulkBtn);
				return;
			}

			var importGameBtn = target.closest('.breaktopup-import-game');
			if (importGameBtn) {
				event.preventDefault();
				handleImportAction(importGameBtn, 'game');
				return;
			}

			var importProductBtn = target.closest('.breaktopup-import-product');
			if (importProductBtn) {
				event.preventDefault();
				handleImportAction(importProductBtn, 'product');
				return;
			}

			var loadProductsBtn = target.closest('.breaktopup-load-products');
			if (loadProductsBtn) {
				event.preventDefault();
				handleLoadProducts(loadProductsBtn);
				return;
			}

			var detailBtn = target.closest('.breaktopup-game-detail');
			if (detailBtn) {
				event.preventDefault();
				handleGameDetail(detailBtn);
				return;
			}

			var syncBtn = target.closest('.breaktopup-sync-prices');
			if (syncBtn) {
				event.preventDefault();
				handleSyncAction(syncBtn, 'breaktopup_sync_prices', 'Syncing…');
				return;
			}

			var recalcBtn = target.closest('.breaktopup-recalculate-prices');
			if (recalcBtn) {
				event.preventDefault();
				handleSyncAction(recalcBtn, 'breaktopup_recalculate_prices', 'Recalculating…');
				return;
			}

			var ncBtn = target.closest('.breaktopup-nc-tool, .breaktopup-nc-status, .breaktopup-nc-games, .breaktopup-nc-fields, .breaktopup-nc-servers, .breaktopup-nc-validate, .breaktopup-nc-mlbb-region, .breaktopup-nc-mlbb-double, .breaktopup-nc-roblox, .breaktopup-nc-buy');
			if (ncBtn) {
				event.preventDefault();
				handleNamecheckClick(ncBtn);
				return;
			}

			var orderBtn = target.closest('.breaktopup-order-action');
			if (orderBtn) {
				event.preventDefault();
				handleOrderAction(orderBtn);
				return;
			}
		});

		document.addEventListener('input', function (event) {
			var target = event.target;
			if (!target || !target.classList || !target.classList.contains('breaktopup-table-filter')) {
				return;
			}
			var q = trimValue(target.value).toLowerCase();
			var tableClass = trimValue(target.getAttribute('data-table-target'));
			var table = tableClass ? document.querySelector('.' + tableClass) : null;
			if (!table) {
				return;
			}
			Array.prototype.forEach.call(table.querySelectorAll('tbody tr'), function (tr) {
				var hay = tr.getAttribute('data-filter-text') || '';
				tr.style.display = (!q || hay.indexOf(q) !== -1) ? '' : 'none';
			});
		});

		document.addEventListener('change', function (event) {
			var target = event.target;
			if (!target) {
				return;
			}
			if (target.classList && target.classList.contains('breaktopup-games-select-all')) {
				var wrap = target.closest('.breaktopup-table-wrap') || target.closest('.breaktopup-result') || document;
				var checks = wrap.querySelectorAll('.breaktopup-game-check');
				Array.prototype.forEach.call(checks, function (check) {
					check.checked = !!target.checked;
				});
				return;
			}
			if (target.id === 'breaktopup-enable-namecheck-tools') {
				var fieldset = document.getElementById('breaktopup-namecheck-tools');
				var note = document.getElementById('breaktopup-nc-disabled-note');
				if (fieldset) {
					fieldset.disabled = !target.checked;
				}
				if (note) {
					if (target.checked) {
						note.setAttribute('hidden', 'hidden');
					} else {
						note.removeAttribute('hidden');
					}
				}
			}
		});

		document.addEventListener('keydown', function (event) {
			if (event.key !== 'Enter') {
				return;
			}
			var target = event.target;
			if (!target || !target.id) {
				return;
			}
			if (target.id === 'breaktopup-game-id-input') {
				event.preventDefault();
				var detailBtn = document.querySelector('.breaktopup-game-detail:not([data-game-id])');
				if (detailBtn) {
					handleGameDetail(detailBtn);
				}
				return;
			}
			if (target.id.indexOf('breaktopup-nc-') === 0) {
				// Keep Enter in name-check tool inputs from submitting the settings form.
				event.preventDefault();
			}
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();

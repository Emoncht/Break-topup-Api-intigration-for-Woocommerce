/* BreakTopup frontend player check. Vanilla JS, no dependencies. */
(function () {
	'use strict';

	if (window.__breaktopupFrontendJsLoaded) {
		return;
	}
	window.__breaktopupFrontendJsLoaded = true;

	function findResult(btn) {
		var wrapper = btn.closest ? btn.closest('.breaktopup-fields') : null;
		if (wrapper) {
			var inside = wrapper.querySelector('.breaktopup-check-player-result');
			if (inside) {
				return inside;
			}
		}
		return btn.parentNode ? btn.parentNode.querySelector('.breaktopup-check-player-result') : null;
	}

	function setResult(el, state, message) {
		if (!el) {
			return;
		}
		el.textContent = message || '';
		el.className = 'breaktopup-check-player-result' + (state ? ' is-' + state : '');
	}

	function fieldValue(form, name) {
		var el = (form && form.elements && form.elements[name]) ? form.elements[name] : null;
		if (!el) {
			return '';
		}
		return String(el.value == null ? '' : el.value).trim();
	}

	function handleClick(event) {
		var btn = event.target && event.target.closest ? event.target.closest('.breaktopup-check-player-btn') : null;
		if (!btn) {
			return;
		}
		event.preventDefault();

		if (btn.disabled || btn.getAttribute('data-bt-busy') === '1') {
			return;
		}

		var result = findResult(btn);
		var cfg = window.BreaktopupFrontend || {};
		var ajaxUrl = cfg.ajaxUrl || '';
		if (!ajaxUrl) {
			setResult(result, 'error', 'Player check is temporarily unavailable. You can still add the item to your cart and continue.');
			return;
		}

		var form = btn.closest('form') || document;
		var userid = fieldValue(form, 'breaktopup_userid');
		var zoneid = fieldValue(form, 'breaktopup_zoneid');
		var charname = fieldValue(form, 'breaktopup_charname');

		if (!userid) {
			setResult(result, 'error', 'Please enter your player ID first.');
			var input = (form && form.elements && form.elements.breaktopup_userid) ? form.elements.breaktopup_userid : null;
			if (input && input.focus) {
				input.focus();
			}
			return;
		}

		var body = new FormData();
		body.append('action', 'breaktopup_check_player');
		body.append('nonce', btn.getAttribute('data-nonce') || '');
		body.append('productId', btn.getAttribute('data-product-id') || '');
		body.append('userid', userid);
		if (zoneid) {
			body.append('zoneid', zoneid);
		}
		if (charname) {
			body.append('charname', charname);
		}

		var originalText = btn.textContent;
		btn.disabled = true;
		btn.setAttribute('data-bt-busy', '1');
		btn.setAttribute('aria-busy', 'true');
		btn.textContent = 'Checking...';
		setResult(result, 'loading', 'Checking player...');

		fetch(ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		})
			.then(function (response) {
				return response.json().catch(function () {
					return {
						success: false,
						data: { message: 'Player check is temporarily unavailable. You can still add the item to your cart and continue.' }
					};
				});
			})
			.then(function (json) {
				var data = json && json.data && typeof json.data === 'object' ? json.data : {};
				if (json && json.success) {
					if (data.unavailable || data.available === false) {
						setResult(result, 'warning', data.message || 'Player lookup is not available for this game. Double-check the ID before ordering.');
					} else if (data.found) {
						var foundMsg = 'Player found: ' + (data.username || '');
						if (data.message && data.message !== 'Player found') {
							foundMsg += ' — ' + data.message;
						}
						setResult(result, 'success', foundMsg);
					} else {
						setResult(result, 'error', data.message || 'Player not found — please check the ID and try again.');
					}
				} else {
					setResult(result, 'error', data.message || 'Player check is temporarily unavailable. You can still add the item to your cart and continue.');
				}
			})
			.catch(function () {
				setResult(result, 'error', 'Player check is temporarily unavailable. You can still add the item to your cart and continue.');
			})
			.then(function () {
				btn.disabled = false;
				btn.removeAttribute('data-bt-busy');
				btn.removeAttribute('aria-busy');
				btn.textContent = originalText;
			});
	}

	function bindVariationSync() {
		if (!window.jQuery) {
			return;
		}
		var $ = window.jQuery;
		$('form.variations_form').each(function () {
			var $form = $(this);
			var formEl = this;
			var btn = formEl.querySelector('.breaktopup-check-player-btn');
			var qty = formEl.querySelector('input.qty');
			var origPid = btn ? (btn.getAttribute('data-product-id') || '') : '';
			var origMax = qty ? qty.getAttribute('max') : null;

			$form.on('found_variation', function (_evt, variation) {
				if (!variation || typeof variation !== 'object') {
					return;
				}
				if (btn) {
					if (variation.bt_product_id) {
						btn.setAttribute('data-product-id', String(variation.bt_product_id));
					} else {
						btn.setAttribute('data-product-id', origPid);
					}
				}
				if (qty) {
					if (variation.bt_max_quantity) {
						qty.setAttribute('max', String(variation.bt_max_quantity));
						var val = parseInt(qty.value, 10);
						if (val > variation.bt_max_quantity) {
							qty.value = String(variation.bt_max_quantity);
						}
					} else if (origMax !== null && origMax !== '') {
						qty.setAttribute('max', origMax);
					} else {
						qty.removeAttribute('max');
					}
				}
			});

			$form.on('reset_data', function () {
				if (btn && origPid) {
					btn.setAttribute('data-product-id', origPid);
				}
				if (qty) {
					if (origMax !== null && origMax !== '') {
						qty.setAttribute('max', origMax);
					} else {
						qty.removeAttribute('max');
					}
				}
			});
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			document.addEventListener('click', handleClick);
			bindVariationSync();
		});
	} else {
		document.addEventListener('click', handleClick);
		bindVariationSync();
	}
})();

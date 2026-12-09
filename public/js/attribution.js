(function () {
	'use strict';

	var COOKIE = 'wpfv_attribution';
	var DAYS = 90;
	var classifier = window.WPFVAttributionClassifier;
	var UTM_KEYS = classifier.UTM_KEYS;
	var CLICK_IDS = classifier.CLICK_IDS;
	var ATTRIBUTION_KEYS = UTM_KEYS.concat(['utm_channel', 'normalized_source', 'attribution_method']);

	function readCookie() {
		var match = document.cookie.match(new RegExp('(?:^|; )' + COOKIE + '=([^;]*)'));
		if (!match) { return {}; }
		try { return JSON.parse(decodeURIComponent(match[1])) || {}; } catch (e) { return {}; }
	}

	function writeCookie(value) {
		var expires = new Date(Date.now() + DAYS * 86400000).toUTCString();
		document.cookie = COOKIE + '=' + encodeURIComponent(JSON.stringify(value)) + '; expires=' + expires + '; path=/; SameSite=Lax';
	}

	function currentCampaign() {
		var config = window.wpFormVault.attribution || {};
		return classifier.classify({
			search: window.location.search,
			referrer: document.referrer || '',
			currentHost: window.location.hostname,
			sources: config.sources || {}
		});
	}

	function resolveAttribution() {
		var data = readCookie();
		var campaign = currentCampaign();
		var config = window.wpFormVault.attribution || {};
		if (!data.landing_url) {
			data.landing_url = window.location.href;
			data.landing_referrer = document.referrer || '';
		}
		data = classifier.merge(data, campaign, config.sources || {});
		writeCookie(data);
		return data;
	}

	function hidden(form, key, value) {
		var name = 'wpfv_attribution[' + key + ']';
		var input = form.querySelector('input[name="' + name + '"]');
		if (!input) {
			input = document.createElement('input');
			input.type = 'hidden';
			input.name = name;
			form.appendChild(input);
		}
		input.value = value || '';
	}

	function plainHidden(form, name, value) {
		var input = form.querySelector('input[name="' + name + '"]');
		if (!input) {
			input = document.createElement('input');
			input.type = 'hidden';
			input.name = name;
			form.appendChild(input);
		}
		input.value = value || '';
	}

	function recaptchaToken(form) {
		var formId = form.getAttribute('data-wpfv-form');
		var config = window.wpFormVault.recaptcha;
		var formConfig = config && config.forms && config.forms[formId];
		if (!formConfig) { return Promise.resolve(''); }
		if (!window.grecaptcha || !window.grecaptcha.enterprise) { return Promise.resolve(''); }

		return new Promise(function (resolve) {
			window.grecaptcha.enterprise.ready(function () {
				window.grecaptcha.enterprise.execute(config.siteKey, { action: formConfig.action })
					.then(resolve)
					.catch(function () { resolve(''); });
			});
		});
	}

	// Replace the nonce and signed render timestamp printed in the HTML, which
	// are wrong for the visitor when a page cache served the page (stale copy or
	// the anonymous copy served to a logged-in user). See class-form-tokens.php.
	var TOKEN_TTL = 10 * 60 * 1000;

	function refreshTokens(form) {
		var config = window.wpFormVault;
		if (!config.tokensAction || !window.fetch || !window.FormData) { return Promise.resolve(); }
		if (form.wpfvTokenRequest) { return form.wpfvTokenRequest; }
		var fetchedAt = Number(form.dataset.wpfvTokensAt || 0);
		if (fetchedAt && Date.now() - fetchedAt < TOKEN_TTL) { return Promise.resolve(); }

		var body = new FormData();
		body.append('action', config.tokensAction);
		['wpfv_form_id', 'wpfv_started_at', 'wpfv_started_sig'].forEach(function (name) {
			var input = form.querySelector('input[name="' + name + '"]');
			body.append(name, input ? input.value : '');
		});
		if (!body.get('wpfv_form_id')) { body.set('wpfv_form_id', form.getAttribute('data-wpfv-form') || ''); }

		form.wpfvTokenRequest = fetch(config.ajaxUrl, {
			method: 'POST',
			body: body,
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { 'X-Requested-With': 'XMLHttpRequest' }
		}).then(function (response) {
			return response.ok ? response.json() : null;
		}).then(function (payload) {
			if (!payload || !payload.success || !payload.data) { return; }
			Object.keys(payload.data).forEach(function (name) {
				plainHidden(form, name, payload.data[name]);
			});
			form.dataset.wpfvTokensAt = String(Date.now());
		}).catch(function () {
			// Keep the values from the HTML; the server validates them as usual.
		}).then(function () {
			form.wpfvTokenRequest = null;
		});
		return form.wpfvTokenRequest;
	}

	function inject(form, data) {
		ATTRIBUTION_KEYS.forEach(function (key) {
			hidden(form, 'first_' + key, data.first && data.first[key]);
			hidden(form, 'last_' + key, data.last && data.last[key]);
		});
		CLICK_IDS.forEach(function (key) {
			hidden(form, key, (data.last && data.last[key]) || (data.first && data.first[key]));
		});
		hidden(form, 'landing_url', data.landing_url);
		hidden(form, 'landing_referrer', data.landing_referrer);
		hidden(form, 'submission_url', window.location.href);
		hidden(form, 'submission_title', document.title);
	}

	function scan(data, root) {
		(root || document).querySelectorAll('form[data-wpfv-form]').forEach(function (form) {
			inject(form, data);
			bindAjax(form, data);
		});
	}

	function noticeFor(form) {
		var notice = form.previousElementSibling;
		if (!notice || !notice.classList.contains('wpfv-form-notice')) {
			notice = document.createElement('div');
			notice.className = 'wpfv-form-notice';
			notice.setAttribute('role', 'status');
			notice.setAttribute('aria-live', 'polite');
			form.parentNode.insertBefore(notice, form);
		}
		return notice;
	}

	function showNotice(form, message, success) {
		var notice = noticeFor(form);
		notice.textContent = message;
		notice.classList.toggle('is-success', success);
		notice.classList.toggle('is-error', !success);
		notice.hidden = false;
		notice.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
	}

	function bindAjax(form, data) {
		if (form.dataset.wpfvAjaxBound === '1' || !window.fetch || !window.FormData || !window.wpFormVault) { return; }
		form.dataset.wpfvAjaxBound = '1';
		setupFiles(form);
		setupValidation(form);
		form.addEventListener('focusin', function () { refreshTokens(form); }, { once: true });
		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (form.dataset.wpfvSubmitting === '1') { return; }

			inject(form, data);
			form.querySelectorAll('.wpfv-field-error').forEach(function (node) { node.textContent = ''; node.hidden = true; });
			form.querySelectorAll('[aria-invalid="true"]').forEach(function (node) { node.setAttribute('aria-invalid', 'false'); });
			form.dataset.wpfvSubmitting = '1';
			form.setAttribute('aria-busy', 'true');
			var button = form.querySelector('[type="submit"]');
			var originalLabel = button ? button.textContent : '';
			if (button) {
				button.disabled = true;
				button.textContent = window.wpFormVault.sendingLabel;
			}

			refreshTokens(form).then(function () {
				return recaptchaToken(form);
			}).then(function (token) {
				plainHidden(form, 'wpfv_recaptcha_token', token);
				return fetch(window.wpFormVault.ajaxUrl, {
					method: 'POST',
					body: new FormData(form),
					credentials: 'same-origin',
					headers: { 'X-Requested-With': 'XMLHttpRequest' }
				});
			}).then(function (response) {
				return response.json().catch(function () { throw new Error('invalid_json'); });
			}).then(function (payload) {
				var responseData = payload && payload.data ? payload.data : {};
				if (!payload.success) {
					showFieldMessages(form, responseData.field_messages);
					showNotice(form, responseData.message || window.wpFormVault.networkError, false);
					return;
				}
				showNotice(form, responseData.message, true);
				form.reset();
				plainHidden(form, 'wpfv_recaptcha_token', '');
				inject(form, data);
				form.dispatchEvent(new CustomEvent('wpfv:success', { detail: responseData }));
			}).catch(function () {
				showNotice(form, window.wpFormVault.networkError, false);
			}).finally(function () {
				form.dataset.wpfvSubmitting = '0';
				form.removeAttribute('aria-busy');
				if (button) {
					button.disabled = false;
					button.textContent = originalLabel;
				}
			});
		});
	}

	var errorCount = 0;

	function errorFor(input, message) {
		var node = input.parentNode.querySelector('.wpfv-field-error');
		if (!node) {
			node = document.createElement('span'); node.className = 'wpfv-field-error'; node.setAttribute('aria-live', 'polite');
			input.parentNode.appendChild(node);
		}
		if (!node.id) { node.id = 'wpfv-error-' + (input.id || input.name || 'field') + '-' + (++errorCount); }
		var described = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
		if (described.indexOf(node.id) < 0) { described.push(node.id); input.setAttribute('aria-describedby', described.join(' ')); }
		node.textContent = message || ''; node.hidden = !message; input.setAttribute('aria-invalid', message ? 'true' : 'false');
	}

	function showFieldMessages(form, messages) {
		Object.keys(messages || {}).forEach(function (name) {
			var input = form.querySelector('[name="' + name + '"]');
			if (input) { errorFor(input, messages[name]); }
		});
	}

	function fileError(input, rule) {
		var file = input.files && input.files[0];
		if (!file) { return ''; }
		var extension = (file.name.split('.').pop() || '').toLowerCase();
		if (file.name.indexOf('.') < 0 || rule.accept.indexOf(extension) < 0) { return rule.typeMessage; }
		if (file.size > rule.maxBytes) { return rule.sizeMessage; }
		return '';
	}

	function setupFiles(form) {
		var rules = window.wpFormVault.files && window.wpFormVault.files[form.getAttribute('data-wpfv-form')];
		if (!rules) { return; }
		Object.keys(rules).forEach(function (name) {
			var input = form.querySelector('input[type="file"][name="' + name + '"]');
			if (!input) { return; }
			if (!input.getAttribute('accept')) { input.setAttribute('accept', rules[name].accept.map(function (ext) { return '.' + ext; }).join(',')); }
			input.addEventListener('change', function () { errorFor(input, fileError(input, rules[name])); });
		});
		form.addEventListener('submit', function (event) {
			var valid = true;
			Object.keys(rules).forEach(function (name) {
				var input = form.querySelector('input[type="file"][name="' + name + '"]');
				if (!input) { return; }
				var message = fileError(input, rules[name]);
				errorFor(input, message);
				if (message) { valid = false; }
			});
			if (!valid) { event.preventDefault(); event.stopImmediatePropagation(); }
		}, true);
	}

	function emailBlock(email, cfg) {
		email = String(email || '').trim();
		if (!email || email.indexOf('@') < 0) { return ''; }
		var domain = email.split('@').pop().toLowerCase();
		if (!domain) { return ''; }
		if ((cfg.email_block_domains || []).map(String).map(function(v){return v.toLowerCase();}).indexOf(domain) >= 0) { return cfg.email_msg_domains; }
		var suffixes = cfg.email_block_suffixes || []; for (var i=0;i<suffixes.length;i++) { if (suffixes[i] && domain.slice(-suffixes[i].length) === String(suffixes[i]).toLowerCase()) { return cfg.email_msg_suffixes; } }
		var words = cfg.email_block_words || []; for (var j=0;j<words.length;j++) { if (words[j] && domain.indexOf(String(words[j]).toLowerCase()) >= 0) { return cfg.email_msg_words; } }
		return '';
	}

	function phoneMask(value) { var d=value.replace(/\D/g,'').slice(0,11); if(d.length<=2)return d?'('+d:''; if(d.length<=6)return '('+d.slice(0,2)+') '+d.slice(2); if(d.length<=10)return '('+d.slice(0,2)+') '+d.slice(2,6)+'-'+d.slice(6); return '('+d.slice(0,2)+') '+d.slice(2,7)+'-'+d.slice(7); }

	function setupValidation(form) {
		var formId = form.getAttribute('data-wpfv-form'); var cfg = window.wpFormVault.validations && window.wpFormVault.validations[formId]; if (!cfg) return;
		if (cfg.phone_validation) { form.querySelectorAll('input[type="tel"]').forEach(function(input){ input.addEventListener('input',function(){input.value=phoneMask(input.value); errorFor(input,'');}); }); }
		// E-mail corporativo: mostra o erro abaixo do campo ao digitar (após uma pausa) e ao sair dele, sem esperar o envio.
		if (cfg.email_block_enabled) { form.querySelectorAll('input[type="email"]').forEach(function(input){ var timer;
			function check(){ window.clearTimeout(timer); errorFor(input, emailBlock(input.value, cfg)); }
			input.addEventListener('input', function(){ window.clearTimeout(timer); timer = window.setTimeout(check, 400); });
			input.addEventListener('blur', check);
		}); }
		form.addEventListener('submit', function(event){ var valid=true;
			if(cfg.phone_validation){form.querySelectorAll('input[type="tel"]').forEach(function(input){if(input.value && input.value.replace(/\D/g,'').length<10){errorFor(input,cfg.phone_message);valid=false;}else{errorFor(input,'');}});}
			if(cfg.email_block_enabled){form.querySelectorAll('input[type="email"]').forEach(function(input){var msg=emailBlock(input.value,cfg);errorFor(input,msg);if(msg)valid=false;});}
			if(!valid){event.preventDefault();event.stopImmediatePropagation();}
		}, true);
	}

	function init() {
		var data = resolveAttribution();
		scan(data);
		if (window.MutationObserver) {
			new MutationObserver(function (mutations) {
				mutations.forEach(function (mutation) {
					mutation.addedNodes.forEach(function (node) {
						if (node.nodeType === 1) {
							if (node.matches && node.matches('form[data-wpfv-form]')) { inject(node, data); bindAjax(node, data); }
							scan(data, node);
						}
					});
				});
			}).observe(document.body, { childList: true, subtree: true });
		}
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
}());

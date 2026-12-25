/**
 * AJAX Ordering of the category view (option 'orderby_ajax'): sort the item list without a page reload and without
 * ordering variables in the address bar.
 *
 * Only what follows the filter form (items and pagination) is replaced. The form, its widgets, the category
 * description and any script attached to them are left alone.
 *
 * The pagination links are followed via AJAX only while an ordering chosen by the visitor is applied. The ordering is
 * kept in history.state, so that a reload or a return from an item page restores it.
 */
(function () {
	'use strict';

	if (window.fcAjaxOrdering) return;

	var ORDER_NAMES = ['orderby', 'orderby_2nd'];

	// Scripts that FLEXIcontent adds outside the list, to initialise something displayed inside the listed items
	var ITEM_SCRIPTS = /fcCreateMasonry|fcGlightboxInit|fcSwiperGlightbox|\.fancybox\(|pannellum|elastislide|galleriffic|multibox|fc_addressint_|fcview_mediafile/i;

	var active  = false;  // an ordering chosen by the visitor is applied
	var request = null;   // AbortController of the running request

	function getRoot() { return document.getElementById('flexicontent'); }
	function getForm() { return document.getElementById('adminForm'); }

	function getSelects() {
		var form = getForm();
		return form ? Array.prototype.filter.call(form.elements, function (el) {
			return el.tagName === 'SELECT' && ORDER_NAMES.indexOf(el.name) !== -1;
		}) : [];
	}

	function hasOrdering(url) {
		var vars = new URL(url, document.baseURI).searchParams;
		return ORDER_NAMES.some(function (name) { return vars.has(name); });
	}

	/* URL of the list for the current values of the form, as adminFormPrepare() makes it for a normal submit */
	function getFormUrl(form) {
		var action = form.getAttribute('action');
		window.adminFormPrepare(form, 0);
		var url = form.getAttribute('action');
		form.setAttribute('action', action || '');
		return new URL(url, document.baseURI).href;
	}

	/* The address bar must not contradict the list: drop an older ordering and page number, keep everything else */
	function getCleanUrl() {
		var url = new URL(window.location.href);
		var had = url.search;
		var dropped = ORDER_NAMES.concat(['start', 'limitstart']);
		// Not via searchParams: it would also re-encode the variables that stay
		var parts = url.search.replace(/^\?/, '').split('&').filter(function (part) {
			return part && dropped.indexOf(decodeName(part)) === -1;
		});
		var filtered = parts.some(function (part) { return /^(filter|cids|letter|clayout|limit|listall)/.test(decodeName(part)); });
		if (!filtered) parts = parts.filter(function (part) { return decodeName(part) !== 'cc'; });
		var search = parts.length ? '?' + parts.join('&') : '';
		return had === search ? url.href : url.origin + url.pathname + search + url.hash;
	}

	function decodeName(part) {
		var name = part.split('=')[0];
		try { return decodeURIComponent(name); } catch (e) { return name; }
	}

	function saveState(url) {
		var state = Object.assign({}, window.history.state);
		delete state.fcOrdering;
		if (active) {
			state.fcOrdering = {url: url, values: {}};
			getSelects().forEach(function (el) { state.fcOrdering.values[el.name] = el.value; });
		}
		window.history.replaceState(state, '', getCleanUrl());
	}

	function setSelects(values) {
		getSelects().forEach(function (el) {
			var value = values ? values[el.name] : undefined;
			if (typeof value !== 'string' || el.value === value) return;
			el.value = value;
			if (el.fc_choices_instance) el.fc_choices_instance.setChoiceByValue(value);
		});
	}

	/* Load the scripts and styles that only the items of the new list need */
	function loadAssets(doc) {
		var known = {};
		document.querySelectorAll('script[src], link[rel="stylesheet"][href]').forEach(function (el) { known[el.src || el.href] = true; });

		// doc has the address of the current page as its base
		doc.querySelectorAll('link[rel="stylesheet"][href]').forEach(function (el) {
			if (!known[el.href]) document.head.appendChild(document.importNode(el, true));
		});

		var pending = [];
		doc.querySelectorAll('script[src]').forEach(function (el) {
			if (known[el.src] || !isClassic(el)) return;
			var script = copyScript(el);
			script.async = false;  // keep the order
			pending.push(new Promise(function (resolve) { script.onload = script.onerror = resolve; }));
			document.head.appendChild(script);
		});
		return Promise.all(pending);
	}

	function isClassic(script) {
		return !script.type || /^(text|application)\/javascript$/i.test(script.type);
	}

	function copyScript(old) {
		var script = document.createElement('script');
		Array.prototype.forEach.call(old.attributes, function (attr) {
			if (attr.name !== 'nonce') script.setAttribute(attr.name, attr.value);
		});
		var allowed = document.querySelector('script[nonce]');
		if (allowed) script.nonce = allowed.nonce;
		script.textContent = old.textContent;
		return script;
	}

	/* Pairs of [current, new] elements: the filter form and its ancestors inside the container. Null if the pages differ */
	function getPairs(root, newRoot) {
		var el = root.querySelector('.fcfilter_form_component');
		var newEl = newRoot && newRoot.querySelector('.fcfilter_form_component');
		var pairs = [];
		while (el && newEl && el !== root && newEl !== newRoot) {
			if (el.tagName !== newEl.tagName) return null;
			pairs.push([el, newEl]);
			el = el.parentNode;
			newEl = newEl.parentNode;
		}
		return pairs.length && el === root && newEl === newRoot ? pairs : null;
	}

	function swap(root, doc, pairs) {
		var newRoot = doc.getElementById('flexicontent');
		var scripts = Array.prototype.filter.call(doc.querySelectorAll('script:not([src])'), function (script) {
			return isClassic(script) && !newRoot.contains(script) && ITEM_SCRIPTS.test(script.textContent);
		});
		var added = [];

		pairs.forEach(function (pair) {
			var parent = pair[0].parentNode;
			while (pair[0].nextSibling) {
				var old = pair[0].nextSibling;
				if (old.nodeType === 1) disposeTips(old);
				parent.removeChild(old);
			}
			while (pair[1].nextSibling) {
				var node = document.adoptNode(pair[1].nextSibling);
				parent.appendChild(node);
				if (node.nodeType === 1) added.push(node);
			}
		});

		// Counters are inside the form that stays
		['.fc_item_total_data', '.fc_pages_counter'].forEach(function (selector) {
			var el = pairs[0][0].querySelector(selector), newEl = pairs[0][1].querySelector(selector);
			if (el && newEl) el.innerHTML = newEl.innerHTML;
		});

		// Scripts of a parsed document do not run by themselves
		added.forEach(function (node) {
			findAll(node, 'script').forEach(function (script) {
				if (isClassic(script)) script.parentNode.replaceChild(copyScript(script), script);
			});
		});
		added = added.filter(function (node) { return node.isConnected; });
		initWidgets(added);
		scripts.forEach(function (script) {
			var copy = copyScript(script);
			document.head.appendChild(copy);
			document.head.removeChild(copy);
		});

		added.forEach(function (node) { node.dispatchEvent(new CustomEvent('joomla:updated', {bubbles: true})); });
		document.dispatchEvent(new CustomEvent('fc:orderingComplete', {detail: {doc: doc, nodes: added}}));
	}

	function findAll(node, selector) {
		var found = Array.prototype.slice.call(node.querySelectorAll(selector));
		if (node.matches(selector)) found.unshift(node);
		return found;
	}

	/* Bootstrap tips, in the way that Joomla starts them when the page loads */
	function eachTip(callback) {
		['Popover', 'Tooltip'].forEach(function (type) {
			var lib = window.bootstrap && window.bootstrap[type];
			var options = lib && window.Joomla && Joomla.getOptions ? Joomla.getOptions('bootstrap.' + type.toLowerCase()) : null;
			if (options) Object.keys(options).forEach(function (selector) { callback(lib, selector, options[selector]); });
		});
	}

	function disposeTips(node) {
		eachTip(function (lib, selector) {
			findAll(node, selector).forEach(function (el) {
				var tip = lib.getInstance(el);
				if (tip) tip.dispose();
			});
		});
	}

	function initWidgets(nodes) {
		eachTip(function (lib, selector, options) {
			var config = {html: true};
			Object.keys(options || {}).forEach(function (key) { if (options[key] !== null) config[key] = options[key]; });
			nodes.forEach(function (node) {
				findAll(node, selector).forEach(function (el) { if (!lib.getInstance(el)) new lib(el, config); });
			});
		});
		nodes.forEach(function (node) {
			if (window.fc_attachSelect2 && node.querySelector('select.use_select2_lib')) window.fc_attachSelect2(node);
		});
		if (window.tabberAutomatic && nodes.some(function (node) { return findAll(node, '.fctabber').length; })) {
			window.tabberAutomatic(window.tabberOptions);
		}
	}

	function setBusy(root, busy) {
		root.style.opacity = busy ? '0.5' : '';
		if (busy) root.setAttribute('aria-busy', 'true');
		else root.removeAttribute('aria-busy');
	}

	/* Load a list. Resolves to true if it is displayed, or to false if a newer request replaced this one */
	function load(url) {
		var root = getRoot();
		if (request) request.abort();
		var current = request = new AbortController();
		setBusy(root, true);

		return fetch(url, {credentials: 'same-origin', signal: current.signal}).then(function (response) {
			if (!response.ok) throw new Error('HTTP ' + response.status);
			return response.text();
		}).then(function (html) {
			if (current !== request) return false;
			var doc = new DOMParser().parseFromString(html, 'text/html');
			var pairs = getPairs(root, doc.getElementById('flexicontent'));
			if (!pairs) throw new Error('Unexpected page');
			return loadAssets(doc).then(function () {
				if (current !== request) return false;
				swap(root, doc, pairs);
				active = hasOrdering(url);
				request = null;
				setBusy(root, false);
				return true;
			});
		}).catch(function (error) {
			if (current !== request) return false;
			request = null;
			setBusy(root, false);
			throw error;
		});
	}

	function show(url, scroll) {
		return load(url).then(function (done) {
			if (!done) return;
			saveState(url);
			var form = scroll && getRoot().querySelector('.fcfilter_form_component');
			if (form && form.getBoundingClientRect().top < 0) form.scrollIntoView({block: 'start'});
		}).catch(function (error) {
			// Same result with a normal page load
			console.error('[FC AJAX ordering]', error);
			window.location.href = url;
		});
	}

	// Capture phase: before the handler of the select that reloads the page, and before those of the AJAX filtering
	document.addEventListener('change', function (event) {
		if (getSelects().indexOf(event.target) === -1 || !getRoot() || !window.adminFormPrepare) return;
		event.stopImmediatePropagation();
		show(getFormUrl(event.target.form));
	}, true);

	document.addEventListener('click', function (event) {
		if (!active || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
		var link = event.target.closest ? event.target.closest('#flexicontent .pagination a[href]') : null;
		if (!link || (link.target && link.target !== '_self') || link.origin !== window.location.origin) return;
		if (/^\s*(#|javascript:)/i.test(link.getAttribute('href'))) return;
		event.preventDefault();
		show(link.href, true);
	});

	// The AJAX filtering replaced the list and set its own URL, which has the ordering too
	document.addEventListener('fc:filterComplete', function () {
		if (request) request.abort();
		request = null;
		active = false;
		if (getRoot()) getRoot().removeAttribute('aria-busy');
	});

	function forget() {
		var state = Object.assign({}, window.history.state);
		delete state.fcOrdering;
		window.history.replaceState(state, '');
	}

	function restore() {
		var saved = window.history.state && window.history.state.fcOrdering;
		if (!saved) return;

		// Browsers keep the state when a link to the same address is clicked, but that is a new visit of the list
		var visit = window.performance && performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null;
		if (visit && visit.type !== 'reload' && visit.type !== 'back_forward') return forget();

		if (typeof saved.url !== 'string' || !getRoot() || !getForm()) return;
		if (new URL(saved.url, document.baseURI).origin !== window.location.origin) return;
		load(saved.url).then(function (done) {
			if (!done) return;
			setSelects(saved.values);
			document.dispatchEvent(new CustomEvent('fc:orderingRestored'));
			saveState(saved.url);
		}).catch(function (error) {
			// Keep the default list, a page load here could repeat forever
			console.error('[FC AJAX ordering]', error);
			forget();
		});
	}

	window.fcAjaxOrdering = {load: show};

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', restore);
	else restore();
})();

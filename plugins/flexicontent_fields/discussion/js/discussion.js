/**
 * FLEXIcontent - Comments / Questions field (discussion)
 *
 * The boxes are rendered by the server, this script loads the next pages, opens the modal window and sends
 * the comments, the replies, the likes, the reactions and the moderation actions. Every box has its own field and item
 * (data-fcdc), so a comments field and a questions field work side by side in the same page.
 */
(function () {
	'use strict';

	var options = (window.Joomla && Joomla.getOptions) ? (Joomla.getOptions('flexicontent.discussion') || {}) : {};
	var text = options.text || {};

	function t(key, fallback) {
		return text[key] || fallback || key;
	}

	// The settings of the box that contains an element
	function config(el) {
		var root = el.closest('[data-fcdc]');

		if (!root) {
			return null;
		}

		if (!root._fcdc) {
			try {
				root._fcdc = JSON.parse(root.getAttribute('data-fcdc'));
			} catch (e) {
				root._fcdc = null;
			}
		}

		return root._fcdc ? { root: root, data: root._fcdc } : null;
	}

	function request(cfg, method, params, post, retried) {
		var body = new URLSearchParams();

		body.set('extfunc', method);
		body.set('field_id', cfg.field);
		body.set('item_id', cfg.item);
		body.set('lang', cfg.lang || '');

		Object.keys(params || {}).forEach(function (key) {
			body.set(key, params[key]);
		});

		var url = options.url || '?option=com_flexicontent&task=call_extfunc&exttype=plugins&extfolder=flexicontent_fields&extname=discussion&format=raw';
		var init = { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } };

		if (post) {
			body.set(cfg.token, '1');
			init.method = 'POST';
			init.body = body;
		} else {
			url += (url.indexOf('?') < 0 ? '?' : '&') + body.toString();
		}

		return fetch(url, init)
			.then(function (response) {
				return response.text();
			})
			.then(function (raw) {
				var data;

				try {
					data = JSON.parse(raw);
				} catch (e) {
					throw new Error(t('ERR_REQUEST', 'The request failed, please try again.'));
				}

				// The token of the page is not the one of the session (a page served from a cache): the answer has
				// the right one, the request is sent again with it, once
				if (data && data.error && data.token && post && !retried) {
					cfg.token = data.token;

					return request(cfg, method, params, post, true);
				}

				if (data && data.error) {
					throw new Error(data.error);
				}

				return data;
			});
	}

	function html(markup) {
		var tpl = document.createElement('template');

		tpl.innerHTML = String(markup || '').trim();

		return tpl.content;
	}

	function alertError(error) {
		window.alert(error && error.message ? error.message : t('ERR_REQUEST', 'The request failed, please try again.'));
	}

	// Update the counters of a field and item, everywhere in the page
	function updateCounters(key, total, label) {
		document.querySelectorAll('[data-fcdc-key="' + key + '"]').forEach(function (trigger) {
			var span = trigger.querySelector('.fcdc-trigger-label');

			if (span && label) {
				span.textContent = label;
			}

			trigger.classList.toggle('fcdc-trigger-empty', !total);
		});

		document.querySelectorAll('[data-fcdc-dialog-key="' + key + '"] .fcdc-dialog-title .fcdc-total').forEach(function (el) {
			el.textContent = Number(total) || '';
		});

		document.querySelectorAll('[data-fcdc]').forEach(function (root) {
			var cfg = config(root);

			if (cfg && cfg.data.key === key) {
				root.querySelectorAll('.fcdc-total').forEach(function (el) {
					el.textContent = Number(total) || '';
				});
			}
		});
	}

	function updateCharCounter(textarea) {
		var form = textarea.closest('form');
		var counter = form && form.querySelector('.fcdc-chars');

		if (counter) {
			var max = parseInt(counter.getAttribute('data-max'), 10) || 0;
			var length = textarea.value.length;

			counter.textContent = length + ' / ' + max;
			counter.classList.toggle('is-over', max > 0 && length > max);
		}
	}

	function showFormMessage(form, message, isError) {
		var box = form.querySelector('.fcdc-form-msg');

		if (!box) {
			return;
		}

		box.textContent = message || '';
		box.hidden = !message;
		box.classList.toggle('is-error', !!isError);
	}

	function validateForm(form) {
		var textArea = form.querySelector('[name="text"]');
		var name = form.querySelector('[name="name"]');
		var email = form.querySelector('[name="email"]');

		if (!textArea.value.trim()) {
			textArea.focus();
			return t('ERR_TEXT', 'Please write a text.');
		}

		if (name && !name.value.trim()) {
			name.focus();
			return t('ERR_NAME', 'Please enter your name.');
		}

		if (email && (email.required || email.value.trim()) && !email.checkValidity()) {
			email.focus();
			return t('ERR_EMAIL', 'Please enter a valid email address.');
		}

		// The notifications are sent to the email address of a guest
		var subscribe = form.querySelector('input[type="checkbox"][name="subscribe"]');

		if (email && subscribe && subscribe.checked && !email.value.trim()) {
			email.focus();
			return t('ERR_SUBSCRIBE_EMAIL', 'Enter your email address to be notified.');
		}

		return '';
	}


	/* *** Modal window *** */

	var dialog = null;

	function openModal(trigger) {
		var cfg = config(trigger);

		if (!cfg) {
			return;
		}

		if (!dialog) {
			dialog = document.createElement('dialog');
			dialog.className = 'fcdc-dialog';
			dialog.innerHTML = '<div class="fcdc-dialog-head"><span class="fcdc-dialog-title"></span>'
				+ '<button type="button" class="fcdc-dialog-close" aria-label="' + t('CLOSE', 'Close') + '">&times;</button></div>'
				+ '<div class="fcdc-dialog-body"></div>';
			document.body.appendChild(dialog);

			dialog.addEventListener('click', function (e) {
				// A click on the backdrop (outside the content) closes the window
				if (e.target === dialog || e.target.closest('.fcdc-dialog-close')) {
					dialog.close();
				}
			});
		}

		var body = dialog.querySelector('.fcdc-dialog-body');

		var title = dialog.querySelector('.fcdc-dialog-title');

		title.textContent = cfg.data.title || '';
		dialog.setAttribute('data-fcdc-dialog-key', cfg.data.key);
		body.innerHTML = '<div class="fcdc-loading">' + t('LOADING', 'Loading...') + '</div>';

		if (typeof dialog.showModal === 'function') {
			dialog.showModal();
		} else {
			dialog.setAttribute('open', '');
		}

		function fill(content, count) {
			var wrapper = document.createElement('div');

			wrapper.className = cfg.root.className.replace('fcdc-counter-only', '');
			wrapper.setAttribute('data-fcdc', cfg.root.getAttribute('data-fcdc'));
			wrapper.appendChild(content);

			body.innerHTML = '';
			body.appendChild(wrapper);

			// The number of comments is displayed in the title of the window, zero is not displayed
			var total = document.createElement('span');

			total.className = 'fcdc-total';
			total.textContent = Number(count) || '';
			title.appendChild(document.createTextNode(' '));
			title.appendChild(total);
		}

		// The comments included in the page (for search engines) are moved into the window the first time it is opened,
		// later the window loads the current comments
		var preload = cfg.root.querySelector('.fcdc-preload');

		if (preload && preload.firstElementChild) {
			var content = document.createDocumentFragment();

			while (preload.firstChild) {
				content.appendChild(preload.firstChild);
			}

			fill(content, preload.getAttribute('data-total'));
			preload.remove();
			return;
		}

		request(cfg.data, 'dcList', { box: 1, page_url: window.location.href.split('#')[0] }, false)
			.then(function (data) {
				fill(html(data.html), data.total);
			})
			.catch(function (error) {
				body.innerHTML = '';
				body.appendChild(document.createTextNode(error.message));
			});
	}


	/* *** Lists *** */

	function reloadList(box, cfg, sort) {
		var list = box.querySelector('.fcdc-list');

		box.classList.add('is-loading');

		return request(cfg.data, 'dcList', { offset: 0, sort: sort }, false)
			.then(function (data) {
				list.innerHTML = '';
				list.appendChild(html(data.html));
				setMore(box, data);
			})
			.catch(alertError)
			.finally(function () {
				box.classList.remove('is-loading');
			});
	}

	function loadMore(button, cfg) {
		var box = button.closest('.fcdc-box');
		var sort = box.querySelector('.fcdc-sort-select');

		// The next threads are in the page already (hidden, for search engines): displayed at once, a page at a time
		var later = box.querySelectorAll('.fcdc-list > [data-fcdc-later]');

		if (later.length) {
			var page = parseInt(cfg.data.page, 10) || 10;

			Array.prototype.slice.call(later, 0, page).forEach(function (item) {
				item.hidden = false;
				item.removeAttribute('data-fcdc-later');
			});

			button.hidden = later.length <= page && button.getAttribute('data-more') !== '1';
			return;
		}

		var list = box.querySelector('.fcdc-list');
		var threads = function () {
			return Array.prototype.map.call(list.querySelectorAll(':scope > [data-id]'), function (item) {
				return item.getAttribute('data-id');
			});
		};
		var known = threads();

		button.disabled = true;

		// The page names its threads: other visitors can write or remove some meanwhile. The list can be long, so it is posted
		request(cfg.data, 'dcList', { offset: known.length, known: known.join(','), sort: sort ? sort.value : '' }, true)
			.then(function (data) {
				var added = html(data.html);

				known = threads();

				Array.prototype.slice.call(added.children).forEach(function (item) {
					if (known.indexOf(item.getAttribute('data-id')) < 0) {
						list.appendChild(item);
					}
				});

				setMore(box, data);
			})
			.catch(alertError)
			.finally(function () {
				button.disabled = false;
			});
	}

	function setMore(box, data) {
		var more = box.querySelector('.fcdc-more');

		if (more) {
			more.setAttribute('data-offset', data.offset || 0);
			more.setAttribute('data-more', data.more ? '1' : '0');
			more.hidden = !data.more;
		}
	}


	/* *** Replies *** */

	function openReplyForm(button) {
		var article = button.closest('.fcdc-comment');
		var box = button.closest('.fcdc-box');
		var tpl = box && box.querySelector('.fcdc-reply-tpl');

		if (!article || !tpl) {
			return;
		}

		// One reply form at a time
		box.querySelectorAll('.fcdc-form-reply').forEach(function (form) {
			form.remove();
		});

		var form = tpl.content.firstElementChild.cloneNode(true);

		form.querySelector('[name="parent_id"]').value = article.getAttribute('data-id');
		article.insertAdjacentElement('afterend', form);
		form.querySelector('textarea').focus();
	}

	/* *** Quote: a selected fragment of a comment goes to the form, as lines that start with '> ' *** */

	var quoteButton = null;

	function hideQuote() {
		if (quoteButton) {
			quoteButton.remove();
			quoteButton = null;
		}
	}

	// The form that takes the quote: the reply form of the comment, or the main form when it cannot be replied
	function quoteTarget(article) {
		var box = article.closest('.fcdc-box');

		if (!box) {
			return null;
		}

		return article.querySelector('.fcdc-reply') || box.querySelector('.fcdc-form:not(.fcdc-form-reply)') ? box : null;
	}

	// The selected text, when it is inside the text of one comment
	function selectedQuote() {
		var selection = window.getSelection();

		if (!selection || selection.isCollapsed || !selection.rangeCount) {
			return null;
		}

		var range = selection.getRangeAt(0);
		var node = range.commonAncestorContainer;
		var textEl = (node.nodeType === 1 ? node : node.parentElement);

		var inCode = textEl && textEl.closest('.fcdc-text code, .fcdc-original code') ? textEl : null;

		textEl = textEl && textEl.closest('.fcdc-text, .fcdc-original');

		var article = textEl && textEl.closest('.fcdc-comment');
		var quote = selection.toString().replace(/\r/g, '').replace(/\n{3,}/g, '\n\n').trim();

		if (!article || !quote || !quoteTarget(article)) {
			return null;
		}

		return { article: article, range: range, text: keepCode(inCode || textEl, range, quote) };
	}

	// The code in a quoted fragment stays code, so that its addresses do not become links
	function keepCode(textEl, range, quote) {
		var codes = textEl.closest('code') ? [textEl.closest('code')] : textEl.querySelectorAll('code');

		Array.prototype.forEach.call(codes, function (code) {
			if (!range.intersectsNode(code)) {
				return;
			}

			var part = document.createRange();

			part.selectNodeContents(code);

			if (range.compareBoundaryPoints(Range.START_TO_START, part) > 0) {
				part.setStart(range.startContainer, range.startOffset);
			}

			if (range.compareBoundaryPoints(Range.END_TO_END, part) < 0) {
				part.setEnd(range.endContainer, range.endOffset);
			}

			var selected = part.toString().trim();

			if (selected) {
				quote = quote.replace(selected, function () {
					return '[code]' + selected + '[/code]';
				});
			}
		});

		return quote;
	}

	function showQuote() {
		var info = selectedQuote();

		hideQuote();

		if (!info) {
			return;
		}

		var article = info.article;
		var rect = info.range.getBoundingClientRect();
		var box = article.getBoundingClientRect();
		var touch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;

		quoteButton = document.createElement('button');
		quoteButton.type = 'button';
		quoteButton.className = 'fcdc-quote-btn';
		quoteButton.textContent = t('QUOTE', 'Quote');
		article.appendChild(quoteButton);

		// Above the selection, below it on touch screens (the system menu is above)
		var width = quoteButton.offsetWidth;
		var middle = rect.left - box.left + rect.width / 2;
		var top = touch ? rect.bottom - box.top + 10 : rect.top - box.top - quoteButton.offsetHeight - 9;
		var left = Math.max(0, Math.min(middle - width / 2, article.clientWidth - width));

		quoteButton.classList.toggle('fcdc-below', !!touch);
		quoteButton.style.top = Math.max(0, top) + 'px';
		quoteButton.style.left = left + 'px';

		// The nub stays over the middle of the selection, even when the button is pushed aside by the edge
		quoteButton.style.setProperty('--fcdc-nub-x', Math.max(14, Math.min(middle - left, width - 14)) + 'px');
	}

	function insertQuote() {
		var info = selectedQuote();

		if (!info) {
			hideQuote();
			return;
		}

		var article = info.article;
		var replyButton = article.querySelector('.fcdc-reply');
		var form;

		if (replyButton) {
			var next = article.nextElementSibling;

			// The reply form of this comment is open: the quote is added to what is written
			if (!(next && next.classList.contains('fcdc-form-reply'))) {
				openReplyForm(replyButton);
				next = article.nextElementSibling;
			}

			form = next;
		} else {
			form = article.closest('.fcdc-box').querySelector('.fcdc-form:not(.fcdc-form-reply)');
		}

		var textarea = form && form.querySelector('textarea');

		if (!textarea) {
			return;
		}

		var cut = Math.min(1000, textarea.maxLength > 0 ? Math.floor(textarea.maxLength / 2) : 1000);
		var quote = info.text.length > cut ? info.text.slice(0, cut).replace(/\s+\S*$/, '') + '\u2026' : info.text;

		// A shortened quote can lose the end of its code
		if ((quote.match(/\[code\]/g) || []).length > (quote.match(/\[\/code\]/g) || []).length) {
			quote += '[/code]';
		}
		var author = (article.querySelector('.fcdc-author') || {}).textContent || '';
		var block = (author ? author.trim() + ':\n' : '') + quote.split('\n').map(function (line) {
			return '> ' + line;
		}).join('\n') + '\n\n';
		var current = textarea.value.replace(/\s+$/, '');

		textarea.value = (current ? current + '\n\n' : '') + block;
		textarea.dispatchEvent(new Event('input', { bubbles: true }));
		textarea.focus();
		textarea.setSelectionRange(textarea.value.length, textarea.value.length);
		window.getSelection().removeAllRanges();
		hideQuote();
	}

	/* *** BBCode: the buttons above the text put the tags around the selected text *** */

	function insertTag(button) {
		var textarea = button.closest('form').querySelector('textarea');
		var tag = button.getAttribute('data-bb');
		var start = textarea.selectionStart;
		var end = textarea.selectionEnd;
		var selected = textarea.value.slice(start, end);
		var open = '[' + tag + ']';
		var close = '[/' + tag + ']';
		var inner = selected;
		var select = null;

		if (tag === 'url' && !/^https?:\/\/\S+$/i.test(selected.trim())) {
			// The address is selected, to be typed or pasted over
			open = '[url=https://]';
			inner = selected || t('BB_LINK_TEXT', 'link text');
			select = [start + 5, start + 13];
		}

		var added = open + inner + close;

		if (textarea.maxLength > 0 && textarea.value.length - selected.length + added.length > textarea.maxLength) {
			textarea.focus();
			return;
		}

		textarea.setRangeText(added, start, end, 'end');
		textarea.focus();

		if (select) {
			textarea.setSelectionRange(select[0], select[1]);
		} else if (!selected) {
			textarea.setSelectionRange(start + open.length, start + open.length);
		} else {
			textarea.setSelectionRange(start + open.length, start + open.length + inner.length);
		}

		textarea.dispatchEvent(new Event('input', { bubbles: true }));
	}

	function submitForm(form) {
		var cfg = config(form);
		var error = validateForm(form);

		if (error) {
			showFormMessage(form, error, true);
			return;
		}

		var submit = form.querySelector('[type="submit"]');
		var params = {};

		new FormData(form).forEach(function (value, key) {
			params[key] = value;
		});

		submit.disabled = true;
		showFormMessage(form, t('SENDING', 'Sending...'), false);

		request(cfg.data, 'dcPost', params, true)
			.then(function (data) {
				var box = form.closest('.fcdc-box');

				insertComment(box, form, data);
				updateCounters(cfg.data.key, data.total, data.label);

				if (form.classList.contains('fcdc-form-reply')) {
					var thread = box.querySelector('#fcdc-c-' + data.id);

					form.remove();

					if (thread && data.message) {
						flash(thread, data.message);
					}
				} else {
					// The choice of the notifications stays (the reset would bring back the one of the page)
					var subscribe = form.querySelector('input[type="checkbox"][name="subscribe"]');
					var ticked = subscribe && subscribe.checked;

					form.reset();
					subscribe && (subscribe.checked = ticked);
					form.querySelectorAll('textarea').forEach(updateCharCounter);
					showFormMessage(form, data.message, false);
				}
			})
			.catch(function (e) {
				showFormMessage(form, e.message, true);
			})
			.finally(function () {
				submit.disabled = false;
			});
	}

	function insertComment(box, form, data) {
		var fragment = html(data.html);

		if (!data.parent) {
			var list = box.querySelector('.fcdc-list');

			list.insertBefore(fragment, list.firstChild);
			box.querySelector('.fcdc-empty') && (box.querySelector('.fcdc-empty').hidden = true);
			return;
		}

		var parent = box.querySelector('#fcdc-c-' + data.parent);
		var parentItem = parent && parent.closest('li');

		if (!parentItem) {
			return;
		}

		// A reply of the thread comment: at the end of the replies, a reply of a reply: after it
		if (parentItem.classList.contains('fcdc-thread')) {
			var replies = parentItem.querySelector('.fcdc-replies');

			replies.hidden = false;
			replies.appendChild(fragment);
		} else {
			// After the replies of the parent: the next items of a deeper level
			var level = itemLevel(parentItem);
			var last = parentItem;

			while (last.nextElementSibling && itemLevel(last.nextElementSibling) > level) {
				last = last.nextElementSibling;
			}

			last.insertAdjacentElement('afterend', fragment.firstElementChild);
		}
	}

	function itemLevel(item) {
		var match = /\bfcdc-level-(\d+)\b/.exec(item.className);

		return match ? parseInt(match[1], 10) : 0;
	}

	// A short message under a comment
	function flash(article, message) {
		var note = document.createElement('div');

		note.className = 'fcdc-flash';
		note.setAttribute('role', 'status');
		note.textContent = message;
		article.appendChild(note);

		setTimeout(function () {
			note.remove();
		}, 6000);
	}


	/* *** Votes and moderation *** */

	function vote(button) {
		var cfg = config(button);
		var article = button.closest('.fcdc-comment');

		button.disabled = true;

		request(cfg.data, 'dcVote', { comment_id: article.getAttribute('data-id'), vote: button.getAttribute('data-vote') }, true)
			.then(function (data) {
				article.querySelectorAll('.fcdc-vote').forEach(function (btn) {
					var isUp = btn.getAttribute('data-vote') === '1';
					var count = isUp ? data.likes : data.dislikes;
					var active = data.my === (isUp ? 1 : -1);

					btn.querySelector('.fcdc-vote-count').textContent = count ? count : '';
					btn.classList.toggle('is-active', active);
					btn.setAttribute('aria-pressed', active ? 'true' : 'false');
				});
			})
			.catch(alertError)
			.finally(function () {
				button.disabled = false;
			});
	}

	/* *** Reactions *** */

	// The window of the add reaction button: the reactions of the field, the ones of the user are marked
	function closePicker(focusButton) {
		document.querySelectorAll('.fcdc-react-picker').forEach(function (picker) {
			var button = picker._fcdcButton;

			picker.remove();

			if (button) {
				button.setAttribute('aria-expanded', 'false');
				focusButton && button.focus();
			}
		});
	}

	function openPicker(button) {
		var cfg = config(button);
		var article = button.closest('.fcdc-comment');
		var footer = button.closest('.fcdc-actions');
		var reactions = (cfg && cfg.data.reactions) || [];
		var wasOpen = button.getAttribute('aria-expanded') === 'true';

		closePicker(false);

		if (wasOpen || !reactions.length || !footer) {
			return;
		}

		var picker = document.createElement('div');

		picker.className = 'fcdc-react-picker';
		picker.setAttribute('role', 'menu');
		picker._fcdcButton = button;

		reactions.forEach(function (reaction) {
			var mine = article.querySelector('.fcdc-reaction.is-active[data-reaction="' + reaction.name + '"]');
			var pick = document.createElement('button');

			pick.type = 'button';
			pick.className = 'fcdc-react-pick' + (mine ? ' is-active' : '');
			pick.setAttribute('role', 'menuitemcheckbox');
			pick.setAttribute('aria-checked', mine ? 'true' : 'false');
			pick.setAttribute('data-reaction', reaction.name);
			pick.title = reaction.label;
			pick.setAttribute('aria-label', reaction.label);

			// The icon of the icon set of the field, made by the server (an image, a mask or an emoji character)
			pick.innerHTML = reaction.icon || '';
			picker.appendChild(pick);
		});

		footer.appendChild(picker);
		// Above the button, inside the comment on small screens
		picker.style.left = Math.max(0, Math.min(button.offsetLeft - 8, footer.clientWidth - picker.offsetWidth)) + 'px';
		button.setAttribute('aria-expanded', 'true');
		picker.querySelector('button').focus({ preventScroll: true });
	}

	function react(el, reaction) {
		var cfg = config(el);
		var article = el.closest('.fcdc-comment');

		el.disabled = true;

		request(cfg.data, 'dcReact', { comment_id: article.getAttribute('data-id'), reaction: reaction }, true)
			.then(function (data) {
				var old = article.querySelector(':scope > .fcdc-reactions');

				old && old.replaceWith(html(data.html));
			})
			.catch(alertError)
			.finally(function () {
				el.disabled = false;
			});
	}

	function moderate(button) {
		var cfg = config(button);
		var article = button.closest('.fcdc-comment');
		var action = button.getAttribute('data-action');

		if (action === 'trash' && !window.confirm(button.getAttribute('data-confirm') || '?')) {
			return;
		}

		button.disabled = true;

		request(cfg.data, 'dcModerate', { comment_id: article.getAttribute('data-id'), action: action }, true)
			.then(function (data) {
				if (action === 'links_on' || action === 'links_off') {
					var shown = article.querySelector(':scope > .fcdc-text');
					var original = article.querySelector(':scope > .fcdc-original');

					shown && (shown.innerHTML = data.text);
					original && data.original && (original.innerHTML = data.original);
					button.replaceWith(html(data.button));
					return;
				}

				if (action === 'approve') {
					article.classList.remove('is-pending');
					article.querySelectorAll('.fcdc-pending, .fcdc-approve').forEach(function (el) {
						el.remove();
					});
				} else {
					var box = article.closest('.fcdc-box') || document;

					(data.ids || [data.id]).forEach(function (id) {
						var el = box.querySelector('#fcdc-c-' + id);
						var item = el && el.closest('li');

						item ? item.remove() : (el && el.remove());
					});

					var list = box.querySelector && box.querySelector('.fcdc-list');
					var empty = box.querySelector && box.querySelector('.fcdc-empty');

					if (list && empty && !list.children.length) {
						empty.hidden = false;
					}
				}

				updateCounters(cfg.data.key, data.total, data.label);
			})
			.catch(alertError)
			.finally(function () {
				button.disabled = false;
			});
	}


	/* *** Events *** */

	document.addEventListener('click', function (e) {
		var el;

		if (e.target.closest('.fcdc-quote-btn')) {
			insertQuote();
			return;
		}

		if ((el = e.target.closest('[data-fcdc-open]'))) {
			if (el.getAttribute('data-fcdc-open') === 'modal') {
				e.preventDefault();
				openModal(el);
			} else {
				var target = document.getElementById((el.getAttribute('href') || '').slice(1));

				if (target) {
					e.preventDefault();
					target.scrollIntoView({ behavior: 'smooth', block: 'start' });

					var textarea = target.querySelector('.fcdc-form textarea');

					textarea && textarea.focus({ preventScroll: true });
				}
			}
			return;
		}

		// A click outside of the window of the reactions closes it
		if (!e.target.closest('.fcdc-react-picker, .fcdc-react-add')) {
			closePicker(false);
		}

		if ((el = e.target.closest('.fcdc-more'))) {
			loadMore(el, config(el));
		} else if ((el = e.target.closest('.fcdc-reply'))) {
			openReplyForm(el);
		} else if ((el = e.target.closest('.fcdc-cancel'))) {
			el.closest('form').remove();
		} else if ((el = e.target.closest('.fcdc-vote'))) {
			if (el.getAttribute('aria-disabled') === 'true') {
				var voteNote = el.closest('.fcdc-comment').querySelector(':scope > .fcdc-flash');

				voteNote || flash(el.closest('.fcdc-comment'), el.getAttribute('data-fcdc-reason') || '');
			} else {
				vote(el);
			}
		} else if ((el = e.target.closest('.fcdc-react-add, .fcdc-reaction'))) {
			if (el.getAttribute('aria-disabled') === 'true') {
				var reactNote = el.closest('.fcdc-comment').querySelector(':scope > .fcdc-flash');

				reactNote || flash(el.closest('.fcdc-comment'), el.getAttribute('data-fcdc-reason') || '');
			} else if (el.classList.contains('fcdc-react-add')) {
				openPicker(el);
			} else {
				react(el, el.getAttribute('data-reaction'));
			}
		} else if ((el = e.target.closest('.fcdc-react-pick'))) {
			var addButton = el.closest('.fcdc-react-picker')._fcdcButton;

			closePicker(false);
			addButton && react(addButton, el.getAttribute('data-reaction'));
		} else if ((el = e.target.closest('.fcdc-approve, .fcdc-trash, .fcdc-links'))) {
			moderate(el);
		} else if ((el = e.target.closest('.fcdc-bb'))) {
			insertTag(el);
		} else if ((el = e.target.closest('.fcdc-show-replies'))) {
			var thread = el.closest('.fcdc-thread');

			thread.querySelectorAll('[data-fcdc-collapsed]').forEach(function (item) {
				item.hidden = false;
				item.removeAttribute('data-fcdc-collapsed');
			});
			el.remove();
		} else if ((el = e.target.closest('.fcdc-toggle-original'))) {
			var article = el.closest('.fcdc-comment');
			var translated = article.querySelector('.fcdc-text');
			var original = article.querySelector('.fcdc-original');
			var label = el.textContent;

			translated.hidden = !translated.hidden;
			original.hidden = !original.hidden;
			el.textContent = el.getAttribute('data-alt');
			el.setAttribute('data-alt', label);
		}
	});

	// The window of the reactions: Escape closes it, the arrows move between the reactions
	document.addEventListener('keydown', function (e) {
		var picker = e.target.closest && e.target.closest('.fcdc-react-picker');

		if (!picker) {
			return;
		}

		if (e.key === 'Escape') {
			e.preventDefault();
			e.stopPropagation();
			closePicker(true);
		} else if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
			var picks = Array.prototype.slice.call(picker.querySelectorAll('.fcdc-react-pick'));
			var index = picks.indexOf(e.target) + (e.key === 'ArrowRight' ? 1 : -1);

			e.preventDefault();
			picks[(index + picks.length) % picks.length].focus();
		}
	});

	// The Quote button follows the selection (the selection must stay while the button is pressed)
	document.addEventListener('mousedown', function (e) {
		if (e.target.closest('.fcdc-quote-btn')) {
			e.preventDefault();
		}
	});

	['mouseup', 'touchend', 'keyup'].forEach(function (type) {
		document.addEventListener(type, function (e) {
			if (e.target.closest && e.target.closest('.fcdc-quote-btn')) {
				return;
			}

			setTimeout(showQuote, 10);
		});
	});

	document.addEventListener('selectionchange', function () {
		var selection = window.getSelection();

		if (quoteButton && (!selection || selection.isCollapsed)) {
			hideQuote();
		}
	});

	document.addEventListener('submit', function (e) {
		var form = e.target.closest('.fcdc-form');

		if (form) {
			e.preventDefault();
			submitForm(form);
		}
	});

	document.addEventListener('input', function (e) {
		if (e.target.matches('.fcdc-form textarea')) {
			updateCharCounter(e.target);
		}
	});

	document.addEventListener('change', function (e) {
		if (e.target.matches('.fcdc-sort-select')) {
			var cfg = config(e.target);

			reloadList(e.target.closest('.fcdc-box'), cfg, e.target.value);
		}
	});
})();

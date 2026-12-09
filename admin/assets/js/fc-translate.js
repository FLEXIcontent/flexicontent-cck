/**
 * Machine translation in the administration: batch translation of the reviews list,
 * translation of the review edit form, and the API keys of the configuration
 */
(function () {
	'use strict';

	if (window.fcTranslate) return;

	function options() {
		return (window.Joomla && Joomla.getOptions) ? (Joomla.getOptions('flexicontent.translate') || {}) : {};
	}

	function txt(key) {
		return (options().text || {})[key] || key;
	}

	function el(tag, attributes, children) {
		var node = document.createElement(tag);
		Object.keys(attributes || {}).forEach(function (name) {
			if (name === 'text') node.textContent = attributes[name];
			else node.setAttribute(name, attributes[name]);
		});
		(children || []).forEach(function (child) { if (child) node.appendChild(child); });
		return node;
	}

	// POST a task of the translations controller; values can be arrays
	function post(task, values, token) {
		var body = new FormData();
		body.append(token || options().token, '1');
		Object.keys(values).forEach(function (name) {
			var value = values[name];
			if (Array.isArray(value)) value.forEach(function (v) { body.append(name + '[]', v); });
			else body.append(name, value);
		});

		return fetch('index.php?option=com_flexicontent&task=translations.' + task, {
			method: 'POST',
			headers: { 'X-Requested-With': 'XMLHttpRequest' },
			credentials: 'same-origin',
			body: body
		}).then(function (response) {
			return response.text().then(function (text) {
				try {
					return JSON.parse(text);
				} catch (e) {
					// e.g. the session has expired
					throw new Error('HTTP ' + response.status);
				}
			});
		});
	}

	// A modal window: title, content, and buttons ({label, primary, action}) that can be replaced
	function dialog(title) {
		var content = el('div', { 'class': 'fc-translate-content' });
		var footer = el('div', { style: 'display:flex;justify-content:flex-end;gap:8px;margin-top:16px;' });
		var box = el('dialog', { 'class': 'fc-translate-dialog', style: 'width:min(560px,92vw);max-height:85vh;overflow:auto;border:1px solid #cbd5e1;border-radius:8px;padding:20px;' }, [
			el('h3', { text: title, style: 'margin-top:0;' }), content, footer
		]);

		document.body.appendChild(box);
		box.addEventListener('close', function () {
			var closed = box.onfcclose;
			box.remove();
			if (closed) closed();
		});
		box.showModal();

		return {
			box: box,
			content: content,
			buttons: function (buttons) {
				footer.textContent = '';
				buttons.forEach(function (button) {
					var node = el('button', { type: 'button', 'class': 'btn ' + (button.primary ? 'btn-primary' : 'btn-secondary'), text: button.label });
					node.addEventListener('click', button.action);
					footer.appendChild(node);
				});
			},
			close: function () { box.close(); }
		};
	}

	// Checkboxes of languages: [{tag, title, published, note}]
	function languageList(languages) {
		var list = el('fieldset', { style: 'border:0;padding:0;margin:0;' }, [el('legend', { text: txt('BATCH_LANGUAGES'), style: 'font-size:1em;font-weight:600;' })]);

		languages.forEach(function (language) {
			var input = el('input', { type: 'checkbox', value: language.tag, 'class': 'form-check-input', style: 'margin-inline-end:8px;' });
			input.checked = !!language.published;
			list.appendChild(el('label', { style: 'display:block;margin:4px 0;' }, [
				input,
				document.createTextNode(language.title),
				language.note ? el('small', { text: ' (' + language.note + ')', 'class': 'text-muted' }) : null
			]));
		});

		list.selected = function () {
			return Array.prototype.map.call(list.querySelectorAll('input:checked'), function (input) { return input.value; });
		};

		return list;
	}

	function message(text, type) {
		return el('div', { 'class': 'alert alert-' + (type || 'info'), role: 'status', text: text });
	}

	// The engine is not configured
	function showProblem(title) {
		var problem = options().problem;
		if (!problem) return false;
		var window_ = dialog(title);
		window_.content.appendChild(message(problem, 'warning'));
		window_.buttons([{ label: txt('BATCH_CLOSE'), action: window_.close }]);
		return true;
	}


	/* ================================================================
	 *  Reviews list: batch translation
	 * ================================================================ */

	function batch(mode) {
		var title = txt(mode === 'all' ? 'BATCH_UNTRANSLATED' : 'BATCH_SELECTED');
		var selected = Array.prototype.map.call(document.querySelectorAll('input[name="cid[]"]:checked'), function (input) { return input.value; });

		if (mode !== 'all' && !selected.length) {
			var warning = dialog(title);
			warning.content.appendChild(message(txt('BATCH_NONE_SELECTED'), 'warning'));
			warning.buttons([{ label: txt('BATCH_CLOSE'), action: warning.close }]);
			return false;
		}

		if (showProblem(title)) return false;

		var popup = dialog(title);
		var languages = languageList(options().languages || []);
		var overwrite = el('input', { type: 'checkbox', 'class': 'form-check-input', style: 'margin-inline-end:8px;' });
		var warningBox = el('div');

		popup.content.appendChild(el('p', { text: txt(mode === 'all' ? 'BATCH_UNTRANSLATED_DESC' : 'BATCH_SELECTED_DESC') }));
		popup.content.appendChild(languages);
		popup.content.appendChild(el('label', { style: 'display:block;margin-top:12px;' }, [overwrite, document.createTextNode(txt('BATCH_OVERWRITE'))]));
		popup.content.appendChild(warningBox);
		popup.buttons([
			{ label: txt('BATCH_START'), primary: true, action: function () {
				var tags = languages.selected();
				if (!tags.length) {
					warningBox.textContent = '';
					warningBox.appendChild(message(txt('BATCH_NO_LANGUAGE_SELECTED'), 'warning'));
					return;
				}
				run(popup, mode, selected, tags, overwrite.checked ? 1 : 0);
			} },
			{ label: txt('BATCH_CANCEL'), action: popup.close }
		]);

		return false;
	}

	function run(popup, mode, selected, tags, overwrite) {
		var progress = message(txt('BATCH_SEARCHING'));
		var notes = el('div');
		var stopped = false;
		var processed = 0;
		var translated = 0;

		popup.content.textContent = '';
		popup.content.appendChild(progress);
		popup.content.appendChild(notes);
		popup.buttons([{ label: txt('BATCH_STOP'), action: function () { stopped = true; } }]);

		// Closing the window (Esc) stops the batch; the list is reloaded to show the new translations
		popup.box.onfcclose = function () {
			stopped = true;
			if (translated) window.location.reload();
		};

		function finish(text, type) {
			progress.className = 'alert alert-' + type;
			progress.textContent = text;
			popup.buttons([{ label: txt('BATCH_CLOSE'), primary: true, action: popup.close }]);
		}

		function summary(total) {
			return txt('BATCH_PROGRESS').replace('%1', processed).replace('%2', total).replace('%3', translated);
		}

		post((options().kind || 'review') + 'queue', { mode: mode, cid: selected, languages: tags, overwrite: overwrite }).then(function (queue) {
			if (queue.error) throw new Error(queue.error);

			if (queue.nosource) notes.appendChild(message(txt('BATCH_NO_SOURCE').replace('%1', queue.nosource), 'warning'));

			var ids = queue.ids || [];
			var total = ids.length;

			if (!total) return finish(txt('BATCH_NOTHING'), 'info');

			progress.textContent = summary(total);

			function next() {
				if (stopped) return finish(txt('BATCH_STOPPED') + '. ' + summary(total), 'warning');
				if (!ids.length) return finish(txt('BATCH_DONE') + '. ' + summary(total), 'success');

				return post((options().kind || 'review') + 'batch', { cid: ids.splice(0, queue.size || 3), languages: tags, overwrite: overwrite }).then(function (result) {
					if (result.error) throw new Error(result.error);

					processed += result.done;
					translated += result.translated;
					progress.textContent = summary(total);
					(result.errors || []).forEach(function (error) { notes.appendChild(message(error, 'danger')); });

					if (result.fatal) return finish(txt('BATCH_STOPPED') + '. ' + summary(total), 'danger');

					return next();
				});
			}

			return next();
		}).catch(function (error) {
			finish(error.message || String(error), 'danger');
		});
	}


	/* ================================================================
	 *  Review / comment edit form: translate the title and the text into other languages
	 * ================================================================ */

	function field(name) {
		return document.getElementById('jform_' + name);
	}

	function sameLanguage(a, b) {
		return !!a && a.split('-')[0] === b.split('-')[0];
	}

	function form() {
		var title = txt('TRANSLATE_OTHERS');
		if (showProblem(title)) return false;

		var source = field('language') ? field('language').value : '';
		var blocks = {};
		var languages = [];

		document.querySelectorAll('.fc-translation[data-language]').forEach(function (block) {
			var tag = block.getAttribute('data-language');
			if (sameLanguage(source, tag)) return;

			var text = block.querySelector('textarea');
			var known = (options().languages || []).filter(function (language) { return language.tag === tag; })[0];

			blocks[tag] = block;
			languages.push({
				tag: tag,
				title: known ? known.title : tag,
				published: known ? known.published : true,
				note: text && text.value.trim() ? txt('FORM_REPLACES') : ''
			});
		});

		var popup = dialog(title);
		var list = languageList(languages);
		var status = el('div');

		popup.content.appendChild(list);
		popup.content.appendChild(status);

		function report(text, type) {
			status.textContent = '';
			status.appendChild(message(text, type));
		}

		var buttons = [
			{ label: txt('BATCH_START'), primary: true, action: function () {
				var tags = list.selected();
				var values = {
					title: field('title') ? field('title').value : '',
					text: field('text') ? field('text').value : '',
					source: source,
					languages: tags
				};

				if (!tags.length) return report(txt('BATCH_NO_LANGUAGE_SELECTED'), 'warning');
				if (!(values.title + values.text).trim()) return report(txt('FORM_EMPTY'), 'warning');

				report(txt('TRANSLATING'), 'info');
				popup.buttons([{ label: txt('BATCH_CANCEL'), action: popup.close }]);

				// Comments have only a text
				post((options().kind || 'review') + 'text', values).then(function (result) {
					if (!popup.box.isConnected) return; // cancelled meanwhile

					Object.keys(result.translations || {}).forEach(function (tag) {
						if (blocks[tag]) fill(blocks[tag], result.translations[tag]);
					});

					report(result.error || txt('FORM_DONE'), result.error ? 'danger' : 'success');
					popup.buttons([{ label: txt('BATCH_CLOSE'), primary: true, action: popup.close }]);
				}).catch(function (error) {
					report(error.message || String(error), 'danger');
					popup.buttons(buttons);
				});
			} },
			{ label: txt('BATCH_CANCEL'), action: popup.close }
		];

		popup.buttons(buttons);

		return false;
	}

	// Put a machine translation into the fields of a language, it is stored when the review is saved
	function fill(block, translation) {
		var title = block.querySelector('input[type="text"]');
		if (title) title.value = translation.title;
		block.querySelector('textarea').value = translation.text;
		block.querySelector('input[data-machine="engine"]').value = translation.engine;
		block.querySelector('input[data-machine="uptodate"]').value = '1';
		block.open = true;
	}

	// An edited machine translation becomes a manual one
	document.addEventListener('input', function (event) {
		var block = event.target.closest ? event.target.closest('.fc-translation') : null;
		if (!block || event.target.type === 'checkbox') return;
		block.querySelectorAll('input[data-machine]').forEach(function (input) { input.value = ''; });
	});


	/* ================================================================
	 *  Configuration: the API keys of the services. The entered keys of the enabled services are checked when
	 *  the page opens, a key is tested as soon as it is entered, before the configuration is saved
	 * ================================================================ */

	function setting(name) {
		return '[name="jform[translation_' + name + ']"]';
	}

	// The main service of the form, '' if there is none, null if the page has no such choice
	function mainService() {
		var select = document.querySelector(setting('engine'));
		return select ? select.value : null;
	}

	function switchedOn(service) {
		var checked = document.querySelector(setting(service + '_on') + ':checked');
		return !checked || checked.value !== '0';
	}

	// Check the keys that are in use and have not been checked yet
	function checkShownKeys() {
		if (mainService() === '') return;

		document.querySelectorAll('.fc-tkeys .fc-tkey').forEach(function (row) {
			if (row.fcRequest || !row.querySelector('input').value.trim()) return;
			if (!switchedOn(row.closest('.fc-tkeys').getAttribute('data-engine'))) return;
			resetKey(row);
			checkKey(row);
		});
	}

	// Say that another service is used when the main one is switched off
	function mainServiceNote() {
		var old = document.getElementById('fc-tkey-main-off');
		if (old) old.remove();

		var main = mainService();
		if (!main || switchedOn(main)) return;

		var list = document.querySelector('.fc-tkeys[data-engine="' + main + '"]');
		var select = document.querySelector(setting('engine'));
		if (!list) return;

		var box = message(list.getAttribute('data-off-note'), 'warning');
		var place = select.closest('.control-group') || select;
		box.id = 'fc-tkey-main-off';
		place.parentNode.insertBefore(box, place.nextSibling);
	}

	// A setting of the models of a language model service ('models' or 'reasoning'), null for the other services
	function modelSetting(service, name) {
		return document.querySelector(setting(service + '_' + name));
	}

	// Ask for a task about the key of a row; null if the row has been changed meanwhile
	function askKey(row, task) {
		var list = row.closest('.fc-tkeys');
		var number = row.fcRequest;
		var service = list.getAttribute('data-engine');
		var values = { engine: service, key: row.querySelector('input').value.trim() };
		var models = modelSetting(service, 'models');

		if (models) {
			var prompt = document.querySelector(setting('llm_prompt'));
			var reasoning = modelSetting(service, 'reasoning');
			values.models = models.value;
			values.prompt = prompt ? prompt.value : '';
			values.reasoning = reasoning ? reasoning.value : '';

			var fallback = document.querySelector(setting(service + '_fallback') + ':checked');
			if (fallback) values.fallback = fallback.value;
		}

		return post(task, values, list.getAttribute('data-token'))
			.catch(function (error) { return { error: error.message || String(error) }; })
			.then(function (data) { return row.fcRequest === number ? data : null; });
	}

	// Empty the status of a row, the answers that are still awaited are ignored
	function resetKey(row) {
		row.fcRequest = (row.fcRequest || 0) + 1;
		row.querySelector('.fc-tkey-status').textContent = '';
		row.querySelector('.fc-tkey-test').disabled = false;
		row.querySelector('input').classList.remove('is-invalid', 'border-warning');

		var service = row.closest('.fc-tkeys').getAttribute('data-engine');
		['models', 'reasoning'].forEach(function (name) {
			var field = modelSetting(service, name);
			if (field) field.classList.remove('is-invalid');
		});
	}

	// Add a message about a key; a refused key and other problems mark its input too
	function keyMessage(row, state, text) {
		if (!text) return;

		if (state === 'ok' || state === 'usage') {
			row.querySelector('.fc-tkey-status').appendChild(el('div', {
				'class': 'small ' + (state === 'ok' ? 'text-success' : 'text-muted'), style: 'white-space:pre-line;', text: text
			}));
			return;
		}

		var wrong = state === 'key' || state === 'model' || state === 'reasoning';
		var name = { model: 'models', reasoning: 'reasoning' }[state];
		var field = name ? modelSetting(row.closest('.fc-tkeys').getAttribute('data-engine'), name) : null;

		// A wrong model or reasoning effort marks its own field
		if (field) field.classList.add('is-invalid');
		else row.querySelector('input').classList.add(wrong ? 'is-invalid' : 'border-warning');

		var box = message(text, wrong ? 'danger' : 'warning');
		box.style.margin = '6px 0 0 0';
		box.style.padding = '6px 10px';
		row.querySelector('.fc-tkey-status').appendChild(box);
	}

	// The state of a key and its usage, without translating anything.
	// reported: after a test, what it has shown already ('ok' or the reason of its failure)
	function checkKey(row, reported) {
		return askKey(row, 'check').then(function (data) {
			if (!data) return;

			if (data.error) {
				// The failure of the test is shown already
				if (!reported) keyMessage(row, data.state || 'other', data.error);
				return;
			}

			if (data.state === 'limit') {
				if (reported !== 'limit') keyMessage(row, 'limit', data.label);
			} else if (!reported) {
				keyMessage(row, 'ok', data.label);
			}

			keyMessage(row, 'usage', data.usage);
		});
	}

	function testKey(row) {
		resetKey(row);
		if (!row.querySelector('input').value.trim()) return;

		var button = row.querySelector('.fc-tkey-test');
		button.disabled = true;

		askKey(row, 'test').then(function (data) {
			if (!data) return;
			button.disabled = false;

			if (data.error) {
				keyMessage(row, data.reason || 'other', data.error);
			} else {
				var box = message(data.message, 'success');
				box.style.margin = '6px 0 0 0';
				box.style.padding = '6px 10px';
				row.querySelector('.fc-tkey-status').appendChild(box);
			}

			return checkKey(row, data.error ? data.reason || 'other' : 'ok');
		});
	}

	document.addEventListener('click', function (event) {
		var button = event.target.closest ? event.target.closest('.fc-tkeys button') : null;
		if (!button) return;

		var list = button.closest('.fc-tkeys');
		var row = button.closest('.fc-tkey');

		if (button.classList.contains('fc-tkey-add')) {
			var added = list.querySelector('template').content.firstElementChild.cloneNode(true);
			list.insertBefore(added, button);
			added.querySelector('input').focus();
		} else if (button.classList.contains('fc-tkey-remove')) {
			row.remove();
		} else if (button.classList.contains('fc-tkey-test')) {
			testKey(row);
		} else if (button.classList.contains('fc-tkey-show')) {
			var input = row.querySelector('input');
			input.type = input.type === 'password' ? 'text' : 'password';
			button.querySelector('span').className = input.type === 'password' ? 'icon-eye' : 'icon-eye-slash';
		}
	});

	// Put the default prompt back
	document.addEventListener('click', function (event) {
		var button = event.target.closest ? event.target.closest('.fc-tprompt-reset') : null;
		if (!button) return;

		var text = button.closest('.fc-tprompt').querySelector('textarea');
		text.value = text.getAttribute('data-default');
	});

	document.addEventListener('change', function (event) {
		var row = event.target.closest ? event.target.closest('.fc-tkeys .fc-tkey') : null;
		if (row) return testKey(row);

		// Changed models are checked at once, a changed reasoning effort needs a test
		var changed = /^jform\[translation_([a-z]+)_(models|reasoning)\]$/.exec(event.target.name || '');

		if (changed) {
			document.querySelectorAll('.fc-tkeys[data-engine="' + changed[1] + '"] .fc-tkey').forEach(function (row) {
				if (changed[2] === 'reasoning') return testKey(row);
				resetKey(row);
				if (row.querySelector('input').value.trim()) checkKey(row);
			});
			return;
		}

		// The main service, or a service switched on or off
		if (/^jform\[translation_(engine|[a-z]+_on)\]$/.test(event.target.name || '')) {
			mainServiceNote();
			checkShownKeys();
		}
	});

	// A wrong key is seen as soon as the configuration is opened
	mainServiceNote();
	checkShownKeys();

	window.fcTranslate = { batch: batch, form: form };
})();

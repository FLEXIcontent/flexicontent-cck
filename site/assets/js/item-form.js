/** Protect unsaved FLEXIcontent item values, including rich-text editors. */
(function () {
	'use strict';

	// Joomla 5+ logs "Direct access to Joomla.editors.instances is deprecated" on every
	// read of that list. JoomlaEditor.get() lives in an ES module this script cannot
	// reach, and some editors are only registered in the old list, so read the list's
	// own property: the same editor objects on Joomla 4, 5 and 6, without the warning.
	function getEditor(id) {
		var list = window.Joomla && Joomla.editors && Joomla.editors.instances;
		var entry = list && Object.getOwnPropertyDescriptor(list, id);
		return entry ? entry.value : null;
	}

	function init() {
		var form = document.getElementById('adminForm');
		if (!form || form.dataset.fcLeaveGuard) return;
		form.dataset.fcLeaveGuard = '1';
		var interacted = false;
		var leaving = false;
		var submitted = null;

		function snapshot() {
			var values = [];
			var editors = Object.create(null);
			// Reading a rich editor can synchronize its textarea. Read it before
			// FormData so the same edit is not compared in two different states.
			form.querySelectorAll('textarea[id]').forEach(function (field) {
				var editor = getEditor(field.id);
				try {
					if (editor && typeof editor.getValue === 'function') editors[field.name] = editor.getValue();
				} catch (error) { /* Use the textarea while its editor is starting. */ }
			});
			new FormData(form).forEach(function (value, name) {
				if (/^[a-f0-9]{32}$/i.test(name) || /^(task|fc_doajax_submit|fcdata_serialized(?:_count)?)$/.test(name)) return;

				// Banner and Plupload can add or remove idle values during initialization.
				if (value === '' && /^fcb_video_posters\[\d+\]\[(landscape|portrait)\]\[(image|video)\]$/.test(name)) return;
				if (value === '0' && /^custom_.+_uploader_\d+_count$/.test(name)) return;

				if (Object.prototype.hasOwnProperty.call(editors, name)) value = editors[name];
				if (value instanceof File) value = value.name ? [value.name, value.size, value.lastModified].join(':') : '';
				values.push([name, String(value)]);
			});
			return values;
		}

		var saved = snapshot();
		function hasChanges() {
			var current = snapshot();
			return current.length !== saved.length || current.some(function (entry, index) {
				return entry[0] !== saved[index][0] || entry[1] !== saved[index][1];
			});
		}
		// Widgets may finish initializing after DOMContentLoaded. Capture before the first edit.
		function captureInteraction() {
			if (!interacted) { saved = snapshot(); interacted = true; }
		}
		['focusin', 'pointerdown', 'keydown', 'beforeinput'].forEach(function (name) {
			form.addEventListener(name, captureInteraction, true);
		});
		window.addEventListener('load', function () { if (!interacted) saved = snapshot(); }, { once: true });

		form.addEventListener('submit', function (event) {
			if (form.fc_ajax_saving) return;
			submitted = snapshot();
			leaving = !form.doajax_submit;
			setTimeout(function () { if (event.defaultPrevented) leaving = false; }, 0);
		}, true);
		form.addEventListener('flexicontent:save-confirmed', function () {
			if (submitted !== null) saved = submitted;
			submitted = null;
			leaving = false;
		});
		// A field plugin can persist one control without submitting the article.
		// Accept only a unique control and the value confirmed by the server.
		// Reading the live form here would also accept unrelated or later edits.
		form.addEventListener('flexicontent:field-saved', function (event) {
			var field = event.target;
			var value = event.detail && event.detail.value;
			if (field.form !== form || !field.name || typeof value !== 'string'
				|| form.elements.namedItem(field.name) !== field || form.fc_ajax_saving) return;
			var matches = saved.filter(function (entry) { return entry[0] === field.name; });
			if (matches.length === 1) matches[0][1] = value;
		});

		// Cancel is an explicit discard. Validation failures never reach the submit event.
		if (window.Joomla && typeof Joomla.submitbutton === 'function') {
			var submitbutton = Joomla.submitbutton;
			Joomla.submitbutton = function (task) {
				if (/(?:^|\.)cancel$/.test(task || '') && !form.fc_ajax_saving) leaving = true;
				return submitbutton.apply(this, arguments);
			};
		}
		window.addEventListener('beforeunload', function (event) {
			if (navigator.userActivation && !navigator.userActivation.hasBeenActive) return;
			if (!leaving && (form.fc_ajax_saving || hasChanges())) {
				event.preventDefault();
				event.returnValue = '';
			}
		});
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
	else init();
})();

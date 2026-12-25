/**
 * Ordering selectors as a button that opens a side panel (option 'orderby_display').
 *
 * The button is in the HTML of the page, see flexicontent_html::orderby_box_attribs(). The <select> stays in the form,
 * hidden by CSS, and the panel only changes its value. So the page reload, the AJAX
 * ordering and the AJAX filtering work as they do with the dropdown.
 */
(function () {
	'use strict';

	if (window.fcOrderingPanel) return;

	// Older browsers: display the dropdown
	if (!window.HTMLDialogElement) {
		document.documentElement.classList.add('fc_ordering_fallback');
		return;
	}

	var ICON_CLOSE = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>';

	function getBoxes() {
		return Array.prototype.slice.call(document.querySelectorAll('.fc_ordering_panel[data-fc-ordering-title]'));
	}

	function getSelect(box) { return box.querySelector('select'); }

	function make(tag, className, html) {
		var el = document.createElement(tag);
		el.className = className;
		if (tag === 'button') el.type = 'button';
		if (html) el.innerHTML = html;
		return el;
	}

	function setValue(select, value) {
		select.value = value;
		if (select.fc_choices_instance) select.fc_choices_instance.setChoiceByValue(value);
	}

	/* The button shows the ordering only if it is not the default one */
	function refresh(box) {
		var select = getSelect(box), button = box.querySelector('.fc_ordering_btn');
		if (!select || !button) return;
		var option = select.options[select.selectedIndex];
		var chosen = option && option.value !== '' && !option.hasAttribute('data-is-default-value') ? option.text.trim() : '';
		button.classList.toggle('fc_ordering_chosen', !!chosen);
		button.querySelector('.fc_ordering_btn_text').textContent = chosen || box.dataset.fcOrderingButton;
		button.setAttribute('aria-label', chosen ? box.dataset.fcOrderingTitle + ': ' + chosen : box.dataset.fcOrderingTitle);
	}

	function refreshAll() { getBoxes().forEach(refresh); }

	function open(box) {
		var select = getSelect(box);
		var dialog = make('dialog', 'fc_ordering_dialog');
		var head   = make('div', 'fc_ordering_head');
		var title  = make('div', 'fc_ordering_title');
		var close  = make('button', 'fc_ordering_close', ICON_CLOSE);
		var list   = make('ul', 'fc_ordering_list');

		title.textContent = box.dataset.fcOrderingTitle;
		dialog.setAttribute('aria-label', box.dataset.fcOrderingTitle);
		close.setAttribute('aria-label', box.dataset.fcOrderingClose);
		head.appendChild(title);
		head.appendChild(close);

		Array.prototype.forEach.call(select.options, function (option) {
			var item = make('li', ''), button = make('button', 'fc_ordering_option', '<span class="fc_ordering_mark"></span>');
			var text = document.createElement('span');
			text.textContent = option.text.trim();
			button.appendChild(text);
			if (option.value === select.value) button.setAttribute('aria-current', 'true');
			button.addEventListener('click', function () {
				var value = option.value;
				dialog.close();
				if (value === select.value) return;
				setValue(select, value);
				refresh(box);
				select.dispatchEvent(new Event('change', {bubbles: true}));
			});
			item.appendChild(button);
			list.appendChild(item);
		});

		close.addEventListener('click', function () { dialog.close(); });
		// The content covers the whole dialog, so this is a click on the backdrop
		dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
		dialog.addEventListener('close', function () { dialog.remove(); });
		dialog.addEventListener('keydown', function (event) {
			var step = {ArrowDown: 1, ArrowUp: -1}[event.key];
			if (!step) return;
			var buttons = Array.prototype.slice.call(list.querySelectorAll('button'));
			var index = buttons.indexOf(document.activeElement);
			event.preventDefault();
			buttons[index === -1 ? 0 : (index + step + buttons.length) % buttons.length].focus();
		});

		var body = make('div', 'fc_ordering_body');
		body.appendChild(head);
		body.appendChild(list);
		dialog.appendChild(body);

		// Outside the form and the container that AJAX filtering replaces
		document.body.appendChild(dialog);
		dialog.showModal();
		(list.querySelector('[aria-current]') || close).focus();
	}

	window.fcOrderingPanel = {refresh: refreshAll};

	// Delegated, so it also works for a form that was replaced by the AJAX filtering
	document.addEventListener('click', function (event) {
		var button = event.target.closest ? event.target.closest('.fc_ordering_btn') : null;
		var box = button && button.closest('.fc_ordering_panel');
		if (box && getSelect(box)) open(box);
	});

	// The value was changed with the dropdown, or restored after a page load
	document.addEventListener('fc:orderingComplete', refreshAll);
	document.addEventListener('fc:orderingRestored', refreshAll);

	// Back button: the browser may bring back the value that was chosen just before leaving, but the list is the older one
	window.addEventListener('pageshow', function () {
		if (window.fcAjaxOrdering) return refreshAll();
		getBoxes().forEach(function (box) {
			var select = getSelect(box), applied = box.dataset.fcOrderingValue;
			if (select && select.value !== applied && Array.prototype.some.call(select.options, function (o) { return o.value === applied; })) {
				setValue(select, applied);
			}
			refresh(box);
		});
	});
})();

	/* Content types selected in the form of a text search input (name contenttypes[]: hidden inputs, checkboxes or select), used to limit the suggestions */
	function fc_ac_form_types(input)
	{
		var node = input && input.jquery ? input[0] : input;
		var form = node && node.form ? node.form : null;
		if (!form) return '';
		var vals = [];
		var els = form.querySelectorAll('[name="contenttypes[]"], [name="contenttypes"]');
		for (var i = 0; i < els.length; i++)
		{
			var e = els[i];
			if (e.tagName === 'SELECT')
			{
				for (var j = 0; j < e.options.length; j++) if (e.options[j].selected) vals.push(e.options[j].value);
			}
			else if ((e.type !== 'checkbox' && e.type !== 'radio') || e.checked) vals.push(e.value);
		}
		var chosen = vals.filter(function(v) { return parseInt(v) > 0; });
		if (!chosen.length)
		{
			var scope = form.querySelectorAll('[name="searchtypes[]"]');
			for (var k = 0; k < scope.length; k++) chosen.push(scope[k].value);
		}
		return chosen.join(',');
	}

	/* Rich suggestions options (module config) for the simple auto-complete */
	function fc_ac_rich_params(input)
	{
		var node = input && input.jquery ? input[0] : input;
		if (!node || node.getAttribute('data-fc_ac_rich') !== '1') return {};

		var get = function(name, fallback) {
			var val = node.getAttribute('data-fc_ac_' + name);
			return (val === null || val === '') ? fallback : val;
		};

		return {
			ac_rich:          1,
			ac_image_source:  get('image_source', 'auto'),
			ac_image_field:   get('image_field', ''),
			ac_image_width:   get('image_width', 60),
			ac_image_height:  get('image_height', 60),
			ac_image_method:  get('image_method', 1),
			ac_image_position: get('image_position', 'left'),
			ac_title_maxlen:  get('title_maxlen', 60),
			ac_info_source:   get('info_source', 'module'),
			ac_info_fields:   get('info_fields', ''),
			ac_info_signature: get('info_signature', ''),
			ac_info_labels:   get('info_labels', 1),
			ac_info_maxlen:   get('info_maxlen', 80)
		};
	}

	/* Suggestion dropdown width from the module option / CSS variable */
	function fc_ac_dropdown_width(input)
	{
		var node = input && input.jquery ? input[0] : input;
		if (!node) return '';

		var val = node.getAttribute('data-fc_ac_width');
		if (val === null || val === '') {
			val = window.getComputedStyle(node).getPropertyValue('--fc-ac-width');
			if (val) val = val.trim();
		}
		if (!val) return '';

		return /^[0-9.]+$/.test(val) ? val + 'px' : val;
	}

	/* Apply the configured width and always cap the dropdown to the viewport */
	function fc_ac_apply_dropdown_width(input, element)
	{
		var node = element && element.jquery ? element[0] : element;
		if (!node || !node.style) return;

		node.style.maxWidth = 'calc(100vw - 2rem)';

		var width = fc_ac_dropdown_width(input);
		if (width) {
			node.style.width = width;
			node.style.minWidth = '';
		}
	}

	/* Escape a plain text value before injecting it into suggestion HTML */
	function fc_ac_escape_html(str)
	{
		return String(str === null || typeof str === 'undefined' ? '' : str)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	/* Build the rich suggestion inner HTML (image + title + fields) */
	function fc_ac_render_item_html(item, opts)
	{
		opts = opts || {};

		// Only item-title suggestions are enriched, other sources stay plain text
		if (!item.title_display && !item.image && !item.fields) {
			return '<div>' + fc_ac_escape_html(item.text || '') + '</div>';
		}

		var title = item.title_display || item.text || '';
		var pos_class = opts.ac_image_position === 'right' ? ' fc_ac_pos_right' : ' fc_ac_pos_left';
		var html = '<div class="fc_ac_item_inner' + pos_class + '">';
		var show_labels = parseInt(opts.ac_info_labels, 10) === 1;

		if (item.image) {
			var w = parseInt(opts.ac_image_width, 10) || 60;
			var h = parseInt(opts.ac_image_height, 10) || 60;
			var method_class = parseInt(opts.ac_image_method, 10) === 1 ? ' fc_ac_thumb_crop' : ' fc_ac_thumb_scale';
			html += '<div class="fc_ac_thumb' + method_class + '">'
				+ '<img src="' + fc_ac_escape_html(item.image) + '" width="' + w + '" height="' + h + '"'
				+ ' style="width:' + w + 'px;height:' + h + 'px;"'
				+ ' alt="' + fc_ac_escape_html(title) + '" loading="lazy" />'
				+ '</div>';
		}

		html += '<div class="fc_ac_content">';
		html += '<div class="fc_ac_title">' + fc_ac_escape_html(title) + '</div>';

		if (item.fields && item.fields.length) {
			html += '<div class="fc_ac_infos">';
			for (var i = 0; i < item.fields.length; i++) {
				var f = item.fields[i] || {};
				html += '<span class="fc_ac_info">';
				if (show_labels && f.label) {
					html += '<span class="fc_ac_info_label">' + fc_ac_escape_html(f.label) + ':</span> ';
				}
				html += '<span class="fc_ac_info_value">' + fc_ac_escape_html(f.value) + '</span>';
				html += '</span>';
			}
			html += '</div>';
		}

		html += '</div></div>';
		return html;
	}

	/* Set a cookie */
	function fc_setCookie(cookieName, cookieValue, nDays, samesite="lax")
	{
		var today = new Date();
		var expire = new Date();
		var path = window.location.hostname;
		if (nDays==null || nDays<0) nDays=0;

		if (nDays)
		{
			expire.setTime(today.getTime() + 3600000*24*nDays);
			document.cookie = cookieName+"="+encodeURIComponent(cookieValue) + ";samesite=" + samesite + ";path=" + path + ";expires=" + expire.toGMTString();
		} else {
			document.cookie = cookieName+"="+encodeURIComponent(cookieValue) + ";samesite=" + samesite + ";path=" + path;
		}
		//alert(cookieName+"="+encodeURIComponent(cookieValue) + ";path=" + path);
	}

	/* Get a cookie */
	function fc_getCookie(cookieName)
	{
		let matched = document.cookie.match(new RegExp('(^|;\\s*)' + cookieName + '=([^;]+)'));
		return matched ? decodeURIComponent(matched[2]) : '';
	}


	function tableOrdering( order, dir, task )
	{
		var form = document.getElementById("adminForm");

		form.filter_order.value 	= order;
		form.filter_order_Dir.value	= dir;

		var form = document.getElementById("adminForm");

		adminFormPrepare(form, 2, task);
	}

	function getSEFurl(loader_el, loader_html, form, url_to_load, autosubmit_msg, autosubmit)
	{
		var loader = document.getElementById(loader_el);
		if (loader) loader.innerHTML = loader_html;
		fetch(url_to_load)
		.then(function(response) {
			return response.text();
		})
		.then(function(responseText) {
			form.action = responseText;
			form.setAttribute('data-fcform_action', responseText);
			if (autosubmit) {
				if (loader) loader.insertAdjacentHTML('beforeend', autosubmit_msg || '');
				adminFormPrepare(form, 2);
			} else {
				if (loader) loader.innerHTML = '';
			}
		})
		.catch(function(err) {
			FlexiForm.alert('Error fetching: ' + err);
		});
	}


	// Check whether the form holds at least one usable (non default, non empty) filter value
	function fcHasFilterValue(form)
	{
		if (!form || !form.elements) return false;

		for (var i=0; i<form.elements.length; i++)
		{
			var element = form.elements[i];
			if (typeof element.name === "undefined" || element.name === null || !element.name) continue;
			if (!element.name.match(/^(filter.*|cids|letter|clayout|limit|orderby|orderby_2nd|listall|q|searchword|p|searchphrase|areas\[\]|contenttypes\[\]|searchtypes\[\]|txtflds|o|ordering)$/)) continue;

			if ( element.type=='radio' || element.type=='checkbox' )
			{
				if ( !element.checked ) continue;
				if ( element.getAttribute('data-is-default-value') == '1' ) continue;
				if ( element.value != '' ) return true;
			}
			else if ( element.type=='select-multiple' )
			{
				for (var p=0; p < element.options.length; p++)
					if ( element.options[p].selected && element.options[p].value !== '' ) return true;
			}
			else if ( element.type=='select-one' )
			{
				var selected_opt = element.options[element.selectedIndex];
				if ( selected_opt && selected_opt.getAttribute('data-is-default-value') ) continue;
				if ( element.value != '' ) return true;
			}
			else if ( element.value != '' )
			{
				return true;
			}
		}

		return false;
	}


	function adminFormPrepare(form, postprep, task)
	{
		var extra_action = '';

		var fcform_action = form.getAttribute('data-fcform_action');
		if (fcform_action === null)
		{
			fcform_action = form.getAttribute('action');
			form.setAttribute('data-fcform_action', fcform_action);
		}

		var var_sep = fcform_action.match(/\?/) ? '&' : '?';

		for (i=0; i<form.elements.length; i++)
		{
			var element = form.elements[i];
			if (typeof element.name === "undefined" || element.name === null || !element.name) continue;

			// No need to add the default values for ordering, to the URL
			if (element.name=='filter_order' && element.value=='i.title') continue;
			if (element.name=='filter_order_Dir' && element.value=='ASC') continue;

			var matches = element.name.match(/^(filter.*|cids|letter|clayout|limit|orderby|orderby_2nd|listall|q|searchword|p|searchphrase|areas\[\]|contenttypes\[\]|searchtypes\[\]|txtflds|o|ordering)$/);
			if (!matches) continue;
			// A multiple select has no single value: its selection is handled below.
			// An empty select.value only means that its placeholder option is still selected.
			if (element.type != 'select-multiple' && element.value == '') continue;

			if ( (element.type=='radio' || element.type=='checkbox') )
			{
				if ( !element.checked ) continue;
				if ( element.getAttribute('data-is-default-value') == '1' )
				{
					if (postprep==2) element.disabled = true;
					continue;
				}
			}
			if ( element.type=='select-one' )
			{
				var selected_opt = element.options[element.selectedIndex];
				if ( selected_opt && selected_opt.getAttribute('data-is-default-value') )
				{
					if (postprep==2) element.disabled = true;
					continue;
				}
			}

			if ( element.type=='select-multiple' )
			{
				for (var p=0; p < element.length; p++)
				{
					if ( ! element.options[p].selected ) continue;
					// The empty option is the placeholder, it must not be sent as a filter value
					if ( element.options[p].value === '' ) continue;
					extra_action += var_sep + element.name.replace("[]","") + '[' + ']=' + encodeURIComponent(element.options[p].value);
					var_sep = '&';
				}
			}
			else
			{
				var element_value = element.value;
				if ( element.classList.contains('fc_iscalendar') && typeof JoomlaCalendar !== 'function' )
				{
					var frmt = '%Y-%m-%d';
					var date = Date.parseDate(element.value || element.innerHTML, frmt);
					if (postprep==2) element.value = date.print(frmt, true);
					element_value = date.print(frmt, true);
				}
				extra_action += var_sep + element.name + '=' + encodeURIComponent(element_value);
				var_sep = '&';
			}
		}

		var fc_uid = fc_getCookie('fc_uid');
		if (extra_action)
		{
      if (fc_uid != '')
  			extra_action += var_sep + 'cc' + '=' + fc_uid;
      else
  			extra_action += var_sep + 'cc' + '=' + 'p';
		}
		form.action = fcform_action + extra_action;  //alert(form.action);

		if (typeof postprep !== "undefined" && postprep !== null && postprep!=0)
		{
			if (postprep==2)
			{
				var fc_filter_form_blocker = document.getElementById("fc_filter_form_blocker");
				// Never navigate to the unfiltered url while a filter value is set,
				// the filter would be silently dropped
				if (extra_action === '' && !!!task && !fcHasFilterValue(form))
					window.location.href = fcform_action;
				else
					form.submit( task );
				if (fc_filter_form_blocker)
				{
					fc_filter_form_blocker.style.display = "block";
					fc_progress(95, fc_filter_form_blocker.querySelector('.fc_blocker_bar'));
				}
			}
			else if (postprep==1)
			{
				var form_id = form.getAttribute('id');
				var warn_el = document.getElementById(form_id+'_submitWarn');
				if (warn_el) warn_el.style.display = "inline-block";
			}
		}
	}

	function adminFormClearFilters (form)
	{
		for(i=0; i<form.elements.length; i++)
		{
			var element = form.elements[i];
			if (typeof element.name === "undefined" || element.name === null || !element.name) continue;

			if (element.name=='filter_order') {	element.value='i.title'; continue; }
			if (element.name=='filter_order_Dir') { element.value='ASC'; continue; }

			var matches = element.name.match(/(filter[.]*|letter)/);
			if (matches)
			{
				if (window.jQuery && window.jQuery.fn && element.s2) {
					window.jQuery(element).select2('val', '');
				} else if (window.fc_use_choicesjs && window.fc_choices_instances) {
					var instanceKey = element.id || element.name;
					var instance = window.fc_choices_instances[instanceKey];
					if (instance) {
						instance.removeActiveItems();
					}
				} else {
					element.value = '';
				}
			}
		}
	}

	if (typeof window.fcRemoveSingleFilter !== 'function') {
		window.fcRemoveSingleFilter = function(fieldName, el) {
			var form = el.closest('form') || document.getElementById('adminForm') || document.getElementById('searchForm');
			if (!form) return;
			var fields = form.querySelectorAll(
				'[name="' + fieldName + '"],' +
				'[name="' + fieldName + '[]"],' +
				'[name="' + fieldName + '[1]"],' +
				'[name="' + fieldName + '[2]"]'
			);
			if (fields.length) {
				for (var i = 0; i < fields.length; i++) {
					var f = fields[i];
					if (f.tagName === 'SELECT') {
						f.selectedIndex = 0;
						if (window.fc_use_choicesjs && window.fc_choices_instances) {
							var instanceKey = f.id || f.name;
							var instance = window.fc_choices_instances[instanceKey];
							if (instance) instance.removeActiveItems();
						} else if (window.jQuery && window.jQuery.fn && window.jQuery.fn.select2 && (f.s2 || (f.nextElementSibling && f.nextElementSibling.className.indexOf('select2-container') !== -1))) {
							window.jQuery(f).val(null).trigger('change');
						}
					} else {
						f.value = '';
					}
				}
				if (typeof adminFormPrepare === 'function') {
					adminFormPrepare(form, 2);
				} else {
					form.submit();
				}
			}
		};
	}

	function fc_toggleClass(ele, cls, fc_all) {
		var inputs = ele.parentNode.parentNode.getElementsByTagName('input');
		var input_0 = inputs[0];
		if (typeof fc_all === "undefined" || fc_all === null || !fc_all)
		{
			if ( ele.checked ) {
				ele.nextElementSibling.classList.add(cls);
				ele.parentNode.classList.add('fc_checkradio_checked');
			} else {
				ele.nextElementSibling.classList.remove(cls);
				ele.parentNode.classList.remove('fc_checkradio_checked');
			}
		  // Handle disabling 'select all' checkbox (if it exists), not needed but to make sure ...
		  if (input_0.value=='') {
				input_0.checked = false;
				input_0.nextElementSibling.classList.remove(cls);
				input_0.parentNode.classList.remove('fc_checkradio_checked');
		  }
		}
		else
		{
			for (var i = 0; i < inputs.length; ++i) {
				var input_i = inputs[i];
				input_i.checked = false;
				input_i.nextElementSibling.classList.remove(cls);
				input_i.parentNode.classList.remove('fc_checkradio_checked');
			}
		  // Handle highlighting (but not enabling) 'select all' checkbox
			ele.checked = true;
			ele.nextElementSibling.classList.add(cls);
			ele.parentNode.classList.add('fc_checkradio_checked');
		}
		//alert('done fc_toggleClass()');
	}

	function fc_toggleClassGrp(ele, cls, fc_all) {
		var inputs = ele.parentNode.parentNode.getElementsByTagName('input');
		if (typeof fc_all === "undefined" || fc_all === null || !fc_all)
		{
			for (var i = 0; i < inputs.length; ++i) {
				var input_i = inputs[i];
				if ( input_i.checked ) {
					input_i.nextElementSibling.classList.add(cls);
					input_i.parentNode.classList.add('fc_checkradio_checked');
				} else {
					input_i.nextElementSibling.classList.remove(cls);
					input_i.parentNode.classList.remove('fc_checkradio_checked');
				}
			}
		}
		else
		{
			for (var i = 0; i < inputs.length; ++i) {
				var input_i = inputs[i];
				input_i.nextElementSibling.classList.remove(cls);
				input_i.parentNode.classList.remove('fc_checkradio_checked');
			}
		  // Handle highlighting (but not enabling) 'select all' radio button
			ele.nextElementSibling.classList.add(cls);
			ele.parentNode.classList.add('fc_checkradio_checked');
		}
		//alert('done fc_toggleClassGrp()');
	}


	function fc_progress(percent, element) {
		if (!element) return;
		var bar = element.querySelector ? element.querySelector('div') : null;
		if (!bar) bar = element;
		// Reading the width also lays out the screen that was just shown, so the transition starts from the bar's current width
		var progressBarWidth = percent * (element.offsetWidth || 100) / 100;
		bar.style.transition = 'width 5s';
		bar.style.width = progressBarWidth + 'px';
		bar.innerHTML = '';
	}



document.addEventListener('DOMContentLoaded', function() {

	// case-insensitive contains() helper (replaces jQuery.expr :contains_ci_fc)
	function fcContainsCI(text, needle) {
		return (text || "").toUpperCase().indexOf((needle || "").toUpperCase()) >= 0;
	}

	// Add instant text type filter to lists
	var listWrappers = document.querySelectorAll('div.fc_list_filter_wrapper');
	for (var w = 0; w < listWrappers.length; w++) {
		var wrapper = listWrappers[w];
		var list = wrapper.querySelector('ul');
		if (!list) continue;
		// prepend text filter input to the list
		var form = document.createElement('form');
		form.className = 'fc_instant_filter';
		form.setAttribute('action', '#');
		var input = document.createElement('input');
		input.className = 'fc_field_filter fc_label_internal fc_instant_filter fc_autosubmit_exclude';
		input.type = 'text';
		input.setAttribute('data-fc_label_text', Joomla.JText._('FLEXI_TYPE_TO_FILTER'));
		form.appendChild(input);
		wrapper.insertBefore(form, wrapper.firstChild);

		var filterInput = input;
		filterInput.addEventListener('change', function() {
			var filter = filterInput.value;
			var lis = list.querySelectorAll('li:not(.fc_checkradio_checked):not(.fc_checkradio_special)');
			for (var l = 0; l < lis.length; l++) {
				var li = lis[l];
				var label = li.querySelector('label');
				var show = !filter || fcContainsCI(label ? label.textContent : '', filter);
				li.style.display = show ? '' : 'none';
			}
		});
		filterInput.addEventListener('keyup', function() {
			filterInput.dispatchEvent(new Event('change'));
		});
	}


	// Initialize internal labels
	var labelInputs = document.querySelectorAll('input.fc_label_internal');
	for (var li = 0; li < labelInputs.length; li++) {
		var labelEl = labelInputs[li];
		var fc_label_text = labelEl.getAttribute('data-fc_label_text');
		if (!fc_label_text) fc_label_text = labelEl.getAttribute('fc_label_text');
		if (!fc_label_text) continue;
		var _label = (fc_label_text.length >= 27) ? fc_label_text.substring(0, 25) + '...' : fc_label_text;

		var labelSpan = document.createElement('span');
		labelSpan.className = 'fc_has_inner_label fc_has_inner_label_input';
		labelSpan.textContent = _label;
		labelEl.parentNode.insertBefore(labelSpan, labelEl);
		if (labelEl.value && labelEl.value.length > 0) {
			var labelPrev = labelEl.previousElementSibling;
			if (labelPrev) labelPrev.style.display = 'none';
		}
	}

	var labelInputs2 = document.querySelectorAll('input.fc_label_internal');
	for (var li2 = 0; li2 < labelInputs2.length; li2++) {
		(function(el) {
			el.addEventListener('focus', function() {
				var fc_label_text = el.getAttribute('data-fc_label_text');
				if (!fc_label_text) fc_label_text = el.getAttribute('fc_label_text');
				if (!fc_label_text) return;
				var prev = el.previousElementSibling;
				if (prev) prev.style.display = 'none';
				el.style.opacity = "1";
			});
			el.addEventListener('change', function() {
				var fc_label_text = el.getAttribute('data-fc_label_text');
				if (!fc_label_text) fc_label_text = el.getAttribute('fc_label_text');
				if (!fc_label_text) return;
				var prev = el.previousElementSibling;
				if (el.value && el.value.length) {
					if (prev) prev.style.display = 'none';
					el.style.opacity = "1";
				} else {
					if (prev) prev.style.display = '';
					el.style.opacity = "0.5";
				}
			});
			el.addEventListener('blur', function() {
				var fc_label_text = el.getAttribute('data-fc_label_text');
				if (!fc_label_text) fc_label_text = el.getAttribute('fc_label_text');
				if (!fc_label_text) return;

				var previous_value = el.getAttribute('data-previous_value');
				if (typeof previous_value !== "undefined" && previous_value != el.value) {
					el.dispatchEvent(new Event('change'));
				}

				var prev = el.previousElementSibling;
				if (el.value && el.value.length) {
					if (prev) prev.style.display = 'none';
					el.style.opacity = "1";
				} else {
					if (prev) prev.style.display = '';
					el.style.opacity = "0.5";
				}
			});
		})(labelInputs2[li2]);
	}

	// handle calender fields being changed by popup calendar
	var calIcons = document.querySelectorAll('input + button .icon-calendar');
	for (var ci = 0; ci < calIcons.length; ci++) {
		var calBtn = calIcons[ci].parentElement;
		var calInput = calBtn.previousElementSibling;
		calBtn.addEventListener('click', function() {
			var newCalendar = typeof JoomlaCalendar === 'function';
			var el = calInput;
			el.setAttribute('data-previous_value', el.value);

			// Set a singular variable for the current input field
			if (!newCalendar)
			{
				Calendar.prototype.__currentCalendarInput = el;
			}
			else
			{
				JoomlaCalendar.prototype.__currentCalendarInput = el;
			}
			//el.focus(); // Set document.activeElement so that close handler of calendar will find it
		});
	}


	if (typeof JoomlaCalendar !== "undefined")
	{
		var oldFunc = JoomlaCalendar.prototype.close;
		JoomlaCalendar.prototype.close = function()
		{
			var oldFuncResult = oldFunc.apply(this, arguments);
			var el = JoomlaCalendar.prototype.__currentCalendarInput; //document.activeElement;
			if (!!el)
			{
				var previous_value = el.getAttribute('data-previous_value');
				if (typeof previous_value !== "undefined" && previous_value != el.value)
				{
					el.dispatchEvent(new Event('change'));
				}
			}
			return oldFuncResult;
		}
	}

	else if (typeof Calendar !== "undefined" && typeof Calendar.prototype.callCloseHandler === 'function')
	{
		var oldFunc = Calendar.prototype.callCloseHandler;
		Calendar.prototype.callCloseHandler = function()
		{
			var oldFuncResult = oldFunc.apply(this, arguments);
			var el = Calendar.prototype.__currentCalendarInput; //document.activeElement;
			var previous_value = el.getAttribute('data-previous_value');
			if (typeof previous_value !== "undefined" && previous_value != el.value)
			{
				el.dispatchEvent(new Event('change'));
			}
			return oldFuncResult;
		}
	}

	var fc_select_pageSize = 10;

	// add Simple text search autocomplete
	var fc_ui_autocomplete_available = (typeof jQuery !== 'undefined' && typeof jQuery.ui != 'undefined' && typeof jQuery.ui.autocomplete==='function');
	if (fc_ui_autocomplete_available) {
		var theElements = jQuery("input.fc_index_complete_simple");
		theElements.each(function () {
			var acWidget = jQuery.ui.autocomplete( {
				source: function( request, response ) {
					var el = jQuery(this.element);
					var el_lang = el.attr('data-txt_ac_lang') ? el.attr('data-txt_ac_lang') : '';
					var el_cid  = el.attr('data-txt_ac_cid')  ? el.attr('data-txt_ac_cid')  : (parseInt(FC_URL_VARS['cid']) || 0);
					var el_cids = el.attr('data-txt_ac_cids') ? el.attr('data-txt_ac_cids') : FC_URL_VARS['cids'];
					var el_types = fc_ac_form_types(el);
					var el_usesubs = parseInt(el.attr('data-txt_ac_usesubs')) || 0;
					jQuery.ajax({
						url: (jroot_url_fc + "components/com_flexicontent/tasks/core.php"),
						dataType: "json",
						data: jQuery.extend({
							type: (el.hasClass('fc_adv_complete') ? "adv_index" : "basic_index"),
							task: "txtautocomplete",
							pageSize: fc_select_pageSize,
							text: request.term,
							lang: el_lang,
							cid: el_cid,
							cids: el_cids,
							types: el_types,
							usesubs: el_usesubs
						}, fc_ac_rich_params(el)),
						success: function( data ) {
							//console.log( '... done' );
							response( jQuery.map( data.Matches, function( item ) {
								return jQuery.extend({}, item, {
									/*label: item.item_id +': '+ item.text,*/
									label: item.text,
									value: item.text
								});
							}));
						}
					});
				},
				delay: 200,
				minLength: 1,
				select: function( event, ui ) {
					//console.log( ui.item  ?  "Selected: " + ui.item.label  :  "Nothing selected, input was " + this.value);
					var ele = event.target;
					jQuery(ele).val(ui.item.value); // set value before triggering change
					jQuery(ele).trigger('change');
				},
				open: function() {
					jQuery( this ).removeClass( "ui-corner-all" ).addClass( "ui-corner-top" );
					jQuery(this).removeClass('working');
					if (acWidget.menu && acWidget.menu.element) fc_ac_apply_dropdown_width(this, acWidget.menu.element);
				},
				close: function() {
					jQuery( this ).removeClass( "ui-corner-top" ).addClass( "ui-corner-all" );
				},
				search: function() {
					//console.log( 'quering ... ' );
					jQuery(this).addClass('working');
				}
			}, this );

			if (acWidget && typeof acWidget._renderItem === 'function') {
				acWidget._renderItem = function( ul, item ) {
					var opts = fc_ac_rich_params(this.element);
					var link = jQuery('<a>').append(opts.ac_rich ? fc_ac_render_item_html(item, opts) : jQuery('<div>').text(item.label));
					return jQuery('<li>').append(link).appendTo(ul);
				};
			}
		});
	}

	// Simple text search autocomplete (VANILLA equivalent, used when jQuery UI is not
	// loaded e.g. Choices.js front mode; keeps legacy jQuery UI autocomplete untouched)
	if ( !fc_ui_autocomplete_available ) {
		var acSimpleInputs = document.querySelectorAll('input.fc_index_complete_simple');
		for (var afi = 0; afi < acSimpleInputs.length; afi++) {
			(function(el) {

				// Current element search attributes (data-* with FC_URL_VARS fallback)
				function acGetAttrs() {
					return {
						lang:    el.getAttribute('data-txt_ac_lang') ? el.getAttribute('data-txt_ac_lang') : '',
						cid:     el.getAttribute('data-txt_ac_cid')  ? el.getAttribute('data-txt_ac_cid')  : (typeof FC_URL_VARS !== 'undefined' ? (parseInt(FC_URL_VARS['cid']) || 0) : 0),
						cids:    el.getAttribute('data-txt_ac_cids') ? el.getAttribute('data-txt_ac_cids') : (typeof FC_URL_VARS !== 'undefined' ? (FC_URL_VARS['cids'] || '') : ''),
						types:   fc_ac_form_types(el),
						usesubs: parseInt(el.getAttribute('data-txt_ac_usesubs')) || 0
					};
				}

				var dropdown = document.createElement('ul');
				dropdown.className = 'fc_ac_dropdown';
				dropdown.setAttribute('role', 'listbox');
				dropdown.style.display = 'none';
				document.body.appendChild(dropdown);

				var acItems = [];
				var acActiveIndex = -1;
				var acSearchTimer = null;
				var acInFlight = null;
				var acRichOpts = fc_ac_rich_params(el);

				// Read an option from data-fc_ac_* attribute, else from --fc-ac-* CSS variable, else fallback
				function acOption(attr, cssvar, fallback) {
					var val = el.getAttribute(attr);
					if (val === null || val === '') {
						val = window.getComputedStyle(el).getPropertyValue(cssvar);
						if (val) val = val.trim();
					}
					return (val === null || val === '') ? fallback : val;
				}

				function acPosition() {
					// Allow fully manual positioning via data-fc_ac_autopos="0" / --fc-ac-autopos: manual
					var autopos = acOption('data-fc_ac_autopos', '--fc-ac-autopos', 'auto');
					if (autopos === '0' || autopos === 'manual' || autopos === 'none') return;

					var rect = el.getBoundingClientRect();

					// Optional explicit width (data-fc_ac_width / --fc-ac-width), else match the input width
					fc_ac_apply_dropdown_width(el, dropdown);
					if (!fc_ac_dropdown_width(el)) {
						dropdown.style.width = '';
						dropdown.style.minWidth = rect.width + 'px';
					}

					// Optional offsets (data-fc_ac_offset_x / --fc-ac-offset-x, data-fc_ac_offset_y / --fc-ac-offset-y)
					var offX = parseFloat(acOption('data-fc_ac_offset_x', '--fc-ac-offset-x', 0)) || 0;
					var offY = parseFloat(acOption('data-fc_ac_offset_y', '--fc-ac-offset-y', 0)) || 0;
					dropdown.style.left = (rect.left + window.pageXOffset + offX) + 'px';
					dropdown.style.top  = (rect.bottom + window.pageYOffset + offY) + 'px';
				}

				function acHighlight(idx) {
					for (var i = 0; i < acItems.length; i++) {
						acItems[i].classList.toggle('is-active', i === idx);
					}
					acActiveIndex = idx;
					if (acItems[idx] && acItems[idx].scrollIntoView) {
						acItems[idx].scrollIntoView({ block: 'nearest' });
					}
				}

				function acRender(results) {
					dropdown.innerHTML = '';
					acItems = [];
					acActiveIndex = -1;
					if (!results || !results.length) {
						dropdown.style.display = 'none';
						return;
					}
					for (var i = 0; i < results.length; i++) {
						(function(idx, item) {
							var li = document.createElement('li');
							li.className = 'fc_ac_item';
							li.setAttribute('role', 'option');
							li._fcAcItem = item;
							if (acRichOpts.ac_rich) {
								li.innerHTML = fc_ac_render_item_html(item, acRichOpts);
							} else {
								li.textContent = item.text;
							}
							li.addEventListener('mousedown', function(e) {
								e.preventDefault();
								acSelect(item, 'click');
							});
							li.addEventListener('mouseenter', function() {
								acHighlight(idx);
							});
							dropdown.appendChild(li);
							acItems.push(li);
						})(i, results[i]);
					}
					dropdown.style.display = 'block';
					acPosition();
				}

				function acSelect(item, source) {
					if (!item) return;
					el.value = item.text;
					acClose();

					var proceed = true;

					// Click selection fires a cancelable custom event, so integrators can
					// launch the search (or any other action) on selection.
					if (source === 'click' && typeof CustomEvent !== 'undefined') {
						proceed = el.dispatchEvent(new CustomEvent('fc:autocomplete:select', {
							bubbles: true,
							cancelable: true,
							detail: { input: el, item: item, text: item.text, value: item.text, source: source }
						}));
					}

					if (proceed) {
						el.dispatchEvent(new Event('change'));
					}
				}

function acClose() {
				if (acSearchTimer) clearTimeout(acSearchTimer);
				dropdown.style.display = 'none';
				dropdown.innerHTML = '';
				acItems = [];
				acActiveIndex = -1;
				el.classList.remove('working');
			}

			function acSubmitForm() {
				var f = el.form;
				if (!f) return;
				if (typeof f.requestSubmit === 'function') {
					try { f.requestSubmit(); return; } catch (eF) {}
				}
				f.submit();
			}

				function acSearch() {
					var term = el.value;
					if (acSearchTimer) clearTimeout(acSearchTimer);
					if (!term || term.length < 1) {
						acClose();
						return;
					}
					var attrs = acGetAttrs();
					el.classList.add('working');
					acSearchTimer = setTimeout(function() {
						var params = new URLSearchParams();
						params.set('type', el.classList.contains('fc_adv_complete') ? 'adv_index' : 'basic_index');
						params.set('task', 'txtautocomplete');
						params.set('text', term);
						params.set('pageSize', fc_select_pageSize);
						params.set('lang', attrs.lang);
						params.set('cid', attrs.cid);
						params.set('cids', attrs.cids);
						params.set('types', attrs.types);
						params.set('usesubs', attrs.usesubs);
						for (var rp in acRichOpts) {
							if (acRichOpts.hasOwnProperty(rp)) params.set(rp, acRichOpts[rp]);
						}

						var abortable = (typeof AbortController !== 'undefined');
						if (abortable) {
							if (acInFlight) acInFlight.abort();
							acInFlight = new AbortController();
						}
						var opts = { headers: { 'X-Requested-With': 'XMLHttpRequest' } };
						if (abortable) opts.signal = acInFlight.signal;

						fetch(jroot_url_fc + "components/com_flexicontent/tasks/core.php?" + params.toString(), opts)
							.then(function(response) { return response.json(); })
							.then(function(data) {
								el.classList.remove('working');
								acRender(data && data.Matches ? data.Matches : []);
							})
							.catch(function(err) {
								if (err && err.name === 'AbortError') return;
								el.classList.remove('working');
							});
					}, 200);
				}

				el.addEventListener('input', acSearch);
				el.addEventListener('keydown', function(e) {
					if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
						if (dropdown.style.display === 'none' || !acItems.length) return;
						e.preventDefault();
						if (e.key === 'ArrowDown') {
							acHighlight((acActiveIndex + 1) % acItems.length);
						} else {
							acHighlight((acActiveIndex - 1 + acItems.length) % acItems.length);
						}
					} else if (e.key === 'Enter') {
						// Enter always validates (submits) the form. If a suggestion is
						// highlighted, select it first so the search uses the chosen term.
						e.preventDefault();
						if (dropdown.style.display !== 'none' && acActiveIndex >= 0 && acItems[acActiveIndex]) {
							acSelect(acItems[acActiveIndex]._fcAcItem || { text: acItems[acActiveIndex].textContent });
						} else {
							acClose();
						}
						acSubmitForm();
					} else if (e.key === 'Escape' || e.key === 'Tab') {
						acClose();
					}
				});
				el.addEventListener('blur', function() {
					setTimeout(acClose, 150);
				});
				document.addEventListener('mousedown', function(e) {
					var t = e.target;
					if (t === el || dropdown.contains(t)) return;
					el.classList.remove('working');
					dropdown.style.display = 'none';
				}, true);
				window.addEventListener('resize', function() {
					if (dropdown.style.display !== 'none') acPosition();
				});

			})(acSimpleInputs[afi]);
		}
	}

	// add Tag-Like text search autocomplete
	if (window.fc_use_choicesjs || (typeof jQuery !== 'undefined' && typeof jQuery('input.fc_index_complete_tlike').select2 !== 'undefined')) {
		if (window.fc_use_choicesjs) {
			var tlikeInputs = document.querySelectorAll('input.fc_index_complete_tlike');
			for (var tl = 0; tl < tlikeInputs.length; tl++) {
				(function(el) {
					if (!el.parentNode || el.getAttribute('data-fc_choices_init') === '1') return;

					var select = document.createElement('select');
					select.multiple = true;
					select.className = el.className;
					select.id = (el.id || ('fc_tlike_' + tl)) + '_choices';
					var ariaLabel = el.getAttribute('aria-label');
					if (ariaLabel) select.setAttribute('aria-label', ariaLabel);

					if (el.value) {
						el.value.split(' ').forEach(function(val) {
							if (val.trim()) {
								var option = document.createElement('option');
								option.value = val.trim();
								option.text = val.trim();
								option.selected = true;
								option.setAttribute('selected', '');
								select.appendChild(option);
							}
						});
					}

					el.parentNode.insertBefore(select, el.nextSibling);
					el.type = 'hidden';
					el.setAttribute('data-fc_choices_init', '1');

					// FLEXIcontent's own Choices.js, even when another copy replaced window.Choices
					var choicesInstance = new (window.fc_Choices || Choices)(select, {
						maxItemCount: -1,
						placeholderValue: Joomla.JText._('FLEXI_TYPE_TO_LIST'),
						searchPlaceholderText: Joomla.JText._('FLEXI_TYPE_TO_LIST'),
						searchChoices: false,
						paste: true,
						removeItemButton: true,
						shouldSort: false
					});

					if (choicesInstance.dropdown && choicesInstance.dropdown.element) {
						fc_ac_apply_dropdown_width(el, choicesInstance.dropdown.element);
					}

					// The submitted words are the picked words, followed by the text that is still in the box:
					// text that was not picked from the suggestions is searched too, as it is with the plain text box
					var syncValue = function() {
						var values = choicesInstance.getValue(true);
						if (!Array.isArray(values)) values = values ? [values] : [];
						var typed = choicesInstance.input && choicesInstance.input.element ? choicesInstance.input.element.value.trim() : '';
						if (typed && values.indexOf(typed) === -1) values = values.concat(typed);
						el.value = values.join(' ');
					};
					select.addEventListener('change', syncValue);
					select.addEventListener('addItem', syncValue);
					select.addEventListener('removeItem', syncValue);
					// Picking a suggestion empties the box without an input event, the "change" event that follows it updates the value
					if (choicesInstance.input && choicesInstance.input.element) {
						choicesInstance.input.element.addEventListener('input', syncValue);
					}

					// AJAX search
					var searchTimeout = null;
					select.addEventListener('search', function(e) {
						var searchTerm = e.detail.value;
						if (searchTimeout) clearTimeout(searchTimeout);
						if (!searchTerm || searchTerm.length < 1) return;

						searchTimeout = setTimeout(function() {
							var type = el.classList.contains('fc_adv_complete') ? "adv_index" : "basic_index";
							var params = {
								type: type,
								task: "txtautocomplete",
								text: searchTerm,
								pageSize: typeof fc_select_pageSize !== 'undefined' ? fc_select_pageSize : 50,
								pageNum: 1,
								lang: (el.getAttribute('data-txt_ac_lang') ? el.getAttribute('data-txt_ac_lang') : ''),
								cid:  (el.getAttribute('data-txt_ac_cid')  ? el.getAttribute('data-txt_ac_cid')  : (typeof FC_URL_VARS !== 'undefined' ? (parseInt(FC_URL_VARS['cid']) || 0) : 0)),
								cids: (el.getAttribute('data-txt_ac_cids') ? el.getAttribute('data-txt_ac_cids') : (typeof FC_URL_VARS !== 'undefined' ? FC_URL_VARS['cids'] : '')),
								types: fc_ac_form_types(el),
								usesubs: (parseInt(el.getAttribute('data-txt_ac_usesubs')) || 0)
							};

							fetch(jroot_url_fc + "components/com_flexicontent/tasks/core.php?" + new URLSearchParams(params), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
								.then(function(response) { return response.json(); })
								.then(function(data) {
									var resultChoices = (data && data.Matches ? data.Matches : []).map(function(m) {
										return { value: m.id, label: m.text };
									});
									choicesInstance.setChoices(resultChoices, 'value', 'label', true);
								});
						}, 200);
					});

					// Store instance for external access
					select.fc_choices_instance = choicesInstance;
					el.fc_choices_instance = choicesInstance;
					window.fc_choices_instances = window.fc_choices_instances || {};
					window.fc_choices_instances[select.id] = choicesInstance;
					window.fc_choices_instances[el.id || el.name] = choicesInstance;
				})(tlikeInputs[tl]);
			}
		} else {
			// Select2 AJAX autocomplete (legacy)
			jQuery('input.fc_index_complete_tlike').select2(
			{
				placeholder: Joomla.JText._('FLEXI_TYPE_TO_LIST'),
				multiple: true,
				minimumInputLength: 1,
				separator: " ",
				allowClear: true,

				initSelection : function (element, callback) {
					var data = [];
					jQuery(element.val().split(" ")).each(function () {
						data.push({id: this, text: this});
					});
					callback(data);
				},

				ajax: {
					quietMillis: 200,
					url: (jroot_url_fc + "components/com_flexicontent/tasks/core.php"),
					dataType: 'json',
					//Our search term and what page we are on
					data: function (term, page) {
						return {
							type: (jQuery(this).hasClass('fc_adv_complete') ? "adv_index" : "basic_index"),
							task: "txtautocomplete",
							text: term,
							pageSize: fc_select_pageSize,
							pageNum: page,
							lang: (jQuery(this).attr('data-txt_ac_lang') ? jQuery(this).attr('data-txt_ac_lang') : ''),
							cid:  (jQuery(this).attr('data-txt_ac_cid')  ? jQuery(this).attr('data-txt_ac_cid')  : (parseInt(FC_URL_VARS['cid']) || 0)),
							cids: (jQuery(this).attr('data-txt_ac_cids') ? jQuery(this).attr('data-txt_ac_cids') : FC_URL_VARS['cids']),
							types: fc_ac_form_types(this),
							usesubs: (parseInt(jQuery(this).attr('data-txt_ac_usesubs')) || 0)
						};
					},
					results: function (data, page) {
						//Used to determine whether or not there are more results available,
						//and if requests for more data should be sent in the infinite scrolling
						var more = (page * fc_select_pageSize) < data.Total;
						return { results: data.Matches, more: more };
					}
				}
			});
		}
	}

	// No select library on the page: show the hidden input of the tag-style box as a plain text box, so that a text can be typed
	else {
		var tlikePlain = document.querySelectorAll('input.fc_index_complete_tlike[type=hidden]');
		for (var tp = 0; tp < tlikePlain.length; tp++) tlikePlain[tp].type = 'text';
	}



	fc_recalculateWindow();
});


// recalculate window width/height and window scrollbars
function fc_recalculateWindow()
{
	// Set these to hidden to force scrollbar recalculation when we set to auto
	/*document.documentElement.style.overflow = "hidden";
	document.body.style.overflow = "hidden";

	// make sure widht & height is automatic
	document.documentElement.style.height = "auto";
	document.documentElement.style.width  = "auto";
	document.body.style.height = "auto";
	document.body.style.width  = "auto";

	setTimeout(function() {
		document.documentElement.style.overflow = "";  // firefox, chrome, ie11+
		document.body.style.overflow = "";
	}, 100);*/

	// reset popup overlay containers ... TODO add more ?
	var overlayContainer = document.getElementById('OverlayContainer');
	if (overlayContainer) overlayContainer.style.height = (document.body.offsetHeight) + 'px';
}


function fc_replaceUrlParam(url, paramName, paramValue)
{
	var pattern = new RegExp('('+paramName+'=).*?(&|$)');
	return (url.search(pattern)>=0) ?
		url.replace(pattern,'$1' + paramValue + '$2') :
		url + (url.indexOf('?')>0 ? '&' : '?') + paramName + '=' + paramValue;
}



// redirect contents (cc param) after cookie mis-match
if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', fc_checkContentCookie);
} else {
	fc_checkContentCookie();
}

function fc_checkContentCookie() {
	var cc = (typeof FC_URL_VARS != "undefined" && 'cc' in FC_URL_VARS ? FC_URL_VARS['cc']: '');
	var fc_uid = fc_getCookie('fc_uid');
	var base_url = !!jbase_url_fc ? jbase_url_fc : '';

	if (cc!='' && fc_uid!=cc)
	{
		var staleUrl = window.location.href;
		newUrl = fc_replaceUrlParam(staleUrl, 'cc', fc_uid);
		window.location.replace(newUrl);
		document.body.innerHTML = '<div style="display:none;">' + Joomla.JText._('FLEXI_UPDATING_CONTENTS') + ' <img id="loading_img" src="'+base_url+'components/com_flexicontent/assets/images/ajax-loader.gif"></div>';
	}
}

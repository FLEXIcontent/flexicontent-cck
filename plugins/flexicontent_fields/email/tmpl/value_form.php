<?php
if (!defined('FLEXI_NO_SITE_ASSETS'))
{
	\Joomla\CMS\HTML\HTMLHelper::_('behavior.formvalidator');
	\Joomla\CMS\HTML\HTMLHelper::_('bootstrap.modal');
}

// Create field's HTML
$field->{$prop} = array();
$n = 0;

foreach ($values as $value)
{

	// Basic sanity check for a valid email address
	$value['addr'] = !empty($value['addr']) && strpos($value['addr'], '@') !== false ? $value['addr'] : '';

	// Skip empty value, adding an empty placeholder if field inside in field group
	if ( empty($value['addr']) )
	{
		if ( $is_ingroup )
		{
			$field->{$prop}[$n++]	= '';
		}
		continue;
	}

	// If not using property or property is empty, then use default property value
	// NOTE: default property values have been cleared, if (propertyname_usage != 2)
	$addr = $value['addr'];
	$text = @$value['text'];
	$text = ($usetitle && strlen($text))  ?  $text  :  $default_title;

	if ( !strlen($text) || !$usetitle )
	{
		$text = \Joomla\CMS\String\PunycodeHelper::emailToUTF8($addr);  // email in Punycode to UTF8, for the purpose of displaying it
		$text_is_email = 1;
	}
	else
	{
		$text_is_email = strpos($text,'@') !== false;
	}

	// Create field's display
	$LPN = 'viewlayout_';  // Layout Parameter Name
	$submit_class   = $field->parameters->get($LPN . 'submit_class', 'btn');
	$label_position = $field->parameters->get($LPN . 'label_position', '');

	// Label position
	switch ($label_position)
	{
		case 'top': $class = 'label-top'; break;
		case 'placeholder': $class = 'placeholder'; break;
		default: $class=''; break;
	}

	// Add styles for label position
	$document = \Joomla\CMS\Factory::getApplication()->getDocument();
	$styleurl = 'plugins/flexicontent_fields/email/css/style.css';
	if (!defined('FLEXI_NO_SITE_ASSETS')) $document->getWebAssetManager()->registerAndUseStyle('plg_flexicontent_fields_email.style', $styleurl);

	// Use paremeters to decide if email should be cloaked and if we need a mailto: link

	// Title form display
	$titleform         = \Joomla\CMS\Language\Text::_($field->parameters->get($LPN . 'title_form', ''));
	$display_titleform = $field->parameters->get($LPN . 'display_title_form', 0);

  // Modal display 
	// TODO replace joomla modal for flexicontent modal base on jquery
	$view = $app->input->getCmd('flexi_callview', ($realview ?: 'item'));
	$use_modal = $field->parameters->get($LPN . 'use_modal', 1);
	$use_modal_in_view = $field->parameters->get($LPN . 'use_modal_in_view', 'both');
	$modal_button_text = \Joomla\CMS\Language\Text::_($field->parameters->get($LPN . 'modal_button_text', 'FLEXI_FIELD_EMAIL_MODAL_BUTTON_CONTENT'));
	$modal_button_class = $field->parameters->get($LPN . 'modal_button_class', 'btn btn-info');
	$modal_height = $field->parameters->get($LPN . 'modal_height', 400);
	$modal_width = $field->parameters->get($LPN . 'modal_width', 400);

	/* Adapt modal to J3 BS2 or J4 BS5 */
	$datatoggle  = FLEXI_J40GE ? "data-bs-toggle" : "data-toggle";
	$datatarget  = FLEXI_J40GE ? "data-bs-target" : "data-target";
	$datadismiss = FLEXI_J40GE ? "data-bs-dismiss" : "data-dismiss";
	$class_close = FLEXI_J40GE ? "btn-close" : "close";

	// display title in header modal (not double display)
	if ($use_modal == 1 && $display_titleform ){
		$titleformD='';
	}else {
			$titleformD = '<LEGEND>'.$titleform.'</LEGEND>';
	}

	// Fake id form, cut email on @ use start of email plus add a random id
	// so that if we have 2 forms in same page but with same email author
	$eparts =  explode('@', $addr);
	$formid = 'fcemail_' . bin2hex(random_bytes(8));
    $recipient_key = flexicontent_email_security::recipientKey($item->id, $field->id, $addr, $app->get('secret'));


	if (
		($use_modal == 1 && $view=='item' && $use_modal_in_view =='item') ||
		($use_modal == 1 && $view=='category' && $use_modal_in_view =='category') ||
		($use_modal == 1 && $use_modal_in_view =='both')
	)
	{
		$modal_header = "
		<button id='modal_info' $datatoggle='modal' $datatarget='#myModal$formid' class='$modal_button_class' >$modal_button_text</button>
		<div id='myModal$formid' class='modal hide fade' role='dialog'  tabindex='-1' role='dialog' aria-labelledby='contact' aria-hidden='true'>
		<div class='modal-dialog modal-dialog-centered modal-fullscreen-sm-down' style='max-width:$modal_width;max-height:$modal_width;'>
		<div class='modal-content'>
			<div class='modal-header'>
				<h5 class='modal-title' id='exampleModalLabel'>$titleform </h5>
				<button type='button' class='$class_close' $datadismiss='modal' aria-label='Close'></button>
		  </div>
		  <div class='modal-body'>
		";
		$modal_footer = "		
					</div>
				</div>
			</div>
		</div>
		";
	}
	else
	{
		$modal_header = '';
		$modal_footer = '';
	}

	// Consent field
	$consent_field_display = (int) $field->parameters->get($LPN . 'display_consent', 1);
	$consent_field_text    = $field->parameters->get($LPN . 'text_consent', 'FLEXI_FIELD_EMAIL_CONSENT_LABEL_VALUE');
	$consent_field_link    = $field->parameters->get($LPN . 'link_consent', '');
	$consent_field = '';

	if ($consent_field_display)
	{
		// The label holds only text, so a click on it ticks this form's checkbox. A link inside the label would
		// take the click (it opened the consent page instead), so the consent link, when set, follows the label.
		$consent_field_link = trim((string) $consent_field_link);
		$consent_field = '
			<div class="field form-group control-group">
				<input type="checkbox" id="consent-'.$formid.'" name="consent" value="consent" class="required">
				<label for="consent-'.$formid.'">'. \Joomla\CMS\Language\Text::_($consent_field_text).'</label>'
				. ($consent_field_link !== ''
					? ' <a href="'.htmlspecialchars($consent_field_link, ENT_QUOTES, 'UTF-8').'" target="_blank" rel="noopener noreferrer" class="fc-consent-link">'. \Joomla\CMS\Language\Text::_('JGLOBAL_READ_MORE').'</a>'
					: '') . '
			</div>
		';
	}

	//Captcha
	$display_captcha = (int) $field->parameters->get($LPN . 'display_captcha', 0);
	$captcha_plgname = $display_captcha ? $app->get('captcha') : '0';
	$captcha_html    = '';

    if ($display_captcha)
    {
        // Fail closed for this form without breaking the rest of the item page.
        try
        {
            $captcha = $captcha_plgname && $captcha_plgname !== '0' ? \Joomla\CMS\Captcha\Captcha::getInstance($captcha_plgname) : null;
            $captcha_display = $captcha ? $captcha->display('captcha', 'captcha_' . $formid, 'required') : '';
        }
        catch (\Exception $error)
        {
            $captcha_display = '';
        }
        if (!is_string($captcha_display) || trim($captcha_display) === '')
        {
            $field->{$prop}[$n++] = '<p class="alert alert-warning fc-contact-unavailable">'
                . htmlspecialchars(\Joomla\CMS\Language\Text::_('Contact form temporarily unavailable. Please try again later.'), ENT_QUOTES, 'UTF-8') . '</p>';
            if (!$multiple) break;
            continue;
        }
        $captcha_html = '<div class="captcha form-group control-group">' . $captcha_display . '</div>';
    }


	$fields_display = '';
	$list_fields    = $field->parameters->get($LPN . 'form_fields');

	if ($list_fields)
	{
		foreach ($list_fields as $list_fields_idx => $list_field)
		{
			//print_r ($list_field);

			// Check and create required class
			$required = $list_field->field_required ? 'required' : '';

			// Create JText value
			$field_label = \Joomla\CMS\Language\Text::_($list_field->field_label);

			// Create field id
			$field_id = preg_replace("#[^a-zA-Z-0-9_]#", "", \Joomla\CMS\Language\Text::_($list_field->field_name));

			// Create field name
			$field_name = $formid.'['.\Joomla\CMS\Language\Text::_($list_field->field_name).']';

			// Create field value
			$field_value = preg_replace("#[^a-zA-Z-0-9]#", "", \Joomla\CMS\Language\Text::_($list_field->field_value));

			// Placeholder
			$placeholder = ($label_position === 'placeholder') ? ' placeholder="' . $list_field->field_label . '"' : '';

			switch ($list_field->field_type)
			{
				case 'text':
					$fields_display .= '<div class="'.$field_id.' field field_text form-group control-group"><label for="'.$field_id.'" class="'.$class.'">'.$field_label.'</label><input type="text" name="'.$field_name.'" id="'.$field_id.'" '.$placeholder.' aria-label="'.$field_label.'" class="form-control '.$required.'" style="margin:0"></div>';
					break;

				case 'email':
					$fields_display .= '<div class="'.$field_id.' field field_email form-group control-group"><label for="'.$field_id.'" class="'.$class.'">'.$field_label.'</label><input type="email" name="'.$field_name.'" id="'.$field_id.'" '.$placeholder.' aria-label="'.$field_label.'" class="form-control '.$required.' validate-email" style="margin:0"></div>';
					break;

				case 'date':
					$fields_display .= '<div class="'.$field_id.' field field_date form-group control-group"><label for="'.$field_id.'" class="'.$class.'">'.$field_label.'</label><input type="date" name="'.$field_name.'" id="'.$field_id.'" '.$placeholder.' aria-label="'.$field_label.'" class="form-control '.$required.'" style="margin:0"></div>';
					break;

				case 'datetime-local':
					$fields_display .= '<div class="'.$field_id.' field field_datetime form-group control-group"><label for="'.$field_id.'" class="'.$class.'">'.$field_label.'</label><input type="datetime-local" name="'.$field_name.'" id="'.$field_id.'" '.$placeholder.' aria-label="'.$field_label.'" class="form-control '.$required.'" style="margin:0"></div>';
					break;

				case 'textarea':
					$fields_display .= '
						<div class="' . $field_id . ' field field_textarea form-group control-group">
							<label for="'.$field_id.'" class="'.$class.'">'.$field_label.'</label>
							<textarea rows="4" cols="50" name="'.$field_name.'" '.$placeholder.' aria-label="'.$field_label.'"
								id="'.$field_id.'" class="form-control '.$required.'" style="width: 100%; margin: 0;">
							</textarea>
						</div>';
					break;

				case 'radio':
					$values_field = explode(";;",$list_field->field_value);
					$fields_display .= '<div class="'.$field_id.' field field_radio form-group control-group"><label for="'.$field_id.'" class="'.$class.'-radio">'.$list_field->field_label.'</label>';

					foreach ($values_field as $value_field)
					{
						$value =  \Joomla\CMS\Language\Text::_($value_field);
						$fields_display .= '<input type="radio" value="'.$value.'" name="'.$field_name.'" aria-label="'.$value.'" style="margin:0" class="form-control"><label for="'.$field_id.'">'.$value.'</label>';
					}

					$fields_display .='</div>';
					break;

				case 'checkbox':
					$values_field = explode(";;",$list_field->field_value);
					$fields_display .= '<div class="'.$field_id.' field field_checkbox form-group control-group"><label for="'.$field_id.'" class="'.$class.'-checkbox">'.$list_field->field_label.'</label>';

					foreach ($values_field as $value_field)
					{
						$value = \Joomla\CMS\Language\Text::_($value_field);
						$fields_display .= '<input type="checkbox" value="'.$value.'" name="'.$field_name.'[]" class="form-control" aria-label="'.$value.'" style="margin:0" ><label for="'.$field_id.'">'.$value.'</label>'; //TODO add required system
					}
					$fields_display .='</div>';
					break;

				case 'select':
					$values_field = explode(";;",$list_field->field_value);
					$select_label = ($class == 'placeholder') ? $field_label : \Joomla\CMS\Language\Text::_('FLEXI_SELECT');
					$fields_display .= '<div class="'.$field_id.' field field_select form-group control-group" ><label for="'.$field_id.'" class="'.$class.'" style="margin:0">'.$field_label.'</label><select id="'.$field_name.'" name="'.$field_name.'" aria-label="'.$field_label.'" class="form-control"><option value="">'.$select_label.'</option>';//TODO add required system

					foreach ($values_field as $value_field)
					{
						$value = \Joomla\CMS\Language\Text::_($value_field);
						$fields_display .='<option value="'.$value.'">'.\Joomla\CMS\Language\Text::_($value_field).'</option>';
					}
					$fields_display .='</select></div>';
					break;

				case 'file':
					$values_field = explode(";;",$list_field->field_value);

					if (!empty($values_field[1]) && $values_field[1] === 'multiple')
					{
						$uploadmode = 'multiple';
						$maxupload  = 'data-max="'.$values_field[2].'"';
					}
					else
					{
						$uploadmode='';
						$maxupload  ='';
					}

					// Placehoder is already printed because needed for js alert
					$fields_display .= '<div class="'.$field_id.' field field_file form-group control-group"><label for="'.$field_id.'" class="'.$class.'">'.$field_label.'</label><input type="file" name="'.$field_name.'[]" accept="'.$values_field[0].'" id="'.$field_id.'" placeholder="'.$list_field->field_label.'" aria-label="'.$field_label.'" class="inputfile '.$required.'" '.$uploadmode.' style="margin:0"  '.$maxupload.' ></div>';
					break;

				case 'phone':
					$values_field = explode(";;",$list_field->field_value);

					$fields_display .= '<div class="'.$field_id.' field field_phone form-group control-group"><label for="'.$field_id.'" class="'.$class.'">'.$field_label.'</label><input type="tel" name="'.$field_name.'" id="'.$field_id.'" pattern="[0-9]{3} [0-9]{3} [0-9]{4}" '.$placeholder.' aria-label="'.$field_label.'" class="form-control '.$required.'" style="margin:0"> nnn nnn nnnn </div>';
					break;

				case 'hidden':
					// We use 'text' as type + STYLE display-none instead of 'hidden' as type,
					// because of troubles getting value via JINPUT on post data
					$fields_display .= '<input type="text" name="'.$field_name.'" id="'.$field_id.'" value="'.$field_value.'" style="display: none;">';
					break;

				case 'freehtml':
					$fields_display .= '<div class="'.$field_id.' field field_html form-group control-group"><p>'.$field_label.'</p><p>'.\Joomla\CMS\Language\Text::_($list_field->field_value).'</p></div>';
					break;

				case 'url':
					$fields_display .= '<div class="'.$field_id.' field field_url form-group control-group"><label for="'.$field_id.'" class="'.$class.'">'.$field_label.'</label><input type="url" name="'.$field_name.'" pattern="'.$list_field->field_value.'" id="'.$field_id.'" '.$placeholder.' aria-label="'.$field_label.'" class="form-control '.$required.'" style="margin:0"></div>';
					break;

				case 'range':
					$values_field = explode(';;', $list_field->field_value);
					$fields_display .= '<div class="'.$field_id.' field field_range form-group control-group"><label for="'.$field_id.'" class="'.$class.'">'.$field_label.'</label><input type="range" name="'.$field_name.'" min="'.$values_field[0].'" max="'.$values_field[1].'" step="'.$values_field[2].'" id="'.$field_id.'" '.$placeholder.' aria-label="'.$field_label.'" class="form-control '.$required.'" style="margin:0"></div>';
					break;
			}
		}
	}

	$html = '
	'.$modal_header.'
		<form id="contact-form-'.$formid.'" method="POST" class="form-validate" enctype="multipart/form-data">
			<fieldset>
				'.$titleformD.'
				'.$fields_display.'
				'.$consent_field.'
				'.$captcha_html.'
				<div class="form-group control-group submit-button">
				<input type="submit" name="submit" value="'.\Joomla\CMS\Language\Text::_('FLEXI_FIELD_EMAIL_SUBMIT_LABEL_VALUE').'" class="'.$submit_class.'">
				</div>
				<input type="hidden" name="emailtask" value="plg.email.submit" />
				<input type="hidden" name="formid" value="'.$formid.'" />
                <input type="hidden" name="recipient_key" value="'.$recipient_key.'" />
                <input type="hidden" name="itemid" value="'.(int) $item->id.'" />
                <input type="hidden" name="fieldid" value="'.(int) $field->id.'" />
				<input type="hidden" name="return" value="" />
				'.\Joomla\CMS\HTML\HTMLHelper::_("form.token").'
			</fieldset>
		</form>
		'.$modal_footer.(defined('FLEXI_NO_SITE_ASSETS') ? '' : '
        <script>
        (function () {
            const form = document.getElementById("contact-form-'.$formid.'");
            form.addEventListener(\'submit\', function (event) {
                form.querySelectorAll("input[type=file]").forEach(function (input) {
                    const maximum = Number(input.dataset.max || 1);
                    if (input.files.length > maximum) {
                        event.preventDefault();
                        input.setCustomValidity("Too many attachments");
                        input.reportValidity();
                    } else {
                        input.setCustomValidity("");
                    }
                });
            });
        })();
        </script>
    ');

	// Add prefix / suffix
	$field->{$prop}[$n]	= $pretext . $html . $posttext;

	$n++;
	if (!$multiple) break;  // multiple values disabled, break out of the loop, not adding further values even if the exist
}
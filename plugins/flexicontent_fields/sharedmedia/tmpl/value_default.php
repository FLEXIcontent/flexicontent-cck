<?php

$n = 0;

foreach ($values as $value)
{
	// Skip empty value but add empty placeholder if inside fieldgroup
	if ( empty($value) )
	{
		if ($is_ingroup)
		{
			$field->{$prop}[$n++] = '';
		}
		continue;
	}
	//echo '<pre>'; print_r($value); echo '</pre>';

	// Compatibility with deprecated fields
	if (empty($value['api_type'])) $value['api_type'] = isset($value['videotype']) ? $value['videotype'] : (isset($value['audiotype']) ? $value['audiotype'] : '');
	if (empty($value['media_id']))  $value['media_id']  = isset($value['videoid'])   ? $value['videoid']   : (isset($value['audioid'])   ? $value['audioid']   : '');

	// Skip empty value but add empty placeholder if inside fieldgroup
	if ( (empty($value['api_type']) || empty($value['media_id'])) && empty($value['embed_url']) )
	{
		if ($is_ingroup)
		{
			$field->{$prop}[$n++] = '';
		}
		continue;
	}

	$duration = (int) ($value['duration'] ?? 0);
	if ($display_duration && $duration)
	{
		$h = $duration >= 3600  ?  intval($duration/3600)  :  0;
		$m = $duration >= 60    ?  intval($duration/60 - $h*60)  :  0;
		$s = $duration - $m*60 -$h*3600;
		$duration_str  = $h > 0  ? $h.":" : "";
		$duration_str .= str_pad($m,2,'0',STR_PAD_LEFT).':';
		$duration_str .= str_pad($s,2,'0',STR_PAD_LEFT);
	}
	else $duration_str = '';

	// Create field's html
	$html_meta = '
		'.($display_title  && !empty($value['title'])  ? '<h'.$headinglevel.'>' . htmlspecialchars((string) $value['title'], ENT_QUOTES, 'UTF-8') . '</h'.$headinglevel.'>' : '') .'
		'.($display_author && !empty($value['author']) ? '<span class="label text-white bg-info label-info label-small fc_sm_author-lbl">'.\Joomla\CMS\Language\Text::_('Author').'</span> <b class="fc_sm_author">' . htmlspecialchars((string) $value['author'], ENT_QUOTES, 'UTF-8') . '</b> ' : '') .'
		'.($duration_str ? '<span class="label text-white bg-info label-info label-small fc_sm_duration-lbl">'.\Joomla\CMS\Language\Text::_('Duration').'</span> <b class="fc_sm_duration">'.$duration_str.'</b> ' : '') .'
		'.($display_description && !empty($value['description']) ? '<div class="description">' . htmlspecialchars((string) $value['description'], ENT_QUOTES, 'UTF-8') . '</div>' : '');

	$player_id     = 'player-' . $field->name . '_' . $item->id . '_' . $n;
	$player_params = '';//'&origin=http://localhost';
	$player_html   = '';

	if (!empty($value['embed_url']) && (empty($value['media_id']) || empty($value['api_type'])))
	{
		$embed_url = flexicontent_security::safeUrl($value['embed_url']);
		$_show_related = '';
		$_show_srvlogo = '';
	}
	else
	{
		$content_id = (string) $value['media_id'];
		if (in_array($value['api_type'], array('youtube', 'vimeo', 'dailymotion'), true) && !preg_match('/^[a-zA-Z0-9_-]+$/D', $content_id)) continue;
		switch($value['api_type'])
		{
			case 'youtube':
				$embed_url = '//www.youtube' . ($privacy_embeed ? '-nocookie' : '') . '.com/embed/' . $content_id;
				$_show_related = '&amp;rel=0';
				$_show_srvlogo = '&amp;modestbranding=1&amp;maxwidth=0';
				//$player_params = '&amp;origin=https://plyr.io&amp;iv_load_policy=3&amp;playsinline=1&amp;showinfo=0&amp;rel=0&amp;enablejsapi=1';
				//$player_html   = '<div class="fc_use_plyr" id="' . $player_id . '" data-plyr-provider="youtube" data-plyr-embed-id="' . $content_id . '"></div>';
				break;
			case 'vimeo':
				$embed_url = '//player.vimeo.com/video/' . $content_id;
				$_show_related = '';
				$_show_srvlogo = '';
				//$player_params = '&amp;loop=false&amp;byline=false&amp;portrait=false&amp;title=false&amp;speed=true&amp;transparent=0&amp;gesture=media';
				//$player_html   = '<div class="fc_use_plyr" id="' . $player_id . '" data-plyr-provider="vimeo" data-plyr-embed-id="' . $content_id . '"></div>';
				break;
			case 'dailymotion':
				$embed_url = '//www.dailymotion.com/embed/video/' . $content_id;
				$_show_related = '&amp;related=0';
				$_show_srvlogo = '&amp;logo=0';
				break;
			default:  // For embed.ly , the full URL is inside content ID
				$embed_url = flexicontent_security::safeUrl($content_id);
				$_show_related = '';
				$_show_srvlogo = '';
				break;
		}
	}

	// Player dimensions
	$_width  = ($display_edit_size_form && (int) @ $value['width'])  ? (int)$value['width']  : $width;
	$_height = ($display_edit_size_form && (int) @ $value['height']) ? (int)$value['height'] : $height;

	// A percentage width in the field configuration fills the container, the size typed for the value is always in pixels
	$_pct_width = !($display_edit_size_form && (int) @ $value['width'])
		&& preg_match('/^\s*(\d+)\s*%\s*$/', (string) $field->parameters->get('width', ''), $_matches)
			? min(100, max(1, (int) $_matches[1]))
			: 0;

	if ($_pct_width)
	{
		// A percentage height has nothing to refer to, keep a 16:9 player then
		$_box_size = 'width: ' . $_pct_width . '%; '
			. (strpos((string) $field->parameters->get('height', ''), '%') === false ? 'height: ' . max(1, $_height) . 'px;' : 'aspect-ratio: 16 / 9;');
	}
	else
	{
		$_box_size = 'width: ' . max(1, $_width) . 'px; max-width: 100%; aspect-ratio: ' . max(1, $_width) . ' / ' . max(1, $_height) . ';';
	}

	if ($player_html)
	{
		$player_html = '
			<div class="fc_sharedmedia_player_outer">
				' . $player_html . '
			</div>
		';
	}
	else
	{
		$embed_url = flexicontent_security::safeUrl($embed_url);
		if ($embed_url === '') continue;
		$player_url = $embed_url;
		$player_url .= (strstr($player_url, '?') ? '&'  : '?') . 'autoplay=' . $autostart . $player_params . $_show_related . $_show_srvlogo;

		$player_html = '
		<div class="fc_sharedmedia_player_outer" id="' . $player_id . '_box"
			style="' . $_box_size . ' position: relative; border: none; overflow:hidden;"
		>
			<iframe id="' . $player_id . '"' . (filter_var($autostart, FILTER_VALIDATE_BOOLEAN) ? '' : ' loading="lazy"') . '
				class="fc_sharedmedia_player_frame seamless"
				src="' . htmlspecialchars($player_url, ENT_QUOTES, 'UTF-8') . '"
				style="position: absolute; inset: 0; width: 100%; height: 100%; border: none; overflow:hidden;"
				allowfullscreen allowtransparency allow="autoplay"
			>
			</iframe>
		</div>';
	}

	$field->{$prop}[$n] = $pretext
		. ($player_position ? '' : $player_html)
		. $html_meta
		. ($player_position ? $player_html : '')
		. $posttext;

	$n++;
	if (!$multiple) break;  // multiple values disabled, break out of the loop, not adding further values even if the exist
}

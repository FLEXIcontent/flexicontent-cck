<?php
defined( '_JEXEC' ) or die( 'Restricted access' );

$layoutOptions = array('component' => 'com_flexicontent', 'client' => 0);

$displayData = array(
	'field' => $field,
	'item' => $item,
	'favoured' => $favoured,
	'favourites' => $favourites,
	'type' => 'item',
	'deferAssets' => true
);

//ob_start();  include(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'layouts'.DS.'flexicontent_fields'.DS.'favourites'.DS.'favicon.php');   $favicon  = ob_get_contents();  ob_end_clean();
//ob_start();  include(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'layouts'.DS.'flexicontent_fields'.DS.'favourites'.DS.'userlist.php');  $userlist = ob_get_contents();  ob_end_clean();

$field->{$prop} =
	$pretext . '
		<div class="fav-block">
			' .
			\Joomla\CMS\Layout\LayoutHelper::render('flexicontent_fields.favourites.favicon', $displayData, null, $layoutOptions) .
			\Joomla\CMS\Layout\LayoutHelper::render('flexicontent_fields.favourites.userlist', $displayData, null, $layoutOptions)
			. '
			<div class="fcfavs-responce_item_' . $item->id . ' fcfavs-responce-tip">
				' . ($field->parameters->get('status_info', 0) ? '
				<div class="fc-mssg fc-info fc-iblock fc-nobgimage '.($favoured ? 'fcfavs-is-subscriber' : 'fcfavs-isnot-subscriber').'">
					' . \Joomla\CMS\Language\Text::_($favoured ? 'FLEXI_FAVS_YOU_HAVE_SUBSCRIBED' : 'FLEXI_FAVS_CLICK_TO_SUBSCRIBE') . '
				</div>
				' : '') . '
			</div>
		</div>
	' . $posttext;

<?php
/**
 * Create an appropriate document title, using things like
 *
 * - item title
 * - category title
 * - site name
 * - ITEM FIELDS VALUES
 *
 * This improves SEO of your content
 *
 * And then set them using the following commands
 * - HTML DOCUMENT TITLE <title>     --    $document->setTitle(...);
 * - PAGE TITLE <h1>                 --    $item->title =  ' ... ' . $item->title . ' ... ';
 * - CUSTOM <h1>                     --    $item->custom_h1 = ' ... ';
 *   It is HTML and is printed as it is: escape any data that you add to it
 *   Already built from the "Custom H1" of the item or the "H1 template" of its type, empty if neither was entered.
 *   If not empty, it is printed as the <h1> of the page in place of the title
 *
 * Example of useful field data (following code is testing code to prints them)
 *

	echo '<pre>';
	$field_A = $item->fields['some_fieldname'];   // One of the fields
	$field_A->raw_values;                         // Array of raw uncompressed field VALUEs, to test use:    // echo '<pre>'; print_r($field_A->raw_values); echo '</pre>';
	$field_A->basic_texts;                        // Array of basic textual display of VALUEs, to test use:  // echo '<pre>'; print_r($field_A->basic_texts); echo '</pre>';
	echo \Joomla\CMS\Language\Text::_('LANG_STRING_NAME');            // A Joomla language string
	echo '<pre>';

 *
 */



/**
 * Use the page heading as document title, (already calculated above via 'appropriate' logic ...)
 * or the overriden custom <title> ... set via parameter
 */
$doc_title = !$params->get('override_title', 0)
	? $params->get('page_title')
	: $params->get('custom_ititle', $item->title);


// Check and prepend category title
if ( $params->get('addcat_title', 1) && count($parents) )
{
	if ( isset($item->category_title) )
	{
		if ( $params->get('addcat_title', 1) == 1) { // On Left
			$doc_title = \Joomla\CMS\Language\Text::sprintf('FLEXI_PAGETITLE_SEPARATOR', $item->category_title, $doc_title);
		}
		else { // On Right
			$doc_title = \Joomla\CMS\Language\Text::sprintf('FLEXI_PAGETITLE_SEPARATOR', $doc_title, $item->category_title);
		}
	}
}


/**
 * Check and prepend or append site name to page title
 */
if ($doc_title != $app->get('sitename'))
{
	if ($app->get('sitename_pagetitles', 0) == 1)
	{
		$doc_title = \Joomla\CMS\Language\Text::sprintf('JPAGETITLE', $app->get('sitename'), $doc_title);
	}
	elseif ($app->get('sitename_pagetitles', 0) == 2)
	{
		$doc_title = \Joomla\CMS\Language\Text::sprintf('JPAGETITLE', $doc_title, $app->get('sitename'));
	}
}


/**
 * Finally, set document title
 */
$document->setTitle($doc_title);


/**
 * Optional modify the item title too (This is typically used inside <H1> tags as page's title)
 */
//$item->title = ' ... ' . $item->title . ' ... ';
//$item->custom_h1 = $item->custom_h1 !== '' ? $item->custom_h1 . ' ... ' : '';

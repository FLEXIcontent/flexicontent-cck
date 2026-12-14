<?php
/**
 * Create an appropriate document title, using things like
 *
 * - category title
 * - site name
 * - CATEGORY FILTER VALUES 
 *
 * This improves SEO of your content
 *
 * And then set them using the following commands
 * - HTML DOCUMENT TITLE <title>     --    $document->setTitle(...);
 * - PAGE TITLE <h1>                 --    $item->title =  ' ... ' . $item->title . ' ... ';
 * - CUSTOM <h1>                     --    $category->custom_h1 = ' ... ';
 *   It is HTML and is printed as it is: escape any data that you add to it
 *   Already set from the "Custom H1" metadata value, empty if it was not entered.
 *   If not empty, it is printed as the <h1> of the page in place of the category title
 *
 * Example of useful field data (following code is testing code to prints them)
 *

	echo '<pre>';
	$filter_A = $filters['some_fieldname'];   // One of the category view's filters
	$filter_A->raw_values;                    // Array of raw uncompressed field VALUEs, to test use:    // echo '<pre>'; print_r($field_A->raw_values); echo '</pre>';
	$filter_A->basic_texts;                   // Array of basic textual display of VALUEs, to test use:  // echo '<pre>'; print_r($field_A->basic_texts); echo '</pre>';
	echo \Joomla\CMS\Language\Text::_('LANG_STRING_NAME');        // A Joomla language string
	echo '<pre>';

 *
 */


/**
 * Use the page heading as document title, (already calculated above via 'appropriate' logic ...)
 * or the overriden custom <title> ... set via parameter
 */
$doc_title = empty($meta_params)
	? $params->get('page_title')
	: $meta_params->get('page_title', $params->get('page_title'));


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
 * Optional modify the category title too (This is typically used inside <H1> tags as page's title)
 */
//$category->title = ' ... ' . $category->title . ' ... ';
//$category->custom_h1 = $category->custom_h1 !== '' ? $category->custom_h1 . ' ... ' : '';

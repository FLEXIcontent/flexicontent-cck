<?php
/** Build the e-mail form's real consent markup: the label must tick the checkbox, and the consent page gets its own link. */
namespace Joomla\CMS\Language {
	class Text { public static function _($key) { return $key === 'JGLOBAL_READ_MORE' ? 'Read more …' : $key; } }
}
namespace {
	$source = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/email/tmpl/value_form.php');
	if (!preg_match('/if \(\$consent_field_display\)\s*\{.*?\R\t\}\R/s', $source, $match)) throw new RuntimeException('Missing consent block');

	$build = static function ($consent_field_link, $consent_field_text = 'I consent.') use ($match) {
		$consent_field_display = 1; $formid = 'f7'; $consent_field = '';
		eval($match[0]);
		$dom = new DOMDocument();
		$dom->loadHTML('<?xml encoding="UTF-8"><div id="root">' . $consent_field . '</div>');
		return new DOMXPath($dom);
	};

	// No link inside the label: a click on the text reaches the checkbox
	foreach (['', null, '  ', 'index.php?option=com_content&view=article&id=3'] as $link)
	{
		$xpath = $build($link);
		if ($xpath->query('//label[@for="consent-f7"]')->length !== 1 || $xpath->query('//input[@id="consent-f7"][@type="checkbox"]')->length !== 1) throw new RuntimeException('The label is not bound to the consent checkbox');
		if ($xpath->query('//label//a')->length) throw new RuntimeException('The consent label contains a link');
		if (trim($xpath->query('//label')->item(0)->textContent) !== 'I consent.') throw new RuntimeException('Consent text missing');
		$links = $xpath->query('//a');
		if ($links->length !== (trim((string) $link) === '' ? 0 : 1)) throw new RuntimeException('Wrong number of consent links for ' . var_export($link, true));
	}

	// The link follows the label, keeps its URL and opens safely in a new tab
	$xpath = $build('https://example.org/privacy?a=1&b="2"');
	$anchor = $xpath->query('//label/following-sibling::a')->item(0);
	if (!$anchor || $anchor->getAttribute('href') !== 'https://example.org/privacy?a=1&b="2"') throw new RuntimeException('Consent link URL changed or not escaped');
	if ($anchor->getAttribute('target') !== '_blank' || !str_contains($anchor->getAttribute('rel'), 'noopener')) throw new RuntimeException('Consent link opens without noopener');
	if (trim($anchor->textContent) !== 'Read more …') throw new RuntimeException('Consent link has no text');

	// The default text no longer asks the visitor to click it
	$ini = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/email/en-GB.plg_flexicontent_fields_email.ini');
	if (!preg_match('/^FLEXI_FIELD_EMAIL_CONSENT_LABEL_VALUE="([^"]+)"/m', $ini, $text) || stripos($text[1], 'click here') !== false) throw new RuntimeException('The default consent text still says "Click here"');

	echo "PASS: the e-mail consent label ticks its checkbox and the consent page has a separate link\n";
}

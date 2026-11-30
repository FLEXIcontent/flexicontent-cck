<?php
/**
 * The mails of the notification plugin list Id, Title, Category, (State) and Link, each on its own line.
 * In the language file "\n" is a new line; any other backslash is printed in the mail as it is.
 */

$ini = file_get_contents(dirname(__DIR__) . '/plugins/flexicontent/flexinotify/en-GB.plg_flexicontent_flexinotify.ini');

$mails = array(
	'FLEXI_NOTIFICATION_MESSAGE'       => array('Id', 'Title', 'Category', 'Link'),
	'FLEXI_NOTIFICATION_MESSAGE_OWNER' => array('Id', 'Title', 'Category', 'State', 'Link'),
);

foreach ($mails as $key => $labels)
{
	if (!preg_match('/^' . $key . '="(.*)"\s*$/m', $ini, $match))
	{
		throw new RuntimeException($key . ' was not found in the language file');
	}

	if (preg_match('/\\\\(?!n)/', $match[1], $bad, PREG_OFFSET_CAPTURE))
	{
		throw new RuntimeException($key . ' has a backslash that does not start a new line: ' . substr($match[1], max(0, $bad[0][1] - 12), 24));
	}

	// As the plugin fills it in. Spare values, so that a missing %s can not hide the fault
	$text  = vsprintf(str_replace('\n', "\n", $match[1]), array('Ann', '7', 'A title', 'News', 'Published', 'https://example.org/7', 'Site', '-', '-'));
	$lines = array_map('trim', explode("\n", $text));

	foreach ($labels as $label)
	{
		if (count(preg_grep('/^' . $label . '\s*: \S/', $lines)) !== 1)
		{
			throw new RuntimeException($key . ': "' . $label . '" is not on a line of its own');
		}
	}
}

echo "PASS: the notification mails list each value on its own line\n";

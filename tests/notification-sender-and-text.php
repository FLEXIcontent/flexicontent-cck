<?php
/**
 * Notification plugin: both mails use the "From e-mail" of the plugin, and subscribers get the text that is filled in for
 * them. Runs the real methods with doubles, no mail is sent.
 *
 *   php tests/notification-sender-and-text.php
 */
namespace Joomla\CMS {
	class Factory {
		public static $sent = array();
		public static function getApplication() { return new class {
			public function get($name, $default = null) { return array('mailfrom' => 'site@example.test', 'sitename' => 'Site')[$name] ?? $default; }
			public function getConfig() { return $this; }
			public function isClient($name) { return $name === 'site'; }
			public function enqueueMessage($text, $type = '') {}
		}; }
		public static function getContainer() { return new class { public function get($name) { return $this; } public function createMailer() { return new Mailer; } }; }
	}
	class Mailer { public $Encoding; public function sendMail($from, $name, $to, $subject, $body, ...$more) { Factory::$sent[] = array($from, $to[0], $body); return true; } }
}
namespace Joomla\CMS\Mail {
	class MailHelper { public static function cleanAddress($text) { return $text; } public static function cleanSubject($text) { return $text; } }
	interface MailerFactoryInterface {}
}
namespace Joomla\CMS\Language {
	class Text { public static function _($key) { return $key; } public static function sprintf($key, ...$values) { return $key . ':' . implode('|', $values); } }
}
namespace Joomla\CMS\Router { class Route { public static function _($url) { return '/' . $url; } } }
namespace Joomla\CMS\Uri { class Uri { public static function getInstance() { return new self; } public function toString($parts = array()) { return 'https://x.test'; } public static function root() { return 'https://x.test/'; } } }
namespace {
	use Joomla\CMS\Factory;

	class FLEXIUtilities { public static function getLanguages() { return new stdClass; } }
	class FlexicontentHelperRoute { public static function getItemRoute($id, $cat) { return 'item'; } }

	$file   = dirname(__DIR__) . '/plugins/flexicontent/flexinotify/flexinotify';
	$source = str_replace("\r\n", "\n", file_get_contents("$file.php"));
	$code   = '';

	foreach (array('sendOwnerNotification', 'sendNotifications') as $name)
	{
		if (!preg_match('~\n\tfunction ' . $name . '\(.*?\n\t\}\n~s', $source, $match)) throw new RuntimeException("$name was not found");
		$code .= preg_replace('~require_once \(JPATH_SITE.*?;~', '', $match[0]);
	}
	eval("class NotifyMails { $code }");

	/** Joomla's registry gives the default for an empty text too */
	class Options {
		public function __construct(private $values) {}
		public function get($name, $default = null) { return isset($this->values[$name]) && $this->values[$name] !== '' ? $this->values[$name] : $default; }
	}

	$globalcats = array(5 => (object) array('title' => 'News', 'slug' => '5:news'));
	$item  = (object) array('id' => 7, 'title' => 'Tom & <b>', 'alias' => 'tom', 'catid' => 5, 'language' => '*', 'state' => 1);
	$users = array((object) array('name' => 'Ann', 'email' => 'ann@example.test'), (object) array('name' => 'Bob', 'email' => 'bob@example.test'));
	$failures = array(); $checks = 0;
	$check = function ($ok, $what) use (&$failures, &$checks) { $checks++; if (!$ok) $failures[] = $what . ': ' . json_encode(Factory::$sent); };
	$send  = function (array $options) use ($item, $users) {
		Factory::$sent = array();
		$mails = new NotifyMails;
		$mails->sendNotifications($item, $users, new Options($options));
		$mails->sendOwnerNotification($item, $users[0], new Options($options));
		return Factory::$sent;
	};

	$standard = 'FLEXI_NOTIFICATION_MESSAGE:Ann|7|Tom &amp; &lt;b&gt;|News|';

	$sent = $send(array());
	$check(array_column($sent, 0) === array('site@example.test', 'site@example.test', 'site@example.test') && strpos($sent[0][2], $standard) === 0, 'nothing filled in: the address of the site and the standard text');

	$sent = $send(array('senderemail' => 'news@example.test', 'mailbody' => "Hello %1\$s,\n%3\$s was changed"));
	$check(array_column($sent, 0) === array('news@example.test', 'news@example.test', 'news@example.test'), 'the From e-mail of the plugin is used');
	$check($sent[0][2] === "Hello Ann,<br />\nTom &amp; &lt;b&gt; was changed" && strpos($sent[1][2], 'Hello Bob,') === 0, 'the text for subscribers is used');
	$check(strpos($sent[2][2], 'FLEXI_NOTIFICATION_MESSAGE_OWNER:') === 0, 'the owner does not get the text for subscribers');

	foreach (array('%9$s', '100 % sure %', ' ') as $body)
	{
		$sent = $send(array('mailbody' => $body));
		$check(strpos($sent[0][2], $standard) === 0, 'a text that the values do not fit is not sent: ' . json_encode($body));
	}

	// Every setting of the form that these mails need is read
	foreach (simplexml_load_file("$file.xml")->xpath('//field[@name="senderemail" or starts-with(@name, "mail")]') as $field)
	{
		$check(strpos($code, "->get('" . $field['name'] . "'") !== false, 'the setting ' . $field['name'] . ' is read');
	}

	if ($failures)
	{
		fwrite(STDERR, "FAILED:\n - " . implode("\n - ", $failures) . "\n");
		exit(1);
	}

	echo "notification-sender-and-text: $checks checks passed\n";
}

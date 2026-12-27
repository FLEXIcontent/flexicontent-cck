<?php
/**
 * Joomla before 5.1.3 puts the values of the tags unchanged into HTML emails. Our mailer escapes them there, for text and for
 * quoted attributes; the subject and the text version keep them as they were written.
 *
 * Run: php tests/mail-values-old-joomla.php
 */
namespace Joomla\CMS\Mail {
	/** The part of send() of Joomla 5.0 and 5.1.2 that fills the template */
	class MailTemplate
	{
		public static $template;
		public $data = array(), $sent;
		public function __construct($id, $language) {}
		public function addTemplateData($data) { $this->data = array_merge($this->data, $data); }
		public function send()
		{
			$mail      = self::$template;
			$subject   = $this->replaceTags($mail->subject, $this->data);
			$plainBody = $this->replaceTags($mail->body, $this->data);
			$htmlBody  = $this->replaceTags($mail->htmlbody, $this->data);
			$this->sent = array($subject, $plainBody, $htmlBody ?: nl2br($plainBody, false), $this->replaceTags('{NAME}.pdf', $this->data));
			return true;
		}
		protected function replaceTags($text, $tags)
		{
			if (isset($tags['row']) && str_contains($text, '{ROW}')) $text = str_replace('{ROW}', $this->replaceTags('{NAME}', $tags['row']), $text);
			foreach ($tags as $key => $value) if (is_string($value)) $text = str_replace('{' . strtoupper($key) . '}', $value, $text);
			return $text;
		}
	}
}
namespace {
	define('_JEXEC', 1);
	require dirname(__DIR__) . '/admin/helpers/notificationmailtemplate.php';

	$checks = 0;
	$same   = static function ($expected, $actual, $label) use (&$checks) {
		if ($expected !== $actual) throw new RuntimeException($label . "\nexpected: " . json_encode($expected) . "\nactual:   " . json_encode($actual));
		$checks++;
	};
	$send = static function ($html, $escape) {
		\Joomla\CMS\Mail\MailTemplate::$template = (object) array('subject' => 'New: {TEXT}', 'body' => "{TEXT}\n{URL}", 'htmlbody' => $html);
		$mailer = new FlexicontentMailTemplate('x', 'en-GB');
		$mailer->setEscapeValues($escape);
		$mailer->addTemplateData(array('text' => 'I <3 "it" & <a href=x>', 'url' => 'https://x.test/?a=1&b=2', 'name' => 'a&b'));
		$mailer->send();
		$first = $mailer->sent;
		$mailer->send();
		if ($first !== $mailer->sent) throw new RuntimeException('A second email with the same mailer differs');
		return $first;
	};

	$text = "I <3 \"it\" & <a href=x>\nhttps://x.test/?a=1&b=2";
	$safe = 'I &lt;3 &quot;it&quot; &amp; &lt;a href=x&gt;';

	$same(array('New: I <3 "it" & <a href=x>', $text, '<p title="' . $safe . '">' . $safe . '</p><a href="https://x.test/?a=1&amp;b=2">x</a>', 'a&b.pdf'),
		$send('<p title="{TEXT}">{TEXT}</p><a href="{URL}">x</a>', true), 'An own HTML version, with a value in an attribute');
	$same(array('New: I <3 "it" & <a href=x>', $text, $safe . "<br>\nhttps://x.test/?a=1&amp;b=2", 'a&b.pdf'), $send('', true), 'The HTML version that is made of the text version');
	$same(array('New: I <3 "it" & <a href=x>', $text, nl2br($text, false), 'a&b.pdf'), $send('', false), 'Text emails and newer Joomla versions: nothing is changed here');

	// A recursive subject replacement must not advance the outer plain / HTML state.
	$htmlOnly = '<p>Title &amp; text<br>{TEXT}</p>';
	foreach (array(true, false) as $escape)
	{
		\Joomla\CMS\Mail\MailTemplate::$template = (object) array('subject' => '{ROW}', 'body' => '', 'htmlbody' => $htmlOnly);
		$mailer = new FlexicontentMailTemplate('x', 'en-GB');
		$mailer->setEscapeValues($escape);
		$mailer->setPlainFallback($htmlOnly);
		$mailer->addTemplateData(array('text' => 'a <b & c', 'row' => array('name' => 'A & B')));
		$mailer->send();
		$same('A & B', $mailer->sent[0], 'Nested subject');
		$same("Title & text\na <b & c", $mailer->sent[1], 'No plain template');
		if ($escape) $same('<p>Title &amp; text<br>a &lt;b &amp; c</p>', $mailer->sent[2], 'Nested subject keeps HTML escaping in step');
	}

	$source = file_get_contents(dirname(__DIR__) . '/admin/helpers/notificationmail.php');
	$same(1, preg_match('/!method_exists\([^)]*MailTemplate\', \'addUnsafeTags\'\)\s*&& .*mail_style.* !== \'plaintext\'/', $source), 'Only for the Joomla versions that do not do it');
	$same(1, substr_count($source, '$mailer->setEscapeValues($escape);'), 'The mailer is told to do it');

	echo "Values in emails of older Joomla versions passed ($checks checks)\n";
}

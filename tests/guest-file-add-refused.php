<?php
/** A visitor who is not logged in adds no files: upload, link and server import refuse before anything is read or stored. */
$source = file_get_contents(__DIR__ . '/../admin/controllers/filemanager.php');
$method = static function ($name, $next) use ($source) {
	$start = strpos($source, "\tfunction $name(");
	$end = strpos($source, $next, $start);
	if ($start === false || $end === false) throw new RuntimeException("Missing method $name");
	return substr($source, $start, $end - $start);
};
foreach (array('upload' => array("\tfunction addurl(", '$this->input->files'), 'addurl' => array('protected function _abortFileSave(', "\$this->input->get('file-url-data'"), 'addlocal' => array('public function edit(', "\$this->input->get('file-dir-path'")) as $name => [$next, $firstRead])
{
	$body = $method($name, $next);
	$guest = strpos($body, '->guest');
	$refusal = strpos($body, "'FLEXI_UPLOAD_LOGIN_REQUIRED'");
	$stop = $refusal === false ? false : strpos($body, 'return $this->terminate(', $refusal);
	$read = strpos($body, $firstRead);
	if ($guest === false || $refusal === false || $stop === false || $read === false || $stop > $read)
	{
		throw new RuntimeException("$name() must refuse a guest before it reads the request");
	}
}
// The message of a refused file reaches the form: the controller returns a list of array(type => text)
$errors = array(array('error' => 'Log in to upload files.'));
foreach (array('file/file.php' => 2, 'mediafile/mediafile.php' => 2) as $plugin => $count)
{
	$code = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/' . $plugin);
	if (preg_match('/foreach \(\$upload_errs as \$err_type => \$upload_err\)/', $code)
		|| substr_count($code, 'foreach ((array) $upload_errs as $upload_err)') !== $count
		|| substr_count($code, 'foreach ((array) $upload_err as $err_type => $err_text)') !== $count)
	{
		throw new RuntimeException("$plugin must pass each message text to the application");
	}
}
$sent = array();
foreach ((array) $errors as $upload_err) foreach ((array) $upload_err as $err_type => $err_text) $sent[] = array($err_text, is_string($err_type) ? $err_type : 'warning');
if ($sent !== array(array('Log in to upload files.', 'error'))) throw new RuntimeException('Message format');
foreach (array('admin', 'site') as $client)
{
	$ini = parse_ini_file(__DIR__ . "/../$client/language/en-GB/en-GB.com_flexicontent.ini", false, INI_SCANNER_RAW);
	if (empty($ini['FLEXI_UPLOAD_LOGIN_REQUIRED'])) throw new RuntimeException("$client: the message has no text");
}
echo "Guest file refusal passed\n";

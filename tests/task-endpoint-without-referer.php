<?php
/**
 * The tag list of the item form and the search suggestions call components/com_flexicontent/tasks/core.php.
 * A page with a "no-referrer" policy, or a proxy that removes the header, sends these requests without a Referer:
 * they must still be accepted from the site's own pages, and an administrator request must still get the
 * administrator application. Runs the real hasSameOrigin() and isAdministratorRequest() of the entry point.
 */
$source = file_get_contents(__DIR__ . '/../site/tasks/core.php');

$method = static function ($name) use ($source) {
	if (!preg_match('/^\tprotected static function ' . $name . '\(.*?^\t}\R/ms', $source, $match)) throw new RuntimeException('Method not found: ' . $name);
	return str_replace('protected static', 'public static', $match[0]);
};

eval('class TaskEndpointFixture {' . $method('hasSameOrigin') . $method('isAdministratorRequest') . '}');

$failures = 0;
$check = static function ($ok, $label) use (&$failures) {
	if (!$ok) ++$failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
};

$host    = 'fixture.invalid';
$referer = 'https://fixture.invalid/administrator/index.php?option=com_flexicontent&view=item';

// [label, server values, behind a configured load balancer, accepted]
$origin_cases = array(
	array('own page, Referer sent', array('HTTPS' => 'on', 'HTTP_REFERER' => $referer, 'HTTP_SEC_FETCH_SITE' => 'same-origin'), false, true),
	array('own page, no Referer', array('HTTPS' => 'on', 'HTTP_SEC_FETCH_SITE' => 'same-origin'), false, true),
	array('own page, no Referer, header in capitals', array('HTTPS' => 'on', 'HTTP_SEC_FETCH_SITE' => ' Same-Origin '), false, true),
	array('other site, no Referer', array('HTTPS' => 'on', 'HTTP_SEC_FETCH_SITE' => 'cross-site'), false, false),
	array('other site, Referer of this site', array('HTTPS' => 'on', 'HTTP_REFERER' => $referer, 'HTTP_SEC_FETCH_SITE' => 'cross-site'), false, false),
	array('sub-domain of the same site', array('HTTPS' => 'on', 'HTTP_REFERER' => $referer, 'HTTP_SEC_FETCH_SITE' => 'same-site'), false, false),
	array('address typed in the browser', array('HTTPS' => 'on', 'HTTP_SEC_FETCH_SITE' => 'none'), false, false),
	array('unknown relation value', array('HTTPS' => 'on', 'HTTP_REFERER' => $referer, 'HTTP_SEC_FETCH_SITE' => 'same-origin, cross-site'), false, false),
	array('own page behind a proxy that ends HTTPS, load balancer setting off', array('HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_REFERER' => $referer, 'HTTP_SEC_FETCH_SITE' => 'same-origin'), false, true),
	array('own page behind a proxy that changes the host name', array('HTTP_HOST' => 'backend.invalid:8080', 'HTTPS' => 'off', 'HTTP_REFERER' => $referer, 'HTTP_SEC_FETCH_SITE' => 'same-origin'), false, true),

	// Browsers that do not state the relation (plain HTTP pages, old browsers): the Referer decides, as before
	array('no relation header, Referer of this site', array('HTTPS' => 'on', 'HTTP_REFERER' => $referer), false, true),
	array('no relation header, plain HTTP page of this site', array('HTTPS' => 'off', 'HTTP_REFERER' => 'http://fixture.invalid/search'), false, true),
	array('no relation header, Referer of another site', array('HTTPS' => 'on', 'HTTP_REFERER' => 'https://other.invalid/page'), false, false),
	array('no relation header, no Referer', array('HTTPS' => 'on'), false, false),
	array('empty relation header, no Referer', array('HTTPS' => 'on', 'HTTP_SEC_FETCH_SITE' => ''), false, false),
	array('no relation header, forwarded scheme without the load balancer setting', array('HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_REFERER' => $referer), false, false),
	array('no relation header, forwarded scheme with the load balancer setting', array('HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_REFERER' => $referer), true, true),
);

foreach ($origin_cases as $case)
{
	list($label, $server, $proxy, $expected) = $case;
	$server += array('HTTP_HOST' => $host);
	$check(TaskEndpointFixture::hasSameOrigin($server, $proxy) === $expected, 'origin: ' . $label . ' is ' . ($expected ? 'accepted' : 'refused'));
}

$admin_file = '/administrator/components/com_flexicontent/tasks/core.php';
$site_file  = '/components/com_flexicontent/tasks/core.php';

// [label, server values, administrator]
$client_cases = array(
	array('administrator page calls the administrator file', array('HTTP_REFERER' => $referer, 'SCRIPT_NAME' => $admin_file), true),
	array('administrator page calls the site file', array('HTTP_REFERER' => $referer, 'SCRIPT_NAME' => $site_file), true),
	array('site page calls the site file', array('HTTP_REFERER' => 'https://fixture.invalid/search', 'SCRIPT_NAME' => $site_file), false),
	array('no Referer, administrator file', array('SCRIPT_NAME' => $admin_file), true),
	array('no Referer, administrator file of a site in a folder', array('SCRIPT_NAME' => '/shop' . $admin_file), true),
	array('empty Referer, administrator file', array('HTTP_REFERER' => '', 'SCRIPT_NAME' => $admin_file), true),
	array('no Referer, site file', array('SCRIPT_NAME' => $site_file), false),
	array('no Referer, site file, "administrator" in the query', array('SCRIPT_NAME' => $site_file, 'REQUEST_URI' => $site_file . '?q=/administrator/', 'QUERY_STRING' => 'q=/administrator/'), false),
	array('no Referer, no file name', array(), false),
);

foreach ($client_cases as $case)
{
	list($label, $server, $expected) = $case;
	$check(TaskEndpointFixture::isAdministratorRequest($server) === $expected, 'client: ' . $label . ' is ' . ($expected ? 'administrator' : 'site'));
}

// The constructor must use the two checks
$check(strpos($source, 'self::hasSameOrigin($_SERVER, !empty($config->behind_loadbalancer))') !== false, 'the entry point checks the origin');
$check(strpos($source, '$is_admin    = self::isAdministratorRequest($_SERVER);') !== false, 'the entry point picks the application with isAdministratorRequest()');

echo $failures ? "FAILURES=$failures\n" : "ALL PASS\n";
exit($failures ? 1 : 0);

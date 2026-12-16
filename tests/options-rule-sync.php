<?php
/** Run the system plugin's real rule copy between com_flexicontent and com_content for an Options save. */
$source = file_get_contents(__DIR__ . '/../plugins/system/flexisystem/flexisystem.php');
if (!preg_match('/(\$component_rules = [^;]+;\s*)?\/\/ Copy rules, clearing empty ones.*?\$asset_rules\[\$rule_name\] = \$rules_arr\[\$rule_name\];\s*\}/s', $source, $match)) throw new RuntimeException('Missing rule copy block');

$copy = static function (string $option_other, array $rules_arr, array $asset_rules) use ($match) {
	eval($match[0]);
	return $asset_rules;
};

// Posted Permissions tab of FLEXIcontent Options: Manager (6) may open FLEXIcontent and create; Registered (2) may edit own
$posted = [
	'core.admin'      => ['6' => '', '7' => '1'],
	'core.options'    => ['6' => '', '7' => '1'],
	'core.manage'     => ['6' => '1', '2' => ''],
	'core.create'     => ['6' => '1', '2' => ''],
	'core.edit.own'   => ['6' => '1', '2' => '1'],
	'core.delete'     => ['6' => '0'],
	'flexicontent.managetags' => ['6' => '1'],
];
// Articles: Managers may NOT open the Articles manager, and Administrators (7) only configure it
$articles = ['core.admin' => ['7' => 1], 'core.options' => ['7' => 1], 'core.manage' => ['6' => 0], 'core.create' => ['3' => 1], 'core.edit' => ['4' => 1]];

$result = $copy('com_content', $posted, $articles);
foreach (['core.admin', 'core.options', 'core.manage'] as $own)
{
	if ($result[$own] !== $articles[$own]) throw new RuntimeException('Saving FLEXIcontent Options changed ' . $own . ' of Articles');
}
if ($result['core.create'] !== ['6' => '1'] || $result['core.edit.own'] !== ['6' => '1', '2' => '1'] || $result['core.delete'] !== ['6' => '0']) throw new RuntimeException('Content rules are not copied to Articles');
if ($result['core.edit'] !== ['4' => 1]) throw new RuntimeException('A rule that was not posted changed');
if (isset($result['flexicontent.managetags'])) throw new RuntimeException('A FLEXIcontent-only rule was copied to Articles');

// The other direction: saving the Articles options must not change who may open or configure FLEXIcontent
$flexi = ['core.admin' => ['7' => 1], 'core.manage' => ['6' => 1], 'flexicontent.managetags' => ['6' => 1]];
$result = $copy('com_flexicontent', ['core.admin' => ['8' => '1'], 'core.manage' => ['6' => '0'], 'core.options' => ['6' => '1'], 'core.edit.state' => ['5' => '1', '2' => ''], 'core.execute.transition' => ['6' => '1']], $flexi);
foreach (['core.edit.value', 'core.manage.workflow', 'core.api', 'core.unknown'] as $action) {
    $copyResult = $copy('com_flexicontent', [$action => ['6' => '1']], $flexi);
    if ($copyResult !== $flexi) throw new RuntimeException("Unexpected action copied to FLEXIcontent: $action");
}
if (isset($result['core.execute.transition'])) throw new RuntimeException('A Joomla workflow rule was copied to FLEXIcontent');
if ($result['core.admin'] !== ['7' => 1] || $result['core.manage'] !== ['6' => 1] || isset($result['core.options'])) throw new RuntimeException('Saving the Articles options changed access to FLEXIcontent');
if ($result['core.edit.state'] !== ['5' => '1'] || $result['flexicontent.managetags'] !== ['6' => 1]) throw new RuntimeException('Content rules are not copied to FLEXIcontent');

echo "PASS: an Options save copies content rules between FLEXIcontent and Articles, but not the rules about the component itself\n";

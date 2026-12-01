<?php
/** Joomla and FLEXIcontent index the same article under different publication rules. */
define('_JEXEC', 1);
require_once __DIR__ . '/../admin/helpers/findervisibility.php';

$checks = 0;
foreach ([
	[1, 1, null, null, 1], [1, 1, 2, 2, 2], [2, 2, null, null, 2],
	[1, 1, 2, 3, 0], [2, 3, null, null, 0], [1, 3, 2, 2, 0],
] as [$article, $type, $lowest, $highest, $expected]) {
	$path = (object) ['published' => 1, 'lowest' => $lowest, 'highest' => $highest];
	if (FlexicontentFinderVisibility::accessLevel($article, $type, $path) !== $expected) {
		throw new RuntimeException('Incorrect combination of article, type and category access');
	}
	++$checks;
}

foreach ([
	// Article state, lowest/highest category state, type state, search archives, include in progress, expected.
	[1, 1, 1, 1, false, false, true], [1, 0, 1, 1, true, true, false],
	[1, 1, 2, 1, true, true, false], [1, null, null, 1, true, true, false],
	[1, 1, 1, 0, true, true, false], [1, 1, 1, null, true, true, false],
	[0, 1, 1, 1, true, true, false], [2, 1, 1, 1, false, false, false],
	[2, 1, 1, 1, true, false, true], [-5, 1, 1, 1, true, false, false],
	[-5, 1, 1, 1, true, true, true],
] as [$state, $lowest, $highest, $type, $archived, $inProgress, $expected]) {
	$row = (object) ['state' => $state, 'published' => $lowest, 'highest_state' => $highest, 'type_state' => $type];
	if (FlexicontentFinderVisibility::published($row, $archived, $inProgress) !== $expected) {
		throw new RuntimeException('Incorrect search publication state');
	}
	++$checks;
}
echo "$checks Finder visibility checks passed\n";

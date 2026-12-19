<?php
/** The item form and save controller must agree on when tags are editable. */
$source = file_get_contents(__DIR__ . '/../admin/controllers/items.php');
$start = strpos($source, '// Check of empty tags');
$end = strpos($source, 'ENFORCE can change category', $start);
if ($start === false || $end === false) throw new RuntimeException('Missing tag handling');
$code = substr($source, $start, strrpos(substr($source, $start, $end - $start), '/**'));
$params = new class {
	public $settings;
	public function get($key, $default) { return $this->settings[$key] ?? $default; }
};

foreach ([true, false] as $isSite)
{
	$key = $isSite ? 'usetags_fe' : 'usetags_be';
	foreach ([null, '0', '1', '2'] as $mode)
	{
		// Give the other application the opposite setting.
		$params->settings = [$key => $mode, ($isSite ? 'usetags_be' : 'usetags_fe') => $mode === '1' ? '0' : '1'];
		foreach ([true, false] as $canUse)
		{
			$perms = (object) ['CanUseTags' => $canUse];
			$editable = $canUse && ($mode === null || $mode === '1');
			foreach ([[], ['tag' => ['']], ['tag' => [7]], ['tags' => [9]]] as $posted)
			{
				$data = $posted;
				eval($code);
				if (!$editable && (isset($data['tag']) || isset($data['tags'])))
					throw new RuntimeException("Uneditable form changed tags for $key=$mode");
				if ($editable && ($data['tags'] ?? $data['tag'] ?? null) !== ($posted['tags'] ?? $posted['tag'] ?? []))
					throw new RuntimeException("Editable form lost an update for $key=$mode");
			}
		}
	}
}
echo "Item tag edit, clear and preserve cases passed\n";

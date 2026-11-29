<?php
/**
 * Run the relation field's real onBeforeSaveField(): a user with no access to the field's categories gets no input
 * in the item form, so a save by that user must keep the item's stored related items.
 */
namespace Joomla\CMS {
	class Factory
	{
		public static function getApplication()
		{
			// No task (not a CSV import) and no posted value holders: the form showed no input
			$app = new class { public $input; public function get($name, $default = null) { return $default; } };
			$app->input = new class { public function get($name, $default = null, $filter = 'cmd') { return $default; } };

			return $app;
		}
	}
}
namespace {
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	$source = file_get_contents(__DIR__ . '/../plugins/flexicontent_fields/relation/relation.php');
	$start  = strpos($source, 'public function onBeforeSaveField(');
	if ($start === false) throw new RuntimeException('Missing onBeforeSaveField()');
	$method = ''; $depth = 0; $opened = false;
	foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
	{
		if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
		$method .= is_array($token) ? $token[1] : $token;
		if ($token === '{') { $depth++; $opened = true; }
		if ($token === '}' && --$depth === 0 && $opened) break;
	}

	// The form shows no input when this method returns no categories (see onDisplayField)
	if (!preg_match('/\$allowed_cats = \$this->getAllowedCategories\(\$field\);\R\t\tif \(empty\(\$allowed_cats\)\)\R\t\t\{\R\t\t\t\$field->html = Text::_\(\'FLEXI_CANNOT_EDIT_FIELD\'\)[^\r\n]*\R\R\t\t\treturn;/', $source)) throw new RuntimeException('The form no longer hides the input of a user with no category access: review this test');

	eval('use Joomla\CMS\Factory; class RelationSaveProbe {
		static $field_types = array("relation", "relation_reverse", "autorelationfilters");
		public $allowed = array();
		public $asked = 0;
		protected function getAllowedCategories($field) { $this->asked++; return $this->allowed; }
		' . $method . '}');

	/** Field parameters, read as Joomla's Registry is read */
	final class RelationParams
	{
		private $values;
		public function __construct(array $values) { $this->values = $values; }
		public function get($name, $default = null) { return $this->values[$name] ?? $default; }
	}

	/**
	 * Save a relation field as the item model does: $stored is what the model loaded for the item, $posted is what the form sent.
	 * Returns the values that will be stored and the field object.
	 */
	$save = static function (array $allowed, array $stored, array $posted, array $params = array('allow_multiple' => 1), $type = 'relation') {
		$_POST = array();
		$field = (object) array('field_type' => $type, 'name' => 'agent', 'label' => 'Agent', 'value' => $stored, 'parameters' => new RelationParams($params));
		$item  = (object) array('id' => 179);
		$file  = null;
		$probe = new RelationSaveProbe;
		$probe->allowed = $allowed;
		$probe->onBeforeSaveField($field, $posted, $file, $item);
		return array($posted, $field, $probe);
	};

	// Stored values of a multi-value field are one array of related items per value, of a single-value field one string
	$two_agents = array(array('103:23', '102:23'));

	// The reported case: no access to the categories, so nothing was posted, and the two stored agents are kept
	[$kept, $field] = $save(array(), $two_agents, array());
	if ($kept !== $two_agents) throw new RuntimeException('A user with no category access lost the stored related items: ' . json_encode($kept));
	if ($field->use_suborder !== true) throw new RuntimeException('The kept values of a multi-value field must be stored one per sub-order');

	// The same for a single-value field
	[$kept, $field] = $save(array(), array('103:23'), array(), array('allow_multiple' => 0));
	if ($kept !== array('103:23') || $field->use_suborder !== false) throw new RuntimeException('A single-value field lost its stored related item: ' . json_encode($kept));

	// A user who has access and posts nothing has removed all related items
	[$kept] = $save(array(23), $two_agents, array());
	if ($kept !== array()) throw new RuntimeException('A user with category access can no longer remove all related items: ' . json_encode($kept));

	// Posted values are saved as before, with or without access (import and other callers give values directly)
	foreach (array(array(23), array()) as $allowed)
	{
		[$kept] = $save($allowed, $two_agents, array(array('104:23')));
		if ($kept !== array(array('104:23'))) throw new RuntimeException('Posted related items changed: ' . json_encode($kept));
	}

	// Nothing stored (a new item): nothing to keep, and no access check is needed
	[$kept, , $probe] = $save(array(), array(), array());
	if ($kept !== array() || $probe->asked !== 0) throw new RuntimeException('An item without stored related items changed: ' . json_encode($kept));

	// The reverse field shows its own form and is not touched
	[$kept] = $save(array(), $two_agents, array(), array('allow_multiple' => 1), 'relation_reverse');
	if ($kept !== array()) throw new RuntimeException('A reverse relation field changed: ' . json_encode($kept));

	echo "PASS: a relation field keeps its stored items when the user has no access to its categories and the form posted nothing\n";
}

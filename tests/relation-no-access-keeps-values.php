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
			$app = new class {
				public $input;
				public function get($name, $default = null) { return $default; }
				public function enqueueMessage($message, $type = 'message') { Factory::$messages[] = array($type, $message); }
			};
			$app->input = new class { public function get($name, $default = null, $filter = 'cmd') { return $default; } };

			return $app;
		}

		public static $messages = array();
	}
}
namespace Joomla\CMS\Language {
	class Text
	{
		public static function sprintf($key, ...$args) { return $key . '|' . implode('|', $args); }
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

	// The check of the posted items, with a stand-in for its two database questions
	$helpers = '';
	foreach (array('protected static function relatedItemId(', 'protected function keepSelectableItems(') as $signature)
	{
		$start = strpos($source, $signature);
		if ($start === false) throw new RuntimeException('Missing ' . $signature);
		$depth = 0; $opened = false;
		foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
		{
			if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
			$helpers .= is_array($token) ? $token[1] : $token;
			if ($token === '{') { $depth++; $opened = true; }
			if ($token === '}' && --$depth === 0 && $opened) break;
		}
		$helpers .= "\n";
	}

	eval('use Joomla\CMS\Factory; use Joomla\CMS\Language\Text; class RelationSaveProbe {
		static $field_types = array("relation", "relation_reverse", "autorelationfilters");
		public $allowed = array();
		public $asked = 0;
		public $selectable = array();
		public $checked = array();
		protected function getAllowedCategories($field) { $this->asked++; return $this->allowed; }
		protected function getSelectableItemIds($field, array $ids, $item) { $this->checked[] = $ids; return array_intersect_key(array_flip($this->selectable), array_flip($ids)); }
		' . $helpers . $method . '}');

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
	$save = static function (array $allowed, array $stored, array $posted, array $params = array('allow_multiple' => 1), $type = 'relation', array $selectable = array()) {
		$_POST = array();
		\Joomla\CMS\Factory::$messages = array();
		$field = (object) array('field_type' => $type, 'name' => 'agent', 'label' => 'Agent', 'value' => $stored, 'parameters' => new RelationParams($params));
		$item  = (object) array('id' => 179);
		$file  = null;
		$probe = new RelationSaveProbe;
		$probe->allowed = $allowed;
		$probe->selectable = $selectable;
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

	// A posted item that the item selector of the field offers to the user is saved. Only the new item is asked about
	[$kept, , $probe] = $save(array(23), $two_agents, array(array('103:23', '104:23')), array('allow_multiple' => 1), 'relation', array(104));
	if ($kept !== array(array('103:23', '104:23'))) throw new RuntimeException('A selectable related item was not saved: ' . json_encode($kept));
	if ($probe->checked !== array(array(104))) throw new RuntimeException('The stored related item was asked about again: ' . json_encode($probe->checked));
	if (\Joomla\CMS\Factory::$messages) throw new RuntimeException('A save of selectable items gave a message');

	// A posted item that the selector does not offer (not viewable, or outside the scope of the field) is left out,
	// with a message. The stored items and the selectable items stay, and the set keeps its place
	[$kept] = $save(array(23), $two_agents, array(array('103:23', '900:23', '104:23'), array('901:5')), array('allow_multiple' => 1), 'relation', array(104));
	if ($kept !== array(array('103:23', '104:23'), array())) throw new RuntimeException('An item that the selector does not offer was saved: ' . json_encode($kept));
	if (\Joomla\CMS\Factory::$messages !== array(array('warning', 'FLEXI_RIFLD_ITEMS_NOT_SELECTABLE|Agent|2'))) throw new RuntimeException('The left-out items were not reported: ' . json_encode(\Joomla\CMS\Factory::$messages));

	// A single-value field: the list is numbered again. A value without category id, with spaces, or of another form
	[$kept] = $save(array(23), array('103:23'), array('900:23', '103:23', ' 105 ', 'text', ''), array('allow_multiple' => 0), 'relation', array(105));
	if ($kept !== array('103:23', ' 105 ', 'text', '')) throw new RuntimeException('Single-value field: ' . json_encode($kept));

	// Nothing selectable and nothing stored: every posted item is left out
	[$kept] = $save(array(), array(), array(array('900:23')));
	if ($kept !== array(array())) throw new RuntimeException('An item was saved for a user who may select none: ' . json_encode($kept));

	// The stored items of an item are never asked about, so a save by a user with less access keeps them
	[$kept, , $probe] = $save(array(), $two_agents, array(array('102:23', '103:23')));
	if ($kept !== array(array('102:23', '103:23')) || $probe->checked !== array()) throw new RuntimeException('Stored related items were checked or lost: ' . json_encode($kept));

	// Nothing stored (a new item): nothing to keep, and no access check is needed
	[$kept, , $probe] = $save(array(), array(), array());
	if ($kept !== array() || $probe->asked !== 0) throw new RuntimeException('An item without stored related items changed: ' . json_encode($kept));

	// The reverse field shows its own form and is not touched
	[$kept] = $save(array(), $two_agents, array(), array('allow_multiple' => 1), 'relation_reverse');
	if ($kept !== array()) throw new RuntimeException('A reverse relation field changed: ' . json_encode($kept));

	echo "PASS: a relation field keeps its stored items when the user has no access to its categories and the form posted nothing\n";
}

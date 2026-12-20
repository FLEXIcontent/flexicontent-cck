<?php
/** Verify the flag Joomla Table::checkIn uses to choose its two reset values. */
namespace Joomla\CMS\Table {
    class Table { protected $_supportNullValue = false; }
    class Nested extends Table {}
}
namespace {
    define('_JEXEC', 1);
    define('FLEXI_J30GE', true);
    require dirname(__DIR__) . '/admin/tables/flexicontent_items.php';
    require dirname(__DIR__) . '/admin/tables/flexicontent_categories.php';
    foreach (['flexicontent_items' => true, 'flexicontent_categories' => true,
        'flexicontent_basetable' => false, 'flexicontent_basetablenested' => false] as $class => $expected) {
        $defaults = (new ReflectionClass($class))->getDefaultProperties();
        if ($defaults['_supportNullValue'] !== $expected) {
            throw new RuntimeException("Unexpected check-in null support on $class");
        }
    }

    // A later save through the strict-mode column normaliser must keep both nulls.
    require dirname(__DIR__) . '/site/classes/helpers/db.php';
    $item = (new ReflectionClass('flexicontent_items'))->newInstanceWithoutConstructor();
    $item->checked_out = $item->checked_out_time = null;
    $columns = [
        'checked_out' => (object) ['Type' => 'int unsigned', 'Null' => 'YES'],
        'checked_out_time' => (object) ['Type' => 'datetime', 'Null' => 'YES'],
    ];
    flexicontent_db::fitRecordToColumns($item, $columns, false, true);
    if ($item->checked_out !== null || $item->checked_out_time !== null) {
        throw new RuntimeException('Saving a checked-in item restored a zero value');
    }
}

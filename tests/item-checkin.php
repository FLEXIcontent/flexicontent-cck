<?php
/** Verify the flag Joomla Table::checkIn uses to choose its two reset values. */
namespace Joomla\CMS\Table {
    class Table { protected $_supportNullValue = false; }
}
namespace {
    define('_JEXEC', 1);
    define('FLEXI_J30GE', true);
    require dirname(__DIR__) . '/admin/tables/flexicontent_items.php';
    foreach (['flexicontent_items' => true, 'flexicontent_basetable' => false] as $class => $expected) {
        $defaults = (new ReflectionClass($class))->getDefaultProperties();
        if ($defaults['_supportNullValue'] !== $expected) {
            throw new RuntimeException("Unexpected check-in null support on $class");
        }
    }
}

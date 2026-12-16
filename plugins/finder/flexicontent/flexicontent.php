<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  Finder.Flexicontent
 *
 * @copyright   (C) 2011 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\Finder\Flexicontent\Extension;

use Exception;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Event\AbstractImmutableEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Event\Finder as FinderEvent;
use Joomla\CMS\Table\Table;
use Joomla\Component\Finder\Administrator\Indexer\Adapter as _FinderIndexerAdapter;
use Joomla\Component\Finder\Administrator\Indexer\Helper as _FinderIndexerHelper;
use Joomla\Component\Finder\Administrator\Indexer\Indexer as _FinderIndexer;
use Joomla\Component\Finder\Administrator\Indexer\Result as _FinderIndexerResult;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\DatabaseQuery;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/findervisibility.php';
// phpcs:enable PSR1.Files.SideEffects

/// **** !!!! REMOVE CLASS ALIAS when this file is converted to FULLY use J6 API **** ///
/// (at the end of this file remove) class_alias(Flexicontent::class, 'PlgFinderFlexicontent');

if (version_compare(JVERSION, '4.0', 'ge'))
{
    class_alias(_FinderIndexerAdapter::class, Adapter::class);
    class_alias(_FinderIndexerHelper::class, Helper::class);
    class_alias(_FinderIndexer::class, Indexer::class);
    class_alias(_FinderIndexerResult::class, Result::class);
    abstract class _Flexicontent extends Adapter implements SubscriberInterface {
        use DatabaseAwareTrait;
        protected static bool $isJ4GE = false;

        /**
         * Constructor
         *
         * @param   DispatcherInterface  $dispatcher
         * @param   array                $config
         * @param   DatabaseInterface    $database
         */
        public function __construct(DispatcherInterface $dispatcher, array $config)
        {
            // Call the parent constructor.
            parent::__construct($dispatcher, $config);

            $this->setDatabase(Factory::getContainer()->get(DatabaseInterface::class));
        }
    }
}
else
{
    require_once JPATH_ADMINISTRATOR . '/components/com_finder/helpers/indexer/adapter.php';
    require_once JPATH_ADMINISTRATOR . '/components/com_finder/helpers/indexer/helper.php';
    require_once JPATH_ADMINISTRATOR . '/components/com_finder/helpers/indexer/indexer.php';
    require_once JPATH_ADMINISTRATOR . '/components/com_finder/helpers/indexer/result.php';

    class_alias(\FinderIndexerAdapter::class, Adapter::class);
    class_alias(\FinderIndexerResult::class, Result::class);
    class_alias(\FinderIndexerHelper::class, Helper::class);
    class_alias(\FinderIndexer::class, Indexer::class);
    abstract class _Flexicontent extends Adapter {
        protected static bool $isJ4GE = false;
    }
}


/**
 * Smart Search adapter for com_flexicontent.
 *
 * @since  2.5
 */
class Flexicontent extends _Flexicontent
{
    /**
     * The plugin identifier.
     *
     * @var    string
     * @since  2.5
     */
    protected $context = 'Flexicontent';

    /**
     * The extension name.
     *
     * @var    string
     * @since  2.5
     */
    protected $extension = 'com_flexicontent';

    /**
     * The sublayout to use when rendering the results.
     *
     * @var    string
     * @since  2.5
     */
    protected $layout = 'item';

    /**
     * The type of content that the adapter indexes.
     *
     * @var    string
     * @since  2.5
     */
    protected $type_title = 'Content Item';

    /**
     * The table name.
     *
     * @var    string
     * @since  2.5
     */
    protected $table = '#__content';

    /**
     * Load the language file on instantiation.
     *
     * @var    boolean
     * @since  3.1
     */
    protected $autoloadLanguage = true;

    /**
     * The access level of a content type before save.
     *
     * @var    integer
     */
    protected $old_typeaccess;

    private $categoryVisibility = array();

    /**
     * Returns an array of events this subscriber will listen to.
     *
     * @return  array
     *
     * @since   5.0.0
     */
    public static function getSubscribedEvents(): array
    {
        return array_merge(parent::getSubscribedEvents(), [
            'onFinderCategoryChangeState' => 'onFinderCategoryChangeState',
            'onFinderChangeState'         => 'onFinderChangeState',
            'onFinderAfterDelete'         => 'onFinderAfterDelete',
            'onFinderBeforeSave'          => 'onFinderBeforeSave',
            'onFinderAfterSave'           => 'onFinderAfterSave',
        ]);
    }

    /**
     * Method to setup the indexer to be run.
     *
     * @return  boolean  True on success.
     *
     * @since   2.5
     */
    protected function setup()
    {
        // Load dependent classes.
        include_once JPATH_SITE . '/components/com_flexicontent/helpers/route.php';

        return true;
    }

    /**
     * Method to update the item link information when the item category is
     * changed. This is fired when the item category is published or unpublished
     * from the list view.
     *
     * @param   string   $extension  The extension whose category has been updated. (or $event FinderEvent\AfterCategoryChangeStateEvent)
     * @param   array    $pks        A list of primary key ids of the content that has changed state.
     * @param   integer  $value      The value of the state that the content has been changed to.
     *
     * @return  void
     *
     * @since   2.5
     */
    public function onFinderCategoryChangeState($extension, $pks = null, $value = null)
    {
        if ($extension instanceof FinderEvent\AfterCategoryChangeStateEvent)
        {
            $event     = $extension;
            $extension = $event->getExtension();
            $pks       = $event->getPks();
            $value     = $event->getValue();
        }

        // Make sure we're handling com_content categories.
        if ($extension === 'com_content' || $extension === 'com_flexicontent')
        {
            foreach ($pks as $pk)
            {
                $this->categoryAccessChange((object) array('id' => (int) $pk));
            }
        }
    }

    /**
     * Method to remove the link information for items that have been deleted.
     *
     * @param   string  $context  The context of the action being performed.
     * @param   Table  $table     A Table object containing the record to be deleted
     *
     * @return  void
     *
     * @since   2.5
     * @throws  \Exception on database error.
     */
    public function onFinderAfterDelete($context, $table = null)
    {
        if ($context instanceof FinderEvent\AfterDeleteEvent)
        {
            $event   = $context;
            $context = $event->getContext();
            $table   = $event->getItem();
        }

        if ($context === 'com_content.article' || $context === 'com_content.form' || $context === 'com_flexicontent.form') {
            $id = $table->id;

            $this->removeLegacyLinks($id);
        } elseif ($context === 'com_finder.index') {
            $id = $table->link_id;
        } else {
            return;
        }

        // Remove item from the index.
        $this->remove($id);
    }

    /**
     * Smart Search after save content method.
     * Reindexes the link information for an article that has been saved.
     * It also makes adjustments if the access level of an item or the
     * category to which it belongs has changed.
     *
     * @param   string    $context   The context of the content passed to the plugin.
     * @param   Table     $row       A \Joomla\CMS\Table\Table object.
     * @param   boolean   $isNew     True if the content has just been created.
     *
     * @return  boolean  True on success.
     *
     * @since   2.5
     * @throws  Exception on database error.
     */
    public function onFinderAfterSave($context, $row = null, $isNew = null)
    {
        $event = $context;
        if ($event instanceof FinderEvent\AfterSaveEvent)
        {
            $context = $event->getContext();
            $row     = $event->getItem();
            $isNew   = $event->getIsNew();
        }

        // We only want to handle articles here.
        if ($context === 'com_content.article' || $context === 'com_content.form' || $context === 'com_flexicontent.form')
        {
            // Check if the access levels are different.
            if (!$isNew && $this->old_access != $row->access)
            {
                // Process the change.
                $this->itemAccessChange($row);
            }

            // Reindex the item.
            $this->reindex($row->id);
        }

        // Category form saves can change visibility or the parent.
        if (!$isNew && in_array($context, array('com_categories.category', 'com_flexicontent.category'), true)
            && ($row->extension ?? 'com_content') === 'com_content'
            && !\FlexicontentFinderVisibility::visibilityUnchanged('category', $row))
        {
            // Moving a category or changing its state can affect every descendant.
            $this->categoryAccessChange($row);
        }

        // Check for access changes in the content type.
        if ($context === 'com_flexicontent.type')
        {
            if (!$isNew && $this->old_typeaccess != $row->access)
            {
                $this->typeAccessChange($row);
            }
        }

        return true;
    }

    /**
     * Smart Search before content save method.
     * This event is fired before the data is actually saved.
     *
     * @param   string   $context  The context of the content passed to the plugin.
     * @param   Table    $row      A \Joomla\CMS\Table\Table object.
     * @param   boolean  $isNew    If the content is just about to be created.
     *
     * @return  boolean  True on success.
     *
     * @since   2.5
     * @throws  Exception on database error.
     */
    public function onFinderBeforeSave($context, $row = null, $isNew = null)
    {
        $event = $context;
        if ($event instanceof FinderEvent\BeforeSaveEvent)
        {
            $context = $event->getContext();
            $row     = $event->getItem();
            $isNew   = $event->getIsNew();
        }

        // We only want to handle articles here.
        if ($context === 'com_content.article' || $context === 'com_content.form' || $context === 'com_flexicontent.form') {
            // Query the database for the old access level if the item isn't new.
            if (!$isNew) {
                $this->checkItemAccess($row);
            }
        }

        // Check for access levels from the category.
        if ($context === 'com_categories.category') {
            // Query the database for the old access level if the item isn't new.
            if (!$isNew) {
                $this->checkCategoryAccess($row);
            }
        }

        // Store the access level of the content type, to determine if it changes
        if ($context === 'com_flexicontent.type') {
            if (!$isNew) {
                $this->old_typeaccess = $this->db->setQuery($this->db->getQuery(true)
                    ->select('access')
                    ->from('#__flexicontent_types')
                    ->where('id = ' . (int) $row->id)
                )->loadResult();
            }
        }

        return true;
    }

    /**
     * Method to update the link information for items that have been changed
     * from outside the edit screen. This is fired when the item is published,
     * unpublished, archived, or unarchived from the list view.
     *
     * @param   string    $context  The context for the content passed to the plugin.
     * @param   array     $pks      An array of primary key ids of the content that has changed state.
     * @param   integer   $value    The value of the state that the content has been changed to.
     *
     * @return  void
     *
     * @since   2.5
     */
    public function onFinderChangeState($context, $pks = null, $value = null)
    {
        $event = null;
        if ($context instanceof FinderEvent\AfterChangeStateEvent)
        {
            $event   = $context;
            $context = $event->getContext();
            $pks     = $event->getPks();
            $value   = $event->getValue();
        }

        // We only want to handle articles here.
        if ($context === 'com_content.article' || $context === 'com_content.form' || $context === 'com_flexicontent.form') {
            foreach ($pks as $pk) {
                if ($this->removeLegacyLinks($pk, false)) {
                    $this->reindex($pk);
                }
            }
            $this->itemStateChange($pks, $value);
        }

        if ($context === 'com_content.category') {
            $this->onFinderCategoryChangeState('com_content', $pks, $value);
        }

        // Handle when the plugin is disabled.
        if ($context === 'com_plugins.plugin' && $value === 0) {
            $this->pluginDisable($pks);
        }
    }

    /**
     * Method to index an item. The item must be a Result object.
     *
     * @param   Result  $item  The item to index as a Result object.
     *
     * @return  void
     *
     * @since   2.5
     * @throws  \Exception on database error.
     */
    protected function index(Result $item)
    {
        global $globalcats;
        $category = $globalcats[$item->catid] ?? null;

        // Get the item's category information.
        if (!isset($item->category) || !isset($item->cat_state) || !isset($item->cat_access))
        {
            /** @var DatabaseDriver $db */
            $db = version_compare(JVERSION, '4', 'ge') ? Factory::getContainer()->get('DatabaseDriver') : Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $category = self::$isJ4GE
                ? $this->getApplication()->bootComponent('com_content')->getCategory(['published' => false, 'access' => false])->get($item->catid)
                : $db->setQuery($db->getQuery(true)
                    ->select('*')
                    ->from('#__categories')
                    ->where('id = ' . (int) $item->catid)
                )->loadObject();
            $item->category   = $item->category ?? $category->title;
            $item->cat_state  = $item->cat_state ?? $category->published;
            $item->cat_access = $item->cat_access ?? $category->access;
        }

        /**
         * Check if type is allowed to be indexed
         */
        $typesToIndex = $this->getListParameter('types_to_index');
        if (!isset($item->fc_type_id))
        {
            $fc_type_id= $this->db->setQuery($this->db->getQuery(true)
                ->select('type_id')
                ->from('#__flexicontent_items_ext')
                ->where('item_id = ' . (int) $item->id)
            )->loadResult();
            $item->fc_type_id = $fc_type_id ? (int) $fc_type_id : 1;
        }

        if ($typesToIndex && !in_array($item->fc_type_id, $typesToIndex))
        {
            return;
        }

        // Load the types if not already loaded
        static $fcTypes = null;
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $fcTypes = $fcTypes ?: $db->setQuery($db->getQuery(true)
            ->select('*')
            ->from('#__flexicontent_types')
        )->loadObjectList('id');

        $itemType = $fcTypes[$item->fc_type_id] ?? null;

        // Get the item's type information.
        if (!isset($item->type_state))
        {
            $item->type_state = $itemType ? $itemType->published : 0;
        }

        // Smart Search filters its results only by the access level of the link,
        // so this must also carry the levels of the main category and of the type
        $path = $this->getCategoryVisibility($item->catid);
        $item->access = $this->getLinkAccess($item->access, $itemType->access ?? 0, $path);
        if (!$path || !$path->published) $item->cat_state = 0;

        $item->setLanguage();

        // Check if the extension is enabled.
        if (ComponentHelper::isEnabled($this->extension) === false) {
            return;
        }

        $item->context = 'com_content.article';

        // Initialise the item parameters.
        $registry     = new Registry($item->params);
        $item->params = clone ComponentHelper::getParams('com_flexicontent', true);
        $item->params->merge($registry);

        $item->metadata = new Registry($item->metadata);

        // Trigger the onContentPrepare event.
        $item->summary = Helper::prepareContent($item->summary, $item->params, $item);
        $item->body    = Helper::prepareContent($item->body, $item->params, $item);

        // Create a URL as identifier to recognise items again.
        $item->url = $this->getUrl($item->id, $this->extension, $this->layout, $item->catid);

        // Build the necessary route and path information.
        $item->route = \FlexicontentHelperRoute::getItemRoute($item->slug, $item->catslug, 0, $item);
        if (!static::$isJ4GE && method_exists(Helper::class, 'getContentPath'))
        {
            $item->path = Helper::getContentPath($item->route);
        }

        // Get the menu title if it exists.
        $title = $this->getItemMenuTitle($item->url);
        if (empty($title)) {
            $title = $this->getItemMenuTitle($item->url . '&cid=' . (int) $item->catid);
        }

        // Adjust the title if necessary.
        if (!empty($title) && $this->params->get('use_menu_title', true)) {
            $item->title = $title;
        }

        // Add the meta author.
        $item->metaauthor = $item->metadata->get('author');

        // Add the metadata processing instructions.
        $item->addInstruction(Indexer::META_CONTEXT, 'metakey');
        $item->addInstruction(Indexer::META_CONTEXT, 'metadesc');
        $item->addInstruction(Indexer::META_CONTEXT, 'metaauthor');
        $item->addInstruction(Indexer::META_CONTEXT, 'author');
        $item->addInstruction(Indexer::META_CONTEXT, 'created_by_alias');

        // Translate the state. Articles should only be published if the category is published.
        $item->state = $this->translateState($item->state, $item->cat_state, $item->type_state);
        //$item->publised = $item->state;
        //if (!$item->state) return;

        // Get taxonomies to display
        $taxonomies = $this->getListParameter('taxonomies', ['type', 'author', 'category', 'language']);

        // Add the type taxonomy data.
        if (\in_array('type', $taxonomies)) {
            //$item->addTaxonomy('Type', 'Content Item');
	        //$item->addTaxonomy('ContentType', $itemType ? $itemType->name : 'Item');
	        $item->addTaxonomy('Type', $itemType ? $itemType->name : 'Content Item');
        }

        // Add the author taxonomy data.
        if (\in_array('author', $taxonomies) && (!empty($item->author) || !empty($item->created_by_alias))) {
            $item->addTaxonomy('Author', !empty($item->created_by_alias) ? $item->created_by_alias : $item->author, $item->state);
        }

        // Add the category taxonomy data.
        if ($category && \in_array('category', $taxonomies)) {
            if (static::$isJ4GE) {
                $item->addNestedTaxonomy('Category', $category, $this->translateState($category->published), $category->access, $category->language);
            } else {
                // Add the category taxonomy data.
                $item->addTaxonomy('Category', $item->category, $this->translateState($item->cat_state), $item->cat_access);
            }
        }

        // Add the language taxonomy data.
        if (\in_array('language', $taxonomies)) {
            $item->addTaxonomy('Language', $item->language);
        }

        // Get content extras.
        Helper::getContentExtras($item);
        if (static::$isJ4GE) Helper::addCustomFields($item, 'com_content.article');

        // Index the item.
        $this->removeLegacyLinks($item->id, false);
        $this->indexer->index($item);
    }

    /**
     * Method to get the SQL query used to retrieve the list of content items.
     *
     * @param   mixed  $query  A DatabaseQuery object or null.
     *
     * @return  QueryInterface  A database object.
     *
     * @since   2.5
     */
    protected function getListQuery($query = null)
    {
        $db = $this->getDatabase();

        // Check if we can use the supplied SQL query.
        /** @var QueryInterface $query */
        $query = $query instanceof QueryInterface ? $query : $db->getQuery(true)
            ->select('a.id, a.title, a.alias, a.introtext AS summary, a.fulltext AS body')
            ->select('a.images')
            ->select('a.state, a.catid, a.created AS start_date, a.created_by')
            ->select('a.created_by_alias, a.modified, a.modified_by, a.attribs AS params')
            ->select('a.metakey, a.metadesc, a.metadata, a.language, a.access, a.version, a.ordering')
            ->select('a.publish_up AS publish_start_date, a.publish_down AS publish_end_date')
            ->select('c.title AS category, c.published AS cat_state, c.access AS cat_access');

        $query->select('e.type_id AS fc_type_id');

        // Handle the alias CASE WHEN portion of the query
        $case_when_item_alias = ' CASE WHEN ';
        $case_when_item_alias .= $query->charLength('a.alias', '!=', '0');
        $case_when_item_alias .= ' THEN ';
        $a_id = $query->castAs('CHAR', 'a.id');
        $case_when_item_alias .= $query->concatenate([$a_id, 'a.alias'], ':');
        $case_when_item_alias .= ' ELSE ';
        $case_when_item_alias .= $a_id . ' END as slug';
        $query->select($case_when_item_alias);

        $case_when_category_alias = ' CASE WHEN ';
        $case_when_category_alias .= $query->charLength('c.alias', '!=', '0');
        $case_when_category_alias .= ' THEN ';
        $c_id = $query->castAs('CHAR', 'c.id');
        $case_when_category_alias .= $query->concatenate([$c_id, 'c.alias'], ':');
        $case_when_category_alias .= ' ELSE ';
        $case_when_category_alias .= $c_id . ' END as catslug';

        $query->select($case_when_category_alias)

            ->select('u.name AS author')
            ->from('#__content AS a')
            ->join('LEFT', '#__categories AS c ON c.id = a.catid')
            ->join('LEFT', '#__flexicontent_items_ext AS e ON e.item_id = a.id')
            ->join('LEFT', '#__users AS u ON u.id = a.created_by');

        return $query;
    }


    /** Read both saved multi-select arrays and comma-separated manifest defaults. */
    private function getListParameter(string $name, array $default = []): array
    {
        $value = $this->params->get($name, $default);

        return is_array($value)
            ? $value
            : preg_split('/\s*,\s*/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
    }

    // override ...
    protected function getUrl($id, $extension, $view, $cid=0)
    {
        // Finder's change/remove callbacks use this key without a category argument.
        // Category and menu information belongs in the separate display route.
        return 'index.php?option=' . $extension . '&view=' . $view . '&id=' . $id;
    }

    /** Remove the old category-dependent keys through Finder's cleanup API. */
    private function removeLegacyLinks($id, bool $removeTaxonomies = true): bool
    {
        $db = $this->getDatabase();
        $pattern = $db->escape($this->getUrl((int) $id, $this->extension, $this->layout) . '&cid=', true) . '%';
        $query = $db->getQuery(true)
            ->select('link_id')
            ->from('#__finder_links')
            ->where($db->quoteName('url') . ' LIKE :legacyPrefix')
            ->bind(':legacyPrefix', $pattern);
        $ids = $db->setQuery($query)->loadColumn();

        foreach ($ids as $linkId) {
            $this->indexer->remove((int) $linkId, $removeTaxonomies);
        }

        return (bool) $ids;
    }


    // override ...
    protected function translateState($item, $category = null, $type = null)
    {
        // If category is present, factor in its states as well
        if ($category !== null && $category != 1) $item = 0;

        // If type is present, factor in its states as well
        if ($type !== null && $type != 1) $item = 0;

        // Translate the state
        switch ($item)
        {
            // Published and archived items only should return a published state
            case 1:  // Published
            case -5:  // In Progress - Published
                return 1;
            case 2:  // Archived
                // Archived items should only show up when option is enabled
                if ($this->params->get('search_archived', 1) == 0) {
                    return 0;
                }
                return 1;

            // All other states should return a unpublished state
            default:
            case 0:
                return 0;
        }
    }


    /** A nested category tree is read once per category during an index run. */
    private function getCategoryVisibility($catid)
    {
        $catid = (int) $catid;
        if (!array_key_exists($catid, $this->categoryVisibility))
        {
            $sql = "SELECT MIN(CASE WHEN p.published = 1 THEN 1 ELSE 0 END) AS published, MIN(NULLIF(p.access, 1)) AS lowest,"
                . " MAX(NULLIF(p.access, 1)) AS highest FROM #__categories AS c"
                . " JOIN #__categories AS p ON p.extension = c.extension AND c.lft BETWEEN p.lft AND p.rgt"
                . " WHERE c.extension = 'com_content' AND c.id = " . $catid;
            $this->categoryVisibility[$catid] = $this->db->setQuery($sql)->loadObject();
        }
        return $this->categoryVisibility[$catid];
    }

    /** Finder can store one view level. Distinct non-public requirements cannot be represented by one of their IDs. */
    private function getLinkAccess($article, $type, $path)
    {
        return \FlexicontentFinderVisibility::accessLevel($article, $type, $path);
    }

    protected function itemStateChange($pks, $value)
    {
        foreach ($pks as $pk)
        {
            $item = $this->db->setQuery($this->getStateQuery()->where('a.id = ' . (int) $pk))->loadObject();
            if (!$item) continue;
            $path = $this->getCategoryVisibility($item->catid);
            $this->change((int) $pk, 'state', $this->translateState($item->state, $path->published ?? 0, $item->type_state ?? 0));
        }
    }

    // override ...
    protected function getStateQuery()
    {
        $sql = $this->db->getQuery(true);
        // Item ID
        $sql->select('a.id, a.catid');
        // Item, category, type published state
        $sql->select('a.' . $this->state_field . ' AS state, c.published AS cat_state, t.published AS type_state');
        // Item, category, type access levels
        $sql->select('a.access, c.access AS cat_access, t.access AS type_access');
        $sql->from($this->table . ' AS a');
        $sql->join('LEFT', '#__categories AS c ON c.id = a.catid');
        $sql->join('LEFT', '#__flexicontent_items_ext AS ie ON ie.item_id = a.id');
        $sql->join('LEFT', '#__flexicontent_types AS t ON t.id = COALESCE(ie.type_id, 1)');

        return $sql;
    }


    // override ...
    protected function itemAccessChange($row)
    {
        $sql = clone($this->getStateQuery());
        $sql->where('a.id = ' . (int) $row->id);

        // Get the access level.
        $this->db->setQuery($sql);
        $item = $this->db->loadObject();

        // Set the access level.
        if (!$item) return;
        $temp = $this->getLinkAccess($row->access, $item->type_access, $this->getCategoryVisibility($item->catid));

        // Update the item.
        $this->change((int) $row->id, 'access', $temp);
    }


    // override ... the parent method combines only the item and category levels, dropping the level of the type
    protected function categoryAccessChange($row)
    {
        $sql = clone($this->getStateQuery());
        $this->categoryVisibility = array();
        $sql->join('INNER', '#__categories AS parent ON parent.extension = c.extension AND c.lft BETWEEN parent.lft AND parent.rgt');
        $sql->where('parent.id = ' . (int) $row->id);

        $this->db->setQuery($sql);
        $items = $this->db->loadObjectList();

        $links = array();
        foreach ($items as $item)
        {
            $path = $this->getCategoryVisibility($item->catid);
            $links[$this->getUrl((int) $item->id, $this->extension, $this->layout)] = [
                'access' => (int) $this->getLinkAccess($item->access, $item->type_access, $path),
                'state' => (int) $this->translateState($item->state, $path->published ?? 0, $item->type_state ?? 0),
            ];
            if (count($links) === 500)
            {
                \FlexicontentFinderVisibility::writeLinks($this->db, $links);
                $links = [];
            }
        }
        if ($links) \FlexicontentFinderVisibility::writeLinks($this->db, $links);
    }


    /**
     * Method to update index data on type access level changes
     *
     * @param   Table  $row  A Table object
     *
     * @return  void
     */
    protected function typeAccessChange($row)
    {
        $sql = clone($this->getStateQuery());
        $sql->where('t.id = ' . (int) $row->id);

        $this->db->setQuery($sql);
        $items = $this->db->loadObjectList();

        $links = array();
        foreach ($items as $item)
        {
            $links[$this->getUrl((int) $item->id, $this->extension, $this->layout)] = [
                'access' => (int) $this->getLinkAccess($item->access, $row->access, $this->getCategoryVisibility($item->catid)),
            ];
            if (count($links) === 500)
            {
                \FlexicontentFinderVisibility::writeLinks($this->db, $links);
                $links = [];
            }
        }
        if ($links) \FlexicontentFinderVisibility::writeLinks($this->db, $links);
    }

}

// J3.x compatibility
//if (version_compare(JVERSION, '4.0', 'lt'))
//{
class_alias(Flexicontent::class, 'PlgFinderFlexicontent');
//}

// J4.x/J5.x compatibility
//else {}

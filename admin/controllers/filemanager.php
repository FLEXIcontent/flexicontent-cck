<?php
/**
 * @package         FLEXIcontent
 * @version         3.3
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright Â© 2018, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die;

require_once JPATH_ROOT . '/components/com_flexicontent/classes/helpers/security.php';
require_once JPATH_ROOT . '/components/com_flexicontent/classes/helpers/fileeditor.php';

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Path;
use Joomla\Database\DatabaseInterface;

// Lazy class loading (was JLoader::register): loaded only if/when actually used.
spl_autoload_register(static function ($class) {
	$map = array(
		'FlexicontentControllerBaseAdmin' => JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'base' . DS . 'baseadmin.php',
	);
	if (isset($map[$class]) && is_file($map[$class])) require_once $map[$class];
}, true, true);

// Manually import models in case used by frontend, then models will not be autoloaded correctly via getModel('name')
require_once JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'models' . DS . 'file.php';
require_once JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'models' . DS . 'filemanager.php';

/**
 * FLEXIcontent Files Controller
 *
 * NOTE: -Only- if this controller is needed by frontend URLs, then create a derived controller in frontend 'controllers' folder
 *
 * @since 3.3
 */
class FlexicontentControllerFilemanager extends FlexicontentControllerBaseAdmin
{
	var $records_dbtbl  = 'flexicontent_files';
	var $records_jtable = 'flexicontent_files';

	var $record_name = 'file';
	var $record_name_pl = 'filemanager';

	var $_NAME = 'FILE';
	var $record_alias = 'filename';

	var $runMode = 'standalone';

	var $exitHttpHead = null;
	var $exitMessages = array();
	var $exitLogTexts = array();
	var $exitSuccess  = true;

	/** The file name that a replacement upload must get, see save() */
	protected $replacementName = '';

	/**
	 * Constructor
	 *
	 * @param   array   $config    associative array of configuration settings.
	 *
	 * @since 3.3
	 */
	public function __construct($config = array())
	{
		parent::__construct($config);

		/**
		 * Register task aliases
		 */
		$this->registerTask('uploads', 	'upload');
		$this->registerTask('apply',        'save');
		$this->registerTask('apply_ajax',   'save');
		$this->registerTask('save2new',     'save');
		$this->registerTask('save2copy',    'save');

		$this->option = $this->input->get('option', '', 'cmd');
		$this->task   = $this->input->get('task', '', 'cmd');
		$this->view   = $this->input->get('view', '', 'cmd');
		$this->format = $this->input->get('format', '', 'cmd');

		// Can manage ACL
		$this->canManage = FlexicontentHelperPerm::getPerm()->CanFiles;
	}


	/**
	 * Logic to save a record
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function save()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// Initialize variables
		$app     = \Joomla\CMS\Factory::getApplication();
		$user    = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$params  = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');

		$original_task = $this->task;

		// Read the payload once. Older forms also submit the id inside jform, so
		// accept that value only when it agrees with the top-level record id.
		$data       = $this->input->post->getArray();
		$form_data  = $this->input->get('jform', array(), 'array');
		$request_id = isset($data['id']) ? max(0, (int) $data['id']) : 0;
		$form_id    = isset($form_data['id']) ? max(0, (int) $form_data['id']) : 0;

		if ($request_id && $form_id && $request_id !== $form_id)
		{
			return $this->_abortFileSave($app, 'Conflicting file record ids', '400 Bad Request');
		}

		$data['id'] = $request_id ?: $form_id;
		unset($data['jform']);
		$isnew = $data['id'] == 0;

		// Extra steps before creating the model
		if ($isnew)
		{
			// Nothing needed
		}

		// Get the model
		$model = $this->getModel($this->record_name);

		// Make sure Primary Key is correctly set into the model ... (needed for loading correct item)
		$model->setId($data['id']);
		$record = $model->getItem();
		$authorised_id = (int) $data['id'];

		// Authorise the exact record id that will later be stored. Previously the
		// controller authorised jform[id], then replaced the payload with a second
		// POST read, allowing a different top-level id to reach model::store().
		if (!$model->canEdit($record))
		{
			return $this->_abortFileSave($app, \Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'));
		}
		$is_local_copy = $original_task === 'save2copy' && $authorised_id > 0
			&& (int) $record->id === $authorised_id && (int) $record->url === 0;

		// The save2copy task needs to be handled slightly differently.
		if ($this->task === 'save2copy')
		{
			// Check-in the original row.
			if ($model->checkin($data['id']) === false)
			{
				// Check-in failed
				$this->setError(\Joomla\CMS\Language\Text::sprintf('JLIB_APPLICATION_ERROR_CHECKIN_FAILED', $model->getError()));
				$this->setMessage($this->getError(), 'error');

				/**
				 * For errors, redirect back to referer, instead of the return URL, but skip redirection if inside a
				 * component-area-only view, showing error using current page, since usually we are inside a iframe modal
				 */
				if ($this->input->getCmd('tmpl') !== 'component')
				{
					$this->setRedirect($this->refererURL);
				}

				if ($this->input->get('fc_doajax_submit'))
				{
					jexit(flexicontent_html::get_system_messages_html());
				}
				else
				{
					return false;
				}
			}

			// Reset the ID, the multilingual associations and then treat the request as for Apply.
			$isnew = 1;
			$data['id'] = 0;
			$data['associations'] = array();
			$this->task = 'apply';

			// Keep existing model data (only clear ID)
			$model->set('id', 0);
			$model->setProperty('_id', 0);
		}

		// The apply_ajax task is treat same as apply (also same redirection in case that AJAX submit is skipped)
		elseif ($this->task === 'apply_ajax')
		{
			$this->task = 'apply';
		}

		// Keep the already-authorised identity pinned after save2copy handling.
		$data['id'] = $isnew ? 0 : $authorised_id;

		// Uploader, upload date, lock and external storage data are never accepted from the request
		unset($data['checked_out'], $data['checked_out_time'], $data['estorage_fieldid']);

		if (!$isnew)
		{
			$data['id']          = $authorised_id;
			$data['uploaded_by'] = $record->uploaded_by;
			$data['uploaded']    = $record->uploaded;

			$requested_state = isset($data['published']) ? (int) $data['published'] : (int) $record->published;

			if ($requested_state !== (int) $record->published && !$model->canEditState($record))
			{
				return $this->_abortFileSave($app, \Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'));
			}

			$data['published'] = $requested_state;
		}
		else
		{
			$data['uploaded_by'] = $user->id;
			$data['uploaded']    = \Joomla\CMS\Factory::getDate('now')->toSql();
		}

		require_once JPATH_SITE . '/components/com_flexicontent/classes/helpers/fileeditor.php';
		// Hidden editor controls retain existing values, even if a request posts replacements.
		if (!$isnew)
		{
			$data['url'] = (int) $record->url;
			foreach (array('download_filename' => 'filename_original', 'title' => 'altname', 'description' => 'description', 'language' => 'language', 'access' => 'access', 'stamp' => 'stamp', 'hits' => 'hits', 'storage' => 'filename') as $setting => $property)
			{
				if (!flexicontent_fileeditor::visible($params, $setting)) $data[$property] = $record->$property;
			}
		}
		foreach (array('keep_uploaded_date', 'keep_uploaded_by') as $setting)
		{
			if (!flexicontent_fileeditor::visible($params, $setting)) $this->input->set($setting, 0);
		}
		if (!flexicontent_fileeditor::visible($params, 'keep_uploaded_by')) $this->input->set('keep_uploader_by', 0);

		// File editing does not implicitly grant permission to alter advanced file settings.
		if (!$user->authorise('flexicontent.editfileproperties', 'com_flexicontent'))
		{
			$data['language'] = !$isnew ? $record->language : '*';
			$data['access']   = !$isnew || $is_local_copy ? (int) $record->access : 1;
			$data['stamp']    = !$isnew ? (int) $record->stamp : 1;
			$data['hits']     = !$isnew ? (int) $record->hits : 0;
		}

		$data['description'] = flexicontent_html::dataFilter($data['description'], 32000, 'STRING', 0, 65535);  // Limit description to 32000 characters, and to the bytes of the column

		// Custom (HTML) properties: only enabled ones are taken from the request, others keep their existing value
		unset($data['custom1'], $data['custom2']);
		foreach (flexicontent_fileeditor::filterCustomPost($this->input->post) as $cname => $cvalue) $data[$cname] = $cvalue;
		$data['hits'] = (int) $data['hits'];
		$data['secure'] = empty($data['secure']) ? 0 : 1;
		$data['stamp']  = $data['stamp'] ? 1 : 0;   // only allow 1 or 0
		$data['url']    = (int) ($data['url'] ?? 0);
		$data['url']    = in_array($data['url'], array(1, 2), true) && !$is_local_copy ? $data['url'] : 0;
		if ($isnew && $data['url'] === 0 && !$is_local_copy)
		{
			return $this->_abortFileSave($app, Text::_('FLEXI_PLEASE_INPUT_A_FILE'), '400 Bad Request');
		}

		// Check if we are replacing the file with a new one
		$Filedata = $this->input->files->get('file_replacement');

		// An empty browser file input is metadata editing, not a replacement upload.
		if (is_array($Filedata) && (int) ($Filedata['error'] ?? UPLOAD_ERR_OK) === UPLOAD_ERR_NO_FILE)
		{
			$Filedata = null;
		}

		if ($Filedata && !flexicontent_fileeditor::visible($params, 'replace'))
		{
			http_response_code(400);
			return $this->_abortFileSave($app, \Joomla\CMS\Language\Text::_('FLEXI_FILE_EDITOR_REPLACEMENT_DISABLED'), '400 Bad Request');
		}

		// Check if an existing file is being replaced with a new one (and current file is not a URL)
		if (!$isnew && $Filedata && $data['url'] == 0)
		{
			// Let field/storage integrations validate before the existing file is moved or replaced.
			try
			{
				if (method_exists($app, 'getDispatcher') && class_exists('\Joomla\Event\Event'))
				{
					$replacementEvent = new \Joomla\Event\Event('onFlexicontentBeforeFileReplace', array('file' => clone $record, 'upload' => $Filedata, 'error' => ''));
					$app->getDispatcher()->dispatch('onFlexicontentBeforeFileReplace', $replacementEvent);
					$replacementError = (string) $replacementEvent->getArgument('error', '');
				}
				else
				{
					$replacementError = '';
					$app->triggerEvent('onFlexicontentBeforeFileReplace', array(clone $record, $Filedata, &$replacementError));
				}
			}
			catch (\Throwable $e)
			{
				$replacementError = 'File replacement validation failed';
			}
			if ($replacementError !== '')
			{
				http_response_code(400);
				return $this->_abortFileSave($app, $replacementError, '400 Bad Request');
			}

			// Prepare the handling of the uploaded file via the upload task
			$this->runMode = 'interactive';
			$this->input->set('file-ffname', 'file_replacement');
			$Fobj = (object) $data;
			$upload_errors = null;

			// The old path must come from the authorised database record, never from
			// request-controlled secure / filename values.
			$old_root = $record->secure ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH;
			$oldFilepath = $this->_getSafeLocalFilePath($old_root, $record->filename);

			if ($oldFilepath === false)
			{
				return $this->_abortFileSave($app, 'Invalid existing file path', '400 Bad Request');
			}

			$oldFilepath_temp = $oldFilepath . '__temp.old';
			for ($n = 1; file_exists($oldFilepath_temp); $n++) $oldFilepath_temp = $oldFilepath . '__temp' . $n . '.old';
			$db = Factory::getContainer()->get(DatabaseInterface::class);
			$oldFileIsShared = flexicontent_upload::hasLocalFileReference($db, $record, array($authorised_id));

			// Image fields store the name of the file, not the id of the record: the new file must get the same name
			$this->replacementName = '';

			if (!$oldFileIsShared && flexicontent_upload::isImageFieldValue($db, $record))
			{
				$image_type = static function ($name)
				{
					$ext = strtolower(flexicontent_upload::getExt((string) $name));
					return in_array($ext, array('jpeg', 'jpe'), true) ? 'jpg' : $ext;
				};

				if (!is_string($Filedata['name'] ?? null) || $image_type($Filedata['name']) !== $image_type($record->filename))
				{
					return $this->_abortFileSave($app, \Joomla\CMS\Language\Text::sprintf('FLEXI_FILE_REPLACE_IMAGE_SAME_TYPE', $image_type($record->filename)), '400 Bad Request');
				}

				$this->replacementName = $record->filename;
			}

			// Rename the old file to a temporary name, to avoid conflicts with the new file
			$existingWasRenamed = !$oldFileIsShared && file_exists($oldFilepath) && !file_exists($oldFilepath_temp);
			if ($existingWasRenamed) rename($oldFilepath, $oldFilepath_temp);

			// Handle the uploaded file but without creating a new file record in the database ($Fobj (= File object) is not NULL)
			try {
				$__file_id = $this->upload($Fobj, $upload_errors);
			} catch (Throwable $e) {
				$__file_id = 0;
				if ($existingWasRenamed) rename($oldFilepath_temp, $oldFilepath);
				$app->enqueueMessage($e->getMessage(), 'warning');
			}

			// IF $__file_id is NOT false or zero, then the file was uploaded successfully
			if ($__file_id)	{
				// Get the modified file record data that now refer to the newly uploaded file
				$data = (array) $Fobj;
				$data['id'] = $isnew ? 0 : $authorised_id;

				$new_root = !empty($data['secure']) ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH;
				$newFilepath = $this->_getSafeLocalFilePath($new_root, $data['filename']);

				if ($newFilepath === false)
				{
					if ($existingWasRenamed && file_exists($oldFilepath_temp))
					{
						rename($oldFilepath_temp, $oldFilepath);
					}

					return $this->_abortFileSave($app, 'Invalid replacement file path', '400 Bad Request');
				}

				// The old file is deleted after the record is stored. If that is refused or fails, it is put back
				$undoReplacement = static function () use ($existingWasRenamed, $oldFilepath_temp, $oldFilepath, $newFilepath)
				{
					if (is_file($newFilepath)) unlink($newFilepath);
					if ($existingWasRenamed && is_file($oldFilepath_temp)) rename($oldFilepath_temp, $oldFilepath);
				};
			}
			// If we failed to upload the new file, then restore the old file and tell the user
			else
			{
				if ($existingWasRenamed && file_exists($oldFilepath_temp))
				{
					rename($oldFilepath_temp, $oldFilepath);
				}

				$upload_errors = array_filter(array_map(static function ($msg) { return (string) reset($msg); }, (array) $upload_errors));

				return $this->_abortFileSave($app, implode(' ', $upload_errors) ?: \Joomla\CMS\Language\Text::_('FLEXI_UNABLE_TO_UPLOAD_FILE'), '400 Bad Request');
			}
		}

		switch ($data['url'])
		{
			// CASE local file
			case 0:
				// The filename of an existing local file can only change via the file replacement upload (handled above)
				if (empty($__file_id))
				{
					$data['filename'] = $record->filename;
					$data['secure']   = (int) $record->secure;
				}

				// Validate the (relative) filename, it may include a subfolder but not parent-folder references or NULL bytes
				$data['filename'] = ltrim(preg_replace('#[/\\\\]+#', '/', (string) $data['filename']), '/');

				if ($data['filename'] === '' || strpos($data['filename'], "\0") !== false || preg_match('#(^|/)\.\.(/|$)#', $data['filename']))
				{
					$app->setHeader('status', '403 Forbidden', true);
					$app->enqueueMessage(\Joomla\CMS\Language\Text::_('Invalid filename'), 'error');

					// Skip redirection back to return url if inside a component-area-only view, showing error using current page, since usually we are inside a iframe modal
					if ($this->input->getCmd('tmpl') !== 'component')
					{
						$this->setRedirect($this->returnURL);
					}

					if ($this->input->get('fc_doajax_submit'))
					{
						jexit(flexicontent_html::get_system_messages_html());
					}
					else
					{
						return false;
					}
				}

				$path = $data['secure'] ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH;
				$file_path = $this->_getSafeLocalFilePath($path, $data['filename']);

				if ($file_path === false)
				{
					return $this->_abortFileSave($app, 'Invalid filename', '400 Bad Request');
				}

				// Get file size from filesystem (local file)
				$data['size'] = file_exists($file_path) ? filesize($file_path) : 0;
				break;

			// CASE file URL
			case 1:

				// Validate file URL
				$data['filename_original'] = flexicontent_html::dataFilter($data['filename_original'], 4000, 'STRING', 0);  // Clean bad text/html
				$data['filename'] = flexicontent_html::dataFilter($data['filename'], 4000, 'URL', 0);  // Clean bad text/html

				// Validate a new or changed remote file URL like addurl() does (the URL is validated again whenever it is accessed)
				if ($isnew || empty($record->filename) || (string) $data['filename'] !== (string) $record->filename)
				{
					$url_error = '';
					$url_valid = flexicontent_remote::validateUrl($data['filename'], $url_error);

					if (!$url_valid)
					{
						$app->setHeader('status', '400 Bad Request', true);
						$app->enqueueMessage('Invalid remote file URL: ' . $url_error, 'error');

						// Skip redirection back to return url if inside a component-area-only view, showing error using current page, since usually we are inside a iframe modal
						if ($this->input->getCmd('tmpl') !== 'component')
						{
							$this->setRedirect($this->returnURL);
						}

						if ($this->input->get('fc_doajax_submit'))
						{
							jexit(flexicontent_html::get_system_messages_html());
						}
						else
						{
							return false;
						}
					}

					$data['filename'] = $url_valid['url'];
				}

				// A supplied size wins. Automatic lookup requires a saved configuration
				// opt-in and explicitly trusted hosts, including every redirect.
				if (!empty($data['size']))
				{
					$arr_sizes = array('KBs' => 1024, 'MBs' => (1024 * 1024), 'GBs' => (1024 * 1024 * 1024));
					$size_unit = (int) @ $arr_sizes[$data['size_unit']];
					$data['size'] = ((int) $data['size']) * $size_unit;
				}

				else
				{
					$data['size'] = flexicontent_remote::getSizeOnSave($data['filename']);
				}
				break;

			// CASE JMedia file PATH
			case 2:

				// Validate file PATH
				$_parts = explode('#', $data['filename']);
				$data['filename'] = $_parts[0];
				$data['filename'] = str_replace(' ', '__SPACE__', $data['filename']);
				$data['filename'] = flexicontent_html::dataFilter($data['filename'], 4000, 'PATH', 0);  // Validate JMedia file PATH
				$data['filename'] = str_replace('__SPACE__', ' ', $data['filename']);

				$data['filename_original'] = $data['filename'];
				$data['filename_original'] = str_replace(' ', '__SPACE__', $data['filename_original']);
				$data['filename_original'] = flexicontent_html::dataFilter($data['filename_original'], 4000, 'PATH', 0);  // Validate JMedia file PATH
				$data['filename_original'] = str_replace('__SPACE__', ' ', $data['filename_original']);

				$file_path = $this->_getSafeJMediaPath($data['filename']);

				if ($file_path === false)
				{
					return $this->_abortFileSave($app, 'JMedia file is outside the configured media folders', '400 Bad Request');
				}

				// Get file size from filesystem (local file)
				$data['size'] = file_exists($file_path) ? filesize($file_path) : 0;
				break;
		}

		// Validate the extension after normalizing the value. For remote URLs the
		// extension belongs to the URL path, not its query string or fragment.
		$extension_source = $data['filename'];

		if ((int) $data['url'] === 1)
		{
			$extension_source = (string) parse_url($data['filename'], PHP_URL_PATH);
		}

		$allowed_exts = preg_split('/[\s]*,[\s]*/', strtolower($params->get('upload_extensions', 'bmp,wbmp,csv,doc,docx,webp,gif,ico,jpg,jpeg,odg,odp,ods,odt,pdf,png,ppt,pptx,txt,xcf,xls,xlsx,zip,ics')), -1, PREG_SPLIT_NO_EMPTY);
		$allowed_exts = array_flip($allowed_exts);
		$data['ext'] = strtolower(flexicontent_upload::getExt($extension_source));

		if (!isset($allowed_exts[$data['ext']]))
		{
			if (isset($undoReplacement)) $undoReplacement();

			return $this->_abortFileSave($app, \Joomla\CMS\Language\Text::_('File extension not allowed'));
		}

		// A download name cannot relabel a PDF as another format. The stored file is authoritative.
		if ((int) $data['url'] !== 2)
		{
			$data['filename_original'] = flexicontent_fileeditor::downloadName($data['filename_original'] ?? '', $data['filename']);
		}

		// Replacement upload handling can rebuild the payload. Retain protected settings there too.
		if (!$user->authorise('flexicontent.editfileproperties', 'com_flexicontent'))
		{
			$data['language'] = !$isnew ? $record->language : '*';
			$data['access']   = !$isnew || $is_local_copy ? (int) $record->access : 1;
			$data['stamp']    = !$isnew ? (int) $record->stamp : 1;
			$data['hits']     = !$isnew ? (int) $record->hits : 0;
		}

		// Validate access level exists (set to public otherwise)
		$data['access'] = flexicontent_html::dataFilter($data['access'], 11, 'ACCESSLEVEL', 0);

		try
		{
			$stored = $model->store($data);
		}
		catch (\Throwable $e)
		{
			if (isset($undoReplacement)) $undoReplacement();

			throw $e;
		}

		if (!$stored)
		{
			if (isset($undoReplacement)) $undoReplacement();

			// Set error message and the redirect URL (back to the record form)
			$app->setHeader('status', '500 Internal Server Error', true);
			$this->setError($model->getError() ?: \Joomla\CMS\Language\Text::_('FLEXI_ERROR_SAVING_' . $this->_NAME));
			$this->setMessage($this->getError(), 'error');

			// For errors, skip redirection if in a component-area-only view, showing error using current page, since usually we are inside a iframe modal
			if ($this->input->getCmd('tmpl') !== 'component')
			{
				$this->setRedirect($this->refererURL);
			}

			// Try to check-in the record, but ignore any new errors
			try
			{
				!$isnew ? $model->checkin() : true;
			}
			catch (Exception $e)
			{
			}

			if ($this->input->get('fc_doajax_submit'))
			{
				jexit(flexicontent_html::get_system_messages_html());
			}
			else
			{
				return false;
			}
		}

		// The record names the new file now: delete the old one
		if (isset($undoReplacement) && !$oldFileIsShared && ($newFilepath != $oldFilepath || $existingWasRenamed))
		{
			try
			{
				$path_to_delete = $existingWasRenamed ? $oldFilepath_temp : $oldFilepath;

				if (file_exists($path_to_delete))
				{
					unlink($path_to_delete);
				}
				$app->enqueueMessage(\Joomla\CMS\Language\Text::_('Old file was deleted. New file was assigned to file ID: '. $__file_id), 'message');
			}
			catch (Throwable $e) { $app->enqueueMessage($e->getMessage(), 'warning'); }
		}

		// Clear dependent cache data
		$this->_cleanCache();

		// Check in the record and get record id in case of new item
		$model->checkin();


		/**
		 * Saving is done, decide where to redirect
		 */

		$msg = \Joomla\CMS\Language\Text::_('FLEXI_' . $this->_NAME . '_SAVED');

		switch ($this->task)
		{
			// REDIRECT CASE FOR APPLY / SAVE AS COPY: Save and reload the edit form
			case 'apply':
				$link = 'index.php?option=com_flexicontent&view=' . $this->record_name . '&id=' . (int) $model->get('id');
				break;

			// REDIRECT CASE FOR SAVE and NEW: Save and load new record form
			case 'save2new':
				$link = 'index.php?option=com_flexicontent&view=' . $this->record_name
					. '';
				break;

			// REDIRECT CASES FOR SAVING
			default:
				$link = $this->returnURL;
				break;
		}

		$app->enqueueMessage($msg, 'message');
		$this->setRedirect($link);

		// return;  // comment above and decomment this one to profile the saving operation

		if ($this->input->get('fc_doajax_submit'))
		{
			$messages = flexicontent_html::get_system_messages_html();
			if ($this->input->getInt('fcmodal', 0) && !$isnew)
			{
				$savedFile = $model->getTable();
				if ($savedFile->load($model->getId()))
				{
					$properties = array_flip(array('id', 'filename', 'filename_original', 'altname', 'description', 'ext', 'custom1', 'custom2'));
					$fileData = array_intersect_key((array) $savedFile, $properties);
					$messages .= '<script type="application/json" id="fc-file-saved-data">' . json_encode($fileData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . '</script>';
				}
			}
			jexit($messages);
		}
	}


	/**
	 * Check in a record
	 *
	 * @since	3.3
	 */
	public function checkin()
	{
		parent::checkin();
	}


	/**
	 * Cancel the edit, check in the record and return to the records manager
	 *
	 * @return bool
	 *
	 * @since 3.3
	 */
	public function cancel()
	{
		return parent::cancel();
	}


	/**
	 * Logic to publish records, this WRAPPER for changestate method
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function publish()
	{
		$this->changestate(1);   // Security checks are done by the called method
	}


	/**
	 * * Logic to unpublish records, this WRAPPER for changestate method
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function unpublish()
	{
		$this->changestate(0);   // Security checks are done by the called method
	}


	/**
	 * Upload files
	 *
	 * @since 1.0
	 */
	function upload($Fobj = null, & $exitMessages = null)
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app   = \Joomla\CMS\Factory::getApplication();
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db    = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$session = \Joomla\CMS\Factory::getApplication()->getSession();

		// Force interactive run mode, if given parameters
		$this->runMode = $Fobj ? 'interactive' : $this->runMode;
		$file_id  = 0;  // Set it to 0 to indicate an error if we return early
		$field_id = 0;  // will be set below

		// Force JSON format for 'uploads' task
		$this->format = $this->format != '' ? $this->format : ($this->task === 'uploads' ? 'json' : 'html');

		// Calculate access
		$canuploadfile = $user->authorise('flexicontent.uploadfiles', 'com_flexicontent');
		// A visitor who is not logged in never adds files, whatever the Public group was given
		$is_authorised = $canuploadfile && !$user->guest;

		// Check access
		if (!$is_authorised)
		{
			$this->exitHttpHead = array( 0 => array('status' => '403 Forbidden') );
			$this->exitMessages = array( 0 => array('error' => $user->guest ? 'FLEXI_UPLOAD_LOGIN_REQUIRED' : 'FLEXI_YOUR_ACCOUNT_CANNOT_UPLOAD') );
			$this->exitLogTexts = array();
			$this->exitSuccess  = false;

			return $this->terminate($file_id, $exitMessages);
		}

		$file_row_id = $data_from_sess = $uploader_file_data = false;

		if ($this->task === 'uploads')
		{
			$file = $this->input->files->get('file', '', 'array');
			$file_row_id = $this->input->get('file_row_id', '', 'string');

			$uploader_file_data = $session->get('uploader_file_data', array(), 'flexicontent');

			$data_from_sess = @ $uploader_file_data[$file_row_id];

			if ($data_from_sess)
			{
				$filetitle  = $data_from_sess['filetitle'];
				$filedesc   = $data_from_sess['filedesc'];
				$filelang   = $data_from_sess['filelang'];
				$fileaccess = $data_from_sess['fileaccess'];
				$secure     = $data_from_sess['secure'];
				$stamp      = $data_from_sess['stamp'];

				$fieldid    = $data_from_sess['fieldid'];
				$u_item_id  = $data_from_sess['u_item_id'];
				$file_mode  = $data_from_sess['file_mode'];
			}

			// Print_r($file_row_id); echo "\n"; print_r($uploader_file_data); exit();
		}
		else
		{
			// Default field <input type="file" is name="Filedata" ... get the file
			$ffname = $this->input->get('file-ffname', 'Filedata', 'string');
			$file   = $this->input->files->get($ffname, '', 'raw');

			// Refactor the array swapping positions
			$file = $this->refactorFilesArray($file);

			// Get nested position, and reach the final file data array
			$fname_level1 = (string) $this->input->get('fname_level1', '', 'string');
			$fname_level2 = (string) $this->input->get('fname_level2', '', 'string');
			$fname_level3 = (string) $this->input->get('fname_level3', '', 'string');

			if (strlen($fname_level1))
			{
				$file = $file[$fname_level1];
			}

			if (strlen($fname_level2))
			{
				$file = $file[$fname_level2];
			}

			if (strlen($fname_level3))
			{
				$file = $file[$fname_level3];
			}
		}

		if (empty($data_from_sess))
		{
			$secure  = $this->input->get('secure', 1, 'int');
			$secure  = $secure ? 1 : 0;

			$stamp = $this->input->get('stamp', 1, 'int');
			$stamp = $stamp ? 1 : 0;

			$filetitle  = $this->input->get('file-title', '', 'string');
			$filedesc   = flexicontent_html::dataFilter($this->input->get('file-desc', '', 'string'), 32000, 'STRING', 0, 65535);  // Limit number of characters, and to the bytes of the column
			$filelang   = $this->input->get('file-lang', '*', 'string');
			$fileaccess = $this->input->get('file-access', 1, 'int');
			$fileaccess = flexicontent_html::dataFilter($fileaccess, 11, 'ACCESSLEVEL', 0);  // Validate access level exists (set to public otherwise)

			$fieldid    = $this->input->get('fieldid', 0, 'int');
			$u_item_id  = $this->input->get('u_item_id', 0, 'cmd');
			$file_mode  = $this->input->get('folder_mode', 0, 'int') ? 'folder_mode' : 'db_mode';
		}

		$model = $this->getModel($this->record_name_pl);
		$field = false;

		if ($fieldid)
		{
			$field = $db->setQuery('SELECT * FROM #__flexicontent_fields WHERE id=' . $fieldid)->loadObject();
			$field->parameters = new \Joomla\Registry\Registry($field->attribs);
			$field->item_id = $u_item_id;
		}

		$default_dir = 2;

		if ($field)
		{
			if (in_array($field->field_type, array('file', 'image')))
			{
				$default_dir = 1;  // 'secure' folder
			}
			elseif (in_array($field->field_type, array('mediafile')))
			{
				$default_dir = 0;  // 'media' folder
			}

			$target_dir = $field->parameters->get('target_dir', $default_dir);

			// Force secure / media DB folder according to field configuration
			if (strlen($target_dir) && $target_dir != 2)
			{
				$secure = $target_dir ? 1 : 0;
			}
		}

		if ($field && $field->field_type == 'image' && $field->parameters->get('image_source') == 1)
		{
			$file_mode = 'folder_mode';
		}
		else
		{
			$file_mode = 'db_mode';
		}

		/**
		 * Folder-mode files go into the folder of one content item. As for their removal, the user must be able to edit that item,
		 * and an item that is not saved yet needs the temporary id that was issued to this user. The right to upload is not enough
		 */
		if ($file_mode === 'folder_mode' && !flexicontent_security::canUseItemUploadFolder($app, (string) $u_item_id, $user))
		{
			$this->exitHttpHead = array( 0 => array('status' => '403 Forbidden') );
			$this->exitMessages = array( 0 => array('error' => 'FLEXI_ALERTNOTAUTH_TASK') );
			$this->exitLogTexts = array();
			$this->exitSuccess  = false;

			return $this->terminate($file_id, $exitMessages);
		}

		$estorage_mode = $field
			? $field->parameters->get('estorage_mode', '0')
			: '0';


		// *****************************************
		// Check that a file was provided / uploaded
		// *****************************************
		if (!isset($file['name']))
		{
			$this->exitHttpHead = array( 0 => array('status' => '400 Bad Request') );
			$this->exitMessages = array( 0 => array('error' => 'Filename has invalid characters (or other error occured)') );
			$this->exitLogTexts = array();
			$this->exitSuccess  = false;

			return $this->terminate($file_id, $exitMessages);
		}

		// Chunking might be enabled
		$chunks = $this->input->get('chunks', 0, 'int');

		if ($chunks)
		{
			$chunk = $this->input->get('chunk', 0, 'int');

			// Get / Create target directory
			$targetDir = $app->get('tmp_path') . DIRECTORY_SEPARATOR . "fc_fileselement";

			if (!file_exists($targetDir))
			{
				@ mkdir($targetDir);
			}

			// Create name of the unique temporary filename to use for concatenation of the chunks, or get the filename from session
			$fileName = $this->input->get('filename', '', 'string');

			$uploadId = $this->input->post->getString('upload_id', '');
			$stateKey = preg_match('/^[a-f0-9]{32}$/D', $uploadId) ? 'com_flexicontent.upload.' . $uploadId : $fileName;
			$fileName_tmp = $app->getUserState($stateKey, date('Y_m_d_') . uniqid());

			// The state key is the client-sent file name, so only use a value with the form given below
			if (!is_string($fileName_tmp) || !preg_match('/^\d{4}_\d{2}_\d{2}_[0-9a-f]{13}$/D', $fileName_tmp))
			{
				$fileName_tmp = date('Y_m_d_') . uniqid();
			}
			$app->setUserState($stateKey, $fileName_tmp);
			$filePath_tmp = $targetDir . DIRECTORY_SEPARATOR . $fileName_tmp;

			// CREATE tmp file inside the Joomla temporary folder, but if this FAILS, then CREATE tmp file inside SERVER tmp directory
			if (!$out = @fopen("{$filePath_tmp}", "ab"))
			{
				$targetDir = (ini_get("upload_tmp_dir") ? ini_get("upload_tmp_dir") : sys_get_temp_dir()) . DIRECTORY_SEPARATOR . "fc_fileselement";

				if (!file_exists($targetDir))
				{
					@ mkdir($targetDir);
				}

				$filePath_tmp = $targetDir . DIRECTORY_SEPARATOR . $fileName_tmp;

				if (!$out = @fopen("{$filePath_tmp}", "ab"))
				{
					// Die("{'jsonrpc' : '2.0', 'error' : {'code': 102, 'message': 'Failed to open output stream: " . json_encode($filePath_tmp) . " fopen failed. reason: " . json_encode(implode(' ', error_get_last())) . "'}, 'data' : null}");
					die(json_encode(['jsonrpc' => '2.0', 'error' => ['code' => 102, 'message' => \Joomla\CMS\Language\Text::_('FLEXI_UPLOAD_OUTPUT_STREAM_ERROR')], 'data' => null]));
				}
			}

			if (!empty($_FILES))
			{
				if ($_FILES["file"]["error"] || !is_uploaded_file($_FILES["file"]["tmp_name"]))
				{
					die(json_encode(['jsonrpc' => '2.0', 'error' => ['code' => 103, 'message' => \Joomla\CMS\Language\Text::_('FLEXI_UPLOAD_MOVE_FAILED')], 'data' => null]));
				}

				if (!$in = @fopen($_FILES["file"]["tmp_name"], "rb"))
				{
					die(json_encode(['jsonrpc' => '2.0', 'error' => ['code' => 101, 'message' => \Joomla\CMS\Language\Text::_('FLEXI_UPLOAD_INPUT_STREAM_ERROR')], 'data' => null]));
				}
			}
			else
			{
				if (!$in = @fopen("php://input", "rb"))
				{
					die(json_encode(['jsonrpc' => '2.0', 'error' => ['code' => 101, 'message' => \Joomla\CMS\Language\Text::_('FLEXI_UPLOAD_INPUT_STREAM_ERROR')], 'data' => null]));
				}
			}

			// Read binary input stream and append it to temp file
			while ($buff = fread($in, 4096))
			{
				fwrite($out, $buff);
			}

			@ fclose($out);
			@ fclose($in);

			// If not last chunk terminate further execution
			if ($chunk < $chunks - 1)
			{
				// Return Success JSON-RPC response
				die('{"jsonrpc" : "2.0", "result" : null, "data" : null}');
			}

			// Remove no longer needed file properties from session data
			elseif ($file_row_id && isset($uploader_file_data[$file_row_id]))
			{
				unset($uploader_file_data[$file_row_id]);
				$session->set('uploader_file_data', $uploader_file_data, 'flexicontent');
			}

			// Clear the temporary filename, from user state
			$app->setUserState($stateKey, null);

			// Cleanup left-over files
			if (file_exists($targetDir))
			{
				foreach (new DirectoryIterator($targetDir) as $fileInfo)
				{
					if ($fileInfo->isDot())
					{
						continue;
					}

					if (time() - $fileInfo->getMTime() >= 600)
					{
						unlink($fileInfo->getRealPath());
					}
				}
			}

			// echo "-- chunk: $chunk \n-- chunks: $chunks \n-- targetDir: $targetDir \n--filePath_tmp: $filePath_tmp \n--fileName: $fileName";
			// echo "\n"; print_r($_REQUEST);
			$file['name'] = $fileName;
			$file['tmp_name'] = $filePath_tmp;
			$file['size'] = filesize($filePath_tmp);
			$file['error'] = 0;

			// echo "\n"; print_r($file);
		}

		$file['ext'] = strtolower(flexicontent_upload::getExt($file['name']));
		$file['name_only'] = substr($file['name'], 0, -1 * strlen($file['ext']) - 1);

		// Get the file extension
		$ext = $file['ext'];

		$subfolder_path = '';
		if ($fieldid)
		{
			$_options = array('secure' => $secure);
			$path = $model->getFieldFolderPath($u_item_id, $fieldid, $_options, $subfolder_path);

			// Create field's folder if it does not exist already
			if (!is_dir($path))
			{
				mkdir($path, $mode = 0755, $recursive = true);
			}
		}
		else
		{
			$path = ($secure ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH) . DS;
		}


		// Clean subfolder path BUT only if non-empty and make slashes be UNIX style
		$subfolder_path = $subfolder_path ? Path::clean($subfolder_path . '/') : '';
		$subfolder_path = str_replace('\\', '/', $subfolder_path);



		// Set FTP credentials, if given
		\Joomla\CMS\Client\ClientHelper::setCredentialsFromRequest('ftp');

		// Make the filename safe

		// Get field parameter 'auto_filename_code' which has PHP code to create the filename
		$auto_filename_code = $field->params->auto_filename_code ?? 0;
		$auto_filename      = (int)($field->params->auto_filename ?? 0);
		$auto_filename      = $auto_filename === 2 && !$auto_filename_code ? 0 : $auto_filename;
		$custom_filename    = false;

		if ($field && $auto_filename)
		{
			if ($auto_filename === 2)
			{
				$auto_filename_code = $field->params->auto_filename_code ?? 0;
				$auto_filename_code = preg_replace('/^<\?php(.*)(\?>)?$/s', '$1', $auto_filename_code);
			}

			switch($auto_filename)
			{
				case 2:     // AUTOMATIC value, via custom PHP code
					try {
						ob_start();

						$old_error_reporting = error_reporting(E_ALL & ~E_DEPRECATED & ~2048);  // 2048 = E_STRICT, its constant is deprecated in PHP 8.4
						$old_error_handler = set_error_handler(array($this, 'custom_error_handler'));

						$theFileData = $file;  // used in eval code
						$custom_filename = eval($auto_filename_code);
						unset($theFileData);
						$custom_filename .= '.' . $ext;

						error_reporting($old_error_reporting);
						set_error_handler($old_error_handler);

						$errors = trim(ob_get_contents());
						ob_clean();

						if ($errors) \Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_UPLOAD_RENAME_ERROR', htmlspecialchars($field->label, ENT_QUOTES, 'UTF-8'), htmlspecialchars($errors, ENT_QUOTES, 'UTF-8')), 'notice');
					}
					catch (ParseError $e) {
						\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_UPLOAD_CUSTOM_NAME_ERROR', htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')), 'warning');
					}
					break;
			}
		}

		// Sanitize filename further and make unique
		$params = flexicontent_upload::getUploadParams($field ?? null);
		$err_text = null;
		$filesize = $file['size'];
		$filename_original = strip_tags($file['name']);  // Store original filename before sanitizing the filename
		$upload_check = flexicontent_upload::check($file, $err_text, $params);  // Check that file contents are safe, and also make the filename safe, transliterating it according to given language (this forces lowercase)
		$custom_filename = $Fobj && $this->replacementName !== '' ? $this->replacementName : $custom_filename;  // The name that image fields store, see save()
		$filename     = $custom_filename ?:
			flexicontent_upload::sanitize($path, $file['name']);    // Sanitize the file name (filesystem-safe, (this should have been done above already)) and also return an unique filename for the given folder
		$filepath 	  = \Joomla\Filesystem\Path::clean($path . $filename);
		if ($upload_check && !empty($Fobj->id))
		{
			// A replacement record must identify the file written by this upload.
			$root = $secure ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH;
			$record_path = $this->_getSafeLocalFilePath($root, $subfolder_path . $filename);
			if (!$record_path || !realpath(dirname($record_path)) || realpath(dirname($record_path)) !== realpath(dirname($filepath))
				|| basename($record_path) !== basename($filepath))
			{
				$upload_check = false;
				$err_text = 'FLEXI_UNABLE_TO_UPLOAD_FILE';
			}
		}
		if ($upload_check && $custom_filename && (file_exists($filepath) || is_link($filepath)))
		{
			$upload_check = false;
			$err_text = 'FLEXI_UNABLE_TO_UPLOAD_FILE';
		}

		// Check the final name and assembled contents before either storage path.
		if (!$upload_check || !flexicontent_upload::isSafeUpload($filename, $file['tmp_name']))
		{
			if ($chunks)
			{
				unlink($file['tmp_name']);
			}
			$err_text = $err_text ?: 'FLEXI_WARNFILETYPE';
			$this->exitHttpHead = array( 0 => array('status' => '415 Unsupported Media Type') );
			$this->exitMessages = array( 0 => array('error' => $err_text) );
			$this->exitLogTexts = array( 0 => array(\Joomla\CMS\Log\Log::ERROR => 'Invalid: ' . $filepath . ': ' . \Joomla\CMS\Language\Text::_($err_text)) );
			$this->exitSuccess  = false;

			return $this->terminate($file_id, $exitMessages);
		}

		// echo "\n". $file['tmp_name'] ." => ". $filepath ."\n";

		if ($chunks)
		{
			$move_success = copy($file['tmp_name'], $filepath);
			$move_success ? unlink($file['tmp_name']) : false;
		}
		else
		{
			$move_success = \Joomla\Filesystem\File::upload($file['tmp_name'], $filepath, false, false,
				array('fobidden_ext_in_content' => false));
		}

		// Check of upload failed
		if (!$move_success)
		{
			$this->exitHttpHead = array( 0 => array('status' => '409 Conflict') );
			$this->exitMessages = array( 0 => array('error' => 'FLEXI_UNABLE_TO_UPLOAD_FILE') );
			$this->exitLogTexts = array( 0 => array(\Joomla\CMS\Log\Log::ERROR => \Joomla\CMS\Language\Text::_('FLEXI_UNABLE_TO_UPLOAD_FILE') . ': ' . $filepath) );
			$this->exitSuccess  = false;

			return $this->terminate($file_id, $exitMessages);
		}



		// *****************
		// Upload Successful
		// *****************

		$fileObj = $Fobj ?: new stdClass;
		$fileObj->id = $Fobj ? $fileObj->id : 0;

		// In case of existing FILE object, get the file id
		$file_id = $fileObj->id;

		$fileObj->secure            = $secure;
		$fileObj->filename          = $subfolder_path . $filename;
		$fileObj->filename_original = $Fobj ? $fileObj->filename_original : $filename_original;
		$fileObj->altname           = $Fobj ? $fileObj->altname : ($filetitle ?: $filename_original);
		$fileObj->estorage_fieldid  = $estorage_mode === 'FTP' ? $fieldid : 0;

		$fileObj->size        = $filesize;
		$fileObj->uploaded    = $Fobj && $this->input->get('keep_uploaded_date') ? $Fobj->uploaded : Factory::getDate('now')->toSql();  // We reset date if file is replaced
		$fileObj->uploaded_by = $Fobj && $this->input->getBool('keep_uploaded_by', $this->input->getBool('keep_uploader_by', false))   ? $Fobj->uploaded_by : $user->get('id');

		// File object exists, we are replacing the file
		if ($fileObj->id) return $this->terminate($file_id, $exitMessages);

		$fileObj->url         = 0;
		$fileObj->stamp       = $stamp;
		$fileObj->ext         = $ext;
		$fileObj->published   = 1;

		$fileObj->description = $filedesc;
		foreach (flexicontent_fileeditor::filterCustomPost($this->input) as $cname => $cvalue) $fileObj->$cname = $cvalue;
		$fileObj->language    = strlen($filelang) ? $filelang : '*';
		$fileObj->access      = strlen($fileaccess) ? $fileaccess : 1;
		$fileObj->hits        = 0;

		// A guest has no user id: tie the upload to this session, see flexicontent_security::isOwnGuestUpload()
		if (!$user->get('id'))
		{
			$fileObj->attribs = json_encode(array('guest_upload' => flexicontent_security::guestUploadMarker($app)));
		}

		// A. Database mode
		if ($file_mode == 'db_mode')
		{
			// Insert file record in DB
			// A new row: its required columns (attribs) need a value and its title must fit, or strict mode refuses the INSERT
			flexicontent_db::fitRecordToTable($fileObj, '#__' . $this->records_dbtbl, true);
			$db->insertObject('#__' . $this->records_dbtbl, $fileObj);

			// Get id of new file record
			$fileObj->id = $file_id = (int) $db->insertid();

			// Probe file to find if it is a supported media (audio or video) file
			$fileObj->full_path = $filepath;

			if ($field)
			{
				$res = $model->createMediaData($field, $fileObj);
				if (!$res)
				{
					$error_msg = \Joomla\CMS\Language\Text::_('FLEXI_UPLOAD_MEDIA_PROPERTIES_ERROR')
						. ":\n  " . $model->getError();
					$this->exitHttpHead = array( 0 => array('status' => '500 Error') );
					$this->exitMessages = array( 0 => array('warning' => $error_msg) );
					$this->exitLogTexts = array( 0 => array(\Joomla\CMS\Log\Log::WARNING => $error_msg) );
					$this->exitSuccess  = false;

					return $this->terminate($file_id, $exitMessages);
				}

				// Create audio preview file, if file is a media file
				if (!empty($fileObj->mediaData))
				{
					$res = $model->createAudioPreview($field, $fileObj);
					if (!$res)
					{
						$error_msg = \Joomla\CMS\Language\Text::_('FLEXI_UPLOAD_MEDIA_PREVIEWS_ERROR')
							. ":\n  " . $model->getError();
						$this->exitHttpHead = array( 0 => array('status' => '500 Error') );
						$this->exitMessages = array( 0 => array('warning' => $error_msg) );
						$this->exitLogTexts = array( 0 => array(\Joomla\CMS\Log\Log::WARNING => $error_msg) );
						$this->exitSuccess  = false;

						return $this->terminate($file_id, $exitMessages);
					}
				}
			}
		}

		// B. Custom Folder mode
		else
		{
		}

		// Add information about uploaded file data into the session
		if ($this->input->get('history', 0, 'int'))
		{
			$upload_context = 'fc_upload_history.item_' . $u_item_id . '_field_' . $fieldid;

			$session_files = $session->get($upload_context, array());
			$session_files['ids'][] = $file_id;
			$session_files['names'][] = $filename;
			$session_files['ids_pending'][] = $file_id;
			$session_files['names_pending'][] = $filename;
			$session->set($upload_context, $session_files);
		}

		// Terminate with proper messaging
		$this->exitHttpHead = array( 0 => array('status' => '201 Created') );
		$this->exitMessages[] = array('message' => 'FLEXI_UPLOAD_COMPLETE');
		$this->exitLogTexts = array();
		$this->exitSuccess  = true;

		if ($field && $field->field_type === 'file')
		{
			$fileObj->pdf_preview = flexicontent_security::pdfThumbnailUrl($fileObj, (bool) $field->parameters->get('limit_by_uploader', 0));
		}
		return $this->terminate($file_id, $exitMessages, $fileObj);
	}


	/**
	 * Upload a file by url
	 *
	 * @since 1.0
	 */
	function addurl($Fobj = null, & $exitMessages = null)
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// Initialize variables
		$session = \Joomla\CMS\Factory::getApplication()->getSession();

		// Force interactive run mode, if given parameters
		$this->runMode = $Fobj ? 'interactive' : $this->runMode;
		$file_id = 0;

		// A visitor who is not logged in never adds files, also not as a link
		if (\Joomla\CMS\Factory::getApplication()->getIdentity()->guest)
		{
			$this->exitHttpHead = array(0 => array('status' => '403 Forbidden'));
			$this->exitMessages = array(0 => array('error' => 'FLEXI_UPLOAD_LOGIN_REQUIRED'));
			$this->exitLogTexts = array();
			$this->exitSuccess  = false;

			return $this->terminate($file_id, $exitMessages);
		}

		// 2: File Link (JMedia) , 1: URL Link
		$linktype = $this->input->get('file-link-type', 1, 'int');
		$linktype = $linktype === 2 ? 2 : 1;

		if ($linktype === 1)
		{
			$url = $this->input->get('file-url-data', null, 'string');
			$url = flexicontent_html::dataFilter($url, 4000, 'URL', 0);  // Validate file URL
			$ext = $this->input->get('file-url-ext', null, 'cmd');
		}
		else
		{
			$url = $this->input->get('file-jmedia-data', null, 'string');
			$_parts = explode('#', $url);
			$url = $_parts[0];
			$url = str_replace(' ', '__SPACE__', $url);
			$url = flexicontent_html::dataFilter($url, 4000, 'PATH', 0);  // Validate JMedia file PATH
			$url = str_replace('__SPACE__', ' ', $url);
			$ext = $this->input->get('file-url-ext', null, 'cmd');
			$ext = $ext ?: pathinfo($url, PATHINFO_EXTENSION);
			$jmedia_path = $this->_getSafeJMediaPath($url);

			if ($jmedia_path === false)
			{
				$this->exitHttpHead = array(0 => array('status' => '400 Bad Request'));
				$this->exitMessages = array(0 => array('error' => 'JMedia file is outside the configured media folders'));
				$this->exitLogTexts = array();
				$this->exitSuccess  = false;

				return $this->terminate($file_id, $exitMessages);
			}
		}

		$altname  = $this->input->get('file-url-title', null, 'string');

		$filedesc   = flexicontent_html::dataFilter($this->input->get('file-url-desc', '', 'string'), 32000, 'STRING', 0, 65535);  // Limit number of characters, and to the bytes of the column
		$filelang   = $this->input->get('file-url-lang', '*', 'string');
		$fileaccess = $this->input->get('file-url-access', 1, 'int');
		$fileaccess = flexicontent_html::dataFilter($fileaccess, 11, 'ACCESSLEVEL', 0);  // Validate access level exists (set to public otherwise)

		$fieldid   = $this->input->get('fieldid', 0, 'int');
		$u_item_id = $this->input->get('u_item_id', 0, 'cmd');
		$filesize  = $this->input->get('file-url-size', 0, 'int');
		$size_unit = $this->input->get('size_unit', 'KBs', 'cmd');


		// Check if the form fields are not empty
		if (!$url)
		{
			$this->exitHttpHead = array( 0 => array('status' => '400 Bad Request') );
			$this->exitMessages = array( 0 => array('error' => Text::_('FLEXI_WARNFILEURLFORM')) );
			$this->exitLogTexts = array();
			$this->exitSuccess  = false;

			return $this->terminate($file_id, $exitMessages);
		}

		// Remote URL records must pass the shared remote URL validation (flexicontent_remote): HTTP(S) only,
		// no credentials, host resolving (IPv4 and IPv6) to public addresses unless it is the site itself or a trusted host
		if ($linktype === 1)
		{
			$url_error = '';
			$url_valid = flexicontent_remote::validateUrl($url, $url_error);

			if (!$url_valid)
			{
				$this->exitHttpHead = array(0 => array('status' => '400 Bad Request'));
				$this->exitMessages = array(0 => array('error' => 'Invalid remote file URL: ' . $url_error));
				$this->exitLogTexts = array();
				$this->exitSuccess  = false;

				return $this->terminate($file_id, $exitMessages);
			}

			$url = $url_valid['url'];
		}

		if (empty($filesize))
		{
			if ($linktype === 1)
			{
				// This also runs inside frontend item saves: the remote helper uses
				// administrator-configured policy, never caller permissions or input.
				$filesize = flexicontent_remote::getSizeOnSave($url);
			}
			else  // $linktype === 2
			{
				$filesize = is_file($jmedia_path) ? filesize($jmedia_path) : 0;
			}
		}

		else
		{
			$arr_sizes = array('KBs' => 1024, 'MBs' => (1024 * 1024), 'GBs' => (1024 * 1024 * 1024));
			$size_unit = (int) @ $arr_sizes[$size_unit];

			if ($size_unit)
			{
				$filesize = ((int) $filesize) * $size_unit;
			}
			else
			{
				$filesize = 0;
			}
		}

		$db 	= \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user	= \Joomla\CMS\Factory::getApplication()->getIdentity();
		$field  = false;

		if ($fieldid)
		{
			$field = $db->setQuery('SELECT * FROM #__flexicontent_fields WHERE id=' . $fieldid)->loadObject();
			$field->parameters = new \Joomla\Registry\Registry($field->attribs);
			$field->item_id = $u_item_id;
		}

		$default_dir = 2;
		$secure      = 1;

		if ($field)
		{
			if (in_array($field->field_type, array('file', 'image')))
			{
				$default_dir = 1;  // 'secure' folder
			}
			elseif (in_array($field->field_type, array('mediafile')))
			{
				$default_dir = 0;  // 'media' folder
			}

			$target_dir = $field->parameters->get('target_dir', $default_dir);

			// Force secure / media DB folder according to field configuration
			if (strlen($target_dir) && $target_dir != 2)
			{
				$secure = $target_dir ? 1 : 0;
			}
		}

		$fileObj = new stdClass;
		$fileObj->filename    = $url;
		$fileObj->filename_original = $url;
		$fileObj->altname     = $altname;

		$fileObj->url         = $linktype;
		$fileObj->secure      = $secure;
		$fileObj->stamp       = 0;
		$fileObj->ext         = $ext;

		$fileObj->description = $filedesc;
		foreach (flexicontent_fileeditor::filterCustomPost($this->input) as $cname => $cvalue) $fileObj->$cname = $cvalue;
		$fileObj->language    = strlen($filelang) ? $filelang : '*';
		$fileObj->access      = strlen($fileaccess) ? $fileaccess : 1;

		$fileObj->hits        = 0;
		$fileObj->size        = $filesize;
		$fileObj->uploaded    = \Joomla\CMS\Factory::getDate('now')->toSql();
		$fileObj->uploaded_by = $user->get('id');

		// A guest has no user id: tie the link to this session as an upload is, see flexicontent_security::isOwnGuestUpload().
		// Without it the guest's own link is refused when the form is posted again after a failed save
		if (!$user->get('id'))
		{
			$fileObj->attribs = json_encode(array('guest_upload' => flexicontent_security::guestUploadMarker(\Joomla\CMS\Factory::getApplication())));
		}

		// A new row: its required columns (attribs) need a value and its title must fit, or strict mode refuses the INSERT
		flexicontent_db::fitRecordToTable($fileObj, '#__' . $this->records_dbtbl, true);
		$db->insertObject('#__' . $this->records_dbtbl, $fileObj);

		// Get id of new file record
		$file_id = (int) $db->insertid();

		// Add information about added (URL) file data into the session
		if ($this->input->get('history', 0, 'int'))
		{
			$upload_context = 'fc_upload_history.item_' . $u_item_id . '_field_' . $fieldid;

			$session_files = $session->get($upload_context, array());
			$session_files['ids'][] = $file_id;
			$session_files['names'][] = $url;
			$session_files['ids_pending'][] = $file_id;
			$session_files['names_pending'][] = $url;
			$session->set($upload_context, $session_files);
		}

		// Terminate with proper messaging
		$this->exitHttpHead = array( 0 => array('status' => '201 Created') );
		$this->exitMessages = array( 0 => array('message' => 'FLEXI_FILE_ADD_SUCCESS') );
		$this->exitLogTexts = array();
		$this->exitSuccess  = true;

		return $this->terminate($file_id, $exitMessages);
	}


	/**
	 * Abort a file-record save using the response mode expected by the caller.
	 *
	 * @param   object  $app      Joomla application
	 * @param   string  $message  Error message
	 * @param   string  $status   HTTP status
	 *
	 * @return  boolean
	 */
	protected function _abortFileSave($app, $message, $status = '403 Forbidden')
	{
		$app->setHeader('status', $status, true);
		$app->enqueueMessage($message, 'error');

		if ($this->input->getCmd('tmpl') !== 'component')
		{
			$this->setRedirect($this->returnURL);
		}

		if ($this->input->get('fc_doajax_submit'))
		{
			jexit(flexicontent_html::get_system_messages_html());
		}

		return false;
	}


	/**
	 * Resolve a relative file name below an allowed root and reject traversal,
	 * absolute paths and symlinks that escape that root.
	 *
	 * @param   string  $root      Allowed filesystem root
	 * @param   string  $filename  Relative file name
	 *
	 * @return  string|boolean
	 */
	protected function _getSafeLocalFilePath($root, $filename)
	{
		$filename = str_replace('\\', '/', (string) $filename);

		if (
			$filename === ''
			|| strpos($filename, "\0") !== false
			|| $filename[0] === '/'
			|| preg_match('#^[a-zA-Z]:/#', $filename)
			|| preg_match('#(^|/)\.\.(/|$)#', $filename)
		)
		{
			return false;
		}

		$root_real = realpath($root);

		if ($root_real === false)
		{
			return false;
		}

		$candidate = Path::clean($root_real . DS . str_replace('/', DS, $filename));

		if (!$this->_isPathInside($candidate, $root_real))
		{
			return false;
		}

		// Existing files (including symlinks) must resolve below the same root.
		if (file_exists($candidate) || is_link($candidate))
		{
			$resolved = realpath($candidate);

			if ($resolved === false || !$this->_isPathInside($resolved, $root_real))
			{
				return false;
			}
		}

		return $candidate;
	}


	/**
	 * Resolve a Joomla Media path below one of com_media's configured roots.
	 *
	 * @param   string  $filename  Root-relative JMedia path
	 *
	 * @return  string|boolean
	 */
	protected function _getSafeJMediaPath($filename)
	{
		$filename = ltrim(str_replace('\\', '/', (string) $filename), '/');
		$media_params = \Joomla\CMS\Component\ComponentHelper::getParams('com_media');
		$media_roots = array_unique(array_filter(array(
			trim((string) $media_params->get('file_path', 'images'), '/\\'),
			trim((string) $media_params->get('image_path', 'images'), '/\\'),
		)));

		foreach ($media_roots as $relative_root)
		{
			$relative_root = str_replace('\\', '/', $relative_root);

			if ($filename !== $relative_root && strpos($filename, $relative_root . '/') !== 0)
			{
				continue;
			}

			$relative_file = ltrim(substr($filename, strlen($relative_root)), '/');
			$resolved = $this->_getSafeLocalFilePath(JPATH_ROOT . DS . str_replace('/', DS, $relative_root), $relative_file);

			if ($resolved !== false)
			{
				return $resolved;
			}
		}

		return false;
	}


	/**
	 * Test canonical path containment, case-insensitively on Windows.
	 */
	protected function _isPathInside($path, $root)
	{
		$path = rtrim(Path::clean($path), '/\\');
		$root = rtrim(Path::clean($root), '/\\');

		if (DS === '\\')
		{
			$path = strtolower($path);
			$root = strtolower($root);
		}

		return $path === $root || strpos($path, $root . DS) === 0;
	}


	/**
	 * Check if current user can remove folder-mode files of the given (unique) item id
	 *
	 * - saved items: user must have edit privilege on the content item
	 * - unsaved items: the temporary item id must have been issued to this session
	 *
	 * @param   string  $u_item_id  The item id, or the temporary unique item id of an unsaved item
	 * @param   object  $user       The user object
	 *
	 * @return  boolean
	 *
	 * @since 5.0.3
	 */
	protected function _canRemoveFolderModeFiles($u_item_id, $user)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		$u_item_id = (string) $u_item_id;

		if ($u_item_id === '' || $u_item_id === '0')
		{
			return false;
		}

		// CASE: saved item, check edit privilege on the item
		if (ctype_digit($u_item_id))
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
			$item_id = (int) $u_item_id;
			$created_by = $db->setQuery('SELECT created_by FROM #__content WHERE id = ' . $item_id)->loadResult();

			if ($created_by === null || $created_by === false)
			{
				return false;
			}

			$asset = 'com_content.article.' . $item_id;

			return $user->authorise('core.edit', $asset)
				|| ($user->id && (int) $created_by === (int) $user->id && $user->authorise('core.edit.own', $asset));
		}

		// Retry state can contain a client-chosen value after a failed POST.
		// Only a temporary ID signed by this site for this user grants access to unsaved upload folders.
		return flexicontent_security::isIssuedTemporaryItemId(
			\Joomla\CMS\Factory::getApplication(), $u_item_id
		);
	}


	/**
	 * Logic to delete records
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function removeunlink()
	{
		$this->input->set('unlink', 1);

		return $this->remove();
	}


	/**
	 * Create HTML list of items (with links to edit them), that use files
	 *
	 * @param   array   $usage_items  Result of the model method getFilesUsageItems()
	 * @param   array   $files        File records keyed by file id
	 * @param   int     $max_items    Max number of items to list
	 *
	 * @return  string
	 */
	protected function _getUsageItemsHtml(array $usage_items, array $files, $max_items = 100)
	{
		$li = array();

		foreach (array_slice($usage_items, 0, $max_items, true) as $usage_item)
		{
			$names = array();

			foreach (array_keys($usage_item->files) as $_fid)
			{
				if (isset($files[$_fid]))
				{
					$names[] = htmlspecialchars($files[$_fid]->filename_original ? $files[$_fid]->filename_original : $files[$_fid]->filename, ENT_QUOTES, 'UTF-8');
				}
			}

			$li[] = '<li><a href="' . \Joomla\CMS\Router\Route::_('index.php?option=com_flexicontent&task=items.edit&id=' . $usage_item->id) . '" target="_blank" rel="noopener">'
				. htmlspecialchars($usage_item->title, ENT_QUOTES, 'UTF-8') . '</a> <small>(#' . $usage_item->id . ')</small>'
				. ' &ndash; <small>' . (count($names) > 3 ? implode(', ', array_slice($names, 0, 3)) . ' ... +' . (count($names) - 3) : implode(', ', $names)) . '</small></li>';
		}

		return '<ul>' . implode('', $li) . '</ul>'
			. (count($usage_items) > $max_items ? '... +' . (count($usage_items) - $max_items) : '');
	}


	public function remove()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// Initialize variables
		$app   = \Joomla\CMS\Factory::getApplication();
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db     = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$fieldid    = $this->input->get('fieldid', 0, 'int');
		$u_item_id  = $this->input->get('u_item_id', 0, 'cmd');
		$file_mode  = $this->input->get('folder_mode', 0, 'int') ? 'folder_mode' : 'db_mode';

		// Check for zero selected records
		$cid = $this->input->get('cid', array(), 'array');

		if ($file_mode != 'folder_mode')
		{
			// These are file ids, for DB-mode
			$cid = ArrayHelper::toInteger($cid);
		}

		if (!is_array($cid) || count($cid) < 1)
		{
			$this->exitHttpHead = array( 0 => array('status' => '400 Bad Request') );
			$this->exitMessages = array( 0 => array('error' => 'FLEXI_SELECT_ITEM_DELETE') );
			$this->exitLogTexts = array();
			$this->exitSuccess  = false;

			return $this->terminate(null, $exitMessages);
		}

		// Calculate access
		/**
		 * Because we do not have ACL for individual files, we will abort here if both of 'flexicontent.deletefile' or 'flexicontent.deleteownfile' are not granted at component level
		 *
		 * Note later we check: 'flexicontent.deletefile' or (ownership + 'flexicontent.deleteownfile') by using $model->getDeletable($cid)
		 */
		$candelete     = $user->authorise('flexicontent.deletefile', 'com_flexicontent');
		$candeleteown  = $user->authorise('flexicontent.deleteownfile', 'com_flexicontent');

		// Different handling for folder_mode
		if ($file_mode == 'folder_mode')
		{
			$field = $fieldid
				? $db->setQuery('SELECT * FROM #__flexicontent_fields WHERE id = ' . (int) $fieldid)->loadObject()
				: null;

			/**
			 * Folder-mode removal is only valid for image fields that store their files in per-item folders (image_source = 1).
			 * Refuse anything else, e.g. DB-mode fields, because the given (file)names would be used to delete shared file manager files
			 */
			if ($field && $field->field_type === 'image')
			{
				$field->parameters = new \Joomla\Registry\Registry($field->attribs);
				$field->item_id = $u_item_id;
			}

			if (!$field || $field->field_type !== 'image' || (int) $field->parameters->get('image_source', 0) !== 1)
			{
				$this->exitHttpHead = array( 0 => array('status' => '400 Bad Request') );
				$this->exitMessages = array( 0 => array('error' => 'Field is not an image field in folder mode') );
				$this->exitLogTexts = array();
				$this->exitSuccess  = false;

				return $this->terminate(null, $exitMessages);
			}

			/**
			 * Folder-mode files belong to a specific content item, thus unless user can delete any file,
			 * require edit privilege on the item (or for unsaved items, a valid temporary item id)
			 */
			if (!$candelete && !$this->_canRemoveFolderModeFiles($u_item_id, $user))
			{
				$this->exitHttpHead = array( 0 => array('status' => '403 Forbidden') );
				$this->exitMessages = array( 0 => array('error' => 'FLEXI_ALERTNOTAUTH_TASK') );
				$this->exitLogTexts = array();
				$this->exitSuccess  = false;

				return $this->terminate(null, $exitMessages);
			}

			$failed_files = array();

			foreach ($cid as $filename)
			{
				$filename = rawurldecode((string) $filename);

				// Default 'CMD' filtering is maybe too aggressive, but allowing UTF8 will not work in all filesystems, so we do not allow
				// $filename_original = iconv(mb_detect_encoding($filename, mb_detect_order(), true), "UTF-8", $filename);

				// Only plain filenames are accepted, refuse directory separators, parent-folder references and NULL bytes
				if ($filename === '' || $filename !== basename($filename) || strpos($filename, '..') !== false || preg_match('#[/\\\\\x00]#', $filename))
				{
					$failed_files[] = $filename;
					continue;
				}

				if (!FLEXIUtilities::call_FC_Field_Func($field->field_type, 'removeOriginalFile', array(&$field, $filename)))
				{
					$failed_files[] = $filename;
				}
			}

			$failed_msg = !count($failed_files) ? '' : \Joomla\CMS\Language\Text::_('FLEXI_UNABLE_TO_CLEANUP_ORIGINAL_FILE') . ': ' . implode(', ', $failed_files);
			$delete_count = count($cid) - count($failed_files);

			if ($delete_count)
			{
				$this->exitHttpHead = array( 0 => array('status' => '200 OK') );
				$this->exitMessages = array( 0 => array('message' => $delete_count . ' ' . \Joomla\CMS\Language\Text::_('FLEXI_FILES_DELETED')) );

				if (count($failed_files))
				{
					$app->enqueueMessage($failed_msg, 'warning');
				}
			}
			else
			{
				$this->exitHttpHead = array( 0 => array('status' => '500 Internal Server Error') );
				$this->exitMessages = array( 0 => array('error' => $failed_msg) );
			}

			$this->exitLogTexts = array();
			$this->exitSuccess  = count($failed_files) == 0;

			return $this->terminate(null, $exitMessages);
		}

		// DB-mode deletion uses the component-level file permissions. Folder-mode
		// files were authorised against their owning item above so frontend authors
		// do not lose cleanup of images belonging to items they can edit.
		if (!$candelete && !$candeleteown)
		{
			$this->exitHttpHead = array(0 => array('status' => '403 Forbidden'));
			$this->exitMessages = array(0 => array('error' => 'FLEXI_ALERTNOTAUTH_TASK'));
			$this->exitLogTexts = array();
			$this->exitSuccess  = false;

			return $this->terminate(null, $exitMessages);
		}

		$msg = '';

		$db->setQuery('SELECT * FROM #__' . $this->records_dbtbl . ' WHERE id IN (' . implode(',', $cid) . ')');
		$files = $db->loadObjectList('id');
		$cid = array_keys($files);

		$model = $this->getModel($this->record_name_pl);
		$deletable = $model->getDeletable($cid);

		// Remove the assignments of files that are in use, then delete them (task: removeunlink)
		if ($this->input->getInt('unlink', 0) && count($cid) != count($deletable))
		{
			if (!$candelete || !$user->authorise('core.edit', 'com_content'))
			{
				$this->exitHttpHead = array(0 => array('status' => '403 Forbidden'));
				$this->exitMessages = array(0 => array('error' => 'FLEXI_ALERTNOTAUTH_TASK'));
				$this->exitLogTexts = array();
				$this->exitSuccess  = false;

				return $this->terminate(null, $exitMessages);
			}

			$unlink_ids = array_values(array_diff($cid, $deletable));
			$usage_items = $model->getFilesUsageItems($unlink_ids);
			$unlinked = $model->removeAssociations($unlink_ids);

			if ($unlinked === false)
			{
				$this->exitHttpHead = array(0 => array('status' => '500 Internal Server Error'));
				$this->exitMessages = array(0 => array('error' => \Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') . ' : ' . $model->getError()));
				$this->exitLogTexts = array();
				$this->exitSuccess  = false;

				return $this->terminate(null, $exitMessages);
			}

			$app->enqueueMessage(
				\Joomla\CMS\Language\Text::sprintf('FLEXI_FILEMAN_ASSOC_REMOVED', count($unlinked['items']), count($unlink_ids))
				. $this->_getUsageItemsHtml($usage_items, $files),
				'message'
			);

			// Files may be in use via ways that we cannot unlink (e.g. image fields), recalculate
			$deletable = $model->getDeletable($cid);
		}

		// Find files that are currently in use
		if (count($cid) != count($deletable))
		{
			$_del = array_flip($deletable);
			$inuse_files = array();

			foreach ($files as $_id => $file)
			{
				if (isset($_del[$_id]))
				{
					continue;
				}

				$inuse_files[] = htmlspecialchars($file->filename_original ?: $file->filename, ENT_QUOTES, 'UTF-8');
			}

			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_CANNOT_REMOVE_FILES_IN_USE') . ': ' . implode(', ', $inuse_files), 'warning');

			// List the items that use these files (with links to edit them), so that the associations can be removed
			$blocked = array_diff($cid, $deletable);
			$usage_items = $model->getFilesUsageItems($blocked, $imageFileIds);
			$help = $imageFileIds ? '<p>' . \Joomla\CMS\Language\Text::_('FLEXI_FILEMAN_REMOVE_GALLERY_USAGE') . '</p>' : '';
			$unlinkable = array_diff($blocked, $imageFileIds);
			if ($unlinkable && $candelete && $user->authorise('core.edit', 'com_content'))
			{
				// The warning links to a read-only confirmation. The form submits the exact file IDs by POST.
				$link = new \Joomla\CMS\Uri\Uri($this->returnURL ?: 'index.php?option=com_flexicontent&view=filemanager');
				$link->setVar('fc_confirm_unlink', implode(',', $unlinkable));
				$link->setFragment('fc-unlink-confirm');
				$help .= '<p><a href="' . htmlspecialchars((string) $link, ENT_QUOTES, 'UTF-8') . '">'
					. Text::_('FLEXI_FILEMAN_REMOVE_ASSOC_DELETE') . '</a></p>';
			}

			if ($usage_items)
			{
				$app->enqueueMessage(
					\Joomla\CMS\Language\Text::sprintf('FLEXI_FILES_IN_USE_BY_ITEMS', count($usage_items))
					. $this->_getUsageItemsHtml($usage_items, $files)
					. $help,
					'warning'
				);
			}

			$cid = $deletable;
		}

		// Find files allowed to be deleted
		$allowed_files = array();
		$denied_files = array();

		foreach ($cid as $_id)
		{
			if (!isset($files[$_id]))
			{
				continue;
			}

			$filename = $files[$_id]->filename_original
				? $files[$_id]->filename_original
				: $files[$_id]->filename;

			// Note: component 'deleteownfile' was checked above
			if ($candelete || ($user->get('id') && $files[$_id]->uploaded_by == $user->get('id')))
			{
				$allowed_files[$_id] = $filename;
			}
			else
			{
				$denied_files[$_id] = $filename;
			}
		}

		if (count($denied_files))
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_FILES_DELETE_DENIED', htmlspecialchars(implode(', ', $denied_files), ENT_QUOTES, 'UTF-8')), 'warning');
		}

		$allowed_cid = array_keys($allowed_files);

		// Check for error during delete operation
		if (count($allowed_cid) && !$model->delete($allowed_cid))
		{
			$this->exitHttpHead = array( 0 => array('status' => '500 Internal Server Error') );
			$this->exitMessages = array( 0 => array('error' => \Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') . ' : ' . $model->getError()) );
			$this->exitLogTexts = array();
			$this->exitSuccess  = false;

			return $this->terminate(null, $exitMessages);
		}

		if (count($allowed_cid))
		{
			$msg .= count($allowed_cid) . ' ' . \Joomla\CMS\Language\Text::_('FLEXI_FILES_DELETED');
		}

		// Clear cache and return
		$cache = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => 'com_flexicontent']);
		$cache->clean();

		$this->setRedirect($this->returnURL, $msg);
	}



	/**
	 * Logic to modify the state of records, other state modifications tasks are wrappers to this task
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function changestate($state = 1)
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		$app   = \Joomla\CMS\Factory::getApplication();
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db    = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		// Calculate access
		/**
		 * Because we do not have ACL for individual files, we will abort here if both of 'flexicontent.publishfile' or 'flexicontent.publishownfile' are not granted at component level
		 *
		 * Note: later we will check:  $canpublish || ($user->get('id') && $files[$_id]->uploaded_by == $user->get('id'))
		 */
		$canpublish = $user->authorise('flexicontent.publishfile', 'com_flexicontent');
		$canpublishown = $user->authorise('flexicontent.publishownfile', 'com_flexicontent');
		$is_authorised = $canpublish || $canpublishown;

		// Check access
		if (!$is_authorised)
		{
			$app->setHeader('status', '403 Forbidden', true);
			$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');

			return;
		}

		$cid = $this->input->get('cid', array(), 'array');
		$cid = ArrayHelper::toInteger($cid);

		if (!is_array($cid) || count($cid) < 1)
		{
			$app->setHeader('status', '400 Bad Request', true);
			$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_($state ? 'FLEXI_SELECT_ITEM_PUBLISH' : 'FLEXI_SELECT_ITEM_UNPUBLISH'), 'error');

			return;
		}

		$db->setQuery('SELECT * FROM #__flexicontent_files WHERE id IN (' . implode(',', $cid) . ')');
		$files = $db->loadObjectList('id');
		$cid = array_keys($files);

		$model = $this->getModel($this->record_name_pl);

		$msg = '';
		$allowed_files = array();
		$denied_files = array();

		foreach ($cid as $_id)
		{
			if (!isset($files[$_id]))
			{
				continue;
			}

			$filename = $files[$_id]->filename_original
				? $files[$_id]->filename_original
				: $files[$_id]->filename;

			if ($canpublish || ($user->get('id') && $files[$_id]->uploaded_by == $user->get('id')))
			{
				$allowed_files[$_id] = $filename;
			}
			else
			{
				$denied_files[$_id] = $filename;
			}
		}

		if (count($denied_files))
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_FILES_STATE_DENIED', htmlspecialchars(implode(', ', $denied_files), ENT_QUOTES, 'UTF-8')), 'warning');
		}

		$allowed_cid = array_keys($allowed_files);

		if (count($allowed_cid) && !$model->publish($allowed_cid, $state))
		{
			$app->setHeader('status', '500 Internal Server Error', true);
			$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') . ' : ' . $model->getError(), 'error');

			return;
		}

		if (count($allowed_cid))
		{
			$msg .= \Joomla\CMS\Language\Text::_($state ? 'FLEXI_PUBLISHED' : 'FLEXI_UNPUBLISHED') . ': ' . implode(', ', $allowed_files);
		}

		$cache = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => 'com_flexicontent']);
		$cache->clean();

		$this->setRedirect($this->returnURL, $msg);
	}


	/**
	 * Upload a file from a server directory
	 *
	 * @since 1.0
	 */
	function addlocal($Fobj = null, & $exitMessages = null)
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or jexit(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		static $imported_files = array();
		$file_ids = array();
		$this->runMode = $Fobj ? 'interactive' : $this->runMode;
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		if ($user->guest || !$user->authorise('flexicontent.uploadfiles', 'com_flexicontent'))
		{
			$this->exitHttpHead = array(array('status' => '403 Forbidden'));
			$this->exitMessages = array(array('error' => $user->guest ? 'FLEXI_UPLOAD_LOGIN_REQUIRED' : 'FLEXI_YOUR_ACCOUNT_CANNOT_UPLOAD'));
			$this->exitLogTexts = array();
			$this->exitSuccess = false;
			return $this->terminate($file_ids, $exitMessages);
		}

		$filesdir = $Fobj ? $Fobj->file_dir_path : $this->input->get('file-dir-path', '', 'string');
		$filesdir = str_replace('\\', '/', (string) $filesdir);
		// The file manager and CSV import accept site-relative paths with leading separators.
		$relative_dir = ltrim($filesdir, '/');
		if ($filesdir !== '' && $relative_dir === '') $relative_dir = '.';
		$site_root = realpath(JPATH_SITE);
		$directory = $site_root !== false ? $this->_getSafeLocalFilePath($site_root, $relative_dir) : false;
		$filesdir = $directory !== false ? realpath($directory) : false;
		if ($filesdir === false || !is_dir($filesdir) || !$this->_isPathInside($filesdir, $site_root))
		{
			$this->exitHttpHead = array(array('status' => '400 Bad Request'));
			$this->exitMessages = array(array('error' => 'FLEXI_WARN_NO_FILE_DIR'));
			$this->exitLogTexts = array();
			$this->exitSuccess = false;
			return $this->terminate($file_ids, $exitMessages);
		}

		$app    = \Joomla\CMS\Factory::getApplication();
		$db 		= \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$params = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');

		$is_importcsv = $this->task === 'importcsv';

		// Get file properties
		$secure  = $Fobj ? $Fobj->secure : $this->input->get('secure', 1, 'int');
		$secure  = $secure ? 1 : 0;

		$stamp  = $Fobj ? $Fobj->stamp : $this->input->get('stamp', 1, 'int');
		$stamp  = $stamp ? 1 : 0;

		$filedesc   = flexicontent_html::dataFilter($this->input->get('file-desc', '', 'string'), 32000, 'STRING', 0, 65535);  // Limit number of characters, and to the bytes of the column
		$filelang   = $this->input->get('file-lang', '*', 'string');
		$fileaccess = $this->input->get('file-access', 1, 'int');
		$fileaccess = flexicontent_html::dataFilter($fileaccess, 11, 'ACCESSLEVEL', 0);  // Validate access level exists (set to public otherwise)

		// Get the filename regexp
		$regexp   = $Fobj ? $Fobj->file_filter_re : $this->input->get('file-filter-re', '.', 'string');

		// Delete after adding flag
		$keep = $Fobj ? $Fobj->keep : $this->input->get('keep', 1, 'int');
		if (!$keep && !$user->authorise('flexicontent.deletefile', 'com_flexicontent'))
		{
			$this->exitHttpHead = array(array('status' => '403 Forbidden'));
			$this->exitMessages = array(array('error' => 'FLEXI_ALERTNOTAUTH'));
			$this->exitSuccess = false;
			return $this->terminate($file_ids, $exitMessages);
		}
		$storage_roots = $user->authorise('flexicontent.viewallfiles', 'com_flexicontent') ? array()
			: array_filter(array(realpath(COM_FLEXICONTENT_FILEPATH), realpath(COM_FLEXICONTENT_MEDIAPATH)));

		// Get desired extensions from request
		$filter_ext = $this->input->get('file-filter-ext', '', 'string');
		$filter_ext	= $filter_ext ? explode(',', $filter_ext) : array();

		foreach ($filter_ext as $_i => $_ext)
		{
			$filter_ext[$_i] = strtolower($_ext);
		}

		// Get extensions allowed by configuration, and intersect them with desired extensions
		$allowed_exts = preg_split("/[\s]*,[\s]*/", strtolower($params->get('upload_extensions', 'bmp,wbmp,csv,doc,docx,webp,gif,ico,jpg,jpeg,odg,odp,ods,odt,pdf,png,ppt,pptx,txt,xcf,xls,xlsx,zip,ics')), -1, PREG_SPLIT_NO_EMPTY);
		$allowed_exts = $filter_ext ? array_intersect($filter_ext, $allowed_exts) : $allowed_exts;
		$allowed_exts = array_flip($allowed_exts);


		// Get files
		$filenames = \Joomla\Filesystem\Folder::files($filesdir, $regexp);

		// Create the folder if it does not exists
		$destpath = ($secure ? COM_FLEXICONTENT_FILEPATH : COM_FLEXICONTENT_MEDIAPATH) . DS;

		if (!is_dir($destpath))
		{
			if (!mkdir($destpath, 0755, true))
			{
				$this->exitHttpHead = array( 0 => array('status' => '500 Internal Server Error') );
				$this->exitMessages = array( 0 => array('error' => 'Error. Unable to create folders') );
				$this->exitLogTexts = array();
				$this->exitSuccess  = false;

				return $this->terminate($file_ids, $exitMessages);
			}
		}

		$added = array();
		$excluded = array();

		if ($filenames)
		{
			for ($n = 0; $n < count($filenames); $n++)
			{
				$ext = strtolower(flexicontent_upload::getExt($filenames[$n]));

				if (!isset($allowed_exts[$ext]))
				{
					$excluded[] = $filenames[$n];
					continue;
				}

				$source_path = $filesdir . DS . $filenames[$n];
				$source = realpath($source_path);
				// Copy only resolved files inside the site. A move must remove a regular source entry.
				if ($source === false || !$this->_isPathInside($source, $site_root) || !is_file($source)
					|| !isset($allowed_exts[strtolower(flexicontent_upload::getExt($source))])
					|| (!$keep && is_link($source_path)))
				{
					$excluded[] = $filenames[$n];
					continue;
				}

				foreach ($storage_roots as $storage_root)
				{
					if ($this->_isPathInside($source, $storage_root))
					{
						$excluded[] = $filenames[$n];
						continue 2;
					}
				}

				// The same source may be needed in both storage folders. Reuse its actual
				// stored name before sanitize() chooses a new name for an existing file.
				if ($is_importcsv && isset($imported_files[$secure][$source]))
				{
					list($filename, $file_id) = $imported_files[$secure][$source];
					$file_ids[$filename] = $file_id;
					continue;
				}

				$filename = flexicontent_upload::sanitize($destpath, $filenames[$n]);
				$destination = $destpath . $filename;

				if (!flexicontent_upload::isSafeUpload($filename, $source))
				{
					$excluded[] = $filenames[$n];
					continue;
				}

				// Copy or move the file
				$success = $keep ? \Joomla\Filesystem\File::copy($source, $destination) : \Joomla\Filesystem\File::move($source, $destination);

				if ($success)
				{
					$filesize = filesize($destination);

					$fileObj = new stdClass;
					$fileObj->filename          = $filename;
					$fileObj->filename_original = $filenames[$n];
					$fileObj->altname           = $filename;

					$fileObj->url         = 0;
					$fileObj->secure      = $secure;
					$fileObj->stamp       = $stamp;
					$fileObj->ext         = $ext;

					$fileObj->description = $filedesc;
					foreach (flexicontent_fileeditor::filterCustomPost($this->input) as $cname => $cvalue) $fileObj->$cname = $cvalue;
					$fileObj->language    = strlen($filelang) ? $filelang : '*';
					$fileObj->access      = strlen($fileaccess) ? $fileaccess : 1;

					$fileObj->hits        = 0;
					$fileObj->size        = $filesize;
					$fileObj->uploaded    = \Joomla\CMS\Factory::getDate('now')->toSql();
					$fileObj->uploaded_by = $user->get('id');

					// Add the record to the DB
					// A new row: its required columns (attribs) need a value and its title must fit, or strict mode refuses the INSERT
					flexicontent_db::fitRecordToTable($fileObj, '#__' . $this->records_dbtbl, true);
					$db->insertObject('#__' . $this->records_dbtbl, $fileObj);
					$file_ids[$filename] = $db->insertid();

					// Add file ID to files imported by import task
					if ($is_importcsv)
					{
						$imported_files[$secure][$source] = array($filename, $file_ids[$filename]);
					}

					$added[] = $filenames[$n];
				}
			}

			if (count($added))
			{
				$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_FILES_COPIED_SUCCESS', count($added)), 'message');
			}

			if (count($excluded))
			{
				$app->enqueueMessage(\Joomla\CMS\Language\Text::sprintf('FLEXI_FILES_EXCLUDED_WARNING', count($excluded)) . ' : ' . implode(', ', $excluded), 'warning');
			}
		}


		if (!$file_ids)
		{
			$this->exitHttpHead = array( 0 => array('status' => '400 Bad Request') );
			$this->exitMessages = array( 0 => array('error' => 'FLEXI_WARN_NO_FILES_IN_DIR') );
			$this->exitLogTexts = array();
			$this->exitSuccess  = false;

			return $this->terminate($file_ids, $exitMessages);
		}

		// Terminate with proper messaging
		$this->exitHttpHead = array( 0 => array('status' => '201 Created') );
		$this->exitMessages = array( 0 => array('message' => 'FLEXI_FILE_ADD_SUCCESS') );
		$this->exitLogTexts = array();
		$this->exitSuccess  = true;

		return $this->terminate($file_ids, $exitMessages);
	}


	/**
	 * Logic to create the view for record editing
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function edit()
	{
		$app      = \Joomla\CMS\Factory::getApplication();
		$user     = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$session  = \Joomla\CMS\Factory::getApplication()->getSession();
		$document = \Joomla\CMS\Factory::getApplication()->getDocument();

		$this->input->set('view', $this->record_name);
		$this->input->set('hidemainmenu', 1);

		// Get/Create the view
		$viewType   = $document->getType();
		$viewName   = $this->input->get('view', $this->default_view, 'cmd');
		$viewLayout = $this->input->get('layout', 'default', 'string');
		$view = $this->getView($viewName, $viewType, '', array('base_path' => $this->basePath, 'layout' => $viewLayout));

		// Get/Create the model
		$model = $this->getModel($this->record_name);

		// Try to load file by attributes in HTTP Request
		if (0)
		{
			$record = $model->getRecord(array(
				'filename' => '',
			));
		}

		// Try to load by unique ID or NAME
		else
		{
			$record = $model->getItem();
		}

		// Push the model into the view (as default), later we will call the view display method instead of calling parent's display task, because it will create a 2nd model instance !!
		$view->setModel($model, true);
		$view->document = $document;

		// Calculate access
		$is_authorised = $model->canEdit($record);

		// Check access
		if (!$is_authorised)
		{
			$app->setHeader('status', '403 Forbidden', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');

			if ($this->input->getCmd('tmpl') !== 'component')
			{
				$this->setRedirect($this->returnURL);
			}

			return;
		}

		// Check if record is checked out by other editor
		if ($model->isCheckedOut($user->get('id')))
		{
			$app->setHeader('status', '400 Bad Request', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_EDITED_BY_ANOTHER_ADMIN'), 'warning');

			if ($this->input->getCmd('tmpl') !== 'component')
			{
				$this->setRedirect($this->returnURL);
			}

			return;
		}

		// Checkout the record and proceed to edit form
		if (!$model->checkout())
		{
			$app->setHeader('status', '400 Bad Request', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') . ' : ' . $model->getError(), 'error');

			if ($this->input->getCmd('tmpl') !== 'component')
			{
				$this->setRedirect($this->returnURL);
			}

			return;
		}

		// Call display method of the view, instead of calling parent's display task, because it will create a 2nd model instance !!
		$view->display();
	}


	/**
	 * Method for clearing cache of data depending on records type
	 *
	 * @return void
	 *
	 * @since 3.2.0
	 */
	protected function _cleanCache()
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		$cache = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => 'com_flexicontent']);
		$cache->clean();
	}


	/**
	 * Logic to set the access level of the records
	 *
	 * @return void
	 *
	 * @since 3.3
	 */
	public function access()
	{
		// Check for request forgeries
		\Joomla\CMS\Session\Session::checkToken('request') or die(\Joomla\CMS\Language\Text::_('JINVALID_TOKEN'));

		// Initialize variables
		$app   = \Joomla\CMS\Factory::getApplication();
		$user  = \Joomla\CMS\Factory::getApplication()->getIdentity();

		if (!$user->authorise('flexicontent.editfileproperties', 'com_flexicontent'))
		{
			$app->setHeader('status', '403 Forbidden', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');
			return;
		}

		// Get model
		$model = $this->getModel($this->record_name_pl);

		// Get and santize records ids
		$cid = $this->input->get('cid', array(), 'array');
		$cid = ArrayHelper::toInteger($cid);

		// Check at least one item was selected
		if (!count($cid))
		{
			$app->setHeader('status', '500 Internal Server Error', true);
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_NO_ITEMS_SELECTED'), 'error');
			$this->setRedirect($this->returnURL);

			return;
		}

		// Batch: set the same access level to all selected files
		$file_model = $this->getModel($this->record_name);
		$batch_access = $this->input->getInt('batch_access', 0);

		if ($batch_access > 0)
		{
			$perms = FlexicontentHelperPerm::getPerm();
			$allowed = array();
			$accesses = array();
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_files.php';
			$__fcTableDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$row = new flexicontent_files($__fcTableDb);

			foreach ($cid as $_id)
			{
				if ($row->load($_id) && $perms->CanFiles && ($perms->CanViewAllFiles || $user->id == $row->uploaded_by) && $file_model->canEdit($row))
				{
					$allowed[] = $_id;
					$accesses[$_id] = $batch_access;
				}
			}

			if ($allowed && !$model->saveaccess($allowed, $accesses))
			{
				$app->setHeader('status', '500 Internal Server Error', true);
				$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') . ' : ' . $model->getError(), 'error');

				return;
			}

			\Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => 'com_flexicontent'])->clean();
			$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::sprintf('FLEXI_FILEMAN_ACCESS_CHANGED', count($allowed), count($cid)));

			return;
		}

		$file_id = (int) reset($cid);
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/flexicontent_files.php';
		$__fcTableDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$row = new flexicontent_files($__fcTableDb);
		$loaded = $row->load($file_id);

		// Calculate access
		$perms = FlexicontentHelperPerm::getPerm();
		$is_authorised = $loaded && $perms->CanFiles && ($perms->CanViewAllFiles || $user->id == $row->uploaded_by) && $file_model->canEdit($row);

		// Check access
		if (!$is_authorised)
		{
			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ALERTNOTAUTH_TASK'), 'error');
			$app->setHeader('status', '403 Forbidden', true);
			$this->setRedirect($this->returnURL);

			return;
		}

		// Get new record access
		$accesses = $this->input->get('access', array(), 'array');
		$accesses = ArrayHelper::toInteger($accesses);
		//$access = $accesses[$file_id];

		if (!$model->saveaccess($file_id, $accesses))
		{
			$app->setHeader('status', '500 Internal Server Error', true);
			$this->setRedirect($this->returnURL, \Joomla\CMS\Language\Text::_('FLEXI_OPERATION_FAILED') . ' : ' . $model->getError(), 'error');

			return;
		}

		$cache = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)->createCacheController('callback', ['defaultgroup' => 'com_flexicontent']);
		$cache->clean();

		$isAjax = $this->input->get('isAjax', 0, 'int');
		if ($isAjax)
		{
			jexit(json_encode(array('status' => 'success')));
		}

		$this->setRedirect($this->returnURL);
	}


	/**
	 * START OF CONTROLLER SPECIFIC METHODS
	 */

	/**
	 * CONTROLLER specific Helper Methods (non-task methods)
	 */


	/*
	 * Restructure a FILES array for easier usage
	 */
	function refactorFilesArray(&$f)
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		if (empty($f['name']) || !is_array($f['name']))
		{
			return $f; // Nothing more to do
		}

		$level0_keys = array_keys($f);
		$level1_keys = array_keys($f['name']);

		// Swap indexLevel_N with indexLeveL_N+1, until there are no more inner arrays
		foreach ($level0_keys  as  $i)  // level0_keys are: name, type, tmp_name, error, size
		{
			foreach ($level1_keys  as  $k1)  // Level1_keys are: the indexes of ... file['name']
			{
				$r1[$k1][$i] = $f[$i][$k1];

				if (!is_array($r1[$k1][$i]))
				{
					continue;
				}

				foreach (array_keys($r1[$k1][$i])  as  $k2)
				{
					$r2[$k1][$k2][$i] = $r1[$k1][$i][$k2];

					if (!is_array($r2[$k1][$k2][$i]))
					{
						continue;
					}

					foreach (array_keys($r2[$k1][$k2][$i])  as  $k3)
					{
						$r3[$k1][$k2][$k3][$i] = $r2[$k1][$k2][$i][$k3];
					}
				}
			}
		}

		if (isset($r3))
		{
			return $r3;
		}
		elseif (isset($r2))
		{
			return $r2;
		}
		else
		{
			return $r1;
		}
	}


	/**
	 * Set credentials for using FTP layer for file handling
	 */
	function ftpValidate()
	{
		$this->input->get('task', '', 'cmd') !== __FUNCTION__ or die(__FUNCTION__ . ' : direct call not allowed');

		// Set FTP credentials, if given
		\Joomla\CMS\Client\ClientHelper::setCredentialsFromRequest('ftp');
	}

	public function custom_error_handler($errno, $errstr, $errfile, $errline)
	{
		if (!(error_reporting() & $errno))
		{
			// This error code is not included in error_reporting, so let it fall through to the standard PHP error handler
			return false;
		}

		switch ($errno) {
			case E_NOTICE:
			case E_USER_NOTICE:
			case E_DEPRECATED:
			case E_USER_DEPRECATED:
			case 2048:  // E_STRICT, only raised before PHP 8
				echo("NOTICE: $errstr at line: $errline \n");
				break;

			case E_WARNING:
			case E_USER_WARNING:
				echo("WARNING: $errstr at line: $errline \n");
				break;

			case E_ERROR:
			case E_USER_ERROR:
			case E_RECOVERABLE_ERROR:
				echo("ERROR: $errstr at line: $errline \n");

			default:
				echo("UNKNOWN ERROR at line: $errline \n");
		}
	}
}

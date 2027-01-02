<?php
defined( '_JEXEC' ) or die( 'Restricted access' );
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Path;

class flexicontent_upload
{
	public static function getAllowedExtensions($uconf)
	{
		return array_values(array_unique(array_filter(preg_split('/\s*,\s*/', strtolower(
			$uconf->get('upload_extensions', 'bmp,wbmp,csv,doc,docx,webp,gif,ico,jpg,jpeg,odg,odp,ods,odt,pdf,png,ppt,pptx,txt,xcf,xls,xlsx,zip,ics')
			. ',' . $uconf->get('ignore_extensions', '')
		)))));
	}

	/** Resolve the same upload restrictions for the field UI and the endpoint. */
	public static function getUploadParams($field = null)
	{
		$params = clone \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$componentMax = $params->get('upload_maxsize', 10000000);
		if ($field && isset($field->parameters))
		{
			$params->merge($field->parameters);
		}
		if ($field && $field->field_type === 'image')
		{
			$images = array('bmp', 'wbmp', 'gif', 'jpg', 'jpeg', 'png', 'webp', 'ico');
			$allowed = preg_split('/\s*,\s*/', strtolower($params->get('upload_extensions', implode(',', $images)) ?? ''));
			$params->set('upload_extensions', implode(',', array_intersect($images, $allowed)));
			$params->set('ignore_extensions', '');
			$params->set('image_extensions', implode(',', $images));
			$params->set('restrict_uploads', 1);
		}
		if ($field && $field->field_type === 'mediafile')
		{
			// Both the inline uploader and My Files use these rules at the upload endpoint.
			$defaults = 'mp3,m4a,wav,ogg,oga,webm,mp4,m4v,mov';
			$media = explode(',', $defaults . ',aac,flac,opus,ogv,mpeg,mp4a,mp4v');
			$configured = $field->parameters->get('upload_extensions') ?: $field->parameters->get('iam_upload_extensions');
			$requested = preg_split('/[\s,]+/', strtolower(trim($configured ?: $defaults)));
			$allowed = array_intersect($media, array_map(static fn($ext) => ltrim($ext, '.'), $requested));
			$params->set('upload_extensions', $allowed ? implode(',', $allowed) : $defaults);
			$params->set('ignore_extensions', '');
			$params->set('restrict_uploads', 1);
			$legacyMax = (int) $field->parameters->get('iam_upload_maxsize', 0) * 1000000;
			$params->set('upload_maxsize', $field->parameters->get('upload_maxsize', $legacyMax ?: $componentMax));
		}
		return $params;
	}

	/**
	 * Access level for the record of a new file: the submitted level, or if none was submitted (e.g. CSV import), the
	 * "Access of new files" of the File / Media file field that the file is added to. Public without such a field.
	 */
	public static function getNewFileAccess($submitted = null, $field = null)
	{
		$access = is_scalar($submitted) && trim((string) $submitted) !== '' ? $submitted
			: ($field && isset($field->parameters) ? $field->parameters->get('iform_access_default', 1) : 1);

		return (int) flexicontent_html::dataFilter((int) $access, 11, 'ACCESSLEVEL', 0);  // An unknown level becomes public
	}

	/**
	 * Whether an image field in DB mode names this file, in an item or in a version of an item. Such a field stores the
	 * name of the file, not the id of its record.
	 */
	public static function isImageFieldValue($db, $file)
	{
		$name = (string) $file->filename;
		if ($name === '' || (int) $file->url !== 0) return false;

		$field_ids = array();
		foreach ($db->setQuery("SELECT id, attribs FROM #__flexicontent_fields WHERE field_type = 'image'")->loadObjectList() as $field)
		{
			$params = new \Joomla\Registry\Registry($field->attribs);
			if ((int) $params->get('image_source', 0) === 0 && (int) $params->get('target_dir', 1) === (int) $file->secure) $field_ids[] = (int) $field->id;
		}
		if (!$field_ids) return false;

		$where = ' WHERE field_id IN (' . implode(',', $field_ids) . ') AND (value = ' . $db->quote($name)
			. ' OR value LIKE ' . $db->quote('%' . $db->escape('"originalname";s:' . strlen($name) . ':"' . $name . '";', true) . '%', false) . ')';

		foreach (array('#__flexicontent_fields_item_relations', '#__flexicontent_items_versions') as $table)
		{
			if ($db->setQuery('SELECT 1 FROM ' . $table . $where, 0, 1)->loadResult()) return true;
		}

		return false;
	}

	/** Existing thumbnail files owned by a DB-mode image, never arbitrary directory contents. */
	public static function getImageThumbnails($file, $fields, $includeWebp = true)
	{
		$name = (string) $file->filename;
		if (!$name || $name !== basename($name) || preg_match('#[/\\\\\x00]#', $name) || strpos($name, '..') !== false) return array();
		$root = realpath(JPATH_SITE);
		$paths = array();
		foreach ($fields as $field)
		{
			$params = new \Joomla\Registry\Registry($field->attribs);
			if ((int) $params->get('image_source', 0) !== 0 || (int) $params->get('target_dir', 1) !== (int) $file->secure) continue;
			$folder = realpath(JPATH_SITE . '/' . $params->get('dir', 'images/stories/flexicontent'));
			if (!$folder || !$root || strpos($folder . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR) !== 0 || $folder === $root) continue;
			foreach (array('b', 'l', 'm', 's') as $size) foreach (array('', 'fld' . (int) $field->id . '_') as $prefix)
			{
				$names = array($size . '_' . $prefix . $name);
				if ($includeWebp) $names[] = $size . '_' . $prefix . pathinfo($name, PATHINFO_FILENAME) . '.webp';
				foreach ($names as $thumb)
				{
					$path = $folder . DIRECTORY_SEPARATOR . $thumb;
					if (is_file($path) && !is_link($path)) $paths[$path] = $path;
				}
			}
		}
		return array_values($paths);
	}

	static function makeSafe($file, $language = null)
	{
		// Replace [] with () and multiple spaces with a single hyphen.
		$file = trim($file);
		$file = str_replace('[', '(', $file);
		$file = str_replace(']', ')', $file);
		$file = preg_replace('![\s]+!', '-', $file);

		// Replace $*"[]:;|/ with dash after removing any leading / trailing spaces
		$file = preg_replace('![\$\*\"\[\]\:\;\|\/]]+!', '_', $file);

		// Remove any trailing dots, as those aren't ever valid file names
		$file = rtrim($file, '.');

		// Regex for removing non-safe characters after transliteration.
		$regex = array('#(\.){2,}#', '#[^A-Za-z0-9\(\)\.\_\-]#', '#^\.#');

		// Language transliteration should include given language, and also site + admin defaults (most useful is site default)
		$lang_params = \Joomla\CMS\Component\ComponentHelper::getParams('com_languages');
		$lang_site_default  = $lang_params->get('site', '*');
		$lang_admin_default = $lang_params->get('admin', '*');

		$langs = array();

		// Most uploads give no language, and PHP 8.5 deprecates null as an array key
		if ($language && $language != '*')
		{
			$langs[$language] = true;
		}

		$langs[$lang_site_default]  = $lang_site_default != '*';
		$langs[$lang_admin_default] = $lang_admin_default != '*';

		// Try to transliterate according to given language and site + admin default languages
		$file_safe = false;
		$transformed = '';

		foreach($langs as $language => $do)
		{
			if ($do)
			{
				$transformed = \Joomla\CMS\Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage($language, false)->transliterate($file);
				$transformed = $transformed ? preg_replace('![\s]+!', '-', trim($transformed)) : '';
				$file_safe = $transformed ? preg_replace($regex, '', $transformed) : false;

				// Stop trying transliterations if a complete job was done
				if ($transformed && $transformed == $file_safe)
				{
					break;
				}
				$file_safe = false;
			}
		}

		// Finally if none of transliterations did a good enough job (if less than 50% of file remained)
		// (It could be because of wrong language(s) tried)
		// then avoid bad looking filenames by using current time
		if ( !$file_safe )
		{
			$ext = self::getExt($file);
			$file_safe = preg_replace($regex, '', preg_replace('![\s]+!', '-', trim($transformed)));

			// Without PHP's intl extension the letters of the name can be unchanged and are all removed above
			$name_left = preg_replace('#\.?' . preg_quote($ext, '#') . '$#i', '', $file_safe);

			if (strlen($transformed) < 0.5 * strlen($file) || !preg_match('#[A-Za-z0-9]#', $name_left))
			{
				$file_safe = date('Y-m-d_H.i.s') .'.'. $ext;
			}
		}

		$file_safe = preg_replace('/-+/', '-', $file_safe);
		$file_safe = trim($file_safe, '-');

		// Return filename that is filesystem safe
		return $file_safe;
	}


	static function parseByteLimit($limit)
	{
		if (is_numeric($limit)) return $limit;  // already in bytes
	
		$v = (int)$limit;
		$type = substr($limit, -1);
		
		switch (strtoupper($type)) {
			case 'P': $v *= 1024;
			case 'T':	$v *= 1024;
			case 'G':	$v *= 1024;
			case 'M': $v *= 1024;
			case 'K': $v *= 1024;
			break;
		}
		return $v;
	}


	/**
	 * Gets upload Limits
	 *
	 * @return array with limits
	 * @since 3.0
	 */
	static function getPHPuploadLimit()
	{
		$post_max   = flexicontent_upload::parseByteLimit(ini_get('post_max_size'));
		$upload_max = flexicontent_upload::parseByteLimit(ini_get('upload_max_filesize'));
		if ($upload_max < $post_max) {
			$limit = array('value'=>$upload_max, 'name'=>'upload_max_filesize');
		}
		else {
			$limit = array('value'=>$post_max, 'name'=>'post_max_size');
		}
		// Sucosin limitation
		if (extension_loaded('suhosin')) {
			$post_max = flexicontent_upload::parseByteLimit(ini_get('suhosin.post.max_value_length'));
			if ($post_max < $limit['value']) $limit = array('value'=>$post_max, 'name'=>'suhosin.post.max_value_length');
		}
		return $limit;
	}


	/**
	 * Gets the extension of a file name
	 *
	 * @param string $file The file name
	 * @return string | boolean  The file extension or false if file does not have extension
	 * @since 1.5
	 */
	static function getExt($file)
	{
		$dot = strrpos($file, '.');

		if ($dot === false)
		{
			return '';
		}
		
		return (string) substr($file, $dot + 1);
		//return pathinfo($file, PATHINFO_EXTENSION);
	}

	/** Check every extension in the name that will be written to disk. */
	public static function isSafeFilename($filename)
	{
		if (strpos($filename, "\0") !== false) return false;
		$name = strtolower(basename(str_replace('\\', '/', $filename)));
		$extensions = array_slice(explode('.', $name), 1);
		return $name !== '.user.ini'
			&& !array_intersect($extensions, File::FORBIDDEN_FILE_EXTENSIONS)
			&& !in_array('htaccess', $extensions, true);
	}

	/** Apply Joomla's content checks to a completed upload or a local import. */
	public static function isSafeUpload($filename, $path)
	{
		return self::isSafeFilename($filename) && is_file($path) && is_readable($path)
			&& File::isSafeFile(array(
				'name' => basename(str_replace('\\', '/', $filename)),
				'tmp_name' => $path,
				'type' => '',
				'error' => 0,
				'size' => 0,
			), array('fobidden_ext_in_content' => false));
	}

	/** Check the stored path, including older records with different path separators. */
	public static function hasLocalFileReference($db, $file, $excludedIds = array())
	{
		return (bool) self::getReferencedLocalFiles($db, array($file), $excludedIds);
	}

	/** Return the input keys of uploads still in use. Check the basename candidates in one scan. */
	public static function getReferencedLocalFiles($db, array $files, $excludedIds = array())
	{
		if (!$files)
		{
			return array();
		}

		$roots = array(COM_FLEXICONTENT_MEDIAPATH, COM_FLEXICONTENT_FILEPATH);
		$names = $paths = $targets = array();
		$pathOf = static function ($file) use ($roots) {
			return Path::clean($roots[(int) (bool) $file->secure] . '/' . str_replace('\\', '/', $file->filename));
		};
		$targetOf = static function ($path) {
			$canonical = realpath($path);
			return $canonical !== false && DS === '\\' ? strtolower($canonical) : $canonical;
		};

		foreach ($files as $key => $file)
		{
			$name = strtolower(basename(str_replace('\\', '/', $file->filename)));
			$names[$name] = 'LOWER(filename) LIKE ' . $db->quote('%' . $db->escape($name, true), false);
			$path = $pathOf($file);
			$paths[$path][$key] = true;
			$canonical = $targetOf($path);
			if ($canonical !== false)
			{
				$targets[$canonical][$key] = true;
			}
		}

		$query = 'SELECT filename, secure FROM #__flexicontent_files WHERE url = 0'
			. ' AND (' . implode(' OR ', $names) . ')';
		if ($excludedIds)
		{
			$query .= ' AND id NOT IN (' . implode(',', array_map('intval', $excludedIds)) . ')';
		}

		$referenced = array();
		foreach ($db->setQuery($query)->loadObjectList() as $other)
		{
			$path = $pathOf($other);
			$referenced += $paths[$path] ?? array();
			$canonical = $targetOf($path);
			if ($canonical !== false)
			{
				$referenced += $targets[$canonical] ?? array();
			}
		}

		return $referenced;
	}


	/**
	 * Checks uploaded file
	 *
	 * @param string $file The file name
	 * @param string $err  Set (return) the error string in it
	 * @param string $file view 's parameters
	 * @return string The file extension
	 * @since 1.5
	 */
	static function check(&$file, &$err, &$params, $language=null)
	{
		if (!$params)
		{
			$params = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );
		}


		// ************************
		// Check non-empty filename
		// ************************
		
		if(empty($file['name']))
		{
			$err = 'FLEXI_PLEASE_INPUT_A_FILE';
			return false;
		}
	if (!self::isSafeFilename($file['name']))
	{
		$err = 'FLEXI_WARNFILETYPE';
		return false;
	}



		// ***************************************************************
		// Make filename safe, transliterating according to given language
		// ***************************************************************
		
		$language = $language ? $language : (!empty($file['language']) ? $file['language'] : '*');   // * would usually be interpretted as frontend site default language
		$file['name'] = flexicontent_upload::makeSafe($file['name'], $language);


		// ***************************************
		// Check if the image file type is allowed
		// ***************************************
		
		$format = strtolower(flexicontent_upload::getExt($file['name'])?? '');

		$allowed_exts = preg_split("/[\s]*,[\s]*/", strtolower($params->get('upload_extensions', 'bmp,wbmp,csv,doc,docx,webp,gif,ico,jpg,jpeg,odg,odp,ods,odt,pdf,png,ppt,pptx,txt,xcf,xls,xlsx,zip,ics') ?? ''));
		$allowed_exts = array_flip($allowed_exts);

		$ignored_exts = preg_split("/[\s]*,[\s]*/", strtolower($params->get('ignore_extensions') ?? ''));
		$ignored_exts = array_flip($ignored_exts);

		if ($format === '' || !self::isSafeFilename($file['name']) || (!isset($allowed_exts[$format]) && !isset($ignored_exts[$format])))
		{
			$err = 'FLEXI_WARNFILETYPE';
			return false;
		}


		// **************
		// Check filesize
		// **************
		
		$maxSize = (int) $params->get( 'upload_maxsize', 0 );
		if ($maxSize > 0 && (int) $file['size'] > $maxSize)
		{
			$err = 'FLEXI_WARNFILETOOLARGE';
			return false;
		}


		// **********************************************
		// Check extension and mime type are both allowed
		// **********************************************
		
		$imginfo = null;
		$images = explode( ',', $params->get( 'image_extensions', 'bmp,wbmp,gif,jpg,jpeg,png,webp,ico' ));
		
		if ($params->get('restrict_uploads', 1) )
		{
			if (in_array($format, $images))  // if its an image run it through getimagesize
			{
				if (($imginfo = getimagesize($file['tmp_name'])) === FALSE)
				{
					$err = 'FLEXI_WARNINVALIDIMG';
					return false;
				}

			}
			
			else if ( !isset($ignored_exts[$format]) )
			{
				// if its not an image...and we're not ignoring it
				// Both lists can be unset: explode() of null is deprecated
				$allowed_mime = explode(',', (string) $params->get('upload_mime'));
				$illegal_mime = explode(',', (string) $params->get('upload_mime_illegal'));

				if (function_exists('finfo_open') /*&& $params->get('check_mime',1)*/)
				{
					// We have fileinfo
					$finfo = finfo_open(FILEINFO_MIME);
					$type = finfo_file($finfo, $file['tmp_name']);
					if(strlen($type) && !in_array($type, $allowed_mime) && in_array($type, $illegal_mime)) {
						$err = 'FLEXI_WARNINVALIDMIME';
						return false;
					}

				}
				else if(function_exists('mime_content_type') /*&& $params->get('check_mime',1)*/)
				{
					// we have mime magic
					$type = mime_content_type($file['tmp_name']);

					if(strlen($type) && !in_array($type, $allowed_mime) && in_array($type, $illegal_mime)) {
						$err = 'FLEXI_WARNINVALIDMIME';
						return false;
					}

				}
			}
		}


		// ***************************
		// Check for XSS safe contents
		// ***************************
		
		$xss_check = file_get_contents($file['tmp_name'], false, null, 0, 256);
		$html_tags = array('abbr','acronym','address','applet','area','audioscope','base','basefont',
			'bdo','bgsound','big','blackface','blink','blockquote','body','bq','br','button','caption',
			'center','cite','code','col','colgroup','comment','custom','dd','del','dfn','dir','div','dl','dt',
			'em','embed','fieldset','fn','font','form','frame','frameset','h1','h2','h3','h4','h5','h6','head',
			'hr','html','iframe','ilayer','img','input','ins','isindex','keygen','kbd','label','layer','legend',
			'li','limittext','link','listing','map','marquee','menu','meta','multicol','nobr','noembed','noframes',
			'noscript','nosmartquotes','object','ol','optgroup','option','param','plaintext','pre','rt','ruby','s','samp',
			'script','select','server','shadow','sidebar','small','spacer','span','strike','strong','style','sub','sup','table',
			'tbody','td','textarea','tfoot','th','thead','title','tr','tt','ul','var','wbr','xml','xmp','!DOCTYPE', '!--');
		foreach($html_tags as $tag)
		{
			// A tag is '<tagname ', so we need to add < and a space or '<tagname>'
			if(stristr($xss_check, '<'.$tag.' ') || stristr($xss_check, '<'.$tag.'>'))
			{
				$err = 'FLEXI_WARNIEXSS';
				return false;
			}
		}
		
		return true;
	}


	/**
	* Sanitize the file name allowing only filesystem-safe characters, and return an unique filename for the given folder
	*
	* @since 1.0
	*
	* @param string $base_Dir the target directory
	* @param string $filename the unsanitized imagefile name
	*
	* @return string $filename the sanitized and unique file name
	*/
	static function sanitize($base_Dir, $filename)
	{

		// Check for any trailing dots and remove them (trailing shouldn't be possible cause of the getExt check)
		$filename = rtrim($filename, '.');

		// Replace whitespace and invalid characters with a single dash.
		$regex = array('#(\.){2,}#', '#[\s]+#', '#[^A-Za-z0-9\.\_\-]#', '#^\.#');
		$filename = trim(preg_replace($regex, '-', $filename), '-');
		$filename = preg_replace('/-+/', '-', $filename);

		// Get name part and extension part from the file name
		$lastdotpos = strrpos( $filename, '.' );
		$name = substr( $filename, 0, $lastdotpos );
		$ext  = substr( $filename, $lastdotpos + 1 );

		// Make a unique filename by checking if it is already taken, if already taken keep incrementing counter till finding a new name
		if (file_exists( $base_Dir . $name . '.' . $ext ))
		{
			$unique_num = 1;
			while( $unique_num <= 20 && file_exists( $base_Dir . $name . '-' . $unique_num . '.' . $ext ) )
			{
				$unique_num++;
			}

			// Bound the scan even if a large media folder only has a few duplicates.
			if ($unique_num > 20)
			{
				$taken   = array();
				$prefix  = $name . '-';
				$pattern = '/^' . preg_quote($prefix, '/') . '([1-9][0-9]*)' . preg_quote('.' . $ext, '/') . '$/';
				if ($dh = @opendir($base_Dir))
				{
					for ($read = 0; $read < 4096 && ($entry = readdir($dh)) !== false; $read++)
					{
						if (strncmp($entry, $prefix, strlen($prefix)) === 0 && preg_match($pattern, $entry, $m)) $taken[(int) $m[1]] = true;
					}
					closedir($dh);
				}
				// Lowest free number as before; file_exists() confirms it
				while (isset($taken[$unique_num]) || file_exists( $base_Dir . $name . '-' . $unique_num . '.' . $ext ))
				{
					$unique_num++;
				}
			}

			// Create new filename out of the name and ext parts adding the unique number to it
			$filename = $name . '-' . $unique_num . '.' . $ext;
		}

		return $filename;
	}


	/**
	* Sanitize folders and return an unique string
	*
	* @since 1.5
	*
	* @param string $base_Dir the target directory
	* @param string $foler the unsanitized folder name
	*
	* @return string $foldername the sanitized and unique file name
	*/
	static function sanitizedir($base_Dir, $folder)
	{

		// Replace invalid characters with dash, if makeSafe has been called then this has already been done
		$regex = array('#(\.){2,}#', '#[^A-Za-z0-9\.\_\- ]#', '#^\.#');
		$folder = trim(preg_replace($regex, '-', $folder));
		$foldername = $folder;

		//make a unique folder name for the image and check it is not already taken
		if (is_dir( $base_Dir . $folder ))
		{
			$unique_num = 1;
			while( is_dir( $base_Dir . $folder . '-' . $unique_num ))
			{
				$unique_num++;
			}

			// Create new folder name appending the unique number to it
			$foldername = $folder . '-' . $unique_num;
		}

		return $foldername;
	}
}

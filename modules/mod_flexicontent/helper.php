<?php
/**
 * @package         FLEXIcontent
 * @version         3.3
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2017, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */


// no direct access
defined('_JEXEC') or die('Restricted access');

use Joomla\String\StringHelper;
use Joomla\Database\DatabaseInterface;

class modFlexicontentHelper
{
	/** Request the shared libraries for this layout without changing any other module's assets. */
	public static function loadLayoutScripts($layout_file, $params, $flexiparams)
	{
		if (defined('FLEXI_NO_SITE_ASSETS')) return;

		// In manual mode skip the whole group, including the indirect request via flexi_tmpl_common.
		$mode = (string) $params->get('add_flexi_js', '');
		$manual = (int) $flexiparams->get('loadfw_flexi_lib', 1) === 2;
		if ($mode === '0' || ($manual && \Joomla\CMS\Factory::getApplication()->isClient('site')))
		{
			return;
		}

		// Existing overrides may rely on these libraries. Built-in layouts request what they use.
		$override = strpos(\Joomla\Filesystem\Path::clean($layout_file), \Joomla\Filesystem\Path::clean(JPATH_THEMES)) === 0;
		if ($mode === '1' || $override)
		{
			flexicontent_html::loadFramework('jQuery');
			flexicontent_html::loadFramework('flexi_tmpl_common');
			flexicontent_html::loadFramework('flexi-lib');
		}
	}

	/**
	 * Breakpoints responsives pour générer img srcset.
	 * Chaque entrée : [ largeur max du viewport en px, largeur image générée en px ]
	 * Le dernier niveau (desktop) utilise la taille réelle du module ($w).
	 */
	const SRCSET_BREAKPOINTS = [
		['viewport' => 480, 'img_w' => 480],
		['viewport' => 768, 'img_w' => 768],
		// desktop : $w (taille configurée dans le module)
	];

	/**
	 * Construit une balise <picture> responsive avec srcset.
	 *
	 * Le srcset JPEG responsive est TOUJOURS présent.
	 * Si $use_webp = true  : <source webp srcset> + <source jpeg srcset> + <img fallback jpeg>
	 * Si $use_webp = false : <source jpeg srcset> + <img fallback jpeg>
	 *
	 * @param  string  $thumb_url      URL d'un thumb déjà généré (fallback sans srcset)
	 * @param  string  $src            Chemin source de l'image originale
	 * @param  string  $conf_noformat  Paramètres phpThumb de base (sans &w=, &h=, &f=)
	 * @param  string  $base_url       Préfixe base URL pour les chemins relatifs
	 * @param  string  $alt            Texte alternatif
	 * @param  int     $w              Largeur desktop (taille du module)
	 * @param  int     $h              Hauteur desktop (taille du module)
	 * @param  bool    $use_webp       Si true, ajoute <source type="image/webp"> en priorité
	 *                                 Doit être true UNIQUEMENT si le champ a generate_webp=1
	 * @return string  HTML <picture> complet
	 */
	/**
	 * Construit un <picture> srcset à partir des thumbs pré-générés par FLEXIcontent (small/medium/large/original).
	 * Utilise les fichiers qui existent réellement sur le disque comme breakpoints, sans passer par phpThumb.
	 *
	 * @param  object  $img_field     Objet champ FC contenant thumbs_src
	 * @param  string  $size          Taille demandée : 'small', 'medium', 'large', 'original'
	 * @param  string  $alt           Attribut alt de l'image
	 * @param  int     $display_w     Largeur d'affichage (attribut width sur <img>)
	 * @param  int     $display_h     Hauteur d'affichage (attribut height sur <img>)
	 * @param  bool    $use_webp      Si true, ajoute <source type="image/webp"> quand le .webp existe
	 * @return string                 HTML <picture>...</picture> ou '' si aucun fichier trouvé
	 */
	public static function makePictureFromThumbs($img_field, $size, $alt, $display_w, $display_h, $use_webp = false)
	{
		// Breakpoints associés à chaque taille FC
		// small=480, medium=768, large=desktop — on inclut les tailles inférieures si elles existent
		$size_viewports = [
			'small'    => 480,
			'medium'   => 768,
			'large'    => 0,    // 0 = taille de base / desktop
			'original' => 0,
		];

		// URL du thumb demandé (point d'entrée)
		$main_url = $img_field->thumbs_src[$size][0] ?? '';
		if (!$main_url) {
			return '';
		}

		$main_fs = self::thumbUrlToFilesystemPath($main_url);
		if (!file_exists($main_fs)) {
			return '';
		}

		$_src_is_webp = (strtolower(pathinfo($main_url, PATHINFO_EXTENSION)) === 'webp');

		// Helper : encode correctement une URL pour srcset (les espaces %20 doivent rester encodés)
		$_srcset_url = static function($url) {
			// Décoder complètement puis ré-encoder uniquement les espaces et caractères invalides dans srcset
			$decoded = rawurldecode($url);
			// rawurlencode encode tout, on veut juste encoder les espaces et caractères problématiques
			// On encode chaque composant du path séparément pour préserver les slashes
			$parts = parse_url($decoded);
			$path  = implode('/', array_map('rawurlencode', explode('/', $parts['path'] ?? '')));
			$encoded = ($parts['scheme'] ?? '') . (!empty($parts['scheme']) ? '://' : '')
				. ($parts['host'] ?? '') 
				. $path 
				. (isset($parts['query']) ? '?' . $parts['query'] : '');
			return $encoded ?: $url;
		};

		// Construire les srcsets en exploitant small/medium/large si disponibles et existants
		// On ne construit le srcset que pour les tailles <= à la taille demandée
		$size_order  = ['small', 'medium', 'large'];

		$srcset_img  = [];
		$srcset_webp = [];
		$fallback_url = $main_url;
		$main_dimensions = null;

		// Pour original : on affiche juste l'image originale, pas de srcset multi-tailles
		if ($size === 'original') {
			$main_dimensions = @getimagesize($main_fs);
			$srcset_img[] = $_srcset_url($main_url);
			if ($use_webp && !$_src_is_webp) {
				$webp_fs  = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $main_fs);
				$webp_url = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $main_url);
				if (($webp_dimensions = @getimagesize($webp_fs)) !== false) {
					if ($webp_dimensions && $webp_dimensions[0]) {
						$srcset_webp[(int) $webp_dimensions[0]] = $_srcset_url($webp_url) . ' ' . (int) $webp_dimensions[0] . 'w';
					}
				}
			}
		} else {
			// Trouver les tailles inférieures ou égales à la taille demandée
			$target_idx = array_search($size, $size_order);
			foreach ($size_order as $idx => $s) {
				if ($idx > $target_idx) {
					continue; // taille supérieure à ce qu'on a → on skip
				}
				$s_url = $img_field->thumbs_src[$s][0] ?? '';
				if (!$s_url) {
					continue;
				}
				$s_fs = self::thumbUrlToFilesystemPath($s_url);
				if (!file_exists($s_fs)) {
					continue;
				}
				$dimensions = @getimagesize($s_fs);
				if (!$dimensions || !$dimensions[0]) continue;
				$w = (int) $dimensions[0];

				if ($idx < $target_idx) {
					// Taille inférieure : breakpoint responsive
					$srcset_img[$w] = $_srcset_url($s_url) . ' ' . $w . 'w';
					if ($use_webp && !$_src_is_webp) {
						$webp_fs  = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $s_fs);
						$webp_url = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $s_url);
						if (($webp_dimensions = @getimagesize($webp_fs)) !== false) {
							if ($webp_dimensions && $webp_dimensions[0]) {
								$srcset_webp[(int) $webp_dimensions[0]] = $_srcset_url($webp_url) . ' ' . (int) $webp_dimensions[0] . 'w';
							}
						}
					}
				} else {
					// Taille demandée : desktop / taille de base
					$main_dimensions = $dimensions;
					$srcset_img[$w] = $_srcset_url($main_url) . ' ' . $w . 'w';
					$fallback_url  = $main_url;
					if ($use_webp && !$_src_is_webp) {
						$webp_fs  = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $main_fs);
						$webp_url = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $main_url);
						if (($webp_dimensions = @getimagesize($webp_fs)) !== false) {
							if ($webp_dimensions && $webp_dimensions[0]) {
								$srcset_webp[(int) $webp_dimensions[0]] = $_srcset_url($webp_url) . ' ' . (int) $webp_dimensions[0] . 'w';
							}
						}
					}
				}
			}
		}

		if (empty($srcset_img)) {
			return '';
		}

		// Hidden resize settings can reserve a square box until the thumbnail loads.
		// Keep a configured display size if it preserves the image ratio to the nearest pixel.
		$display_w = (int) $display_w;
		$display_h = (int) $display_h;
		if (!empty($main_dimensions[0]) && !empty($main_dimensions[1])) {
			$scaled_height = (int) round($display_w * $main_dimensions[1] / $main_dimensions[0]);
			if ($display_w <= 0 || $display_h <= 0 || $display_h !== $scaled_height) {
				[$display_w, $display_h] = $main_dimensions;
			}
		}

		// These lazy images fill their CSS container, which may override the width attribute.
		$sizes_str = 'auto, 100vw';
		$_style = 'width:100%;height:auto;display:block!important;border:0!important;';

		$img_tag = '<img'
			. ' src="' . htmlspecialchars($fallback_url) . '"'
			. ' alt="' . $alt . '"'
			. (count($srcset_img) > 1 ? ' srcset="' . implode(', ', $srcset_img) . '"' : '')
			. (count($srcset_img) > 1 ? ' sizes="' . $sizes_str . '"' : '')
			. ($display_w ? ' width="' . $display_w . '"' : '')
			. ($display_h ? ' height="' . $display_h . '"' : '')
			. ' style="' . $_style . '"'
			. ' loading="lazy" decoding="async" />';

		$html = '<picture>';
		if (!empty($srcset_webp)) {
			$html .= '<source type="image/webp"'
				. ' srcset="' . implode(', ', $srcset_webp) . '"'
				. (count($srcset_webp) > 1 ? ' sizes="' . $sizes_str . '"' : '')
				. '>';
		}
		$html .= $img_tag . '</picture>';

		return $html;
	}


	private static function integerList ($values)
	{
		$values = is_array($values) ? $values : explode(',', (string) $values);
		$values = array_filter($values, static function ($value) {
			return is_scalar($value) && preg_match('/^-?\d+$/D', trim((string) $value));
		});
		return array_values(array_unique(array_map('intval', $values)));
	}

	/**
	 * Remove the given categories, and all their subcategories, from a list of category ids
	 *
	 * @param   array  $catids    The category ids to filter
	 * @param   array  $excluded  The category ids to leave out
	 *
	 * @return  array  The remaining category ids
	 */
	private static function withoutCategories ($catids, $excluded)
	{
		global $globalcats;

		$remove = $excluded;

		foreach ($excluded as $cid)
		{
			if (isset($globalcats[$cid]->descendantsarray))
			{
				$remove = array_merge($remove, $globalcats[$cid]->descendantsarray);
			}
		}

		return $remove ? array_values(array_diff($catids, $remove)) : $catids;
	}

	/**
	 * Convertit une URL de thumb FLEXIcontent en chemin filesystem absolu.
	 * Gère les installations en sous-répertoire et les URLs avec ou sans domaine.
	 *
	 * @param  string  $thumb_url  URL absolue ou relative du thumb (ex: https://site.com/subdir/images/...)
	 * @return string              Chemin filesystem absolu (ex: /var/www/html/subdir/images/...)
	 */
	public static function thumbUrlToFilesystemPath($thumb_url)
	{
		if (!$thumb_url) {
			return '';
		}

		// A remote URL cannot be verified using a same-named file on this server.
		$host = parse_url($thumb_url, PHP_URL_HOST);
		if ($host && strcasecmp($host, (string) parse_url(\Joomla\CMS\Uri\Uri::root(), PHP_URL_HOST)) !== 0)
		{
			return '';
		}

		// Cas 1 : URL absolue avec schéma (http:// ou https://)
		// On retire le domaine+schéma pour obtenir le path depuis la racine web
		if (preg_match('#^https?://#i', $thumb_url)) {
			// Uri::root() = https://site.com/subdir/ → on strip jusqu'à la fin du domaine
			$root_url  = \Joomla\CMS\Uri\Uri::root();          // https://site.com/subdir/
			$base_path = \Joomla\CMS\Uri\Uri::root(true);      // /subdir  (sans slash final)

			if (strpos($thumb_url, $root_url) === 0) {
				// URL commence par la racine complète → strip direct
				$rel = substr($thumb_url, strlen($root_url));
			} else {
				// URL du même domaine mais construit différemment → strip schéma+hôte
				$parsed = parse_url($thumb_url);
				$rel    = isset($parsed['path']) ? ltrim($parsed['path'], '/') : '';
				// Si le site est dans un sous-répertoire, le path contient déjà le subdir
				// JPATH_SITE pointe vers la racine web du sous-répertoire → on doit retirer le subdir du rel
				if ($base_path && strpos('/' . $rel, $base_path . '/') === 0) {
					$rel = substr('/' . $rel, strlen($base_path) + 1);
				}
			}
		} else {
			// Cas 2 : chemin relatif ou absolu web (commence par /)
			$base_path = \Joomla\CMS\Uri\Uri::root(true); // /subdir
			$rel       = ltrim($thumb_url, '/');
			if ($base_path && strpos('/' . $rel, $base_path . '/') === 0) {
				$rel = substr('/' . $rel, strlen($base_path) + 1);
			}
		}

		return JPATH_SITE . '/' . ltrim($rel, '/');
	}

	public static function makeWebpPicture($thumb_url, $src, $conf_noformat, $base_url, $alt, $w = 0, $h = 0, $use_webp = false)
	{
		// Fallback : pas de $src disponible, on retourne un <img> simple
		if ($thumb_url && !$src) {
			$_style = 'width: 100%; height: auto; display: block !important; border: 0 !important;'
				. ($w ? ' max-width:' . (int)$w . 'px;' : '')
				. ($h ? ' max-height:' . (int)$h . 'px;' : '');
			$_size  = ($w ? ' width="' . (int)$w . '"' : '') . ($h ? ' height="' . (int)$h . '"' : '');
			return '<img src="' . $thumb_url . '" alt="' . $alt . '" style="' . $_style . '"' . $_size . ' loading="lazy" decoding="async" />';
		}

		if (!is_string($src) || $src === '' || !flexicontent_images::phpThumbPublicImage($src, true)) return '';

		// Extra phpThumb options (e.g. '&amp;aoe=1&amp;q=95&amp;zc=1'), sizes and format are set per srcset level
		parse_str(ltrim(str_replace('&amp;', '&', (string) $conf_noformat), '&'), $conf_extra);
		unset($conf_extra['w'], $conf_extra['h'], $conf_extra['f'], $conf_extra['src'], $conf_extra['hash']);

		// Signed phpThumb URL (HTML escaped, valid inside src and srcset attributes), $src is encoded by the helper
		$phpthumb_url = function ($lw, $lh, $f) use ($base_url, $src, $conf_extra) {
			return flexicontent_images::phpThumbURL(array_merge(
				array('src' => $base_url . $src, 'w' => $lw, 'h' => $lh ?: ''),
				$conf_extra,
				array('f' => $f)
			));
		};

		$ratio = ($w > 0 && $h > 0) ? ($h / $w) : 0;

		$levels = self::SRCSET_BREAKPOINTS;
		$levels[] = ['viewport' => 0, 'img_w' => $w ?: 800];

		$srcset_webp = $srcset_img = $sizes_parts = [];
		$fallback_url = '';

		foreach ($levels as $level) {
			$lw = (int) $level['img_w'];
			$lh = $ratio > 0 ? (int) round($lw * $ratio) : 0;
			$url_img = $phpthumb_url($lw, $lh, '');

			if ($use_webp) {
				$srcset_webp[] = $phpthumb_url($lw, $lh, 'webp') . ' ' . $lw . 'w';
			}
			$srcset_img[] = $url_img . ' ' . $lw . 'w';

			if ($level['viewport'] > 0) {
				$sizes_parts[] = '(max-width:' . $level['viewport'] . 'px) ' . $lw . 'px';
			} else {
				$sizes_parts[] = $lw . 'px';
				$fallback_url  = $url_img;
			}
		}

		$desktop_w = (int) end($levels)['img_w'];
		$desktop_h = $ratio > 0 ? (int) round($desktop_w * $ratio) : 0;
		$_style = 'width: 100%; height: auto; display: block !important; border: 0 !important;'
			. ($desktop_w ? ' max-width:' . $desktop_w . 'px;' : '')
			. ($desktop_h ? ' max-height:' . $desktop_h . 'px;' : '');
		$_size = ($desktop_w ? ' width="' . $desktop_w . '"' : '')
			. ($desktop_h ? ' height="' . $desktop_h . '"' : '');
		$sizes_str = implode(', ', $sizes_parts);

$html = '<picture>';
if ($use_webp) {
    $html .= '<source type="image/webp" sizes="' . $sizes_str . '" srcset="' . implode(', ', $srcset_webp) . '">';
}
// Fallback absolu pour navigateurs sans support <picture> ou sans WebP
$html .= '<img src="' . $fallback_url . '" alt="' . $alt . '" style="' . $_style . '"' . $_size . ' loading="lazy" decoding="async" />';
$html .= '</picture>';

return $html;
	}

	public static function getList($params, &$totals = null)
	{
		global $modfc_jprof, $mod_fc_run_times;

		$forced_itemid = $params->get('forced_itemid');
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$app  = \Joomla\CMS\Factory::getApplication();

		$jinput  = $app->input;
		$option  = $jinput->get('option', '', 'cmd');
		$view    = $jinput->get('view', '', 'cmd');

		// Get IDs of user's access view levels
		$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);

		// get module ordering parameters
		$ordering		= $params->get('ordering', array());
		$count			= (int) $params->get('count', 5);
		$featured		= (int) $params->get('count_feat', 1);

		// Default ordering is 'added' if none ordering is set. Also make sure $ordering is an array (of ordering groups)
		if ( empty($ordering) )    $ordering = array('added');
		if (!is_array($ordering))  $ordering = explode(',', $ordering);

		// get other module parameters
		$method_curlang		= (int) $params->get('method_curlang', 0);

		// standard
		$display_title 		= $params->get('display_title');
		$link_title 			= $params->get('link_title');
		$cuttitle 				= $params->get('cuttitle');
		$display_date			= $params->get('display_date');
		$display_text 		= $params->get('display_text');
		$display_hits			= $params->get('display_hits');
		$display_voting		= $params->get('display_voting');
		$display_comments	= $params->get('display_comments');
		$mod_readmore	 		= $params->get('mod_readmore');
		$mod_cut_text 		= $params->get('mod_cut_text');
		$mod_do_stripcat	= $params->get('mod_do_stripcat', 1);
		$mod_use_image 		= $params->get('mod_use_image');
		$mod_image 				= $params->get('mod_image');
		$mod_image_ff     = $params->get('mod_image_fallback_field');
		$mod_link_image		= $params->get('mod_link_image');
		$mod_default_img_path = $params->get('mod_default_img_path', 'components/com_flexicontent/assets/images/image.png');
		$mod_default_img_show = $params->get('mod_default_img_show', 1) && is_string($mod_default_img_path)
			&& flexicontent_images::phpThumbPublicImage($mod_default_img_path, true);
		$mod_width 				= (int) $params->get('mod_width', 80);
		$mod_height 			= (int) $params->get('mod_height', 80);
		$mod_method 			= (int) $params->get('mod_method', 1);
		// featured
		$display_title_feat 	= $params->get('display_title_feat');
		$link_title_feat 			= $params->get('link_title_feat');
		$cuttitle_feat 				= $params->get('cuttitle_feat');
		$display_date_feat		= $params->get('display_date_feat');
		$display_text_feat 		= $params->get('display_text');
		$display_hits_feat 		= $params->get('display_hits_feat');
		$display_voting_feat	= $params->get('display_voting_feat');
		$display_comments_feat= $params->get('display_comments_feat');
		$mod_readmore_feat		= $params->get('mod_readmore_feat');
		$mod_cut_text_feat 		= (int) $params->get('mod_cut_text_feat');
		$mod_do_stripcat_feat	= $params->get('mod_do_stripcat_feat', 1);
		$mod_use_image_feat 	= $params->get('mod_use_image_feat');
		$mod_link_image_feat 	= $params->get('mod_link_image_feat');
		$mod_width_feat 		= (int) $params->get('mod_width_feat', 140);
		$mod_height_feat 		= (int) $params->get('mod_height_feat', 140);
		$mod_method_feat 		= (int) $params->get('mod_method_feat', 1);

		// Common for image of standard/feature image
		$mod_image_custom_display	= $params->get('mod_image_custom_display');
		$mod_image_custom_url	= $params->get('mod_image_custom_url');
		$mod_image_fallback_img = $params->get('mod_image_fallback_img');

		// ---
		// Lire generate_webp depuis les attribs du champ image FLEXIcontent ($mod_image).
		// Ce paramètre contrôle si les WebP ont été générés par le champ.
		// Pour les sources non-FC (custom URL, custom display, extractimagesrc),
		// on ne peut pas garantir la présence du WebP → $mod_use_webp = false par sécurité.
		// ---
		$mod_use_webp = false;

		// Retrieve default image for the image field and also create field parameters so that they can be used
		if ($mod_image)
		{
			$query = 'SELECT attribs, name FROM #__flexicontent_fields WHERE id = '.(int) $mod_image;
			$db->setQuery($query);
			$mod_image_dbdata = $db->loadObject();
			$mod_image_name   = $mod_image_dbdata->name;
			$img_fieldparams  = new \Joomla\Registry\Registry($mod_image_dbdata->attribs);

			// generate_webp est le paramètre du champ image qui contrôle la génération WebP
			$mod_use_webp = (bool) $img_fieldparams->get('generate_webp', 0);
		}

		if ($mod_default_img_show) {
			$src = $mod_default_img_path;

			// Default image standard (taille normale)
			$thumb_default = flexicontent_images::phpThumbURL(array(
				'src' => $src,
				'w'   => $mod_width,
				'h'   => $mod_height,
				'aoe' => 1,
				'q'   => 95,
				'ar'  => 'x',
				'zc'  => $mod_method ?: '',
				'f'   => flexicontent_images::phpThumbFormat($src),
			));

			// Default image featured (taille featured)
			$thumb_default_feat = flexicontent_images::phpThumbURL(array(
				'src' => $src,
				'w'   => $mod_width_feat,
				'h'   => $mod_height_feat,
				'aoe' => 1,
				'q'   => 95,
				'ar'  => 'x',
				'zc'  => $mod_method_feat ?: '',
				'f'   => flexicontent_images::phpThumbFormat($src),
			));
		}

		// Retrieve custom displayed field data (including their parameters and access):  hits/voting/etc
		if ($display_hits || $display_hits_feat || $display_voting || $display_voting_feat)
		{
			$query = 'SELECT * FROM #__flexicontent_fields';

			$disp_field_where = array();
			if ($display_hits || $display_hits_feat)      $disp_field_where[] = 'field_type="hits"';
			if ($display_voting || $display_voting_feat)  $disp_field_where[] = 'field_type="voting"';
			$query .= ' WHERE iscore = 1 AND (' . implode(' OR ', $disp_field_where) . ')';
			$db->setQuery($query);
			$disp_fields_data = $db->loadObjectList('field_type');

			if ($display_hits || $display_hits_feat) {
				$hitsfield = $disp_fields_data['hits'] ?? null;
				if ($hitsfield) $hitsfield->parameters = new \Joomla\Registry\Registry($hitsfield->attribs);
				$has_access_hits = !empty($hitsfield->published) && in_array($hitsfield->access, $aid_arr);
			}
			if ($display_voting || $display_voting_feat) {
				$votingfield = $disp_fields_data['voting'] ?? null;
				if ($votingfield) $votingfield->parameters = new \Joomla\Registry\Registry($votingfield->attribs);
				$has_access_voting = !empty($votingfield->published) && in_array($votingfield->access, $aid_arr);
			}
		}

		// Custom fields displayed for featured items
		$use_fields_feat 			= $params->get('use_fields_feat', 1);
		$display_label_feat 	= $params->get('display_label_feat');

		$fields_feat = $params->get('fields_feat', array());
		if ( !is_array($fields_feat) )
		{
			$fields_feat = array_map( 'trim', explode(',', $fields_feat) );
			$fields_feat = $fields_feat[0] == '' ? array() : $fields_feat;
		}

		// Custom fields displayed for standard items
		$use_fields    = $params->get('use_fields', 1);
		$display_label = $params->get('display_label');

		$fields = $params->get('fields', array());
		if ( !is_array($fields) )
		{
			$fields = array_map( 'trim', explode(',', $fields) );
			$fields = $fields[0] == '' ? array() : $fields;
		}

		// get fields that when empty cause an item to be skipped
		$skip_items = (int) $params->get('skip_items', 0);

		$skiponempty_fields = !$skip_items ? array() : $params->get('skiponempty_fields', array());
		if ( !is_array($skiponempty_fields) )
		{
			$skiponempty_fields = array_map( 'trim', explode(',', $skiponempty_fields) );
			$skiponempty_fields = $skiponempty_fields[0] == '' ? array() : $skiponempty_fields;
		}
		$params->set('skiponempty_fields', $skiponempty_fields);  // Set calculated array to be used by other code

		if ($params->get('maxskipcount', 50) > 100)
		{
  		$params->set('maxskipcount', 100);
		}

		$striptags_onempty_fields = $params->get('striptags_onempty_fields');
		$onempty_fields_combination = $params->get('onempty_fields_combination');

		//$mod_fc_run_times['query_items']= microtime(1);

		$cat_items_arr = array();
		if ( !is_array($ordering) )
		{
			$ordering = explode(',', $ordering);
		}
		foreach ($ordering as $ord)
		{
			$items_arr = modFlexicontentHelper::getItems($params, $ord, $totals, $has_access_voting ?? false);
			if ( empty($items_arr) ) continue;
			foreach ($items_arr as $catid => $items)
			{
				if ( !isset($cat_items_arr[$catid]) ) $cat_items_arr[$catid] = array();
				for ($i=0; $i<count($items); $i++)
				{
					$items[$i]->fetching = $ord;
					$cat_items_arr[$catid][] = $items[$i];
				}
			}
		}
		//$mod_fc_run_times['query_items'] = microtime(1) - $mod_fc_run_times['query_items'];

		// Impementation of Empty Field Filter.
		// The cost of the following code is minimal.
		// The big time cost goes into rendering the fields ...
		// We need to create the display of the fields before examining if they are empty.
		// The hardcoded limit of max items skipped is 100.
		if ( count($skiponempty_fields) )
		{
			$mod_fc_run_times['empty_fields_filter'] = microtime(1);

			// 0. Add ONLY skipfields to the list of fields to be rendered
			$fields_list = implode(',', $skiponempty_fields);
			//$skip_params = new \Joomla\Registry\Registry();
			//$skip_params->set('fields',$fields_list);

			$filtered_rows_arr = array();
			foreach ($cat_items_arr as $catid => $cat_items)
			{
				// 1. The filtered rows
				$filtered_rows = array();
				$order_count = array();

				// 2. Get field values (we pass null parameters to only retrieve field values and not render (YET) the 'skip-onempty' fields
				FlexicontentFields::getFields($cat_items, 'module', $skip_params = null);

				// 3. Skip Items with empty fields (if this filter is enabled)
				foreach ($cat_items as $i => $item)
				{
					//echo "$i . {$item->title}<br/>";

					// Check to initialize counter for this ordering
					if (!isset($order_count[$item->fetching]))  $order_count[$item->fetching] = 0;

					// Check if enough encountered for this ordering
					if ($order_count[$item->fetching] >= $count)  continue;

					// Initialize skip property ZERO for 'any' and ONE for 'all'
					$skip_curritem = $onempty_fields_combination == 'any' ? 0 : 1;

					// Now check for empty field display or empty field values, if so item must be skipped
					foreach ($skiponempty_fields as $skipfield_name)
					{
						if (!isset($item->fields[$skipfield_name]))
						{
							if ($onempty_fields_combination=='any')
							{
								$skip_curritem = 1;
								break;
							}
							else continue;
						}

						if ($skip_items==2)
						{
							// We will check field's display
							FlexicontentFields::getFieldDisplay($item, $skipfield_name, null, 'display', 'module');
							$skipfield_data = @ $item->fields[$skipfield_name]->display;
						}
						else
						{
							// We will check field's value
							$skipfield_iscore = $item->fields[$skipfield_name]->iscore;
							$skipfield_id = $item->fields[$skipfield_name]->id;
							$skipfield_data = $skipfield_iscore ? $item->{$skipfield_name} : @ $item->fieldvalues[$skipfield_id];
						}

						// Strip HTML Tags
						if ($striptags_onempty_fields)
						{
							$skipfield_data = strip_tags ($skipfield_data);
						}

						// Decide if field is empty
						$skipfield_isempty = is_array($skipfield_data) ? !count($skipfield_data) : !strlen(trim($skipfield_data));

						if ( $skipfield_isempty )
						{
							if ($onempty_fields_combination=='any')
							{
								$skip_curritem = 1;
								break;
							}
						}
						else
						{
							if ($onempty_fields_combination == 'all')
							{
								$skip_curritem = 0;
								break;
							}
						}
					}

					if ($skip_curritem)
					{
						//echo "Skip: $i . {$item->title}<br/>";
						if(!isset($order_skipcount[$item->fetching]) ) $order_skipcount[$item->fetching] = 0;
						$order_skipcount[$item->fetching]++;
						continue;
					}

					// 4. Increment counter for item's ordering and Add item to list of displayed items
					$order_count[$item->fetching]++;
					$filtered_rows[] =  $item;
				}
				$filtered_rows_arr[$catid] = $filtered_rows;
			}

			$mod_fc_run_times['empty_fields_filter'] = microtime(1) - $mod_fc_run_times['empty_fields_filter'];
		}

		else
		{
			$filtered_rows_arr = & $cat_items_arr;
		}

		$mod_fc_run_times['item_list_creation'] = microtime(1);

		// *** OPTIMIZATION: we only render the fields after skipping unwanted items
		if ( ($use_fields && count($fields)) || ($use_fields_feat && count($fields_feat)) )
		{
			$all_fields = array();
		  if ($use_fields && count($fields))           $all_fields = array_merge($all_fields, $fields);
		  if ($use_fields_feat && count($fields_feat)) $all_fields = array_merge($all_fields, $fields_feat);
		  $all_fields = array_unique($all_fields);
		  $fields_list = implode(',', $all_fields);
		  $params->set('fields',$fields_list);
		}

		// *** OPTIMIZATION: we should create some variables outside the loop ... TODO MORE
		if (($display_hits_feat || $display_hits) && $has_access_hits)
		{
			$hits_icon = FLEXI_J16GE ?
				\Joomla\CMS\HTML\HTMLHelper::image('components/com_flexicontent/assets/images/'.'user.png', \Joomla\CMS\Language\Text::_( 'FLEXI_HITS_L' )) :
				\Joomla\CMS\HTML\HTMLHelper::_('image.site', 'user.png', 'components/com_flexicontent/assets/images/', NULL, NULL, \Joomla\CMS\Language\Text::_( 'FLEXI_HITS_L' ));
		}

		if ($display_comments_feat || $display_comments)
		{
			$comments_icon = FLEXI_J16GE ?
				\Joomla\CMS\HTML\HTMLHelper::image('components/com_flexicontent/assets/images/'.'comments.png', \Joomla\CMS\Language\Text::_( 'FLEXI_COMMENTS_L' )) :
				\Joomla\CMS\HTML\HTMLHelper::_('image.site', 'comments.png', 'components/com_flexicontent/assets/images/', NULL, NULL, \Joomla\CMS\Language\Text::_( 'FLEXI_COMMENTS_L' ));
		}

		// Needed if forcing language
		if ($method_curlang === 1)
		{
			$site_languages = FLEXIUtilities::getLanguages();
		}

		$id = $jinput->get('id', 0, 'int');   // id of current item

		$is_content_ext   = $option == 'com_flexicontent' || $option == 'com_content';
		$isflexi_itemview = $is_content_ext && ($view == 'item' || $view == 'article') && $id;
		$active_item_id   = $id;

		// When no extra fields need rendering, load the values for the different
		// categories together. The skip filter has already loaded its own values.
		$preloaded = !$skiponempty_fields && !($use_fields && $fields) && !($use_fields_feat && $fields_feat)
			&& self::loadCategoryFields($filtered_rows_arr);

		$lists_arr = array();
		foreach ($filtered_rows_arr as $catid => $filtered_rows)
		{
			if (empty($filtered_rows))
			{
				$rows = array();
			}
			elseif (($use_fields && count($fields)) || ($use_fields_feat && count($fields_feat)))
			{
				// The 'skip on empty fields' filter above has already loaded the field values of these rows,
				// do not query them a second time ($reuse_loaded), only render the fields
				$rows = FlexicontentFields::getFields($filtered_rows, 'module', $params, false, true, count($skiponempty_fields) > 0);
			}
			else
			{
				$rows = & $filtered_rows;

				// Batch-load field values (no rendering) so that the per-row
				// getFieldDisplay() calls further below do not each trigger a
				// separate single-item getFields() (~11 queries per item).
				if (!$preloaded)
				{
					FlexicontentFields::getFields($rows, 'module', null, false, true, count($skiponempty_fields) > 0);
				}
			}

			$lists = array();

			foreach ($ordering as $ord)
			{
				$lists[$ord] = array();
			}

			$ord = "__start__";
			foreach ( $rows as $row )  // Single pass of rows
			{
				if (empty($row->fields['text']->has_access))
				{
					$row = clone $row;
					$row->introtext = $row->fulltext = $row->text = '';
				}
			  if ($ord != $row->fetching)  // Detect change of next ordering group
				{
					$ord = $row->fetching;
			    $i = 0;
			  }

				if ($i < $featured)
				{
					// image processing
					$thumb = '';
					$thumb_rendered = '';
					$_thumb_w = $mod_width_feat;
					$_thumb_h = $mod_height_feat;
					if ($mod_use_image_feat)
					{
						if ($mod_image_custom_display)
						{
							@list($fieldname, $varname) = preg_split('/##/',$mod_image_custom_display);
							$fieldname = trim($fieldname); $varname = trim($varname);
							$varname = $varname ? $varname : 'display';
							$thumb_rendered = FlexicontentFields::getFieldDisplay($row, $fieldname, null, $varname, 'module');
							$src = '';
							$_thumb_w = $_thumb_h = 0;
							if ($thumb_rendered && preg_match('/src=["\'](.*?)["\']/i', $thumb_rendered, $_m)) {
								$_rs = html_entity_decode($_m[1]);
								if (strpos($_rs, 'phpThumb.php') === false && flexicontent_images::phpThumbPublicImage($_rs, true)) {
									$_b2  = (!preg_match("#^http|^https|^ftp|^/#i", $_rs)) ? \Joomla\CMS\Uri\Uri::base(true).'/' : '';
									$_alt2 = htmlspecialchars($row->title ?? '', ENT_COMPAT, 'UTF-8');
									// custom display : source inconnue, WebP non garanti → false
									$thumb_rendered = modFlexicontentHelper::makeWebpPicture('', $_rs, '&amp;aoe=1&amp;q=95', $_b2, $_alt2, $mod_width_feat, $mod_height_feat, false);
								}
							}
						}
						elseif ($mod_image_custom_url)
						{
							@list($fieldname, $varname) = preg_split('/##/',$mod_image_custom_url);
							$fieldname = trim($fieldname); $varname = trim($varname);
							$varname = $varname ? $varname : 'display';
							$src =  FlexicontentFields::getFieldDisplay($row, $fieldname, null, $varname, 'module');
						}
						elseif ($mod_image)
						{
							$image_url = FlexicontentFields::getFieldDisplay($row, $mod_image_name, null, 'display_large_src', 'module');  // just makes sure thumbs are created by requesting a '*_src' display

							$src = '';
							$thumb = '';

							if ($image_url)
							{
								$img_field = $row->fields[$mod_image_name];

								if ($mod_use_image_feat==1)
								{
									$src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field->thumbs_src['large'][0] ?? ''));
								}
								else
								{
									// small/medium/large/original : srcset depuis les thumbs FC, sans phpThumb
									$_alt  = htmlspecialchars($row->title ?? '', ENT_COMPAT, 'UTF-8');
									$thumb = modFlexicontentHelper::makePictureFromThumbs($img_field, $mod_use_image_feat, $_alt, $mod_width_feat, $mod_height_feat, $mod_use_webp);
								}
							}

							if ((!$src && $mod_image_fallback_img==1) || ($src && $mod_image_fallback_img==2 && $img_field->using_default_value))
							{
								// extractimagesrc : WebP non garanti → false
								$src = flexicontent_html::extractimagesrc($row);
							}
							elseif(!$src && $mod_image_ff && $mod_image_fallback_img==3)
							{
								$image_url2 = FlexicontentFields::getFieldDisplay($row, $mod_image_ff, null, 'display_large_src', 'module');

								if ($image_url2)
								{
									$img_field2 = $row->fields[$mod_image_ff];

									if ($mod_use_image_feat==1)
									{
										$src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field2->thumbs_src['large'][0] ?? '') );
									}
									else
									{
										// small/medium/large/original : srcset depuis les thumbs FC, sans phpThumb
										// champ fallback : webp désactivé (generate_webp inconnu)
										$_alt  = htmlspecialchars($row->title ?? '', ENT_COMPAT, 'UTF-8');
										$thumb = modFlexicontentHelper::makePictureFromThumbs($img_field2, $mod_use_image_feat, $_alt, $mod_width_feat, $mod_height_feat, false);
									}
								}
							}
						}
						else
						{
							// extractimagesrc : source inconnue, WebP non garanti → false
							$src = flexicontent_html::extractimagesrc($row);
						}

						if ($src && (!is_string($src) || !flexicontent_images::phpThumbPublicImage($src, true))) $src = '';
						if (!$thumb && !$src && $mod_default_img_show) {
							$thumb = $thumb_default_feat;
						}

						if ($src) {
							$_b   = (!preg_match("#^http|^https|^ftp|^/#i", $src)) ? \Joomla\CMS\Uri\Uri::base(true).'/' : '';
							$_cf  = '&amp;aoe=1&amp;q=95' . ($mod_method_feat ? '&amp;zc=' . $mod_method_feat : '');
							$_alt = htmlspecialchars(isset($row->title) ? $row->title : '', ENT_COMPAT, 'UTF-8');
							// $src provient soit du champ FC ($mod_use_webp), soit d'extractimagesrc (false)
							$thumb = modFlexicontentHelper::makeWebpPicture('', $src, $_cf, $_b, $_alt, $mod_width_feat, $mod_height_feat, $mod_use_webp);
						}
					}
					$lists[$ord]['featured'][$i] = new stdClass();
					$lists[$ord]['featured'][$i]->_row = $row;
					$lists[$ord]['featured'][$i]->id = $row->id;
					$lists[$ord]['featured'][$i]->type_id = $row->type_id;
					$lists[$ord]['featured'][$i]->is_active_item = ($isflexi_itemview && $row->id==$active_item_id);

					//date
					if ($display_date_feat == 1) {
						$dateformat = \Joomla\CMS\Language\Text::_($params->get('date_format_feat', 'DATE_FORMAT_LC3'));
						if($dateformat == \Joomla\CMS\Language\Text::_('custom'))
							$dateformat = $params->get('custom_date_format_feat', \Joomla\CMS\Language\Text::_('DATE_FORMAT_LC3'));

						$date_fields_feat = $params->get('date_fields_feat', array('created'));
						$date_fields_feat = !is_array($date_fields_feat) ? array($date_fields_feat) : $date_fields_feat;

	 			  	$lists[$ord]['featured'][$i]->date_created = "";
						if (in_array('created',$date_fields_feat)) { // Created
							$lists[$ord]['featured'][$i]->date_created .= $params->get('date_label_feat',1) ? '<span class="date_label_feat">'.\Joomla\CMS\Language\Text::_('FLEXI_DATE_CREATED').'</span> ' : '';
							$lists[$ord]['featured'][$i]->date_created .= '<span class="date_value_feat">' . \Joomla\CMS\HTML\HTMLHelper::_('date', $row->created, $dateformat) . '</span>';
						}
	 			  	$lists[$ord]['featured'][$i]->date_modified = "";
						if (in_array('modified',$date_fields_feat)) { // Modified
							$lists[$ord]['featured'][$i]->date_modified .= $params->get('date_label_feat',1) ? '<span class="date_label_feat">'.\Joomla\CMS\Language\Text::_('FLEXI_DATE_MODIFIED').'</span> ' : '';
							$modified_date = ($row->modified != $db->getNullDate()) ? \Joomla\CMS\HTML\HTMLHelper::_('date', $row->modified, $dateformat) : \Joomla\CMS\Language\Text::_( 'FLEXI_DATE_NEVER' );
							$lists[$ord]['featured'][$i]->date_modified .= '<span class="date_value_feat">' . $modified_date . '</span>';
						}
					}
					if (!$thumb_rendered && $thumb && strpos($thumb, '<') !== false) {
						$thumb_rendered = $thumb;
						$thumb = '';
					}
					$lists[$ord]['featured'][$i]->image_rendered = $thumb_rendered;
					$lists[$ord]['featured'][$i]->image = $thumb;
					$lists[$ord]['featured'][$i]->image_w	= $_thumb_w;
					$lists[$ord]['featured'][$i]->image_h	= $_thumb_h;
					$lists[$ord]['featured'][$i]->hits	= $row->hits;
					$lists[$ord]['featured'][$i]->hits_rendered = '';

					if ($display_hits_feat && $has_access_hits)
					{
						FlexicontentFields::loadFieldConfig($hitsfield, $row);
						$lists[$ord]['featured'][$i]->hits_rendered .= $params->get('hits_label_feat') ? '<span class="hits_label_feat">'.\Joomla\CMS\Language\Text::_($hitsfield->label).'</span> ' : '';
						$lists[$ord]['featured'][$i]->hits_rendered .= $hits_icon;
						$lists[$ord]['featured'][$i]->hits_rendered .= ' ('.$row->hits.(!$params->get('hits_label_feat') ? ' '. \Joomla\CMS\Language\Text::_('FLEXI_HITS_L') : '').')';
					}

					$lists[$ord]['featured'][$i]->voting = '';

					if ($display_voting_feat && $has_access_voting)
					{
						FlexicontentFields::loadFieldConfig($votingfield, $row);
						$votingfield->item_id    = $row->id;
						$votingfield->item_title = $row->title;
						$lists[$ord]['featured'][$i]->voting .= $params->get('voting_label_feat') ? '<span class="voting_label_feat">'.\Joomla\CMS\Language\Text::_($votingfield->label).'</span> ' : '';
						$lists[$ord]['featured'][$i]->voting .= '<div class="voting_value_feat">' . flexicontent_html::ItemVoteDisplay($votingfield, $row->id, $row->rating_sum, $row->rating_count, 'main', '', $params->get('vote_stars_feat',1), $params->get('allow_vote_feat',0), $params->get('vote_counter_feat',1), !$params->get('voting_label_feat'), 0, array(), 'item', 'module' ) .'</div>';
					}

					if ($display_comments_feat)
					{
						$lists[$ord]['featured'][$i]->comments = $row->comments_total;
						$lists[$ord]['featured'][$i]->comments_rendered = $params->get('comments_label_feat') ? '<span class="comments_label_feat">'.\Joomla\CMS\Language\Text::_('FLEXI_COMMENTS').'</span> ' : '';
						$lists[$ord]['featured'][$i]->comments_rendered .= $comments_icon;
						$lists[$ord]['featured'][$i]->comments_rendered .= ' ('.$row->comments_total.(!$params->get('comments_label_feat') ? ' '. \Joomla\CMS\Language\Text::_('FLEXI_COMMENTS_L') : '').')';
					}

					$lists[$ord]['featured'][$i]->catid = $row->catid;
					$lists[$ord]['featured'][$i]->itemcats = explode("," , $row->itemcats);

					$sef_lang = $method_curlang === 1 && $row->language != '*' && isset($site_languages->{$row->language}) ? $site_languages->{$row->language}->sef : '';
					$non_sef_link =
						FlexicontentHelperRoute::getItemRoute($row->slug, $row->categoryslug, $forced_itemid, $row)
						. ($sef_lang ? '&lang=' . $sef_lang : '');

					$lists[$ord]['featured'][$i]->link	= \Joomla\CMS\Router\Route::_($non_sef_link);
					$lists[$ord]['featured'][$i]->title	= StringHelper::strlen($row->title) > $cuttitle_feat  ?  StringHelper::substr($row->title, 0, $cuttitle_feat) . '...'  :  $row->title;
					$lists[$ord]['featured'][$i]->alias	= $row->alias;
					$lists[$ord]['featured'][$i]->fulltitle = $row->title;
					$lists[$ord]['featured'][$i]->text = ($mod_do_stripcat_feat)? flexicontent_html::striptagsandcut($row->introtext, $mod_cut_text_feat) : $row->introtext;
					$lists[$ord]['featured'][$i]->typename 	= $row->typename;
					$lists[$ord]['featured'][$i]->access 	= $row->access;
					$lists[$ord]['featured'][$i]->featured 	= 1;

					if ($use_fields_feat && @$row->fields && $fields_feat) {
						$lists[$ord]['featured'][$i]->fields = array();
						foreach ($fields_feat as $field) {
							if ( !isset($row->fields[$field]) ) continue;
							// Expose field to the module template  ... the template should NOT modify this ...
							if ( !isset($row->fields[$field]->display) )
							{
								$row->fields[$field]->display = '';
							}
							$lists[$ord]['featured'][$i]->fields[$field] = $row->fields[$field];
						}
					}

					$i++;
				} else {
					// image processing
					$thumb = '';
					$thumb_rendered = '';
					$_thumb_w = $mod_width;
					$_thumb_h = $mod_height;
					if ($mod_use_image)
					{
						if ($mod_image_custom_display)
						{
							@list($fieldname, $varname) = preg_split('/##/',$mod_image_custom_display);
							$fieldname = trim($fieldname); $varname = trim($varname);
							$varname = $varname ? $varname : 'display';
							$thumb_rendered = FlexicontentFields::getFieldDisplay($row, $fieldname, null, $varname, 'module');
							$src = '';  // Clear src no rendering needed
							$_thumb_w = $_thumb_h = 0;
							if ($thumb_rendered && preg_match('/src=["\'](.*?)["\']/i', $thumb_rendered, $_m)) {
								$_rs = html_entity_decode($_m[1]);
								if (strpos($_rs, 'phpThumb.php') === false && flexicontent_images::phpThumbPublicImage($_rs, true)) {
									$_b2  = (!preg_match("#^http|^https|^ftp|^/#i", $_rs)) ? \Joomla\CMS\Uri\Uri::base(true).'/' : '';
									$_alt2 = htmlspecialchars($row->title ?? '', ENT_COMPAT, 'UTF-8');
									// custom display : source inconnue, WebP non garanti → false
									$thumb_rendered = modFlexicontentHelper::makeWebpPicture('', $_rs, '&amp;aoe=1&amp;q=95', $_b2, $_alt2, $mod_width, $mod_height, false);
								}
							}
						}
						elseif ($mod_image_custom_url)
						{
							@list($fieldname, $varname) = preg_split('/##/',$mod_image_custom_url);
							$fieldname = trim($fieldname); $varname = trim($varname);
							$varname = $varname ? $varname : 'display';
							$src =  FlexicontentFields::getFieldDisplay($row, $fieldname, null, $varname, 'module');
						}
						elseif ($mod_image)
						{
							$image_url = FlexicontentFields::getFieldDisplay($row, $mod_image_name, null, 'display_large_src', 'module');  // just makes sure thumbs are created by requesting a '*_src' display

							$src = '';
							$thumb = '';

							if ($image_url)
							{
								$img_field = $row->fields[$mod_image_name];

								if ($mod_use_image==1)
								{
									$src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field->thumbs_src['large'][0] ?? '') );
								}
								else
								{
									// small/medium/large/original : srcset depuis les thumbs FC, sans phpThumb
									$_alt  = htmlspecialchars($row->title ?? '', ENT_COMPAT, 'UTF-8');
									$thumb = modFlexicontentHelper::makePictureFromThumbs($img_field, $mod_use_image, $_alt, $mod_width, $mod_height, $mod_use_webp);
								}
							}

							if ((!$src && $mod_image_fallback_img==1) || ($src && $mod_image_fallback_img==2 && $img_field->using_default_value))
							{
								// extractimagesrc : WebP non garanti → false
								$src = flexicontent_html::extractimagesrc($row);
							}
							elseif(!$src && $mod_image_ff && $mod_image_fallback_img==3)
							{
								$image_url2 = FlexicontentFields::getFieldDisplay($row, $mod_image_ff, null, 'display_large_src', 'module');

								if ($image_url2)
								{
									$img_field2 = $row->fields[$mod_image_ff];

									if ($mod_use_image==1)
									{
										$src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field2->thumbs_src['large'][0] ?? '') );
									}
									else
									{
										// small/medium/large/original : srcset depuis les thumbs FC, sans phpThumb
										// champ fallback : webp désactivé (generate_webp inconnu)
										$_alt  = htmlspecialchars($row->title ?? '', ENT_COMPAT, 'UTF-8');
										$thumb = modFlexicontentHelper::makePictureFromThumbs($img_field2, $mod_use_image, $_alt, $mod_width, $mod_height, false);
									}
								}
							}
						}
						else
						{
							// extractimagesrc : source inconnue, WebP non garanti → false
							$src = flexicontent_html::extractimagesrc($row);
						}

						if ($src && (!is_string($src) || !flexicontent_images::phpThumbPublicImage($src, true))) $src = '';
						if (!$thumb && !$src && $mod_default_img_show) {
							$thumb = $thumb_default;
						}

						if ($src) {
							$_b   = (!preg_match("#^http|^https|^ftp|^/#i", $src)) ? \Joomla\CMS\Uri\Uri::base(true).'/' : '';
							$_cf  = '&amp;aoe=1&amp;q=95' . ($mod_method ? '&amp;zc=' . $mod_method : '');
							$_alt = htmlspecialchars(isset($row->title) ? $row->title : '', ENT_COMPAT, 'UTF-8');
							// $src provient soit du champ FC ($mod_use_webp), soit d'extractimagesrc (false)
							$thumb = modFlexicontentHelper::makeWebpPicture('', $src, $_cf, $_b, $_alt, $mod_width, $mod_height, $mod_use_webp);
						}
					}

					// START population of item's custom properties

					$lists[$ord]['standard'][$i] = new stdClass();
					$lists[$ord]['standard'][$i]->_row = $row;
					$lists[$ord]['standard'][$i]->id = $row->id;
					$lists[$ord]['standard'][$i]->type_id = $row->type_id;
					$lists[$ord]['standard'][$i]->is_active_item = ($isflexi_itemview && $row->id==$active_item_id);

					//date
					if ($display_date == 1) {
						$dateformat = \Joomla\CMS\Language\Text::_($params->get('date_format', 'DATE_FORMAT_LC3'));
						if($dateformat == \Joomla\CMS\Language\Text::_('custom'))
							$dateformat = $params->get('custom_date_format', \Joomla\CMS\Language\Text::_('DATE_FORMAT_LC3'));

						$date_fields = $params->get('date_fields', array('created'));
						$date_fields = !is_array($date_fields) ? array($date_fields) : $date_fields;

	 			  	$lists[$ord]['standard'][$i]->date_created = "";
						if (in_array('created',$date_fields)) { // Created
							$lists[$ord]['standard'][$i]->date_created .= $params->get('date_label',1) ? '<span class="date_label">'.\Joomla\CMS\Language\Text::_('FLEXI_DATE_CREATED').'</span> ' : '';
							$lists[$ord]['standard'][$i]->date_created .= '<span class="date_value">' . \Joomla\CMS\HTML\HTMLHelper::_('date', $row->created, $dateformat) . '</span>';
						}
	 			  	$lists[$ord]['standard'][$i]->date_modified = "";
						if (in_array('modified',$date_fields)) { // Modified
							$lists[$ord]['standard'][$i]->date_modified .= $params->get('date_label',1) ? '<span class="date_label">'.\Joomla\CMS\Language\Text::_('FLEXI_DATE_MODIFIED').'</span> ' : '';
							$modified_date = ($row->modified != $db->getNullDate()) ? \Joomla\CMS\HTML\HTMLHelper::_('date', $row->modified, $dateformat) : \Joomla\CMS\Language\Text::_( 'FLEXI_DATE_NEVER' );
							$lists[$ord]['standard'][$i]->date_modified .= '<span class="date_value_feat">' . $modified_date . '</span>';
						}
					}
					if (!$thumb_rendered && $thumb && strpos($thumb, '<') !== false) {
						$thumb_rendered = $thumb;
						$thumb = '';
					}
					$lists[$ord]['standard'][$i]->image_rendered = $thumb_rendered;
					$lists[$ord]['standard'][$i]->image = $thumb;
					$lists[$ord]['standard'][$i]->image_w	= $_thumb_w;
					$lists[$ord]['standard'][$i]->image_h	= $_thumb_h;
					$lists[$ord]['standard'][$i]->hits	= $row->hits;
					$lists[$ord]['standard'][$i]->hits_rendered = '';
					if ($display_hits && $has_access_hits) {
						FlexicontentFields::loadFieldConfig($hitsfield, $row);
						$lists[$ord]['standard'][$i]->hits_rendered .= $params->get('hits_label') ? '<span class="hits_label">'.\Joomla\CMS\Language\Text::_($hitsfield->label).'</span> ' : '';
						$lists[$ord]['standard'][$i]->hits_rendered .= $hits_icon;
						$lists[$ord]['standard'][$i]->hits_rendered .= ' ('.$row->hits.(!$params->get('hits_label') ? ' '. \Joomla\CMS\Language\Text::_('FLEXI_HITS_L') : '').')';
					}

					$lists[$ord]['standard'][$i]->voting = '';

					if ($display_voting && $has_access_voting)
					{
						FlexicontentFields::loadFieldConfig($votingfield, $row);
						$votingfield->item_id    = $row->id;
						$votingfield->item_title = $row->title;
						$lists[$ord]['standard'][$i]->voting .= $params->get('voting_label') ? '<span class="voting_label">'.\Joomla\CMS\Language\Text::_($votingfield->label).'</span> ' : '';
						$lists[$ord]['standard'][$i]->voting .= '<div class="voting_value">' . flexicontent_html::ItemVoteDisplay($votingfield, $row->id, $row->rating_sum, $row->rating_count, 'main', '', $params->get('vote_stars',1), $params->get('allow_vote',0), $params->get('vote_counter',1), !$params->get('voting_label'), 0, array(), 'item', 'module') .'</div>';
					}

					if ($display_comments)
					{
						$lists[$ord]['standard'][$i]->comments = $row->comments_total;
						$lists[$ord]['standard'][$i]->comments_rendered = $params->get('comments_label') ? '<span class="comments_label">'.\Joomla\CMS\Language\Text::_('FLEXI_COMMENTS').'</span> ' : '';
						$lists[$ord]['standard'][$i]->comments_rendered .= $comments_icon;
						$lists[$ord]['standard'][$i]->comments_rendered .= ' ('.$row->comments_total.(!$params->get('comments_label') ? ' '. \Joomla\CMS\Language\Text::_('FLEXI_COMMENTS_L') : '').')';
					}

					$lists[$ord]['standard'][$i]->catid = $row->catid;
					$lists[$ord]['standard'][$i]->itemcats = explode("," , $row->itemcats);

					$sef_lang = $method_curlang === 1 && $row->language != '*' && isset($site_languages->{$row->language}) ? $site_languages->{$row->language}->sef : '';
					$non_sef_link =
						FlexicontentHelperRoute::getItemRoute($row->slug, $row->categoryslug, $forced_itemid, $row)
						. ($sef_lang ? '&lang=' . $sef_lang : '');

					$lists[$ord]['standard'][$i]->link	= \Joomla\CMS\Router\Route::_($non_sef_link);
					$lists[$ord]['standard'][$i]->title	= StringHelper::strlen($row->title) > $cuttitle  ?  StringHelper::substr($row->title, 0, $cuttitle) . '...'  :  $row->title;
					$lists[$ord]['standard'][$i]->alias	= $row->alias;
					$lists[$ord]['standard'][$i]->fulltitle = $row->title;
					$lists[$ord]['standard'][$i]->text = ($mod_do_stripcat)? flexicontent_html::striptagsandcut($row->introtext, $mod_cut_text) : $row->introtext;
					$lists[$ord]['standard'][$i]->typename 	= $row->typename;
					$lists[$ord]['standard'][$i]->access 	= $row->access;
					$lists[$ord]['standard'][$i]->featured 	= 0;

					if ($use_fields && @$row->fields && $fields)
					{
						$lists[$ord]['standard'][$i]->fields = array();
						foreach ($fields as $field)
						{
							if ( !isset($row->fields[$field]) ) continue;
							// Expose field to the module template  ... the template should NOT modify this ...
							if ( !isset($row->fields[$field]->display) )
							{
								$row->fields[$field]->display = '';
							}
							$lists[$ord]['standard'][$i]->fields[$field] = $row->fields[$field];  // Expose field to the module template  ... but template may modify it ...
						}
					}

					$i++;
				}
			}
			$lists_arr[$catid] = $lists;
		}

		$mod_fc_run_times['item_list_creation'] = microtime(1) - $mod_fc_run_times['item_list_creation'];
		return $lists_arr;
	}

	/**
	 * Add the item id as the last sort key. The database may return rows with equal sort values in any order, and it
	 * may stop sorting at the LIMIT: items with the same title or date could then repeat, go missing or change places
	 * between two requests, at the limit of the module and across its offsets.
	 * A random order and an order that already uses the id are left as they are.
	 *
	 * @param   string  $orderby  The ORDER BY clause of the item id query, may be empty
	 *
	 * @return  string
	 */
	public static function stableOrderBy($orderby)
	{
		$orderby = (string) $orderby;

		return trim($orderby) === '' || strpos($orderby, 'i.id') !== false || stripos($orderby, 'RAND(') !== false
			? $orderby
			: $orderby . ', i.id';
	}


	/**
	 * Preload a single batch of distinct objects. Keep separate loads for shared
	 * items (mutable tags and categories), version previews and larger lists.
	 */
	private static function loadCategoryFields($groups)
	{
		if (count($groups) < 2) return false;

		$items = [];
		foreach ($groups as $group)
		{
			foreach ($group as $item)
			{
				if (isset($items[$item->id]) || !empty($item->version_id) || count($items) >= 500) return false;
				$items[$item->id] = $item;
			}
		}

		if (!$items) return false;
		$items = array_values($items);
		FlexicontentFields::getFields($items, 'module', null);
		return true;
	}


	// Apply the same eligibility rule before limits and totals in both query paths.
	private static function categoryCondition($perCategory, $mainOnly)
	{
		return 'c.published = 1' . ($perCategory && $mainOnly ? ' AND i.catid = c.id' : '');
	}


	private static function useCategoryRanking($db)
	{
		if (!method_exists($db, 'isMariaDb')) return false;

		$version = $db->getVersion();
		if (!$db->isMariaDb()) return version_compare($version, '8.0.0', '>=');

		// On MariaDB 11.4, 11.8 and 13.0, ranking all matches was slower on large lists
		// than the existing limited queries. Keep ranking on the MariaDB 10 series only.
		return version_compare($version, '10.2.0', '>=') && version_compare($version, '11.0', '<');
	}


	/**
	 * Rank each published category assignment independently. A shared item can
	 * occupy a place in several lists. Preserve the configured order and empty lists.
	 */
	private static function categoryPageIds($db, $categories, $from, $order, $offset, $count, &$totals, $repeats = true)
	{
		$ids = array_fill_keys($categories, []);
		$condition = ' AND c.id IN (' . implode(',', array_map('intval', $categories)) . ')';
		$ranked = 'SELECT i.id, c.id AS fc_category'
			. ', ROW_NUMBER() OVER (PARTITION BY c.id' . $order . ') AS fc_position'
			. ($totals !== null ? ', COUNT(*) OVER (PARTITION BY c.id) AS fc_list_total' : '')
			. str_replace('__CID_WHERE__', $condition, $from)
			// An assignment is unique. Group only if another join can repeat it: grouping a long list is slow on MariaDB 11
			. ($repeats ? ' GROUP BY i.id, c.id' : '');

		$query = 'SELECT * FROM (' . $ranked . ') AS fc_ranked'
			. ($count ? ' WHERE fc_position BETWEEN ' . ($offset + 1) . ' AND ' . ($offset + $count) : ' WHERE fc_position = 1');

		if ($totals !== null)
		{
			foreach ($categories as $id) $totals[$id] = 0;

			// If the offset is past the end, take the total from the first row.
			if ($count && $offset)
			{
				$query .= ' OR (fc_position = 1 AND fc_list_total <= ' . $offset . ')';
			}
		}

		$rows = $db->setQuery($query . ' ORDER BY fc_category, fc_position')->loadObjectList();
		foreach ($rows as $row)
		{
			if ($totals !== null) $totals[$row->fc_category] = $row->fc_list_total;
			if ($count && $row->fc_position > $offset) $ids[$row->fc_category][] = $row->id;
		}

		return $ids;
	}


	public static function getItems($params, $ordering, &$totals=null, $canDisplayVoting=true)
	{
		global $dump, $globalcats;
		global $modfc_jprof, $mod_fc_run_times;

		// ***
		// *** Get module fetching parameters
		// ***

		$skiponempty_fields = $params->get('skip_items', 0)
			? $params->get('skiponempty_fields')
			: array();

		$count = count($skiponempty_fields)
			? (int) $params->get('maxskipcount', 50)
			: (int) $params->get('count', 5);

		$offset_items = (int) $params->get('offset_items', 0);
		if ($offset_items < 0) $offset_items = 0;

		// Now check if no items need to be retrieved
		if ( $count === 0 && $totals === null )
		{
			return;
		}


		// For specific cache issues
		if (empty($globalcats))
		{
			\Joomla\CMS\Plugin\PluginHelper::importPlugin('system', 'flexisystem');
			$globalcats = plgSystemFlexisystem::loadCategoriesTree();
		}

		// Initialize variables
		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$app  = \Joomla\CMS\Factory::getApplication();

		$jinput  = $app->input;
		$option  = $jinput->get('option', '', 'cmd');
		$view    = $jinput->get('view', '', 'cmd');

		$flexiparams 	= $app->getParams('com_flexicontent');
		$show_noauth 	= $flexiparams->get('show_noauth', 0);

		// $display_category_data
		$apply_config_per_category = (int) $params->get('apply_config_per_category', 0);

		// *** METHODS that their 'ALL' value is 0, (these do not use current item information)

		// current item scope parameters
		$method_curitem	= (int) $params->get('method_curitem', 0);

		// current language scope parameters
		$method_curlang	= (int) $params->get('method_curlang', 0);

		// current item scope parameters
		$method_curuserfavs = (int) $params->get('method_curuserfavs', 0);

		// featured items scope parameters
		$method_featured = (int) $params->get('method_featured', 0);

		// featured items scope parameters
		$method_states = (int) $params->get('method_states', 0);
		$item_states   = implode(',', self::integerList($params->get('item_states')));

		$show_nocontent_msg = (int) $params->get('show_nocontent_msg', 1);

		// *** METHODS that their 'ALL' value is 1, that also have behaviour variable (most of them)

		// categories scope parameters
		$method_cat 		= (int) $params->get('method_cat', 1);
		$catids 				= self::integerList($params->get('catids', array()));
		$behaviour_cat 	= (int) $params->get('behaviour_cat', 0);
		$link_via_main  = (int) $params->get('link_via_main', 0);
		$treeinclude 		= (int) $params->get('treeinclude');
		$cat_combine    = (int) $params->get('cat_combine', 0);

		// Categories to leave out, only when child categories are added to an INCLUDE (static) or to a "same category" (dynamic) scope
		$exclude_catids = in_array($treeinclude, array(1, 3, 5), true) && ($behaviour_cat ? in_array($behaviour_cat, array(1, 3), true) : $method_cat === 3)
			? self::integerList($params->get('exclude_catids', array()))
			: array();

		// types scope parameters
		$method_types 	= (int) $params->get('method_types', 1);
		$types 					= implode(',', self::integerList($params->get('types')));
		$behaviour_types= (int) $params->get('behaviour_types', 0);

		// authors scope parameters
		$method_auth 		= (int) $params->get('method_auth', 1);
		$authors 				= implode(',', self::integerList($params->get('authors', '')));
		$behaviour_auth	= (int) $params->get('behaviour_auth');

		// items scope parameters
		$method_items 		= (int) $params->get('method_items', 1);
		$items	 					= implode(',', self::integerList($params->get('items', '')));
		$items_use_order  = (int) $params->get('items_use_order', 0);
		$behaviour_items 	= (int) $params->get('behaviour_items', 0);
		$excluded_tags		= $params->get('excluded_tags', array());
		$excluded_tags		= !is_array($excluded_tags) ? array($excluded_tags) : $excluded_tags;
		$relitems_fields	= self::integerList($params->get('relitems_fields', array()));

		// tags scope parameters
		$method_tags	= (int) $params->get('method_tags', 1);
		$tag_ids			= self::integerList($params->get('tag_ids', array()));
		$tag_combine	= (int) $params->get('tag_combine', 0);

		// date scope parameters
		$method_dates	= (int) $params->get('method_dates', 1);
		$date_type		= (int) $params->get('date_type', 0);
		$nulldates		= (int) $params->get('nulldates', 0);
		$bdate 				= $params->get('bdate', '');
		$edate 				= $params->get('edate', '');
		$behaviour_dates 	= (int) $params->get('behaviour_dates', 0);
		$date_compare 		= (int) $params->get('date_compare', 0);
		$datecomp_field		= (int) $params->get('datecomp_field', 0);

		// Retrieve default image for the image field and also create field parameters so that they can be used
		$use_local_time = false;

		if ($behaviour_dates && $date_type === 3 && $date_compare === 0 && $datecomp_field)
		{
			$query = 'SELECT attribs, name FROM #__flexicontent_fields WHERE id = '.(int) $datecomp_field;
			$db->setQuery($query);
			$date_field_dbdata = $db->loadObject();
			$date_field_params = new \Joomla\Registry\Registry($date_field_dbdata->attribs);
			$use_local_time = $date_field_params->get('date_allowtime', 0) && $date_field_params->get('use_editor_tz', 0);
		}

		// Date-Times are stored as UTC, we should use current UTC time to compare and not user time (requestTime),
		//  thus the items are published globally at the time the author specified in his/her local clock
		$nowDate  = \Joomla\CMS\Factory::getDate('now')->toSql();
		$nullDate	= $db->getNullDate();
		if ($use_local_time)
		{
			$nowDate = \Joomla\CMS\HTML\HTMLHelper::_('date', $nowDate, 'Y-m-d H:i:s', $app->get('offset') );
		}

		// Server date
		$sdate = explode(' ', $nowDate);
		$cdate = $sdate[0] . ' 00:00:00';

		// Set date comparators
		switch($date_type)
		{
			case 0:
				$comp = 'i.created';
				break;
			case 1:
				$comp = 'i.modified';
				break;
			case 2:
				$comp = 'i.publish_up';
				break;
			case 4:
				$comp = 'i.publish_down';
				break;
			case 3:
			default:
				$comp = 'dfrel.value';
				break;
		}

		// Items without a date. Old zero dates are compared as text: MySQL 8 refuses an empty text for a date column
		$or_no_date = $nulldates
			? ' OR '.$comp.' IS NULL OR '.($comp === 'dfrel.value' ? $comp.'=""' : 'CAST('.$comp.' AS CHAR) = '.$db->quote($nullDate)).' '
			: '';

		// custom field scope
		$method_filt			= (int) $params->get('method_filt', 1);  // parameter added later, maybe not to break compatibility this should be INCLUDE=3 by default ?
		$behaviour_filt		= (int) $params->get('behaviour_filt', 0);
		$static_filters		= trim($params->get('static_filters', ''));
		$dynamic_filters	= trim($params->get('dynamic_filters', ''));


		// ***
		// *** Get module display parameters
		// ***

		$mod_image 			= $params->get('mod_image');


		// ***
		// *** Filter by publication state, (except for item state which is a special scope, below)
		// ***

		$categoryCondition = self::categoryCondition($apply_config_per_category, (int) $params->get('main_category_only', 0));
		$where  = ' WHERE i.catid IN (' . flexicontent_security::viewableCategoryIdList($user, true, (bool) $show_noauth) . ')';
		$where .= FLEXI_J16GE ? '' : ' AND i.sectionid = ' . FLEXI_SECTION;

		$ignore_up_down_dates = $params->get('ignore_up_down_dates', 0);  // 1: ignore publish_up, 2: ignore publish_donw, 3: ignore both

		$use_list_items_in_any_state_acl = $params->get('use_list_items_in_any_state_acl', $flexiparams->get('use_list_items_in_any_state_acl', 0));
		$ignoreState =  $use_list_items_in_any_state_acl && $user->authorise('flexicontent.ignoreviewstate', 'com_flexicontent');

		if (!$ignoreState && $ignore_up_down_dates != 3 && $ignore_up_down_dates != 1)
			$where .= ' AND ( i.publish_up is NULL OR i.publish_up = '.$db->Quote($nullDate).' OR i.publish_up <= '.$db->Quote($nowDate).' )';
		if (!$ignoreState && $ignore_up_down_dates != 3 && $ignore_up_down_dates != 2)
			$where .= ' AND ( i.publish_down is NULL OR i.publish_down = '.$db->Quote($nullDate).' OR i.publish_down >= '.$db->Quote($nowDate).' )';


		// ***
		// *** Filter by permissions
		// ***

		$joinaccess = '';
		if (!$show_noauth)
		{
			$aid_arr = \Joomla\CMS\Access\Access::getAuthorisedViewLevels($user->id);
			$aid_list = implode(",", $aid_arr);
			$where .= ' AND ty.access IN (0,'.$aid_list.')';
			$where .= ' AND mc.access IN (0,'.$aid_list.')';
			$where .= ' AND  i.access IN (0,'.$aid_list.')';
		}


		// ***
		// *** NON-STATIC behaviors that need current item information
		// ***

		$id   = $jinput->get('id', 0, 'int');   // id of current item
		$cid  = $jinput->get(($option == 'com_content' ? 'id' : 'cid'), 0, 'int');   // current category ID or category ID of current item

		$is_content_ext   = $option == 'com_flexicontent' || $option == 'com_content';
		$isflexi_itemview = $is_content_ext && ($view == 'item' || $view == 'article') && $id;
		$isflexi_catview  = $is_content_ext && $view == 'category' && ( $cid || $jinput->get('cids', '', 'string') );

		$curritem_date_field_needed =
			$behaviour_dates &&  // Dynamic
			$date_compare && // Comparing to current item
			$date_type==3 && // Comparing to custom date field
			$datecomp_field;  // Date field selected

		if ($isflexi_itemview && ($behaviour_cat || $behaviour_types || $behaviour_auth || $behaviour_items || $curritem_date_field_needed || $behaviour_filt))
		{
			// initialize variables
			$Itemid = $jinput->get('Itemid', 0, 'int');

			// NOTE: aborting execution if item view is required, but current view is not item view
			// and also proper usage of current item, both of these will be handled by SCOPEs

			$sel_date = '';
			$join_date = '';

			if ($curritem_date_field_needed)
			{
				$sel_date = ', dfrel.value as custom_date';
				$join_date =
						'	LEFT JOIN #__flexicontent_fields_item_relations AS dfrel'
					. '   ON ( i.id = dfrel.item_id AND dfrel.valueorder = 1 AND dfrel.field_id = '.$datecomp_field.' )';
			}

			// Check for new item form, aka nothing to retrieve
			if ($id)
			{
				$query = 'SELECT i.*, ie.*, GROUP_CONCAT(ci.catid SEPARATOR ",") as itemcats'
					. $sel_date
					. ' FROM #__content as i'
					. ' LEFT JOIN #__flexicontent_items_ext AS ie on ie.item_id = i.id'
					. ' LEFT JOIN #__flexicontent_cats_item_relations AS ci on ci.itemid = i.id'
					. $join_date
					. ' WHERE i.id = ' . $id
					. ' GROUP BY ci.itemid';
				$curitem = $db->setQuery($query)->loadObject();

				// Get item dates
				$idate = null;

				switch ($date_type)
				{
					case 0:
						$idate = $curitem->created;
						break;

					case 1:
						$idate = $curitem->modified;
						break;

					case 2:
						$idate = $curitem->publish_up;
						break;

					case 3:
						if (isset($curitem->custom_date))
						{
							$idate = $curitem->custom_date;
						}
						break;
				}

				if ($idate)
				{
					$idate = explode(' ', $idate);
					$cdate = $idate[0] . ' 00:00:00';
				}

				$curritemcats = explode(',', $curitem->itemcats);
			}
		}


		/**
		 * Current item scope, only try if current view is indeed an FC item or Joomla article view
		 */

		if ($isflexi_itemview)
		{
			// Get id of current item or article view
			$currid = $jinput->get('id', 0, 'int');
			$currid = is_integer($currid) ? $currid : 0;

			if ($currid)
			{
				// Exclude method  ---  exclude current item
				if ($method_curitem === 1)
				{
					$where .=  ' AND i.id <> ' . $currid;
				}

				// Include method  ---  include current item ONLY
				elseif ($method_curitem === 2)
				{
					$where .=  ' AND i.id = ' . $currid;
				}

				// All Items including current
				else ;
			}
		}


		/**
		 * Current language scope
		 */

		$lang = flexicontent_html::getUserCurrentLang($short_tag = false);

		// Exclude method  ---  exclude items of current language
		if ($method_curlang === 1)
		{
			$where .= ' AND ie.language <> ' . $db->Quote($lang);
		}

		// Include method  ---  include items of current language ONLY
		elseif ($method_curlang === 2)
		{
			$where .= ' AND ( ie.language = ' . $db->Quote($lang) . ' OR ie.language = "*" ' . ' ) ';
		}

		// Items of any language
		else ;


		/**
		 * Current user favourites scope, GUEST users have favourites via cookie
		 */

		// Only explicit include/exclude filters need the visitor's favourites.
		if ($method_curuserfavs === 1 || $method_curuserfavs === 2)
		{
			$favs = array_keys(flexicontent_favs::guestItems());
		}

		// Exclude method
  	if ($method_curuserfavs === 1)
  	{
			$join_favs = ' LEFT JOIN #__flexicontent_favourites AS fav ON fav.itemid = i.id AND fav.type = 0 AND fav.userid = ' . (int) $user->get('id');

			$where .= ' AND (fav.itemid IS NULL '
				. (empty($favs) ? '' : ' AND i.id NOT IN (' . implode(',', $favs) . ')')
				. ')';
		}

		// Include method
		elseif ($method_curuserfavs === 2)
		{
			$join_favs = ' LEFT JOIN #__flexicontent_favourites AS fav ON fav.itemid = i.id AND fav.type = 0';

			$where_favs = array();
			$where_favs[] = $user->get('id') ? 'fav.userid = ' . (int) $user->get('id') : '0';
			$where_favs[] = !empty($favs) ? 'i.id IN (' . implode(',', $favs) . ')' : '0';

			$where .= ' AND (' . implode(' OR ', $where_favs) . ')';
		}

		// All Items regardless of being favoured by current user
		else
		{
		  $join_favs = '';
		}


		/**
		 * Joomla featured flag scope
		 */

		// Exclude method  ---  exclude currently logged user favourites
  	if ($method_featured === 1)
		{
			$where .= ' AND i.featured=0';
		}

		// Include method  ---  include currently logged user favourites
		elseif ($method_featured === 2)
		{
			$where .= ' AND i.featured=1';
		}

	  // All Items regardless of being featured or not
		else ;


		/**
		 * Item states scope
		 */


		if ($method_states === 0)
		{
			if (!$ignoreState)
			{
			  // method normal: Published item states
				$where .= ' AND i.state IN ( 1, -5 )';
			}
		}
		
		else
		{
			// Exclude trashed
			$where .= ' AND i.state <> -2';

			if ($item_states !== '')
			{
				// Exclude method  ---  exclude specified item states
		  	if ($method_states === 1)
				{
					$where .= ' AND i.state NOT IN ('. $item_states .')';
				}

				// Include method  ---  include specified item states
				elseif ($method_states === 2)
				{
					$where .= ' AND i.state IN ('. $item_states .')';
				}
			}

			// Misconfiguration, when using include method with no state selected ...
			elseif ($method_states === 2)
			{
				echo '
					<div class="alert alert-warning">
						<b>WARNING:</b> Misconfigured item states scope, select at least one state or set states scope to Normal <small>(Published)</small>
					</div>';
				return;
			}
		}


		/**
		 * Categories scope
		 */

		// ZERO 'behaviour' means statically selected records, but METHOD 1 is ALL records ... so NOTHING to do
		if (!$behaviour_cat && $method_cat === 1)
		{
			if ($apply_config_per_category)
			{
				echo '
					<div class="alert alert-warning">
						<b>WARNING:</b> Misconfiguration warning, APPLY CONFIGURATION PER CATEGORY is possible only if CATEGORY SCOPE is set to
							either (a) INCLUDE(static selection of categories)
							or (b) items in same category as current item / or current category of category view
					</div>';
				return;
			}
		}

		// ZERO 'behaviour' means statically decided records, and METHOD is either 2 (INCLUDE), or 3 (EXCLUDE)
		elseif (!$behaviour_cat)
		{
			// Check for empty statically selected records, and abort with error message
			if (empty($catids))
			{
				echo '
					<div class="alert alert-warning">
						<b>WARNING:</b> Misconfigured category scope, select at least one category or set category scope to ALL
					</div>';
				return;
			}

			// Retrieve extra categories, such children or parent categories
			$catids_arr = self::withoutCategories(flexicontent_cats::getExtraCats($catids, $treeinclude, array()), $exclude_catids);

			if (empty($catids_arr))
			{
				if ($show_nocontent_msg)
				{
					echo '
						<div class="alert alert-notice">
							' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_NO_CONTENT_CURRENTVIEW_ACCESS_LEVEL") . '
						</div>';
				}
				return;
			}

			// Exclude method
			if ($method_cat === 2)
			{
				if ($apply_config_per_category)
				{
					echo '
						<div class="alert alert-warning">
						' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_MESSAGE_CAT_SCOPE") . '
						</div>';
					return;
				}
				$categoryCondition .= ' AND c.id NOT IN (' . implode(',', $catids_arr) . ')';
			}

			// Include method
			elseif ($method_cat === 3)
			{
				if (!$apply_config_per_category)
				{
					if ($cat_combine)
					{
						$where .= ' AND i.id IN ('
							. ' SELECT DISTINCT itemid'
							. ' FROM #__flexicontent_cats_item_relations'
							. ' WHERE catid IN (' . implode(',', $catids_arr) . ')'
							. ' GROUP by itemid HAVING COUNT(*) >= ' . count($catids_arr) . ')'
						;
					}
					else
					{
						$categoryCondition .= ' AND c.id IN (' . implode(',', $catids_arr) . ')';
					}
				}

				// Applying configuration per category
				else
				{
					foreach ($catids_arr as $catid)
					{
						$multiquery_cats[$catid] = ' AND c.id = '.$catid;
					}
					$params->set('dynamic_catids', serialize($catids_arr));  // Set dynamic catids to be used by the getCategoryData
				}

			}
		}

		// non-ZERO 'behaviour' means dynamically decided records
		else
		{
			if (($behaviour_cat == 2 || $behaviour_cat == 4) && $apply_config_per_category) {
				echo  \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_MESSAGE_CAT_SCOPE");
				return;
			}

			$currcat_valid_case = ($behaviour_cat==1 && $isflexi_itemview) || ($behaviour_cat==3 && $isflexi_catview);
			if ( !$currcat_valid_case ) {
				return;  // current view is not item OR category view ... , nothing to display
			}

			if ($isflexi_itemview)
			{
				// IF $cid is not set then use the main category id of the (current) item
				$cid = $cid ? $cid : $curitem->catid;
			}

			elseif ($isflexi_catview)
			{
				$cid = $jinput->get(($option == 'com_content' ? 'id' : 'cid'), 0, 'int');   // current category ID or category ID of current item
			}

			// Nothing to display
			else
			{
				return;
			}

			// Retrieve extra categories, such children or parent categories
			$catids_arr = self::withoutCategories(
				flexicontent_cats::getExtraCats(array($cid), $treeinclude, $isflexi_itemview ? $curritemcats : array()),
				$exclude_catids
			);

			if (empty($catids_arr))
			{
				if ($show_nocontent_msg)
				{
					echo '
						<div class="alert alert-notice">
							' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_NO_CONTENT_CURRENTVIEW_ACCESS_LEVEL") . '
						</div>';
				}
				return;
			}

			if ($behaviour_cat === 1 || $behaviour_cat === 3)
			{
				if (!$apply_config_per_category)
				{
					$categoryCondition .= ' AND c.id IN (' . implode(',', $catids_arr) . ')';
				}

				// Applying configuration per category
				else
				{
					foreach ($catids_arr as $catid)
					{
						$multiquery_cats[$catid] = ' AND c.id = ' . $catid;
					}

					// Set dynamic catids to be used by the getCategoryData
					$params->set('dynamic_catids', serialize($catids_arr));
				}
			}

			else
			{
				$categoryCondition .= ' AND c.id NOT IN (' . implode(',', $catids_arr) . ')';
			}
		}


		/**
		 * Types scope
		 */

		// ZERO 'behaviour' means statically selected records, but METHOD 1 is ALL records ... so NOTHING to do
		if (!$behaviour_types && $method_types === 1)
		{
		}

		// ZERO 'behaviour' means statically decided records, and METHOD is either 2 (INCLUDE), or 3 (EXCLUDE)
		elseif (!$behaviour_types)
		{
			// Check for empty statically selected records, and abort with error message
			if (empty($types))
			{
				echo '
				<div class="alert alert-warning">
				' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_TYPE_SCOPE") . '
				</div>';
				return;
			}

			// Make types a comma separated string of ids

			// Exclude method
			if ($method_types === 2)
			{
				$where .= ' AND ie.type_id NOT IN (' . $types . ')';
			}

			// Include method
			elseif ($method_types === 3)
			{
				$where .= ' AND ie.type_id IN (' . $types . ')';
			}
		}

		// non-ZERO 'behaviour' means dynamically decided records
		else
		{
			// Check if current view is not item view ... , nothing to display
			if (!$isflexi_itemview)
			{
				return;
			}

			if ($behaviour_types === 1)
			{
				$where .= ' AND ie.type_id = ' . (int) $curitem->type_id;
			}
			elseif ($behaviour_types === 2)
			{
				$where .= ' AND ie.type_id <> ' . (int) $curitem->type_id;
			}
		}


		/**
		 * Author scope
		 */

		// ZERO 'behaviour' means statically selected records, but METHOD 1 is ALL records ... so NOTHING to do
		if (!$behaviour_auth && $method_auth === 1)
		{
		}

		// ZERO 'behaviour' means statically decided records, and METHOD is either 2 (INCLUDE), or 3 (EXCLUDE)
		elseif (!$behaviour_auth)
		{
			// Check for empty statically selected records, and abort with error message
			if (empty($authors))
			{
				echo '
					<div class="alert alert-warning">
						' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_AUTHOR_SCOPE") . '
					</div>';
				return;
			}

			// Exclude method
			if ($method_auth === 2)
			{
				$where .= ' AND i.created_by NOT IN (' . $authors . ')';
			}

			// Include method
			elseif ($method_auth === 3)
			{
				$where .= ' AND i.created_by IN (' . $authors . ')';
			}
		}

		// non-ZERO 'behaviour' means dynamically decided records
		else
		{
			// Check if current view is not item view ... , nothing to display, but do this ONLY IF behaviour <> 3 (= current user) thus not related to current item
			if (!$isflexi_itemview && $behaviour_auth !== 3)
			{
				return;
			}

			if ($behaviour_auth === 1)
			{
				$where .= ' AND i.created_by = ' . (int) $curitem->created_by;
			}
			elseif ($behaviour_auth === 2)
			{
				$where .= ' AND i.created_by <> ' . (int) $curitem->created_by;
			}
			elseif ($behaviour_auth === 3)
			{
				$where .= ' AND i.created_by = ' . (int) $user->id;
			}
		}


		/**
		 * Items scope
		 */

		// ZERO 'behaviour' means statically selected records, but METHOD 1 is ALL records ... so NOTHING to do
		if ( !$behaviour_items && $method_items == 1 )
		{
		}

		// ZERO 'behaviour' means statically decided records, and METHOD is either 2 (INCLUDE), or 3 (EXCLUDE)
		elseif (!$behaviour_items)
		{
			// Check for empty statically selected records, and abort with error message
			if (empty($items))
			{
				echo '
					<div class="alert alert-warning">
						' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_ITEMS_SCOPE") . '
					</div>';
				return;
			}

			// Exclude method
			if ($method_items === 2)
			{
				$where .= ' AND i.id NOT IN (' . $items . ')';
			}

			// Include method
			elseif ($method_items === 3)
			{
				$where .= ' AND i.id IN (' . $items . ')';
			}
		}

		// 'behaviour' 2 means records that are related to current item via the relation Field
		elseif ($behaviour_items === 2 || $behaviour_items === 3)
		{
			// Check if current view is not item view ... , nothing to display
			if (!$isflexi_itemview)
			{
				return;
			}

			// Make sure this is no set ...
			unset($related);

			if (count($relitems_fields))
			{
				$where2 = (count($relitems_fields) > 1) ? ' AND field_id IN ('.implode(',', $relitems_fields).')' : ' AND field_id = '.$relitems_fields[0];

				// select the item ids related to current item via the relation fields
				$query2 = 'SELECT DISTINCT ' . ($behaviour_items === 2 ? 'value' : 'item_id')
					. ' FROM #__flexicontent_fields_item_relations'
					. ' WHERE ' . ($behaviour_items==2 ? 'item_id' : 'value') . ' = ' . (int) $id
					. $where2;
				$related = $db->setQuery($query2)->loadColumn();
			}

			// Check if no related items were found
			if (empty($related))
			{
				return;
			}

			$related = array_map('intval', $related);
			$where .= ' AND i.id IN (' . implode(',', $related) . ')';
		}

		// 'behaviour' 1 means records that are related to current item via common TAGS
		elseif ($behaviour_items === 1)
		{
			// Check if current view is not item view ... , nothing to display
			if (!$isflexi_itemview)
			{
				return;
			}

			// select the tags associated to the item
			$query2 = 'SELECT tid'
				. ' FROM #__flexicontent_tags_item_relations'
				. ' WHERE itemid = ' . (int) $id;
			$tags = $db->setQuery($query2)->loadColumn();
			$tags = array_diff($tags, $excluded_tags);

			// Make sure this is no set ...
			unset($related);

			if ($tags)
			{
				$where2 = ' AND tid IN (' . implode(',', $tags) . ')';

				// select the item ids related to current item via common tags
				$query2 = 'SELECT DISTINCT itemid'
					. ' FROM #__flexicontent_tags_item_relations'
					. ' WHERE itemid <> '.(int) $id
					. $where2;
				$related = $db->setQuery($query2)->loadColumn();
			}

			if (isset($related) && count($related)) {
				$where .= (count($related) > 1) ? ' AND i.id IN ('.implode(',', $related).')' : ' AND i.id = '.$related[0];
			} else {
				// No related items were found
				return;
			}
		}


		/**
		 * Tags scope
		 */

		if ($method_tags > 1)
		{
			// Check for empty statically selected records, and abort with error message
			if (empty($tag_ids))
			{
				echo '
					<div class="alert alert-warning">
					' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_TAGS_SCOPE") . '
					</div>';
				return;
			}

			// Make sure tag_ids is an array

			// Require ALL is meant only for "include" method
			if ($method_tags === 2)
			{
				$tag_combine = 0;
			}

			// Create query to match item ids using the selected tags
			$query2 = 'SELECT '.($tag_combine ? 'itemid' : 'DISTINCT itemid')
				. ' FROM #__flexicontent_tags_item_relations'
				. ' WHERE tid IN ('.implode(',', $tag_ids).')'
				. ($tag_combine ? ' GROUP by itemid HAVING COUNT(*) >= ' . count($tag_ids) : '');

			// Exclude method
			if ($method_tags === 2)
			{
				$where .= ' AND i.id NOT IN (' . $query2 . ')';
			}

			// Include method
			elseif ($method_tags === 3)
			{
				$where .= ' AND i.id IN (' . $query2 . ')';
			}
		}


		/**
		 * Date scope
		 */

		// ZERO 'behaviour' means statically selected records, but METHOD 1 is ALL records ... so NOTHING to do
		// NOTE: currently we only have ALL, INCLUDE methods
		if (!$behaviour_dates && $method_dates === 1)
		{
		}

		// ZERO 'behaviour' means statically selected date limits
		elseif (!$behaviour_dates)
		{
			$negate_op = $method_dates === 2 ? 'NOT' : '';

			if ($edate && !FLEXIUtilities::isSqlValidDate($edate))
			{
				echo '
					<div class="alert alert-warning">
					' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_DATES_SCOPE") . '
					</div>';
				return;
			}
			elseif ($edate)
			{
				$where .= ' AND ( '
					.$negate_op.' ( '.$comp.' <= '.$db->quote($edate).' )'
					.$or_no_date
				.' )';
			}

			if ($bdate && !FLEXIUtilities::isSqlValidDate($bdate))
			{
				echo '
					<div class="alert alert-warning">
						' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_DATES_SCOPE") . '
					</div>';
				return;
			}
			elseif ($bdate)
			{
				$where .= ' AND ( '
					.$negate_op.' ( '.$comp.' >= '.$db->quote($bdate).' )'
					.$or_no_date
				.' )';
			}
		}

		// non-ZERO 'behaviour' means dynamically decided date limits
		else
		{
			// Check if current view is not item view ... , nothing to display, but do this ONLY IF date_compare 1 (= compare to current item)
			if (!$isflexi_itemview && $date_compare === 1)
			{
				return;
			}

			// FOR date_compare==0, $cdate is SERVER DATE
			// FOR date_compare==1, $cdate is CURRENT ITEM DATE of type created or modified or publish_up or CUSTOM date field
			switch ($behaviour_dates)
			{
				case '1' : // custom offset
					if ($edate)
					{
						$edate = array(
							0 => preg_replace("/[^-+0-9\s]/", "", $edate),
							1 => preg_replace("/[0-9-+\s]/", "", $edate)
						);
						if (empty($edate[1]))
						{
							echo \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_DATES_SCOPE");
							return;
						}
						else
						{
							$where .= ' AND ( '
								.$comp.' < '.$db->Quote(date_time::shift_dates($cdate, $edate[0], $edate[1]))
								.$or_no_date
							.' )';
						}
					}
					if ($bdate)
					{
						$bdate = array(
							0 => preg_replace("/[^-+0-9\s]/", "", $bdate),
							1 => preg_replace("/[0-9-+\s]/", "", $bdate)
						);
						if (empty($bdate[1]))
						{
							echo \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_DATES_SCOPE_BEGIN");
							return;
						}
						else
						{
							$where .= ' AND ( '
								.$comp.' >= '.$db->Quote(date_time::shift_dates($cdate, $bdate[0], $bdate[1]))
								.$or_no_date
							.' )';
						}
					}
				break;

				case '8' : // same day
					$cdate = explode(' ', $cdate);
					$cdate = explode('-', $cdate[0]);
					$cdate = $cdate[0].'-'.$cdate[1].'-'.$cdate[2].' 00:00:00';

					$where .= ' AND ( '.$comp.' < '.$db->Quote(date_time::shift_dates($cdate, 1, 'd')).' )';
					$where .= ' AND ( '.$comp.' >= '.$db->Quote($cdate).' )';
				break;

				case '2' : // same month
					$cdate = explode(' ', $cdate);
					$cdate = explode('-', $cdate[0]);
					$cdate = $cdate[0].'-'.$cdate[1].'-01 00:00:00';

					$where .= ' AND ( '.$comp.' < '.$db->Quote(date_time::shift_dates($cdate, 1, 'm')).' )';
					$where .= ' AND ( '.$comp.' >= '.$db->Quote($cdate).' )';
				break;

				case '3' : // same year
					$cdate = explode(' ', $cdate);
					$cdate = explode('-', $cdate[0]);
					$cdate = $cdate[0].'-01-01 00:00:00';

					$where .= ' AND ( '.$comp.' < '.$db->Quote(date_time::shift_dates($cdate, 1, 'Y')).' )';
					$where .= ' AND ( '.$comp.' >= '.$db->Quote($cdate).' )';
				break;

				case '9' : // previous day
					$cdate = explode(' ', $cdate);
					$cdate = explode('-', $cdate[0]);
					$cdate = $cdate[0].'-'.$cdate[1].'-'.$cdate[2].' 00:00:00';

					$where .= ' AND ( '.$comp.' < '.$db->Quote($cdate).' )';
					$where .= ' AND ( '.$comp.' >= '.$db->Quote(date_time::shift_dates($cdate, -1, 'd')).' )';
				break;

				case '4' : // previous month
					$cdate = explode(' ', $cdate);
					$cdate = explode('-', $cdate[0]);
					$cdate = $cdate[0].'-'.$cdate[1].'-01 00:00:00';

					$where .= ' AND ( '.$comp.' < '.$db->Quote($cdate).' )';
					$where .= ' AND ( '.$comp.' >= '.$db->Quote(date_time::shift_dates($cdate, -1, 'm')).' )';
				break;

				case '5' : // previous year
					$cdate = explode(' ', $cdate);
					$cdate = explode('-', $cdate[0]);
					$cdate = $cdate[0].'-01-01 00:00:00';

					$where .= ' AND ( '.$comp.' < '.$db->Quote($cdate).' )';
					$where .= ' AND ( '.$comp.' >= '.$db->Quote(date_time::shift_dates($cdate, -1, 'Y')).' )';
				break;

				case '10' : // next day
					$cdate = explode(' ', $cdate);
					$cdate = explode('-', $cdate[0]);
					$cdate = $cdate[0].'-'.$cdate[1].'-'.$cdate[2].' 00:00:00';

					$where .= ' AND ( '.$comp.' < '.$db->Quote(date_time::shift_dates($cdate, 2, 'd')).' )';
					$where .= ' AND ( '.$comp.' >= '.$db->Quote(date_time::shift_dates($cdate, 1, 'd')).' )';
				break;

				case '6' : // next month
					$cdate = explode(' ', $cdate);
					$cdate = explode('-', $cdate[0]);
					$cdate = $cdate[0].'-'.$cdate[1].'-01 00:00:00';

					$where .= ' AND ( '.$comp.' < '.$db->Quote(date_time::shift_dates($cdate, 2, 'm')).' )';
					$where .= ' AND ( '.$comp.' >= '.$db->Quote(date_time::shift_dates($cdate, 1, 'm')).' )';
				break;

				case '7' : // next year
					$cdate = explode(' ', $cdate);
					$cdate = explode('-', $cdate[0]);
					$cdate = $cdate[0].'-01-01 00:00:00';

					$where .= ' AND ( '.$comp.' < '.$db->Quote(date_time::shift_dates($cdate, 2, 'Y')).' )';
					$where .= ' AND ( '.$comp.' >= '.$db->Quote(date_time::shift_dates($cdate, 1, 'Y')).' )';
				break;

				case '11' : // same day of month, ignore year
					$where .= ' AND ( DAYOFMONTH('.$comp.') = '.'DAYOFMONTH('.$db->Quote($cdate).') AND MONTH('.$comp.') = '.'MONTH('.$db->Quote($cdate).') )';
				break;

				case '12' : // [-3d,+3d] days of month, IGNORE YEAR
					$where .= ' AND ((DAYOFMONTH('.$db->Quote($cdate).')-3) <= DAYOFMONTH('.$comp.') AND DAYOFMONTH('.$comp.') <= (DAYOFMONTH('.$db->Quote($cdate).')+4) AND MONTH('.$comp.') = '.'MONTH('.$db->Quote($cdate).') )';
				break;

				case '13' : // same week of month, IGNORE YEAR
					$week_start = (int) $params->get('week_start', 0);  // 0 is sunday, 5 is monday
					$week_of_month = '(WEEK(%s,5) - WEEK(DATE_SUB(%s, INTERVAL DAYOFMONTH(%s)-1 DAY),5)+1)';
					$where .= ' AND ('. str_replace('%s', $comp, $week_of_month).' = '.str_replace('%s', $db->Quote($cdate), $week_of_month) .' AND ( MONTH('.$comp.') = '.'MONTH('.$db->Quote($cdate).') ) )';
				break;

				case '14' : // same week of year, IGNORE YEAR
					$week_start = (int) $params->get('week_start', 0);  // 0 is sunday, 5 is monday
					$where .= ' AND ( WEEK('.$comp.') = '.'WEEK('.$db->Quote($cdate).','.$week_start.') )';
				break;

				case '15' : // same month of year, IGNORE YEAR
					$where .= ' AND ( MONTH('.$comp.') = '.'MONTH('.$db->Quote($cdate).') )';
				break;

				case '16' : // same day of month, IGNORE MONTH, YEAR
					$where .= ' AND ( DAYOFMONTH('.$comp.') = '.'DAYOFMONTH('.$db->Quote($cdate).') )';
				break;

				case '17' : // [-3d,+3d] days of month, IGNORE  MONTH, YEAR
					$where .= ' AND ((DAYOFMONTH('.$db->Quote($cdate).')-3) <= DAYOFMONTH('.$comp.') AND DAYOFMONTH('.$comp.') <= (DAYOFMONTH('.$db->Quote($cdate).')+4) )';
				break;

				case '18' : // same week of month, IGNORE MONTH, YEAR
					$week_start = (int) $params->get('week_start', 0);  // 0 is sunday, 5 is monday
					$week_of_month = '(WEEK(%s,5) - WEEK(DATE_SUB(%s, INTERVAL DAYOFMONTH(%s)-1 DAY),5)+1)';
					$where .= ' AND ('. str_replace('%s', $comp, $week_of_month).' = '.str_replace('%s', $db->Quote($cdate), $week_of_month) .' )';
				break;
			}
		}



		/**
		 * EXTRA joins for special cases
		 */

		// EXTRA joins when comparing to custom date field
		$join_date = '';

		// Date SCOPE: dynamic behaviour, or static date behavior with (static) method != ALL(=1)
		if ($behaviour_dates || $method_dates !== 1)
		{
			if (($bdate || $edate || $behaviour_dates) && $date_type === 3)
			{
				if ($datecomp_field)
				{
					$join_date = ' LEFT JOIN #__flexicontent_fields_item_relations AS dfrel ON (i.id = dfrel.item_id AND dfrel.field_id = ' . $datecomp_field . ')';
				}
				else
				{
					echo '
						<div class="alert alert-warning">
							' . \Joomla\CMS\Language\Text::_("MOD_FLEXI_WARNING_DATES_SCOPE_INI") . '
						</div>';
					return;
				}
			}
		}


		// *****************************************************************************************************************************
		// Get orderby SQL CLAUSE ('ordering' is passed by reference but no frontend user override is used (we give empty 'request_var')
		// *****************************************************************************************************************************

		$orderby = flexicontent_db::buildItemOrderBy(
			$params,
			$ordering, $request_var='', $config_param = 'ordering',
			$item_tbl_alias = 'i', $relcat_tbl_alias = 'rel',
			$default_order = '', $default_order_dir = '', $sfx='', $support_2nd_lvl=true
		);
		//echo "<br/>" . print_r($ordering, true) ."<br/>";


		// EXTRA join of field used in custom ordering
		// NOTE: if (1st/2nd level) custom field id is not set, THEN 'field' ordering was changed to level's default, by the ORDER CLAUSE creating function
		$orderby_join = '';

		// Create JOIN for ordering items by a custom field (Level 1)
		if ('field' === $ordering[1])
		{
			$orderbycustomfieldid = (int) $params->get('orderbycustomfieldid', 0);
			$orderbycustomfieldint = (int) $params->get('orderbycustomfieldint', 0);

			if ($orderbycustomfieldint === 4)
			{
				$orderby_join .= '
					LEFT JOIN (
						SELECT rf.item_id, SUM(fdat.hits) AS file_hits
						FROM #__flexicontent_fields_item_relations AS rf
						LEFT JOIN #__flexicontent_files AS fdat ON fdat.id = rf.value
				 		WHERE rf.field_id='.$orderbycustomfieldid.'
				 		GROUP BY rf.item_id
				 	) AS dl ON dl.item_id = i.id';
			}
			else
			{
				$orderby_join .= ' LEFT JOIN #__flexicontent_fields_item_relations AS f ON f.item_id = i.id AND f.field_id='.$orderbycustomfieldid;
			}
		}

		// Create JOIN for ordering items by a custom field (Level 2)
		if ( 'field' == $ordering[2] ) {
			$orderbycustomfieldid_2nd = (int) $params->get('orderbycustomfieldid'.'_2nd', 0);
			$orderbycustomfieldint_2nd = (int) $params->get('orderbycustomfieldint'.'_2nd', 0);
			if ($orderbycustomfieldint_2nd==4) {
				$orderby_join .= '
					LEFT JOIN (
						SELECT f2.item_id, SUM(fdat2.hits) AS file_hits2
						FROM #__flexicontent_fields_item_relations AS f2
						LEFT JOIN #__flexicontent_files AS fdat2 ON fdat2.id = f2.value
				 		WHERE f2.field_id='.$orderbycustomfieldid_2nd.'
				 		GROUP BY f2.item_id
				 	) AS dl2 ON dl2.item_id = i.id';
			}
			else
			{
				$orderby_join .= ' LEFT JOIN #__flexicontent_fields_item_relations AS f2 ON f2.item_id = i.id AND f2.field_id='.$orderbycustomfieldid_2nd;
			}
		}

		// Create JOIN for ordering items by author's name
		if (in_array('author', $ordering) || in_array('rauthor', $ordering))
		{
			$orderby_join .= ' LEFT JOIN #__users AS u ON u.id = i.created_by';
		}


		/**
		 * Decide Select Sub-Clause and Join-Clause for comments
		 */

		$display_comments	= (int) $params->get('display_comments', 0);
		$display_comments_feat = (int) $params->get('display_comments_feat', 0);

		if ($display_comments_feat || $display_comments || in_array('commented', $ordering))
		{
			/**
			 * Currently this is implemented only for JComments
			 * No need to reset 'commented' ordering if jcomments is not installed, and neither
			 * print message, the ORDER CLAUSE creating function should have done this already
			 */
			$jcomments_exist = file_exists(JPATH_SITE.DS.'components'.DS.'com_jcomments'.DS.'jcomments.php');
		}

		// Decide to JOIN (or not) with comments TABLE, needed when displaying comments and/or when ordering by comments
		$add_comments = ($display_comments_feat || $display_comments || in_array('commented', $ordering)) && $jcomments_exist;

		// Additional select and joins for comments
		$select_comments     = $add_comments ? ', COUNT(DISTINCT com.id) AS comments_total' : '';
		$join_comments_type  = $ordering[1]=='commented' ? ' INNER JOIN' : ' LEFT JOIN';   // Do not require most commented for 2nd level ordering
		$join_comments       = $add_comments
			? $join_comments_type . ' #__jcomments AS com ON com.object_id = i.id AND com.object_group="com_flexicontent" AND com.published = "1"'
			: '' ;


		/**
		 * Decide Select Sub-Clause and Join-Clause for voting/rating
		 */

		$display_voting	= $params->get('display_voting');
		$display_voting_feat = $params->get('display_voting_feat');

		// Decide to JOIN (or not) with rating TABLE, needed when displaying ratings and/or when ordering by ratings
		$add_rated = ($canDisplayVoting && ($display_voting_feat || $display_voting)) || in_array('rated', $ordering);

		// Additional select and joins for ratings
		if ($add_rated)
		{
			$select_rated = ', cr.rating_sum as rating_sum, cr.rating_count as rating_count';

			$rating_join = null;
			$rating_col = flexicontent_db::buildRatingOrderingColumn($rating_join);

			if (in_array('rated', $ordering))
			{
				$select_rated .= ', ' . $rating_col;
			}

			// We will not exclude non-rated items by using INNER JOIN, since we now have configuration for not-yet rated items ... (e.g. 70%)
			$join_rated_type  = ' LEFT JOIN ';  // in_array('rated', $ordering) ? ' INNER JOIN' : ' LEFT JOIN';
			$join_rated       = $join_rated_type . $rating_join;
		}
		else
		{
			$select_rated = '';
			$join_rated = '';
		}


		/**
		 * Finally put together the query to retrieve the listed items
		 */

		/**
		 * Custom FIELD scope
		 */

		$where_field_filters = '';
		$join_field_filters = '';

		// ZERO 'behaviour' means statically selected records, but METHOD 1 is ALL records ... so NOTHING to do
		if (!$behaviour_filt && $method_filt === 1)
		{
		}

		elseif ($behaviour_filt === 0 || $behaviour_filt === 2)
		{
			$negate_op = $method_filt == 2 ? 'NOT' : '';

			// These field filters apply a STATIC filtering, regardless of current item being displayed.
			// Static Field Filters (These are a string that MAPs filter ID TO filter VALUES)
			$static_filters_data = FlexicontentFields::setFilterValues( $params, 'static_filters', $is_persistent=1, $set_method="array");
			$rangeOperand = static function ($value) use ($db) {
				$number = trim($value);
				// A complete numeric literal preserves numeric comparisons against the text column.
				return preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/D', $number)
					? $number
					: $db->quote($value);
			};

			// Dynamic Field Filters (THIS is filter IDs list)
			// These field filters apply a DYNAMIC filtering, that depend on current item being displayed. The items that have same value as currently displayed item will be included in the list.
			//$dynamic_filters = FlexicontentFields::setFilterValues( $params, 'dynamic_filters', $is_persistent=0);

			foreach ($static_filters_data as $filter_id => $filter_values)
			{
				$filter_id = (int) $filter_id;
				$relation_field_id = 0;  // Set if current Field is a relation / relation reverse field
				$ritem_field_id = 0;     // The field of items related via 'relation_field_id' to apply limitation

				// Check if we will apply limitation via relation field
				if (is_array($filter_values) && count($filter_values) === 1)
				{
					$ritem_field_id = key($filter_values);
					$ritem_field_id = is_int($ritem_field_id) && $ritem_field_id < 0
						? - $ritem_field_id
						: 0;
				}

				// Check existance of the relation field
				if ($ritem_field_id)
				{
					$is_relation = true;
					$filter_values = reset($filter_values);

					$_fields = FlexicontentFields::getFieldsByIds(array($filter_id));
					if (!empty($_fields))
					{
						$ri_field = reset($_fields);
						$ri_item = null;
						FlexicontentFields::loadFieldConfig($ri_field, $ri_item);
						$reverse_field_id = (int) $ri_field->parameters->get('reverse_field', 0);
						$is_relation = $reverse_field_id === 0;
						$relation_field_id = $reverse_field_id ?: $filter_id;
					}
				}

				// Table alias of 1st join with items-values-relation table
				$rel = 'rel' . $filter_id;
				$c = 'i';

				// Case 1: Require that filter values are in --Related / Reverse Related-- items of the returned items
				if ($relation_field_id)
				{
					// Find items that are directly / indirectly related via a RELATION / REVERSE RELATION field
					$match_rel_items = $is_relation
						? $c . '.id = ' . $rel . '.item_id'
						: $c . '.id = ' . $rel . '.value_integer';
					$join_field_filters .= ' JOIN #__flexicontent_fields_item_relations AS ' . $rel . ' ON ' . $match_rel_items . ' AND ' . $rel . '.field_id = ' . $relation_field_id;

					$val_tbl = $rel . '_ritems';
					$val_field_id = $ritem_field_id;

					// RELATED / REVERSE RELATED Items must have given values
					$val_on_items = $is_relation
						? $val_tbl . '.item_id = ' . $rel . '.value_integer'
						: $val_tbl . '.item_id = ' . $rel . '.item_id';
				}

				// Case 2: Require that filter values are in --returned-- items themselves
				else
				{
					$val_tbl = $rel;
					$val_field_id = $filter_id;

					// RETURNED Items must have given values
					$val_on_items = $val_tbl . '.item_id = ' . $c . '.id';
				}

				// Join with values table 'ON' the current filter field id and 'ON' the items at interest ... below we will add an extra 'ON' clause to limit to the given field values
				$join_field_filters .= ' JOIN #__flexicontent_fields_item_relations AS ' . $val_tbl . ' ON ' . $val_on_items . ' AND ' . $val_tbl . '.field_id = ' . $val_field_id;

				// Handle single-valued filter as multi-valued
				if ( !is_array($filter_values) )
				{
					$filter_values = array(0 => $filter_values);
				}

				// Single or Multi valued filter
				if ( isset($filter_values[0]) )
				{
					$in_values = array();
					foreach ($filter_values as $val) $in_values[] = $db->Quote( $val );   // Quote in case they are strings !!
					$join_field_filters .= ' AND '.$negate_op.' (' . $val_tbl . '.value IN ('.implode(',', $in_values).') ) ';
				}

				// Range value filter
				else
				{
					$range_min = $filter_values[1] ?? '';
					$range_max = $filter_values[2] ?? '';
					// Special case only one part of range provided ... must MATCH/INCLUDE empty values or NULL values ...
					$value_empty = $range_min === '' && $range_max !== '' ? ' OR ' . $val_tbl . '.value="" OR ' . $val_tbl . '.value IS NULL ' : '';

					if ($range_min !== '' || $range_max !== '')
					{
						$join_field_filters .= ' AND '.$negate_op.' ( 1 ';
						if ($range_min !== '') $join_field_filters .= ' AND (' . $val_tbl . '.value >= ' . $rangeOperand($range_min) . ') ';
						if ($range_max !== '') $join_field_filters .= ' AND (' . $val_tbl . '.value <= ' . $rangeOperand($range_max) . $value_empty . ') ';
						$join_field_filters .= ' )';
					}
				}
			}
			//echo $join_field_filters;
		}

		if ($behaviour_filt==1 || $behaviour_filt==2)
		{
			// Check if current view is not item view ... , nothing to display
			if (!$isflexi_itemview)
			{
				return;
			}

			// 1. Get ids of dynamic filters
			$_dynamic_filter_ids = FLEXIUtilities::paramToArray($dynamic_filters, "/[\s]*,[\s]*/", "intval");
			$dynamic_filter_ids = array();
			foreach($_dynamic_filter_ids as $dynamic_filter_id)
			{
				if ($dynamic_filter_id) $dynamic_filter_ids[] = $dynamic_filter_id;
			}

			if (empty($dynamic_filter_ids))
			{
				echo "Please enter at least 1 field ID (integer) in Custom field filtering SCOPE, or set behaviour to static";
			}

			else
			{
				// 2. Get values of dynamic filters
				$where2 = (count($dynamic_filter_ids) > 1) ? ' AND field_id IN ('.implode(',', $dynamic_filter_ids).')' : ' AND field_id = '.$dynamic_filter_ids[0];

				// select the item ids related to current item via the relation fields
				$query2 = 'SELECT DISTINCT value, field_id'
					. ' FROM #__flexicontent_fields_item_relations'
					. ' WHERE item_id = '.(int) $id
					. $where2;
				$curritem_vals = $db->setQuery($query2)->loadObjectList();

				// 3. Group values by field
				$_vals = array();
				foreach ($curritem_vals as $v)
				{
					$_vals[$v->field_id][] = $v->value;
				}

				foreach ($dynamic_filter_ids as $filter_id)
				{
					// Handle non-existent value by requiring that matching item do not have a value for this field either
					if (!isset($_vals[$filter_id]))
					{
						$where_field_filters .= ' AND reldyn'.$filter_id.'.value IS NULL';
					}

					// Single or Multi valued filter , handle by requiring ANY value
					else
					{
						$in_values = array();
						foreach ($_vals[$filter_id] as $v) $in_values[] = $db->Quote( $v );
						$where_field_filters .= ' AND reldyn'.$filter_id.'.value IN ('.implode(',', $in_values).') ' ."\n";
					}

					$join_field_filters .= ' JOIN #__flexicontent_fields_item_relations AS reldyn'.$filter_id.' ON reldyn'.$filter_id.'.item_id=i.id AND reldyn'.$filter_id.'.field_id = ' . $filter_id ."\n";
				}
				//echo "<pre>"."\n\n".$join_field_filters ."\n\n".$where_field_filters."</pre>";
			}
		}


		/**
		 * Create query to get item ids
		 */

		// With "show found items" the total of the list is a column of the list: COUNT(*) OVER(), counted after GROUP BY.
		// One statement instead of SQL_CALC_FOUND_ROWS + FOUND_ROWS(), which MySQL 8.0.17+ deprecates
		// An item with several published categories still contributes one ID.
		// Retain the joins for per-category results, custom joins and category ordering.
		$single = !$apply_config_per_category && !$joinaccess && !$join_favs && !$join_date
			&& !$orderby_join && !$join_field_filters && !in_array('commented', $ordering)
			&& !in_array('rated', $ordering) && !preg_match('/\b(?:rel|c)\./i', $orderby . $where . $where_field_filters);
		$categoryJoin = ' JOIN #__categories AS c ON c.id = rel.catid';
		$idWhere = $where . ($single
			? ' AND EXISTS (SELECT 1 FROM #__flexicontent_cats_item_relations AS rel'
				. $categoryJoin . ' WHERE rel.itemid = i.id AND ' . $categoryCondition . ')'
			: ' AND ' . $categoryCondition);

		$idOrder = (!$behaviour_items && $method_items == 3 && $items_use_order ? ' ORDER BY FIELD(i.id, '. $items .')' : self::stableOrderBy($orderby));
		$idFrom = ' FROM #__flexicontent_items_tmp AS i'
			. ' JOIN #__flexicontent_items_ext AS ie on ie.item_id = i.id'
			. ' JOIN #__flexicontent_types AS ty on ie.type_id = ty.id'
			. ($single ? '' : ' JOIN #__flexicontent_cats_item_relations AS rel ON rel.itemid = i.id' . $categoryJoin)
			. ' JOIN #__categories AS mc ON mc.id = i.catid'
			. $joinaccess
			. $join_favs
			. $join_date
			. (in_array('commented', $ordering) ? $join_comments : '')
			. (in_array('rated', $ordering) ? $join_rated : '')
			. $orderby_join
			. $join_field_filters
			. $idWhere .' '. ($apply_config_per_category ? '__CID_WHERE__' : '')
			. $where_field_filters;


		/**
		 * Create query to get item data
		 */

		// Keep all assignments in itemcats, but choose links from the expanded module scope.
		$linkCats = array();
		$menuCat = 0;
		if (!$behaviour_cat && $method_cat === 3 && !$link_via_main && !empty($catids_arr))
		{
			$levels = $user->getAuthorisedViewLevels();
			foreach ($catids_arr as $id)
			{
				$cat = $globalcats[$id] ?? null;
				if ($cat && (int) $cat->published === 1 && in_array($cat->access, $levels))
				{
					$linkCats[$id] = $cat->slug;
				}
			}
			ksort($linkCats, SORT_NUMERIC);
			if ($forced = (int) $params->get('forced_itemid'))
			{
				$menu = $app->getMenu()->getItem($forced);
				$menuCat = (int) ($menu->query['cid'] ?? 0);
			}
		}
		$items_query_data 	= 'SELECT '
			. ' i.*, ie.*, ty.name AS typename'
			. $select_comments
			. $select_rated
			. ', mc.title AS maincat_title, mc.alias AS maincat_alias'   // Main category data
			. ', CASE WHEN CHAR_LENGTH(i.alias) THEN CONCAT_WS(\':\', i.id, i.alias) ELSE i.id END as slug'
			. ', CASE WHEN CHAR_LENGTH(mc.alias) THEN CONCAT_WS(\':\', mc.id, mc.alias) ELSE mc.id END as categoryslug'
			. ', GROUP_CONCAT(rel.catid SEPARATOR ",") as itemcats'
			. ' FROM #__content AS i'
			. ' JOIN #__flexicontent_items_ext AS ie on ie.item_id = i.id'
			. ' JOIN #__flexicontent_types AS ty on ie.type_id = ty.id'
			. ' JOIN #__flexicontent_cats_item_relations AS rel ON rel.itemid = i.id'
			. ' JOIN #__categories AS  c ON  c.id = rel.catid'
			. ' JOIN #__categories AS mc ON mc.id = i.catid'
			. $joinaccess
			. $join_favs
			. $join_date
			. $join_comments
			. $join_rated
			. $orderby_join
			. ' WHERE i.id IN (__content__)'
			. ' GROUP BY i.id'
			;


		/**
		 * Fetch the item IDs and load the selected items in batches
		 */

		if (!isset($multiquery_cats))
		{
			$multiquery_cats = array(0 => '');
		}

		// Keep the individual queries for random order, joined sort keys and older databases.
		$_microtime = microtime(1);
		if (count($multiquery_cats) > 1 && $count >= 0 && !$orderby_join
			&& trim($idOrder) !== '' && stripos($idOrder, 'RAND(') === false
			&& !array_intersect(['rated', 'commented', 'field'], $ordering)
			&& self::useCategoryRanking($db))
		{
			$idsByCategory = self::categoryPageIds($db, array_keys($multiquery_cats), $idFrom, $idOrder, $offset_items, $count, $totals,
				$joinaccess || $join_favs || $join_date || $join_field_filters);
		}
		else
		{
			$items_query = 'SELECT i.id'
				. (in_array('commented', $ordering) ? $select_comments : '')
				. (in_array('rated', $ordering) ? $select_rated : '')
				. ($totals !== null ? ', COUNT(*) OVER() AS fc_list_total' : '')
				. $idFrom
				. ($single ? '' : ' GROUP BY i.id')
				. $idOrder;

			$idsByCategory = [];
			foreach ($multiquery_cats as $catid => $cat_where)
			{
				$per_cat_query = str_replace('__CID_WHERE__', $cat_where, $items_query);
				$db->setQuery($per_cat_query, $offset_items, $count ? $count : 1);
				$rows = $db->loadObjectList();
				$idsByCategory[$catid] = $count ? array_column($rows, 'id') : [];

				if ($totals !== null)
				{
					// No row to read it from: only an offset after the last item still needs the total
					$totals[$catid] = $rows
						? $rows[0]->fc_list_total
						: ($offset_items ? $db->setQuery('SELECT COUNT(*) FROM (' . $per_cat_query . ') AS fc_list')->loadResult() : 0);
				}
			}
		}
		@ $mod_fc_run_times['query_items'] += microtime(1) - $_microtime;

		// Load shared items once, then clone before applying each category's link choice.
		$unique = [];
		foreach ($idsByCategory as $content)
		{
			foreach ($content as $id) $unique[$id] = (int) $id;
		}

		$_microtime = microtime(1);
		$_rows = [];
		foreach (array_chunk($unique, 500) as $batch)
		{
			$sql = str_replace('__content__', implode(',', $batch), $items_query_data);
			$_rows += $db->setQuery($sql)->loadObjectList('item_id');
		}
		if ($_rows) flexicontent_db::getOriginalContentItemids($_rows);
		@ $mod_fc_run_times['query_items_sec'] += microtime(1) - $_microtime;

		$cat_items_arr = [];
		foreach ($idsByCategory as $catid => $content)
		{
			$rows = array();

			foreach ($content as $_id)
			{
				if (!isset($_rows[$_id])) continue;
				$row = count($idsByCategory) > 1 ? clone $_rows[$_id] : $_rows[$_id];
				if ($linkCats)
				{
					// Prefer the current block, an in-scope main category, the forced menu
					// category and finally the lowest eligible id, in that order.
					$choices = array_intersect_key($linkCats, array_flip(explode(',', $row->itemcats)));
					if ($choices)
					{
						$row->categoryslug = $choices[$catid] ?? $choices[$row->catid] ?? $choices[$menuCat] ?? reset($choices);
					}
				}
				$rows[] = $row;
			}

			$cat_items_arr[$catid] = $rows;
		}

		return $cat_items_arr;
	}


	/*
	 * Find which categories will be shown, retrieve their data and return them
	 */
	public static function getCategoryData($params)
	{
		if (!$params->get('apply_config_per_category', 0)) return false;

		$db   = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
		$app  = \Joomla\CMS\Factory::getApplication();

		$jinput  = $app->input;
		$option  = $jinput->get('option', '', 'cmd');
		$view    = $jinput->get('view', '', 'cmd');

		$currcat_custom_display = $params->get('currcat_custom_display', 0);
		$currcat_source = $params->get('currcat_source', 0);  // 0 item view, 1 category view, 2 both

		$id   = $jinput->get('id', 0, 'int');   // id of current item
		$cid  = $jinput->get(($option == 'com_content' ? 'id' : 'cid'), 0, 'int');   // current category ID or category ID of current item

		$is_content_ext   = $option == 'com_flexicontent' || $option == 'com_content';
		$isflexi_itemview = $is_content_ext && ($view == 'item' || $view == 'article') && $id;
		$isflexi_catview  = $is_content_ext && $view == 'category' && $cid;

		$currcat_valid_case =
			($currcat_source==2 && ($isflexi_itemview || $isflexi_catview))
			|| ($currcat_source==0 && $isflexi_itemview)
			|| ($currcat_source==1 && $isflexi_catview);

		if ($currcat_custom_display && $currcat_valid_case)
		{
			$catconf = new stdClass();

			$catconf->orderby = '';
			$catconf->fallback_maincat  = $params->get('currcat_fallback_maincat', 0);
			$catconf->showtitle  = $params->get('currcat_showtitle', 0);
			$catconf->showdescr  = $params->get('currcat_showdescr', 0);
			$catconf->do_cutdescr= (int) $params->get('currcat_do_cutdescr', 1);
			$catconf->cuttitle   = (int) $params->get('currcat_cuttitle', 40);
			$catconf->cutdescr   = (int) $params->get('currcat_cutdescr', 200);
			$catconf->link_title = $params->get('currcat_link_title');

			$catconf->show_image 		= $params->get('currcat_show_image');
			$catconf->image_source	= $params->get('currcat_image_source');
			$catconf->link_image		= $params->get('currcat_link_image');
			$catconf->image_width		= (int) $params->get('currcat_image_width', 80);
			$catconf->image_height	= (int) $params->get('currcat_image_height', 80);
			$catconf->image_method	= (int) $params->get('currcat_image_method', 1);
			$catconf->show_default_image = (int) $params->get('currcat_show_default_image', 0);  // parameter not added yet
			$catconf->readmore	= (int) $params->get('currcat_currcat_readmore', 1);

			if ($isflexi_itemview && $catconf->fallback_maincat && !$cid && $id)
			{
				$query = 'SELECT catid FROM #__content WHERE id = ' . $id;
				$cid = $db->setQuery($query)->loadResult();
			}
			if ($cid) $cids = array($cid);
		}

		if (empty($cids))
		{
			$catconf = new stdClass();

			// Check if using a dynamic set of categories, that was decided by getItems()
			$dynamic_cids = $params->get('dynamic_catids', false);
			$static_cids  = $params->get('catids', array());

			$cids = $dynamic_cids && is_string($dynamic_cids) ? @unserialize($dynamic_cids, array('allowed_classes' => false)) : $static_cids;

			$catconf->orderby    = $params->get('cats_orderby', 'alpha');
			$catconf->showtitle  = $params->get('cats_showtitle', 0);
			$catconf->showdescr  = $params->get('cats_showdescr', 0);
			$catconf->do_cutdescr= (int) $params->get('cats_do_cutdescr', 1);
			$catconf->cuttitle   = (int) $params->get('cats_cuttitle', 40);
			$catconf->cutdescr   = (int) $params->get('cats_cutdescr', 200);
			$catconf->link_title = $params->get('cats_link_title');

			$catconf->show_image 		= $params->get('cats_show_image');
			$catconf->image_source	= $params->get('cats_image_source');
			$catconf->link_image		= $params->get('cats_link_image');
			$catconf->image_width 	= (int) $params->get('cats_image_width', 80);
			$catconf->image_height 	= (int) $params->get('cats_image_height', 80);
			$catconf->image_method 	= (int) $params->get('cats_image_method', 1);
			$catconf->show_default_image = (int) $params->get('cats_show_default_image', 0);  // parameter not added yet
			$catconf->readmore	= (int) $params->get('cats_readmore', 1);
		}

		$cids = self::integerList($cids ?? array());
		if (!$cids)
		{
			return false;
		}

		// initialize variables
		$orderby = '';
		if ($catconf->orderby) $orderby = flexicontent_db::buildCatOrderBy(
			$params, $catconf->orderby, $request_var='', $config_param='',
			$cat_tbl_alias = 'c', $user_tbl_alias = 'u', $default_order = '', $default_order_dir = ''
		);
		$query = 'SELECT c.id, c.title, c.description, c.params '
			. ', CASE WHEN CHAR_LENGTH(c.alias) THEN CONCAT_WS(\':\', c.id, c.alias) ELSE c.id END as categoryslug'
			. ' FROM #__categories AS c'
			. ' LEFT JOIN #__users AS u ON u.id = c.created_user_id'
			. ' WHERE c.id IN (' . implode(',', $cids) . ')'
			. ' AND c.published = 1'
			. ($params->get('show_noauth', 0) ? '' : ' AND c.access IN (' . implode(',', array_map('intval', \Joomla\CMS\Factory::getApplication()->getIdentity()->getAuthorisedViewLevels())) . ')')
			. $orderby
			;
		$catdata_arr = $db->setQuery($query)->loadObjectList('id');

		if (!$catdata_arr)
		{
			return false;
		}

		$joomla_image_path = $app->get('image_path',  FLEXI_J16GE ? '' : 'images'.DS.'stories' );
		foreach ($catdata_arr as $i => $catdata)
		{
			$catdata->params = new \Joomla\Registry\Registry($catdata->params);

			// Category Title
			$catdata->title = flexicontent_html::striptagsandcut($catdata->title, $catconf->cuttitle);
			$catdata->showtitle = $catconf->showtitle;

			// Category image
			$catdata->image = FLEXI_J16GE ? $catdata->params->get('image') : $catdata->image;
			$catimage = "";

			if ($catconf->show_image)
			{
				$catdata->introtext = & $catdata->description;
				$catdata->fulltext = "";

				if ($catconf->image_source && $catdata->image && file_exists(JPATH_SITE .DS. $joomla_image_path .DS. $catdata->image))
				{
					$src = \Joomla\CMS\Uri\Uri::base(true)."/".$joomla_image_path."/".$catdata->image;

					$catimage = flexicontent_images::phpThumbURL(array(
						'src' => $src,
						'w'   => $catconf->image_width,
						'h'   => $catconf->image_height,
						'aoe' => 1,
						'q'   => 95,
						'zc'  => $catconf->image_method ?: '',
						'f'   => flexicontent_images::phpThumbFormat($src),
					));
				}
				elseif ($catconf->image_source!=1 && $src = flexicontent_html::extractimagesrc($catdata))
				{
					$catimage = flexicontent_images::phpThumbURL(array(
						'src' => $src,
						'w'   => $catconf->image_width,
						'h'   => $catconf->image_height,
						'aoe' => 1,
						'q'   => 95,
						'zc'  => $catconf->image_method ?: '',
						'f'   => flexicontent_images::phpThumbFormat($src),
					));
				}

				$catdata->image = $catimage;
			}

			// Category Description
			if (!$catconf->showdescr)
			{
				unset($catdata->description);
			}
			elseif ($catconf->do_cutdescr)
			{
				$catdata->description = flexicontent_html::striptagsandcut($catdata->description, $catconf->cutdescr);
			}
			// else do not strip / cut description

			// Category Links (title and image links)
			if ($catconf->link_title || $catconf->link_image || $catconf->readmore)
			{
				$catlink = \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getCategoryRoute($catdata->categoryslug));
				$catdata->titlelink = $catlink;
				$catdata->imagelink = $catlink;
			}

			$catdata->conf = $catconf;
		}

		return $catdata_arr;
	}


	/*
	 * Verify parameters, altering them if needed
	 */
	public static function verifyParams($params)
	{
		// Hide only the recent favourites section, including its scripts and empty-list placeholder.
		if ($params->get('display_favlist', 0) && !FlexicontentFields::favouritesEnabled())
		{
			$params->set('display_favlist', 0);
		}

		// Calculate menu itemid for item links
		$app    = \Joomla\CMS\Factory::getApplication();
		$jinput = $app->input;
		$menus  = $app->getMenu();

		$itemid_force = (int) $params->get('itemid_force');
		if ($itemid_force === 1)
		{
			$Itemid					= $jinput->get('Itemid', 0, 'int');
			$menu						= $menus->getItem($Itemid);
			$component			= !empty($menu->query['option']) ? $menu->query['option'] : '';
			$forced_itemid	= $component=="com_flexicontent" ? $Itemid : 0;
		}
		elseif ($itemid_force === 2)
		{
			$itemid_force_value	= (int) $params->get('itemid_force_value', 0);
			$menu								= $menus->getItem($itemid_force_value);
			$component					= !empty($menu->query['option']) ? $menu->query['option'] : '';
			$forced_itemid			= $component=="com_flexicontent" ? $itemid_force_value : 0;
		}
		else
		{
			$forced_itemid = 0;
		}

		$params->set('forced_itemid', $forced_itemid);

		// Disable output of comments if comments component not installed
		if (!file_exists(JPATH_SITE.DS.'components'.DS.'com_jcomments'.DS.'jcomments.php'))
		{
			$params->set('display_comments', 0);
			$params->set('display_comments_feat', 0);
		}
	}


	/*
	 * Retrieve comments for given items, item array has the structure: items[catid][ordername][]
	 */
	public static function getComments($params, &$items)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);

		$list_comments = $params->get('list_comments');
		$list_comments_feat = $params->get('list_comments_feat');
		if (!$list_comments && !$list_comments_feat) return array();

		$item_ids = array();
		foreach ($items as $catid => $cat_items)
		{
			foreach ($cat_items as $ord => $ord_items)
			{
				if ($list_comments)
				{
					foreach ($ord_items['standard'] as $item)
					{
						$item_ids[] = $item->id;
					}
				}

				if ($list_comments_feat)
				{
					foreach ($ord_items['featured'] as $item)
					{
						$item_ids[] = $item->id;
					}
				}
			}
		}

		if (empty($item_ids)) return array();

		// Get comment ids ordered
		$query = 'SELECT id FROM #__jcomments AS com '
			.' WHERE com.object_id IN (' . implode(',', $item_ids) .') AND com.object_group="com_flexicontent" AND com.published="1"'
			.' ORDER BY com.object_id, com.date DESC';
		$comment_ids = $db->setQuery($query)->loadColumn(0);

		// Get comments data
		$query = 'SELECT * FROM #__jcomments AS com '
			.' WHERE com.id IN (' . implode(',', $comment_ids) .')';
		$_comments = $db->setQuery($query)->loadObjectList('id');

		// Order comments and return them, indexing them at first level by item ID
		$comments = array();

		foreach ($comment_ids as $_id)
		{
			$comment = $_comments[$_id];
			$comments[$comment->object_id][] = $comment;
		}

		return $comments;
	}


	public static function loadBuilderLayoutAssets($module, $params, $layout_name, $css_prefix)
	{
		/**
		 * This will compile CSS from LESS, if not done already
		 */
		$location   = '/modules/mod_flexicontent/builder/';
		$css_file   = 'css/' . $layout_name . '_' . $module->id . '.css';

		require_once JPATH_SITE . '/components/com_flexicontent/helpers/html/fclayoutbuilder.php';
		\JHtmlFclayoutbuilder::createCss(
			$module,
			$params,
			$config = (object) array(
				'location'    => $location,
				'css_prefix'  => $css_prefix,
				'layout_name' => $layout_name,
			)
		);

		/**
		 * Load CSS / JS files
		 */
		flexicontent_html::loadframework('grapesjs_view');

		$wa = \Joomla\CMS\Factory::getApplication()->getDocument()->getWebAssetManager();
		if (!defined('FLEXI_NO_SITE_ASSETS')) $wa->registerAndUseStyle(
			'mod_flexicontent.builder.' . $module->id,
			ltrim($location . $css_file, '/'),
			array('version' => $params->get($layout_name . '_hash'))
		);
	}
}

<?php
/**
 * @package FLEXIcontent
 * @copyright (C) 2009-2021 Emmanuel Danan, Georgios Papadakis, Yannick Berges
 * @author Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @license GNU/GPL v2
 */

defined( '_JEXEC' ) or die( 'Restricted access' );

use Joomla\CMS\Factory;
// first define the template name
if (!defined('FLEXI_NO_SITE_ASSETS')) \Joomla\CMS\HTML\HTMLHelper::_('bootstrap.popover', '.hasTooltip', array('trigger' => 'click hover'));
$tmpl = $this->tmpl;
$app  = Factory::getApplication();
$user = $app->getIdentity();

$wa = $app->getDocument()->getWebAssetManager();

$readon_type  = (int) $this->params->get('readon_type', 0);
$readon_image = $this->params->get('readon_image', '');
$readon_class = $this->params->get('readon_class', 'btn btn-default');
$use_lazy_loading = (int) $this->params->get('use_lazy_loading', 1);
$lazy_loading = $use_lazy_loading ? ' loading="lazy" decoding="async" ' : '';

// Adding WebP support : define breakpoints for responsive srcset generation via phpThumb (if raw_src is available)
// Format : 'viewport_width' => 'image_width_for_that_viewport'
$_fc_cat_breakpoints = [480 => 480, 768 => 768]; // desktop = $img_w (taille configurée)
$GLOBALS['_fc_cat_breakpoints'] = $_fc_cat_breakpoints; // expose to fc_cat_make_picture() (file may be included inside a method scope)

// Helper : encode une URL pour usage dans srcset (préserve %20 pour les espaces, évite double-encodage)
if (!function_exists('fc_cat_srcset_url')) {
	function fc_cat_srcset_url($url) {
		if (!$url) return '';
		$decoded = rawurldecode($url);
		$parts   = parse_url($decoded);
		$path    = implode('/', array_map('rawurlencode', explode('/', $parts['path'] ?? '')));
		// Chemin relatif (pas de scheme ni host) : retourner juste le path encodé
		if (empty($parts['scheme']) && empty($parts['host'])) {
			return $path ?: $url;
		}
		$encoded = $parts['scheme'] . '://' . $parts['host'] . $path
			. (isset($parts['query']) ? '?' . $parts['query'] : '');
		return $encoded ?: $url;
	}
}

// Helper : génère un <picture> depuis les thumbs pré-générés par FC (small/medium/large/original)
// $urls     = ['small'=>url, 'medium'=>url, 'large'=>url]  (pré-chargés depuis FC)
// $main_url = URL absolue du thumb de la taille demandée
// Pas de phpThumb — srcset multi-tailles, WebP si dispo, espaces encodés proprement
if (!function_exists('fc_cat_make_picture_from_thumbs')) {
	function fc_cat_make_picture_from_thumbs($urls, $size, $main_url, $alt, $style, $lazy_loading, $display_w, $display_h, $use_webp = false) {
		if (!$main_url) {
			// Pas d'URL principale → img simple depuis $urls si disponible
			$main_url = $urls[$size] ?? reset($urls) ?: '';
		}
		if (!$main_url) return '';

		$size_order  = ['small', 'medium', 'large'];

		// Construire le chemin filesystem depuis un chemin relatif ou une URL absolue
		// JPATH_SITE = /home/.../realestate/demoj4
		// URL FC     = /realestate/demoj4/images/... → strip du base_path avant concat
		$_url_to_fs = function($url) {
			if (!$url) return '';
			$host = parse_url($url, PHP_URL_HOST);
			if ($host && strcasecmp($host, (string) parse_url(\Joomla\CMS\Uri\Uri::root(), PHP_URL_HOST)) !== 0) return '';

			$decoded   = rawurldecode($url);
			$base_path = \Joomla\CMS\Uri\Uri::root(true); // ex: /realestate/demoj4
			// Extraire le path de l'URL (gère http:// et chemins relatifs)
			if (preg_match('#^https?://#i', $decoded)) {
				$path = parse_url($decoded, PHP_URL_PATH) ?? '';
			} else {
				$path = $decoded;
			}
			// Retirer le base_path du début du path web
			// ex: /realestate/demoj4/images/... → /images/...
			if ($base_path && $base_path !== '/' && strpos($path, $base_path) === 0) {
				$path = substr($path, strlen($base_path));
			}
			return JPATH_SITE . '/' . ltrim($path, '/');
		};

		$main_fs      = $_url_to_fs($main_url);
		$_src_is_webp = (strtolower(pathinfo($main_url, PATHINFO_EXTENSION)) === 'webp');
		$size_attrs   = ($display_w ? ' width="'.(int)$display_w.'"' : '') . ($display_h ? ' height="'.(int)$display_h.'"' : '');

		// Si le fichier n'existe pas sur le disque → img directe sans vérification
		// (cas d'image sur CDN ou chemin non standard)
		$main_exists = file_exists($main_fs);

		$srcset_img  = [];
		$srcset_webp = [];
		$fallback_url = $main_url;

		$target_idx = array_search($size, $size_order);
		$is_single  = ($size === 'original' || $target_idx === false || empty($urls));

		if ($is_single) {
			$dw = $display_w ?: 1200;
			$srcset_img[]  = fc_cat_srcset_url($main_url) . ' ' . $dw . 'w';
			if ($use_webp && !$_src_is_webp && $main_exists) {
				$webp_fs  = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $main_fs);
				$webp_url = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $main_url);
				if (($webp_dimensions = @getimagesize($webp_fs)) !== false) {
					if ($webp_dimensions && $webp_dimensions[0]) {
						$srcset_webp[(int) $webp_dimensions[0]] = fc_cat_srcset_url($webp_url) . ' ' . (int) $webp_dimensions[0] . 'w';
					}
				}
			}
		} else {
			foreach ($size_order as $idx => $s) {
				if ($idx > $target_idx) continue;
				$s_url = ($idx === $target_idx) ? $main_url : ($urls[$s] ?? '');
				if (!$s_url) continue;
				$s_fs  = $_url_to_fs($s_url);
				if (!$s_fs) continue;
				$dimensions = @getimagesize($s_fs);
				if (!$dimensions || !$dimensions[0]) continue;
				$w = (int) $dimensions[0];


				if ($idx < $target_idx) {
					$srcset_img[$w] = fc_cat_srcset_url($s_url) . ' ' . $w . 'w';
					if ($use_webp && !$_src_is_webp) {
						$webp_fs  = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $s_fs);
						$webp_url = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $s_url);
						if (($webp_dimensions = @getimagesize($webp_fs)) !== false) {
							if ($webp_dimensions && $webp_dimensions[0]) {
								$srcset_webp[(int) $webp_dimensions[0]] = fc_cat_srcset_url($webp_url) . ' ' . (int) $webp_dimensions[0] . 'w';
							}
						}
					}
				} else {
					$fallback_url  = $main_url;
					$srcset_img[$w] = fc_cat_srcset_url($main_url) . ' ' . $w . 'w';
					if ($use_webp && !$_src_is_webp && $main_exists) {
						$webp_fs  = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $main_fs);
						$webp_url = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $main_url);
						if (($webp_dimensions = @getimagesize($webp_fs)) !== false) {
							if ($webp_dimensions && $webp_dimensions[0]) {
								$srcset_webp[(int) $webp_dimensions[0]] = fc_cat_srcset_url($webp_url) . ' ' . (int) $webp_dimensions[0] . 'w';
							}
						}
					}
				}
			}
		}

		// Toujours générer au moins l'img de base
		if (empty($srcset_img)) {
			$srcset_img[]  = fc_cat_srcset_url($main_url) . ' ' . ($display_w ?: 800) . 'w';
		}

		// Lazy images can use their actual CSS layout width; eager images need a safe fallback.
		$sizes_str = strpos($lazy_loading, 'loading="lazy"') !== false ? 'auto, 100vw' : '100vw';
		$has_srcset = count($srcset_img) > 1;

		$img_tag = '<img style="' . $style . '" src="' . fc_cat_srcset_url($fallback_url) . '" alt="' . $alt . '"' . $size_attrs
			. ($has_srcset ? ' srcset="' . implode(', ', $srcset_img) . '"' : '')
			. ($has_srcset ? ' sizes="' . $sizes_str . '"' : '')
			. ' ' . $lazy_loading . ' />';

		$html = '<picture>';
		if (!empty($srcset_webp)) {
			$html .= '<source type="image/webp"' . (count($srcset_webp) > 1 ? ' sizes="' . $sizes_str . '"' : '') . ' srcset="' . implode(', ', $srcset_webp) . '">';
		}
		$html .= $img_tag . '</picture>';
		return $html;
	}
}

// Helper : generate <picture> tag with WebP support and responsive srcset (if raw_src is available)
if (!function_exists('fc_cat_make_picture')) {
	function fc_cat_make_picture($src_webp, $src, $alt, $style, $lazy_loading, $img_w = 0, $img_h = 0, $use_webp = 1, $raw_src = '', $base_url = '') {
		global $_fc_cat_breakpoints;
		if (empty($_fc_cat_breakpoints)) $_fc_cat_breakpoints = [480 => 480, 768 => 768];
		// Encoder les espaces dans les URLs (noms de fichiers avec espaces) + décoder &amp; pour srcset
		$src      = str_replace([' ', '&amp;'], ['%20', '&'], $src);
		$src_webp = str_replace([' ', '&amp;'], ['%20', '&'], $src_webp);
		// $raw_src is passed to phpThumb as given: flexicontent_images::phpThumbURL() encodes it

		// Reserve the space of the bundled fallback without resizing custom images.
		if (!$img_w && !$img_h && !$raw_src && ($src === 'components/com_flexicontent/assets/images/image.png' || $src === '/components/com_flexicontent/assets/images/image.png')) {
			$img_w = 230;
			$img_h = 232;
		}

		$size_attrs = '';
		if ($img_w) $size_attrs .= ' width="' . (int)$img_w . '"';
		if ($img_h) $size_attrs .= ' height="' . (int)$img_h . '"';

		// f raw_src is available, we can generate srcset for responsive images and WebP support via phpThumb
		if ($raw_src && $img_w) {
			$ratio      = ($img_w > 0 && $img_h > 0) ? ($img_h / $img_w) : 0;
			// Signed phpThumb URL (HTML escaped, valid inside src and srcset attributes)
			$phpthumb   = function ($w, $h, $f) use ($base_url, $raw_src) {
				return flexicontent_images::phpThumbURL(['src' => $base_url . $raw_src, 'w' => $w, 'h' => $h ?: '', 'aoe' => 1, 'q' => 95, 'zc' => 1, 'f' => $f]);
			};
			$srcset_webp = $srcset_jpeg = $sizes_parts = [];

			foreach ($_fc_cat_breakpoints as $vp => $lw) {
				$lh = $ratio > 0 ? (int) round($lw * $ratio) : 0;
				if ($use_webp) $srcset_webp[] = $phpthumb($lw, $lh, 'webp') . ' ' . $lw . 'w';
				$srcset_jpeg[]  = $phpthumb($lw, $lh, 'jpg') . ' ' . $lw . 'w';
				$sizes_parts[]  = '(max-width:' . $vp . 'px) ' . $lw . 'px';
			}
			// Desktop
			$dw = (int) $img_w; $dh = $ratio > 0 ? (int) round($dw * $ratio) : 0;
			if ($use_webp) $srcset_webp[] = $phpthumb($dw, $dh, 'webp') . ' ' . $dw . 'w';
			$srcset_jpeg[]  = $phpthumb($dw, $dh, 'jpg') . ' ' . $dw . 'w';
			$sizes_parts[]  = $dw . 'px';

			$sizes_str    = implode(', ', $sizes_parts);
			$fallback_jpeg = $phpthumb($dw, $dh, 'jpg');
			$img_tag      = '<img style="' . $style . '" src="' . $fallback_jpeg . '" alt="' . $alt . '" ' . $size_attrs . ' sizes="' . $sizes_str . '" srcset="' . implode(', ', $srcset_jpeg) . '" ' . $lazy_loading . ' />';

			$webp_source = $use_webp && $srcset_webp
				? '<source type="image/webp" sizes="' . $sizes_str . '" srcset="' . implode(', ', $srcset_webp) . '">'
				: '';

			// Pas de <source type="image/jpeg"> : le <img> avec srcset joue ce rôle de fallback
			return '<picture>' . $webp_source . $img_tag . '</picture>';
		}

		// Fallback to simple <img> tag with WebP support if available
		$img_tag = '<img style="' . $style . '" src="' . $src . '" alt="' . $alt . '" ' . $size_attrs . ' ' . $lazy_loading . ' />';
		if ($src_webp && $use_webp) {
			return '<picture>'
				. '<source srcset="' . $src_webp . '" type="image/webp">'
				. $img_tag
				. '</picture>';
		}
		return $img_tag;
	}
}


if ($readon_type && $readon_image && file_exists(\Joomla\Filesystem\Path::clean(JPATH_SITE . DS . $readon_image)))
{
	$readon_image = \Joomla\CMS\Uri\Uri::base(true) . '/' . $readon_image;
}
$readon_type = !$readon_image ? 0 : $readon_type;

// standard
$display_date 		= $this->params->get('display_date');
$display_text 		= $this->params->get('display_text');
$display_hits			= $this->params->get('display_hits');
$display_voting		= $this->params->get('display_voting');
$display_comments	= $this->params->get('display_comments');
$force_content_height_stan	= $this->params->get('content_height_fit_stan', 0);
$force_content_height_feat	= $this->params->get('content_height_fit_feat', 0);

// featured
$display_date_feat		= $this->params->get('display_date_feat');
$display_text_feat 		= $this->params->get('display_text_feat');
$display_hits_feat 		= $this->params->get('display_hits_feat');
$display_voting_feat	= $this->params->get('display_voting_feat');
$display_comments_feat= $this->params->get('display_comments_feat');

$hl_items_onnav_feat = (int)$this->params->get('hl_items_onnav_feat', 0);
$do_hlight_feat = '';
$do_hlight_feat .= $hl_items_onnav_feat == 1 || $hl_items_onnav_feat == 3 ? ' mod_hl_active' : '';
$do_hlight_feat .= $hl_items_onnav_feat == 2 || $hl_items_onnav_feat == 3 ? ' mod_hl_hover' : '';

$hl_items_onnav = (int)$this->params->get('hl_items_onnav', 0);
$do_hlight = '';
$do_hlight .= $hl_items_onnav == 1 || $hl_items_onnav == 3 ? ' mod_hl_active' : '';
$do_hlight .= $hl_items_onnav == 2 || $hl_items_onnav == 3 ? ' mod_hl_hover' : '';

// Item Dimensions featured
$ibox_inner_inline_css_feat = (int)$this->params->get('ibox_inner_inline_css_feat', 0);
$ibox_padding_top_bottom_feat = (int)$this->params->get('ibox_padding_top_bottom_feat', 8);
$ibox_padding_left_right_feat = (int)$this->params->get('ibox_padding_left_right_feat', 12);
$ibox_margin_top_bottom_feat = (int)$this->params->get('ibox_margin_left_right_feat', 4);
$ibox_margin_left_right_feat = (int)$this->params->get('ibox_margin_left_right_feat', 4);
$ibox_border_width_feat = (int)$this->params->get('ibox_border_width_feat', 1);
$ibox_background_color_feat = $this->params->get('ibox_background_color_feat', '');


// Item Dimensions standard
$ibox_inner_inline_css = $this->params->get('ibox_inner_inline_css', 0);
$ibox_padding_top_bottom = $this->params->get('ibox_padding_top_bottom', 8);
$ibox_padding_left_right = $this->params->get('ibox_padding_left_right', 12);
$ibox_margin_top_bottom = $this->params->get('ibox_margin_top_bottom', 4);
$ibox_margin_left_right = $this->params->get('ibox_margin_left_right', 4);
$ibox_border_width = (int)$this->params->get('ibox_border_width', 1);
$ibox_background_color = $this->params->get('ibox_background_color', '');


// *****************************************************
// Content placement and default image of featured items
// *****************************************************
$content_display_feat = $this->params->get('content_display_feat', 0);  // 0: always visible, 1: On mouse over / item active, 2: On mouse over
$content_layout_feat = $this->params->get('content_layout_feat', 3);  // 0/1: floated (right/left), 2/3: cleared (above/below), 4/5/6: overlayed (top/bottom/full)
$item_img_fit_feat = $this->params->get('img_fit_feat', 1);   // 0: Auto-fit, 1: Auto-fit and stretch to larger

switch ($content_layout_feat) {
	case 0: case 1:
		$container_class_feat = ($content_layout_feat==0 ? 'fc_float_left' : 'fc_float_right');
		$content_container_class_feat = 'fc_floated';
		break;
	case 2: case 3:
		$container_class_feat = 'fc_stretch fc_clear';
		$content_container_class_feat = '';
		break;
	case 4: case 5: case 6:
		$container_class_feat = 'fc_stretch';
		$content_container_class_feat = 'fc_overlayed '
			.($content_layout_feat==4 ? 'fc_top' : '')
			.($content_layout_feat==5 ? 'fc_bottom' : '')
			.($content_layout_feat==6 ? 'fc_full' : '')
			;
		if ($content_display_feat >= 1) $content_container_class_feat .= ' fc_auto_show';
		if ($content_display_feat == 1) $content_container_class_feat .= ' fc_show_active';
		break;
	default: $container_class_feat = '';  break;
}



// ***
// *** Content placement and default image of standard items
// ***
$content_display = $this->params->get('content_display', 0);  // 0: always visible, 1: On mouse over / item active, 2: On mouse over
$content_layout = $this->params->get('content_layout', 3);  // 0/1: floated (right/left), 2/3: cleared (above/below), 4/5/6: overlayed (top/bottom/full)
$item_img_fit = $this->params->get('img_fit', 1);   // 0: Auto-fit, 1: Auto-fit and stretch to larger

switch ($content_layout) {
	case 0: case 1:
		$container_class = ($content_layout==0 ? 'fc_float_left' : 'fc_float_right');
		$content_container_class = 'fc_floated';
		break;
	case 2: case 3:
		$container_class = 'fc_stretch fc_clear';
		$content_container_class = '';
		break;
	case 4: case 5: case 6:
		$container_class = 'fc_stretch';
		$content_container_class = 'fc_overlayed '
			.($content_layout==4 ? 'fc_top' : '')
			.($content_layout==5 ? 'fc_bottom' : '')
			.($content_layout==6 ? 'fc_full' : '')
			;
		if ($content_display >= 1) $content_container_class .= ' fc_auto_show';
		if ($content_display == 1) $content_container_class .= ' fc_show_active';
		break;
	default: $container_class = '';  break;
}



// ***
// *** Default image and image fitting
// ***

$mod_default_img_path = $this->params->get('mod_default_img_path', 'components/com_flexicontent/assets/images/image.png');
$img_path = \Joomla\CMS\Uri\Uri::base(true) .'/'; 

// image of FEATURED items, auto-fit and (optionally) limit to image max-dimensions to avoid stretching
$img_auto_dims_css_feat=" width: 100%; height: auto; display: block !important; border: 0 !important;";

// image of STANDARD items, auto-fit and (optionally) limit to image max-dimensions to avoid stretching
$img_auto_dims_css=" width: 100%; height: auto; display: block !important; border: 0 !important;";


// Featured
$box_background_color_feat = $this->params->get('box_background_color_feat', '');
$box_padding_top_bottom_feat = $this->params->get('box_padding_top_bottom_feat', '');
$box_padding_left_right_feat = $this->params->get('box_padding_left_right_feat', '');
$box_margin_top_bottom_feat = $this->params->get('box_margin_top_bottom_feat', '');
$box_margin_left_right_feat = $this->params->get('box_margin_left_right_feat', '');

$item_columns_feat = (int) $this->params->get('item_columns_feat', 1);
$item_placement_feat = (int) $this->params->get('item_placement_feat', 0);  // 0: cleared, 1: as masonry tiles
$cols_class_feat = ($item_columns_feat <= 1)  ?  ''  :  'cols_'.$item_columns_feat;

// Standard
$box_background_color_std = $this->params->get('box_background_color', '');
$box_padding_top_bottom_std = $this->params->get('box_padding_top_bottom', '');
$box_padding_left_right_std = $this->params->get('box_padding_left_right', '');
$box_margin_top_bottom_std = $this->params->get('box_margin_top_bottom', '');
$box_margin_left_right_std = $this->params->get('box_margin_left_right', '');

$item_placement_std = $this->params->get('item_placement', 0);  // -1: other, 0: cleared, 1: as masonry tiles
$item_columns_std = $this->params->get('item_columns', 2);
$cols_class_std  = ($item_columns_std  <= 1)  ?  ''  :  'cols_'.$item_columns_std;

// Add masonry JS
$load_masonry_feat = $item_placement_feat == 1 && $item_columns_feat > 1;
$load_masonry_std  = $item_placement_std == 1 && $item_columns_std > 1;

$lead_use_image        = $this->params->get('lead_use_image', 1);
$lead_link_image       = $this->params->get('lead_link_image', 1);
$lead_link_image_to    = $this->params->get('lead_link_image_to', 0);
$lead_use_description  = $this->params->get('lead_use_description', 1);

$intro_use_image       = $this->params->get('intro_use_image', 1);
$intro_link_image      = $this->params->get('intro_link_image', 1);
$intro_link_image_to   = $this->params->get('intro_link_image_to', 0);
$intro_use_description = $this->params->get('intro_use_description', 1);

$lead_link_to_popup  = $this->params->get('lead_link_to_popup', 0);
$intro_link_to_popup = $this->params->get('intro_link_to_popup', 0);

if ($lead_link_to_popup || $intro_link_to_popup) {
	flexicontent_html::loadFramework('flexi-lib');
}


// MICRODATA 'itemtype' for ALL items in the listing (this is the fallback if the 'itemtype' in content type / item configuration are not set)
$microdata_itemtype_cat = $this->params->get( 'microdata_itemtype_cat', 'Article' );



// ITEMS as MASONRY tiles
if (!empty($this->items) && ($load_masonry_feat || $load_masonry_std))
{
	flexicontent_html::loadFramework('masonry');
	flexicontent_html::loadFramework('imagesLoaded');
	$ibox_margin_left_right = intval($ibox_margin_left_right);
	$ibox_margin_left_right_feat = intval($ibox_margin_left_right_feat);

	$js = "
		FlexiForm.ready(function(){
	";
	if ($load_masonry_feat) {
		$js .= "
			var container_lead = document.querySelector('div.featured-block.fc-items-block');
			if (container_lead) {
				fcCreateMasonry(container_lead, {
					gutter: $ibox_margin_left_right_feat,
					percentPosition: true
				});
			}
		";
	}
	if ($load_masonry_std) {
		$js .= "
			var container_intro = document.querySelector('div.standard-block.fc-items-block');
			if (container_intro) {
				fcCreateMasonry(container_intro, {
					gutter: $ibox_margin_left_right,
					percentPosition: true
				});
			}
		";
	}
	$js .= "	
		});
	";
	if (!defined('FLEXI_NO_SITE_ASSETS')) $wa->addInlineScript($js);
}
?>

<?php
	ob_start();

	// Form for (a) Text search, Field Filters, Alpha-Index, Items Total Statistics, Selectors(e.g. per page, orderby)
	// If customizing via CSS rules or JS scripts is not enough, then please copy the following file here to customize the HTML too
    file_exists(dirname(__FILE__).DS.'listings_filter_form.php')
        ? include(dirname(__FILE__).DS.'listings_filter_form.php')
        : include(JPATH_SITE.DS.'components'.DS.'com_flexicontent'.DS.'tmpl_common'.DS.'listings_filter_form.php');

	$filter_form_html = trim(ob_get_contents());
	ob_end_clean();
	if ( $filter_form_html ) {
		echo '<aside class="">'."\n".$filter_form_html."\n".'</aside>';
	}
?>


<?php
if (!$this->items) {
	// No items exist
	if ($this->getModel()->getState('limit')) {
		// Not creating a category view without items
		echo '<div class="noitems">' . \Joomla\CMS\Language\Text::_( 'FLEXI_NO_ITEMS_FOUND' ) . '</div>';
	}
	return;
}

$items	= & $this->items;
$count 	= count($items);
// Calculate common data outside the item loops
if ($count) {
	$_read_more_about = \Joomla\CMS\Language\Text::_( 'FLEXI_READ_MORE_ABOUT' );
	$tooltip_class = FLEXI_J30GE ? 'hasTooltip' : 'hasTip';
	$_comments_container_params = 'class="fc_comments_count '.$tooltip_class.'" title="'.flexicontent_html::getToolTip('FLEXI_NUM_OF_COMMENTS', 'FLEXI_NUM_OF_COMMENTS_TIP', 1, 1).'"';
}
?>
<div class="content">

<?php
$leadnum  = $this->params->get('lead_num', 1);
$leadnum  = ($leadnum >= $count) ? $count : $leadnum;

// Handle category block (start of category items)
$doing_cat_order = $this->category->_order_arr[1]=='order';
$lead_catblock  = $this->params->get('lead_catblock', 0);
$intro_catblock = $this->params->get('intro_catblock', 0);
$lead_catblock_title  = $this->params->get('lead_catblock_title', 1);
$intro_catblock_title = $this->params->get('intro_catblock_title', 1);
if ($lead_catblock || $intro_catblock) {
	global $globalcats;
}

// ONLY FIRST PAGE has leading content items
if ($this->limitstart != 0) $leadnum = 0;

$lead_cut_text  = $this->params->get('lead_cut_text', 400);
$intro_cut_text = $this->params->get('intro_cut_text', 200);
$uncut_length = 0;
FlexicontentFields::getFieldDisplay($items, 'text', $values=null, $method='display'); // Render 'text' (description) field for all items

$rowtoggler = 0;
if ($leadnum) :
	//added to intercept more columns (see also css changes)
	$lead_cols = $this->params->get('lead_cols', 1);
	$lead_cols_classes = array(1=>'one',2=>'two',3=>'three',4=>'four');
	$classnum = $lead_cols_classes[$lead_cols];
?>


	<!-- BOF DIV featured-block (featured items) -->
	<?php $oe_class = $rowtoggler ? 'odd' : 'even'; ?>

	<div class="featured-block news fc-items-block <?php echo $classnum; ?> <?php echo ' '.$oe_class . ($cols_class_feat ? ' '.$cols_class_feat : ''); ?>" >

		<?php
		$_lead_use_webp = 0;
		if ($lead_use_image && $this->params->get('lead_image'))
		{
			$img_size_map   = array('l'=>'large', 'm'=>'medium', 's'=>'small', 'o'=>'original');
			$img_field_size = $img_size_map[ $this->params->get('lead_image_size' , 'l') ];
			$img_field_name = $this->params->get('lead_image');
			// Lire generate_webp depuis les attribs du champ FC, une seule fois avant la boucle
			$_lead_field_db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$_lead_field_db->setQuery('SELECT attribs FROM #__flexicontent_fields WHERE name = ' . $_lead_field_db->quote($img_field_name));
			$_lead_field_attribs = $_lead_field_db->loadResult();
			if ($_lead_field_attribs) {
				$_lead_field_params = new \Joomla\Registry\Registry($_lead_field_attribs);
				$_lead_use_webp = (int) $_lead_field_params->get('generate_webp', 0);
			}
		}
		
		$lead_fallback_field = $this->params->get('lead_fallback_field', 0);
		$lead_image_fallback_img = $this->params->get('lead_image_fallback_img');
		$lead_image_custom_display	= $this->params->get('lead_image_custom_url');
		$lead_image_custom_url	= $this->params->get('lead_image_custom_url');

		$lead_dimgs = $this->params->get('lead_default_images');
		if ($lead_use_image && $lead_dimgs)
		{
			$lead_dimgs = preg_split("/[\s]*,[\s]*/", $lead_dimgs);
			$lead_type_default_imgs = array();
			foreach ($lead_dimgs as $_image) {
				$_d = preg_split("/[\s]*##[\s]*/", $_image);
				$_type_alias  = empty($_d[1]) ? '_OTHER_' : $_d[0];
				$_type_dimage = empty($_d[1]) ? $_d[0] : $_d[1];
				$lead_type_default_imgs[$_type_alias] = $_type_dimage;
			}
		}

		$rowcount = 0;
		for ($i=0; $i < $leadnum; $i++) :
			$item = $items[$i];
			$src = '';
			$thumb_rendered = '';
			$fc_item_classes = 'fc_newslist_item';
			if ($doing_cat_order)
     		$fc_item_classes .= ($i==0 || ($items[$i-1]->rel_catid != $items[$i]->rel_catid) ? ' fc_cat_item_1st' : '');
			$fc_item_classes .= ' fccol'.($i%$lead_cols + 1);

			$markup_tags = '<span class="fc_mublock">';
			foreach($item->css_markups as $grp => $css_markups)
			{
				if ( empty($css_markups) )  continue;
				$fc_item_classes .= ' fc'.implode(' fc', $css_markups);

				$ecss_markups  = $item->ecss_markups[$grp];
				$title_markups = $item->title_markups[$grp];
				foreach($css_markups as $mui => $css_markup)
				{
					$markup_tags .= '<span class="fc_markup mu' . $css_markups[$mui] . $ecss_markups[$mui] .'">' .$title_markups[$mui]. '</span>';
				}
			}
			$markup_tags .= '</span>';

			$custom_link = null;
			if ($lead_use_image) :
				if ($lead_image_custom_display)
				{
					@list($fieldname, $varname) = preg_split('/##/',$lead_image_custom_display);
					$fieldname = trim($fieldname); $varname = trim($varname);
					$varname = $varname ? $varname : 'display';
					$thumb_rendered = FlexicontentFields::getFieldDisplay($item, $fieldname, null, $varname, 'category');
					$src = '';  // Clear src no rendering needed
					$item->image_w = $item->image_h = 0;
				}
				if (!$src && !$thumb_rendered && $lead_image_custom_url)
				{
					@list($fieldname, $varname) = preg_split('/##/',$lead_image_custom_url);
					$fieldname = trim($fieldname); $varname = trim($varname);
					$varname = $varname ? $varname : 'display';
					$src =  FlexicontentFields::getFieldDisplay($item, $fieldname, null, $varname, 'category');
				}
				if (!$src && !$thumb_rendered)
				{
					// Render method 'display_NNNN_src' to avoid CSS/JS being added to the page
					$img_field = false;
					if (!empty($img_field_name))
					{
						FlexicontentFields::getFieldDisplay($item, $img_field_name, $values=null, $method='display_'.$img_field_size.'_src', 'category');
						$img_field = isset($item->fields[$img_field_name]) ? $item->fields[$img_field_name] : false;
					}
					$item->image_w = $item->image_h = 0;


					if ($img_field)
					{
						$src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field->thumbs_src[$img_field_size][0] ?? '') );
						if ( $lead_link_image_to && isset($img_field->value[0]) )
						{
							$custom_link = ($v = flexicontent_db::unserialize($img_field->value[0])) !== false ? @ $v['link'] : ($img_field->value[0]['link'] ?? '');
						}

						$item->image_w = $src ? $img_field->parameters->get('w_'.$img_field_size[0], 120) : 0;
						$item->image_h = $src ? $img_field->parameters->get('h_'.$img_field_size[0], 90) : 0;
						// Chemin original (avant thumbnail) pour srcset responsive
						$_lead_original_src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field->file_src[0] ?? $src));
					}
					else
					{
						$src = flexicontent_html::extractimagesrc($item);
					}

					if (!$src && $lead_image_fallback_img && $lead_fallback_field)
					{
						$image_url2 = FlexicontentFields::getFieldDisplay($item, $lead_fallback_field, $values=null, $method='display_'.$img_field_size.'_src', 'category');

						if ($image_url2)
						{
							$img_field2 = $item->fields[$lead_fallback_field];

							if ($lead_use_image==1)
							{
								$src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field2->thumbs_src[$img_field_size][0] ?? '') );
							}
							else
							{
								$src = $img_field2->thumbs_src[ $lead_use_image ][0] ?? '';
								$item->image_w = $src ? $img_field2->parameters->get('w_'.$lead_use_image[0], 120) : 0;
								$item->image_h = $src ? $img_field2->parameters->get('h_'.$lead_use_image[0], 90) : 0;
							}
						}
					}
				}
				if(!$src && ($lead_image_fallback_img!=2)) {
					// Use default image form layout parameters
					if (!$src && isset($lead_type_default_imgs[$item->typealias]))  $src = $lead_type_default_imgs[$item->typealias];
					if (!$src && isset($lead_type_default_imgs['_OTHER_']))         $src = $lead_type_default_imgs['_OTHER_'];
				}
				$RESIZE_FLAG = !$this->params->get('lead_image') || !$this->params->get('lead_image_size');
				$item->image_raw_src  = '';
				$item->image_base_url = '';
				// generate_webp lu depuis les attribs du champ avant la boucle ($_lead_use_webp)
				// raw_src = chemin original si dispo, sinon $src (thumbnail)
				$_raw = isset($_lead_original_src) && $_lead_original_src ? $_lead_original_src : $src;

				if ( $src && $RESIZE_FLAG ) {
					// Resize image via phpThumb
					$_lw   = (int) $this->params->get('lead_width', 200);
					$_lh   = (int) $this->params->get('lead_height', 200);
					$base_url = (!preg_match("#^http|^https|^ftp|^/#i", $_raw)) ? \Joomla\CMS\Uri\Uri::base(true).'/' : '';

					$item->image          = flexicontent_images::phpThumbURL([
						'src' => $base_url . $_raw,
						'w'   => $_lw,
						'h'   => $_lh,
						'aoe' => 1,
						'q'   => 95,
						'ar'  => 'x',
						'zc'  => $this->params->get('lead_method') ?: '',
						'f'   => 'jpg',
					]);
					$item->image_w        = $_lw;
					$item->image_h        = $_lh;
					$item->image_raw_src  = $_raw;
					$item->image_base_url = $base_url;

				} else {
					// Thumbnails pré-générés par le champ : affichage direct sans phpThumb
					// $img_field_size = taille FC ('small','medium','large','original') depuis lead_image_size
					$item->image         = $src ?: $thumb_rendered;
					// Les URLs FC sont des chemins relatifs (ex: /subdir/images/...)
					$item->image_fc_url  = $src; // chemin relatif
					$item->image_fc_size = $img_field_size ?? '';  // not set when no image field is configured
					// thumbs_src contient déjà toutes les tailles après getFieldDisplay
					$item->image_fc_urls = [
						'small'    => $img_field->thumbs_src['small'][0]    ?? '',
						'medium'   => $img_field->thumbs_src['medium'][0]   ?? '',
						'large'    => $img_field->thumbs_src['large'][0]    ?? '',
						'original' => $img_field->thumbs_src['original'][0] ?? '',
					];
				}
				unset($_lead_original_src, $_raw);

				// Instead of empty image
				$item->image = $item->image ?: $mod_default_img_path;
			endif;
			$link_url = $custom_link ? $custom_link : \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, 0, $item));
			$title_encoded = htmlspecialchars($item->title, ENT_COMPAT, 'UTF-8');

			// MICRODATA document type (itemtype) for each item
			// -- NOTE: category's microdata itemtype is fallback if the microdata itemtype of the CONTENT TYPE / ITEM are not set
			$microdata_itemtype = $item->params->get( 'microdata_itemtype') ? $item->params->get( 'microdata_itemtype') : $microdata_itemtype_cat;
			$microdata_itemtype_code = 'itemscope itemtype="http://schema.org/'.$microdata_itemtype.'"';
		?>

		<?php echo $lead_catblock ?
			'<div class="lead_catblock">'
				.($lead_catblock_title && @$globalcats[$item->rel_catid] ? $globalcats[$item->rel_catid]->title : '').
			'</div>' : ''; ?>		

			<?php
				$img_force_dims_css_feat = $img_auto_dims_css_feat;
				if (!empty($item->image) && ($item_img_fit_feat==0/* || $content_layout_feat <= 3*/))
				{
					$img_force_dims_css_feat .= ($item->image_w ? ' max-width:'. $item->image_w.'px; ' : '') . ($item->image_h ? ' max-height:'. $item->image_h.'px; ' : '');
				}

				if ($rowcount%$item_columns_feat==0)
				{
					$oe_class = $oe_class=='odd' ? 'even' : 'odd';
					$rowtoggler = !$rowtoggler;
				}
				$rowcount++;
			?>

			<!-- BOF item -->	
			<div class="fc-item-block-featured-wrapper<?php echo $do_hlight_feat; ?> <?php echo ($force_content_height_feat == 1) ? 'd-flex' : '' ;?> <?php echo ($load_masonry_feat == 1) ? 'masonry' : '';?>"
				<?php echo $microdata_itemtype_code; ?>
				id="fc_newslist_item_<?php echo $i; ?>"
			>
			<div class="fc-item-block-featured-wrapper-innerbox <?php echo $fc_item_classes; ?>" >

			<article class="fc-item-featured <?php echo $container_class_feat;?>">

				<!-- BOF beforeDisplayContent -->
				<?php if ($item->event->beforeDisplayContent) : ?>
					<aside class="fc_beforeDisplayContent ">
						<?php echo $item->event->beforeDisplayContent; ?>
					</aside>
				<?php endif; ?>
				<!-- EOF beforeDisplayContent -->

				<?php
					$header_shown =
						$this->params->get('show_comments_count', 1) ||
						$this->params->get('show_title', 1) || $item->event->afterDisplayTitle ||
						0; // ...
				?>

				<?php if ( $header_shown ) : ?>
				<header class=" tool">
				<?php endif; ?>

				<?php if ($this->params->get('show_editbutton', 1)) : ?>
					

					<?php $editbutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::editbutton( $item, $this->params ) : ''; ?>
					<?php if ($editbutton) : ?>
						<div class="fc_edit_link btn"><?php echo $editbutton;?></div>
					<?php endif; ?>

					<?php $statebutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::statebutton( $item, $this->params ) : ''; ?>
					<?php if ($statebutton) : ?>
						<div class="fc_state_toggle_link btn"><?php echo $statebutton;?></div>
					<?php endif; ?>

				<?php endif; ?>

				<?php $deletebutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::deletebutton( $item, $this->params ) : ''; ?>
				<?php if ($deletebutton) : ?>
					<div class="fc_delete_link btn"><?php echo $deletebutton;?></div>
				<?php endif; ?>

				<?php $approvalbutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::approvalbutton( $item, $this->params ) : ''; ?>
				<?php if ($approvalbutton) : ?>
					<div class="fc_approval_request_link btn"><?php echo $approvalbutton;?></div>
				<?php endif; ?>

				<?php if ($this->params->get('show_comments_count')) : ?>
					<?php if ( isset($this->comments[ $item->id ]->total) ) : ?>
						<div <?php echo $_comments_container_params; ?> >
							<?php echo $this->comments[ $item->id ]->total; ?>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<?php echo $markup_tags; ?>

				<?php if ( $header_shown ) : ?>
				</header>
				<?php endif; ?>

				<!-- BOF item title -->
				<?php ob_start(); ?>

					<?php if ($this->params->get('show_title', 1)) : ?>
						<span class="fcitem_title_box">
							<h2 class="fcitem_title" itemprop="name">
							<?php if ($this->params->get('link_titles', 0)) : ?>
								<a href="<?php echo $link_url; ?>"><?php echo htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'); ?></a>
							<?php else : ?>
								<?php echo htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'); ?>
							<?php endif; ?>
							</h2>
						</span>
					<?php endif; ?>


					<?php if ($item->event->afterDisplayTitle) : ?>
					<!-- BOF afterDisplayTitle -->
						<div class="fc_afterDisplayTitle">
							<?php echo $item->event->afterDisplayTitle; ?>
						</div>
					<!-- EOF afterDisplayTitle -->
					<?php endif; ?>

				<?php $captured_title = ob_get_clean(); ?>
				<!-- EOF item title -->


				<!-- BOF item's image -->	
				<?php ob_start(); ?>

					<?php if (!empty($item->image_rendered)) : ?>

						<figure class="image_featured">
							<?php if ($lead_link_image) : ?>
								<a href="<?php echo $link_url; ?>">
									<?php echo $item->image_rendered; ?>
								</a>
							<?php else : ?>
								<?php echo $item->image_rendered; ?>
							<?php endif; ?>
						</figure>

					<?php elseif (!empty($item->image)) : ?>

						<figure class="image_featured">
							<?php if ($lead_link_image) : ?>
								<a href="<?php echo $link_url; ?>">
									<?php echo (!empty($item->image_fc_size) && isset($item->image_fc_url) && $item->image_fc_url)
										? fc_cat_make_picture_from_thumbs($item->image_fc_urls ?? [], $item->image_fc_size, $item->image_fc_url, flexicontent_html::striptagsandcut($title_encoded, 60), $img_force_dims_css_feat, $lazy_loading, $item->image_w, $item->image_h, (bool)$_lead_use_webp)
										: fc_cat_make_picture('', $item->image, flexicontent_html::striptagsandcut($title_encoded, 60), $img_force_dims_css_feat, $lazy_loading, $item->image_w, $item->image_h, $_lead_use_webp, $item->image_raw_src ?? '', $item->image_base_url ?? ''); ?>
								</a>
							<?php else : ?>
								<?php echo (!empty($item->image_fc_size) && isset($item->image_fc_url) && $item->image_fc_url)
										? fc_cat_make_picture_from_thumbs($item->image_fc_urls ?? [], $item->image_fc_size, $item->image_fc_url, flexicontent_html::striptagsandcut($title_encoded, 60), $img_force_dims_css_feat, $lazy_loading, $item->image_w, $item->image_h, (bool)$_lead_use_webp)
										: fc_cat_make_picture('', $item->image, flexicontent_html::striptagsandcut($title_encoded, 60), $img_force_dims_css_feat, $lazy_loading, $item->image_w, $item->image_h, $_lead_use_webp, $item->image_raw_src ?? '', $item->image_base_url ?? ''); ?>
							<?php endif; ?>
						</figure>

					<?php endif; ?>

				<?php $captured_image = ob_get_clean(); $hasImage = (bool) trim($captured_image); ?>
				<!-- EOF item's image -->

				<?php echo $content_layout_feat!=2 ? $captured_image : '';?>


				<!-- BOF item's content -->
				<div class="content_featured <?php echo $content_container_class_feat;?>">

					<?php echo $captured_title; ?>


					<!-- BOF above-description-line1 block -->
					<?php if (isset($item->positions['above-description-line1'])) : ?>
					<div class="lineinfo line1">
						<?php foreach ($item->positions['above-description-line1'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<?php if ($field->label) : ?>
							<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
							<?php endif; ?>
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF above-description-line1 block -->

					<!-- BOF above-description-nolabel-line1 block -->
					<?php if (isset($item->positions['above-description-line1-nolabel'])) : ?>
					<div class="lineinfo line1">
						<?php foreach ($item->positions['above-description-line1-nolabel'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF above-description-nolabel-line1 block -->

					<!-- BOF above-description-line2 block -->
					<?php if (isset($item->positions['above-description-line2'])) : ?>
					<div class="lineinfo line2">
						<?php foreach ($item->positions['above-description-line2'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<?php if ($field->label) : ?>
							<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
							<?php endif; ?>
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF above-description-line2 block -->

					<!-- BOF above-description-nolabel-line2 block -->
					<?php if (isset($item->positions['above-description-line2-nolabel'])) : ?>
					<div class="lineinfo line2">
						<?php foreach ($item->positions['above-description-line2-nolabel'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF above-description-nolabel-line2 block -->


					<?php if ($lead_use_description) : ?>
					<div class="fc_block fcitem_text">
						<?php
						$desc_text = $this->params->get('lead_strip_html', 1)
							? flexicontent_html::striptagsandcut( $item->fields['text']->display, $lead_cut_text, $uncut_length )
							: $item->fields['text']->display;
						echo strlen($desc_text) ? '<p>' . $desc_text . '</p>' : '';
						?>
					</div>
					<?php endif; ?>


					<!-- BOF under-description-line1 block -->
					<?php if (isset($item->positions['under-description-line1'])) : ?>
					<div class="lineinfo line3">
						<?php foreach ($item->positions['under-description-line1'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<?php if ($field->label) : ?>
							<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
							<?php endif; ?>
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF under-description-line1 block -->

					<!-- BOF under-description-line1-nolabel block -->
					<?php if (isset($item->positions['under-description-line1-nolabel'])) : ?>
					<div class="lineinfo line3">
						<?php foreach ($item->positions['under-description-line1-nolabel'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF under-description-line1-nolabel block -->

					<!-- BOF under-description-line2 block -->
					<?php if (isset($item->positions['under-description-line2'])) : ?>
					<div class="lineinfo line4">
						<?php foreach ($item->positions['under-description-line2'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<?php if ($field->label) : ?>
							<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
							<?php endif; ?>
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF under-description-line2 block -->

					<!-- BOF under-description-line2-nolabel block -->
					<?php if (isset($item->positions['under-description-line2-nolabel'])) : ?>
					<div class="lineinfo line4">
						<?php foreach ($item->positions['under-description-line2-nolabel'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF under-description-line2-nolabel block -->


					<?php
					$readmore_forced = $this->params->get('show_readmore', 1) == -1 || $this->params->get('lead_strip_html', 1) == 1 ;
					$readmore_shown  = $this->params->get('show_readmore', 1) && ($uncut_length > $lead_cut_text || strlen(trim($item->fulltext)) >= 1);
					$readmore_shown  = $readmore_shown || $readmore_forced;
					$footer_shown = $readmore_shown || $item->event->afterDisplayContent;
					$readmore_align_feat = $this->params->get('readmore_align_feat', 'center');

					if ($lead_link_to_popup) $_tmpl_ = (strstr($link_url, '?') ? '&' : '?'). 'tmpl=component';
					?>

					<!-- Move the 'Read More' button based on the value of placement. 0/1: floated (right/left), 2/3: cleared (above/below), 4/5/6: overlayed (top/bottom/full) -->

					<?php if ( $footer_shown && $content_layout_feat == 0 || $content_layout_feat == 1 || $content_layout_feat == 4 || $content_layout_feat == 5 || $content_layout_feat == 6 ) : ?>
					<footer class="fc_block">
					<?php endif; ?>
					<?php if ($readmore_shown && $content_layout_feat == 0 || $content_layout_feat == 1 || $content_layout_feat == 4 || $content_layout_feat == 5 || $content_layout_feat == 6) : ?>
						<div class="fcitem_readon readmore <?php echo $readmore_align_feat; ?>">
							<a href="<?php echo $link_url; ?>" class="<?php echo $readon_class; ?>" itemprop="url" <?php echo ($lead_link_to_popup ? 'onclick="var url = this.getAttribute(\'href\')+\''.$_tmpl_.'\'; fc_showDialog(url, \'fc_modal_popup_container\', 0, 0, 0, 0, {title: \'\'}); return false;"' : '');?> >
								<?php
								$read_more_text = $item->params->get('readmore')  ?  $item->params->get('readmore') : \Joomla\CMS\Language\Text::sprintf('FLEXI_READ_MORE', htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'));
								echo $readon_type === 1
									? '<img src="' . $readon_image . '" alt="' . \Joomla\CMS\Language\Text::sprintf('FLEXI_READ_MORE', htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8')) . '" />'
									: '<span class="icon-chevron-right"></span> ' . $read_more_text;
								?>
							</a>
						</div>
					<?php endif; ?>


					<?php if ( $footer_shown && $content_layout_feat == 0 || $content_layout_feat == 1 || $content_layout_feat == 4 || $content_layout_feat == 5 || $content_layout_feat == 6) : ?>
					</footer>
					<?php endif; ?>

				</div> <!-- EOF item's content -->

				<?php if ( $footer_shown && $content_layout_feat == 2 || $content_layout_feat == 3 ) : ?>
					<footer class="fc_block">
					<?php endif; ?>
					<?php if ($readmore_shown && $content_layout_feat == 2 || $content_layout_feat == 3 ) : ?>
						<div class="fcitem_readon readmore <?php echo $readmore_align_feat; ?>">
							<a href="<?php echo $link_url; ?>" class="<?php echo $readon_class; ?>" itemprop="url" <?php echo ($lead_link_to_popup ? 'onclick="var url = this.getAttribute(\'href\')+\''.$_tmpl_.'\'; fc_showDialog(url, \'fc_modal_popup_container\', 0, 0, 0, 0, {title: \'\'}); return false;"' : '');?> >
								<?php
								$read_more_text = $item->params->get('readmore')  ?  $item->params->get('readmore') : \Joomla\CMS\Language\Text::sprintf('FLEXI_READ_MORE', htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'));
								echo $readon_type === 1
									? '<img src="' . $readon_image . '" alt="' . \Joomla\CMS\Language\Text::sprintf('FLEXI_READ_MORE', htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8')) . '" />'
									: '<span class="icon-chevron-right"></span> ' . $read_more_text;
								?>
							</a>
						</div>
					<?php endif; ?>


					<?php if ( $footer_shown && $content_layout_feat == 2 || $content_layout_feat == 3 ) : ?>
					</footer>
					<?php endif; ?>

				

				<!-- BOF afterDisplayContent -->
				<?php if ($item->event->afterDisplayContent) : ?>
						<aside class="fc_afterDisplayContent">
							<?php echo $item->event->afterDisplayContent; ?>
						</aside>
					<?php endif; ?>
					<!-- EOF afterDisplayContent -->

				<?php echo $content_layout_feat==2 ? $captured_image : '';?>

				</article>
			</div>  <!-- EOF wrapper-innerbox -->
			</div>  <!-- EOF wrapper -->
			<!-- EOF item -->


		<?php endfor; ?>

	</div>

	<!-- EOF DIV featured-block (featured items) -->


<?php endif; ?>



<?php
if ($this->limitstart != 0) $leadnum = 0;
if ($count > $leadnum) :
	//added to intercept more columns (see also css changes)
	$intro_cols = $this->params->get('intro_cols', 2);
	$intro_cols_classes = array(1=>'one',2=>'two',3=>'three',4=>'four');
	$classnum = $intro_cols_classes[$intro_cols];

	// bootstrap span
	$intro_cols_spanclasses = array(1=>'span12',2=>'span6',3=>'span4',4=>'span3');
	$classspan = $intro_cols_spanclasses[$intro_cols];
	$oe_class ='odd' ? 'even' : 'odd';
?>


	<!-- BOF DIV standard-block (standard items) -->

	<div class="standard-block news fc-items-block <?php echo $classnum; ?> <?php echo ' '.$oe_class . ($cols_class_std ? ' '.$cols_class_std : ''); ?>">

		<?php
		$_intro_use_webp = 0;
		if ($intro_use_image && $this->params->get('intro_image'))
		{
			$img_size_map   = array('l'=>'large', 'm'=>'medium', 's'=>'small', 'o'=>'original');
			$img_field_size = $img_size_map[ $this->params->get('intro_image_size' , 'l') ];
			$img_field_name = $this->params->get('intro_image');
			// Lire generate_webp depuis les attribs du champ FC, une seule fois avant la boucle
			$_intro_field_db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$_intro_field_db->setQuery('SELECT attribs FROM #__flexicontent_fields WHERE name = ' . $_intro_field_db->quote($img_field_name));
			$_intro_field_attribs = $_intro_field_db->loadResult();
			if ($_intro_field_attribs) {
				$_intro_field_params = new \Joomla\Registry\Registry($_intro_field_attribs);
				$_intro_use_webp = (int) $_intro_field_params->get('generate_webp', 0);
			}
		}

		$intro_fallback_field = $this->params->get('intro_fallback_field', 0);
		$intro_image_fallback_img = $this->params->get('intro_image_fallback_img');
		$intro_image_custom_display	= $this->params->get('intro_image_custom_url');
		$intro_image_custom_url	= $this->params->get('intro_image_custom_url');

		$intro_dimgs = $this->params->get('intro_default_images');
		if ($intro_use_image && $intro_dimgs) {
			$intro_dimgs = preg_split("/[\s]*,[\s]*/", $intro_dimgs);
			$intro_type_default_imgs = array();
			foreach ($intro_dimgs as $_image) {
				$_d = preg_split("/[\s]*##[\s]*/", $_image);
				$_type_alias  = empty($_d[1]) ? '_OTHER_' : $_d[0];
				$_type_dimage = empty($_d[1]) ? $_d[0] : $_d[1];
				$intro_type_default_imgs[$_type_alias] = $_type_dimage;
			}
		}


		$rowcount = 0;
		for ($i = $leadnum; $i < $count; $i++) :
			$item = $items[$i];
			$src = '';
			$thumb_rendered = '';
			$fc_item_classes = 'fc_newslist_item';
			if ($doing_cat_order)
     		$fc_item_classes .= ($i==0 || ($items[$i-1]->rel_catid != $items[$i]->rel_catid) ? ' fc_cat_item_1st' : '');
			$fc_item_classes .= ' '.$classspan;
			$fc_item_classes .= ' fccol'.($i%$intro_cols + 1);

			$markup_tags = '<span class="fc_mublock">';
			foreach($item->css_markups as $grp => $css_markups) {
				if ( empty($css_markups) )  continue;
				$fc_item_classes .= ' fc'.implode(' fc', $css_markups);

				$ecss_markups  = $item->ecss_markups[$grp];
				$title_markups = $item->title_markups[$grp];
				foreach($css_markups as $mui => $css_markup) {
					$markup_tags .= '<span class="fc_markup mu' . $css_markups[$mui] . $ecss_markups[$mui] .'">' .$title_markups[$mui]. '</span>';
				}
			}
			$markup_tags .= '</span>';

			$custom_link = null;
			if ($intro_use_image) :
				if ($intro_image_custom_display)
				{
					@list($fieldname, $varname) = preg_split('/##/',$intro_image_custom_display);
					$fieldname = trim($fieldname); $varname = trim($varname);
					$varname = $varname ? $varname : 'display';
					$thumb_rendered = FlexicontentFields::getFieldDisplay($item, $fieldname, null, $varname, 'category');
					$src = '';  // Clear src no rendering needed
					$item->image_w = $item->image_h = 0;
				}
				if (!$src && !$thumb_rendered && $intro_image_custom_url)
				{
					@list($fieldname, $varname) = preg_split('/##/',$intro_image_custom_url);
					$fieldname = trim($fieldname); $varname = trim($varname);
					$varname = $varname ? $varname : 'display';
					$src =  FlexicontentFields::getFieldDisplay($item, $fieldname, null, $varname, 'category');
				}
				if (!$src && !$thumb_rendered)
				{
					// Render method 'display_NNNN_src' to avoid CSS/JS being added to the page
					$img_field = false;
					if (!empty($img_field_name))
					{
						FlexicontentFields::getFieldDisplay($item, $img_field_name, $values=null, $method='display_'.$img_field_size.'_src', 'category');
						$img_field = isset($item->fields[$img_field_name]) ? $item->fields[$img_field_name] : false;
					}
					$item->image_w = $item->image_h = 0;

					if ($img_field)
					{
						$src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field->thumbs_src[$img_field_size][0] ?? '') );
						if ( $intro_link_image_to && isset($img_field->value[0]) )
						{
							$custom_link = ($v = flexicontent_db::unserialize($img_field->value[0])) !== false ? @ $v['link'] : ($img_field->value[0]['link'] ?? '');
						}

						$item->image_w = $src ? $img_field->parameters->get('w_'.$img_field_size[0], 120) : 0;
						$item->image_h = $src ? $img_field->parameters->get('h_'.$img_field_size[0], 90) : 0;
						// Chemin original (avant thumbnail) pour srcset responsive
						$_intro_original_src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field->file_src[0] ?? $src));
					}
					else
					{
						$src = flexicontent_html::extractimagesrc($item);
					}

					if (!$src && $intro_image_fallback_img && $intro_fallback_field)
					{
						$image_url2 = FlexicontentFields::getFieldDisplay($item, $intro_fallback_field, $values=null, $method='display_'.$img_field_size.'_src', 'category');

						if ($image_url2)
						{
							$img_field2 = $item->fields[$intro_fallback_field];

							if ($intro_use_image==1)
							{
								$src = str_replace(\Joomla\CMS\Uri\Uri::root(), '', ($img_field2->thumbs_src[$img_field_size][0] ?? '') );
							}
							else
							{
								$src = $img_field2->thumbs_src[ $intro_use_image ][0] ?? '';
								$item->image_w = $src ? $img_field2->parameters->get('w_'.$intro_use_image[0], 120) : 0;
								$item->image_h = $src ? $img_field2->parameters->get('h_'.$intro_use_image[0], 90) : 0;
							}
						}
					}
				}
				if(!$src && ($intro_image_fallback_img!=2)) {
					// Use default image form layout parameters
					if (!$src && isset($intro_type_default_imgs[$item->typealias]))  $src = $intro_type_default_imgs[$item->typealias];
					if (!$src && isset($intro_type_default_imgs['_OTHER_']))         $src = $intro_type_default_imgs['_OTHER_'];
				}
				$RESIZE_FLAG = !$this->params->get('intro_image') || !$this->params->get('intro_image_size');
				$item->image_raw_src  = '';
				$item->image_base_url = '';
				// generate_webp lu depuis les attribs du champ avant la boucle ($_intro_use_webp)
				// raw_src = chemin original si dispo, sinon $src (thumbnail)
				$_raw = isset($_intro_original_src) && $_intro_original_src ? $_intro_original_src : $src;

				if ( $src && $RESIZE_FLAG ) {
					$_iw   = (int) $this->params->get('intro_width', 200);
					$_ih   = (int) $this->params->get('intro_height', 200);
					$base_url = (!preg_match("#^http|^https|^ftp|^/#i", $_raw)) ? \Joomla\CMS\Uri\Uri::base(true).'/' : '';

					$item->image          = flexicontent_images::phpThumbURL([
						'src' => $base_url . $_raw,
						'w'   => $_iw,
						'h'   => $_ih,
						'aoe' => 1,
						'q'   => 95,
						'zc'  => $this->params->get('intro_method') ?: '',
						'f'   => 'jpg',
					]);
					$item->image_w        = $_iw;
					$item->image_h        = $_ih;
					$item->image_raw_src  = $_raw;
					$item->image_base_url = $base_url;

				} else {
					// Thumbnails pré-générés par le champ : affichage direct sans phpThumb
					$item->image         = $src ?: $thumb_rendered;
					// Les URLs FC sont des chemins relatifs (ex: /subdir/images/...)
					$item->image_fc_url  = $src; // chemin relatif
					$item->image_fc_size = $img_field_size ?? '';  // not set when no image field is configured
					// thumbs_src contient déjà toutes les tailles après getFieldDisplay
					$item->image_fc_urls = [
						'small'    => $img_field->thumbs_src['small'][0]    ?? '',
						'medium'   => $img_field->thumbs_src['medium'][0]   ?? '',
						'large'    => $img_field->thumbs_src['large'][0]    ?? '',
						'original' => $img_field->thumbs_src['original'][0] ?? '',
					];
				}
				unset($_intro_original_src, $_raw);

				// Instead of empty image
				$item->image = $item->image ?: $mod_default_img_path;
			endif;
			$link_url = $custom_link ? $custom_link : \Joomla\CMS\Router\Route::_(FlexicontentHelperRoute::getItemRoute($item->slug, $item->categoryslug, 0, $item));
			$title_encoded = htmlspecialchars($item->title, ENT_COMPAT, 'UTF-8');

			// MICRODATA document type (itemtype) for each item
			// -- NOTE: category's microdata itemtype is fallback if the microdata itemtype of the CONTENT TYPE / ITEM are not set
			$microdata_itemtype = $item->params->get( 'microdata_itemtype') ? $item->params->get( 'microdata_itemtype') : $microdata_itemtype_cat;
			$microdata_itemtype_code = 'itemscope itemtype="http://schema.org/'.$microdata_itemtype.'"';
		?>

		<?php echo $intro_catblock ?
			'<div class="intro_catblock">'
				.($intro_catblock_title && @$globalcats[$item->rel_catid] ? $globalcats[$item->rel_catid]->title : '').
			'</div>' : ''; ?>


			<?php $oe_class = $rowtoggler ? 'odd' : 'even'; $n=-1; ?>

			<?php
				$img_force_dims_css = $img_auto_dims_css;
				if (!empty($item->image) && ($item_img_fit==0/* || $content_layout <= 3*/))
				{
					$img_force_dims_css .= ($item->image_w ? ' max-width:'. $item->image_w.'px; ' : '') . ($item->image_h ? ' max-height:'. $item->image_h.'px; ' : '');
				}

				if ($rowcount%$item_columns_std==0)
				{
					$oe_class = $oe_class=='odd' ? 'even' : 'odd';
					$rowtoggler = !$rowtoggler;
				}
				$rowcount++;
				$n++;
			?>

			<!-- BOF item -->	
			<div class="fc-item-block-standard-wrapper<?php echo $do_hlight; ?> <?php echo ($force_content_height_stan == 1) ? 'd-flex' : '' ;?> <?php echo ($load_masonry_std == 1) ? 'masonry' : '';?>"
				<?php echo $microdata_itemtype_code; ?>
				id="fc_newslist_item_<?php echo $i; ?>"
			>
			<div class="fc-item-block-standard-wrapper-innerbox <?php echo $fc_item_classes; ?> " >

			<article class="fc-item-standard <?php echo $container_class;?>">

				<!-- BOF beforeDisplayContent -->
				<?php if ($item->event->beforeDisplayContent) : ?>
					<aside class="fc_beforeDisplayContent ">
						<?php echo $item->event->beforeDisplayContent; ?>
					</aside>
				<?php endif; ?>
				<!-- EOF beforeDisplayContent -->

				<?php
					$header_shown =
						$this->params->get('show_comments_count', 1) ||
						$this->params->get('show_title', 1) || $item->event->afterDisplayTitle ||
						0; // ...
				?>

				<?php if ( $header_shown ) : ?>
				<header class="tool">
				<?php endif; ?>

				<?php if ($this->params->get('show_editbutton', 1)) : ?>

					<?php $editbutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::editbutton( $item, $this->params ) : ''; ?>
					<?php if ($editbutton) : ?>
						<div class="fc_edit_link btn"><?php echo $editbutton;?></div>
					<?php endif; ?>

					<?php $statebutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::statebutton( $item, $this->params ) : ''; ?>
					<?php if ($statebutton) : ?>
						<div class="fc_state_toggle_link btn"><?php echo $statebutton;?></div>
					<?php endif; ?>

				<?php endif; ?>

				<?php $deletebutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::deletebutton( $item, $this->params ) : ''; ?>
				<?php if ($deletebutton) : ?>
					<div class="fc_delete_link btn"><?php echo $deletebutton;?></div>
				<?php endif; ?>

				<?php $approvalbutton = empty($item->_fc_actions_buttons_rendered) ? flexicontent_html::approvalbutton( $item, $this->params ) : ''; ?>
				<?php if ($approvalbutton) : ?>
					<div class="fc_approval_request_link btn"><?php echo $approvalbutton;?></div>
				<?php endif; ?>

				<?php if ($this->params->get('show_comments_count')) : ?>
					<?php if ( isset($this->comments[ $item->id ]->total) ) : ?>
						<div <?php echo $_comments_container_params; ?> >
							<?php echo $this->comments[ $item->id ]->total; ?>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<?php echo $markup_tags; ?>

				<?php if ( $header_shown ) : ?>
				</header>
				<?php endif; ?>

				<!-- BOF item title -->
				<?php ob_start(); ?>

					<?php if ($this->params->get('show_title', 1)) : ?>
						<span class="fcitem_title_box">
							<h2 class="fcitem_title" itemprop="name">
							<?php if ($this->params->get('link_titles', 0)) : ?>
								<a href="<?php echo $link_url; ?>"><?php echo htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'); ?></a>
							<?php else : ?>
								<?php echo htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'); ?>
							<?php endif; ?>
							</h2>
						</span>
					<?php endif; ?>


					<?php if ($item->event->afterDisplayTitle) : ?>
					<!-- BOF afterDisplayTitle -->
						<div class="fc_afterDisplayTitle">
							<?php echo $item->event->afterDisplayTitle; ?>
						</div>
					<!-- EOF afterDisplayTitle -->
					<?php endif; ?>

				<?php $captured_title = ob_get_clean(); ?>
				<!-- EOF item title -->


				<!-- BOF item's image -->
				<?php ob_start(); ?>

					<?php if (!empty($item->image_rendered)) : ?>

						<figure class="image_standard">
							<?php if ($intro_link_image) : ?>
								<a href="<?php echo $link_url; ?>">
									<?php echo $item->image_rendered; ?>
								</a>
							<?php else : ?>
								<?php echo $item->image_rendered; ?>
							<?php endif; ?>
						</figure>


					<?php elseif (!empty($item->image)) : ?>

						<figure class="image_standard">
							<?php if ($intro_link_image) : ?>
								<a href="<?php echo $link_url; ?>">
									<?php echo (!empty($item->image_fc_size) && isset($item->image_fc_url) && $item->image_fc_url)
										? fc_cat_make_picture_from_thumbs($item->image_fc_urls ?? [], $item->image_fc_size, $item->image_fc_url, flexicontent_html::striptagsandcut($title_encoded, 60), $img_force_dims_css, $lazy_loading, $item->image_w, $item->image_h, (bool)$_intro_use_webp)
										: fc_cat_make_picture('', $item->image, flexicontent_html::striptagsandcut($title_encoded, 60), $img_force_dims_css, $lazy_loading, $item->image_w, $item->image_h, $_intro_use_webp, $item->image_raw_src ?? '', $item->image_base_url ?? ''); ?>
								</a>
							<?php else : ?>
								<?php echo (!empty($item->image_fc_size) && isset($item->image_fc_url) && $item->image_fc_url)
										? fc_cat_make_picture_from_thumbs($item->image_fc_urls ?? [], $item->image_fc_size, $item->image_fc_url, flexicontent_html::striptagsandcut($title_encoded, 60), $img_force_dims_css, $lazy_loading, $item->image_w, $item->image_h, (bool)$_intro_use_webp)
										: fc_cat_make_picture('', $item->image, flexicontent_html::striptagsandcut($title_encoded, 60), $img_force_dims_css, $lazy_loading, $item->image_w, $item->image_h, $_intro_use_webp, $item->image_raw_src ?? '', $item->image_base_url ?? ''); ?>
							<?php endif; ?>
						</figure>

					<?php endif; ?>

				<?php $captured_image = ob_get_clean(); $hasImage = (bool) trim($captured_image); ?>
				<!-- EOF item's image -->

				<?php echo $content_layout!=2 ? $captured_image : '';?>

				<!-- BOF item's content -->
				<div class="content_standard <?php echo $content_container_class;?>">

					<?php echo $captured_title; ?>


					<!-- BOF above-description-line1 block -->
					<?php if (isset($item->positions['above-description-line1'])) : ?>
					<div class="lineinfo line1">
						<?php foreach ($item->positions['above-description-line1'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<?php if ($field->label) : ?>
							<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
							<?php endif; ?>
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF above-description-line1 block -->

					<!-- BOF above-description-nolabel-line1 block -->
					<?php if (isset($item->positions['above-description-line1-nolabel'])) : ?>
					<div class="lineinfo line1">
						<?php foreach ($item->positions['above-description-line1-nolabel'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF above-description-nolabel-line1 block -->

					<!-- BOF above-description-line2 block -->
					<?php if (isset($item->positions['above-description-line2'])) : ?>
					<div class="lineinfo line2">
						<?php foreach ($item->positions['above-description-line2'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<?php if ($field->label) : ?>
							<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
							<?php endif; ?>
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF above-description-line2 block -->

					<!-- BOF above-description-nolabel-line2 block -->
					<?php if (isset($item->positions['above-description-line2-nolabel'])) : ?>
					<div class="lineinfo line2">
						<?php foreach ($item->positions['above-description-line2-nolabel'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF above-description-nolabel-line2 block -->


					<?php if ($intro_use_description) : ?>
					<div class="fc_block fcitem_text">
						<?php
						$desc_text = $this->params->get('intro_strip_html', 1)
							? flexicontent_html::striptagsandcut( $item->fields['text']->display, $intro_cut_text, $uncut_length )
							: $item->fields['text']->display;
						echo strlen($desc_text) ? '<p>' . $desc_text . '</p>' : '';
						?>
					</div>
					<?php endif; ?>

					<!-- BOF under-description-line1 block -->
					<?php if (isset($item->positions['under-description-line1'])) : ?>
					<div class="lineinfo line3">
						<?php foreach ($item->positions['under-description-line1'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<?php if ($field->label) : ?>
							<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
							<?php endif; ?>
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF under-description-line1 block -->

					<!-- BOF under-description-line1-nolabel block -->
					<?php if (isset($item->positions['under-description-line1-nolabel'])) : ?>
					<div class="lineinfo line3">
						<?php foreach ($item->positions['under-description-line1-nolabel'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF under-description-line1-nolabel block -->

					<!-- BOF under-description-line2 block -->
					<?php if (isset($item->positions['under-description-line2'])) : ?>
					<div class="lineinfo line4">
						<?php foreach ($item->positions['under-description-line2'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<?php if ($field->label) : ?>
							<span class="flexi label field_<?php echo $field->name; ?>"><?php echo $field->label; ?></span>
							<?php endif; ?>
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF under-description-line2 block -->

					<!-- BOF under-description-line2-nolabel block -->
					<?php if (isset($item->positions['under-description-line2-nolabel'])) : ?>
					<div class="lineinfo line4">
						<?php foreach ($item->positions['under-description-line2-nolabel'] as $field) : ?>
						<div class="element field_<?php echo $field->name; ?>">
							<div class="value field_<?php echo $field->name; ?>"><?php echo $field->display; ?></div>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<!-- EOF under-description-line2-nolabel block -->


					<?php
					$readmore_forced = $this->params->get('show_readmore', 1) == -1 || $this->params->get('intro_strip_html', 1) == 1 ;
					$readmore_shown  = $this->params->get('show_readmore', 1) && ($uncut_length > $intro_cut_text || strlen(trim($item->fulltext)) >= 1);
					$readmore_shown  = $readmore_shown || $readmore_forced;
					$footer_shown = $readmore_shown || $item->event->afterDisplayContent;
					$readmore_align  = $this->params->get('readmore_align', 'center');

					if ($intro_link_to_popup) $_tmpl_ = (strstr($link_url, '?') ? '&' : '?'). 'tmpl=component';
					?>


					<!-- Move the 'Read More' button based on the value of placement. 0/1: floated (right/left), 2/3: cleared (above/below), 4/5/6: overlayed (top/bottom/full) -->

					<?php if ( $footer_shown && $content_layout == 0 || $content_layout == 1 || $content_layout == 4 || $content_layout == 5 || $content_layout == 6) : ?>
					<footer class="fc_block">
					<?php endif; ?>
					<?php if ($readmore_shown && $content_layout == 0 || $content_layout == 1 || $content_layout == 4 || $content_layout == 5 || $content_layout == 6) : ?>
						<div class="fcitem_readon readmore <?php echo $readmore_align; ?>">
							<a href="<?php echo $link_url; ?>" class="<?php echo $readon_class; ?>" itemprop="url" <?php echo ($lead_link_to_popup ? 'onclick="var url = this.getAttribute(\'href\')+\''.$_tmpl_.'\'; fc_showDialog(url, \'fc_modal_popup_container\', 0, 0, 0, 0, {title: \'\'}); return false;"' : '');?> >
								<?php
								$read_more_text = $item->params->get('readmore')  ?  $item->params->get('readmore') : \Joomla\CMS\Language\Text::sprintf('FLEXI_READ_MORE', htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'));
								echo $readon_type === 1
									? '<img src="' . $readon_image . '" alt="' . \Joomla\CMS\Language\Text::sprintf('FLEXI_READ_MORE', htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8')) . '" />'
									: '<span class="icon-chevron-right"></span> ' . $read_more_text;
								?>
							</a>
						</div>
					<?php endif; ?>


					<?php if ( $footer_shown && $content_layout == 0 || $content_layout == 1 || $content_layout == 4 || $content_layout == 5 || $content_layout == 6) : ?>
					</footer>
					<?php endif; ?>

				</div> <!-- EOF item's content -->

				<?php if ( $footer_shown && $content_layout == 2 || $content_layout == 3) : ?>
					<footer class="fc_block">
					<?php endif; ?>
					<?php if ($readmore_shown && $content_layout == 2 || $content_layout == 3) : ?>
						<div class="fcitem_readon readmore <?php echo $readmore_align; ?>">
							<a href="<?php echo $link_url; ?>" class="<?php echo $readon_class; ?>" itemprop="url" <?php echo ($lead_link_to_popup ? 'onclick="var url = this.getAttribute(\'href\')+\''.$_tmpl_.'\'; fc_showDialog(url, \'fc_modal_popup_container\', 0, 0, 0, 0, {title: \'\'}); return false;"' : '');?> >
								<?php
								$read_more_text = $item->params->get('readmore')  ?  $item->params->get('readmore') : \Joomla\CMS\Language\Text::sprintf('FLEXI_READ_MORE', htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8'));
								echo $readon_type === 1
									? '<img src="' . $readon_image . '" alt="' . \Joomla\CMS\Language\Text::sprintf('FLEXI_READ_MORE', htmlspecialchars((string) $item->title, ENT_QUOTES, 'UTF-8')) . '" />'
									: '<span class="icon-chevron-right"></span> ' . $read_more_text;
								?>
							</a>
						</div>
					<?php endif; ?>


					<?php if ( $footer_shown && $content_layout == 2 || $content_layout == 3) : ?>
					</footer>
					<?php endif; ?>

				

				<!-- BOF afterDisplayContent -->
				<?php if ($item->event->afterDisplayContent) : ?>
						<aside class="fc_afterDisplayContent">
							<?php echo $item->event->afterDisplayContent; ?>
						</aside>
					<?php endif; ?>
					<!-- EOF afterDisplayContent -->

				<?php echo $content_layout ==2 ? $captured_image : '';?>

				</article>
			</div>  <!-- EOF wrapper-innerbox -->
			</div>  <!-- EOF wrapper -->
			<!-- EOF item -->


		<?php endfor; ?>

	</div>

	<!-- EOF DIV standard-block (standard items) -->


	<?php endif; ?>

</div>
<div class="clearfix"></div>

	<?php
	// We need this inside the loop since ... we may have multiple orderings thus we may
	// have multiple container (1 item list container per order) being effected by JS
	$js = ''
		;
	if (!defined('FLEXI_NO_SITE_ASSETS') && $js) $wa->addInline('script', $js);

	// ***********************************************************
	// Module specific styling (we use names containing module ID)
	// ***********************************************************

	$css = '';

	if (!defined('FLEXI_NO_SITE_ASSETS') && $css) $wa->addInline('css', $css);
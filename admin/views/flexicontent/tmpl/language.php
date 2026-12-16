<?php
/**
 * @version 1.5 stable $Id: language.php 1750 2013-09-03 20:50:59Z ggppdk $
 * @package Joomla
 * @subpackage FLEXIcontent
 * @copyright (C) 2009-2012 Emmanuel Danan - www.vistamedia.fr
 * @license GNU/GPL v2
 *
 * FLEXIcontent is a derivative work of the excellent QuickFAQ component
 * @copyright (C) 2008 Christoph Lukes
 * see www.schlu.net for more information
 *
 * FLEXIcontent is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */

defined('_JEXEC') or die('Restricted access');
?>

<style>
	form.lang_submit select#lang {  float:none;	margin:0px;  }
	form.lang_submit #missing { display: block; }
</style>

<script>
document.addEventListener('DOMContentLoaded', function ()
{
	const form = document.getElementById('adminForm');
	const log = form.querySelector('#log');
	const lang = form.querySelector('#lang');
	const archive = form.querySelector('#archive');
	const url = 'index.php?option=com_flexicontent&tmpl=component&format=raw&task=flexicontent.createlanguagepack';
	let current;

	async function load(method = '')
	{
		const request = new URLSearchParams({code: lang.value, '<?php echo \Joomla\CMS\Session\Session::getFormToken();?>': '1'});
		if (method) request.set('method', method);
		if (method === 'zip')
		{
			request.set('name', form.querySelector('#myname').value);
			request.set('email', form.querySelector('#myemail').value);
			request.set('web', form.querySelector('#website').value);
			request.set('message', form.querySelector('#message').value);
		}

		// A slow list response must never replace a newer selection or archive result.
		const controller = new AbortController();
		if (current) current.abort();
		current = controller;
		lang.disabled = archive.disabled = !!method;
		log.innerHTML = '<span class="ajax-loader"><\/span>';
		try
		{
			const response = await fetch(url, {method: 'POST', body: request, signal: controller.signal});
			if (!response.ok) throw new Error((response.status + ' ' + response.statusText).trim());
			const html = await response.text();
			if (current === controller) log.innerHTML = html;
		}
		catch (error)
		{
			if (current === controller) log.textContent = error.message;
		}
		finally
		{
			if (current === controller)
			{
				current = null;
				lang.disabled = archive.disabled = false;
			}
		}
	}

	lang.addEventListener('change', () => load());
	archive.addEventListener('click', () => load('zip'));
	log.addEventListener('click', event => {
		if (event.target.closest('#missing')) load('create');
	});
});
</script>

<div id="flexicontent">
<form action="" method="get" name="adminForm" id="adminForm" class="lang_submit">
	<table class="admintable" cellspacing="0" cellpadding="0" border="0" width="100%">
		<tr>
			<td valign="top">
				<table class="admintable" cellspacing="0" cellpadding="0" border="0" width="100%">
					<tr>
						<th colspan="2" style="text-align:left;">
							<label class="label" style="width: auto !important; max-width: 400px !important;">
								<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_TITLE' ); ?>
							</label>
						</th>
					</tr>
					<tr>
						<td class="key">
							<label for="lang">
								<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_CODE' ).':'; ?>
							</label>
						</td>
						<td>
							<?php echo $this->lists['languages']; ?>
						</td>
					</tr>
					<tr>
						<td class="key">
							<label for="myname">
								<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_NAME' ).':'; ?>
							</label>
						</td>
						<td>
							<input id="myname" name="myname" class="required" value="<?php echo htmlspecialchars((string) $this->fromname, ENT_QUOTES, 'UTF-8'); ?>" size="40" maxlength="100" />
						</td>
					</tr>
					<tr>
						<td class="key">
							<label for="myemail">
								<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_EMAIL' ).':'; ?>
							</label>
						</td>
						<td>
							<input id="myemail" name="myemail" class="required" value="<?php echo htmlspecialchars((string) $this->mailfrom, ENT_QUOTES, 'UTF-8'); ?>" size="40" maxlength="100" />
						</td>
					</tr>
					<tr>
						<td class="key">
							<label for="website">
								<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_WEBSITE' ).':'; ?>
							</label>
						</td>
						<td>
							<input id="website" name="website" class="required" value="<?php echo htmlspecialchars((string) $this->website, ENT_QUOTES, 'UTF-8'); ?>" size="40" maxlength="100" />
						</td>
					</tr>
					<tr>
						<td class="key">
							<label for="message">
								<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_MESSAGE' ).':'; ?>
							</label>
						</td>
						<td>
							<textarea id="message" name="message" cols="30" rows="10"></textarea>
						</td>
					</tr>
<!--
					<tr>
						<td class="key">
							<label for="published">
								<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_COMPLETE' ).':'; ?>
							</label>
						</td>
						<td>
							<?php
							$html = \Joomla\CMS\HTML\HTMLHelper::_('select.booleanlist', 'published', 'class="inputbox"', @$this->row->published );
							echo $html;
							?>
						</td>
					</tr>
-->
					<tr>
						<td>&nbsp;</td>
						<td>&nbsp;</td>
					</tr>
					<tr>
						<td align="right"><input id="archive" type="button" class="fc_button" value="<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_ARCHIVE' ); ?>" /></td>
						<td align="left"><input id="send" type="button" class="fc_button" value="<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_SEND' ); ?>" onclick="alert('NOT ALLOWED. Next revision will allow public usage or limit to authorized translators only')" /></td>
					</tr>
				</table>
			</td>
			<td valign="top">
				<table class="admintable" cellspacing="0" cellpadding="0" border="0" width="100%">
					<tr>
						<th style="text-align:left;" colspan="2">
							<label class="label" style="width: auto !important; max-width:400px !important;">
								<?php echo \Joomla\CMS\Language\Text::_( 'FLEXI_SEND_LANGUAGE_MISSING_FILES_TITLE' ); ?>
							</label>
						</th>
					</tr>
					<tr>
						<td>
							<div id="log" aria-live="polite" style="width:320px; display:block;">
								<?php if ( !is_array($this->lists['missing_lang']) ) : ?>
									<?php echo $this->lists['missing_lang']; ?>
								<?php else : ?>
									<?php
									$missing = & $this->lists['missing_lang'];
									$missing_str = '';
									if (@$missing['site']) $missing_str .= '<label class="label">Missing files (Frontend)</label> <br/>'. implode('<br/>', $missing['site']);
									if (@$missing['site'] && @$missing['admin']) $missing_str .= '<br/>';
									if (@$missing['admin']) $missing_str .= '<label class="label">Missing files (Backend)</label> <br/>'. implode('<br/>', $missing['admin']);
									echo $missing_str;
									?>
									<div class="fcclear"></div>
									<input id="missing" type="button" class="fc_button" value="<?php echo htmlspecialchars(\Joomla\CMS\Language\Text::_('FLEXI_SEND_LANGUAGE_ADD_MISSING'), ENT_QUOTES, 'UTF-8'); ?>" />
								<?php endif; ?>
							</div>
						</td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
<input type="hidden" name="option" value="com_flexicontent" />
<input type="hidden" name="view" value="flexicontent" />
</form>
</div>

<?php
//keep session alive while editing
\Joomla\CMS\HTML\HTMLHelper::_('behavior.keepalive');
?>
// Joomla restores the active panel when it renders each accordion. Listen on
// the document so this also works before DOM ready and after an AJAX refresh.
(function () {
	'use strict';

	function remember(event) {
		var panel = event.target;
		if (!panel.id || !panel.classList.contains('collapse') || !panel.parentElement) return;
		var group = panel.parentElement.closest('[id^="fcfilter_form_slider"], #menu-sliders-filter');
		if (!group) return;
		var search = group.id === 'menu-sliders-filter';
		if (!search && panel.id !== group.id + '_filters_slide') return;

		var name = search ? 'fc_active_TabSlideFilter' : 'fc_active_TabSlidePage';
		var state = {};
		try {
			var part = document.cookie.split('; ').find(function (pair) { return pair.indexOf(name + '=') === 0; });
			if (part) state = JSON.parse(decodeURIComponent(part.slice(name.length + 1)));
		} catch (e) { /* Replace invalid or expired state. */ }
		if (!state || typeof state !== 'object' || Array.isArray(state)) state = {};
		if (event.type === 'shown.bs.collapse') state[group.id] = panel.id;
		else if (state[group.id] === panel.id) delete state[group.id];
		else return;

		var paths = window.Joomla && Joomla.getOptions ? Joomla.getOptions('system.paths', {}) : {};
		var root = paths.root || '/';
		// Earlier releases could leave a more specific cookie ahead of the site cookie.
		if (part) {
			var path = location.pathname;
			while (path.length > root.length && path.indexOf(root === '/' ? '/' : root + '/') === 0) {
				document.cookie = name + '=; path=' + path + '; max-age=0; SameSite=Lax';
				path = path.slice(0, path.lastIndexOf('/'));
			}
		}
		document.cookie = name + '=' + encodeURIComponent(JSON.stringify(state))
			+ '; path=' + (paths.root || '/') + '; max-age=604800; SameSite=Lax';
	}

	document.addEventListener('shown.bs.collapse', remember);
	document.addEventListener('hidden.bs.collapse', remember);
})();

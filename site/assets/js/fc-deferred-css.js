/**
 * Applies the style sheets that are loaded without blocking the page (component option 'Non-blocking CSS / JS').
 *
 * Their 'onload' attribute does this, but a Content Security Policy can forbid inline event handlers:
 * the styles are then applied by this file.
 */
(function () {
	'use strict';

	var links = document.querySelectorAll('link[data-fc-deferred-css]');

	Array.prototype.forEach.call(links, function (link) {
		function apply() { link.media = 'all'; }

		// 'sheet' exists when the file is loaded already
		if (link.sheet) apply();
		else link.addEventListener('load', apply);
	});
})();

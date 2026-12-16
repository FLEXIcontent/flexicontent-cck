// Comments, lazy media and toggled fields can change the height of individual tiles.
function fcCreateMasonry(container, options) {
	var grid = new Masonry(container, options);
	var pending = false;

	function schedule() {
		if (pending) return;
		pending = true;
		window.requestAnimationFrame(function () {
			pending = false;
			if (container.isConnected) grid.layout();
		});
	}

	if (window.ResizeObserver) {
		var observer = new ResizeObserver(schedule);
		grid.getItemElements().forEach(function (tile) {
			observer.observe(tile);
		});
	}
	container.addEventListener('load', schedule, true);
	if (document.readyState !== 'complete') {
		window.addEventListener('load', schedule, {once: true});
	}
	return grid;
}

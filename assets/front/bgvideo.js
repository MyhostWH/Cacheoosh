/**
 * Cacheoosh: starts held Elementor background videos on the first interaction.
 * HtmlOptimizer::holdBackgroundVideo() swaps "video" for "classic" in data-settings and marks the element.
 */
(function () {
	var done = 0,
		ev = ["wheel", "pointerdown", "touchstart", "keydown", "mousemove"],
		o = { passive: true };

	function go() {
		if (done) return;
		done = 1;
		ev.forEach(function (e) {
			removeEventListener(e, go, o);
		});
		var f = window.elementorFrontend,
			$ = window.jQuery;
		document.querySelectorAll("[data-cacheoosh-bgv]").forEach(function (el) {
			el.removeAttribute("data-cacheoosh-bgv");
			el.setAttribute("data-settings", el.getAttribute("data-settings").replace('"background_background":"classic"', '"background_background":"video"'));
			if (f && f.elementsHandler && $) {
				$(el).removeData("settings");
				f.elementsHandler.runReadyTrigger($(el));
			}
		});
	}

	ev.forEach(function (e) {
		addEventListener(e, go, o);
	});
})();

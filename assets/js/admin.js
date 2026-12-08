/**
 * KMBK License Engine Admin Interactions (click-to-copy keys).
 */
(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('.kmbkle-copy-key').forEach(function (el) {
			el.addEventListener('click', function () {
				var text = this.textContent.trim();
				if (navigator.clipboard && text) {
					navigator.clipboard.writeText(text).then(function () {
						var prev = el.style.backgroundColor;
						el.style.backgroundColor = '#d1fae5';
						setTimeout(function () {
							el.style.backgroundColor = prev;
						}, 700);
					});
				}
			});
		});
	});
})();

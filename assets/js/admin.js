/**
 * KMBK License Engine Admin Interactions (copy keys, merge tags, toast auto-hide).
 */
(function () {
	'use strict';

	function copyText(text, onDone) {
		if (!navigator.clipboard || !text) {
			return;
		}
		navigator.clipboard.writeText(text).then(onDone).catch(function () {});
	}

	document.addEventListener('DOMContentLoaded', function () {
		// Dark mode toggle (persisted in localStorage, strictly scoped to .kmbkle-admin-wrap).
		var toggleBtn = document.getElementById('kmbkle-theme-toggle');
		var wrap = document.querySelector('.kmbkle-admin-wrap');
		if (toggleBtn && wrap) {
			toggleBtn.addEventListener('click', function () {
				var current = wrap.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
				var next = current === 'dark' ? 'light' : 'dark';
				wrap.setAttribute('data-theme', next);
				try {
					localStorage.setItem('kmbkle_theme', next);
				} catch (e) {}
			});
		}

		// Click-to-copy license keys & Ed25519 public key.
		document.querySelectorAll('.kmbkle-copy-key').forEach(function (el) {
			el.addEventListener('click', function () {
				var text = this.textContent.trim();
				copyText(text, function () {
					var prev = el.style.backgroundColor;
					el.style.backgroundColor = '#d1fae5';
					setTimeout(function () {
						el.style.backgroundColor = prev;
					}, 700);
				});
			});
		});

		// Explicit "Copy Key" / "Copy URL" buttons (supports data-copy-text or data-copy-target).
		document.querySelectorAll('.kmbkle-copy-btn').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var directText = btn.getAttribute('data-copy-text') || '';
				var target = document.getElementById(btn.getAttribute('data-copy-target') || '');
				var text = directText ? directText : (target ? target.textContent.trim() : '');
				var label = btn.querySelector('span');
				if (!text) {
					return;
				}
				copyText(text, function () {
					if (label) {
						var prev = label.textContent;
						label.textContent = 'Copied!';
						setTimeout(function () {
							label.textContent = prev;
						}, 1400);
					}
				});
			});
		});

		// Clickable merge-tag pills: copy & insert at cursor in target textarea.
		document.querySelectorAll('.kmbkle-merge-tag').forEach(function (pill) {
			pill.addEventListener('click', function () {
				var tag = pill.getAttribute('data-tag') || '';
				var target = document.getElementById(pill.getAttribute('data-target') || '');
				copyText(tag, function () {});
				if (target) {
					var start = target.selectionStart || target.value.length;
					var end = target.selectionEnd || target.value.length;
					target.value = target.value.slice(0, start) + tag + target.value.slice(end);
					target.focus();
					target.setSelectionRange(start + tag.length, start + tag.length);
				}
				var orig = pill.textContent;
				pill.textContent = 'Inserted!';
				setTimeout(function () {
					pill.textContent = orig;
				}, 900);
			});
		});

		// Auto-fade inline toast notification.
		document.querySelectorAll('.kmbkle-toast').forEach(function (toast) {
			setTimeout(function () {
				toast.style.opacity = '0';
				setTimeout(function () {
					toast.style.display = 'none';
				}, 350);
			}, 3500);
		});
	});
})();

(function () {
	'use strict';

	// Ask before destructive actions: any element with data-hiveshield-confirm.
	document.addEventListener('click', function (event) {
		var target = event.target.closest ? event.target.closest('[data-hiveshield-confirm]') : null;

		if (target && !window.confirm(target.getAttribute('data-hiveshield-confirm'))) {
			event.preventDefault();
		}
	});

	// Show the end date only for temporary blocks.
	document.addEventListener('DOMContentLoaded', function () {
		var radios = document.querySelectorAll('input[name="block_type"]');
		var row = document.getElementById('hiveshield-expiry-row');
		var input = document.getElementById('hs-expires');

		if (!radios.length || !row) {
			return;
		}

		function sync() {
			var temporary = false;

			Array.prototype.forEach.call(radios, function (radio) {
				if (radio.checked && radio.value === 'temporary') {
					temporary = true;
				}
			});

			row.style.display = temporary ? '' : 'none';

			if (input) {
				input.required = temporary;
			}
		}

		Array.prototype.forEach.call(radios, function (radio) {
			radio.addEventListener('change', sync);
		});

		sync();
	});
})();

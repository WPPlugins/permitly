/* Permitly admin: pick a cleared placeholder image in Settings. */
(function ($) {
	/* Arriving from "Finish setup" or "Edit programs…": bring the lists into view and focus the first empty one. */
	$(function () {
		if (location.hash !== '#permitly-lists') { return; }
		var $card = $('#permitly-lists');
		if (!$card.length) { return; }
		$card.addClass('permitly-flash');
		var miss = ($card.attr('data-missing') || '').split(' ')[0];
		var $t = miss ? $card.find('textarea[name=' + miss + ']') : $();
		if (!$t.length) { $t = $card.find('textarea').filter(function () { return !$.trim(this.value); }).first(); }
		if (!$t.length) { $t = $card.find('textarea[name=programs]'); }
		setTimeout(function () { $t.trigger('focus'); }, 150);
	});

	$(function () {
		var $box = $('.permitly-ph-pick');
		if (!$box.length || !window.wp || !wp.media) { return; }
		var frame;
		$box.on('click', '[data-permitly-ph-choose]', function (e) {
			e.preventDefault();
			if (!frame) {
				frame = wp.media({
					title: 'Choose a cleared placeholder image',
					button: { text: 'Use as placeholder' },
					multiple: false,
					library: { type: 'image', permitly_cleared: 1 }
				});
				frame.on('select', function () {
					var a = frame.state().get('selection').first().toJSON();
					var url = (a.sizes && (a.sizes.medium || a.sizes.full) || a).url;
					$box.find('[data-permitly-ph-input]').val(a.id);
					$box.find('[data-permitly-ph-prev]').empty().append($('<img alt="">').attr('src', url));
					$box.find('[data-permitly-ph-clear]').prop('hidden', false);
				});
				frame.on('open', function () { frame.content.mode('browse'); });
			}
			frame.open();
		});
		$box.on('click', '[data-permitly-ph-clear]', function (e) {
			e.preventDefault();
			$box.find('[data-permitly-ph-input]').val('0');
			$box.find('[data-permitly-ph-prev]').empty().append($('<span class="permitly-ph-gray">').text($('input[name=placeholder_text]').val()));
			$(this).prop('hidden', true);
		});
	});
})(jQuery);

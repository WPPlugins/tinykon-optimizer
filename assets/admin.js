/* TinyKon Optimizer admin */
(function ($) {
	'use strict';
	var C = window.TinyKonOpt || {};
	var nf = new Intl.NumberFormat(document.documentElement.lang || 'fa-IR', { maximumFractionDigits: 1 });

	function size(b) {
		if (b < 1024) return nf.format(b) + ' B';
		if (b < 1048576) return nf.format(b / 1024) + ' KB';
		return nf.format(b / 1048576) + ' MB';
	}

	function post(action, data) {
		return $.post(C.ajax, $.extend({ action: action, _ajax_nonce: C.nonce }, data || {}));
	}

	/* Settings: test connection */
	$(document).on('click', '[data-tkno-test]', function () {
		var $r = $('[data-tkno-test-result]').removeClass('is-ok is-err').text('در حال بررسی…');
		post('tinykon_test').done(function (res) {
			if (res.success) {
				var d = res.data;
				var free = d.unlimited ? 'نامحدود' : nf.format(d.free_used != null ? d.free_used : d.used) + ' از ' + nf.format(d.monthly_limit) + ' تصویر رایگان';
				var wallet = d.wallet_balance != null ? ' · کیف پول: ' + nf.format(d.wallet_balance) + ' تومان' : '';
				$r.addClass('is-ok').text('✓ متصل — این ماه: ' + free + wallet);
			} else {
				$r.addClass('is-err').text('✗ ' + res.data.message);
			}
		}).fail(function () { $r.addClass('is-err').text('✗ خطای شبکه'); });
	});

	/* Media library: single item */
	$(document).on('click', '[data-tkno-one]', function (e) {
		e.preventDefault();
		var $b = $(this), id = $b.data('tknoOne');
		var $cell = $b.closest('[data-tkno-cell]');
		$cell.addClass('is-busy');
		$b.text('در حال پردازش…');
		post('tinykon_one', { id: id, force: $b.data('force') ? 1 : 0 }).always(function (res) {
			$cell.removeClass('is-busy');
			if (res && res.data && res.data.html) $cell.replaceWith(res.data.html);
			if (res && !res.success && res.data) alert(res.data.message);
		});
	});

	$(document).on('click', '[data-tkno-restore]', function (e) {
		e.preventDefault();
		if (!confirm('فایل‌های اصلی بازگردانده شوند؟')) return;
		var $cell = $(this).closest('[data-tkno-cell]').addClass('is-busy');
		post('tinykon_restore', { id: $(this).data('tknoRestore') }).always(function (res) {
			$cell.removeClass('is-busy');
			if (res && res.success) $cell.replaceWith(res.data.html);
			else if (res && res.data) alert(res.data.message);
		});
	});

	/* Bulk page */
	var Bulk = {
		ids: [], done: 0, total: 0, running: false, inB: 0, outB: 0, cost: 0, workers: 2,

		start: function () {
			var self = this;
			if (self.running) return;
			$('[data-tkno-bulk-error]').prop('hidden', true);
			$('[data-tkno-bulk-start]').prop('disabled', true).text('در حال آماده‌سازی…');
			post('tinykon_bulk_ids', { all: $('[data-tkno-bulk-all]').is(':checked') ? 1 : 0 }).done(function (res) {
				if (!res.success) return self.fail(res.data.message);
				self.ids = res.data.ids;
				self.force = $('[data-tkno-bulk-all]').is(':checked');
				self.total = self.ids.length;
				self.done = 0;
				if (!self.total) {
					$('[data-tkno-bulk-start]').prop('disabled', false).text('شروع بهینه‌سازی');
					return self.progress('همه تصاویر بهینه هستند 🎉');
				}
				self.running = true;
				$('[data-tkno-progress], [data-tkno-log]').prop('hidden', false);
				$('[data-tkno-bulk-pause]').prop('hidden', false).text('توقف');
				$('[data-tkno-bulk-start]').text('در حال اجرا…');
				for (var i = 0; i < self.workers; i++) self.next();
			}).fail(function () { self.fail('خطای شبکه'); });
		},

		next: function () {
			var self = this;
			if (!self.running) return;
			var id = self.ids.shift();
			if (id === undefined) {
				if (self.done >= self.total) self.finish();
				return;
			}
			post('tinykon_one', { id: id, force: self.force ? 1 : 0 }).done(function (res) {
				self.done++;
				if (res.success) {
					self.row(res.data);
				} else {
					self.row({ id: id, title: '#' + id, error: res.data.message });
					if (res.data.fatal) {
						self.ids.unshift(id);
						self.done--;
						return self.fail(res.data.message, res.data.code);
					}
				}
				self.progress();
				self.next();
			}).fail(function () {
				self.done++;
				self.row({ id: id, title: '#' + id, error: 'خطای شبکه / زمان پاسخ' });
				self.progress();
				self.next();
			});
		},

		row: function (d) {
			var $tr = $('<tr/>');
			$tr.append($('<td/>').append(d.thumb ? $('<img/>', { src: d.thumb, width: 40, height: 40, css: { objectFit: 'cover', borderRadius: '6px' } }) : ''));
			$tr.append($('<td/>').text(d.title || ('#' + d.id)).append(d.format ? $('<span class="tkno-badge"/>').text(d.format) : ''));
			if (d.error) {
				$tr.append($('<td colspan="5" class="tkno-warn"/>').text(d.error));
			} else {
				this.inB += d.in; this.outB += d.out;
				var pct = d.in ? (1 - d.out / d.in) * 100 : 0;
				$tr.append($('<td/>').text(nf.format(d.sizes) + (d.skipped ? ' (قبلاً)' : '')));
				$tr.append($('<td/>').text(size(d.in)));
				$tr.append($('<td/>').text(size(d.out)));
				$tr.append($('<td class="tkno-ok"/>').text('−' + nf.format(pct) + '٪'));
				this.cost += d.cost && !d.skipped ? d.cost : 0;
				$tr.append($('<td/>').text(d.cost && !d.skipped ? nf.format(d.cost) + ' تومان' : 'رایگان'));
				if (d.errors && d.errors.length) $tr.find('td').eq(1).append($('<div class="tkno-warn"/>').text(d.errors.length + ' اندازه با خطا'));
			}
			$('[data-tkno-log] tbody').prepend($tr);
		},

		progress: function (msg) {
			var pct = this.total ? Math.round(this.done / this.total * 100) : 100;
			$('[data-tkno-bar]').css('width', pct + '%');
			$('[data-tkno-progress-text]').text(msg || (nf.format(this.done) + ' از ' + nf.format(this.total) + ' · ' + size(Math.max(0, this.inB - this.outB)) + ' صرفه‌جویی' + (this.cost ? ' · ' + nf.format(this.cost) + ' تومان از کیف پول' : '')));
			$('[data-tkno-pending]').text(nf.format(Math.max(0, this.total - this.done)));
		},

		pause: function () {
			if (this.running) {
				this.running = false;
				$('[data-tkno-bulk-pause]').text('ادامه');
				$('[data-tkno-bulk-start]').text('متوقف شد');
			} else {
				this.running = true;
				$('[data-tkno-bulk-pause]').text('توقف');
				$('[data-tkno-bulk-start]').text('در حال اجرا…');
				for (var i = 0; i < this.workers; i++) this.next();
			}
		},

		finish: function () {
			this.running = false;
			$('[data-tkno-bulk-pause]').prop('hidden', true);
			$('[data-tkno-bulk-start]').prop('disabled', false).text('شروع دوباره');
			this.progress('تمام شد ✓ ' + nf.format(this.total) + ' تصویر · ' + size(Math.max(0, this.inB - this.outB)) + ' صرفه‌جویی');
		},

		fail: function (msg, code) {
			this.running = false;
			$('[data-tkno-bulk-pause]').prop('hidden', true);
			$('[data-tkno-bulk-start]').prop('disabled', false).text('ادامه بهینه‌سازی');
			var $p = $('[data-tkno-bulk-error]').prop('hidden', false).find('p').text(msg);
			if ((code === 'payment_required' || code === 'quota_exceeded') && C.topup) {
				$p.append(' ').append($('<a class="button button-small" target="_blank" rel="noopener"/>').attr('href', C.topup).text(code === 'payment_required' ? 'شارژ کیف پول ↗' : 'مدیریت حساب ↗'));
			}
		}
	};

	$(document).on('click', '[data-tkno-bulk-start]', function () { Bulk.start(); });
	$(document).on('click', '[data-tkno-bulk-pause]', function () { Bulk.pause(); });
	window.TinyKonBulk = Bulk;
})(jQuery);

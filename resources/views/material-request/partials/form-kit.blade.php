{{--
    Perlengkapan bersama form Material Request & Template Material:
      - nomor langkah di judul kartu (.mr-step-no[data-step]) -> ✓ bila lengkap
      - bilah aksi menempel di bawah untuk layar < 1200px (.mr-actionbar)
      - peringatan perubahan belum disimpan (beforeunload) + Ctrl+S
      - validasi di tempat (MrFormKit.invalid) — toast hanya pelengkap
    JS: MrFormKit.init({ root: '#form-root', save: fn }); MrFormKit.ready() setelah isi awal dimuat.
--}}
<style>
    .mr-step-no { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 50%; margin-right: 8px; font-size: 11.5px; font-weight: 700; background: #e5e7eb; color: var(--text-secondary, #374151); transition: background-color .15s; }
    .mr-step-no.is-complete { background: var(--accent); color: #fff; }
    .mr-actionbar { position: sticky; bottom: 0; z-index: 20; margin-top: 12px; padding: 10px 12px; display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; background: var(--card, #fff); border: 1px solid var(--card-border); border-radius: var(--radius-sm, 8px); box-shadow: 0 -6px 16px rgba(15, 23, 42, .08); }
    .mr-actionbar .mr-ab-info { font-size: 12.5px; color: var(--text-muted); }
    .mr-actionbar .mr-ab-info strong { color: var(--text-primary); }
    .select2-container .select2-selection.mr-invalid { border-color: var(--danger, #dc3545) !important; }
</style>

@push('page-scripts')
<script>
var MrFormKit = (function() {
    var dirty = false, isReady = false, saveFn = null;

    function markDirty() { if (isReady) dirty = true; }

    return {
        init: function(opts) {
            saveFn = opts.save;
            $(document).on('input change', opts.root + ' :input', markDirty);
            $(document).on('change', opts.root + ' :input', function() {
                $(this).removeClass('is-invalid');
                if ($(this).hasClass('select2-hidden-accessible')) $(this).next('.select2').find('.select2-selection').removeClass('mr-invalid');
            });
            window.addEventListener('beforeunload', function(e) {
                if (!dirty) return;
                e.preventDefault();
                e.returnValue = '';
            });
            // Ctrl+S / Cmd+S = simpan (tidak saat popup terbuka).
            $(document).on('keydown', function(e) {
                if ((e.ctrlKey || e.metaKey) && String(e.key).toLowerCase() === 's') {
                    e.preventDefault();
                    if (!$('.modal.show').length && saveFn) saveFn();
                }
            });
        },
        ready: function() { isReady = true; dirty = false; },
        markDirty: markDirty,
        clean: function() { dirty = false; },
        // Nomor langkah berubah menjadi ✓ bila bagian sudah lengkap.
        step: function(name, complete) {
            var $s = $('.mr-step-no[data-step="' + name + '"]');
            $s.toggleClass('is-complete', !!complete).html(complete ? '<i class="fa fa-check"></i>' : $s.data('no'));
        },
        // Tandai field wajib yang kosong, gulir & fokus ke sana, toast sebagai pelengkap.
        invalid: function(selector, message) {
            var $el = $(selector).addClass('is-invalid');
            var $focus = $el;
            if ($el.hasClass('select2-hidden-accessible')) {
                $focus = $el.next('.select2').find('.select2-selection').addClass('mr-invalid');
            }
            if ($focus.length) {
                $focus[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                setTimeout(function() { $el.hasClass('select2-hidden-accessible') ? $el.select2('open') : $el.trigger('focus'); }, 250);
            }
            toastr.error(message);
            return false;
        }
    };
})();
</script>
@endpush

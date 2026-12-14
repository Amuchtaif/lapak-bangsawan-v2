<?php
// includes/admin/po_common.php — bagian bersama halaman Pre-Order & Delivery Order (PODO-04, NEXUS).
// Dipakai: admin/preorders.php, admin/delivery_orders.php. Berisi format tanggal/berat/rupiah (tanpa setlocale/strftime),
// status DO turunan (design D7), tab, strip tanggal, dan JS pemanggil admin/do_api/*.

if (!function_exists('po_id_date')) {

    /** Tanggal Indonesia dari 'Y-m-d'. style: short "Sen, 14 Des" | mid "Senin, 14 Des" | long "Senin, 14 Des 2026" | full "Senin, 14 Desember 2026". */
    function po_id_date(?string $ymd, string $style = 'short'): string
    {
        $dt = $ymd ? DateTimeImmutable::createFromFormat('!Y-m-d', $ymd) : false;
        if (!$dt) {
            return (string) $ymd;
        }
        $dayFull = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
        $dayShort = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
        $monShort = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
        $monFull = [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];
        $n = (int) $dt->format('N');
        $d = (int) $dt->format('j');
        $m = (int) $dt->format('n');
        $y = $dt->format('Y');
        switch ($style) {
            case 'full':
                return "{$dayFull[$n]}, $d {$monFull[$m]} $y";
            case 'long':
                return "{$dayFull[$n]}, $d {$monShort[$m]} $y";
            case 'mid':
                return "{$dayFull[$n]}, $d {$monShort[$m]}";
            default:
                return "{$dayShort[$n]}, $d {$monShort[$m]}";
        }
    }

    /** Berat dalam koma desimal, maks 3 angka, nol di belakang dihapus: 1,5 · 2 · 1,085. */
    function po_fmt_kg($n): string
    {
        $s = rtrim(rtrim(number_format((float) $n, 3, ',', ''), '0'), ',');
        return $s === '' ? '0' : $s;
    }

    /** "4 kg + 2 pcs" dari totals_by_unit (['kg'=>['ordered'=>..,'actual'=>..]]); $key 'ordered' | 'actual'; satuan bernilai 0 dilewati. */
    function po_units_text(array $by_unit, string $key = 'ordered'): string
    {
        $parts = [];
        foreach ($by_unit as $unit => $v) {
            if ((float) ($v[$key] ?? 0) > 0) {
                $parts[] = po_fmt_kg($v[$key]) . ' ' . $unit;
            }
        }
        return $parts ? implode(' + ', $parts) : '0';
    }

    function po_rp($n): string
    {
        return 'Rp ' . number_format((float) $n, 0, ',', '.');
    }

    function po_e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /** Tanggal Y-m-d valid atau null. */
    function po_valid_date($v): ?string
    {
        $s = is_scalar($v) ? trim((string) $v) : '';
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        return ($d && $d->format('Y-m-d') === $s) ? $s : null;
    }

    function po_today(): string
    {
        return date('Y-m-d');
    }

    function po_shift_date(string $ymd, int $days): string
    {
        return (new DateTimeImmutable($ymd))->modify(($days >= 0 ? '+' : '') . $days . ' day')->format('Y-m-d');
    }

    /** Label relatif: Hari ini / Besok / Lusa / "Sen, 14 Des". */
    function po_rel_label(string $ymd): string
    {
        $diff = (int) (new DateTimeImmutable(po_today()))->diff(new DateTimeImmutable($ymd))->format('%r%a');
        if ($diff === 0) {
            return 'Hari ini';
        }
        if ($diff === 1) {
            return 'Besok';
        }
        if ($diff === 2) {
            return 'Lusa';
        }
        return po_id_date($ymd);
    }

    /** Keadaan DO turunan (tanpa enum baru): weigh | ready | dispatched | delivered | cancelled. */
    function po_do_state(array $do): array
    {
        $st = $do['status'] ?? 'draft';
        $map = [
            'delivered' => ['label' => 'Diterima', 'icon' => 'check_circle', 'cls' => 'bg-green-50 text-green-700 border-green-200 dark:bg-green-900/10 dark:text-green-400 dark:border-green-800'],
            'dispatched' => ['label' => 'Dikirim', 'icon' => 'local_shipping', 'cls' => 'bg-blue-50 text-blue-700 border-blue-200 dark:bg-blue-900/10 dark:text-blue-400 dark:border-blue-800'],
            'cancelled' => ['label' => 'Batal', 'icon' => 'cancel', 'cls' => 'bg-red-50 text-red-700 border-red-200 dark:bg-red-900/10 dark:text-red-400 dark:border-red-800'],
            'weigh' => ['label' => 'Perlu ditimbang', 'icon' => 'scale', 'cls' => 'bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-900/10 dark:text-amber-400 dark:border-amber-800'],
            'ready' => ['label' => 'Siap kirim', 'icon' => 'inventory_2', 'cls' => 'bg-cyan-50 text-cyan-700 border-cyan-200 dark:bg-cyan-900/10 dark:text-cyan-400 dark:border-cyan-800'],
        ];
        if ($st === 'delivered' || $st === 'dispatched' || $st === 'cancelled') {
            $key = $st;
        } else {
            $need = 0;
            $done = 0;
            foreach (($do['items'] ?? []) as $it) {
                if (!empty($it['requires_weighing'])) {
                    $need++;
                    if (!empty($it['weighed'])) {
                        $done++;
                    }
                }
            }
            $key = ($need === 0 || $done >= $need) ? 'ready' : 'weigh';
        }
        return ['key' => $key] + $map[$key];
    }

    function po_badge(string $label, string $icon, string $cls): string
    {
        $i = $icon !== '' ? '<span class="material-icons-round text-[12px]">' . po_e($icon) . '</span>' : '';
        return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-bold border uppercase tracking-wider whitespace-nowrap ' . $cls . '">' . $i . po_e($label) . '</span>';
    }

    function po_pay_badge(bool $isCod): string
    {
        return $isCod
            ? po_badge('COD', '', 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border-emerald-500/10')
            : po_badge('Transfer', '', 'bg-blue-500/10 text-blue-600 dark:text-blue-400 border-blue-500/10');
    }

    /** Tombol "Input PO Manual" (header halaman Pre-Order & DO). */
    function po_manual_button(string $date): string
    {
        return '<a href="' . BASE_URL . 'admin/preorder_new?date=' . po_e($date) . '" class="inline-flex items-center justify-center gap-2 min-h-[44px] px-4 rounded-lg bg-primary text-white text-sm font-bold hover:bg-blue-700"><span class="material-icons-round text-[18px]">add_circle</span> Input PO Manual</a>';
    }

    /** Nama kurir yang pernah dipakai (untuk datalist). */
    function po_courier_names(mysqli $conn): array
    {
        $names = [];
        // GROUP BY (bukan DISTINCT) agar ORDER BY MAX(id) valid di ONLY_FULL_GROUP_BY (MySQL 8) dan MariaDB.
        $res = $conn->query("SELECT courier_name FROM delivery_orders WHERE courier_name IS NOT NULL AND courier_name <> '' GROUP BY courier_name ORDER BY MAX(id) DESC LIMIT 30");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $names[] = $r['courier_name'];
            }
        }
        return $names;
    }

    /** Isi <head> untuk halaman admin PO/DO (pola admin/orders.php). */
    function po_render_head(string $title): void
    {
        ?>
        <meta charset="utf-8" />
        <meta content="width=device-width, initial-scale=1.0" name="viewport" />
        <meta name="csrf-token" content="<?= po_e(csrf_token()) ?>" />
        <title><?= po_e($title) ?> - Lapak Bangsawan</title>
        <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
        <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap" rel="stylesheet" />
        <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
        <script>
            tailwind.config = {
                darkMode: "class",
                theme: {
                    extend: {
                        colors: {
                            "primary": "#0d59f2",
                            "background-light": "#f5f6f8",
                            "background-dark": "#101622",
                            "surface-light": "#ffffff",
                            "surface-dark": "#1e293b",
                        },
                        fontFamily: { "display": ["Inter", "sans-serif"] },
                    },
                },
            }
        </script>
        <style>
            ::-webkit-scrollbar { width: 6px; height: 6px; }
            ::-webkit-scrollbar-track { background: transparent; }
            ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 3px; }
            .dark ::-webkit-scrollbar-thumb { background: #475569; }
            .tabular-nums { font-variant-numeric: tabular-nums; }
        </style>
        <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
        <?php
    }

    /** Tab halaman: Rekap PO | Delivery Order. */
    function po_render_tabs(string $active, string $date, int $doCount = 0): void
    {
        $q = '?date=' . urlencode($date);
        $tab = function (string $key, string $label, string $href, ?int $badge) use ($active): string {
            $on = $active === $key;
            $cls = $on ? 'text-primary font-bold border-b-2 border-primary -mb-px' : 'text-slate-500 hover:text-slate-800 dark:hover:text-slate-200';
            $b = $badge !== null ? '<span class="ml-1.5 inline-flex min-w-[20px] h-5 px-1.5 items-center justify-center rounded-full bg-slate-100 dark:bg-slate-800 text-[11px] font-bold text-slate-600 dark:text-slate-300">' . $badge . '</span>' : '';
            return '<a href="' . $href . '" class="px-4 py-3 text-sm min-h-[44px] inline-flex items-center ' . $cls . '">' . $label . $b . '</a>';
        };
        echo '<nav class="flex gap-1 border-b border-slate-200 dark:border-slate-800 overflow-x-auto" aria-label="Pre-Order dan Delivery Order">';
        echo $tab('rekap', 'Rekap PO', BASE_URL . 'admin/preorders' . $q, null);
        echo $tab('do', 'Delivery Order', BASE_URL . 'admin/delivery_orders' . $q, $doCount);
        echo '</nav>';
    }

    /** Strip pemilih tanggal (hari ini … H+7) + input "Tanggal lain". $counts: ['Y-m-d' => jumlah pesanan]. */
    function po_render_date_strip(string $base, string $date, array $counts): void
    {
        $today = po_today();
        echo '<div class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-4">';
        echo '<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-3">';
        echo '<h2 class="text-sm font-bold text-slate-900 dark:text-white">Tanggal Kirim</h2>';
        echo '<label class="flex items-center gap-2 text-xs text-slate-500">Tanggal lain';
        echo '<input type="date" value="' . po_e($date) . '" aria-label="Pilih tanggal lain" onchange="if(this.value){location.href=\'' . po_e($base) . '?date=\'+this.value}" class="min-h-[40px] rounded-lg border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"></label>';
        echo '</div>';
        echo '<div class="flex gap-2 overflow-x-auto snap-x pb-1">';
        for ($i = 0; $i <= 7; $i++) {
            $d = po_shift_date($today, $i);
            $n = (int) ($counts[$d] ?? 0);
            $on = $d === $date;
            $cls = $on ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800';
            $p = explode(', ', po_id_date($d));
            $dt = new DateTimeImmutable($d);
            echo '<a href="' . po_e($base) . '?date=' . $d . '" class="snap-start shrink-0 w-[92px] rounded-xl border px-2 py-2.5 text-center min-h-[84px] flex flex-col items-center justify-center gap-0.5 transition-all ' . $cls . '"' . ($on ? ' aria-current="date"' : '') . '>';
            echo '<span class="text-[11px] font-semibold uppercase tracking-wide ' . ($on ? 'text-primary' : 'text-slate-500') . '">' . po_e($i === 0 ? 'Hari ini' : $p[0]) . '</span>';
            echo '<span class="text-xl font-black leading-none ' . ($on ? 'text-primary' : 'text-slate-900 dark:text-white') . '">' . (int) $dt->format('j') . '</span>';
            echo '<span class="text-[11px] ' . ($on ? 'text-primary' : 'text-slate-500') . '">' . po_e(explode(' ', $p[1])[1] ?? '') . '</span>';
            echo '<span class="text-[10px] font-bold whitespace-nowrap ' . ($n > 0 ? 'text-indigo-700 dark:text-indigo-300' : 'text-slate-400') . '">' . ($n > 0 ? $n . ' pesanan' : 'kosong') . '</span>';
            echo '</a>';
        }
        echo '</div></div>';
    }

    /** JS bersama: pemanggil do_api, toast, dialog kirim/diterima/Biteship. Dicetak sekali per halaman. */
    function po_render_common_js(array $courierNames): void
    {
        ?>
        <datalist id="kurir-list">
            <?php foreach ($courierNames as $cn): ?>
                <option value="<?= po_e($cn) ?>"></option>
            <?php endforeach; ?>
        </datalist>
        <script>
            const PO_CSRF = <?= json_encode(csrf_token()) ?>;
            const PO_API = <?= json_encode(BASE_URL . 'admin/do_api/', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const PO_BASE = <?= json_encode(BASE_URL . 'admin/', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const poEsc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const poRp = (n) => 'Rp ' + new Intl.NumberFormat('id-ID').format(Math.round(n));

            async function poPost(endpoint, data, base) {
                try {
                    const asForm = !!base;
                    const res = await fetch((base || PO_API) + endpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: Object.assign({ 'X-CSRF-Token': PO_CSRF, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, asForm ? { 'Content-Type': 'application/x-www-form-urlencoded' } : { 'Content-Type': 'application/json' }),
                        body: asForm ? new URLSearchParams(data).toString() : JSON.stringify(data)
                    });
                    let j = null;
                    try { j = await res.json(); } catch (_) { }
                    const ok = !!(j && (j.ok === true || j.success === true));
                    const msg = (j && (j.message || (j.error && j.error.message))) || (res.status >= 500 ? 'Terjadi kesalahan. Silakan coba lagi.' : 'Permintaan ditolak (' + res.status + ').');
                    const code = (j && j.error && j.error.code) || '';
                    // Petunjuk tindakan per kode galat (pesan dasar dari server sudah berbahasa Indonesia)
                    const hints = {
                        order_status_invalid: ' Status pesanan tidak sesuai; muat ulang halaman lalu cek statusnya.',
                        reason_required: ' Isi alasan pembatalan.',
                        courier_required: ' Isi nama kurir lalu coba lagi.'
                    };
                    return { ok, status: res.status, data: j || {}, message: ok ? msg : (msg + (hints[code] || '')), code };
                } catch (e) {
                    return { ok: false, status: 0, data: {}, message: 'Periksa koneksi internet Anda, lalu coba lagi.', code: 'network' };
                }
            }

            // Alias ke toast admin (assets/admin/toast.js). Tanda tangan lama dipertahankan
            // agar pemanggil poToast(msg, icon) tidak perlu diubah.
            function poToast(msg, icon) {
                return Toast.show({ type: icon || 'success', message: String(msg) });
            }
            // Antrean lintas redirect: toast.js membaca kunci lama 'po_toast' saat halaman dimuat.
            function poFlash(msg) { sessionStorage.setItem('po_toast', msg); }

            function poBusy(btn, on) {
                if (!btn) return;
                btn.disabled = on;
                btn.classList.toggle('opacity-60', on);
                btn.classList.toggle('cursor-wait', on);
            }

            // Kirim (kurir internal wajib nama kurir; Biteship memesan kurir dulu dengan berat aktual).
            // d = {id, orderId, number, orderNumber, customer, method, courier, isCod, total, tracking}
            async function poDispatch(d, btn) {
                const internal = d.method === 'internal';
                const lines = '<p class="text-sm text-slate-600">' + poEsc(d.number) + ' · ' + poEsc(d.customer) + '</p>'
                    + '<p class="text-sm text-slate-600 mt-1">' + (d.isCod ? 'COD <strong>' + poRp(d.total) + '</strong>' : 'Transfer — tidak ditagih') + '</p>';
                const form = internal
                    ? lines + '<div class="mt-4 text-left"><label class="block text-xs font-semibold text-slate-600 mb-1">Nama kurir</label>'
                    + '<input id="po-courier" list="kurir-list" value="' + poEsc(d.courier || '') + '" autocomplete="off" placeholder="Mis. Andi" class="w-full min-h-[48px] rounded-lg border border-slate-300 px-3 text-base"></div>'
                    : lines + '<p class="text-xs text-slate-500 mt-3">Kurir Biteship dipesan dengan berat aktual hasil timbang.</p>';
                const r = await Swal.fire({
                    title: internal ? 'Kirim pesanan ini?' : 'Pesan kurir Biteship?',
                    html: form, showCancelButton: true, confirmButtonColor: '#0d59f2',
                    confirmButtonText: internal ? 'Ya, kirim' : 'Ya, pesan', cancelButtonText: 'Batal',
                    preConfirm: () => {
                        if (!internal) return { courier: null };
                        const v = (document.getElementById('po-courier').value || '').trim();
                        if (!v) { Swal.showValidationMessage('Isi nama kurir dulu.'); return false; }
                        return { courier: v };
                    }
                });
                if (!r.isConfirmed) return;
                poBusy(btn, true);
                if (!internal) {
                    // Pesan Biteship (alur lama, kini memakai berat aktual) → lalu tandai DO dikirim.
                    const b = await poPost('process_shipping.php', { order_id: d.orderId }, PO_BASE + 'shipping_api/');
                    if (!b.ok) { poBusy(btn, false); return Toast.error(b.message, 'Gagal memesan Biteship'); }
                }
                const res = await poPost('dispatch.php', { do_id: d.id, courier_name: r.value.courier });
                poBusy(btn, false);
                if (!res.ok) {
                    return Toast.error(res.message, 'Gagal mengirim pesanan');
                }
                poFlash(d.number + ' dikirim.');
                location.reload();
            }

            // Batalkan DO (hanya draft). Alasan wajib; stok hasil timbang dikembalikan oleh server.
            // d = {id, number, customer, weighed (ada item yang sudah ditimbang)}
            async function poCancelDo(d, btn) {
                const r = await Swal.fire({
                    title: 'Batalkan ' + poEsc(d.number) + '?',
                    html: '<p class="text-sm text-slate-600">' + poEsc(d.customer) + '</p>'
                        + '<div class="mt-3 rounded-lg bg-amber-50 border border-amber-200 p-3 text-left text-xs text-amber-900">'
                        + (d.weighed ? 'Stok hasil timbang <strong>dikembalikan</strong>. ' : '')
                        + 'DO yang sudah dibatalkan tidak bisa dipakai lagi. Pesanan juga dibatalkan.</div>'
                        + '<div class="mt-3 text-left"><label class="block text-xs font-semibold text-slate-600 mb-1">Alasan pembatalan (wajib)</label>'
                        + '<textarea id="po-reason" rows="3" maxlength="300" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-base" placeholder="Mis. pelanggan membatalkan"></textarea></div>',
                    showCancelButton: true, confirmButtonColor: '#dc2626', confirmButtonText: 'Ya, batalkan DO', cancelButtonText: 'Tidak jadi',
                    preConfirm: () => {
                        const v = (document.getElementById('po-reason').value || '').trim();
                        if (v.length < 3) { Swal.showValidationMessage('Isi alasan pembatalan (minimal 3 huruf).'); return false; }
                        return { reason: v };
                    }
                });
                if (!r.isConfirmed) return;
                poBusy(btn, true);
                const res = await poPost('cancel.php', { do_id: d.id, reason: r.value.reason });
                poBusy(btn, false);
                if (!res.ok) {
                    return Toast.error(res.message, 'DO tidak bisa dibatalkan');
                }
                poFlash(d.number + ' dibatalkan' + (d.weighed ? ', stok dikembalikan.' : '.'));
                location.reload();
            }

            // Diterima: nama penerima (opsional) + khusus COD konfirmasi uang tunai (UI saja).
            async function poDeliver(d, btn) {
                const cod = d.isCod ? '<label class="flex items-start gap-3 mt-4 text-left text-sm text-slate-700"><input id="po-cash" type="checkbox" class="size-5 mt-0.5 rounded"><span>Uang tunai <strong>' + poRp(d.total) + '</strong> sudah diterima kurir</span></label>' : '';
                const r = await Swal.fire({
                    title: 'Konfirmasi Diterima',
                    html: '<p class="text-sm text-slate-600">' + poEsc(d.number) + ' · ' + poEsc(d.customer) + '</p>'
                        + '<div class="mt-4 text-left"><label class="block text-xs font-semibold text-slate-600 mb-1">Nama penerima (opsional)</label>'
                        + '<input id="po-receiver" autocomplete="off" class="w-full min-h-[48px] rounded-lg border border-slate-300 px-3 text-base"></div>' + cod
                        + '<p class="text-xs text-slate-500 mt-4">Pesanan akan berstatus Selesai dan masuk laporan.</p>',
                    showCancelButton: true, confirmButtonColor: '#059669', confirmButtonText: 'Tandai Diterima', cancelButtonText: 'Batal',
                    preConfirm: () => {
                        if (d.isCod && !document.getElementById('po-cash').checked) { Swal.showValidationMessage('Centang konfirmasi uang tunai dulu.'); return false; }
                        return { receiver: (document.getElementById('po-receiver').value || '').trim() };
                    }
                });
                if (!r.isConfirmed) return;
                poBusy(btn, true);
                const res = await poPost('deliver.php', { do_id: d.id, receiver_name: r.value.receiver });
                poBusy(btn, false);
                if (!res.ok) {
                    return Toast.error(res.message, 'Gagal menandai diterima');
                }
                poFlash(d.number + ' diterima. Pesanan selesai.');
                location.reload();
            }
        </script>
        <?php
    }
}

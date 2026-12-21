<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require_once ROOT_PATH . "helpers/image_upload.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

$current_user_id = (int) ($_SESSION['user_id'] ?? 0);
$action = (string) ($_GET['action'] ?? 'list');
$form_mode = (($_GET['mode'] ?? 'single') === 'monthly') ? 'monthly' : 'single';

$allowed_categories = [
    'Pembelian Bahan Baku',
    'Sewa & Utilitas',
    'Gaji Karyawan',
    'Marketing',
    'Perlengkapan',
    'Lainnya',
];

$monthly_default_rows = [
    ['category' => 'Sewa & Utilitas', 'description' => 'Listrik, air, internet, atau sewa tempat'],
    ['category' => 'Gaji Karyawan', 'description' => 'Gaji / upah karyawan bulanan'],
    ['category' => 'Marketing', 'description' => 'Iklan, promosi, atau konten'],
    ['category' => 'Perlengkapan', 'description' => 'Kemasan, es batu, alat kerja'],
    ['category' => 'Lainnya', 'description' => 'Biaya operasional lain'],
];

$category_meta = [
    'Pembelian Bahan Baku' => ['dot' => 'bg-amber-500', 'text' => 'text-amber-700 dark:text-amber-300', 'bar' => 'bg-amber-500'],
    'Sewa & Utilitas'      => ['dot' => 'bg-blue-500', 'text' => 'text-blue-700 dark:text-blue-300', 'bar' => 'bg-blue-500'],
    'Gaji Karyawan'        => ['dot' => 'bg-violet-500', 'text' => 'text-violet-700 dark:text-violet-300', 'bar' => 'bg-violet-500'],
    'Marketing'            => ['dot' => 'bg-rose-500', 'text' => 'text-rose-700 dark:text-rose-300', 'bar' => 'bg-rose-500'],
    'Perlengkapan'         => ['dot' => 'bg-emerald-500', 'text' => 'text-emerald-700 dark:text-emerald-300', 'bar' => 'bg-emerald-500'],
    'Lainnya'              => ['dot' => 'bg-slate-400', 'text' => 'text-slate-600 dark:text-slate-300', 'bar' => 'bg-slate-400'],
];

// Helper: parse Rupiah string to float
$parse_amount = static function ($raw): float {
    $clean = preg_replace('/[^0-9]/', '', (string) $raw);
    return $clean === '' ? 0.0 : (float) $clean;
};

// Handle Delete (GET blocked)
if ($action === 'delete') {
    $_SESSION['status_msg'] = "Aksi hapus harus lewat form (POST).";
    $_SESSION['status_type'] = "error";
    header("Location: expenses");
    exit();
}

// Active Period Filter (synced with global header period_get)
$active_period = period_get();
$active_year = (int) $active_period['year'];
$active_month = (int) $active_period['month']; // 0 = Semua Bulan
$period_rng = period_range($active_period);
$active_period_label = period_label($active_period);
$p_from_date = $period_rng['from_date'];
$p_to_date = $period_rng['to_date'];
$month_names = period_month_names();
$available_years = period_years($conn);

// Filter & pagination query params preserved across actions
$filter_category = isset($_GET['category']) ? trim((string) $_GET['category']) : '';
if ($filter_category !== '' && !in_array($filter_category, $allowed_categories, true)) {
    $filter_category = '';
}
$search = isset($_GET['search']) ? trim((string) $_GET['search']) : '';
$limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 10;
if (!in_array($limit, [5, 10, 20], true)) {
    $limit = 10;
}
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$build_expenses_url = static function (array $overrides = []) use ($active_year, $active_month, $filter_category, $search, $limit): string {
    $params = array_merge([
        'year' => $active_year,
        'month' => $active_month,
        'limit' => $limit,
    ], $overrides);
    if ($filter_category !== '' && !array_key_exists('category', $overrides)) {
        $params['category'] = $filter_category;
    }
    if ($search !== '' && !array_key_exists('search', $overrides)) {
        $params['search'] = $search;
    }
    foreach ($params as $k => $v) {
        if ($v === '' || $v === null) {
            unset($params[$k]);
        }
    }
    return 'expenses' . ($params ? '?' . http_build_query($params) : '');
};

// POST Delete (CSRF + prepared statement + fiscal closing guard)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!csrf_valid(csrf_request_token())) {
        $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
        $_SESSION['status_type'] = "error";
        header("Location: " . $build_expenses_url(['page' => 1]));
        exit();
    }
    $id = (int) $_POST['delete_id'];
    expense_assert_editable($conn, $id);

    $stmt = $conn->prepare("SELECT proof_image FROM operational_expenses WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        if (!empty($row['proof_image'])) {
            $receipts_root = realpath(ROOT_PATH . 'assets/uploads/receipts');
            $file_path = realpath(ROOT_PATH . ltrim((string) $row['proof_image'], '/\\'));
            if ($receipts_root !== false && $file_path !== false && strpos($file_path, $receipts_root . DIRECTORY_SEPARATOR) === 0 && is_file($file_path)) {
                unlink($file_path);
            }
        }
    }
    $stmt->close();

    $stmt_del = $conn->prepare("DELETE FROM operational_expenses WHERE id = ?");
    $stmt_del->bind_param("i", $id);
    if ($stmt_del->execute()) {
        $_SESSION['status_msg'] = "Pengeluaran berhasil dihapus.";
        $_SESSION['status_type'] = "success";
    } else {
        error_log('[expenses] ' . $conn->error);
        $_SESSION['status_msg'] = "Pengeluaran belum dapat dihapus. Coba lagi.";
        $_SESSION['status_type'] = "error";
    }
    $stmt_del->close();
    header("Location: " . $build_expenses_url(['page' => $page]));
    exit();
}

// CSRF guard for all other POSTs
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_valid(csrf_request_token())) {
    $_SESSION['status_msg'] = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
    $_SESSION['status_type'] = "error";
    header("Location: " . $build_expenses_url());
    exit();
}

// POST Add Single Expense
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_expense'])) {
    $date = trim((string) ($_POST['expense_date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $_SESSION['status_msg'] = "Tanggal transaksi tidak valid.";
        $_SESSION['status_type'] = "error";
        header("Location: expenses?action=add");
        exit();
    }
    expense_assert_editable($conn, null, $date);

    $category = trim((string) ($_POST['category'] ?? ''));
    if (!in_array($category, $allowed_categories, true)) {
        $_SESSION['status_msg'] = "Kategori pengeluaran tidak valid.";
        $_SESSION['status_type'] = "error";
        header("Location: expenses?action=add");
        exit();
    }

    $amount = $parse_amount($_POST['amount'] ?? '');
    if ($amount <= 0) {
        $_SESSION['status_msg'] = "Nominal biaya harus lebih dari Rp 0.";
        $_SESSION['status_type'] = "error";
        header("Location: expenses?action=add");
        exit();
    }

    $description = trim((string) ($_POST['description'] ?? ''));
    $image_path = "";
    $upload_error = "";
    if (isset($_FILES['proof_image'])) {
        $saved_receipt = lb_save_uploaded_receipt($_FILES['proof_image'], ROOT_PATH . "assets/uploads/receipts/", $upload_error, "assets/uploads/receipts/");
        if ($upload_error !== "") {
            $_SESSION['status_msg'] = $upload_error;
            $_SESSION['status_type'] = "error";
            header("Location: expenses?action=add");
            exit();
        }
        if ($saved_receipt !== null) {
            $image_path = $saved_receipt;
        }
    }

    $stmt = $conn->prepare("INSERT INTO operational_expenses (expense_date, category, description, amount, proof_image, created_by) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("sssdsi", $date, $category, $description, $amount, $image_path, $current_user_id);

    if ($stmt->execute()) {
        $d_ts = strtotime($date);
        $_SESSION['status_msg'] = "Pengeluaran berhasil disimpan.";
        $_SESSION['status_type'] = "success";
        $stmt->close();
        header("Location: expenses?year=" . (int) date('Y', $d_ts) . "&month=" . (int) date('n', $d_ts));
        exit();
    } else {
        error_log('[expenses] ' . $conn->error);
        $_SESSION['status_msg'] = "Pengeluaran belum tersimpan. Periksa isian lalu coba lagi.";
        $_SESSION['status_type'] = "error";
        $stmt->close();
    }
}

// POST Add Monthly Batch Operational Expenses
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_monthly_expenses'])) {
    $ym = trim((string) ($_POST['billing_month'] ?? ''));
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $ym_m)) {
        $_SESSION['status_msg'] = "Periode bulan tidak valid.";
        $_SESSION['status_type'] = "error";
        header("Location: expenses?action=add&mode=monthly");
        exit();
    }
    $m_year = (int) $ym_m[1];
    $m_num = (int) $ym_m[2];
    if ($m_num < 1 || $m_num > 12 || $m_year < PERIOD_MIN_YEAR || $m_year > (int) date('Y') + 1) {
        $_SESSION['status_msg'] = "Periode bulan berada di luar rentang yang diizinkan.";
        $_SESSION['status_type'] = "error";
        header("Location: expenses?action=add&mode=monthly");
        exit();
    }

    $date_policy = (string) ($_POST['date_policy'] ?? 'end');
    $custom_date = trim((string) ($_POST['custom_date'] ?? ''));
    $last_day = (int) date('t', mktime(0, 0, 0, $m_num, 1, $m_year));
    if ($date_policy === 'start') {
        $record_date = sprintf('%04d-%02d-01', $m_year, $m_num);
    } elseif ($date_policy === 'custom' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $custom_date)) {
        $record_date = $custom_date;
    } else {
        $record_date = sprintf('%04d-%02d-%02d', $m_year, $m_num, $last_day);
    }

    expense_assert_editable($conn, null, $record_date);

    $row_cats = $_POST['row_category'] ?? [];
    $row_descs = $_POST['row_description'] ?? [];
    $row_amounts = $_POST['row_amount'] ?? [];
    if (!is_array($row_cats) || !is_array($row_descs) || !is_array($row_amounts)) {
        $_SESSION['status_msg'] = "Format baris biaya bulanan tidak valid.";
        $_SESSION['status_type'] = "error";
        header("Location: expenses?action=add&mode=monthly");
        exit();
    }

    $items_to_save = [];
    $month_label_indo = ($month_names[$m_num] ?? $ym) . ' ' . $m_year;
    $count_rows = count($row_cats);
    for ($i = 0; $i < $count_rows; $i++) {
        $cat = trim((string) ($row_cats[$i] ?? ''));
        $amt = $parse_amount($row_amounts[$i] ?? '');
        $desc = trim((string) ($row_descs[$i] ?? ''));
        if ($amt <= 0) {
            continue;
        }
        if (!in_array($cat, $allowed_categories, true)) {
            continue;
        }
        if ($desc === '') {
            $desc = "Biaya rutin {$cat} ({$month_label_indo})";
        }
        $items_to_save[] = [
            'category' => $cat,
            'description' => $desc,
            'amount' => $amt,
        ];
    }

    if (empty($items_to_save)) {
        $_SESSION['status_msg'] = "Isi minimal satu pos biaya dengan nominal lebih dari Rp 0.";
        $_SESSION['status_type'] = "error";
        header("Location: expenses?action=add&mode=monthly&year={$m_year}&month={$m_num}");
        exit();
    }

    $conn->begin_transaction();
    try {
        $empty_img = '';
        $stmt_batch = $conn->prepare("INSERT INTO operational_expenses (expense_date, category, description, amount, proof_image, created_by) VALUES (?, ?, ?, ?, ?, ?)");
        $saved_count = 0;
        $saved_total = 0.0;
        foreach ($items_to_save as $it) {
            $stmt_batch->bind_param("sssdsi", $record_date, $it['category'], $it['description'], $it['amount'], $empty_img, $current_user_id);
            if (!$stmt_batch->execute()) {
                throw new RuntimeException($conn->error);
            }
            $saved_count++;
            $saved_total += $it['amount'];
        }
        $stmt_batch->close();
        $conn->commit();

        $_SESSION['status_msg'] = sprintf(
            "%d pos biaya periode %s tersimpan (Rp %s).",
            $saved_count,
            $month_label_indo,
            number_format($saved_total, 0, ',', '.')
        );
        $_SESSION['status_type'] = "success";
        header("Location: expenses?year={$m_year}&month={$m_num}");
        exit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[expenses_monthly] ' . $e->getMessage());
        $_SESSION['status_msg'] = "Biaya bulanan gagal disimpan. Coba lagi.";
        $_SESSION['status_type'] = "error";
        header("Location: expenses?action=add&mode=monthly&year={$m_year}&month={$m_num}");
        exit();
    }
}

// Compute Previous Period URL for quick navigation when a specific month is selected
$prev_month_url = null;
$next_month_url = null;
if ($active_month >= 1 && $active_month <= 12) {
    $pm = $active_month - 1;
    $py = $active_year;
    if ($pm < 1) {
        $pm = 12;
        $py--;
    }
    $nm = $active_month + 1;
    $ny = $active_year;
    if ($nm > 12) {
        $nm = 1;
        $ny++;
    }
    if ($py >= PERIOD_MIN_YEAR) {
        $prev_month_url = $build_expenses_url(['year' => $py, 'month' => $pm, 'page' => 1]);
    }
    if ($ny <= (int) date('Y') + 1) {
        $next_month_url = $build_expenses_url(['year' => $ny, 'month' => $nm, 'page' => 1]);
    }
}

// Monthly existing summary map (used by monthly input warning)
$monthly_counts = [];
$res_mc = $conn->query("SELECT DATE_FORMAT(expense_date, '%Y-%m') AS ym, COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total FROM operational_expenses GROUP BY ym");
if ($res_mc) {
    while ($mc = $res_mc->fetch_assoc()) {
        $monthly_counts[$mc['ym']] = [
            'cnt' => (int) $mc['cnt'],
            'total' => (float) $mc['total'],
        ];
    }
}

// List Query (with period + optional category + optional search)
$where = ["expense_date >= ?", "expense_date < ?"];
$types = "ss";
$bind_vals = [$p_from_date, $p_to_date];

if ($filter_category !== '') {
    $where[] = "category = ?";
    $types .= "s";
    $bind_vals[] = $filter_category;
}
if ($search !== '') {
    $search_like = '%' . $search . '%';
    $where[] = "(description LIKE ? OR category LIKE ?)";
    $types .= "ss";
    $bind_vals[] = $search_like;
    $bind_vals[] = $search_like;
}
$where_sql = implode(" AND ", $where);

$stmt_cnt = $conn->prepare("SELECT COUNT(*) AS count FROM operational_expenses WHERE {$where_sql}");
$stmt_cnt->bind_param($types, ...$bind_vals);
$stmt_cnt->execute();
$total_expenses = (int) ($stmt_cnt->get_result()->fetch_assoc()['count'] ?? 0);
$stmt_cnt->close();

$total_pages = max(1, (int) ceil($total_expenses / $limit));
if ($page > $total_pages) {
    $page = $total_pages;
}
$start = ($page - 1) * $limit;

$list_types = $types . "ii";
$list_vals = array_merge($bind_vals, [$start, $limit]);
$stmt_list = $conn->prepare("SELECT * FROM operational_expenses WHERE {$where_sql} ORDER BY expense_date DESC, created_at DESC LIMIT ?, ?");
$stmt_list->bind_param($list_types, ...$list_vals);
$stmt_list->execute();
$expenses_result = $stmt_list->get_result();

// Period KPI Summary (always reflects the selected period regardless of search/category filter)
$stmt_tot = $conn->prepare("SELECT
    COALESCE(SUM(amount), 0) AS total,
    COUNT(*) AS tx_count,
    COALESCE(SUM(CASE WHEN LOWER(TRIM(category))='pembelian bahan baku' THEN amount ELSE 0 END), 0) AS inv_total,
    COALESCE(SUM(CASE WHEN LOWER(TRIM(category))<>'pembelian bahan baku' THEN amount ELSE 0 END), 0) AS ops_total
    FROM operational_expenses WHERE expense_date >= ? AND expense_date < ?");
$stmt_tot->bind_param("ss", $p_from_date, $p_to_date);
$stmt_tot->execute();
$tot_row = $stmt_tot->get_result()->fetch_assoc() ?: [];
$total_this_month = (float) ($tot_row['total'] ?? 0);
$tx_count_period = (int) ($tot_row['tx_count'] ?? 0);
$total_inventory_month = (float) ($tot_row['inv_total'] ?? 0);
$total_ops_month = (float) ($tot_row['ops_total'] ?? 0);
$stmt_tot->close();

// Previous month comparison for Operational Total (only when viewing a specific month)
$prev_ops_delta_pct = null;
$prev_ops_label = '';
if ($active_month >= 1 && $active_month <= 12) {
    $cmp_m = $active_month - 1;
    $cmp_y = $active_year;
    if ($cmp_m < 1) {
        $cmp_m = 12;
        $cmp_y--;
    }
    $cmp_from = sprintf('%04d-%02d-01', $cmp_y, $cmp_m);
    $cmp_to = sprintf('%04d-%02d-01', $active_year, $active_month);
    $stmt_cmp = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN LOWER(TRIM(category))<>'pembelian bahan baku' THEN amount ELSE 0 END), 0) AS ops_total FROM operational_expenses WHERE expense_date >= ? AND expense_date < ?");
    $stmt_cmp->bind_param("ss", $cmp_from, $cmp_to);
    $stmt_cmp->execute();
    $prev_ops_val = (float) ($stmt_cmp->get_result()->fetch_assoc()['ops_total'] ?? 0);
    $stmt_cmp->close();
    $prev_ops_label = ($month_names[$cmp_m] ?? '') . ' ' . $cmp_y;
    if ($prev_ops_val > 0) {
        $prev_ops_delta_pct = (($total_ops_month - $prev_ops_val) / $prev_ops_val) * 100;
    }
}

// Category Breakdown for Active Period
$category_breakdown = [];
$stmt_cat = $conn->prepare("SELECT category, SUM(amount) AS total, COUNT(*) AS cnt FROM operational_expenses WHERE expense_date >= ? AND expense_date < ? GROUP BY category ORDER BY total DESC");
$stmt_cat->bind_param("ss", $p_from_date, $p_to_date);
$stmt_cat->execute();
$res_cat = $stmt_cat->get_result();
while ($cr = $res_cat->fetch_assoc()) {
    $category_breakdown[] = [
        'category' => (string) $cr['category'],
        'total' => (float) $cr['total'],
        'cnt' => (int) $cr['cnt'],
    ];
}
$stmt_cat->close();

$largest_cat = $category_breakdown[0]['category'] ?? '-';
$largest_cat_total = $category_breakdown[0]['total'] ?? 0.0;
$largest_cat_pct = ($total_this_month > 0 && $largest_cat_total > 0) ? round(($largest_cat_total / $total_this_month) * 100) : 0;

// Default date/month for Add Form follows currently viewed period
$default_form_month = sprintf('%04d-%02d', $active_year, $active_month >= 1 ? $active_month : (int) date('n'));
$default_form_date = ($active_month >= 1 && ($active_year !== (int) date('Y') || $active_month !== (int) date('n')))
    ? sprintf('%04d-%02d-01', $active_year, $active_month)
    : date('Y-m-d');
$active_period_locked = ($active_month >= 1) ? expense_is_locked($conn, sprintf('%04d-%02d-01', $active_year, $active_month)) : false;
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Biaya Operasional - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
    <script>
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#1d4ed8",
                        "surface-light": "#ffffff",
                        "surface-dark": "#111827",
                        "background-light": "#f4f6f9",
                        "background-dark": "#0b1120",
                    },
                    fontFamily: {
                        "display": ["Plus Jakarta Sans", "sans-serif"],
                        "mono": ["JetBrains Mono", "monospace"],
                    },
                },
            },
        }
    </script>
    <style>
        ::-webkit-scrollbar { width: 5px; height: 5px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 10px; }
        .dark ::-webkit-scrollbar-thumb { background: #334155; }
    </style>
</head>

<body class="bg-background-light dark:bg-background-dark text-slate-700 dark:text-slate-300 font-display antialiased flex h-screen overflow-hidden">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>

    <main class="flex-1 flex flex-col h-full relative overflow-hidden">
        <?php $page_title = "Biaya Operasional";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 overflow-y-auto p-4 md:p-6 lg:p-8 scroll-smooth">
            <div class="max-w-full mx-auto flex flex-col gap-5">

                <?php if ($action === 'add'): ?>
                    <!-- ADD VIEW -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div>
                            <a href="<?= htmlspecialchars($build_expenses_url(['page' => 1]), ENT_QUOTES, 'UTF-8') ?>"
                                class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-primary transition-colors mb-2">
                                <i class="fa-solid fa-arrow-left text-[11px]" aria-hidden="true"></i>
                                <span>Kembali ke daftar</span>
                            </a>
                            <h2 class="text-lg font-semibold text-slate-900 dark:text-white">Catat biaya operasional</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">Pilih input satuan untuk transaksi harian atau input rutin bulanan sekaligus.</p>
                        </div>

                        <!-- Mode Segmented Switch -->
                        <div class="inline-flex p-1 rounded-lg bg-slate-200/70 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 self-start sm:self-auto" role="tablist">
                            <a href="?action=add&mode=single&year=<?= $active_year ?>&month=<?= $active_month ?>"
                                role="tab" aria-selected="<?= $form_mode === 'single' ? 'true' : 'false' ?>"
                                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-medium transition-colors <?= $form_mode === 'single' ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-white shadow-sm' : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white' ?>">
                                <i class="fa-solid fa-receipt text-[11px]" aria-hidden="true"></i>
                                <span>Input satuan</span>
                            </a>
                            <a href="?action=add&mode=monthly&year=<?= $active_year ?>&month=<?= $active_month ?>"
                                role="tab" aria-selected="<?= $form_mode === 'monthly' ? 'true' : 'false' ?>"
                                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-medium transition-colors <?= $form_mode === 'monthly' ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-white shadow-sm' : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white' ?>">
                                <i class="fa-solid fa-calendar-days text-[11px]" aria-hidden="true"></i>
                                <span>Input bulanan</span>
                            </a>
                        </div>
                    </div>

                    <?php if ($form_mode === 'monthly'): ?>
                        <!-- MONTHLY BATCH INPUT FORM -->
                        <div class="lb-glass-card rounded-xl border overflow-visible">
                            <form action="" method="POST" id="monthly-expense-form" class="p-5 md:p-6 flex flex-col gap-5">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="add_monthly_expenses" value="1">

                                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 pb-5 border-b border-slate-200/70 dark:border-slate-800">
                                    <div class="min-w-0">
                                        <label for="billing-month" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Periode bulan</label>
                                        <input type="month" id="billing-month" name="billing_month" value="<?= htmlspecialchars($default_form_month, ENT_QUOTES, 'UTF-8') ?>" required
                                            class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    </div>
                                    <div class="min-w-0">
                                        <label for="date-policy" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Tanggal pencatatan</label>
                                        <select id="date-policy" name="date_policy"
                                            class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                            <option value="end" selected>Akhir bulan (rekomendasi)</option>
                                            <option value="start">Awal bulan (tanggal 1)</option>
                                            <option value="custom">Tanggal khusus</option>
                                        </select>
                                    </div>
                                    <div id="custom-date-wrap" class="min-w-0 hidden">
                                        <label for="custom-date" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Tanggal khusus</label>
                                        <input type="date" id="custom-date" name="custom_date" value="<?= htmlspecialchars($default_form_date, ENT_QUOTES, 'UTF-8') ?>"
                                            class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    </div>
                                    <div id="month-existing-info" class="md:col-span-3 hidden rounded-lg border border-amber-200 bg-amber-50/80 dark:border-amber-800/60 dark:bg-amber-900/20 px-3.5 py-2.5 text-xs text-amber-800 dark:text-amber-300 flex items-center gap-2">
                                        <i class="fa-solid fa-circle-info shrink-0" aria-hidden="true"></i>
                                        <span id="month-existing-text"></span>
                                    </div>
                                </div>

                                <div class="flex items-center justify-between gap-2">
                                    <div>
                                        <h3 class="text-sm font-semibold text-slate-900 dark:text-white">Daftar pos biaya bulan ini</h3>
                                        <p class="text-xs text-slate-500 dark:text-slate-400">Baris dengan nominal kosong atau 0 tidak akan disimpan.</p>
                                    </div>
                                    <button type="button" id="add-monthly-row"
                                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors shrink-0">
                                        <i class="fa-solid fa-plus text-[10px]" aria-hidden="true"></i>
                                        <span>Tambah baris</span>
                                    </button>
                                </div>

                                <div class="flex flex-col gap-2.5" id="monthly-rows-container">
                                    <div class="hidden md:grid md:grid-cols-12 gap-3 px-1 text-xs font-medium text-slate-500 dark:text-slate-400">
                                        <div class="col-span-3">Kategori</div>
                                        <div class="col-span-5">Keterangan</div>
                                        <div class="col-span-3 text-right">Nominal (Rp)</div>
                                        <div class="col-span-1"></div>
                                    </div>
                                    <?php foreach ($monthly_default_rows as $r_idx => $dr): ?>
                                        <div class="monthly-row grid grid-cols-1 md:grid-cols-12 gap-2.5 md:gap-3 items-center p-3 md:p-0 rounded-lg border border-slate-200/70 md:border-0 dark:border-slate-800 bg-slate-50/40 md:bg-transparent">
                                            <div class="md:col-span-3 min-w-0">
                                                <select name="row_category[]" class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-2.5 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                                    <?php foreach ($allowed_categories as $cat_opt): ?>
                                                        <option value="<?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?>" <?= $cat_opt === $dr['category'] ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="md:col-span-5 min-w-0">
                                                <input type="text" name="row_description[]" placeholder="<?= htmlspecialchars($dr['description'], ENT_QUOTES, 'UTF-8') ?>"
                                                    class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs text-slate-900 dark:text-white placeholder:text-slate-400 focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                            </div>
                                            <div class="md:col-span-3 min-w-0 relative">
                                                <span class="absolute left-3 top-1/2 -translate-y-1/2 text-[11px] font-medium text-slate-400">Rp</span>
                                                <input type="text" name="row_amount[]" inputmode="numeric" placeholder="0"
                                                    class="monthly-amount-input w-full h-9 pl-8 pr-3 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 text-xs font-mono font-medium text-right text-slate-900 dark:text-white tabular-nums focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                            </div>
                                            <div class="md:col-span-1 flex justify-end">
                                                <button type="button" class="remove-monthly-row inline-flex items-center justify-center size-8 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 transition-colors" title="Hapus baris" aria-label="Hapus baris">
                                                    <i class="fa-solid fa-trash-can text-xs" aria-hidden="true"></i>
                                                </button>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="pt-4 border-t border-slate-200/70 dark:border-slate-800 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                    <div class="text-xs text-slate-500 dark:text-slate-400">
                                        Total input: <span id="monthly-total-display" class="ml-1 text-base font-semibold font-mono text-slate-900 dark:text-white tabular-nums">Rp 0</span>
                                        <span class="ml-2 text-slate-400" id="monthly-count-display">(0 pos terisi)</span>
                                    </div>
                                    <div class="flex items-center gap-2.5">
                                        <a href="<?= htmlspecialchars($build_expenses_url(['page' => 1]), ENT_QUOTES, 'UTF-8') ?>"
                                            class="px-4 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors">
                                            Batal
                                        </a>
                                        <button type="submit"
                                            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-primary hover:bg-blue-800 text-white text-xs font-medium transition-colors">
                                            <i class="fa-solid fa-check text-[11px]" aria-hidden="true"></i>
                                            <span>Simpan biaya bulanan</span>
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    <?php else: ?>
                        <!-- SINGLE EXPENSE FORM -->
                        <div class="lb-glass-card rounded-xl border overflow-visible max-w-3xl">
                            <form action="" method="POST" enctype="multipart/form-data" class="p-5 md:p-6 flex flex-col gap-5">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="add_expense" value="1">

                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div class="min-w-0">
                                        <label for="expense-date" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Tanggal transaksi</label>
                                        <input type="date" id="expense-date" name="expense_date" value="<?= htmlspecialchars($default_form_date, ENT_QUOTES, 'UTF-8') ?>" required
                                            class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    </div>

                                    <div class="min-w-0">
                                        <label class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Kategori pengeluaran</label>
                                        <div class="custom-select-wrapper relative">
                                            <select name="category" id="single-category-select" required class="hidden">
                                                <option value="" disabled selected>Pilih kategori</option>
                                                <?php foreach ($allowed_categories as $cat_opt): ?>
                                                    <option value="<?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="button"
                                                class="custom-select-trigger w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors text-left flex items-center justify-between gap-2">
                                                <span class="selected-label truncate">Pilih kategori</span>
                                                <span class="material-icons-round text-slate-400 text-lg selected-icon transition-transform shrink-0">expand_more</span>
                                            </button>
                                            <div class="custom-select-options lb-glass-dropdown hidden absolute z-[110] w-full mt-1.5 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-2 transition-all duration-150 overflow-hidden">
                                                <div class="max-h-60 overflow-y-auto p-1.5 dropdown-options-scroll">
                                                    <?php foreach ($allowed_categories as $cat_opt): ?>
                                                        <div class="custom-option px-3 py-2 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer transition-colors text-xs"
                                                            data-value="<?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?>">
                                                            <?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div id="inventory-note" class="hidden rounded-lg border border-amber-200 bg-amber-50/80 dark:border-amber-800/60 dark:bg-amber-900/20 px-3.5 py-2.5 text-xs text-amber-800 dark:text-amber-300 flex items-start gap-2">
                                    <i class="fa-solid fa-circle-info mt-0.5 shrink-0" aria-hidden="true"></i>
                                    <span>Pembelian Bahan Baku dicatat sebagai informasi belanja stok dan tidak mengurangi laba bersih, karena biaya produk tercatat di HPP saat terjual.</span>
                                </div>

                                <div>
                                    <label for="expense-desc" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Deskripsi detail</label>
                                    <textarea id="expense-desc" name="description" rows="3" placeholder="Contoh: Tagihan listrik toko bulan ini"
                                        class="w-full rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 py-2.5 text-xs text-slate-900 dark:text-white placeholder:text-slate-400 focus:ring-2 focus:ring-primary/20 focus:border-primary"></textarea>
                                </div>

                                <div>
                                    <label for="amount-input" class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Nominal biaya</label>
                                    <div class="relative flex items-center">
                                        <span class="absolute left-3.5 text-xs font-medium text-slate-400">Rp</span>
                                        <input type="text" id="amount-input" name="amount" inputmode="numeric" required placeholder="0"
                                            class="w-full h-10 pl-10 pr-4 bg-slate-50/80 dark:bg-slate-800/80 border border-slate-200 dark:border-slate-700 rounded-lg text-sm font-mono font-semibold text-slate-900 dark:text-white tabular-nums focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                    </div>
                                </div>

                                <div>
                                    <label class="block text-xs font-medium text-slate-700 dark:text-slate-300 mb-1.5">Bukti atau nota (opsional)</label>
                                    <div id="drop-zone"
                                        class="relative group cursor-pointer border border-dashed border-slate-300 dark:border-slate-700 hover:border-primary rounded-xl p-5 transition-colors bg-slate-50/60 dark:bg-slate-900/40">
                                        <input type="file" name="proof_image" id="file-input"
                                            accept=".jpg,.jpeg,.png,.webp,.gif,.pdf,image/jpeg,image/png,image/webp,image/gif,application/pdf"
                                            class="absolute inset-0 w-full h-full opacity-0 cursor-pointer z-10">
                                        <div id="upload-empty" class="text-center">
                                            <div class="inline-flex size-9 items-center justify-center rounded-lg bg-slate-100 dark:bg-slate-800 text-slate-500 mb-2">
                                                <i class="fa-solid fa-cloud-arrow-up text-sm" aria-hidden="true"></i>
                                            </div>
                                            <p class="text-xs font-medium text-slate-700 dark:text-slate-200">Klik atau tarik file nota ke sini</p>
                                            <p class="text-[11px] text-slate-500 mt-0.5">JPG, PNG, WEBP, GIF, atau PDF (maks 5MB)</p>
                                        </div>
                                        <div id="upload-preview" class="hidden flex items-center gap-3 relative z-20">
                                            <img id="upload-thumb" src="" alt="Preview nota" class="size-12 rounded-lg object-cover border border-slate-200 dark:border-slate-700 hidden">
                                            <div id="upload-pdf-icon" class="size-12 rounded-lg bg-red-50 dark:bg-red-900/20 text-red-600 flex items-center justify-center shrink-0 hidden">
                                                <i class="fa-solid fa-file-pdf text-lg" aria-hidden="true"></i>
                                            </div>
                                            <div class="min-w-0 flex-1">
                                                <p id="file-name" class="text-xs font-medium text-slate-800 dark:text-slate-100 truncate"></p>
                                                <p id="file-size" class="text-[11px] text-slate-500"></p>
                                            </div>
                                            <button type="button" id="clear-upload"
                                                class="inline-flex items-center justify-center size-7 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 transition-colors" title="Batalkan file">
                                                <i class="fa-solid fa-xmark text-xs" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <div class="flex items-center justify-end gap-2.5 pt-2">
                                    <a href="<?= htmlspecialchars($build_expenses_url(['page' => 1]), ENT_QUOTES, 'UTF-8') ?>"
                                        class="px-4 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors">
                                        Batal
                                    </a>
                                    <button type="submit"
                                        class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-primary hover:bg-blue-800 text-white text-xs font-medium transition-colors">
                                        <i class="fa-solid fa-check text-[11px]" aria-hidden="true"></i>
                                        <span>Simpan pengeluaran</span>
                                    </button>
                                </div>
                            </form>
                        </div>
                    <?php endif; ?>

                <?php else: ?>
                    <!-- LIST VIEW -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-semibold text-slate-900 dark:text-white">Biaya periode <?= htmlspecialchars($active_period_label, ENT_QUOTES, 'UTF-8') ?></h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                <?php if ($active_period_locked): ?>
                                    <span class="inline-flex items-center gap-1 text-amber-700 dark:text-amber-300 font-medium">
                                        <i class="fa-solid fa-lock text-[10px]" aria-hidden="true"></i>
                                        Buku tahun <?= $active_year ?> sudah ditutup (hanya lihat).
                                    </span>
                                <?php else: ?>
                                    Catat biaya harian maupun beban rutin bulanan, terpisah dari pembelian stok.
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <a href="?action=add&mode=monthly&year=<?= $active_year ?>&month=<?= $active_month ?>"
                                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors">
                                <i class="fa-solid fa-calendar-days text-[11px] text-slate-500" aria-hidden="true"></i>
                                <span>Input bulanan</span>
                            </a>
                            <a href="?action=add&mode=single&year=<?= $active_year ?>&month=<?= $active_month ?>"
                                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-primary hover:bg-blue-800 text-white text-xs font-medium transition-colors">
                                <i class="fa-solid fa-plus text-[11px]" aria-hidden="true"></i>
                                <span>Tambah biaya</span>
                            </a>
                        </div>
                    </div>

                    <!-- Summary KPI Cards (with Font Awesome watermark & hover pulse) -->
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                            <i class="fa-solid fa-wallet lb-kpi-bg-icon text-7xl text-primary" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Biaya operasional</p>
                                <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white font-mono tabular-nums whitespace-nowrap">
                                    Rp <?= number_format($total_ops_month, 0, ',', '.') ?>
                                </p>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400 tabular-nums">
                                    <?php if ($prev_ops_delta_pct !== null): ?>
                                        <span class="<?= $prev_ops_delta_pct > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400' ?> font-medium">
                                            <?= $prev_ops_delta_pct > 0 ? '+' : '' ?><?= number_format($prev_ops_delta_pct, 1, ',', '.') ?>%
                                        </span>
                                        vs <?= htmlspecialchars($prev_ops_label, ENT_QUOTES, 'UTF-8') ?>
                                    <?php else: ?>
                                        Kas keluar total: Rp <?= number_format($total_this_month, 0, ',', '.') ?>
                                    <?php endif; ?>
                                </p>
                            </div>
                        </div>

                        <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                            <i class="fa-solid fa-boxes-stacked lb-kpi-bg-icon text-7xl text-amber-500" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Pembelian bahan baku</p>
                                <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white font-mono tabular-nums whitespace-nowrap">
                                    Rp <?= number_format($total_inventory_month, 0, ',', '.') ?>
                                </p>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">
                                    Info stok &middot; tidak mengurangi laba (masuk HPP)
                                </p>
                            </div>
                        </div>

                        <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                            <i class="fa-solid fa-chart-pie lb-kpi-bg-icon text-7xl text-cyan-500" aria-hidden="true"></i>
                            <div class="relative z-10">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Kategori tertinggi</p>
                                <p class="mt-2 text-xl font-bold tracking-tight text-slate-900 dark:text-white truncate"
                                    title="<?= htmlspecialchars($largest_cat, ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($largest_cat, ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400 tabular-nums">
                                    <?php if ($largest_cat_total > 0): ?>
                                        Rp <?= number_format($largest_cat_total, 0, ',', '.') ?> (<?= $largest_cat_pct ?>% dari <?= $tx_count_period ?> catatan)
                                    <?php else: ?>
                                        Belum ada catatan di periode ini
                                    <?php endif; ?>
                                </p>
                            </div>
                        </div>
                    </div>

                    <!-- Period & Category Filter Bar -->
                    <div class="lb-glass-card relative z-20 p-4 rounded-xl border">
                        <form action="" method="GET" class="flex flex-col lg:flex-row gap-3">
                            <input type="hidden" name="limit" value="<?= $limit ?>">
                            <div class="flex-1 min-w-0 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3">
                                <!-- Period Month -->
                                <div class="min-w-0 lg:col-span-3">
                                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1.5">Periode bulan</label>
                                    <div class="flex items-center gap-1.5">
                                        <?php if ($prev_month_url): ?>
                                            <a href="<?= htmlspecialchars($prev_month_url, ENT_QUOTES, 'UTF-8') ?>"
                                                class="inline-flex items-center justify-center size-9 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:text-primary transition-colors shrink-0"
                                                title="Bulan sebelumnya" aria-label="Bulan sebelumnya">
                                                <i class="fa-solid fa-chevron-left text-[10px]" aria-hidden="true"></i>
                                            </a>
                                        <?php endif; ?>
                                        <div class="custom-select-wrapper relative flex-1 min-w-0" data-onchange="this.closest('form').submit()">
                                            <select name="month" class="hidden">
                                                <option value="0" <?= $active_month === 0 ? 'selected' : '' ?>>Semua bulan</option>
                                                <?php foreach ($month_names as $m_num => $m_name): ?>
                                                    <option value="<?= $m_num ?>" <?= $active_month === $m_num ? 'selected' : '' ?>><?= htmlspecialchars($m_name, ENT_QUOTES, 'UTF-8') ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="button"
                                                class="custom-select-trigger w-full h-9 flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors text-left">
                                                <span class="selected-label truncate"><?= $active_month === 0 ? 'Semua bulan' : htmlspecialchars($month_names[$active_month] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
                                                <span class="material-icons-round text-slate-400 text-lg selected-icon transition-transform shrink-0">expand_more</span>
                                            </button>
                                            <div class="custom-select-options lb-glass-dropdown hidden absolute z-[110] w-full mt-1.5 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-2 transition-all duration-150 overflow-hidden">
                                                <div class="max-h-60 overflow-y-auto p-1.5 dropdown-options-scroll">
                                                    <div class="custom-option px-3 py-1.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer text-xs <?= $active_month === 0 ? 'bg-primary/10 text-primary font-semibold' : '' ?>" data-value="0">Semua bulan</div>
                                                    <?php foreach ($month_names as $m_num => $m_name): ?>
                                                        <div class="custom-option px-3 py-1.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer text-xs <?= $active_month === $m_num ? 'bg-primary/10 text-primary font-semibold' : '' ?>" data-value="<?= $m_num ?>"><?= htmlspecialchars($m_name, ENT_QUOTES, 'UTF-8') ?></div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        </div>
                                        <?php if ($next_month_url): ?>
                                            <a href="<?= htmlspecialchars($next_month_url, ENT_QUOTES, 'UTF-8') ?>"
                                                class="inline-flex items-center justify-center size-9 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:text-primary transition-colors shrink-0"
                                                title="Bulan berikutnya" aria-label="Bulan berikutnya">
                                                <i class="fa-solid fa-chevron-right text-[10px]" aria-hidden="true"></i>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- Period Year -->
                                <div class="min-w-0 lg:col-span-2">
                                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1.5">Tahun</label>
                                    <div class="custom-select-wrapper relative" data-onchange="this.closest('form').submit()">
                                        <select name="year" class="hidden">
                                            <?php foreach ($available_years as $yr): ?>
                                                <option value="<?= (int) $yr ?>" <?= $active_year === (int) $yr ? 'selected' : '' ?>><?= (int) $yr ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full h-9 flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors text-left">
                                            <span class="selected-label truncate font-mono"><?= $active_year ?></span>
                                            <span class="material-icons-round text-slate-400 text-lg selected-icon transition-transform shrink-0">expand_more</span>
                                        </button>
                                        <div class="custom-select-options lb-glass-dropdown hidden absolute z-[110] w-full mt-1.5 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-2 transition-all duration-150 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-1.5 dropdown-options-scroll">
                                                <?php foreach ($available_years as $yr): ?>
                                                    <div class="custom-option px-3 py-1.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer text-xs font-mono <?= $active_year === (int) $yr ? 'bg-primary/10 text-primary font-semibold' : '' ?>" data-value="<?= (int) $yr ?>"><?= (int) $yr ?></div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Category Filter -->
                                <div class="min-w-0 lg:col-span-3">
                                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1.5">Kategori</label>
                                    <div class="custom-select-wrapper relative" data-onchange="this.closest('form').submit()">
                                        <select name="category" class="hidden">
                                            <option value="">Semua kategori</option>
                                            <?php foreach ($allowed_categories as $cat_opt): ?>
                                                <option value="<?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?>" <?= $filter_category === $cat_opt ? 'selected' : '' ?>><?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger w-full h-9 flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-colors text-left">
                                            <span class="selected-label truncate"><?= $filter_category !== '' ? htmlspecialchars($filter_category, ENT_QUOTES, 'UTF-8') : 'Semua kategori' ?></span>
                                            <span class="material-icons-round text-slate-400 text-lg selected-icon transition-transform shrink-0">expand_more</span>
                                        </button>
                                        <div class="custom-select-options lb-glass-dropdown hidden absolute z-[110] w-full mt-1.5 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-2 transition-all duration-150 overflow-hidden">
                                            <div class="max-h-60 overflow-y-auto p-1.5 dropdown-options-scroll">
                                                <div class="custom-option px-3 py-1.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer text-xs <?= $filter_category === '' ? 'bg-primary/10 text-primary font-semibold' : '' ?>" data-value="">Semua kategori</div>
                                                <?php foreach ($allowed_categories as $cat_opt): ?>
                                                    <div class="custom-option px-3 py-1.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer text-xs <?= $filter_category === $cat_opt ? 'bg-primary/10 text-primary font-semibold' : '' ?>" data-value="<?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($cat_opt, ENT_QUOTES, 'UTF-8') ?></div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Search -->
                                <div class="min-w-0 lg:col-span-4">
                                    <label for="filter-expense-search" class="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1.5">Cari</label>
                                    <input id="filter-expense-search" type="text" name="search" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
                                        placeholder="Deskripsi atau kategori"
                                        class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs text-slate-900 dark:text-white placeholder:text-slate-400 focus:ring-2 focus:ring-primary/20 focus:border-primary">
                                </div>
                            </div>

                            <div class="flex items-end gap-2 shrink-0">
                                <button type="submit"
                                    class="inline-flex items-center justify-center gap-1.5 h-9 px-3.5 rounded-lg bg-primary hover:bg-blue-800 text-white text-xs font-medium transition-colors">
                                    <i class="fa-solid fa-magnifying-glass text-[10px]" aria-hidden="true"></i>
                                    <span>Cari</span>
                                </button>
                                <a href="expenses?year=<?= (int) date('Y') ?>&month=<?= (int) date('n') ?>"
                                    class="inline-flex items-center justify-center gap-1.5 h-9 px-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs font-medium text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors"
                                    title="Kembali ke bulan berjalan">
                                    <span>Reset</span>
                                </a>
                            </div>
                        </form>
                    </div>

                    <?php if (!empty($category_breakdown) && $total_this_month > 0): ?>
                        <!-- Category Breakdown Strip (single data visual moment) -->
                        <div class="lb-glass-card rounded-xl border p-4 md:p-5">
                            <div class="flex items-center justify-between gap-2 mb-3">
                                <h3 class="text-xs font-semibold text-slate-900 dark:text-white">Proporsi per kategori</h3>
                                <span class="text-xs font-mono text-slate-500 dark:text-slate-400 tabular-nums">Total Rp <?= number_format($total_this_month, 0, ',', '.') ?></span>
                            </div>
                            <div class="w-full h-2 rounded-full bg-slate-100 dark:bg-slate-800 overflow-hidden flex gap-0.5 mb-3">
                                <?php foreach ($category_breakdown as $cb):
                                    $pct = ($cb['total'] / $total_this_month) * 100;
                                    $meta = $category_meta[$cb['category']] ?? $category_meta['Lainnya'];
                                    ?>
                                    <div class="h-full <?= $meta['bar'] ?> first:rounded-l-full last:rounded-r-full transition-all"
                                        style="width: <?= max(1, round($pct, 2)) ?>%"
                                        title="<?= htmlspecialchars($cb['category'], ENT_QUOTES, 'UTF-8') ?>: Rp <?= number_format($cb['total'], 0, ',', '.') ?> (<?= round($pct) ?>%)"></div>
                                <?php endforeach; ?>
                            </div>
                            <div class="flex flex-wrap gap-x-5 gap-y-2">
                                <?php foreach ($category_breakdown as $cb):
                                    $pct = round(($cb['total'] / $total_this_month) * 100);
                                    $meta = $category_meta[$cb['category']] ?? $category_meta['Lainnya'];
                                    ?>
                                    <a href="<?= htmlspecialchars($build_expenses_url(['category' => $cb['category'], 'page' => 1]), ENT_QUOTES, 'UTF-8') ?>"
                                        class="inline-flex items-center gap-1.5 text-xs text-slate-600 dark:text-slate-300 hover:text-primary transition-colors">
                                        <span class="size-2 rounded-full <?= $meta['dot'] ?> shrink-0"></span>
                                        <span><?= htmlspecialchars($cb['category'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="font-mono text-slate-400 tabular-nums"><?= $pct ?>%</span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Table Container -->
                    <div class="lb-glass-card rounded-xl border overflow-visible flex flex-col">
                        <div class="overflow-x-auto rounded-t-xl">
                            <table class="w-full text-left text-sm border-collapse">
                                <thead>
                                    <tr class="bg-slate-50/80 dark:bg-slate-800/50 text-xs font-medium text-slate-500 dark:text-slate-400 border-b border-slate-200/80 dark:border-slate-800">
                                        <th class="px-4 py-3 w-12 text-center">No</th>
                                        <th class="px-4 py-3 whitespace-nowrap">Tanggal</th>
                                        <th class="px-4 py-3 whitespace-nowrap">Kategori</th>
                                        <th class="px-4 py-3">Deskripsi</th>
                                        <th class="px-4 py-3 text-center whitespace-nowrap">Bukti</th>
                                        <th class="px-4 py-3 text-right whitespace-nowrap">Jumlah</th>
                                        <th class="px-4 py-3 text-right whitespace-nowrap w-20">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800/80">
                                    <?php if ($expenses_result && $expenses_result->num_rows > 0): ?>
                                        <?php $no = $start + 1;
                                        while ($row = $expenses_result->fetch_assoc()):
                                            $exp_locked = expense_is_locked($conn, (string) $row['expense_date']);
                                            $exp_year = date('Y', strtotime((string) $row['expense_date']));
                                            $cat = (string) $row['category'];
                                            $meta = $category_meta[$cat] ?? $category_meta['Lainnya'];
                                            ?>
                                            <tr class="hover:bg-slate-50/70 dark:hover:bg-slate-800/40 transition-colors">
                                                <td class="px-4 py-3 text-center text-xs text-slate-400 font-mono tabular-nums"><?= $no++ ?></td>
                                                <td class="px-4 py-3 text-xs font-mono text-slate-700 dark:text-slate-300 whitespace-nowrap tabular-nums">
                                                    <?= date('d M Y', strtotime((string) $row['expense_date'])) ?>
                                                    <?php if ($exp_locked): ?>
                                                        <span class="mt-0.5 inline-flex items-center gap-1 text-[10px] font-sans text-amber-700 dark:text-amber-300" title="Buku <?= htmlspecialchars($exp_year, ENT_QUOTES, 'UTF-8') ?> ditutup">
                                                            <i class="fa-solid fa-lock text-[9px]" aria-hidden="true"></i>
                                                            <span>Terkunci</span>
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="px-4 py-3 whitespace-nowrap">
                                                    <span class="inline-flex items-center gap-2 text-xs font-medium text-slate-700 dark:text-slate-200">
                                                        <span class="size-2 rounded-full <?= $meta['dot'] ?> shrink-0"></span>
                                                        <?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                </td>
                                                <td class="px-4 py-3 text-xs text-slate-600 dark:text-slate-300 max-w-xs truncate"
                                                    title="<?= htmlspecialchars((string) ($row['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                                    <?= htmlspecialchars((string) (($row['description'] ?? '') !== '' ? $row['description'] : '-'), ENT_QUOTES, 'UTF-8') ?>
                                                </td>
                                                <td class="px-4 py-3 text-center">
                                                    <?php if (!empty($row['proof_image'])): ?>
                                                        <button type="button"
                                                            onclick="openProofModal('<?= htmlspecialchars(BASE_URL . ltrim((string) $row['proof_image'], '/'), ENT_QUOTES, 'UTF-8') ?>')"
                                                            class="size-7 inline-flex items-center justify-center bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:text-primary hover:bg-primary/10 rounded-lg transition-colors"
                                                            title="Lihat bukti" aria-label="Lihat bukti">
                                                            <i class="fa-solid fa-paperclip text-xs" aria-hidden="true"></i>
                                                        </button>
                                                    <?php else: ?>
                                                        <span class="text-slate-300 dark:text-slate-700 text-xs">-</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="px-4 py-3 text-right font-mono font-semibold text-xs text-slate-900 dark:text-white whitespace-nowrap tabular-nums">
                                                    Rp <?= number_format((float) $row['amount'], 0, ',', '.') ?>
                                                </td>
                                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                                    <?php if ($exp_locked): ?>
                                                        <span class="inline-flex items-center justify-center size-7 text-slate-300 dark:text-slate-600" title="Buku <?= htmlspecialchars($exp_year, ENT_QUOTES, 'UTF-8') ?> ditutup" aria-label="Hanya lihat">
                                                            <i class="fa-solid fa-lock text-xs" aria-hidden="true"></i>
                                                        </span>
                                                    <?php else: ?>
                                                        <form method="POST" id="delete-form-<?= (int) $row['id'] ?>" class="hidden">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                                            <input type="hidden" name="delete_id" value="<?= (int) $row['id'] ?>">
                                                        </form>
                                                        <button type="button" onclick="confirmDeletePost(<?= (int) $row['id'] ?>)"
                                                            class="inline-flex items-center justify-center size-7 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 transition-colors"
                                                            title="Hapus pengeluaran" aria-label="Hapus pengeluaran">
                                                            <i class="fa-solid fa-trash-can text-xs" aria-hidden="true"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="7" class="px-6 py-14 text-center">
                                                <div class="flex flex-col items-center gap-2 text-slate-400">
                                                    <i class="fa-regular fa-folder-open text-3xl opacity-40" aria-hidden="true"></i>
                                                    <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Belum ada data pengeluaran untuk periode ini.</p>
                                                    <a href="?action=add&mode=monthly&year=<?= $active_year ?>&month=<?= $active_month ?>"
                                                        class="mt-1 text-xs font-medium text-primary hover:underline">
                                                        Catat biaya bulanan sekarang
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination Controls -->
                        <?php if ($total_expenses > 0): ?>
                            <div class="px-4 py-3 border-t border-slate-200/80 dark:border-slate-800 flex flex-col sm:flex-row justify-between items-center gap-3 bg-slate-50/40 dark:bg-slate-900/20 rounded-b-xl">
                                <div class="flex items-center gap-2.5 text-xs text-slate-500 dark:text-slate-400">
                                    <span>Tampilkan</span>
                                    <div class="custom-select-wrapper relative"
                                        data-onchange="window.location.href='<?= htmlspecialchars($build_expenses_url(['limit' => '__LIMIT__', 'page' => 1]), ENT_QUOTES, 'UTF-8') ?>'.replace('__LIMIT__', '%val%')">
                                        <select class="hidden">
                                            <option value="5" <?= $limit === 5 ? 'selected' : '' ?>>5</option>
                                            <option value="10" <?= $limit === 10 ? 'selected' : '' ?>>10</option>
                                            <option value="20" <?= $limit === 20 ? 'selected' : '' ?>>20</option>
                                        </select>
                                        <button type="button"
                                            class="custom-select-trigger flex items-center justify-between w-16 h-8 rounded-lg border border-slate-200 bg-white dark:bg-slate-800 dark:border-slate-700 px-2.5 text-xs text-slate-900 dark:text-white transition-colors text-left">
                                            <span class="selected-label truncate font-mono"><?= $limit ?></span>
                                            <span class="material-icons-round text-slate-400 text-sm selected-icon transition-transform shrink-0">expand_more</span>
                                        </button>
                                        <div class="custom-select-options lb-glass-dropdown hidden absolute z-[110] w-16 bottom-full mb-1.5 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg opacity-0 translate-y-2 transition-all duration-150 overflow-hidden">
                                            <div class="p-1">
                                                <?php foreach ([5, 10, 20] as $opt_lim): ?>
                                                    <div class="custom-option px-2.5 py-1.5 rounded-lg hover:bg-primary/5 hover:text-primary cursor-pointer text-xs font-mono <?= $limit === $opt_lim ? 'bg-primary/10 text-primary font-semibold' : '' ?>"
                                                        data-value="<?= $opt_lim ?>"><?= $opt_lim ?></div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                    <span class="text-slate-300 dark:text-slate-700">|</span>
                                    <span class="tabular-nums">
                                        <?= $start + 1 ?>–<?= min($start + $limit, $total_expenses) ?> dari <?= number_format($total_expenses) ?>
                                    </span>
                                </div>

                                <div class="flex items-center gap-1">
                                    <?php if ($page > 1): ?>
                                        <a href="<?= htmlspecialchars($build_expenses_url(['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>"
                                            class="inline-flex items-center justify-center size-8 border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors">
                                            <span class="material-icons-round text-sm">chevron_left</span>
                                        </a>
                                    <?php endif; ?>

                                    <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                        <?php if ($i === 1 || $i === $total_pages || ($i >= $page - 1 && $i <= $page + 1)): ?>
                                            <a href="<?= htmlspecialchars($build_expenses_url(['page' => $i]), ENT_QUOTES, 'UTF-8') ?>"
                                                class="inline-flex items-center justify-center min-w-[2rem] h-8 px-2 text-xs font-medium rounded-lg border transition-colors tabular-nums <?= $i === $page ? 'bg-primary border-primary text-white' : 'bg-white dark:bg-slate-800 border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700' ?>"><?= $i ?></a>
                                        <?php elseif ($i === 2 || $i === $total_pages - 1): ?>
                                            <span class="px-1.5 text-xs text-slate-400">…</span>
                                        <?php endif; ?>
                                    <?php endfor; ?>

                                    <?php if ($page < $total_pages): ?>
                                        <a href="<?= htmlspecialchars($build_expenses_url(['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>"
                                            class="inline-flex items-center justify-center size-8 border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors">
                                            <span class="material-icons-round text-sm">chevron_right</span>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
            </div>
        </div>
    </main>

    <!-- Modal Receipt Preview -->
    <div id="proofModal" class="fixed inset-0 z-[100] hidden overflow-y-auto" aria-labelledby="modal-title" role="dialog" aria-modal="true">
        <div class="flex items-center justify-center min-h-screen px-4 pt-4 pb-20 text-center sm:block sm:p-0">
            <div id="modalOverlay" class="fixed inset-0 transition-opacity bg-slate-900/60 backdrop-blur-sm opacity-0 duration-300" aria-hidden="true"></div>
            <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>
            <div class="lb-glass-modal inline-block overflow-hidden text-left align-middle transition-all duration-300 transform bg-white dark:bg-surface-dark rounded-2xl shadow-xl sm:my-8 sm:align-middle sm:max-w-4xl sm:w-full opacity-0 translate-y-4 sm:scale-95">
                <div class="p-4 border-b border-slate-200/70 dark:border-slate-800 flex items-center justify-between">
                    <h3 id="modal-title" class="text-sm font-semibold text-slate-900 dark:text-white flex items-center gap-2">
                        <i class="fa-solid fa-receipt text-primary text-xs" aria-hidden="true"></i>
                        <span>Bukti pembayaran</span>
                    </h3>
                    <div class="flex items-center gap-2">
                        <a id="modalDownload" href="" download
                            class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-medium text-slate-600 dark:text-slate-300 hover:text-primary hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors">
                            <i class="fa-solid fa-download text-xs" aria-hidden="true"></i>
                            <span class="hidden sm:inline">Unduh</span>
                        </a>
                        <button type="button" onclick="closeProofModal()"
                            class="inline-flex items-center justify-center size-8 text-slate-400 hover:text-slate-700 dark:hover:text-white bg-slate-100 dark:bg-slate-800 rounded-lg transition-colors"
                            aria-label="Tutup">
                            <i class="fa-solid fa-xmark text-sm" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
                <div class="p-3 bg-slate-50/70 dark:bg-slate-900/50">
                    <div class="max-h-[70vh] overflow-y-auto rounded-xl">
                        <img id="modalImage" src="" alt="Bukti pembayaran" class="w-full h-auto mx-auto rounded-lg hidden">
                        <iframe id="modalPDF" src="" class="w-full h-[70vh] border-0 hidden"></iframe>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        const monthlyExistingData = <?= json_encode($monthly_counts, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        const allowedCategories = <?= json_encode($allowed_categories, JSON_HEX_TAG | JSON_HEX_AMP) ?>;

        function formatRupiah(angka) {
            const clean = String(angka || '').replace(/[^0-9]/g, '');
            if (!clean) return '';
            return clean.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        }

        function parseRupiah(val) {
            const clean = String(val || '').replace(/[^0-9]/g, '');
            return clean ? parseInt(clean, 10) : 0;
        }

        // Single expense amount formatting
        const amountInput = document.getElementById('amount-input');
        if (amountInput) {
            amountInput.addEventListener('input', () => {
                amountInput.value = formatRupiah(amountInput.value);
            });
        }

        // Show info banner when "Pembelian Bahan Baku" selected in single mode
        const singleCatSelect = document.getElementById('single-category-select');
        const inventoryNote = document.getElementById('inventory-note');
        if (singleCatSelect && inventoryNote) {
            const syncCatNote = () => {
                inventoryNote.classList.toggle('hidden', singleCatSelect.value !== 'Pembelian Bahan Baku');
            };
            singleCatSelect.addEventListener('change', syncCatNote);
            syncCatNote();
        }

        // Monthly batch form logic
        const billingMonth = document.getElementById('billing-month');
        const datePolicy = document.getElementById('date-policy');
        const customDateWrap = document.getElementById('custom-date-wrap');
        const monthExistingInfo = document.getElementById('month-existing-info');
        const monthExistingText = document.getElementById('month-existing-text');

        if (datePolicy && customDateWrap) {
            datePolicy.addEventListener('change', () => {
                customDateWrap.classList.toggle('hidden', datePolicy.value !== 'custom');
            });
        }

        function checkMonthlyExisting() {
            if (!billingMonth || !monthExistingInfo || !monthExistingText) return;
            const info = monthlyExistingData[billingMonth.value];
            if (info && info.cnt > 0) {
                monthExistingText.textContent = 'Bulan ' + billingMonth.value + ' sudah memiliki ' + info.cnt + ' catatan pengeluaran (total Rp ' + formatRupiah(Math.round(info.total)) + '). Pastikan tidak ada pencatatan ganda.';
                monthExistingInfo.classList.remove('hidden');
            } else {
                monthExistingInfo.classList.add('hidden');
            }
        }
        if (billingMonth) {
            billingMonth.addEventListener('change', checkMonthlyExisting);
            checkMonthlyExisting();
        }

        const monthlyContainer = document.getElementById('monthly-rows-container');
        const addMonthlyRowBtn = document.getElementById('add-monthly-row');
        const monthlyTotalDisplay = document.getElementById('monthly-total-display');
        const monthlyCountDisplay = document.getElementById('monthly-count-display');

        function recalcMonthlyTotal() {
            if (!monthlyContainer || !monthlyTotalDisplay) return;
            let total = 0;
            let filled = 0;
            monthlyContainer.querySelectorAll('.monthly-amount-input').forEach(inp => {
                const v = parseRupiah(inp.value);
                if (v > 0) {
                    total += v;
                    filled++;
                }
            });
            monthlyTotalDisplay.textContent = 'Rp ' + (formatRupiah(total) || '0');
            if (monthlyCountDisplay) {
                monthlyCountDisplay.textContent = '(' + filled + ' pos terisi)';
            }
        }

        if (monthlyContainer) {
            monthlyContainer.addEventListener('input', (e) => {
                if (e.target.classList.contains('monthly-amount-input')) {
                    e.target.value = formatRupiah(e.target.value);
                    recalcMonthlyTotal();
                }
            });
            monthlyContainer.addEventListener('click', (e) => {
                const btn = e.target.closest('.remove-monthly-row');
                if (!btn) return;
                const rows = monthlyContainer.querySelectorAll('.monthly-row');
                if (rows.length <= 1) {
                    const row = btn.closest('.monthly-row');
                    row.querySelectorAll('input').forEach(i => { i.value = ''; });
                    recalcMonthlyTotal();
                    return;
                }
                btn.closest('.monthly-row').remove();
                recalcMonthlyTotal();
            });
        }

        if (addMonthlyRowBtn && monthlyContainer) {
            addMonthlyRowBtn.addEventListener('click', () => {
                const row = document.createElement('div');
                row.className = 'monthly-row grid grid-cols-1 md:grid-cols-12 gap-2.5 md:gap-3 items-center p-3 md:p-0 rounded-lg border border-slate-200/70 md:border-0 dark:border-slate-800 bg-slate-50/40 md:bg-transparent';
                const opts = allowedCategories.map(c => '<option value="' + c.replace(/"/g, '&quot;') + '">' + c + '</option>').join('');
                row.innerHTML =
                    '<div class="md:col-span-3 min-w-0">' +
                        '<select name="row_category[]" class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-2.5 text-xs font-medium text-slate-900 dark:text-white focus:ring-2 focus:ring-primary/20 focus:border-primary">' + opts + '</select>' +
                    '</div>' +
                    '<div class="md:col-span-5 min-w-0">' +
                        '<input type="text" name="row_description[]" placeholder="Keterangan biaya" class="w-full h-9 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 px-3 text-xs text-slate-900 dark:text-white placeholder:text-slate-400 focus:ring-2 focus:ring-primary/20 focus:border-primary">' +
                    '</div>' +
                    '<div class="md:col-span-3 min-w-0 relative">' +
                        '<span class="absolute left-3 top-1/2 -translate-y-1/2 text-[11px] font-medium text-slate-400">Rp</span>' +
                        '<input type="text" name="row_amount[]" inputmode="numeric" placeholder="0" class="monthly-amount-input w-full h-9 pl-8 pr-3 rounded-lg border border-slate-200 bg-slate-50/80 dark:bg-slate-800/80 dark:border-slate-700 text-xs font-mono font-medium text-right text-slate-900 dark:text-white tabular-nums focus:ring-2 focus:ring-primary/20 focus:border-primary">' +
                    '</div>' +
                    '<div class="md:col-span-1 flex justify-end">' +
                        '<button type="button" class="remove-monthly-row inline-flex items-center justify-center size-8 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 transition-colors" title="Hapus baris" aria-label="Hapus baris">' +
                            '<i class="fa-solid fa-trash-can text-xs" aria-hidden="true"></i>' +
                        '</button>' +
                    '</div>';
                monthlyContainer.appendChild(row);
            });
        }

        // Receipt upload preview & drag/drop
        const fileInput = document.getElementById('file-input');
        const dropZone = document.getElementById('drop-zone');
        const uploadEmpty = document.getElementById('upload-empty');
        const uploadPreview = document.getElementById('upload-preview');
        const uploadThumb = document.getElementById('upload-thumb');
        const uploadPdfIcon = document.getElementById('upload-pdf-icon');
        const fileNameDisplay = document.getElementById('file-name');
        const fileSizeDisplay = document.getElementById('file-size');
        const clearUploadBtn = document.getElementById('clear-upload');

        function renderUploadState(file) {
            if (!uploadEmpty || !uploadPreview) return;
            if (!file) {
                uploadEmpty.classList.remove('hidden');
                uploadPreview.classList.add('hidden');
                uploadThumb.classList.add('hidden');
                uploadThumb.src = '';
                uploadPdfIcon.classList.add('hidden');
                dropZone.classList.remove('border-primary', 'bg-blue-50/40', 'dark:bg-blue-900/10');
                return;
            }
            uploadEmpty.classList.add('hidden');
            uploadPreview.classList.remove('hidden');
            fileNameDisplay.textContent = file.name;
            fileSizeDisplay.textContent = (file.size / 1024).toFixed(1) + ' KB';
            dropZone.classList.add('border-primary', 'bg-blue-50/40', 'dark:bg-blue-900/10');

            if (file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf')) {
                uploadThumb.classList.add('hidden');
                uploadPdfIcon.classList.remove('hidden');
            } else {
                uploadPdfIcon.classList.add('hidden');
                const reader = new FileReader();
                reader.onload = (ev) => {
                    uploadThumb.src = ev.target.result;
                    uploadThumb.classList.remove('hidden');
                };
                reader.readAsDataURL(file);
            }
        }

        if (fileInput && dropZone) {
            fileInput.addEventListener('change', function () {
                renderUploadState(this.files && this.files.length > 0 ? this.files[0] : null);
            });
            if (clearUploadBtn) {
                clearUploadBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    fileInput.value = '';
                    renderUploadState(null);
                });
            }
            ['dragover', 'dragenter'].forEach(evName => {
                dropZone.addEventListener(evName, (e) => {
                    e.preventDefault();
                    dropZone.classList.add('border-primary');
                });
            });
            ['dragleave', 'dragend'].forEach(evName => {
                dropZone.addEventListener(evName, (e) => {
                    e.preventDefault();
                    if (!fileInput.files || fileInput.files.length === 0) {
                        dropZone.classList.remove('border-primary');
                    }
                });
            });
            dropZone.addEventListener('drop', (e) => {
                e.preventDefault();
                if (e.dataTransfer.files.length > 0) {
                    fileInput.files = e.dataTransfer.files;
                    fileInput.dispatchEvent(new Event('change'));
                }
            });
        }

        // Receipt preview modal
        function openProofModal(url) {
            const modal = document.getElementById('proofModal');
            const img = document.getElementById('modalImage');
            const pdf = document.getElementById('modalPDF');
            const download = document.getElementById('modalDownload');
            const ext = url.split('?')[0].split('.').pop().toLowerCase();

            img.classList.add('hidden');
            pdf.classList.add('hidden');
            download.href = url;

            if (ext === 'pdf') {
                pdf.src = url;
                pdf.classList.remove('hidden');
            } else {
                img.src = url;
                img.classList.remove('hidden');
            }

            modal.classList.remove('hidden');
            document.body.style.overflow = 'hidden';
            setTimeout(() => {
                modal.querySelector('#modalOverlay').classList.remove('opacity-0');
                modal.querySelector('.inline-block').classList.remove('opacity-0', 'translate-y-4', 'sm:scale-95');
            }, 10);
        }

        function closeProofModal() {
            const modal = document.getElementById('proofModal');
            if (!modal || modal.classList.contains('hidden')) return;
            modal.querySelector('#modalOverlay').classList.add('opacity-0');
            modal.querySelector('.inline-block').classList.add('opacity-0', 'translate-y-4', 'sm:scale-95');
            setTimeout(() => {
                modal.classList.add('hidden');
                document.body.style.overflow = '';
                document.getElementById('modalImage').src = '';
                document.getElementById('modalPDF').src = '';
            }, 250);
        }

        window.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') closeProofModal();
        });
        document.getElementById('modalOverlay')?.addEventListener('click', closeProofModal);

        function confirmDeletePost(id) {
            confirmDialog({
                title: 'Hapus pengeluaran ini?',
                message: 'Data dihapus permanen. Tindakan ini tidak bisa dibatalkan.',
                confirmLabel: 'Hapus pengeluaran',
                tone: 'danger'
            }).then(function (ok) {
                if (ok) document.getElementById('delete-form-' + id).submit();
            });
        }
    </script>
</body>

</html>

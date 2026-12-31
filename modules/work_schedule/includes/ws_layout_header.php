<?php
/**
 * Daily Work Schedule — page layout (top). Uses the Construction design system
 * files as they are, always in the Ocean Slate colours.
 *
 * Before including: $conn, $pageTitle; optional $pageStyles.
 */
require_once dirname(__DIR__, 3) . '/modules/construction/includes/ui/co_ui_helpers.php';
require_once dirname(__DIR__, 3) . '/modules/construction/includes/construction_theme_helpers.php';

if (!isset($brand)) {
    $brand = getBrandSettings($conn);
}
$appBase = get_application_web_root();
$wsBase = $appBase . '/modules/work_schedule';
$coAssets = $appBase . '/modules/construction/assets';
$constructionBase = $appBase . '/modules/construction';
$coUiV2 = true;

$wsTheme = co_theme_template_by_id('ocean_slate') ?? co_theme_defaults();
$wsThemeCss = erp_theme_css_variables($wsTheme);

$U = (!empty($_SESSION['user']) && is_array($_SESSION['user'])) ? $_SESSION['user'] : [];
$fullName = $U['full_name'] ?? $U['fullname'] ?? ($_SESSION['fullname'] ?? 'User');
$userName = $U['username'] ?? ($_SESSION['username'] ?? '');
$avatarInitial = strtoupper(substr(trim($fullName ?: $userName ?: 'U'), 0, 1));
$currentPage = basename($_SERVER['PHP_SELF']);

$wsNav = [
    ['index.php', 'bi-speedometer2', 'Dashboard'],
    ['day.php', 'bi-calendar-day', 'Daily schedule'],
    ['days.php', 'bi-clock-history', 'History'],
    ['setup.php', 'bi-geo-alt', 'Sites, homes & drive times'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($pageTitle ?? 'Work Schedule') ?> - Work Schedule | <?= h($brand['system_name']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?= h($coAssets) ?>/construction.css?v=20260510-1548" rel="stylesheet">
    <link href="<?= h($coAssets) ?>/construction-ui-v2.css?v=20260729-badges1" rel="stylesheet">
    <style id="co-theme-vars">body.co-ui-v2 { <?= $wsThemeCss ?> }</style>
    <style>
        :root {
            --primary: <?= h($wsTheme['primary']) ?>;
            --primary-light: <?= h($wsTheme['primary_hover']) ?>;
            --primary-dark: <?= h($wsTheme['primary_hover']) ?>;
            --accent: <?= h($wsTheme['accent']) ?>;
            --shadow: 0 4px 12px rgba(0,0,0,0.1);
            --shadow-lg: 0 8px 24px rgba(0,0,0,0.12);
        }
        body { background: var(--construction-page-bg); min-height: 100vh; font-family: 'Segoe UI', sans-serif; }
        .sidebar { min-height: 100vh; width: 260px; flex: 0 0 260px; position: sticky; top: 0; z-index: 1030; overflow-y: auto; overflow-x: hidden; }
        .co-main-wrap { min-width: 0; }
        .co-sidebar-logo-img { width: 40px; height: 40px; object-fit: contain; border-radius: 8px; }
        .slink { display: flex; align-items: center; gap: 0.75rem; padding: 0.6rem 0.9rem; margin: 0.15rem 0.5rem; border-radius: 10px; text-decoration: none; min-height: 44px; }
        .sicon { flex-shrink: 0; width: 28px; height: 28px; display: grid; place-items: center; border-radius: 8px; }
        .nav-sect { font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.08em; opacity: 0.7; margin: 0.5rem 0 0.25rem 0.75rem; }
        .card-round { border: 0; border-radius: 16px; box-shadow: var(--shadow); }
        .avatar { width: 36px; height: 36px; border-radius: 50%; display: grid; place-items: center; font-weight: 700; }
        .sidebar { transition: transform 0.25s ease; }
        @media (max-width: 767px) {
            .sidebar { position: fixed; left: 0; top: 0; height: 100vh; width: 280px; max-width: 88vw; z-index: 1040; transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .co-sidebar-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.35); z-index: 1035; }
            .co-sidebar-overlay.show { display: block; }
        }
        @media (min-width: 768px) { .co-mobile-menu-btn { display: none !important; } }
        @media print { .no-print, .sidebar, .navbar { display: none !important; } }
        <?= $pageStyles ?? '' ?>
    </style>
</head>
<body class="co-ui-v2" data-co-theme-mode="dark">
<?php
$asWidget = dirname(__DIR__, 3) . '/includes/attendance_self_widget.php';
if (is_file($asWidget)) { require $asWidget; }
?>
<div class="co-sidebar-overlay no-print" id="co-sidebar-overlay" aria-hidden="true"></div>
<div class="d-flex flex-column flex-md-row">
    <aside class="sidebar no-print d-flex flex-column p-3" id="co-sidebar" role="navigation">
        <div class="d-flex align-items-center gap-2 mb-2">
            <?php if ($logoSrc = brand_logo_src($brand)): ?>
                <img src="<?= h($logoSrc) ?>" alt="" class="co-sidebar-logo-img">
            <?php endif; ?>
            <span class="fw-bold" style="color: var(--accent)"><?= h($brand['system_name']) ?></span>
        </div>
        <small class="text-muted mb-3">Daily Work Schedule</small>

        <?php foreach ($wsNav as [$file, $icon, $label]): ?>
            <a href="<?= h($wsBase . '/' . $file) ?>" class="slink <?= $currentPage === $file ? 'active' : '' ?>">
                <span class="sicon"><i class="bi <?= h($icon) ?>"></i></span><span class="slabel"><?= h($label) ?></span>
            </a>
        <?php endforeach; ?>

        <div class="nav-sect mt-3">Switch Module</div>
        <a href="<?= h($appBase) ?>/select-module" class="slink co-switch-module">
            <span class="sicon"><i class="bi bi-arrow-left-right"></i></span>
            <span class="slabel">Switch Module</span>
        </a>
        <div class="co-company-chip mt-auto">
            <strong>Work Schedule</strong>
            Ocean Slate
        </div>
    </aside>
    <div class="flex-grow-1 co-main-wrap">
        <nav class="navbar navbar-expand no-print">
            <div class="container-fluid">
                <button type="button" class="btn btn-link co-mobile-menu-btn p-2 me-2" id="co-mobile-menu-btn" aria-label="Open menu"><i class="bi bi-list" style="font-size: 1.5rem"></i></button>
                <span class="navbar-brand fw-bold" style="color:var(--primary)"><?= h($brand['system_name']) ?> — Work Schedule</span>
                <div class="dropdown ms-auto">
                    <a href="#" class="d-flex align-items-center text-decoration-none dropdown-toggle" data-bs-toggle="dropdown">
                        <div class="avatar me-2"><?= h($avatarInitial) ?></div>
                        <span class="me-2 d-none d-md-inline"><?= h($fullName) ?></span>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end shadow">
                        <li><a class="dropdown-item" href="<?= h($appBase) ?>/profile"><i class="bi bi-person-circle me-2"></i>Profile</a></li>
                        <li><a class="dropdown-item text-danger" href="<?= h($appBase) ?>/logout"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
                    </ul>
                </div>
            </div>
        </nav>
        <div class="container-fluid co-content my-4 px-3 px-lg-4">

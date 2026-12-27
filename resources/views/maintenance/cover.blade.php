<!DOCTYPE html>
<html lang="id">

<script>
    (function() {
        try {
            const theme = localStorage.getItem('app-skin-dark');

            document.documentElement.classList.toggle(
                'app-skin-dark',
                theme === 'app-skin-dark'
            );
        } catch (error) {
            // Gunakan tema default jika localStorage tidak tersedia.
        }
    })();
</script>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>{{ $pageTitle ?? 'Fitur Sedang Disiapkan' }} | Internal System Lapas Banceuy</title>

    <link rel="shortcut icon" href="{{ asset('assets/images/favicon.ico') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/bootstrap.min.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendors/css/vendors.min.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/theme.min.css') }}">

    <style>
        .maintenance-status {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 7px 11px;
            margin-bottom: 22px;
            border-radius: 30px;
            background: rgba(13, 110, 253, .08);
            color: #0d6efd;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .06em;
            text-transform: uppercase;
        }

        .maintenance-status::before {
            content: "";
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: currentColor;
        }

        .maintenance-description {
            max-width: 390px;
            line-height: 1.8;
        }

        .maintenance-action {
            min-height: 48px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
        }

        /* Maintenance - Dark Theme */
        html.app-skin-dark .maintenance-status {
            background: rgba(13, 110, 253, .16);
            color: #6ea8fe;
        }

        @media (max-width: 991.98px) {
            .auth-cover-content-inner {
                display: none !important;
            }

            .auth-cover-sidebar-inner {
                width: 100% !important;
            }

            .auth-cover-card-wrapper {
                min-height: 100vh;
            }

            .auth-cover-card {
                max-width: 560px;
                margin: 0 auto;
            }
        }
    </style>
</head>

<body>
    <main class="auth-cover-wrapper">
        <div class="auth-cover-content-inner">
            <div class="auth-cover-content-wrapper">
                <div class="auth-img">
                    <img src="{{ asset('assets/images/auth/auth-cover-maintenance-bg.svg') }}"
                        alt="Ilustrasi pemeliharaan sistem" class="img-fluid">
                </div>
            </div>
        </div>

        <div class="auth-cover-sidebar-inner">
            <div class="auth-cover-card-wrapper">
                <div class="auth-cover-card p-sm-5">

                    <div class="wd-50 mb-5">
                        <img src="{{ asset('assets/images/logo-abbr.png') }}" alt="Logo Lapas Banceuy"
                            class="img-fluid">
                    </div>

                    <span class="maintenance-status">
                        {{ $statusLabel ?? 'Segera Hadir' }}
                    </span>

                    <h2 class="fs-20 fw-bolder mb-3">
                        {{ $heading ?? 'Fitur Sedang Disiapkan' }}
                    </h2>

                    @if (!empty($subheading))
                        <h4 class="fs-13 fw-bold mb-2">
                            {{ $subheading }}
                        </h4>
                    @endif

                    <p class="fs-12 fw-medium text-muted maintenance-description mb-0">
                        {{ $message ?? 'Fitur ini sedang dalam tahap pengembangan. Silakan kembali lagi setelah pembaruan selesai.' }}
                    </p>

                    <div class="mt-5">
                        <a href="{{ $backUrl ?? url('/admin-banceuy') }}"
                            class="btn btn-lg btn-primary w-100 maintenance-action">
                            <i class="feather-arrow-left"></i>
                            {{ $backLabel ?? 'Kembali ke Dashboard' }}
                        </a>
                    </div>

                    <p class="fs-10 text-muted text-center mt-5 mb-0">
                        Internal System · Lembaga Pemasyarakatan Kelas IIA Banceuy
                    </p>

                </div>
            </div>
        </div>
    </main>
</body>

</html>

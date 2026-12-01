<!DOCTYPE html>
<html lang="{{ $page->copy->language }}" data-theme="light" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'">
    <title>{{ $page->copy->text('LOGIN_TITLE') }}</title>
    <link rel="icon" href="assets/brand/favicon-32.png?v={{ substr(hash_file('sha256', public_path('assets/brand/favicon-32.png')),0,12) }}" type="image/png" sizes="32x32">
    <link rel="icon" href="assets/brand/favicon-16.png?v={{ substr(hash_file('sha256', public_path('assets/brand/favicon-16.png')),0,12) }}" type="image/png" sizes="16x16">
    <link rel="apple-touch-icon" href="assets/brand/apple-touch-icon.png?v={{ substr(hash_file('sha256', public_path('assets/brand/apple-touch-icon.png')),0,12) }}" sizes="180x180">
    <link rel="manifest" href="site.webmanifest?v={{ substr(hash_file('sha256', public_path('site.webmanifest')),0,12) }}">
    <meta name="theme-color" content="#662af4">
    <link rel="stylesheet" href="assets/vendor/tabler/1.7.1/tabler.min.css">
    <link rel="stylesheet" href="assets/css/app_ui.css?v={{ substr(hash_file('sha256', public_path('assets/css/app_ui.css')),0,12) }}">
</head>
<body class="chrono-auth d-flex flex-column">
    <main class="page page-center">
        <div class="chrono-sign-in">
            <section class="chrono-sign-in-form" aria-labelledby="chronologin-heading">
                <div class="chrono-sign-in-brand">
                    <img src="assets/brand/app-icon-192.png?v={{ substr(hash_file('sha256', public_path('assets/brand/app-icon-192.png')),0,12) }}" width="36" height="36" alt="">
                    <span>Quodara Chrono</span>
                </div>
                <h1 id="chronologin-heading">{{ $page->copy->text('LOGIN_BUTTON') }}</h1>
                @if ($page->error)
                    <div class="alert alert-danger mb-3" role="alert">{{ $page->error }}</div>
                @endif
                @if ($page->successMessage)
                    <div class="alert alert-success mb-3" role="status">{{ $page->successMessage }}</div>
                @endif
                <form method="post" action="login.php">
                    <fieldset @disabled(! $page->interactions->login)>
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="login-username">{{ $page->copy->text('USERNAME_LABEL') }}</label>
                            <input type="text" id="login-username" name="username" autocomplete="username" class="form-control" required autofocus>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="login-password">{{ $page->copy->text('PASSWORD_LABEL') }}</label>
                            <input type="password" id="login-password" name="password" autocomplete="current-password" class="form-control" required>
                        </div>
                        <div class="form-footer">
                            <button type="submit" class="btn btn-primary w-100">{{ $page->copy->text('LOGIN_BUTTON') }}</button>
                        </div>
                    </fieldset>
                </form>
                @if ($page->showSetup || $page->showRegistration)
                    <div class="chrono-sign-in-links">
                        @if ($page->showSetup)<a href="setup.php">{{ $page->copy->text('SETUP_LINK') }}</a>@endif
                        @if ($page->showRegistration)<a href="register.php">{{ $page->copy->text('REGISTER_BUTTON') }}</a>@endif
                    </div>
                @endif
            </section>
            <div class="chrono-sign-in-art" aria-hidden="true"></div>
        </div>
    </main>
</body>
</html>

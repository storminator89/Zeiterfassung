<!DOCTYPE html>
<html lang="{{ $page->copy->language }}" data-theme="light" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'">
    <title>{{ $page->copy->text('LOGIN_TITLE') }}</title>
    <link rel="icon" href="{{ \App\Http\PublicAssets::versioned('assets/brand/favicon-32.png') }}" type="image/png" sizes="32x32">
    <link rel="icon" href="{{ \App\Http\PublicAssets::versioned('assets/brand/favicon-16.png') }}" type="image/png" sizes="16x16">
    <link rel="apple-touch-icon" href="{{ \App\Http\PublicAssets::versioned('assets/brand/apple-touch-icon.png') }}" sizes="180x180">
    <link rel="manifest" href="{{ \App\Http\PublicAssets::versioned('site.webmanifest') }}">
    <meta name="theme-color" content="#662af4">
    <link rel="stylesheet" href="{{ \App\Http\PublicAssets::TABLER }}">
    <link rel="stylesheet" href="{{ \App\Http\PublicAssets::versioned('assets/css/app_ui.css') }}">
</head>
<body class="chrono-auth d-flex flex-column">
    <main class="page page-center">
        <div class="chrono-sign-in">
            <section class="chrono-sign-in-form" aria-labelledby="chronologin-heading">
                <div class="chrono-sign-in-brand">
                    <img src="{{ \App\Http\PublicAssets::versioned('assets/brand/app-icon-192.png') }}" width="36" height="36" alt="">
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

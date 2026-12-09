<?php
// Token CSRF per sesi (synchronizer token).
// Dikirim klien lewat header X-CSRF-Token (fetch) atau field hidden csrf_token (form).

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_request_token(): ?string
{
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        return (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
    }
    if (isset($_POST['csrf_token'])) {
        return (string) $_POST['csrf_token'];
    }
    return null;
}

function csrf_valid(?string $token): bool
{
    return $token !== null && $token !== '' && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

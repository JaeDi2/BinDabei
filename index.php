<?php
// Startseite der Teamkabine. Wird über PHP ausgeliefert, damit die Sicherheits-Kopfzeilen immer mitkommen,
// egal ob Apache oder nginx die Seite beantwortet (der Hoster erlaubt keine eigenen nginx-Anweisungen).
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');   // nach einem Update sofort die neue Version
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Strict-Transport-Security: max-age=86400');
header('Cross-Origin-Opener-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
readfile(__DIR__ . '/app.html');

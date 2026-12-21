<?php
// Only the configured KeenDNS hostname is served over TLS at the router.
// Keep requests addressed to localhost or the LAN IP unchanged.
$keeneticHost = strtolower((string) getenv('MARLEVOX_KEENETIC_PUBLIC_HOST'));
$requestHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$backendPort = (string) getenv('MARLEVOX_KEENETIC_BACKEND_PORT');
$allowedHosts = [$keeneticHost, $keeneticHost . ':443', $keeneticHost . ':' . $backendPort];
if ($keeneticHost !== '' && in_array($requestHost, $allowedHosts, true)) {
    $_SERVER['HTTP_HOST'] = $keeneticHost;
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['SERVER_PORT'] = '443';
    $_SERVER['REQUEST_SCHEME'] = 'https';
}

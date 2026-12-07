<html class="dark">

<head>
    <base href="/">
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, viewport-fit=cover" />
    <title>Sollu | Cockpit</title>
    <link rel="icon" href="img/icon.png">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#FFFFFF">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Sollu">
    <link rel="apple-touch-icon" sizes="180x180" href="img/apple-touch-icon.png?v=2">
    <link rel="manifest" href="build/manifest.webmanifest">
    @routes
    @vite(['resources/css/app.css', 'resources/js/cockpit.js'])
    @inertiaHead
</head>

<body class="text-neutral-800 overflow-x-hidden overscroll-y-none" style="margin: 0px">
    @inertia
</body>

</html>

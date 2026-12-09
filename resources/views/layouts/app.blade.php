<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}"><title>@yield('title', $brand['app_name'])</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
@brandcss
@stack('head')
</head>
<body>
<nav class="navbar navbar-dark sidebar px-3">
  <a class="navbar-brand d-flex align-items-center gap-2" href="/">
    @if($brand['logo_path'])<img src="{{ asset('storage/'.$brand['logo_path']) }}" alt="" height="28">@endif
    <span>{{ $brand['app_name'] }}</span><small class="text-white-50">{{ $brand['tagline'] }}</small>
  </a>
  <div class="d-flex gap-2">
    <a class="btn btn-sm btn-outline-light" href="{{ route('pos.screen') }}">POS</a>
    <a class="btn btn-sm btn-outline-light" href="{{ route('settings.brand') }}">Settings</a>
  </div>
</nav>
<main class="container-fluid py-3">@yield('content')</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
@stack('scripts')
</body></html>

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full bg-white">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{{ isset($title) ? $title.' - '.config('app.name') : config('app.name') }}</title>
  <!-- Styles -->
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>

  <div id="app">
    <main>
        {{ $slot }}
    </main>
  </div>
</body>
</html>
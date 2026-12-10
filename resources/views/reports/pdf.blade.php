<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #111; }
  h1 { font-size: 18px; margin: 0 0 4px; }
  .sub { color: #555; margin-bottom: 16px; }
  table { width: 100%; border-collapse: collapse; }
  th, td { border: 1px solid #999; padding: 6px 8px; text-align: left; }
  th { background: #eee; }
  tr:nth-child(even) td { background: #f7f7f7; }
  .foot { margin-top: 16px; color: #777; font-size: 10px; }
</style>
</head>
<body>
  <h1>{{ $title }}</h1>
  <div class="sub">{{ $subtitle }}</div>
  <table>
    <thead>
      <tr>
        @foreach ($headers as $header)
          <th>{{ $header }}</th>
        @endforeach
      </tr>
    </thead>
    <tbody>
      @forelse ($rows as $row)
        <tr>
          @foreach ($row as $cell)
            <td>{{ $cell }}</td>
          @endforeach
        </tr>
      @empty
        <tr><td colspan="{{ count($headers) }}">No data for this report.</td></tr>
      @endforelse
    </tbody>
  </table>
  <div class="foot">Generated {{ $generatedAt }} · AldidsWifi</div>
</body>
</html>

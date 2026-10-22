@if (!empty($monthlySummary))
  @php
    $mapTotal = array_sum(array_column($monthlySummary, 'map'));
    $disrepTotal = array_sum(array_column($monthlySummary, 'disrep'));
  @endphp

  <p style="margin-top:24px;"><b>Meters Programmed (Autoprogramming) — Monthly Summary</b></p>

  <table role="presentation" class="error-table">
    <thead>
      <tr>
        <th style="background-color:#1e8449;">Month</th>
        <th class="num" style="background-color:#1e8449;">MAP</th>
        <th class="num" style="background-color:#1e8449;">DISREP</th>
        <th class="num" style="background-color:#1e8449;">Total</th>
      </tr>
    </thead>
    <tbody>
      @foreach ($monthlySummary as $row)
        <tr>
          <td>{{ $row['month'] }}</td>
          <td class="num">{{ number_format($row['map']) }}</td>
          <td class="num">{{ number_format($row['disrep']) }}</td>
          <td class="num">{{ number_format($row['map'] + $row['disrep']) }}</td>
        </tr>
      @endforeach
      <tr class="total-row">
        <td style="background-color:#eafaf1;">Total</td>
        <td class="num" style="background-color:#eafaf1;">{{ number_format($mapTotal) }}</td>
        <td class="num" style="background-color:#eafaf1;">{{ number_format($disrepTotal) }}</td>
        <td class="num" style="background-color:#eafaf1;">{{ number_format($mapTotal + $disrepTotal) }}</td>
      </tr>
    </tbody>
  </table>
@endif

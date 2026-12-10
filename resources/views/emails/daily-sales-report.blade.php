@extends('emails.layout')

@section('title', 'Sales summary — '.$date)

@section('content')
  <h1>Sales summary</h1>
  <p class="muted" style="margin-bottom: 20px;">{{ $teamName }} · {{ $date }}</p>

  <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
    <tr><td class="row-label">Gross</td><td class="row-value">{{ $currency }} {{ $summary['gross'] }}</td></tr>
    <tr><td class="row-label">Discounts</td><td class="row-value">−{{ $currency }} {{ $summary['discounts'] }}</td></tr>
    <tr><td class="row-label">Tax / VAT</td><td class="row-value">{{ $currency }} {{ $summary['tax'] }}</td></tr>
    <tr><td class="row-label">Gateway fees</td><td class="row-value">−{{ $currency }} {{ $summary['fees'] }}</td></tr>
    <tr><td class="total-label">Net</td><td class="total-value">{{ $currency }} {{ $summary['net'] }}</td></tr>
  </table>

  <p class="muted" style="margin-top: 14px;">{{ $summary['count'] }} sale(s) · average ticket {{ $currency }} {{ $summary['average_ticket'] }}</p>

  <h2>By payment method</h2>
  @if (!empty($byMethod))
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
      <tr>
        <th class="th">Method</th>
        <th class="th th-r">Amount</th>
        <th class="th th-r">Sales</th>
      </tr>
      @foreach ($byMethod as $row)
        <tr>
          <td class="td" style="text-transform: capitalize;">{{ str_replace('_', ' ', $row['method']) }}</td>
          <td class="td td-r">{{ $currency }} {{ $row['amount'] }}</td>
          <td class="td td-r">{{ $row['count'] }}</td>
        </tr>
      @endforeach
    </table>
  @else
    <p class="muted">No payment-method sales on this day.</p>
  @endif
@endsection

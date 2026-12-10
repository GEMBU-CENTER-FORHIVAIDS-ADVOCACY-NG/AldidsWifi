{{ $teamName }} — sales summary for {{ $date }}

Gross: {{ $currency }} {{ $summary['gross'] }}
Discounts: {{ $currency }} {{ $summary['discounts'] }}
Tax: {{ $currency }} {{ $summary['tax'] }}
Gateway fees: {{ $currency }} {{ $summary['fees'] }}
Net: {{ $currency }} {{ $summary['net'] }}
Sales: {{ $summary['count'] }} (average ticket {{ $summary['average_ticket'] }})

By payment method:
@foreach ($byMethod as $row)
- {{ $row['method'] }}: {{ $currency }} {{ $row['amount'] }} ({{ $row['count'] }} sales)
@endforeach

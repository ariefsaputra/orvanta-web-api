<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Payslip {{ $payslip->period->format('Y-m') }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 5px; border-bottom: 1px solid #ddd; }
        td:last-child { text-align: right; }
    </style>
</head>
<body>
    <h1>{{ $payslip->employee_snapshot['company_name'] }}</h1>
    <h2>Payslip {{ $payslip->period->format('Y-m') }}</h2>
    <p>{{ $payslip->employee_snapshot['name'] }} ({{ $payslip->employee_snapshot['employee_number'] }})</p>
    <p>Workdays: {{ $payslip->source_snapshot['paid_workdays'] }} / {{ $payslip->source_snapshot['total_workdays'] }}</p>
    <table>
        <tr><td>Base salary</td><td>IDR {{ $payslip->base_amount }}</td></tr>
        @foreach ($payslip->allowances as $line)
            <tr><td>{{ $line['name'] }}</td><td>IDR {{ $line['amount'] }}</td></tr>
        @endforeach
        <tr><td>Gross pay</td><td>IDR {{ $payslip->gross_amount }}</td></tr>
        @foreach ($payslip->deductions as $line)
            <tr><td>{{ $line['name'] }}</td><td>IDR -{{ $line['amount'] }}</td></tr>
        @endforeach
        <tr><td>Total deductions</td><td>IDR {{ $payslip->deduction_amount }}</td></tr>
        <tr><td>Net pay</td><td>IDR {{ $payslip->net_amount }}</td></tr>
    </table>
</body>
</html>

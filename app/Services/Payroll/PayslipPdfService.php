<?php

namespace App\Services\Payroll;

use App\Models\Payslip;
use App\Models\User;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\HttpFoundation\Response;

class PayslipPdfService
{
    public function __construct(private readonly PayslipService $payslips) {}

    public function download(User $actor, Payslip $payslip): Response
    {
        abort_unless($payslip->status === 'published', 404);
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('payslip', ['payslip' => $payslip])->render(), 'UTF-8');
        $pdf->render();
        $contents = $pdf->output();
        $this->payslips->auditDownload($actor, $payslip);

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="payslip-'.$payslip->period->format('Y-m').'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

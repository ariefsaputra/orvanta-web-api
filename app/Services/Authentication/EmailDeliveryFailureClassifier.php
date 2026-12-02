<?php

namespace App\Services\Authentication;

use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

class EmailDeliveryFailureClassifier
{
    public function classify(Throwable $exception): EmailDeliveryFailure
    {
        if ($exception instanceof UnexpectedResponseException) {
            return $this->classifySmtpResponse((int) $exception->getCode());
        }

        if ($exception instanceof HttpTransportException) {
            return $this->classifyHttpResponse((int) $exception->getResponse()->getStatusCode());
        }

        if ($exception instanceof RfcComplianceException) {
            return new EmailDeliveryFailure('permanent_recipient', 'invalid_recipient_address', false);
        }

        if ($exception instanceof TransportExceptionInterface) {
            return new EmailDeliveryFailure('transient_provider', 'transport_failure', true);
        }

        if ($exception instanceof \InvalidArgumentException || $exception instanceof \LogicException) {
            return new EmailDeliveryFailure('configuration', 'invalid_delivery_configuration', false);
        }

        return new EmailDeliveryFailure('internal', 'internal_processing_error', false);
    }

    private function classifySmtpResponse(int $code): EmailDeliveryFailure
    {
        if ($code >= 400 && $code < 500) {
            return new EmailDeliveryFailure('transient_provider', 'smtp_temporary_failure', true);
        }

        if (in_array($code, [550, 551, 553], true)) {
            return new EmailDeliveryFailure('permanent_recipient', 'smtp_recipient_rejected', false);
        }

        return new EmailDeliveryFailure('configuration', 'smtp_permanent_failure', false);
    }

    private function classifyHttpResponse(int $status): EmailDeliveryFailure
    {
        if ($status === 408 || $status === 425 || $status === 429 || $status >= 500) {
            return new EmailDeliveryFailure('transient_provider', 'provider_temporary_failure', true);
        }

        if ($status === 400 || $status === 422) {
            return new EmailDeliveryFailure('permanent_recipient', 'provider_rejected_message', false);
        }

        return new EmailDeliveryFailure('configuration', 'provider_configuration_failure', false);
    }
}

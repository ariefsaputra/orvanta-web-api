<?php

namespace App\Services\Authentication;

use App\Models\EmployeeInvitation;
use App\Notifications\EmployeeInvitationNotification;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

class EmployeeInvitationDelivery
{
    public function __construct(private readonly EmployeeInvitationCapability $capability) {}

    public function send(EmployeeInvitation $invitation, string $email): void
    {
        $configuredBaseUrl = config('employee_invitations.link_base_url');
        $baseUrl = rtrim(
            is_string($configuredBaseUrl) && $configuredBaseUrl !== ''
                ? $configuredBaseUrl
                : rtrim((string) config('app.url'), '/').'/employee-invitations',
            '/',
        );
        $parts = parse_url($baseUrl);
        $allowsLocalHttp = app()->environment(['local', 'testing']);

        if (! is_array($parts)
            || ! isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (($parts['scheme'] ?? null) !== 'https'
                && ! ($allowsLocalHttp && ($parts['scheme'] ?? null) === 'http'))) {
            throw new RuntimeException('Employee invitation link base URL must be a valid HTTPS URL.');
        }

        $url = $baseUrl.'/'.rawurlencode((string) $invitation->getKey())
            .'?'.http_build_query($this->capability->issue($invitation), '', '&', PHP_QUERY_RFC3986);

        Notification::route('mail', $email)->notify(
            new EmployeeInvitationNotification($url, $invitation->expires_at),
        );
    }
}

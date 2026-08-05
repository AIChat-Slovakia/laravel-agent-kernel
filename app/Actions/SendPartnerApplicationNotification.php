<?php

namespace App\Actions;

use App\Jobs\SendLoopsEmailJob;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;

class SendPartnerApplicationNotification
{
    /**
     * Queue a partner application notification email via Loops, so the HTTP
     * request returns immediately instead of waiting on an outbound send.
     *
     * @param  array<string, mixed>  $data  Validated partner application payload.
     */
    public function execute(array $data): void
    {
        $recipient = (string) config('partners.notifications_email');

        if ($recipient === '') {
            Log::warning('Partner application notification skipped — no recipient configured', [
                'email' => $data['email'] ?? null,
            ]);

            return;
        }

        $applicantEmail = (string) ($data['email'] ?? '');
        $agency = (string) ($data['agency_name'] ?? 'Unknown agency');

        SendLoopsEmailJob::dispatch(
            receiverEmail: $recipient,
            emailContent: View::make('emails.partner-application', ['application' => $data])->render(),
            subjectLine: 'New partner application: '.$agency,
            replyTo: $applicantEmail !== '' ? $applicantEmail : null,
        );

        Log::info('Partner application notification queued', [
            'recipient' => $recipient,
            'agency_name' => $data['agency_name'] ?? null,
            'applicant_email' => $applicantEmail !== '' ? $applicantEmail : null,
        ]);
    }
}

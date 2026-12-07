<?php

namespace App\Service;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class EmailService
{
    public function __construct(
        private readonly TransportInterface $mailerTransport,
        private readonly string $mailFrom,
        private readonly string $mailerDsn,
    ) {
    }

    /**
     * Sends email synchronously (bypasses Messenger) so callers get immediate errors.
     *
     * @param list<array{content: string, filename: string, contentType?: string}> $attachments
     *
     * @return array{to: string, subject: string, discarded: bool}
     */
    public function send(
        string $to,
        string $subject,
        string $textBody,
        ?string $htmlBody = null,
        array $attachments = [],
        ?Address $from = null,
        ?Address $replyTo = null,
    ): array {
        $to = trim($to);
        $subject = trim($subject);
        $textBody = trim($textBody);

        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new BadRequestHttpException('A valid recipient email is required');
        }

        if ($subject === '') {
            throw new BadRequestHttpException('Subject is required');
        }

        if ($textBody === '') {
            throw new BadRequestHttpException('Message body is required');
        }

        $configuredFrom = trim($this->mailFrom);
        if ($configuredFrom === '' || !filter_var($configuredFrom, FILTER_VALIDATE_EMAIL)) {
            throw new BadRequestHttpException('MAIL_FROM is not configured with a valid email address');
        }

        // Drivers may send as their own mailbox in the same domain as MAIL_FROM
        // (e.g. driver1@dmg-software.de). Foreign domains (yahoo, gmail, …) are
        // rewritten to MAIL_FROM so providers like STRATO accept Envelope-From;
        // the requested address stays in Reply-To.
        $allowedDomain = $this->emailDomain($configuredFrom);
        if (null === $from) {
            $fromAddress = new Address($configuredFrom, 'Delivery');
        } elseif ($this->sameEmailDomain($from->getAddress(), $allowedDomain)) {
            $fromAddress = $from;
        } else {
            $displayName = trim($from->getName());
            $fromAddress = new Address(
                $configuredFrom,
                '' !== $displayName ? $displayName : 'Delivery',
            );
            if (null === $replyTo) {
                $replyTo = $from;
            }
        }

        $email = (new Email())
            ->from($fromAddress)
            ->to($to)
            ->subject($subject)
            ->text($textBody);

        if (null !== $replyTo) {
            $email->replyTo($replyTo);
        }

        if ($htmlBody !== null && trim($htmlBody) !== '') {
            $email->html($htmlBody);
        }

        foreach ($attachments as $attachment) {
            $content = $attachment['content'] ?? '';
            $filename = trim((string) ($attachment['filename'] ?? ''));
            if ($content === '' || $filename === '') {
                continue;
            }
            $email->attach(
                $content,
                $filename,
                $attachment['contentType'] ?? 'application/octet-stream',
            );
        }

        try {
            $this->mailerTransport->send($email);
        } catch (TransportExceptionInterface $e) {
            throw new BadRequestHttpException('Failed to send email: '.$e->getMessage(), $e);
        }

        return [
            'to' => $to,
            'subject' => $subject,
            'discarded' => $this->isNullTransport(),
        ];
    }

    /**
     * @return array{to: string, subject: string, discarded: bool}
     */
    public function sendTest(string $to): array
    {
        $subject = 'Delivery — test email';
        $text = "This is a test email from the Delivery admin panel.\n\n"
            ."If you received this message, outbound email is configured correctly.\n";

        $html = '<p>This is a <strong>test email</strong> from the Delivery admin panel.</p>'
            .'<p>If you received this message, outbound email is configured correctly.</p>';

        return $this->send($to, $subject, $text, $html);
    }

    /**
     * Sends a sample Lieferbestätigung (HTML body + PDF attachment) for Mailpit / SMTP tests.
     *
     * @return array{to: string, subject: string, discarded: bool, filename: string}
     */
    public function sendConfirmationSample(string $to, string $pdfBinary, string $filename, string $customerName): array
    {
        return $this->sendDeliveryConfirmation($to, $pdfBinary, $filename, $customerName, true);
    }

    /**
     * Sends left-on-site notification + Lieferbestätigung PDF (admin sample / legacy helper).
     *
     * @return array{to: string, subject: string, discarded: bool, filename: string}
     */
    public function sendDeliveryConfirmation(
        string $to,
        string $pdfBinary,
        string $filename,
        string $customerName,
        bool $isTest = false,
        ?string $intendedClientEmail = null,
    ): array {
        $intended = $this->normalizedEmail($intendedClientEmail);
        $redirected = null !== $intended && strcasecmp(trim($to), $intended) !== 0;

        $subject = $this->withIntendedRecipientSuffix(
            'Lieferbenachrichtigung – Ware vor Ort abgestellt'.($isTest ? ' (Testdaten)' : ''),
            $intended,
            $to,
        );
        $redirectNote = '';
        if ($redirected) {
            $redirectNote = "\n\n[Testmodus] Empfänger laut Auftrag: ".$intended
                ." — E-Mail wurde an die Testadresse umgeleitet.\n";
        }

        $text = "Sehr geehrte Damen und Herren,\n\n"
            ."vielen Dank für Ihre Bestellung bei myspiegel.de\n"
            ."Leider konnte ich Sie heute nicht antreffen bei der Lieferung.\n"
            ."Jedoch war es mir möglich die Ware bei Ihnen abzustellen an folgendem Ort:\n\n"
            ."Wir bitten um Verständnis und bedanken uns für Ihre Mühe."
            .$redirectNote."\n";

        $htmlRedirect = '';
        if ($redirected) {
            $htmlRedirect = '<p><em>[Testmodus] Empfänger laut Auftrag: '
                .htmlspecialchars($intended, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                .' — E-Mail wurde an die Testadresse umgeleitet.</em></p>';
        }

        $html = '<p>Sehr geehrte Damen und Herren,</p>'
            .'<p>vielen Dank für Ihre Bestellung bei myspiegel.de</p>'
            .'<p>Leider konnte ich Sie heute nicht antreffen bei der Lieferung. '
            .'Jedoch war es mir möglich die Ware bei Ihnen abzustellen an folgendem Ort:</p>'
            .'<p>Wir bitten um Verständnis und bedanken uns für Ihre Mühe.</p>'
            .$htmlRedirect;

        $result = $this->send($to, $subject, $text, $html, [
            [
                'content' => $pdfBinary,
                'filename' => $filename,
                'contentType' => 'application/pdf',
            ],
        ]);

        return $result + ['filename' => $filename];
    }

    /**
     * In test mode mail is redirected to one inbox; show the real recipient in the subject.
     * Example: "Lieferankündigung … (für kunde@example.de)"
     */
    public function withIntendedRecipientSuffix(string $subject, ?string $intendedEmail, string $actualTo): string
    {
        $intended = $this->normalizedEmail($intendedEmail);
        if (null === $intended) {
            return $subject;
        }

        if (strcasecmp(trim($actualTo), $intended) === 0) {
            return $subject;
        }

        return rtrim($subject).' (für '.$intended.')';
    }

    private function normalizedEmail(?string $email): ?string
    {
        $email = null !== $email ? trim($email) : '';
        if ('' === $email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $email;
    }

    private function emailDomain(string $email): ?string
    {
        $at = strrpos($email, '@');
        if (false === $at) {
            return null;
        }

        $domain = strtolower(substr($email, $at + 1));

        return '' !== $domain ? $domain : null;
    }

    private function sameEmailDomain(string $email, ?string $allowedDomain): bool
    {
        if (null === $allowedDomain) {
            return false;
        }

        return $this->emailDomain($email) === $allowedDomain;
    }

    /**
     * Sends the route completion PDF report to the configured admin recipient.
     *
     * @return array{to: string, subject: string, discarded: bool, filename: string}
     */
    public function sendRouteCompletionReport(
        string $to,
        string $pdfBinary,
        string $filename,
        string $routeName,
    ): array {
        $routeLabel = trim($routeName) !== '' ? trim($routeName) : 'Route';
        $subject = 'Tourabschlussbericht — '.$routeLabel;
        $text = "Guten Tag,\n\n"
            ."anbei erhalten Sie den Tourabschlussbericht für die Route „".$routeLabel."“.\n\n"
            ."Mit freundlichen Grüßen\n"
            ."MySpiegel-Lieferservice\n";

        $html = '<p>Guten Tag,</p>'
            .'<p>anbei erhalten Sie den <strong>Tourabschlussbericht</strong> für die Route „'
            .htmlspecialchars($routeLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            .'“.</p>'
            .'<p>Mit freundlichen Grüßen<br>MySpiegel-Lieferservice</p>';

        $result = $this->send($to, $subject, $text, $html, [
            [
                'content' => $pdfBinary,
                'filename' => $filename,
                'contentType' => 'application/pdf',
            ],
        ]);

        return $result + ['filename' => $filename];
    }

    public function isNullTransport(): bool
    {
        return str_starts_with(strtolower(trim($this->mailerDsn)), 'null://');
    }
}

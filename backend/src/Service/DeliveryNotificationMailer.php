<?php

namespace App\Service;

use App\Entity\DeliveryOrder;
use App\Entity\DeliveryRoute;
use App\Enum\DeliveryMethod;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Mime\Address;
use Twig\Environment;

/**
 * Customer emails after stop completion (neighbor / left-on-site)
 * and delay notices when a previously announced ETA changes.
 */
class DeliveryNotificationMailer
{
    public const SUBJECT_NEIGHBOR = 'Ihre Bestellung wurde beim Nachbarn abgegeben';

    public const SUBJECT_LEFT_ON_SITE = 'Lieferbenachrichtigung – Ware vor Ort abgestellt';

    public const SUBJECT_DELAY = 'Lieferbenachrichtigung – Verspätung Ihrer Lieferung';

    public function __construct(
        private readonly EmailService $emailService,
        private readonly AppSettingsService $settings,
        private readonly Environment $twig,
        private readonly DeliveryConfirmationPdfService $confirmationPdf,
        private readonly DeliveryProofService $proofService,
    ) {
    }

    /**
     * Best-effort auto-mail after neighbor or left_on_site completion.
     * Failures are swallowed by the caller so delivery completion is not blocked.
     *
     * @return array{status: 'sent'|'skipped', reason?: string, to?: string, discarded?: bool}|null
     */
    public function sendAfterDelivery(DeliveryOrder $order): ?array
    {
        $method = $order->getDeliveryMethod();
        if (DeliveryMethod::Neighbor === $method) {
            return $this->sendNeighborNotification($order);
        }
        if (DeliveryMethod::LeftOnSite === $method) {
            return $this->sendLeftOnSiteNotification($order);
        }

        return [
            'status' => 'skipped',
            'reason' => 'No outcome notification for this delivery method',
        ];
    }

    /**
     * Builds delay email bodies (also used by tests / previews).
     *
     * @return array{subject: string, text: string, html: string}
     */
    public function buildDelayEmail(string|int|float $delayHours): array
    {
        $hours = $this->formatDelayHours($delayHours);
        $html = $this->twig->render('email/delivery_delay.html.twig', [
            'delay_hours' => $hours,
        ]);

        return [
            'subject' => self::SUBJECT_DELAY,
            'text' => $this->buildDelayTextBody($hours),
            'html' => $html,
        ];
    }

    /**
     * Delay notice for a client who already received Lieferankündigung.
     *
     * @return array{status: 'sent'|'skipped', reason?: string, to?: string, discarded?: bool}
     */
    public function sendDelayForOrder(DeliveryOrder $order, int $delayMinutes, bool $strict = true): array
    {
        if ($delayMinutes < 1) {
            if ($strict) {
                throw new BadRequestHttpException('delayMinutes must be at least 1');
            }

            return ['status' => 'skipped', 'reason' => 'delayMinutes must be at least 1'];
        }

        if (null === $order->getAnnouncementEmailSentAt()) {
            return $this->skipOrThrow($strict, 'Announcement email was not sent for this order');
        }

        if ($order->getStatus()->isFinal()) {
            return $this->skipOrThrow($strict, 'Order is already finished');
        }

        $recipient = $this->resolveRecipient($order);
        if (null === $recipient) {
            return $this->skipOrThrow($strict, 'No confirmation recipient configured');
        }

        $from = $this->resolveDriverFrom($order);
        if (null === $from) {
            return $this->skipOrThrow($strict, 'Courier has no valid corporate email');
        }

        $hours = max(0.25, round($delayMinutes / 60, 2));
        $bodies = $this->buildDelayEmail($hours);
        $subject = $this->emailService->withIntendedRecipientSuffix(
            $bodies['subject'],
            $recipient['client'],
            $recipient['to'],
        );

        try {
            $result = $this->emailService->send(
                $recipient['to'],
                $subject,
                $bodies['text'],
                $bodies['html'],
                [],
                $from,
                $from,
            );
        } catch (BadRequestHttpException $e) {
            if ($strict) {
                throw $e;
            }

            return ['status' => 'skipped', 'reason' => $e->getMessage()];
        }

        return [
            'status' => 'sent',
            'to' => $result['to'],
            'discarded' => $result['discarded'],
        ];
    }

    /**
     * @return array{status: 'skipped', reason: string}
     */
    private function skipOrThrow(bool $strict, string $reason): array
    {
        if ($strict) {
            throw new ConflictHttpException($reason);
        }

        return ['status' => 'skipped', 'reason' => $reason];
    }

    /**
     * @return array{status: 'sent'|'skipped', reason?: string, to?: string, discarded?: bool}
     */
    private function sendNeighborNotification(DeliveryOrder $order): array
    {
        if (null !== $order->getConfirmationEmailSentAt()) {
            return ['status' => 'skipped', 'reason' => 'Confirmation email already sent'];
        }

        $recipient = $this->resolveRecipient($order);
        if (null === $recipient) {
            return ['status' => 'skipped', 'reason' => 'No confirmation recipient configured'];
        }

        $neighborName = trim((string) $order->getNeighborName());
        $neighborHouse = trim((string) $order->getNeighborHouseNumber());
        if ('' === $neighborName || '' === $neighborHouse) {
            return ['status' => 'skipped', 'reason' => 'Neighbor name or house number missing'];
        }

        $from = $this->resolveDriverFrom($order);
        $html = $this->twig->render('email/neighbor_delivery.html.twig', [
            'neighbor_name' => $neighborName,
            'neighbor_house_number' => $neighborHouse,
        ]);
        $text = $this->buildNeighborTextBody($neighborName, $neighborHouse);
        $subject = $this->emailService->withIntendedRecipientSuffix(
            self::SUBJECT_NEIGHBOR,
            $recipient['client'],
            $recipient['to'],
        );

        $result = $this->emailService->send(
            $recipient['to'],
            $subject,
            $text,
            $html,
            [],
            $from,
            $from,
        );

        $this->proofService->markConfirmationEmailSent($order);

        return [
            'status' => 'sent',
            'to' => $result['to'],
            'discarded' => $result['discarded'],
        ];
    }

    /**
     * @return array{status: 'sent'|'skipped', reason?: string, to?: string, discarded?: bool}
     */
    private function sendLeftOnSiteNotification(DeliveryOrder $order): array
    {
        if (null !== $order->getConfirmationEmailSentAt()) {
            return ['status' => 'skipped', 'reason' => 'Confirmation email already sent'];
        }

        $recipient = $this->resolveRecipient($order);
        if (null === $recipient) {
            return ['status' => 'skipped', 'reason' => 'No confirmation recipient configured'];
        }

        $locationNote = trim((string) $order->getCourierComment());
        $locationNote = '' !== $locationNote ? $locationNote : null;

        $from = $this->resolveDriverFrom($order);
        $html = $this->twig->render('email/left_on_site_notification.html.twig', [
            'location_note' => $locationNote,
        ]);
        $text = $this->buildLeftOnSiteTextBody($locationNote);
        $subject = $this->emailService->withIntendedRecipientSuffix(
            self::SUBJECT_LEFT_ON_SITE,
            $recipient['client'],
            $recipient['to'],
        );

        $attachments = [];
        try {
            $pdf = $this->confirmationPdf->generatePdf($order);
            $attachments[] = [
                'content' => $pdf,
                'filename' => $this->confirmationPdf->suggestedFilename($order),
                'contentType' => 'application/pdf',
            ];
        } catch (\Throwable) {
            // Text notification is still useful without the PDF attachment.
        }

        $result = $this->emailService->send(
            $recipient['to'],
            $subject,
            $text,
            $html,
            $attachments,
            $from,
            $from,
        );

        $this->proofService->markConfirmationEmailSent($order);

        return [
            'status' => 'sent',
            'to' => $result['to'],
            'discarded' => $result['discarded'],
        ];
    }

    /**
     * @return array{to: string, client: ?string}|null
     */
    private function resolveRecipient(DeliveryOrder $order): ?array
    {
        $clientEmail = trim((string) $order->getEmail());
        $client = '' !== $clientEmail && filter_var($clientEmail, FILTER_VALIDATE_EMAIL)
            ? $clientEmail
            : null;
        $to = $this->settings->resolveConfirmationEmailRecipient($client);
        if (null === $to) {
            return null;
        }

        return ['to' => $to, 'client' => $client];
    }

    private function resolveDriverFrom(DeliveryOrder $order): ?Address
    {
        $route = $order->getRoute();
        if (!$route instanceof DeliveryRoute) {
            return null;
        }

        $courier = $route->getCourier();
        $driverEmail = trim((string) $courier?->getUser()?->getEmail());
        if ('' === $driverEmail || !filter_var($driverEmail, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $driverName = trim((string) $courier?->getUser()?->getName());
        if ('' === $driverName) {
            $driverName = $driverEmail;
        }

        return new Address($driverEmail, $driverName);
    }

    private function buildNeighborTextBody(string $neighborName, string $neighborHouseNumber): string
    {
        return "Sehr geehrte Damen und Herren,\n\n"
            ."vielen Dank für Ihre Bestellung bei myspiegel.de\n"
            ."Leider konnte ich Sie heute nicht antreffen bei der Lieferung.\n"
            ."Jedoch war es mir möglich die Ware bei folgendem Nachbarn abzugeben.\n\n"
            .'Name: '.$neighborName."\n"
            .'Hausnummer: '.$neighborHouseNumber."\n\n"
            ."Vielen Dank für Ihre Mühe.\n";
    }

    private function buildLeftOnSiteTextBody(?string $locationNote): string
    {
        $body = "Sehr geehrte Damen und Herren,\n\n"
            ."vielen Dank für Ihre Bestellung bei myspiegel.de\n"
            ."Leider konnte ich Sie heute nicht antreffen bei der Lieferung.\n"
            ."Jedoch war es mir möglich die Ware bei Ihnen abzustellen an folgendem Ort:\n\n";

        if (null !== $locationNote && '' !== $locationNote) {
            $body .= $locationNote."\n\n";
        }

        return $body."Wir bitten um Verständnis und bedanken uns für Ihre Mühe.\n";
    }

    private function buildDelayTextBody(string $delayHours): string
    {
        return "Sehr geehrte Damen und Herren,\n\n"
            ."vielen Dank für Ihre Bestellung bei myspiegel.de\n"
            ."Es gab ein Problem bei meiner Auslieferungstour.\n"
            ."Leider werde ich es nicht schaffen, den von mir genannten Termin wahrzunehmen.\n"
            .'Ich werde mich um etwa '.$delayHours." Stunden verspäten.\n\n"
            ."Ich bitte um Verständnis und werde versuchen, so schnell wie möglich bei Ihnen einzutreffen.\n";
    }

    private function formatDelayHours(string|int|float $delayHours): string
    {
        if (\is_string($delayHours)) {
            $trimmed = trim($delayHours);

            return '' !== $trimmed ? $trimmed : '…';
        }

        if (\is_int($delayHours)) {
            return (string) $delayHours;
        }

        $formatted = rtrim(rtrim(sprintf('%.2f', $delayHours), '0'), '.');

        return '' !== $formatted ? $formatted : '…';
    }
}

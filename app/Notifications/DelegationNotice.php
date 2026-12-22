<?php

namespace App\Notifications;

use App\Branding\MailBrand;
use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The e-mails of the delegation screen (docs/contrato-suplencias.md §2.5),
 * a behaviour of the portal, never of the API: to the substitute when one
 * is created or revoked, to the principal when someone else did it, and to
 * the principal and the administrators when the substitute resigns. Each
 * mail carries the recipient's company brand. Never a reason (§5.2): there
 * is none.
 */
class DelegationNotice extends Notification
{
    /** To the substitute: someone named them. */
    public const CREATED = 'created';

    /** To the principal: an administrator named a substitute. */
    public const CREATED_FOR_YOU = 'created_for_you';

    /** To the substitute: the delegation was revoked. */
    public const REVOKED = 'revoked';

    /** To the principal: an administrator revoked it. */
    public const REVOKED_FOR_YOU = 'revoked_for_you';

    /** To the principal and the administrators: the substitute resigned (§2.3). */
    public const RESIGNED = 'resigned';

    public function __construct(
        public readonly string $kind,
        public readonly string $principal,
        public readonly string $substitute,
        public readonly string $actor,
        public readonly CarbonImmutable $startsAt,
        public readonly CarbonImmutable $endsAt,
        public readonly ?Company $brand,
        public readonly string $url,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $period = 'Del '.self::moment($this->startsAt).' al '.self::moment($this->endsAt).' (hora de Bogotá).';

        $mail = (new MailMessage)
            ->markdown('notifications::email', ['brand' => MailBrand::for($this->brand)])
            ->greeting('Hola:');

        // Names come from Microsoft Entra: plain text in the subject, never
        // Markdown in the body.
        [$principal, $substitute, $actor] = array_map(self::markdown(...), [$this->principal, $this->substitute, $this->actor]);

        match ($this->kind) {
            self::CREATED => $mail->subject('Eres suplente de '.$this->principal)
                ->line("{$actor} te nombró suplente de {$principal} en el portal.")
                ->line($period)
                ->line('Una suplencia no da permisos: cada aplicación revisa tus roles antes de dejarte actuar.')
                ->line('Si no puedes ser suplente, renuncia en «Mis suplencias».'),
            self::CREATED_FOR_YOU => $mail->subject('Se creó una suplencia para tu cuenta')
                ->line("{$actor} nombró a {$substitute} suplente de tu cuenta {$principal}.")
                ->line($period),
            self::REVOKED => $mail->subject('Ya no eres suplente de '.$this->principal)
                ->line("{$actor} revocó la suplencia en la que eras suplente de {$principal}.")
                ->line($period),
            self::REVOKED_FOR_YOU => $mail->subject('Se revocó una suplencia de tu cuenta')
                ->line("{$actor} revocó la suplencia de {$substitute} para tu cuenta {$principal}.")
                ->line($period),
            default => $mail->subject($this->substitute.' renunció a una suplencia')
                ->line("{$substitute} renunció a ser suplente de {$principal}.")
                ->line($period)
                ->line('Si hace falta, nombra a otra persona en «Mis suplencias» o en Administración › Suplencias.'),
        };

        return $mail
            ->action('Ver las suplencias', $this->url)
            ->line('Si no reconoces este cambio, avisa a TI.')
            ->salutation('Portal RYR');
    }

    /**
     * $text as literal Markdown on one line: no link, image, emphasis, code,
     * table, heading or line break, and no list when it starts a line. The
     * mail layout already escapes HTML (`<`, `>`, `&`), so those stay as
     * they are.
     */
    private static function markdown(string $text): string
    {
        // One line: a line break would start a list, a code block or a <br>.
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $text = preg_replace('/[\\\\`*_\[\]|~#]/u', '\\\\$0', $text) ?? '';

        return preg_replace(['/^([+-])/', '/^(\d+)([.)])/'], ['\\\\$1', '$1\\\\$2'], $text) ?? '';
    }

    /**
     * «20 de diciembre de 2026, 00:00», in Bogotá.
     */
    private static function moment(CarbonImmutable $instant): string
    {
        return $instant->setTimezone('America/Bogota')->locale('es')->isoFormat('D [de] MMMM [de] YYYY, HH:mm');
    }
}

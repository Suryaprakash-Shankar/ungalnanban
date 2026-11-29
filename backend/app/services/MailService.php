<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

/**
 * SMTP Email Delivery Service powered by PHPMailer.
 * Never logs or exposes OTP codes or SMTP credentials.
 */
final class MailService
{
    /**
     * Send a 6-digit verification OTP email in Tamil and English.
     *
     * @throws RuntimeException When SMTP is not configured or delivery fails.
     */
    public function sendOtpEmail(string $recipientEmail, string $otpCode, int $expiryMinutes = 5): void
    {
        /** @var array<string, mixed> $smtp */
        $smtp = Config::get('smtp', null, []);

        $host = trim((string) ($smtp['host'] ?? ''));
        $port = (int) ($smtp['port'] ?? 587);
        $username = trim((string) ($smtp['username'] ?? ''));
        $password = (string) ($smtp['password'] ?? '');
        $encryption = strtolower(trim((string) ($smtp['encryption'] ?? 'tls')));
        $fromEmail = trim((string) ($smtp['from_email'] ?? ''));
        $fromName = trim((string) ($smtp['from_name'] ?? 'Ungalin Nanban (உங்களின் நண்பன்)'));

        if ($host === '' || $port <= 0 || $fromEmail === '') {
            throw new RuntimeException(
                'SMTP email service is not configured on the server. Please configure SMTP_HOST, SMTP_PORT, and SMTP_FROM_EMAIL in backend/.env.',
                503
            );
        }

        $mailer = new PHPMailer(true);

        try {
            $mailer->isSMTP();
            $mailer->Host = $host;
            $mailer->Port = $port;
            $mailer->CharSet = PHPMailer::CHARSET_UTF8;
            $mailer->Timeout = 15;

            if ($username !== '' || $password !== '') {
                $mailer->SMTPAuth = true;
                $mailer->Username = $username;
                $mailer->Password = $password;
            } else {
                $mailer->SMTPAuth = false;
            }

            if ($encryption === 'ssl' || $encryption === 'smtps') {
                $mailer->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($encryption === 'tls' || $encryption === 'starttls') {
                $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $mailer->SMTPSecure = '';
                $mailer->SMTPAutoTLS = false;
            }

            $mailer->setFrom($fromEmail, $fromName);
            $mailer->addAddress($recipientEmail);

            $mailer->isHTML(true);
            $mailer->Subject = 'Ungalin Nanban - Email Verification Code';
            $mailer->Body = $this->buildHtmlTemplate($otpCode, $expiryMinutes);
            $mailer->AltBody = $this->buildPlainTextTemplate($otpCode, $expiryMinutes);

            $mailer->send();
        } catch (PHPMailerException $e) {
            throw new RuntimeException(
                'Unable to deliver verification email via SMTP. Please check your SMTP server configuration.',
                503
            );
        }
    }

    private function buildHtmlTemplate(string $otpCode, int $expiryMinutes): string
    {
        $safeOtp = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');
        $safeMinutes = (string) $expiryMinutes;

        return <<<HTML
<!DOCTYPE html>
<html lang="ta">
<head>
    <meta charset="UTF-8">
    <title>Ungalin Nanban - Email Verification Code</title>
</head>
<body style="margin:0;padding:0;background-color:#F1F5F9;font-family:'Noto Sans Tamil','Segoe UI',Arial,sans-serif;color:#0F172A;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#F1F5F9;padding:28px 14px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background-color:#FFFFFF;border-radius:16px;overflow:hidden;border:1px solid #E2E8F0;">
                    <tr>
                        <td style="background-color:#0B132B;padding:24px 28px;text-align:center;">
                            <div style="display:inline-block;width:48px;height:48px;line-height:48px;border-radius:12px;background-color:#EA580C;color:#FFFFFF;font-size:24px;font-weight:700;margin-bottom:10px;">உ</div>
                            <h1 style="margin:0;color:#FFFFFF;font-size:22px;font-weight:700;">Ungalin Nanban</h1>
                            <p style="margin:4px 0 0;color:#F97316;font-size:16px;font-weight:700;">உங்களின் நண்பன்</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px;">
                            <h2 style="margin:0 0 10px;color:#0B132B;font-size:18px;">மின்னஞ்சல் சரிபார்ப்பு குறியீடு (Email Verification Code)</h2>
                            <p style="margin:0 0 14px;color:#334155;font-size:15px;line-height:1.6;">
                                வணக்கம்! <strong>உங்களின் நண்பன் (Ungalin Nanban)</strong> செயலியில் உள்நுழைய கீழே உள்ள 6 இலக்க ஒருமுறை கடவுச்சொல்லை (OTP) உள்ளிடவும்:
                            </p>
                            <p style="margin:0 0 20px;color:#475569;font-size:14px;line-height:1.6;">
                                Hello! Please enter the following 6-digit One-Time Password (OTP) in the <strong>Ungalin Nanban</strong> app to verify your email address:
                            </p>
                            <div style="background-color:#0B132B;border:2px solid #EA580C;border-radius:14px;padding:18px;text-align:center;margin:20px 0;">
                                <span style="font-size:32px;font-weight:700;letter-spacing:8px;color:#FFFFFF;font-family:'Courier New',monospace;">{$safeOtp}</span>
                            </div>
                            <p style="margin:0 0 10px;color:#15803D;font-size:14px;font-weight:700;">
                                &#9201; இந்த குறியீடு {$safeMinutes} நிமிடங்களுக்கு மட்டுமே செல்லுபடியாகும். (Valid for {$safeMinutes} minutes only.)
                            </p>
                            <div style="background-color:#FEF2F2;border-left:4px solid #DC2626;padding:12px 14px;border-radius:8px;margin-top:18px;">
                                <p style="margin:0 0 4px;color:#991B1B;font-size:13px;font-weight:700;">
                                    பாதுகாப்பு எச்சரிக்கை: இந்த OTP எண்ணை யாரிடமும் பகிர வேண்டாம்.
                                </p>
                                <p style="margin:0;color:#991B1B;font-size:13px;">
                                    Security Warning: Never share this verification code with anyone. Ungalin Nanban team will never ask for your OTP.
                                </p>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color:#F8FAFC;padding:16px 28px;text-align:center;border-top:1px solid #E2E8F0;color:#64748B;font-size:12px;">
                            Ungalin Nanban (உங்களின் நண்பன்) • Tamil Nadu Assistance Platform
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
    }

    private function buildPlainTextTemplate(string $otpCode, int $expiryMinutes): string
    {
        return "Ungalin Nanban (உங்களின் நண்பன்) - Email Verification Code\n\n"
            . "உங்கள் 6 இலக்க OTP குறியீடு / Your 6-digit verification code: {$otpCode}\n\n"
            . "இந்த குறியீடு {$expiryMinutes} நிமிடங்களுக்கு மட்டுமே செல்லுபடியாகும்.\n"
            . "This code expires in {$expiryMinutes} minutes.\n\n"
            . "பாதுகாப்பு எச்சரிக்கை: இந்த OTP எண்ணை யாரிடமும் பகிர வேண்டாம்.\n"
            . "Security Warning: Do not share this code with anyone.\n";
    }
}

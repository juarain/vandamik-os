<?php

declare(strict_types=1);

namespace VanDamik\Api\Mail;

use VanDamik\Api\Support\Env;

/**
 * Sends plain-text email through an SMTP account (on cPanel: an email account of the same hosting,
 * cPanel → Email Accounts). PHP's mail() is disabled on many shared hosts, so this talks SMTP via curl.
 * Never throws: a failed email returns false, and the caller shows the link to the Admin instead.
 */
final class Mailer
{
    public ?string $lastError = null;

    /** @param array{host: string, port: int, security: string, username: string, password: string, from: string, from_name: string, verify_tls: bool, ca: ?string}|null $config */
    public function __construct(private readonly ?array $config)
    {
    }

    public static function fromEnv(): self
    {
        $host = Env::get('SMTP_HOST');
        $from = Env::get('MAIL_FROM');
        if ($host === null || $from === null || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            return new self(null);
        }
        $security = strtolower(Env::get('SMTP_SECURITY', 'ssl') ?? 'ssl');

        return new self([
            'host' => $host,
            'port' => Env::int('SMTP_PORT', $security === 'ssl' ? 465 : 587),
            'security' => in_array($security, ['ssl', 'tls', 'none'], true) ? $security : 'ssl',
            'username' => Env::get('SMTP_USERNAME', $from) ?? $from,
            'password' => Env::get('SMTP_PASSWORD', '') ?? '',
            'from' => $from,
            'from_name' => Env::get('MAIL_FROM_NAME', 'Van Damik OS') ?? 'Van Damik OS',
            'verify_tls' => Env::bool('SMTP_VERIFY_TLS', true),
            'ca' => Env::get('CA_BUNDLE_PATH'),
        ]);
    }

    public function enabled(): bool
    {
        return $this->config !== null;
    }

    public function send(string $to, string $subject, string $body): bool
    {
        $this->lastError = null;
        $c = $this->config;
        if ($c === null) {
            $this->lastError = 'not_configured';

            return false;
        }
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n]/', $to . $subject) === 1) {
            $this->lastError = 'invalid_recipient';

            return false;
        }
        if (!function_exists('curl_init')) {
            $this->lastError = 'curl_missing';

            return false;
        }

        $domain = substr((string) strrchr($c['from'], '@'), 1) ?: 'localhost';
        $message = implode("\r\n", [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'From: ' . self::encodeHeader($c['from_name']) . ' <' . $c['from'] . '>',
            'To: <' . $to . '>',
            'Subject: ' . self::encodeHeader($subject),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
            '',
            rtrim(chunk_split(base64_encode(str_replace(["\r\n", "\n"], "\r\n", $body)), 76, "\r\n")),
        ]) . "\r\n";

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $message);
        rewind($stream);
        $ch = curl_init(($c['security'] === 'ssl' ? 'smtps://' : 'smtp://') . $c['host'] . ':' . $c['port']);
        $options = [
            CURLOPT_MAIL_FROM => '<' . $c['from'] . '>',
            CURLOPT_MAIL_RCPT => ['<' . $to . '>'],
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $stream,
            CURLOPT_INFILESIZE => strlen($message),
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => $c['verify_tls'],
            CURLOPT_SSL_VERIFYHOST => $c['verify_tls'] ? 2 : 0,
        ];
        if ($c['username'] !== '' && $c['password'] !== '') {
            $options[CURLOPT_USERNAME] = $c['username'];
            $options[CURLOPT_PASSWORD] = $c['password'];
        }
        if ($c['security'] === 'tls') {
            $options[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
        }
        if ($c['ca'] !== null && $c['ca'] !== '') {
            $options[CURLOPT_CAINFO] = $c['ca'];
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch) !== false;
        if (!$ok) {
            $this->lastError = mb_substr(curl_errno($ch) . ' ' . curl_error($ch), 0, 200);
        }
        curl_close($ch);
        fclose($stream);

        return $ok;
    }

    private static function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);

        return preg_match('/[^\x20-\x7E]/', $value) === 1 ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
    }
}

<?php

declare(strict_types=1);

namespace SprintLedger\Services;

use RuntimeException;

/** Sends reset messages through Postmark or a private local email outbox. */
final class ResetEmailDelivery
{
    private string $transport;
    private string $appUrl;
    private string $fromAddress;
    private string $fromName;
    private string $postmarkToken;
    private string $outboxPath;

    public function __construct()
    {
        $this->transport = (string) (getenv('MAIL_TRANSPORT') ?: '');
        $this->appUrl = rtrim((string) (getenv('APP_URL') ?: ''), '/');
        $this->fromAddress = (string) (getenv('MAIL_FROM_ADDRESS') ?: '');
        $this->fromName = (string) (getenv('MAIL_FROM_NAME') ?: 'SprintLedger Workspace');
        $this->postmarkToken = (string) (getenv('POSTMARK_SERVER_TOKEN') ?: '');
        $this->outboxPath = (string) (getenv('MAIL_LOCAL_OUTBOX') ?: '');

        $parts = parse_url($this->appUrl);
        $isLocalHost = is_array($parts)
            && in_array(strtolower((string) ($parts['host'] ?? '')), ['localhost', '127.0.0.1'], true);
        // Fail closed: HTTP is permitted only when development is explicitly configured.
        $runtimeEnvironment = strtolower((string) (getenv('APP_ENV') ?: 'production'));
        $isDevelopment = in_array($runtimeEnvironment, ['development', 'dev', 'test', 'testing'], true);
        $isProduction = !$isDevelopment;
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || ($isProduction && strtolower($parts['scheme']) !== 'https')
            || (!$isProduction && strtolower($parts['scheme']) !== 'https' && !$isLocalHost)
        ) {
            throw new RuntimeException('APP_URL must be a secure HTTPS application origin (HTTP is allowed only for localhost development).');
        }

        if (!filter_var($this->fromAddress, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('MAIL_FROM_ADDRESS must be a valid sender address.');
        }
        if (str_contains($this->fromName, "\r") || str_contains($this->fromName, "\n")) {
            throw new RuntimeException('MAIL_FROM_NAME contains invalid characters.');
        }
        if (!in_array($this->transport, ['postmark', 'local'], true)) {
            throw new RuntimeException('MAIL_TRANSPORT must be configured as postmark or local.');
        }
        if ($isProduction && $this->transport !== 'postmark') {
            throw new RuntimeException('Production password reset email must use the configured Postmark provider.');
        }
        if ($this->transport === 'postmark' && $this->postmarkToken === '') {
            throw new RuntimeException('POSTMARK_SERVER_TOKEN is not configured.');
        }
        if ($this->transport === 'local' && $this->outboxPath === '') {
            throw new RuntimeException('MAIL_LOCAL_OUTBOX must point to a private directory outside the project.');
        }
    }

    public function sendPasswordReset(string $email, string $name, string $token): void
    {
        // URL fragments are not sent to HTTP servers, access logs or Referer headers.
        $resetUrl = $this->appUrl . '/reset-password#token=' . rawurlencode($token);
        $subject = 'Reset your SprintLedger password';
        $text = "Hello " . $name . ",\r\n\r\nUse this link within 30 minutes to reset your SprintLedger password:\r\n"
            . $resetUrl . "\r\n\r\nIf you did not request this change, you can ignore this message.\r\n";

        if ($this->transport === 'local') {
            $this->writePrivateOutboxMessage($email, $subject, $text);
            return;
        }

        $this->sendThroughPostmark($email, $subject, $text);
    }

    private function sendThroughPostmark(string $email, string $subject, string $text): void
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL is required for Postmark delivery.');
        }

        $handle = curl_init('https://api.postmarkapp.com/email');
        if ($handle === false) {
            throw new RuntimeException('Postmark request could not be initialized.');
        }

        $payload = json_encode([
            'From' => $this->fromName . ' <' . $this->fromAddress . '>',
            'To' => $email,
            'Subject' => $subject,
            'TextBody' => $text,
            'MessageStream' => 'outbound',
        ], JSON_THROW_ON_ERROR);

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'X-Postmark-Server-Token: ' . $this->postmarkToken,
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        // Never include request/response bodies, URLs, tokens or provider details in logs.
        if (!is_string($response) || $status < 200 || $status >= 300) {
            throw new RuntimeException('Postmark did not accept the reset email.');
        }
    }

    private function writePrivateOutboxMessage(string $email, string $subject, string $text): void
    {
        $directory = $this->outboxPath;
        if (!self::isAbsolutePath($directory)) {
            throw new RuntimeException('MAIL_LOCAL_OUTBOX must be an absolute path.');
        }
        $privateMarker = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.sprintledger-private-outbox';
        if (!is_dir($directory) || !is_file($privateMarker)) {
            throw new RuntimeException('Prepare the private local email outbox before use.');
        }

        $realDirectory = realpath($directory);
        $projectRoot = realpath(dirname(__DIR__, 3));
        $publicRoot = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public');
        if ($realDirectory === false || $projectRoot === false
            || self::isWithin($realDirectory, $projectRoot)
            || ($publicRoot !== false && self::isWithin($realDirectory, $publicRoot))
        ) {
            throw new RuntimeException('Local email outbox must be outside the project and web root.');
        }

        $filename = $realDirectory . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.eml';
        $message = "To: {$email}\r\nSubject: {$subject}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{$text}";
        $file = @fopen($filename, 'x');
        if ($file === false) {
            throw new RuntimeException('Could not create a local email message.');
        }

        try {
            if (fwrite($file, $message) !== strlen($message)) {
                throw new RuntimeException('Could not write the local email message.');
            }
        } catch (\Throwable $exception) {
            fclose($file);
            @unlink($filename);
            throw $exception;
        }
        fclose($file);
        @chmod($filename, 0600);
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private static function isWithin(string $candidate, string $parent): bool
    {
        $candidate = rtrim(strtolower(str_replace('\\', '/', $candidate)), '/') . '/';
        $parent = rtrim(strtolower(str_replace('\\', '/', $parent)), '/') . '/';
        return str_starts_with($candidate, $parent);
    }
}

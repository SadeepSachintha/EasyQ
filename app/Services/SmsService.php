<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsService
{
    /**
     * Send an SMS message
     */
    public static function send($phone, $message)
    {
        if (empty($phone)) {
            return false;
        }

        $driver = config('services.sms.driver', 'log');

        if ($driver === 'twilio') {
            return self::sendTwilio($phone, $message);
        }

        // Default to Log driver
        return self::sendLog($phone, $message);
    }

    /**
     * Send using Twilio REST API
     */
    protected static function sendTwilio($phone, $message)
    {
        $sid = config('services.twilio.sid');
        $token = config('services.twilio.token');
        $from = config('services.twilio.from');

        if (empty($sid) || empty($token) || empty($from)) {
            Log::warning('Twilio configuration is missing. Falling back to Log driver.');

            return self::sendLog($phone, $message);
        }

        try {
            $response = Http::asForm()
                ->withBasicAuth($sid, $token)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", [
                    'To' => $phone,
                    'From' => $from,
                    'Body' => $message,
                ]);

            if ($response->successful()) {
                Log::info('Twilio SMS sent successfully to '.self::maskPhone((string) $phone));

                return true;
            }

            Log::error('Twilio SMS failed to '.self::maskPhone((string) $phone).': '.$response->status());

            return false;
        } catch (\Exception $e) {
            Log::error('Twilio SMS error: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Log SMS to file for testing.
     */
    protected static function sendLog($phone, $message)
    {
        $logPath = storage_path('logs/sms.log');
        $dir = dirname($logPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $safePhone = preg_replace('/[\r\n\x00-\x1F\x7F]+/', ' ', (string) $phone);
        $safeMessage = preg_replace('/[\r\n\x00-\x1F\x7F]+/', ' ', (string) $message);
        $timestamp = date('Y-m-d H:i:s');
        $logEntry = "[$timestamp] TO: {$safePhone} | MESSAGE: {$safeMessage}\n";

        file_put_contents($logPath, $logEntry, FILE_APPEND | LOCK_EX);
        Log::info('Mock SMS logged to sms.log for '.self::maskPhone((string) $phone));

        return true;
    }

    /**
     * Mask phone number for application logs, keeping only the last 4 digits.
     */
    protected static function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) <= 4) {
            return '****';
        }

        return '****'.substr($digits, -4);
    }
}

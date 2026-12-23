<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Contracts\Support\Responsable;

class InsufficientSenfAdminSmsQuotaException extends Exception implements Responsable
{
    public $required;

    public $available;

    public $charsPerSms;

    public function __construct($required, $available, $charsPerSms = 70)
    {
        $this->required = (int) $required;
        $this->available = (int) $available;
        $this->charsPerSms = (int) $charsPerSms;

        parent::__construct('اعتبار پیامک کافی نیست.');
    }

    public static function sideEffectNotice(): string
    {
        return 'عملیات انجام شد ولی شارژ پیامک تمام شده و پیامک ارسال نشد. بسته پیامکی بخرید.';
    }

    public function toResponse($request)
    {
        return response()->json([
            'message' => 'شارژ پیامک کافی نیست. برای ادامه بسته پیامکی بخرید.',
            'required_sms_parts' => $this->required,
            'available_sms_parts' => $this->available,
            'chars_per_sms' => $this->charsPerSms,
            'sms_quota_exhausted' => true,
        ], 422);
    }
}
